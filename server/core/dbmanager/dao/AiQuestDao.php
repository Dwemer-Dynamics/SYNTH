<?php

// Reads and writes the authored AI quests: core_ai_quest, core_ai_quest_definition, core_ai_quest_activation and
// core_ai_quest_progress (managers/QuestManager/AuthoredQuests).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/**
 * Stores authored quests per playthrough: insert-only revisions, the one active revision of a quest and the steps it
 * reached. Writes of one playthrough take a per-playthrough transaction lock, so the limits are counted without races;
 * a refused write returns a reason instead of evicting anything.
 */
final class AiQuestDao
{
    use UsesEntityManager;

    public const MAX_QUESTS_PER_PLAYTHROUGH = 64;
    public const MAX_REVISIONS_PER_QUEST = 50;
    public const MAX_ACTIVE_PER_PLAYTHROUGH = 16;
    // Receipts that show an NPC handed something over (managers/ActionsManager).
    private const GIVE_ACTIONS = ['GiveCapsTo', 'GiveItemTo'];
    private const PLAYER_FORM_ID = '0x00000014';
    private const PLAYER_PLUGIN = 'fallout4.esm';

    /**
     * The quests of a playthrough, newest first, each with its latest revision's definition and its active revision.
     *
     * @return list<array{quest_id: string, latest_revision: int, definition: array<string, mixed>, active_revision: ?int, activated_at: ?string, updated_at: string}>
     */
    public function listForPlaythrough(string $playthroughId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT q.quest_id, q.latest_revision, d.definition, a.revision AS active_revision, a.activated_at, q.updated_at
               FROM public.core_ai_quest q
               JOIN public.core_ai_quest_definition d ON d.quest_id = q.quest_id AND d.revision = q.latest_revision
               LEFT JOIN public.core_ai_quest_activation a ON a.quest_id = q.quest_id AND a.playthrough_id = q.playthrough_id
              WHERE q.playthrough_id = ?
              ORDER BY q.updated_at DESC LIMIT ' . self::MAX_QUESTS_PER_PLAYTHROUGH,
            [$playthroughId]
        );

        return array_map(static fn (array $row): array => [
            'quest_id' => (string) $row['quest_id'],
            'latest_revision' => (int) $row['latest_revision'],
            'definition' => json_decode((string) $row['definition'], true, 32, JSON_THROW_ON_ERROR),
            'active_revision' => $row['active_revision'] === null ? null : (int) $row['active_revision'],
            'activated_at' => $row['activated_at'],
            'updated_at' => (string) $row['updated_at'],
        ], $rows);
    }

    /**
     * Saves a new revision: a new quest when $questId is null, else the next revision of that quest of the playthrough,
     * only while its latest revision is still $expectedRevision.
     *
     * @param list<int> $characterIds
     * @return array{outcome: 'saved', quest_id: string, revision: int}|array{outcome: 'refused', reason: string}
     */
    public function saveRevision(string $playthroughId, ?string $questId, ?int $expectedRevision, array $definition, array $characterIds): array
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $playthroughId, $questId, $expectedRevision, $definition, $characterIds): array {
            $this->lockPlaythrough($playthroughId);
            if ($questId === null) {
                $count = (int) $connection->fetchOne('SELECT count(*) FROM public.core_ai_quest WHERE playthrough_id = ?', [$playthroughId]);
                if ($count >= self::MAX_QUESTS_PER_PLAYTHROUGH) {
                    return ['outcome' => 'refused', 'reason' => 'quest_limit'];
                }
                $questId = self::uuid();
                $revision = 1;
                $connection->executeStatement(
                    'INSERT INTO public.core_ai_quest (quest_id, playthrough_id, latest_revision) VALUES (?, ?, 1)',
                    [$questId, $playthroughId]
                );
            } else {
                $latest = $connection->fetchOne(
                    'SELECT latest_revision FROM public.core_ai_quest WHERE quest_id = ? AND playthrough_id = ? FOR UPDATE',
                    [$questId, $playthroughId]
                );
                if ($latest === false) {
                    return ['outcome' => 'refused', 'reason' => 'unknown_quest'];
                }
                if ((int) $latest !== $expectedRevision) {
                    return ['outcome' => 'refused', 'reason' => 'stale_revision'];
                }
                $revision = (int) $latest + 1;
                if ($revision > self::MAX_REVISIONS_PER_QUEST) {
                    return ['outcome' => 'refused', 'reason' => 'revision_limit'];
                }
                $connection->executeStatement(
                    'UPDATE public.core_ai_quest SET latest_revision = ?, updated_at = now() WHERE quest_id = ?',
                    [$revision, $questId]
                );
            }
            $connection->executeStatement(
                'INSERT INTO public.core_ai_quest_definition (quest_id, revision, definition, character_ids)
                 VALUES (?, ?, CAST(? AS jsonb), CAST(? AS integer[]))',
                [$questId, $revision, json_encode($definition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                 '{' . implode(',', array_map('intval', $characterIds)) . '}']
            );

            return ['outcome' => 'saved', 'quest_id' => $questId, 'revision' => $revision];
        });
    }

    /**
     * Makes $revision the quest's active revision. Activating another revision of an active quest switches it; the steps
     * reached belong to a revision, so the new one starts at its first step.
     *
     * @return array{outcome: 'activated'}|array{outcome: 'refused', reason: string}
     */
    public function activate(string $playthroughId, string $questId, int $revision): array
    {
        $connection = $this->connection();

        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, function () use (
            $connection, $playthroughId, $questId, $revision
        ): array {
            $this->lockPlaythrough($playthroughId);
            $exists = $connection->fetchOne(
                'SELECT 1 FROM public.core_ai_quest q JOIN public.core_ai_quest_definition d ON d.quest_id = q.quest_id
                  WHERE q.quest_id = ? AND q.playthrough_id = ? AND d.revision = ?',
                [$questId, $playthroughId, $revision]
            );
            if ($exists === false) {
                return ['outcome' => 'refused', 'reason' => 'unknown_quest'];
            }
            $active = (int) $connection->fetchOne(
                'SELECT count(*) FROM public.core_ai_quest_activation WHERE playthrough_id = ? AND quest_id <> ?',
                [$playthroughId, $questId]
            );
            if ($active >= self::MAX_ACTIVE_PER_PLAYTHROUGH) {
                return ['outcome' => 'refused', 'reason' => 'active_limit'];
            }
            $connection->executeStatement(
                'INSERT INTO public.core_ai_quest_activation (quest_id, playthrough_id, revision) VALUES (?, ?, ?)
                 ON CONFLICT (quest_id) DO UPDATE SET revision = EXCLUDED.revision, activated_at = now()',
                [$questId, $playthroughId, $revision]
            );

            return ['outcome' => 'activated'];
        });
    }

    /** Stops a quest of the playthrough; its revisions and progress stay. Whether it was active. */
    public function stop(string $playthroughId, string $questId): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'DELETE FROM public.core_ai_quest_activation WHERE quest_id = ? AND playthrough_id = ?',
                [$questId, $playthroughId]
            ) === 1);
    }

    // A newer session still supersedes older ones after it halts. Context identifies the candidate load,
    // not its liveness: an idle game's identical snapshots are deduplicated.
    private const LOADED_SESSION_SQL = "
        SELECT r.playthrough_id, r.session_id, r.active_generation
          FROM public.core_runtime_session r
          CROSS JOIN LATERAL (
              SELECT playthrough_id, context_payload, received_at FROM public.core_runtime_context
               WHERE session_id = r.session_id AND generation = r.active_generation
               ORDER BY snapshot_sequence DESC LIMIT 1
          ) c
         WHERE r.created_at = (SELECT max(created_at) FROM public.core_runtime_session)
           AND r.state = 'active' AND r.playthrough_id <> 'unknown' AND r.playthrough_id NOT LIKE 'unbound:%'
           AND c.playthrough_id = r.playthrough_id
           AND c.context_payload->>'playthrough_id' = r.playthrough_id
           AND c.context_payload#>>'{player,playthrough_id}' = r.playthrough_id
           AND NOT EXISTS (
               SELECT 1 FROM public.core_runtime_session other
                WHERE other.session_id <> r.session_id
                  AND (other.created_at = r.created_at OR other.updated_at >= c.received_at)
           )";

    /** A stop locks the loaded session against retirement or a generation change. */
    public function loadedSession(bool $lock = false): ?array
    {
        $session = $this->connection()->fetchAssociative(
            self::LOADED_SESSION_SQL . ($lock ? ' FOR SHARE OF r' : '')
        );

        return $session === false ? null : $session;
    }

    /**
     * Bind confirmation to the loaded game and the activations displayed, even across reactivation of the same
     * revision. Keep session identifiers out of the page.
     *
     * @param list<array{quest_id: string, active_revision: int, activated_at: string}> $active
     */
    public static function activationFingerprint(array $session, array $active): string
    {
        $versions = [];
        foreach ($active as $row) {
            $versions[$row['quest_id']] = [(int) $row['active_revision'], $row['activated_at']];
        }
        ksort($versions);

        return hash('sha256', json_encode(['quest-view', $session, $versions], JSON_THROW_ON_ERROR));
    }

    /** Prepare a token or stop the confirmed activations. Both paths must match the load verified before locking. */
    public function stopAll(array $verifiedSession, string $fingerprint, ?string $token): ?array
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($verifiedSession['playthrough_id'], function () use (
            $verifiedSession, $fingerprint, $token
        ): ?array {
            $playthroughId = $verifiedSession['playthrough_id'];
            $this->lockPlaythrough($playthroughId);
            $session = $this->loadedSession(true);
            if ($session !== $verifiedSession) {
                return null;
            }
            $active = $this->connection()->fetchAllAssociative(
                'SELECT quest_id, revision AS active_revision, activated_at FROM public.core_ai_quest_activation
                  WHERE playthrough_id = ? FOR UPDATE',
                [$playthroughId]
            );
            if ($this->loadedSession() !== $session) {
                return null;
            }
            // Even an empty-list retry must carry a token for this exact load and original view.
            $expected = hash('sha256', json_encode(['stop-all', $session, $fingerprint], JSON_THROW_ON_ERROR));
            if ($token !== null && !hash_equals($expected, $token)) {
                return null;
            }
            if ($active === []) {
                return $token === null ? null : ['stopped_count' => 0];
            }
            if (!hash_equals(self::activationFingerprint($session, $active), $fingerprint)) {
                return null;
            }
            if ($token === null) {
                return ['stop_all_token' => $expected];
            }

            // Recheck ownership in the delete itself after waiting for the activation rows.
            $stopped = $this->connection()->executeStatement(
                'DELETE FROM public.core_ai_quest_activation a USING (' . self::LOADED_SESSION_SQL . ') loaded
                  WHERE a.playthrough_id = ? AND loaded.playthrough_id = a.playthrough_id
                    AND loaded.session_id = ? AND loaded.active_generation = ?',
                [$playthroughId, $session['session_id'], $session['active_generation']]
            );

            return $stopped === 0 ? null : ['stopped_count' => $stopped];
        });
    }

    /**
     * The game's own Stop AI Quests (Utilities, control ai_quests/stop_all): stops every activation of the playthrough
     * only while the asking session and generation are still the loaded game. The number stopped, or null when they are not.
     */
    public function stopAllForGame(string $sessionId, int $generation): ?int
    {
        $session = $this->loadedSession();
        if ($session === null || $session['session_id'] !== $sessionId || (int) $session['active_generation'] !== $generation) {
            return null;
        }

        return TimelineStateDao::using($this->entityManager)->editWorld($session['playthrough_id'], function () use ($session): ?int {
            $this->lockPlaythrough($session['playthrough_id']);
            if ($this->loadedSession(true) !== $session) {
                return null;
            }

            return $this->connection()->executeStatement(
                'DELETE FROM public.core_ai_quest_activation WHERE playthrough_id = ?',
                [$session['playthrough_id']]
            );
        });
    }

    /** Deletes a quest of the playthrough with its revisions, activation and progress. Whether it existed. */
    public function delete(string $playthroughId, string $questId): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'DELETE FROM public.core_ai_quest WHERE quest_id = ? AND playthrough_id = ?',
                [$questId, $playthroughId]
            ) === 1);
    }

    /** Forgets every step the quest's active revision reached; the number of steps forgotten. */
    public function restart(string $playthroughId, string $questId): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'DELETE FROM public.core_ai_quest_progress p USING public.core_ai_quest_activation a
                  WHERE a.quest_id = ? AND a.playthrough_id = ? AND p.quest_id = a.quest_id AND p.revision = a.revision',
                [$questId, $playthroughId]
            ));
    }

    /**
     * The active quests of a playthrough, oldest activation first; only those naming $characterId when it is given.
     *
     * @return list<array{quest_id: string, revision: int, activated_at: string, definition: array<string, mixed>}>
     */
    public function activeDefinitions(string $playthroughId, ?int $characterId = null): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT a.quest_id, a.revision, a.activated_at, d.definition
               FROM public.core_ai_quest_activation a
               JOIN public.core_ai_quest_definition d ON d.quest_id = a.quest_id AND d.revision = a.revision
              WHERE a.playthrough_id = ? AND (CAST(? AS integer) IS NULL OR CAST(? AS integer) = ANY (d.character_ids))
              ORDER BY a.activated_at, a.quest_id LIMIT ' . self::MAX_ACTIVE_PER_PLAYTHROUGH,
            [$playthroughId, $characterId, $characterId]
        );

        return array_map(static fn (array $row): array => [
            'quest_id' => (string) $row['quest_id'],
            'revision' => (int) $row['revision'],
            'activated_at' => (string) $row['activated_at'],
            'definition' => json_decode((string) $row['definition'], true, 32, JSON_THROW_ON_ERROR),
        ], $rows);
    }

    /**
     * The steps each quest revision reached at or before $gamets (every step when $gamets is 0): quest_id => step index =>
     * when it was first reached (wall clock), for the given quests only.
     *
     * @param list<array{quest_id: string, revision: int}> $quests
     * @return array<string, array<int, string>>
     */
    public function reachedSteps(array $quests, int $gamets): array
    {
        if ($quests === []) {
            return [];
        }
        $pairs = [];
        $params = [];
        foreach ($quests as $quest) {
            $pairs[] = '(CAST(? AS uuid), CAST(? AS integer))';
            array_push($params, $quest['quest_id'], $quest['revision']);
        }
        array_push($params, $gamets, $gamets);
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT p.quest_id, p.step_index, min(p.completed_at) AS completed_at
               FROM public.core_ai_quest_progress p
              WHERE (p.quest_id, p.revision) IN (' . implode(', ', $pairs) . ') AND (CAST(? AS bigint) = 0 OR p.gamets <= ?)
              GROUP BY p.quest_id, p.step_index',
            $params
        );
        $reached = [];
        foreach ($rows as $row) {
            $reached[(string) $row['quest_id']][(int) $row['step_index']] = (string) $row['completed_at'];
        }

        return $reached;
    }

    /**
     * The game time each quest of the playthrough activated in the last two real hours was activated at: the game time of
     * the newest context of this session and generation received by then. A quest activated before this load has none.
     *
     * @return array<string, int> quest_id => game_time_ticks
     */
    public function activationGamets(string $playthroughId, string $sessionId, int $generation): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT a.quest_id, (SELECT CASE WHEN jsonb_typeof(c.context_payload->'world'->'game_time_ticks') = 'number'
                                             THEN (c.context_payload->'world'->>'game_time_ticks')::bigint END
                                   FROM public.core_runtime_context c
                                  WHERE c.session_id = ? AND c.generation = ? AND c.received_at <= a.activated_at
                                  ORDER BY c.snapshot_sequence DESC LIMIT 1) AS gamets
               FROM public.core_ai_quest_activation a
              WHERE a.playthrough_id = ? AND a.activated_at >= now() - interval '2 hours'",
            [$sessionId, $generation, $playthroughId]
        );
        $gamets = [];
        foreach ($rows as $row) {
            if ($row['gamets'] !== null) {
                $gamets[(string) $row['quest_id']] = (int) $row['gamets'];
            }
        }

        return $gamets;
    }

    /**
     * The game time each dashboard-completed step (source author, recorded without a game time) of the playthrough's
     * active quests reached in the last two real hours was reached at: the game time of the newest context of this session
     * and generation received by then. A step completed before this load has none.
     *
     * @return array<string, array<int, int>> quest_id => step_index => game_time_ticks
     */
    public function authorStepGamets(string $playthroughId, string $sessionId, int $generation): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT p.quest_id, p.step_index, (SELECT CASE WHEN jsonb_typeof(c.context_payload->'world'->'game_time_ticks') = 'number'
                                                       THEN (c.context_payload->'world'->>'game_time_ticks')::bigint END
                                             FROM public.core_runtime_context c
                                            WHERE c.session_id = ? AND c.generation = ? AND c.received_at <= p.completed_at
                                            ORDER BY c.snapshot_sequence DESC LIMIT 1) AS gamets
               FROM public.core_ai_quest_progress p
               JOIN public.core_ai_quest_activation a ON a.quest_id = p.quest_id AND a.revision = p.revision
              WHERE a.playthrough_id = ? AND p.source = 'author' AND p.gamets = 0
                AND p.completed_at >= now() - interval '2 hours'",
            [$sessionId, $generation, $playthroughId]
        );
        $gamets = [];
        foreach ($rows as $row) {
            if ($row['gamets'] !== null) {
                $gamets[(string) $row['quest_id']][(int) $row['step_index']] = (int) $row['gamets'];
            }
        }

        return $gamets;
    }

    /** Lock the same activation through the insert so a late decision cannot advance a stopped or reactivated quest. */
    public function recordStep(string $questId, int $revision, string $activatedAt, int $stepIndex, string $stepId,
        int $characterId, string $source, string $requestId, int $gamets): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld(null,
            fn () => $this->connection()->executeStatement(
                'WITH active AS (
                     SELECT quest_id, revision FROM public.core_ai_quest_activation
                      WHERE quest_id = ? AND revision = ? AND activated_at = CAST(? AS timestamptz) FOR SHARE
                 )
                 INSERT INTO public.core_ai_quest_progress
                    (quest_id, revision, step_index, step_id, character_id, source, request_id, gamets)
                 SELECT quest_id, revision, ?, ?, ?, ?, ?, ? FROM active
                 ON CONFLICT (quest_id, revision, step_index, gamets) DO NOTHING',
                [$questId, $revision, $activatedAt, $stepIndex, $stepId, $characterId, $source, $requestId, $gamets]
            ) === 1);
    }

    /** The core_actor_identity id of a Fallout 4 actor of the playthrough (form and plugin ignoring case), or null. */
    public function characterId(string $playthroughId, string $formId, string $originPlugin): ?int
    {
        $id = $this->connection()->fetchOne(
            "SELECT id FROM public.core_actor_identity
              WHERE playthrough_id = ? AND game = 'fo4' AND upper(full_form_id) = upper(?) AND lower(origin_plugin) = lower(?)
                AND id <= 2147483647
              ORDER BY id LIMIT 1",
            [$playthroughId, $formId, $originPlugin]
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * The display name and form id of the playthrough's actors among $ids, by id; ids it does not hold are left out.
     *
     * @param list<int> $ids
     * @return array<int, array{name: string, form_id: string}>
     */
    public function characters(string $playthroughId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, COALESCE(display_name, \'\') AS name, full_form_id FROM public.core_actor_identity
              WHERE playthrough_id = ? AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            [$playthroughId, ...array_map('intval', $ids)]
        );
        $characters = [];
        foreach ($rows as $row) {
            $characters[(int) $row['id']] = ['name' => (string) $row['name'], 'form_id' => (string) $row['full_form_id']];
        }

        return $characters;
    }

    /** Whether the actor with this form id has an applied GiveCapsTo or GiveItemTo receipt stored after $since. */
    public function gaveSince(string $formId, string $since): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_action_receipt
              WHERE upper(actor_form_id) = upper(?) AND action IN (?, ?) AND outcome = 'applied' AND created_at > CAST(? AS timestamptz)
              LIMIT 1",
            [$formId, ...self::GIVE_ACTIONS, $since]
        ) !== false;
    }

    /**
     * Playthroughs that have characters, newest identity first, at most $limit, for the editor's picker.
     *
     * @return list<array{playthrough_id: string, characters: int}>
     */
    public function playthroughs(int $limit = 100): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT playthrough_id, count(*) AS characters FROM public.core_actor_identity
              GROUP BY playthrough_id ORDER BY max(id) DESC LIMIT :limit',
            ['limit' => max(1, min(500, $limit))], ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['playthrough_id' => (string) $row['playthrough_id'], 'characters' => (int) $row['characters']], $rows);
    }

    /**
     * The non-player characters of one playthrough, by name, at most $limit, for editor pickers.
     *
     * @return list<array{id: int, name: string}>
     */
    public function nonPlayerCharacters(string $playthroughId, int $limit = 2000): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT id, COALESCE(display_name, '') AS name FROM public.core_actor_identity
              WHERE playthrough_id = :playthrough_id AND id <= 2147483647
                AND NOT COALESCE(upper(full_form_id) = upper(:player_form) AND lower(origin_plugin) = :player_plugin, false)
              ORDER BY lower(COALESCE(display_name, '')), id LIMIT :limit",
            ['playthrough_id' => $playthroughId, 'player_form' => self::PLAYER_FORM_ID, 'player_plugin' => self::PLAYER_PLUGIN,
                'limit' => max(1, min(5000, $limit))], ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $rows);
    }

    /** The playthrough of the most recently active game session, or null when no session is active. */
    public function loadedPlaythroughId(): ?string
    {
        $id = $this->connection()->fetchOne(
            "SELECT playthrough_id FROM public.core_runtime_session WHERE state = 'active' ORDER BY updated_at DESC, created_at DESC LIMIT 1"
        );

        return $id === false ? null : (string) $id;
    }

    /** Serializes the writes of one playthrough until the transaction ends. */
    private function lockPlaythrough(string $playthroughId): void
    {
        $this->connection()->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('synth-ai-quest:' || ?, 0))", [$playthroughId]);
    }

    /** A random (version 4) UUID. */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
