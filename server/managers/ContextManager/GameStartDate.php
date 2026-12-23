<?php

// The date game time counts from (Game Start Date), for the dates in prompts, diaries, memories and the adventure journal.

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Managers\ConfigManager\ConfigManager;

final class GameStartDate
{
    public const STOCK = '2287-10-23';

    /** @var array{0: int, 1: mixed}|null when the setting was last read, and its value */
    private static ?array $read = null;

    /** 'YYYY-MM-DD HH:MM:SS': the player's own start date when it is another valid date, else the Fallout 4 start. */
    public static function value(): string
    {
        $value = \Synth\Bootstrap::config('GAME_START_DATE');
        if ($value === null) {
            // Outside a turn the setting is not bound; one read a second is enough for a page of converted rows.
            if (self::$read === null || self::$read[0] !== time()) {
                try {
                    self::$read = [time(), ConfigManager::shared()->effective('GAME_START_DATE')];
                } catch (\Throwable) {
                    self::$read = [time(), null];
                }
            }
            $value = self::$read[1];
        }

        return self::valid($value) && $value !== self::STOCK ? $value . ' 00:00:00'
            : (string) (\Synth\Bootstrap::config('fallout_start_date') ?? self::STOCK . ' 00:00:00');
    }

    /** Whether dates the database worked out from the stock start must be worked out again. */
    public static function changed(): bool
    {
        return self::value() !== self::STOCK . ' 00:00:00';
    }

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $date) === 1
            && (int) $date[1] >= 1000 && checkdate((int) $date[2], (int) $date[3], (int) $date[1]);
    }
}
