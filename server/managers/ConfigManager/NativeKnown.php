<?php
// Read the loaded playthrough and its placed NPCs for the flat Settings picker.

declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\ActorIdentity;
use Synth\Core\Entities\System\Automation;
use Synth\Managers\CharacterManager\ChatPortrait;

/** Compare a parsed Known request against two independently committed snapshots. */
final class NativeKnown {
    /** Refuse a changed load or page before sending any placement to the menu. */
    public static function read(array $input): array {
        $cards = in_array($input['type'], ['settings.known.page.v3', 'settings.known.detail.v3'], true);
        $v2 = $cards || in_array($input['type'], ['settings.known.page.v2', 'settings.known.detail.v2'], true);
        $detail = in_array($input['type'], ['settings.known.detail.v1', 'settings.known.detail.v2',
            'settings.known.detail.v3'], true);
        $pageType = $cards ? 'settings.known.page.v3' : ($v2 ? 'settings.known.page.v2' : 'settings.known.page.v1');
        if (array_key_exists('profile', $input) !== $v2 || ($detail
            ? $input['request_id'] <= $input['page_request_id'] || !isset($input['pick'])
            : $input['type'] !== $pageType || $input['request_id'] !== $input['page_request_id']
                || array_key_exists('pick', $input))) {
            throw new \InvalidArgumentException();
        }

        $read = static function (string $save, int $player, string $history, ?string $anchor)
            use ($input, $detail, $v2, $cards, $pageType): array {
            $page = $v2
                ? ActorIdentity::assignedPage($save, $player, $input['query'], $input['offset'], $cards ? 16 : 6,
                    $input['profile'], $cards)
                : ActorIdentity::knownPage($save, $player, $input['query'], $input['offset'], 6);
            // Include hidden witnesses and the entire ordered page, even when there are no visible rows.
            $witness = [
                $pageType, $input['session_id'], $save, $input['generation'],
                $input['context_request_id'], $input['context_sequence'], (string) $player, $history, $anchor,
                $input['opening'], $input['page_request_id'], $input['query'], $input['offset'],
                $page['total'], $page['rows'],
            ];
            $extra = [];
            if ($v2) {
                // Bind even the withheld choices on byte overflow. Never broaden a selected read to All.
                $overflow = $page['overflow'] || strlen(json_encode($page['choices'], JSON_THROW_ON_ERROR
                    | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS)) > 16384;
                if ($overflow && $input['profile'] !== null) {
                    throw new \DomainException();
                }
                $witness[] = [$input['profile'], $page['choices'], $overflow];
                $extra = ['choices' => $overflow ? [] : $page['choices'], 'overflow' => $overflow];
            }
            $digest = hash('sha256', json_encode($witness, JSON_THROW_ON_ERROR));
            $items = [];
            foreach ($page['rows'] as $row) {
                $pick = hash('sha256', json_encode([$digest, $row], JSON_THROW_ON_ERROR));
                if ($detail && $pick !== $input['pick']) {
                    continue;
                }
                if ($detail) {
                    $current = $v2
                        ? ActorIdentity::assignedDetail($save, $player, $row, $input['profile'], $cards)
                        : ActorIdentity::knownDetail($save, $player, $row);
                    if ($current !== $row) {
                        throw new \DomainException();
                    }
                }
                $item = ['pick' => $pick, 'name' => $row['name'],
                    'plugin' => $row['origin_plugin'], 'local' => $row['local_id']];
                if ($cards && !$detail) {
                    // Cut the stored occupation to 128 bytes on a character boundary. The thumbnail is drawn after both snapshots.
                    $role = trim(preg_replace('/\p{Cc}+/u', ' ', (string) $row['role']) ?? '', ' ');
                    $item += ['role' => trim(mb_strcut($role, 0, 128, 'UTF-8'), ' '),
                        'profile' => $row['assigned_id'] > 0 ? $row['assigned_id'] : null,
                        'favourite' => $row['favourite'], 'locked' => $row['locked'],
                        'portrait' => [$row['picture'], $row['media']]];
                }
                $items[] = $item;
            }
            if ($detail && count($items) !== 1) {
                throw new \DomainException();
            }

            return [$digest, $detail ? ['item' => $items[0]] : ['total' => $page['total'], 'items' => $items] + $extra];
        };

        $first = Automation::knownSnapshot($input, $read);
        if (Automation::knownSnapshot($input, $read) !== $first) {
            throw new \DomainException();
        }
        unset($input['pick']);
        if ($cards && !$detail) {
            foreach ($first[1]['items'] as &$item) {
                [$picture, $media] = $item['portrait'];
                // A portrait that cannot be read leaves the card without one rather than failing the page.
                try {
                    $jpeg = $picture === null && $media === null ? null : ChatPortrait::thumbnail($picture, $media);
                } catch (\Throwable) {
                    $jpeg = null;
                }
                $item['portrait'] = $jpeg === null ? null : base64_encode($jpeg);
            }
            unset($item);
        }

        return $input + $first[1];
    }
}
