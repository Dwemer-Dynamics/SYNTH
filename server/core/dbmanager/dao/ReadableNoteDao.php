<?php

namespace Synth\Core\DbManager\Dao;

require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

// Readable paper note persistence (migration Version20261210140000, docs/READABLE-NOTES.md). Bodies live in a
// deduplicated revision catalogue that is never read without a typed read or share grant first. Each grant is anchored
// to its own data-free core_history_event marker, published under the claimed request's session lock and transaction, so
// saves see it through the existing insertion frontiers. A share also keeps its exact revision as a core_readable row of
// kind note (the same session, so the same transaction), which is what the recipient's companion reading reads aloud.
final class ReadableNoteDao
{
    public function __construct(private $db) {}

    /** An install whose migration has not run yet never grants the capability. */
    public static function schemaReady($db): bool
    {
        $result = $db->execQuery("SELECT to_regclass('public.core_note_revision') IS NOT NULL
            AND to_regclass('public.core_note_read') IS NOT NULL AND to_regclass('public.core_note_share') IS NOT NULL AS ready");
        $row = $result === false ? false : pg_fetch_assoc($result);
        return is_array($row) && in_array($row['ready'] ?? false, [true, 't'], true);
    }

    /**
     * The request's own bound snapshot, re-proven on the locked handle: exact canonical bytes, active generation, and
     * player/target identity rows that match the copied snapshot. The current generation's init supplies the plugin
     * manifest. Null when any proof is missing.
     */
    public function ownedSnapshot($connection, array $event): ?array
    {
        $canonical = \synth_protocol_canonical_json($event);
        $rows = $this->query($connection, "SELECT c.playthrough_id,c.player_identity_id,target.id AS target_identity_id,
                c.context_payload->'target'->>'form_id' AS target_form_id,init.canonical_event->'payload'->'plugins' AS plugins,
                c.context_payload#>>'{world,game_time_ticks}' AS game_ticks,
                r.runtime_variant,r.client_version,r.runtime_version
            FROM public.core_request_execution e
            JOIN public.core_protocol_event p ON p.session_id=e.session_id AND p.request_id=e.request_id
                AND p.generation=e.generation AND p.turn_id=e.turn_id AND p.event_sha256=e.request_sha256
            JOIN public.core_runtime_session r ON r.session_id=e.session_id AND r.active_generation=e.generation AND r.state='active'
            JOIN public.core_runtime_context c ON c.session_id=e.session_id AND c.generation=e.generation
                AND c.snapshot_sequence=$4 AND c.playthrough_id=r.playthrough_id
            JOIN public.core_actor_identity player ON player.id=c.player_identity_id AND player.playthrough_id=c.playthrough_id
                AND upper(player.full_form_id)=upper(c.context_payload->'player'->>'form_id')
                AND lower(player.origin_plugin)=lower(c.context_payload->'player'->>'origin_plugin')
                AND upper(player.full_form_id)='0X00000014' AND lower(player.origin_plugin)='fallout4.esm'
            LEFT JOIN public.core_actor_identity target ON target.id=c.target_identity_id AND target.playthrough_id=c.playthrough_id
                AND upper(target.full_form_id)=upper(c.context_payload->'target'->>'form_id')
                AND lower(target.origin_plugin)=lower(c.context_payload->'target'->>'origin_plugin')
            LEFT JOIN LATERAL (SELECT i.canonical_event FROM public.core_protocol_event i
                WHERE i.session_id=e.session_id AND i.generation=e.generation AND i.event_type='init' ORDER BY i.id LIMIT 1) init ON TRUE
            WHERE e.session_id=$1 AND e.request_id=$2 AND e.generation=$3 AND e.turn_id=$5
                AND e.state IN ('claimed','streaming','complete') AND p.canonical_event=$6::jsonb AND p.event_sha256=$7
                AND r.runtime_variant=$8",
            [$event['session_id'], $event['request_id'], $event['generation'], $event['context_sequence'], $event['turn_id'],
                $canonical, hash('sha256', $canonical), $event['runtime_variant']]);
        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Records one private read for the bound player: the body revision (deduplicated by key and SHA-256) and, once per
     * claimed request, its grant under a new marker. Returns the stored grant, which the caller checks against the proof.
     *
     * @param list<mixed> $marker playthrough, game time, wall time, session, generation, context, request
     * @param list<mixed> $grant session, request, generation, context, playthrough, reader identity
     * @param list<mixed> $versions client version, runtime version
     * @return array{revision_id: int, stored: list<array<string, mixed>>}
     */
    public function recordRead($connection, string $key, string $body, ?string $title, array $marker, array $grant, array $versions): array
    {
        $hash = hash('sha256', $body);
        $this->query($connection, 'INSERT INTO public.core_note_revision(note_key,body_sha256,body) VALUES($1,$2,$3)
            ON CONFLICT (note_key,body_sha256) DO NOTHING', [$key, $hash, $body]);
        $revision = $this->query($connection, 'SELECT id FROM public.core_note_revision WHERE note_key=$1 AND body_sha256=$2 AND body=$3',
            [$key, $hash, $body]);
        if (count($revision) !== 1) throw new \RuntimeException('note_revision_conflict');
        [$session, $request] = $grant;
        $stored = $this->query($connection, 'SELECT reader_identity_id,revision_id FROM public.core_note_read
            WHERE session_id=$1 AND request_id=$2', [$session, $request]);
        if (!$stored) {
            $stored = $this->query($connection, self::markerSql()."INSERT INTO public.core_note_read(history_event_id,session_id,
                    request_id,generation,context_sequence,playthrough_id,reader_identity_id,revision_id,title,runtime_variant,
                    client_version,runtime_version)
                SELECT history.id,$9,$10,$11,$12,$13,$14,$15,$16,'flat',$17,$18 FROM history
                RETURNING reader_identity_id,revision_id",
                ['note_read', ...$marker, ...$grant, $revision[0]['id'], $title, ...$versions]);
        }
        return ['revision_id' => intval($revision[0]['id']), 'stored' => $stored];
    }

    /** The newest snapshot sequence of this request's session generation. */
    public function latestSnapshot($connection, array $event): int
    {
        $latest = $this->query($connection, 'SELECT MAX(snapshot_sequence) AS latest FROM public.core_runtime_context
            WHERE session_id=$1 AND generation=$2', [$event['session_id'], $event['generation']]);
        return intval($latest[0]['latest'] ?? 0);
    }

    /** The saved dialogue mode the share must match; STANDARD when none was ever saved. */
    public function savedMode($connection): string
    {
        $saved = $this->query($connection, "SELECT config_value FROM public.core_config_setting WHERE scope='conf' AND config_key='synth_mode'", []);
        return count($saved) === 1 ? strval($saved[0]['config_value']) : 'STANDARD';
    }

    /** The player's newest read inside this snapshot's frozen frontier, ids, key and title only; null when none. */
    public function newestVisibleRead($connection, array $event, int $playerIdentityId): ?array
    {
        $read = $this->query($connection, \synth_protocol_history_cte($this->db, $event, '', null, true)
            ."SELECT n.history_event_id,n.revision_id,n.title,v.note_key FROM ".self::visibleMarkersSql('note_read')."
            JOIN public.core_note_read n ON n.history_event_id=h.id AND n.session_id=h.session_id AND n.request_id=h.request_id
                AND n.reader_identity_id=s.reader_identity_id AND n.playthrough_id=h.playthrough_id AND n.runtime_variant='flat'
            JOIN public.core_note_revision v ON v.id=n.revision_id
            WHERE s.reader_identity_id=$1 ORDER BY h.id DESC LIMIT 1", [$playerIdentityId]);
        return $read[0] ?? null;
    }

    /**
     * Hands one exact read revision to the recipient, once per claimed request, under a new marker. The revision is also
     * kept as a core_readable row of kind note (key "<note key>@<body sha256>", so a later revision never rewrites it).
     *
     * @param list<mixed> $marker
     * @param list<mixed> $grant
     * @param list<mixed> $versions
     * @return list<array<string, mixed>> The stored grant.
     */
    public function recordShare($connection, array $read, int $recipient, string $mode, array $marker, array $grant, array $versions): array
    {
        [$session, $request] = $grant;
        $stored = $this->query($connection, 'SELECT recipient_identity_id,read_history_event_id FROM public.core_note_share
            WHERE session_id=$1 AND request_id=$2', [$session, $request]);
        if ($stored) return $stored;
        $revision = $this->query($connection, 'SELECT note_key,body_sha256,body FROM public.core_note_revision WHERE id=$1',
            [$read['revision_id']]);
        if (count($revision) !== 1) throw new \RuntimeException('note_revision_missing');
        [$plugin, $local] = explode(':', strval($revision[0]['note_key']), 2);
        $title = trim(strval($read['title'] ?? ''));
        $readable = ReadableDao::current($this->db)->save('game', $revision[0]['note_key'].'@'.$revision[0]['body_sha256'], $plugin,
            strtolower(substr($local, 2)), 'note', $title === '' ? 'Note' : $title, strval($revision[0]['body']), []);
        return $this->query($connection, self::markerSql()."INSERT INTO public.core_note_share(history_event_id,session_id,
                request_id,generation,context_sequence,playthrough_id,sharer_identity_id,recipient_identity_id,read_history_event_id,
                revision_id,readable_id,mode,runtime_variant,client_version,runtime_version)
            SELECT history.id,$9,$10,$11,$12,$13,$14,$15,$16,$17,$18,$19,'flat',$20,$21 FROM history
            RETURNING recipient_identity_id,read_history_event_id",
            ['note_share', ...$marker, ...$grant, $recipient, $read['history_event_id'], $read['revision_id'], $readable, $mode, ...$versions]);
    }

    /**
     * Notes shared with one exact recipient inside the request's saved frontier: the newest shared revision of each stable
     * note, newest first, at most $limit, with the core_readable id the share wrote and the marker id (newest). The player's
     * private reads and other recipients' shares never qualify. Runs on a locked handle.
     *
     * @return list<array{title: ?string, body: string, readable_id: string, newest: string}>
     */
    public function sharedWith($connection, array $event, int $recipient, int $limit): array
    {
        return $this->query($connection, \synth_protocol_history_cte($this->db, $event, '', $recipient)."SELECT title,body,readable_id,id AS newest FROM (
                SELECT DISTINCT ON (v.note_key) h.id,r.title,v.body,x.readable_id FROM ".self::visibleMarkersSql('note_share')."
                JOIN public.core_note_share x ON x.history_event_id=h.id AND x.session_id=h.session_id AND x.request_id=h.request_id
                    AND x.recipient_identity_id=s.reader_identity_id AND x.playthrough_id=h.playthrough_id AND x.runtime_variant='flat'
                JOIN public.core_note_read r ON r.history_event_id=x.read_history_event_id AND r.revision_id=x.revision_id
                    AND r.reader_identity_id=x.sharer_identity_id
                JOIN public.core_note_revision v ON v.id=x.revision_id
                WHERE s.reader_identity_id=$1 ORDER BY v.note_key,h.id DESC
            ) shared ORDER BY id DESC LIMIT ".max(1, min(64, $limit)), [$recipient]);
    }

    /** The snapshot's target identity when it is exactly this reader in this playthrough; null otherwise. */
    public function snapshotTarget($connection, array $event, array $reader): ?int
    {
        $rows = $this->query($connection, 'SELECT c.target_identity_id FROM public.core_runtime_context c
            JOIN public.core_actor_identity a ON a.id=c.target_identity_id AND a.playthrough_id=c.playthrough_id
            WHERE c.session_id=$1 AND c.generation=$2 AND c.snapshot_sequence=$3
                AND upper(a.full_form_id)=upper($4) AND lower(a.origin_plugin)=lower($5) AND a.playthrough_id=$6',
            [$event['session_id'], $event['generation'], $event['context_sequence'], strval($reader['form_id'] ?? ''),
                strval($reader['origin_plugin'] ?? ''), strval($reader['playthrough_id'] ?? '')]);
        return count($rows) === 1 ? intval($rows[0]['target_identity_id']) : null;
    }

    // Saved visibility of note grants is the existing immutable insertion frontier: a grant is keyed by the history marker
    // its request published, and is visible from a bound snapshot exactly when that marker is inside one of the snapshot's
    // native_history_scopes (h.id<=cutoff, own lane included). A marker written after the snapshot was acknowledged stays
    // invisible to it until a fresher context is published. A cancelled or unfinished owner grants nothing.
    private static function visibleMarkersSql(string $type): string
    {
        if (!in_array($type, ['note_read', 'note_share'], true)) throw new \InvalidArgumentException('note marker type');
        return "native_history_scopes s JOIN public.core_history_event h ON h.session_id=s.session_id AND h.generation=s.generation
            AND h.playthrough_id=s.playthrough_id AND h.id<=s.cutoff AND h.event_payload->>'type'='{$type}'
            JOIN public.core_request_execution e ON e.session_id=h.session_id AND e.request_id=h.request_id
                AND e.generation=h.generation AND e.event_type='{$type}' AND e.state='complete'";
    }

    // One data-free marker per accepted grant: no body, title, key or people, so generic history, diary and memory readers
    // never see it. The caller inserts its typed row from `history`.
    // $1 type, $2 playthrough, $3 game time, $4 wall time, $5 session, $6 generation, $7 context, $8 request.
    private static function markerSql(): string
    {
        return "WITH publication AS (
            INSERT INTO public.core_context_event(type,data,sess,gamets,localts,ts,people,location,party,delivery_state,
                synth_session_id,synth_generation,synth_context_sequence,synth_request_id)
            VALUES($1,'Readable note grant',$2,$3,$4,$4,'','','','derived',$5,$6,$7,$8) RETURNING *
        ), history AS (
            INSERT INTO public.core_history_event(session_id,generation,context_sequence,request_id,playthrough_id,eventlog_rowid,event_payload)
            SELECT synth_session_id,synth_generation,synth_context_sequence,synth_request_id,$2,rowid,to_jsonb(publication)
            FROM publication RETURNING id
        ) ";
    }

    private function query($connection, string $sql, array $params): array
    {
        $result = @pg_query_params($connection, $sql, $params);
        if ($result === false) throw new \RuntimeException('note_query_failed');
        return pg_fetch_all($result) ?: [];
    }
}
