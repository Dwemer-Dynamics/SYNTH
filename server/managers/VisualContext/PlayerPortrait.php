<?php

// Keep Player gallery choices separate from NPC looks and Player form edits.
declare(strict_types=1);

namespace Synth\Managers\VisualContext;

use Synth\Core\Entities\System\VisualContext;

final class PlayerPortrait {
    /** Only an explicit null clears a pin. Keep bigint capture IDs as decimal strings. */
    public static function validSelection(mixed $body): bool {
        if (!is_array($body) || count($body) !== 2 || !array_key_exists('selected', $body)
            || !is_string($body['revision'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $body['revision'])
            || ($body['selected'] !== null && (!is_string($body['selected'])
                || !preg_match('/\A[1-9][0-9]{0,18}\z/', $body['selected'])))) {
            return false;
        }
        return true;
    }

    /** A read has no selection. A write must carry the revision of the gallery the player saw. */
    public static function gallery(?array $selection): ?array {
        if ($selection === null) {
            return VisualContext::playerPortrait();
        }
        return VisualContext::playerPortrait($selection['revision'], $selection['selected']);
    }
}
