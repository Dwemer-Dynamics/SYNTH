<?php

/**
 * Triggers start a saved script when something happens in the loaded playthrough. The automations worker checks every armed one
 * each pass. A firing that cannot start its script is skipped and written into the trigger's history, never queued.
 *
 * Nothing here can loop for ever: a run a trigger starts carries a chain depth, and both the depth and the starts per hour are capped.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\AutomationLibrary;
use Synth\Core\Entities\System\AutomationRun;
use Synth\Core\Entities\System\Location;
use Synth\Managers\ContextManager\WorldEvent;
use Synth\Managers\LocationManager\LocationVicinity;

final class ScriptTriggers
{
    public const MAX_TRIGGERS = 100;
    public const MAX_COOLDOWN = 10080;
    /** A trigger may react to a run another trigger started, but only this many times in a row. */
    public const MAX_DEPTH = 3;
    public const HOUR_PER_TRIGGER = 20;
    public const HOUR_ALL = 60;
    public const HISTORY_KEEP = 10;
    /** Marks the keys of triggers a plugin added while running, not in its files. */
    public const RUNTIME_KEY = 'rt:';
    private const BATCH = 50;
    // A run's name holds 60 characters; a trigger's label takes the last ten.
    private const NAME_ROOM = 50;
    // A row takes its id before it is committed, so reading starts this far back and remembers what it has read.
    private const MARGIN = 50;

    /** The trigger the last pass had no time for; the next pass starts there. */
    private static ?string $resumeAt = null;

    /**
     * Checks and stores a trigger; its saved script must take the arguments now.
     *
     * @param array{id: string, key: string}|null $plugin who ships it
     * @return array{trigger_id: string, event: string, when: string, script: string, once: bool, cooldown_minutes: int}
     */
    public static function add(string $playthrough, ScriptNames $names, mixed $event, mixed $filter, mixed $script, mixed $args, mixed $once, mixed $cooldown,
        ?array $plugin = null): array
    {
        if (AutomationLibrary::countTriggers($playthrough) >= self::MAX_TRIGGERS) {
            throw new InvalidArgumentException('A playthrough holds at most '.self::MAX_TRIGGERS.' automations. Remove one first.');
        }
        $saved = ScriptLibrary::show($script);
        $checked = self::check($event, $filter, $saved, $args, $once, $cooldown, $names);
        $id = ScriptModels::uuid();
        AutomationLibrary::addTrigger($playthrough, ['id' => $id, 'script_id' => $saved['id'], 'state' => [], 'plugin_id' => $plugin['id'] ?? null,
            'plugin_key' => $plugin['key'] ?? null, 'added_by' => $plugin === null ? 'player' : 'plugin'] + $checked);
        Scripts::wake();

        return ['trigger_id' => $id, 'event' => $checked['event'], 'when' => TriggerFilter::sentence($checked['event'], $checked['filter']), 'script' => $saved['name'],
            'once' => $checked['once'], 'cooldown_minutes' => $checked['cooldown_minutes']];
    }

    /**
     * Everything about a trigger that can be wrong. Without $names, as for a script: a plugin's own files.
     *
     * @param array<string, mixed> $script
     * @return array{event: string, filter: array<string, mixed>, args: array<string, mixed>, once: bool, cooldown_minutes: int}
     */
    public static function check(mixed $event, mixed $filter, array $script, mixed $args, mixed $once, mixed $cooldown, ?ScriptNames $names): array
    {
        if (!is_string($event) || !in_array($event, TriggerFilter::EVENTS, true)) {
            throw new InvalidArgumentException('event must be one of '.implode(', ', TriggerFilter::EVENTS).'.');
        }
        $once ??= false;
        $cooldown ??= 0;
        if (!is_bool($once)) {
            throw new InvalidArgumentException('once must be true or false.');
        }
        if (!is_int($cooldown) || $cooldown < 0 || $cooldown > self::MAX_COOLDOWN) {
            throw new InvalidArgumentException('cooldown_minutes must be a whole number of game minutes from 0 to '.self::MAX_COOLDOWN.'.');
        }
        $filter = TriggerFilter::check($event, $filter, $names, $script['name']);
        $program = ScriptLibrary::withArguments($script['params'], $script['program'], TriggerFilter::argumentsToCheck($script['params'], $args, $event));
        (new ScriptValidator($names))->normalize($program);

        return ['event' => $event, 'filter' => $filter, 'args' => $args ?? [], 'once' => $once, 'cooldown_minutes' => $cooldown];
    }

    /** Changes what is given and keeps what is null; the event never changes. @return array{trigger_id: string, when: string} */
    public static function edit(string $playthrough, ScriptNames $names, mixed $id, mixed $filter, mixed $args, mixed $once, mixed $cooldown, ?string $plugin = null): array
    {
        $trigger = self::find($playthrough, $id);
        if ($plugin !== null && ($trigger['plugin_id'] !== $plugin || !str_starts_with((string) $trigger['plugin_key'], self::RUNTIME_KEY))) {
            throw new InvalidArgumentException('A plugin can only edit the triggers it added while running.');
        }
        if ($plugin === null && $trigger['plugin_id'] !== null) {
            throw new InvalidArgumentException("This automation comes with the plugin {$trigger['plugin_id']}; it can only be switched on or off.");
        }
        $checked = self::check($trigger['event'], $filter ?? $trigger['filter'], ScriptLibrary::show($trigger['script']), $args ?? $trigger['args'],
            $once ?? $trigger['once'], $cooldown ?? $trigger['cooldown_minutes'], $names);
        // jsonb gives keys back in its own order, so this compares without order.
        AutomationLibrary::editTrigger($playthrough, ['id' => $trigger['id']] + $checked, $checked['filter'] != $trigger['filter']);
        Scripts::wake();

        return ['trigger_id' => $trigger['id'], 'when' => TriggerFilter::sentence($trigger['event'], $checked['filter'])];
    }

    public static function switchTo(string $playthrough, mixed $id, bool $on): void
    {
        $trigger = self::find($playthrough, $id);
        if (($trigger['status'] === 'active') !== $on) {
            AutomationLibrary::switchTrigger($playthrough, $trigger['id'], $on, $on ? 'switched on by the player' : 'switched off by the player');
            Scripts::wake();
        }
    }

    /** Deletes the player's trigger. A plugin's is switched off instead, or the plugin would add it again. @return bool whether it was deleted */
    public static function remove(string $playthrough, mixed $id): bool
    {
        $trigger = self::find($playthrough, $id);
        if ($trigger['plugin_id'] !== null) {
            self::switchTo($playthrough, $id, false);

            return false;
        }

        return AutomationLibrary::deleteTrigger($playthrough, $trigger['id']);
    }

    /** Every visible trigger with its recent firings and how each run it started ended. @return list<array<string, mixed>> */
    public static function overview(string $playthrough): array
    {
        $triggers = AutomationLibrary::triggers($playthrough, self::MAX_TRIGGERS * 2);
        $runs = [];
        foreach ($triggers as $trigger) {
            array_push($runs, ...array_column($trigger['history'], 'script_id'));
        }
        $outcomes = AutomationRun::outcomes(array_values(array_unique($runs)));

        return array_map(static fn (array $trigger): array => [
            'trigger_id' => $trigger['id'], 'event' => $trigger['event'], 'filter' => (object) array_diff_key($trigger['filter'], ['npc_id' => 1, 'place_id' => 1]),
            'when' => TriggerFilter::sentence($trigger['event'], $trigger['filter']), 'script' => $trigger['script'], 'args' => (object) $trigger['args'],
            'once' => $trigger['once'], 'cooldown_minutes' => $trigger['cooldown_minutes'], 'status' => $trigger['status'], 'fired' => $trigger['fired'],
            'last_fired_gamets' => $trigger['last_fired_gamets'], 'last_result' => $trigger['last_result'], 'plugin' => $trigger['plugin_id'],
            'created_at' => $trigger['created_at'],
            'history' => array_map(static fn (array $entry): array => $entry + (isset($entry['script_id'])
                ? ['outcome' => ($outcomes[$entry['script_id']]['status'] ?? 'active') === 'active' ? null : $outcomes[$entry['script_id']]] : []), $trigger['history']),
        ], $triggers);
    }

    /** One pass over the armed triggers until $stop (microtime). True when one started a script. */
    public static function pass(AutomationGame $game, float $stop): bool
    {
        $triggers = AutomationLibrary::armed($game->playthrough);
        $first = array_search(self::$resumeAt, array_column($triggers, 'id'), true);
        if ($first !== false) {
            $triggers = [...array_slice($triggers, $first), ...array_slice($triggers, 0, $first)];
        }
        self::$resumeAt = null;
        foreach ($triggers as $trigger) {
            if ($trigger['event'] === 'sees') {
                $game->want([$trigger['filter']['npc_id'] ?? 0]);
            }
        }
        $started = false;
        foreach ($triggers as $index => $trigger) {
            if ($index > 0 && microtime(true) >= $stop) {
                self::$resumeAt = $trigger['id'];
                break;
            }
            $before = $trigger['state'];
            $match = self::match($trigger, $game);
            // The state is saved before the script starts, so a crash skips a firing instead of repeating it.
            if ($trigger['state'] != $before && !AutomationLibrary::saveState($trigger)) {
                continue;
            }
            $started = ($match !== null && self::fire($trigger, $game, $match)) || $started;
        }

        return $started;
    }

    /**
     * Whether a trigger's event happened since the last pass. The first pass of a new or changed trigger, and of a load, only remembers.
     *
     * @param array<string, mixed> $trigger
     * @return array{what: string, values: array<string, mixed>, depth: int}|null
     */
    private static function match(array &$trigger, AutomationGame $game): ?array
    {
        return match ($trigger['event']) {
            'enter' => self::entered($trigger, $game),
            'time' => self::clockPassed($trigger, $game),
            'combat_start' => self::became($trigger, $game, $game->player()['in_combat'], 'the player got into a fight'),
            'combat_end' => self::became($trigger, $game, !$game->player()['in_combat'], "the player's fight ended"),
            'sees' => self::became($trigger, $game, $game->fact('npc.sees_player', $trigger['filter']['npc_id'] ?? null), "{$trigger['filter']['npc']} saw the player"),
            'dialogue' => self::fromHistory($trigger, $game->playthrough, ['inputtext', 'inputtext_s'], self::said(...)),
            'event' => TriggerFilter::isHistory($trigger['filter']['type'])
                ? self::fromHistory($trigger, $game->playthrough, [str_starts_with($trigger['filter']['type'], 'world.') ? 'world_event' : 'player_event'], self::historyEvent(...))
                : self::fromHappenings($trigger, $game->playthrough),
            default => self::fromHappenings($trigger, $game->playthrough),
        };
    }

    /** The load this pass reads; a stored reading of another one is not compared with. */
    private static function load(AutomationGame $game): string
    {
        return $game->session.':'.$game->generation;
    }

    /** A yes or no in the game that turned to yes. @param array<string, mixed> $trigger @return array<string, mixed>|null */
    private static function became(array &$trigger, AutomationGame $game, ?bool $now, string $what): ?array
    {
        if ($now === null) {
            return null;
        }
        $was = ($trigger['state']['load'] ?? null) === self::load($game) ? $trigger['state']['was'] : null;
        $trigger['state'] = ['load' => self::load($game), 'was' => $now];

        return $was === false && $now ? ['what' => $what, 'values' => [], 'depth' => 0] : null;
    }

    /** The player came into the place, or into one of the type. @param array<string, mixed> $trigger @return array<string, mixed>|null */
    private static function entered(array &$trigger, AutomationGame $game): ?array
    {
        $player = $game->player();
        if ($player['location'] === null && $player['interior']) {
            // Some rooms name no location; the player is still where they came from.
            return null;
        }
        $at = 0;
        $name = '';
        $ref = LocationVicinity::localRef($player['location']);
        $place = $ref === null ? null : Location::findByRef($ref[0], $ref[1]);
        foreach ($place === null ? [] : Location::ancestry($place->locationId()) as $row) {
            $tags = is_string($row['tags']) ? json_decode($row['tags'], true) : $row['tags'];
            if (isset($trigger['filter']['place_type']) ? in_array($trigger['filter']['place_type'], (array) $tags, true)
                : (int) $row['location_id'] === ($trigger['filter']['place_id'] ?? 0)) {
                [$at, $name] = [(int) $row['location_id'], (string) $row['name']];
                break;
            }
        }
        $was = ($trigger['state']['load'] ?? null) === self::load($game) ? $trigger['state']['at'] : $at;
        $trigger['state'] = ['load' => self::load($game), 'at' => $at];

        return $at === 0 || $at === $was ? null : ['what' => "the player entered {$name}", 'depth' => 0,
            'values' => ['place' => $name, 'place_type' => $trigger['filter']['place_type'] ?? null]];
    }

    /** The clock passed the time of day; one that went back only remembers. @param array<string, mixed> $trigger @return array<string, mixed>|null */
    private static function clockPassed(array &$trigger, AutomationGame $game): ?array
    {
        $now = intdiv($game->gamets() * 1440, ScriptSteps::GAMETS_PER_DAY);
        $last = ($trigger['state']['load'] ?? null) === self::load($game) ? $trigger['state']['minutes'] : null;
        $at = $trigger['filter']['hour'] * 60 + $trigger['filter']['minute'];
        $passed = $last !== null && $now >= $last && floor(($now - $at) / 1440) > floor(($last - $at) / 1440);
        // While the time has not come the first reading stays, so a quiet pass writes nothing.
        if ($last === null || $now < $last || $passed) {
            $trigger['state'] = ['load' => self::load($game), 'minutes' => $now];
        }

        return $passed ? ['what' => sprintf('the clock passed %02d:%02d', $trigger['filter']['hour'], $trigger['filter']['minute']), 'values' => [], 'depth' => 0] : null;
    }

    /**
     * The first new history event that $match accepts.
     *
     * @param array<string, mixed> $trigger
     * @param list<string> $types
     * @param callable(array<string, mixed>, array<string, mixed>): ?array $match
     * @return array<string, mixed>|null
     */
    private static function fromHistory(array &$trigger, string $playthrough, array $types, callable $match): ?array
    {
        if (!isset($trigger['state']['cursor'])) {
            return self::begin($trigger, AutomationFeed::newest($playthrough, 'history'));
        }
        foreach (AutomationFeed::historySince($playthrough, $types, self::from($trigger), self::BATCH + self::MARGIN) as $row) {
            if (self::isNew($trigger, $row['id'])) {
                $found = $match($trigger['filter'], $row);
                if ($found !== null) {
                    return $found + ['depth' => 0];
                }
            }
        }

        return null;
    }

    /** The first new happening of the trigger's kind that fits its filter. @param array<string, mixed> $trigger @return array<string, mixed>|null */
    private static function fromHappenings(array &$trigger, string $playthrough): ?array
    {
        if (!isset($trigger['state']['cursor'])) {
            return self::begin($trigger, AutomationFeed::newest($playthrough, 'happenings'));
        }
        foreach (AutomationFeed::happeningsSince($playthrough, $trigger['event'], self::from($trigger), self::BATCH + self::MARGIN) as $row) {
            if (self::isNew($trigger, $row['id'])) {
                $found = match ($trigger['event']) {
                    'event' => self::recordedEvent($trigger['filter'], $row['payload']),
                    'script_finished' => self::scriptFinished($trigger, $row['payload']),
                    default => self::committed($trigger, $playthrough, $row['payload']),
                };
                if ($found !== null) {
                    return $found + ['depth' => $row['depth']];
                }
            }
        }

        return null;
    }

    /** Starts reading a feed at its newest row. @param array<string, mixed> $trigger */
    private static function begin(array &$trigger, int $newest): null
    {
        $trigger['state'] = ['cursor' => $newest, 'floor' => $newest, 'seen' => []];

        return null;
    }

    /** @param array<string, mixed> $trigger */
    private static function from(array $trigger): int
    {
        return max($trigger['state']['floor'], $trigger['state']['cursor'] - self::MARGIN);
    }

    /** Whether a row is read for the first time; it is remembered then. @param array<string, mixed> $trigger */
    private static function isNew(array &$trigger, int $id): bool
    {
        if (in_array($id, $trigger['state']['seen'], true)) {
            return false;
        }
        $cursor = max($trigger['state']['cursor'], $id);
        $trigger['state']['cursor'] = $cursor;
        $trigger['state']['seen'] = array_values(array_filter([...$trigger['state']['seen'], $id], static fn (int $seen): bool => $seen > $cursor - self::MARGIN));

        return true;
    }

    /** What the player said, without the speaker's name and the listener. @param array<string, mixed> $filter @param array<string, mixed> $row @return array<string, mixed>|null */
    private static function said(array $filter, array $row): ?array
    {
        $text = trim((string) preg_replace(['/\A[^:]{1,120}:\s*/u', '/\s*\(talking to [^()]*\)\s*\z/iu'], '', $row['text']));

        return mb_stripos($text, $filter['text']) === false ? null
            : ['what' => 'the player said "'.mb_substr($text, 0, 80).'"', 'values' => ['text' => mb_substr($text, 0, 500)]];
    }

    /** @param array<string, mixed> $filter @param array<string, mixed> $row @return array<string, mixed>|null */
    private static function historyEvent(array $filter, array $row): ?array
    {
        $event = $row['event'];
        [$source, $kind] = explode('.', $filter['type'], 2);
        if (($event['kind'] ?? null) !== $kind || !self::fits($filter['where'] ?? [], $event)) {
            return null;
        }
        $people = $source === 'world' ? WorldEvent::peopleNames([$event]) : array_column([...($event['joined'] ?? []), ...($event['left'] ?? [])], 'display_name');
        if (isset($filter['actor']) && !in_array(mb_strtolower($filter['actor']), array_map(mb_strtolower(...), $people), true)) {
            return null;
        }

        return ['what' => mb_substr($row['text'], 0, 160), 'values' => ['type' => $filter['type'], 'text' => mb_substr($row['text'], 0, 500)] + array_filter($event, is_scalar(...))];
    }

    /** An event a script, a plugin or an action recorded. @param array<string, mixed> $filter @param array<string, mixed> $payload @return array<string, mixed>|null */
    private static function recordedEvent(array $filter, array $payload): ?array
    {
        if ($payload['type'] !== $filter['type'] || !self::fits($filter['where'] ?? [], $payload['fields'])
            || (isset($filter['npc_id']) && !in_array($filter['npc_id'], array_column($payload['actors'], 'npc'), true))) {
            return null;
        }
        $values = ['type' => $payload['type']] + array_filter($payload['fields'], is_scalar(...));
        foreach ($payload['actors'] as $actor) {
            $values["actor.{$actor['role']}"] ??= ['id' => (string) $actor['npc'], 'name' => $actor['name']];
        }

        return ['what' => "the event {$payload['type']} happened", 'values' => $values];
    }

    /** Whether every field has its value: text whatever its case, numbers by size. @param array<string, mixed> $where @param array<string, mixed> $fields */
    private static function fits(array $where, array $fields): bool
    {
        foreach ($where as $name => $value) {
            $found = $fields[$name] ?? null;
            $same = match (true) {
                is_string($value) => is_string($found) && mb_strtolower($found) === mb_strtolower($value),
                is_bool($value) => $found === $value,
                default => (is_int($found) || is_float($found)) && (float) $found === (float) $value,
            };
            if (!$same) {
                return false;
            }
        }

        return true;
    }

    /** A script never fires its own trigger by ending. @param array<string, mixed> $trigger @param array<string, mixed> $payload @return array<string, mixed>|null */
    private static function scriptFinished(array $trigger, array $payload): ?array
    {
        $filter = $trigger['filter'];
        if ((isset($filter['script']) && !self::ranAs($filter['script'], $payload['script'])) || self::ranAs($trigger['script'], $payload['script'])
            || (isset($filter['status']) && $payload['status'] !== $filter['status'])) {
            return null;
        }

        return ['what' => "the script {$payload['script']} ended {$payload['status']}", 'values' => $payload];
    }

    /** Whether a run's name is the saved script's own, or the one a trigger gives its runs. */
    private static function ranAs(string $script, string $run): bool
    {
        return mb_strtolower($run) === mb_strtolower(Scripts::runName($script))
            || preg_match('/\A'.preg_quote(Scripts::runName($script, self::NAME_ROOM), '/').' t[0-9a-f]{8}\z/iu', $run) === 1;
    }

    /** A stored memory, diary entry or relationship change; the happening holds only its id. @param array<string, mixed> $trigger @param array<string, mixed> $payload @return array<string, mixed>|null */
    private static function committed(array $trigger, string $playthrough, array $payload): ?array
    {
        $row = AutomationFeed::committed($playthrough, $payload['kind'], $payload['id']);
        if ($row === null) {
            return null;
        }
        $filter = $trigger['filter'];
        $person = static function (mixed $identity) use ($playthrough): ?array {
            $npc = $identity === null ? null : AutomationFeed::npcOfIdentity($playthrough, (int) $identity);

            return $npc === null ? null : ['id' => (string) $npc['id'], 'name' => $npc['name']];
        };
        $npc = $person($row['actor']);
        if (isset($filter['npc_id']) && (int) ($npc['id'] ?? 0) !== $filter['npc_id']) {
            return null;
        }
        $text = isset($row['text']) ? mb_substr((string) $row['text'], 0, 500) : '';
        if ($trigger['event'] === 'memory') {
            return ['what' => ($npc['name'] ?? 'an NPC').' stored a memory: '.mb_substr($text, 0, 80), 'values' => ['npc' => $npc, 'type' => $payload['kind'], 'text' => $text]];
        }
        if ($trigger['event'] === 'diary') {
            if (isset($filter['source']) && $row['role'] !== $filter['source']) {
                return null;
            }
            $who = $row['role'] === 'npc' ? ($npc['name'] ?? 'an NPC') : "the {$row['role']}";

            return ['what' => "{$who} wrote a diary entry: ".mb_substr($text, 0, 80),
                'values' => ['npc' => $npc, 'source' => $row['role'], 'topic' => mb_substr((string) $row['topic'], 0, 200), 'text' => $text]];
        }
        $change = (int) $row['after'] - (int) $row['before'];
        $direction = $change === 0 ? null : ($change > 0 ? 'up' : 'down');
        if (isset($filter['direction']) && $direction !== $filter['direction']) {
            return null;
        }
        $target = $person($row['subject']) ?? ['id' => 'player', 'name' => (string) ($row['target'] ?? 'the player')];

        return ['what' => ($npc['name'] ?? 'an NPC')."'s view of {$target['name']} changed (".sprintf('%+d', $change).')',
            'values' => ['npc' => $npc, 'target' => $target, 'direction' => $direction, 'before' => (int) $row['before'], 'after' => (int) $row['after'],
                'change' => $change, 'type' => $row['type']]];
    }

    /**
     * Starts the trigger's script, or records why not. True when it started.
     *
     * @param array<string, mixed> $trigger
     * @param array{what: string, values: array<string, mixed>, depth: int} $match
     */
    private static function fire(array $trigger, AutomationGame $game, array $match): bool
    {
        $label = substr($trigger['id'], 0, 8);
        $origin = "trigger:{$label}";
        $now = $game->gamets();
        $entry = ['gamets' => $now, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'what' => mb_substr($match['what'], 0, 200)];
        try {
            $last = $trigger['last_fired_gamets'];
            // A last firing in the future belongs to a later save than the one loaded now.
            if ($last !== null && $now >= $last && $now < $last + ScriptSteps::gametsOf($trigger['cooldown_minutes'])) {
                throw new InvalidArgumentException('cooldown');
            }
            if ($match['depth'] >= self::MAX_DEPTH) {
                throw new InvalidArgumentException('automations started each other '.self::MAX_DEPTH.' times in a row');
            }
            $starts = AutomationFeed::startsLastHour($game->playthrough, $origin);
            if ($starts['own'] >= self::HOUR_PER_TRIGGER || $starts['all'] >= self::HOUR_ALL) {
                throw new InvalidArgumentException('started too often in the last hour');
            }
            $script = ScriptLibrary::show($trigger['script']);
            $args = TriggerFilter::fill($trigger['args'], $match['values'], array_column($script['params'], 'type', 'name'));
            $run = Scripts::run($game, ScriptLibrary::withArguments($script['params'], $script['program'], $args),
                Scripts::runName($script['name'], self::NAME_ROOM)." t{$label}", false, $origin, $match['depth'] + 1);
        } catch (InvalidArgumentException $refused) {
            $reason = mb_substr($refused->getMessage(), 0, 300);
            AutomationLibrary::recordFiring($trigger['id'], $entry + ['started' => false, 'reason' => $reason], "skipped ({$entry['what']}): {$reason}", self::HISTORY_KEEP);

            return false;
        }
        AutomationLibrary::recordFiring($trigger['id'], $entry + ['started' => true, 'script_id' => $run['script_id']], "started: {$entry['what']}", self::HISTORY_KEEP);
        \Logger::info("[automations] trigger {$label} started {$run['script_id']} on {$trigger['event']}");

        return true;
    }

    /** @return array<string, mixed> */
    private static function find(string $playthrough, mixed $id): array
    {
        $trigger = is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) === 1 ? AutomationLibrary::findTrigger($playthrough, $id) : null;

        return $trigger === null || $trigger['plugin_hidden'] ? throw new InvalidArgumentException('This playthrough has no automation with that id.') : $trigger;
    }
}
