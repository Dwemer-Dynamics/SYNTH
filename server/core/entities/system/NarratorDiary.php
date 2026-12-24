<?php

/**
 * Application-facing access to private narrator diary targets, opt-in settings, and written entries.
 */
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NarratorDiaryDao;

final class NarratorDiary
{
    public static function target(string $playthroughId, string $sessionId, int $stateId, bool $confirmed, ?object $db = null): void
    {
        NarratorDiaryDao::current($db)->target($playthroughId, $sessionId, $stateId, $confirmed);
    }

    public static function confirm(string $playthroughId, string $sessionId, int $stateId, ?object $db = null): void
    {
        NarratorDiaryDao::current($db)->confirm($playthroughId, $sessionId, $stateId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function selected(string $playthroughId, string $sessionId, ?object $db = null): ?array
    {
        return NarratorDiaryDao::current($db)->selected($playthroughId, $sessionId);
    }

    public static function enable(string $playthroughId, string $sessionId, string $definitionId, int $expectedRevision, bool $enabled, ?object $db = null): int
    {
        return NarratorDiaryDao::current($db)->enable($playthroughId, $sessionId, $definitionId, $expectedRevision, $enabled);
    }

    /**
     * @return list<array{definition_id: string, name: string}>
     */
    public static function authors(string $playthroughId, ?object $db = null): array
    {
        return NarratorDiaryDao::current($db)->authors($playthroughId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function entries(string $playthroughId, string $definitionId, int $offset, int $limit = NarratorDiaryDao::PAGE_SIZE + 1, ?object $db = null): array
    {
        return NarratorDiaryDao::current($db)->entries($playthroughId, $definitionId, $offset, $limit);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function audioEntry(string $playthroughId, string $definitionId, int $entryId, ?object $db = null): ?array
    {
        return NarratorDiaryDao::current($db)->audioEntry($playthroughId, $definitionId, $entryId);
    }

    /**
     * @return list<array{event_id: int, gamets: int, localts: int, text: string}>
     */
    public static function sources(string $playthroughId, string $playerName, int $limit = NarratorDiaryDao::MAX_SOURCES, ?object $db = null): array
    {
        return NarratorDiaryDao::current($db)->sources($playthroughId, $playerName, $limit);
    }

    /**
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public static function exclusive(string $playthroughId, callable $write, ?object $db = null): mixed
    {
        return NarratorDiaryDao::current($db)->exclusive($playthroughId, $write);
    }

    public static function existing(string $playthroughId, string $definitionId, int $lastEventId, ?object $db = null): bool
    {
        return NarratorDiaryDao::current($db)->existing($playthroughId, $definitionId, $lastEventId);
    }

    public static function publish(
        string $playthroughId,
        string $definitionId,
        int $revisionId,
        string $authorName,
        int $lastEventId,
        int $gamets,
        string $body,
        ?object $db = null
    ): int {
        return NarratorDiaryDao::current($db)->publish($playthroughId, $definitionId, $revisionId, $authorName, $lastEventId, $gamets, $body);
    }

    public static function discardAfterSave(string $playthroughId, int $gamets, ?object $db = null): int
    {
        return NarratorDiaryDao::current($db)->discardAfterSave($playthroughId, $gamets);
    }

    /**
     * @return array{playthrough_id: string, session_id: string, active_generation: int}|null
     */
    public static function activeSession(?object $db = null): ?array
    {
        return NarratorDiaryDao::current($db)->activeSession();
    }

    public static function sessionActive(string $playthroughId, string $sessionId, ?object $db = null): bool
    {
        return NarratorDiaryDao::current($db)->sessionActive($playthroughId, $sessionId);
    }

    public static function storageReady(?object $db = null): bool
    {
        return NarratorDiaryDao::current($db)->storageReady();
    }
}
