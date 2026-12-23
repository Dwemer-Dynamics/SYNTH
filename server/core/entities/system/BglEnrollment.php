<?php

// The Background Life roster as managers read and write it (core_bgl_enrollment). $db is the caller's legacy session when it
// has one; workers and the web API pass null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglEnrollmentDao;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;

/** One playthrough's roster of NPCs that live a background life, and the NPCs automatic enrolment may add. */
final class BglEnrollment
{
    /** @return list<array<string, mixed>> */
    public static function roster(?object $db, string $playthroughId, bool $withRemoved, int $limit): array
    {
        return BglEnrollmentDao::current($db)->roster($playthroughId, $withRemoved, $limit);
    }

    public static function enrolledCount(?object $db, string $playthroughId): int
    {
        return BglEnrollmentDao::current($db)->enrolledCount($playthroughId);
    }

    public static function enroll(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName,
        string $reason, int $gamets, int $max, bool $manual, ?int $expectedIdentityId = null): bool
    {
        return BglEnrollmentDao::current($db)->enroll($playthroughId, $npcFormId, $npcPlugin, $npcName, $reason, $gamets, $max,
            $manual, $expectedIdentityId);
    }

    public static function remove(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets): bool
    {
        return BglEnrollmentDao::current($db)->remove($playthroughId, $npcFormId, $npcPlugin, $gamets);
    }

    /** @return list<array{npc_form_id: string, npc_plugin: string}> */
    public static function due(?object $db, string $playthroughId, int $intervalSeconds, int $limit): array
    {
        return BglEnrollmentDao::current($db)->due($playthroughId, $intervalSeconds, $limit);
    }

    /** @param list<string> $npcFormIds */
    public static function recordMisses(?object $db, string $playthroughId, array $npcFormIds, int $baseSeconds): void
    {
        BglEnrollmentDao::current($db)->recordMisses($playthroughId, $npcFormIds, $baseSeconds);
    }

    /** @param list<string> $npcFormIds */
    public static function clearMisses(?object $db, string $playthroughId, array $npcFormIds): void
    {
        BglEnrollmentDao::current($db)->clearMisses($playthroughId, $npcFormIds);
    }

    /** @return list<array{form_id: string, plugin: string, name: string}> */
    public static function companionCandidates(?object $db, string $sessionId, string $playthroughId, int $contexts, int $limit): array
    {
        return BglEnrollmentDao::current($db)->companionCandidates($sessionId, $playthroughId, $contexts, $limit);
    }

    /** @return list<array{id: int, form_id: string, plugin: string, name: string}> */
    public static function metCandidates(?object $db, string $playthroughId, int $minLines, int $limit): array
    {
        return BglEnrollmentDao::current($db)->metCandidates($playthroughId, $minLines, $limit);
    }

    /** @return list<string> */
    public static function movable(?object $db, string $playthroughId, int $minLines): array
    {
        return BglEnrollmentDao::current($db)->movable($playthroughId, $minLines);
    }

    /** @return list<array{id: int, form_id: string, plugin: string, name: string}> */
    public static function pickable(?object $db, string $playthroughId, int $limit): array
    {
        return BglEnrollmentDao::current($db)->pickable($playthroughId, $limit);
    }

    /** @return array{id: int, form_id: string, plugin: string, name: string}|null */
    public static function identityByForm(?object $db, string $playthroughId, string $formId, string $plugin): ?array
    {
        return BglEnrollmentDao::current($db)->identityByForm($playthroughId, $formId, $plugin);
    }

    /** @return array{id: int, form_id: string, plugin: string, name: string}|null */
    public static function identity(?object $db, string $playthroughId, int $identityId): ?array
    {
        return BglEnrollmentDao::current($db)->identity($playthroughId, $identityId);
    }

    public static function newestGamets(?object $db, ?string $sessionId, string $playthroughId): ?int
    {
        return BglEnrollmentDao::current($db)->newestGamets($sessionId, $playthroughId);
    }

    /** The `world` object of the playthrough's newest context (where the player was then), or null. */
    public static function newestWorld(?object $db, string $playthroughId): ?array
    {
        return BglEnrollmentDao::current($db)->newestWorld($playthroughId);
    }

    /** The playthrough a runtime session belongs to, or null. */
    public static function playthroughOfSession(?object $db, string $sessionId): ?string
    {
        return RuntimeSessionDao::current($db)->playthroughOf($sessionId);
    }
}
