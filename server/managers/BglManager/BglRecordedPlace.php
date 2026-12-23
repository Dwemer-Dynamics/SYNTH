<?php

// Detached Background Life read for an already admitted native opening. No transport or page fields.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglHistory;
use Synth\Managers\LocationManager\LocationVicinity;

final class BglRecordedPlace {
    // Issue only for a trusted roster selection. Recompute against the same opening on detail reads.
    // The digest binds evidence and is never a substitute for native admission.
    public static function selection(array $input, array $row): string {
        return hash('sha256', json_encode(['recorded-place-v1', $input['playthrough_id'], $input['session_id'],
            $input['generation'], $input['context_request_id'], $input['context_sequence'], $input['opening'],
            $row['player_identity_id'], $row['event_sha256'], $row['history_event_id'], $row['id'], $row['revision'],
            $row['npc_form_id'], $row['npc_plugin'], $row['snapshot_actor_identity_id']], JSON_THROW_ON_ERROR));
    }

    // Accept only a direct player visit in this receipt. Neither a prior save nor discovery can reveal a place.
    // Keep the catalog lookup and enabled-world check in the same read-only transaction as the grant.
    public static function read(array $input, string $form, string $selection): ?string {
        if (!is_int($input['opening'] ?? null) || $input['opening'] < 1) {
            return null;
        }
        try {
            $result = BglHistory::nativePage($input, static function () use ($input, $form, $selection): array {
                $row = BglHistory::recordedVisit($input, $form);
                if (!$row || !hash_equals(self::selection($input, $row), $selection)
                    || !preg_match('/^0x[0-9A-F]{8}$/D', $row['form'] ?? '') || strlen($row['plugin']) > 255
                    || !preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#D', $row['plugin'])) {
                    return [];
                }
                $ref = LocationVicinity::localRef(['form_id' => $row['form'], 'origin_plugin' => $row['plugin']]);
                $place = $ref === null ? null : BglHistory::recordedCatalogPlace(...$ref);
                if (!$place || !in_array((int) $place['world'], array_column(BglMap::maps(recordedPlace: true), 'worldspace_id'), true)) {
                    return [];
                }
                $name = trim((string) $place['name']);

                return $name === '' || preg_match('/\p{C}/u', $name) ? [] : [mb_strcut($name, 0, 192, 'UTF-8')];
            });
        } catch (\DomainException) {
            return null;
        }

        return $result[0] ?? null;
    }
}
