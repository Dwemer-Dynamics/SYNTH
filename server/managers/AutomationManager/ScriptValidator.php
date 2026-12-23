<?php

/**
 * Checks an automation script and turns it into the stored program.
 *
 * A script is a list of nodes. NPC steps: travel, stay, approach, give, follow_player, sit, go_home, go_to_bed, say,
 * stand, and wait. Blocks: if/else, repeat (times or until), wait_until and parallel. Services: decide (a decision model
 * picks one option), ask (a short model answer), remember (a private note for an NPC), event (something to record),
 * state (a short public fact) and narrate (the private narrator speaks). Plus set and log. There is no node that runs code, a console command, a file or a
 * network call, and unknown node types are refused.
 *
 * The caps keep one script bounded. Every refusal is an InvalidArgumentException that names the node by its path
 * (program[2].then[0].text) and the fix.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;

final class ScriptValidator
{
    public const MAX_NODES = 200;
    public const MAX_DEPTH = 6;
    public const MAX_BRANCHES = 6;
    public const MAX_TIMES = 100;
    public const MAX_UNTIL = 500;
    public const MAX_CONDITION_DEPTH = 3;
    public const MAX_CONDITION_READS = 8;
    public const MAX_VARS = 50;
    public const MAX_NPCS = 8;
    public const MAX_LIST = 128;
    public const MAX_WAIT_SECONDS = 3600;
    public const MAX_WATCH_SECONDS = 3600;
    public const MIN_POLL_MS = 250;
    public const MAX_TEXT = 2000;
    public const MAX_PROMPT = 1000;
    public const MAX_SAY = 300;
    public const MAX_NARRATION = 500;
    public const MAX_MINUTES = 2880;
    public const MAX_RETRIES = 3;
    public const MAX_COUNT = 100;
    public const MIN_OPTIONS = 2;
    public const MAX_OPTIONS = 8;
    public const MAX_OPTION_LENGTH = 60;
    public const MAX_ASK_WORDS = 200;
    public const DEFAULT_ASK_WORDS = 40;
    public const MAX_STATE_MINUTES = 60;
    public const MAX_STATE_TEXT = 160;
    public const MAX_EVENT_FIELDS = 16;
    public const MAX_EVENT_ACTORS = 8;

    // Each step's time limit in game minutes (null = it ends by itself), default on_fail and default retries.
    private const STEPS = [
        'travel' => [360, 'retry', 2], 'stay' => [360, 'retry', 2], 'approach' => [60, 'retry', 2], 'give' => [60, 'retry', 2],
        'follow_player' => [30, 'retry', 2], 'sit' => [60, 'retry', 2], 'go_home' => [360, 'retry', 2], 'go_to_bed' => [360, 'retry', 2],
        'wait' => [null, 'skip', 0], 'say' => [null, 'skip', 0],
    ];
    public const TYPES = ['travel', 'stay', 'wait', 'say', 'approach', 'give', 'follow_player', 'sit', 'go_home', 'go_to_bed', 'stand',
        'set', 'log', 'if', 'repeat', 'wait_until', 'parallel', 'decide', 'ask', 'remember', 'event', 'state', 'narrate'];
    // Steps whose NPC may be one a variable holds ({"actor": {"var": name}}).
    private const VARIABLE_ACTORS = ['approach', 'follow_player', 'sit', 'stand'];
    // Live facts a condition may read, about the player and the clock, and about one NPC.
    public const READS = ['player.in_combat', 'player.interior', 'player.location', 'game.hour', 'game.day'];
    public const NPC_READS = ['npc.loaded', 'npc.alive', 'npc.in_combat', 'npc.hostile', 'npc.follower', 'npc.distance', 'npc.sees_player', 'npc.location'];
    public const PLUGIN_EVENT = '/\Aplugin\.[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}\z/';
    private const OPERATORS = ['==', '!=', '<', '<=', '>', '>='];

    private int $nodes = 0;
    /** @var array<int, string> NPC id => name of every NPC whose movement or speech the script takes. */
    private array $claimed = [];
    /** @var array<int, true> Every NPC the script reads or moves. */
    private array $seen = [];
    /** @var array<string, true> */
    private array $vars = [];

    /** Without $names, NPC and place names are only checked as names (a plugin's script, checked with its manifest). */
    public function __construct(private readonly ?ScriptNames $names)
    {
    }

    /** @return array{program: list<array<string, mixed>>, actors: array<int, string>} */
    public function normalize(mixed $program): array
    {
        $this->nodes = 0;
        $this->claimed = $this->seen = $this->vars = [];
        $nodes = $this->block($program, 'program', 1);
        if ($nodes === []) {
            throw new InvalidArgumentException('program must be a list of at least one step.');
        }

        return ['program' => $nodes, 'actors' => $this->claimed];
    }

    /** @return list<array<string, mixed>> */
    private function block(mixed $list, string $path, int $depth): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidArgumentException("{$path} must be a list of steps.");
        }
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException("{$path}: blocks may nest at most ".self::MAX_DEPTH.' deep.');
        }
        $nodes = [];
        foreach ($list as $index => $node) {
            $nodes[] = $this->node($node, "{$path}[{$index}]", $depth);
        }

        return $nodes;
    }

    /** @return array<string, mixed> */
    private function node(mixed $node, string $path, int $depth): array
    {
        if (++$this->nodes > self::MAX_NODES) {
            throw new InvalidArgumentException('A script may have at most '.self::MAX_NODES.' steps.');
        }
        $type = is_array($node) ? ($node['type'] ?? null) : null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("{$path}: type must be one of ".implode(', ', self::TYPES).'.');
        }
        if ($type === 'wait' && array_key_exists('seconds', $node)) {
            return ['type' => 'sleep', 'path' => $path, 'seconds' => $this->number($node['seconds'], "{$path}.seconds", 1, self::MAX_WAIT_SECONDS)];
        }
        $onFail = $node['on_fail'] ?? null;
        if (!in_array($onFail, [null, 'abort', 'skip', 'retry'], true)) {
            throw new InvalidArgumentException("{$path}.on_fail must be abort, skip or retry.");
        }
        if (isset(self::STEPS[$type])) {
            return $this->step($node, $type, $path, $onFail);
        }
        $fields = match ($type) {
            'stand' => ['actor' => $this->actor($node, $path)],
            'set' => $this->set($node, $path),
            'log' => ['text' => $this->text($node['text'] ?? null, "{$path}.text", self::MAX_TEXT)],
            'if' => [
                'cond' => $this->condition($node['cond'] ?? null, "{$path}.cond"),
                'then' => $this->block($node['then'] ?? null, "{$path}.then", $depth + 1),
                'else' => array_key_exists('else', $node) ? $this->block($node['else'], "{$path}.else", $depth + 1) : [],
            ],
            'repeat' => $this->repeat($node, $path, $depth),
            'wait_until' => [
                'cond' => $this->condition($node['cond'] ?? null, "{$path}.cond"),
                'timeout_s' => $this->number($node['timeout_s'] ?? null, "{$path}.timeout_s", 1, self::MAX_WATCH_SECONDS),
                'poll_ms' => $this->number($node['poll_ms'] ?? 1000, "{$path}.poll_ms", self::MIN_POLL_MS, 60000),
            ],
            'parallel' => $this->parallel($node, $path, $depth),
            'decide' => $this->decide($node, $path),
            'ask' => [
                'prompt' => $this->text($node['prompt'] ?? null, "{$path}.prompt", self::MAX_PROMPT),
                'max_words' => $this->number($node['max_words'] ?? self::DEFAULT_ASK_WORDS, "{$path}.max_words", 1, self::MAX_ASK_WORDS),
                'into' => $this->variable($node['into'] ?? null, "{$path}.into", true),
            ],
            'remember' => [
                'npc' => $this->npc($node['npc'] ?? null, "{$path}.npc", false, false),
                'text' => $this->text($node['text'] ?? null, "{$path}.text", self::MAX_TEXT),
            ],
            'event' => $this->event($node, $path),
            'state' => $this->state($node, $path),
            'narrate' => $this->narrate($node, $path),
        };

        return ['type' => $type, 'path' => $path] + $fields
            + ['on_fail' => $onFail === 'skip' || ($onFail === null && $type === 'wait_until') ? 'skip' : 'abort'];
    }

    /** @param array<mixed> $node @return array{mode: string, text: string} */
    private function narrate(array $node, string $path): array
    {
        $mode = $node['mode'] ?? 'line';
        if (!in_array($mode, ['line', 'improvise'], true)) {
            throw new InvalidArgumentException("{$path}.mode must be line or improvise.");
        }

        return ['mode' => $mode, 'text' => $this->text($node['text'] ?? null, "{$path}.text", $mode === 'line' ? self::MAX_NARRATION : self::MAX_PROMPT)];
    }

    /** One NPC step, with its own retry rule and time limit. @param array<mixed> $node @return array<string, mixed> */
    private function step(array $node, string $type, string $path, ?string $onFail): array
    {
        [$timeout, $defaultFail, $defaultRetries] = self::STEPS[$type];
        $fields = match ($type) {
            'travel' => ['place' => $this->place($node['place'] ?? null, "{$path}.place")],
            'stay' => ['place' => $this->place($node['place'] ?? null, "{$path}.place"),
                'minutes' => $this->number($node['minutes'] ?? null, "{$path}.minutes", 1, self::MAX_MINUTES)],
            'wait' => ['minutes' => $this->number($node['minutes'] ?? null, "{$path}.minutes", 1, self::MAX_MINUTES)],
            'say' => ['text' => $this->text($node['text'] ?? null, "{$path}.text", self::MAX_SAY), 'mode' => $node['mode'] ?? 'line'],
            'approach' => ['target' => $this->target($node, $path)],
            'give' => ['target' => $this->target($node, $path), 'item' => $this->text($node['item'] ?? null, "{$path}.item", 200),
                'count' => $this->number($node['count'] ?? 1, "{$path}.count", 1, self::MAX_COUNT)],
            default => [],
        };
        if ($type === 'say' && !in_array($fields['mode'], ['line', 'improvise'], true)) {
            throw new InvalidArgumentException("{$path}.mode must be line or improvise.");
        }
        $retries = $this->number($node['retries'] ?? $defaultRetries, "{$path}.retries", 0, self::MAX_RETRIES);
        $rule = $onFail ?? $defaultFail;
        $actor = $type === 'wait' ? null : $this->actor($node, $path);
        if ($actor !== null && isset($fields['target']['npc'], $actor['npc']) && $actor['npc'] > 0 && $fields['target']['npc'] === $actor['npc']) {
            throw new InvalidArgumentException("{$path}: the NPC and the target are the same.");
        }

        return ['type' => $type, 'path' => $path, 'actor' => $actor, 'step' => ['type' => $type] + $fields + [
            'on_fail' => $rule,
            'retries' => $rule === 'retry' ? max(1, $retries) : 0,
            'timeout_minutes' => $timeout === null ? null : $this->number($node['timeout_minutes'] ?? $timeout, "{$path}.timeout_minutes", 1, self::MAX_MINUTES),
            'state' => 'pending', 'attempt' => 0, 'reason' => null,
        ]];
    }

    /** The NPC who does a step: a named one, or for some steps the one a variable holds. @param array<mixed> $node @return array<string, mixed> */
    private function actor(array $node, string $path): array
    {
        $actor = $node['actor'] ?? null;
        if (in_array($node['type'], self::VARIABLE_ACTORS, true) && is_array($actor) && array_key_exists('var', $actor)) {
            return ['var' => $this->variable($actor['var'], "{$path}.actor.var", false)];
        }

        return $this->npc($actor, "{$path}.actor", true, false);
    }

    /** Who a step walks to or gives to; the player when it says so. @param array<mixed> $node @return array<string, mixed> */
    private function target(array $node, string $path): array
    {
        $target = $node['target'] ?? $node['actor_name'] ?? null;
        if (is_array($target) && array_key_exists('var', $target)) {
            return ['var' => $this->variable($target['var'], "{$path}.target.var", false)];
        }

        return $this->npc($target, "{$path}.target", false, true);
    }

    /** @param array<mixed> $node @return array<string, mixed> */
    private function set(array $node, string $path): array
    {
        $fields = ['var' => $this->variable($node['var'] ?? null, "{$path}.var", true), 'value' => null, 'add' => null];
        if (array_key_exists('add', $node)) {
            if (!is_int($node['add']) && !is_float($node['add'])) {
                throw new InvalidArgumentException("{$path}.add must be a number.");
            }
            $fields['add'] = $node['add'];
        } else {
            $fields['value'] = $this->value($node['value'] ?? null, "{$path}.value");
        }

        return $fields;
    }

    /** @param array<mixed> $node @return array<string, mixed> */
    private function repeat(array $node, string $path, int $depth): array
    {
        if (array_key_exists('times', $node) === array_key_exists('until', $node)) {
            throw new InvalidArgumentException("{$path}: repeat takes either times (1 to ".self::MAX_TIMES.') or until (a condition).');
        }
        $body = $this->block($node['body'] ?? null, "{$path}.body", $depth + 1);
        if ($body === []) {
            throw new InvalidArgumentException("{$path}.body must have at least one step.");
        }

        return [
            'times' => array_key_exists('times', $node) ? $this->number($node['times'], "{$path}.times", 1, self::MAX_TIMES) : null,
            'until' => array_key_exists('until', $node) ? $this->condition($node['until'], "{$path}.until") : null,
            'body' => $body,
        ];
    }

    /** @param array<mixed> $node @return array<string, mixed> */
    private function parallel(array $node, string $path, int $depth): array
    {
        $branches = $node['branches'] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) < 2 || count($branches) > self::MAX_BRANCHES) {
            throw new InvalidArgumentException("{$path}.branches must be a list of 2 to ".self::MAX_BRANCHES.' lists of steps.');
        }
        if (!in_array($node['join'] ?? 'all', ['all', 'any'], true)) {
            throw new InvalidArgumentException("{$path}.join must be all or any.");
        }
        $checked = [];
        foreach ($branches as $index => $branch) {
            $checked[] = $this->block($branch, "{$path}.branches[{$index}]", $depth + 1);
        }

        return ['branches' => $checked, 'join' => $node['join'] ?? 'all'];
    }

    /** @param array<mixed> $node @return array<string, mixed> */
    private function decide(array $node, string $path): array
    {
        $options = $node['options'] ?? null;
        $valid = is_array($options) && array_is_list($options) && count($options) >= self::MIN_OPTIONS && count($options) <= self::MAX_OPTIONS;
        $seen = [];
        foreach ($valid ? $options : [] as $option) {
            $valid = $valid && is_string($option) && $option !== '' && trim($option) === $option && mb_strlen($option) <= self::MAX_OPTION_LENGTH
                && strcasecmp($option, 'none') !== 0 && preg_match('/\A\P{C}+\z/u', $option) === 1 && !isset($seen[mb_strtolower($option)]);
            $seen[is_string($option) ? mb_strtolower($option) : ''] = true;
        }
        if (!$valid) {
            throw new InvalidArgumentException("{$path}.options must be a list of ".self::MIN_OPTIONS.' to '.self::MAX_OPTIONS
                .' different one-line choices of at most '.self::MAX_OPTION_LENGTH.' characters (not "none"); the first is the fallback.');
        }

        return [
            'question' => $this->text($node['question'] ?? null, "{$path}.question", self::MAX_PROMPT),
            'options' => $options,
            'about' => ($node['about'] ?? null) === null ? null : $this->npc($node['about'], "{$path}.about", false, false),
            'into' => $this->variable($node['into'] ?? null, "{$path}.into", true),
        ];
    }

    /** npc.action, player.action or a plugin's own event, with its fields and the people in it. @param array<mixed> $node @return array<string, mixed> */
    private function event(array $node, string $path): array
    {
        $type = $node['event_type'] ?? null;
        if (!is_string($type) || (!in_array($type, ['npc.action', 'player.action'], true) && preg_match(self::PLUGIN_EVENT, $type) !== 1)) {
            throw new InvalidArgumentException("{$path}.event_type must be npc.action, player.action or a plugin event plugin.<plugin id>.<name>.");
        }
        $fields = $node['fields'] ?? [];
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields)) || count($fields) > self::MAX_EVENT_FIELDS) {
            throw new InvalidArgumentException("{$path}.fields must be an object of at most ".self::MAX_EVENT_FIELDS.' fields.');
        }
        foreach ($fields as $name => $value) {
            if (!is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $name) !== 1 || in_array($name, ['type', 'actors'], true)) {
                throw new InvalidArgumentException("{$path}.fields: a field name is lowercase letters, digits and _ (up to 32), and not type or actors.");
            }
            if (is_string($value)) {
                $fields[$name] = $this->text($value, "{$path}.fields.{$name}", self::MAX_TEXT, true);
            } elseif (!is_int($value) && !is_float($value) && !is_bool($value)) {
                throw new InvalidArgumentException("{$path}.fields.{$name} must be text, a number or true/false.");
            }
        }
        if (array_key_exists('text', $node)) {
            $fields['text'] = $this->text($node['text'], "{$path}.text", self::MAX_TEXT);
        }
        $people = $node['actors'] ?? [];
        if (!is_array($people) || !array_is_list($people) || count($people) > self::MAX_EVENT_ACTORS) {
            throw new InvalidArgumentException("{$path}.actors must be a list of at most ".self::MAX_EVENT_ACTORS.' {npc, role?}.');
        }
        $actors = [];
        foreach ($people as $index => $person) {
            $role = is_array($person) ? ($person['role'] ?? 'actor') : null;
            if (!is_string($role) || preg_match('/\A[a-z][a-z_]{0,31}\z/', $role) !== 1) {
                throw new InvalidArgumentException("{$path}.actors[{$index}] must be {npc, role?}; role is lowercase letters and _ (actor by default).");
            }
            $actors[] = $this->npc($person['npc'] ?? null, "{$path}.actors[{$index}].npc", false, true) + ['role' => $role];
        }
        if (!str_starts_with($type, 'plugin.')) {
            if (!is_string($fields['action'] ?? null) || trim($fields['action']) === '') {
                throw new InvalidArgumentException("{$path}.fields.action: this event needs it, as text.");
            }
            if ($type === 'npc.action' && !in_array('actor', array_column($actors, 'role'), true)) {
                throw new InvalidArgumentException("{$path}.actors: an npc.action event needs an NPC with the role actor.");
            }
        }

        return ['event_type' => $type, 'fields' => $fields, 'actors' => $actors];
    }

    /** @param array<mixed> $node @return array<string, mixed> */
    private function state(array $node, string $path): array
    {
        $key = $node['key'] ?? null;
        $key = is_string($key) && !str_contains($key, '.') ? "script.{$key}" : $key;
        if (!is_string($key) || preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}\z/', $key) !== 1) {
            throw new InvalidArgumentException("{$path}.key must be a name (lowercase letters, digits and _) or <plugin id>.<name>.");
        }

        return [
            'npc' => $this->npc($node['npc'] ?? null, "{$path}.npc", false, true),
            'key' => $key,
            'value' => ($node['value'] ?? null) === null ? '' : $this->text($node['value'], "{$path}.value", self::MAX_STATE_TEXT, true),
            'minutes' => ($node['minutes'] ?? null) === null ? null : $this->number($node['minutes'], "{$path}.minutes", 1, self::MAX_STATE_MINUTES),
        ];
    }

    /** {left, op, right}, {left} alone (true when left is true), {all: [...]}, {any: [...]} or {not: ...}. @return array<string, mixed> */
    private function condition(mixed $cond, string $path, int $depth = 1, ?int &$reads = null): array
    {
        $reads ??= 0;
        if ($depth > self::MAX_CONDITION_DEPTH) {
            throw new InvalidArgumentException("{$path}: conditions may nest at most ".self::MAX_CONDITION_DEPTH.' deep.');
        }
        if (!is_array($cond) || array_is_list($cond)) {
            throw new InvalidArgumentException("{$path} must be a condition: {left, op, right}, {all: [...]}, {any: [...]} or {not: {...}}.");
        }
        foreach (['all', 'any'] as $join) {
            if (array_key_exists($join, $cond)) {
                if (!is_array($cond[$join]) || !array_is_list($cond[$join]) || $cond[$join] === [] || count($cond[$join]) > self::MAX_LIST) {
                    throw new InvalidArgumentException("{$path}.{$join} must be a list of conditions.");
                }
                $items = [];
                foreach ($cond[$join] as $index => $item) {
                    $items[] = $this->condition($item, "{$path}.{$join}[{$index}]", $depth + 1, $reads);
                }

                return [$join => $items];
            }
        }
        if (array_key_exists('not', $cond)) {
            return ['not' => $this->condition($cond['not'], "{$path}.not", $depth + 1, $reads)];
        }
        if (array_key_exists('read', $cond)) {
            $cond = ['left' => array_intersect_key($cond, ['read' => 1, 'npc' => 1])] + $cond;
        }
        if (!array_key_exists('left', $cond)) {
            throw new InvalidArgumentException("{$path} needs left (a value or {read: ...}), and op and right to compare.");
        }
        $op = $cond['op'] ?? null;
        if ($op !== null && !in_array($op, self::OPERATORS, true)) {
            throw new InvalidArgumentException("{$path}.op must be one of ".implode(' ', self::OPERATORS).'.');
        }
        $checked = ['left' => $this->operand($cond['left'], "{$path}.left", $reads), 'op' => $op,
            'right' => $op === null ? null : $this->operand($cond['right'] ?? null, "{$path}.right", $reads)];
        if ($reads > self::MAX_CONDITION_READS) {
            throw new InvalidArgumentException("{$path}: a condition may read at most ".self::MAX_CONDITION_READS.' live facts.');
        }

        return $checked;
    }

    /** One side of a comparison: {read: name, npc?} or a value. @return array<string, mixed> */
    private function operand(mixed $operand, string $path, int &$reads): array
    {
        if (!is_array($operand) || !array_key_exists('read', $operand)) {
            return $this->value($operand, $path);
        }
        $reads++;
        if (in_array($operand['read'], self::READS, true)) {
            return ['read' => $operand['read'], 'npc' => null];
        }
        if (!in_array($operand['read'], self::NPC_READS, true)) {
            throw new InvalidArgumentException("{$path}.read must be one of ".implode(', ', [...self::READS, ...self::NPC_READS]).'.');
        }
        $npc = $operand['npc'] ?? null;

        return ['read' => $operand['read'], 'npc' => is_array($npc) && array_key_exists('var', $npc)
            ? ['var' => $this->variable($npc['var'], "{$path}.npc.var", false)] : $this->npc($npc, "{$path}.npc", false, false)];
    }

    /** A literal, a list, {actor: name}, {ref: "player"}, {var: name} or {none: true}. @return array<string, mixed> */
    private function value(mixed $value, string $path, int $depth = 1): array
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value === null ? ['none' => true] : ['lit' => $value];
        }
        if (is_string($value)) {
            return ['lit' => $this->text($value, $path, self::MAX_TEXT, true)];
        }
        if (is_array($value) && array_is_list($value)) {
            if (count($value) > self::MAX_LIST || $depth > self::MAX_CONDITION_DEPTH) {
                throw new InvalidArgumentException("{$path}: a list may hold at most ".self::MAX_LIST.' values, nested '.self::MAX_CONDITION_DEPTH.' deep.');
            }
            $items = [];
            foreach ($value as $index => $item) {
                $items[] = $this->value($item, "{$path}[{$index}]", $depth + 1);
            }

            return ['list' => $items];
        }
        if (is_array($value) && array_key_exists('var', $value)) {
            return ['var' => $this->variable($value['var'], "{$path}.var", false)];
        }
        if (is_array($value) && ($value['none'] ?? null) === true) {
            return ['none' => true];
        }
        if (is_array($value) && (($value['ref'] ?? null) === 'player' || array_key_exists('actor', $value))) {
            return $this->npc($value['actor'] ?? 'player', "{$path}.actor", false, true);
        }
        throw new InvalidArgumentException("{$path} must be a number, text, true/false, a list, {actor: name}, {ref: \"player\"}, {var: name} or {none: true}.");
    }

    /**
     * An NPC by name, id or role as {npc: id, name}; id 0 is the player. $claims takes the NPC from its daily schedule.
     *
     * @return array{npc: int, name: string}
     */
    private function npc(mixed $name, string $path, bool $claims, bool $playerAllowed): array
    {
        if (is_array($name) && count($name) === 1 && array_key_exists('actor', $name)) {
            $name = $name['actor'];
        }
        if ($name === ['ref' => 'player'] || (is_string($name) && strcasecmp(trim($name), 'player') === 0)) {
            if (!$playerAllowed) {
                throw new InvalidArgumentException("{$path} must be an NPC, not the player.");
            }

            return ['npc' => 0, 'name' => 'player'];
        }
        $role = is_array($name) && count($name) === 1 ? ($name['role'] ?? null) : null;
        if ($role !== null && !isset(ScriptNames::ROLES[is_string($role) ? $role : ''])) {
            throw new InvalidArgumentException("{$path}.role must be one of ".implode(', ', array_keys(ScriptNames::ROLES)).'.');
        }
        if ($role === null && !is_int($name) && (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120)) {
            throw new InvalidArgumentException("{$path} must name an NPC.");
        }
        if ($this->names === null) {
            return ['npc' => -1, 'name' => $role ?? trim((string) $name)];
        }
        try {
            $npc = $role === null ? $this->names->npc($name) : $this->names->role($role);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("{$path}: {$error->getMessage()}");
        }
        if ($npc['npc'] > 0) {
            $this->seen[$npc['npc']] = true;
            if (count($this->seen) > self::MAX_NPCS) {
                throw new InvalidArgumentException("{$path}: a script may involve at most ".self::MAX_NPCS.' NPCs.');
            }
            if ($claims) {
                $this->claimed[$npc['npc']] = $npc['name'];
            }
        }

        return $npc;
    }

    /** @return array{location_id: int, name: string} */
    private function place(mixed $name, string $path): array
    {
        $name = $this->text($name, $path, 120);
        if ($this->names === null) {
            return ['location_id' => 0, 'name' => $name];
        }
        try {
            return $this->names->place($name);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("{$path}: {$error->getMessage()}");
        }
    }

    /** A variable name in lower case; $assign counts it toward the cap. A variable read before it is set is none. */
    private function variable(mixed $name, string $path, bool $assign): string
    {
        if (!is_string($name) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,31}\z/', $name) !== 1) {
            throw new InvalidArgumentException("{$path} must be a variable name (letters, digits and _, up to 32).");
        }
        $name = strtolower($name);
        if ($assign) {
            $this->vars[$name] = true;
            if (count($this->vars) > self::MAX_VARS) {
                throw new InvalidArgumentException('A script may use at most '.self::MAX_VARS.' variables.');
            }
        }

        return $name;
    }

    private function number(mixed $value, string $path, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("{$path} must be a whole number from {$min} to {$max}.");
        }

        return $value;
    }

    /** One line of UTF-8 text of 1 to $max characters (0 allowed for a value). */
    private function text(mixed $value, string $path, int $max, bool $allowEmpty = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value) === 1
            || mb_strlen($value) > $max || (!$allowEmpty && trim($value) === '')) {
            throw new InvalidArgumentException("{$path} must be one line of 1 to {$max} characters.");
        }

        return $allowEmpty ? $value : trim($value);
    }
}
