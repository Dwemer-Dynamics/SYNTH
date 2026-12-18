<?php

/** Preview one stored daily window without authorizing or applying a change. */

declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

final class RoutineHoursProposal {
    /**
     * The caller supplies a verified load, placed identity and complete stored slots for this form.
     * Only the two proposed hours come from the reviewer. Refuse ambiguous or unchanged requests.
     */
    public static function review(array $context, array $owner, array $slots, int $id, array $hours): ?array {
        $from = $hours['from_hour'] ?? null;
        $to = $hours['to_hour'] ?? null;
        if (count($hours) !== 2 || !is_int($from) || !is_int($to) || $from < 0 || $from > 23
            || $to < 0 || $to > 23 || $from === $to || $id < 1 || !self::eligible($context, $owner)
            || !array_is_list($slots) || count($slots) > 2) {
            return null;
        }

        $start = $from * 60;
        $end = $to * 60;
        $target = null;
        $seen = [];
        foreach ($slots as $row) {
            if (!is_array($row) || !self::ownedSlot($row, $owner) || isset($seen[$row['activity']])) {
                return null;
            }
            $seen[$row['activity']] = true;
            // Rank is global. Even an unsent sibling can conflict with a revised window.
            if ($row['id'] === $id) {
                if ($target !== null || $row['rank'] > NpcSchedules::MAX_ENTRIES
                    || ($row['start_minute'] === $start && $row['end_minute'] === $end)) {
                    return null;
                }
                $target = $row;
            } elseif (NpcSchedules::overlaps($start, $end, $row['start_minute'], $row['end_minute'])) {
                return null;
            }
        }
        if ($target === null) {
            return null;
        }

        return [
            'id' => $id,
            'revision' => $target['revision'],
            'who' => [
                'playthrough_id' => $owner['playthrough_id'], 'actor' => $owner['actor'],
                'npc_form_id' => $target['npc_form_id'], 'npc_plugin' => $target['npc_plugin'],
            ],
            'what' => ['activity' => $target['activity'], 'place' => $target['place']],
            'when' => [
                'daily' => true,
                'current' => NpcSchedules::window($target['start_minute'], $target['end_minute']),
                'proposed' => NpcSchedules::window($start, $end),
            ],
            'warning' => 'Changing these hours may cause another attempt on the same game day.',
        ];
    }

    /** Require a saved flat context and an independently resolved non-player identity. */
    private static function eligible(array $context, array $owner): bool {
        $caps = $context['capabilities'] ?? null;

        return ($context['runtime_variant'] ?? null) === 'flat' && is_array($caps) && array_is_list($caps)
            && in_array(NpcSchedules::CAPABILITY, $caps, true)
            && self::positive($context['history_event_id'] ?? null)
            && self::positive($context['player_identity_id'] ?? null)
            && self::positive($owner['actor'] ?? null) && $owner['actor'] !== $context['player_identity_id']
            && is_string($context['playthrough_id'] ?? null) && trim($context['playthrough_id']) !== ''
            && ($owner['playthrough_id'] ?? null) === $context['playthrough_id']
            && self::record($owner['npc_form_id'] ?? null, $owner['npc_plugin'] ?? null);
    }

    /** Check both ownership keys and retain the stored location, including optional sleeping places. */
    private static function ownedSlot(array $row, array $owner): bool {
        $start = $row['start_minute'] ?? null;
        $end = $row['end_minute'] ?? null;
        if (!self::positive($row['id'] ?? null) || !self::positive($row['revision'] ?? null)
            || !self::positive($row['rank'] ?? null) || ($row['playthrough_id'] ?? null) !== $owner['playthrough_id']
            || ($row['actor'] ?? null) !== $owner['actor'] || ($row['npc_form_id'] ?? null) !== $owner['npc_form_id']
            || !is_string($row['npc_plugin'] ?? null) || strcasecmp($row['npc_plugin'], $owner['npc_plugin']) !== 0
            || !in_array($row['activity'] ?? null, ['sleep', 'work'], true) || !array_key_exists('place', $row)
            || !is_int($start) || !is_int($end) || $start < 0 || $end < 0 || $start >= 1440 || $end >= 1440
            || $start === $end) {
            return false;
        }

        $place = $row['place'];
        if ($place === null) {
            return $row['activity'] === 'sleep';
        }

        return is_array($place) && count($place) === 3 && is_string($place['name'] ?? null) && trim($place['name']) !== ''
            && self::record($place['location_form_id'] ?? null, $place['location_plugin'] ?? null);
    }

    /** Use normalized integer identifiers so alternate spellings cannot bypass player exclusion. */
    private static function positive(mixed $value): bool {
        return is_int($value) && $value > 0;
    }

    /** Exclude null, player and transient references and require a plugin filename. */
    private static function record(mixed $form, mixed $plugin): bool {
        return is_string($form) && preg_match('/^0x(?!FF)[0-9A-F]{8}$/D', $form) === 1
            && !in_array($form, ['0x00000000', '0x00000014'], true)
            && is_string($plugin) && preg_match('#^[^/\\\\\x00-\x1f]+\.(esm|esp|esl)$#Di', $plugin) === 1;
    }
}
