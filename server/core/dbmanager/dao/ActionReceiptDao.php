<?php

// Reads and appends core_action_receipt, one terminal outcome per action (managers/ActionsManager/ActionReceipt). A
// receipt is written once: a second report for the same action_id is ignored. No method begins a transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Finds and appends rows of core_action_receipt. */
final class ActionReceiptDao
{
    use UsesEntityManager;

    /**
     * Inserts a receipt unless one exists for the action. True when this call wrote it.
     *
     * @param array{action_id: string, origin_request_id: string, session_id: string, generation: int, actor_name: string,
     *     actor_form_id: ?string, action: string, outcome: string, reason: ?string, game_seconds: int} $receipt
     */
    public function record(array $receipt): bool
    {
        return $this->connection()->executeStatement(
            'INSERT INTO public.core_action_receipt
                (action_id,origin_request_id,session_id,generation,actor_name,actor_form_id,action,outcome,reason,game_seconds)
             VALUES (?,?,?,?,?,?,?,?,?,?) ON CONFLICT (action_id) DO NOTHING',
            [$receipt['action_id'], $receipt['origin_request_id'], $receipt['session_id'], $receipt['generation'],
                $receipt['actor_name'], $receipt['actor_form_id'], $receipt['action'], $receipt['outcome'],
                $receipt['reason'], $receipt['game_seconds']]
        ) === 1;
    }

    /** The receipt of one action, or null. @return array<string, mixed>|null */
    public function forAction(string $actionId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT action_id,origin_request_id,session_id,generation,actor_name,actor_form_id,action,outcome,reason,game_seconds,created_at
             FROM public.core_action_receipt WHERE action_id=?',
            [$actionId]
        );

        return $row === false ? null : $row;
    }

    /**
     * The newest receipts of one actor in one session since $since (newest first), at most $limit.
     *
     * @return list<array{action: string, outcome: string, reason: ?string, created_at: string}>
     */
    public function recentFor(string $sessionId, string $actorName, string $since, int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT action,outcome,reason,created_at FROM public.core_action_receipt
             WHERE session_id=? AND lower(actor_name)=lower(?) AND created_at>=CAST(? AS timestamptz)
             ORDER BY created_at DESC, action_id DESC LIMIT ' . max(1, min(64, $limit)),
            [$sessionId, $actorName, $since]
        );
    }

    /**
     * The newest receipts of one actor across every session (newest first), at most $limit (1..100).
     *
     * @return list<array{action: string, outcome: string, reason: ?string, game_seconds: int|string, session_id: string, created_at: string}>
     */
    public function newestForActor(string $actorName, int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT action,outcome,reason,game_seconds,session_id,created_at FROM public.core_action_receipt
             WHERE lower(actor_name)=lower(?) ORDER BY created_at DESC, action_id DESC LIMIT ' . max(1, min(100, $limit)),
            [$actorName]
        );
    }
}
