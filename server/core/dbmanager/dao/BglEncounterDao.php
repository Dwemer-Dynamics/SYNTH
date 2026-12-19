<?php

// Reads and writes core_bgl_encounter, the meetings of Background Life NPCs with each other and with the player and the
// conversations two NPCs held (managers/BglManager), and reads the position samples encounters are found in.
//
// Visibility follows the saved history as for the inner life (BglLifeDao::lineage()): a reader sees an encounter only when
// the load it was written in is in the ancestry of the reader's own load.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

/** Background Life encounters and conversations, read through the loaded save's ancestry. */
final class BglEncounterDao
{
    use UsesEntityManager;

    /**
     * The newest two position samples of every enrolled NPC, `rank` 1 the newest, each with whether it was read in the last
     * $freshSeconds real seconds.
     *
     * @return list<array<string, mixed>>
     */
    public function recentSamples(string $playthroughId, int $freshSeconds): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT e.npc_form_id, e.npc_name, p.rank, p.loaded, p.interior, p.dead, p.x, p.y, p.cell_form_id, p.cell_name,
                    p.worldspace_form_id, p.worldspace_name, p.location_name,
                    p.created_at > now() - make_interval(secs => :fresh) AS fresh
               FROM public.core_bgl_enrollment e
               CROSS JOIN LATERAL (SELECT q.*, row_number() OVER (ORDER BY q.id DESC) AS rank FROM public.core_bgl_position q
                    WHERE q.playthrough_id = e.playthrough_id AND q.npc_form_id = e.npc_form_id ORDER BY q.id DESC LIMIT 2) p
              WHERE e.playthrough_id = :playthrough AND e.state = 'enrolled'
              ORDER BY e.npc_form_id, p.rank",
            ['playthrough' => $playthroughId, 'fresh' => max(1, $freshSeconds)],
            ['fresh' => ParameterType::INTEGER]
        );
    }

    /**
     * Stores one encounter in the load, unless an encounter of the same two (in either order; null is the player) is visible
     * from it less than $gap game time before. A meeting of two NPCs is `pending` a conversation when $talk is set and fewer
     * than $perDay conversations were asked for since $dayStart. Returns the new id and whether it is pending, or null.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @return array{id: int, pending: bool}|null
     */
    public function record(string $playthroughId, array $load, string $npcFormId, string $npcName, ?string $otherFormId,
        string $otherName, string $place, int $gap, bool $talk, int $dayStart, int $perDay): ?array
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $playthroughId, $load, $npcFormId, $npcName, $otherFormId,
            $otherName, $place, $gap, $talk, $dayStart, $perDay): ?array {
            $connection->executeStatement("SELECT pg_advisory_xact_lock(hashtextextended('synth-bgl-encounter:' || ?, 0))",
                [$playthroughId]);
            $parameters = BglLifeDao::loadParameters($playthroughId, $load);
            $recent = $connection->fetchOne(
                BglLifeDao::lineage() . " SELECT 1 FROM public.core_bgl_encounter c
                  WHERE c.playthrough_id = :playthrough AND c.gamets > :since AND " . BglLifeDao::visible('c') . "
                    AND ((c.npc_form_id = :npc AND c.other_form_id IS NOT DISTINCT FROM CAST(:other AS text))
                      OR (c.other_form_id = :npc AND c.npc_form_id = CAST(:other AS text)))",
                $parameters + ['since' => $load['gamets'] - $gap, 'npc' => $npcFormId, 'other' => $otherFormId],
                ['since' => ParameterType::INTEGER]
            );
            if ($recent !== false) {
                return null;
            }
            $pending = $talk && $otherFormId !== null && (int) $connection->fetchOne(
                BglLifeDao::lineage() . " SELECT count(*) FROM public.core_bgl_encounter c
                  WHERE c.playthrough_id = :playthrough AND c.conversation <> 'none' AND c.gamets >= :day AND "
                    . BglLifeDao::visible('c'),
                $parameters + ['day' => $dayStart],
                ['day' => ParameterType::INTEGER]
            ) < $perDay;
            $id = $connection->fetchOne(
                'INSERT INTO public.core_bgl_encounter (playthrough_id, npc_form_id, npc_name, other_form_id, other_name, place_name,
                    gamets, conversation, session_id, generation, context_sequence) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$playthroughId, $npcFormId, $npcName, $otherFormId, $otherName, $place, $load['gamets'], $pending ? 'pending' : 'none',
                    $load['session_id'], $load['generation'], $load['sequence']]
            );

            return $id === false ? null : ['id' => (int) $id, 'pending' => $pending];
        });
    }

    /**
     * The oldest encounter of two NPCs visible from the load that waits for its conversation and happened at or after
     * $since, or null.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array{id: int, npc_form_id: string, npc_name: string, other_form_id: string, other_name: string, place_name: string,
     *     gamets: int, session_id: string, generation: int, sequence: int, npc_plugin: ?string, other_plugin: ?string}|null
     */
    public function pendingConversation(string $playthroughId, array $load, int $since): ?array
    {
        $row = $this->connection()->fetchAssociative(
            BglLifeDao::lineage() . " SELECT c.id, c.npc_form_id, c.npc_name, c.other_form_id, c.other_name, c.place_name, c.gamets,
                    c.session_id, c.generation, c.context_sequence, a.npc_plugin, b.npc_plugin AS other_plugin
               FROM public.core_bgl_encounter c
               LEFT JOIN public.core_bgl_enrollment a ON a.playthrough_id = c.playthrough_id
                    AND a.npc_form_id = c.npc_form_id AND a.state = 'enrolled'
               LEFT JOIN public.core_bgl_enrollment b ON b.playthrough_id = c.playthrough_id
                    AND b.npc_form_id = c.other_form_id AND b.state = 'enrolled'
              WHERE c.playthrough_id = :playthrough AND c.conversation = 'pending' AND c.other_form_id IS NOT NULL
                AND c.gamets >= :since AND " . BglLifeDao::visible('c') . '
              ORDER BY c.gamets, c.id LIMIT 1',
            BglLifeDao::loadParameters($playthroughId, $load) + ['since' => $since],
            ['since' => ParameterType::INTEGER]
        );

        return is_array($row) ? ['id' => (int) $row['id'], 'session_id' => (string) $row['session_id'],
            'generation' => (int) $row['generation'], 'sequence' => (int) $row['context_sequence'],
            'npc_plugin' => $row['npc_plugin'], 'other_plugin' => $row['other_plugin'], 'npc_form_id' => (string) $row['npc_form_id'],
            'npc_name' => (string) $row['npc_name'], 'other_form_id' => (string) $row['other_form_id'],
            'other_name' => (string) $row['other_name'], 'place_name' => (string) $row['place_name'], 'gamets' => (int) $row['gamets']]
            : null;
    }

    /**
     * Ends a pending conversation: `done` with its lines and summary, or `invalid`/`failed` with an error code. Returns
     * whether it was still pending. One statement.
     *
     * @param list<array{speaker: string, text: string}>|null $lines
     */
    public function finishConversation(int $id, string $status, ?array $lines, ?string $summary, ?string $error): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_bgl_encounter SET conversation = ?, lines = CAST(? AS jsonb), summary = ?, error = ?, talked_at = now()
              WHERE id = ? AND conversation = 'pending'",
            [$status, $lines === null ? null : json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $summary, $error, $id]
        ) === 1;
    }

    /**
     * The encounters of one NPC visible from the load, at or after $since, newest first, seen from that NPC: `with` is the
     * other person's name, null `with_form_id` the player.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, with: string, with_form_id: ?string, place_name: string, gamets: int, conversation: string, summary: ?string, lines: list<array{speaker: string, text: string}>}>
     */
    public function forNpc(string $playthroughId, string $npcFormId, array $load, int $since, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . " SELECT c.id, c.npc_form_id, c.npc_name, c.other_form_id, c.other_name, c.place_name, c.gamets,
                    c.conversation, c.summary, c.lines
               FROM public.core_bgl_encounter c
              WHERE c.playthrough_id = :playthrough AND (c.npc_form_id = :npc OR c.other_form_id = :npc) AND c.gamets >= :since
                AND " . BglLifeDao::visible('c') . '
              ORDER BY c.gamets DESC, c.id DESC LIMIT :limit',
            BglLifeDao::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'since' => $since, 'limit' => max(1, $limit)],
            ['since' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static function (array $row) use ($npcFormId): array {
            $mine = $row['npc_form_id'] === $npcFormId;
            $lines = is_string($row['lines']) ? json_decode($row['lines'], true) : null;

            return ['id' => (int) $row['id'], 'with' => (string) ($mine ? $row['other_name'] : $row['npc_name']),
                'with_form_id' => $mine ? ($row['other_form_id'] === null ? null : (string) $row['other_form_id']) : (string) $row['npc_form_id'],
                'place_name' => (string) $row['place_name'], 'gamets' => (int) $row['gamets'], 'conversation' => (string) $row['conversation'],
                'summary' => $row['summary'] === null ? null : (string) $row['summary'], 'lines' => is_array($lines) ? $lines : []];
        }, $rows);
    }

    /** Conversations written (or tried) in the last real hour, over every playthrough: part of the hourly call budget. */
    public function talksLastHour(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_bgl_encounter WHERE talked_at > now() - interval '1 hour'"
        );
    }
}
