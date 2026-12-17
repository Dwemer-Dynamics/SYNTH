<?php

// The gameplay layer of World Knowledge as managers read and write it (core_worldknowledge_acquaintance,
// core_worldknowledge_fact). $db is the request's legacy session when the caller holds its transaction.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayDao;

/** Who knows whom and the facts NPCs learned from play, per playthrough. Rows are only added. */
final class WorldKnowledgeGameplay
{
    public const LEVELS = ['basic', 'advanced'];
    public const ACQUAINTANCE_RULES = ['talk', 'party', 'heard_of', 'quest'];
    public const FACT_RULES = ['crime', 'downed'];

    /** A read-only management page from the sole active playthrough. */
    public static function inspect(string $view, int $limit, int $offset): array
    {
        return WorldKnowledgeGameplayDao::shared()->inspect($view, $limit, $offset);
    }

    /** Adds an acquaintance unless it is held already; returns whether it was new. */
    public static function addAcquaintance(?object $db, string $playthroughId, string $subjectTag, string $subjectName,
        string $readerTag, string $level, string $rule, int $gamets): bool
    {
        return WorldKnowledgeGameplayDao::current($db)->addAcquaintance($playthroughId, $subjectTag, $subjectName, $readerTag,
            $level, $rule, $gamets);
    }

    /** Counts a meeting once per game day on the basic acquaintance; returns the days counted so far. */
    public static function countMeeting(?object $db, string $playthroughId, string $subjectTag, string $subjectName,
        string $readerTag, string $rule, int $gamets, int $day): int
    {
        return WorldKnowledgeGameplayDao::current($db)->countMeeting($playthroughId, $subjectTag, $subjectName, $readerTag,
            $rule, $gamets, $day);
    }

    /**
     * Readers of each subject by level, learned at or before $gamets.
     *
     * @param list<string> $subjectTags
     * @return array<string, array<string, list<string>>>
     */
    public static function readersOf(?object $db, string $playthroughId, array $subjectTags, int $gamets, int $perSubject): array
    {
        return WorldKnowledgeGameplayDao::current($db)->readersOf($playthroughId, $subjectTags, $gamets, $perSubject);
    }

    /**
     * What one reader knows of the given subjects at or before $gamets.
     *
     * @param list<string> $subjectTags
     * @return array<string, array{subject_name: string, level: string, rule: string, contact_days: int}>
     */
    public static function knownBy(?object $db, string $playthroughId, string $readerTag, array $subjectTags, int $gamets): array
    {
        return WorldKnowledgeGameplayDao::current($db)->knownBy($playthroughId, $readerTag, $subjectTags, $gamets);
    }

    /** Adds a fact unless its happening is held already. @param list<array{after: int, tags: list<string>}> $spread */
    public static function addFact(?object $db, string $playthroughId, string $subjectTag, string $subjectName, string $rule,
        string $text, array $audienceTags, array $spread, string $sourceKey, int $gamets): bool
    {
        return WorldKnowledgeGameplayDao::current($db)->addFact($playthroughId, $subjectTag, $subjectName, $rule, $text,
            $audienceTags, $spread, $sourceKey, $gamets);
    }

    /**
     * The newest facts between $since and $gamets that may have reached one of $readerTags, newest first.
     *
     * @param list<string> $readerTags
     * @return list<array{subject_tag: string, subject_name: string, rule: string, fact_text: string, audience_tags: list<string>, spread: list<array{after: int, tags: list<string>}>, gamets: int}>
     */
    public static function factsFor(?object $db, string $playthroughId, array $readerTags, int $since, int $gamets, int $limit): array
    {
        return WorldKnowledgeGameplayDao::current($db)->factsFor($playthroughId, $readerTags, $since, $gamets, $limit);
    }
}
