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
    public const FACT_RULES = ['crime', 'death', 'downed', 'rumor', 'happening'];

    /** A read-only management page from the sole active playthrough. */
    public static function inspect(string $view, int $limit, int $offset, array $filters = []): array
    {
        return WorldKnowledgeGameplayDao::shared()->inspect($view, $limit, $offset, $filters);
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

    /**
     * Adds a fact unless its happening is held already; $rating is its severity, score and expiry, or null.
     *
     * @param list<array{after: int, tags: list<string>}> $spread
     * @param array{severity: string, score: int, expires: ?int}|null $rating
     */
    public static function addFact(?object $db, string $playthroughId, string $subjectTag, string $subjectName, string $rule,
        string $text, array $audienceTags, array $spread, string $sourceKey, int $gamets, ?array $rating = null,
        ?string $renewKey = null): bool
    {
        return WorldKnowledgeGameplayDao::current($db)->addFact($playthroughId, $subjectTag, $subjectName, $rule, $text,
            $audienceTags, $spread, $sourceKey, $gamets, $rating, $renewKey);
    }

    /** Renews the live fact a repeat shares its renew key with; see WorldKnowledgeGameplayDao::renewFact. @param list<string> $audienceTags */
    public static function renewFact(?object $db, string $playthroughId, string $renewKey, int $gamets, array $audienceTags,
        int $gamesPerDay, int $windowDays, \Closure $lifetime, ?string $supersededBy = null): bool
    {
        return WorldKnowledgeGameplayDao::current($db)->renewFact($playthroughId, $renewKey, $gamets, $audienceTags, $gamesPerDay,
            $windowDays, $lifetime, $supersededBy);
    }

    /** Adds a hand-written rumor unless the load changed; see WorldKnowledgeGameplayDao::addManualRumor. @param list<string> $audienceTags */
    public static function addManualRumor(array $load, string $subjectTag, string $subjectName, string $text, array $audienceTags,
        string $sourceKey, int $days, int $gamesPerDay): ?int
    {
        return WorldKnowledgeGameplayDao::current(null)->addManualRumor($load, $subjectTag, $subjectName, $text, $audienceTags,
            $sourceKey, $days, $gamesPerDay);
    }

    /** Change only visibility for the reviewed fact on this load. */
    public static function setSuppressed(array $load, int $factId, string $revision, bool $suppressed): bool
    {
        return WorldKnowledgeGameplayDao::current(null)->setSuppressed($load, $factId, $revision, $suppressed);
    }

    /** Extends one live fact once per game day; see WorldKnowledgeGameplayDao::extendFact. */
    public static function extendFact(array $load, int $factId, int $days, int $gamesPerDay, int $windowDays): array|string|null
    {
        return WorldKnowledgeGameplayDao::current(null)->extendFact($load, $factId, $days, $gamesPerDay, $windowDays);
    }

    /** Deletes facts long expired; see WorldKnowledgeGameplayDao::retireExpired. */
    public static function retireExpired(array $load, int $days, int $gamesPerDay, int $limit): ?int
    {
        return WorldKnowledgeGameplayDao::current(null)->retireExpired($load, $days, $gamesPerDay, $limit);
    }

    /** Whether facts wait for retirement; see WorldKnowledgeGameplayDao::hasRetirable. */
    public static function hasRetirable(array $load, int $days, int $gamesPerDay): bool
    {
        return WorldKnowledgeGameplayDao::current(null)->hasRetirable($load, $days, $gamesPerDay);
    }

    /** Folds one witnessed player murder into one held fact; see WorldKnowledgeGameplayDao::foldMurder. @param list<string> $audienceTags */
    public static function foldMurder(?object $db, string $playthroughId, string $rule, string $textEnd, int $from, int $to,
        ?string $subjectTag, ?string $subjectName, ?string $text, array $audienceTags, array $spread = [], ?array $rating = null,
        ?string $deathKey = null): bool
    {
        return WorldKnowledgeGameplayDao::current($db)->foldMurder($playthroughId, $rule, $textEnd, $from, $to, $subjectTag,
            $subjectName, $text, $audienceTags, $spread, $rating, $deathKey);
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
    public static function storeRumorScan(array $load, int $day, int $gamets, \Closure $write, array $factIds = []): bool
    {
        return WorldKnowledgeGameplayDao::current(null)->storeRumorScan($load, $day, $gamets, $write, $factIds);
    }

    /** Facts play taught about a subject in a span of game time; see WorldKnowledgeGameplayDao::countFacts. */
    public static function countFacts(?object $db, string $playthroughId, string $subjectTag, int $from, int $to, string $textEnd = ''): int
    {
        return WorldKnowledgeGameplayDao::current($db)->countFacts($playthroughId, $subjectTag, $from, $to, $textEnd);
    }

    /** Stops telling a registered NPC's death once it is alive again; see WorldKnowledgeGameplayDao::endDeathFacts. */
    public static function endDeathFacts(?object $db, string $playthroughId, int $actorIdentityId, int $gamets): int
    {
        return WorldKnowledgeGameplayDao::current($db)->endDeathFacts($playthroughId, $actorIdentityId, $gamets);
    }

    /** Removes the facts the game taught after game time $gamets (an earlier save was loaded) and the rumor scan markers of those days; returns how many facts. */
    public static function forgetFactsAfter(?object $db, string $playthroughId, int $gamets): int
    {
        return WorldKnowledgeGameplayDao::current($db)->forgetFactsAfter($playthroughId, $gamets);
    }

    /**
     * The newest facts up to $gamets that may have reached one of $readerTags and are still told at $now, newest first; see
     * WorldKnowledgeGameplayDao::factsFor.
     *
     * @param list<string> $readerTags
     * @return list<array{subject_tag: string, subject_name: string, rule: string, fact_text: string, audience_tags: list<string>, spread: list<array{after: int, tags: list<string>}>, gamets: int}>
     */
    public static function factsFor(?object $db, string $playthroughId, array $readerTags, int $since, int $oldest, int $now,
        int $gamets, int $limit): array
    {
        return WorldKnowledgeGameplayDao::current($db)->factsFor($playthroughId, $readerTags, $since, $oldest, $now, $gamets, $limit);
    }

    /** The rumors waiting for the rumor judge; see WorldKnowledgeGameplayDao::unjudgedRumors. */
    public static function unjudgedRumors(array $load, int $limit): array
    {
        return WorldKnowledgeGameplayDao::current(null)->unjudgedRumors($load, $limit);
    }

    /** Writes the rumor judge's verdicts unless the load changed; see WorldKnowledgeGameplayDao::storeRumorVerdicts. */
    public static function storeRumorVerdicts(array $load, array $verdicts): ?int
    {
        return WorldKnowledgeGameplayDao::current(null)->storeRumorVerdicts($load, $verdicts);
    }
}
