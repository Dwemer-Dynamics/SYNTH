<?php

// The core_tts_connector (and profile assignment) statements of the TTSConnector class
// (core/dbmanager/Connectors). Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes TTS connector rows on one legacy session. */
final class TtsConnectorRowsDao
{
    public function __construct(private readonly object $db) {}

    /** The INSERT ... RETURNING id statement for the filtered columns, with its literals escaped on this session. */
    public function insertQuery(string $table, array $filtered): string
    {
        $columns = [];
        $values = [];
        foreach ($filtered as $column => $value) {
            $columns[] = $column;
            if ($value === null) {
                $values[] = "NULL";
            } else {
                $values[] = $this->db->escapeLiteral(strval($value));
            }
        }
        return "INSERT INTO {$table} (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $values) . ") RETURNING id";
    }

    /** Runs an insertQuery statement; the RETURNING id row as fetchOne returns it. */
    public function insertedRow(mixed $query): mixed
    {
        return $this->db->fetchOne($query);
    }

    /** Every connector row ordered by label (else driver), then id, as fetchAll returns them. */
    public function allRows(string $table): mixed
    {
        $query = "SELECT * FROM {$table} ORDER BY LOWER(COALESCE(NULLIF(label,''), driver)) ASC, id ASC";
        return $this->db->fetchAll($query);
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

    /** Points every profile without a TTS connector at this one. */
    public function assignToNullProfiles(mixed $connectorId): void
    {
        $this->db->query("UPDATE core_profiles SET tts_connector_id = {$connectorId} WHERE tts_connector_id IS NULL");
    }
}
