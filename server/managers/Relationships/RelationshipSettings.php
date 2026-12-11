<?php

/**
 * The relationship settings under chevo's names. SYNTH keeps its stored keys (conf_schema.json), as P11 did for private
 * thoughts: relationship.evaluation.connector_id is the existing RELLLM_CONNECTOR, relationships.update_chance is
 * RELATIONSHIPS_UPDATE_CHANCE.
 */
declare(strict_types=1);

namespace Synth\Managers\Relationships;

final class RelationshipSettings
{
    public const EVALUATION_CONNECTOR_ID = 'relationship.evaluation.connector_id';
    public const EVALUATION_CONNECTOR_KEY = 'RELLLM_CONNECTOR';
    public const UPDATE_CHANCE = 'relationships.update_chance';
    public const UPDATE_CHANCE_KEY = 'RELATIONSHIPS_UPDATE_CHANCE';

    /** The relationship connector id, or null when none is configured. There is no fallback connector. */
    public static function connectorId(): ?int
    {
        $value = \Synth\Bootstrap::config(self::EVALUATION_CONNECTOR_KEY) ?? null;
        $id = is_numeric($value) ? (int) $value : 0;
        return $id > 0 ? $id : null;
    }

    /**
     * The percentage (0 to 100) of NPC replies the dedicated evaluator looks at; 100 when unset or not a number. Which replies
     * are in is fixed per reply (the dispatch query hashes the reply's history id), so a skipped reply is never retried.
     */
    public static function updateChance(): int
    {
        $value = \Synth\Bootstrap::config(self::UPDATE_CHANCE_KEY) ?? null;
        if (!is_numeric($value)) {
            return 100;
        }
        return max(0, min(100, (int) $value));
    }
}
