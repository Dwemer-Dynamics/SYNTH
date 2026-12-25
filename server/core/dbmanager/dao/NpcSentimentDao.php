<?php

/**
 * Reads and appends sentiment snapshots (public.core_npc_sentiment_snapshot) and provides
 * sentiment-specific read queries across SYNTH's context events, diaries, runtime sessions and NPCs.
 *
 * Snapshots are append-only: each worker pass inserts a row and prunes older snapshots beyond KEEP (50) per pair.
 * Cursor foreign keys cascade on delete so save rewinds automatically remove snapshots built on discarded rows.
 * Phase 1 learns NPC -> player pairs (target_npc_id null). NPC -> NPC pairs (target_kind = 'npc') hold the seeded
 * start rows written by SentimentSeeds from bio seeds; NPC -> player reads and writes always filter by target_kind.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

final class NpcSentimentDao
{
    use UsesEntityManager;

    public const TARGET_PLAYER = 'player';
    public const TARGET_NPC = 'npc';

    /** Snapshots retained per directed pair. */
    public const KEEP = 50;

    private const COLUMNS = 'id, playthrough_id, source_npc_id, target_kind, target_npc_id, cursor_gamets, '
        . 'cursor_gametm, cursor_event_id, cursor_diary_id, state, vector, labels, evaluations, created_at';

    /**
     * Returns the newest snapshot of a directed pair, or null.
     *
     * @return array<string, mixed>|null
     */
    public function latest(string $playthroughId, int $sourceNpcId, ?int $targetNpcId = null): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM public.core_npc_sentiment_snapshot '
            . 'WHERE playthrough_id = :playthrough AND source_npc_id = :source AND target_kind = :kind '
            . 'AND target_npc_id IS NOT DISTINCT FROM CAST(:target AS integer) '
            . 'ORDER BY id DESC LIMIT 1',
            self::pair($playthroughId, $sourceNpcId, $targetNpcId)
        );

        return $row === false ? null : self::decode($row);
    }

    /**
     * Returns up to $limit snapshots of a directed pair, newest first, omitting internal engine state.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $playthroughId, int $sourceNpcId, ?int $targetNpcId, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' FROM public.core_npc_sentiment_snapshot '
            . 'WHERE playthrough_id = :playthrough AND source_npc_id = :source AND target_kind = :kind '
            . 'AND target_npc_id IS NOT DISTINCT FROM CAST(:target AS integer) '
            . 'ORDER BY id DESC LIMIT ' . max(1, min(self::KEEP, $limit)),
            self::pair($playthroughId, $sourceNpcId, $targetNpcId)
        );

        return array_map(static function (array $row): array {
            $decoded = self::decode($row);
            unset($decoded['state']);

            return $decoded;
        }, $rows);
    }

    /**
     * Returns the NPC IDs that have at least one sentiment snapshot toward the player in $playthroughId.
     *
     * @return list<int>
     */
    public function sourcesTowardPlayer(string $playthroughId): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT DISTINCT source_npc_id FROM public.core_npc_sentiment_snapshot '
            . 'WHERE playthrough_id = ? AND target_kind = ? ORDER BY source_npc_id ASC',
            [$playthroughId, self::TARGET_PLAYER]
        ));
    }

    /**
     * Returns the newest snapshot of each pair from an NPC toward other NPCs, with the target's name, by target ID.
     *
     * @return list<array<string, mixed>>
     */
    public function latestTowardNpcs(string $playthroughId, int $sourceNpcId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (s.target_npc_id) s.' . str_replace(', ', ', s.', self::COLUMNS) . ', n.npc_name AS target_name '
            . 'FROM public.core_npc_sentiment_snapshot s JOIN public.core_npc n ON n.id = s.target_npc_id '
            . 'WHERE s.playthrough_id = ? AND s.source_npc_id = ? AND s.target_kind = ? '
            . 'ORDER BY s.target_npc_id, s.id DESC',
            [$playthroughId, $sourceNpcId, self::TARGET_NPC]
        );

        return array_map(
            static fn (array $row): array => self::decode($row) + ['target_name' => (string) $row['target_name']],
            $rows
        );
    }

    /**
     * Removes every snapshot of one NPC -> NPC pair; returns how many rows were removed.
     */
    public function deleteTowardNpc(string $playthroughId, int $sourceNpcId, int $targetNpcId): int
    {
        return (int) $this->connection()->executeStatement(
            'DELETE FROM public.core_npc_sentiment_snapshot WHERE playthrough_id = :playthrough AND source_npc_id = :source '
            . 'AND target_kind = :kind AND target_npc_id = :target',
            self::pair($playthroughId, $sourceNpcId, $targetNpcId)
        );
    }

    /**
     * Returns an NPC's stored sentiment seed (core_npc.sentiments) and name, or null when the NPC is missing.
     *
     * @return array{name: string, seed: mixed}|null
     */
    public function findSeed(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT npc_name, sentiments FROM public.core_npc WHERE id = ?',
            [$npcId]
        );

        return $row === false ? null : ['name' => (string) $row['npc_name'], 'seed' => $row['sentiments']];
    }

    /**
     * Returns the NPC IDs whose sentiment seed names a target, compared without case.
     * When $playthroughId is given, excludes NPCs scoped/bound to a different playthrough.
     *
     * @return list<int>
     */
    public function findSeedSourcesNaming(string $name, ?string $playthroughId = null): array
    {
        if ($playthroughId === null) {
            return array_map('intval', $this->connection()->fetchFirstColumn(
                "SELECT id FROM public.core_npc WHERE npc_name <> 'The Narrator' "
                . "AND jsonb_typeof(sentiments->'targets') = 'object' "
                . "AND EXISTS (SELECT 1 FROM jsonb_object_keys(CASE WHEN jsonb_typeof(sentiments->'targets') = 'object' THEN sentiments->'targets' ELSE '{}'::jsonb END) AS target(name) WHERE lower(target.name) = lower(?)) "
                . 'ORDER BY id',
                [$name]
            ));
        }

        return array_map('intval', $this->connection()->fetchFirstColumn(
            "SELECT n.id FROM public.core_npc n "
            . 'LEFT JOIN public.core_actor_identity a ON a.id = n.actor_identity_id '
            . "WHERE n.npc_name <> 'The Narrator' "
            . 'AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = ?) '
            . 'AND (n.actor_identity_id IS NULL OR a.playthrough_id = ?) '
            . "AND jsonb_typeof(n.sentiments->'targets') = 'object' "
            . "AND EXISTS (SELECT 1 FROM jsonb_object_keys(CASE WHEN jsonb_typeof(n.sentiments->'targets') = 'object' THEN n.sentiments->'targets' ELSE '{}'::jsonb END) AS target(name) WHERE lower(target.name) = lower(?)) "
            . 'ORDER BY n.id',
            [$playthroughId, $playthroughId, $name]
        ));
    }

    /**
     * Returns the NPC IDs by canonical name, compared without case: lower-case name => IDs.
     * When $playthroughId is given, excludes NPCs scoped/bound to a different playthrough.
     *
     * @param list<string> $names
     * @return array<string, list<int>>
     */
    public function findCharactersNamed(array $names, ?string $playthroughId = null): array
    {
        if ($names === []) {
            return [];
        }
        $lowered = array_values(array_unique(array_map('mb_strtolower', $names)));
        if ($playthroughId === null) {
            $rows = $this->connection()->fetchAllAssociative(
                "SELECT id, lower(npc_name) AS name FROM public.core_npc WHERE npc_name <> 'The Narrator' AND lower(npc_name) IN (?) ORDER BY id",
                [$lowered],
                [ArrayParameterType::STRING]
            );
        } else {
            $rows = $this->connection()->fetchAllAssociative(
                'SELECT n.id, lower(n.npc_name) AS name FROM public.core_npc n '
                . 'LEFT JOIN public.core_actor_identity a ON a.id = n.actor_identity_id '
                . "WHERE n.npc_name <> 'The Narrator' "
                . 'AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = ?) '
                . 'AND (n.actor_identity_id IS NULL OR a.playthrough_id = ?) '
                . 'AND lower(n.npc_name) IN (?) ORDER BY n.id',
                [$playthroughId, $playthroughId, $lowered],
                [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING]
            );
        }
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['name']][] = (int) $row['id'];
        }

        return $found;
    }

    /**
     * Appends one snapshot and prunes older snapshots of the pair beyond KEEP, in one transaction.
     *
     * @param array<string, mixed> $snapshot
     */
    public function append(array $snapshot): int
    {
        return (int) $this->runAtomic(fn (): int => $this->appendInTransaction($snapshot));
    }

    /**
     * Deletes every snapshot of the pair and inserts $snapshot as the sole row, in one transaction.
     *
     * @param array<string, mixed> $snapshot
     */
    public function replace(array $snapshot): int
    {
        return (int) $this->runAtomic(fn (): int => $this->replaceInTransaction($snapshot));
    }

    /**
     * Internal replace helper for callers already inside an open transaction (such as NpcSentimentRecalculationDao::finish).
     *
     * @param array<string, mixed> $snapshot
     */
    public function replaceInTransaction(array $snapshot): int
    {
        $pair = self::pair($snapshot['playthrough_id'], (int) $snapshot['source_npc_id'], $snapshot['target_npc_id'] ?? null);
        $this->connection()->executeStatement(
            'DELETE FROM public.core_npc_sentiment_snapshot '
            . 'WHERE playthrough_id = :playthrough AND source_npc_id = :source AND target_kind = :kind '
            . 'AND target_npc_id IS NOT DISTINCT FROM CAST(:target AS integer)',
            $pair
        );

        return $this->appendInTransaction($snapshot);
    }

    /**
     * Internal append helper for callers already inside an open transaction.
     *
     * @param array<string, mixed> $snapshot
     */
    private function appendInTransaction(array $snapshot): int
    {
        if (($snapshot['cursor_event_id'] ?? null) === null && ($snapshot['cursor_diary_id'] ?? null) === null) {
            throw new InvalidArgumentException('A sentiment snapshot requires a cursor event or diary ID.');
        }
        $target = $snapshot['target_npc_id'] ?? null;
        $pair = self::pair($snapshot['playthrough_id'], (int) $snapshot['source_npc_id'], $target === null ? null : (int) $target);
        $json = static fn (array $value, bool $object): string => json_encode(
            $object ? (object) $value : array_values($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $db = $this->connection();
        $id = (int) $db->fetchOne(
            'INSERT INTO public.core_npc_sentiment_snapshot '
            . '(playthrough_id, source_npc_id, target_kind, target_npc_id, cursor_gamets, cursor_gametm, '
            . 'cursor_event_id, cursor_diary_id, state, vector, labels, evaluations) '
            . 'VALUES (:playthrough, :source, :kind, :target, CAST(:gamets AS bigint), CAST(:gametm AS bigint), '
            . 'CAST(:event AS bigint), CAST(:diary AS bigint), '
            . 'CAST(:state AS jsonb), CAST(:vector AS jsonb), CAST(:labels AS jsonb), :evaluations) RETURNING id',
            $pair + [
                'gamets' => (int) $snapshot['cursor_gamets'],
                'gametm' => (int) ($snapshot['cursor_gametm'] ?? 0),
                'event' => $snapshot['cursor_event_id'] ?? null,
                'diary' => $snapshot['cursor_diary_id'] ?? null,
                'state' => $json($snapshot['state'], true),
                'vector' => $json($snapshot['vector'], true),
                'labels' => $json($snapshot['labels'], false),
                'evaluations' => (int) ($snapshot['evaluations'] ?? 0),
            ],
            ['target' => $pair['target'] === null ? ParameterType::NULL : ParameterType::INTEGER]
        );
        $db->executeStatement(
            'DELETE FROM public.core_npc_sentiment_snapshot '
            . 'WHERE playthrough_id = :playthrough AND source_npc_id = :source AND target_kind = :kind '
            . 'AND target_npc_id IS NOT DISTINCT FROM CAST(:target AS integer) AND id NOT IN ('
            . 'SELECT id FROM public.core_npc_sentiment_snapshot '
            . 'WHERE playthrough_id = :playthrough AND source_npc_id = :source AND target_kind = :kind '
            . 'AND target_npc_id IS NOT DISTINCT FROM CAST(:target AS integer) '
            . 'ORDER BY id DESC LIMIT ' . self::KEEP . ')',
            $pair
        );

        return $id;
    }

    /**
     * Returns the active playthrough ID, or null when no playthrough has been recorded.
     */
    public function activePlaythroughId(): ?string
    {
        $db = $this->connection();
        $id = $db->fetchOne(
            "SELECT playthrough_id FROM public.core_runtime_session
              WHERE playthrough_id <> '' AND playthrough_id <> 'unknown' AND playthrough_id NOT LIKE 'unbound:%'
              ORDER BY (state = 'active') DESC, updated_at DESC, created_at DESC LIMIT 1"
        );
        if (is_string($id) && $id !== '') {
            return $id;
        }
        $fallback = $db->fetchOne(
            "SELECT NULLIF(btrim(context_metadata->>'playthrough_id'), '') AS pt
               FROM public.core_context_event
              WHERE COALESCE(context_metadata->>'playthrough_id', '') <> ''
              ORDER BY rowid DESC LIMIT 1"
        );

        return is_string($fallback) && $fallback !== '' ? $fallback : null;
    }

    /**
     * Checks whether a playthrough ID exists in runtime sessions, actor identities, snapshots, or context events.
     */
    public function playthroughExists(string $playthroughId): bool
    {
        $db = $this->connection();
        $sql = <<<'SQL'
            SELECT 1 WHERE EXISTS (SELECT 1 FROM public.core_runtime_session WHERE playthrough_id = :pt)
               OR EXISTS (SELECT 1 FROM public.core_actor_identity WHERE playthrough_id = :pt)
               OR EXISTS (SELECT 1 FROM public.core_npc_sentiment_snapshot WHERE playthrough_id = :pt)
               OR EXISTS (SELECT 1 FROM public.core_context_event WHERE context_metadata->>'playthrough_id' = :pt)
            SQL;

        return $db->fetchOne($sql, ['pt' => $playthroughId]) !== false;
    }

    /**
     * Returns the player character's name as reported by the game for $playthroughId, or '' when unknown.
     */
    public function playerCharacterName(string $playthroughId): string
    {
        $db = $this->connection();
        $name = $db->fetchOne(
            "SELECT NULLIF(btrim(c.context_payload#>>'{player,display_name}'), '')
               FROM public.core_runtime_context c
              WHERE c.playthrough_id = ?
              ORDER BY c.received_at DESC, c.snapshot_sequence DESC LIMIT 1",
            [$playthroughId]
        );
        if (is_string($name) && $name !== '') {
            return $name;
        }
        $identityName = $db->fetchOne(
            "SELECT NULLIF(btrim(display_name), '')
               FROM public.core_actor_identity
              WHERE playthrough_id = ? AND (COALESCE(metadata->>'player', '') IN ('true', '1') OR upper(full_form_id) IN ('0X00000014', '00000014'))
              ORDER BY last_seen_at DESC, id DESC LIMIT 1",
            [$playthroughId]
        );

        return is_string($identityName) ? $identityName : '';
    }

    /**
     * Reads one NPC row joined with its profile metadata by core_npc.id, or null.
     *
     * @return array{id: int, npc_name: string, actor_identity_id: ?int, profile_id: ?int, metadata: array<string, mixed>, extended_data: array<string, mixed>, profile_metadata: array<string, mixed>}|null
     */
    public function findNpc(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT n.id, n.npc_name, n.actor_identity_id, n.profile_id, n.metadata, n.extended_data, p.metadata AS profile_metadata '
            . 'FROM public.core_npc n LEFT JOIN public.core_profiles p ON p.id = n.profile_id WHERE n.id = ?',
            [$npcId]
        );

        return $row === false ? null : self::decodeNpcRow($row);
    }

    /**
     * Resolves an NPC for a playthrough from either an actor_identity_id in that playthrough or a core_npc.id.
     *
     * @return array{id: int, npc_name: string, actor_identity_id: ?int, profile_id: ?int, metadata: array<string, mixed>, extended_data: array<string, mixed>, profile_metadata: array<string, mixed>}|null
     */
    public function resolveNpcForPlaythrough(string $playthroughId, int $id): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT n.id, n.npc_name, n.actor_identity_id, n.profile_id, n.metadata, n.extended_data, p.metadata AS profile_metadata '
            . 'FROM public.core_npc n '
            . 'JOIN public.core_actor_identity a ON a.id = n.actor_identity_id '
            . 'LEFT JOIN public.core_profiles p ON p.id = n.profile_id '
            . 'WHERE n.actor_identity_id = ? AND a.playthrough_id = ? LIMIT 1',
            [$id, $playthroughId]
        );
        if ($row !== false) {
            return self::decodeNpcRow($row);
        }

        return $this->findNpc($id);
    }

    /**
     * Finds NPCs by exact case-insensitive name first, else case-insensitive substring match.
     *
     * @return list<array{id: int, npc_name: string, actor_identity_id: ?int, profile_id: ?int, metadata: array<string, mixed>, extended_data: array<string, mixed>, profile_metadata: array<string, mixed>}>
     */
    public function findNpcsByName(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }
        $db = $this->connection();
        $exact = $db->fetchAllAssociative(
            'SELECT n.id, n.npc_name, n.actor_identity_id, n.profile_id, n.metadata, n.extended_data, p.metadata AS profile_metadata '
            . 'FROM public.core_npc n LEFT JOIN public.core_profiles p ON p.id = n.profile_id '
            . 'WHERE lower(n.npc_name) = lower(?) ORDER BY n.id ASC LIMIT 25',
            [$name]
        );
        if ($exact !== []) {
            return array_map(self::decodeNpcRow(...), $exact);
        }
        $partial = $db->fetchAllAssociative(
            'SELECT n.id, n.npc_name, n.actor_identity_id, n.profile_id, n.metadata, n.extended_data, p.metadata AS profile_metadata '
            . 'FROM public.core_npc n LEFT JOIN public.core_profiles p ON p.id = n.profile_id '
            . 'WHERE n.npc_name ILIKE ? ORDER BY n.id ASC LIMIT 25',
            ['%' . $name . '%']
        );

        return array_map(self::decodeNpcRow(...), $partial);
    }

    /**
     * Resolves an NPC ID from either a core_npc.id or a core_actor_identity.id.
     */
    public function resolveNpcIdByActorOrId(int $actorOrNpcId): ?int
    {
        if ($actorOrNpcId < 1) {
            return null;
        }
        $db = $this->connection();
        $byActor = $db->fetchOne('SELECT id FROM public.core_npc WHERE actor_identity_id = ? LIMIT 1', [$actorOrNpcId]);
        if ($byActor !== false) {
            return (int) $byActor;
        }
        $byId = $db->fetchOne('SELECT id FROM public.core_npc WHERE id = ? LIMIT 1', [$actorOrNpcId]);

        return $byId === false ? null : (int) $byId;
    }

    /**
     * Returns NPC IDs that have interacted with the player in recent context events or diaries of $playthroughId.
     *
     * @return list<int>
     */
    public function findPlayerConversationPartners(string $playthroughId, int $scanLimit = 3000): array
    {
        $db = $this->connection();
        $scanLimit = max(1, min(50000, $scanLimit));
        $sql = <<<'SQL'
            WITH scoped_events AS (
                SELECT e.rowid, e.people, e.context_metadata
                  FROM public.core_context_event e
                  LEFT JOIN public.core_runtime_session rs ON rs.session_id = e.synth_session_id
                 WHERE COALESCE(e.delivery_state, 'emitted') NOT IN ('pending', 'aborted', 'cancelled')
                   AND (
                       rs.playthrough_id = :pt
                       OR e.context_metadata->>'playthrough_id' = :pt
                       OR EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.eventlog_rowid = e.rowid AND h.playthrough_id = :pt)
                   )
                 ORDER BY e.gamets DESC, e.rowid DESC
                 LIMIT :limit
            ),
            meta_ids AS (
                SELECT (elem->>'npc_id')::integer AS npc_id
                  FROM scoped_events se,
                       LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(se.context_metadata->'characters_present') = 'array'
                           THEN se.context_metadata->'characters_present' ELSE '[]'::jsonb END) elem
                 WHERE (elem->>'npc_id') ~ '^[1-9][0-9]*$'
                UNION
                SELECT (elem->>'character_id')::integer AS npc_id
                  FROM scoped_events se,
                       LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(se.context_metadata->'characters_present') = 'array'
                           THEN se.context_metadata->'characters_present' ELSE '[]'::jsonb END) elem
                 WHERE (elem->>'character_id') ~ '^[1-9][0-9]*$'
                UNION
                SELECT (se.context_metadata->>'source_npc_id')::integer AS npc_id
                  FROM scoped_events se
                 WHERE (se.context_metadata->>'source_npc_id') ~ '^[1-9][0-9]*$'
                UNION
                SELECT n.id AS npc_id
                  FROM scoped_events se
                  JOIN public.core_npc n ON n.npc_name <> 'The Narrator'
                   AND se.people IS NOT NULL
                   AND position('|' || lower(n.npc_name) || '|' IN '|' || lower(trim(BOTH '|' FROM se.people)) || '|') > 0
                UNION
                SELECT n.id AS npc_id
                  FROM public.core_diary_result dr
                  JOIN public.core_history_event h ON h.id = dr.history_event_id AND h.playthrough_id = :pt
                  JOIN public.core_diary_input di ON di.id = dr.input_id
                  JOIN public.core_npc n ON n.actor_identity_id = di.actor_identity_id
                 WHERE n.npc_name <> 'The Narrator'
            )
            SELECT DISTINCT n.id
              FROM meta_ids m
              JOIN public.core_npc n ON n.id = m.npc_id
             WHERE n.npc_name <> 'The Narrator'
             ORDER BY n.id ASC
            SQL;

        return array_map('intval', $db->fetchFirstColumn(
            $sql,
            ['pt' => $playthroughId, 'limit' => $scanLimit],
            ['limit' => ParameterType::INTEGER]
        ));
    }

    /**
     * Returns ordered context events after ($afterGamets, $afterGametm, $afterId) for $npcId in $playthroughId.
     *
     * @return list<array<string, mixed>>
     */
    public function findSentimentSources(
        string $playthroughId,
        int $npcId,
        int $afterGamets,
        int $afterGametm,
        int $afterId,
        int $limit
    ): array {
        $npc = $this->findNpc($npcId);
        if ($npc === null) {
            return [];
        }
        $npcName = $npc['npc_name'];
        $actorIdentityId = $npc['actor_identity_id'] ?? 0;
        $limit = max(1, min(2000, $limit));
        $sql = <<<'SQL'
            SELECT e.rowid AS id,
                   COALESCE(NULLIF(btrim(e.context_metadata->>'event_type'), ''), COALESCE(e.type, '')) AS event_type,
                   e.gamets,
                   CASE WHEN (e.context_metadata->>'gametm') ~ '^[0-9]+$' THEN (e.context_metadata->>'gametm')::bigint ELSE 0 END AS gametm,
                   COALESCE(NULLIF(btrim(e.context_metadata->>'recorded_at'), ''),
                            to_char(to_timestamp(COALESCE(NULLIF(e.localts, 0), EXTRACT(EPOCH FROM now())::bigint)) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS+00')) AS recorded_at,
                   NULLIF(btrim(e.context_metadata->>'chain_id'), '') AS chain_id,
                   e.context_metadata,
                   e.data,
                   e.people,
                   e.utterance_id,
                   e.synth_request_id
              FROM public.core_context_event e
              LEFT JOIN public.core_runtime_session rs ON rs.session_id = e.synth_session_id
             WHERE COALESCE(e.delivery_state, 'emitted') NOT IN ('pending', 'aborted', 'cancelled')
               AND COALESCE(e.context_metadata->>'sentiment_exclude', '') NOT IN ('true', '1')
               AND (
                   rs.playthrough_id = :pt
                   OR e.context_metadata->>'playthrough_id' = :pt
                   OR EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.eventlog_rowid = e.rowid AND h.playthrough_id = :pt)
               )
               AND COALESCE(NULLIF(btrim(e.context_metadata->>'event_type'), ''), COALESCE(e.type, '')) IN (
                   'dialogue', 'menu_dialogue', 'bgl.conversation', 'bgl.thought', 'npc.action',
                   'chat', 'inputtext', 'inputtext_s', 'rechat', 'world_event'
               )
               AND (
                   e.gamets > :after_gamets
                   OR (e.gamets = :after_gamets AND (
                       (CASE WHEN (e.context_metadata->>'gametm') ~ '^[0-9]+$' THEN (e.context_metadata->>'gametm')::bigint ELSE 0 END) > :after_gametm
                       OR (
                           (CASE WHEN (e.context_metadata->>'gametm') ~ '^[0-9]+$' THEN (e.context_metadata->>'gametm')::bigint ELSE 0 END) = :after_gametm
                           AND e.rowid > :after_id
                       )
                   ))
               )
               AND (
                   (e.context_metadata->>'source_npc_id') = CAST(:npc_id AS text)
                   OR EXISTS (
                       SELECT 1
                         FROM jsonb_array_elements(CASE WHEN jsonb_typeof(e.context_metadata->'characters_present') = 'array'
                             THEN e.context_metadata->'characters_present' ELSE '[]'::jsonb END) elem
                        WHERE (elem->>'npc_id') = CAST(:npc_id AS text)
                           OR (elem->>'character_id') = CAST(:npc_id AS text)
                           OR (:actor_id > 0 AND (elem->>'actor_identity_id') = CAST(:actor_id AS text))
                   )
                   OR (
                       e.people IS NOT NULL
                       AND position('|' || lower(:npc_name) || '|' IN '|' || lower(trim(BOTH '|' FROM e.people)) || '|') > 0
                   )
               )
             ORDER BY e.gamets ASC, gametm ASC, e.rowid ASC
             LIMIT :limit
            SQL;

        $rows = $this->connection()->fetchAllAssociative(
            $sql,
            [
                'pt' => $playthroughId,
                'npc_id' => $npcId,
                'actor_id' => $actorIdentityId,
                'npc_name' => $npcName,
                'after_gamets' => $afterGamets,
                'after_gametm' => $afterGametm,
                'after_id' => $afterId,
                'limit' => $limit,
            ],
            [
                'npc_id' => ParameterType::INTEGER,
                'actor_id' => ParameterType::INTEGER,
                'after_gamets' => ParameterType::INTEGER,
                'after_gametm' => ParameterType::INTEGER,
                'after_id' => ParameterType::INTEGER,
                'limit' => ParameterType::INTEGER,
            ]
        );

        return array_map(static function (array $row): array {
            $meta = is_array($decoded = json_decode((string) ($row['context_metadata'] ?? '{}'), true)) ? $decoded : [];
            $present = is_array($meta['characters_present'] ?? null) ? $meta['characters_present'] : [];
            $payload = is_array($meta['payload'] ?? null) ? $meta['payload'] : (is_array($meta['input_event'] ?? null) ? $meta['input_event'] : []);

            return [
                'id' => (int) $row['id'],
                'event_type' => (string) $row['event_type'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'recorded_at' => (string) $row['recorded_at'],
                'chain_id' => $row['chain_id'] !== null ? (string) $row['chain_id'] : (is_string($row['synth_request_id'] ?? null) && $row['synth_request_id'] !== '' ? (string) $row['synth_request_id'] : null),
                'characters_present' => $present,
                'payload' => $payload,
                'data' => (string) ($row['data'] ?? ''),
                'people' => (string) ($row['people'] ?? ''),
            ];
        }, $rows);
    }

    /**
     * Returns written diary entries from core_diary_result after ($afterGamets, $afterGametm, $afterId) for $npcId.
     *
     * @return list<array{id: int, source: string, gamets: int, gametm: int, text: string}>
     */
    public function findWrittenDiariesAfter(
        string $playthroughId,
        int $npcId,
        int $afterGamets,
        int $afterGametm,
        int $afterId,
        int $limit
    ): array {
        $npc = $this->findNpc($npcId);
        if ($npc === null || $npc['actor_identity_id'] === null) {
            return [];
        }
        $limit = max(1, min(500, $limit));
        $sql = <<<'SQL'
            SELECT dr.history_event_id AS id,
                   COALESCE(di.diary_role, 'diary') AS source,
                   COALESCE(e.gamets, 0) AS gamets,
                   0 AS gametm,
                   dr.result_payload
              FROM public.core_diary_result dr
              JOIN public.core_history_event h ON h.id = dr.history_event_id AND h.playthrough_id = :pt
              JOIN public.core_diary_input di ON di.id = dr.input_id
              LEFT JOIN public.core_context_event e ON e.rowid = h.eventlog_rowid
             WHERE di.actor_identity_id = :actor_id
               AND (
                   COALESCE(e.gamets, 0) > :after_gamets
                   OR (COALESCE(e.gamets, 0) = :after_gamets AND (
                       0 > :after_gametm
                       OR (0 = :after_gametm AND dr.history_event_id > :after_id)
                   ))
               )
             ORDER BY COALESCE(e.gamets, 0) ASC, dr.history_event_id ASC
             LIMIT :limit
            SQL;

        $rows = $this->connection()->fetchAllAssociative(
            $sql,
            [
                'pt' => $playthroughId,
                'actor_id' => $npc['actor_identity_id'],
                'after_gamets' => $afterGamets,
                'after_gametm' => $afterGametm,
                'after_id' => $afterId,
                'limit' => $limit,
            ],
            [
                'actor_id' => ParameterType::INTEGER,
                'after_gamets' => ParameterType::INTEGER,
                'after_gametm' => ParameterType::INTEGER,
                'after_id' => ParameterType::INTEGER,
                'limit' => ParameterType::INTEGER,
            ]
        );

        $entries = [];
        foreach ($rows as $row) {
            $payload = is_array($decoded = json_decode((string) ($row['result_payload'] ?? '{}'), true)) ? $decoded : [];
            $topic = trim((string) ($payload['topic'] ?? ''));
            $content = trim((string) ($payload['content'] ?? ''));
            $text = trim($topic !== '' && $content !== '' ? "{$topic}\n{$content}" : ($content !== '' ? $content : $topic));
            if ($text === '') {
                continue;
            }
            $entries[] = [
                'id' => (int) $row['id'],
                'source' => (string) $row['source'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'text' => $text,
            ];
        }

        return $entries;
    }

    /**
     * Returns the highest gamets among context events of $playthroughId, or null.
     */
    public function findLatestGamets(string $playthroughId): ?int
    {
        $max = $this->connection()->fetchOne(
            "SELECT MAX(e.gamets)
               FROM public.core_context_event e
               LEFT JOIN public.core_runtime_session rs ON rs.session_id = e.synth_session_id
              WHERE rs.playthrough_id = :pt
                 OR e.context_metadata->>'playthrough_id' = :pt
                 OR EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.eventlog_rowid = e.rowid AND h.playthrough_id = :pt)",
            ['pt' => $playthroughId]
        );

        return $max === false || $max === null ? null : (int) $max;
    }

    /**
     * Returns the newest context event of $playthroughId at or before $gamets (or newest overall when $gamets is null).
     *
     * @return array{id: int, gamets: int, gametm: int}|null
     */
    public function findLatestEventAtOrBefore(string $playthroughId, ?int $gamets): ?array
    {
        $whereGamets = $gamets === null ? '' : ' AND e.gamets <= :gamets';
        $params = ['pt' => $playthroughId] + ($gamets === null ? [] : ['gamets' => $gamets]);
        $types = $gamets === null ? [] : ['gamets' => ParameterType::INTEGER];
        $row = $this->connection()->fetchAssociative(
            "SELECT e.rowid AS id,
                    e.gamets,
                    CASE WHEN (e.context_metadata->>'gametm') ~ '^[0-9]+$' THEN (e.context_metadata->>'gametm')::bigint ELSE 0 END AS gametm
               FROM public.core_context_event e
               LEFT JOIN public.core_runtime_session rs ON rs.session_id = e.synth_session_id
              WHERE (
                  rs.playthrough_id = :pt
                  OR e.context_metadata->>'playthrough_id' = :pt
                  OR EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.eventlog_rowid = e.rowid AND h.playthrough_id = :pt)
              ){$whereGamets}
              ORDER BY e.gamets DESC, gametm DESC, e.rowid DESC LIMIT 1",
            $params,
            $types
        );

        return $row === false ? null : [
            'id' => (int) $row['id'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
        ];
    }

    /**
     * Counts logged LLM requests for $purpose within the last $windowSeconds seconds.
     */
    public function countRecentRequests(string $purpose, int $windowSeconds = 3600): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM public.core_llm_request_log '
            . 'WHERE purpose = :purpose AND created_at >= now() - make_interval(secs => :window)',
            ['purpose' => $purpose, 'window' => max(1, $windowSeconds)],
            ['window' => ParameterType::INTEGER]
        );
    }

    /**
     * Acquires a non-blocking session advisory lock for one worker unit.
     */
    public function tryUnitLock(string $worker, int $unitId): bool
    {
        $locked = $this->connection()->fetchOne(
            'SELECT pg_try_advisory_lock(hashtextextended(:ns, :key))',
            ['ns' => 'synth-worker:' . $worker, 'key' => $unitId],
            ['key' => ParameterType::INTEGER]
        );

        return $locked === true || $locked === 't' || $locked === 1 || $locked === '1';
    }

    /**
     * Releases a session advisory lock for one worker unit.
     */
    public function unlockUnit(string $worker, int $unitId): void
    {
        $this->connection()->fetchOne(
            'SELECT pg_advisory_unlock(hashtextextended(:ns, :key))',
            ['ns' => 'synth-worker:' . $worker, 'key' => $unitId],
            ['key' => ParameterType::INTEGER]
        );
    }

    /**
     * Runs $work inside a transaction on production sql, test sql, or direct DBAL connections.
     */
    private function runAtomic(\Closure $work): mixed
    {
        $driver = $this->connection()->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'withManagementTransaction')) {
                return $session->withManagementTransaction(static fn (): mixed => $work());
            }
            $db = $this->connection();
            $db->executeStatement('BEGIN');
            try {
                $result = $work();
                $db->executeStatement('COMMIT');

                return $result;
            } catch (\Throwable $error) {
                try {
                    $db->executeStatement('ROLLBACK');
                } catch (\Throwable) {
                }
                throw $error;
            }
        }

        return $this->connection()->transactional(static fn (): mixed => $work());
    }

    /**
     * @return array{playthrough: string, source: int, kind: string, target: int|null}
     */
    private static function pair(string $playthroughId, int $sourceNpcId, ?int $targetNpcId): array
    {
        if ($targetNpcId !== null && ($targetNpcId <= 0 || $targetNpcId === $sourceNpcId)) {
            throw new InvalidArgumentException('A sentiment target NPC must be a different NPC.');
        }

        return [
            'playthrough' => $playthroughId,
            'source' => $sourceNpcId,
            'kind' => $targetNpcId === null ? self::TARGET_PLAYER : self::TARGET_NPC,
            'target' => $targetNpcId,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $json = static fn (mixed $value): array => is_array($decoded = json_decode((string) $value, true)) ? $decoded : [];
        $int = static fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return [
            'id' => (int) $row['id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'source_npc_id' => (int) $row['source_npc_id'],
            'target_kind' => (string) $row['target_kind'],
            'target_npc_id' => $int($row['target_npc_id']),
            'cursor_gamets' => (int) $row['cursor_gamets'],
            'cursor_gametm' => (int) $row['cursor_gametm'],
            'cursor_event_id' => $int($row['cursor_event_id']),
            'cursor_diary_id' => $int($row['cursor_diary_id']),
            'state' => $json($row['state']),
            'vector' => array_map('intval', $json($row['vector'])),
            'labels' => array_values($json($row['labels'])),
            'evaluations' => (int) $row['evaluations'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, npc_name: string, actor_identity_id: ?int, profile_id: ?int, metadata: array<string, mixed>, extended_data: array<string, mixed>, profile_metadata: array<string, mixed>}
     */
    private static function decodeNpcRow(array $row): array
    {
        $json = static fn (mixed $value): array => is_array($value)
            ? $value
            : (is_string($value) && is_array($decoded = json_decode($value, true)) ? $decoded : []);

        return [
            'id' => (int) $row['id'],
            'npc_name' => (string) $row['npc_name'],
            'actor_identity_id' => $row['actor_identity_id'] === null ? null : (int) $row['actor_identity_id'],
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
            'metadata' => $json($row['metadata'] ?? null),
            'extended_data' => $json($row['extended_data'] ?? null),
            'profile_metadata' => $json($row['profile_metadata'] ?? null),
        ];
    }
}
