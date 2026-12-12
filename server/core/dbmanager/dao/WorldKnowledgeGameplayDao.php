<?php

// Reads and writes core_worldknowledge_acquaintance and core_worldknowledge_fact, the gameplay layer of World Knowledge
// (managers/WorldKnowledgeManager/GameplayKnowledge). Rows are only added; the one update counts meeting days.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Who knows whom and the facts NPCs learned, per playthrough. */
final class WorldKnowledgeGameplayDao
{
    use UsesEntityManager;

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
