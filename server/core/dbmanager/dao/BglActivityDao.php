<?php

// Reads and writes core_bgl_npc_rule, the player's drive, job and shop choice per Background Life NPC, and core_bgl_activity,
// what driven NPCs did in their inner-life runs and the caps and goods it moved off screen (managers/BglManager, P31).
//
// Activity is read through the loaded save's ancestry like the inner life (BglLifeDao::lineage()), so a purse adds up only
// what the loaded save's own past earned and spent.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

/** Background Life rules and activity, the activity read through the loaded save's ancestry. */
final class BglActivityDao
{
    use UsesEntityManager;

    private const RULE_DEFAULTS = ['drive' => 'none', 'job' => 'none', 'merchant' => 'none'];

    /**
     * The rules of every NPC of the playthrough that has a row, by form id. An NPC without one has the defaults (RULE_DEFAULTS).
     *
     * @return array<string, array{drive: string, job: string, merchant: string}>
     */
    public function rules(string $playthroughId): array
    {
        $rules = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT npc_form_id, drive, job, merchant FROM public.core_bgl_npc_rule WHERE playthrough_id = ?',
            [$playthroughId]
        ) as $row) {
            $rules[(string) $row['npc_form_id']] = ['drive' => (string) $row['drive'], 'job' => (string) $row['job'],
                'merchant' => (string) $row['merchant']];
        }

        return $rules;
    }

    /** @return array{drive: string, job: string, merchant: string} */
    public function rule(string $playthroughId, string $npcFormId): array
    {
        return $this->rules($playthroughId)[$npcFormId] ?? self::RULE_DEFAULTS;
    }

    /** Stores one NPC's rules (callers check the values against the lists first). */
    public function setRule(string $playthroughId, string $npcFormId, string $drive, string $job, string $merchant): void
    {
        TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'INSERT INTO public.core_bgl_npc_rule (playthrough_id, npc_form_id, drive, job, merchant) VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT (playthrough_id, npc_form_id) DO UPDATE SET drive = EXCLUDED.drive, job = EXCLUDED.job,
                    merchant = EXCLUDED.merchant, updated_at = now()',
                [$playthroughId, $npcFormId, $drive, $job, $merchant]
            )
        );
    }

    /**
     * What one NPC's done activity added up to as the load sees it: its caps change (its own rows, and the other side of the
     * sales and purchases other NPCs made with it as their merchant), its goods change per goods, and its work shifts and
     * deals since $since.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array{caps: int, goods: array<string, int>, busy: int}
     */
    public function totals(string $playthroughId, string $npcFormId, array $load, int $since): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . "
             SELECT a.npc_form_id = :npc AS mine, a.goods, sum(a.goods_count) AS goods_count, sum(a.caps) AS caps,
                    count(*) FILTER (WHERE a.npc_form_id = :npc AND a.action IN ('work', 'sell', 'buy') AND a.gamets >= :since) AS busy
               FROM public.core_bgl_activity a
              WHERE a.playthrough_id = :playthrough AND a.status = 'done' AND " . BglLifeDao::visible('a') . "
                AND (a.npc_form_id = :npc OR (a.other_form_id = :npc AND a.action IN ('sell', 'buy')))
              GROUP BY 1, 2",
            BglLifeDao::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'since' => $since],
            ['since' => ParameterType::INTEGER]
        );
        $totals = ['caps' => 0, 'goods' => [], 'busy' => 0];
        foreach ($rows as $row) {
            $mine = self::flag($row['mine']);
            $totals['caps'] += $mine ? (int) $row['caps'] : -(int) $row['caps'];
            $totals['busy'] += (int) $row['busy'];
            if ($mine && $row['goods'] !== null) {
                $totals['goods'][(string) $row['goods']] = ($totals['goods'][(string) $row['goods']] ?? 0) + (int) $row['goods_count'];
            }
        }

        return $totals;
    }

    /**
     * Each purse's trade after $since as the load sees it (the rolling budget, BglEconomy::budget): `traded`, the caps of the
     * done sales and purchases it took part in, as buyer, seller or merchant, each deal once; `net`, its done caps change
     * from shifts and deals; `suspended`, whether a refused trigger (`caps_anomaly` of its own, `merchant_anomaly` naming it
     * as the merchant) lies in the window. Refused rows never add to `traded` or `net`.
     *
     * @param list<string> $purses form ids
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, array{traded: int, net: int, suspended: bool}> by form id
     */
    public function tradeWindow(string $playthroughId, array $purses, array $load, int $since): array
    {
        $parameters = BglLifeDao::loadParameters($playthroughId, $load) + ['since' => $since];
        $values = [];
        foreach (array_values(array_unique($purses)) as $index => $purse) {
            $parameters['p' . $index] = $purse;
            $values[] = '(CAST(:p' . $index . ' AS text))';
        }
        if ($values === []) {
            return [];
        }
        $window = [];
        foreach ($this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . "
             SELECT p.purse,
                    COALESCE(sum(abs(a.caps)) FILTER (WHERE a.status = 'done' AND a.action IN ('sell', 'buy')), 0) AS traded,
                    COALESCE(sum(CASE WHEN a.npc_form_id = p.purse THEN a.caps ELSE -a.caps END) FILTER (WHERE a.status = 'done'), 0) AS net,
                    COALESCE(bool_or(a.status = 'refused' AND ((a.npc_form_id = p.purse AND a.refusal = 'caps_anomaly')
                        OR (a.other_form_id = p.purse AND a.refusal = 'merchant_anomaly'))), false) AS suspended
               FROM (VALUES " . implode(', ', $values) . ") p (purse)
               LEFT JOIN public.core_bgl_activity a ON a.playthrough_id = :playthrough AND a.gamets > :since
                    AND (a.npc_form_id = p.purse OR (a.other_form_id = p.purse AND a.action IN ('sell', 'buy')))
                    AND " . BglLifeDao::visible('a') . '
              GROUP BY p.purse',
            $parameters,
            ['since' => ParameterType::INTEGER]
        ) as $row) {
            $window[(string) $row['purse']] = ['traded' => (int) $row['traded'], 'net' => (int) $row['net'],
                'suspended' => self::flag($row['suspended'])];
        }

        return $window;
    }

    /**
     * Holds the playthrough's economy lock until the caller's transaction ends, so two settlements that share a purse read and
     * write one after the other. Call inside the run's transaction, after BglLifeDao::storeRun's NPC lock.
     */
    public function lockEconomy(string $playthroughId): void
    {
        $this->connection()->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('synth-bgl-economy:' || ?, 0))",
            [$playthroughId]);
    }

    /**
     * One NPC's activity visible from the load at or after $since, newest first, with the merchant's side of a deal another
     * NPC made with it (`as_other` true).
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array<string, mixed>>
     */
    public function recent(string $playthroughId, string $npcFormId, array $load, int $since, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . "
             SELECT a.id, a.npc_form_id, a.npc_name, a.action, a.status, a.refusal, a.place_name, a.other_form_id, a.other_name,
                    a.goods, a.goods_count, a.caps, a.reason, a.gamets, a.npc_form_id <> :npc AS as_other
               FROM public.core_bgl_activity a
              WHERE a.playthrough_id = :playthrough AND a.gamets >= :since AND " . BglLifeDao::visible('a') . "
                AND (a.npc_form_id = :npc OR (a.other_form_id = :npc AND a.status = 'done'))
              ORDER BY a.gamets DESC, a.id DESC LIMIT :limit",
            BglLifeDao::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'since' => $since, 'limit' => max(1, $limit)],
            ['since' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => self::row($row) + ['as_other' => self::flag($row['as_other'])], $rows);
    }

    /**
     * The NPC's own done activity visible from the load at or after $since and not after it, newest first: what it chose
     * itself, without the merchant's side of a deal another NPC made with it or a refused choice.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @return list<array{id: int, action: string, gamets: int}>
     */
    public function ownDone(string $playthroughId, string $npcFormId, array $load, int $since, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . "
             SELECT a.id, a.action, a.gamets FROM public.core_bgl_activity a
              WHERE a.playthrough_id = :playthrough AND a.npc_form_id = :npc AND a.status = 'done'
                AND a.gamets >= :since AND a.gamets <= :now AND " . BglLifeDao::visible('a') . '
              ORDER BY a.gamets DESC, a.id DESC LIMIT :limit',
            BglLifeDao::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'since' => $since, 'now' => $load['gamets'],
                'limit' => max(1, $limit)],
            ['since' => ParameterType::INTEGER, 'now' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'action' => (string) $row['action'],
            'gamets' => (int) $row['gamets']], $rows);
    }

    /**
     * The newest done trip (a travel or a visit) of the NPC visible from the load, at or after $since: where it went. Null when
     * it made none.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array{place_name: string, other_name: ?string, gamets: int}|null
     */
    public function lastTrip(string $playthroughId, string $npcFormId, array $load, int $since): ?array
    {
        $row = $this->connection()->fetchAssociative(
            BglLifeDao::lineage() . "
             SELECT a.place_name, a.other_name, a.gamets FROM public.core_bgl_activity a
              WHERE a.playthrough_id = :playthrough AND a.npc_form_id = :npc AND a.action IN ('travel', 'socialize')
                AND a.status = 'done' AND a.gamets >= :since AND " . BglLifeDao::visible('a') . '
              ORDER BY a.gamets DESC, a.id DESC LIMIT 1',
            BglLifeDao::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'since' => $since],
            ['since' => ParameterType::INTEGER]
        );

        return is_array($row) ? ['place_name' => (string) $row['place_name'],
            'other_name' => $row['other_name'] === null ? null : (string) $row['other_name'], 'gamets' => (int) $row['gamets']] : null;
    }

    /**
     * Join the pending meeting itself so a later snapshot at the same game time cannot supply its deal.
     * Count competing visits and deals before checking place and write order. Either makes attribution uncertain.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, mixed>|null
     */
    public function dealBetween(string $playthroughId, array $load, int $encounterId): ?array
    {
        $rows = $this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . "
             SELECT a.id, a.npc_form_id, a.npc_name, a.action, a.status, a.refusal, a.place_name, a.other_form_id, a.other_name,
                    a.goods, a.goods_count, a.caps, a.reason, a.gamets,
                    a.created_at <= c.created_at AND a.place_name = c.place_name AS matches_meeting
               FROM public.core_bgl_encounter c
               JOIN public.core_bgl_activity a ON a.playthrough_id = c.playthrough_id AND a.gamets = c.gamets
                AND a.session_id = c.session_id AND a.generation = c.generation AND a.context_sequence = c.context_sequence
                AND ((a.npc_form_id = c.npc_form_id AND a.other_form_id = c.other_form_id)
                  OR (a.npc_form_id = c.other_form_id AND a.other_form_id = c.npc_form_id))
              WHERE c.id = :encounter AND c.playthrough_id = :playthrough AND c.conversation = 'pending'
                AND a.status = 'done' AND a.action IN ('sell', 'buy', 'socialize')
                AND " . BglLifeDao::visible('c') . ' LIMIT 2',
            BglLifeDao::loadParameters($playthroughId, $load) + ['encounter' => $encounterId]
        );

        return count($rows) === 1 && self::flag($rows[0]['matches_meeting']) && $rows[0]['action'] !== 'socialize'
            ? self::row($rows[0]) : null;
    }

    /**
     * Stores the activity of one stored run (BglLifeDao::storeRun's id) in the run's load. Call inside the run's transaction.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array<string, mixed> $activity a settled activity (BglDrive::settle)
     */
    public function storeActivity(int $runId, string $playthroughId, string $npcFormId, string $npcName, array $load, array $activity): int
    {
        return (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_bgl_activity (run_id, playthrough_id, npc_form_id, npc_name, action, status, refusal, place_name,
                other_form_id, other_name, goods, goods_count, caps, reason, gamets, session_id, generation, context_sequence)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             RETURNING id',
            [$runId, $playthroughId, $npcFormId, $npcName, $activity['action'], $activity['status'], $activity['refusal'],
                $activity['place_name'], $activity['other_form_id'], $activity['other_name'], $activity['goods'],
                $activity['goods_count'], $activity['caps'], $activity['reason'], $load['gamets'], $load['session_id'],
                $load['generation'], $load['sequence']],
            [ParameterType::INTEGER]
        );
    }

    /** @return array<string, mixed> */
    private static function row(array $row): array
    {
        return ['id' => (int) $row['id'], 'npc_form_id' => (string) $row['npc_form_id'], 'npc_name' => (string) $row['npc_name'],
            'action' => (string) $row['action'], 'status' => (string) $row['status'],
            'refusal' => $row['refusal'] === null ? null : (string) $row['refusal'], 'place_name' => (string) $row['place_name'],
            'other_form_id' => $row['other_form_id'] === null ? null : (string) $row['other_form_id'],
            'other_name' => $row['other_name'] === null ? null : (string) $row['other_name'],
            'goods' => $row['goods'] === null ? null : (string) $row['goods'], 'goods_count' => (int) $row['goods_count'],
            'caps' => (int) $row['caps'], 'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'gamets' => (int) $row['gamets']];
    }

    /** A boolean column as either PostgreSQL driver returns it. */
    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }
}
