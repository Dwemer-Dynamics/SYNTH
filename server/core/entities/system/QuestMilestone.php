<?php

// The quest steps a playthrough reached, as managers read and write them (core_quest_milestone).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\QuestMilestoneDao;

/** Quest memory: each quest started, stopped or stage set, kept once per playthrough. */
final class QuestMilestone
{
    public const KINDS = ['started', 'stage', 'stopped'];
    public const SOURCES = ['event', 'journal'];

    /**
     * Stores the steps the playthrough does not hold yet; returns how many were new. $db is the request's legacy
     * session when the caller holds its transaction.
     *
     * @param list<array{quest_plugin: string, quest_form_id: string, quest_name: string, kind: string, stage: int, failed: bool}> $steps
     */
    public static function record(?object $db, string $playthroughId, string $sessionId, string $source, int $gamets, array $steps): int
    {
        return $steps === [] ? 0 : QuestMilestoneDao::current($db)->record($playthroughId, $sessionId, $source, $gamets, $steps);
    }

    /**
     * The newest steps reached at or before $gamets (0: any time), newest first, at most $limit.
     *
     * @return list<array{quest_plugin: string, quest_form_id: string, quest_name: string, kind: string, stage: int, failed: bool, gamets: int}>
     */
    public static function recent(?object $db, string $playthroughId, int $gamets, int $limit): array
    {
        return QuestMilestoneDao::current($db)->recent($playthroughId, $gamets, $limit);
    }

    /**
     * The stages set at or before $gamets (0: any time), newest first, at most $limit.
     *
     * @return list<array{quest_plugin: string, quest_form_id: string, stage: int, gamets: int}>
     */
    public static function reachedStages(?object $db, string $playthroughId, int $gamets, int $limit): array
    {
        return QuestMilestoneDao::current($db)->reachedStages($playthroughId, $gamets, $limit);
    }
}
