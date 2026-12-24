<?php

/**
 * Reads and writes pending sentiment recalculation jobs (public.core_npc_sentiment_recalculation).
 *
 * At most one row exists per directed pair. The UI or CLI queues it; SentimentWorker advances its state pass by pass
 * within the hourly request budget and calls finish() once caught up to replace the pair's snapshots and delete the
 * job atomically.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

final class NpcSentimentRecalculationDao
{
    use UsesEntityManager;

    private const COLUMNS = 'id, playthrough_id, source_npc_id, target_kind, target_npc_id, cursor_event_id, '
        . 'cursor_diary_id, state, evaluations, requests, estimated_evaluations, estimated_requests, requested_at, updated_at';

    private const PAIR = 'playthrough_id = :playthrough AND source_npc_id = :source AND target_kind = :kind '
        . 'AND target_npc_id IS NOT DISTINCT FROM CAST(:target AS integer)';

    /**
     * Queues a recalculation of a pair from a fresh state, replacing any existing pending job; returns its ID.
     *
     * @param array<string, mixed> $state
     */
    public function queue(
        string $playthroughId,
        int $sourceNpcId,
        ?int $targetNpcId,
        array $state,
        ?int $estimatedEvaluations,
        ?int $estimatedRequests
    ): int {
        $pair = self::pair($playthroughId, $sourceNpcId, $targetNpcId);

        return (int) $this->runAtomic(function () use ($pair, $state, $estimatedEvaluations, $estimatedRequests): int {
            $db = $this->connection();
            $db->executeStatement(
                'DELETE FROM public.core_npc_sentiment_recalculation WHERE ' . self::PAIR,
                $pair,
                self::types()
            );

            return (int) $db->fetchOne(
                'INSERT INTO public.core_npc_sentiment_recalculation '
                . '(playthrough_id, source_npc_id, target_kind, target_npc_id, state, estimated_evaluations, estimated_requests) '
                . 'VALUES (:playthrough, :source, :kind, :target, CAST(:state AS jsonb), :evaluations, :requests) RETURNING id',
                $pair + [
                    'state' => self::json($state),
                    'evaluations' => $estimatedEvaluations,
                    'requests' => $estimatedRequests,
                ],
                self::types()
            );
        });
    }

    /**
     * Returns the pending recalculation of a pair, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $playthroughId, int $sourceNpcId, ?int $targetNpcId = null): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM public.core_npc_sentiment_recalculation WHERE ' . self::PAIR,
            self::pair($playthroughId, $sourceNpcId, $targetNpcId),
            self::types()
        );

        return $row === false ? null : self::decode($row);
    }

    /**
     * Returns the source NPC IDs with a pending recalculation toward the player, oldest request first.
     *
     * @return list<int>
     */
    public function pendingTowardPlayer(string $playthroughId): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT source_npc_id FROM public.core_npc_sentiment_recalculation '
            . 'WHERE playthrough_id = ? AND target_kind = ? ORDER BY requested_at ASC, id ASC',
            [$playthroughId, NpcSentimentDao::TARGET_PLAYER]
        ));
    }

    /**
     * Persists a job's progress: its engine state, cursor IDs and accumulated counts. False if the job was deleted.
     *
     * @param array<string, mixed> $state
     */
    public function advance(int $id, array $state, ?int $eventId, ?int $diaryId, int $evaluations, int $requests): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_npc_sentiment_recalculation '
            . 'SET state = CAST(:state AS jsonb), cursor_event_id = :event, cursor_diary_id = :diary, '
            . 'evaluations = evaluations + :evaluations, requests = requests + :requests, updated_at = now() '
            . 'WHERE id = :id',
            [
                'state' => self::json($state),
                'event' => $eventId,
                'diary' => $diaryId,
                'evaluations' => $evaluations,
                'requests' => $requests,
                'id' => $id,
            ]
        ) === 1;
    }

    /**
     * Finishes a job: replaces the pair's snapshots with $snapshot (when non-null) and deletes the job in one transaction.
     *
     * @param array<string, mixed>|null $snapshot
     */
    public function finish(int $id, ?array $snapshot): void
    {
        $this->runAtomic(function () use ($id, $snapshot): void {
            $deleted = $this->connection()->executeStatement(
                'DELETE FROM public.core_npc_sentiment_recalculation WHERE id = ?',
                [$id]
            );
            if ($deleted > 0 && $snapshot !== null) {
                NpcSentimentDao::using($this->entityManager)->replaceInTransaction($snapshot);
            }
        });
    }

    /**
     * Deletes the pending recalculation of a pair; returns true when one was deleted.
     */
    public function cancel(string $playthroughId, int $sourceNpcId, ?int $targetNpcId = null): bool
    {
        return $this->connection()->executeStatement(
            'DELETE FROM public.core_npc_sentiment_recalculation WHERE ' . self::PAIR,
            self::pair($playthroughId, $sourceNpcId, $targetNpcId),
            self::types()
        ) > 0;
    }

    private function runAtomic(\Closure $work): mixed
    {
        $driver = $this->connection()->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'withManagementTransaction')) {
                return $session->withManagementTransaction(static fn (): mixed => $work());
            }
            $db = $this->connection();
            $db->executeStatement('BEGIN');
            try {
                $result = $work();
                $db->executeStatement('COMMIT');

                return $result;
            } catch (\Throwable $error) {
                try {
                    $db->executeStatement('ROLLBACK');
                } catch (\Throwable) {
                }
                throw $error;
            }
        }

        return $this->connection()->transactional(static fn (): mixed => $work());
    }

    /**
     * @return array{playthrough: string, source: int, kind: string, target: int|null}
     */
    private static function pair(string $playthroughId, int $sourceNpcId, ?int $targetNpcId): array
    {
        return [
            'playthrough' => $playthroughId,
            'source' => $sourceNpcId,
            'kind' => $targetNpcId === null ? NpcSentimentDao::TARGET_PLAYER : NpcSentimentDao::TARGET_NPC,
            'target' => $targetNpcId,
        ];
    }

    /**
     * @return array<string, ParameterType>
     */
    private static function types(): array
    {
        return ['target' => ParameterType::INTEGER];
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function json(array $value): string
    {
        return json_encode((object) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $int = static fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return [
            'id' => (int) $row['id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'source_npc_id' => (int) $row['source_npc_id'],
            'target_kind' => (string) $row['target_kind'],
            'target_npc_id' => $int($row['target_npc_id']),
            'cursor_event_id' => $int($row['cursor_event_id']),
            'cursor_diary_id' => $int($row['cursor_diary_id']),
            'state' => is_array($state = json_decode((string) $row['state'], true)) ? $state : [],
            'evaluations' => (int) $row['evaluations'],
            'requests' => (int) $row['requests'],
            'estimated_evaluations' => $int($row['estimated_evaluations']),
            'estimated_requests' => $int($row['estimated_requests']),
            'requested_at' => (string) $row['requested_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
