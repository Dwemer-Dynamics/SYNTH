<?php

/**
 * Application-facing access to private narrator dynamic profile settings and state-bound overrides.
 */
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NarratorDynamicProfileDao;

final class NarratorDynamicProfile
{
    /**
     * @return array{enabled: bool, fields: list<string>, revision: int}
     */
    public static function setting(string $playthroughId, string $definitionId, ?object $db = null): array
    {
        return NarratorDynamicProfileDao::current($db)->setting($playthroughId, $definitionId);
    }

    /**
     * @return array<string, array{enabled: bool, fields: list<string>, revision: int}>
     */
    public static function settingsForPlaythrough(string $playthroughId, ?object $db = null): array
    {
        return NarratorDynamicProfileDao::current($db)->settingsForPlaythrough($playthroughId);
    }

    /**
     * @param list<string> $fields
     * @return array{enabled: bool, fields: list<string>, revision: int}
     */
    public static function saveSetting(
        string $playthroughId,
        string $definitionId,
        bool $enabled,
        array $fields,
        ?int $expectedRevision = null,
        ?object $db = null
    ): array {
        return NarratorDynamicProfileDao::current($db)->saveSetting($playthroughId, $definitionId, $enabled, $fields, $expectedRevision);
    }

    /**
     * @return array<string, string>|null
     */
    public static function latestForState(
        string $playthroughId,
        int $stateId,
        string $definitionId,
        int $sourceRevisionId,
        ?object $db = null
    ): ?array {
        return NarratorDynamicProfileDao::current($db)->latestForState($playthroughId, $stateId, $definitionId, $sourceRevisionId);
    }

    /**
     * @param array<string, string> $fields
     */
    public static function saveProfile(
        string $playthroughId,
        int $stateId,
        string $definitionId,
        int $sourceRevisionId,
        array $fields,
        ?object $db = null
    ): int {
        return NarratorDynamicProfileDao::current($db)->saveProfile($playthroughId, $stateId, $definitionId, $sourceRevisionId, $fields);
    }

    /**
     * @return list<array{event_id: int, type: string, data: string, gamets: int, localts: int}>
     */
    public static function recentWitnessedEvents(string $playthroughId, int $maxGamets, int $limit, ?object $db = null): array
    {
        return NarratorDynamicProfileDao::current($db)->recentWitnessedEvents($playthroughId, $maxGamets, $limit);
    }

    public static function newestGamets(string $playthroughId, ?object $db = null): int
    {
        return NarratorDynamicProfileDao::current($db)->newestGamets($playthroughId);
    }

    public static function storageReady(?object $db = null): bool
    {
        return NarratorDynamicProfileDao::current($db)->storageReady();
    }
}
