<?php

declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use InvalidArgumentException;
use Synth\Core\DbManager\Dao\ConfigSettingDao;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\System\ConfigSetting;
use Synth\Core\Entities\System\LlmConnector;

require_once dirname(__DIR__, 2) . '/core/dbmanager/dao/ConfigSettingDao.php';
require_once dirname(__DIR__, 2) . '/core/dbmanager/EntityManagerFactory.php';
require_once dirname(__DIR__, 2) . '/lib/settings.php';

/**
 * The one door to stored settings (public.core_config_setting), over ConfigSettingDao.
 *
 * Settings live in five storage scopes: general (the dashboard's server-wide settings), conf (runtime options the game
 * and services write), player, narrator and meta. Any caller may read or write a scope through get/set/delete. The edit
 * API and the settings pages instead go through setEditable(), which checks the key against the declared definitions
 * (conf/conf_schema.json) and normalises the value, so an unknown key, a read-only key, a secret or a bad value is refused.
 *
 * Overrides: a profile or an NPC may override a general setting. explain() resolves Global -> profile -> NPC by presence
 * of the key and says where the winning value came from; keys that are global-only are never overridden.
 * See docs/CONFIG-SCOPES.md.
 */
class ConfigManager
{
    /** Conversations settings: lowest and highest value. */
    private const TALK_RANGES = [
        'CONVERSATIONS_NEARBY_SIZE' => [0, 6],
        'CONVERSATIONS_YOUR_SIZE' => [0, 6],
        'RPG_COMMENTS_NPC_WAIT_SECONDS' => [0, 3600],
        'RPG_COMMENTS_MIN_GAP_SECONDS' => [10, 600],
        'RPG_COMMENTS_MAX_PER_10_MINUTES' => [0, 60],
        'CONVERSATIONS_REPLIES_AT_ONCE' => [1, 2],
        'RPG_COMMENTS_QUEST_WAIT_SECONDS' => [60, 3600],
        'COMBAT_BARK_COOLDOWN' => [30, 600],
        'GROUP_ORDER_LIMIT' => [2, 5],
    ];

    /** Where a value is stored. */
    public const SCOPES = ['general', 'conf', 'player', 'narrator', 'meta'];

    /** The only storage scope the edit API and the settings pages may change by definition. */
    public const EDITABLE_SCOPE = 'general';

    /** Schema types that are never exposed or written through the edit path (secrets and unmanaged lists). */
    private const NON_EDITABLE_TYPES = ['apikey', 'ormodellist'];

    private static ?self $shared = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $definitions = null;

    public function __construct(private readonly ConfigSettingDao $dao)
    {
    }

    /** A manager over one legacy session, for code that owns it (tests, setup tools). */
    public static function forSession(object $db): self
    {
        return new self(ConfigSettingDao::using(EntityManagerFactory::forSharedSession($db)));
    }

    /** The process-wide manager: the booted DAO when Database::boot() ran, else the legacy \Synth\Bootstrap::config('db') session. */
    public static function shared(): self
    {
        if (self::$shared !== null) {
            return self::$shared;
        }
        try {
            return self::$shared = new self(ConfigSettingDao::shared());
        } catch (\LogicException $notBooted) {
            $db = \Synth\Bootstrap::db() ?? null;
            if (!is_object($db)) {
                throw new \RuntimeException('No database session is available for settings.', 0, $notBooted);
            }

            return self::$shared = self::forSession($db);
        }
    }

    /** Replaces the process-wide manager (null forgets it). For tests that stub settings with a subclass. */
    public static function inject(?self $manager): void
    {
        self::$shared = $manager;
    }

    /** Forgets the process-wide manager. For tests that change sessions. */
    public static function reset(): void
    {
        self::$shared = null;
    }

    /** Include revision tokens only for editable fields, never for game observations. */
    public static function playerSummary(array $editable, array $reported): array {
        return ConfigSetting::playerSnapshot($editable, $reported);
    }

    /** Save validated player settings and return the exact stored fields in their API types. */
    public static function savePlayerBackground(array $values, array $expected, array $flags): array {
        $saved = ConfigSetting::savePlayerBackground($values, $expected);
        foreach (array_intersect_key($flags, $saved['values']) as $name => $options) {
            $saved['values'][$name] = $saved['values'][$name] === $options[0];
        }
        return $saved;
    }

    /** Raw stored text of a setting, or $default when it has no row. */
    public function get(string $scope, string $key, ?string $default = null): ?string
    {
        $this->requireScope($scope);

        return $this->dao->value($scope, $key) ?? $default;
    }

    /** Stored value read as a boolean ("1", "true", "yes", "on" are true), or $default when it has no row. */
    public function getBool(string $scope, string $key, bool $default = false): bool
    {
        $raw = $this->get($scope, $key);

        return $raw === null ? $default : in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
    }

    /** Stored value read as an integer, or $default when it has no row. */
    public function getInt(string $scope, string $key, int $default = 0): int
    {
        $raw = $this->get($scope, $key);

        return $raw === null ? $default : intval($raw);
    }

    /** Stored value read as a float, or $default when it has no row. */
    public function getFloat(string $scope, string $key, float $default = 0.0): float
    {
        $raw = $this->get($scope, $key);

        return $raw === null ? $default : floatval($raw);
    }

    /**
     * Raw stored values of the named keys of one scope that have a row, in one read.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    public function getMany(string $scope, array $keys): array
    {
        $this->requireScope($scope);

        return $this->dao->values($scope, $keys);
    }

    /**
     * Rows of one scope (only the named keys when given), locked FOR SHARE until the caller's open transaction ends.
     *
     * @param list<string>|null $keys
     * @return array<string, string>
     */
    public function getManyForShare(string $scope, ?array $keys = null): array
    {
        $this->requireScope($scope);

        return $this->dao->valuesForShare($scope, $keys);
    }

    /**
     * Every stored row of one scope, ordered by key.
     *
     * @return list<array{id: string, value: string, description: string, updated_at: ?string}>
     */
    public function all(string $scope): array
    {
        $this->requireScope($scope);

        return $this->dao->all($scope);
    }

    /**
     * Rows of one scope whose key starts with the literal prefix, ordered by key.
     *
     * @return list<array{id: string, value: string}>
     */
    public function getByPrefix(string $scope, string $prefix, ?int $limit = null): array
    {
        $this->requireScope($scope);

        return $this->dao->withPrefix($scope, $prefix, $limit);
    }

    /** Renames a setting's key within its scope (the value and description move with it). False when the write fails. */
    public function rename(string $scope, string $key, string $newKey): bool
    {
        $this->requireScope($scope);

        return $this->dao->rename($scope, trim($key), trim($newKey));
    }

    /**
     * Removes every setting of one scope whose key starts with any of the literal prefixes. False when the write fails.
     *
     * @param list<string> $prefixes
     */
    public function deleteByPrefixes(string $scope, array $prefixes): bool
    {
        $this->requireScope($scope);

        return $this->dao->deleteByPrefixes($scope, $prefixes);
    }

    /** Stores a setting in any scope; arrays and booleans are stored as JSON text and true/false. False when the write fails. */
    public function set(string $scope, string $key, mixed $value, ?string $description = null): bool
    {
        $this->requireScope($scope);
        $key = trim($key);
        if ($key === '') {
            return false;
        }

        return $this->dao->upsert($scope, $key, synthSettingsStringifyValue($value), $description);
    }

    /** Stores a default only when the setting has no row; a stored value is never replaced. False when the write fails. */
    public function setDefault(string $scope, string $key, mixed $value): bool
    {
        $this->requireScope($scope);
        $key = trim($key);
        if ($key === '') {
            return false;
        }

        return $this->dao->insertIfAbsent($scope, $key, synthSettingsStringifyValue($value));
    }

    /**
     * Stores several settings of one scope in one statement (all or none). False when the write fails.
     *
     * @param array<string, mixed> $values key => value, stringified as set() does
     */
    public function setMany(string $scope, array $values): bool
    {
        $this->requireScope($scope);
        $stored = [];
        foreach ($values as $key => $value) {
            $key = trim((string) $key);
            if ($key === '') {
                return false;
            }
            $stored[$key] = synthSettingsStringifyValue($value);
        }

        return $this->dao->upsertMany($scope, $stored);
    }

    /** Removes a setting so it reads as its default again. */
    public function delete(string $scope, string $key): bool
    {
        $this->requireScope($scope);

        return $this->dao->delete($scope, trim($key));
    }

    /**
     * The settings the edit API and the pages may change, keyed by their general-scope id.
     *
     * Each entry: key, type, default, description, readonly, global_only, options (for selects).
     *
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        return $this->definitions ??= self::declaredDefinitions();
    }

    /** The edit schema comes from code alone. Reading it does not need a database session. */
    public static function declaredDefinitions(): array {
        $globalOnly = array_flip(synthGetGlobalOnlySettingIds());
        $definitions = [];
        foreach (synthFlattenConfSchema() as $id => $schema) {
            $type = strtolower(strval($schema['type'] ?? 'string'));
            if (in_array($type, self::NON_EDITABLE_TYPES, true) || str_starts_with($id, 'SYNTH_DB_') || $id === 'DBDRIVER') {
                continue;
            }
            $definition = [
                'key' => $id,
                'type' => $type,
                'default' => $schema['default'] ?? null,
                'description' => strval($schema['description'] ?? ''),
                'readonly' => !empty($schema['readonly']),
                'global_only' => isset($globalOnly[$id]) || strval($schema['scope'] ?? '') === 'global',
                'npc_only' => strval($schema['scope'] ?? '') === 'npc',
                'options' => is_array($schema['values'] ?? null) ? array_values($schema['values']) : null,
            ];
            if (isset($schema['min']) && (is_int($schema['min']) || is_float($schema['min']))) {
                $definition['min'] = $schema['min'];
            }
            if (isset($schema['max']) && (is_int($schema['max']) || is_float($schema['max']))) {
                $definition['max'] = $schema['max'];
            }
            $definitions[$id] = $definition;
        }

        // Keep optional general rows out of the managed seed list and profile override catalog.
        foreach (CommentChance::LABELS as $key => $description) {
            $definitions[$key] = [
                'key' => $key, 'type' => 'integer', 'default' => null, 'description' => $description,
                'readonly' => false, 'global_only' => false, 'options' => null, 'min' => 0, 'max' => 100,
            ];
        }

        return $definitions;
    }

    /** One definition, or null when the key is not a declared, editable general setting. */
    public function definition(string $key): ?array
    {
        return $this->definitions()[$key] ?? null;
    }

    /**
     * Validates and stores a declared general setting. The key, its type and (for a select) its options come from the
     * definitions; the caller's scope and key are never trusted.
     *
     * @throws InvalidArgumentException With a message safe to show the client.
     * @return mixed The normalised value that was stored.
     */
    public function setEditable(string $key, mixed $value): mixed
    {
        $definition = $this->definition($key);
        if ($definition === null) {
            throw new InvalidArgumentException('Unknown setting.');
        }
        if ($definition['readonly'] || !empty($definition['npc_only'])) {
            throw new InvalidArgumentException('This setting is read-only.');
        }
        if (isset(CommentChance::LABELS[$key]) && (!is_int($value) || $value < 0 || $value > 100)) {
            throw new InvalidArgumentException('Expected an integer from 0 to 100.');
        }
        $normalised = $this->normaliseValue($definition, $value);
        if ($key === 'CORE_CONNECTOR_SMALL' && $normalised !== 0) {
            $row = $normalised > 0 && $normalised <= 2147483647
                ? (new \Synth\Core\DbManager\Connectors\LLMConnector())->getById($normalised) : null;
            if (!is_array($row) || !\Synth\Managers\DecisionManager\DecisionRoute::supportsChat($row)) {
                throw new InvalidArgumentException('Choose a supported non-reasoning chat model or None.');
            }
        }
        if ($key === 'CORE_CONNECTOR_DIARY' && ($normalised < 0 || $normalised > 2147483647
            || ($normalised > 0 && LlmConnector::labelById($normalised) === null))) {
            throw new InvalidArgumentException('Choose an existing diary model or None.');
        }
        if (in_array($key, ['CORE_CONNECTOR_LARGE', 'CORE_CONNECTOR_CHAT_BACKUP', 'CORE_CONNECTOR_AUTO_CHAT', 'CORE_CONNECTOR_QUEST_PROGRESS',
            'CORE_CONNECTOR_SPEECH_TARGET', 'CORE_CONNECTOR_CONVERSATIONS'], true) && ($normalised < 0 || $normalised > 2147483647
            || ($normalised > 0 && LlmConnector::labelById($normalised) === null))) {
            throw new InvalidArgumentException('Choose an existing model or None.');
        }
        if ($key === 'GLOBAL_STT_CONNECTOR_ID' && ($normalised < 0 || $normalised > 2147483647
            || ($normalised > 0 && \Synth\Core\DbManager\Dao\SttConnectorDao::current()->find($normalised) === null))) {
            throw new InvalidArgumentException('Choose a saved speech recognition connector or None.');
        }
        if ($key === 'GLOBAL_ITT_CONNECTOR_ID' && ($normalised < 0 || $normalised > 2147483647
            || ($normalised > 0 && \Synth\Core\DbManager\Dao\IttConnectorDao::current()->find($normalised) === null))) {
            throw new InvalidArgumentException('Choose a saved vision connector or None.');
        }
        if ($key === 'GAME_START_DATE' && !\Synth\Managers\ContextManager\GameStartDate::valid($normalised)) {
            throw new InvalidArgumentException('Use a date such as 2287-10-23.');
        }
        if ($key === 'CHAT_BACKUP_AFTER_SECONDS' && (!is_int($normalised) || $normalised < 0 || $normalised > 120)) {
            throw new InvalidArgumentException('Use 0 to 120 seconds before switching to the backup.');
        }
        if ($key === 'FOLLOWER_PROFILE_ID' && ($normalised < 0 || $normalised > 2147483647
            || ($normalised > 0 && !\Synth\Core\DbManager\Dao\ProfileDao::current()->exists($normalised)))) {
            throw new InvalidArgumentException('Choose an existing profile or None.');
        }
        if ($key === 'MUSIC_CONNECTOR_ID' && ($normalised < 0 || $normalised > 2147483647
            || ($normalised > 0 && !\Synth\Core\DbManager\Dao\MusicConnectorDao::current()->exists($normalised)))) {
            throw new InvalidArgumentException('Choose a saved music preset or Off.');
        }
        if ($key === 'MUSIC_SINGING_VOICE' && (!is_string($normalised) || preg_match('/^[a-zA-Z0-9_-]{0,128}$/D', $normalised) !== 1)) {
            throw new InvalidArgumentException('Use up to 128 letters, digits, hyphens or underscores for the singing voice ID.');
        }
        if ($key === 'MUSIC_COOLDOWN' && (!is_int($normalised) || $normalised < 0 || $normalised > 86400)) {
            throw new InvalidArgumentException('Use 0 to 86400 seconds for the music cooldown.');
        }
        if ($key === 'MUSIC_DAILY_LIMIT' && (!is_int($normalised) || $normalised < 0 || $normalised > 1000)) {
            throw new InvalidArgumentException('Use 0 to 1000 for the daily song limit.');
        }
        if ($key === 'CONVERSATIONS_DELAY_SECONDS' && (!is_int($normalised) || $normalised < 0 || $normalised > 900)) {
            throw new InvalidArgumentException('Use 0 to 900 seconds for the next conversation delay.');
        }
        if ($key === 'CONVERSATIONS_NEARBY_VOLUME' && (!is_int($normalised) || $normalised < 1 || $normalised > 60)) {
            throw new InvalidArgumentException('Use 1 to 60 percent for nearby talk volume.');
        }
        $range = self::TALK_RANGES[$key] ?? null;
        if ($range !== null && (!is_int($normalised) || $normalised < $range[0] || $normalised > $range[1])) {
            throw new InvalidArgumentException("Use {$range[0]} to {$range[1]}.");
        }
        if ($key === 'RPG_COMMENTS_RULES') {
            \Synth\Managers\ContextManager\EventCommentTuning::parse(strval($normalised));
        }
        if ($key === 'INTERACT_RATE_PER_MINUTE' && (!is_int($normalised) || $normalised < 1 || $normalised > 30)) {
            throw new InvalidArgumentException('Use 1 to 30 described actions per minute.');
        }
        if ($key === 'MUSIC_PERFORMER' && !in_array($normalised, ['auto', 'allow', 'deny'], true)) {
            throw new InvalidArgumentException('Choose auto, allow or deny for musician capability.');
        }
        if ((is_int($normalised) || is_float($normalised))
            && ((isset($definition['min']) && $normalised < $definition['min'])
                || (isset($definition['max']) && $normalised > $definition['max']))) {
            throw new InvalidArgumentException('The value is outside the allowed range.');
        }
        // A plain float cast can round a valid editor value before it reaches storage.
        $stored = $normalised;
        if (is_float($normalised)) {
            if (!is_finite($normalised)) {
                throw new InvalidArgumentException('Expected a finite number.');
            }
            $stored = json_encode($normalised, JSON_THROW_ON_ERROR);
            if ((float) $stored !== $normalised) {
                throw new InvalidArgumentException('The number cannot be saved at this precision.');
            }
        }
        if (!$this->set(self::EDITABLE_SCOPE, $key, $stored, $definition['description'] === '' ? null : $definition['description'])) {
            throw new \RuntimeException('The setting could not be stored.');
        }

        return $normalised;
    }

    /** The effective global value of a declared setting: the stored row, else the schema default. */
    public function effective(string $key): mixed
    {
        $definition = $this->definition($key);
        $raw = $this->dao->value(self::EDITABLE_SCOPE, $key);
        return $this->effectiveOf($key, $definition, $raw);
    }

    /**
     * effective() for many keys in one read.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function effectiveMany(array $keys): array
    {
        $raw = $keys === [] ? [] : $this->dao->values(self::EDITABLE_SCOPE, $keys);
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->effectiveOf($key, $this->definition($key), $raw[$key] ?? null);
        }

        return $values;
    }

    private function effectiveOf(string $key, ?array $definition, ?string $raw): mixed
    {
        if ($raw === null) {
            return $definition['default'] ?? null;
        }

        if (isset(CommentChance::LABELS[$key])) {
            return CommentChance::stored($key, $raw);
        }
        return synthSettingsNormalizeScalar($raw, ['type' => $definition['type'] ?? 'string']);
    }

    /**
     * A profile override as setEditable() would normalise it, within the declared range. Global-only keys are refused.
     *
     * @throws InvalidArgumentException With a message safe to show the client.
     */
    public function normaliseOverride(string $key, mixed $value): mixed
    {
        $definition = $this->definition($key);
        if ($definition === null || $definition['readonly'] || $definition['global_only'] || !empty($definition['npc_only'])) {
            throw new InvalidArgumentException('Unknown setting.');
        }
        $normalised = $this->normaliseValue($definition, $value);
        if (is_float($normalised) && !is_finite($normalised)) {
            throw new InvalidArgumentException('Expected a finite number.');
        }
        if ((is_int($normalised) || is_float($normalised))
            && ((isset($definition['min']) && $normalised < $definition['min'])
                || (isset($definition['max']) && $normalised > $definition['max']))) {
            throw new InvalidArgumentException('The value is outside the allowed range.');
        }

        return $normalised;
    }

    /**
     * Where a setting's value comes from for a profile and an NPC, narrowest first: NPC, profile, global, default.
     * An override counts by presence, so false, 0 and '' are real values; a null is "inherit". Global-only and
     * unknown keys ignore overrides, and the ignored scopes are listed.
     *
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     * @return array{key: string, value: mixed, source: string, ignored: list<string>}
     */
    public function explain(string $key, ?array $profileSettings = null, ?array $npcSettings = null): array
    {
        $definition = $this->definition($key);
        $ignored = [];
        if ($definition !== null && !empty($definition['npc_only'])) {
            if (is_array($profileSettings) && array_key_exists($key, $profileSettings) && $profileSettings[$key] !== null) {
                $ignored[] = 'profile';
            }
            if (is_array($npcSettings) && array_key_exists($key, $npcSettings) && $npcSettings[$key] !== null) {
                return ['key' => $key, 'value' => $npcSettings[$key] === true, 'source' => 'npc', 'ignored' => $ignored];
            }

            return ['key' => $key, 'value' => $definition['default'] ?? false, 'source' => 'default', 'ignored' => $ignored];
        }
        foreach (['npc' => $npcSettings, 'profile' => $profileSettings] as $source => $settings) {
            if (!is_array($settings) || !array_key_exists($key, $settings) || $settings[$key] === null) {
                continue;
            }
            if ($definition === null || $definition['global_only']) {
                $ignored[] = $source;
                continue;
            }

            return ['key' => $key, 'value' => $settings[$key], 'source' => $source, 'ignored' => $ignored];
        }
        $stored = $this->dao->value(self::EDITABLE_SCOPE, $key) !== null;

        return ['key' => $key, 'value' => $this->effective($key), 'source' => $stored ? 'global' : 'default', 'ignored' => $ignored];
    }

    /**
     * Turns a client value into what the definition stores.
     *
     * @param array<string, mixed> $definition
     */
    private function normaliseValue(array $definition, mixed $value): mixed
    {
        $type = $definition['type'];
        if ($type === 'boolean') {
            if (is_bool($value)) {
                return $value;
            }
            if (in_array($value, ['true', 'false'], true)) {
                return $value === 'true';
            }
            throw new InvalidArgumentException('Expected true or false.');
        }
        if ($type === 'integer' || str_starts_with($type, 'foreign:')) {
            if (is_int($value) || (is_string($value) && preg_match('/^-?\d{1,15}$/', trim($value)) === 1)) {
                return intval($value);
            }
            throw new InvalidArgumentException('Expected a whole number.');
        }
        if ($type === 'number') {
            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
                return floatval($value);
            }
            throw new InvalidArgumentException('Expected a number.');
        }
        if ($type === 'selectmultiple') {
            if (!is_array($value) || count($value) > 500) {
                throw new InvalidArgumentException('Expected a list.');
            }
            $items = array_map(static fn($item): string => is_scalar($item) ? strval($item) : '', array_values($value));
            if (in_array('', $items, true) || (is_array($definition['options']) && array_diff($items, array_map('strval', $definition['options'])) !== [])) {
                throw new InvalidArgumentException('The list holds a value that is not allowed.');
            }

            return $items;
        }
        if (!is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException('Expected text.');
        }
        $text = strval($value ?? '');
        if (strlen($text) > 65536 || str_contains($text, "\0")) {
            throw new InvalidArgumentException('The text is too long or holds control characters.');
        }
        if ($type === 'select' && is_array($definition['options']) && !in_array($text, array_map('strval', $definition['options']), true)) {
            throw new InvalidArgumentException('Not one of the allowed options.');
        }
        if ($type === 'url' && $text !== '' && preg_match('#^https?://#i', $text) !== 1) {
            throw new InvalidArgumentException('Expected an http or https URL.');
        }

        return $text;
    }

    /** @throws InvalidArgumentException When the scope is not one of SCOPES. */
    private function requireScope(string $scope): void
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('Unknown settings scope.');
        }
    }
}
