<?php

// Reads and writes core_worldknowledge_acquaintance and core_worldknowledge_fact, the gameplay layer of World Knowledge
// (managers/WorldKnowledgeManager/GameplayKnowledge). Acquaintances are only added; the one update counts meeting days.
// Facts are added, merged once into a witnessed murder, and removed when an earlier save is loaded.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Who knows whom and the facts NPCs learned, per playthrough. */
final class WorldKnowledgeGameplayDao
{
    use UsesEntityManager;

    /** Resolve one current load and its page in one snapshot. Never fall back to the newest historical save. */
    public function inspect(string $view, int $limit, int $offset): array
    {
        [$table, $fields] = match ($view) {
            'world' => ['core_quest_milestone', 'quest_plugin, quest_form_id, quest_name, kind, stage, failed, source'],
            'people' => ['core_worldknowledge_acquaintance', 'subject_tag, subject_name, reader_tag, level, rule'],
            'facts', 'rumors' => ['core_worldknowledge_fact',
                'subject_tag, subject_name, rule, fact_text, array_to_json(audience_tags) AS audience, spread'],
        };
        $filter = $view === 'rumors' ? " AND jsonb_array_length(spread) > 0" : '';
        $rows = $this->connection()->fetchAllAssociative(
            "WITH current_load AS (
                SELECT r.playthrough_id, r.runtime_variant,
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
             )
             SELECT s.playthrough_id, s.runtime_variant, s.ticks, page.*
               FROM current_load s LEFT JOIN LATERAL (
                   SELECT gamets, {$fields}, id
                     FROM public.{$table}
                    WHERE playthrough_id = s.playthrough_id
                      AND gamets BETWEEN 0 AND s.ticks
                      {$filter}
                    ORDER BY gamets DESC, id DESC LIMIT ? OFFSET ?
               ) page ON true
              ORDER BY page.gamets DESC, page.id DESC",
            [$limit + 1, $offset]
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
            unset($row['id'], $row['playthrough_id'], $row['runtime_variant'], $row['ticks']);
            if (isset($row['failed'])) {
                $row['failed'] = in_array($row['failed'], [true, 't', '1', 1], true);
            }
            if (isset($row['audience'])) {
                $row['audience'] = json_decode($row['audience'], true, 8, JSON_THROW_ON_ERROR);
                $row['spread'] = json_decode($row['spread'], true, 8, JSON_THROW_ON_ERROR);
            }
            $items[] = $row;
        }

        return ['scope' => ['playthrough' => $head['playthrough_id'], 'variant' => $head['runtime_variant'],
            'ticks' => (int) $head['ticks']], 'items' => $items, 'has_more' => count($rows) > $limit];
    }

    /** Adds an acquaintance unless it is held already; returns whether it was new. */
    public function addAcquaintance(string $playthroughId, string $subjectTag, string $subjectName, string $readerTag,
        string $level, string $rule, int $gamets): bool
    {
        return $this->connection()->executeStatement(
            'INSERT INTO public.core_worldknowledge_acquaintance
                (playthrough_id, subject_tag, subject_name, reader_tag, level, rule, gamets)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (playthrough_id, subject_tag, reader_tag, level) DO NOTHING',
            [$playthroughId, $subjectTag, $subjectName, $readerTag, $level, $rule, $gamets]
        ) > 0;
    }

    /**
     * Counts a meeting on game day $day for the basic acquaintance (adding it first), once per day, and returns the
     * number of different days counted.
     */
    public function countMeeting(string $playthroughId, string $subjectTag, string $subjectName, string $readerTag,
        string $rule, int $gamets, int $day): int
    {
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

    /** Adds a fact unless its happening is held already; returns whether it was new. @param list<array{after: int, tags: list<string>}> $spread */
    public function addFact(string $playthroughId, string $subjectTag, string $subjectName, string $rule, string $text,
        array $audienceTags, array $spread, string $sourceKey, int $gamets): bool
    {
        $spreadTags = [];
        foreach ($spread as $step) {
            $spreadTags = array_merge($spreadTags, $step['tags']);
        }

        return $this->connection()->executeStatement(
            'INSERT INTO public.core_worldknowledge_fact
                (playthrough_id, subject_tag, subject_name, rule, fact_text, audience_tags, spread, spread_tags, source_key, gamets)
             VALUES (?, ?, ?, ?, ?, CAST(? AS text[]), CAST(? AS jsonb), CAST(? AS text[]), ?, ?)
             ON CONFLICT (playthrough_id, source_key) DO NOTHING',
            [$playthroughId, $subjectTag, $subjectName, $rule, $text, self::textArray($audienceTags),
             json_encode($spread, JSON_THROW_ON_ERROR), self::textArray(array_values(array_unique($spreadTags))), $sourceKey, $gamets]
        ) > 0;
    }

    /**
     * Folds one witnessed player murder into one held fact: the newest fact of $rule learned between $from and $to whose
     * text ends with $textEnd becomes a witnessed ('crime') fact, with the given subject and text when not null and
     * $audienceTags added (existing tags first, at most 16). A folded fact no longer matches, so each pairs once.
     * Returns whether a fact was folded.
     *
     * @param list<string> $audienceTags
     */
    public function foldMurder(string $playthroughId, string $rule, string $textEnd, int $from, int $to, ?string $subjectTag,
        ?string $subjectName, ?string $text, array $audienceTags): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_worldknowledge_fact f SET rule = 'crime',
                subject_tag = COALESCE(CAST(? AS text), f.subject_tag), subject_name = COALESCE(CAST(? AS text), f.subject_name),
                fact_text = COALESCE(CAST(? AS text), f.fact_text),
                audience_tags = ARRAY(SELECT u.t FROM unnest(f.audience_tags || CAST(? AS text[])) WITH ORDINALITY u(t, n)
                                      GROUP BY u.t ORDER BY min(u.n) LIMIT 16)
             WHERE f.id = (SELECT id FROM public.core_worldknowledge_fact
                            WHERE playthrough_id = ? AND rule = ? AND gamets BETWEEN ? AND ?
                              AND right(fact_text, length(CAST(? AS text))) = ?
                            ORDER BY gamets DESC, id DESC LIMIT 1 FOR UPDATE)",
            [$subjectTag, $subjectName, $text, self::textArray($audienceTags), $playthroughId, $rule, $from, $to, $textEnd, $textEnd]
        ) > 0;
    }

    /** Removes the facts learned after game time $gamets, which the loaded earlier save never reached; returns how many. */
    public function forgetFactsAfter(string $playthroughId, int $gamets): int
    {
        return $this->connection()->executeStatement(
            'DELETE FROM public.core_worldknowledge_fact WHERE playthrough_id = ? AND gamets > ?',
            [$playthroughId, $gamets]
        );
    }

    /**
     * The newest facts learned between $since and $gamets whose audience or spread meets one of $readerTags, newest
     * first, at most $limit. The caller still checks each spread step's game time.
     *
     * @param list<string> $readerTags
     * @return list<array{subject_tag: string, subject_name: string, rule: string, fact_text: string, audience_tags: list<string>, spread: list<array{after: int, tags: list<string>}>, gamets: int}>
     */
    public function factsFor(string $playthroughId, array $readerTags, int $since, int $gamets, int $limit): array
    {
        if ($readerTags === []) {
            return [];
        }
        $tags = self::textArray($readerTags);
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT subject_tag, subject_name, rule, fact_text, array_to_json(audience_tags) AS audience, spread, gamets
             FROM public.core_worldknowledge_fact
             WHERE playthrough_id = ? AND gamets >= ? AND gamets <= ?
               AND (audience_tags && CAST(? AS text[]) OR spread_tags && CAST(? AS text[]))
             ORDER BY gamets DESC, id DESC LIMIT ' . max(1, $limit),
            [$playthroughId, $since, $gamets, $tags, $tags]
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

    // A PostgreSQL text[] literal of access tags; callers pass only [a-z0-9_] tags, so no quoting is needed.
    private static function textArray(array $tags): string
    {
        return '{' . implode(',', $tags) . '}';
    }
}
