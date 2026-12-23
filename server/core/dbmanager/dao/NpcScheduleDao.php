<?php

// Reads and writes core_npc_schedule, the NPCs' daily routines (managers/NpcTaskManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

/**
 * At most one sleep, one work and one meet entry per NPC and playthrough; a change raises the revision. A meet entry is
 * one meeting with the player on game day once_day; its outcome is written once after the window (closeMeetings). Sleep
 * and work may not overlap; a meeting may overlap either. authored marks an entry the player set or edited; the NPC's
 * next own change clears it (null in rows and saved timelines from before the column).
 */
final class NpcScheduleDao
{
    use UsesEntityManager;

    /** Game time units (gamets) per game day. */
    public const GAMETS_PER_DAY = 10000000;

    private const COLUMNS = 'id, npc_form_id, npc_plugin, npc_name, activity, start_minute, end_minute, place_name,
        location_form_id, location_plugin, revision, once_day, meeting_outcome, meeting_outcome_gamets, meeting_arrived_gamets,
        authored IS TRUE AS authored';

    /** Player inputs addressed to the NPC (the context's target) inside a window, in the reader's load ancestry. */
    private const MET_SQL = "SELECT 1 FROM public.core_history_event h
          JOIN public.core_runtime_context o ON o.session_id = h.session_id AND o.generation = h.generation
           AND o.snapshot_sequence = COALESCE(h.scene_context_sequence, h.context_sequence) AND o.playthrough_id = h.playthrough_id
          JOIN public.core_actor_identity a ON a.id = o.target_identity_id
         WHERE h.playthrough_id = :playthrough AND h.event_payload->>'type' IN ('inputtext', 'inputtext_s')
           AND upper(a.full_form_id) = upper(:form) AND lower(a.origin_plugin) = lower(:plugin)
           AND jsonb_typeof(o.context_payload#>'{world,game_time_ticks}') = 'number'
           AND (o.context_payload#>>'{world,game_time_ticks}') ~ '^[1-9][0-9]{0,15}$'
           AND (o.context_payload#>>'{world,game_time_ticks}')::bigint >= :from
           AND (o.context_payload#>>'{world,game_time_ticks}')::bigint < :to
           AND ";

    /** One NPC's entries, sleep first. @return list<array<string, mixed>> */
    public function forNpc(string $playthroughId, string $npcFormId, string $npcPlugin): array
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM public.core_npc_schedule WHERE playthrough_id = ? AND npc_form_id = ?
               AND lower(npc_plugin) = lower(?) ORDER BY activity',
            [$playthroughId, $npcFormId, $npcPlugin]
        );
    }

    /** Every entry of a playthrough, oldest first, at most $limit. @return list<array<string, mixed>> */
    public function forPlaythrough(string $playthroughId, int $limit): array
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM public.core_npc_schedule WHERE playthrough_id = ? ORDER BY id LIMIT ' . max(1, $limit),
            [$playthroughId]
        );
    }

    /**
     * The newest entries the NPCs changed themselves within the last $minutes real minutes, without decided meetings.
     *
     * @return list<array<string, mixed>>
     */
    public function recentOwnChanges(string $playthroughId, int $minutes, int $limit): array
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . " FROM public.core_npc_schedule WHERE playthrough_id = ? AND authored IS NOT TRUE
               AND meeting_outcome IS NULL AND updated_at > now() - (CAST(? AS integer) * INTERVAL '1 minute')
             ORDER BY updated_at DESC, id DESC LIMIT " . max(1, $limit),
            [$playthroughId, $minutes]
        );
    }

    /**
     * Sets the NPC's entry for one activity; an existing entry that changes gets the next revision. $onceDay is the game
     * day of a meet entry (null for sleep and work); a changed meeting starts undecided again. $authored tells
     * that the player set it.
     */
    public function set(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $activity,
        int $startMinute, int $endMinute, ?array $place, ?string &$overlap = null, ?int $onceDay = null,
        bool $authored = false): bool
    {
        $overlap = null;
        $db = $this->connection();
        $write = function () use ($db, $playthroughId, $npcFormId, $npcPlugin, $npcName, $activity,
            $startMinute, $endMinute, $place, &$overlap, $onceDay, $authored): bool {
            // Lock both slots even before the first insert. The following read needs a fresh snapshot after waiting.
            $isolation = $db->fetchOne("SELECT current_setting('transaction_isolation')
                FROM pg_advisory_xact_lock(hashtextextended('synth-schedule:' || ? || ':' || ?, 0))",
                [$playthroughId, $npcFormId]);
            if ($isolation === 'repeatable read' || $isolation === 'serializable') {
                throw new \LogicException('Schedule edits require a fresh statement snapshot.');
            }
            foreach ($this->forNpc($playthroughId, $npcFormId, $npcPlugin) as $other) {
                // Only sleep and work exclude each other. A one-time meeting takes precedence on its own day (the game
                // skips the NPC's sleep and work while it runs), so it neither blocks nor is blocked by them.
                if ($other['activity'] === $activity || $activity === 'meet' || $other['activity'] === 'meet') {
                    continue;
                }
                // Half-open daily windows intersect if either contains the other's start, including across midnight.
                $contains = static fn (int $start, int $end, int $minute): bool => $start < $end
                    ? $start <= $minute && $minute < $end
                    : $start <= $minute || $minute < $end;
                if ($contains($startMinute, $endMinute, $other['start_minute'])
                    || $contains($other['start_minute'], $other['end_minute'], $startMinute)) {
                    $overlap = $other['activity'];

                    return false;
                }
            }

            return $this->upsert($playthroughId, $npcFormId, $npcPlugin, $npcName, $activity, $startMinute, $endMinute, $place,
                $onceDay, $authored);
        };

        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, $write);
    }

    /** Write the checked activity while the transaction still holds both routine slots. */
    private function upsert(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $activity,
        int $startMinute, int $endMinute, ?array $place, ?int $onceDay, bool $authored): bool
    {
        $changed = $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_schedule (playthrough_id, npc_form_id, npc_plugin, npc_name, activity, start_minute,
                end_minute, place_name, location_form_id, location_plugin, once_day, authored)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS boolean))
             ON CONFLICT (playthrough_id, npc_form_id, activity) DO UPDATE SET start_minute = EXCLUDED.start_minute,
                end_minute = EXCLUDED.end_minute, place_name = EXCLUDED.place_name, location_form_id = EXCLUDED.location_form_id,
                location_plugin = EXCLUDED.location_plugin, npc_name = EXCLUDED.npc_name, once_day = EXCLUDED.once_day,
                authored = EXCLUDED.authored, meeting_outcome = NULL, meeting_outcome_gamets = NULL, meeting_arrived_gamets = NULL,
                revision = core_npc_schedule.revision + 1, updated_at = now()
             WHERE lower(core_npc_schedule.npc_plugin) = lower(EXCLUDED.npc_plugin)
               AND ((EXCLUDED.authored AND core_npc_schedule.authored IS NOT TRUE)
                 OR (core_npc_schedule.start_minute, core_npc_schedule.end_minute, core_npc_schedule.place_name,
                    core_npc_schedule.location_form_id, core_npc_schedule.location_plugin, core_npc_schedule.once_day)
                IS DISTINCT FROM (EXCLUDED.start_minute, EXCLUDED.end_minute, EXCLUDED.place_name,
                    EXCLUDED.location_form_id, EXCLUDED.location_plugin, EXCLUDED.once_day))',
            [$playthroughId, $npcFormId, $npcPlugin, $npcName, $activity, $startMinute, $endMinute,
             $place['name'] ?? null, $place['location_form_id'] ?? null, $place['location_plugin'] ?? null, $onceDay,
             $authored ? 'true' : 'false']
        );
        if ($changed > 0) {
            return true;
        }
        // A guarded upsert skips both foreign slots and identical repeats. Only confirm the requested owner's state.
        foreach ($this->forNpc($playthroughId, $npcFormId, $npcPlugin) as $row) {
            if ($row['activity'] === $activity) {
                return $row['start_minute'] === $startMinute && $row['end_minute'] === $endMinute && $row['once_day'] === $onceDay
                    && ($row['place']['name'] ?? null) === ($place['name'] ?? null)
                    && ($row['place']['location_form_id'] ?? null) === ($place['location_form_id'] ?? null)
                    && ($row['place']['location_plugin'] ?? null) === ($place['location_plugin'] ?? null);
            }
        }

        return false;
    }

    /**
     * Removes the NPC's entry for one activity, or every entry when $activity is null; $keepAuthored leaves the player's
     * own entries. Returns how many went.
     */
    public function clear(string $playthroughId, string $npcFormId, string $npcPlugin, ?string $activity,
        bool $keepAuthored = false): int
    {
        $db = $this->connection();
        $clear = function () use ($db, $playthroughId, $npcFormId, $npcPlugin, $activity, $keepAuthored): int {
            // Take the same lock as set and hours before DELETE can visit the slots in either order.
            $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-schedule:' || ? || ':' || ?, 0))",
                [$playthroughId, $npcFormId]);

            return $db->executeStatement(
                'DELETE FROM public.core_npc_schedule WHERE playthrough_id = ? AND npc_form_id = ?
                   AND lower(npc_plugin) = lower(?) AND (CAST(? AS text) IS NULL OR activity = ?)'
                   . ($keepAuthored ? ' AND authored IS NOT TRUE' : ''),
                [$playthroughId, $npcFormId, $npcPlugin, $activity, $activity]
            );
        };

        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, $clear);
    }

    /** The game time [from, to) of a meeting window on game day $day; a window that crosses midnight ends the next day. */
    public static function meetingWindow(int $day, int $startMinute, int $endMinute): array
    {
        $length = ($endMinute - $startMinute + 1440) % 1440;

        return [$day * self::GAMETS_PER_DAY + intdiv($startMinute * self::GAMETS_PER_DAY, 1440),
            $day * self::GAMETS_PER_DAY + intdiv(($startMinute + $length) * self::GAMETS_PER_DAY, 1440)];
    }

    /**
     * Decides every undecided meeting of the playthrough (or of one NPC) whose window ended by $now, once: met when the
     * player spoke to the NPC inside the window in the reader's load ancestry ($load: session_id, generation, sequence),
     * else no_show when the game reported the NPC at the place, else npc_missed. Each row is written only while its
     * revision is the one read and it is still undecided. Returns how many were decided.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     */
    public function closeMeetings(string $playthroughId, int $now, array $load, ?string $npcFormId = null): int
    {
        if ($now <= 0) {
            return 0;
        }
        $db = $this->connection();
        $close = function () use ($db, $playthroughId, $now, $load, $npcFormId): int {
            $closed = 0;
            foreach ($db->fetchAllAssociative(
                "SELECT id, npc_form_id, npc_plugin, revision, once_day, start_minute, end_minute, meeting_arrived_gamets
                   FROM public.core_npc_schedule WHERE playthrough_id = ? AND activity = 'meet' AND meeting_outcome IS NULL
                    AND (CAST(? AS text) IS NULL OR npc_form_id = ?) ORDER BY id",
                [$playthroughId, $npcFormId, $npcFormId]
            ) as $row) {
                [$from, $to] = self::meetingWindow((int) $row['once_day'], (int) $row['start_minute'], (int) $row['end_minute']);
                if ($to > $now) {
                    continue;
                }
                $met = $db->fetchOne(BglLifeDao::lineage() . ' ' . self::MET_SQL . BglLifeDao::visible('h') . ' LIMIT 1',
                    BglLifeDao::loadParameters($playthroughId, $load) + ['form' => (string) $row['npc_form_id'],
                        'plugin' => (string) $row['npc_plugin'], 'from' => $from, 'to' => $to],
                    ['lgeneration' => ParameterType::INTEGER, 'lsequence' => ParameterType::INTEGER,
                        'from' => ParameterType::INTEGER, 'to' => ParameterType::INTEGER]) !== false;
                $outcome = $met ? 'met' : ($row['meeting_arrived_gamets'] !== null ? 'no_show' : 'npc_missed');
                $closed += $db->executeStatement(
                    'UPDATE public.core_npc_schedule SET meeting_outcome = ?, meeting_outcome_gamets = ?, updated_at = now()
                      WHERE id = ? AND playthrough_id = ? AND revision = ? AND meeting_outcome IS NULL',
                    [$outcome, $to, (int) $row['id'], $playthroughId, (int) $row['revision']]
                );
            }

            return $closed;
        };

        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, $close);
    }

    /** Stores the game's report that the NPC reached the place of meeting $id (that revision and day), once. */
    public function recordArrival(string $playthroughId, int $id, int $revision, int $day, int $gamets): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                "UPDATE public.core_npc_schedule SET meeting_arrived_gamets = ?, updated_at = now()
                  WHERE playthrough_id = ? AND id = ? AND revision = ? AND activity = 'meet' AND once_day = ?
                    AND meeting_outcome IS NULL AND meeting_arrived_gamets IS NULL",
                [max(1, $gamets), $playthroughId, $id, $revision, $day]
            ) > 0);
    }

    /** Forgets the meeting outcomes and arrivals a save loaded at game time $gamets never reached; returns the rows changed. */
    public function rewind(string $playthroughId, int $gamets): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                "UPDATE public.core_npc_schedule
                    SET meeting_outcome = CASE WHEN meeting_outcome_gamets > ? THEN NULL ELSE meeting_outcome END,
                        meeting_outcome_gamets = CASE WHEN meeting_outcome_gamets > ? THEN NULL ELSE meeting_outcome_gamets END,
                        meeting_arrived_gamets = CASE WHEN meeting_arrived_gamets > ? THEN NULL ELSE meeting_arrived_gamets END,
                        updated_at = now()
                  WHERE playthrough_id = ? AND activity = 'meet' AND (meeting_outcome_gamets > ? OR meeting_arrived_gamets > ?)",
                [$gamets, $gamets, $gamets, $playthroughId, $gamets, $gamets]
            ));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'npc_form_id' => (string) $row['npc_form_id'],
            'npc_plugin' => (string) $row['npc_plugin'],
            'npc_name' => (string) $row['npc_name'],
            'activity' => (string) $row['activity'],
            'start_minute' => (int) $row['start_minute'],
            'end_minute' => (int) $row['end_minute'],
            'place' => $row['place_name'] === null ? null : [
                'name' => (string) $row['place_name'],
                'location_form_id' => (string) $row['location_form_id'],
                'location_plugin' => (string) $row['location_plugin'],
            ],
            'revision' => (int) $row['revision'],
            'once_day' => $row['once_day'] === null ? null : (int) $row['once_day'],
            'meeting_outcome' => $row['meeting_outcome'] === null ? null : (string) $row['meeting_outcome'],
            'meeting_outcome_gamets' => $row['meeting_outcome_gamets'] === null ? null : (int) $row['meeting_outcome_gamets'],
            'meeting_arrived_gamets' => $row['meeting_arrived_gamets'] === null ? null : (int) $row['meeting_arrived_gamets'],
            'authored' => in_array($row['authored'], [true, 't', 1, '1'], true),
        ], $this->connection()->fetchAllAssociative($sql, $params));
    }
}
