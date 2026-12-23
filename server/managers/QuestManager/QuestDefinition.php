<?php

/**
 * Validates and normalizes a v1 authored quest definition (chevo's QuestAuthoring\QuestDefinition, in Fallout 4 terms).
 *
 * The accepted shape is
 * {"version":1,"title":"...","briefing":"...","steps":[{"id":"talk","objective":"...",
 *   "trigger":{"type":"dialogue_intent","character_id":42,"intent":"..."},"reward":{...}}],
 *  "cast":[42,43],"topics":[{"name":"...","character_id":42,"info":"..."}]}.
 * version, title, briefing and steps are required; cast, topics and a step's reward are optional and an empty one is
 * dropped. No other key is allowed, so a definition carries no action, effect or code. character_id is a
 * core_actor_identity id of the quest's playthrough that the caller allows; names are never matched.
 *
 * - A step is done when the player conveys its trigger intent to its trigger NPC (AuthoredQuestProgression). Steps run in
 *   order; the quest is complete after the last.
 * - cast lists NPCs who know the quest without being a step's NPC. Every step NPC and topic giver knows it too.
 * - A topic is something one NPC who knows the quest can tell the player about it.
 * - A step's reward is paid by that step's NPC from its own inventory through the existing GiveCapsTo or GiveItemTo
 *   action, once the step is done and rewards are switched on: {"kind":"caps","amount":1..1000} or
 *   {"kind":"item","item":"<item name>","count":1..20}. The item is matched by name against the NPC's inventory.
 */
declare(strict_types=1);

namespace Synth\Managers\QuestManager;

use InvalidArgumentException;

final class QuestDefinition
{
    public const VERSION = 1;
    public const TRIGGER_DIALOGUE_INTENT = 'dialogue_intent';
    public const MAX_STEPS = 8;
    public const MAX_CAST = 8;
    public const MAX_TOPICS = 8;
    // At most this many distinct NPCs per definition (core_ai_quest_definition_characters_check).
    public const MAX_CHARACTERS = 16;
    public const MAX_CHARACTER_ID = 2147483647;
    public const MAX_CAPS = 1000;
    public const MAX_ITEM_COUNT = 20;
    // Longest texts, in characters.
    public const MAX_TITLE_LENGTH = 120;
    public const MAX_BRIEFING_LENGTH = 2000;
    public const MAX_OBJECTIVE_LENGTH = 300;
    public const MAX_INTENT_LENGTH = 300;
    public const MAX_TOPIC_NAME_LENGTH = 80;
    public const MAX_TOPIC_INFO_LENGTH = 500;
    public const MAX_ITEM_NAME_LENGTH = 80;
    public const MAX_STEP_ID_LENGTH = 40;
    // Lowercase ASCII words joined by single "_" or "-".
    private const STEP_ID_PATTERN = '/\A[a-z0-9]+(?:[_-][a-z0-9]+)*\z/';

    /**
     * Returns the definition with texts trimmed and keys in canonical order.
     *
     * @param list<int> $allowedCharacterIds The NPC ids the definition may name.
     * @return array<string, mixed>
     * @throws InvalidArgumentException "<path> <problem>" when anything is missing, extra, of the wrong type or out of bounds.
     */
    public static function normalize(mixed $definition, array $allowedCharacterIds): array
    {
        $allowed = array_fill_keys($allowedCharacterIds, true);
        self::requireKeys($definition, ['version', 'title', 'briefing', 'steps'], ['cast', 'topics'], '$');
        if ($definition['version'] !== self::VERSION) {
            throw self::invalid('version', 'must be the integer ' . self::VERSION);
        }
        $steps = $definition['steps'];
        if (!is_array($steps) || !array_is_list($steps) || $steps === [] || count($steps) > self::MAX_STEPS) {
            throw self::invalid('steps', 'must be a list of 1 to ' . self::MAX_STEPS . ' steps');
        }
        $normalized = [];
        $seen = [];
        foreach ($steps as $index => $step) {
            $path = "steps[{$index}]";
            self::requireKeys($step, ['id', 'objective', 'trigger'], ['reward'], $path);
            $id = $step['id'];
            if (!is_string($id) || strlen($id) > self::MAX_STEP_ID_LENGTH || preg_match(self::STEP_ID_PATTERN, $id) !== 1) {
                throw self::invalid("{$path}.id", 'must be a lowercase slug of at most ' . self::MAX_STEP_ID_LENGTH . ' characters');
            }
            if (isset($seen[$id])) {
                throw self::invalid("{$path}.id", 'repeats an earlier step id');
            }
            $seen[$id] = true;
            $trigger = $step['trigger'];
            self::requireKeys($trigger, ['type', 'character_id', 'intent'], [], "{$path}.trigger");
            if ($trigger['type'] !== self::TRIGGER_DIALOGUE_INTENT) {
                throw self::invalid("{$path}.trigger.type", "must be '" . self::TRIGGER_DIALOGUE_INTENT . "'");
            }
            $normalizedStep = [
                'id' => $id,
                'objective' => self::text($step['objective'], "{$path}.objective", self::MAX_OBJECTIVE_LENGTH, false),
                'trigger' => [
                    'type' => self::TRIGGER_DIALOGUE_INTENT,
                    'character_id' => self::character($trigger['character_id'], "{$path}.trigger.character_id", $allowed),
                    'intent' => self::text($trigger['intent'], "{$path}.trigger.intent", self::MAX_INTENT_LENGTH, false),
                ],
            ];
            if (array_key_exists('reward', $step)) {
                $normalizedStep['reward'] = self::reward($step['reward'], "{$path}.reward");
            }
            $normalized[] = $normalizedStep;
        }

        $result = [
            'version' => self::VERSION,
            'title' => self::text($definition['title'], 'title', self::MAX_TITLE_LENGTH, false),
            'briefing' => self::text($definition['briefing'], 'briefing', self::MAX_BRIEFING_LENGTH, true),
            'steps' => $normalized,
        ];
        $cast = self::cast($definition['cast'] ?? [], $allowed);
        if ($cast !== []) {
            $result['cast'] = $cast;
        }
        $topics = self::topics($definition['topics'] ?? [], $allowed);
        if ($topics !== []) {
            $result['topics'] = $topics;
        }
        if (count(self::characterIds($result)) > self::MAX_CHARACTERS) {
            throw self::invalid('$', 'names more than ' . self::MAX_CHARACTERS . ' NPCs');
        }

        return $result;
    }

    /**
     * Every NPC a normalized definition names (step NPCs, cast and topic givers), sorted: the NPCs who know the quest.
     *
     * @param array<string, mixed> $definition
     * @return list<int>
     */
    public static function characterIds(array $definition): array
    {
        $ids = $definition['cast'] ?? [];
        foreach ($definition['steps'] ?? [] as $step) {
            $ids[] = $step['trigger']['character_id'];
        }
        foreach ($definition['topics'] ?? [] as $topic) {
            $ids[] = $topic['character_id'];
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /** @return array{kind: string, amount: int}|array{kind: string, item: string, count: int} */
    private static function reward(mixed $reward, string $path): array
    {
        $kind = is_array($reward) ? ($reward['kind'] ?? null) : null;
        if ($kind === 'caps') {
            self::requireKeys($reward, ['kind', 'amount'], [], $path);

            return ['kind' => 'caps', 'amount' => self::count($reward['amount'], "{$path}.amount", self::MAX_CAPS)];
        }
        if ($kind === 'item') {
            self::requireKeys($reward, ['kind', 'item', 'count'], [], $path);

            return [
                'kind' => 'item',
                'item' => self::text($reward['item'], "{$path}.item", self::MAX_ITEM_NAME_LENGTH, false),
                'count' => self::count($reward['count'], "{$path}.count", self::MAX_ITEM_COUNT),
            ];
        }
        throw self::invalid("{$path}.kind", "must be 'caps' or 'item'");
    }

    /** @return list<int> */
    private static function cast(mixed $cast, array $allowed): array
    {
        if (!is_array($cast) || !array_is_list($cast) || count($cast) > self::MAX_CAST) {
            throw self::invalid('cast', 'must be a list of at most ' . self::MAX_CAST . ' NPC ids');
        }
        $ids = [];
        foreach ($cast as $index => $id) {
            $id = self::character($id, "cast[{$index}]", $allowed);
            if (in_array($id, $ids, true)) {
                throw self::invalid("cast[{$index}]", 'repeats an earlier NPC');
            }
            $ids[] = $id;
        }
        sort($ids);

        return $ids;
    }

    /** @return list<array{name: string, character_id: int, info: string}> */
    private static function topics(mixed $topics, array $allowed): array
    {
        if (!is_array($topics) || !array_is_list($topics) || count($topics) > self::MAX_TOPICS) {
            throw self::invalid('topics', 'must be a list of at most ' . self::MAX_TOPICS . ' topics');
        }
        $normalized = [];
        foreach ($topics as $index => $topic) {
            $path = "topics[{$index}]";
            self::requireKeys($topic, ['name', 'character_id', 'info'], [], $path);
            $normalized[] = [
                'name' => self::text($topic['name'], "{$path}.name", self::MAX_TOPIC_NAME_LENGTH, false),
                'character_id' => self::character($topic['character_id'], "{$path}.character_id", $allowed),
                'info' => self::text($topic['info'], "{$path}.info", self::MAX_TOPIC_INFO_LENGTH, true),
            ];
        }

        return $normalized;
    }

    private static function character(mixed $id, string $path, array $allowed): int
    {
        if (!is_int($id) || $id < 1 || $id > self::MAX_CHARACTER_ID) {
            throw self::invalid($path, 'must be a positive 32-bit integer');
        }
        if (!isset($allowed[$id])) {
            throw self::invalid($path, 'is not an NPC of this playthrough');
        }

        return $id;
    }

    private static function count(mixed $value, string $path, int $max): int
    {
        if (!is_int($value) || $value < 1 || $value > $max) {
            throw self::invalid($path, "must be an integer from 1 to {$max}");
        }

        return $value;
    }

    /**
     * Requires an object with every key of $required, and no key outside $required and $optional.
     *
     * @param list<string> $required
     * @param list<string> $optional
     * @phpstan-assert array<string, mixed> $value
     */
    private static function requireKeys(mixed $value, array $required, array $optional, string $path): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::invalid($path, 'must be a JSON object');
        }
        foreach ($required as $key) {
            if (!array_key_exists($key, $value)) {
                throw self::invalid($path === '$' ? $key : "{$path}.{$key}", 'is missing');
            }
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $required, true) && !in_array($key, $optional, true)) {
                throw self::invalid($path === '$' ? (string) $key : "{$path}.{$key}", 'is not allowed');
            }
        }
    }

    /**
     * The trimmed text: valid UTF-8, not blank, within $maxLength characters and free of control characters (line breaks
     * and tabs only where $multiline).
     */
    private static function text(mixed $value, string $path, int $maxLength, bool $multiline): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw self::invalid($path, 'must be UTF-8 text');
        }
        $text = trim($value);
        if (preg_match('/\A[\p{Z}\s]*\z/u', $text) === 1) {
            throw self::invalid($path, 'must not be blank');
        }
        if (mb_strlen($text, 'UTF-8') > $maxLength) {
            throw self::invalid($path, "must be at most {$maxLength} characters");
        }
        if (preg_match($multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $text) === 1) {
            throw self::invalid($path, 'must not contain control characters');
        }

        return $text;
    }

    private static function invalid(string $path, string $problem): InvalidArgumentException
    {
        return new InvalidArgumentException("{$path} {$problem}");
    }
}
