<?php

namespace Synth\Managers\ListenerManager;

// Applies one game data record (equipment, inventory, world context, quests, ...) to the database through its handler
// in Native/game_data_records.php. Moved from the former root gamedata.php unchanged (coercive typing, as it ran there).
final class GameDataRecords
{
    // Types that operate on global data and do not require an actor
    public const ACTORLESS_TYPES = ['market_stock', 'activity_status_bulk', 'loaded_plugins', 'world_locations', 'world_factions', 'dialogue_delivery', 'world_context', 'nearby_actors', 'nearby_items', 'points_of_interest', 'active_quests', 'trade_summary'];

    /**
     * Runs the handler of $data['type'] and returns the extra response fields it reports, or null for an unknown type
     * (nothing was changed). Handler failures are thrown.
     */
    public static function apply(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): ?array
    {
        require_once __DIR__ . '/Native/game_data_records.php';

        $responseExtra = [];
        if (strtolower(trim((string)($data['actor_type'] ?? ''))) === 'player') {
            synthMaybeSyncPlayerNameFromGameData($data);
        }

        switch ($data['type']) {
            case 'actor_profile':
                \Synth\Managers\NpcRegistration\ActorProfileRegistration::handle($data, $npcMaster);
                break;
            case 'equipment':
                handleEquipmentUpdate($data, $npcMaster);
                break;
            case 'inventory':
                handleInventoryUpdate($data, $npcMaster);
                break;
            case 'npc_voice':
                handleNpcVoiceUpdate($data, $npcMaster);
                break;
            case 'skills':
                handleSkillsUpdate($data, $npcMaster);
                break;
            case 'stats':
                handleStatsUpdate($data, $npcMaster);
                break;
            case 'fallout_stats':
                handleFalloutStatsUpdate($data);
                break;
            case 'player_survival':
                handlePlayerSurvivalUpdate($data);
                break;
            case 'furniture':
                handleFurnitureUpdate($data, $npcMaster);
                break;
            case 'activity_status':
                handleActivityStatusUpdate($data, $npcMaster);
                break;
            case 'activity_status_bulk':
                handleActivityStatusBulkUpdate($data, $npcMaster);
                break;
            case 'market_stock':
                handleMarketStockUpdate($data);
                break;
            case 'loaded_plugins':
                handleLoadedPluginsUpdate($data);
                break;
            case 'world_locations':
                $responseExtra = handleWorldLocationsUpdate($data);
                break;
            case 'world_factions':
                $responseExtra = handleWorldFactionsUpdate($data);
                break;
            case 'dialogue_delivery':
                handleDialogueDeliveryUpdate($data);
                break;
            case 'world_context':
                handleWorldContextUpdate($data);
                break;
            case 'nearby_actors':
                $responseExtra = handleNearbyActorsUpdate($data, $npcMaster);
                break;
            case 'nearby_items':
                handleNearbyItemsUpdate($data);
                break;
            case 'points_of_interest':
                handlePointsOfInterestUpdate($data);
                break;
            case 'active_quests':
                handleActiveQuestsUpdate($data);
                break;
            case 'trade_summary':
                handleTradeSummaryUpdate($data);
                break;
            default:
                return null;
        }

        return $responseExtra;
    }
}
