<?php

// AutomationRunDao: runs of automation scripts (public.core_automation_run) and the model and narration jobs they wait on
// (public.core_automation_job). A run changes only by compare-and-set on its revision, so a second worker, a Stop press or a
// replacing run is never overwritten.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class AutomationRunDao
{
    use UsesEntityManager;

    private const JSON = ['program', 'threads', 'vars', 'checkpoints', 'actors'];
    private const KEEP_RUNS = 100;

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        return self::decoded($this->connection()->fetchAssociative('SELECT * FROM public.core_automation_run WHERE id = CAST(? AS uuid)', [$id]));
    }

    /** Active runs and ended ones whose NPCs are still to be released, the least recently advanced first. @return list<array<string, mixed>> */
    public function pending(string $playthrough, int $limit): array
    {
        return array_map(self::decoded(...), $this->connection()->fetchAllAssociative(
            "SELECT * FROM public.core_automation_run WHERE playthrough_id = ? AND (status = 'active' OR releasing)
              ORDER BY updated_at, id LIMIT ".max(1, $limit),
            [$playthrough]
        ));
    }

    /** The newest runs, ended ones included. @return list<array<string, mixed>> */
    public function recent(string $playthrough, int $limit, ?string $origin = null): array
    {
        return array_map(self::decoded(...), $this->connection()->fetchAllAssociative(
            'SELECT * FROM public.core_automation_run WHERE playthrough_id = ?'.($origin === null ? '' : ' AND origin = ?').' ORDER BY created_at DESC, id LIMIT '.max(1, $limit),
            $origin === null ? [$playthrough] : [$playthrough, $origin]
        ));
    }

    /** @return list<array<string, mixed>> */
    public function active(string $playthrough): array
    {
        return array_map(self::decoded(...), $this->connection()->fetchAllAssociative(
            "SELECT * FROM public.core_automation_run WHERE playthrough_id = ? AND status = 'active' ORDER BY created_at, id",
            [$playthrough]
        ));
    }

    /** How each named run ended. @param list<string> $ids @return array<string, array{status: string, reason: ?string}> */
    public function outcomes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id, status, reason FROM public.core_automation_run WHERE id IN (SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)))',
            [self::json($ids)]
        ) as $row) {
            $found[(string) $row['id']] = ['status' => (string) $row['status'], 'reason' => $row['reason']];
        }

        return $found;
    }

    /**
     * Stores a new run, or says why not: 'name_active' or 'too_many'. With $replace the active run of that name ends as replaced.
     *
     * @param array<string, mixed> $run id, name, origin, depth, program, threads, vars, checkpoints, actors
     */
    public function create(string $playthrough, array $run, bool $replace, int $maxActive): ?string
    {
        return $this->inTransaction(function () use ($playthrough, $run, $replace, $maxActive): ?string {
            $db = $this->connection();
            $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-automation-runs:' || ?, 0))", [$playthrough]);
            $same = $db->fetchOne(
                "SELECT id FROM public.core_automation_run WHERE playthrough_id = ? AND status = 'active' AND lower(name) = lower(?)",
                [$playthrough, $run['name']]
            );
            if ($same !== false && !$replace) {
                return 'name_active';
            }
            $active = (int) $db->fetchOne("SELECT count(*) FROM public.core_automation_run WHERE playthrough_id = ? AND status = 'active'", [$playthrough]);
            if ($active - ($same === false ? 0 : 1) >= $maxActive) {
                return 'too_many';
            }
            if ($same !== false) {
                $this->finish((string) $same, 'cancelled', 'replaced');
            }
            $db->executeStatement(
                'INSERT INTO public.core_automation_run (id, playthrough_id, name, origin, depth, program, threads, vars, checkpoints, actors)
                 VALUES (CAST(? AS uuid), ?, ?, ?, ?, CAST(? AS jsonb), CAST(? AS jsonb), CAST(? AS jsonb), CAST(? AS jsonb), CAST(? AS jsonb))',
                [$run['id'], $playthrough, $run['name'], $run['origin'], $run['depth'],
                    ...array_map(static fn (string $key): string => self::json($run[$key]), self::JSON)]
            );
            $db->executeStatement(
                "DELETE FROM public.core_automation_run WHERE playthrough_id = ? AND status <> 'active' AND NOT releasing AND id NOT IN
                    (SELECT id FROM public.core_automation_run WHERE playthrough_id = ? ORDER BY created_at DESC, id LIMIT ".self::KEEP_RUNS.')',
                [$playthrough, $playthrough]
            );

            return null;
        });
    }

    /** Writes one advanced run when nobody changed it meanwhile; the new revision, or null when it changed. @param array<string, mixed> $run */
    public function save(array $run): ?int
    {
        $revision = $this->connection()->fetchOne(
            'UPDATE public.core_automation_run SET session_id = ?, status = ?, reason = ?, threads = CAST(? AS jsonb), vars = CAST(? AS jsonb),
                    checkpoints = CAST(? AS jsonb), actors = CAST(? AS jsonb), executed = ?, releasing = CAST(? AS boolean), created_gamets = ?,
                    revision = revision + 1, updated_at = now()
              WHERE id = CAST(? AS uuid) AND revision = ? RETURNING revision',
            [$run['session_id'], $run['status'], $run['reason'], self::json($run['threads']), self::json($run['vars']), self::json($run['checkpoints']),
                self::json($run['actors']), $run['executed'], $run['releasing'] ? 'true' : 'false', $run['created_gamets'], $run['id'], $run['revision']]
        );

        return $revision === false ? null : (int) $revision;
    }

    /** Ends an active run from outside the worker; its NPCs are released on the next pass when it ever started. */
    public function finish(string $id, string $status, string $reason): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_automation_run SET status = ?, reason = ?, releasing = (session_id IS NOT NULL), revision = revision + 1, updated_at = now()
              WHERE id = CAST(? AS uuid) AND status = 'active'",
            [$status, $reason, $id]
        ) === 1;
    }

    /** Ends the active runs of one saved script when it is deleted. @return int how many were stopped */
    public function finishNamed(string $playthrough, string $name, string $reason): int
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_automation_run SET status = 'cancelled', reason = ?, releasing = (session_id IS NOT NULL), revision = revision + 1, updated_at = now()
              WHERE playthrough_id = ? AND status = 'active' AND lower(name) = lower(?)",
            [$reason, $playthrough, $name]
        );
    }

    /** Ends runs of a game session that is gone and has not come back. @return list<array<string, mixed>> the active ones it ended */
    public function endStale(string $playthrough, string $session, int $seconds): array
    {
        $db = $this->connection();
        $db->executeStatement(
            "UPDATE public.core_automation_run SET releasing = false, revision = revision + 1
              WHERE playthrough_id = ? AND status <> 'active' AND releasing AND session_id <> ?",
            [$playthrough, $session]
        );

        return array_map(self::decoded(...), $db->fetchAllAssociative(
            "UPDATE public.core_automation_run SET status = 'cancelled', reason = 'game_closed', releasing = false, revision = revision + 1, updated_at = now()
              WHERE playthrough_id = ? AND status = 'active' AND session_id IS NOT NULL AND session_id <> ?
                AND updated_at < now() - make_interval(secs => ?) RETURNING *",
            [$playthrough, $session, $seconds]
        ));
    }

    /** NPCs the active runs direct, as "form id|plugin" in lower case. @return list<string> */
    public function claimedActors(string $playthrough): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT DISTINCT lower((a->>'form_id') || '|' || (a->>'origin_plugin')) FROM public.core_automation_run r
              CROSS JOIN LATERAL jsonb_array_elements(r.actors) a WHERE r.playthrough_id = ? AND r.status = 'active'",
            [$playthrough]
        ));
    }

    /** One run is advanced by one worker at a time. */
    public function tryLock(string $id): bool
    {
        return in_array($this->connection()->fetchOne("SELECT pg_try_advisory_lock(hashtextextended('synth-automation-run:' || ?, 0))", [$id]), [true, 't', '1', 1], true);
    }

    public function unlock(string $id): void
    {
        $this->connection()->fetchOne("SELECT pg_advisory_unlock(hashtextextended('synth-automation-run:' || ?, 0))", [$id]);
    }

    /** @param array<string, mixed> $request */
    public function addJob(string $id, string $playthrough, string $run, string $kind, array $request): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_automation_job (id, playthrough_id, run_id, kind, request)
             VALUES (CAST(? AS uuid), ?, CAST(? AS uuid), ?, CAST(? AS jsonb)) ON CONFLICT (id) DO NOTHING',
            [$id, $playthrough, $run, $kind, self::json($request)]
        );
    }

    /** @return array<string, mixed>|null */
    public function job(string $id): ?array
    {
        return self::jobRow($this->connection()->fetchAssociative('SELECT * FROM public.core_automation_job WHERE id = CAST(? AS uuid)', [$id]));
    }

    public function countJobs(): int
    {
        return (int) $this->connection()->fetchOne("SELECT count(*) FROM public.core_automation_job WHERE status = 'waiting' AND kind <> 'narrate'");
    }

    /** Takes the oldest waiting model job, once. Jobs of ended runs are dropped, never answered. @return array<string, mixed>|null */
    public function claimJob(): ?array
    {
        $db = $this->connection();
        $db->executeStatement(
            "DELETE FROM public.core_automation_job j USING public.core_automation_run r WHERE r.id = j.run_id AND r.status <> 'active'"
        );

        return self::jobRow($db->fetchAssociative(
            "UPDATE public.core_automation_job SET status = 'running', updated_at = now() WHERE id = (
                SELECT id FROM public.core_automation_job WHERE status = 'waiting' AND kind <> 'narrate'
                 ORDER BY created_at, id LIMIT 1 FOR UPDATE SKIP LOCKED) RETURNING *"
        ));
    }

    /** Stores the answer, or the error that stands in for one. */
    public function settleJob(string $id, ?string $answer, ?string $error): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_automation_job SET status = ?, answer = ?, error = ?, updated_at = now() WHERE id = CAST(? AS uuid)',
            [$error === null ? 'done' : 'failed', $answer, $error, $id]
        );
    }

    /**
     * Takes the waiting narrator line with this id for one narrator turn, once, while its run is active in this session. The
     * answer column holds the turn's request id until the line is settled.
     *
     * @return array<string, mixed>|null
     */
    public function claimNarration(string $id, string $playthrough, string $session, string $request): ?array
    {
        return self::jobRow($this->connection()->fetchAssociative(
            "UPDATE public.core_automation_job j SET status = 'running', answer = ?, updated_at = now() FROM public.core_automation_run r
             WHERE j.id = CAST(? AS uuid) AND j.kind = 'narrate' AND j.status = 'waiting' AND r.id = j.run_id AND r.status = 'active'
               AND r.playthrough_id = ? AND r.session_id = ? RETURNING j.*",
            [$request, $id, $playthrough, $session]
        ));
    }

    /** Settles the narrator line that this turn speaks, if a script asked for one. */
    public function settleNarration(string $request, ?string $error): void
    {
        $this->connection()->executeStatement(
            "UPDATE public.core_automation_job SET status = ?, error = ?, updated_at = now() WHERE kind = 'narrate' AND status = 'running' AND answer = ?",
            [$error === null ? 'done' : 'failed', $error, $request]
        );
    }

    /** Puts a taken job back when the model provider was busy. */
    public function requeueJob(string $id): void
    {
        $this->connection()->executeStatement(
            "UPDATE public.core_automation_job SET status = 'waiting', updated_at = now() WHERE id = CAST(? AS uuid) AND status = 'running'",
            [$id]
        );
    }

    public function deleteJob(string $id): void
    {
        $this->connection()->executeStatement('DELETE FROM public.core_automation_job WHERE id = CAST(? AS uuid)', [$id]);
    }

    /** @param array<string, mixed>|false $row @return array<string, mixed>|null */
    private static function jobRow(array|false $row): ?array
    {
        return $row === false ? null : ['request' => json_decode((string) $row['request'], true, 32, JSON_THROW_ON_ERROR)] + $row;
    }

    /** @param array<string, mixed>|false $row @return array<string, mixed>|null */
    private static function decoded(array|false $row): ?array
    {
        if ($row === false) {
            return null;
        }
        foreach (self::JSON as $key) {
            $row[$key] = json_decode((string) $row[$key], true, 128, JSON_THROW_ON_ERROR);
        }
        foreach (['depth', 'executed', 'revision'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['created_gamets'] = $row['created_gamets'] === null ? null : (int) $row['created_gamets'];
        $row['releasing'] = in_array($row['releasing'], [true, 't', 'true', '1', 1], true);

        return $row;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
