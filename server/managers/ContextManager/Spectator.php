<?php declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Bootstrap;
use Synth\Managers\ConfigManager\ConfigManager;

// Project the current scene only. The captured player remains the save and history owner.
final class Spectator
{
    // Without a database session the policy cannot be read, and the ordinary paths stay unchanged.
    public static function enabled(?object $db): bool
    {
        return $db !== null && ConfigManager::forSession($db)->getBool('general', 'player.spectator', false);
    }

    // The revision fence for one claimed request: on now, admitted on, or admitted under an earlier policy revision.
    public static function protects(?object $db, array $request): bool
    {
        return $db !== null && \Synth\Core\Entities\System\RequestExecution::spectatorFenced($db, $request);
    }

    // Retire stale instructions on claim so a later switch off cannot replay a rejected row.
    public static function rejectQueuedCommand(object $db, array $row): bool
    {
        $action = trim((string)($row['action'] ?? ''));
        $decoded = json_decode($action, true);
        $command = is_array($decoded) ? ($decoded['command_name'] ?? $decoded['command'] ?? '') : $action;
        return (strcasecmp(trim((string)($row['actor'] ?? '')), 'rolemaster') === 0
            || (is_string($command) && in_array(strtolower(trim($command)), ['instruction', 'suggestion'], true)))
            && self::enabled($db);
    }

    // An earlier streamed line can become unsafe before its action is recorded or released.
    public static function assertDelivery(object $db, array $event): void
    {
        if ((\synth_protocol_owns_dialogue_turn($event) || \synth_protocol_owns_rechat($event))
            && \Synth\Core\Entities\System\RequestExecution::spectatorBlocks($db, $event)) {
            throw new \SYNTHProtocolCancelled('request_cancelled');
        }
    }

    // Older dialogue has no bound route. Only an explicit reference or reserved alias is decisive.
    public static function assertUnroutedDelivery(?object $db, array $metadata): void
    {
        if (($metadata['speech_role'] ?? '') !== 'npc') return;
        $form = strtolower(trim((string) ($metadata['listener_formid'] ?? $metadata['metadata']['listener_formid'] ?? '')));
        $label = strtolower(trim((string) ($metadata['listener'] ?? $metadata['metadata']['listener'] ?? '')));
        $player = $form !== '' ? $form === '0x00000014' : in_array($label, ['player', 'sole survivor', 'the sole survivor'], true);
        if ($player && (self::npcTurn() || self::enabled($db))) {
            throw new \SYNTHProtocolCancelled('request_cancelled');
        }
    }

    // Snapshot once after the final legacy speaker has been selected, including prefetched replies.
    public static function begin(object $db): void
    {
        $project = !\synth_protocol_response_is_narrator() && self::enabled($db);
        if (Bootstrap::config('SYNTH_EXECUTION_MODE') === 'DIRECTOR'
            && Bootstrap::config('SYNTH_DIRECTOR_SPECTATOR') === true && !$project) {
            throw new \SYNTHProtocolCancelled('request_cancelled');
        }
        Bootstrap::set('SYNTH_SPECTATOR_NPC', $project);
    }

    public static function npcTurn(): bool
    {
        return Bootstrap::config('SYNTH_SPECTATOR_NPC') === true;
    }

    public static function suppressTrigger(?object $db, array $event): bool
    {
        $kind = $event['payload']['kind'] ?? '';
        if ($kind === 'bored' && in_array('dialogue.ambient_npc', $event['capabilities'] ?? [], true)) return false;
        return in_array($kind, ['auto_greeting', 'bored', 'player_reaction', 'world_reaction',
            'companion_combat_comment', 'quest_updated'], true) && self::enabled($db);
    }

    // The game reserves reference 14 for the player. Names may also belong to unrelated NPCs.
    public static function withoutPlayer(array $rows): array
    {
        $visible = [];
        foreach ($rows as $row) {
            if (strcasecmp((string) ($row['actor']['form_id'] ?? $row['form_id'] ?? ''), '0x00000014') === 0) continue;
            if (strcasecmp((string) ($row['combat_target']['actor']['form_id'] ?? ''), '0x00000014') === 0) {
                $row['combat_target'] = ['observation' => 'unavailable'];
            }
            $visible[] = $row;
        }
        return $visible;
    }

    public static function withoutPlayerFocus(?string $text): string
    {
        $name = Bootstrap::config('PLAYER_NAME') ?? 'Player';
        return str_replace([" ({$name} is looking at this)", " ({$name} is holding this)"], '', $text ?? '');
    }

    // Only the legacy name-based paths lack placed identities.
    public static function npcNames(array $names): array
    {
        return array_values(array_filter($names, static function ($name) {
            $label = \normalizeDialogueListenerName($name);
            return $label !== '' && !\isPlayerDialogueListenerName($label)
                && !in_array(strtolower($label), ['the player', 'the sole survivor', 'player character'], true);
        }));
    }
}
