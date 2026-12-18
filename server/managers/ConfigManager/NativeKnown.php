<?php
// Read the loaded playthrough and its placed NPCs for the flat Settings picker.

declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\ActorIdentity;
use Synth\Core\Entities\System\Automation;

/** Compare a parsed Known request against two independently committed snapshots. */
final class NativeKnown {
    /** Refuse a changed load or page before sending any placement to the menu. */
    public static function read(array $input): array {
        $detail = $input['type'] === 'settings.known.detail.v1';
        if ($detail ? $input['request_id'] <= $input['page_request_id'] || !isset($input['pick'])
            : $input['type'] !== 'settings.known.page.v1' || $input['request_id'] !== $input['page_request_id']
                || array_key_exists('pick', $input)) {
            throw new \InvalidArgumentException();
        }

        $read = static function (string $save, int $player, string $history, ?string $anchor) use ($input, $detail): array {
            $page = ActorIdentity::knownPage($save, $player, $input['query'], $input['offset'], 6);
            // Include hidden witnesses and the entire ordered page, even when there are no visible rows.
            $digest = hash('sha256', json_encode([
                'settings.known.page.v1', $input['session_id'], $save, $input['generation'],
                $input['context_request_id'], $input['context_sequence'], (string) $player, $history, $anchor,
                $input['opening'], $input['page_request_id'], $input['query'], $input['offset'],
                $page['total'], $page['rows'],
            ], JSON_THROW_ON_ERROR));
            $items = [];
            foreach ($page['rows'] as $row) {
                $pick = hash('sha256', json_encode([$digest, $row], JSON_THROW_ON_ERROR));
                if ($detail && $pick !== $input['pick']) {
                    continue;
                }
                if ($detail && ActorIdentity::knownDetail($save, $player, $row) !== $row) {
                    throw new \DomainException();
                }
                $items[] = ['pick' => $pick, 'name' => $row['name'],
                    'plugin' => $row['origin_plugin'], 'local' => $row['local_id']];
            }
            if ($detail && count($items) !== 1) {
                throw new \DomainException();
            }

            return [$digest, $detail ? ['item' => $items[0]] : ['total' => $page['total'], 'items' => $items]];
        };

        $first = Automation::knownSnapshot($input, $read);
        if (Automation::knownSnapshot($input, $read) !== $first) {
            throw new \DomainException();
        }
        unset($input['pick']);

        return $input + $first[1];
    }
}
