<?php

// Reads and writes readables (core_readable) and the one readable an NPC is reading aloud per playthrough
// (core_companion_reading). Writes are parameterized DBAL on the caller's session, so storing a readable inside context
// admission joins its transaction, and the same text sent twice is stored once thanks to the unique (source, source_key) index.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Synth\Core\Entities\Base\AbstractReadable;

/** Stores and finds readables and companion readings. */
final class ReadableDao
{
    use UsesEntityManager;

    // How far back readWith() looks: history rows of every type, so "recent" stays a bounded index range per turn.
    private const RECENT_HISTORY_ROWS = 5000;

    // An existing row is rewritten only when the game sent something new, so updated_at stays meaningful.
    private const UPSERT_SQL = "INSERT INTO public.core_readable (source, source_key, plugin, base_id, kind, title, content, metadata)
        VALUES (:source, :sourceKey, :plugin, :baseId, :kind, :title, :content, CAST(:metadata AS jsonb))
        ON CONFLICT (source, source_key) DO UPDATE SET plugin = EXCLUDED.plugin, base_id = EXCLUDED.base_id,
            kind = EXCLUDED.kind, title = EXCLUDED.title, content = EXCLUDED.content, metadata = EXCLUDED.metadata, updated_at = now()
        WHERE (core_readable.kind, core_readable.title, core_readable.content, core_readable.metadata)
            IS DISTINCT FROM (EXCLUDED.kind, EXCLUDED.title, EXCLUDED.content, EXCLUDED.metadata)
        RETURNING id";

    /** One readable by id, or null. */
    public function find(int $id): ?AbstractReadable
    {
        return $this->fresh()->find(AbstractReadable::class, $id);
    }

    /**
     * Stores a readable, or brings the stored copy up to date, and returns its id. An unchanged one is not rewritten; its id is
     * then read back, because the insert returns nothing when it did not write.
     *
     * @param array<string, mixed> $metadata
     */
    public function save(string $source, string $sourceKey, ?string $plugin, ?string $baseId, string $kind, string $title,
        string $content, array $metadata): int
    {
        $parameters = ['source' => $source, 'sourceKey' => $sourceKey];
        $id = $this->connection()->fetchOne(self::UPSERT_SQL, $parameters + ['plugin' => $plugin, 'baseId' => $baseId,
            'kind' => $kind, 'title' => $title, 'content' => $content,
            'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        if ($id === false) {
            $id = $this->connection()->fetchOne(
                'SELECT id FROM public.core_readable WHERE source = :source AND source_key = :sourceKey', $parameters);
        }

        return (int) $id;
    }

    /**
     * The readables of the given kinds one NPC saw the player read in a playthrough, newest read first, at most $limit:
     * the readable ids of the reading_event history rows whose people token is that NPC alone (the rows that NPC may
     * recall). Reads only.
     *
     * @param list<string> $kinds
     * @return list<array{id: int, kind: string, title: string, newest: int}>
     */
    public function readBy(string $playthroughId, string $people, array $kinds, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT b.id, b.kind, b.title, r.newest FROM (
                SELECT ((h.event_payload->>'party')::jsonb->>'readable_id')::bigint AS readable_id, max(h.id) AS newest
                  FROM public.core_history_event h
                 WHERE h.playthrough_id = :playthrough AND h.event_payload->>'type' = 'reading_event'
                   AND h.event_payload->>'people' = :people AND (h.event_payload->>'party')::jsonb->>'readable_id' IS NOT NULL
                 GROUP BY 1) r
              JOIN public.core_readable b ON b.id = r.readable_id
             WHERE b.kind IN (:kinds)
             ORDER BY r.newest DESC LIMIT :limit",
            ['playthrough' => $playthroughId, 'people' => $people, 'kinds' => $kinds, 'limit' => max(1, min(64, $limit))],
            ['kinds' => ArrayParameterType::STRING, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'kind' => (string) $row['kind'],
            'title' => (string) $row['title'], 'newest' => (int) $row['newest']], $rows);
    }

    /**
     * What the player read while one companion was present but not addressed, newest first, at most $limit: the kind and
     * title of the reading_event history rows whose `companions` list names it. Titles only, never the text. It runs on
     * every dialogue turn, so it looks only at the newest RECENT_HISTORY_ROWS history rows (a primary key range). Reads only.
     *
     * @return list<array{kind: string, title: string}>
     */
    public function readWith(string $playthroughId, string $name, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT p.party->'input_event'->>'kind' AS kind, p.party->'input_event'->>'title' AS title
               FROM public.core_history_event h
               CROSS JOIN LATERAL (SELECT CASE WHEN h.event_payload->>'type' = 'reading_event'
                   THEN (h.event_payload->>'party')::jsonb END AS party) p
              WHERE h.id > (SELECT COALESCE(max(id), 0) - :window FROM public.core_history_event)
                AND h.playthrough_id = :playthrough AND jsonb_exists(p.party->'companions', :name)
              ORDER BY h.id DESC LIMIT :limit",
            ['window' => self::RECENT_HISTORY_ROWS, 'playthrough' => $playthroughId, 'name' => $name,
                'limit' => max(1, min(16, $limit))],
            ['window' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['kind' => (string) $row['kind'], 'title' => (string) $row['title']], $rows);
    }

    /**
     * The reading of a playthrough, or null.
     *
     * @return array{session_id: string, generation: int, reader: string, readable_id: int, content_sha256: string, next_offset: int,
     *     passages_since_comment: int, auto_passages: int}|null
     */
    public function reading(string $playthroughId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT session_id, generation, reader, readable_id, content_sha256, next_offset, passages_since_comment, auto_passages
               FROM public.core_companion_reading WHERE playthrough_id = ?', [$playthroughId]);

        return $row === false ? null : ['session_id' => (string) $row['session_id'], 'generation' => (int) $row['generation'],
            'reader' => (string) $row['reader'], 'readable_id' => (int) $row['readable_id'],
            'content_sha256' => (string) $row['content_sha256'], 'next_offset' => (int) $row['next_offset'],
            'passages_since_comment' => (int) $row['passages_since_comment'], 'auto_passages' => (int) $row['auto_passages']];
    }

    /**
     * Starts or moves the reading of a playthrough; one reading per playthrough, so a new one replaces the old.
     * $sinceComment counts the passages read since the reader's last remark, $autoPassages those read in a row by
     * automatic continuation.
     */
    public function saveReading(string $playthroughId, string $sessionId, int $generation, string $reader, int $readableId,
        string $contentSha256, int $nextOffset, int $sinceComment = 0, int $autoPassages = 0): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_companion_reading (playthrough_id, session_id, generation, reader, readable_id, content_sha256,
                 next_offset, passages_since_comment, auto_passages)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (playthrough_id) DO UPDATE SET session_id = EXCLUDED.session_id, generation = EXCLUDED.generation,
                 reader = EXCLUDED.reader, readable_id = EXCLUDED.readable_id, content_sha256 = EXCLUDED.content_sha256,
                 next_offset = EXCLUDED.next_offset, passages_since_comment = EXCLUDED.passages_since_comment,
                 auto_passages = EXCLUDED.auto_passages, updated_at = now()',
            [$playthroughId, $sessionId, $generation, $reader, $readableId, $contentSha256, $nextOffset, $sinceComment, $autoPassages]);
    }

    /**
     * Records the reader's remark: the passage count since the last remark starts again, only for the exact reading
     * (same load, reader, text and position) that was read, so a reading moved meanwhile is left alone.
     */
    public function resetCommentCount(string $playthroughId, string $sessionId, int $generation, string $reader,
        int $readableId, int $nextOffset): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_companion_reading SET passages_since_comment = 0, auto_passages = 0, updated_at = now()
              WHERE playthrough_id = ? AND session_id = ? AND generation = ? AND reader = ? AND readable_id = ? AND next_offset = ?',
            [$playthroughId, $sessionId, $generation, $reader, $readableId, $nextOffset]);
    }

    /** Ends the reading of a playthrough. */
    public function clearReading(string $playthroughId): void
    {
        $this->connection()->executeStatement('DELETE FROM public.core_companion_reading WHERE playthrough_id = ?', [$playthroughId]);
    }
}
