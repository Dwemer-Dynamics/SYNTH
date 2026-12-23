<?php

/** What each trigger event can be narrowed to, how it reads in plain words, and the {{values}} it gives a script's arguments. */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;
use Synth\Managers\ContextManager\WorldEvent;
use Synth\Managers\LocationManager\LocationTags;

final class TriggerFilter
{
    public const EVENTS = ['enter', 'time', 'combat_start', 'combat_end', 'sees', 'dialogue', 'event', 'memory', 'diary', 'relationship', 'script_finished'];
    public const DIARIES = ['npc', 'narrator', 'player'];
    public const FINISHED = ['completed', 'failed', 'cancelled', 'rewound'];
    public const MAX_WHERE = 5;
    private const PLAYER_EVENTS = ['player.level_up', 'player.party_changed'];
    private const SCRIPT_EVENTS = ['npc.action', 'player.action'];
    private const PLACEHOLDER = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)?)\s*\}\}/';
    private const PLUGIN_EVENT = '/\Aplugin\.[a-z][a-z0-9-]{0,63}\.[a-z][a-z0-9_]{0,63}\z/';

    /** @return list<string> the event types an `event` trigger can wait for, besides plugin.<id>.<name> */
    public static function eventTypes(): array
    {
        return [...array_map(static fn (string $kind): string => "world.{$kind}", WorldEvent::KINDS), ...self::PLAYER_EVENTS, ...self::SCRIPT_EVENTS];
    }

    /** Whether an event type is read from the save's history; the others are recorded by scripts, plugins and actions. */
    public static function isHistory(string $type): bool
    {
        return str_starts_with($type, 'world.') || in_array($type, self::PLAYER_EVENTS, true);
    }

    /**
     * The filter as it is stored: names the way the game spells them, with the id each one means. Without $names (a plugin's own
     * files) names are only checked as text.
     *
     * @return array<string, mixed>
     */
    public static function check(string $event, mixed $filter, ?ScriptNames $names, string $script): array
    {
        $filter ??= [];
        if (!is_array($filter) || ($filter !== [] && array_is_list($filter))) {
            throw new InvalidArgumentException('filter must be an object.');
        }
        $keys = match ($event) {
            'enter' => ['place', 'place_type'],
            'time' => ['hour', 'minute'],
            'sees' => ['npc'],
            'dialogue' => ['text'],
            'event' => ['type', 'where', 'actor'],
            'memory' => ['npc'],
            'diary' => ['npc', 'source'],
            'relationship' => ['npc', 'direction'],
            'script_finished' => ['script', 'status'],
            'combat_start', 'combat_end' => [],
            default => throw new InvalidArgumentException('event must be one of '.implode(', ', self::EVENTS).'.'),
        };
        // The ids belong to the stored form; they are worked out again from the names.
        $filter = array_filter(array_diff_key($filter, ['npc_id' => 1, 'place_id' => 1]), static fn (mixed $value): bool => $value !== null);
        $unknown = array_diff(array_keys($filter), $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException('filter has unknown fields: '.implode(', ', $unknown).'; this event takes '.(implode(', ', $keys) ?: 'none').'.');
        }

        return match ($event) {
            'enter' => self::place($filter, $names),
            'time' => self::time($filter),
            'sees' => self::npc($filter['npc'] ?? null, $names),
            'dialogue' => self::dialogue($filter['text'] ?? null),
            'event' => self::event($filter, $names),
            'memory' => isset($filter['npc']) ? self::npc($filter['npc'], $names) : [],
            'diary' => (isset($filter['npc']) ? self::npc($filter['npc'], $names) : []) + self::choice($filter, 'source', self::DIARIES),
            'relationship' => (isset($filter['npc']) ? self::npc($filter['npc'], $names) : []) + self::choice($filter, 'direction', ['up', 'down']),
            'script_finished' => self::finished($filter, $names, $script) + self::choice($filter, 'status', self::FINISHED),
            default => [],
        };
    }

    /** A stored filter in plain words. @param array<string, mixed> $filter */
    public static function sentence(string $event, array $filter): string
    {
        $npc = $filter['npc'] ?? 'any NPC';

        return match ($event) {
            'enter' => 'when the player enters '.($filter['place'] ?? self::placeWords((string) $filter['place_type'])),
            'time' => sprintf('every day when the game clock passes %02d:%02d', $filter['hour'], $filter['minute']),
            'combat_start' => 'when the player gets into a fight',
            'combat_end' => "when the player's fight ends",
            'sees' => "when {$npc} sees the player",
            'dialogue' => "when the player says something containing \"{$filter['text']}\"",
            'event' => self::eventWords($filter),
            'memory' => "when {$npc} stores a new memory",
            'diary' => match ($filter['source'] ?? null) {
                'player' => "when the player's diary gets an entry",
                'narrator' => "when the narrator's diary gets an entry",
                default => "when {$npc} writes a diary entry",
            },
            'relationship' => "when {$npc}'s relationship ".match ($filter['direction'] ?? null) { 'up' => 'improves', 'down' => 'worsens', default => 'changes' },
            default => 'when '.(isset($filter['script']) ? "the script {$filter['script']}" : 'any script').' '.match ($filter['status'] ?? null) {
                null => 'ends', 'completed' => 'completes', default => "ends {$filter['status']}",
            },
        };
    }

    /** The {{values}} an event gives a script's arguments; null when they depend on the event itself. @return list<string>|null */
    public static function values(string $event): ?array
    {
        return match ($event) {
            'enter' => ['place', 'place_type'],
            'dialogue' => ['text'],
            'event' => null,
            'memory' => ['npc', 'type', 'text'],
            'diary' => ['npc', 'source', 'topic', 'text'],
            'relationship' => ['npc', 'target', 'direction', 'before', 'after', 'change', 'type'],
            'script_finished' => ['script', 'status', 'reason'],
            default => [],
        };
    }

    /**
     * The arguments a trigger's program is checked with when it is added: one holding {{values}} is left out once they are known,
     * so the parameter's default stands in.
     *
     * @param list<array<string, mixed>> $params
     */
    public static function argumentsToCheck(array $params, mixed $args, string $event): mixed
    {
        if (!is_array($args)) {
            return $args;
        }
        $known = self::values($event);
        foreach ($args as $name => $value) {
            if (!is_string($value) || preg_match_all(self::PLACEHOLDER, $value, $matches) === 0) {
                continue;
            }
            foreach ($matches[1] as $field) {
                if ($known !== null && !in_array($field, $known, true)) {
                    throw new InvalidArgumentException("args.{$name}: {{{$field}}} is not a value of this event; it gives "
                        .(implode(', ', array_map(static fn (string $item): string => "{{{$item}}}", $known)) ?: 'none').'.');
                }
            }
            if (in_array(strtolower((string) $name), array_column($params, 'name'), true)) {
                unset($args[$name]);
            }
        }

        return $args;
    }

    /**
     * A trigger's arguments with each {{value}} put in. An argument that is one placeholder takes the value as it is, and is left
     * out (its default) when the event has none. A person ({id, name}) is the id for an actor parameter and the name elsewhere.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $values
     * @param array<string, string> $types parameter name => type
     * @return array<string, mixed>
     */
    public static function fill(array $args, array $values, array $types): array
    {
        foreach ($args as $name => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (preg_match(self::PLACEHOLDER, $value, $match) === 1 && $match[0] === trim($value)) {
                $found = $values[$match[1]] ?? null;
                if ($found === null) {
                    unset($args[$name]);
                } else {
                    $args[$name] = is_array($found) ? $found[($types[strtolower((string) $name)] ?? null) === 'actor' ? 'id' : 'name'] : $found;
                }
                continue;
            }
            $args[$name] = preg_replace_callback(self::PLACEHOLDER, static function (array $match) use ($values): string {
                $found = $values[$match[1]] ?? '';

                return is_array($found) ? (string) $found['name'] : (is_bool($found) ? ($found ? 'true' : 'false') : (string) $found);
            }, $value);
        }

        return $args;
    }

    /** @param array<string, mixed> $filter @return array<string, mixed> */
    private static function place(array $filter, ?ScriptNames $names): array
    {
        if (isset($filter['place']) === isset($filter['place_type'])) {
            throw new InvalidArgumentException('filter must name a place, or a place_type: '.implode(', ', LocationTags::TAGS).'.');
        }
        if (isset($filter['place_type'])) {
            return self::choice($filter, 'place_type', LocationTags::TAGS);
        }
        $name = self::text($filter['place'], 'filter.place', 120);
        $place = $names?->place($name);

        return $place === null ? ['place' => $name] : ['place' => $place['name'], 'place_id' => $place['location_id']];
    }

    /** @param array<string, mixed> $filter @return array{hour: int, minute: int} */
    private static function time(array $filter): array
    {
        $hour = $filter['hour'] ?? null;
        $minute = $filter['minute'] ?? 0;
        if (!is_int($hour) || $hour < 0 || $hour > 23 || !is_int($minute) || $minute < 0 || $minute > 59) {
            throw new InvalidArgumentException('filter must be {hour: 0-23, minute: 0-59} of game time.');
        }

        return ['hour' => $hour, 'minute' => $minute];
    }

    /** @return array{npc: string, npc_id?: int} */
    private static function npc(mixed $name, ?ScriptNames $names): array
    {
        if (is_int($name) && $names !== null) {
            $name = (string) $name;
        }
        $name = self::text($name, 'filter.npc', 120);
        $npc = $names?->npc($name);

        return $npc === null ? ['npc' => $name] : ['npc' => $npc['name'], 'npc_id' => $npc['npc']];
    }

    /** @return array{text: string} */
    private static function dialogue(mixed $text): array
    {
        return ['text' => self::text($text, 'filter.text', 200)];
    }

    /** @param array<string, mixed> $filter @return array<string, mixed> */
    private static function event(array $filter, ?ScriptNames $names): array
    {
        $type = $filter['type'] ?? null;
        if (!is_string($type) || (!in_array($type, self::eventTypes(), true) && preg_match(self::PLUGIN_EVENT, $type) !== 1)) {
            throw new InvalidArgumentException('filter.type must be one of '.implode(', ', self::eventTypes()).', or a plugin event plugin.<id>.<name>.');
        }
        $where = $filter['where'] ?? [];
        if (!is_array($where) || ($where !== [] && array_is_list($where)) || count($where) > self::MAX_WHERE) {
            throw new InvalidArgumentException('filter.where must be an object of up to '.self::MAX_WHERE.' field and value pairs.');
        }
        foreach ($where as $field => $value) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', (string) $field) !== 1 || !is_scalar($value) || (is_string($value) && mb_strlen($value) > 200)) {
                throw new InvalidArgumentException("filter.where.{$field} must be a field name with text of up to 200 characters, a number, or true or false.");
            }
        }
        $actor = isset($filter['actor']) ? self::npc($filter['actor'], $names) : [];

        return ['type' => $type] + ($where === [] ? [] : ['where' => $where])
            + ($actor === [] ? [] : ['actor' => $actor['npc']] + array_intersect_key($actor, ['npc_id' => 1]));
    }

    /** @param array<string, mixed> $filter @return array{script?: string} */
    private static function finished(array $filter, ?ScriptNames $names, string $script): array
    {
        if (!isset($filter['script'])) {
            return [];
        }
        $name = self::text($filter['script'], 'filter.script', 105);
        $name = $names === null ? $name : ScriptLibrary::show($name)['name'];
        if (strcasecmp($name, $script) === 0) {
            throw new InvalidArgumentException('filter.script: a script cannot wait for itself to finish; it would start again and again.');
        }

        return ['script' => $name];
    }

    /** One optional field that must be one of $options. @param array<string, mixed> $filter @param list<string> $options @return array<string, string> */
    private static function choice(array $filter, string $field, array $options): array
    {
        if (!isset($filter[$field])) {
            return [];
        }
        if (!in_array($filter[$field], $options, true)) {
            throw new InvalidArgumentException("filter.{$field} must be one of ".implode(', ', $options).'.');
        }

        return [$field => $filter[$field]];
    }

    private static function text(mixed $value, string $label, int $limit): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException("{$label} must be text of 1 to {$limit} characters.");
        }

        return trim($value);
    }

    private static function placeWords(string $type): string
    {
        return match ($type) {
            'inn' => 'a bar or inn',
            'inhabited' => 'an inhabited place',
            default => LocationTags::noun([$type]) ?? $type,
        };
    }

    /** @param array<string, mixed> $filter */
    private static function eventWords(array $filter): string
    {
        $where = [];
        foreach ($filter['where'] ?? [] as $field => $value) {
            $where[] = "{$field} = ".json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return "when the event {$filter['type']} happens".($where === [] ? '' : ' with '.implode(' and ', $where))
            .(isset($filter['actor']) ? " involving {$filter['actor']}" : '');
    }
}
