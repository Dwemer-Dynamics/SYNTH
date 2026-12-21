<?php

// Reads and writes core_actor_activation and row-locked core_npc.metadata['activation'] state.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractActorActivation;

/** Manages session-scoped core_actor_activation rows and persistent core_npc manual_off metadata. */
class ActorActivationDao
{
    use UsesEntityManager;

    private ?string $lastRefusalReason = null;

    /** Reason the last upsertActive() call was refused by policy (e.g. 'manual_off'), or null. */
    public function lastRefusalReason(): ?string
    {
        return $this->lastRefusalReason;
    }

    /** True when decoded or raw JSON metadata carries activation.active === false and activation.reason === 'manual_off'. */
    public static function metadataIsManualOff(mixed $metadata): bool
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        if (!is_array($metadata)) {
            return false;
        }
        $activation = $metadata['activation'] ?? null;

        return is_array($activation)
            && ($activation['active'] ?? null) === false
            && ($activation['reason'] ?? null) === 'manual_off';
    }

    /** One row by its primary key, or null. */
    public function find(string $sessionId, int|string $generation, int|string $actorIdentityId): ?AbstractActorActivation
    {
        return $this->fresh()->find(AbstractActorActivation::class, ['sessionId' => $sessionId, 'generation' => $generation, 'actorIdentityId' => $actorIdentityId]);
    }

    /** Marks the active activations of the session, up to this generation, stale (a halt). */
    public function staleUpToGeneration(string $sessionId, int $generation): bool
    {
        return $this->tryStatement(
            "UPDATE public.core_actor_activation SET state='stale', last_seen_at=NOW()
              WHERE session_id = ? AND generation <= ? AND state='active'",
            [$sessionId, $generation]
        );
    }

    /**
     * Marks an actor manually deactivated for this session/generation and persists manual_off in core_npc.metadata
     * under a row lock when registered. Unregistered actors stay session-scoped inactive without creating stub NPCs.
     */
    public function markInactive(string $sessionId, int $generation, int $actorIdentityId): bool
    {
        $this->lastRefusalReason = null;
        $work = function () use ($sessionId, $generation, $actorIdentityId): bool {
            $npcs = $this->connection()->fetchAllAssociative(
                'SELECT id, metadata FROM public.core_npc WHERE actor_identity_id = ? ORDER BY id FOR UPDATE',
                [$actorIdentityId]
            );
            foreach ($npcs as $npc) {
                $metadata = self::decodeMetadataObject($npc['metadata'] ?? null);
                $metadata['activation'] = ['active' => false, 'reason' => 'manual_off'];
                $encoded = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $this->connection()->executeStatement(
                    'UPDATE public.core_npc SET metadata = ?::jsonb WHERE id = ?',
                    [$encoded, intval($npc['id'])]
                );
            }
            $this->connection()->executeStatement(
                "INSERT INTO public.core_actor_activation (session_id, generation, actor_identity_id, source, state)
                 VALUES (?, ?, ?, 'manual', 'inactive')
                 ON CONFLICT (session_id, generation, actor_identity_id) DO UPDATE SET
                    source = 'manual',
                    state = 'inactive',
                    last_seen_at = NOW()",
                [$sessionId, $generation, $actorIdentityId]
            );

            return true;
        };
        try {
            return $this->runInCallerOrOwnTransaction($work);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Activates an actor for this generation. Refuses source='automatic' when the session row is 'inactive' or
     * core_npc.metadata records manual_off; only source='manual' clears manual_off and restores 'active'.
     */
    public function upsertActive(string $sessionId, int $generation, int $actorIdentityId, string $source): bool
    {
        $this->lastRefusalReason = null;
        if ($source === 'manual_off') {
            return $this->markInactive($sessionId, $generation, $actorIdentityId);
        }
        $work = function () use ($sessionId, $generation, $actorIdentityId, $source): bool {
            $npcs = $this->connection()->fetchAllAssociative(
                'SELECT id, metadata FROM public.core_npc WHERE actor_identity_id = ? ORDER BY id FOR UPDATE',
                [$actorIdentityId]
            );
            if ($source === 'automatic') {
                foreach ($npcs as $npc) {
                    if (self::metadataIsManualOff($npc['metadata'] ?? null)) {
                        $this->lastRefusalReason = 'manual_off';

                        return false;
                    }
                }
                $existing = $this->connection()->fetchAssociative(
                    'SELECT state FROM public.core_actor_activation
                      WHERE session_id = ? AND generation = ? AND actor_identity_id = ? FOR UPDATE',
                    [$sessionId, $generation, $actorIdentityId]
                );
                if (is_array($existing) && ($existing['state'] ?? null) === 'inactive') {
                    $this->lastRefusalReason = 'manual_off';

                    return false;
                }
            } elseif ($source === 'manual') {
                foreach ($npcs as $npc) {
                    $metadata = self::decodeMetadataObject($npc['metadata'] ?? null);
                    $metadata['activation'] = ['active' => true, 'reason' => 'manual'];
                    $encoded = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $this->connection()->executeStatement(
                        'UPDATE public.core_npc SET metadata = ?::jsonb WHERE id = ?',
                        [$encoded, intval($npc['id'])]
                    );
                }
            }
            $this->connection()->executeStatement(
                "INSERT INTO public.core_actor_activation (session_id, generation, actor_identity_id, source, state)
                 VALUES (?, ?, ?, ?, 'active')
                 ON CONFLICT (session_id, generation, actor_identity_id) DO UPDATE SET
                    source = CASE
                        WHEN EXCLUDED.source = 'manual' THEN 'manual'
                        WHEN public.core_actor_activation.state = 'inactive' THEN public.core_actor_activation.source
                        WHEN public.core_actor_activation.source = 'manual' THEN 'manual'
                        ELSE EXCLUDED.source
                    END,
                    state = CASE
                        WHEN EXCLUDED.source = 'manual' THEN 'active'
                        WHEN public.core_actor_activation.state = 'inactive' THEN 'inactive'
                        ELSE 'active'
                    END,
                    last_seen_at = NOW()",
                [$sessionId, $generation, $actorIdentityId, $source]
            );

            return true;
        };
        try {
            return $this->runInCallerOrOwnTransaction($work);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Runs $work directly inside an already-open DBAL or shared legacy transaction, else opens its own transaction. */
    private function runInCallerOrOwnTransaction(\Closure $work): bool
    {
        if ($this->hasActiveTransaction()) {
            return (bool) $work();
        }
        $driver = $this->connection()->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'withManagementTransaction')) {
                return (bool) $session->withManagementTransaction(static fn (): mixed => $work());
            }
            $connection = $session->getCatalogueSqlConnection();
            if (@pg_query($connection, 'BEGIN ISOLATION LEVEL READ COMMITTED') === false) {
                throw new \RuntimeException('Unable to begin actor activation transaction.');
            }
            try {
                $result = (bool) $work();
                if (pg_transaction_status($connection) !== PGSQL_TRANSACTION_INTRANS
                    || @pg_query($connection, 'COMMIT') === false) {
                    throw new \RuntimeException('Unable to commit actor activation transaction.');
                }

                return $result;
            } finally {
                if (pg_connection_status($connection) === PGSQL_CONNECTION_OK
                    && pg_transaction_status($connection) !== PGSQL_TRANSACTION_IDLE) {
                    @pg_query($connection, 'ROLLBACK');
                }
            }
        }

        return (bool) $this->inTransaction($work);
    }

    private function hasActiveTransaction(): bool
    {
        if ($this->connection()->isTransactionActive()) {
            return true;
        }
        $driver = $this->connection()->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'isTransactionIdle')) {
                return !$session->isTransactionIdle();
            }
            if (method_exists($session, 'getCatalogueSqlConnection')) {
                return pg_transaction_status($session->getCatalogueSqlConnection()) !== PGSQL_TRANSACTION_IDLE;
            }
        }
        $native = $this->connection()->getNativeConnection();
        if ($native instanceof \PgSql\Connection) {
            return pg_transaction_status($native) !== PGSQL_TRANSACTION_IDLE;
        }

        return false;
    }

    /** True when the actor identity is deactivated in core_npc.metadata (manual_off) or inactive in this session/generation. */
    public function isManuallyDeactivated(int $actorIdentityId, ?string $sessionId = null, ?int $generation = null): bool
    {
        try {
            $npcOff = $this->connection()->fetchOne(
                "SELECT 1 FROM public.core_npc
                  WHERE actor_identity_id = ?
                    AND jsonb_typeof(metadata) = 'object'
                    AND metadata->'activation'->>'reason' = 'manual_off'
                    AND metadata->'activation'->>'active' = 'false'
                  LIMIT 1",
                [$actorIdentityId]
            );
            if ($npcOff !== false) {
                return true;
            }
            if ($sessionId !== null && $generation !== null) {
                $sessionOff = $this->connection()->fetchOne(
                    "SELECT 1 FROM public.core_actor_activation
                      WHERE session_id = ? AND generation = ? AND actor_identity_id = ? AND state = 'inactive'
                      LIMIT 1",
                    [$sessionId, $generation, $actorIdentityId]
                );
                if ($sessionOff !== false) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /** True when the canonical FO4 actor identity is manually deactivated in core_npc or inactive in this session. */
    public function isIdentityManuallyDeactivated(array $actor, ?string $sessionId = null, ?int $generation = null): bool
    {
        $formId = is_string($actor['form_id'] ?? null) ? $actor['form_id'] : '';
        $plugin = is_string($actor['origin_plugin'] ?? null) ? $actor['origin_plugin'] : '';
        $playthrough = is_string($actor['playthrough_id'] ?? null) ? $actor['playthrough_id'] : '';
        if ($formId === '' || $plugin === '' || $playthrough === '') {
            return false;
        }
        try {
            $id = $this->connection()->fetchOne(
                "SELECT id FROM public.core_actor_identity
                  WHERE game = 'fo4'
                    AND upper(full_form_id) = upper(?)
                    AND lower(origin_plugin) = lower(?)
                    AND playthrough_id = ?
                  LIMIT 1",
                [$formId, $plugin, $playthrough]
            );
            if ($id === false) {
                return false;
            }

            return $this->isManuallyDeactivated(intval($id), $sessionId, $generation);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Map of actor_identity_id => true for session-scoped inactive activations in this generation. @return array<int, bool> */
    public function inactiveIdentityIdsForSession(string $sessionId, int $generation): array
    {
        try {
            $rows = $this->connection()->fetchAllAssociative(
                "SELECT actor_identity_id FROM public.core_actor_activation
                  WHERE session_id = ? AND generation = ? AND state = 'inactive'",
                [$sessionId, $generation]
            );
            $result = [];
            foreach ($rows as $row) {
                $result[intval($row['actor_identity_id'])] = true;
            }

            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Canonical identities currently deactivated for the playthrough (persistent core_npc manual_off unioned with
     * current session/generation core_actor_activation state='inactive'), bounded and ordered by actor_identity_id.
     *
     * @return list<array<string, string>>
     */
    public function deactivatedActorsForPlaythrough(string $playthroughId, ?string $sessionId = null, ?int $generation = null, int $limit = 256): array
    {
        if ($playthroughId === '' || $limit < 1) {
            return [];
        }
        $limit = min(256, $limit);
        try {
            if ($sessionId !== null && $generation !== null) {
                $rows = $this->connection()->fetchAllAssociative(
                    "SELECT DISTINCT ON (a.id) a.id, a.full_form_id, a.origin_plugin, a.playthrough_id,
                            COALESCE(NULLIF(trim(a.display_name), ''), NULLIF(trim(n.npc_name), '')) AS display_name
                       FROM public.core_actor_identity a
                       LEFT JOIN public.core_npc n ON n.actor_identity_id = a.id
                       LEFT JOIN public.core_actor_activation aa
                              ON aa.actor_identity_id = a.id AND aa.session_id = ? AND aa.generation = ?
                      WHERE a.game = 'fo4' AND a.playthrough_id = ?
                        AND (
                            (jsonb_typeof(n.metadata) = 'object'
                             AND n.metadata->'activation'->>'reason' = 'manual_off'
                             AND n.metadata->'activation'->>'active' = 'false')
                            OR aa.state = 'inactive'
                        )
                      ORDER BY a.id ASC
                      LIMIT ?",
                    [$sessionId, $generation, $playthroughId, $limit]
                );
            } else {
                $rows = $this->connection()->fetchAllAssociative(
                    "SELECT DISTINCT ON (a.id) a.id, a.full_form_id, a.origin_plugin, a.playthrough_id,
                            COALESCE(NULLIF(trim(a.display_name), ''), NULLIF(trim(n.npc_name), '')) AS display_name
                       FROM public.core_actor_identity a
                       JOIN public.core_npc n ON n.actor_identity_id = a.id
                      WHERE a.game = 'fo4' AND a.playthrough_id = ?
                        AND jsonb_typeof(n.metadata) = 'object'
                        AND n.metadata->'activation'->>'reason' = 'manual_off'
                        AND n.metadata->'activation'->>'active' = 'false'
                      ORDER BY a.id ASC
                      LIMIT ?",
                    [$playthroughId, $limit]
                );
            }
        } catch (\Throwable) {
            return [];
        }

        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            $rawFormId = trim(strval($row['full_form_id'] ?? ''));
            if (preg_match('/^0x[0-9A-Fa-f]{8}$/D', $rawFormId) !== 1) {
                continue;
            }
            $formId = '0x'.strtoupper(substr($rawFormId, 2));
            $plugin = strval($row['origin_plugin'] ?? '');
            $playthrough = strval($row['playthrough_id'] ?? '');
            if ($plugin === '' || $playthrough === '') {
                continue;
            }
            $key = strtoupper($formId).'|'.strtolower($plugin).'|'.$playthrough;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $entry = [
                'form_id' => $formId,
                'origin_plugin' => $plugin,
                'playthrough_id' => $playthrough,
            ];
            $name = trim(strval($row['display_name'] ?? ''));
            if ($name !== '') {
                $entry['display_name'] = function_exists('mb_substr')
                    ? mb_substr($name, 0, 128, 'UTF-8')
                    : substr($name, 0, 128);
            }
            $result[] = $entry;
        }

        return $result;
    }

    /** Canonical key map (FORMID|plugin_lower|playthrough_id => true) for deactivated actors in this playthrough/session. @return array<string, bool> */
    public function deactivatedActorKeys(string $playthroughId, ?string $sessionId = null, ?int $generation = null): array
    {
        $keys = [];
        foreach ($this->deactivatedActorsForPlaythrough($playthroughId, $sessionId, $generation) as $actor) {
            $keys[strtoupper($actor['form_id']).'|'.strtolower($actor['origin_plugin']).'|'.$actor['playthrough_id']] = true;
        }

        return $keys;
    }

    /** Display names of manually deactivated NPCs scoped to a single playthrough (fails closed when unscoped). @return list<string> */
    public function deactivatedNpcNames(?string $playthroughId = null): array
    {
        $playthroughId = $playthroughId !== null ? trim($playthroughId) : '';
        if ($playthroughId === '') {
            return [];
        }
        try {
            $rows = $this->connection()->fetchFirstColumn(
                "SELECT DISTINCT n.npc_name
                   FROM public.core_npc n
                   LEFT JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
                  WHERE jsonb_typeof(n.metadata) = 'object'
                    AND n.metadata->'activation'->>'reason' = 'manual_off'
                    AND n.metadata->'activation'->>'active' = 'false'
                    AND (a.playthrough_id = ? OR n.scope_playthrough_id = ?)",
                [$playthroughId, $playthroughId]
            );

            return array_values(array_filter(array_map('strval', $rows), static fn (string $n): bool => trim($n) !== ''));
        } catch (\Throwable) {
            return [];
        }
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractActorActivation> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractActorActivation::class)->findBy([], ['sessionId' => 'ASC', 'generation' => 'ASC', 'actorIdentityId' => 'ASC'], max(1, $limit)));
    }

    /** @return array<string, mixed> */
    private static function decodeMetadataObject(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && !array_is_list($decoded)) {
                return $decoded;
            }
        }

        return [];
    }
}
