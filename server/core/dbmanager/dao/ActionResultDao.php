<?php

// Reads, locks and writes core_action_result on the caller's legacy session; the caller owns the transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractActionResult;

/** Finds rows of core_action_result. */
class ActionResultDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $actionId): ?AbstractActionResult
    {
        return $this->fresh()->find(AbstractActionResult::class, $actionId);
    }

    /**
     * The stored result JSON of an action, locked FOR UPDATE until the caller's open transaction ends; null when there is none or
     * the statement fails (the legacy fetchOne contract: the aborted transaction then fails the caller's insert).
     */
    public function lockResult(string $actionId): ?string
    {
        try {
            $value = $this->connection()->fetchOne('SELECT result FROM public.core_action_result WHERE action_id = ? FOR UPDATE', [$actionId]);
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $value === false || $value === null ? null : (string) $value;
    }

    /** Stores the terminal result of an action. False when the statement fails. */
    public function insertResult(string $actionId, string $idempotencyKey, string $status, string $resultJson): bool
    {
        return $this->tryStatement(
            'INSERT INTO public.core_action_result (action_id, idempotency_key, status, result) VALUES (?, ?, ?, CAST(? AS jsonb))',
            [$actionId, $idempotencyKey, $status, $resultJson]
        );
    }

    /** Save the admission boundary once, in the receipt transaction. No dialogue, price or sale claim. */
    public function anchorBarterReceipt(array $event, string $playthrough): void
    {
        $now = time();
        $this->connection()->executeStatement(<<<'SQL'
            WITH marker AS (
                INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party,
                    delivery_state, synth_session_id, synth_generation, synth_context_sequence, synth_request_id)
                VALUES ('barter_receipt', '', ?, 0, ?, ?, '', '', '', 'derived', ?, ?, ?, ?) RETURNING *
            )
            INSERT INTO public.core_history_event
                (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
            SELECT synth_session_id, synth_generation, synth_context_sequence, synth_request_id, sess, rowid,
                to_jsonb(marker) || jsonb_build_object('barter_action_id', CAST(? AS text))
            FROM marker
            SQL, [$playthrough, $now, $now, $event['session_id'], $event['generation'], $event['context_sequence'],
                $event['request_id'], $event['payload']['result']['action_id']]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractActionResult> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractActionResult::class)->findBy([], ['actionId' => 'ASC'], max(1, $limit)));
    }

    /** Whether this JSON text has no duplicate object keys (the database's own check). */
    public function detailHasUniqueKeys(string $json): bool
    {
        return in_array($this->connection()->fetchOne('SELECT synth_meta.json_object_has_unique_keys(?)', [$json]), [true, 't', 1, '1'], true);
    }
}
