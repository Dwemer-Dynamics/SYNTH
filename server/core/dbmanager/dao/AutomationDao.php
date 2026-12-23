<?php

/** Read stored plans and verify social visit ownership. */

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Settings projections and conditional removal of one routine or commitment. */
final class AutomationDao {
    use UsesEntityManager;
    use ErrandStorage;

    /** Run one independent read of the latest load and its context. */
    public function loadedSnapshot(\Closure $project): array {
        $db = $this->connection();
        if ($db->isTransactionActive()) {
            throw new \LogicException('Loaded snapshots require an idle connection.');
        }

        return $this->inTransaction(function () use ($db, $project): array {
            $db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $load = AiQuestDao::current()->loadedSession();
            $context = $load ? $this->context($load) : null;
            if (!isset($context['history_event_id'])) {
                throw new \DomainException();
            }

            return $project($load, $context);
        });
    }

    /** Use the latest snapshot of this generation only. */
    public function context(array $load, bool $lock = false): ?array {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.snapshot_sequence, c.received_at, r.runtime_variant, r.capabilities,
                    c.player_identity_id, c.history_event_id, CASE WHEN c.history_parent IS DISTINCT FROM 'null'::jsonb
                        THEN c.context_payload->'loaded_context' END AS anchor,
                    CASE WHEN jsonb_typeof(c.context_payload#>'{world,game_time_ticks}') = 'number'
                         THEN c.context_payload#>>'{world,game_time_ticks}' END AS ticks
             FROM public.core_runtime_session r JOIN public.core_runtime_context c
               ON c.session_id = r.session_id AND c.generation = r.active_generation
             WHERE r.session_id = ? AND c.generation = ? AND c.playthrough_id = ?
             ORDER BY c.snapshot_sequence DESC LIMIT 1" . ($lock ? ' FOR SHARE OF c' : ''),
            [$load['session_id'], $load['active_generation'], $load['playthrough_id']]
        );

        return $row ?: null;
    }

    private const TASK = "SELECT id::text, npc_form_id, npc_plugin, npc_name, kind, task_text, due_gamets,
                                 created_at, created_gamets, xmin::text AS version
                            FROM public.core_npc_task WHERE playthrough_id = ? AND state = 'open'";

    /** Bind the displayed row and its PostgreSQL version to this exact load without exposing session IDs. */
    private static function commitment(array $load, array $row, array $context): array {
        $form = $row['npc_form_id'];
        $ticks = $context['ticks'] ?? '';
        if ($context['runtime_variant'] === 'flat' && preg_match('/^[1-9][0-9]{0,15}$/D', $ticks) === 1
            && (int) $ticks <= 9007199254740991
            && $ticks >= $row['created_gamets'] && ($row['due_gamets'] === null || $ticks < $row['due_gamets'])
            && !in_array($form, ['0x00000000', '0x00000014'], true) && !str_starts_with($form, '0xFF')
            && preg_match('#^[^/\\\\\x00-\x1f]+\.(esm|esp|esl)$#Di', $row['npc_plugin']) === 1) {
            $row['revision'] = hash('sha256', json_encode([$load, $row], JSON_THROW_ON_ERROR));
        }
        unset($row['version'], $row['created_gamets']);

        return $row;
    }

    /** Lock the exact task first. A competing close or a load change during the wait invalidates confirmation. */
    public function drop(array $load, string $id, string $revision): bool {
        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use (
            $load, $id, $revision
        ): bool {
            $playthrough = $load['playthrough_id'];
            $row = $this->connection()->fetchAssociative(
                self::TASK . ' AND id = ? FOR UPDATE', [$playthrough, $id]
            );
            if (!$row || AiQuestDao::shared()->loadedSession(true) !== $load) {
                return false;
            }

            // Use the latest saved player's game clock. Never manufacture a time or turn an expiry into a drop.
            $context = $this->context($load);
            if (!$context || (self::commitment($load, $row, $context)['revision'] ?? null) !== $revision
                || RuntimeContextDao::shared()->savedPlayerIdentityId($load['session_id'],
                    (int) $load['active_generation'], (int) $context['snapshot_sequence']) < 1
                || AiQuestDao::shared()->loadedSession() !== $load) {
                return false;
            }

            return $this->connection()->executeStatement(
                "UPDATE public.core_npc_task SET state = 'dropped', resolved_gamets = ?, resolved_at = now()
                  WHERE id = ? AND playthrough_id = ? AND npc_form_id = ? AND npc_plugin = ?
                    AND state = 'open' AND xmin::text = ?",
                [$context['ticks'], $id, $playthrough, $row['npc_form_id'], $row['npc_plugin'], $row['version']]
            ) === 1;
        });
    }

    private const ROUTINE = "SELECT s.id::text, s.npc_form_id, s.npc_plugin, s.npc_name, s.activity,
            s.start_minute, s.end_minute, s.place_name, s.revision::text, s.updated_at,
            s.location_form_id, s.location_plugin, s.xmin::text AS version, a.id AS actor
        FROM public.core_npc_schedule s";

    private const OWNER = " JOIN public.core_actor_identity a ON a.game = 'fo4' AND a.playthrough_id = s.playthrough_id
        AND upper(a.full_form_id) = upper(s.npc_form_id) AND lower(a.origin_plugin) = lower(s.npc_plugin)
        WHERE s.playthrough_id = ? AND s.activity <> 'meet'";

    /** Only v2 snapshots freeze a history frontier. Keep the token stable across ordinary context publications. */
    private static function routine(array $load, array $row, array $context): array {
        $form = $row['npc_form_id'];
        if ($context['runtime_variant'] === 'flat' && $context['history_event_id'] !== null
            && array_is_list($context['capabilities']) && in_array('npc.schedules', $context['capabilities'], true)
            && $row['actor'] !== null && $row['actor'] !== $context['player_identity_id']
            && !in_array($form, ['0x00000000', '0x00000014'], true) && !str_starts_with($form, '0xFF')
            && preg_match('#^[^/\\\\\x00-\x1f]+\.(esm|esp|esl)$#Di', $row['npc_plugin']) === 1) {
            $row['cancel_revision'] = hash('sha256', json_encode(
                ['routine', $load, $context['player_identity_id'], $context['anchor'], $row], JSON_THROW_ON_ERROR
            ));
        }
        unset($row['location_form_id'], $row['location_plugin'], $row['version'], $row['actor']);

        return $row;
    }

    /** Lock only the selected slot and its verified owner. Never use the dialogue clear-all path. */
    public function cancelRoutine(array $load, string $id, string $revision): bool {
        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use (
            $load, $id, $revision
        ): bool {
            $playthrough = $load['playthrough_id'];
            // Keep the slot wait before load verification, then follow context order: session, player, NPC.
            if (!$this->connection()->fetchOne(
                'SELECT id FROM public.core_npc_schedule WHERE playthrough_id = ? AND id = ? FOR UPDATE', [$playthrough, $id]
            ) || AiQuestDao::shared()->loadedSession(true) !== $load) {
                return false;
            }
            $context = $this->context($load, true);
            if (!$context || !$this->connection()->fetchOne(
                'SELECT id FROM public.core_actor_identity WHERE id = ? FOR SHARE', [$context['player_identity_id']]
            ) || RuntimeContextDao::shared()->savedPlayerIdentityId($load['session_id'],
                (int) $load['active_generation'], (int) $context['snapshot_sequence']) < 1) {
                return false;
            }
            $row = $this->connection()->fetchAssociative(
                self::ROUTINE . self::OWNER . ' AND s.id = ? FOR SHARE OF a', [$playthrough, $id]
            );
            $context['capabilities'] = json_decode($context['capabilities'], true, 8, JSON_THROW_ON_ERROR);
            if (!$row || (self::routine($load, $row, $context)['cancel_revision'] ?? null) !== $revision
                || AiQuestDao::shared()->loadedSession() !== $load) {
                return false;
            }

            return $this->connection()->executeStatement(
                'DELETE FROM public.core_npc_schedule WHERE playthrough_id = ? AND id = ? AND npc_form_id = ?
                    AND npc_plugin = ? AND activity = ? AND revision = ? AND xmin::text = ?',
                [$playthrough, $id, $row['npc_form_id'], $row['npc_plugin'], $row['activity'], $row['revision'], $row['version']]
            ) === 1;
        });
    }

    /**
     * The manager supplies the pure proposal check and a trusted live probe. A null digest is review only.
     * Never join an outer transaction or report success before our own commit.
     */
    public function routineHours(int $id, array $hours, \Closure $review, \Closure $verifyLoad, ?string $expected): ?array {
        return $this->routineEdit($id, $hours, $review, $verifyLoad, $expected);
    }

    /** Share the load and schedule guards across hours and destination changes. */
    public function routineEdit(int $id, array $input, \Closure $review, \Closure $verifyLoad, ?string $expected,
        int $placeLimit = 0): ?array {
        $db = $this->connection();
        $idle = static fn (): bool => $db->isAutoCommit() && !$db->isTransactionActive()
            && (!($db->getDriver() instanceof \Synth\Core\Doctrine\SharedSessionDriver)
                || pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_IDLE);
        $sessions = AiQuestDao::using($this->entityManager);
        if ($id < 1 || !$idle() || !($load = $sessions->loadedSession())
            || $verifyLoad($load) !== true || !$idle()) {
            return null;
        }

        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use (
            $db, $sessions, $load, $id, $input, $review, $expected, $placeLimit
        ): ?array {
            $play = $load['playthrough_id'];
            // A reconnect must never let the final update escape the original transaction.
            $transaction = $db->fetchOne('SELECT pg_current_xact_id()::text');
            $form = $db->fetchOne('SELECT npc_form_id FROM public.core_npc_schedule WHERE playthrough_id = ? AND id = ?',
                [$play, $id]);
            if (!$form || $db->fetchOne("SELECT current_setting('transaction_isolation')
                FROM pg_advisory_xact_lock(hashtextextended('synth-schedule:' || ? || ':' || ?, 0))",
                [$play, $form]) !== 'read committed') {
                return null;
            }

            // Same slot ordering for either activity. Cancellation locks its row before the load too.
            $scheduleSql = 'SELECT id, playthrough_id, npc_form_id, npc_plugin, npc_name, activity, start_minute, end_minute,
                        place_name, location_form_id, location_plugin, revision, xmin::text AS version
                   FROM public.core_npc_schedule WHERE playthrough_id = ? AND npc_form_id = ? AND activity <> \'meet\' ORDER BY id';
            $rows = $db->fetchAllAssociative($scheduleSql . ' FOR UPDATE', [$play, $form]);
            // Context claims lock the session and player before the audience, including this owner.
            if ($sessions->loadedSession(true) !== $load
                || !($context = $this->context($load, true))) {
                return null;
            }
            $context['playthrough_id'] = $play;
            $context['player_identity_id'] = (int) $context['player_identity_id'];
            $context['history_event_id'] = (int) $context['history_event_id'];
            $context['capabilities'] = json_decode($context['capabilities'], false, 8, JSON_THROW_ON_ERROR);
            if (!is_array($context['capabilities']) || !in_array('context.saved_anchor', $context['capabilities'], true)
                || !($player = $this->hoursPlayer($load, $context))) {
                return null;
            }

            $ownerSql = "SELECT id AS actor, playthrough_id, full_form_id AS npc_form_id, origin_plugin AS npc_plugin
                           FROM public.core_actor_identity WHERE game = 'fo4' AND playthrough_id = ?
                            AND upper(full_form_id) = upper(?) ORDER BY id";
            $owners = $db->fetchAllAssociative($ownerSql . ' FOR SHARE', [$play, $form]);
            if (count($owners) !== 1) {
                return null;
            }
            $owner = $owners[0];
            $owner['actor'] = (int) $owner['actor'];
            $owner['npc_form_id'] = $form;

            // Lock the small remembered set in stable order before computing ranks or matching a choice.
            if ($placeLimit > 0) {
                $placeSql = 'SELECT id, playthrough_id, npc_form_id, npc_plugin, npc_name, place_name,
                                    location_form_id, location_plugin, location_name, gamets, xmin::text AS version
                               FROM public.core_npc_place
                              WHERE playthrough_id = ? AND npc_form_id = ? AND lower(npc_plugin) = lower(?)
                              ORDER BY id LIMIT ' . ($placeLimit + 1);
                $keys = [$play, $form, $owner['npc_plugin']];
                $remembered = $db->fetchAllAssociative($placeSql . ' FOR SHARE', $keys);
                if (count($remembered) > $placeLimit) {
                    return null;
                }
                $context['remembered'] = [];
                foreach ($remembered as $place) {
                    if (strcasecmp($place['npc_plugin'], $owner['npc_plugin']) !== 0) {
                        return null;
                    }
                    $context['remembered'][] = [
                        'choice' => hash('sha256', json_encode(['routine-place-v1', $load, $player, $context['anchor'],
                            $owner, $rows, $id, $place], JSON_THROW_ON_ERROR)),
                        'name' => $place['place_name'], 'location_form_id' => $place['location_form_id'],
                        'location_plugin' => $place['location_plugin'],
                    ];
                }
            }

            // Calculate global ranks after all lock waits, including a wait on a concurrent withdrawal.
            $rankSql = 'SELECT s.id, (SELECT count(*) FROM public.core_npc_schedule prior
                                        WHERE prior.playthrough_id = s.playthrough_id AND prior.id <= s.id) AS rank
                          FROM public.core_npc_schedule s WHERE s.playthrough_id = ? AND s.npc_form_id = ? ORDER BY s.id';
            $ranks = $db->fetchAllKeyValue($rankSql, [$play, $form]);
            $slots = [];
            $target = null;
            foreach ($rows as $row) {
                foreach (['id', 'start_minute', 'end_minute', 'revision'] as $key) {
                    $row[$key] = (int) $row[$key];
                }
                $row['actor'] = $owner['actor'];
                $row['rank'] = (int) ($ranks[$row['id']] ?? 0);
                $row['place'] = $row['place_name'] === null ? null : [
                    'name' => $row['place_name'], 'location_form_id' => $row['location_form_id'],
                    'location_plugin' => $row['location_plugin'],
                ];
                $slots[] = $row;
                if ($row['id'] === $id) {
                    $target = $row;
                }
            }
            // Row locks do not exclude newly inserted owners, sessions or snapshots.
            $current = fn (): bool => $sessions->loadedSession() === $load
                && ($this->context($load)['snapshot_sequence'] ?? null) === $context['snapshot_sequence']
                && $db->fetchAllAssociative($ownerSql, [$play, $form]) === $owners
                && $db->fetchAllKeyValue($rankSql, [$play, $form]) === $ranks;
            if (!$target || !($proposal = $review($context, $owner, $slots, $id, $input)) || !$current()) {
                return null;
            }

            // Ordinary publications can advance the frontier without changing the reviewed save.
            if ($placeLimit > 0) {
                if (isset($proposal['places'])) {
                    return $expected === null ? $proposal : null;
                }
                $place = $proposal['what']['proposed'];
                $from = $target['start_minute'];
                $to = $target['end_minute'];
                $set = 'place_name = ?, location_form_id = ?, location_plugin = ?';
                $values = [$place['name'], $place['location_form_id'], $place['location_plugin']];
                $digest = hash('sha256', json_encode(['edit-routine-place-v1', $context['capabilities'], $slots,
                    $proposal], JSON_THROW_ON_ERROR));
            } else {
                $from = $input['from_hour'] * 60;
                $to = $input['to_hour'] * 60;
                $digest = hash('sha256', json_encode(['edit-routine-hours-v1', $load, $context['runtime_variant'],
                    $player, $context['anchor'], $context['capabilities'], $owner, $slots,
                    $id, $from, $to], JSON_THROW_ON_ERROR));
                $place = $target['place'];
                $set = 'start_minute = ?, end_minute = ?';
                $values = [$from, $to];
            }
            if ($expected === null) {
                return $proposal + ['expected' => $digest];
            }
            if (!hash_equals($digest, $expected)) {
                return null;
            }

            $changed = $db->executeStatement(
                'UPDATE public.core_npc_schedule SET ' . $set . ', authored = true, revision = revision + 1,
                        updated_at = clock_timestamp()
                  WHERE playthrough_id = ? AND id = ? AND npc_form_id = ? AND npc_plugin = ? AND activity = ?
                    AND start_minute = ? AND end_minute = ? AND revision = ? AND xmin::text = ?
                    AND pg_current_xact_id()::text = ?',
                [...$values, $play, $id, $form, $target['npc_plugin'], $target['activity'], $target['start_minute'],
                    $target['end_minute'], $target['revision'], $target['version'], $transaction]
            );
            // A trigger can retain or rewrite values even when PostgreSQL counts one updated row.
            $saved = $changed === 1 && $db->fetchOne(
                'SELECT 1 FROM public.core_npc_schedule
                  WHERE playthrough_id = ? AND id = ? AND npc_form_id = ? AND npc_plugin = ? AND activity = ?
                    AND start_minute = ? AND end_minute = ? AND revision = ? AND npc_name = ?
                    AND place_name IS NOT DISTINCT FROM ? AND location_form_id IS NOT DISTINCT FROM ?
                    AND location_plugin IS NOT DISTINCT FROM ? AND pg_current_xact_id()::text = ?',
                [$play, $id, $form, $target['npc_plugin'], $target['activity'], $from, $to, $target['revision'] + 1,
                    $target['npc_name'], $place['name'] ?? null, $place['location_form_id'] ?? null, $place['location_plugin'] ?? null,
                    $transaction]
            );
            // Confirm that updating this window did not also change another activity.
            $siblings = static fn (array $list): array => array_filter($list,
                static fn (array $row): bool => (int) $row['id'] !== $id);
            if (!$saved || !$current()
                || ($placeLimit > 0 && $remembered !== $db->fetchAllAssociative($placeSql, $keys))
                || $siblings($rows) !== $siblings($db->fetchAllAssociative($scheduleSql, [$play, $form]))) {
                throw new \RuntimeException('Routine changed during confirmation.');
            }

            return ['saved' => true];
        });
    }

    /** Require the current saved player and a real flat anchor for that same player and playthrough. */
    public function hoursPlayer(array $load, array $context, bool $lock = true): ?array {
        $anchor = json_decode($context['anchor'] ?? 'null', true, 8);
        $player = (int) $context['player_identity_id'];
        // The anchor may belong to another session. Lock that session before either actor too.
        if (!is_array($anchor) || count($anchor) !== 4 || ($anchor['playthrough_id'] ?? null) !== $load['playthrough_id']
            || !is_string($anchor['session_id'] ?? null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $anchor['session_id'])
            || !is_int($anchor['generation'] ?? null) || !is_int($anchor['context_sequence'] ?? null)
            || min($anchor['generation'], $anchor['context_sequence']) < 1
            || max($anchor['generation'], $anchor['context_sequence']) > 9007199254740991
            || $this->connection()->fetchOne(
                "SELECT c.player_identity_id FROM public.core_runtime_context c
                   JOIN public.core_runtime_session r ON r.session_id = c.session_id
                  WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ?
                    AND c.playthrough_id = ? AND c.player_identity_id = ? AND r.runtime_variant = 'flat'
                  " . ($lock ? 'FOR SHARE OF c, r' : ''),
                [$anchor['session_id'], $anchor['generation'], $anchor['context_sequence'], $load['playthrough_id'], $player]
            ) === false
            || !($identity = $this->connection()->fetchAssociative(
                'SELECT id, full_form_id, origin_plugin FROM public.core_actor_identity WHERE id = ?' . ($lock ? ' FOR SHARE' : ''), [$player]
            ))) {
            return null;
        }

        $contexts = RuntimeContextDao::using($this->entityManager);

        return $contexts->savedPlayerIdentityId($load['session_id'],
            (int) $load['active_generation'], (int) $context['snapshot_sequence']) === $player
            && $contexts->savedPlayerIdentityId($anchor['session_id'], $anchor['generation'], $anchor['context_sequence']) === $player
            ? $identity : null;
    }

    /** Keep the stored origin on each row, even when two plugins share a form number. */
    public function entries(array $load, array $context): array {
        $playthrough = $load['playthrough_id'];
        $connection = $this->connection();

        return [
            'routines' => array_map(
                static fn (array $row): array => self::routine($load, $row, $context),
                $connection->fetchAllAssociative(self::ROUTINE . ' LEFT' . self::OWNER . ' ORDER BY s.id', [$playthrough])
            ),
            'commitments' => array_map(
                static fn (array $row): array => self::commitment($load, $row, $context),
                $connection->fetchAllAssociative(self::TASK . ' ORDER BY core_npc_task.id', [$playthrough])
            ),
        ];
    }

    /** Use the native saved cutoffs and admission proofs without impersonating an in-flight request. */
    public function visits(object $db, array $load, int $sequence, int $player): array {
        $session = $load['session_id'];
        $generation = (int) $load['active_generation'];
        $scope = ['session_id' => $session, 'generation' => $generation, 'context_sequence' => $sequence];
        $cte = NativeHistorySql::history($db, $session, 'flat', $generation, $sequence, '', null, true,
            false, null, 'diary', false, false, false, false);
        $social = new SocialTaskDao($db);
        $rows = $social->visibleRows($cte, $scope, $scope + ['request_id' => ''], $player);
        $visits = [];
        $recent = [];
        foreach ($rows as $row) {
            // Keep the pending-first window intact and stop checking history after five verified results.
            $terminal = in_array($row['status'], ['completed', 'cancelled', 'failed'], true);
            if ($terminal && count($recent) >= 5) {
                continue;
            }
            $proof = $this->connection()->fetchAssociative(
                "SELECT h.recorded_at FROM public.core_social_task_input i
                 JOIN public.core_history_event source ON source.id = i.history_event_id
                 JOIN public.core_history_event h ON h.id = ?
                 JOIN public.core_request_execution x ON x.session_id = h.session_id AND x.request_id = h.request_id
                 JOIN public.core_actor_identity a ON a.id = i.performer_identity_id
                 JOIN public.core_actor_identity b ON b.id = i.recipient_identity_id
                 WHERE i.task_id = ? AND source.playthrough_id = ? AND h.playthrough_id = source.playthrough_id
                   AND x.state = 'complete' AND x.generation = h.generation
                   AND a.game = 'fo4' AND b.game = 'fo4'
                   AND a.playthrough_id = source.playthrough_id AND b.playthrough_id = source.playthrough_id
                   AND a.playthrough_id = i.input_payload#>>'{performer,playthrough_id}'
                   AND b.playthrough_id = i.input_payload#>>'{recipient,playthrough_id}'
                   AND upper(a.full_form_id) = upper(i.input_payload#>>'{performer,form_id}')
                   AND upper(b.full_form_id) = upper(i.input_payload#>>'{recipient,form_id}')
                   AND lower(a.origin_plugin) = lower(i.input_payload#>>'{performer,origin_plugin}')
                   AND lower(b.origin_plugin) = lower(i.input_payload#>>'{recipient,origin_plugin}')
                   AND coalesce(i.input_payload#>>'{owner,payload,control,mode}', 'STANDARD') IN ('STANDARD','SHOUT')",
                [$row['history_event_id'], $row['task_id'], $load['playthrough_id']]
            );
            if (!$proof) {
                continue;
            }
            if ($terminal) {
                $visits[] = $row + $proof + ['terminal' => true];
                $recent[(int) $row['history_event_id']] = array_key_last($visits);
                continue;
            }
            $row['claimed'] = $row['progress_session'] === $session && (int) $row['progress_generation'] === $generation
                && $row['execution_id'] !== null && $social->leaseHeld($row['task_id'], $scope, $row['execution_id']);
            $visits[] = $row + $proof;
        }

        $unsuccessful = [];
        foreach ($recent as $id => $index) {
            if ($visits[$index]['status'] !== 'completed') {
                $unsuccessful[] = $id;
            }
        }
        foreach ($social->previousSteps($cte, $scope, $player, $unsuccessful) as $step) {
            $visits[$recent[$step['result_id']]]['previous'] = $step;
        }

        // Date only the selected observations. A visible event can outlive its snapshot on rewind.
        if ($recent) {
            $ids = implode(',', array_keys($recent));
            $clocks = $db->fetchAll($cte . " SELECT h.id, c.context_payload#>>'{world,game_time_ticks}' AS ticks
                FROM public.core_history_event h
                JOIN public.core_runtime_context c ON c.session_id = h.session_id AND c.generation = h.generation
                    AND c.playthrough_id = h.playthrough_id
                    AND c.snapshot_sequence = COALESCE(h.scene_context_sequence, h.context_sequence)
                WHERE h.id IN ($ids) AND c.player_identity_id = $player
                    AND jsonb_typeof(c.context_payload#>'{world,game_time_ticks}') = 'number'
                    AND EXISTS (SELECT 1 FROM native_ancestry scope
                        WHERE scope.session_id = c.session_id AND scope.generation = c.generation
                            AND scope.playthrough_id = c.playthrough_id AND scope.reader_player_id = c.player_identity_id
                            AND c.snapshot_sequence <= scope.snapshot_sequence AND c.history_event_id <= scope.history_event_id)");
            foreach ($clocks ?: [] as $clock) {
                $ticks = $clock['ticks'];
                if (preg_match('/^[1-9][0-9]{0,15}$/D', $ticks) === 1 && (int) $ticks <= 9007199254740991) {
                    $visits[$recent[$clock['id']]]['observation_ticks'] = (int) $ticks;
                }
            }
        }

        return $visits;
    }
}
