<?php

// The logged shadow quest decisions (core_quest_shadow_decision). Nothing stored here is ever sent to the game.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\QuestShadowDecisionDao;

/** One shadow decision per dialogue request of a playthrough. */
final class QuestShadowDecisionLog
{
    /** Whether the request already has a logged decision. */
    public static function exists(?object $db, string $playthroughId, string $requestId): bool
    {
        return QuestShadowDecisionDao::current($db)->exists($playthroughId, $requestId);
    }

    /**
     * Logs one decision unless the request already has one; false then.
     *
     * @param array{playthrough_id: string, session_id: string, request_id: string, npc_name: string, outcome: string,
     *     reason: ?string, options_count: int, chosen_quest: ?string, chosen_name: ?string, probability: ?float,
     *     result: array<string, mixed>} $decision
     */
    public static function store(?object $db, array $decision): bool
    {
        return QuestShadowDecisionDao::current($db)->store($decision);
    }
}
