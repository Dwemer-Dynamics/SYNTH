<?php

/** Read task ownership and advance a saved script on the same session as context admission. */

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

trait ErrandStorage {
    /** Management writes own their transaction. Admission already holds the generation lock. */
    public function errandView(array $load, ?array $event, ?string $task, \Closure $apply, bool $status): ?array {
        $work = function () use ($load, $event, $task, $apply, $status): ?array {
            $db = $this->connection();
            $write = $task !== null || ($event !== null && !$status);
            $play = $load['playthrough_id'];
            // Most contexts have no active scripts. Leave their ordinary schedule path alone.
            if ($event && !$db->fetchOne("SELECT 1 FROM public.core_npc_errand e
                JOIN public.core_npc_task t ON t.id = e.task_id WHERE t.playthrough_id = ? AND t.state = 'open'
                AND e.script->'run' IS NOT NULL LIMIT 1", [$play])) {
                return [];
            }
            $sessions = AiQuestDao::using($this->entityManager);
            if ($sessions->loadedSession($write) !== $load || !($context = $this->context($load, $write))
                || $context['runtime_variant'] !== 'flat' || $context['history_event_id'] === null
                || ($event && ((int) $context['snapshot_sequence'] !== $event['sequence']
                    || (int) $load['active_generation'] !== $event['generation'] || $load['session_id'] !== $event['session_id']))) {
                return null;
            }
            $player = (int) $context['player_identity_id'];
            $session = RuntimeSessionDao::using($this->entityManager)->visualValidationRow($load['session_id']);
            if (($session['protocol_version'] ?? null) !== '2' || !$this->hoursPlayer($load, $context, $write)) {
                return null;
            }
            // Admission and management take the same task locks before reading the script revision.
            $params = [$play];
            $where = '';
            if ($task !== null) {
                // Serialize competing starts across different commitments for the same player.
                $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-errands:' || ?, 0))", [$player]);
                $where = ' AND id = ?';
                $params[] = $task;
            } elseif ($event) {
                $where = ' AND id IN (SELECT task_id FROM public.core_npc_errand WHERE player_id = ? AND script->\'run\' IS NOT NULL)';
                $params[] = $player;
            }
            $tasks = $db->fetchAllAssociative(self::TASK . $where . ' ORDER BY id' . ($write ? ' FOR UPDATE' : ''), $params);
            $result = [];
            foreach ($tasks as $row) {
                $id = $row['id'];
                $stored = $db->fetchAssociative('SELECT script, xmin::text AS version FROM public.core_npc_errand
                    WHERE task_id = ? AND player_id = ?' . ($write ? ' FOR UPDATE' : ''), [$id, $player]);
                $script = $stored ? json_decode($stored['script'], true, 16, JSON_THROW_ON_ERROR) : null;
                if ($event && !isset($script['run'])) {
                    continue;
                }
                $form = $row['npc_form_id'];
                $owners = $db->fetchAllAssociative("SELECT id, origin_plugin FROM public.core_actor_identity
                    WHERE game = 'fo4' AND playthrough_id = ? AND upper(full_form_id) = upper(?)"
                    . ($write ? ' FOR SHARE' : ''), [$play, $form]);
                if (count($owners) !== 1 || (int) $owners[0]['id'] === $player
                    || strcasecmp($owners[0]['origin_plugin'], $row['npc_plugin']) !== 0) {
                    continue;
                }
                // Compare the commitment from this exact revision read with the dashboard projection.
                if (!$write && !$event) {
                    $commitment = self::commitment($load, $row, $context);
                }
                $row['actor'] = (int) $owners[0]['id'];
                $places = $db->fetchAllAssociative('SELECT id, place_name, location_form_id, location_plugin, gamets,
                    xmin::text AS version FROM public.core_npc_place WHERE playthrough_id = ? AND npc_form_id = ?
                    AND lower(npc_plugin) = lower(?) ORDER BY id LIMIT 32' . ($write ? ' FOR SHARE' : ''),
                    [$play, $form, $row['npc_plugin']]);
                $revision = hash('sha256', json_encode([$load, $context['anchor'], $player, $row, $places,
                    $stored['version'] ?? null], JSON_THROW_ON_ERROR));
                // Reserve an ordinary schedule number only on entry to a new travel leg.
                $reserve = static fn (): string => (string) $db->fetchOne("SELECT nextval('public.core_npc_schedule_id_seq')");
                $busy = static fn (): bool => (bool) $db->fetchOne("SELECT 1 FROM public.core_npc_schedule
                    WHERE playthrough_id = ? AND upper(npc_form_id) = upper(?) AND activity = 'meet'
                    AND meeting_outcome IS NULL
                    UNION ALL SELECT 1 FROM public.core_npc_errand e JOIN public.core_npc_task t ON t.id = e.task_id
                    WHERE e.player_id = ? AND t.playthrough_id = ? AND upper(t.npc_form_id) = upper(?)
                      AND (t.due_gamets IS NULL OR t.due_gamets > ?)
                      AND t.state = 'open' AND t.id <> ? AND e.script->'run' IS NOT NULL
                    UNION ALL SELECT 1 WHERE (SELECT count(*) FROM public.core_npc_schedule WHERE playthrough_id = ?)
                        + (SELECT count(*) FROM public.core_npc_errand e JOIN public.core_npc_task t ON t.id = e.task_id
                            WHERE t.playthrough_id = ? AND e.player_id = ? AND t.id <> ? AND t.state = 'open'
                            AND (t.due_gamets IS NULL OR t.due_gamets > ?)
                            AND e.script->'run' IS NOT NULL) >= 32",
                    [$play, $form, $player, $play, $form, $context['ticks'], $id, $play, $play, $player, $id, $context['ticks']]);
                $change = $apply($context, $row, $places, $script, $revision, $reserve, $busy);
                if (!$change) {
                    continue;
                }
                if ($write && array_key_exists('save', $change)) {
                    if ($change['save'] === null) {
                        $written = $db->executeStatement('DELETE FROM public.core_npc_errand WHERE task_id = ? AND player_id = ?', [$id, $player]);
                    } else {
                        $written = $db->executeStatement('INSERT INTO public.core_npc_errand(task_id, player_id, script) VALUES (?, ?, ?)
                            ON CONFLICT (task_id, player_id) DO UPDATE SET script = excluded.script',
                            [$id, $player, json_encode($change['save'], JSON_THROW_ON_ERROR)]);
                    }
                    if ($written !== 1) {
                        throw new \DomainException('The errand was not saved.');
                    }
                    // Compare the locked run with its replacement, including immediate rearming.
                    $plan = $script['run']['plan_id'] ?? null;
                    $next = $change['save']['run']['plan_id'] ?? null;
                    if (is_string($plan) && $plan !== '' && $next !== $plan) {
                        $result[] = ['playthrough_id' => $play, 'plan_id' => $plan,
                            'status' => $next === null ? $change['save']['result'] : 'finished'];
                        continue;
                    }
                }
                if (!$write && !$event) {
                    $change['view']['commitment'] = $commitment;
                }
                $result[] = $change['view'] ?? true;
            }
            if ($sessions->loadedSession() !== $load
                || ($this->context($load)['snapshot_sequence'] ?? null) !== $context['snapshot_sequence']) {
                throw new \DomainException('The active load changed.');
            }

            return $result;
        };

        if ($task === null) {
            return $work();
        }
        // A nested savepoint cannot attest a management commit.
        $db = $this->connection();
        if (!$db->isAutoCommit() || $db->isTransactionActive()) {
            return null;
        }

        return $this->inTransaction($work);
    }
}
