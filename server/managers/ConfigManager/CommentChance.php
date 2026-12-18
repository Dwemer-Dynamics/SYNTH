<?php

// Optional server-wide percentages. A missing row leaves the configured fallback in place.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

final class CommentChance {
    public const SHARED = 'RPG_COMMENTS_CHANCE';
    public const LABELS = [
        self::SHARED => 'Chance for enabled event comments without a more specific chance.',
        'RPG_COMMENTS_COMPANION_CHANCE' => 'Chance for enabled companion comments after combat.',
        'RPG_COMMENTS_QUEST_CHANCE' => 'Chance for enabled quest update comments.',
    ];

    // Old shared settings accept numeric strings. New family rows must be canonical integers.
    // A malformed row must never become a positive percentage through a partial cast.
    public static function stored(string $key, string $raw): int {
        if ($key === self::SHARED) {
            return is_numeric($raw) ? max(0, min(100, (int) $raw)) : 0;
        }
        return preg_match('/^(?:0|[1-9][0-9]?|100)$/D', $raw) ? (int) $raw : 0;
    }
}
