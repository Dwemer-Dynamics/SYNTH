<?php

/**
 * Reads the Gameplay World Knowledge settings (WORLDKNOWLEDGE_*) once per worker run, and per-NPC/profile switches
 * as needed.
 *
 * The rumor severity table (lifetimes, reach, spread days, score thresholds and point weights) is loaded alongside
 * them as $severity. Global world rules come from general settings; whether an NPC learns from play and whether others
 * learn about it can be overridden per profile or per NPC and cached per run.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Managers\ConfigManager\ConfigManager;
use Throwable;

final class WorldKnowledgeGameplaySettings
{
    public const KEY_ENABLED = 'WORLDKNOWLEDGE_GAMEPLAY';
    public const KEY_SHADOW = 'WORLDKNOWLEDGE_GAMEPLAY_SHADOW';
    public const KEY_UPDATES_ENABLED = 'WORLDKNOWLEDGE_UPDATES_ENABLED';
    public const KEY_UPDATES_SHADOW = 'WORLDKNOWLEDGE_UPDATES_SHADOW';
    public const KEY_FORCE_LOCATION = 'LOCATION_WORLDKNOWLEDGE';
    public const KEY_FORCE_RACE = 'RACE_WORLDKNOWLEDGE';

    public const KEY_NPC_LEARNS = 'WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS';
    public const KEY_NPC_TRACKED = 'WORLDKNOWLEDGE_GAMEPLAY_NPC_TRACKED';

    public const KEY_KNOWS_ENABLED = 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_ENABLED';
    public const KEY_KNOWS_TALK_DAYS = 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS';
    public const KEY_KNOWS_PARTY_DAYS = 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_PARTY_DAYS';
    public const KEY_KNOWS_RELATIONSHIP_AFFINITY = 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_RELATIONSHIP_AFFINITY';
    public const KEY_KNOWS_BGL_COUNTS = 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_BGL_COUNTS';
    public const KEY_KNOWS_MAX_NAMES = 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_MAX_NAMES';

    public const KEY_FACTS_DEATHS = 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_DEATHS';
    public const KEY_FACTS_MURDER = 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_MURDER';
    public const KEY_FACTS_ASSAULT = 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_ASSAULT';
    public const KEY_FACTS_THEFT = 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_THEFT';
    public const KEY_FACTS_PICKPOCKET = 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_PICKPOCKET';
    public const KEY_FACTS_PLACE_ARTICLES = 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_PLACE_ARTICLES';
    public const KEY_FACTS_MAX_PER_DAY = 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_MAX_PER_DAY';

    public const KEY_RUMORS_ENABLED = 'WORLDKNOWLEDGE_RUMORS_ENABLED';
    public const KEY_RUMORS_REGION_DAYS = 'WORLDKNOWLEDGE_RUMORS_REGION_DAYS';
    public const KEY_RUMORS_FACTION_DAYS = 'WORLDKNOWLEDGE_RUMORS_FACTION_DAYS';
    public const KEY_RUMORS_NEIGHBOUR_DAYS = 'WORLDKNOWLEDGE_RUMORS_NEIGHBOUR_DAYS';
    public const KEY_RUMORS_COMMON_DAYS = 'WORLDKNOWLEDGE_RUMORS_COMMON_DAYS';
    public const KEY_RUMORS_IN_PROMPT = 'WORLDKNOWLEDGE_RUMORS_IN_PROMPT';
    public const KEY_RUMORS_MAX_AGE_DAYS = 'WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS';
    public const KEY_RUMORS_JUDGE = 'WORLDKNOWLEDGE_RUMOR_JUDGE';
    public const KEY_RUMORS_LEGENDARY_LORE = 'WORLDKNOWLEDGE_RUMORS_LEGENDARY_LORE';
    public const KEY_RUMORS_RETIRE_AFTER_DAYS = 'WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS';

    public const KEY_RUMORS_LIFETIME_MINOR = 'WORLDKNOWLEDGE_RUMOR_LIFETIME_MINOR';
    public const KEY_RUMORS_LIFETIME_NOTABLE = 'WORLDKNOWLEDGE_RUMOR_LIFETIME_NOTABLE';
    public const KEY_RUMORS_LIFETIME_MAJOR = 'WORLDKNOWLEDGE_RUMOR_LIFETIME_MAJOR';
    public const KEY_RUMORS_LIFETIME_LEGENDARY = 'WORLDKNOWLEDGE_RUMOR_LIFETIME_LEGENDARY';

    public const KEY_RUMORS_REACH_MINOR = 'WORLDKNOWLEDGE_RUMORS_REACH_MINOR';
    public const KEY_RUMORS_REACH_NOTABLE = 'WORLDKNOWLEDGE_RUMORS_REACH_NOTABLE';
    public const KEY_RUMORS_REACH_MAJOR = 'WORLDKNOWLEDGE_RUMORS_REACH_MAJOR';
    public const KEY_RUMORS_REACH_LEGENDARY = 'WORLDKNOWLEDGE_RUMORS_REACH_LEGENDARY';

    public const KEY_RUMORS_THRESHOLD_NOTABLE = 'WORLDKNOWLEDGE_RUMORS_THRESHOLD_NOTABLE';
    public const KEY_RUMORS_THRESHOLD_MAJOR = 'WORLDKNOWLEDGE_RUMORS_THRESHOLD_MAJOR';
    public const KEY_RUMORS_THRESHOLD_LEGENDARY = 'WORLDKNOWLEDGE_RUMORS_THRESHOLD_LEGENDARY';

    public const KEY_RUMORS_POINTS_DEATH = 'WORLDKNOWLEDGE_RUMORS_POINTS_DEATH';
    public const KEY_RUMORS_POINTS_MURDER = 'WORLDKNOWLEDGE_RUMORS_POINTS_MURDER';
    public const KEY_RUMORS_POINTS_CRIME = 'WORLDKNOWLEDGE_RUMORS_POINTS_CRIME';
    public const KEY_RUMORS_POINTS_ASSAULT = 'WORLDKNOWLEDGE_RUMORS_POINTS_ASSAULT';
    public const KEY_RUMORS_POINTS_FIGHT = 'WORLDKNOWLEDGE_RUMORS_POINTS_FIGHT';
    public const KEY_RUMORS_POINTS_FOLLOWER = 'WORLDKNOWLEDGE_RUMORS_POINTS_FOLLOWER';
    public const KEY_RUMORS_POINTS_FAMOUS = 'WORLDKNOWLEDGE_RUMORS_POINTS_FAMOUS';
    public const KEY_RUMORS_POINTS_PROFILED = 'WORLDKNOWLEDGE_RUMORS_POINTS_PROFILED';
    public const KEY_RUMORS_POINTS_SETTLEMENT = 'WORLDKNOWLEDGE_RUMORS_POINTS_SETTLEMENT';
    public const KEY_RUMORS_POINTS_WITNESSED = 'WORLDKNOWLEDGE_RUMORS_POINTS_WITNESSED';
    public const KEY_RUMORS_POINTS_CROWD = 'WORLDKNOWLEDGE_RUMORS_POINTS_CROWD';
    public const KEY_RUMORS_CROWD_SIZE = 'WORLDKNOWLEDGE_RUMORS_CROWD_SIZE';
    public const KEY_RUMORS_POINTS_BOUNTY = 'WORLDKNOWLEDGE_RUMORS_POINTS_BOUNTY';
    public const KEY_RUMORS_POINTS_BIG_BOUNTY = 'WORLDKNOWLEDGE_RUMORS_POINTS_BIG_BOUNTY';
    public const KEY_RUMORS_BOUNTY = 'WORLDKNOWLEDGE_RUMORS_BOUNTY';
    public const KEY_RUMORS_BIG_BOUNTY = 'WORLDKNOWLEDGE_RUMORS_BIG_BOUNTY';
    public const KEY_RUMORS_POINTS_EXTRA_DEATH = 'WORLDKNOWLEDGE_RUMORS_POINTS_EXTRA_DEATH';
    public const KEY_RUMORS_POINTS_LEGENDARY_KILL = 'WORLDKNOWLEDGE_RUMORS_POINTS_LEGENDARY_KILL';
    public const KEY_RUMORS_POINTS_STRONGER_KILL = 'WORLDKNOWLEDGE_RUMORS_POINTS_STRONGER_KILL';
    public const KEY_RUMORS_POINTS_CLEARED = 'WORLDKNOWLEDGE_RUMORS_POINTS_CLEARED';
    public const KEY_RUMORS_POINTS_FEAT = 'WORLDKNOWLEDGE_RUMORS_POINTS_FEAT';
    public const KEY_RUMORS_POINTS_GROUP = 'WORLDKNOWLEDGE_RUMORS_POINTS_GROUP';
    public const KEY_RUMORS_POINTS_DOWNED = 'WORLDKNOWLEDGE_RUMORS_POINTS_DOWNED';
    public const KEY_RUMORS_POINTS_PARTY = 'WORLDKNOWLEDGE_RUMORS_POINTS_PARTY';
    public const KEY_RUMORS_POINTS_RUMOR = 'WORLDKNOWLEDGE_RUMORS_POINTS_RUMOR';
    public const KEY_RUMORS_POINTS_LEADER_CHANGE = 'WORLDKNOWLEDGE_RUMORS_POINTS_LEADER_CHANGE';
    public const KEY_RUMORS_POINTS_SETTLEMENT_SIDE = 'WORLDKNOWLEDGE_RUMORS_POINTS_SETTLEMENT_SIDE';

    public const KEY_GROUP_WINDOW_HOURS = 'WORLDKNOWLEDGE_GROUP_DEATHS_WINDOW_HOURS';
    public const KEY_GROUP_MIN_DEATHS = 'WORLDKNOWLEDGE_GROUP_DEATHS_MIN';

    public const KEY_SCANNER_ENABLED = 'WORLDKNOWLEDGE_RUMOR_SCANNER';
    public const KEY_SCANNER_MAX_LOG_CHARS = 'WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS';
    public const KEY_SCANNER_MAX_PER_DAY = 'WORLDKNOWLEDGE_RUMOR_SCAN_MAX_PER_DAY';

    public const KEY_BGL_ENABLED = 'WORLDKNOWLEDGE_GAMEPLAY_BGL_ENABLED';
    public const KEY_BGL_FACTS = 'WORLDKNOWLEDGE_GAMEPLAY_BGL_FACTS';
    public const KEY_BGL_LETTERS = 'WORLDKNOWLEDGE_GAMEPLAY_BGL_LETTERS';
    public const KEY_LORE_ENABLED = 'WORLDKNOWLEDGE_GAMEPLAY_LORE_ENABLED';
    public const KEY_LORE_PER_LINE = 'WORLDKNOWLEDGE_GAMEPLAY_LORE_PER_LINE';
    public const KEY_PLACES_DISCOVERED = 'WORLDKNOWLEDGE_GAMEPLAY_PLACES_DISCOVERED';
    public const KEY_BOOKS_ENABLED = 'WORLDKNOWLEDGE_GAMEPLAY_BOOKS_ENABLED';
    public const KEY_BOOKS_TOPICS_PER_BOOK = 'WORLDKNOWLEDGE_GAMEPLAY_BOOKS_TOPICS_PER_BOOK';
    public const KEY_FOLLOWERS_ENABLED = 'WORLDKNOWLEDGE_GAMEPLAY_FOLLOWERS_ENABLED';
    public const KEY_WORKER_BATCH = 'WORLDKNOWLEDGE_GAMEPLAY_WORKER_BATCH';

    /** @var list<string> All global setting keys loaded in one pass. */
    public const ALL_GLOBAL_KEYS = [
        self::KEY_ENABLED,
        self::KEY_SHADOW,
        self::KEY_UPDATES_ENABLED,
        self::KEY_UPDATES_SHADOW,
        self::KEY_NPC_LEARNS,
        self::KEY_NPC_TRACKED,
        self::KEY_KNOWS_ENABLED,
        self::KEY_KNOWS_TALK_DAYS,
        self::KEY_KNOWS_PARTY_DAYS,
        self::KEY_KNOWS_RELATIONSHIP_AFFINITY,
        self::KEY_KNOWS_BGL_COUNTS,
        self::KEY_KNOWS_MAX_NAMES,
        self::KEY_FACTS_DEATHS,
        self::KEY_FACTS_MURDER,
        self::KEY_FACTS_ASSAULT,
        self::KEY_FACTS_THEFT,
        self::KEY_FACTS_PICKPOCKET,
        self::KEY_FACTS_PLACE_ARTICLES,
        self::KEY_FACTS_MAX_PER_DAY,
        self::KEY_RUMORS_ENABLED,
        self::KEY_RUMORS_REGION_DAYS,
        self::KEY_RUMORS_FACTION_DAYS,
        self::KEY_RUMORS_NEIGHBOUR_DAYS,
        self::KEY_RUMORS_COMMON_DAYS,
        self::KEY_RUMORS_IN_PROMPT,
        self::KEY_RUMORS_MAX_AGE_DAYS,
        self::KEY_RUMORS_JUDGE,
        self::KEY_RUMORS_LEGENDARY_LORE,
        self::KEY_RUMORS_RETIRE_AFTER_DAYS,
        self::KEY_RUMORS_LIFETIME_MINOR,
        self::KEY_RUMORS_LIFETIME_NOTABLE,
        self::KEY_RUMORS_LIFETIME_MAJOR,
        self::KEY_RUMORS_LIFETIME_LEGENDARY,
        self::KEY_RUMORS_REACH_MINOR,
        self::KEY_RUMORS_REACH_NOTABLE,
        self::KEY_RUMORS_REACH_MAJOR,
        self::KEY_RUMORS_REACH_LEGENDARY,
        self::KEY_RUMORS_THRESHOLD_NOTABLE,
        self::KEY_RUMORS_THRESHOLD_MAJOR,
        self::KEY_RUMORS_THRESHOLD_LEGENDARY,
        self::KEY_RUMORS_POINTS_DEATH,
        self::KEY_RUMORS_POINTS_MURDER,
        self::KEY_RUMORS_POINTS_CRIME,
        self::KEY_RUMORS_POINTS_ASSAULT,
        self::KEY_RUMORS_POINTS_FIGHT,
        self::KEY_RUMORS_POINTS_FOLLOWER,
        self::KEY_RUMORS_POINTS_FAMOUS,
        self::KEY_RUMORS_POINTS_PROFILED,
        self::KEY_RUMORS_POINTS_SETTLEMENT,
        self::KEY_RUMORS_POINTS_WITNESSED,
        self::KEY_RUMORS_POINTS_CROWD,
        self::KEY_RUMORS_CROWD_SIZE,
        self::KEY_RUMORS_POINTS_BOUNTY,
        self::KEY_RUMORS_POINTS_BIG_BOUNTY,
        self::KEY_RUMORS_BOUNTY,
        self::KEY_RUMORS_BIG_BOUNTY,
        self::KEY_RUMORS_POINTS_EXTRA_DEATH,
        self::KEY_RUMORS_POINTS_LEGENDARY_KILL,
        self::KEY_RUMORS_POINTS_STRONGER_KILL,
        self::KEY_RUMORS_POINTS_CLEARED,
        self::KEY_RUMORS_POINTS_FEAT,
        self::KEY_RUMORS_POINTS_GROUP,
        self::KEY_RUMORS_POINTS_DOWNED,
        self::KEY_RUMORS_POINTS_PARTY,
        self::KEY_RUMORS_POINTS_RUMOR,
        self::KEY_RUMORS_POINTS_LEADER_CHANGE,
        self::KEY_RUMORS_POINTS_SETTLEMENT_SIDE,
        self::KEY_GROUP_WINDOW_HOURS,
        self::KEY_GROUP_MIN_DEATHS,
        self::KEY_SCANNER_ENABLED,
        self::KEY_SCANNER_MAX_LOG_CHARS,
        self::KEY_SCANNER_MAX_PER_DAY,
        self::KEY_BGL_ENABLED,
        self::KEY_BGL_FACTS,
        self::KEY_BGL_LETTERS,
        self::KEY_LORE_ENABLED,
        self::KEY_LORE_PER_LINE,
        self::KEY_PLACES_DISCOVERED,
        self::KEY_BOOKS_ENABLED,
        self::KEY_BOOKS_TOPICS_PER_BOOK,
        self::KEY_FOLLOWERS_ENABLED,
        self::KEY_WORKER_BATCH,
    ];

    /** @var array<string, bool> */
    private array $learnsCache = [];

    /** @var array<string, bool> */
    private array $trackedCache = [];

    /**
     * @param array<string, bool> $crimes Whether each crime kind writes facts.
     * @param array{region_days: int, faction_days: int, neighbour_days: int, common_days: int} $rumorDays
     */
    private function __construct(
        private readonly ?ConfigManager $config,
        public readonly bool $enabled,
        public readonly bool $shadow,
        public readonly bool $updatesEnabled,
        public readonly bool $updatesShadow,
        public readonly bool $knows,
        public readonly int $talkDays,
        public readonly int $partyDays,
        public readonly int $relationshipAffinity,
        public readonly bool $bglCounts,
        public readonly int $maxNamesPerLevel,
        public readonly bool $deaths,
        public readonly array $crimes,
        public readonly bool $placeArticles,
        public readonly int $maxFactsPerDay,
        public readonly bool $rumors,
        public readonly array $rumorDays,
        public readonly int $rumorsInPrompt,
        public readonly int $rumorsMaxAgeDays,
        public readonly bool $rumorJudge,
        public readonly int $batch,
        public readonly RumorSeverity $severity,
        public readonly bool $npcLearnsDefault = true,
        public readonly bool $npcTrackedDefault = true,
        public readonly bool $bgl = true,
        public readonly bool $bglFacts = true,
        public readonly bool $bglLetters = true,
        public readonly int $lorePerLine = 3,
        public readonly bool $placesDiscovered = false,
        public readonly int $bookTopics = 3,
        public readonly bool $followers = true,
        public readonly int $groupWindowHours = 24,
        public readonly int $groupMinDeaths = 3,
        public readonly bool $scanner = false,
        public readonly int $scanLogChars = 6000,
        public readonly int $scanRumorsPerDay = 3,
    ) {
    }

    /**
     * Reads every global Gameplay World Knowledge setting in one batch; falls back to schema defaults if no database
     * session is available.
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
            try {
                $values = $resolved->getMany(ConfigManager::EDITABLE_SCOPE, self::ALL_GLOBAL_KEYS);
            } catch (Throwable) {
                $values = [];
            }
        }

        return self::fromValues($values, $resolved);
    }

    /**
     * Builds settings directly from a key-value map (stored strings or typed PHP values), applying exact bounds and
     * defaults with no database access required.
     *
     * @param array<string, mixed> $values
     */
    public static function fromValues(array $values = [], ?ConfigManager $config = null): self
    {
        $bool = static fn (string $key, bool $default): bool => self::boolValue($values[$key] ?? null, $default);
        $int = static fn (string $key, int $default, int $min, int $max): int => self::clampInt($values[$key] ?? null, $default, $min, $max);

        $rumorDays = [
            'region_days' => $int(self::KEY_RUMORS_REGION_DAYS, 1, 0, 30),
            'faction_days' => $int(self::KEY_RUMORS_FACTION_DAYS, 2, 0, 30),
            'neighbour_days' => $int(self::KEY_RUMORS_NEIGHBOUR_DAYS, 3, 0, 60),
            'common_days' => $int(self::KEY_RUMORS_COMMON_DAYS, 5, 0, 90),
        ];

        $loreEnabled = $bool(self::KEY_LORE_ENABLED, true);
        $booksEnabled = $bool(self::KEY_BOOKS_ENABLED, true);

        return new self(
            $config,
            $bool(self::KEY_ENABLED, true),
            $bool(self::KEY_SHADOW, false),
            $bool(self::KEY_UPDATES_ENABLED, true),
            $bool(self::KEY_UPDATES_SHADOW, false),
            $bool(self::KEY_KNOWS_ENABLED, true),
            $int(self::KEY_KNOWS_TALK_DAYS, 3, 1, 30),
            $int(self::KEY_KNOWS_PARTY_DAYS, 3, 1, 30),
            $int(self::KEY_KNOWS_RELATIONSHIP_AFFINITY, 50, 1, 100),
            $bool(self::KEY_KNOWS_BGL_COUNTS, true),
            $int(self::KEY_KNOWS_MAX_NAMES, 64, 8, 256),
            $bool(self::KEY_FACTS_DEATHS, true),
            [
                'murder' => $bool(self::KEY_FACTS_MURDER, true),
                'assault' => $bool(self::KEY_FACTS_ASSAULT, true),
                'theft' => $bool(self::KEY_FACTS_THEFT, true),
                'pickpocket' => $bool(self::KEY_FACTS_PICKPOCKET, true),
            ],
            $bool(self::KEY_FACTS_PLACE_ARTICLES, true),
            $int(self::KEY_FACTS_MAX_PER_DAY, 3, 1, 20),
            $bool(self::KEY_RUMORS_ENABLED, true),
            $rumorDays,
            $int(self::KEY_RUMORS_IN_PROMPT, 3, 0, 5),
            $int(self::KEY_RUMORS_MAX_AGE_DAYS, 10, 1, 60),
            $bool(self::KEY_RUMORS_JUDGE, false),
            $int(self::KEY_WORKER_BATCH, 500, 50, 2000),
            RumorSeverity::fromValues($values),
            $bool(self::KEY_NPC_LEARNS, true),
            $bool(self::KEY_NPC_TRACKED, true),
            $bool(self::KEY_BGL_ENABLED, true),
            $bool(self::KEY_BGL_FACTS, true),
            $bool(self::KEY_BGL_LETTERS, true),
            $loreEnabled ? $int(self::KEY_LORE_PER_LINE, 3, 0, 10) : 0,
            $bool(self::KEY_PLACES_DISCOVERED, false),
            $booksEnabled ? $int(self::KEY_BOOKS_TOPICS_PER_BOOK, 3, 0, 10) : 0,
            $bool(self::KEY_FOLLOWERS_ENABLED, true),
            $int(self::KEY_GROUP_WINDOW_HOURS, 24, 1, 168),
            $int(self::KEY_GROUP_MIN_DEATHS, 3, 2, 50),
            $bool(self::KEY_SCANNER_ENABLED, false),
            $int(self::KEY_SCANNER_MAX_LOG_CHARS, 6000, 1000, 20000),
            $int(self::KEY_SCANNER_MAX_PER_DAY, 3, 1, 10),
        );
    }

    /**
     * Tells whether gameplay rows reach prompts: Gameplay World Knowledge is on and not in shadow mode.
     */
    public static function reachesPrompts(?ConfigManager $config = null): bool
    {
        $settings = self::load($config);

        return $settings->gameplayReachesPrompts();
    }

    /**
     * Tells whether dynamic world updates reach prompts: enabled and not in shadow mode.
     */
    public static function updatesReachPrompts(?ConfigManager $config = null): bool
    {
        $settings = self::load($config);

        return $settings->updatesEnabled && !$settings->updatesShadow;
    }

    /**
     * Instance-level check for whether gameplay knowledge should be injected into prompts.
     */
    public function gameplayReachesPrompts(): bool
    {
        return $this->enabled && !$this->shadow;
    }

    /**
     * Tells whether an NPC learns from play (acquaintances, witnessed facts and rumors), resolving NPC -> profile ->
     * global -> default and caching once per NPC key when provided.
     *
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     */
    public function learns(?array $profileSettings = null, ?array $npcSettings = null, ?string $cacheKey = null): bool
    {
        $normalizedKey = $cacheKey === null ? '' : trim($cacheKey);
        if ($normalizedKey !== '' && array_key_exists($normalizedKey, $this->learnsCache)) {
            return $this->learnsCache[$normalizedKey];
        }
        $resolved = $this->resolveScopedBool(self::KEY_NPC_LEARNS, $this->npcLearnsDefault, $profileSettings, $npcSettings);
        if ($normalizedKey !== '') {
            $this->learnsCache[$normalizedKey] = $resolved;
        }

        return $resolved;
    }

    /**
     * Tells whether others may learn about an NPC from play (acquaintances and facts about it), resolving
     * NPC -> profile -> global -> default and caching once per NPC key when provided.
     *
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     */
    public function tracked(?array $profileSettings = null, ?array $npcSettings = null, ?string $cacheKey = null): bool
    {
        $normalizedKey = $cacheKey === null ? '' : trim($cacheKey);
        if ($normalizedKey !== '' && array_key_exists($normalizedKey, $this->trackedCache)) {
            return $this->trackedCache[$normalizedKey];
        }
        $resolved = $this->resolveScopedBool(self::KEY_NPC_TRACKED, $this->npcTrackedDefault, $profileSettings, $npcSettings);
        if ($normalizedKey !== '') {
            $this->trackedCache[$normalizedKey] = $resolved;
        }

        return $resolved;
    }

    /**
     * Resolves rumors-in-prompt limit (0..5, default 3) for a profile/NPC scope.
     *
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     */
    public function rumorsInPromptFor(?array $profileSettings = null, ?array $npcSettings = null): int
    {
        return $this->resolveScopedInt(self::KEY_RUMORS_IN_PROMPT, $this->rumorsInPrompt, 0, 5, $profileSettings, $npcSettings);
    }

    /**
     * Resolves rumor max-age days (1..60, default 10) for a profile/NPC scope.
     *
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     */
    public function rumorsMaxAgeDaysFor(?array $profileSettings = null, ?array $npcSettings = null): int
    {
        return $this->resolveScopedInt(self::KEY_RUMORS_MAX_AGE_DAYS, $this->rumorsMaxAgeDays, 1, 60, $profileSettings, $npcSettings);
    }

    /**
     * Parses a boolean setting value with fallback to $default.
     */
    public static function boolValue(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $normalised = strtolower(trim($value));
            if (in_array($normalised, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalised, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        return $default;
    }

    /**
     * Clamps a numeric setting value into [$min, $max], returning $default when unset or non-numeric.
     */
    public static function clampInt(mixed $value, int $default, int $min, int $max): int
    {
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^-?\d{1,15}$/', trim($value)) === 1) {
            $int = (int) trim($value);
        } elseif (is_float($value) && is_finite($value)) {
            $int = (int) round($value);
        } else {
            $int = $default;
        }

        return max($min, min($max, $int));
    }

    /**
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     */
    private function resolveScopedBool(string $key, bool $globalDefault, ?array $profileSettings, ?array $npcSettings): bool
    {
        if ($this->config !== null) {
            try {
                $explained = $this->config->explain($key, $profileSettings, $npcSettings);

                return self::boolValue($explained['value'] ?? null, $globalDefault);
            } catch (Throwable) {
                // Fall through to pure scope precedence when DB read is unavailable.
            }
        }
        foreach ([$npcSettings, $profileSettings] as $scope) {
            if (is_array($scope) && array_key_exists($key, $scope) && $scope[$key] !== null) {
                return self::boolValue($scope[$key], $globalDefault);
            }
        }

        return $globalDefault;
    }

    /**
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     */
    private function resolveScopedInt(string $key, int $globalDefault, int $min, int $max, ?array $profileSettings, ?array $npcSettings): int
    {
        if ($this->config !== null) {
            try {
                $explained = $this->config->explain($key, $profileSettings, $npcSettings);

                return self::clampInt($explained['value'] ?? null, $globalDefault, $min, $max);
            } catch (Throwable) {
                // Fall through to pure scope precedence when DB read is unavailable.
            }
        }
        foreach ([$npcSettings, $profileSettings] as $scope) {
            if (is_array($scope) && array_key_exists($key, $scope) && $scope[$key] !== null) {
                return self::clampInt($scope[$key], $globalDefault, $min, $max);
            }
        }

        return $globalDefault;
    }
}
