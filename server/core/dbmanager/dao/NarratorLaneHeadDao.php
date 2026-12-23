<?php

// Context publication opens and captures narrator lanes in the caller's transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractNarratorLaneHead;

/** Finds rows of core_narrator_lane_head. */
final class NarratorLaneHeadDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $sessionId, int|string $generation): ?AbstractNarratorLaneHead
    {
        return $this->fresh()->find(AbstractNarratorLaneHead::class, ['sessionId' => $sessionId, 'generation' => $generation]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractNarratorLaneHead> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractNarratorLaneHead::class)->findBy([], ['sessionId' => 'ASC', 'generation' => 'ASC'], max(1, $limit)));
    }

    /**
     * The lane head of this session generation, locked FOR UPDATE until the caller's open transaction ends (the read joins that
     * transaction because it runs on the same session); null when the lane has no head. Failures throw.
     *
     * @return array{state_id: ?string, playthrough_id: string, active: bool|string|int}|null
     */
    public function lockHead(string $sessionId, int $generation): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT state_id, playthrough_id, NOT superseded AS active FROM public.core_narrator_lane_head
             WHERE session_id = ? AND generation = ? FOR UPDATE',
            [$sessionId, $generation]
        );

        return $row === false ? null : $row;
    }

    /**
     * Each playthrough's roster as its newest lane left it, newest playthrough first: the applied revisions with their
     * names, the selected definition and the player's name when the game has sent one. A lane that never applied a narrator lists none.
     *
     * @return list<array{playthrough_id: string, player: string, state_id: int, conversation: array, updated_at: string, selected: ?string, applied: list<array{definition_id: string, revision_id: int, name: string}>}>
     */
    public function rosters(int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT h.playthrough_id, h.updated_at, h.state_id, c.revision, c.preferences, s.selected_definition_id, e.key AS definition_id, r.revision_id, r.name, p.display_name AS player
             FROM (SELECT DISTINCT ON (playthrough_id) playthrough_id, state_id, updated_at FROM public.core_narrator_lane_head
                   WHERE NOT superseded ORDER BY playthrough_id, updated_at DESC, session_id DESC, generation DESC) h
             LEFT JOIN LATERAL (SELECT display_name FROM public.core_actor_identity
                   WHERE playthrough_id = h.playthrough_id AND full_form_id = \'0x00000014\' AND origin_plugin = \'Fallout4.esm\'
                   ORDER BY id DESC LIMIT 1) p ON true
             LEFT JOIN public.core_narrator_conversation c ON c.playthrough_id = h.playthrough_id
             LEFT JOIN public.core_narrator_state s ON s.state_id = h.state_id
             LEFT JOIN LATERAL jsonb_each_text(COALESCE(s.applied_revisions, \'{}\'::jsonb)) e ON true
             LEFT JOIN public.core_narrator_definition_revision r ON r.revision_id = e.value::bigint
             ORDER BY h.updated_at DESC, h.playthrough_id, lower(r.name)'
        );
        $rosters = [];
        foreach ($rows as $row) {
            $key = (string) $row['playthrough_id'];
            if (!isset($rosters[$key])) {
                if (count($rosters) >= max(1, $limit)) break;
                $rosters[$key] = ['playthrough_id' => $key, 'player' => (string) ($row['player'] ?? ''), 'state_id' => (int) $row['state_id'],
                    'conversation' => ['revision' => (int) $row['revision']] + json_decode($row['preferences'] ?? '{}', true, 4, JSON_THROW_ON_ERROR),
                    'updated_at' => substr((string) $row['updated_at'], 0, 16),
                    'selected' => $row['selected_definition_id'] === null ? null : (string) $row['selected_definition_id'], 'applied' => []];
            }
            if ($row['definition_id'] !== null && $row['revision_id'] !== null) {
                $rosters[$key]['applied'][] = ['definition_id' => (string) $row['definition_id'],
                    'revision_id' => (int) $row['revision_id'], 'name' => (string) $row['name']];
            }
        }

        return array_values($rosters);
    }

    /**
     * The revision the lane of this session generation has selected, or null when it selected none.
     *
     * @return array{definition_id: string, revision_id: int, name: string, voice: string, profile_id: ?int}|null
     */
    public function selectedRevision(string $sessionId, int $generation): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT r.definition_id, r.revision_id, r.name, r.voice, r.profile_id
             FROM public.core_narrator_lane_head h
             JOIN public.core_narrator_state s ON s.state_id = h.state_id AND s.selected_definition_id IS NOT NULL
             JOIN public.core_narrator_definition_revision r
               ON r.revision_id = (s.applied_revisions ->> s.selected_definition_id)::bigint
             WHERE h.session_id = ? AND h.generation = ? AND NOT h.superseded',
            [$sessionId, $generation]
        );

        return $row === false ? null : ['definition_id' => (string) $row['definition_id'], 'revision_id' => (int) $row['revision_id'],
            'name' => (string) $row['name'], 'voice' => (string) $row['voice'],
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id']];
    }

    // First serialize concurrent opens, including the first head. Then lock every live head, even those without
    // invitations. Single-lane writers lock only their own head and never take the playthrough lock afterwards.
    public static function lockPlaythrough(\Doctrine\DBAL\Connection $connection, string $playthroughId): void
    {
        $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtext('synth.narrator.lanes'), hashtext(?))", [$playthroughId]);
        $connection->executeQuery(
            'SELECT 1 FROM public.core_narrator_lane_head WHERE playthrough_id = ? AND NOT superseded
             ORDER BY session_id, generation FOR UPDATE', [$playthroughId]
        )->free();
    }

    /** Opens the lane of this session generation at the given private narrator state (null for the empty state). */
    public function open(string $sessionId, int $generation, string $playthroughId, ?int $stateId): void
    {
        $connection = $this->connection();
        self::lockPlaythrough($connection, $playthroughId);
        if ($stateId !== null) {
            // Publish restored assignments under the same profile locks as a new selection. A pending
            // update can also become eligible again on its original state. Lock in stable ID order.
            // Missing rows never veto a load. Keep their explicit IDs for read-time refusal and recovery.
            $connection->executeQuery(
                "SELECT p.id FROM public.core_profiles p
                 WHERE p.id IN (
                     SELECT r.profile_id FROM public.core_narrator_state s
                     CROSS JOIN LATERAL jsonb_each_text(s.applied_revisions) a
                     JOIN public.core_narrator_definition_revision r
                       ON r.revision_id = a.value::bigint AND r.definition_id = a.key
                     WHERE s.state_id = ? AND s.playthrough_id = ?
                     UNION ALL
                     SELECT r.profile_id FROM public.core_narrator_offer o
                     JOIN public.core_narrator_definition_revision r USING (definition_id, revision_id)
                     WHERE o.target_state_id = ? AND o.playthrough_id = ? AND o.state = 'pending'
                       AND NOT o.switch_selection
                 )
                 ORDER BY p.id FOR KEY SHARE OF p",
                [$stateId, $playthroughId, $stateId, $playthroughId]
            )->free();
        }
        // The head locks exclude new claims and receipts. A live turn may still be transcribing without
        // output. If terminal commit wins the execution lock, revoke only its still-unheard reply.
        $connection->executeStatement(
            "UPDATE public.core_request_execution e
             SET state = 'cancelled', response_body = NULL, error_code = 'request_cancelled', completed_at = NOW()
             FROM public.core_narrator_lane_head h
             WHERE h.playthrough_id = ?
               AND e.session_id = h.session_id AND e.generation = h.generation
               AND e.event_type = 'narrator_turn'
               AND ((NOT h.superseded AND e.state IN ('claimed', 'streaming')) OR (e.state IN ('complete', 'failed') AND EXISTS (
                   SELECT 1 FROM public.core_narrator_pending_output p
                   WHERE p.session_id = e.session_id AND p.generation = e.generation
                     AND p.request_id = e.request_id AND p.turn_id = e.turn_id
                     AND p.playthrough_id = h.playthrough_id AND p.state IN ('pending', 'generated', 'cancelled')
               )))",
            [$playthroughId]
        );
        $connection->executeStatement(
            'UPDATE public.core_narrator_lane_head SET invitation = NULL, superseded = true
             WHERE playthrough_id = ? AND NOT superseded', [$playthroughId]
        );
        $connection->executeStatement(
            'INSERT INTO public.core_narrator_lane_head (session_id, generation, playthrough_id, state_id) VALUES (?, ?, ?, ?)',
            [$sessionId, $generation, $playthroughId, $stateId]
        );
    }
}
