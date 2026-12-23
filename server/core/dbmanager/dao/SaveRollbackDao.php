<?php

// The legacy save rollback statements of managers/SaveState/Native/save_rollback.php: the table check, the count and delete of
// future rows by a table-parametric condition, and the conf-scope setting condition. Same SQL and escaping on the same legacy
// session; callers keep their own error handling.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Counts and deletes rows after a rollback point on one legacy session. */
final class SaveRollbackDao
{
    public function __construct(private readonly object $db) {}

    /** The table check row of a synth or public table (empty when it does not exist). */
    public function tableRows(string $table): array
    {
        $escaped = $this->db->escape($table);

        return $this->db->fetchAll("SELECT 1 FROM information_schema.tables WHERE table_schema IN ('synth','public') AND table_name='{$escaped}' LIMIT 1");
    }

    /** The count row of the matching rows (n). */
    public function countWhere(string $table, string $where): array
    {
        return $this->db->fetchAll("SELECT COUNT(*) AS n FROM {$table} WHERE {$where}");
    }

    /** Deletes the matching rows; the session's delete() result. */
    public function deleteWhere(string $table, string $where): mixed
    {
        return $this->db->delete($table, $where);
    }

    /** The condition that selects one conf-scope stored setting. */
    public function confSettingWhere(string $id): string
    {
        $escaped = $this->db->escape($id);

        return "scope='conf' AND config_key='{$escaped}'";
    }
}
