<?php

// Reads and writes per-playthrough World Knowledge gameplay worker cursors (public.core_worldknowledge_gameplay_state).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractWorldknowledgeGameplayState;

final class WorldKnowledgeGameplayStateDao
{
    use UsesEntityManager;

    public function find(string $playthroughId): ?AbstractWorldknowledgeGameplayState
    {
        return $this->fresh()->find(AbstractWorldknowledgeGameplayState::class, $playthroughId);
    }

    /** @return list<AbstractWorldknowledgeGameplayState> */
    public function findAll(int $limit = 1000): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeGameplayState::class)->findBy([], ['playthroughId' => 'ASC'], max(1, $limit))
        );
    }

    /**
     * Returns the playthrough's cursors, creating them at zero if absent, and locks the row until transaction end.
     *
     * @return array{last_event_id: int, last_milestone_id: int, last_relationship_change_id: int, last_bgl_encounter_id: int, last_bgl_letter_id: int, last_party: list<int>}
     */
    public function lockState(string $playthroughId): array
    {
        $connection = $this->connection();
        $connection->executeStatement(
            'INSERT INTO public.core_worldknowledge_gameplay_state (playthrough_id) VALUES (:playthrough) ON CONFLICT (playthrough_id) DO NOTHING',
            ['playthrough' => $playthroughId]
        );
        $row = $connection->fetchAssociative(
            'SELECT last_event_id, last_milestone_id, last_relationship_change_id, last_bgl_encounter_id, last_bgl_letter_id, last_party '
            . 'FROM public.core_worldknowledge_gameplay_state WHERE playthrough_id = :playthrough FOR UPDATE',
            ['playthrough' => $playthroughId]
        );
        $party = is_string($row['last_party'] ?? null) ? json_decode($row['last_party'], true) : [];
        if (!is_array($party)) {
            $party = [];
        }

        return [
            'last_event_id' => (int) ($row['last_event_id'] ?? 0),
            'last_milestone_id' => (int) ($row['last_milestone_id'] ?? 0),
            'last_relationship_change_id' => (int) ($row['last_relationship_change_id'] ?? 0),
            'last_bgl_encounter_id' => (int) ($row['last_bgl_encounter_id'] ?? 0),
            'last_bgl_letter_id' => (int) ($row['last_bgl_letter_id'] ?? 0),
            'last_party' => array_values(array_filter(array_map('intval', $party), static fn (int $id): bool => $id > 0)),
        ];
    }

    /**
     * Saves updated cursor values for the playthrough.
     *
     * @param array{last_event_id: int, last_milestone_id: int, last_relationship_change_id: int, last_bgl_encounter_id: int, last_bgl_letter_id: int, last_party: list<int>} $state
     */
    public function saveState(string $playthroughId, array $state): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_worldknowledge_gameplay_state SET last_event_id = :event, last_milestone_id = :milestone, '
            . 'last_relationship_change_id = :relationship, last_bgl_encounter_id = :encounter, last_bgl_letter_id = :letter, '
            . 'last_party = CAST(:party AS jsonb), updated_at = CURRENT_TIMESTAMP WHERE playthrough_id = :playthrough',
            [
                'playthrough' => $playthroughId,
                'event' => max(0, $state['last_event_id']),
                'milestone' => max(0, $state['last_milestone_id']),
                'relationship' => max(0, $state['last_relationship_change_id']),
                'encounter' => max(0, $state['last_bgl_encounter_id']),
                'letter' => max(0, $state['last_bgl_letter_id']),
                'party' => json_encode(array_values($state['last_party']), JSON_THROW_ON_ERROR),
            ]
        );
    }
}
