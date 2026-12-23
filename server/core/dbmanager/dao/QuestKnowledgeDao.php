<?php

// The quest knowledge reads of managers/QuestManager/Native/quest_knowledge.php: the canonical owner's stored context, the
// reader's actor identity and the reader-owned player reports. They run on the connection of the caller's request lock with
// the same SQL, parameters and failure messages as before.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads quest knowledge evidence. */
final class QuestKnowledgeDao
{
    public function __construct(private readonly object $db) {}

    /** The context payload of the request's own snapshot when the canonical owner still holds it, or false; throws when unreadable. */
    public static function ownedContext($connection, array $event, string $canonical, bool $ownsTurn): array|false
    {
        $result = @pg_query_params($connection, "SELECT c.context_payload
            FROM public.core_request_execution e JOIN public.core_protocol_event p USING(session_id,request_id)
            JOIN public.core_runtime_session r ON r.session_id=e.session_id
            JOIN public.core_runtime_context c ON c.session_id=e.session_id AND c.generation=e.generation AND c.snapshot_sequence=$4
            WHERE e.session_id=$1 AND e.request_id=$2 AND e.generation=$3 AND e.turn_id=$5
                AND e.state IN ('claimed','streaming','complete') AND p.canonical_event=$6::jsonb
                AND p.event_sha256=$7 AND e.request_sha256=p.event_sha256
                AND p.generation=e.generation AND p.turn_id=e.turn_id AND p.event_type=e.event_type
                AND r.active_generation=e.generation AND r.state='active' AND r.playthrough_id=c.playthrough_id
                AND r.runtime_variant=$8
                AND ($9::boolean=false OR (r.active_turn_id=e.turn_id AND r.active_turn_sequence=c.snapshot_sequence))",
            [$event['session_id'],$event['request_id'],$event['generation'],$event['context_sequence'],$event['turn_id'],
                $canonical,hash('sha256',$canonical),$event['runtime_variant'],$ownsTurn ? 't' : 'f']);
        if (!$result) throw new \RuntimeException('quest_knowledge_owner_read_failed');

        return pg_fetch_assoc($result);
    }

    /** The actor identity id of the reader in its playthrough, or null; throws when unreadable. */
    public static function readerIdentityId($connection, array $reader): mixed
    {
        $result = @pg_query_params($connection, "SELECT id FROM public.core_actor_identity WHERE game='fo4'
            AND upper(full_form_id)=upper($1) AND lower(origin_plugin)=lower($2) AND playthrough_id=$3",
            [$reader['form_id'], $reader['origin_plugin'], $reader['playthrough_id']]);
        if (!$result) throw new \RuntimeException('quest_knowledge_reader_read_failed');

        return (pg_fetch_assoc($result) ?: [])['id'] ?? null;
    }

    /**
     * The latest player reports the reader witnessed (at most 64 rows and one mebibyte), newest first. $historyCte is the
     * reader-scoped native history CTE; it is frozen once per query.
     */
    public function reportRows($connection, string $historyCte, array $event): array
    {
        $result = @pg_query($connection, $historyCte.", quest_report_candidates AS (
        SELECT h.id AS history_event_id,n.reader_identity_id,n.speaker_identity_id,c.player_identity_id,c.target_identity_id,
            h.session_id,h.generation,h.context_sequence,h.request_id,h.playthrough_id,h.event_payload,
            jsonb_build_object('player',c.context_payload->'player','target',c.context_payload->'target',
                'playthrough_id',c.playthrough_id,'snapshot_sequence',c.snapshot_sequence,
                'active_quests_observation',c.context_payload->'active_quests_observation',
                'active_quests',c.context_payload->'active_quests') AS context_payload,
            p.canonical_event,p.event_sha256,p.event_type,e.turn_id,s.execution_mode,s.input_text,
            CASE WHEN d.request_id IS NULL THEN 'native_typed' ELSE 'origin_policy' END AS origin_source
        FROM native_history n JOIN public.core_history_event h ON h.id=n.history_event_id
        JOIN public.core_runtime_context c ON c.session_id=h.session_id AND c.generation=h.generation
            AND c.snapshot_sequence=h.context_sequence AND c.playthrough_id=h.playthrough_id
        JOIN public.core_request_execution e ON e.session_id=h.session_id AND e.request_id=h.request_id
            AND e.generation=h.generation AND e.state='complete'
        JOIN public.core_protocol_event p ON p.session_id=e.session_id AND p.request_id=e.request_id
            AND p.generation=e.generation AND p.turn_id=e.turn_id AND p.event_type=e.event_type AND p.event_sha256=e.request_sha256
        LEFT JOIN public.core_dialogue_origin_policy d ON d.session_id=e.session_id AND d.request_id=e.request_id
        -- Ordinary turns keep their frozen origin; only a native conversation event supplies its own text/mode.
        CROSS JOIN LATERAL (SELECT
            CASE WHEN d.request_id IS NULL THEN coalesce(p.canonical_event#>>'{payload,control,mode}','STANDARD') ELSE d.execution_mode END AS execution_mode,
            CASE WHEN d.request_id IS NULL THEN p.canonical_event#>>'{payload,text}' ELSE d.input_text END AS input_text) s
        JOIN public.core_actor_identity player ON player.id=c.player_identity_id AND player.game='fo4' AND player.playthrough_id=c.playthrough_id
            AND upper(player.full_form_id)=upper(c.context_payload->'player'->>'form_id')
            AND lower(player.origin_plugin)=lower(c.context_payload->'player'->>'origin_plugin')
        JOIN public.core_actor_identity target ON target.id=c.target_identity_id AND target.game='fo4' AND target.playthrough_id=c.playthrough_id
            AND upper(target.full_form_id)=upper(c.context_payload->'target'->>'form_id')
            AND lower(target.origin_plugin)=lower(c.context_payload->'target'->>'origin_plugin')
        WHERE n.type IN ('inputtext','inputtext_s') AND n.reader_identity_id=c.target_identity_id
            AND n.speaker_identity_id=c.player_identity_id AND c.target_identity_id<>c.player_identity_id
            AND p.event_type IN ('input_text','input_audio')
            AND p.canonical_event->>'runtime_variant'=".$this->db->escapeLiteral($event['runtime_variant'])."
            AND (d.request_id IS NOT NULL OR (p.event_type='input_text' AND n.type='inputtext'
                AND p.canonical_event#>>'{payload,intent}'='conversation'
                AND p.canonical_event->'capabilities' @> jsonb_build_array('dialogue.native_turn','dialogue.turn_ownership')))
            AND s.execution_mode IN ('STANDARD','WHISPER','CLOSE','SHOUT')
            AND c.context_payload->>'active_quests_observation' IN ('complete','partial')
            AND octet_length(s.input_text) BETWEEN 1 AND 4096
            AND octet_length(h.event_payload::text)<=32768 AND octet_length(p.canonical_event::text)<=16384
        ORDER BY h.id DESC LIMIT 64
    ), bounded_quest_reports AS (
        SELECT *,sum(octet_length(event_payload::text)+octet_length(context_payload::text)
            +octet_length(canonical_event::text)+octet_length(input_text)) OVER (ORDER BY history_event_id DESC) AS source_bytes
        FROM quest_report_candidates
        WHERE octet_length(context_payload::text)<=65536
    ) SELECT * FROM bounded_quest_reports WHERE source_bytes<=1048576 ORDER BY history_event_id DESC");
        if (!$result) throw new \RuntimeException('quest_knowledge_reports_read_failed');

        return pg_fetch_all($result) ?: [];
    }
}
