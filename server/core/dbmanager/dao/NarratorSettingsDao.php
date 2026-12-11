<?php

// The statements of the Narrator class (core/dbmanager/Settings): the narrator scope of
// core_config_setting. Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes narrator settings on one legacy session. */
final class NarratorSettingsDao
{
    public function __construct(private readonly object $db) {}

    /** The setting's value row, as fetchOne returns it. */
    public function valueRow(string $table, mixed $key): mixed
    {
        $escaped = $this->db->escape($key);
        $query = "SELECT config_value AS value FROM {$table} WHERE scope = 'narrator' AND config_key = '{$escaped}' LIMIT 1";
        return $this->db->fetchOne($query);
    }

    /** The value escaped for SQL, as the session's escape returns it. */
    public function escape(mixed $value): mixed
    {
        return $this->db->escape($value);
    }

    /** Updates an existing setting from already-escaped key and value; the query result as returned. */
    public function update(string $table, mixed $escaped_key, mixed $escaped_value): mixed
    {
        $query = "UPDATE {$table} SET config_value = '{$escaped_value}', updated_at = CURRENT_TIMESTAMP WHERE scope = 'narrator' AND config_key = '{$escaped_key}'";
        return $this->db->query($query);
    }

    /** Inserts a new setting from already-escaped key and value; the query result as returned. */
    public function insert(string $table, mixed $escaped_key, mixed $escaped_value): mixed
    {
        $query = "INSERT INTO {$table} (scope, config_key, config_value) VALUES ('narrator', '{$escaped_key}', '{$escaped_value}')";
        return $this->db->query($query);
    }

    /** Every narrator setting row (id, value), as fetchAll returns them. */
    public function allRows(string $table): mixed
    {
        $query = "SELECT config_key AS id, config_value AS value FROM {$table} WHERE scope = 'narrator'";
        return $this->db->fetchAll($query);
    }

    /** Deletes the setting; the query result as returned. */
    public function delete(string $table, mixed $key): mixed
    {
        $escaped = $this->db->escape($key);
        $query = "DELETE FROM {$table} WHERE scope = 'narrator' AND config_key = '{$escaped}'";
        return $this->db->query($query);
    }
}
