<?php

/**
 * Summarizes Gameplay & Dynamic World Knowledge status for the Web UI summary strip and
 * API status endpoint: cursor progress, active facts, pending/live/suppressed/lore rumors,
 * shadow flags, worker last pass, and full WORLDKNOWLEDGE_* gameplay settings snapshot.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Workers\GameplayWorldKnowledge\GameplayWorldKnowledgeWorker;
use Synth\Workers\Supervisor\WorkerSupervisor;
use Throwable;

final class WorldKnowledgeGameplayStatus
{
    public const SETTINGS_PREFIX = 'WORLDKNOWLEDGE_';

    /**
     * Returns switches, playthrough cursor & row counts, worker run status, and gameplay settings.
     *
     * @return array<string, mixed>
     */
    public static function describe(?string $playthroughId = null, ?object $db = null): array
    {
        $settings = WorldKnowledgeGameplaySettings::load();
        $resolvedPlaythrough = $playthroughId ?? WorldKnowledgeWorldState::activePlaythroughId($db);

        $playthroughStats = [
            'playthrough_id' => $resolvedPlaythrough,
            'gamets' => 0,
            'cursors' => [
                'last_event_id' => 0,
                'last_milestone_id' => 0,
                'last_relationship_change_id' => 0,
                'last_bgl_encounter_id' => 0,
                'last_bgl_letter_id' => 0,
                'last_party' => [],
                'updated_at' => null,
            ],
            'counts' => [
                'knows' => 0,
                'rumors_spread' => 0,
                'active_facts' => 0,
                'pending_rumors' => 0,
                'live_rumors' => 0,
                'suppressed_rumors' => 0,
                'expired_rumors' => 0,
                'lore_rumors' => 0,
                'contact_days' => 0,
                'rule_updates' => 0,
                'manual_updates' => 0,
            ],
        ];

        if ($resolvedPlaythrough !== null && $resolvedPlaythrough !== '') {
            $playthroughStats = self::collectPlaythroughStats($resolvedPlaythrough, $settings, $db);
        }

        return [
            'enabled' => $settings->enabled,
            'shadow' => $settings->shadow,
            'reaches_prompts' => $settings->enabled && !$settings->shadow,
            'updates_enabled' => $settings->updatesEnabled,
            'updates_shadow' => $settings->updatesShadow,
            'updates_reach_prompts' => $settings->updatesEnabled && !$settings->updatesShadow,
            'legendary_lore' => $settings->severity->legendaryLore,
            'playthrough' => $playthroughStats,
            'worker' => [
                'name' => GameplayWorldKnowledgeWorker::NAME,
                'last_run' => $playthroughStats['cursors']['updated_at'],
                ...self::lastPass(),
            ],
            'settings' => self::settingsSnapshot(),
        ];
    }

    /**
     * The worker's last pass from the supervisor's heartbeat, or [] while no supervisor runs it.
     *
     * @return array{last_run?: string, next_run_at?: string, failed?: int}
     */
    private static function lastPass(): array
    {
        $json = is_file(WorkerSupervisor::HEARTBEAT_FILE) ? @file_get_contents(WorkerSupervisor::HEARTBEAT_FILE) : false;
        $heartbeat = is_string($json) ? json_decode($json, true) : null;
        $worker = is_array($heartbeat) ? ($heartbeat['workers'][GameplayWorldKnowledgeWorker::NAME] ?? null) : null;
        if (!is_array($worker)) {
            return [];
        }

        return array_filter([
            'last_run' => $worker['finished_at'] ?? null,
            'next_run_at' => $worker['next_run_at'] ?? null,
        ], 'is_string') + ['failed' => (int) ($worker['report']['units_failed'] ?? 0)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function collectPlaythroughStats(
        string $playthroughId,
        WorldKnowledgeGameplaySettings $settings,
        ?object $db
    ): array {
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $nowGamets = (int) ($conn->fetchOne(
            'SELECT GREATEST(
                COALESCE((SELECT MAX(gamets) FROM public.core_context_event WHERE gamets > 0), 0),
                COALESCE((SELECT MAX(gamets) FROM public.core_worldknowledge_update WHERE playthrough_id = :p), 0),
                COALESCE((SELECT MAX(gamets) FROM public.core_worldknowledge_fact WHERE playthrough_id = :p), 0)
             )',
            ['p' => $playthroughId]
        ) ?: 0);

        $cursorRow = $conn->fetchAssociative(
            'SELECT last_event_id, last_milestone_id, last_relationship_change_id,
                    last_bgl_encounter_id, last_bgl_letter_id, last_party, updated_at
             FROM public.core_worldknowledge_gameplay_state
             WHERE playthrough_id = :p',
            ['p' => $playthroughId]
        );
        $lastParty = [];
        if (is_array($cursorRow) && is_string($cursorRow['last_party'] ?? null)) {
            $decoded = json_decode($cursorRow['last_party'], true);
            if (is_array($decoded)) {
                $lastParty = array_values(array_map('intval', $decoded));
            }
        }

        $cursors = [
            'last_event_id' => is_array($cursorRow) ? (int) ($cursorRow['last_event_id'] ?? 0) : 0,
            'last_milestone_id' => is_array($cursorRow) ? (int) ($cursorRow['last_milestone_id'] ?? 0) : 0,
            'last_relationship_change_id' => is_array($cursorRow) ? (int) ($cursorRow['last_relationship_change_id'] ?? 0) : 0,
            'last_bgl_encounter_id' => is_array($cursorRow) ? (int) ($cursorRow['last_bgl_encounter_id'] ?? 0) : 0,
            'last_bgl_letter_id' => is_array($cursorRow) ? (int) ($cursorRow['last_bgl_letter_id'] ?? 0) : 0,
            'last_party' => $lastParty,
            'updated_at' => is_array($cursorRow) && isset($cursorRow['updated_at']) ? (string) $cursorRow['updated_at'] : null,
        ];

        $knows = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND gameplay_kind = 'knows' AND status = 'active'",
            ['p' => $playthroughId]
        );
        $spread = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND gameplay_kind = 'spread' AND source = 'gameplay'",
            ['p' => $playthroughId]
        );
        $ruleUpdates = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND source = 'rule' AND status = 'active'",
            ['p' => $playthroughId]
        );
        $manualUpdates = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND source = 'manual' AND gameplay_kind IS NULL AND status = 'active'",
            ['p' => $playthroughId]
        );
        $contactDays = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM public.core_worldknowledge_gameplay_contact WHERE playthrough_id = :p',
            ['p' => $playthroughId]
        );

        // Rumor state breakdown from DynamicWorldKnowledgeRumorAdmin summary so numbers match the Rumors tab 1:1.
        $rumorListing = DynamicWorldKnowledgeRumorAdmin::listRumors(
            [],
            null,
            null,
            null,
            null,
            1,
            0,
            $playthroughId,
            $db
        );
        $rumorSummary = $rumorListing['summary'] ?? [];

        return [
            'playthrough_id' => $playthroughId,
            'gamets' => $nowGamets,
            'cursors' => $cursors,
            'counts' => [
                'knows' => $knows,
                'rumors_spread' => $spread,
                'active_facts' => (int) ($rumorSummary['live'] ?? 0) + (int) ($rumorSummary['lore'] ?? 0),
                'pending_rumors' => (int) ($rumorSummary['pending'] ?? 0),
                'live_rumors' => (int) ($rumorSummary['live'] ?? 0),
                'suppressed_rumors' => (int) ($rumorSummary['suppressed'] ?? 0),
                'expired_rumors' => (int) ($rumorSummary['expired'] ?? 0),
                'lore_rumors' => (int) ($rumorSummary['lore'] ?? 0),
                'contact_days' => $contactDays,
                'rule_updates' => $ruleUpdates,
                'manual_updates' => $manualUpdates,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function settingsSnapshot(): array
    {
        $items = [];
        try {
            $config = ConfigManager::shared();
            foreach ($config->definitions() as $key => $def) {
                $name = is_string($def['key'] ?? null) ? $def['key'] : (string) $key;
                if (!str_starts_with($name, self::SETTINGS_PREFIX)
                    && $name !== 'LOCATION_WORLDKNOWLEDGE'
                    && $name !== 'RACE_WORLDKNOWLEDGE') {
                    continue;
                }
                $items[] = [
                    'key' => $name,
                    'type' => (string) ($def['type'] ?? 'string'),
                    'value' => $config->effective($name),
                    'default' => $def['default'] ?? null,
                    'minimum' => $def['min'] ?? ($def['json_schema']['minimum'] ?? null),
                    'maximum' => $def['max'] ?? ($def['json_schema']['maximum'] ?? null),
                    'description' => (string) ($def['description'] ?? ''),
                ];
            }
        } catch (Throwable) {
            // Return empty list if ConfigManager is unavailable.
        }

        return $items;
    }
}
