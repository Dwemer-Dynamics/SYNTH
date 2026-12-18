<?php

// The gameplay layer of World Knowledge as managers read and write it (core_worldknowledge_acquaintance,
// core_worldknowledge_fact). $db is the request's legacy session when the caller holds its transaction.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayDao;

/** Who knows whom and the facts NPCs learned from play, per playthrough. */
final class WorldKnowledgeGameplay
{
    public const LEVELS = ['basic', 'advanced'];
    public const ACQUAINTANCE_RULES = ['talk', 'party', 'heard_of', 'quest'];
    public const FACT_RULES = ['crime', 'death', 'downed', 'rumor'];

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

    /** Folds one witnessed player murder into one held fact; see WorldKnowledgeGameplayDao::foldMurder. @param list<string> $audienceTags */
    public static function foldMurder(?object $db, string $playthroughId, string $rule, string $textEnd, int $from, int $to,
        ?string $subjectTag, ?string $subjectName, ?string $text, array $audienceTags): bool
    {
        return WorldKnowledgeGameplayDao::current($db)->foldMurder($playthroughId, $rule, $textEnd, $from, $to, $subjectTag,
            $subjectName, $text, $audienceTags);
    }

    /** The sole active load the daily rumor scan reads from; see WorldKnowledgeGameplayDao::rumorScanLoad. */
    public static function rumorScanLoad(): ?array
    {
        return WorldKnowledgeGameplayDao::current(null)->rumorScanLoad();
    }

    /** The day the daily rumor scan reads next, with its lines; see WorldKnowledgeGameplayDao::rumorScanDay. */
    public static function rumorScanDay(array $load, int $gamesPerDay, int $maxLines): ?array
    {
        return WorldKnowledgeGameplayDao::current(null)->rumorScanDay($load, $gamesPerDay, $maxLines);
    }

    /** Marks a scanned day and runs $write in the same transaction; see WorldKnowledgeGameplayDao::storeRumorScan. */
    public static function storeRumorScan(array $load, int $day, int $gamets, \Closure $write): bool
    {
        return WorldKnowledgeGameplayDao::current(null)->storeRumorScan($load, $day, $gamets, $write);
    }

    /** Removes the facts learned after game time $gamets (an earlier save was loaded) and the rumor scan markers of those days; returns how many facts. */
    public static function forgetFactsAfter(?object $db, string $playthroughId, int $gamets): int
    {
        return WorldKnowledgeGameplayDao::current($db)->forgetFactsAfter($playthroughId, $gamets);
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
