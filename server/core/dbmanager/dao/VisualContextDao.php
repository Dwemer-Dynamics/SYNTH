<?php

// Gallery captures and the playthrough-specific Player selection.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractVisualContext;

/** Finds rows of core_visual_context. */
class VisualContextDao
{
    use UsesEntityManager;

    /** A new manual attempt supersedes an abandoned one; delayed retries of superseded or consumed captures fail. */
    public function reservePortrait(string $session, int $generation, string $capture, string $media): bool
    {
        $db = $this->connection();
        return $this->inTransaction(static function () use ($db, $session, $generation, $capture, $media): bool {
            $eligible = $db->fetchOne(<<<'SQL'
                SELECT 1
                FROM public.core_runtime_session r
                WHERE r.session_id = ? AND r.active_generation = ? AND r.state = 'active' AND r.runtime_variant = 'flat'
                  AND r.capabilities @> '["synth.isolated_render.v1","media.image.upload","visual_context.capture","visual_context.portrait"]'::jsonb
                  AND EXISTS (SELECT 1 FROM public.core_protocol_event e WHERE e.session_id = r.session_id
                      AND e.generation = r.active_generation AND e.event_type = 'init' AND e.canonical_event->>'protocol_version' = '2')
                  AND NOT EXISTS (SELECT 1 FROM public.core_visual_context WHERE capture_id = ?)
                FOR UPDATE OF r
                SQL, [$session, $generation, $capture]);
            if ($eligible === false) {
                return false;
            }
            $existing = $db->fetchAssociative(<<<'SQL'
                SELECT generation, media_id, active, (expires_at > clock_timestamp()) AS unexpired
                FROM public.core_portrait_upload
                WHERE session_id = ? AND capture_id = ?
                SQL, [$session, $capture]);
            if ($existing !== false) {
                return (bool) $existing['active']
                    && (bool) $existing['unexpired']
                    && (int) $existing['generation'] === $generation
                    && (string) $existing['media_id'] === $media;
            }
            $db->executeStatement(
                'UPDATE public.core_portrait_upload SET active = FALSE WHERE session_id = ? AND active = TRUE',
                [$session]
            );
            $db->executeStatement(
                "DELETE FROM public.core_portrait_upload WHERE session_id = ? AND active = FALSE AND expires_at < clock_timestamp() - interval '10 minutes'",
                [$session]
            );
            return $db->executeStatement(<<<'SQL'
                INSERT INTO public.core_portrait_upload (session_id, generation, capture_id, media_id, active, expires_at)
                VALUES (?, ?, ?, ?, TRUE, clock_timestamp() + interval '2 minutes')
                SQL, [$session, $generation, $capture, $media]) === 1;
        });
    }

    /** Read the same unique player load for the summary, gallery and locked writes. */
    private function portraitLoad(bool $lock): array|false {
        return $this->connection()->fetchAssociative(<<<'SQL'
            SELECT r.session_id, r.active_generation, r.playthrough_id, player.display_name
            FROM public.core_runtime_session r
            JOIN LATERAL (
                SELECT c.context_payload#>>'{player,display_name}' AS display_name
                FROM public.core_runtime_context c
                WHERE c.session_id = r.session_id AND c.generation = r.active_generation
                  AND c.playthrough_id = r.playthrough_id AND c.player_identity_id IS NOT NULL
                ORDER BY c.snapshot_sequence DESC LIMIT 1
            ) player ON true
            WHERE r.state = 'active'
              AND r.session_id = (SELECT min(session_id) FROM public.core_runtime_session
                                  WHERE state = 'active' HAVING count(*) = 1)
            SQL . ($lock ? ' FOR UPDATE OF r' : ''));
    }

    /** Keep session and generation private and independent of pin changes. */
    public function playerPortraitScope(?string $displayedName = null): ?string {
        $load = $this->portraitLoad(false);
        $name = trim($load['display_name'] ?? '');
        return $name !== '' && ($displayedName === null || $displayedName === $name)
            ? self::portraitScope($load) : null;
    }

    /** Identify one load even when the same playthrough is reopened. */
    private static function portraitScope(array $load): string {
        return hash('sha256', json_encode($load, JSON_THROW_ON_ERROR));
    }

    /** Bind the preview and every write to one loaded save. A session can change playthroughs. */
    public function playerPortrait(?string $expected = null, ?string $choice = null): ?array {
        $db = $this->connection();
        return $this->inTransaction(function () use ($db, $expected, $choice): ?array {
            $load = $this->portraitLoad($expected !== null);
            if (!$load) {
                if ($expected !== null) {
                    throw new \DomainException();
                }
                return null;
            }
            $scope = $load['playthrough_id'];
            $pin = $db->fetchAssociative(
                'SELECT capture_row::text, revision FROM public.core_player_portrait WHERE playthrough_id = ?',
                [$scope]
            );
            $current = $pin['capture_row'] ?? null;
            $revision = (int) ($pin['revision'] ?? 0);
            $token = static fn (?string $id, int $version): string =>
                hash('sha256', json_encode([$load, $id, $version], JSON_THROW_ON_ERROR));
            if ($expected !== null && !hash_equals($token($current, $revision), $expected)) {
                throw new \DomainException();
            }

            // Require the original capture's exact snapshot, never a name or the session's current owner.
            $gallerySql = <<<'SQL'
                SELECT v.id::text AS id, v.media_id, v.captured_at, v.subject_name, v.location_name
                FROM public.core_visual_context v
                JOIN public.core_runtime_context c ON c.session_id = v.session_id AND c.generation = v.generation
                    AND c.snapshot_sequence::text = v.metadata->>'context_sequence'
                JOIN public.core_media_object m ON m.media_id = v.media_id
                WHERE c.playthrough_id = ? AND v.metadata->>'schema' = 'synth.visual_context.capture.v2'
                  AND v.response_payload->'ok' = 'true'::jsonb AND m.state = 'ready'
                  AND m.content_type IN ('image/jpeg', 'image/png', 'image/webp')
                  AND v.media_id ~ '^media/[a-f0-9]{64}$'
                ORDER BY (v.id = CAST(? AS bigint)) DESC, v.id DESC LIMIT 100
                SQL;
            $items = $db->fetchAllAssociative($gallerySql, [$scope, $current]);
            if ($expected !== null) {
                // A concurrent delete must either finish first or wait until the foreign key is installed.
                if ($choice !== null && (!in_array($choice, array_column($items, 'id'), true)
                    || !$db->fetchOne('SELECT 1 FROM public.core_visual_context WHERE id = ? FOR SHARE', [$choice]))) {
                    throw new \DomainException();
                }
                // Deleting the previous pin can clear it without advancing the revision.
                if ($db->fetchAssociative(
                    'SELECT capture_row::text, revision FROM public.core_player_portrait WHERE playthrough_id = ? FOR UPDATE',
                    [$scope]
                ) !== $pin) {
                    throw new \DomainException();
                }
                $db->executeStatement(<<<'SQL'
                    INSERT INTO public.core_player_portrait (playthrough_id, capture_row, revision) VALUES (?, ?, ?)
                    ON CONFLICT (playthrough_id) DO UPDATE SET capture_row = EXCLUDED.capture_row, revision = EXCLUDED.revision
                    SQL, [$scope, $choice, ++$revision]);
                $current = $choice;
                // Rebuild the bounded list even on clear, when an old pin may drop out of the first 100.
                $items = $db->fetchAllAssociative($gallerySql, [$scope, $current]);
                // READ COMMITTED takes a fresh snapshot here, after every lock wait, including the upsert.
                if ($this->portraitLoad(false) !== $load
                    || ($current !== null && ($items[0]['id'] ?? null) !== $current)) {
                    throw new \DomainException();
                }
            } elseif ($this->portraitLoad(false) !== $load) {
                return null;
            }
            return ['playthrough' => $scope, 'scope' => self::portraitScope($load),
                'revision' => $token($current, $revision), 'selected' => $current, 'items' => $items];
        });
    }

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractVisualContext
    {
        return $this->fresh()->find(AbstractVisualContext::class, $id);
    }

    /** Columns of core_visual_context that complete() may set. */
    private const COMPLETE_COLUMNS = ['description', 'provider', 'model', 'image_sha256', 'media_id'];

    /**
     * Inserts one capture row (null stores NULL) and returns its id, or 0 when the capture id already exists. $values holds the
     * columns capture_id, session_id, request_id, turn_id, generation, runtime_variant, interaction_mode, actor_identity_id,
     * media_id, request_sha256, response_payload and metadata (JSON text), subject_type, subject_key, subject_name, plugin,
     * baseid, refid, cell_id, worldspace_id, location_name, worldspace_name, image_path, image_sha256, description, perspective,
     * provider, model, and the booleans locked, active, user_edited.
     *
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        $columns = ['capture_id', 'session_id', 'request_id', 'turn_id', 'generation', 'runtime_variant', 'interaction_mode',
            'actor_identity_id', 'media_id', 'request_sha256', 'response_payload', 'subject_type', 'subject_key', 'subject_name',
            'plugin', 'baseid', 'refid', 'cell_id', 'worldspace_id', 'location_name', 'worldspace_name', 'image_path',
            'image_sha256', 'description', 'perspective', 'provider', 'model', 'metadata', 'locked', 'active', 'user_edited'];
        $placeholders = [];
        $parameters = [];
        foreach ($columns as $column) {
            $value = $values[$column] ?? null;
            if (in_array($column, ['response_payload', 'metadata'], true)) {
                $placeholders[] = 'CAST(? AS jsonb)';
            } elseif (in_array($column, ['locked', 'active', 'user_edited'], true)) {
                $placeholders[] = 'CAST(? AS boolean)';
                $value = $value ? 'true' : 'false';
            } else {
                $placeholders[] = '?';
            }
            $parameters[] = $value;
        }
        $insert = 'INSERT INTO public.core_visual_context ('.implode(', ', $columns).') ';
        $source = 'VALUES ('.implode(', ', $placeholders).')';
        if (($values['perspective'] ?? '') === 'isolated') {
            // Consume the active receipt and create its only durable claim in the same statement.
            $insert = <<<'SQL'
                WITH receipt AS (
                    UPDATE public.core_portrait_upload
                    SET active = FALSE
                    WHERE session_id = ? AND generation = ? AND capture_id = ? AND media_id = ?
                      AND active = TRUE AND expires_at > clock_timestamp()
                    RETURNING 1
                )
                SQL . ' ' . $insert;
            array_unshift($parameters, $values['session_id'], $values['generation'], $values['capture_id'], $values['media_id']);
            $source = 'SELECT '.implode(', ', $placeholders).' FROM receipt';
        }
        $id = $this->connection()->fetchOne($insert.$source.' ON CONFLICT (capture_id) DO NOTHING RETURNING id', $parameters);

        return $id === false ? 0 : (int) $id;
    }

    /** The full row of one capture (active ones only when asked), or null. @return array<string, mixed>|null */
    public function findByCapture(string $captureId, bool $activeOnly = false): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT * FROM public.core_visual_context WHERE capture_id = ?'.($activeOnly ? ' AND active = TRUE' : '').' LIMIT 1',
            [$captureId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Sets the named text columns (description, provider, model, image_sha256, media_id; an empty media_id stores NULL) and, when
     * $responsePayloadJson is given, the response payload; stamps updated_at. False when nothing is set or the statement fails.
     *
     * @param array<string, string> $texts
     */
    public function complete(int $id, array $texts, ?string $responsePayloadJson = null): bool
    {
        $assignments = [];
        $parameters = [];
        foreach (self::COMPLETE_COLUMNS as $column) {
            if (array_key_exists($column, $texts)) {
                $assignments[] = $column.' = ?';
                $parameters[] = $texts[$column] === '' && $column === 'media_id' ? null : $texts[$column];
            }
        }
        if ($responsePayloadJson !== null) {
            $assignments[] = 'response_payload = CAST(? AS jsonb)';
            $parameters[] = $responsePayloadJson;
        }
        if ($assignments === []) {
            return false;
        }
        $parameters[] = $id;
        try {
            $this->connection()->executeStatement(
                'UPDATE public.core_visual_context SET '.implode(', ', $assignments).', updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                $parameters
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return false;
        }

        return true;
    }

    /** Gallery rows: locked first, newest first; excludes kept-portrait replay tombstones. @return list<array<string, mixed>> */
    public function listRecent(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT * FROM public.core_visual_context
             WHERE COALESCE(response_payload->'extra'->>'code', '') <> 'portrait_kept'
             ORDER BY locked DESC, captured_at DESC LIMIT ".max(1, $limit)
        );
    }

    /** Background place captures described in this game session, or in the last real hour when $sessionId is null. */
    public function countBackgroundDescriptions(?string $sessionId): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_visual_context WHERE metadata->>'interaction_mode' IN ('place_describe', 'npc_describe')
                AND (description <> '' OR provider <> '')
                AND " . ($sessionId === null ? "captured_at > now() - INTERVAL '1 hour'" : 'session_id = ?'),
            $sessionId === null ? [] : [$sessionId]
        );
    }

    /** NPC view pictures described in the last real hour. */
    public function countViewDescriptions(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_visual_context WHERE metadata->>'interaction_mode' = 'npc_view'
                AND (description <> '' OR provider <> '') AND captured_at > now() - INTERVAL '1 hour'"
        );
    }

    /** Disk space of every picture a capture refers to, each counted once. */
    public function pictureBytes(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COALESCE(SUM(m.byte_length), 0) FROM public.core_media_object m
              WHERE EXISTS (SELECT 1 FROM public.core_visual_context v WHERE v.media_id = m.media_id)'
        );
    }

    /** Detaches a capture from its picture, unless it is the chosen player portrait or an automatic player portrait; true when it was detached. */
    public function clearMedia(int $id): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_visual_context SET media_id = NULL WHERE id = ? AND media_id IS NOT NULL
                AND COALESCE(metadata->>'interaction_mode', '') <> 'player_portrait'
                AND NOT EXISTS (SELECT 1 FROM public.core_player_portrait p WHERE p.capture_row = core_visual_context.id)",
            [$id]
        ) > 0;
    }

    /** Every playthrough's pinned capture row and media_id from core_player_portrait. @return array<string, array{capture_row: ?string, media_id: ?string}> */
    public function allPlayerPortraitPins(): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT p.playthrough_id, p.capture_row::text AS capture_row, v.media_id
            FROM public.core_player_portrait p
            LEFT JOIN public.core_visual_context v ON v.id = p.capture_row
            SQL);
        $out = [];
        foreach ($rows as $row) {
            $pt = (string) ($row['playthrough_id'] ?? '');
            if ($pt === '') {
                continue;
            }
            $out[$pt] = [
                'capture_row' => is_string($row['capture_row'] ?? null) ? $row['capture_row'] : null,
                'media_id' => is_string($row['media_id'] ?? null) ? $row['media_id'] : null,
            ];
        }

        return $out;
    }

    /** Updates core_player_portrait for one playthrough (null clears the capture pin). */
    public function setPlayerPortraitPin(string $playthroughId, ?string $captureRow): void
    {
        $db = $this->connection();
        $this->inTransaction(static function () use ($db, $playthroughId, $captureRow): void {
            if ($captureRow !== null) {
                $exists = $db->fetchOne('SELECT 1 FROM public.core_visual_context WHERE id = ? FOR SHARE', [$captureRow]);
                if ($exists === false) {
                    throw new \InvalidArgumentException('No such capture.');
                }
            }
            $current = $db->fetchAssociative(
                'SELECT revision FROM public.core_player_portrait WHERE playthrough_id = ? FOR UPDATE',
                [$playthroughId]
            );
            $rev = (int) ($current['revision'] ?? 0) + 1;
            $db->executeStatement(<<<'SQL'
                INSERT INTO public.core_player_portrait (playthrough_id, capture_row, revision) VALUES (?, ?, ?)
                ON CONFLICT (playthrough_id) DO UPDATE SET capture_row = EXCLUDED.capture_row, revision = EXCLUDED.revision
                SQL, [$playthroughId, $captureRow, $rev]);
        });
    }

    /** The metadata JSON text of one row, or null. */
    public function metadataJson(int $id): ?string
    {
        $value = $this->connection()->fetchOne('SELECT metadata FROM public.core_visual_context WHERE id = ?', [$id]);

        return $value === false || $value === null ? null : (string) $value;
    }

    /** The stored image path of one row, or null. */
    public function imagePath(int $id): ?string
    {
        $value = $this->connection()->fetchOne('SELECT image_path FROM public.core_visual_context WHERE id = ?', [$id]);

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Applies a gallery edit: a description (which also marks the row user-edited) and/or the locked and active flags (null
     * leaves a flag alone). False when there is nothing to set or the statement fails.
     */
    public function edit(int $id, ?string $description, ?bool $locked, ?bool $active): bool
    {
        $assignments = [];
        $parameters = [];
        if ($description !== null) {
            $assignments[] = 'description = ?';
            $parameters[] = $description;
            $assignments[] = 'user_edited = TRUE';
        }
        foreach (['locked' => $locked, 'active' => $active] as $column => $flag) {
            if ($flag !== null) {
                $assignments[] = $column.' = CAST(? AS boolean)';
                $parameters[] = $flag ? 'true' : 'false';
            }
        }
        if ($assignments === []) {
            return false;
        }
        $parameters[] = $id;
        try {
            $this->connection()->executeStatement(
                'UPDATE public.core_visual_context SET '.implode(', ', $assignments).', updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                $parameters
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return false;
        }

        return true;
    }

    /** Deletes one row; false when the statement fails. */
    public function delete(int $id): bool
    {
        try {
            $this->connection()->executeStatement('DELETE FROM public.core_visual_context WHERE id = ?', [$id]);
        } catch (\Doctrine\DBAL\Exception $error) {
            return false;
        }

        return true;
    }

    /**
     * Up to three active, described rows for a prompt about the current place (the cell, else location and worldspace), locked ones
     * or captured within the last $ttlMinutes; locked, then user-edited, then newest first. What one NPC saw (npc_view) is not among them.
     *
     * @return list<array<string, mixed>>
     */
    public function forPrompt(string $cellId, string $location, string $worldspace, int $ttlMinutes): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT subject_name, description, locked, user_edited, captured_at FROM public.core_visual_context
             WHERE active = TRUE AND BTRIM(description) <> '' AND metadata->>'interaction_mode' IS DISTINCT FROM 'npc_view'
               AND ((?::text <> '' AND LOWER(cell_id) = ?::text)
                    OR ((?::text = '' OR BTRIM(cell_id) = '')
                        AND (?::text = '' OR LOWER(location_name) = LOWER(?::text))
                        AND (?::text = '' OR LOWER(worldspace_name) = LOWER(?::text))))
               AND (locked = TRUE OR captured_at >= CURRENT_TIMESTAMP - (? * INTERVAL '1 minute'))
             ORDER BY locked DESC, user_edited DESC, captured_at DESC LIMIT 3",
            [$cellId, $cellId, $cellId, $location, $location, $worldspace, $worldspace, max(1, $ttlMinutes)]
        );
    }

    /** The request hash of one capture row, locked FOR UPDATE until the caller's open transaction ends; null when the row does not match. */
    public function lockClaim(int $id, string $captureId, string $sessionId): ?string
    {
        $value = $this->connection()->fetchOne(
            'SELECT request_sha256 FROM public.core_visual_context WHERE id = ? AND capture_id = ? AND session_id = ? FOR UPDATE',
            [$id, $captureId, $sessionId]
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /** The accepted result hash and request hash of a capture whose result is already recorded; null when none. @return array<string, mixed>|null */
    public function acceptedResult(string $captureId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT v.result_sha256,e.request_sha256 FROM public.core_visual_result v
                JOIN public.core_request_execution e USING(session_id,request_id) WHERE v.capture_id = ?',
            [$captureId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Publishes an accepted visual result in one statement: its context event, history row and result row. True when the statement
     * ran; false when it failed.
     */
    public function publishResult(string $sessionId, int $generation, int $sequence, string $requestId, string $playthroughId, int $gamets, int $now, string $captureId, int $actorIdentityId, string $resultJson, string $resultSha256): bool
    {
        try {
            $this->connection()->fetchAllAssociative(
                "WITH publication AS (
                    INSERT INTO public.core_context_event(type,data,sess,gamets,localts,ts,people,location,party,delivery_state,
                        synth_session_id,synth_generation,synth_context_sequence,synth_request_id)
                    VALUES('visual_result','Accepted native image description',?,?,?,?,'','','','derived',
                        ?,?,?,?) RETURNING *
                    ), history AS (
                        INSERT INTO public.core_history_event(session_id,generation,context_sequence,request_id,playthrough_id,eventlog_rowid,event_payload)
                        SELECT ?,?,?,?,?,rowid,to_jsonb(publication) FROM publication RETURNING id
                    ) INSERT INTO public.core_visual_result(history_event_id,capture_id,session_id,generation,context_sequence,request_id,
                        actor_identity_id,result_payload,result_sha256)
                    SELECT id,?,?,?,?,?,?,CAST(? AS jsonb),? FROM history",
                [$playthroughId, $gamets, $now, $now, $sessionId, $generation, $sequence, $requestId,
                    $sessionId, $generation, $sequence, $requestId, $playthroughId,
                    $captureId, $sessionId, $generation, $sequence, $requestId, $actorIdentityId, $resultJson, $resultSha256]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return false;
        }

        return true;
    }

    /**
     * Up to three active frozen results matching the location or worldspace (case-insensitive; an empty one matches anything) that
     * are locked or captured within $ttlMinutes, over the reader's saved-history CTE (ending in `native_visual_results` after
     * $visibleCte); jsonb `?` operators in the fragment are rewritten first.
     *
     * @return list<array<string, mixed>>
     */
    public function savedHistory(string $visibleCte, string $location, string $worldspace, int $ttlMinutes): array
    {
        return $this->connection()->fetchAllAssociative(JsonbOperatorSql::plain($visibleCte)." SELECT subject_name,description,locked,user_edited,captured_at
            FROM native_visual_results WHERE active=TRUE
                AND (CAST(? AS text)='' OR lower(result_payload->'world'->>'location')=lower(CAST(? AS text)))
                AND (CAST(? AS text)='' OR lower(result_payload->'world'->>'worldspace')=lower(CAST(? AS text)))
                AND (locked=TRUE OR captured_at>=CURRENT_TIMESTAMP-(? * INTERVAL '1 minute'))
            ORDER BY locked DESC,user_edited DESC,history_event_id DESC LIMIT 3",
            [$location, $location, $worldspace, $worldspace, $ttlMinutes]
        );
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractVisualContext> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractVisualContext::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }
}
