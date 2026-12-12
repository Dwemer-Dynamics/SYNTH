<?php

// The legacy dialogue history read of managers/ContextManager/Native/data_history.php. The query text is the one that file
// built, assembled here from the caller's fragments (history CTE, conversation rank, configured filters) and run on the same
// legacy session.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads dialogue history rows on one legacy session. */
final class ContextHistoryDao
{
    public function __construct(private readonly object $db) {}

    /**
     * The newest history rows for the prompt, by game time. $parts holds history_prefix, conversation_rank (or null),
     * identity_columns, history_source, visible_chat_state_sql, remove_books, sql_filter, ext_sql_filter1, ext_sql_filter2,
     * actor_filter (filter legacy rows by the actor's people column) and limit. $query receives the statement text for the
     * caller's context log.
     */
    public function dialogueRows(mixed $actor, array $parts, ?string &$query = null): array
    {
        $actorEscaped = $parts['actor_filter'] ? $this->db->escape($actor) : '';
        $query=$parts['history_prefix'].($parts['conversation_rank'] !== null ? 'SELECT * FROM (' : '')."select
    case
      when type='infoaction' and a.data like '#%MEMORY%' then 'MEMORY'
      when type like 'info%' or type like 'funcret%' or type like 'location%' then 'CONTEXTI'
      when type='backgroundchat' or a.data like '%background chat%' then 'BACKDIAG'
      when type='quest' then 'QUEST'
      when type='itemfound' then 'ITEM'
      when type='rpg_lvl' then 'RPG_LVL'
      when type='death' then 'RPG_DEATH'
      when type='welcome' then 'RPG_SPAWN'
      when type='waitstart' then 'CONTEXTI'
      when type='waitstop' then 'CONTEXTI'
      when type='info_timeforward' then 'TIMELAPSE'
      when type like 'ext_%' then 'PLUGIN'
      else ''
    end as subtype,a.data  as data , gamets,localts,type,location {$parts['identity_columns']}
    FROM  {$parts['history_source']} a WHERE
    type<>'combatend'
    and type<>'bored' and type<>'init' and type<>'info' and type<>'funcret' and type<>'book'
    and type<>'updateprofile' and type<>'rechat' and type<>'setconf' and  type<>'status_msg'  and type<>'user_input'
    and type<>'instruction'
    and data not ilike '%sSubtitle%'
    and data not ilike '%sSpeakerName%'
    and type<>'request' and type<>'playerinfo' and type<>'im_alive' and type<>'region'
    AND type<>'narrator_welcome'
    and (type<>'chat' or {$parts['visible_chat_state_sql']})
    AND type<>'funccall' AND type<>'togglemodel'
    {$parts['remove_books']} {$parts['sql_filter']} {$parts['ext_sql_filter1']}
    ".($parts['actor_filter'] ? "
    AND (
     people like '%|$actorEscaped|%'
     or people like '$actorEscaped'
     or people like '%|$actorEscaped (busy)|%'
     or people like '%|$actorEscaped (hostile)|%'
     or people like '%|$actorEscaped (in combat)|%'
     or people like '%|$actorEscaped (restrained)|%'
     or type='info_timeforward'
    )" : " ").
    //((false)?" and gamets>".($currentGameTs-(60*60*60*60)):"").
    " {$parts['ext_sql_filter2']}
    ORDER BY ".($parts['conversation_rank'] !== null ? "({$parts['conversation_rank']}) DESC," : '')." gamets desc, ts desc, rowid desc LIMIT {$parts['limit']} OFFSET 0 "
        .($parts['conversation_rank'] !== null ? ') ranked ORDER BY gamets desc, ts desc, rowid desc' : '');

        return $this->db->fetchAll($query);
    }

    /** Director scene notes and the player's scene note (ChatPanelDao::PLAYER_NOTE_TYPE) still alive at this time, oldest first. */
    public function liveSceneNotes(int $timeCut): array
    {
        return $this->db->fetchAll("SELECT data FROM core_director_note where type IN ('scenenote','player_scenenote') and localts+ttl>$timeCut order by localts asc");
    }

    /**
     * The completed (or receipted) source rows of visible chat history events, newest first, at most 256, on the request
     * lock's connection; throws when unreadable. $historyScope is the reader's native history CTE. @param list<int> $ids
     */
    public static function speechSources($connection, string $historyScope, array $ids): array
    {
        $result = @pg_query($connection, $historyScope." SELECT h.id,h.session_id,h.request_id,h.generation,h.context_sequence,
                h.playthrough_id,h.event_payload,p.canonical_event,p.event_sha256,p.event_type,e.turn_id,
                c.context_payload,c.player_identity_id,c.target_identity_id,c.audience_identity_ids,
                octet_length(e.response_body) AS response_bytes,visible.receipt_speech
            FROM native_history visible JOIN public.core_history_event h ON h.id=visible.history_event_id
            JOIN public.core_runtime_context c ON c.session_id=h.session_id AND c.generation=h.generation
                AND c.snapshot_sequence=h.context_sequence AND c.playthrough_id=h.playthrough_id
            JOIN public.core_request_execution e ON e.session_id=h.session_id AND e.request_id=h.request_id
                AND e.generation=h.generation
            JOIN public.core_protocol_event p ON p.session_id=e.session_id AND p.request_id=e.request_id
                AND p.generation=e.generation AND p.turn_id=e.turn_id AND p.event_type=e.event_type
                AND p.event_sha256=e.request_sha256
            WHERE h.id IN (".implode(',', array_map('intval', $ids)).") AND h.event_payload->>'type'='chat'
                AND (visible.receipt_speech IS NOT NULL OR (e.state='complete'
                    AND octet_length(e.response_body) BETWEEN 1 AND 2097152)) ORDER BY h.id DESC LIMIT 256");
        if (!$result) throw new \RuntimeException('history_speech_source_query_failed');

        return pg_fetch_all($result);
    }
}
