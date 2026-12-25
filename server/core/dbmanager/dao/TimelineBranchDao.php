<?php

// Find history that an older load left behind. SYNTH keeps it stored but out of what NPCs know.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Managers\ConfigManager\ConfigManager;

final class TimelineBranchDao {
    use UsesEntityManager;

    private const DAY_TICKS = 10000000;
    private const MAX_LOADS = 5000;
    private const MAX_ROWS = 100;

    /**
     * One row per abandoned line of play, newest first. Everything is worked out from the save anchors that already decide
     * what NPCs know, so nothing is stored and nothing is locked. Play with no recorded link to the current load is left
     * out: it cannot be told apart from another game with the same save ID.
     *
     * @return array{rows: list<array<string, mixed>>, more: bool, threshold_days: float}
     */
    public function hidden(): array {
        [$rows, $loads] = $this->lines(false);
        foreach ($rows as &$row) {
            unset($row['line']);
        }
        unset($row);
        $configured = ConfigManager::shared()->effective('SAVE_ROLLBACK_PROMPT_DAYS');
        $thresholdDays = max(0.0, is_numeric($configured) ? (float) $configured : 1.0);
        return [
            'rows' => array_slice($rows, 0, self::MAX_ROWS),
            'more' => count($rows) > self::MAX_ROWS || $loads >= self::MAX_LOADS,
            'threshold_days' => $thresholdDays,
        ];
    }

    /**
     * Finds one specific abandoned line of play by playthrough, runtime variant and line ID, with the deletion parts and
     * watermark through value needed by HistoryRollbackDao::keepTimeline() and deleteTimeline().
     *
     * @return array{id: string, playthrough_id: string, runtime_variant: string, through: int, parts: list<array{s: string, g: int, event: int}>, kept: bool, bookmark: ?array<string, mixed>, selected: bool, events: int, memories: int}|null
     */
    public function findLine(string $playthroughId, string $runtimeVariant, string $line): ?array {
        foreach ($this->lines(true)[0] as $row) {
            if ([$row['playthrough_id'], $row['runtime_variant'], $row['id']] !== [$playthroughId, $runtimeVariant, $line]) {
                continue;
            }
            return [
                'id' => $row['id'],
                'playthrough_id' => $row['playthrough_id'],
                'runtime_variant' => $row['runtime_variant'],
                'through' => $row['line']['through'],
                'parts' => $row['line']['parts'],
                'kept' => (bool) $row['kept'],
                'bookmark' => $row['bookmark'],
                'selected' => (bool) $row['selected'],
                'events' => (int) $row['events'],
                'memories' => (int) $row['memories'],
            ];
        }
        return null;
    }

    /**
     * The lines past the newest $keep of each playthrough and mode, oldest first. A line the player answered Keep for, even in
     * part, or that has a history bookmark (deleted copies can be recovered) is neither counted nor returned.
     *
     * @return list<array{id: string, playthrough_id: string, runtime_variant: string, through: int, parts: list<array{s: string, g: int, event: int}>}>
     */
    public function surplus(int $keep): array {
        $kept = $surplus = [];
        foreach ($this->lines(true)[0] as $row) {
            $save = $row['runtime_variant'] . ' ' . $row['playthrough_id'];
            if ($row['line']['answered'] || $row['bookmark'] !== null || ($kept[$save] = ($kept[$save] ?? 0) + 1) <= $keep) {
                continue;
            }
            $surplus[] = ['id' => $row['id'], 'playthrough_id' => $row['playthrough_id'], 'runtime_variant' => $row['runtime_variant'],
                'through' => $row['line']['through'], 'parts' => $row['line']['parts']];
        }
        return array_reverse($surplus);
    }

    /** Every abandoned line of play, newest first, with what a deletion needs under "line"; and how many loads were read. */
    private function lines(bool $deletedBookmarks): array {
        $loads = $this->loads();
        $cuts = $this->visible($loads);
        $groups = [];
        foreach (array_keys($loads) as $key) {
            $root = $this->root($key, $loads, $cuts);
            if ($root !== null) {
                $groups[$root][] = $key;
            }
        }
        $held = $this->held(array_merge(...array_values($groups)), $loads, $cuts);
        $bookmarks = $this->bookmarks($deletedBookmarks);
        $kept = $this->connection()->fetchAllKeyValue("SELECT config_key, config_value FROM public.core_config_setting
            WHERE scope = 'save_rollback' AND config_value ~ '^[0-9]{1,16}$'");
        $rows = [];
        foreach ($groups as $root => $members) {
            $row = $this->describe($members, $loads, $cuts, $held, $bookmarks);
            if ($row !== null) {
                $watermark = (int) ($kept[$row['playthrough_id']] ?? 0);
                $row['kept'] = $row['through'] <= $watermark;
                $row['line'] = ['through' => $row['through'], 'answered' => $row['since'] <= $watermark,
                    'parts' => array_map(static fn (string $key): array => ['s' => $loads[$key]['session_id'],
                        'g' => (int) $loads[$key]['generation'], 'event' => $cuts[$key]['event'] ?? 0], $members)];
                unset($row['through'], $row['since']);
                $rows[] = ['id' => (string) $root] + $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => $b['made'] <=> $a['made']);
        return [$rows, count($loads)];
    }

    /** Every load with its first context, and the saved context it continued from when that one is still stored. */
    private function loads(): array {
        $anchor = static fn (string $field): string => "CASE WHEN f.anchor->>'{$field}' ~ '^[1-9][0-9]{0,15}$' THEN (f.anchor->>'{$field}')::bigint END";
        $rows = $this->connection()->fetchAllAssociative("
            WITH load AS MATERIALIZED (
                SELECT session_id, generation, min(snapshot_sequence) AS first, min(received_at) AS began, max(received_at) AS ended
                FROM public.core_runtime_context GROUP BY session_id, generation
                ORDER BY max(received_at) DESC, session_id, generation LIMIT " . self::MAX_LOADS . "
            ), f AS MATERIALIZED (
                SELECT load.*, c.playthrough_id, c.player_identity_id, r.runtime_variant,
                    (r.state = 'active' AND r.active_generation = load.generation)::int AS live,
                    CASE WHEN c.context_payload#>>'{world,game_time_ticks}' ~ '^[0-9]{1,18}$'
                        THEN (c.context_payload#>>'{world,game_time_ticks}')::bigint END AS ticks,
                    COALESCE(c.history_parent, c.context_payload->'loaded_context') AS anchor
                FROM load JOIN public.core_runtime_context c ON c.session_id = load.session_id AND c.generation = load.generation
                    AND c.snapshot_sequence = load.first
                JOIN public.core_runtime_session r ON r.session_id = load.session_id
                WHERE c.playthrough_id <> 'unknown' AND c.playthrough_id NOT LIKE 'unbound:%'
            )
            SELECT f.session_id, f.generation, f.playthrough_id, f.runtime_variant, f.began, f.ended, f.live, f.ticks,
                a.session_id AS parent_session, a.generation AS parent_generation, a.snapshot_sequence AS parent_sequence,
                a.history_event_id AS parent_event
            FROM f LEFT JOIN (public.core_runtime_context a JOIN public.core_runtime_session ar ON ar.session_id = a.session_id)
                ON a.session_id = f.anchor->>'session_id' AND a.generation = ({$anchor('generation')})
                AND a.snapshot_sequence = ({$anchor('context_sequence')}) AND a.playthrough_id = f.playthrough_id
                AND a.playthrough_id = f.anchor->>'playthrough_id' AND a.player_identity_id = f.player_identity_id
                AND a.history_event_id IS NOT NULL AND ar.runtime_variant = f.runtime_variant
            ORDER BY f.ended DESC, f.session_id, f.generation");
        $loads = [];
        foreach ($rows as $row) {
            $row['parent'] = $row['parent_session'] === null ? null : $row['parent_session'] . '/' . $row['parent_generation'];
            $loads[$row['session_id'] . '/' . $row['generation']] = $row;
        }
        return $loads;
    }

    /**
     * Walk back from the newest load of each save and mode. Each load on the way is known up to the context the next one
     * continued from; the newest is known to its end.
     *
     * @return array<string, array{sequence: int, event: int}>
     */
    private function visible(array $loads): array {
        $cuts = $newest = [];
        foreach ($loads as $key => $load) {
            $save = $load['runtime_variant'] . ' ' . $load['playthrough_id'];
            if (isset($newest[$save])) {
                continue;
            }
            $newest[$save] = true;
            $cut = ['sequence' => PHP_INT_MAX, 'event' => PHP_INT_MAX];
            for ($depth = 0; $depth < 64 && isset($loads[$key]) && !isset($cuts[$key]); $depth++) {
                $cuts[$key] = $cut;
                $cut = ['sequence' => (int) $loads[$key]['parent_sequence'], 'event' => (int) $loads[$key]['parent_event']];
                $key = $loads[$key]['parent'];
                if ($key === null) {
                    break;
                }
            }
        }
        return $cuts;
    }

    /** The load where a hidden line starts, or null for the newest load and for play with no link to it. */
    private function root(string $key, array $loads, array $cuts): ?string {
        for ($depth = 0; $depth < self::MAX_LOADS; $depth++) {
            if (isset($cuts[$key])) {
                return $cuts[$key]['sequence'] === PHP_INT_MAX ? null : $key;
            }
            $parent = $loads[$key]['parent'];
            if ($parent === null || !isset($loads[$parent])) {
                return null;
            }
            if (isset($cuts[$parent]) && (int) $loads[$key]['parent_sequence'] <= $cuts[$parent]['sequence']) {
                return $key;
            }
            $key = $parent;
        }
        return null;
    }

    /** Count what each load holds past its known part. A memory counts once it has been written. */
    private function held(array $keys, array $loads, array $cuts): array {
        if ($keys === []) {
            return [];
        }
        $parts = json_encode(array_map(static fn (string $key): array => [
            'key' => $key, 's' => $loads[$key]['session_id'], 'g' => (int) $loads[$key]['generation'],
            'event' => $cuts[$key]['event'] ?? 0, 'sequence' => $cuts[$key]['sequence'] ?? 0,
        ], $keys), JSON_THROW_ON_ERROR);
        return $this->connection()->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT part.key, h.events, h.since, h.through, h.ticks, m.memories
            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS part(key text, s text, g bigint, event bigint, sequence bigint)
            CROSS JOIN LATERAL (SELECT count(*) AS events, min(id) AS since, max(id) AS through,
                    max(CASE WHEN event_payload->>'gamets' ~ '^[0-9]{1,18}$' THEN (event_payload->>'gamets')::bigint END) AS ticks
                FROM public.core_history_event WHERE session_id = part.s AND generation = part.g AND id > part.event) h
            CROSS JOIN LATERAL (SELECT count(*) AS memories FROM public.core_memory_batch b
                WHERE b.session_id = part.s AND b.generation = part.g AND b.context_sequence > part.sequence
                    AND EXISTS (SELECT 1 FROM public.core_memory_summary WHERE batch_id = b.id)) m
            SQL, [$parts]);
    }

    /**
     * History bookmarks still in the list, or with $deleted also those in Recovery, newest first. Switching to a line of play
     * goes through one of these.
     */
    private function bookmarks(bool $deleted): array {
        return $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT archive_id, label, (selected_save IS NOT NULL)::int AS selected, (state_copy#>>'{head,context_sequence}')::bigint AS sequence,
                concat(state_copy#>>'{head,session_id}', '/', state_copy#>>'{head,generation}') AS load
            FROM public.core_timeline_archive
            WHERE (CAST(? AS boolean) OR deleted_at IS NULL) AND jsonb_exists(state_copy, 'head') ORDER BY created_at DESC, archive_id
            SQL, [$deleted ? 'true' : 'false']);
    }

    private function describe(array $members, array $loads, array $cuts, array $held, array $bookmarks): ?array {
        $events = $memories = $through = $ticks = 0;
        $since = PHP_INT_MAX;
        $ended = '';
        foreach ($members as $key) {
            $events += (int) $held[$key]['events'];
            $memories += (int) $held[$key]['memories'];
            $through = max($through, (int) $held[$key]['through']);
            $since = min($since, (int) ($held[$key]['since'] ?? PHP_INT_MAX));
            $ticks = max($ticks, (int) $held[$key]['ticks']);
            $ended = max($ended, (string) $loads[$key]['ended']);
        }
        if ($events === 0) {
            return null;
        }
        $first = $loads[$members[0]];
        // The load that left this line is the first one after it. Loads are newest first.
        $left = null;
        foreach ($loads as $key => $load) {
            if ($load['ended'] < $ended) {
                break;
            }
            if ($load['playthrough_id'] === $first['playthrough_id'] && $load['runtime_variant'] === $first['runtime_variant']
                && $load['began'] >= $ended && !in_array($key, $members, true)) {
                $left = $load;
            }
        }
        $playing = array_filter($loads, static fn (array $load): bool => (int) $load['live'] === 1
            && $load['playthrough_id'] === $first['playthrough_id'] && $load['runtime_variant'] === $first['runtime_variant']);
        $own = array_values(array_filter($bookmarks, static fn (array $row): bool => in_array($row['load'], $members, true)
            && (int) $row['sequence'] > ($cuts[$row['load']]['sequence'] ?? 0)));
        return [
            'playthrough_id' => $first['playthrough_id'], 'runtime_variant' => $first['runtime_variant'], 'playing' => $playing !== [],
            'made' => $left['began'] ?? $ended,
            'days' => $ticks > 0 && $left !== null && $left['ticks'] !== null && $ticks > (int) $left['ticks']
                ? round(($ticks - (int) $left['ticks']) / self::DAY_TICKS, 1) : null,
            'events' => $events, 'memories' => $memories, 'through' => $through, 'since' => $since,
            'bookmark' => $own === [] ? null : ['id' => $own[0]['archive_id'], 'label' => $own[0]['label']], 'selected' => array_sum(array_column($own, 'selected')) > 0,
        ];
    }
}
