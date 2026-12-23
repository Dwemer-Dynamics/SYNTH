<?php

/**
 * Rumor severity table for gameplay World Knowledge facts: how far a death, witnessed crime, cleared location,
 * notable kill, group of deaths, or daily-scanned rumor travels and how long it is told, from configurable
 * thresholds, point weights, per-severity reach, spread days, and lifetimes.
 *
 * | Severity  | Reach (default)                               | Lifetime (default) |
 * |-----------|-----------------------------------------------|--------------------|
 * | minor     | witnesses only                                | 2 days             |
 * | notable   | + local settlement / place, subject's factions | 7 days            |
 * | major     | + wider region / neighbouring areas           | 30 days            |
 * | legendary | + all of the Commonwealth, Far Harbor & Nuka-World | 90 days, then lore |
 *
 * With legendary_lore on, a legendary rumor stays preserved as permanent lore after its rumor lifetime ends and is
 * never deleted by rumor retirement. Every number comes from global WORLDKNOWLEDGE_RUMOR* settings loaded once via
 * load() or WorldKnowledgeGameplaySettings::load(), while preserving exact Fallout 4 defaults when settings are unset.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Managers\ConfigManager\ConfigManager;
use Throwable;

final class RumorSeverity
{
    public const MINOR = 'minor';
    public const NOTABLE = 'notable';
    public const MAJOR = 'major';
    public const LEGENDARY = 'legendary';
    public const LEVELS = [self::MINOR, self::NOTABLE, self::MAJOR, self::LEGENDARY];
    public const SEVERITIES = self::LEVELS;

    // The region tags synthWorldKnowledgeNormalizeRegionTags() can give, for a legendary rumor's last step.
    public const ALL_REGIONS = ['commonwealth', 'far_harbor', 'nuka_world'];

    public const REACH_WITNESSES = 'witnesses';
    public const REACH_REGION = 'region';
    public const REACH_NEIGHBOURS = 'neighbours';
    public const REACH_COMMONWEALTH = 'commonwealth';
    public const REACHES = [
        self::REACH_WITNESSES,
        self::REACH_REGION,
        self::REACH_NEIGHBOURS,
        self::REACH_COMMONWEALTH,
    ];

    public const STEP_REGION = 'region';
    public const STEP_FACTION = 'faction';
    public const STEP_NEIGHBOUR = 'neighbours';
    public const STEP_COMMON = 'common';

    /** Points a group-deaths rumor adds for each death past the first (default). */
    public const EXTRA_DEATH = 1;
    /** Levels a victim must stand above the player for a kill to count as a far stronger foe. */
    public const HARD_KILL_LEVELS = 10;

    private const REACH_STEPS = [
        self::REACH_WITNESSES => [],
        self::REACH_REGION => [self::STEP_REGION, self::STEP_FACTION],
        self::REACH_NEIGHBOURS => [self::STEP_REGION, self::STEP_FACTION, self::STEP_NEIGHBOUR],
        self::REACH_COMMONWEALTH => [self::STEP_REGION, self::STEP_FACTION, self::STEP_NEIGHBOUR, self::STEP_COMMON],
    ];

    private const DEFAULT_LIFETIMES = [
        self::MINOR => 2,
        self::NOTABLE => 7,
        self::MAJOR => 30,
        self::LEGENDARY => 90,
    ];

    private const DEFAULT_REACHES = [
        self::MINOR => self::REACH_WITNESSES,
        self::NOTABLE => self::REACH_REGION,
        self::MAJOR => self::REACH_NEIGHBOURS,
        self::LEGENDARY => self::REACH_COMMONWEALTH,
    ];

    // Highest first so fromScore() checks legendary -> major -> notable.
    private const DEFAULT_THRESHOLDS = [
        self::LEGENDARY => 9,
        self::MAJOR => 6,
        self::NOTABLE => 3,
    ];

    private const DEFAULT_SPREAD_DAYS = [
        'region_days' => 1,
        'faction_days' => 2,
        'neighbour_days' => 3,
        'common_days' => 5,
    ];

    private const DEFAULT_POINTS = [
        'death' => 2,
        'murder' => 3,
        'crime' => 1,
        'assault' => 2,
        'fight' => 1,
        'follower' => 1,
        'famous' => 7,
        'profiled' => 2,
        'settlement' => 1,
        'witnessed' => 1,
        'crowd' => 1,
        'bounty' => 1,
        'big_bounty' => 2,
        'extra_death' => self::EXTRA_DEATH,
        'legendary_kill' => 6,
        'stronger_kill' => 3,
        'cleared' => 2,
        'feat' => 2,
        'group' => 2,
        'downed' => 1,
        'party' => 1,
        'rumor' => 1,
        'leader_change' => 7,
        'settlement_side' => 9,
    ];

    private const LIFETIME_KEYS = [
        self::MINOR => WorldKnowledgeGameplaySettings::KEY_RUMORS_LIFETIME_MINOR,
        self::NOTABLE => WorldKnowledgeGameplaySettings::KEY_RUMORS_LIFETIME_NOTABLE,
        self::MAJOR => WorldKnowledgeGameplaySettings::KEY_RUMORS_LIFETIME_MAJOR,
        self::LEGENDARY => WorldKnowledgeGameplaySettings::KEY_RUMORS_LIFETIME_LEGENDARY,
    ];

    private const REACH_KEYS = [
        self::MINOR => WorldKnowledgeGameplaySettings::KEY_RUMORS_REACH_MINOR,
        self::NOTABLE => WorldKnowledgeGameplaySettings::KEY_RUMORS_REACH_NOTABLE,
        self::MAJOR => WorldKnowledgeGameplaySettings::KEY_RUMORS_REACH_MAJOR,
        self::LEGENDARY => WorldKnowledgeGameplaySettings::KEY_RUMORS_REACH_LEGENDARY,
    ];

    private const THRESHOLD_KEYS = [
        self::LEGENDARY => WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_LEGENDARY,
        self::MAJOR => WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_MAJOR,
        self::NOTABLE => WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_NOTABLE,
    ];

    private const POINT_KEYS = [
        'death' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_DEATH,
        'murder' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_MURDER,
        'crime' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_CRIME,
        'assault' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_ASSAULT,
        'fight' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_FIGHT,
        'follower' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_FOLLOWER,
        'famous' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_FAMOUS,
        'profiled' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_PROFILED,
        'settlement' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_SETTLEMENT,
        'witnessed' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_WITNESSED,
        'crowd' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_CROWD,
        'bounty' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_BOUNTY,
        'big_bounty' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_BIG_BOUNTY,
        'extra_death' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_EXTRA_DEATH,
        'legendary_kill' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_LEGENDARY_KILL,
        'stronger_kill' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_STRONGER_KILL,
        'cleared' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_CLEARED,
        'feat' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_FEAT,
        'group' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_GROUP,
        'downed' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_DOWNED,
        'party' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_PARTY,
        'rumor' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_RUMOR,
        'leader_change' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_LEADER_CHANGE,
        'settlement_side' => WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_SETTLEMENT_SIDE,
    ];

    // The lowest score of a rule: a death and a witnessed murder keep the place and region reach they had before severity.
    private const FLOOR = ['death' => 6, 'murder' => 6];

    /**
     * @param array<string, int> $lifetimeDays Game days a rumor is told as news, by severity.
     * @param array<string, string> $reaches How far a rumor travels, by severity (REACHES).
     * @param array<string, int> $thresholds The lowest score of each severity above minor, highest first.
     * @param array<string, int> $points Score points by name (POINT_KEYS).
     * @param int $crowd Witnesses that make a crowd.
     * @param int $bounty Bounty caps that give the bounty points.
     * @param int $bigBounty Bounty caps that give the big bounty points instead.
     * @param bool $legendaryLore Whether a legendary rumor stays preserved as lore instead of retiring.
     * @param int $retireAfterDays Game days after expiry before deletion; 0 never.
     * @param array{region_days: int, faction_days: int, neighbour_days: int, common_days: int} $spreadDays
     */
    public function __construct(
        public readonly array $lifetimeDays,
        public readonly array $reaches,
        public readonly array $thresholds,
        public readonly array $points,
        public readonly int $crowd = 3,
        public readonly int $bounty = 40,
        public readonly int $bigBounty = 1000,
        public readonly bool $legendaryLore = true,
        public readonly int $retireAfterDays = 0,
        public readonly array $spreadDays = self::DEFAULT_SPREAD_DAYS,
    ) {
    }

    /**
     * Loads the severity table from global ConfigManager settings in one batch; falls back cleanly to defaults when
     * settings cannot be read.
     */
    public static function load(?ConfigManager $config = null): self
    {
        $resolved = $config;
        if ($resolved === null) {
            try {
                $resolved = ConfigManager::shared();
            } catch (Throwable) {
                $resolved = null;
            }
        }
        $values = [];
        if ($resolved !== null) {
            $keys = [
                ...array_values(self::LIFETIME_KEYS),
                ...array_values(self::REACH_KEYS),
                ...array_values(self::THRESHOLD_KEYS),
                ...array_values(self::POINT_KEYS),
                WorldKnowledgeGameplaySettings::KEY_RUMORS_CROWD_SIZE,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_BOUNTY,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_BIG_BOUNTY,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_LEGENDARY_LORE,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_RETIRE_AFTER_DAYS,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_REGION_DAYS,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_FACTION_DAYS,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_NEIGHBOUR_DAYS,
                WorldKnowledgeGameplaySettings::KEY_RUMORS_COMMON_DAYS,
            ];
            try {
                $values = $resolved->getMany(ConfigManager::EDITABLE_SCOPE, $keys);
            } catch (Throwable) {
                $values = [];
            }
        }

        return self::fromValues($values);
    }

    /**
     * Builds the severity table directly from a raw key-value map with strict clamping and ordering guarantees.
     *
     * @param array<string, mixed> $values
     */
    public static function fromValues(array $values = []): self
    {
        $lifetimes = [];
        foreach (self::LIFETIME_KEYS as $level => $key) {
            $lifetimes[$level] = WorldKnowledgeGameplaySettings::clampInt($values[$key] ?? null, self::DEFAULT_LIFETIMES[$level], 1, 365);
        }

        $reaches = [];
        foreach (self::REACH_KEYS as $level => $key) {
            $raw = is_string($values[$key] ?? null) ? strtolower(trim($values[$key])) : '';
            $reaches[$level] = in_array($raw, self::REACHES, true) ? $raw : self::DEFAULT_REACHES[$level];
        }

        $notable = WorldKnowledgeGameplaySettings::clampInt($values[self::THRESHOLD_KEYS[self::NOTABLE]] ?? null, self::DEFAULT_THRESHOLDS[self::NOTABLE], 1, 50);
        $major = WorldKnowledgeGameplaySettings::clampInt($values[self::THRESHOLD_KEYS[self::MAJOR]] ?? null, self::DEFAULT_THRESHOLDS[self::MAJOR], 1, 50);
        $legendary = WorldKnowledgeGameplaySettings::clampInt($values[self::THRESHOLD_KEYS[self::LEGENDARY]] ?? null, self::DEFAULT_THRESHOLDS[self::LEGENDARY], 1, 50);
        if (!($notable < $major && $major < $legendary)) {
            $notable = self::DEFAULT_THRESHOLDS[self::NOTABLE];
            $major = self::DEFAULT_THRESHOLDS[self::MAJOR];
            $legendary = self::DEFAULT_THRESHOLDS[self::LEGENDARY];
        }
        $thresholds = [
            self::LEGENDARY => $legendary,
            self::MAJOR => $major,
            self::NOTABLE => $notable,
        ];

        $points = [];
        foreach (self::POINT_KEYS as $name => $key) {
            $points[$name] = WorldKnowledgeGameplaySettings::clampInt($values[$key] ?? null, self::DEFAULT_POINTS[$name], 0, 20);
        }

        $crowd = WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_CROWD_SIZE] ?? null, 3, 2, 50);
        $bounty = WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_BOUNTY] ?? null, 40, 1, 100000);
        $bigBounty = WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_BIG_BOUNTY] ?? null, 1000, 1, 100000);
        if ($bounty >= $bigBounty) {
            $bounty = 40;
            $bigBounty = 1000;
        }

        $legendaryLore = WorldKnowledgeGameplaySettings::boolValue($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_LEGENDARY_LORE] ?? null, true);
        $retireAfterDays = WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_RETIRE_AFTER_DAYS] ?? null, 0, 0, 365);

        $spreadDays = [
            'region_days' => WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_REGION_DAYS] ?? null, 1, 0, 30),
            'faction_days' => WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_FACTION_DAYS] ?? null, 2, 0, 30),
            'neighbour_days' => WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_NEIGHBOUR_DAYS] ?? null, 3, 0, 60),
            'common_days' => WorldKnowledgeGameplaySettings::clampInt($values[WorldKnowledgeGameplaySettings::KEY_RUMORS_COMMON_DAYS] ?? null, 5, 0, 90),
        ];

        return new self($lifetimes, $reaches, $thresholds, $points, $crowd, $bounty, $bigBounty, $legendaryLore, $retireAfterDays, $spreadDays);
    }

    /**
     * Tells whether a value is one of the severities.
     */
    public static function isSeverity(mixed $value): bool
    {
        return in_array($value, self::SEVERITIES, true);
    }

    /**
     * Returns the severity of a score using this table's thresholds.
     */
    public function fromScore(int $score): string
    {
        foreach ($this->thresholds as $severity => $lowest) {
            if ($score >= $lowest) {
                return $severity;
            }
        }

        return self::MINOR;
    }

    /**
     * Returns the score points of one key in POINT_KEYS.
     */
    public function points(string $name): int
    {
        return $this->points[$name] ?? 0;
    }

    /**
     * Returns the game days a rumor of this severity is told as news.
     */
    public function lifetime(string $severity): int
    {
        return $this->lifetimeDays[$severity] ?? $this->lifetimeDays[self::MINOR] ?? 2;
    }

    /**
     * Returns the configured reach of one severity.
     */
    public function reach(string $severity): string
    {
        return $this->reaches[$severity] ?? self::DEFAULT_REACHES[$severity] ?? self::REACH_WITNESSES;
    }

    /**
     * Returns the game time a rumor of this severity, heard from $gamets on, stops being told.
     */
    public function expires(int $gamets, string $severity): int
    {
        return $gamets + $this->lifetime($severity) * GameplayKnowledge::GAMETS_PER_DAY;
    }

    /**
     * Returns the steps of a full spread plan a severity's reach allows; witnesses keeps a rumor with its witnesses.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function capPlan(array $plan, string $severity): array
    {
        return array_intersect_key($plan, array_flip(self::REACH_STEPS[$this->reach($severity)] ?? []));
    }

    /**
     * Returns the points a happening's witnesses give: some for being seen, more for a crowd.
     */
    public function witnessPoints(int $witnesses): int
    {
        return ($witnesses >= 1 ? $this->points('witnessed') : 0) + ($witnesses >= $this->crowd ? $this->points('crowd') : 0);
    }

    /**
     * Returns the points a crime's bounty gives.
     */
    public function bountyPoints(?int $bountyDelta): int
    {
        return match (true) {
            $bountyDelta === null => 0,
            $bountyDelta >= $this->bigBounty => $this->points('big_bounty'),
            $bountyDelta >= $this->bounty => $this->points('bounty'),
            default => 0,
        };
    }

    /**
     * Builds the ordered spread steps for a given severity, game time, place, and regions using this table's
     * configured reach and spread days. $factions are the subject's, told after faction_days (0: never).
     *
     * @param list<string> $regions
     * @param list<string> $factions
     * @param array{region_days?: int, faction_days?: int, neighbour_days?: int, common_days?: int}|null $rumorDays
     * @return list<array{after: int, tags: list<string>}>
     */
    public function spreadFor(string $severity, int $gamets, string $place, array $regions, ?array $rumorDays = null,
        array $factions = []): array
    {
        $reach = $this->reach($severity);
        if ($reach === self::REACH_WITNESSES) {
            return [];
        }
        $days = array_merge($this->spreadDays, $rumorDays ?? []);
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $regionDelay = max(0, (int) $days['region_days']) * $day;
        $neighbourDelay = max(0, (int) $days['neighbour_days']) * $day;
        $commonDays = max(0, (int) $days['common_days']);

        $spread = [];
        if ($place !== '') {
            $spread[] = ['after' => $gamets + $regionDelay, 'tags' => [$place]];
        }
        $factionDays = max(0, (int) $days['faction_days']);
        if ($factions !== [] && $factionDays > 0) {
            $spread[] = ['after' => $gamets + $factionDays * $day, 'tags' => array_values(array_unique($factions))];
        }
        if ($reach === self::REACH_NEIGHBOURS && $regions !== []) {
            $spread[] = ['after' => $gamets + $neighbourDelay, 'tags' => array_values(array_unique($regions))];
        } elseif ($reach === self::REACH_COMMONWEALTH) {
            if ($regions !== []) {
                $spread[] = ['after' => $gamets + $regionDelay, 'tags' => array_values(array_unique($regions))];
            }
            if ($commonDays > 0) {
                $otherRegions = array_values(array_diff(self::ALL_REGIONS, $regions));
                if ($otherRegions !== []) {
                    $spread[] = ['after' => $gamets + $commonDays * $day, 'tags' => $otherRegions];
                }
            }
        }

        return array_values(array_filter($spread, static fn (array $step): bool => $step['tags'] !== []));
    }

    /**
     * Builds a stored rating for an explicit severity (used by the rumor judge and daily scanner).
     *
     * @param list<string> $regions
     * @param array{region_days?: int, faction_days?: int, neighbour_days?: int, common_days?: int}|null $rumorDays
     * @return array{severity: string, score: int, spread: list<array{after: int, tags: list<string>}>, expires: ?int}
     */
    public function rateSeverity(string $severity, int $score, int $gamets, string $place, array $regions, ?array $rumorDays = null,
        array $factions = []): array
    {
        $resolved = self::isSeverity($severity) ? $severity : self::MINOR;

        return [
            'severity' => $resolved,
            'score' => $score,
            'spread' => $this->spreadFor($resolved, $gamets, $place, $regions, $rumorDays, $factions),
            'expires' => $gamets > 0 ? $this->expires($gamets, $resolved) : null,
        ];
    }

    /**
     * The score of one happening; $base is a key of POINT_KEYS (preserving exact Fallout 4 defaults when unset).
     * $famous: a faction leader or public figure is involved (RumorSubject). Nobody saw a scanned rumor, so only a crowd counts there.
     */
    public static function score(string $base, bool $profiled, bool $follower, bool $settlement, int $witnesses, ?self $table = null,
        bool $famous = false): int
    {
        $resolved = $table ?? self::load();
        $basePoints = array_key_exists($base, $resolved->points) ? $resolved->points[$base] : 1;

        return max(
            self::FLOOR[$base] ?? 0,
            $basePoints
                + ($profiled ? $resolved->points('profiled') : 0)
                + ($follower ? $resolved->points('follower') : 0)
                + ($settlement ? $resolved->points('settlement') : 0)
                + ($famous ? $resolved->points('famous') : 0)
                + $resolved->witnessPoints($witnesses)
                - ($base === 'rumor' && $witnesses >= 1 ? $resolved->points('witnessed') : 0)
        );
    }

    /** Whether a victim's display name marks a legendary enemy ("Legendary Deathclaw"); English names only. */
    public static function legendary(string $name): bool
    {
        return stripos($name, 'Legendary ') === 0;
    }

    /** Returns the severity of a score using the active or supplied severity table. */
    public static function severity(int $score, ?self $table = null): string
    {
        return ($table ?? self::load())->fromScore($score);
    }

    /**
     * The stored rating of a score for a fact learned at $gamets in $place within $regions: its severity, score, spread
     * steps and expiry (null without a game time).
     *
     * @param list<string> $regions
     * @param array{region_days?: int, faction_days?: int, neighbour_days?: int, common_days?: int}|null $rumorDays
     * @return array{severity: string, score: int, spread: list<array{after: int, tags: list<string>}>, expires: ?int}
     */
    public static function rate(int $score, int $gamets, string $place, array $regions, ?self $table = null, ?array $rumorDays = null,
        array $factions = []): array
    {
        $resolved = $table ?? self::load();

        return $resolved->rateSeverity($resolved->fromScore($score), $score, $gamets, $place, $regions, $rumorDays, $factions);
    }

    /** How many game days a rumor of this severity is told (WORLDKNOWLEDGE_RUMOR_LIFETIME_<SEVERITY>, 1 to 365). */
    public static function lifetimeDays(string $severity, ?self $table = null): int
    {
        return ($table ?? self::load())->lifetime($severity);
    }
}
