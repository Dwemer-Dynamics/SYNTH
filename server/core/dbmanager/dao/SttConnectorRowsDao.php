<?php

// The core_stt_connector statements of the STTConnector class (core/dbmanager/Connectors).
// Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes STT connector rows on one legacy session. */
final class SttConnectorRowsDao
{
    public function __construct(private readonly object $db) {}

    /** The INSERT ... RETURNING id statement for the filtered connector, with its literals escaped on this session. */
    public function insertQuery(string $table, array $filtered): string
    {
        return "INSERT INTO {$table} (driver, label, metadata, local_api_key_id, api_key_id, url) VALUES (" .
            $this->db->escapeLiteral(strval($filtered['driver'] ?? '')) . ", " .
            $this->db->escapeLiteral(strval($filtered['label'] ?? '')) . ", " .
            ($filtered['metadata'] === null ? "NULL" : $this->db->escapeLiteral(strval($filtered['metadata']))) . ", " .
            (($filtered['local_api_key_id'] ?? null) === null ? "NULL" : intval($filtered['local_api_key_id'])) . ", " .
            (($filtered['api_key_id'] ?? null) === null ? "NULL" : $this->db->escapeLiteral(strval($filtered['api_key_id'])) . "::uuid") . ", " .
            ($filtered['url'] === null ? "NULL" : $this->db->escapeLiteral(strval($filtered['url']))) .
            ") RETURNING id";
    }

    /** Runs an insertQuery statement; the RETURNING id row as fetchOne returns it. */
    public function insertedRow(mixed $query): mixed
    {
        return $this->db->fetchOne($query);
    }

    /** Every connector row ordered by label (else driver), then id, as fetchAll returns them. */
    public function allRows(string $table): mixed
    {
        return $this->db->fetchAll("SELECT * FROM {$table} ORDER BY LOWER(COALESCE(NULLIF(label,''), driver)) ASC, id ASC");
    }

    /** The connector row with this id, as fetchOne returns it. */
    public function oneRow(string $table, mixed $id): mixed
    {
        return $this->db->fetchOne("SELECT * FROM {$table} WHERE id = {$id} LIMIT 1");
    }

    /** Updates the connector row with this id, as updateRow returns it. */
    public function updateRow(string $table, array $filtered, mixed $id): mixed
    {
        return $this->db->updateRow($table, $filtered, "id = {$id}");
    }

    /** Deletes the connector row with this id, as delete returns it. */
    public function deleteRow(string $table, mixed $id): mixed
    {
        return $this->db->delete($table, "id = " . intval($id));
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
