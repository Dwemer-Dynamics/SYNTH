<?php

// The profile statements of workers/Profiles that read through a caller-built history CTE, and the narrator baseline lock.
// Each runs the statement those files ran through the same session method, so results and failures are unchanged; the CTE
// builders stay with their callers.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads saved native profiles and profile history on one legacy session. */
final class ProfileHistoryDao
{
    public function __construct(private readonly object $db) {}

    /**
     * The newest revision of $cte's native_profiles (history_event_id, result_fields) as fetchOne returns it. $strict reads it
     * through execQuery instead and throws when the read fails, so a failure is never reported as an absent revision.
     */
    public function latestProfile(string $cte, bool $strict): mixed
    {
        $sql=$cte.' SELECT history_event_id,result_fields FROM native_profiles ORDER BY history_event_id DESC LIMIT 1';
        if (!$strict) return $this->db->fetchOne($sql);
        $result=$this->db->execQuery($sql);
        if (!$result) throw new \RuntimeException('Unable to read saved native profile.');
        return pg_fetch_assoc($result);
    }

    /** The newest $limit events of $cte's native_history (data cut to 4000 characters), newest first, as fetchAll returns them. */
    public function recentHistory(string $cte, int $limit): mixed
    {
        return $this->db->fetchAll($cte
            ." SELECT history_event_id,type,left(data,4000) AS data FROM native_history
                ORDER BY history_event_id DESC LIMIT $limit");
    }

    /** Locks core_config_setting in share mode on the caller's locked connection, so narrator rows cannot be inserted meanwhile. */
    public static function lockNarratorBaseline($connection): bool
    {
        return (bool) @pg_query($connection,'LOCK TABLE public.core_config_setting IN SHARE MODE');
    }
}
