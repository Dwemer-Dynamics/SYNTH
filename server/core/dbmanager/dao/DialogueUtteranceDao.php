<?php

// Reads core_dialogue_utterance. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractDialogueUtterance;

/** Finds rows of core_dialogue_utterance. */
final class DialogueUtteranceDao
{
    use UsesEntityManager;
    use FailSoftQueries;

    /** One row by its primary key, or null. */
    public function find(string $sessionId, string $requestId, string $lineId): ?AbstractDialogueUtterance
    {
        return $this->fresh()->find(AbstractDialogueUtterance::class, ['sessionId' => $sessionId, 'requestId' => $requestId, 'lineId' => $lineId]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractDialogueUtterance> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractDialogueUtterance::class)->findBy([], ['sessionId' => 'ASC', 'requestId' => 'ASC', 'lineId' => 'ASC'], max(1, $limit)));
    }

    /** Whether the line was delivered (spoken or presented) with a receipt: [] when not, null when the read fails. @return array<string, mixed>|null */
    public function heardLine(string $sessionId, string $requestId, string $lineId, int $generation, int $contextSequence, string $turnId): ?array
    {
        return $this->rowOrNull("SELECT 1 FROM public.core_dialogue_utterance
                    WHERE session_id=:p1 AND request_id=:p2 AND line_id=:p3 AND generation=:p4 AND context_sequence=:p5
                        AND turn_id=:p6 AND state IN ('spoken','presented') AND receipt_at IS NOT NULL",
            [$sessionId, $requestId, $lineId, $generation, $contextSequence, $turnId]);
    }

    // A terminal failure, missing enrolment or another turn can never authorize preparation.
    public function awaitingReceipt(array $event, string $parent, string $line): bool
    {
        $row = $this->rowOrNull("SELECT 1 FROM public.core_dialogue_utterance
            WHERE session_id=:p1 AND request_id=:p2 AND line_id=:p3 AND generation=:p4
                AND context_sequence=:p5 AND turn_id=:p6 AND state='generated' AND receipt_at IS NULL",
            [$event['session_id'], $parent, $line, $event['generation'], $event['context_sequence'], $event['turn_id']]);
        if ($row === null) throw new \RuntimeException('rechat_pending_query_failed');
        return (bool) $row;
    }

    /** The texts of the newest lines heard within $seconds, or made ready in that time and still waiting to play. @return list<array<string, mixed>>|null */
    public function recentTexts(string $sessionId, int $seconds, int $limit): ?array
    {
        return $this->rowsOrNull("SELECT text FROM public.core_dialogue_utterance
            WHERE session_id=:p1 AND ((state IN ('spoken','presented','interrupted') AND receipt_at>now()-make_interval(secs=>:p2))
                OR (state='generated' AND created_at>now()-make_interval(secs=>:p2)))
            ORDER BY COALESCE(receipt_at,created_at) DESC LIMIT :p3", [$sessionId, $seconds, $limit]);
    }

    /** Delivery state of every line of one request and context. @return list<array<string, mixed>>|null */
    public function lineStates(string $sessionId, string $requestId, int $generation, int $contextSequence): ?array
    {
        return $this->rowsOrNull('SELECT line_id,state FROM public.core_dialogue_utterance
        WHERE session_id=:p1 AND request_id=:p2 AND generation=:p3 AND context_sequence=:p4', [$sessionId, $requestId, $generation, $contextSequence]);
    }
}
