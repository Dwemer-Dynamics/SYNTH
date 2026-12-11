<?php

// Single-row deletion from the classic row tables (ui/cmd/deleteRow.php). Only the listed table views may name a target;
// schema names and SQL fragments are never inputs. Same statement on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Validates and deletes one classic table row by rowid. */
final class LegacyRowDao
{
    private const TABLES = ['responselog' => 'public.core_response_log', 'eventlog' => 'public.core_context_event',
        'cache' => 'public.core_context_event', 'log' => 'public.core_log', 'diarylog' => 'public.core_memory',
        'memory' => 'public.core_memory_log', 'memory_summary' => 'public.core_memory'];

    /** The [table, rowid] a request names; throws on anything outside the allowlist. @return array{0:string,1:string} */
    public static function target(array $input): array
    {
        $table = $input['table'] ?? null;
        $id = $input['rowid'] ?? null;
        if (!is_string($table) || !isset(self::TABLES[$table]) || (!is_int($id) && !is_string($id))
            || !preg_match('/^[1-9][0-9]{0,17}$/D', strval($id))) {
            throw new \InvalidArgumentException('Invalid legacy row target.');
        }

        return [self::TABLES[$table], strval($id)];
    }

    // Preserve native insertion evidence; duplicate legacy row IDs cannot silently delete multiple records.
    /** Deletes the named row; false when no unprotected row matched. */
    public static function delete(object $db, array $input): bool
    {
        [$table, $id] = self::target($input);
        if ((\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2) {
            throw new \LogicException('Native requests cannot delete legacy records.');
        }
        if (!$db->isTransactionIdle()) throw new \LogicException('Row deletion requires an idle database connection.');

        return $db->withManagementTransaction(static function ($connection) use ($table, $id) {
            $result = @pg_query_params($connection, "DELETE FROM $table WHERE rowid=$1"
                .($table === 'public.core_context_event' ? ' AND synth_session_id IS NULL' : '').' RETURNING rowid', [$id]);
            if ($result === false) throw new \RuntimeException('Unable to delete legacy row.');
            $deleted = pg_num_rows($result);
            if ($deleted > 1) throw new \RuntimeException('Ambiguous legacy row ID.');

            return $deleted === 1;
        });
    }
}
