<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Managers\ConfigManager\ConfigManager;

/** Finds, keeps or deletes the history recorded after a loaded save. */
final class HistoryRollbackDao
{
    use UsesEntityManager;

    /** One Keep watermark per playthrough, one pending or spent offer per session. */
    private const KEPT_SCOPE = 'save_rollback';
    private const OFFER_SCOPE = 'save_rollback_offer';

    /** Bound both the offered history and the final deletion including dependants. */
    private const MAX_DELETED_ROWS = 200_000;

    /** Rounds of the reference closure; the schema's longest reference chain is far shorter. */
    private const MAX_ROUNDS = 32;
    private const GAMETS_PER_DAY = 10_000_000;

    /** Pin the load and its actual saved context, even when a Keep masks a change in the anchor's frontier. */
    private function lockAnchor(string $sessionId, int $generation, string $playthroughId, string $runtimeVariant): ?array
    {
        $anchorInt = static fn (string $field): string => "CASE WHEN first.anchor->>'{$field}' ~ '^[1-9][0-9]{0,15}$'
            THEN (first.anchor->>'{$field}')::bigint END";
        $row = $this->connection()->fetchAssociative(
            "SELECT jsonb_build_array(first.snapshot_sequence, a.session_id, a.generation, a.snapshot_sequence, a.history_event_id)::text AS anchor,
                    GREATEST(a.history_event_id, COALESCE((SELECT CASE WHEN k.config_value ~ '^[0-9]{1,16}$' THEN k.config_value::bigint END
                    FROM public.core_config_setting k WHERE k.scope = :scope AND k.config_key = r.playthrough_id), 0)) AS frontier
               FROM public.core_runtime_session r
               JOIN LATERAL (SELECT c.snapshot_sequence, CASE WHEN c.history_parent IS DISTINCT FROM 'null'::jsonb
                        THEN c.context_payload->'loaded_context' END AS anchor FROM public.core_runtime_context c
                     WHERE c.session_id = r.session_id AND c.generation = r.active_generation AND c.playthrough_id = r.playthrough_id
                     ORDER BY c.snapshot_sequence LIMIT 1 FOR SHARE OF c) first ON jsonb_typeof(first.anchor) = 'object'
               JOIN public.core_runtime_context a ON a.session_id = first.anchor->>'session_id'
                    AND a.generation = ({$anchorInt('generation')}) AND a.snapshot_sequence = ({$anchorInt('context_sequence')})
                    AND a.playthrough_id = r.playthrough_id AND a.history_event_id IS NOT NULL
               JOIN public.core_runtime_session ar ON ar.session_id = a.session_id AND ar.runtime_variant = r.runtime_variant
              WHERE r.session_id = :session AND r.active_generation = :generation AND r.playthrough_id = :playthrough AND r.state = 'active'
                AND r.runtime_variant = :variant AND jsonb_exists(r.capabilities, 'session.save_rollback')
                AND jsonb_exists(r.capabilities, 'context.saved_anchor')
              FOR SHARE OF r, ar, a",
            ['scope' => self::KEPT_SCOPE, 'session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId,
                'variant' => $runtimeVariant]
        );

        return $row === false ? null : ['anchor' => $row['anchor'], 'frontier' => (int) $row['frontier']];
    }

    /**
     * Fingerprint the ordered IDs, including gaps. On Delete the very same locked tuples seed the closure.
     * A later statement must never select the range again under READ COMMITTED.
     *
     * @return array{events: int, through: int, ids_sha256: string}
     */
    private function selection(string $sessionId, int $generation, string $playthroughId, string $runtimeVariant,
        int $frontier, ?int $through, string $decision): array
    {
        $parameters = ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId,
            'variant' => $runtimeVariant, 'frontier' => $frontier];
        if ($through !== null) $parameters['through'] = $through;
        $lock = match ($decision) {
            'check' => '',
            'keep' => ' FOR SHARE OF s',
            'delete' => ' FOR UPDATE OF h FOR SHARE OF s',
        };
        $sql = 'WITH selected AS MATERIALIZED (
            SELECT h.id, h.ctid AS row_id FROM public.core_history_event h
            JOIN public.core_runtime_session s ON s.session_id = h.session_id AND s.runtime_variant = :variant
            WHERE h.playthrough_id = :playthrough AND h.id > :frontier'.($through !== null ? ' AND h.id <= :through' : '').'
              AND NOT (h.session_id = :session AND h.generation = :generation)
            ORDER BY h.id LIMIT '.(self::MAX_DELETED_ROWS + 1).$lock.')';
        if ($decision === 'delete') {
            $set = self::setName('core_history_event');
            $this->connection()->executeStatement('CREATE TEMP TABLE '.$set.' (row_id tid PRIMARY KEY, id bigint UNIQUE NOT NULL) ON COMMIT DROP');
            $sql .= ', seeded AS (INSERT INTO '.$set.' (row_id, id) SELECT row_id, id FROM selected)';
        }
        $row = $this->connection()->fetchAssociative($sql."
            SELECT count(*) AS events, COALESCE(max(id), 0) AS through,
                   encode(sha256(convert_to(string_agg(id::text, ',' ORDER BY id), 'UTF8')), 'hex') AS ids_sha256
              FROM selected", $parameters);

        return ['events' => (int) $row['events'], 'through' => (int) $row['through'], 'ids_sha256' => (string) $row['ids_sha256']];
    }

    /**
     * Computes rollback span, memory count, and whether SAVE_ROLLBACK_PROMPT_DAYS says to delete silently.
     * Threshold == 0 always deletes silently; span < threshold deletes silently;
     * span >= threshold (or missing game time when threshold > 0) offers the prompt.
     *
     * @return array{silent_delete: bool, days: float, memories: int}
     */
    private function rollbackSummary(string $sessionId, int $generation, string $playthroughId, string $runtimeVariant, array $anchor, int $through): array
    {
        $configured = ConfigManager::shared()->effective('SAVE_ROLLBACK_PROMPT_DAYS');
        $thresholdDays = max(0.0, is_numeric($configured) ? (float) $configured : 1.0);
        $thresholdTicks = (int) round($thresholdDays * self::GAMETS_PER_DAY);
        $gamets = static fn (string $row): string => "CASE WHEN {$row}.event_payload->>'gamets' ~ '^[0-9]{1,18}$' THEN ({$row}.event_payload->>'gamets')::bigint END";
        $savedId = (int) json_decode($anchor['anchor'], true, 4, JSON_THROW_ON_ERROR)[4];
        $params = [
            'saved' => $savedId,
            'variant' => $runtimeVariant,
            'playthrough' => $playthroughId,
            'frontier' => $anchor['frontier'],
            'through' => $through,
            'session' => $sessionId,
            'generation' => $generation,
        ];
        $span = $this->connection()->fetchOne(
            "SELECT max({$gamets('h')}) - (SELECT {$gamets('saved')} FROM public.core_history_event saved WHERE saved.id = :saved)
               FROM public.core_history_event h
               JOIN public.core_runtime_session s ON s.session_id = h.session_id AND s.runtime_variant = :variant
              WHERE h.playthrough_id = :playthrough AND h.id > :frontier AND h.id <= :through
                AND NOT (h.session_id = :session AND h.generation = :generation)",
            $params
        );
        $hasSpan = is_numeric($span);
        $spanTicks = $hasSpan ? (int) $span : null;
        $days = ($spanTicks !== null && $spanTicks > 0) ? round($spanTicks / self::GAMETS_PER_DAY, 1) : 0.0;
        $silentDelete = $thresholdTicks <= 0 || ($spanTicks !== null && $spanTicks < $thresholdTicks);
        if ($silentDelete) {
            return ['silent_delete' => true, 'days' => $days, 'memories' => 0];
        }
        $memories = (int) $this->connection()->fetchOne(
            "SELECT count(DISTINCT b.id)
               FROM public.core_memory_batch b
               JOIN public.core_runtime_session sr ON sr.session_id = b.session_id AND sr.runtime_variant = :variant
              WHERE b.playthrough_id = :playthrough
                AND EXISTS (SELECT 1 FROM public.core_memory_summary ms WHERE ms.batch_id = b.id)
                AND EXISTS (
                    SELECT 1 FROM public.core_memory_batch_source d
                    JOIN public.core_history_event h ON h.id = d.history_event_id
                    JOIN public.core_runtime_session s ON s.session_id = h.session_id AND s.runtime_variant = :variant
                   WHERE d.batch_id = b.id
                     AND h.playthrough_id = :playthrough AND h.id > :frontier AND h.id <= :through
                     AND NOT (h.session_id = :session AND h.generation = :generation)
                )",
            [
                'variant' => $runtimeVariant,
                'playthrough' => $playthroughId,
                'frontier' => $anchor['frontier'],
                'through' => $through,
                'session' => $sessionId,
                'generation' => $generation,
            ]
        );

        return ['silent_delete' => false, 'days' => $days, 'memories' => max(0, $memories)];
    }

    /** Raises the playthrough's Keep watermark to $through; a lower value never replaces a higher one. */
    private function keep(string $playthroughId, int $through): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO public.core_config_setting (scope, config_key, config_value) VALUES (?, ?, ?)
             ON CONFLICT (scope, config_key) DO UPDATE SET config_value = CASE
                 WHEN public.core_config_setting.config_value ~ '^[0-9]{1,16}$'
                     AND public.core_config_setting.config_value::bigint >= EXCLUDED.config_value::bigint
                 THEN public.core_config_setting.config_value ELSE EXCLUDED.config_value END, updated_at = CURRENT_TIMESTAMP",
            [self::KEPT_SCOPE, $playthroughId, (string) $through]
        );
    }

    /** Retain only the spent generation so a replayed check cannot issue a replacement offer. */
    private function consumeOffer(string $sessionId, int $generation, string $pending): bool
    {
        $claimed = $this->connection()->executeStatement(
            "UPDATE public.core_config_setting SET config_value = ?, updated_at = clock_timestamp() AT TIME ZONE 'UTC'
              WHERE scope = ? AND config_key = ? AND config_value = ?
                AND updated_at > (clock_timestamp() AT TIME ZONE 'UTC') - INTERVAL '1 hour'",
            [json_encode(['generation' => $generation], JSON_THROW_ON_ERROR), self::OFFER_SCOPE, $sessionId, $pending]
        );

        return (int) $claimed === 1;
    }

    /**
     * Each root costs at least one source, publication, control or approval row. A writer can already
     * hold the actor lock while waiting for our history tuple, so never wait here. Read frozen copies
     * in later statements under the same transaction lock as MemoryBatchDao::lockActorMemory().
     */
    private function lockNarrativeActors(int $remaining): ?string
    {
        $connection = $this->connection();
        $history = self::setName('core_history_event');
        $connection->executeStatement('CREATE TEMP TABLE pg_temp.rb_actors (actor_id bigint NOT NULL) ON COMMIT DROP');
        $roots = $connection->executeStatement("INSERT INTO pg_temp.rb_actors
            SELECT b.actor_identity_id FROM public.core_memory_batch_source d
            JOIN public.core_memory_batch b ON b.id=d.batch_id JOIN {$history} h ON h.id=d.history_event_id
            UNION ALL
            SELECT i.actor_identity_id FROM public.core_middleterm_result r
            JOIN public.core_middleterm_input i ON i.id=r.input_id JOIN {$history} h ON h.id=r.history_event_id
            UNION ALL
            SELECT i.actor_identity_id FROM public.core_middleterm_control_revision c
            JOIN public.core_middleterm_result r ON r.history_event_id=c.narrative_id
            JOIN public.core_middleterm_input i ON i.id=r.input_id JOIN {$history} h ON h.id=c.history_event_id
            UNION ALL
            SELECT a.actor_identity_id FROM public.core_middleterm_regeneration_approval a
            JOIN {$history} h ON h.id=a.history_event_id
            UNION ALL
            SELECT m.actor_identity_id FROM public.core_npc_editor_memory m
            JOIN {$history} h ON h.id=m.history_event_id LIMIT ".($remaining + 1));
        if ($roots > $remaining) return 'too_large';
        if ($connection->fetchOne("WITH actors AS MATERIALIZED (SELECT DISTINCT actor_id FROM pg_temp.rb_actors ORDER BY actor_id)
            SELECT 1 FROM actors WHERE NOT pg_try_advisory_xact_lock(hashtextextended('synth-memory:' || actor_id::text, 0)) LIMIT 1")) {
            return 'stale';
        }

        return null;
    }

    /** Lock only a bounded set, after discovery. A changed tuple or a busy publisher vetoes Delete. */
    private function pinSet(string $table, string $key = 'id'): bool
    {
        $set = self::setName($table);

        return $this->connection()->fetchOne("SELECT 1 WHERE (SELECT count(*) FROM {$set}) <> (
            SELECT count(*) FROM (SELECT {$key} FROM public.{$table}
                WHERE ctid=ANY(ARRAY(SELECT row_id FROM {$set})) ORDER BY {$key} FOR UPDATE SKIP LOCKED) pinned
            )") === false;
    }

    /** An unadopted approval also publishes the reviewed text, including resolved replacements. */
    private function retainsApproval(): bool
    {
        $history = self::setName('core_history_event');
        $summaries = self::setName('core_memory_summary');

        return $this->connection()->fetchOne(MemoryHistorySql::middletermApprovals()."
            SELECT 1 FROM public.core_middleterm_regeneration_approval a
            CROSS JOIN LATERAL (SELECT a.approval_payload->'plan' AS plan) frozen
            WHERE a.actor_identity_id IN (SELECT actor_id FROM pg_temp.rb_actors)
              AND NOT EXISTS (SELECT 1 FROM {$history} offered WHERE offered.id=a.history_event_id)
              AND (NOT EXISTS (SELECT 1 FROM regeneration_receipts valid WHERE valid.history_event_id=a.history_event_id)
                OR (plan#>>'{target,control_revision}' ~ '^(0|[1-9][0-9]{0,18})$') IS NOT TRUE
                OR (plan#>>'{target,content_revision}' ~ '^(0|[1-9][0-9]{0,18})$') IS NOT TRUE
                OR (plan->'prior' = 'null'::jsonb OR (plan#>>'{prior,history_event_id}' ~ '^[1-9][0-9]{0,18}$'
                    AND COALESCE(plan#>>'{prior,content_revision}','0') ~ '^(0|[1-9][0-9]{0,18})$')) IS NOT TRUE
                OR EXISTS (SELECT 1 FROM {$history} marker WHERE marker.id::text IN (
                    plan#>>'{prior,history_event_id}', plan#>>'{prior,content_revision}',
                    plan#>>'{target,control_revision}', plan#>>'{target,content_revision}'))
                OR CASE WHEN jsonb_typeof(plan->'sources')='array' THEN
                    CASE WHEN jsonb_array_length(plan->'sources') BETWEEN 1 AND 100 THEN EXISTS (
                        SELECT 1 FROM jsonb_array_elements(plan->'sources') src
                        WHERE (src->>'id' ~ '^[1-9][0-9]{0,18}$') IS NOT TRUE
                           OR src->>'id' IN (SELECT s.id::text FROM public.core_memory_summary s
                               JOIN {$summaries} removed ON removed.row_id=s.ctid))
                    ELSE true END
                ELSE true END)
            LIMIT 1") !== false;
    }

    /**
     * A prior diary edit has no FK from its frozen readers. Pin the same binding as
     * synth_diary_lock_binding() before discovery. One shared setting is enough to
     * exclude player/narrator capture. Missing or busy bindings are ambiguous.
     */
    private function pinDiaryBindings(int $remaining): ?string
    {
        $history = self::setName('core_history_event');
        $row = $this->connection()->fetchAssociative("WITH edits AS MATERIALIZED (
                SELECT i.actor_identity_id,i.diary_role FROM public.core_diary_control_revision c
                JOIN {$history} h ON h.id=c.history_event_id
                JOIN public.core_diary_result r ON r.history_event_id=c.diary_id
                JOIN public.core_diary_input i ON i.id=r.input_id
                WHERE c.control_payload->>'action'='edit'
                  AND NOT EXISTS (SELECT 1 FROM {$history} prior WHERE prior.id=c.diary_id)
                LIMIT ".($remaining + 1)."
            ), npcs AS MATERIALIZED (
                SELECT n.actor_identity_id FROM public.core_npc n
                WHERE n.actor_identity_id IN (SELECT actor_identity_id FROM edits WHERE diary_role='npc')
                ORDER BY n.id FOR UPDATE OF n SKIP LOCKED
            ), settings AS MATERIALIZED (
                SELECT s.scope FROM public.core_config_setting s
                WHERE s.scope IN ('player','narrator') AND s.scope IN (SELECT diary_role FROM edits)
                  AND s.config_key IN ('diary_enabled','diary_connector_id')
                ORDER BY s.scope,s.config_key FOR UPDATE OF s SKIP LOCKED
            )
            SELECT count(*) AS edits, count(*) FILTER (WHERE CASE WHEN diary_role='npc'
                THEN NOT EXISTS (SELECT 1 FROM npcs n WHERE n.actor_identity_id=e.actor_identity_id)
                ELSE NOT EXISTS (SELECT 1 FROM settings s WHERE s.scope=e.diary_role) END) AS missing FROM edits e");
        if ($row === false || (int) $row['missing'] > 0) return 'stale';

        return (int) $row['edits'] > $remaining ? 'too_large' : null;
    }

    /** A worker can run between transactions. Only an unclaimed queue row or a finished job is safe. */
    private function pinJobs(string $playthroughId, string $runtimeVariant): bool
    {
        if (!$this->pinSet('core_worker_job')) return false;
        $jobs = self::setName('core_worker_job');
        $inputs = self::setName('core_diary_input');

        return $this->connection()->fetchOne("SELECT 1 FROM public.core_worker_job j
            JOIN {$jobs} removed ON removed.row_id=j.ctid
            LEFT JOIN public.core_runtime_session r ON r.session_id=j.session_id
            LEFT JOIN public.core_actor_identity actor ON actor.id=j.actor_identity_id
            LEFT JOIN public.core_memory_batch b ON b.id=j.memory_batch_id
            LEFT JOIN public.core_diary_input i ON i.id=j.diary_input_id
            LEFT JOIN public.core_diary_job_result cp ON cp.job_id=j.id
            WHERE r.runtime_variant IS DISTINCT FROM ? OR actor.playthrough_id IS DISTINCT FROM ?
               OR (j.memory_batch_id IS NOT NULL AND (j.job_type<>'memory' OR b.id IS NULL
                   OR j.actor_identity_id IS DISTINCT FROM b.actor_identity_id))
               OR j.state NOT IN ('pending','ready','failed','cancelled','stale')
               OR j.lease_until > NOW()
               OR (j.state='pending' AND (j.lease_token IS NOT NULL OR j.lease_until IS NOT NULL))
               OR ((j.job_type='diary' OR j.diary_input_id IS NOT NULL OR cp.job_id IS NOT NULL) AND (
                   j.job_type<>'diary' OR NOT EXISTS (SELECT 1 FROM {$inputs} d WHERE d.row_id=i.ctid)
                   OR (j.session_id,j.generation,j.request_id,j.actor_identity_id)
                       IS DISTINCT FROM (i.session_id,i.generation,i.request_id,i.actor_identity_id)
                   OR (cp.job_id IS NOT NULL AND cp.input_sha256 IS DISTINCT FROM i.input_sha256)))
            LIMIT 1", [$runtimeVariant, $playthroughId]) === false;
    }

    /**
     * The v2 answer echoes only through. Never issue two different selections to one load, even after consumption.
     * Order the playthrough lock before session/anchor, offer, history, then dependent rows. All locks and
     * the spent marker share the transaction with the watermark or the entire deletion.
     *
     * @return array{status: string, events?: int, through?: int, deleted?: array<string, int>}
     */
    public function resolve(string $sessionId, int $generation, string $playthroughId, string $runtimeVariant,
        string $decision, ?int $through): array
    {
        if (!in_array($decision, ['check', 'keep', 'delete'], true) || (($decision === 'check') !== ($through === null))) {
            throw new \InvalidArgumentException('Invalid save rollback decision');
        }
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $sessionId, $generation, $playthroughId, $runtimeVariant,
            $decision, $through): array {
            if ($decision === 'delete') {
                // An edit can commit while we wait for history. Its archive must be visible afterwards.
                if ($connection->fetchOne('SHOW transaction_isolation') !== 'read committed') {
                    return ['status' => 'stale'];
                }
                $connection->executeStatement("SET LOCAL lock_timeout = '10s'");
                $connection->executeStatement("SET LOCAL statement_timeout = '60s'");
            }
            $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthroughId]);
            $anchor = $this->lockAnchor($sessionId, $generation, $playthroughId, $runtimeVariant);
            if ($anchor === null) return ['status' => $decision === 'check' ? 'no_saved_anchor' : 'stale'];

            $owner = ['session' => $sessionId, 'playthrough' => $playthroughId, 'variant' => $runtimeVariant] + $anchor;
            $slot = $connection->fetchAssociative(
                "SELECT config_value, CASE WHEN updated_at > (clock_timestamp() AT TIME ZONE 'UTC') - INTERVAL '1 hour'
                        THEN 1 ELSE 0 END AS fresh
                   FROM public.core_config_setting WHERE scope = ? AND config_key = ? FOR UPDATE",
                [self::OFFER_SCOPE, $sessionId]
            );
            $offer = $slot === false ? null : json_decode((string) $slot['config_value'], true, 8);
            if ($slot !== false && (!is_int($offer['generation'] ?? null) || $offer['generation'] > $generation)) {
                return ['status' => 'stale'];
            }
            $sameGeneration = ($offer['generation'] ?? null) === $generation;
            if ($sameGeneration) {
                if ((int) $slot['fresh'] !== 1 || ($offer['owner'] ?? null) !== $owner
                    || !is_int($offer['selection']['through'] ?? null)
                    || ($through !== null && $through !== $offer['selection']['through'])) {
                    return ['status' => 'stale'];
                }
                // A repeated check can replay only the original range without extending its lifetime.
                $through = $offer['selection']['through'];
            } elseif ($decision !== 'check') {
                return ['status' => 'stale'];
            }

            if ($decision === 'keep') {
                // A writer can reserve a lower sequence ID and commit it late. Drain inserts before taking the
                // comparison snapshot and hold them only through the watermark write. Delete uses exact tuples.
                $connection->executeStatement('LOCK TABLE public.core_history_event IN SHARE MODE');
            }
            $selection = $this->selection($sessionId, $generation, $playthroughId, $runtimeVariant, $anchor['frontier'], $through, $decision);
            if ($sameGeneration && $offer['selection'] !== $selection) return ['status' => 'stale'];
            if ($selection['events'] === 0) return ['status' => 'no_later_history'];
            if ($selection['events'] > self::MAX_DELETED_ROWS || $selection['through'] > 9007199254740991) {
                return ['status' => 'too_large'];
            }
            if ($decision === 'check') {
                if (!$sameGeneration) {
                    $summary = $this->rollbackSummary($sessionId, $generation, $playthroughId, $runtimeVariant, $anchor, $selection['through']);
                    if ($summary['silent_delete']) {
                        if ($connection->fetchOne('SHOW transaction_isolation') !== 'read committed') {
                            return ['status' => 'stale'];
                        }
                        $connection->executeStatement("SET LOCAL lock_timeout = '10s'");
                        $connection->executeStatement("SET LOCAL statement_timeout = '60s'");
                        $locked = $this->selection($sessionId, $generation, $playthroughId, $runtimeVariant, $anchor['frontier'], $selection['through'], 'delete');
                        if ($locked['events'] === 0) return ['status' => 'no_later_history'];
                        if ($locked['events'] > self::MAX_DELETED_ROWS) return ['status' => 'too_large'];
                        $deleted = $this->deleteSelected($playthroughId, $runtimeVariant, $locked['events'], static fn (): bool => true);
                        if ($deleted['status'] === 'deleted') {
                            return ['status' => 'auto_deleted', 'events' => $locked['events'], 'deleted' => $deleted['deleted']];
                        }
                        return $deleted;
                    }
                    $value = [
                        'generation' => $generation,
                        'owner' => $owner,
                        'selection' => $selection,
                        'days' => $summary['days'],
                        'memories' => $summary['memories'],
                    ];
                    $connection->executeStatement(
                        "INSERT INTO public.core_config_setting (scope, config_key, config_value, updated_at)
                         VALUES (?, ?, ?, clock_timestamp() AT TIME ZONE 'UTC')
                         ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, updated_at = EXCLUDED.updated_at",
                        [self::OFFER_SCOPE, $sessionId, json_encode($value, JSON_THROW_ON_ERROR)]
                    );
                    return [
                        'status' => 'offered',
                        'events' => $selection['events'],
                        'through' => $selection['through'],
                        'days' => $summary['days'],
                        'memories' => $summary['memories'],
                    ];
                }
                return [
                    'status' => 'offered',
                    'events' => $selection['events'],
                    'through' => $selection['through'],
                    'days' => (float) ($offer['days'] ?? 0.0),
                    'memories' => (int) ($offer['memories'] ?? 0),
                ];
            }

            if ($decision === 'keep') {
                if (!$this->consumeOffer($sessionId, $generation, $slot['config_value'])) return ['status' => 'stale'];
                $this->keep($playthroughId, $through);
                return ['status' => 'kept'];
            }

            return $this->deleteSelected($playthroughId, $runtimeVariant, $selection['events'],
                fn (): bool => $this->consumeOffer($sessionId, $generation, $slot['config_value']));
        });
    }

    /**
     * Deletes one abandoned line of play that is still past the newest $keep of its playthrough, as Delete does. "stale" leaves
     * it for a later run: it is in use, no longer surplus, or the player has a rollback offer to answer.
     *
     * @return array{status: string, deleted?: array<string, int>}
     */
    public function prune(string $playthroughId, string $runtimeVariant, string $line, int $keep): array
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $playthroughId, $runtimeVariant, $line, $keep): array {
            if ($connection->fetchOne('SHOW transaction_isolation') !== 'read committed') {
                return ['status' => 'stale'];
            }
            $connection->executeStatement("SET LOCAL lock_timeout = '2s'");
            $connection->executeStatement("SET LOCAL statement_timeout = '60s'");
            $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthroughId]);
            if ($connection->fetchOne("SELECT 1 FROM public.core_config_setting WHERE scope = ?
                AND updated_at > (clock_timestamp() AT TIME ZONE 'UTC') - INTERVAL '1 hour'
                AND config_value LIKE '{%' AND config_value::jsonb#>>'{owner,playthrough}' = ? LIMIT 1", [self::OFFER_SCOPE, $playthroughId])) {
                return ['status' => 'stale'];
            }
            // Worked out again under the lock: a load may have made the line known since the caller looked.
            $row = array_values(array_filter(TimelineBranchDao::using($this->entityManager)->surplus($keep), static fn (array $row): bool =>
                [$row['playthrough_id'], $row['runtime_variant'], $row['id']] === [$playthroughId, $runtimeVariant, $line]))[0] ?? null;
            if ($row === null) return ['status' => 'stale'];

            $set = self::setName('core_history_event');
            $connection->executeStatement('CREATE TEMP TABLE '.$set.' (row_id tid PRIMARY KEY, id bigint UNIQUE NOT NULL) ON COMMIT DROP');
            $events = (int) $connection->executeStatement('INSERT INTO '.$set.' (row_id, id)
                SELECT h.ctid, h.id FROM public.core_history_event h
                JOIN jsonb_to_recordset(CAST(:parts AS jsonb)) AS part(s text, g bigint, event bigint)
                    ON h.session_id = part.s AND h.generation = part.g AND h.id > part.event
                WHERE h.playthrough_id = :playthrough AND h.id <= :through
                ORDER BY h.id LIMIT '.(self::MAX_DELETED_ROWS + 1).' FOR UPDATE OF h',
                ['parts' => json_encode($row['parts'], JSON_THROW_ON_ERROR), 'playthrough' => $playthroughId, 'through' => $row['through']]);
            if ($events === 0) return ['status' => 'stale'];
            if ($events > self::MAX_DELETED_ROWS) return ['status' => 'too_large'];

            return $this->deleteSelected($playthroughId, $runtimeVariant, $events, static fn (): bool => true,
                array_map(static fn (array $part): string => $part['s'].'/'.$part['g'], $row['parts']));
        });
    }

    /**
     * Marks a specific abandoned timeline line as kept in Control Panel > Other Timelines by raising the playthrough's
     * Keep watermark to the line's newest event.
     *
     * @return array{status: string, id?: string, playthrough_id?: string, through?: int}
     */
    public function keepTimeline(string $playthroughId, string $runtimeVariant, string $line): array
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $playthroughId, $runtimeVariant, $line): array {
            $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthroughId]);
            $row = TimelineBranchDao::using($this->entityManager)->findLine($playthroughId, $runtimeVariant, $line);
            if ($row === null) return ['status' => 'not_found'];
            $through = (int) $row['through'];
            $this->keep($playthroughId, $through);

            return ['status' => 'kept', 'id' => $line, 'playthrough_id' => $playthroughId, 'through' => $through];
        });
    }

    /**
     * Deletes a specific abandoned timeline line from Control Panel > Other Timelines, reusing the exact reference-closure
     * deletion used by Delete and prune(). Refuses if the line is no longer abandoned, has a selected bookmark, or the
     * playthrough has an open in-game rollback offer.
     *
     * @return array{status: string, deleted?: array<string, int>}
     */
    public function deleteTimeline(string $playthroughId, string $runtimeVariant, string $line): array
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $playthroughId, $runtimeVariant, $line): array {
            if ($connection->fetchOne('SHOW transaction_isolation') !== 'read committed') {
                return ['status' => 'stale'];
            }
            $connection->executeStatement("SET LOCAL lock_timeout = '5s'");
            $connection->executeStatement("SET LOCAL statement_timeout = '60s'");
            $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthroughId]);
            if ($connection->fetchOne("SELECT 1 FROM public.core_config_setting WHERE scope = ?
                AND updated_at > (clock_timestamp() AT TIME ZONE 'UTC') - INTERVAL '1 hour'
                AND config_value LIKE '{%' AND config_value::jsonb#>>'{owner,playthrough}' = ? LIMIT 1", [self::OFFER_SCOPE, $playthroughId])) {
                return ['status' => 'stale'];
            }
            $row = TimelineBranchDao::using($this->entityManager)->findLine($playthroughId, $runtimeVariant, $line);
            if ($row === null) return ['status' => 'not_found'];
            if (!empty($row['selected'])) return ['status' => 'in_use'];

            $set = self::setName('core_history_event');
            $connection->executeStatement('CREATE TEMP TABLE '.$set.' (row_id tid PRIMARY KEY, id bigint UNIQUE NOT NULL) ON COMMIT DROP');
            $events = (int) $connection->executeStatement('INSERT INTO '.$set.' (row_id, id)
                SELECT h.ctid, h.id FROM public.core_history_event h
                JOIN jsonb_to_recordset(CAST(:parts AS jsonb)) AS part(s text, g bigint, event bigint)
                    ON h.session_id = part.s AND h.generation = part.g AND h.id > part.event
                WHERE h.playthrough_id = :playthrough AND h.id <= :through
                ORDER BY h.id LIMIT '.(self::MAX_DELETED_ROWS + 1).' FOR UPDATE OF h',
                ['parts' => json_encode($row['parts'], JSON_THROW_ON_ERROR), 'playthrough' => $playthroughId, 'through' => $row['through']]);
            if ($events === 0) return ['status' => 'stale'];
            if ($events > self::MAX_DELETED_ROWS) return ['status' => 'too_large'];

            return $this->deleteSelected($playthroughId, $runtimeVariant, $events, static fn (): bool => true,
                array_map(static fn (array $part): string => $part['s'].'/'.$part['g'], $row['parts']));
        });
    }

    /**
     * Deletes the selected history rows (the core_history_event set) and everything that depends on them, inside the caller's
     * transaction. $claim runs just before the first delete and can still refuse. $loads ("session/generation") limits the
     * pending game undos it retires; null retires them all.
     *
     * @param list<string>|null $loads
     * @return array{status: string, deleted?: array<string, int>}
     */
    private function deleteSelected(string $playthroughId, string $runtimeVariant, int $events, \Closure $claim, ?array $loads = null): array
    {
        $connection = $this->connection();
        $only = $loads === null ? null : json_encode($loads, JSON_THROW_ON_ERROR);
        $sets = ['core_history_event' => true];
        $history = self::setName('core_history_event');
        // A web/CLI undo marks its archive and restores context in one statement. Wait before
        // sampling context so a winning undo is included, or hold the archive until retirement.
        $archives = $connection->fetchFirstColumn("SELECT a.id FROM public.core_event_removal a
            WHERE a.channel IN ('web','cli') AND a.restored_at IS NULL AND EXISTS (
                SELECT 1 FROM jsonb_array_elements(a.event_rows) e
                JOIN public.core_history_event h ON h.eventlog_rowid=(e->>'rowid')::bigint
                JOIN {$history} offered ON offered.id=h.id
            ) ORDER BY a.id FOR UPDATE OF a");
        $summaries = self::setName('core_memory_summary');
        $remaining = self::MAX_DELETED_ROWS - $events;
        // Stop at one overflow row, before sorting for locks. The same budget covers every FK round.
        $seed = function (string $table, string $select, array $parameters = []) use ($connection, &$sets, &$remaining): bool {
            $set = self::setName($table);
            $connection->executeStatement("CREATE TEMP TABLE {$set} (row_id tid PRIMARY KEY) ON COMMIT DROP");
            $remaining -= (int) $connection->executeStatement("INSERT INTO {$set} (row_id) ".$select.' LIMIT '.($remaining + 1), $parameters);
            $sets[$table] = true;

            return $remaining >= 0;
        };
        if ($connection->fetchOne("SELECT to_regclass('public.core_context_event')") !== null
            && !$seed('core_context_event', "SELECT e.ctid FROM public.core_context_event e WHERE e.rowid IN
                (SELECT h.eventlog_rowid FROM public.core_history_event h JOIN {$history} offered ON offered.id=h.id)")) {
            return ['status' => 'too_large'];
        }

        $refusal = $this->lockNarrativeActors($remaining);
        if ($refusal !== null) return ['status' => $refusal];
        // Only copies owned by this marker and playthrough may enter the fixed set. The FK
        // closure vetoes an extra recipient, including one under a non-editor event.
        if (!$seed('core_npc_editor_memory', "SELECT m.ctid FROM public.core_npc_editor_memory m
            JOIN {$history} offered ON offered.id=m.history_event_id
            JOIN public.core_history_event h ON h.id=offered.id
            JOIN public.core_actor_identity a ON a.id=m.actor_identity_id AND a.playthrough_id=h.playthrough_id
            JOIN public.core_context_event e ON e.rowid=h.eventlog_rowid AND to_jsonb(e)=h.event_payload
            WHERE h.request_id IS NULL AND e.type='npc_editor' AND e.delivery_state='derived'
              AND e.sess=h.playthrough_id AND e.synth_session_id=h.session_id AND e.synth_generation=h.generation
              AND e.synth_context_sequence=h.context_sequence AND e.synth_request_id IS NULL
              AND e.data IN ('Private event','Private sighting') AND e.people='' AND e.party='' AND e.location=''
              AND e.utterance_id IS NULL AND e.gamets>0")) {
            return ['status' => 'too_large'];
        }
        if (!$this->pinSet('core_npc_editor_memory', 'history_event_id, actor_identity_id')) return ['status' => 'stale'];
        // Stream only descendants of affected batches. A sort or join above the recursion would
        // exhaust the graph before LIMIT. Pin the resulting bounded set in a separate statement.
        if (!$seed('core_memory_batch', "WITH RECURSIVE affected AS (
                SELECT b.id,b.actor_identity_id,b.ctid AS row_id FROM public.core_memory_batch b
                JOIN public.core_runtime_session r ON r.session_id=b.session_id
                WHERE b.playthrough_id=:playthrough AND r.runtime_variant=:variant
                  AND b.actor_identity_id IN (SELECT actor_id FROM pg_temp.rb_actors)
                  AND EXISTS (SELECT 1 FROM public.core_memory_batch_source d
                    JOIN {$history} h ON h.id=d.history_event_id WHERE d.batch_id=b.id)
                UNION
                SELECT b.id,b.actor_identity_id,b.ctid FROM affected parent
                JOIN LATERAL (
                    SELECT batch_id FROM public.core_memory_batch_rebuild WHERE root_batch_id=parent.id
                    UNION ALL
                    SELECT d.batch_id FROM public.core_memory_summary s
                    JOIN public.core_memory_batch_summary_source d ON d.summary_id=s.id WHERE s.batch_id=parent.id
                ) edge ON true
                JOIN public.core_memory_batch b ON b.id=edge.batch_id AND b.actor_identity_id=parent.actor_identity_id
                JOIN public.core_runtime_session r ON r.session_id=b.session_id
                WHERE b.playthrough_id=:playthrough AND r.runtime_variant=:variant
            ) SELECT row_id FROM affected", ['playthrough' => $playthroughId, 'variant' => $runtimeVariant])) {
            return ['status' => 'too_large'];
        }
        if (!$this->pinSet('core_memory_batch')) return ['status' => 'stale'];
        if (!$seed('core_memory_summary', 'SELECT s.ctid FROM public.core_memory_summary s
            JOIN public.core_memory_batch b ON b.id=s.batch_id
            WHERE b.ctid=ANY(ARRAY(SELECT row_id FROM '.self::setName('core_memory_batch').'))')) {
            return ['status' => 'too_large'];
        }
        if (!$this->pinSet('core_memory_summary')) return ['status' => 'stale'];
        if (!$seed('core_middleterm_regeneration_approval', "SELECT a.ctid FROM public.core_middleterm_regeneration_approval a
            JOIN public.core_history_event h ON h.id=a.history_event_id AND h.playthrough_id=a.playthrough_id
                AND h.session_id=a.session_id AND h.generation=a.generation
            JOIN {$history} offered ON offered.id=h.id")) {
            return ['status' => 'too_large'];
        }
        if (!$this->pinSet('core_middleterm_regeneration_approval', 'history_event_id')) return ['status' => 'stale'];
        if ($this->retainsApproval()) return ['status' => 'stale'];

        // A prior may be an old narrative with a newly edited body. Only the frozen JSON names
        // that edit. Do not walk back to the narrative's other sources or its original marker.
        if (!$seed('core_middleterm_input', "SELECT i.ctid FROM public.core_middleterm_input i
            JOIN public.core_runtime_session r ON r.session_id=i.session_id
            WHERE r.runtime_variant=? AND i.playthrough_id=? AND i.actor_identity_id IN (SELECT actor_id FROM pg_temp.rb_actors)
              AND (EXISTS (
                    SELECT 1 FROM public.core_middleterm_result result
                    JOIN public.core_middleterm_input prior ON prior.id=result.input_id
                    WHERE result.history_event_id=i.prior_history_event_id AND prior.actor_identity_id=i.actor_identity_id
                      AND prior.playthrough_id=i.playthrough_id AND (result.history_event_id IN (SELECT id FROM {$history})
                        OR EXISTS (SELECT 1 FROM public.core_middleterm_control_revision c
                            JOIN {$history} h ON h.id=c.history_event_id WHERE c.narrative_id=result.history_event_id
                              AND c.history_event_id::text=i.input_payload#>>'{prior,content_revision}')))
                OR (i.regeneration_approval_id,i.actor_identity_id) IN (
                    SELECT history_event_id,actor_identity_id FROM public.core_middleterm_regeneration_approval
                    WHERE ctid=ANY(ARRAY(SELECT row_id FROM ".self::setName('core_middleterm_regeneration_approval').")))
                OR EXISTS (SELECT 1 FROM public.core_middleterm_source d
                    JOIN public.core_memory_summary s ON s.id=d.summary_id
                    JOIN public.core_memory_batch b ON b.id=s.batch_id
                    WHERE d.input_id=i.id AND b.actor_identity_id=i.actor_identity_id
                      AND s.ctid=ANY(ARRAY(SELECT row_id FROM {$summaries}))))", [$runtimeVariant, $playthroughId])) {
            return ['status' => 'too_large'];
        }
        if (!$this->pinSet('core_middleterm_input')) return ['status' => 'stale'];

        $refusal = $this->pinDiaryBindings($remaining);
        if ($refusal !== null) return ['status' => $refusal];
        if (!$seed('core_diary_input', "SELECT i.ctid FROM public.core_diary_input i
            JOIN public.core_runtime_session r ON r.session_id=i.session_id
            JOIN public.core_actor_identity actor ON actor.id=i.actor_identity_id
            JOIN public.core_runtime_context c ON c.session_id=i.session_id AND c.generation=i.generation
                AND c.snapshot_sequence=i.context_sequence AND c.playthrough_id=actor.playthrough_id
            WHERE r.runtime_variant=? AND c.playthrough_id=? AND (
                EXISTS (SELECT 1 FROM public.core_diary_result published
                    JOIN {$history} h ON h.id=published.history_event_id WHERE published.input_id=i.id)
                OR EXISTS (SELECT 1 FROM public.core_diary_input_source d
                    JOIN {$history} h ON h.id=d.history_event_id WHERE d.input_id=i.id)
                OR i.profile_revision_id IN (SELECT id FROM {$history})
                OR EXISTS (SELECT 1 FROM public.core_diary_result result
                    JOIN public.core_diary_input prior ON prior.id=result.input_id
                    WHERE result.history_event_id=i.prior_history_event_id AND prior.actor_identity_id=i.actor_identity_id
                      AND prior.diary_role=i.diary_role AND (result.history_event_id IN (SELECT id FROM {$history})
                        OR EXISTS (SELECT 1 FROM public.core_diary_control_revision edit
                            JOIN {$history} h ON h.id=edit.history_event_id WHERE edit.diary_id=result.history_event_id
                              AND edit.history_event_id::text=i.input_payload#>>'{prior_diary,content_revision}'))))",
            [$runtimeVariant, $playthroughId])) {
            return ['status' => 'too_large'];
        }
        if (!$this->pinSet('core_diary_input')) return ['status' => 'stale'];
        // Even a mismatched actor, prior or variant must veto deletion, never broaden the input set.
        foreach (['core_middleterm_input' => 'prior', 'core_diary_input' => 'prior_diary'] as $table => $prior) {
            $set = self::setName($table);
            if ($connection->fetchOne("SELECT 1 FROM public.{$table} i
                WHERE NOT EXISTS (SELECT 1 FROM {$set} removed WHERE removed.row_id=i.ctid)
                  AND i.input_payload#>>'{{$prior},content_revision}' IN (SELECT id::text FROM {$history}) LIMIT 1")) {
                return ['status' => 'stale'];
            }
        }

        $fixed = $sets;
        // The FK closure takes the owning jobs. Terminal receipts deliberately
        // have no memory_batch_id. Match the exact ready parent and owner, never a session-wide job set.
        if (!$seed('core_worker_job', "SELECT receipt.ctid FROM public.core_memory_batch b
            JOIN public.core_worker_job owner ON owner.memory_batch_id=b.id AND owner.actor_identity_id=b.actor_identity_id
                AND owner.job_type='memory' AND owner.state='ready'
            JOIN public.core_worker_job receipt ON receipt.job_type='memory' AND receipt.state='ready'
                AND receipt.memory_batch_id IS NULL AND receipt.payload->>'schema'='synth.memory.result.v1'
                AND receipt.payload->>'parent_job_id'=owner.id::text AND receipt.payload->>'batch_id'=b.id::text
                AND receipt.session_id=owner.session_id AND receipt.generation=owner.generation
                AND receipt.request_id=owner.request_id AND receipt.turn_id=owner.turn_id
                AND receipt.actor_identity_id=owner.actor_identity_id
            WHERE b.ctid=ANY(ARRAY(SELECT row_id FROM ".self::setName('core_memory_batch').'))')) {
            return ['status' => 'too_large'];
        }
        // Every link must lose its owner too. A survivor must never lose just its evidence.
        $references = [
            ...$this->references(),
            ['core_memory_batch', ['id'], 'core_memory_batch_source', ['batch_id']],
            ['core_memory_batch', ['id'], 'core_memory_batch_rebuild', ['batch_id']],
            ['core_memory_batch', ['id'], 'core_memory_batch_summary_source', ['batch_id']],
            ['core_middleterm_input', ['id'], 'core_middleterm_source', ['input_id']],
            ['core_diary_input', ['id'], 'core_diary_input_source', ['input_id']],
            // Each publication owns a unique input. Reject an out-of-scope input instead of leaving its checkpoint.
            ['core_diary_input', ['id'], 'core_diary_result', ['input_id']],
        ];
        // Only owner markers point back to the fixed history set. Never follow the other sources
        // of a batch, input or publication. A note share, for example, owns a marker distinct from its read.
        foreach ([
            'core_middleterm_replacement' => 'history_event_id',
        ] as $table => $marker) {
            $references[] = ['core_history_event', ['id'], $table, [$marker]];
        }
        for ($round = 0, $added = 1; $added > 0; $round++) {
            if ($round >= self::MAX_ROUNDS) throw new \RuntimeException('save rollback reference closure did not settle');
            $added = 0;
            foreach ($references as [$child, $childColumns, $parent, $parentColumns]) {
                if (!isset($sets[$parent])) continue;
                $set = self::setName($child);
                if (!isset($sets[$child])) {
                    $connection->executeStatement("CREATE TEMP TABLE {$set} (row_id tid PRIMARY KEY) ON COMMIT DROP");
                    $sets[$child] = true;
                }
                $missing = 'SELECT c.ctid FROM public.'.$child.' c WHERE ('.self::columns('c', $childColumns).') IN
                        (SELECT '.self::columns('p', $parentColumns).' FROM public.'.$parent.' p
                          WHERE p.ctid = ANY(ARRAY(SELECT row_id FROM '.self::setName($parent).')))
                    AND NOT EXISTS (SELECT 1 FROM '.$set.' seen WHERE seen.row_id=c.ctid)';
                if (isset($fixed[$child])) {
                    if ($connection->fetchOne($missing.' LIMIT 1') === false) continue;
                    return ['status' => 'stale'];
                }
                $count = (int) $connection->executeStatement("INSERT INTO {$set} (row_id) ".$missing.' LIMIT '.($remaining + 1));
                if ($count > $remaining) return ['status' => 'too_large'];
                $remaining -= $count;
                $added += $count;
            }
        }
        $tables = array_keys($sets);
        $total = self::MAX_DELETED_ROWS - $remaining;
        if (!$this->pinJobs($playthroughId, $runtimeVariant)) return ['status' => 'stale'];
        // A mismatched child receipt must veto deletion rather than outlive its summary.
        if ($connection->fetchOne("SELECT 1 FROM public.core_memory_summary s
            JOIN ".self::setName('core_memory_summary')." removed ON removed.row_id=s.ctid
            WHERE NOT EXISTS (SELECT 1 FROM public.core_worker_job j
                JOIN ".self::setName('core_worker_job')." jobs ON jobs.row_id=j.ctid WHERE j.id=s.job_id)
            LIMIT 1")) return ['status' => 'stale'];
        if (!$claim()) return ['status' => 'stale'];
        if ($archives !== []) {
            $this->retireArchivedEvents($archives);
        }
        $deletes = $counts = [];
        foreach ($tables as $index => $table) {
            $deletes[] = "d{$index} AS (DELETE FROM public.{$table} WHERE ctid = ANY(ARRAY(SELECT row_id FROM ".self::setName($table).')) RETURNING 1)';
            $counts[] = "(SELECT count(*) FROM d{$index}) AS d{$index}";
        }
        $row = $connection->fetchAssociative('WITH '.implode(', ', $deletes).' SELECT '.implode(', ', $counts));
        if ($row === false || array_sum(array_map('intval', $row)) !== $total) {
            throw new \RuntimeException('save rollback dependency changed during deletion');
        }

        $deleted = [];
        foreach ($tables as $index => $table) {
            if ((int) ($row["d{$index}"] ?? 0) > 0) $deleted[$table] = (int) $row["d{$index}"];
        }
        if (($deleted['core_history_event'] ?? 0) !== $events) {
            throw new \RuntimeException('Save rollback history changed during deletion');
        }

        // Deleted pairs are absent from the rollback selection. Retire pending game undos under the same save lock.
        $missed = $connection->fetchOne(
            "WITH pending AS MATERIALIZED (SELECT id FROM public.core_event_removal
             WHERE channel = 'game' AND restored_at IS NULL AND invalidated_at IS NULL
               AND game_archive#>>'{0,history,playthrough_id}' = ?
               AND (CAST(? AS jsonb) IS NULL OR jsonb_exists(CAST(? AS jsonb),
                   concat(game_archive#>>'{0,history,session_id}', '/', game_archive#>>'{0,history,generation}'))) FOR UPDATE),
             retired AS (UPDATE public.core_event_removal SET invalidated_at = clock_timestamp()
                 WHERE id IN (SELECT id FROM pending) RETURNING invalidated_at)
             SELECT (SELECT count(*) FROM pending) - count(invalidated_at) FROM retired", [$playthroughId, $only, $only]);
        if ($missed === false || (int) $missed !== 0) {
            throw new \RuntimeException('Game history undo invalidation failed');
        }

        return ['status' => 'deleted', 'deleted' => $deleted];
    }

    /** Preserve unrelated rows and order in mixed deletes. Empty web/CLI archives cannot be restored.
     * @param list<int|string> $archives
     */
    private function retireArchivedEvents(array $archives): void
    {
        $history = self::setName('core_history_event');
        $changed = $this->connection()->fetchOne(
            "WITH remaining AS MATERIALIZED (
                SELECT a.id, (SELECT jsonb_agg(item ORDER BY n)
                    FROM jsonb_array_elements(a.event_rows) WITH ORDINALITY AS rows(item,n)
                    WHERE NOT EXISTS (SELECT 1 FROM public.core_history_event h
                        JOIN {$history} offered ON offered.id=h.id WHERE h.eventlog_rowid=(item->>'rowid')::bigint)
                ) AS kept FROM public.core_event_removal a WHERE a.id=ANY(CAST(? AS bigint[]))
            ), trimmed AS (
                UPDATE public.core_event_removal a SET event_rows=r.kept, event_count=jsonb_array_length(r.kept)
                FROM remaining r WHERE a.id=r.id AND r.kept IS NOT NULL
                RETURNING a.event_rows=r.kept AND a.event_count=jsonb_array_length(r.kept) AS matched
            ), retired AS (
                DELETE FROM public.core_event_removal a USING remaining r
                WHERE a.id=r.id AND r.kept IS NULL RETURNING a.id
            ) SELECT (SELECT count(*) FROM trimmed WHERE matched) + (SELECT count(*) FROM retired)",
            ['{' . implode(',', $archives) . '}']
        );
        if ((int) $changed !== count($archives)) {
            throw new \RuntimeException('Event Log undo invalidation failed');
        }
    }

    /**
     * Every foreign key between public tables, as [child, child columns, parent, parent columns] in key order. Names are
     * checked before use in SQL.
     *
     * @return list<array{0: string, 1: list<string>, 2: string, 3: list<string>}>
     */
    private function references(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT child.relname AS child, parent.relname AS parent,
                    (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(f.conkey) WITH ORDINALITY k(attnum, ord)
                       JOIN pg_attribute a ON a.attrelid = f.conrelid AND a.attnum = k.attnum) AS child_columns,
                    (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(f.confkey) WITH ORDINALITY k(attnum, ord)
                       JOIN pg_attribute a ON a.attrelid = f.confrelid AND a.attnum = k.attnum) AS parent_columns
               FROM pg_constraint f
               JOIN pg_class child ON child.oid = f.conrelid
               JOIN pg_class parent ON parent.oid = f.confrelid
               JOIN pg_namespace n ON n.oid = child.relnamespace AND n.nspname = 'public'
               JOIN pg_namespace pn ON pn.oid = parent.relnamespace AND pn.nspname = 'public'
              WHERE f.contype = 'f'
              ORDER BY child.relname, f.conname"
        );
        $references = [];
        foreach ($rows as $row) {
            $childColumns = explode(',', (string) $row['child_columns']);
            $parentColumns = explode(',', (string) $row['parent_columns']);
            $names = [(string) $row['child'], (string) $row['parent'], ...$childColumns, ...$parentColumns];
            if (count($childColumns) !== count($parentColumns)
                || array_filter($names, static fn (string $name): bool => preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $name) !== 1) !== []) {
                throw new \RuntimeException('save rollback found an unexpected foreign key name');
            }
            $references[] = [(string) $row['child'], $childColumns, (string) $row['parent'], $parentColumns];
            // A publication reached via another FK still needs its own offered event. These two
            // junctions use history_event_id for evidence only and are checked against their owners.
            if ($row['parent'] === 'core_history_event' && $childColumns === ['history_event_id']
                && !in_array($row['child'], ['core_memory_batch_source',
                    'core_diary_input_source'], true)) {
                $references[] = ['core_history_event', ['id'], (string) $row['child'], $childColumns];
            }
        }

        return $references;
    }

    // The temporary table that holds the row ids of $table to delete.
    private static function setName(string $table): string
    {
        return 'pg_temp.rb_'.$table;
    }

    /** @param list<string> $columns */
    private static function columns(string $alias, array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => $alias.'.'.$column, $columns));
    }
}
