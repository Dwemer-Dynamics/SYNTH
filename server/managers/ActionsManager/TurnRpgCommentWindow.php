<?php

namespace Synth\Managers\ActionsManager;

use Synth\Managers\ContextManager\EventCommentChance;
use Synth\Managers\DialogueManager\TurnContext;

// The RPG comment window for a legacy dialogue turn: one 60-second window (30 for companion combat remarks) per native
// save/player owner, global for legacy requests; a v2 reaction with offered speakers is admitted by
// ContextManager\EventCommentSpeaker instead. A turn outside its window ends with no model call. The turn gate moved
// unchanged from main_synth_pipeline.php and the cooldown from Native/rpg_comment.php (R07d).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnRpgCommentWindow
{
    private const EVENT_TYPES = [
        'combatend'     => 'combat_end',
        'combatendmighty' => 'combat_end',
        'rpg_lvlup'     => 'levelup',
        'lockpicked'    => 'lockpick',
        'goodmorning'   => 'sleep',
        'location_changed' => 'location_changed',
        'quest_updated' => 'quest_updated',
        'party_changed' => 'party_changed',
        'player_consumed' => 'player_consumed',
    ];

    public static function applyChance(TurnContext $turn, array $npc): void {
        // Keep custom opt-outs. World reactions have their own bound cue and chance check.
        $type = $turn->gameRequest[0];
        $event = self::EVENT_TYPES[$type] ?? null;
        if ($event !== null) {
            $prompts = &\Synth\Bootstrap::ref('PROMPTS');
            if (empty($prompts[$type]['extra']['dontuse'])
                && !EventCommentChance::allows($event, $turn->wireEvent, $npc)) {
                $prompts[$type]['extra']['dontuse'] = true;
            }
        }
    }

    public static function admit(TurnContext $turn): void
    {
        $rpgCommentEventType = match ($turn->gameRequest[0]) {
            'world_reaction' => \Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['world_change']['kind'] ?? null,
            'overheard_reaction' => \Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['overheard_change']['kind'] ?? null,
            default => self::EVENT_TYPES[$turn->gameRequest[0]] ?? null,
        };

        if (!empty($rpgCommentEventType)) {
            try {
                $rpgAllowed = self::claim(\Synth\Bootstrap::db(), \Synth\Bootstrap::requestEvent()['json'] ?? [], $rpgCommentEventType);
            } catch (\Throwable $error) {
                \Logger::warn('RPG comment skipped: cooldown ownership or claim unavailable.');
                terminate();
            }
            if (!$rpgAllowed) {
                $rpgWindow=self::companion(\Synth\Bootstrap::requestEvent()['json'] ?? [])?30:60;
                \Logger::info("RPG comment {$rpgCommentEventType} skipped ({$rpgWindow}-second cooldown active)");
                terminate();
            }
        }
    }

    // A v2 companion combat remark, which has its own 30-second window and cooldown key.
    public static function companion(array $event): bool
    {
        return ($event['protocol_version'] ?? null) === 2 && ($event['type'] ?? '') === 'trigger'
            && ($event['payload']['kind'] ?? '') === 'companion_combat_comment';
    }

    // PostgreSQL arbitrates concurrent claims; a failed query never permits a provider request.
    // The claim runs on the caller's own session, so it joins (and never ends) any transaction that session holds.
    public static function claim($db, array $event, ?string $rpgType = null): bool
    {
        // A v2 player, world or overheard reaction, post-combat remark or quest update with offered speakers is admitted by
        // EventCommentSpeaker instead of the shared RPG window.
        if ($rpgType !== null && ($event['protocol_version'] ?? null) === 2 && ($event['type'] ?? '') === 'trigger'
            && (in_array($event['payload']['kind'] ?? '', ['player_reaction', 'companion_combat_comment', 'world_reaction', 'overheard_reaction'], true)
                || (($event['payload']['kind'] ?? '') === 'quest_updated' && isset($event['payload']['candidates'])))) {
            require_once dirname(__DIR__, 2).'/managers/MessageHandler/Native/synth_protocol_state.php';
            $reason = \Synth\Managers\ContextManager\EventCommentSpeaker::admit($db, $event, synth_protocol_current_context($db, $event) ?? [],
                $rpgType, \Synth\Bootstrap::config('RPG_COMMENTS'), 'SYNTH_EVENT_COMMENT_GAP:'.substr(self::cooldownKey($db, $event), -64));
            if ($reason !== \Synth\Managers\ContextManager\EventCommentSpeaker::CHOSEN) \Logger::info("Event comment {$rpgType} skipped ({$reason})");
            return $reason === \Synth\Managers\ContextManager\EventCommentSpeaker::CHOSEN;
        }
        $key = self::cooldownKey($db, $event);
        $window = self::companion($event) ? 30 : 60;
        try {
            require_once dirname(__DIR__, 2).'/core/dbmanager/dao/ConfigSettingDao.php';
            require_once dirname(__DIR__, 2).'/core/dbmanager/EntityManagerFactory.php';
            return \Synth\Core\DbManager\Dao\ConfigSettingDao::using(
                \Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($db)
            )->claimCooldown('conf', $key, $window);
        }
        catch (\Throwable $error) { throw new \RuntimeException('rpg_cooldown_claim_failed', 0, $error); }
    }

    // Share one RPG cooldown across NPCs/events, but never across native save/player owners.
    private static function cooldownKey($db, array $event): string
    {
        if (($event['protocol_version'] ?? 1) === 1) return 'RPG_COMMENT_LAST_TIMESTAMP';
        if (($event['protocol_version'] ?? null) !== 2) {
            throw new \DomainException('rpg_cooldown_protocol_invalid');
        }
        require_once dirname(__DIR__, 2).'/managers/MessageHandler/Native/synth_protocol_state.php';
        $context = synth_protocol_current_context($db, $event);
        $player = $context['player'] ?? [];
        $playthrough = $context['payload']['playthrough_id'] ?? '';
        if (!$context || ($event['session_id'] ?? '') === '' || ($event['generation'] ?? 0) < 1
            || $playthrough === '' || ($player['playthrough_id'] ?? '') !== $playthrough
            || ($player['form_id'] ?? '') === '' || ($player['origin_plugin'] ?? '') === '') {
            throw new \DomainException('rpg_cooldown_context_required');
        }
        // Snapshot, turn, NPC and display name deliberately do not reset the window. Companion remarks share their own key.
        return (self::companion($event) ? 'SYNTH_COMPANION_COMBAT_V2:' : 'SYNTH_RPG_V2:').hash('sha256', json_encode([
            $event['session_id'], $event['generation'], $playthrough,
            strtoupper($player['form_id']), strtolower($player['origin_plugin']),
        ], JSON_THROW_ON_ERROR));
    }
}
