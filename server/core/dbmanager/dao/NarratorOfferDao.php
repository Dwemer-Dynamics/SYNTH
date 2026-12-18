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

    /** Queues one update and expires the checkpoint's older pending one; returns the new offer id. */
    public function create(string $playthroughId, string $definitionId, int $revisionId, int $target, bool $switch): int
    {
        $connection = $this->connection();
        return $this->inTransaction(static function () use ($connection, $playthroughId, $definitionId, $revisionId, $target, $switch): int {
            self::lockTarget($connection, $playthroughId, $target);
            // Serialize with retirement and edits. Read the latest revision in a fresh snapshot after waiting.
            $live = $connection->fetchOne(
                'SELECT 1 FROM public.core_narrator_definition WHERE definition_id=? AND retired_at IS NULL FOR SHARE',
                [$definitionId]
            );
            $revision = $connection->fetchAssociative(
                'SELECT r.profile_id, s.applied_revisions ->> r.definition_id AS applied, s.selected_definition_id,
                    (SELECT MAX(revision_id) FROM public.core_narrator_definition_revision WHERE definition_id=r.definition_id) AS latest
                 FROM public.core_narrator_definition_revision r JOIN public.core_narrator_state s ON s.state_id=?
                 WHERE r.definition_id=? AND r.revision_id=? AND s.playthrough_id=?',
                [$target, $definitionId, $revisionId, $playthroughId]
            );
            if (!$live || !$revision || $revision['applied'] === null
                || ($switch ? ((int) $revision['applied'] !== $revisionId || $revision['selected_definition_id'] === $definitionId)
                    : ((int) $revision['latest'] !== $revisionId || (int) $revision['applied'] >= $revisionId))
                || ($revision['profile_id'] !== null && $connection->fetchOne(
                    'SELECT 1 FROM public.core_profiles WHERE id=? FOR KEY SHARE', [$revision['profile_id']]
                ) === false)) {
                throw new \DomainException('That selection or revision is unavailable. Reload the roster.');
            }
            $connection->executeStatement(
                "UPDATE public.core_narrator_offer SET state = 'expired', decided_at = now() WHERE playthrough_id = ? AND target_state_id = ? AND state = 'pending'",
                [$playthroughId, $target]
            );
            return (int) $connection->fetchOne(
                'INSERT INTO public.core_narrator_offer (playthrough_id, definition_id, revision_id, target_state_id, switch_selection) VALUES (?, ?, ?, ?, ?) RETURNING offer_id',
                [$playthroughId, $definitionId, $revisionId, $target, $switch ? 'true' : 'false']
            );
        });
    }

    // A request from a stale browser tab must never silently retarget a different save.
    private static function lockTarget(\Doctrine\DBAL\Connection $connection, string $playthrough, int $target): void
    {
        NarratorLaneHeadDao::lockPlaythrough($connection, $playthrough);
        $id = $connection->fetchOne(
            'SELECT state_id FROM public.core_narrator_lane_head WHERE playthrough_id = ? AND NOT superseded
             ORDER BY updated_at DESC, session_id DESC, generation DESC LIMIT 1', [$playthrough]
        );
        if ($target < 1 || (int) $id !== $target) {
            throw new \DomainException('The loaded save changed. Reload the roster.');
        }
    }

    /** Replace only this playthrough's guest preferences, never a queued switch or shared narration fields. */
    public function saveConversation(string $playthrough, int $target, int $revision, array $preferences): int
    {
        $connection = $this->connection();
        return $this->inTransaction(static function () use ($connection, $playthrough, $target, $revision, $preferences): int {
            self::lockTarget($connection, $playthrough, $target);
            $json = json_encode($preferences, JSON_THROW_ON_ERROR);
            $next = $revision === 0
                ? $connection->fetchOne('INSERT INTO public.core_narrator_conversation (playthrough_id, revision, preferences)
                    VALUES (?, 1, ?) ON CONFLICT DO NOTHING RETURNING revision', [$playthrough, $json])
                : $connection->fetchOne('UPDATE public.core_narrator_conversation SET preferences = ?, revision = revision + 1
                    WHERE playthrough_id = ? AND revision = ? RETURNING revision', [$json, $playthrough, $revision]);
            if (!$next) throw new \DomainException('Conversation settings changed. Reload the roster.');
            $connection->executeStatement(
                'UPDATE public.core_narrator_lane_head SET invitation = NULL
                 WHERE playthrough_id = ? AND NOT superseded AND invitation IS NOT NULL', [$playthrough]
            );
            // A guest claim consumes the invitation before generation. Revoke its unheard output too.
            // Guest turns continue a narrator entry. Ordinary turns always start from a player entry.
            $connection->executeStatement(
                "WITH revoked AS (
                    UPDATE public.core_request_execution e
                    SET state='cancelled', response_body=NULL, error_code='request_cancelled', completed_at=NOW()
                    FROM public.core_narrator_pending_output p
                    JOIN public.core_narrator_transcript_entry t ON t.entry_id=p.input_entry_id AND t.role='narrator'
                    WHERE p.playthrough_id=? AND p.state IN ('pending','generated')
                      AND NOT jsonb_exists(?::jsonb, p.definition_id)
                      AND e.session_id=p.session_id AND e.generation=p.generation AND e.turn_id=p.turn_id
                      AND e.request_id=p.request_id AND e.event_type='narrator_turn'
                      AND e.state IN ('claimed','streaming','complete','failed')
                    RETURNING e.session_id, e.request_id, e.generation, e.turn_id
                )
                UPDATE public.core_narrator_pending_output p SET state='cancelled', updated_at=NOW()
                FROM revoked r WHERE p.session_id=r.session_id AND p.request_id=r.request_id
                  AND p.generation=r.generation AND p.turn_id=r.turn_id AND p.state IN ('pending','generated')",
                [$playthrough, json_encode($preferences['included'], JSON_THROW_ON_ERROR)]
            );
            return (int) $next;
        });
    }

    /** Pending offers keyed by immutable state, including those waiting on a different branch. */
    public function pendingByState(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT target_state_id, playthrough_id, offer_id, definition_id, revision_id, switch_selection FROM public.core_narrator_offer
             WHERE state = 'pending' AND created_at > now() - ? * INTERVAL '1 minute'",
            [self::LIFETIME_MINUTES]
        );
        $pending = [];
        foreach ($rows as $row) {
            $pending[(int) $row['target_state_id']] = ['offer_id' => (int) $row['offer_id'],
                'definition_id' => (string) $row['definition_id'], 'revision_id' => (int) $row['revision_id'],
                'playthrough_id' => $row['playthrough_id'], 'switch' => in_array($row['switch_selection'], [true, 't', '1', 1], true)];
        }
        return $pending;
    }
}
