<?php

// Reads and writes core_npc_schedule, the NPCs' daily routines (managers/NpcTaskManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** At most one sleep and one work entry per NPC and playthrough; a change raises the revision. */
final class NpcScheduleDao
{
    use UsesEntityManager;

    private const COLUMNS = 'id, npc_form_id, npc_plugin, npc_name, activity, start_minute, end_minute, place_name,
        location_form_id, location_plugin, revision';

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

    /** Sets the NPC's entry for one activity; an existing entry that changes gets the next revision. */
    public function set(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $activity,
        int $startMinute, int $endMinute, ?array $place, ?string &$overlap = null): bool
    {
        $overlap = null;
        $db = $this->connection();
        $active = $db->getDriver() instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
            : $db->isTransactionActive();

        $write = function () use ($db, $playthroughId, $npcFormId, $npcPlugin, $npcName, $activity,
            $startMinute, $endMinute, $place, &$overlap): bool {
            // Lock both slots even before the first insert. The following read needs a fresh snapshot after waiting.
            $isolation = $db->fetchOne("SELECT current_setting('transaction_isolation')
                FROM pg_advisory_xact_lock(hashtextextended('synth-schedule:' || ? || ':' || ?, 0))",
                [$playthroughId, $npcFormId]);
            if ($isolation === 'repeatable read' || $isolation === 'serializable') {
                throw new \LogicException('Schedule edits require a fresh statement snapshot.');
            }
            foreach ($this->forNpc($playthroughId, $npcFormId, $npcPlugin) as $other) {
                if ($other['activity'] === $activity) {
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

            return $this->upsert($playthroughId, $npcFormId, $npcPlugin, $npcName, $activity, $startMinute, $endMinute, $place);
        };

        return $active ? $write() : $this->inTransaction($write);
    }

    /** Write the checked activity while the transaction still holds both routine slots. */
    private function upsert(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $activity,
        int $startMinute, int $endMinute, ?array $place): bool
    {
        $changed = $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_schedule (playthrough_id, npc_form_id, npc_plugin, npc_name, activity, start_minute,
                end_minute, place_name, location_form_id, location_plugin)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (playthrough_id, npc_form_id, activity) DO UPDATE SET start_minute = EXCLUDED.start_minute,
                end_minute = EXCLUDED.end_minute, place_name = EXCLUDED.place_name, location_form_id = EXCLUDED.location_form_id,
                location_plugin = EXCLUDED.location_plugin, npc_name = EXCLUDED.npc_name,
                revision = core_npc_schedule.revision + 1, updated_at = now()
             WHERE lower(core_npc_schedule.npc_plugin) = lower(EXCLUDED.npc_plugin)
               AND (core_npc_schedule.start_minute, core_npc_schedule.end_minute, core_npc_schedule.place_name,
                    core_npc_schedule.location_form_id, core_npc_schedule.location_plugin)
                IS DISTINCT FROM (EXCLUDED.start_minute, EXCLUDED.end_minute, EXCLUDED.place_name,
                    EXCLUDED.location_form_id, EXCLUDED.location_plugin)',
            [$playthroughId, $npcFormId, $npcPlugin, $npcName, $activity, $startMinute, $endMinute,
             $place['name'] ?? null, $place['location_form_id'] ?? null, $place['location_plugin'] ?? null]
        );
        if ($changed > 0) {
            return true;
        }
        // A guarded upsert skips both foreign slots and identical repeats. Only confirm the requested owner's state.
        foreach ($this->forNpc($playthroughId, $npcFormId, $npcPlugin) as $row) {
            if ($row['activity'] === $activity) {
                return $row['start_minute'] === $startMinute && $row['end_minute'] === $endMinute
                    && ($row['place']['name'] ?? null) === ($place['name'] ?? null)
                    && ($row['place']['location_form_id'] ?? null) === ($place['location_form_id'] ?? null)
                    && ($row['place']['location_plugin'] ?? null) === ($place['location_plugin'] ?? null);
            }
        }

        return false;
    }

    /** Removes the NPC's entry for one activity, or every entry when $activity is null; returns how many went. */
    public function clear(string $playthroughId, string $npcFormId, string $npcPlugin, ?string $activity): int
    {
        $db = $this->connection();
        $active = $db->getDriver() instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
            : $db->isTransactionActive();

        $clear = function () use ($db, $playthroughId, $npcFormId, $npcPlugin, $activity): int {
            // Take the same lock as set and hours before DELETE can visit the slots in either order.
            $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-schedule:' || ? || ':' || ?, 0))",
                [$playthroughId, $npcFormId]);

            return $db->executeStatement(
                'DELETE FROM public.core_npc_schedule WHERE playthrough_id = ? AND npc_form_id = ?
                   AND lower(npc_plugin) = lower(?) AND (CAST(? AS text) IS NULL OR activity = ?)',
                [$playthroughId, $npcFormId, $npcPlugin, $activity, $activity]
            );
        };

        return $active ? $clear() : $this->inTransaction($clear);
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
        ], $this->connection()->fetchAllAssociative($sql, $params));
    }
}
