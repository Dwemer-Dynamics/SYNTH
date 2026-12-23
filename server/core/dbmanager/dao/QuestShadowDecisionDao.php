<?php

// Reads and writes core_quest_shadow_decision, the logged shadow quest decisions (managers/QuestManager/QuestShadowDecision).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** One logged decision per dialogue request of a playthrough. */
final class QuestShadowDecisionDao
{
    use UsesEntityManager;

    /** Whether this request of the playthrough already has a decision. */
    public function exists(string $playthroughId, string $requestId): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_quest_shadow_decision WHERE playthrough_id = ? AND request_id = ?',
            [$playthroughId, $requestId]
        ) !== false;
    }

    /**
     * Stores one decision unless the request already has one; false then.
     *
     * @param array{playthrough_id: string, session_id: string, request_id: string, npc_name: string, outcome: string,
     *     reason: ?string, options_count: int, chosen_quest: ?string, chosen_name: ?string, probability: ?float,
     *     result: array<string, mixed>} $decision
     */
    public function store(array $decision): bool
    {
        return $this->connection()->executeStatement(
            "INSERT INTO public.core_quest_shadow_decision
                (playthrough_id, session_id, request_id, npc_name, mode, outcome, reason, options_count, chosen_quest, chosen_name,
                 probability, result)
             VALUES (?, ?, ?, ?, 'shadow', ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))
             ON CONFLICT (playthrough_id, request_id) DO NOTHING",
            [$decision['playthrough_id'], $decision['session_id'], $decision['request_id'], $decision['npc_name'],
             $decision['outcome'], $decision['reason'], $decision['options_count'], $decision['chosen_quest'],
             $decision['chosen_name'], $decision['probability'],
             json_encode($decision['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        ) > 0;
    }
}
