<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Bootstrap;

/**
 * The waits and chances of game event comments as the Conversations settings set them. An unset or unusable value keeps
 * the built-in one from EventCommentSpeaker and EventCommentCatalog.
 */
final class EventCommentTuning
{
    /** Longest wait a rule may set, in seconds. */
    public const MAX_WAIT_SECONDS = 86400;

    /** Seconds between any two unprompted lines. */
    public static function gap(): int
    {
        return self::bounded('RPG_COMMENTS_MIN_GAP_SECONDS', 10, 600, EventCommentSpeaker::MIN_GAP_SECONDS);
    }

    /** Most unprompted lines in 10 minutes; 0 has no limit. */
    public static function maxPerTenMinutes(): int
    {
        return self::bounded('RPG_COMMENTS_MAX_PER_10_MINUTES', 0, 60, EventCommentSpeaker::MAX_PER_10_MINUTES);
    }

    /** Seconds before the same NPC comments on another event. */
    public static function npcWait(): int
    {
        return self::bounded('RPG_COMMENTS_NPC_WAIT_SECONDS', 0, 3600, EventCommentSpeaker::NPC_COOLDOWN_SECONDS);
    }

    /** Seconds before the same event is commented on again. */
    public static function cooldown(string $event): int
    {
        $default = EventCommentCatalog::row($event)['cooldown'];

        return $event === EventCommentCatalog::QUEST_UPDATED
            ? self::bounded('RPG_COMMENTS_QUEST_WAIT_SECONDS', 60, 3600, $default)
            : self::rules()[$event]['wait'] ?? $default;
    }

    /** The event's own chance, or null when it follows the shared one. */
    public static function chance(mixed $event): ?int
    {
        $name = EventCommentCatalog::canonical($event);

        return is_string($name) ? self::rules()[$name]['chance'] ?? null : null;
    }

    /** The longest event wait in force, so the history read reaches far enough back. */
    public static function longestWait(): int
    {
        return max(array_map(self::cooldown(...), array_keys(EventCommentCatalog::EVENTS)));
    }

    /**
     * The per-event rules in RPG_COMMENTS_RULES: {"level_up": {"chance": 50, "wait": 600}}, both parts optional.
     *
     * @return array<string, array{chance?: int, wait?: int}>
     * @throws \InvalidArgumentException With a message safe to show the client.
     */
    public static function parse(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }
        $rules = json_decode($text, true);
        if (!is_array($rules)) {
            throw new \InvalidArgumentException('Event comment rules must be JSON.');
        }
        foreach ($rules as $event => $rule) {
            if (!is_string($event) || !EventCommentCatalog::has($event) || !is_array($rule)
                || array_diff(array_keys($rule), ['chance', 'wait']) !== []) {
                throw new \InvalidArgumentException('Unknown event comment rule.');
            }
            if (isset($rule['chance']) && (!is_int($rule['chance']) || $rule['chance'] < 0 || $rule['chance'] > 100)) {
                throw new \InvalidArgumentException('Use 0 to 100 percent for an event comment chance.');
            }
            if (isset($rule['wait']) && (!is_int($rule['wait']) || $rule['wait'] < 0 || $rule['wait'] > self::MAX_WAIT_SECONDS)) {
                throw new \InvalidArgumentException('Use 0 to ' . self::MAX_WAIT_SECONDS . ' seconds for an event comment wait.');
            }
        }

        return $rules;
    }

    // The stored rules. A broken value falls back to the built-in waits and the shared chance.
    private static function rules(): array
    {
        $stored = Bootstrap::config('RPG_COMMENTS_RULES');
        try {
            return is_string($stored) ? self::parse($stored) : [];
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    private static function bounded(string $key, int $min, int $max, int $default): int
    {
        $value = Bootstrap::config($key);

        return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
    }
}
