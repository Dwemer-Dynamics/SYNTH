<?php

/** Read stored plans and verify social visit ownership. */

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Read-only Settings projections. Nothing here offers, expires or advances work. */
final class AutomationDao {
    use UsesEntityManager;

    /** Use the latest snapshot of this generation only. */
    public function context(array $load): ?array {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.snapshot_sequence, c.received_at, r.runtime_variant, r.capabilities
             FROM public.core_runtime_session r JOIN public.core_runtime_context c
               ON c.session_id = r.session_id AND c.generation = r.active_generation
             WHERE r.session_id = ? AND c.generation = ? AND c.playthrough_id = ?
             ORDER BY c.snapshot_sequence DESC LIMIT 1",
            [$load['session_id'], $load['active_generation'], $load['playthrough_id']]
        );

        return $row ?: null;
    }

    /** Keep the stored origin on each row, even when two plugins share a form number. */
    public function entries(string $playthrough): array {
        $connection = $this->connection();

        return [
            'routines' => $connection->fetchAllAssociative(
                'SELECT id::text, npc_form_id, npc_plugin, npc_name, activity, start_minute, end_minute,
                        place_name, revision::text, updated_at
                   FROM public.core_npc_schedule WHERE playthrough_id = ? ORDER BY core_npc_schedule.id', [$playthrough]
            ),
            'commitments' => $connection->fetchAllAssociative(
                "SELECT id::text, npc_form_id, npc_plugin, npc_name, kind, task_text, due_gamets, created_at
                   FROM public.core_npc_task WHERE playthrough_id = ? AND state = 'open' ORDER BY core_npc_task.id", [$playthrough]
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
        foreach ($rows as $row) {
            if (in_array($row['status'], ['completed', 'cancelled', 'failed'], true)) {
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
            $row['claimed'] = $row['progress_session'] === $session && (int) $row['progress_generation'] === $generation
                && $row['execution_id'] !== null && $social->leaseHeld($row['task_id'], $scope, $row['execution_id']);
            $visits[] = $row + $proof;
        }

        return $visits;
    }
}
