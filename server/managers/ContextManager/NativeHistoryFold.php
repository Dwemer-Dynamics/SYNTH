<?php

/**
 * Keeps spam out of a v2 (native) NPC prompt history, after CHIM 4's HistoryFold.
 *
 * The history is folded when a prompt is built; stored rows are never merged or changed, so memories, diaries, rollback
 * and the event log still see every row. fold() works on native history rows in game-time order and does five things,
 * in this order:
 *
 * - Small idle lines leave the prompt once old: furniture use, activator use and equipment swaps after IDLE_HOURS, item
 *   pickups and ambient barks after PICKUP_HOURS and BARK_HOURS game hours, player chem/food/aid use after CONSUME_HOURS.
 * - Back-to-back pickups of one actor (or crafts at one station by the player) become one list line of at most MAX_ITEMS
 *   stacks ("Sole Survivor picks up Purified Water x2, Jet, Stimpak." or "Piper picks up Stimpak x2, Jet.").
 * - Back-to-back identical observations become one line with a count ("... hacks the terminal X (3 times).").
 * - Back-to-back spoken lines of one speaker identity to the same listener within DIALOGUE_GAP_MINUTES become one line.
 * - An ambient bark repeated word for word by one speaker keeps only its newest copy.
 *
 * Fold keys come from structure: world events from the kind and forms stored with the row, speakers from their
 * identity. A folded line keeps the first row's ids and game time, so time headers and the prompt prefix stay stable;
 * FOLD_IDS lists every row it stands for. Rows of the rechat chain (utterance_id set) are never counted or listed;
 * they join only as spoken lines whose speaker no delivery receipt or rechat route decides.
 */

namespace Synth\Managers\ContextManager;

require_once __DIR__ . '/WorldEvent.php';

final class NativeHistoryFold
{
    // The row key that lists the history event ids a folded line stands for.
    public const FOLD_IDS = '_fold_ids';
    // The same factor data_history uses: game time ticks per game hour.
    private const GAMETS_PER_HOUR = 1 / 0.0000024;
    private const IDLE_HOURS = 1;
    private const PICKUP_HOURS = 6;
    private const BARK_HOURS = 6;
    // Using a chem, food or aid item (player_consume) leaves the prompt after this many game hours, like CHIM 4's eat.
    private const CONSUME_HOURS = 6;
    private const BARK_KINDS = ['hello', 'combat', 'detection', 'misc'];
    private const MAX_ITEMS = 8;
    private const ITEM_GAP_MINUTES = 5;
    private const REPEAT_GAP_MINUTES = 30;
    private const DIALOGUE_GAP_MINUTES = 10;
    private const SPOKEN_TYPES = ['chat', 'prechat', 'inputtext', 'inputtext_s'];
    // Rows whose text is a trigger document, a function result or a summary another reader parses: never counted.
    private const UNCOUNTED_TYPES = ['backgroundchat', 'infoaction', 'combatbark', 'bored', 'auto_greeting', 'logaction',
        'info_timeforward', 'actor_equipment'];

    /**
     * The stored metadata (player and input_event) of the world event rows among these rows, by history event id. A
     * failed read folds no world event.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function worldInputs(object $db, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (($row['type'] ?? '') === 'world_event' && intval($row['history_event_id'] ?? 0) > 0) {
                $ids[] = intval($row['history_event_id']);
            }
        }
        if ($ids === []) {
            return [];
        }
        try {
            $parties = \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->worldEventParties($ids);
        } catch (\Throwable $error) {
            error_log('[NativeHistoryFold] world event metadata unreadable (' . $error::class . '); world events stay unfolded');
            return [];
        }
        $inputs = [];
        foreach ($parties as $id => $party) {
            $decoded = json_decode($party, true);
            if (is_array($decoded) && is_array($decoded['input_event'] ?? null) && is_string($decoded['input_event']['kind'] ?? null)) {
                $inputs[$id] = ['player' => is_array($decoded['player'] ?? null) ? $decoded['player'] : [], 'input' => $decoded['input_event']];
            }
        }

        return $inputs;
    }

    /**
     * Folds native history rows in game-time order. $world is worldInputs(); $speechRouted lists the history event ids
     * whose speaker a delivery receipt or rechat route decides, which are never joined.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $world
     * @param array<int, mixed> $speechRouted
     * @return list<array<string, mixed>>
     */
    public static function fold(array $rows, int $nowGamets, array $world = [], array $speechRouted = []): array
    {
        $rows = array_values($rows);
        $newest = 0;
        foreach ($rows as $index => $row) {
            $newest = max($newest, intval($row['gamets'] ?? 0));
            $id = intval($row['history_event_id'] ?? 0);
            $rows[$index][self::FOLD_IDS] = $id > 0 ? [$id] : [];
        }
        $now = $nowGamets > 0 ? $nowGamets : $newest;

        return self::withoutRepeatedBarks(self::joinSpeech(self::joinRuns(self::withoutExpired($rows, $now, $world), $world), $speechRouted));
    }

    /** Every history event id the folded rows stand for. @param list<array<string, mixed>> $rows @return list<int> */
    public static function memberIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach ($row[self::FOLD_IDS] ?? [intval($row['history_event_id'] ?? 0)] as $id) {
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    // Drops idle lines older than their kind's age; rows without a known game clock stay.
    private static function withoutExpired(array $rows, int $now, array $world): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $gamets = intval($row['gamets'] ?? 0);
            $hours = null;
            if ($row['type'] === 'actor_equipment') {
                $hours = self::IDLE_HOURS;
            } elseif ($row['type'] === 'player_consume') {
                $hours = self::CONSUME_HOURS;
            } elseif ($row['type'] === 'world_event') {
                $kind = self::world($row, $world)['input']['kind'] ?? null;
                $hours = in_array($kind, ['furniture_used', 'object_activated'], true)
                    ? self::IDLE_HOURS : ($kind === 'item_picked_up' ? self::PICKUP_HOURS : null);
            } elseif (self::isBark($row)) {
                $hours = self::BARK_HOURS;
            }
            if ($hours !== null && $gamets > 0 && $now - $gamets > $hours * self::GAMETS_PER_HOUR) {
                continue;
            }
            $kept[] = $row;
        }

        return $kept;
    }

    // Joins back-to-back pickups (or crafts at one station) into one list, and identical observations into a count.
    private static function joinRuns(array $rows, array $world): array
    {
        $joined = [];
        $run = null;
        foreach ($rows as $row) {
            $item = self::itemData($row, $world);
            $repeat = $item === null ? self::repeatKey($row, $world) : null;
            $last = $joined === [] ? null : $joined[count($joined) - 1];
            $gap = $run === null ? PHP_INT_MAX : intval($row['gamets'] ?? 0) - $run['gamets'];
            if ($run !== null && $item !== null && ($run['item'] ?? null) === $item['key']
                && $gap >= 0 && $gap <= self::ITEM_GAP_MINUTES * self::GAMETS_PER_HOUR / 60
                && count(self::mergeStacks($run['stacks'], $item['stacks'])) <= self::MAX_ITEMS) {
                $run['stacks'] = self::mergeStacks($run['stacks'], $item['stacks']);
                $run['gamets'] = intval($row['gamets'] ?? 0);
                $text = self::itemText($run);
                if ($text !== null) {
                    $joined[count($joined) - 1]['data'] = $text;
                    $joined[count($joined) - 1][self::FOLD_IDS] = [...$last[self::FOLD_IDS], ...$row[self::FOLD_IDS]];
                    continue;
                }
            } elseif ($run !== null && $repeat !== null && ($run['repeat'] ?? null) === $repeat
                && $gap >= 0 && $gap <= self::REPEAT_GAP_MINUTES * self::GAMETS_PER_HOUR / 60) {
                $run['times']++;
                $run['gamets'] = intval($row['gamets'] ?? 0);
                $joined[count($joined) - 1]['data'] = rtrim($run['text'], '.') . ' (' . $run['times'] . ' times).';
                $joined[count($joined) - 1][self::FOLD_IDS] = [...$last[self::FOLD_IDS], ...$row[self::FOLD_IDS]];
                continue;
            }
            $joined[] = $row;
            $run = $item !== null ? ['item' => $item['key'], 'stacks' => $item['stacks'], 'first' => $item, 'gamets' => intval($row['gamets'] ?? 0)]
                : ($repeat !== null ? ['repeat' => $repeat, 'times' => 1, 'text' => trim(strval($row['data'] ?? '')), 'gamets' => intval($row['gamets'] ?? 0)] : null);
        }

        return $joined;
    }

    /**
     * What a pickup or craft row folds from: its run key, its stacks and its actor/player prefix, or null.
     *
     * @return array{key: string, kind: string, subject: string, stacks: list<array<string, mixed>>, input: array<string, mixed>}|null
     */
    private static function itemData(array $row, array $world): ?array
    {
        $meta = self::world($row, $world);
        $input = $meta['input'] ?? null;
        if (!self::foldable($row) || !is_array($input) || !in_array($input['kind'], ['item_picked_up', 'items_crafted'], true)) {
            return null;
        }
        try {
            $actorKey = 'player';
            $text = trim(strval($row['data'] ?? ''));
            if ($input['kind'] === 'item_picked_up') {
                $stacks = [$input['object'] + ['count' => $input['count']]];
                $station = '';
                if (array_key_exists('actor', $input)) {
                    if (!is_array($input['actor'])
                        || trim(strval($input['actor']['form_id'] ?? '')) === ''
                        || trim(strval($input['actor']['origin_plugin'] ?? '')) === ''
                        || trim(strval($input['actor']['display_name'] ?? '')) === '') {
                        return null;
                    }
                    // A teammate pickup must match its rendered actor wording verbatim and never fold with another actor.
                    if ($text !== WorldEvent::describe($input, '')) {
                        return null;
                    }
                    $withoutActor = $input;
                    unset($withoutActor['actor']);
                    $tail = WorldEvent::describe($withoutActor, '');
                    if (!str_ends_with($text, $tail) || strlen($text) === strlen($tail)) {
                        return null;
                    }
                    $subject = substr($text, 0, -strlen($tail));
                    $actorKey = 'actor:' . self::formKey($input['actor']);
                } else {
                    // The stored line is "<player><describe() with no player>"; anything else is not folded.
                    $tail = WorldEvent::describe($input, '');
                    if (!str_ends_with($text, $tail) || strlen($text) === strlen($tail)) {
                        return null;
                    }
                    $subject = substr($text, 0, -strlen($tail));
                }
            } else {
                if ($input['truncated'] !== false) {
                    return null;
                }
                $stacks = $input['items'];
                $station = isset($input['object']) ? self::formKey($input['object']) : '';
                // The stored line is "<player><describe() with no player>"; anything else is not folded.
                $tail = WorldEvent::describe($input, '');
                if (!str_ends_with($text, $tail) || strlen($text) === strlen($tail)) {
                    return null;
                }
                $subject = substr($text, 0, -strlen($tail));
            }
        } catch (\Throwable) {
            return null;
        }
        $owner = json_encode($meta['player']);

        return ['key' => $input['kind'] . '|' . $owner . '|' . $actorKey . '|' . $station . '|' . $subject,
            'kind' => $input['kind'], 'subject' => $subject,
            'stacks' => self::mergeStacks([], $stacks), 'input' => $input];
    }

    // Adds stacks to a list, summing counts of the same form; the first name of a form is kept.
    private static function mergeStacks(array $stacks, array $more): array
    {
        foreach ($more as $stack) {
            $key = self::formKey($stack);
            if (isset($stacks[$key])) {
                $stacks[$key]['count'] = min(65535, $stacks[$key]['count'] + $stack['count']);
            } else {
                $stacks[$key] = $stack;
            }
        }

        return $stacks;
    }

    // The line of a run of two or more pickups or crafts, in WorldEvent's own stack wording; null when it cannot be written.
    private static function itemText(array $run): ?string
    {
        $first = $run['first'];
        $stacks = array_values($run['stacks']);
        try {
            if ($first['kind'] === 'items_crafted') {
                return WorldEvent::describe(['items' => $stacks] + $first['input'], $first['subject']);
            }
            $names = [];
            foreach ($stacks as $stack) {
                $line = WorldEvent::describe(['kind' => 'item_picked_up', 'object' => $stack, 'count' => $stack['count']], '');
                $names[] = substr($line, strlen(' picks up '), -1);
            }
        } catch (\Throwable) {
            return null;
        }

        return $first['subject'] . ' picks up ' . implode(', ', $names) . '.';
    }

    // The key identical observations share, or null when the row is not counted.
    private static function repeatKey(array $row, array $world): ?string
    {
        $text = trim(strval($row['data'] ?? ''));
        if (!self::foldable($row) || $text === '' || str_starts_with($text, '{')
            || in_array($row['type'], self::SPOKEN_TYPES, true) || in_array($row['type'], self::UNCOUNTED_TYPES, true)) {
            return null;
        }
        if ($row['type'] !== 'world_event') {
            return $row['type'] . "\n" . $text;
        }
        $meta = self::world($row, $world);
        if ($meta === null || in_array($meta['input']['kind'], ['fast_travel', 'container_exchange', 'crime_witnessed'], true)) {
            return null;
        }
        $input = $meta['input'];
        unset($input['event_id']);

        return "world_event\n" . json_encode([$meta['player'], $input]) . "\n" . $text;
    }

    // Joins back-to-back spoken lines of one speaker identity to the same listener said close together.
    private static function joinSpeech(array $rows, array $speechRouted): array
    {
        $routed = array_flip(array_map('intval', array_keys($speechRouted)));
        $joined = [];
        foreach ($rows as $row) {
            $last = $joined === [] ? null : $joined[count($joined) - 1];
            $line = self::speechLine($row, $routed);
            $previous = $last === null ? null : self::speechLine($last, $routed);
            if ($line !== null && $previous !== null && $line['key'] === $previous['key']
                && intval($row['gamets'] ?? 0) - intval($last['_fold_last'] ?? $last['gamets'] ?? 0) >= 0
                && intval($row['gamets'] ?? 0) - intval($last['_fold_last'] ?? $last['gamets'] ?? 0) <= self::DIALOGUE_GAP_MINUTES * self::GAMETS_PER_HOUR / 60) {
                $joined[count($joined) - 1]['data'] = $previous['prefix'] . $previous['said'] . ' ' . $line['said'] . $previous['suffix'];
                $joined[count($joined) - 1]['_fold_last'] = intval($row['gamets'] ?? 0);
                $joined[count($joined) - 1][self::FOLD_IDS] = [...$last[self::FOLD_IDS], ...$row[self::FOLD_IDS]];
                continue;
            }
            $joined[] = $row;
        }
        foreach ($joined as $index => $row) {
            unset($joined[$index]['_fold_last']);
        }

        return $joined;
    }

    /**
     * A spoken row split into "Name: ", what was said and its listener suffix, with the key a joinable neighbour shares.
     *
     * @return array{key: string, prefix: string, said: string, suffix: string}|null
     */
    private static function speechLine(array $row, array $routed): ?array
    {
        $speaker = intval($row['speaker_identity_id'] ?? 0);
        $text = trim(strval($row['data'] ?? ''));
        // Heard NPC replies carry an utterance_id; they join unless a route decides their speaker. The key pins every
        // field data_history reads to pick the speaker's role, so a joined line reads as each of its rows would.
        if (!in_array($row['type'], self::SPOKEN_TYPES, true) || $speaker < 1
            || isset($routed[intval($row['history_event_id'] ?? 0)])
            || preg_match('/\A([^:\r\n]{1,255}: )(.+?)((?: \((?:talking|whispering|shouting|speaking privately|speaking loudly) to [^()]+\))?)\z/su', $text, $match) !== 1) {
            return null;
        }

        $role = (self::foldable($row) ? '' : 'utterance') . "\n" . strval($row['response_role'] ?? '') . "\n"
            . intval($row['response_actor_identity_id'] ?? 0);

        return ['key' => $row['type'] . "\n" . $speaker . "\n" . $role . "\n" . $match[1] . "\n" . mb_strtolower($match[3], 'UTF-8'),
            'prefix' => $match[1], 'said' => $match[2], 'suffix' => $match[3]];
    }

    // Keeps only the newest copy of an ambient bark one speaker said word for word more than once.
    private static function withoutRepeatedBarks(array $rows): array
    {
        $seen = [];
        $kept = [];
        foreach (array_reverse($rows) as $row) {
            if (self::isBark($row) && self::foldable($row) && trim(strval($row['data'] ?? '')) !== '') {
                $key = intval($row['speaker_identity_id'] ?? 0) . "\n" . mb_strtolower(trim(strval($row['data'])), 'UTF-8');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $kept[] = $row;
        }

        return array_reverse($kept);
    }

    // An ambient bark the player's companion overheard: a first-observed background line of a bark topic.
    private static function isBark(array $row): bool
    {
        return ($row['type'] ?? '') === 'backgroundchat' && in_array($row['topic_kind'] ?? null, self::BARK_KINDS, true);
    }

    // Rows of the rechat chain keep their own line, except as joinable speech (speechLine()).
    private static function foldable(array $row): bool
    {
        return !is_string($row['utterance_id'] ?? null) || $row['utterance_id'] === '';
    }

    private static function world(array $row, array $world): ?array
    {
        return ($row['type'] ?? '') === 'world_event' ? ($world[intval($row['history_event_id'] ?? 0)] ?? null) : null;
    }

    private static function formKey(array $form): string
    {
        return strtoupper(strval($form['form_id'] ?? '')) . '|' . strtolower(strval($form['origin_plugin'] ?? ''));
    }
}
