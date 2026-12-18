<?php

/** Read stored plans and verify social visit ownership. */

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Settings projections and conditional removal of one routine or commitment. */
final class AutomationDao {
    use UsesEntityManager;

    /** Use the latest snapshot of this generation only. */
    public function context(array $load, bool $lock = false): ?array {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.snapshot_sequence, c.received_at, r.runtime_variant, r.capabilities,
                    c.player_identity_id, c.history_event_id, c.context_payload->'loaded_context' AS anchor,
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
        return $this->inTransaction(function () use ($load, $id, $revision): bool {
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
        WHERE s.playthrough_id = ?";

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
        return $this->inTransaction(function () use ($load, $id, $revision): bool {
            $playthrough = $load['playthrough_id'];
            $row = $this->connection()->fetchAssociative(
                self::ROUTINE . self::OWNER . ' AND s.id = ? FOR UPDATE OF s FOR SHARE OF a', [$playthrough, $id]
            );
            if (!$row || AiQuestDao::shared()->loadedSession(true) !== $load) {
                return false;
            }
            $context = $this->context($load, true);
            if (!$context || !$this->connection()->fetchOne(
                'SELECT id FROM public.core_actor_identity WHERE id = ? FOR SHARE', [$context['player_identity_id']]
            ) || RuntimeContextDao::shared()->savedPlayerIdentityId($load['session_id'],
                (int) $load['active_generation'], (int) $context['snapshot_sequence']) < 1) {
                return false;
            }
            $context['capabilities'] = json_decode($context['capabilities'], true, 8, JSON_THROW_ON_ERROR);
            if ((self::routine($load, $row, $context)['cancel_revision'] ?? null) !== $revision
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
        $recentCount = 0;
        foreach ($rows as $row) {
            // Keep the pending-first window intact and stop checking history after five verified results.
            $terminal = in_array($row['status'], ['completed', 'cancelled', 'failed'], true);
            if ($terminal && $recentCount >= 5) {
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
                ++$recentCount;
                continue;
            }
            $row['claimed'] = $row['progress_session'] === $session && (int) $row['progress_generation'] === $generation
                && $row['execution_id'] !== null && $social->leaseHeld($row['task_id'], $scope, $row['execution_id']);
            $visits[] = $row + $proof;
        }

        return $visits;
    }
}
