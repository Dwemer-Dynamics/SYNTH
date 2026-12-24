<?php

// Reads core_diary_result. Its writes are publication, the embedding back-fill and the copy into core_memory below.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractDiaryResult;

/** Finds rows of core_diary_result. */
class DiaryResultDao
{
    use UsesEntityManager;
    use TextRows;

    /** One row by its primary key, or null. */
    public function find(int|string $historyEventId): ?AbstractDiaryResult
    {
        return $this->fresh()->find(AbstractDiaryResult::class, $historyEventId);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractDiaryResult> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractDiaryResult::class)->findBy([], ['historyEventId' => 'ASC'], max(1, $limit)));
    }

    /**
     * The newest valid diary entry of a visible chain: the latest automatic-reason one ($automaticOnly, with content_revision 0) or the
     * latest recallable one. $diaryCte is synth_diary_history_cte() (ending in a space). Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function latestVisible(string $diaryCte, bool $automaticOnly): ?array
    {
        $diaryCte = JsonbOperatorSql::plain($diaryCte);
        $row = $this->connection()->fetchAssociative(
            $diaryCte.' SELECT history_event_id,result_payload,published_at,'.($automaticOnly ? '0' : 'content_revision').' AS content_revision FROM '
            .($automaticOnly ? 'diary_chain' : 'native_diaries').($automaticOnly ? " WHERE reason IN ('sleep','wait')" : '').' ORDER BY history_event_id DESC LIMIT 1'
        );

        return $row === false ? null : $row;
    }

    /**
     * The depth-one ancestry row proves an active generation and pins the same reader and load as the entries.
     * Find neighbours among visible IDs only. A valid empty book still returns its scope row.
     * @return array<string, mixed>|null
     */
    public function visiblePage(string $history, string $contextRequestId, string $playthroughId, int $player,
        string $role, int $cursor): ?array
    {
        $sql = JsonbOperatorSql::plain($history) . <<<'SQL'
            , pages AS (
                SELECT history_event_id, lag(history_event_id) OVER by_id AS older, lead(history_event_id) OVER by_id AS newer
                FROM native_diaries WINDOW by_id AS (ORDER BY history_event_id)
            )
            SELECT p.history_event_id, p.older, p.newer, d.result_payload, d.gamets, d.reason
            SQL . self::RECEIPT_JOIN . <<<'SQL'
            LEFT JOIN pages p ON p.history_event_id = COALESCE(NULLIF(CAST(? AS bigint), 0), (SELECT max(history_event_id) FROM pages))
            LEFT JOIN native_diaries d ON d.history_event_id = p.history_event_id
            SQL . self::RECEIPT_WHERE;

        return $this->inTransaction(function () use ($sql, $contextRequestId, $cursor, $playthroughId, $player, $role): ?array {
            $this->connection()->executeStatement('SET TRANSACTION READ ONLY');
            $row = $this->connection()->fetchAssociative($sql, [$contextRequestId, $cursor, $playthroughId, $player, 'diary.manual.' . $role]);

            return $row === false ? null : $row;
        });
    }

    // The in-game reader's receipt proof over the player's native_ancestry. Parameters: the context request id, then (after any
    // between the two fragments) the playthrough, the player identity and the book's diary.manual capability.
    private const RECEIPT_JOIN = <<<'SQL'

            FROM native_ancestry n JOIN public.core_runtime_session s USING (session_id)
            JOIN public.core_protocol_event receipt ON receipt.session_id = n.session_id AND receipt.generation = n.generation
                AND receipt.request_id = ? AND receipt.event_type = 'context'
                AND receipt.canonical_event->>'protocol_version' = '2' AND receipt.canonical_event->'payload' = n.context_payload
                AND receipt.canonical_event->>'runtime_variant' = s.runtime_variant AND receipt.canonical_event->>'type' = 'context'
                AND receipt.canonical_event->>'session_id' = receipt.session_id AND receipt.canonical_event->>'request_id' = receipt.request_id
                AND receipt.canonical_event->>'generation' = receipt.generation::text AND receipt.canonical_event->>'turn_id' = receipt.turn_id
                AND receipt.canonical_event#>>'{payload,snapshot_sequence}' = n.snapshot_sequence::text
                AND receipt.canonical_event#>>'{payload,playthrough_id}' = n.playthrough_id
            JOIN public.core_request_execution e ON e.session_id = receipt.session_id AND e.generation = receipt.generation
                AND e.request_id = receipt.request_id AND e.turn_id = receipt.turn_id AND e.event_type = 'context'
                AND e.request_sha256 = receipt.event_sha256 AND e.state = 'complete'

        SQL;
    private const RECEIPT_WHERE = <<<'SQL'

            WHERE n.depth = 1 AND n.playthrough_id = ? AND n.reader_identity_id = ? AND n.reader_player_id = n.reader_identity_id
                AND s.game = 'fo4' AND s.playthrough_id <> 'unknown' AND s.playthrough_id NOT LIKE 'unbound:%'
                AND s.capabilities @> jsonb_build_array('menu.profile_scene.v1', 'control.menu', CAST(? AS text))
                AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer
                    WHERE newer.session_id = n.session_id AND newer.generation = n.generation AND newer.snapshot_sequence > n.snapshot_sequence)
        SQL;

    /**
     * The Diaries book reads: $receipt is the player's synth_diary_history_cte() and proves this load's newest completed context
     * with the book's capability, then $read runs in the same read-only transaction. Null when the proof fails.
     */
    private function readVisible(string $receipt, string $contextRequestId, string $playthroughId, int $player, string $role,
        \Closure $read): mixed
    {
        $sql = JsonbOperatorSql::plain($receipt) . ' SELECT 1' . self::RECEIPT_JOIN . self::RECEIPT_WHERE . ' LIMIT 1';

        return $this->inTransaction(function () use ($sql, $contextRequestId, $playthroughId, $player, $role, $read): mixed {
            $this->connection()->executeStatement('SET TRANSACTION READ ONLY');
            if ($this->connection()->fetchOne($sql, [$contextRequestId, $playthroughId, $player, 'diary.manual.' . $role]) === false) {
                return null;
            }

            return $read($this->connection());
        });
    }

    /**
     * One page of a visible book, newest first: at most $limit rows from $offset of $history's native_diaries for $actor.
     * @return list<array<string, mixed>>|null
     */
    public function visibleBook(string $receipt, string $history, string $contextRequestId, string $playthroughId, int $player,
        string $role, int $actor, int $offset, int $limit): ?array
    {
        $sql = JsonbOperatorSql::plain($history) . ' SELECT history_event_id, result_payload, gamets, reason FROM native_diaries
            WHERE actor_identity_id = ? ORDER BY history_event_id DESC LIMIT ? OFFSET ?';

        return $this->readVisible($receipt, $contextRequestId, $playthroughId, $player, $role,
            static fn ($db): array => $db->fetchAllAssociative($sql, [$actor, $limit, $offset]));
    }

    /**
     * The NPCs with visible journals in $history (synth_diary_history_cte over every NPC), newest writer first: each with its count,
     * latest game time and the name frozen in its latest journal's input. @return list<array<string, mixed>>|null
     */
    public function visibleDiarists(string $receipt, string $history, string $contextRequestId, string $playthroughId, int $player,
        int $limit): ?array
    {
        $sql = JsonbOperatorSql::plain($history) . <<<'SQL'
            , diarists AS (
                SELECT actor_identity_id, count(*) AS entries, max(history_event_id) AS latest FROM native_diaries GROUP BY actor_identity_id
            )
            SELECT a.actor_identity_id, a.entries, d.gamets,
                COALESCE(NULLIF(btrim(i.input_payload#>>'{binding,name}'), ''), NULLIF(btrim(ai.display_name), ''), 'Unknown') AS name
            FROM diarists a JOIN native_diaries d ON d.history_event_id = a.latest
            JOIN public.core_diary_result r ON r.history_event_id = a.latest
            JOIN public.core_diary_input i ON i.id = r.input_id
            LEFT JOIN public.core_actor_identity ai ON ai.id = a.actor_identity_id
            ORDER BY a.latest DESC LIMIT ?
            SQL;

        return $this->readVisible($receipt, $contextRequestId, $playthroughId, $player, 'npc',
            static fn ($db): array => $db->fetchAllAssociative($sql, [$limit]));
    }

    /** Whether $actor has a visible journal in $history; null when the receipt proof fails. */
    public function hasVisibleDiary(string $receipt, string $history, string $contextRequestId, string $playthroughId, int $player,
        int $actor): ?bool
    {
        $sql = JsonbOperatorSql::plain($history) . ' SELECT 1 FROM native_diaries WHERE actor_identity_id = ? LIMIT 1';

        return $this->readVisible($receipt, $contextRequestId, $playthroughId, $player, 'npc',
            static fn ($db): bool => $db->fetchOne($sql, [$actor]) !== false);
    }

    /** The accepted result of one input with whether its hash still matches; null when none. @return array<string, mixed>|null */
    public function resultForInput(int $inputId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT history_event_id,result_payload,
                result_sha256=encode(sha256(convert_to(result_payload::text,'UTF8')),'hex') AS valid
             FROM public.core_diary_result WHERE input_id=?",
            [$inputId]
        );

        return self::textRow($row);
    }

    /** True when a diary result of this actor and role is newer than the snapshot's acknowledged history (it awaits a new snapshot). */
    public function resultAwaitsSnapshot(string $sessionId, int $generation, int $contextSequence, int $actorIdentityId, string $role): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_diary_input i JOIN public.core_diary_result r ON r.input_id=i.id
             JOIN public.core_runtime_context c ON c.session_id=i.session_id AND c.generation=i.generation
             WHERE i.session_id=? AND i.generation=? AND c.snapshot_sequence=? AND i.actor_identity_id=?
                AND i.diary_role=? AND r.history_event_id>c.history_event_id',
            [$sessionId, $generation, $contextSequence, $actorIdentityId, $role]
        ) !== false;
    }

    /**
     * Appends the derived context event, its history event and the diary result in one statement and returns the history event id;
     * null when the statement fails or inserts nothing.
     */
    public function publish(string $playthroughId, int $gamets, int $localTime, string $sessionId, int $generation, int $contextSequence, string $requestId, string $inputSha256, string $resultJson, int $inputId): ?int
    {
        try {
            $id = $this->connection()->fetchOne(
                "WITH publication AS (
                    INSERT INTO public.core_context_event(type,data,sess,gamets,localts,ts,people,location,party,delivery_state,synth_session_id,synth_generation,synth_context_sequence,synth_request_id)
                    VALUES('diary_result','Accepted native diary reflection',:playthrough,:gamets,:localts,:localts,'','','','derived',:session,:generation,:sequence,:request) RETURNING *
                ), history AS (
                    INSERT INTO public.core_history_event(session_id,generation,context_sequence,request_id,playthrough_id,eventlog_rowid,event_payload)
                    SELECT synth_session_id,synth_generation,synth_context_sequence,synth_request_id,:playthrough,rowid,to_jsonb(publication)
                        ||jsonb_build_object('diary_input_sha256',CAST(:inputsha AS text),'diary_result',CAST(:result AS jsonb),
                            'diary_result_sha256',encode(sha256(convert_to((CAST(:result AS jsonb))::text,'UTF8')),'hex')) FROM publication RETURNING id
                ) INSERT INTO public.core_diary_result(history_event_id,input_id,result_payload,result_sha256)
                    SELECT id,:input,CAST(:result AS jsonb),encode(sha256(convert_to((CAST(:result AS jsonb))::text,'UTF8')),'hex') FROM history RETURNING history_event_id",
                ['playthrough' => $playthroughId, 'gamets' => $gamets, 'localts' => $localTime, 'session' => $sessionId, 'generation' => $generation,
                    'sequence' => $contextSequence, 'request' => $requestId, 'inputsha' => $inputSha256, 'result' => $resultJson, 'input' => $inputId]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $id === false ? null : (int) $id;
    }

    /**
     * Copies the checkpointed embedding (only with its text provenance) onto a published result whose hashes match; true when exactly
     * that one result changed. False when the statement fails.
     */
    public function attachCheckpointEmbedding(int $historyEventId, int $jobId, int $inputId): bool
    {
        try {
            $changed = $this->connection()->executeStatement(
                "UPDATE public.core_diary_result r SET
                        embedding=CASE WHEN c.embedding_text_sha256 IS NOT NULL THEN c.embedding ELSE NULL END,
                        embedding_sha256=CASE WHEN c.embedding_text_sha256 IS NOT NULL THEN c.embedding_sha256 ELSE NULL END,
                        embedding_text_sha256=c.embedding_text_sha256
                    FROM public.core_diary_job_result c WHERE r.history_event_id=? AND c.job_id=?
                        AND r.result_sha256=c.result_sha256 AND r.input_id=? AND c.embedding_attempted
                        AND ((c.embedding IS NULL AND c.embedding_sha256 IS NULL AND c.embedding_text_sha256 IS NULL) OR
                            (c.embedding_sha256=encode(sha256(convert_to(c.embedding::text,'UTF8')),'hex')
                                AND (c.embedding_text_sha256 IS NULL OR c.embedding_text_sha256=encode(sha256(convert_to(r.result_payload->>'content','UTF8')),'hex'))))",
                [$historyEventId, $jobId, $inputId]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return false;
        }

        return $changed === 1;
    }

    /** The row set the archive reads: every verified published diary. Shared by the browser queries below. */
    public const BROWSER_CTE = <<<'SQL'
WITH written_diaries AS (
    SELECT r.history_event_id AS id, i.actor_identity_id, i.diary_role AS role,
        i.diary_role||':'||i.actor_identity_id::text AS author_key,
        COALESCE(NULLIF(i.input_payload#>>'{binding,name}',''),a.display_name,'Unknown author') AS author,
        r.result_payload->>'topic' AS topic, r.result_payload->>'content' AS content,
        h.recorded_at AS written_at, h.event_payload->>'gamets' AS gamets,
        COALESCE(i.input_payload#>>'{context,world,location}','') AS location,
        COALESCE(i.input_payload#>>'{context,player,display_name}','Sole Survivor') AS player_name,
        substr(encode(sha256(convert_to(h.playthrough_id,'UTF8')),'hex'),1,12) AS save_key
    FROM public.core_diary_result r
    JOIN public.core_diary_input i ON i.id=r.input_id
    JOIN public.core_history_event h ON h.id=r.history_event_id
        AND h.session_id=i.session_id AND h.request_id=i.request_id
        AND h.generation=i.generation AND h.context_sequence=i.context_sequence
    JOIN public.core_actor_identity a ON a.id=i.actor_identity_id
        AND a.playthrough_id=h.playthrough_id AND a.game='fo4'
    WHERE h.event_payload->>'type'='diary_result'
        AND h.event_payload->>'delivery_state'='derived'
        AND r.result_sha256=encode(sha256(convert_to(r.result_payload::text,'UTF8')),'hex')
        AND i.input_sha256=encode(sha256(convert_to(i.input_payload::text,'UTF8')),'hex')
        AND h.event_payload->'diary_result'=r.result_payload
        AND h.event_payload->>'diary_result_sha256'=r.result_sha256
        AND h.event_payload->>'diary_input_sha256'=i.input_sha256
        AND i.input_payload->>'actor_identity_id'=i.actor_identity_id::text
        AND i.input_payload->>'diary_role'=i.diary_role
        AND octet_length(r.result_payload->>'topic') BETWEEN 1 AND 512
        AND octet_length(r.result_payload->>'content') BETWEEN 1 AND 65536
)
SQL;

    /**
     * The WHERE clause and parameters of the archive filters (author_key, role, save_key and a case-insensitive text search); every
     * value is a bound parameter. @param array<string, mixed> $filters @return array{0: string, 1: list<mixed>}
     */
    private static function browserWhere(array $filters): array
    {
        $conditions = [];
        $parameters = [];
        foreach (['author' => 'author_key', 'role' => 'role', 'save' => 'save_key'] as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $parameters[] = $filters[$key];
                $conditions[] = $column.'=?';
            }
        }
        if (($filters['search'] ?? '') !== '') {
            $parameters[] = $filters['search'];
            $conditions[] = "strpos(lower(topic||' '||content),lower(CAST(? AS text)))>0";
        }

        return [$conditions ? ' WHERE '.implode(' AND ', $conditions) : '', $parameters];
    }

    /** The newest published diary with the total count in column total; null when there are none. @return array<string, mixed>|null */
    public function browserLatest(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            self::BROWSER_CTE.' SELECT *,count(*) OVER() AS total FROM written_diaries ORDER BY written_at DESC,id DESC LIMIT 1'
        );

        return $row === false ? null : $row;
    }

    /** How many published diaries match the archive filters. @param array<string, mixed> $filters */
    public function browserCount(array $filters): int
    {
        [$where, $parameters] = self::browserWhere($filters);

        return (int) $this->connection()->fetchOne(self::BROWSER_CTE.' SELECT count(*) AS total FROM written_diaries'.$where, $parameters);
    }

    /** One page of the diaries matching the archive filters, newest first. @param array<string, mixed> $filters @return list<array<string, mixed>> */
    public function browserEntries(array $filters, int $limit, int $offset): array
    {
        [$where, $parameters] = self::browserWhere($filters);
        $parameters[] = $limit;
        $parameters[] = $offset;

        return $this->connection()->fetchAllAssociative(
            self::BROWSER_CTE.' SELECT * FROM written_diaries'.$where.' ORDER BY written_at DESC,id DESC LIMIT ? OFFSET ?',
            $parameters
        );
    }

    /** Every author with a published diary and how many. @return list<array<string, mixed>> */
    public function browserAuthors(): array
    {
        return $this->connection()->fetchAllAssociative(
            self::BROWSER_CTE.' SELECT author_key,author,role,count(*) AS total FROM written_diaries GROUP BY author_key,author,role ORDER BY author,role LIMIT 1000'
        );
    }

    /** Every save (hashed playthrough) with a published diary. @return list<array<string, mixed>> */
    public function browserSaves(): array
    {
        return $this->connection()->fetchAllAssociative(
            self::BROWSER_CTE.' SELECT save_key,max(player_name) AS player_name,max(written_at) AS written_at FROM written_diaries GROUP BY save_key ORDER BY written_at DESC LIMIT 1000'
        );
    }


    // Embeddings added after publication by the memory-embedding worker, for verified diaries whose job wrote none.

    private const MISSING_EMBEDDING = "FROM public.core_diary_result r WHERE r.embedding IS NULL
        AND r.result_sha256=encode(sha256(convert_to(r.result_payload::text,'UTF8')),'hex')
        AND octet_length(r.result_payload->>'content') BETWEEN 1 AND 65536";

    /** How many verified diaries have no embedding yet. */
    public function countMissingEmbeddings(): int
    {
        return (int) $this->connection()->fetchOne('SELECT count(*) '.self::MISSING_EMBEDDING);
    }

    /**
     * The oldest verified diaries without an embedding: id, content and content_sha256.
     *
     * @return list<array{id: int|string, content: string, content_sha256: string}>
     */
    public function missingEmbeddings(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT r.history_event_id AS id,r.result_payload->>'content' AS content,
                encode(sha256(convert_to(r.result_payload->>'content','UTF8')),'hex') AS content_sha256 "
                .self::MISSING_EMBEDDING.' ORDER BY r.history_event_id LIMIT ?',
            [max(1, $limit)]
        );
    }

    /**
     * Stores the embedding of one diary with the hashes recall checks, only while it still has none and still has the embedded text.
     * Returns whether the row was written.
     */
    public function attachEmbedding(int $historyEventId, string $contentSha256, string $vectorJson): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_diary_result r SET embedding=CAST(? AS public.vector),
                embedding_sha256=encode(sha256(convert_to(CAST(? AS public.vector)::text,'UTF8')),'hex'),embedding_text_sha256=?
             WHERE r.history_event_id=? AND r.embedding IS NULL
                AND encode(sha256(convert_to(r.result_payload->>'content','UTF8')),'hex')=?",
            [$vectorJson, $vectorJson, $contentSha256, $historyEventId, $contentSha256]
        ) === 1;
    }

    // The memory-sources worker copies each published diary into core_memory once (source_type='diary'), marked by its tags.

    /** The tags value that marks the core_memory copy of a published diary; the id follows it. */
    public const MEMORY_COPY_TAG = 'Native-diary,';

    private const UNCOPIED = " SELECT d.* FROM written_diaries d WHERE NOT EXISTS (SELECT 1 FROM public.core_memory m
        WHERE m.source_type='diary' AND m.tags='Native-diary,'||d.id::text)";

    /** How many published diaries have no core_memory copy yet. */
    public function countUncopiedToMemory(): int
    {
        return (int) $this->connection()->fetchOne(self::BROWSER_CTE.', uncopied AS ('.self::UNCOPIED.') SELECT count(*) FROM uncopied');
    }

    /**
     * Copies at most $limit published diaries, oldest first, into core_memory as diary rows owned by their author alone; returns how
     * many were copied. The caller holds a transaction (the shared session refuses DBAL transactions): its advisory lock keeps two
     * runs from copying the same diary twice.
     */
    public function copyToMemory(int $limit): int
    {
        $this->connection()->executeQuery("SELECT pg_advisory_xact_lock(hashtext('synth.memory-sources.diary'))");

        return $this->connection()->executeStatement(
            self::BROWSER_CTE.', uncopied AS ('.self::UNCOPIED.' ORDER BY d.id LIMIT ?)
            INSERT INTO public.core_memory (source_type,gamets,gamets_truncated,ts,topic,summary,tags,companions,location,sess,localts)
            SELECT \'diary\',g.gamets,g.gamets,g.gamets::text,u.topic,u.content,\'Native-diary,\'||u.id::text,u.author,u.location,
                \'native\',extract(epoch FROM u.written_at)::bigint
            FROM uncopied u CROSS JOIN LATERAL (SELECT CASE WHEN u.gamets ~ \'^[0-9]{1,18}$\' THEN u.gamets::bigint ELSE 0 END AS gamets) g',
            [max(1, $limit)]
        );
    }

    /**
     * Reads one verified published NPC diary entry for on-demand audio playback by playthrough, character (core_npc.id or
     * actor_identity_id), and history_event_id. Returns null when unavailable or integrity hashes do not match.
     *
     * @return array{text: string, npc_id: int, author_name: string}|null
     */
    public function audioText(string $playthroughId, int $characterId, int $entryId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            <<<'SQL'
            SELECT r.result_payload->>'content' AS content,
                   COALESCE(NULLIF(btrim(i.input_payload#>>'{binding,name}'), ''), NULLIF(btrim(a.display_name), ''), '') AS author_name,
                   n.id AS npc_id
            FROM public.core_diary_result r
            JOIN public.core_diary_input i ON i.id = r.input_id
            JOIN public.core_history_event h
              ON h.id = r.history_event_id
             AND h.session_id = i.session_id
             AND h.request_id = i.request_id
             AND h.generation = i.generation
             AND h.context_sequence = i.context_sequence
            JOIN public.core_actor_identity a
              ON a.id = i.actor_identity_id
             AND a.playthrough_id = h.playthrough_id
             AND a.game = 'fo4'
            LEFT JOIN public.core_npc n
              ON n.actor_identity_id = a.id
              OR (n.id = ? AND lower(btrim(n.npc_name)) = lower(btrim(COALESCE(NULLIF(i.input_payload#>>'{binding,name}', ''), a.display_name, ''))))
            WHERE h.playthrough_id = ?
              AND r.history_event_id = ?
              AND i.diary_role = 'npc'
              AND (i.actor_identity_id = ? OR n.id = ?)
              AND h.event_payload->>'type' = 'diary_result'
              AND h.event_payload->>'delivery_state' = 'derived'
              AND r.result_sha256 = encode(sha256(convert_to(r.result_payload::text, 'UTF8')), 'hex')
              AND i.input_sha256 = encode(sha256(convert_to(i.input_payload::text, 'UTF8')), 'hex')
              AND h.event_payload->'diary_result' = r.result_payload
              AND h.event_payload->>'diary_result_sha256' = r.result_sha256
              AND h.event_payload->>'diary_input_sha256' = i.input_sha256
              AND octet_length(r.result_payload->>'content') BETWEEN 1 AND 65536
            ORDER BY CASE WHEN n.id = ? THEN 0 ELSE 1 END, n.id ASC NULLS LAST
            LIMIT 1
            SQL,
            [$characterId, $playthroughId, $entryId, $characterId, $characterId, $characterId]
        );
        if ($row === false) {
            return null;
        }
        $text = trim((string) ($row['content'] ?? ''));
        if ($text === '') {
            return null;
        }
        $npcId = $row['npc_id'] === null ? 0 : (int) $row['npc_id'];
        $authorName = trim((string) ($row['author_name'] ?? ''));
        if ($npcId < 1 && $authorName !== '') {
            $foundNpcId = $this->connection()->fetchOne(
                'SELECT id FROM public.core_npc WHERE lower(btrim(npc_name)) = lower(btrim(?)) ORDER BY id ASC LIMIT 1',
                [$authorName]
            );
            if ($foundNpcId !== false && $foundNpcId !== null) {
                $npcId = (int) $foundNpcId;
            }
        }

        return [
            'text' => mb_substr($text, 0, 8000, 'UTF-8'),
            'npc_id' => $npcId,
            'author_name' => $authorName,
        ];
    }

    /**
     * Reads one published NPC diary entry from core_memory for Web UI audio playback by exact author name and rowid.
     *
     * @return array{text: string, npc_id: int, author_name: string}|null
     */
    public function memoryAudioText(string $npcName, int $entryId, ?int $characterId = null): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT summary AS content, companions AS people
             FROM public.core_memory
             WHERE rowid = ?
               AND source_type = 'diary'
               AND COALESCE(topic, '') NOT IN ('Sent Letter', 'Journal Note')",
            [$entryId]
        );
        if ($row === false) {
            return null;
        }
        $text = trim((string) ($row['content'] ?? ''));
        if ($text === '') {
            return null;
        }
        $wanted = mb_strtolower(trim($npcName));
        $people = array_map(
            static fn (string $name): string => mb_strtolower(trim($name)),
            explode('|', (string) ($row['people'] ?? ''))
        );
        if ($wanted === '' || !in_array($wanted, $people, true)) {
            return null;
        }
        $npcId = $characterId !== null && $characterId > 0 ? $characterId : 0;
        if ($npcId < 1) {
            $foundNpcId = $this->connection()->fetchOne(
                'SELECT id FROM public.core_npc WHERE lower(btrim(npc_name)) = lower(btrim(?)) ORDER BY id ASC LIMIT 1',
                [$npcName]
            );
            if ($foundNpcId !== false && $foundNpcId !== null) {
                $npcId = (int) $foundNpcId;
            }
        }

        return [
            'text' => mb_substr($text, 0, 8000, 'UTF-8'),
            'npc_id' => $npcId,
            'author_name' => trim($npcName),
        ];
    }
}
