<?php

// Reads core_narrator_lane_head. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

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
     * @return array{state_id: ?string, playthrough_id: string}|null
     */
    public function lockHead(string $sessionId, int $generation): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT state_id, playthrough_id FROM public.core_narrator_lane_head WHERE session_id = ? AND generation = ? FOR UPDATE',
            [$sessionId, $generation]
        );

        return $row === false ? null : $row;
    }

    /**
     * Each playthrough's roster as its newest lane left it, newest playthrough first: the applied revisions with their
     * names and the selected definition. A lane that never applied a narrator lists none.
     *
     * @return list<array{playthrough_id: string, updated_at: string, selected: ?string, applied: list<array{definition_id: string, revision_id: int, name: string}>}>
     */
    public function rosters(int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT h.playthrough_id, h.updated_at, s.selected_definition_id, e.key AS definition_id, r.revision_id, r.name
             FROM (SELECT DISTINCT ON (playthrough_id) playthrough_id, state_id, updated_at FROM public.core_narrator_lane_head
                   ORDER BY playthrough_id, updated_at DESC) h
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
                $rosters[$key] = ['playthrough_id' => $key, 'updated_at' => substr((string) $row['updated_at'], 0, 16),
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
             WHERE h.session_id = ? AND h.generation = ?',
            [$sessionId, $generation]
        );

        return $row === false ? null : ['definition_id' => (string) $row['definition_id'], 'revision_id' => (int) $row['revision_id'],
            'name' => (string) $row['name'], 'voice' => (string) $row['voice'],
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id']];
    }

    /** Opens the lane of this session generation at the given private narrator state (null for the empty state). */
    public function open(string $sessionId, int $generation, string $playthroughId, ?int $stateId): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_narrator_lane_head (session_id, generation, playthrough_id, state_id) VALUES (?, ?, ?, ?)',
            [$sessionId, $generation, $playthroughId, $stateId]
        );
    }
}
