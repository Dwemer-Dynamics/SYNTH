<?php

/**
 * Reads the quest-stage rule package, data/fallout_quest_stage_rules.json (chevo's OghmaUpdateRules and its
 * skyrim-vanilla-v1 package, for Fallout 4): which quest stages change what the world knows, and what each appends.
 *
 * A rule names one trigger, a stage of one quest, and one to MAX_APPENDS appends. The quest is its plugin and 8-hex
 * local FormID, as core_quest_milestone keeps them; up to MAX_REQUIRES other quest stages may have to be reached as
 * well. An append adds a basic and/or an advanced text to one existing World Knowledge article, so who can read it
 * is that article level's audience: the public of a region, a faction's members, a person and their acquaintances.
 * Nothing in the format replaces or removes text. Texts name the Sole Survivor as {{player}}.
 *
 * The parsed file is kept per process. Nothing here reads the database; bin/quest-stage-rules.php verify checks the
 * package and that every append names a shipped article.
 */
declare(strict_types=1);

namespace Synth\Managers\QuestManager;

use UnexpectedValueException;

final class QuestStageRules
{
    public const PATH = __DIR__ . '/../../data/fallout_quest_stage_rules.json';
    public const SCHEMA = 'synth.quest.stage_rules.v1';
    public const KIND_QUEST_STAGE = 'quest_stage';
    public const MAX_RULES = 2000;
    public const MAX_APPENDS = 6;
    public const MAX_REQUIRES = 4;
    public const MAX_APPEND_TEXT = 400;
    private const MAX_BYTES = 1_000_000;
    private const RULE_ID_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,95}$/D';
    private const PLUGIN_PATTERN = '/^[^\\\\\/:*?"<>|\x00-\x1F]{1,255}\.(esm|esp|esl)$/Di';
    private const FORM_ID_PATTERN = '/^[0-9A-F]{8}$/D';
    private const EDITOR_ID_PATTERN = '/^[A-Za-z0-9_]{1,128}$/D';
    private const TOPIC_PATTERN = '/^[a-z0-9][a-z0-9_]{0,127}$/D';

    private static ?self $loaded = null;

    /**
     * @param list<array<string, mixed>> $rules The validated rules, as written.
     * @param array<string, list<int>> $byKey Rule indexes by trigger key (see key()).
     */
    private function __construct(public readonly string $version, private readonly array $rules, private readonly array $byKey)
    {
    }

    /**
     * Returns the package at $path, read once per process for the bundled file.
     *
     * @throws UnexpectedValueException When the file is unreadable or a rule is malformed.
     */
    public static function load(string $path = self::PATH): self
    {
        if ($path === self::PATH && self::$loaded !== null) {
            return self::$loaded;
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_BYTES) {
            throw new UnexpectedValueException('quest_stage_rules_unreadable');
        }
        $package = json_decode($raw, true, 16);
        if (!is_array($package) || ($package['schema'] ?? null) !== self::SCHEMA || !is_string($package['content_version'] ?? null)
            || !is_array($package['rules'] ?? null) || !array_is_list($package['rules']) || count($package['rules']) > self::MAX_RULES) {
            throw new UnexpectedValueException('quest_stage_rules_invalid');
        }
        $ids = [];
        $byKey = [];
        foreach ($package['rules'] as $index => $rule) {
            $id = is_array($rule) ? ($rule['id'] ?? null) : null;
            if (!is_string($id) || preg_match(self::RULE_ID_PATTERN, $id) !== 1 || isset($ids[$id])
                || array_diff(array_keys($rule), ['id', 'trigger', 'appends', 'sources']) !== []) {
                throw new UnexpectedValueException('quest_stage_rule_invalid:' . $index);
            }
            $ids[$id] = true;
            $trigger = self::stage($rule['trigger'] ?? null, true, $id);
            foreach ($trigger['requires'] ?? [] as $required) {
                self::stage($required, false, $id);
            }
            self::appends($rule['appends'] ?? null, $id);
            // Sources are the permanent revision links of the pages a rule was adapted from (attribution, not runtime).
            foreach ($rule['sources'] ?? [] as $url) {
                if (!is_string($url) || strlen($url) > 2048 || !str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
                    throw new UnexpectedValueException('quest_stage_rule_source_invalid:' . $id);
                }
            }
            $byKey[self::key($trigger['plugin'], $trigger['form_id'], $trigger['stage'])][] = $index;
        }
        $parsed = new self($package['content_version'], $package['rules'], $byKey);
        if ($path === self::PATH) {
            self::$loaded = $parsed;
        }

        return $parsed;
    }

    /** The trigger key of one quest stage: the plugin in lower case, the local FormID in upper case and the stage. */
    public static function key(string $plugin, string $formId, int $stage): string
    {
        return mb_strtolower($plugin, 'UTF-8') . '|' . strtoupper($formId) . '|' . $stage;
    }

    /**
     * The rules a reached quest stage fires: those it triggers whose required stages are all reached too.
     *
     * @param array<string, true> $reached Trigger keys (key()) of every stage the playthrough has reached.
     * @return list<array<string, mixed>>
     */
    public function fired(string $plugin, string $formId, int $stage, array $reached = []): array
    {
        $fired = [];
        foreach ($this->byKey[self::key($plugin, $formId, $stage)] ?? [] as $index) {
            $rule = $this->rules[$index];
            foreach ($rule['trigger']['requires'] ?? [] as $required) {
                if (!isset($reached[self::key($required['plugin'], $required['form_id'], $required['stage'])])) {
                    continue 2;
                }
            }
            $fired[] = $rule;
        }

        return $fired;
    }

    /**
     * Every quest stage a rule names, required stages included: what a watch would ask the game to report.
     *
     * @return list<string> Trigger keys (key()), sorted.
     */
    public function watched(): array
    {
        $keys = array_fill_keys(array_keys($this->byKey), true);
        foreach ($this->rules as $rule) {
            foreach ($rule['trigger']['requires'] ?? [] as $required) {
                $keys[self::key($required['plugin'], $required['form_id'], $required['stage'])] = true;
            }
        }
        $keys = array_keys($keys);
        sort($keys);

        return $keys;
    }

    /** @return list<array<string, mixed>> Every rule, as written. */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * Checks one quest stage reference; a trigger also carries its kind and may carry requires.
     *
     * @return array{plugin: string, form_id: string, editor_id: string, stage: int, requires?: list<array<string, mixed>>}
     */
    private static function stage(mixed $stage, bool $trigger, string $id): array
    {
        $allowed = $trigger ? ['kind', 'plugin', 'form_id', 'editor_id', 'stage', 'requires'] : ['plugin', 'form_id', 'editor_id', 'stage'];
        if (!is_array($stage) || array_diff(array_keys($stage), $allowed) !== []
            || ($trigger && ($stage['kind'] ?? null) !== self::KIND_QUEST_STAGE)
            || !is_string($stage['plugin'] ?? null) || preg_match(self::PLUGIN_PATTERN, $stage['plugin']) !== 1
            || !is_string($stage['form_id'] ?? null) || preg_match(self::FORM_ID_PATTERN, $stage['form_id']) !== 1
            || in_array($stage['form_id'], ['00000000', 'FFFFFFFF'], true)
            || !is_string($stage['editor_id'] ?? null) || preg_match(self::EDITOR_ID_PATTERN, $stage['editor_id']) !== 1
            || !is_int($stage['stage'] ?? null) || $stage['stage'] < 0 || $stage['stage'] > 65535
            || (isset($stage['requires']) && (!is_array($stage['requires']) || !array_is_list($stage['requires'])
                || count($stage['requires']) < 1 || count($stage['requires']) > self::MAX_REQUIRES))) {
            throw new UnexpectedValueException('quest_stage_rule_trigger_invalid:' . $id);
        }

        return $stage;
    }

    /** Checks a rule's appends: one to MAX_APPENDS, each one topic with a basic and/or an advanced text. */
    private static function appends(mixed $appends, string $id): void
    {
        if (!is_array($appends) || !array_is_list($appends) || count($appends) < 1 || count($appends) > self::MAX_APPENDS) {
            throw new UnexpectedValueException('quest_stage_rule_appends_invalid:' . $id);
        }
        foreach ($appends as $append) {
            $texts = is_array($append) ? array_intersect_key($append, ['basic_text' => true, 'advanced_text' => true]) : [];
            if ($texts === [] || array_diff(array_keys($append), ['topic', 'basic_text', 'advanced_text']) !== []
                || !is_string($append['topic'] ?? null) || preg_match(self::TOPIC_PATTERN, $append['topic']) !== 1) {
                throw new UnexpectedValueException('quest_stage_rule_append_invalid:' . $id);
            }
            foreach ($texts as $text) {
                if (!is_string($text) || trim($text) === '' || mb_strlen($text, 'UTF-8') > self::MAX_APPEND_TEXT
                    || preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
                    throw new UnexpectedValueException('quest_stage_rule_append_invalid:' . $id);
                }
            }
        }
    }
}
