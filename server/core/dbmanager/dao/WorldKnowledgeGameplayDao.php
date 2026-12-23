<?php

// Reads and writes core_worldknowledge_acquaintance and core_worldknowledge_fact, the gameplay layer of World Knowledge
// (managers/WorldKnowledgeManager/GameplayKnowledge). Acquaintances are only added; the one update counts meeting days.
// Facts are added, merged once into a witnessed murder, renewed by a repeat of the same happening or an Extend, and removed
// when an earlier save is loaded (hand-written rumors stay) or long after they expired. Also reads the day the
// daily rumor scan (workers/RumorScan) reads next and writes its markers (core_worldknowledge_rumor_scan), and reads and writes
// the optional rumor judge's verdicts (workers/RumorJudge).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

/** Who knows whom and the facts NPCs learned, per playthrough. */
final class WorldKnowledgeGameplayDao
{
    use UsesEntityManager;

    // Compare the displayed tuple version inside the update so concurrent edits and load changes fail closed.
    // Visibility is independent of expiry. Restoring an expired fact leaves it expired.
    public function setSuppressed(array $load, int $factId, string $revision, bool $suppressed): bool
    {
        $connection = $this->connection();

        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use ($connection, $load, $factId, $revision, $suppressed): bool {
            if (!self::loadHeld($connection, $load)) {
                return false;
            }
            return $connection->executeStatement(
                'UPDATE public.core_worldknowledge_fact SET suppressed = NOT suppressed
                  WHERE id = ? AND playthrough_id = ? AND gamets BETWEEN 0 AND ?
                    AND suppressed <> CAST(? AS boolean) AND md5(json_build_array(CAST(? AS text), id, xmin)::text) = ?',
                [$factId, $load['playthrough_id'], $load['gamets'], $suppressed ? 'true' : 'false', $load['load_key'], $revision]
            ) === 1;
        });
    }

    /** Resolve one current load and its page in one snapshot. Never fall back to the newest historical save. */
    public function inspect(string $view, int $limit, int $offset, array $filters = []): array
    {
        [$table, $fields] = match ($view) {
            'world' => ['core_quest_milestone', 'quest_plugin, quest_form_id, quest_name, kind, stage, failed, source'],
            'people' => ['core_worldknowledge_acquaintance', 'subject_tag, subject_name, reader_tag, level, rule'],
            'facts', 'rumors' => ['core_worldknowledge_fact',
                'subject_tag, subject_name, rule, fact_text, array_to_json(audience_tags) AS audience, spread, severity, score,
                 expires_gamets, judge, source, renewed_gamets, suppressed,
                 md5(json_build_array(s.load_key, row_data.id, row_data.xmin)::text) AS revision'],
        };
        $filter = $view === 'rumors' ? " AND (jsonb_array_length(spread) > 0 OR source = 'manual')" : '';
        // Match literal text before paging. Keep all identifiers fixed and bind every search value.
        $params = [];
        if (($filters['q'] ?? '') !== '') {
            $search = match ($view) {
                'world' => 'quest_name, quest_plugin, quest_form_id, kind, stage, source',
                'people' => 'subject_tag, subject_name, reader_tag, level, rule',
                default => "subject_tag, subject_name, rule, replace(fact_text, '{{player}}', 'The Sole Survivor'),
                            array_to_string(audience_tags, ' '), spread::text, severity, source, judge",
            };
            $filter .= " AND strpos(lower(concat_ws(' ', {$search})), lower(CAST(? AS text))) > 0";
            $params[] = $filters['q'];
        }
        if (in_array($view, ['facts', 'rumors'], true)) {
            if (($filters['state'] ?? '') === 'suppressed') {
                $filter .= ' AND suppressed';
            } elseif (($filters['state'] ?? '') !== '') {
                $filter .= ' AND NOT suppressed';
                $filter .= ' AND COALESCE(expires_gamets, gamets + ?) ' . ($filters['state'] === 'live' ? '>=' : '<') . ' s.ticks';
                $params[] = $filters['window'];
            }
            if (($filters['severity'] ?? '') !== '') {
                $filter .= ' AND severity = ?';
                $params[] = $filters['severity'];
            }
            if (($filters['origin'] ?? '') !== '') {
                $filter .= $filters['origin'] === 'manual' ? " AND source = 'manual'" : " AND source IS DISTINCT FROM 'manual'";
            }
        }
        // Count stored entries against the very same snapshot and time ceiling as the page.
        $summary = $view === 'world' ? 'NULL AS counts' : "(SELECT json_build_object(
            'last_scan', (SELECT max(gamets) FROM public.core_worldknowledge_rumor_scan
                           WHERE playthrough_id = s.playthrough_id AND gamets BETWEEN 0 AND s.ticks),
            'facts', count(*), 'rumors', count(*) FILTER (WHERE jsonb_array_length(spread) > 0 OR source = 'manual'),
            'people', (SELECT count(*) FROM public.core_worldknowledge_acquaintance
                        WHERE playthrough_id = s.playthrough_id AND gamets BETWEEN 0 AND s.ticks))
            FROM public.core_worldknowledge_fact
            WHERE playthrough_id = s.playthrough_id AND gamets BETWEEN 0 AND s.ticks) AS counts";
        $rows = $this->connection()->fetchAllAssociative(
            "WITH current_load AS (
                SELECT r.playthrough_id, r.runtime_variant,
                       md5(json_build_array(r.session_id, r.active_generation, r.runtime_variant)::text) AS load_key,
                       CASE WHEN jsonb_typeof(c.context_payload#>'{world,game_time_ticks}') = 'number'
                            AND (c.context_payload#>>'{world,game_time_ticks}') ~ '^[1-9][0-9]{0,15}$'
                            THEN CASE WHEN (c.context_payload#>>'{world,game_time_ticks}')::bigint <= 9007199254740991
                                      THEN (c.context_payload#>>'{world,game_time_ticks}')::bigint END
                       END AS ticks
                  FROM public.core_runtime_session r JOIN public.core_runtime_context c
                    ON c.session_id = r.session_id AND c.generation = r.active_generation
                   AND c.playthrough_id = r.playthrough_id
                 WHERE r.session_id = (SELECT min(session_id) FROM public.core_runtime_session
                                        WHERE state = 'active' HAVING count(*) = 1)
                 ORDER BY c.snapshot_sequence DESC LIMIT 1
             ), overview AS MATERIALIZED (
                SELECT s.*, {$summary} FROM current_load s
             )
             SELECT s.*, page.*
               FROM overview s LEFT JOIN LATERAL (
                   SELECT gamets, {$fields}, id, count(*) OVER () AS matches
                     FROM public.{$table} row_data
                    WHERE playthrough_id = s.playthrough_id
                      AND gamets BETWEEN 0 AND s.ticks
                      {$filter}
                    ORDER BY gamets DESC, id DESC LIMIT ? OFFSET ?
               ) page ON true
              ORDER BY page.gamets DESC, page.id DESC",
            [...$params, $limit + 1, $offset]
        );
        $head = $rows[0] ?? null;
        if (!$head || $head['ticks'] === null || $head['playthrough_id'] === '') {
            return ['scope' => null, 'items' => [], 'has_more' => false];
        }
        $items = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if ($row['id'] === null) {
                break;
            }
            if (array_key_exists('fact_text', $row)) {
                $row['fact_id'] = (int) $row['id'];
                $row['suppressed'] = in_array($row['suppressed'], [true, 't', '1', 1], true);
            }
            unset($row['load_key'], $row['counts'], $row['matches'], $row['id'], $row['playthrough_id'], $row['runtime_variant'], $row['ticks']);
            if (isset($row['failed'])) {
                $row['failed'] = in_array($row['failed'], [true, 't', '1', 1], true);
            }
            if (isset($row['audience'])) {
                $row['audience'] = json_decode($row['audience'], true, 8, JSON_THROW_ON_ERROR);
                $row['spread'] = json_decode($row['spread'], true, 8, JSON_THROW_ON_ERROR);
                $row['score'] = $row['score'] === null ? null : (int) $row['score'];
                $row['expires_gamets'] = $row['expires_gamets'] === null ? null : (int) $row['expires_gamets'];
                $row['renewed_gamets'] = $row['renewed_gamets'] === null ? null : (int) $row['renewed_gamets'];
            }
            $items[] = $row;
        }

        return ['scope' => ['playthrough' => $head['playthrough_id'], 'variant' => $head['runtime_variant'],
            'load_key' => $head['load_key'], 'ticks' => (int) $head['ticks']],
            'counts' => $head['counts'] === null ? null : json_decode($head['counts'], true, 4, JSON_THROW_ON_ERROR),
            'items' => $items, 'total' => $head['matches'] === null && $offset > 0 ? null : (int) $head['matches'],
            'has_more' => count($rows) > $limit];
    }

    /** Adds an acquaintance unless it is held already; returns whether it was new. */
    public function addAcquaintance(string $playthroughId, string $subjectTag, string $subjectName, string $readerTag,
        string $level, string $rule, int $gamets): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $subjectTag, $subjectName, $readerTag, $level, $rule, $gamets) {
                return $this->connection()->executeStatement(
                    'INSERT INTO public.core_worldknowledge_acquaintance
                        (playthrough_id, subject_tag, subject_name, reader_tag, level, rule, gamets)
                     VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON CONFLICT (playthrough_id, subject_tag, reader_tag, level) DO NOTHING',
                    [$playthroughId, $subjectTag, $subjectName, $readerTag, $level, $rule, $gamets]
                ) > 0;
            });
    }

    /**
     * Counts a meeting on game day $day for the basic acquaintance (adding it first), once per day, and returns the
     * number of different days counted.
     */
    public function countMeeting(string $playthroughId, string $subjectTag, string $subjectName, string $readerTag,
        string $rule, int $gamets, int $day): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $subjectTag, $subjectName, $readerTag, $rule, $gamets, $day) {
                $this->addAcquaintance($playthroughId, $subjectTag, $subjectName, $readerTag, 'basic', $rule, $gamets);
                $this->connection()->executeStatement(
                    "UPDATE public.core_worldknowledge_acquaintance SET contact_days = contact_days + 1, last_contact_day = ?
                     WHERE playthrough_id = ? AND subject_tag = ? AND reader_tag = ? AND level = 'basic'
                       AND (last_contact_day IS NULL OR last_contact_day < ?)",
                    [$day, $playthroughId, $subjectTag, $readerTag, $day]
                );

                return (int) $this->connection()->fetchOne(
                    "SELECT contact_days FROM public.core_worldknowledge_acquaintance
                     WHERE playthrough_id = ? AND subject_tag = ? AND reader_tag = ? AND level = 'basic'",
                    [$playthroughId, $subjectTag, $readerTag]
                );
            });
    }

    /**
     * The readers of each subject learned at or before $gamets, by level: [subject_tag => ['basic' => [tag...],
     * 'advanced' => [tag...]]], at most $perSubject readers per subject and level.
     *
     * @param list<string> $subjectTags
     * @return array<string, array<string, list<string>>>
     */
    public function readersOf(string $playthroughId, array $subjectTags, int $gamets, int $perSubject): array
    {
        if ($subjectTags === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT subject_tag, level, reader_tag FROM (
                SELECT subject_tag, level, reader_tag,
                       row_number() OVER (PARTITION BY subject_tag, level ORDER BY gamets DESC, id DESC) AS n
                FROM public.core_worldknowledge_acquaintance
                WHERE playthrough_id = ? AND subject_tag = ANY (CAST(? AS text[])) AND gamets <= ?
             ) ranked WHERE n <= ' . max(1, $perSubject),
            [$playthroughId, self::textArray($subjectTags), $gamets]
        );
        $readers = [];
        foreach ($rows as $row) {
            $readers[(string) $row['subject_tag']][(string) $row['level']][] = (string) $row['reader_tag'];
        }

        return $readers;
    }

    /**
     * What one reader knows of the given subjects at or before $gamets: [subject_tag => {subject_name, level,
     * rule, contact_days}], the advanced level winning.
     *
     * @param list<string> $subjectTags
     * @return array<string, array{subject_name: string, level: string, rule: string, contact_days: int}>
     */
    public function knownBy(string $playthroughId, string $readerTag, array $subjectTags, int $gamets): array
    {
        if ($subjectTags === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT subject_tag, subject_name, level, rule, contact_days FROM public.core_worldknowledge_acquaintance
             WHERE playthrough_id = ? AND reader_tag = ? AND subject_tag = ANY (CAST(? AS text[])) AND gamets <= ?
             ORDER BY (level = 'advanced'), id",
            [$playthroughId, $readerTag, self::textArray($subjectTags), $gamets]
        );
        $known = [];
        foreach ($rows as $row) {
            $tag = (string) $row['subject_tag'];
            $known[$tag] = ['subject_name' => (string) $row['subject_name'], 'level' => (string) $row['level'],
                'rule' => (string) $row['rule'], 'contact_days' => max((int) $row['contact_days'], $known[$tag]['contact_days'] ?? 0)];
        }

        return $known;
    }

    /**
     * Adds a fact unless its happening is held already; returns whether it was new. $rating is the fact's severity, score and
     * expiry (RumorSeverity::rate), or null for a fact without one; $renewKey is what a repeat of the same happening shares.
     *
     * @param list<array{after: int, tags: list<string>}> $spread
     * @param array{severity: string, score: int, expires: ?int}|null $rating
     */
    public function addFact(string $playthroughId, string $subjectTag, string $subjectName, string $rule, string $text,
        array $audienceTags, array $spread, string $sourceKey, int $gamets, ?array $rating = null, ?string $renewKey = null): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $subjectTag, $subjectName, $rule, $text, $audienceTags, $spread, $sourceKey, $gamets, $rating, $renewKey) {
                $spreadTags = [];
                foreach ($spread as $step) {
                    $spreadTags = array_merge($spreadTags, $step['tags']);
                }

                return $this->connection()->executeStatement(
                    'INSERT INTO public.core_worldknowledge_fact
                        (playthrough_id, subject_tag, subject_name, rule, fact_text, audience_tags, spread, spread_tags, source_key, gamets,
                         severity, score, expires_gamets, renew_key)
                     VALUES (?, ?, ?, ?, ?, CAST(? AS text[]), CAST(? AS jsonb), CAST(? AS text[]), ?, ?, ?, ?, ?, ?)
                     ON CONFLICT (playthrough_id, source_key) DO NOTHING',
                    [$playthroughId, $subjectTag, $subjectName, $rule, $text, self::textArray($audienceTags),
                     json_encode($spread, JSON_THROW_ON_ERROR), self::textArray(array_values(array_unique($spreadTags))), $sourceKey, $gamets,
                     $rating['severity'] ?? null, $rating['score'] ?? null, $rating['expires'] ?? null, $renewKey]
                ) > 0;
            });
    }

    /**
     * Renews the newest live fact of the playthrough with $renewKey for a repeat at $gamets: not expired at $gamets (a fact
     * without an expiry within $windowDays of it) and not kept from spreading by the rumor judge (judge none). Unless it was
     * learned or last renewed on the repeat's game day, it is told until $gamets plus $lifetime(its severity) game days (never
     * earlier than before) and $audienceTags join its audience (existing tags first, at most 16). Returns whether a live fact
     * was found, renewed or not, so the caller adds no second one. A fact with a newer fact of the $supersededBy key (a party
     * change undone since) is not live. Hidden matches consume repeats without renewing. Runs inside the caller's transaction.
     *
     * @param list<string> $audienceTags
     * @param \Closure(?string): int $lifetime game days a fact of a severity (null: none) is told from a repeat
     */
    public function renewFact(string $playthroughId, string $renewKey, int $gamets, array $audienceTags, int $gamesPerDay,
        int $windowDays, \Closure $lifetime, ?string $supersededBy = null): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $renewKey, $gamets, $audienceTags, $gamesPerDay, $windowDays, $lifetime, $supersededBy) {
                $connection = $this->connection();
                // Two admissions of one repeat must not both miss the live fact and add two.
                $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('synth-wk-renew:' || ? || ':' || ?, 0))",
                    [$playthroughId, $renewKey]);
                $fact = $connection->fetchAssociative(
                    "SELECT f.id, f.severity, f.gamets, f.renewed_gamets FROM public.core_worldknowledge_fact f
                      WHERE f.playthrough_id = ? AND f.renew_key = ? AND (f.suppressed OR f.judge IS DISTINCT FROM 'none')
                        AND (f.expires_gamets >= ? OR (f.expires_gamets IS NULL AND f.gamets >= ?))
                        AND NOT EXISTS (SELECT 1 FROM public.core_worldknowledge_fact o
                                         WHERE o.playthrough_id = f.playthrough_id AND o.renew_key = CAST(? AS text) AND o.gamets > f.gamets)
                      ORDER BY f.gamets DESC, f.id DESC LIMIT 1 FOR UPDATE OF f",
                    [$playthroughId, $renewKey, $gamets, $gamets - $windowDays * $gamesPerDay, $supersededBy]
                );
                if (!is_array($fact)) {
                    return false;
                }
                // A renewal after the repeat's time belongs to a timeline an earlier save left behind.
                $renewed = (int) ($fact['renewed_gamets'] ?? 0);
                $last = max((int) $fact['gamets'], $renewed <= $gamets ? $renewed : 0);
                if (intdiv($last, $gamesPerDay) >= intdiv($gamets, $gamesPerDay)) {
                    return true;
                }
                // Consume a matching repeat without extending a hidden rumor or creating a visible duplicate.
                $connection->executeStatement(
                    'UPDATE public.core_worldknowledge_fact f SET renewed_gamets = ?,
                        expires_gamets = GREATEST(COALESCE(f.expires_gamets, f.gamets + CAST(? AS bigint)), CAST(? AS bigint)),
                        audience_tags = ARRAY(SELECT u.t FROM unnest(f.audience_tags || CAST(? AS text[])) WITH ORDINALITY u(t, n)
                                              GROUP BY u.t ORDER BY min(u.n) LIMIT 16)
                      WHERE f.id = ? AND NOT f.suppressed',
                    [$gamets, $windowDays * $gamesPerDay,
                     $gamets + $lifetime($fact['severity'] === null ? null : (string) $fact['severity']) * $gamesPerDay,
                     self::textArray($audienceTags), (int) $fact['id']]
                );

                return true;
            });
    }

    /**
     * Adds a hand-written rumor (source manual, rule rumor) for the load's playthrough, dated at the load's game time and told
     * for $days game days, unless the load changed. It has no severity, so it is never judged, and it never spreads. Returns
     * its id, or null when the load changed.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string, gamets: int} $load
     * @param list<string> $audienceTags
     */
    public function addManualRumor(array $load, string $subjectTag, string $subjectName, string $text, array $audienceTags,
        string $sourceKey, int $days, int $gamesPerDay): ?int
    {
        $connection = $this->connection();

        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use ($connection, $load, $subjectTag, $subjectName, $text, $audienceTags,
            $sourceKey, $days, $gamesPerDay): ?int {
            if (!self::loadHeld($connection, $load)) {
                return null;
            }

            return (int) $connection->fetchOne(
                "INSERT INTO public.core_worldknowledge_fact
                    (playthrough_id, subject_tag, subject_name, rule, fact_text, audience_tags, spread, spread_tags, source_key,
                     gamets, expires_gamets, source)
                 VALUES (?, ?, ?, 'rumor', ?, CAST(? AS text[]), '[]'::jsonb, '{}', ?, ?, ?, 'manual')
                 RETURNING id",
                [$load['playthrough_id'], $subjectTag, $subjectName, $text, self::textArray($audienceTags), $sourceKey,
                 $load['gamets'], $load['gamets'] + $days * $gamesPerDay]
            );
        });
    }

    /**
     * Extends one live fact of the load's playthrough (learned at or before the load's game time and still told at it; a fact
     * without an expiry within $windowDays): it is told $days game days from the load's game time, once per game day. Returns
     * ['expires_gamets' => int] when extended, 'not_live' when there is no such fact, 'renewed_today' when it was renewed on
     * the load's game day already, 'lives_longer' when it is told that long already, or null when the load changed.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string, gamets: int} $load
     * @return array{expires_gamets: int}|string|null
     */
    public function extendFact(array $load, int $factId, int $days, int $gamesPerDay, int $windowDays): array|string|null
    {
        $connection = $this->connection();

        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use ($connection, $load, $factId, $days, $gamesPerDay, $windowDays): array|string|null {
            if (!self::loadHeld($connection, $load)) {
                return null;
            }
            $now = $load['gamets'];
            $window = $windowDays * $gamesPerDay;
            $fact = $connection->fetchAssociative(
                'SELECT gamets, COALESCE(expires_gamets, gamets + CAST(? AS bigint)) AS expires, renewed_gamets
                   FROM public.core_worldknowledge_fact
                  WHERE id = ? AND playthrough_id = ? AND NOT suppressed AND gamets <= ?
                    AND COALESCE(expires_gamets, gamets + CAST(? AS bigint)) >= ?
                  FOR UPDATE',
                [$window, $factId, $load['playthrough_id'], $now, $window, $now]
            );
            if (!is_array($fact)) {
                return 'not_live';
            }
            if ($fact['renewed_gamets'] !== null && (int) $fact['renewed_gamets'] <= $now
                && intdiv((int) $fact['renewed_gamets'], $gamesPerDay) >= intdiv($now, $gamesPerDay)) {
                return 'renewed_today';
            }
            $expires = $now + $days * $gamesPerDay;
            if ($expires <= (int) $fact['expires']) {
                return 'lives_longer';
            }
            $connection->executeStatement(
                'UPDATE public.core_worldknowledge_fact SET expires_gamets = ?, renewed_gamets = ? WHERE id = ?',
                [$expires, $now, $factId]
            );

            return ['expires_gamets' => $expires];
        });
    }

    /**
     * Deletes up to $limit facts of the load's playthrough that expired more than $days game days before the load's game
     * time, oldest expiry first, in one transaction, unless the load changed. Returns how many, or null when the load changed.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string, gamets: int} $load
     */
    public function retireExpired(array $load, int $days, int $gamesPerDay, int $limit): ?int
    {
        $connection = $this->connection();

        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use ($connection, $load, $days, $gamesPerDay, $limit): ?int {
            if (!self::loadHeld($connection, $load)) {
                return null;
            }

            return $connection->executeStatement(
                'DELETE FROM public.core_worldknowledge_fact WHERE id IN (
                    SELECT id FROM public.core_worldknowledge_fact
                     WHERE playthrough_id = ? AND expires_gamets < ?
                     ORDER BY expires_gamets, id LIMIT ' . max(1, $limit) . ')',
                [$load['playthrough_id'], $load['gamets'] - $days * $gamesPerDay]
            );
        });
    }

    /** Whether any fact of the load's playthrough expired more than $days game days before the load's game time. */
    public function hasRetirable(array $load, int $days, int $gamesPerDay): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_worldknowledge_fact WHERE playthrough_id = ? AND expires_gamets < ? LIMIT 1',
            [$load['playthrough_id'], $load['gamets'] - $days * $gamesPerDay]
        ) !== false;
    }

    /**
     * Folds one witnessed player murder into one held fact: the newest fact of $rule learned between $from and $to whose
     * text ends with $textEnd becomes a witnessed ('crime') fact, with the given subject and text when not null and
     * $audienceTags added (existing tags first, at most 16). The higher-scored of the held rating and $rating (with its
     * $spread) is kept, so either arrival order gives one reach and lifetime. A folded fact no longer matches, so each
     * pairs once. Returns whether a fact was folded.
     *
     * @param list<string> $audienceTags
     * @param list<array{after: int, tags: list<string>}> $spread
     * @param array{severity: string, score: int, expires: ?int}|null $rating
     */
    public function foldMurder(string $playthroughId, string $rule, string $textEnd, int $from, int $to, ?string $subjectTag,
        ?string $subjectName, ?string $text, array $audienceTags, array $spread = [], ?array $rating = null,
        ?string $deathKey = null): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $rule, $textEnd, $from, $to, $subjectTag, $subjectName, $text, $audienceTags, $spread, $rating, $deathKey) {
                $spreadTags = [];
                foreach ($spread as $step) {
                    array_push($spreadTags, ...$step['tags']);
                }
                $score = $rating['score'] ?? null;

                return $this->connection()->executeStatement(
                    "UPDATE public.core_worldknowledge_fact f SET rule = 'crime',
                        renew_key = COALESCE(CAST(? AS text), f.renew_key),
                        subject_tag = COALESCE(CAST(? AS text), f.subject_tag), subject_name = COALESCE(CAST(? AS text), f.subject_name),
                        fact_text = COALESCE(CAST(? AS text), f.fact_text),
                        audience_tags = ARRAY(SELECT u.t FROM unnest(f.audience_tags || CAST(? AS text[])) WITH ORDINALITY u(t, n)
                                              GROUP BY u.t ORDER BY min(u.n) LIMIT 16),
                        severity = CASE WHEN CAST(? AS smallint) > COALESCE(f.score, -1) THEN CAST(? AS text) ELSE f.severity END,
                        spread = CASE WHEN CAST(? AS smallint) > COALESCE(f.score, -1) THEN CAST(? AS jsonb) ELSE f.spread END,
                        spread_tags = CASE WHEN CAST(? AS smallint) > COALESCE(f.score, -1) THEN CAST(? AS text[]) ELSE f.spread_tags END,
                        expires_gamets = CASE WHEN CAST(? AS smallint) > COALESCE(f.score, -1) THEN CAST(? AS bigint) ELSE f.expires_gamets END,
                        score = GREATEST(f.score, CAST(? AS smallint))
                     WHERE f.id = (SELECT id FROM public.core_worldknowledge_fact
                                    WHERE playthrough_id = ? AND rule = ? AND gamets BETWEEN ? AND ?
                                      AND right(fact_text, length(CAST(? AS text))) = ?
                                    ORDER BY gamets DESC, id DESC LIMIT 1 FOR UPDATE)",
                    [$deathKey, $subjectTag, $subjectName, $text, self::textArray($audienceTags),
                     $score, $rating['severity'] ?? null, $score, json_encode($spread, JSON_THROW_ON_ERROR),
                     $score, self::textArray(array_values(array_unique($spreadTags))), $score, $rating['expires'] ?? null, $score,
                     $playthroughId, $rule, $from, $to, $textEnd, $textEnd]
                ) > 0;
            });
    }

    /**
     * How many facts play itself taught about a subject from $from until before $to; with $textEnd, only those whose text
     * ends with it (the place of a fact about the player).
     */
    public function countFacts(string $playthroughId, string $subjectTag, int $from, int $to, string $textEnd = ''): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_worldknowledge_fact
              WHERE playthrough_id = ? AND subject_tag = ? AND source = 'game' AND gamets >= ? AND gamets < ?
                AND right(fact_text, length(CAST(? AS text))) = ?",
            [$playthroughId, $subjectTag, $from, $to, $textEnd, $textEnd]
        );
    }

    /**
     * Stops telling that a registered NPC died because it is alive again at $gamets: each of its death facts (rule death, a
     * witnessed murder it folded into, rule crime with it as subject, or the copy on the place, rule happening) learned at or before $gamets and still told then ends
     * just before $gamets, which also ends its rumor spread and its renewals. Returns how many. Runs inside the caller's
     * transaction.
     */
    public function endDeathFacts(string $playthroughId, int $actorIdentityId, int $gamets): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $actorIdentityId, $gamets) {
                return $this->connection()->executeStatement(
                    "UPDATE public.core_worldknowledge_fact SET expires_gamets = CAST(? AS bigint) - 1
                      WHERE playthrough_id = ? AND starts_with(renew_key, ?) AND rule IN ('death', 'crime', 'happening') AND source = 'game'
                        AND gamets <= ? AND (expires_gamets IS NULL OR expires_gamets >= ?)",
                    [$gamets, $playthroughId, 'actor-death:' . $actorIdentityId . ':', $gamets, $gamets]
                );
            });
    }

    /**
     * Removes the facts the game taught after game time $gamets, which the loaded earlier save never reached, and the daily
     * rumor scan markers of those days, so they are scanned again; returns how many facts. Hand-written rumors stay: the
     * game-time filter of every read hides them until the game reaches their time again. A renewal or Extend after $gamets
     * is forgotten as a renewal (so a repeat on its day renews again); the lifetime and audience it gave are kept.
     */
    public function forgetFactsAfter(string $playthroughId, int $gamets): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $gamets) {
                $this->connection()->executeStatement(
                    'UPDATE public.core_worldknowledge_fact SET renewed_gamets = NULL WHERE playthrough_id = ? AND renewed_gamets > ?',
                    [$playthroughId, $gamets]
                );
                $this->connection()->executeStatement(
                    'DELETE FROM public.core_worldknowledge_rumor_scan WHERE playthrough_id = ? AND gamets > ?',
                    [$playthroughId, $gamets]
                );

                return $this->connection()->executeStatement(
                    "DELETE FROM public.core_worldknowledge_fact WHERE playthrough_id = ? AND gamets > ? AND source = 'game'",
                    [$playthroughId, $gamets]
                );
            });
    }

    /**
     * The sole active load, for the daily rumor scan: its session, generation and newest context, playthrough, game time,
     * player name and worldspace; null without exactly one active session or a game time.
     *
     * @return array{session_id: string, generation: int, sequence: int, playthrough_id: string, gamets: int, player: string, worldspace: string, load_key: string}|null
     */
    public function rumorScanLoad(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.session_id, c.generation, c.snapshot_sequence, c.playthrough_id,
                    md5(json_build_array(r.session_id, r.active_generation, r.runtime_variant)::text) AS load_key,
                    CASE WHEN jsonb_typeof(c.context_payload#>'{world,game_time_ticks}') = 'number'
                         THEN c.context_payload#>>'{world,game_time_ticks}' END AS ticks,
                    COALESCE(c.context_payload#>>'{player,display_name}', '') AS player,
                    COALESCE(c.context_payload#>>'{world,worldspace}', '') AS worldspace
               FROM public.core_runtime_session r JOIN public.core_runtime_context c
                 ON c.session_id = r.session_id AND c.generation = r.active_generation AND c.playthrough_id = r.playthrough_id
              WHERE r.session_id = (SELECT min(session_id) FROM public.core_runtime_session WHERE state = 'active' HAVING count(*) = 1)
              ORDER BY c.snapshot_sequence DESC LIMIT 1"
        );
        if (!is_array($row) || (string) $row['playthrough_id'] === '' || !is_string($row['ticks'])
            || preg_match('/^[1-9][0-9]{0,15}$/D', $row['ticks']) !== 1 || (int) $row['ticks'] > 9007199254740991) {
            return null;
        }

        return ['load_key' => $row['load_key'], 'session_id' => (string) $row['session_id'], 'generation' => (int) $row['generation'],
            'sequence' => (int) $row['snapshot_sequence'], 'playthrough_id' => (string) $row['playthrough_id'],
            'gamets' => (int) $row['ticks'], 'player' => (string) $row['player'], 'worldspace' => (string) $row['worldspace']];
    }

    /**
     * The game day the rumor scan reads next, from one snapshot: the newest finished day (before the load's own day) with
     * dialogue in the load's saved history, unless that day or a later one has its marker. Returns the day, the game time of
     * its last line or fact, its lines (player lines first, then the newest; at most $maxLines), the display names of the
     * NPCs who heard them (most lines first) and its other facts; null when no day waits.
     *
     * @param array{session_id: string, generation: int, sequence: int, playthrough_id: string, gamets: int} $load
     * @return array{day: int, gamets: int, lines: list<array{type: string, data: string, gamets: int, location: string}>, hearers: list<string>, fact_ids: list<int|string>, facts: list<array{rule: string, fact_text: string, gamets: int}>}|null
     */
    public function rumorScanDay(array $load, int $gamesPerDay, int $maxLines): ?array
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $load, $gamesPerDay, $maxLines): ?array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $parameters = ['lsession' => $load['session_id'], 'lgeneration' => $load['generation'], 'lsequence' => $load['sequence'],
                'playthrough' => $load['playthrough_id']];
            $types = ['lgeneration' => ParameterType::INTEGER, 'lsequence' => ParameterType::INTEGER];
            $today = intdiv($load['gamets'], $gamesPerDay) * $gamesPerDay;
            $last = $connection->fetchOne(self::dayLines() . "
                SELECT d.last FROM (SELECT max(gamets) AS last FROM day_lines WHERE gamets < :today) d
                 WHERE d.last IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.core_worldknowledge_rumor_scan m
                                    WHERE m.playthrough_id = :playthrough AND m.game_day >= d.last / :per_day)",
                $parameters + ['today' => $today, 'per_day' => $gamesPerDay],
                $types + ['today' => ParameterType::INTEGER, 'per_day' => ParameterType::INTEGER]);
            if ($last === false || $last === null) {
                return null;
            }
            $day = intdiv((int) $last, $gamesPerDay);
            $range = ['from' => $day * $gamesPerDay, 'to' => ($day + 1) * $gamesPerDay];
            $rangeTypes = ['from' => ParameterType::INTEGER, 'to' => ParameterType::INTEGER];
            $rows = $connection->fetchAllAssociative(self::dayLines() . "
                SELECT type, data, gamets, location, hearers, player_id FROM day_lines WHERE gamets >= :from AND gamets < :to
                 ORDER BY (type IN ('inputtext', 'inputtext_s')) DESC, gamets DESC, id DESC LIMIT " . max(1, $maxLines),
                $parameters + $range, $types + $rangeTypes);
            $facts = $connection->fetchAllAssociative(
                "SELECT id, rule, fact_text, gamets FROM public.core_worldknowledge_fact
                  WHERE playthrough_id = :playthrough AND NOT suppressed AND rule <> 'rumor' AND gamets >= :from AND gamets < :to
                  ORDER BY gamets DESC, id DESC LIMIT 20",
                ['playthrough' => $load['playthrough_id']] + $range, $rangeTypes);
            $heard = [];
            $lines = [];
            foreach ($rows as $row) {
                $lines[] = ['type' => (string) $row['type'], 'data' => (string) $row['data'], 'gamets' => (int) $row['gamets'],
                    'location' => (string) $row['location']];
                foreach ((array) json_decode((string) $row['hearers'], true) as $id) {
                    if (is_int($id) && $id > 0 && $id !== (int) $row['player_id']) {
                        $heard[$id] = ($heard[$id] ?? 0) + 1;
                    }
                }
            }
            arsort($heard);
            $names = $heard === [] ? [] : $connection->fetchAllKeyValue(
                "SELECT id, display_name FROM public.core_actor_identity
                  WHERE playthrough_id = ? AND id = ANY (CAST(? AS bigint[])) AND COALESCE(btrim(display_name), '') <> ''",
                [$load['playthrough_id'], '{' . implode(',', array_keys($heard)) . '}']);
            $hearers = [];
            foreach (array_keys($heard) as $id) {
                if (isset($names[$id])) {
                    $hearers[] = (string) $names[$id];
                }
            }
            $gamets = (int) $last;
            foreach ($facts as $fact) {
                $gamets = max($gamets, (int) $fact['gamets']);
            }

            return ['day' => $day, 'gamets' => $gamets, 'lines' => $lines, 'hearers' => $hearers,
                'fact_ids' => array_column($facts, 'id'),
                'facts' => array_map(static fn (array $fact): array => ['rule' => (string) $fact['rule'],
                    'fact_text' => (string) $fact['fact_text'], 'gamets' => (int) $fact['gamets']], $facts)];
        });
    }

    /**
     * Stores a scanned day's marker and then runs $write (which adds its rumor facts) in one transaction, unless the load
     * changed (its session is no longer the sole active one or has a newer generation) or the day, or a later one, is
     * marked already. Returns whether it stored them.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string} $load
     */
    public function storeRumorScan(array $load, int $day, int $gamets, \Closure $write, array $factIds = []): bool
    {
        $connection = $this->connection();

        return (bool) TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use ($connection, $load, $day, $gamets, $write, $factIds): bool {
            $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('synth-rumor-scan:' || ?, 0))",
                [$load['playthrough_id']]);
            if (!self::loadHeld($connection, $load)) {
                return false;
            }
            // Discard a worker result if an input vanished or was hidden during inference.
            if ($factIds !== []) {
                $visible = $connection->fetchAllAssociative(
                    'SELECT id FROM public.core_worldknowledge_fact WHERE playthrough_id = ?
                      AND id = ANY(CAST(? AS bigint[])) AND NOT suppressed ORDER BY id FOR SHARE',
                    [$load['playthrough_id'], '{' . implode(',', $factIds) . '}']
                );
                if (count($visible) !== count($factIds)) {
                    return false;
                }
            }
            $marked = $connection->executeStatement(
                'INSERT INTO public.core_worldknowledge_rumor_scan (playthrough_id, game_day, gamets)
                 SELECT ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM public.core_worldknowledge_rumor_scan
                                                   WHERE playthrough_id = ? AND game_day >= ?)
                 ON CONFLICT DO NOTHING',
                [$load['playthrough_id'], $day, $gamets, $load['playthrough_id'], $day]);
            if ($marked < 1) {
                return false;
            }
            $write();

            return true;
        });
    }

    /**
     * The rumors of the load's playthrough waiting for the rumor judge, newest first, at most $limit: facts with a severity
     * that spreads (not minor), no verdict, learned at or before the load's game time and not expired at it.
     *
     * @param array{playthrough_id: string, gamets: int} $load
     * @return list<array{id: int, rule: string, severity: string, fact_text: string}>
     */
    public function unjudgedRumors(array $load, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT id, rule, severity, fact_text FROM public.core_worldknowledge_fact
              WHERE playthrough_id = ? AND NOT suppressed AND judge IS NULL AND severity IN ('notable', 'major', 'legendary')
                AND jsonb_array_length(spread) > 0 AND gamets <= ? AND (expires_gamets IS NULL OR expires_gamets >= ?)
              ORDER BY gamets DESC, id DESC LIMIT " . max(1, $limit),
            [$load['playthrough_id'], $load['gamets'], $load['gamets']]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'rule' => (string) $row['rule'],
            'severity' => (string) $row['severity'], 'fact_text' => (string) $row['fact_text']], $rows);
    }

    /**
     * Writes the rumor judge's verdicts ([fact id => spread|none]) in one transaction, unless the load changed since they
     * were read (its session is no longer the sole active one or has a newer generation). A fact a rewind removed or
     * another run judged is left alone. Returns how many facts were judged, or null when the load changed.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string} $load
     * @param array<int, string> $verdicts
     */
    public function storeRumorVerdicts(array $load, array $verdicts): ?int
    {
        $connection = $this->connection();

        return TimelineStateDao::using($this->entityManager)->editWorld($load['playthrough_id'], function () use ($connection, $load, $verdicts): ?int {
            if (!self::loadHeld($connection, $load)) {
                return null;
            }
            $judged = 0;
            foreach ($verdicts as $id => $verdict) {
                $judged += $connection->executeStatement(
                    'UPDATE public.core_worldknowledge_fact SET judge = ? WHERE id = ? AND playthrough_id = ? AND NOT suppressed AND judge IS NULL',
                    [$verdict, $id, $load['playthrough_id']]);
            }

            return $judged;
        });
    }

    // The dialogue lines of the load's saved history (BglLifeDao lineage; needs :lsession, :lgeneration, :lsequence,
    // :playthrough) with their scene's game time and place, and who heard each: the recorded hearers, else the scene's target
    // and audience. Wait consequences and lines without a game time are left out.
    private static function dayLines(): string
    {
        return BglLifeDao::lineage() . ", day_lines AS (
            SELECT h.id, h.event_payload->>'type' AS type, h.event_payload->>'data' AS data, o.player_identity_id AS player_id,
                   COALESCE(o.context_payload#>>'{world,location}', '') AS location,
                   CASE WHEN jsonb_typeof(h.event_payload->'synth_dialogue_hearer_ids') = 'array'
                        THEN h.event_payload->'synth_dialogue_hearer_ids'
                        ELSE o.audience_identity_ids || COALESCE(to_jsonb(o.target_identity_id), '[]'::jsonb) END AS hearers,
                   CASE WHEN jsonb_typeof(o.context_payload#>'{world,game_time_ticks}') = 'number'
                         AND (o.context_payload#>>'{world,game_time_ticks}') ~ '^[1-9][0-9]{0,15}$'
                        THEN (o.context_payload#>>'{world,game_time_ticks}')::bigint END AS gamets
              FROM public.core_history_event h
              JOIN public.core_runtime_context o ON o.session_id = h.session_id AND o.generation = h.generation
               AND o.snapshot_sequence = COALESCE(h.scene_context_sequence, h.context_sequence) AND o.playthrough_id = h.playthrough_id
             WHERE h.playthrough_id = :playthrough AND " . BglLifeDao::visible('h') . "
               AND (h.event_payload->>'type' IN ('inputtext', 'inputtext_s', 'backgroundchat')
                    OR (h.event_payload->>'type' = 'chat'
                        AND COALESCE(h.event_payload->>'delivery_state', 'spoken') IN ('emitted', 'spoken', 'presented')))
               AND jsonb_typeof(h.event_payload->'data') = 'string'
               AND NOT jsonb_exists(h.event_payload, 'synth_wait_consequence')
        )";
    }

    /**
     * The newest facts learned at or before $gamets whose audience or spread meets one of $readerTags, newest first, at most
     * $limit: a fact without an expiry learned at or after $since, a fact with one not expired at $now (0: unknown, never
     * expired), learned at or after $oldest. A fact the rumor judge kept from spreading (judge none) reaches its audience
     * only. The caller still checks each spread step's game time.
     *
     * @param list<string> $readerTags
     * @return list<array{subject_tag: string, subject_name: string, rule: string, fact_text: string, audience_tags: list<string>, spread: list<array{after: int, tags: list<string>}>, gamets: int}>
     */
    public function factsFor(string $playthroughId, array $readerTags, int $since, int $oldest, int $now, int $gamets, int $limit): array
    {
        if ($readerTags === []) {
            return [];
        }
        $tags = self::textArray($readerTags);
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT subject_tag, subject_name, rule, fact_text, array_to_json(audience_tags) AS audience, spread, gamets
             FROM public.core_worldknowledge_fact
             WHERE playthrough_id = ? AND NOT suppressed AND gamets >= ? AND gamets <= ?
               AND ((expires_gamets IS NULL AND gamets >= ?) OR expires_gamets >= ?)
               AND (audience_tags && CAST(? AS text[])
                    OR (spread_tags && CAST(? AS text[]) AND judge IS DISTINCT FROM 'none'))
             ORDER BY gamets DESC, id DESC LIMIT " . max(1, $limit),
            [$playthroughId, min($oldest, $since), $gamets, $since, $now, $tags, $tags]
        );

        return array_map(static fn (array $row): array => [
            'subject_tag' => (string) $row['subject_tag'],
            'subject_name' => (string) $row['subject_name'],
            'rule' => (string) $row['rule'],
            'fact_text' => (string) $row['fact_text'],
            'audience_tags' => array_values(array_filter((array) json_decode((string) $row['audience'], true), 'is_string')),
            'spread' => array_values(array_filter((array) json_decode((string) $row['spread'], true), 'is_array')),
            'gamets' => (int) $row['gamets'],
        ], $rows);
    }

    // Lock the reviewed generation first. A session writer may already hold the row and still need to update it.
    private static function loadHeld(object $connection, array $load): bool
    {
        if ($connection->fetchOne('SHOW transaction_isolation') !== 'read committed') {
            return false;
        }
        $key = $connection->fetchOne(
            "SELECT md5(json_build_array(session_id, active_generation, runtime_variant)::text)
               FROM public.core_runtime_session
              WHERE session_id = ? AND state = 'active' AND active_generation = ? AND playthrough_id = ?
                FOR SHARE",
            [$load['session_id'], $load['generation'], $load['playthrough_id']]);
        if ($key === false || (isset($load['load_key']) && $key !== $load['load_key'])) {
            return false;
        }

        // Fence inserts and activations through commit. Never wait for a writer that may need our row lock.
        $connection->executeStatement('SAVEPOINT synth_knowledge_owner');
        try {
            $connection->executeStatement('LOCK TABLE public.core_runtime_session IN SHARE MODE NOWAIT');
        } catch (\Doctrine\DBAL\Exception\DriverException $error) {
            // The shared session driver omits SQLSTATE. Propagate known non-contention errors.
            if ($error->getSQLState() !== null && $error->getSQLState() !== '55P03') {
                throw $error;
            }
            $connection->executeStatement('ROLLBACK TO SAVEPOINT synth_knowledge_owner');
            return false;
        }
        $connection->executeStatement('RELEASE SAVEPOINT synth_knowledge_owner');

        // The row lock may have waited with an older snapshot. Count again under the table lock.
        return (int) $connection->fetchOne(
            "SELECT count(*) FROM public.core_runtime_session WHERE state = 'active'"
        ) === 1;
    }

    // A PostgreSQL text[] literal of access tags; callers pass only [a-z0-9_] tags, so no quoting is needed.
    private static function textArray(array $tags): string
    {
        return '{' . implode(',', $tags) . '}';
    }
}
