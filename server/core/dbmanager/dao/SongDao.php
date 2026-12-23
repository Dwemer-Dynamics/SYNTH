<?php

// Persistence and library queries for public.core_song (playthrough-owned sung performances).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use InvalidArgumentException;
use RuntimeException;

final class SongDao
{
    use UsesEntityManager;

    /**
     * Store one finished performance atomically without retaining the player's prompt text.
     *
     * @param array{playthrough: string, npc: int, performer: string, title: string, lyrics: string, location: string, provider: string, model: string, voice: string, hash: string, repertoire: string, gamets: ?int} $details
     */
    public function save(array $details, string $audioBytes, int $durationMs): int
    {
        $id = $this->connection()->fetchOne(<<<'SQL'
            INSERT INTO public.core_song
                (playthrough_id, character_id, performer, title, lyrics, location, provider, model, voice,
                 recording_key, repertoire, duration_ms, gamets, audio)
            VALUES (:playthrough, :npc, :performer, :title, :lyrics, :location, :provider, :model, :voice,
                    :hash, :repertoire, :duration, :gamets, decode(:audio, 'base64'))
            RETURNING id
            SQL, $details + [
                'duration' => $durationMs,
                'audio' => base64_encode($audioBytes),
            ]);
        if ($id === false) {
            throw new RuntimeException('Could not store the saved song.');
        }

        return (int) $id;
    }

    /**
     * Prefer an exact request match; a named song (title length >= 4) can also be requested in a different sentence.
     *
     * @return array{recording_key: string, lyrics: string}|null
     */
    public function requested(string $repertoire, string $hash, string $topic): ?array
    {
        $row = $this->connection()->fetchAssociative(<<<'SQL'
            UPDATE public.core_song SET last_requested_at = NOW()
            WHERE id = (
                SELECT id FROM public.core_song
                WHERE repertoire = :scope AND (recording_key = :hash
                    OR (char_length(title) >= 4 AND strpos(lower(:topic), lower(title)) > 0))
                ORDER BY (recording_key = :hash) DESC, char_length(title) DESC, id DESC LIMIT 1
            ) RETURNING recording_key, lyrics
            SQL, ['scope' => $repertoire, 'hash' => $hash, 'topic' => $topic]);

        return is_array($row) ? ['recording_key' => (string) $row['recording_key'], 'lyrics' => (string) $row['lyrics']] : null;
    }

    /**
     * Only the newest song in a repertoire may fill an idle reprise slot. Pass $claim to claim it atomically once.
     *
     * @return array{recording_key: string, lyrics: string}|null
     */
    public function recent(string $scope, int $cooldown, ?string $claim): ?array
    {
        $subquery = 'SELECT id FROM public.core_song WHERE repertoire = :scope ORDER BY last_requested_at DESC, id DESC LIMIT 1';
        $condition = "id = ({$subquery}) AND last_requested_at <= NOW() - CAST(:seconds AS integer) * INTERVAL '1 second'";
        $params = ['scope' => $scope, 'seconds' => max(0, $cooldown)];
        if ($claim === null) {
            $row = $this->connection()->fetchAssociative(
                "SELECT recording_key, lyrics FROM public.core_song WHERE {$condition}",
                $params
            );
        } else {
            $row = $this->connection()->fetchAssociative(
                "UPDATE public.core_song SET last_requested_at = NOW() WHERE {$condition} AND recording_key = :claim RETURNING recording_key, lyrics",
                $params + ['claim' => $claim]
            );
        }

        return is_array($row) ? ['recording_key' => (string) $row['recording_key'], 'lyrics' => (string) $row['lyrics']] : null;
    }

    /** Raw WAV bytes by recording key, or null when missing. */
    public function audioBytesByKey(string $recordingKey): ?string
    {
        $encoded = $this->connection()->fetchOne(
            "SELECT encode(audio, 'base64') FROM public.core_song WHERE recording_key = ? ORDER BY id DESC LIMIT 1",
            [$recordingKey]
        );
        if (!is_string($encoded) || $encoded === '') {
            return null;
        }
        $decoded = base64_decode($encoded, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /** Raw WAV bytes by row id, or null when missing. */
    public function audioBytesById(int $id): ?string
    {
        $encoded = $this->connection()->fetchOne(
            "SELECT encode(audio, 'base64') FROM public.core_song WHERE id = ?",
            [$id]
        );
        if (!is_string($encoded) || $encoded === '') {
            return null;
        }
        $decoded = base64_decode($encoded, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * Paginated song catalog omitting audio bytes.
     *
     * @param array{performer?: string, playthrough_id?: string, q?: string, favourites?: bool} $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listPage(array $filters, int $offset = 0, int $limit = 50): array
    {
        $where = [];
        $params = [];
        foreach (['performer', 'playthrough_id', 'q'] as $key) {
            $value = $filters[$key] ?? '';
            if (!is_string($value) || mb_strlen($value) > 300) {
                throw new InvalidArgumentException("Invalid {$key} filter.");
            }
            if ($value !== '') {
                $where[] = $key === 'q'
                    ? "strpos(lower(concat_ws(' ', title, performer, location, lyrics)), lower(?)) > 0"
                    : "CAST({$key} AS text) = ?";
                $params[] = $value;
            }
        }
        if (!empty($filters['favourites'])) {
            $where[] = 'favourite';
        }
        $clause = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $safeLimit = max(1, min(200, $limit));
        $safeOffset = max(0, $offset);

        $rows = $this->connection()->fetchAllAssociative(
            "SELECT id, playthrough_id, character_id, performer, title, lyrics, location, provider, model, voice, duration_ms, favourite, created_at, gamets
             FROM public.core_song{$clause}
             ORDER BY id DESC LIMIT {$safeLimit} OFFSET {$safeOffset}",
            $params
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'playthrough_id' => (string) $row['playthrough_id'],
                'character_id' => (int) $row['character_id'],
                'performer' => (string) $row['performer'],
                'title' => (string) $row['title'],
                'lyrics' => (string) $row['lyrics'],
                'location' => (string) $row['location'],
                'provider' => (string) $row['provider'],
                'model' => (string) $row['model'],
                'voice' => (string) $row['voice'],
                'duration_ms' => (int) $row['duration_ms'],
                'favourite' => filter_var($row['favourite'], FILTER_VALIDATE_BOOLEAN),
                'created_at' => (string) $row['created_at'],
                'gamets' => $row['gamets'] === null ? null : (int) $row['gamets'],
            ];
        }
        $total = (int) $this->connection()->fetchOne("SELECT count(*) FROM public.core_song{$clause}", $params);

        return ['items' => $items, 'total' => $total];
    }

    /** Distinct sorted performer names present in public.core_song. @return list<string> */
    public function performers(): array
    {
        return array_map(
            'strval',
            $this->connection()->fetchFirstColumn('SELECT DISTINCT performer FROM public.core_song ORDER BY performer')
        );
    }

    /**
     * Playthrough facets for songs stored in public.core_song.
     *
     * @return list<array{playthrough_id: string, character_name: string, active: bool}>
     */
    public function playthroughs(): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT
                s.playthrough_id,
                COALESCE(NULLIF(MAX(p.player_name), ''), NULLIF(MAX(p.name), ''), s.playthrough_id) AS character_name,
                COALESCE(BOOL_OR(rs.state = 'active'), false) AS active
            FROM public.core_song s
            LEFT JOIN public.core_runtime_session rs ON rs.playthrough_id = s.playthrough_id
            LEFT JOIN public.core_playthrough_profile p ON p.name = s.playthrough_id
            GROUP BY s.playthrough_id
            ORDER BY active DESC, character_name ASC, s.playthrough_id ASC
            SQL);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'playthrough_id' => (string) $row['playthrough_id'],
                'character_name' => (string) $row['character_name'],
                'active' => filter_var($row['active'], FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $out;
    }

    /** Toggle favourite on one song scoped by playthrough_id. Returns true when one row changed. */
    public function setFavourite(int $id, string $playthroughId, bool $favourite): bool
    {
        $updated = $this->connection()->executeStatement(
            'UPDATE public.core_song SET favourite = ? WHERE id = ? AND playthrough_id = ?',
            [$favourite ? 'true' : 'false', $id, $playthroughId]
        );

        return $updated === 1;
    }

    /** Delete one song scoped by playthrough_id. Returns the deleted row's recording_key, or null if not found. */
    public function deleteById(int $id, string $playthroughId): ?string
    {
        $hash = $this->connection()->fetchOne(
            'DELETE FROM public.core_song WHERE id = ? AND playthrough_id = ? RETURNING recording_key',
            [$id, $playthroughId]
        );

        return is_string($hash) && $hash !== '' ? $hash : null;
    }
}
