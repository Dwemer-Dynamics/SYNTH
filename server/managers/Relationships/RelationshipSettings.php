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

    /**
     * The relationship connector id: RELLLM_CONNECTOR when set; explicit 0 turns relationship evaluation off;
     * when unset (null/''), falls back to Large Tasks Model (CORE_CONNECTOR_LARGE), then Biography Model
     * (CORE_CONNECTOR_PROFILES), then Standard in Single Model Mode.
     */
    public static function connectorId(?array $saved = null): ?int
    {
        $own = $saved === null ? \Synth\Bootstrap::config(self::EVALUATION_CONNECTOR_KEY) : ($saved[self::EVALUATION_CONNECTOR_KEY] ?? null);
        if ($own === 0 || $own === '0') {
            return null;
        }
        if (!in_array($own, [null, ''], true) && is_numeric($own) && (int) $own > 0) {
            return (int) $own;
        }
        $large = (int) ($saved === null ? \Synth\Bootstrap::config('CORE_CONNECTOR_LARGE') : ($saved['CORE_CONNECTOR_LARGE'] ?? 0));
        if ($large > 0) {
            return $large;
        }
        $profiles = (int) ($saved === null ? \Synth\Bootstrap::config('CORE_CONNECTOR_PROFILES') : ($saved['CORE_CONNECTOR_PROFILES'] ?? 0));
        if ($profiles > 0) {
            return $profiles;
        }
        $fallback = \Synth\Drivers\Llm\ModelSlot::role(self::EVALUATION_CONNECTOR_KEY, $saved);

        return $fallback > 0 ? $fallback : null;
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
