<?php

// The core_itt_connector statements of the ITTConnector class (core/dbmanager/Connectors).
// Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes ITT connector rows on one legacy session. */
final class IttConnectorRowsDao
{
    public function __construct(private readonly object $db) {}

    /** Every connector row ordered by label (else driver), then id, as fetchAll returns them. */
    public function allRows(string $table): mixed
    {
        return $this->db->fetchAll(
            "SELECT * FROM {$table} ORDER BY LOWER(COALESCE(NULLIF(label, ''), driver)), id"
        );
    }

    /** The connector row with this id, as fetchOne returns it. */
    public function oneRow(string $table, mixed $id): mixed
    {
        return $this->db->fetchOne(
            "SELECT * FROM {$table} WHERE id=" . intval($id) . ' LIMIT 1'
        );
    }

    /** Inserts the normalized connector; the RETURNING id row as fetchOne returns it. */
    public function insertRow(string $table, array $normalized): mixed
    {
        return $this->db->fetchOne(
            "INSERT INTO {$table} (driver, label, metadata, local_api_key_id, api_key_id, url) VALUES (" .
            $this->db->escapeLiteral($normalized['driver']) . ', ' .
            $this->db->escapeLiteral($normalized['label']) . ', ' .
            $this->db->escapeLiteral($normalized['metadata']) . '::jsonb, ' .
            ($normalized['local_api_key_id'] !== null ? intval($normalized['local_api_key_id']) : 'NULL') . ', ' .
            ($normalized['api_key_id'] !== null ? "'" . $normalized['api_key_id'] . "'::uuid" : 'NULL') . ', ' .
            ($normalized['url'] !== '' ? $this->db->escapeLiteral($normalized['url']) : 'NULL') .
            ') RETURNING id'
        );
    }

    /** Overwrites the connector row with this id, as execQuery returns it. */
    public function updateRow(string $table, array $normalized, mixed $id): mixed
    {
        return $this->db->execQuery(
            "UPDATE {$table} SET " .
            'driver=' . $this->db->escapeLiteral($normalized['driver']) . ', ' .
            'label=' . $this->db->escapeLiteral($normalized['label']) . ', ' .
            'metadata=' . $this->db->escapeLiteral($normalized['metadata']) . '::jsonb, ' .
            'local_api_key_id=' . ($normalized['local_api_key_id'] !== null ? intval($normalized['local_api_key_id']) : 'NULL') . ', ' .
            'api_key_id=' . ($normalized['api_key_id'] !== null ? "'" . $normalized['api_key_id'] . "'::uuid" : 'NULL') . ', ' .
            'url=' . ($normalized['url'] !== '' ? $this->db->escapeLiteral($normalized['url']) : 'NULL') .
            " WHERE id={$id}"
        );
    }

    /** Deletes the connector row with this id, as delete returns it. */
    public function deleteRow(string $table, mixed $id): mixed
    {
        return $this->db->delete($table, 'id=' . intval($id));
    }
}
