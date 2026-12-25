<?php

/**
 * Loads, validates, composes, and evaluates unified dynamic World Knowledge rules.
 *
 * Built directly on top of K15's shipped Fallout 4 quest-stage rule package
 * (server/data/fallout_quest_stage_rules.json, 244 rules across 153 quests, 539 appends via
 * QuestStageRules) without modifying it, layered with optional plugin-shipped rules and
 * DB-backed authored rules, overrides, and disables in public.core_worldknowledge_update_rule.
 *
 * Supported trigger kinds:
 * - quest_stage: plugin + form_id + editor_id + stage, optional requires[], require_not_failed,
 *   on_failed, log_entry, alias_match
 * - actor_death: plugin + form_id + editor_id (subject-bound NPC death milestones)
 * - faction_control / settlement_control: plugin + form_id + editor_id + owner (+ optional initial)
 * - house_owned / player_home: plugin + form_id + editor_id
 *
 * Supports dynamic tag appends (basic_tags, advanced_tags), {{player}} substitution,
 * relative game-time prefixes ("Yesterday: ", "About 3 days ago: "), and shadow-mode
 * awareness (WORLDKNOWLEDGE_UPDATES_ENABLED / WORLDKNOWLEDGE_UPDATES_SHADOW).
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use InvalidArgumentException;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateRuleDao;
use Synth\Managers\QuestManager\QuestStageRules;
use Throwable;

require_once __DIR__ . '/Native/worldknowledge_topic.php';

final class WorldKnowledgeUpdateRules
{
    public const BUNDLED_FILE = QuestStageRules::PATH;
    public const FORMAT = 'synth-worldknowledge-update-rules';
    public const FORMAT_VERSION = 1;

    public const KIND_QUEST_STAGE = 'quest_stage';
    public const KIND_ACTOR_DEATH = 'actor_death';
    public const KIND_FACTION_CONTROL = 'faction_control';
    public const KIND_SETTLEMENT_CONTROL = 'settlement_control';
    public const KIND_HOUSE_OWNED = 'house_owned';
    public const KIND_PLAYER_HOME = 'player_home';

    /** Allowed faction/settlement owners in Fallout 4 dynamic control rules. */
    public const CONTROL_OWNERS = [
        'minutemen',
        'brotherhood',
        'railroad',
        'institute',
        'raiders',
        'independent',
        'traders',
        'children_of_atom',
        'acadia',
        'far_harbor',
    ];

    public const MAX_APPENDS = 6;
    public const MAX_APPENDS_PER_MILESTONE = 12;
    public const MAX_REQUIRES = 4;
    public const MAX_APPEND_TEXT = 400;
    public const MAX_RULES = 2000;

    public const SUBJECT_DEATH_RULE = 'subject-death';

    public const SOURCE_BUNDLED = 'bundled';
    public const SOURCE_OVERRIDE = 'override';
    public const SOURCE_AUTHORED = 'authored';
    public const SOURCE_PLUGIN = 'plugin';
    public const SOURCE_PLUGIN_OVERRIDE = 'plugin_override';

    private const RULE_ID_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,95}$/';
    private const PLUGIN_PATTERN = '/^[^\\\\\/:*?"<>|\x00-\x1F]{1,255}\.(esm|esp|esl)$/i';
    private const FORM_ID_PATTERN = '/^[0-9A-Fa-f]{6,8}$/';
    private const EDITOR_ID_PATTERN = '/^[A-Za-z0-9_]{1,128}$/';
    private const ALIAS_PATTERN = '/^[A-Za-z0-9_]{1,64}$/';

    /** @var array<string, list<array<string, mixed>>> active rules indexed by triggerKey() */
    private array $byKey = [];

    /**
     * @param list<array<string, mixed>> $rules Active rules that can fire.
     * @param array<string, array{rule: array<string, mixed>, raw: array<string, mixed>, source: string, status: string, origin: string, overridden: bool, plugin: ?string}> $listing
     * @param array<string, array<string, mixed>> $bundled Shipped stock rules by id.
     * @param array<string, array{plugin: string, rule: array<string, mixed>}> $pluginRules Plugin rules by id.
     */
    private function __construct(
        public readonly string $package,
        public readonly string $version,
        public readonly string $sha256,
        private readonly array $rules,
        private readonly array $listing,
        private readonly array $bundled,
        private readonly array $pluginRules,
    ) {
        foreach ($this->rules as $rule) {
            $this->byKey[self::triggerKey($rule['trigger'])][] = $rule;
        }
    }

    /**
     * Loads the shipped Fallout 4 stock rule package (244 K15 quest-stage rules).
     */
    public static function load(?string $path = null): self
    {
        $file = $path ?? self::BUNDLED_FILE;
        $questRules = QuestStageRules::load($file);
        $rawBytes = is_file($file) ? (string) file_get_contents($file) : '';
        $sha = hash('sha256', $rawBytes);

        $entries = [];
        $bundled = [];
        foreach ($questRules->rules() as $rawRule) {
            $normalized = self::check($rawRule);
            $id = (string) $normalized['id'];
            $bundled[$id] = $normalized;
            $entries[$id] = [
                'rule' => $normalized,
                'raw' => $normalized,
                'source' => self::SOURCE_BUNDLED,
                'status' => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE,
                'origin' => 'stock',
                'overridden' => false,
                'plugin' => null,
            ];
        }

        return self::build('fallout4-vanilla-k6', $questRules->version, $sha, $entries, $bundled, []);
    }

    /**
     * Returns the effective ruleset: shipped K6 stock rules + optional plugin rules + DB authored rules/overrides/disables.
     *
     * @param array<string, array{name?: string, rules: list<array<string, mixed>>}> $plugins
     */
    public static function current(?object $db = null, ?string $path = null, array $plugins = []): self
    {
        $authored = [];
        try {
            $authored = WorldKnowledgeUpdateRuleDao::current($db)->all();
        } catch (Throwable) {
            $authored = [];
        }

        return self::effective($authored, $path, $plugins);
    }

    /**
     * Pure composition of stock K6 rules, optional plugin rules, and authored DB rows.
     *
     * @param array<string, array{rule: array<string, mixed>, status: string, origin?: string, updated_at?: string}> $authored
     * @param array<string, array{name?: string, rules: list<array<string, mixed>>}> $plugins
     */
    public static function effective(array $authored, ?string $path = null, array $plugins = []): self
    {
        $stock = self::load($path);
        $bundled = $stock->bundled;
        $entries = $stock->listing;
        $pluginRules = [];

        foreach ($plugins as $pluginId => $plugin) {
            $pluginId = trim((string) $pluginId);
            if ($pluginId === '' || !is_array($plugin['rules'] ?? null)) {
                continue;
            }
            foreach ($plugin['rules'] as $rawRule) {
                try {
                    $checked = self::check($rawRule);
                } catch (InvalidArgumentException) {
                    continue;
                }
                $id = (string) $checked['id'];
                if (isset($bundled[$id]) || isset($pluginRules[$id])) {
                    continue;
                }
                $pluginRules[$id] = ['plugin' => $pluginId, 'rule' => $checked];
                $entries[$id] = [
                    'rule' => $checked,
                    'raw' => $checked,
                    'source' => self::SOURCE_PLUGIN,
                    'status' => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE,
                    'origin' => 'plugin',
                    'overridden' => false,
                    'plugin' => $pluginId,
                ];
            }
        }

        foreach ($authored as $row) {
            $raw = $row['rule'] ?? null;
            if (!is_array($raw)) {
                continue;
            }
            try {
                $checked = self::check($raw);
            } catch (InvalidArgumentException) {
                continue;
            }
            $id = (string) $checked['id'];
            $status = ($row['status'] ?? WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE) === WorldKnowledgeUpdateRuleDao::STATUS_DISABLED
                ? WorldKnowledgeUpdateRuleDao::STATUS_DISABLED
                : WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE;
            $origin = ($row['origin'] ?? WorldKnowledgeUpdateRuleDao::ORIGIN_MANUAL) === WorldKnowledgeUpdateRuleDao::ORIGIN_IMPORT
                ? WorldKnowledgeUpdateRuleDao::ORIGIN_IMPORT
                : WorldKnowledgeUpdateRuleDao::ORIGIN_MANUAL;

            if (isset($bundled[$id])) {
                $source = self::SOURCE_OVERRIDE;
                $overridden = true;
                $plugin = null;
            } elseif (isset($pluginRules[$id])) {
                $source = self::SOURCE_PLUGIN_OVERRIDE;
                $overridden = true;
                $plugin = $pluginRules[$id]['plugin'];
            } else {
                $source = self::SOURCE_AUTHORED;
                $overridden = false;
                $plugin = null;
            }

            $entries[$id] = [
                'rule' => $checked,
                'raw' => $checked,
                'source' => $source,
                'status' => $status,
                'origin' => $origin,
                'overridden' => $overridden,
                'plugin' => $plugin,
            ];
        }

        return self::build($stock->package, $stock->version, $stock->sha256, $entries, $bundled, $pluginRules);
    }

    /**
     * Adds synthesized actor_death rules for every subject-bound NPC whose death is not already covered.
     *
     * @param list<array{plugin: string, formid: string, topic: string}> $bindings
     */
    public function withSubjectDeaths(array $bindings): self
    {
        $entries = $this->listing;
        foreach ($bindings as $binding) {
            $plugin = trim((string) ($binding['plugin'] ?? ''));
            $formId = self::normalizeFormId((string) ($binding['formid'] ?? ''));
            $topic = \synthWorldKnowledgeNormalizeCanonicalTopic((string) ($binding['topic'] ?? ''));
            if ($plugin === '' || $formId === '' || $topic === '') {
                continue;
            }
            $trigger = [
                'kind' => self::KIND_ACTOR_DEATH,
                'plugin' => $plugin,
                'form_id' => $formId,
                'editor_id' => 'Subject_' . $formId,
            ];
            if (isset($this->byKey[self::triggerKey($trigger)])) {
                continue;
            }
            $ruleId = self::SUBJECT_DEATH_RULE . '.' . preg_replace('/[^a-z0-9_.-]+/', '_', strtolower($topic));
            $ruleId = substr($ruleId, 0, 96);
            if (isset($entries[$ruleId])) {
                continue;
            }
            $name = self::subjectName($topic);
            $rule = [
                'id' => $ruleId,
                'trigger' => $trigger,
                'appends' => [[
                    'topic' => $topic,
                    'basic_text' => "{$name} has died.",
                    'basic_tags' => null,
                    'advanced_text' => null,
                    'advanced_tags' => null,
                ]],
                'note' => "Automatic subject death rule for {$name}.",
            ];
            $entries[$ruleId] = [
                'rule' => $rule,
                'raw' => $rule,
                'source' => self::SOURCE_BUNDLED,
                'status' => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE,
                'origin' => 'stock',
                'overridden' => false,
                'plugin' => null,
            ];
        }

        return self::build($this->package, $this->version, $this->sha256, $entries, $this->bundled, $this->pluginRules);
    }

    /** Human display name derived from a canonical topic slug ("preston_garvey" -> "Preston Garvey"). */
    public static function subjectName(string $topic): string
    {
        $spaced = trim(str_replace('_', ' ', $topic));
        if ($spaced === '') {
            return '';
        }

        return mb_convert_case($spaced, MB_CASE_TITLE, 'UTF-8');
    }

    /** Whether dynamic World Knowledge appends currently reach NPC prompts (enabled AND not in shadow mode). */
    public static function appendsReachPrompts(?WorldKnowledgeGameplaySettings $settings = null): bool
    {
        $resolved = $settings ?? WorldKnowledgeGameplaySettings::load();

        return $resolved->updatesEnabled && !$resolved->updatesShadow;
    }

    /**
     * Relative game-time prefix ("Yesterday: ", "About 3 days ago: ", etc.).
     * Returns empty string when undated, when either timestamp is 0, or within the same game day.
     */
    public static function relativeTimePrefix(int $nowGamets, int $eventGamets, bool $dated = true): string
    {
        if (!$dated || $nowGamets <= 0 || $eventGamets <= 0 || $eventGamets >= $nowGamets) {
            return '';
        }
        $days = intdiv($nowGamets - $eventGamets, GameplayKnowledge::GAMETS_PER_DAY);
        if ($days < 1) {
            return '';
        }
        if ($days === 1) {
            return 'Yesterday: ';
        }
        if ($days < 30) {
            return "About {$days} days ago: ";
        }
        if ($days < 60) {
            return 'About a month ago: ';
        }
        if ($days < 365) {
            $months = intdiv($days, 30);

            return "About {$months} months ago: ";
        }

        return 'Over a year ago: ';
    }

    /**
     * Validates and normalizes one rule (stock, plugin, or authored).
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    public static function check(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new InvalidArgumentException('A rule must be a JSON object.');
        }
        $allowed = ['id', 'trigger', 'appends', 'note', 'sources'];
        $extra = array_diff(array_keys($raw), $allowed);
        if ($extra !== []) {
            throw new InvalidArgumentException('Unknown rule field(s): ' . implode(', ', $extra) . '.');
        }
        $id = $raw['id'] ?? null;
        if (!is_string($id) || preg_match(self::RULE_ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Rule id must be 1..96 lowercase letters, digits, dots, hyphens, or underscores.');
        }
        $trigger = self::validateTrigger($raw['trigger'] ?? null, $id);
        $appends = self::validateAppends($raw['appends'] ?? null, $id);
        $note = null;
        if (array_key_exists('note', $raw) && $raw['note'] !== null) {
            if (!is_string($raw['note']) || mb_strlen($raw['note'], 'UTF-8') > 400 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw['note']) === 1) {
                throw new InvalidArgumentException("Invalid note on rule {$id}.");
            }
            $trimmed = trim($raw['note']);
            $note = $trimmed !== '' ? $trimmed : null;
        }

        $out = [
            'id' => $id,
            'trigger' => $trigger,
            'appends' => $appends,
        ];
        if ($note !== null) {
            $out['note'] = $note;
        }
        if (isset($raw['sources']) && is_array($raw['sources'])) {
            $out['sources'] = array_values(array_filter($raw['sources'], 'is_string'));
        }

        return $out;
    }

    /**
     * Canonical trigger lookup key across all trigger kinds.
     *
     * @param array<string, mixed> $trigger
     */
    public static function triggerKey(array $trigger): string
    {
        $kind = self::canonicalKind((string) ($trigger['kind'] ?? ''));
        $plugin = mb_strtolower(trim((string) ($trigger['plugin'] ?? '')), 'UTF-8');
        $formId = self::normalizeFormId((string) ($trigger['form_id'] ?? ''));

        return match ($kind) {
            self::KIND_QUEST_STAGE => self::KIND_QUEST_STAGE . '|' . $plugin . '|' . $formId . '|' . (int) ($trigger['stage'] ?? 0),
            self::KIND_ACTOR_DEATH => self::KIND_ACTOR_DEATH . '|' . $plugin . '|' . $formId,
            self::KIND_FACTION_CONTROL => self::KIND_FACTION_CONTROL . '|' . $plugin . '|' . $formId . '|' . strtolower(trim((string) ($trigger['owner'] ?? ''))),
            self::KIND_HOUSE_OWNED => self::KIND_HOUSE_OWNED . '|' . $plugin . '|' . $formId,
            default => $kind . '|' . $plugin . '|' . $formId,
        };
    }

    public static function questStageKey(string $plugin, string $formId, int $stage): string
    {
        return self::KIND_QUEST_STAGE . '|' . mb_strtolower(trim($plugin), 'UTF-8') . '|' . self::normalizeFormId($formId) . '|' . $stage;
    }

    public static function actorDeathKey(string $plugin, string $formId): string
    {
        return self::KIND_ACTOR_DEATH . '|' . mb_strtolower(trim($plugin), 'UTF-8') . '|' . self::normalizeFormId($formId);
    }

    public static function factionControlKey(string $plugin, string $formId, string $owner): string
    {
        return self::KIND_FACTION_CONTROL . '|' . mb_strtolower(trim($plugin), 'UTF-8') . '|' . self::normalizeFormId($formId) . '|' . strtolower(trim($owner));
    }

    public static function houseOwnedKey(string $plugin, string $formId): string
    {
        return self::KIND_HOUSE_OWNED . '|' . mb_strtolower(trim($plugin), 'UTF-8') . '|' . self::normalizeFormId($formId);
    }

    /** Normalizes a 6-to-8 hex digit local FormID to 8-char uppercase zero-padded hex. */
    public static function normalizeFormId(string $formId): string
    {
        $clean = strtoupper(trim($formId));
        if (str_starts_with($clean, '0X')) {
            $clean = substr($clean, 2);
        }
        if (preg_match('/^[0-9A-F]{6,8}$/', $clean) !== 1) {
            return '';
        }

        return str_pad($clean, 8, '0', STR_PAD_LEFT);
    }

    /** Maps synonym trigger kinds to their canonical kind. */
    public static function canonicalKind(string $kind): string
    {
        return match (strtolower(trim($kind))) {
            self::KIND_SETTLEMENT_CONTROL => self::KIND_FACTION_CONTROL,
            self::KIND_PLAYER_HOME => self::KIND_HOUSE_OWNED,
            default => strtolower(trim($kind)),
        };
    }

    /** @return list<array<string, mixed>> Every active rule. */
    public function rules(): array
    {
        return $this->rules;
    }

    /** @return array<string, array{rule: array<string, mixed>, raw: array<string, mixed>, source: string, status: string, origin: string, overridden: bool, plugin: ?string}> */
    public function listing(): array
    {
        return $this->listing;
    }

    /** @return array<string, mixed>|null */
    public function bundledRule(string $id): ?array
    {
        return $this->bundled[$id] ?? null;
    }

    /** @return array{plugin: string, rule: array<string, mixed>}|null */
    public function pluginRule(string $id): ?array
    {
        return $this->pluginRules[$id] ?? null;
    }

    /**
     * Returns another active rule ID that shares the exact same plain (unconditioned) trigger, or null.
     *
     * @param array<string, mixed> $trigger
     */
    public function sameTrigger(array $trigger, string $exceptId): ?string
    {
        if (!self::isPlainTrigger($trigger)) {
            return null;
        }
        $key = self::triggerKey($trigger);
        foreach ($this->byKey[$key] ?? [] as $rule) {
            if ($rule['id'] !== $exceptId && self::isPlainTrigger($rule['trigger'])) {
                return (string) $rule['id'];
            }
        }

        return null;
    }

    /** @return list<string> Every canonical topic referenced across active rules, sorted. */
    public function topics(): array
    {
        $topics = [];
        foreach ($this->rules as $rule) {
            foreach ($rule['appends'] as $append) {
                $topics[$append['topic']] = true;
            }
        }
        $list = array_keys($topics);
        sort($list);

        return $list;
    }

    /**
     * Returns referenced topics absent from $catalogTopics.
     *
     * @param array<string, true>|list<string> $catalogTopics
     * @return list<string>
     */
    public function missingTopics(array $catalogTopics): array
    {
        $known = array_is_list($catalogTopics) ? array_fill_keys($catalogTopics, true) : $catalogTopics;
        $missing = [];
        foreach ($this->topics() as $topic) {
            if (!isset($known[$topic])) {
                $missing[] = $topic;
            }
        }

        return $missing;
    }

    /**
     * Evaluates active rules whose trigger key is in $newKeys against all $held milestone keys.
     *
     * @param list<string> $newKeys Trigger keys to evaluate.
     * @param array<string, true|int> $held All reached trigger keys for the playthrough.
     * @param array<string, true> $failedKeys Trigger keys whose milestone has failed = true.
     * @param array<string, array{log_entry?: ?string, aliases?: array<string, string>}> $metaByKey
     * @return list<array{rule_id: string, trigger_key: string, append_index: int, append: array<string, mixed>}>
     */
    public function matches(array $newKeys, array $held, array $failedKeys = [], array $metaByKey = []): array
    {
        $matched = [];
        $seen = [];
        foreach ($newKeys as $key) {
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $perMilestoneCount = 0;
            foreach ($this->byKey[$key] ?? [] as $rule) {
                $trigger = $rule['trigger'];
                if (!self::conditionsMet($trigger, $key, $held, $failedKeys, $metaByKey[$key] ?? [])) {
                    continue;
                }
                foreach ($rule['appends'] as $idx => $append) {
                    if ($perMilestoneCount >= self::MAX_APPENDS_PER_MILESTONE) {
                        break 2;
                    }
                    $matched[] = [
                        'rule_id' => (string) $rule['id'],
                        'trigger_key' => $key,
                        'append_index' => (int) $idx,
                        'append' => $append,
                    ];
                    $perMilestoneCount++;
                }
            }
        }

        return $matched;
    }

    /**
     * Checks whether a single rule's trigger and all its conditions are satisfied by $held / $failedKeys.
     *
     * @param array<string, mixed> $trigger
     * @param array<string, true|int> $held
     * @param array<string, true> $failedKeys
     * @param array{log_entry?: ?string, aliases?: array<string, string>} $meta
     */
    public static function conditionsMet(array $trigger, string $key, array $held, array $failedKeys = [], array $meta = []): bool
    {
        if (!isset($held[$key])) {
            return false;
        }
        $isFailed = isset($failedKeys[$key]);
        if (($trigger['require_not_failed'] ?? false) === true && $isFailed) {
            return false;
        }
        if (($trigger['on_failed'] ?? false) === true && !$isFailed) {
            return false;
        }
        foreach (is_array($trigger['requires'] ?? null) ? $trigger['requires'] : [] as $required) {
            if (!is_array($required)) {
                return false;
            }
            $reqKey = self::questStageKey(
                (string) ($required['plugin'] ?? ''),
                (string) ($required['form_id'] ?? ''),
                (int) ($required['stage'] ?? -1)
            );
            if (!isset($held[$reqKey])) {
                return false;
            }
        }
        if (is_string($trigger['log_entry'] ?? null) && $trigger['log_entry'] !== '') {
            $logEntry = (string) ($meta['log_entry'] ?? '');
            if ($logEntry === '' || !str_contains(mb_strtolower($logEntry, 'UTF-8'), mb_strtolower($trigger['log_entry'], 'UTF-8'))) {
                return false;
            }
        }
        if (is_array($trigger['alias_match'] ?? null) && $trigger['alias_match'] !== []) {
            $reported = is_array($meta['aliases'] ?? null) ? $meta['aliases'] : [];
            foreach ($trigger['alias_match'] as $alias => $expected) {
                $actual = (string) ($reported[$alias] ?? '');
                if ($actual === '' || strcasecmp($actual, (string) $expected) !== 0) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, array{rule: array<string, mixed>, raw: array<string, mixed>, source: string, status: string, origin: string, overridden: bool, plugin: ?string}> $entries
     * @param array<string, array<string, mixed>> $bundled
     * @param array<string, array{plugin: string, rule: array<string, mixed>}> $pluginRules
     */
    private static function build(
        string $package,
        string $version,
        string $sha,
        array $entries,
        array $bundled,
        array $pluginRules
    ): self {
        $active = [];
        foreach ($entries as $entry) {
            if ($entry['status'] === WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE) {
                $active[] = $entry['rule'];
            }
        }

        return new self($package, $version, $sha, $active, $entries, $bundled, $pluginRules);
    }

    /**
     * @param array<string, mixed> $trigger
     */
    private static function isPlainTrigger(array $trigger): bool
    {
        return ($trigger['requires'] ?? []) === []
            && ($trigger['require_not_failed'] ?? false) !== true
            && ($trigger['on_failed'] ?? false) !== true
            && !isset($trigger['log_entry'])
            && ($trigger['alias_match'] ?? []) === [];
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    private static function validateTrigger(mixed $trigger, string $id): array
    {
        if (!is_array($trigger)) {
            throw new InvalidArgumentException("Rule {$id} requires a trigger object.");
        }
        $rawKind = is_string($trigger['kind'] ?? null) ? strtolower(trim($trigger['kind'])) : '';
        $kind = self::canonicalKind($rawKind);
        $validKinds = [self::KIND_QUEST_STAGE, self::KIND_ACTOR_DEATH, self::KIND_FACTION_CONTROL, self::KIND_HOUSE_OWNED];
        if (!in_array($kind, $validKinds, true)) {
            throw new InvalidArgumentException("Unsupported trigger kind on rule {$id}.");
        }

        $plugin = $trigger['plugin'] ?? null;
        if (!is_string($plugin) || preg_match(self::PLUGIN_PATTERN, $plugin) !== 1) {
            throw new InvalidArgumentException("Invalid trigger plugin on rule {$id}.");
        }
        $formIdRaw = $trigger['form_id'] ?? null;
        if (!is_string($formIdRaw) || preg_match(self::FORM_ID_PATTERN, $formIdRaw) !== 1) {
            throw new InvalidArgumentException("Invalid trigger form_id on rule {$id}.");
        }
        $formId = self::normalizeFormId($formIdRaw);
        if (in_array($formId, ['00000000', 'FFFFFFFF'], true)) {
            throw new InvalidArgumentException("Reserved trigger form_id on rule {$id}.");
        }
        $editorId = $trigger['editor_id'] ?? null;
        if (!is_string($editorId) || preg_match(self::EDITOR_ID_PATTERN, $editorId) !== 1) {
            throw new InvalidArgumentException("Invalid trigger editor_id on rule {$id}.");
        }

        $out = [
            'kind' => $kind,
            'plugin' => $plugin,
            'form_id' => $formId,
            'editor_id' => $editorId,
        ];

        if ($kind === self::KIND_QUEST_STAGE) {
            $allowed = ['kind', 'plugin', 'form_id', 'editor_id', 'stage', 'requires', 'require_not_failed', 'on_failed', 'log_entry', 'alias_match'];
            if (array_diff(array_keys($trigger), $allowed) !== []) {
                throw new InvalidArgumentException("Unknown quest_stage trigger field on rule {$id}.");
            }
            $stage = $trigger['stage'] ?? null;
            if (!is_int($stage) || $stage < 0 || $stage > 65535) {
                throw new InvalidArgumentException("Invalid quest stage on rule {$id}.");
            }
            $out['stage'] = $stage;

            if (array_key_exists('require_not_failed', $trigger)) {
                if (!is_bool($trigger['require_not_failed'])) {
                    throw new InvalidArgumentException("require_not_failed must be boolean on rule {$id}.");
                }
                if ($trigger['require_not_failed']) {
                    $out['require_not_failed'] = true;
                }
            }
            if (array_key_exists('on_failed', $trigger)) {
                if (!is_bool($trigger['on_failed'])) {
                    throw new InvalidArgumentException("on_failed must be boolean on rule {$id}.");
                }
                if ($trigger['on_failed']) {
                    $out['on_failed'] = true;
                }
            }
            if (($out['require_not_failed'] ?? false) && ($out['on_failed'] ?? false)) {
                throw new InvalidArgumentException("Rule {$id} cannot set both require_not_failed and on_failed.");
            }
            if (array_key_exists('requires', $trigger) && $trigger['requires'] !== null) {
                if (!is_array($trigger['requires']) || !array_is_list($trigger['requires']) || count($trigger['requires']) > self::MAX_REQUIRES) {
                    throw new InvalidArgumentException("Invalid requires list on rule {$id}.");
                }
                $reqs = [];
                foreach ($trigger['requires'] as $req) {
                    if (!is_array($req) || array_diff(array_keys($req), ['plugin', 'form_id', 'editor_id', 'stage']) !== []) {
                        throw new InvalidArgumentException("Invalid requires entry on rule {$id}.");
                    }
                    $rp = $req['plugin'] ?? null;
                    $rf = $req['form_id'] ?? null;
                    $re = $req['editor_id'] ?? null;
                    $rs = $req['stage'] ?? null;
                    if (!is_string($rp) || preg_match(self::PLUGIN_PATTERN, $rp) !== 1
                        || !is_string($rf) || preg_match(self::FORM_ID_PATTERN, $rf) !== 1
                        || !is_string($re) || preg_match(self::EDITOR_ID_PATTERN, $re) !== 1
                        || !is_int($rs) || $rs < 0 || $rs > 65535) {
                        throw new InvalidArgumentException("Invalid requires stage entry on rule {$id}.");
                    }
                    $reqs[] = [
                        'plugin' => $rp,
                        'form_id' => self::normalizeFormId($rf),
                        'editor_id' => $re,
                        'stage' => $rs,
                    ];
                }
                if ($reqs !== []) {
                    $out['requires'] = $reqs;
                }
            }
            if (array_key_exists('log_entry', $trigger) && $trigger['log_entry'] !== null) {
                if (!is_string($trigger['log_entry']) || trim($trigger['log_entry']) === '' || mb_strlen($trigger['log_entry'], 'UTF-8') > 200) {
                    throw new InvalidArgumentException("Invalid log_entry filter on rule {$id}.");
                }
                $out['log_entry'] = trim($trigger['log_entry']);
            }
            if (array_key_exists('alias_match', $trigger) && $trigger['alias_match'] !== null) {
                if (!is_array($trigger['alias_match']) || array_is_list($trigger['alias_match'])) {
                    throw new InvalidArgumentException("Invalid alias_match map on rule {$id}.");
                }
                $aliases = [];
                foreach ($trigger['alias_match'] as $k => $v) {
                    if (!is_string($k) || preg_match(self::ALIAS_PATTERN, $k) !== 1 || !is_string($v) || trim($v) === '' || mb_strlen($v, 'UTF-8') > 128) {
                        throw new InvalidArgumentException("Invalid alias_match entry on rule {$id}.");
                    }
                    $aliases[$k] = trim($v);
                }
                if ($aliases !== []) {
                    $out['alias_match'] = $aliases;
                }
            }
        } elseif ($kind === self::KIND_FACTION_CONTROL) {
            $allowed = ['kind', 'plugin', 'form_id', 'editor_id', 'owner', 'initial'];
            if (array_diff(array_keys($trigger), $allowed) !== []) {
                throw new InvalidArgumentException("Unknown faction_control trigger field on rule {$id}.");
            }
            $owner = is_string($trigger['owner'] ?? null) ? strtolower(trim($trigger['owner'])) : '';
            if (!in_array($owner, self::CONTROL_OWNERS, true)) {
                throw new InvalidArgumentException("Invalid faction/settlement owner on rule {$id}.");
            }
            $out['owner'] = $owner;
            if (array_key_exists('initial', $trigger) && $trigger['initial'] !== null) {
                $initial = is_string($trigger['initial']) ? strtolower(trim($trigger['initial'])) : '';
                if (!in_array($initial, self::CONTROL_OWNERS, true)) {
                    throw new InvalidArgumentException("Invalid initial owner on rule {$id}.");
                }
                $out['initial'] = $initial;
            }
        } else {
            $allowed = ['kind', 'plugin', 'form_id', 'editor_id'];
            if (array_diff(array_keys($trigger), $allowed) !== []) {
                throw new InvalidArgumentException("Unknown {$kind} trigger field on rule {$id}.");
            }
        }

        return $out;
    }

    /**
     * @return list<array{topic: string, basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string}>
     * @throws InvalidArgumentException
     */
    private static function validateAppends(mixed $appends, string $id): array
    {
        if (!is_array($appends) || !array_is_list($appends) || count($appends) < 1 || count($appends) > self::MAX_APPENDS) {
            throw new InvalidArgumentException("Rule {$id} must define 1 to " . self::MAX_APPENDS . ' appends.');
        }
        $allowed = ['topic', 'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags'];
        $result = [];
        foreach ($appends as $append) {
            if (!is_array($append) || array_diff(array_keys($append), $allowed) !== []) {
                throw new InvalidArgumentException("Invalid append entry on rule {$id}.");
            }
            $rawTopic = $append['topic'] ?? null;
            if (!is_string($rawTopic) || trim($rawTopic) === '') {
                throw new InvalidArgumentException("Missing append topic on rule {$id}.");
            }
            $topic = WorldKnowledgeValues::validateTopic($rawTopic);
            $basicText = self::validateAppendText($append['basic_text'] ?? null, 'basic_text', $id);
            $advancedText = self::validateAppendText($append['advanced_text'] ?? null, 'advanced_text', $id);
            $basicTags = WorldKnowledgeValues::validateTags($append['basic_tags'] ?? null, 'basic_tags', 'basic', false);
            $advancedTags = WorldKnowledgeValues::validateTags($append['advanced_tags'] ?? null, 'advanced_tags', 'advanced', false);

            if ($basicText === null && $advancedText === null && $basicTags === null && $advancedTags === null) {
                throw new InvalidArgumentException("Append on rule {$id} for {$topic} must set text or tags.");
            }
            $result[] = [
                'topic' => $topic,
                'basic_text' => $basicText,
                'basic_tags' => $basicTags,
                'advanced_text' => $advancedText,
                'advanced_tags' => $advancedTags,
            ];
        }

        return $result;
    }

    private static function validateAppendText(mixed $value, string $field, string $id): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string on rule {$id}.");
        }
        $text = trim($value);
        if (mb_strlen($text, 'UTF-8') > self::MAX_APPEND_TEXT || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
            throw new InvalidArgumentException("{$field} on rule {$id} must be 1.." . self::MAX_APPEND_TEXT . ' printable characters.');
        }

        return $text;
    }

    /** Resolves a Doctrine DBAL Connection from Database::getEntityManager() or a legacy session handle. */
    public static function connection(?object $db = null): \Doctrine\DBAL\Connection
    {
        try {
            return \Synth\Core\DbManager\Database::getEntityManager()->getConnection();
        } catch (\LogicException) {
            $session = $db ?? (is_object(\Synth\Bootstrap::db() ?? null) ? \Synth\Bootstrap::db() : null);
            if ($session === null) {
                throw new \RuntimeException('No database connection is available.');
            }

            return \Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($session)->getConnection();
        }
    }

    /** Unions one or more comma-separated tag lists into a single canonical comma-separated string. */
    public static function mergeTags(?string ...$lists): string
    {
        $seen = [];
        foreach ($lists as $list) {
            foreach (WorldKnowledgeValues::parseTags($list) as $tag) {
                $seen[$tag] = true;
            }
        }

        return implode(', ', array_keys($seen));
    }

    /**
     * Merges dynamic access tags onto an article level's base knowledge class without narrowing an
     * unrestricted level (empty base or denial-only base with zero positive tags).
     * Positive dynamic grants only append when the base level already carries positive restriction tags;
     * explicit '!denial' dynamic tags are always preserved.
     */
    public static function mergeAccessTags(?string $baseClasses, ?string $dynamicTags): string
    {
        $base = WorldKnowledgeValues::parseTags($baseClasses);
        $dynamic = WorldKnowledgeValues::parseTags($dynamicTags);
        if ($dynamic === []) {
            return implode(', ', $base);
        }
        $baseHasPositive = false;
        foreach ($base as $tag) {
            if (!str_starts_with($tag, '!')) {
                $baseHasPositive = true;
                break;
            }
        }
        $seen = array_fill_keys($base, true);
        foreach ($dynamic as $tag) {
            if ($baseHasPositive || str_starts_with($tag, '!')) {
                $seen[$tag] = true;
            }
        }

        return implode(', ', array_keys($seen));
    }

    /**
     * Returns subject bindings (loaded plugins when core_plugins is populated, else all core_worldknowledge_subject rows).
     *
     * @return list<array{plugin: string, formid: string, topic: string}>
     */
    public static function allSubjects(?object $db = null): array
    {
        $loaded = \Synth\Core\Entities\System\WorldKnowledgeSubject::loadedBindings($db);
        if ($loaded !== []) {
            return $loaded;
        }
        $rows = self::connection($db)->fetchAllAssociative(
            'SELECT plugin, formid, topic FROM public.core_worldknowledge_subject ORDER BY plugin, formid'
        );

        return array_map(static fn (array $r): array => [
            'plugin' => (string) $r['plugin'],
            'formid' => (string) $r['formid'],
            'topic' => (string) $r['topic'],
        ], $rows);
    }
}
