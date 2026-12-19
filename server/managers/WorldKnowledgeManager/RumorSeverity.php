<?php

/**
 * Rumor severity for gameplay World Knowledge facts (CHIM 4's RumorSeverity, for Fallout 4): how far a death, a witnessed
 * crime, a cleared location, a notable kill, a group of deaths or a rumor of the day spreads and how long it is told,
 * from a score of the stored fact alone. No model call.
 *
 * - Score: the rule's base (death 2, murder 3, assault 2, other crime 1, downed 1, party 1, rumor 1, cleared 2, feat 2,
 *   group 2; a group of deaths adds EXTRA_DEATH for each death past the first), +2 when the subject is a registered NPC
 *   (core_npc; a rumor of the day, a cleared location or a notable kill about the player counts too), +1 for a follower,
 *   +1 when the place is a settlement or a city (location catalog tags; an unknown place adds nothing), +1 for 3 or more witnesses.
 *   A death and a witnessed murder score at least 6 (major), the place and region reach they always had.
 * - Severity: below 3 minor, 3 to 5 notable, 6 to 8 major, 9 and up legendary.
 * - Reach: minor stays with the witnesses; notable reaches the place after a game day; major the place after a day and
 *   the region after three (the reach every death had before); legendary the place and region after a day and every
 *   region after five.
 * - Lifetime: WORLDKNOWLEDGE_RUMOR_LIFETIME_<SEVERITY> game days (2, 7, 30, 90; 1 to 365). An expired fact is not told.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Throwable;

final class RumorSeverity
{
    public const LEVELS = ['minor', 'notable', 'major', 'legendary'];
    // The region tags synthWorldKnowledgeNormalizeRegionTags() can give, for a legendary rumor's last step.
    public const ALL_REGIONS = ['commonwealth', 'far_harbor', 'nuka_world'];
    private const BASE = ['death' => 2, 'murder' => 3, 'assault' => 2, 'crime' => 1, 'downed' => 1, 'party' => 1, 'rumor' => 1,
        'cleared' => 2, 'feat' => 2, 'group' => 2];
    /** Points a group-deaths rumor adds for each death past the first (CHIM 4's extra_death). */
    public const EXTRA_DEATH = 1;
    /** Levels a victim must stand above the player for a kill to count as a far stronger foe (the combat-over remark too). */
    public const HARD_KILL_LEVELS = 10;
    private const LIFETIME_DAYS = ['minor' => 2, 'notable' => 7, 'major' => 30, 'legendary' => 90];
    private const CROWD = 3;
    // The lowest score of a rule: a death and a witnessed murder keep the place and region reach they had before severity.
    private const FLOOR = ['death' => 6, 'murder' => 6];

    /** The score of one happening; $base is a key of BASE (a crime passes its kind when it is a murder or an assault). */
    public static function score(string $base, bool $profiled, bool $follower, bool $settlement, int $witnesses): int
    {
        return max(self::FLOOR[$base] ?? 0, (self::BASE[$base] ?? 1) + ($profiled ? 2 : 0) + ($follower ? 1 : 0)
            + ($settlement ? 1 : 0) + ($witnesses >= self::CROWD ? 1 : 0));
    }

    /** Whether a victim's display name marks a legendary enemy ("Legendary Deathclaw"); English names only. */
    public static function legendary(string $name): bool
    {
        return stripos($name, 'Legendary ') === 0;
    }

    public static function severity(int $score): string
    {
        return match (true) {
            $score >= 9 => 'legendary',
            $score >= 6 => 'major',
            $score >= 3 => 'notable',
            default => 'minor',
        };
    }

    /**
     * The stored rating of a score for a fact learned at $gamets in $place within $regions: its severity, score, spread
     * steps and expiry (null without a game time).
     *
     * @param list<string> $regions
     * @return array{severity: string, score: int, spread: list<array{after: int, tags: list<string>}>, expires: ?int}
     */
    public static function rate(int $score, int $gamets, string $place, array $regions): array
    {
        $severity = self::severity($score);
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $spread = [];
        if ($severity !== 'minor' && $place !== '') {
            $spread[] = ['after' => $gamets + $day, 'tags' => [$place]];
        }
        if ($severity === 'major' && $regions !== []) {
            $spread[] = ['after' => $gamets + 3 * $day, 'tags' => $regions];
        } elseif ($severity === 'legendary') {
            if ($regions !== []) {
                $spread[] = ['after' => $gamets + $day, 'tags' => $regions];
            }
            $spread[] = ['after' => $gamets + 5 * $day, 'tags' => array_values(array_diff(self::ALL_REGIONS, $regions))];
            $spread = array_values(array_filter($spread, static fn (array $step): bool => $step['tags'] !== []));
        }

        return ['severity' => $severity, 'score' => $score, 'spread' => $spread,
            'expires' => $gamets > 0 ? $gamets + self::lifetimeDays($severity) * $day : null];
    }

    /** How many game days a rumor of this severity is told (WORLDKNOWLEDGE_RUMOR_LIFETIME_<SEVERITY>, 1 to 365). */
    public static function lifetimeDays(string $severity): int
    {
        $default = self::LIFETIME_DAYS[$severity] ?? 7;
        try {
            $value = \Synth\Managers\ConfigManager\ConfigManager::shared()->effective('WORLDKNOWLEDGE_RUMOR_LIFETIME_' . strtoupper($severity));
        } catch (Throwable) {
            $value = null;
        }

        return max(1, min(365, is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default)));
    }
}
