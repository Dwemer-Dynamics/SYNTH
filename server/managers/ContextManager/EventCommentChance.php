<?php

// Resolve Fallout comment preferences without drawing during candidate selection.
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Bootstrap;

final class EventCommentChance {
    public const COMPANION = 'RPG_COMMENTS_COMPANION_CHANCE';
    public const QUEST = 'RPG_COMMENTS_QUEST_CHANCE';
    // Party join and leave remarks. Off (0) unless set: it never inherits the shared chance.
    public const PARTY = 'RPG_COMMENTS_PARTY_CHANCE';
    // Server-wide only, and 0 (off) unless set: each overheard remark is one model call.
    public const OVERHEARD = 'RPG_COMMENTS_OVERHEARD_CHANCE';
    private const SHARED = 'RPG_COMMENTS_CHANCE';

    // Candidate rows contain nested JSON objects, while the loaded character has JSON strings.
    private static function metadata(mixed $value): ?array {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    }

    // An explicit family value owns its scope. A nearer shared off blocks wider family values.
    public static function percent(string $field, mixed $profile, array $npc): int {
        if (!in_array($field, [self::COMPANION, self::QUEST, self::PARTY], true)) {
            return 0;
        }
        $event = match ($field) {
            self::QUEST => 'quest_updated',
            self::PARTY => EventCommentCatalog::PARTY_CHANGED,
            default => 'combat_end',
        };
        $runtime = $field === self::PARTY ? [$field => self::partyRuntime()]
            : (Bootstrap::has($field) ? [$field => Bootstrap::config($field)] : []);
        $family = null;
        $shared = null;
        $blocked = false;
        // Revisit raw scopes because the loaded runtime has already flattened the two keys independently.
        foreach ([$npc['extended_data'] ?? [], $npc['metadata'] ?? [], $profile ?? [], $runtime] as $value) {
            $scope = self::metadata($value);
            if ($scope === null || (array_key_exists('RPG_COMMENTS', $scope)
                && !self::enabled($scope['RPG_COMMENTS'], $event))) {
                return 0;
            }
            if ($family === null && array_key_exists($field, $scope)) {
                $family = $scope[$field];
                if (!is_int($family) || $family < 0 || $family > 100) {
                    return 0;
                }
            }
            if (array_key_exists(self::SHARED, $scope)) {
                $legacy = self::legacy($scope[self::SHARED]);
                $shared ??= $legacy;
                if ($family === null && $legacy === 0) {
                    $blocked = true;
                }
            }
        }
        if ($family !== null) {
            return $blocked ? 0 : $family;
        }
        if ($field === self::PARTY) {
            return 0;
        }
        return $shared ?? (Bootstrap::has(self::SHARED) ? self::legacy(Bootstrap::config(self::SHARED)) : 20);
    }

    // Preserve old numeric strings and clamping. Invalid shapes must not turn comments on.
    private static function legacy(mixed $value): int {
        return is_numeric($value) ? max(0, min(100, (int) $value)) : 0;
    }

    /** The overheard-conversation chance, 0 to 100. It never inherits RPG_COMMENTS_CHANCE. */
    public static function overheardPercent(): int {
        return self::legacy(Bootstrap::config(self::OVERHEARD) ?? 0);
    }

    // The sentinel and canonical-only aliases do not grant literal prompt permission.
    private static function enabled(mixed $types, string $event): bool {
        return is_array($types) && array_is_list($types) && in_array($event, $types, true);
    }

    // Whether an init may be granted party reactions: the server-wide party chance is above 0 and the event is enabled.
    public static function partyOffered(): bool {
        return self::partyRuntime() > 0 && self::enabled(Bootstrap::config('RPG_COMMENTS'), EventCommentCatalog::PARTY_CHANGED);
    }

    // The server-wide party chance: 0 when unset or malformed. A stored setting may arrive as a numeric string.
    private static function partyRuntime(): int {
        $value = Bootstrap::has(self::PARTY) ? Bootstrap::config(self::PARTY) : 0;
        if (is_string($value) && preg_match('/^(?:0|[1-9][0-9]?|100)$/D', $value)) {
            $value = (int) $value;
        }
        return is_int($value) && $value >= 0 && $value <= 100 ? $value : 0;
    }

    // Only the bound turn draws. Recheck the chosen row before using its loaded preferences.
    public static function allows(string $event, array $wire, array $npc): bool {
        if (!self::enabled(Bootstrap::config('RPG_COMMENTS'), $event)) {
            return false;
        }
        $kind = $wire['payload']['kind'] ?? '';
        if ($event === EventCommentCatalog::OVERHEARD) {
            $percent = $kind === 'overheard_reaction' ? self::overheardPercent() : 0;
            return $percent === 100 || ($percent > 0 && rand(1, 100) <= $percent);
        }
        $quest = $event === 'quest_updated' && $kind === 'quest_updated';
        $companion = $event === 'combat_end' && $kind === 'companion_combat_comment';
        $party = $event === EventCommentCatalog::PARTY_CHANGED && $kind === 'player_reaction';
        if (!$quest && !$companion && !$party) {
            return \shouldTriggerRPGComment($event);
        }
        if (($wire['protocol_version'] ?? null) !== 2 || ($wire['type'] ?? '') !== 'trigger'
            || (($wire['runtime_variant'] ?? '') !== 'flat'
                && ($quest ? !\Synth\Managers\QuestManager\VrQuestStage::admitsReactions($wire) : !VrPlayerEvents::admits($wire)))) {
            return false;
        }
        $bound = Bootstrap::config('SYNTH_EXTERNAL_REQUEST');
        if ($party) {
            // A party remark is always spoken by the server-picked offered NPC (EventCommentSpeaker::pickParty).
            $picked = Bootstrap::config('SYNTH_EVENT_COMMENT_SPEAKER');
            if (($bound['player_change']['kind'] ?? null) !== EventCommentCatalog::PARTY_CHANGED
                || ($picked['owner'] ?? null) !== $wire || !is_array($picked['identity'] ?? null)) {
                return false;
            }
            $field = self::PARTY;
        } elseif ($quest) {
            if (!isset($bound['quest_change'])) {
                return false;
            }
            if (isset($wire['payload']['candidates'])) {
                $picked = Bootstrap::config('SYNTH_EVENT_COMMENT_SPEAKER');
                if (($picked['owner'] ?? null) !== $wire || empty($picked['npc_id'])
                    || (int) $picked['npc_id'] !== (int) ($npc['id'] ?? 0)) {
                    return false;
                }
            }
            $field = self::QUEST;
        } else {
            if (($bound['player_change']['companion'] ?? false) !== true) {
                return false;
            }
            $field = self::COMPANION;
        }
        $profile = Bootstrap::config('SYNTH_CORE_CURRENT_PROFILE_DATA');
        $percent = self::percent($field, $profile['metadata'] ?? [], $npc);
        return $percent === 100 || ($percent > 0 && rand(1, 100) <= $percent);
    }
}
