<?php

// The statements of the Player class (core/dbmanager/Settings): the player scope of
// core_config_setting. Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes player settings on one legacy session. */
final class PlayerSettingsDao
{
    public function __construct(private readonly object $db) {}

    /** Read values and row versions together. Only a writer with an open transaction requests locks. */
    public function snapshot(array $editable, ?\PgSql\Connection $lock = null, array $reported = []): array {
        $keys = array_merge($editable, $reported);
        $connection = $lock ?? $this->db->getCatalogueSqlConnection();
        $params = implode(', ', array_map(static fn (int $i): string => '$' . $i, range(1, count($keys))));
        $result = @pg_query_params($connection,
            "SELECT config_key, config_value, xmin::text AS version FROM public.core_config_setting
             WHERE scope = 'player' AND config_key IN ($params) ORDER BY config_key" . ($lock ? ' FOR UPDATE' : ''),
            $keys
        );
        if ($result === false) {
            throw new \RuntimeException('Player settings read failed.');
        }
        $rows = array_column(pg_fetch_all($result), null, 'config_key');
        $values = array_column($rows, 'config_value', 'config_key');
        $revisions = [];
        foreach ($editable as $key) {
            $row = $rows[$key] ?? null;
            // Bind the token to this field, including absence, NULL and edits that restore the same text.
            $revisions[$key] = hash('sha256', serialize([$key, $row]));
        }
        return ['values' => $values, 'revisions' => $revisions];
    }

    /** Lock and compare only the submitted fields. Never acknowledge an uncommitted or altered value.
     * A competing insert can win after the initial read, so missing rows must never use DO UPDATE.
     */
    public function saveBackground(array $values, array $expected): array {
        ksort($values);
        $keys = array_keys($values);
        return $this->db->withManagementTransaction(function ($connection) use ($keys, $values, $expected): array {
            $before = $this->snapshot($keys, $connection);
            foreach ($keys as $key) {
                if ($before['revisions'][$key] !== $expected[$key]) {
                    throw new \DomainException();
                }
            }
            foreach ($values as $key => $value) {
                $sql = array_key_exists($key, $before['values'])
                    ? "UPDATE public.core_config_setting SET config_value = $2 WHERE scope = 'player' AND config_key = $1"
                    : "INSERT INTO public.core_config_setting (scope, config_key, config_value)
                       VALUES ('player', $1, $2) ON CONFLICT (scope, config_key) DO NOTHING";
                $result = @pg_query_params($connection, $sql, [$key, $value]);
                if ($result === false) {
                    throw new \RuntimeException('Player settings write failed.');
                }
                if (pg_affected_rows($result) !== 1) {
                    throw new \DomainException();
                }
            }
            $after = $this->snapshot($keys, $connection);
            ksort($after['values']);
            if ($after['values'] !== $values) {
                throw new \RuntimeException('Player settings verification failed.');
            }
            return $after;
        });
    }

    /** The setting's value row, as fetchOne returns it. */
    public function valueRow(string $table, mixed $key): mixed
    {
        $escaped = $this->db->escape($key);
        $query = "SELECT config_value AS value FROM {$table} WHERE scope = 'player' AND config_key = '{$escaped}' LIMIT 1";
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
        $query = "UPDATE {$table} SET config_value = '{$escaped_value}', updated_at = CURRENT_TIMESTAMP WHERE scope = 'player' AND config_key = '{$escaped_key}'";
        return $this->db->query($query);
    }

    /** Inserts a new setting from already-escaped key and value; the query result as returned. */
    public function insert(string $table, mixed $escaped_key, mixed $escaped_value): mixed
    {
        $query = "INSERT INTO {$table} (scope, config_key, config_value) VALUES ('player', '{$escaped_key}', '{$escaped_value}')";
        return $this->db->query($query);
    }

    /** Every player setting row (id, value), as fetchAll returns them. */
    public function allRows(string $table): mixed
    {
        $query = "SELECT config_key AS id, config_value AS value FROM {$table} WHERE scope = 'player'";
        return $this->db->fetchAll($query);
    }

    /** Deletes the setting; the query result as returned. */
    public function delete(string $table, mixed $key): mixed
    {
        $escaped = $this->db->escape($key);
        $query = "DELETE FROM {$table} WHERE scope = 'player' AND config_key = '{$escaped}'";
        return $this->db->query($query);
    }
}
