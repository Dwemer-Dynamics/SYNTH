<?php

// The ServerStatus statements: the connection checks of the health check and the automatic backup, and the token cost
// ledger of the tokenizer helpers (managers/ServerStatus). Same SQL on the same legacy session.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Checks the session and writes token usage rows on one legacy session. */
final class ServerStatusDao
{
    public function __construct(private readonly object $db) {}

    /** query('SELECT 1'): the health check's connection test (false when it failed). */
    public function ping(): mixed
    {
        return $this->db->query('SELECT 1');
    }

    /** fetchAll('SELECT 1'): the backup's connection test; throws when the session cannot query. */
    public function probe(): array
    {
        return $this->db->fetchAll("SELECT 1");
    }

    /** The newest row of a token usage table (by ROWID), as fetchAll returns it. */
    public function latestTokenRow(string $table): array
    {
        $latestRowQuery = "SELECT * FROM $table ORDER BY ROWID DESC LIMIT 1";

        return $this->db->fetchAll($latestRowQuery);
    }

    /** Inserts one token usage row with its values quoted as text, as the tokenizer always has. */
    public function insertTokenRow(string $table, array $data): void
    {
        $this->db->execQuery("INSERT INTO $table (" . implode(",", array_keys($data)) . ") VALUES ('" . implode("','", $data) . "')");
    }
}
