<?php

// Reads and writes core_narrator_offer from the Narration page: queuing an update for a playthrough and listing the ones
// still waiting. The game's answer is written by PrivateNarratorDao under the lane's claimed lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Narration page updates waiting for the player's answer in game. */
final class NarratorOfferDao
{
    use UsesEntityManager;

    // An offer the player has not answered within this time is no longer shown in game.
    public const LIFETIME_MINUTES = 10;

    /** Queues one update and expires the playthrough's older pending one; returns the new offer id. */
    public function create(string $playthroughId, string $definitionId, int $revisionId): int
    {
        $connection = $this->connection();
        return (int) $connection->transactional(static function ($connection) use ($playthroughId, $definitionId, $revisionId): int {
            $connection->executeStatement(
                "UPDATE public.core_narrator_offer SET state = 'expired', decided_at = now() WHERE playthrough_id = ? AND state = 'pending'",
                [$playthroughId]
            );
            return (int) $connection->fetchOne(
                'INSERT INTO public.core_narrator_offer (playthrough_id, definition_id, revision_id) VALUES (?, ?, ?) RETURNING offer_id',
                [$playthroughId, $definitionId, $revisionId]
            );
        });
    }

    /** @return array<string, array{offer_id: int, definition_id: string, revision_id: int}> pending offers by playthrough */
    public function pendingByPlaythrough(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT playthrough_id, offer_id, definition_id, revision_id FROM public.core_narrator_offer
             WHERE state = 'pending' AND created_at > now() - ? * INTERVAL '1 minute'",
            [self::LIFETIME_MINUTES]
        );
        $pending = [];
        foreach ($rows as $row) {
            $pending[(string) $row['playthrough_id']] = ['offer_id' => (int) $row['offer_id'],
                'definition_id' => (string) $row['definition_id'], 'revision_id' => (int) $row['revision_id']];
        }

        return $pending;
    }
}
