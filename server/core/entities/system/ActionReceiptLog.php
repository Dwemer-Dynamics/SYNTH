<?php

// Reads of core_action_receipt for pages. The receipts themselves are written by managers/ActionsManager/ActionReceipt.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ActionReceiptDao;

/** The stored action receipts: one terminal outcome per action sent to the game or refused by the server. */
final class ActionReceiptLog
{
    /**
     * The newest receipts of one actor across every session, newest first, at most $limit (1..100).
     *
     * @return list<array{action: string, outcome: string, reason: ?string, game_seconds: int, session_id: string, created_at: string}>
     */
    public static function newestForActor(string $actorName, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'action' => (string) $row['action'],
            'outcome' => (string) $row['outcome'],
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'game_seconds' => (int) $row['game_seconds'],
            'session_id' => (string) $row['session_id'],
            'created_at' => (string) $row['created_at'],
        ], ActionReceiptDao::current()->newestForActor($actorName, $limit));
    }
}
