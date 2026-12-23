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

    /**
     * What happened to $cte's reader since its profile revision $prior (null: ever): its new history events, counted up to
     * $most, whether a recollection was written, and the game time of that revision (null without one).
     *
     * @return array{events: int, recollected: bool, revised_at: ?int}
     */
    public function sinceRevision(string $cte, ?int $prior, int $most): array
    {
        $after=$prior ?? 0;
        $row=$this->db->fetchOne($cte." SELECT
            (SELECT count(*) FROM (SELECT 1 FROM native_history WHERE history_event_id>$after AND type<>'profile_result' LIMIT $most) n) AS events,
            (SELECT count(*) FROM (SELECT 1 FROM native_history_scopes s JOIN public.core_history_event h ON h.session_id=s.session_id
                AND h.generation=s.generation AND h.playthrough_id=s.playthrough_id AND h.id<=s.cutoff AND h.id>$after
                JOIN public.core_middleterm_result r ON r.history_event_id=h.id
                JOIN public.core_middleterm_input i ON i.id=r.input_id AND i.actor_identity_id=s.reader_identity_id LIMIT 1) r) AS recollections,
            (SELECT event_payload->>'gamets' FROM public.core_history_event WHERE id=$after) AS revised_at");
        if (!$row) throw new \RuntimeException('Unable to read history since the last profile update.');
        return ['events'=>(int) $row['events'],'recollected'=>(int) $row['recollections']>0,
            'revised_at'=>$row['revised_at']===null ? null : (int) $row['revised_at']];
    }

    /** Locks core_config_setting in share mode on the caller's locked connection, so narrator rows cannot be inserted meanwhile. */
    public static function lockNarratorBaseline($connection): bool
    {
        return (bool) @pg_query($connection,'LOCK TABLE public.core_config_setting IN SHARE MODE');
    }
}
