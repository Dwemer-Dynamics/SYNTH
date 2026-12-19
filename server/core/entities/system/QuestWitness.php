<?php

// The quest steps each companion witnessed, as managers read and write them (core_quest_witness).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\QuestWitnessDao;

/** Companion quest memory: each quest step a teammate was present for, kept once per playthrough and companion. */
final class QuestWitness
{
    /**
     * Stores the rows the playthrough does not hold yet; returns how many were new. $db is the request's legacy session
     * when the caller holds its transaction.
     *
     * @param list<array{quest_plugin: string, quest_form_id: string, quest_name: string, objective_text: ?string, kind: string, stage: int, failed: bool, actor_form_id: string, actor_origin_plugin: string}> $rows
     */
    public static function record(?object $db, string $playthroughId, string $sessionId, int $gamets, array $rows): int
    {
        return $rows === [] ? 0 : QuestWitnessDao::current($db)->record($playthroughId, $sessionId, $gamets, $rows);
    }

    /**
     * The newest steps one companion witnessed at or before $gamets (0: any time), newest first, at most $limit.
     *
     * @return list<array{quest_name: string, objective_text: ?string, kind: string, stage: int, failed: bool, gamets: int}>
     */
    public static function recent(?object $db, string $playthroughId, string $actorFormId, string $actorPlugin, int $gamets, int $limit): array
    {
        return QuestWitnessDao::current($db)->recent($playthroughId, $actorFormId, $actorPlugin, $gamets, $limit);
    }

    /** Forgets the steps a playthrough's companions witnessed after $gamets (an earlier save was loaded). */
    public static function forgetAfter(?object $db, string $playthroughId, int $gamets): int
    {
        return QuestWitnessDao::current($db)->forgetAfter($playthroughId, $gamets);
    }
}
