<?php

// The core_llm_connector statements of the LLMConnector class (core/dbmanager/Connectors).
// Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes LLM connector rows on one legacy session. */
final class LlmConnectorRowsDao
{
    public function __construct(private readonly object $db) {}

    /** Inserts the connector row; the new id as insertReturningId returns it. */
    public function insertReturningId(string $table, array $filtered): mixed
    {
        return $this->db->insertReturningId($table, $filtered);
    }

    /** Every connector row ordered by label (else model), as fetchAll returns them. */
    public function allRows(string $table): mixed
    {
        $query = "SELECT * FROM {$table} ORDER BY LOWER(COALESCE(NULLIF(label,''), model)) ASC";
        return $this->db->fetchAll($query);
    }

    /** Url and model of every connector that names both, as fetchAll returns them. */
    public function endpointRows(string $table): mixed
    {
        return $this->db->fetchAll("SELECT url, model FROM {$table} WHERE btrim(COALESCE(url, '')) <> '' AND btrim(COALESCE(model, '')) <> ''");
    }

    /** The connector row with this id, as fetchOne returns it. */
    public function oneRow(string $table, mixed $id): mixed
    {
        $query = "SELECT * FROM {$table} WHERE id = {$id} LIMIT 1";
        return $this->db->fetchOne($query);
    }

    /** Updates the connector row with this id, as updateRow returns it. */
    public function updateRow(string $table, array $filtered, mixed $id): mixed
    {
        $where = "id = {$id}";
        return $this->db->updateRow($table, $filtered, $where);
    }

    /** Deletes the connector row with this id, as delete returns it. */
    public function deleteRow(string $table, mixed $id): mixed
    {
        return $this->db->delete($table, "id = {$id}");
    }

    /** Truncates the connector table, as truncate returns it. */
    public function truncate(string $table, mixed $restart, mixed $cascade): mixed
    {
        return $this->db->truncate($table, $restart, $cascade);
    }

    /** The session's last error, as GetLastError returns it. */
    public function lastError(): mixed
    {
        return $this->db->GetLastError();
    }
}
