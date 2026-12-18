<?php
/**
 * Game data records: the per-type handlers behind GameEndpoints\GameData (POST /api/v1/npc/add, plugins/manifest and
 * the other gamedata record types). Moved unchanged from the former root gamedata.php; they update database metadata
 * only and never trigger a model request. Loaded after the runtime bootstrap and the helpers GameData requires.
 */

function synthGameDataGamets(array $data, string $type): int
{
    $gamets = intval($data['gamets'] ?? 0);
    if ($gamets <= 0) {
        Logger::debug("[gamedata.php] Deferred {$type} update until a fresh game timestamp is available");
        return 0;
    }
    return $gamets;
}


/**
 * Handle equipment update
 */
function handleEquipmentUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void {
    $actorName = $data['actor_name'];
    $actorType = $data['actor_type'];
    
    if (!isset($data['equipment'])) {
        Logger::error("[gamedata.php] Equipment update missing equipment data");
        return;
    }
    
    $equipment = $data['equipment'];
    
    // If this is a player, save directly to core_player table (player doesn't need NPC record)
    if ($actorType === 'player') {
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();

            $equipmentData = buildEquipmentMetadataValue($equipment);
            $player->setJson('equipment', $equipmentData);
            $player->setJson('equipment_structured', cleanBridgePayloadValue($equipment));
            Logger::debug("[gamedata.php] Saved player equipment to core_player table");
        } catch (Exception $e) {
            Logger::warn("[gamedata.php] Could not save player equipment to core_player: " . $e->getMessage());
        }
        
        // Keep NPC metadata in sync when the player also has a profile row.
        $currentData = $npcMaster->getByName($actorName);
        if ($currentData) {
            $npcMaster->updateMetadataKeysByName($actorName, [
                'equipment' => buildEquipmentMetadataValue($equipment),
                'equipment_structured' => cleanBridgePayloadValue($equipment),
            ]);
        }
        
        return; // Done with player, exit early
    }
    
    // Handle NPC equipment
    $currentData = findNpcForGameData($npcMaster, $actorName, $data);
    
    if (!$currentData) {
        // NPC not in database yet - this is normal, they haven't been encountered
        return;
    }
    
    $npcMaster->updateMetadataKeysByName($actorName, [
        'equipment' => buildEquipmentMetadataValue($equipment),
        'equipment_structured' => cleanBridgePayloadValue($equipment),
    ]);
    
    Logger::debug("[gamedata.php] Updated equipment for {$actorType}: {$actorName}");
}

function handleFurnitureUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void
{
    $currentData = $npcMaster->getByName($data['actor_name']);
    if (!$currentData) {
        return;
    }

    synthApplyNpcMetadataUpdatesByName($data['actor_name'], [
        'activity_status' => [
        'furniture_name' => $data['furniture'] ?? '',
        'timestamp' => $data['timestamp'] ?? synthActivityStatusNowMs(),
        'gamets' => $data['gamets'] ?? 0,
        ],
    ]);
}

function handleActivityStatusUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void
{
    $currentData = $npcMaster->getByName($data['actor_name']);
    if (!$currentData) {
        return;
    }

    synthApplyNpcMetadataUpdatesByName($data['actor_name'], [
        'activity_status' => $data,
    ]);
}

function handleActivityStatusBulkUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void
{
    if (!array_key_exists('statuses', $data) || !is_array($data['statuses'])) {
        Logger::warn("[gamedata.php] activity_status_bulk missing statuses payload");
        return;
    }

    if ($data['statuses'] === []) {
        Logger::debug("[gamedata.php] activity_status_bulk received an empty status list");
        return;
    }

    foreach ($data['statuses'] as $statusRow) {
        if (!is_array($statusRow) || empty($statusRow['actor_name'])) {
            continue;
        }

        $currentData = $npcMaster->getByName($statusRow['actor_name']);
        if (!$currentData) {
            continue;
        }

        synthApplyNpcMetadataUpdatesByName($statusRow['actor_name'], [
            'activity_status' => $statusRow,
        ]);
    }
}

function handleLoadedPluginsUpdate(array $data): void
{
    if (empty($data['plugins']) || !is_array($data['plugins'])) {
        Logger::warn("[gamedata.php] loaded_plugins missing plugins payload");
        return;
    }

    $pluginCount = synthReplaceLoadedGamePlugins($data['plugins']);
    Logger::debug("[gamedata.php] Updated loaded plugin manifest ({$pluginCount} plugins)");
}

function handleWorldLocationsUpdate(array $data): array
{
    $db = \Synth\Bootstrap::db();
    if (!array_key_exists('locations', $data) || !is_array($data['locations'])) {
        throw new InvalidArgumentException('world_locations missing locations payload');
    }
    $locations = $data['locations'];

    $replace = filter_var($data['replace'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($replace) {
        \Synth\Core\DbManager\Dao\LocationLegacyDao::current($db)->truncate();
    }

    $saved = 0;
    foreach ($locations as $location) {
        if (!is_array($location)) {
            continue;
        }

        $name = cleanBridgeString($location['name'] ?? '');
        $formid = normalizeWorldDataFormIdBigint($location['formid'] ?? $location['formid_hex'] ?? '');
        if ($name === '' || $formid === null) {
            continue;
        }

        $worldspace = cleanBridgeString($location['worldspace'] ?? $location['region'] ?? '');
        $tags = cleanWorldDataListField($location['tags'] ?? '');
        $refs = cleanWorldDataListField($location['refs'] ?? '');
        $isInterior = filter_var($location['is_interior'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $cleared = filter_var($location['cleared'] ?? false, FILTER_VALIDATE_BOOLEAN);
        [$pointX, $pointY] = worldDataPointCoordinates($location);

        \Synth\Core\DbManager\Dao\LocationLegacyDao::current($db)->saveByFormid(
            $name, (string)$formid, $worldspace, $tags, $isInterior, $pointX, $pointY, $refs, $cleared
        );
        ++$saved;
    }

    Logger::debug("[gamedata.php] Updated world locations ({$saved} rows)");
    return [
        'received' => count($locations),
        'saved' => $saved,
        'replace' => $replace,
        'batch_index' => max(0, (int)($data['batch_index'] ?? 0)),
        'batch_count' => max(0, (int)($data['batch_count'] ?? 0)),
    ];
}

function handleWorldFactionsUpdate(array $data): array
{
    $db = \Synth\Bootstrap::db();
    if (!array_key_exists('factions', $data) || !is_array($data['factions'])) {
        throw new InvalidArgumentException('world_factions missing factions payload');
    }
    $factions = $data['factions'];

    $replace = filter_var($data['replace'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($replace) {
        \Synth\Core\DbManager\Dao\FactionDao::current($db)->truncate();
    }

    $saved = 0;
    foreach ($factions as $faction) {
        if (!is_array($faction)) {
            continue;
        }

        $name = cleanBridgeString($faction['name'] ?? '');
        $formid = synthNormalizeHexIdentifier($faction['formid'] ?? '', 8);
        if ($name === '' || $formid === '') {
            continue;
        }

        $vendorCont = synthNormalizeHexIdentifier($faction['vendor_cont'] ?? '', 8);
        \Synth\Core\DbManager\Dao\FactionDao::current($db)->upsert($name, $formid, $vendorCont);
        ++$saved;
    }

    Logger::debug("[gamedata.php] Updated world factions ({$saved} rows)");
    return [
        'received' => count($factions),
        'saved' => $saved,
        'replace' => $replace,
        'batch_index' => max(0, (int)($data['batch_index'] ?? 0)),
        'batch_count' => max(0, (int)($data['batch_count'] ?? 0)),
    ];
}

function handleDialogueDeliveryUpdate(array $data): void
{
    $db = \Synth\Bootstrap::db();
    $state = strtolower(trim((string)($data['state'] ?? '')));
    if ($state === 'dropped') {
        $state = 'aborted';
    }
    if ($state === 'playing') {
        Logger::debug("[gamedata.php] dialogue_delivery playing received as runtime telemetry; eventlog remains emitted");
        return;
    }

    $allowedStates = ['emitted', 'spoken', 'text_only', 'aborted', 'failed'];
    if (!in_array($state, $allowedStates, true)) {
        Logger::warn("[gamedata.php] dialogue_delivery ignored invalid state '{$state}'");
        return;
    }

    $utteranceId = trim((string)($data['utterance_id'] ?? ''));
    $speaker = trim((string)($data['speaker'] ?? $data['actor_name'] ?? ''));
    $text = trim((string)($data['text'] ?? ''));
    Logger::info("[delivery] dialogue_delivery received" . Logger::formatContext([
        "state" => $state,
        "speaker" => $speaker,
        "utterance_id" => $utteranceId,
        "text_preview" => Logger::summarizePayload($text, 120),
    ]));

    // Legacy telemetry has no native request owner and cannot acknowledge native utterances: the DAO only touches rows with no native session.
    $contextEvents = \Synth\Core\DbManager\Dao\ContextEventDao::current($db);

    if ($utteranceId !== '') {
        $contextEvents->setLiveChatDeliveryStateForUtterance($utteranceId, $state);
        Logger::debug("[gamedata.php] dialogue_delivery {$state} for utterance {$utteranceId}");
        return;
    }

    if ($text === '') {
        Logger::warn("[gamedata.php] dialogue_delivery missing utterance_id and text");
        return;
    }

    $rowId = intval($contextEvents->latestLiveChatRowId($text, $speaker));
    if ($rowId <= 0) {
        $playerName = trim((string)(\Synth\Bootstrap::config('PLAYER_NAME') ?? ''));
        if ($playerName !== '' && strcasecmp($speaker, $playerName) === 0) {
            Logger::debug("[gamedata.php] dialogue_delivery ignored player TTS acknowledgement without a chat row");
            return;
        }
        Logger::warn("[gamedata.php] dialogue_delivery could not match chat row for speaker='{$speaker}'");
        return;
    }

    $contextEvents->setLiveChatDeliveryState($rowId, $state);
    Logger::debug("[gamedata.php] dialogue_delivery {$state} for row {$rowId}");
}

function synthResolveNearestExteriorLocationName(string $location, string $worldspace, array $data): string
{
    $db = \Synth\Bootstrap::db() ?? null;
    if (!$db || $worldspace === '') {
        return $location;
    }

    $isGenericLocation = $location === '' ||
        strcasecmp($location, 'Unknown Location') === 0 ||
        strcasecmp($location, 'Unknown') === 0 ||
        strcasecmp($location, $worldspace) === 0 ||
        strcasecmp($location, 'Commonwealth') === 0;
    if (!$isGenericLocation) {
        return $location;
    }

    $position = $data['player_position'] ?? [];
    if (!is_array($position) || !filter_var($position['known'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        return $location;
    }

    $playerX = floatval($position['x'] ?? 0);
    $playerY = floatval($position['y'] ?? 0);
    if (!is_finite($playerX) || !is_finite($playerY)) {
        return $location;
    }

    try {
        $rows = \Synth\Core\DbManager\Dao\LocationLegacyDao::current($db)->exteriorMarkers($worldspace, 2000);
    } catch (\Throwable $e) {
        Logger::warn("[gamedata.php] Could not resolve nearest location: " . $e->getMessage());
        return $location;
    }

    $bestName = '';
    $bestDistanceSq = PHP_FLOAT_MAX;
    foreach ($rows as $row) {
        $name = cleanBridgeString($row['name'] ?? '');
        $coords = trim((string)($row['coords'] ?? ''));
        if ($name === '' || $coords === '') {
            continue;
        }
        if (!preg_match('/\(?\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\)?/', $coords, $matches)) {
            continue;
        }

        $dx = $playerX - floatval($matches[1]);
        $dy = $playerY - floatval($matches[2]);
        $distanceSq = ($dx * $dx) + ($dy * $dy);
        if ($distanceSq < $bestDistanceSq) {
            $bestDistanceSq = $distanceSq;
            $bestName = $name;
        }
    }

    if ($bestName !== '' && sqrt($bestDistanceSq) <= 6000.0) {
        Logger::debug("[gamedata.php] Resolved world_context location '{$location}' to nearest marker '{$bestName}'");
        return $bestName;
    }

    return $location;
}

function handleWorldContextUpdate(array $data): void
{
    $db = \Synth\Bootstrap::db();

    $gamets = synthGameDataGamets($data, 'world_context');
    if ($gamets <= 0) {
        return;
    }

    $location = cleanBridgeString($data['location'] ?? '');
    $worldspace = cleanBridgeString($data['worldspace'] ?? '');
    if ($location === '') {
        $location = $worldspace !== '' ? $worldspace : 'Unknown Location';
    }

    $weather = cleanBridgeString($data['weather'] ?? '');
    $isInterior = filter_var($data['is_interior'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $rawLocation = $location;
    if (!$isInterior) {
        $location = synthResolveNearestExteriorLocationName($location, $worldspace, $data);
    }
    $state = $isInterior ? 'interior' : 'outdoors';
    $ts = intval($data['ts'] ?? time());
    if ($ts <= 0) {
        $ts = time();
    }
    $recentCutoff = time() - 120;
    \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->adoptRecentSynthGamets($gamets, $recentCutoff);

    $context = "(Context location: {$location}, State: {$state}";
    if ($worldspace !== '' && strcasecmp($worldspace, $location) !== 0) {
        $context .= ", Worldspace: {$worldspace}";
    }
    if ($weather !== '') {
        $context .= ", current weather: {$weather}";
    }
    $context .= ")";

    $payload = $data;
    if ($rawLocation !== '' && strcasecmp($rawLocation, $location) !== 0) {
        $payload['raw_location'] = $rawLocation;
    }
    $payload['location'] = $location;
    $payload['worldspace'] = $worldspace;

    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent([
        'ts' => $ts,
        'gamets' => $gamets,
        'type' => 'world_context',
        'data' => $context,
        'sess' => 'synth',
        'localts' => time(),
        'people' => '|The Narrator|',
        'location' => $context,
        'party' => $payloadJson ?: '',
        'delivery_state' => 'received',
    ]);

    Logger::debug("[gamedata.php] Updated world_context: {$context}");
}

function synthNearbyActorIsSceneParticipant(array $actor): bool
{
    $eligible = filter_var($actor['eligible'] ?? true, FILTER_VALIDATE_BOOLEAN);
    if (!$eligible) {
        return false;
    }

    $canHearPlayer = filter_var($actor['can_hear_player'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $status = strtolower(trim((string)($actor['status'] ?? '')));
    $reason = strtolower(trim((string)($actor['spatial_reason'] ?? '')));

    if ($canHearPlayer || strpos($status, 'can hear you') === 0) {
        return true;
    }

    $blockedTokens = [
        'far away',
        'too_far',
        'too far',
        'too_quiet',
        "can't hear",
        'cannot hear',
        'closed_door',
        'different_interior_cells',
        'interior_exterior_boundary',
        'navmesh_no_path',
        'path_unavailable',
        'path_ratio_blocked',
        'path_ratio_distance_blocked',
        'dead',
        'disabled',
        'unavailable',
    ];

    $combined = trim($status . ' ' . $reason);
    foreach ($blockedTokens as $token) {
        if ($token !== '' && strpos($combined, $token) !== false) {
            return false;
        }
    }

    return true;
}

function handleNearbyActorsUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): array
{
    $db = \Synth\Bootstrap::db();
    $gamets = synthGameDataGamets($data, 'nearby_actors');
    if ($gamets <= 0) {
        return ['deferred' => true, 'reason' => 'missing_gamets'];
    }
    $previousParty = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestPartyByRowid('nearby_actors');
    $previousSnapshot = $previousParty !== null
        ? (json_decode($previousParty, true) ?: [])
        : [];
    $actors = $data['actors'] ?? [];
    if (!is_array($actors)) {
        $actors = [];
    }

    $ts = intval($data['ts'] ?? time());
    if ($ts <= 0) {
        $ts = time();
    }
    $player = cleanBridgeString($data['player'] ?? '');
    $peopleNames = [];
    foreach ($actors as $actor) {
        if (!is_array($actor)) {
            continue;
        }

        $name = cleanBridgeString($actor['name'] ?? '');
        if ($name === '' || $name === '<no name>') {
            continue;
        }

        if (!synthNearbyActorIsSceneParticipant($actor)) {
            continue;
        }

        if (!in_array($name, $peopleNames, true)) {
            $peopleNames[] = $name;
        }
    }

    if ($player !== '' && !in_array($player, $peopleNames, true)) {
        $peopleNames[] = $player;
    }

    $worldContext = [];
    $worldContextParty = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestPartyByGamets('world_context');
    if ($worldContextParty !== null) {
        $decodedWorldContext = json_decode($worldContextParty, true);
        if (is_array($decodedWorldContext)) {
            $worldContext = $decodedWorldContext;
        }
    }

    require_once __DIR__.'/../../CharacterManager/Native/synth_npc_identity.php';
    $native = synth_npc_native_request();
    $ensureActorProfileFromPayload = static function (array $actor) use ($db, $worldContext, $native): void {
        $name = cleanBridgeString($actor['name'] ?? '');
        if ($name === '' || $name === '<no name>' || strcasecmp($name, 'The Narrator') === 0) {
            return;
        }

        $profileFields = [
            'refid' => \Synth\Managers\NpcRegistration\ActorProfileRegistration::resolveReference([
                $actor['refid'] ?? null, $actor['identity']['refid'] ?? null,
            ], true),
            'baseid' => cleanBridgeString($actor['baseid'] ?? ''),
            'gender' => cleanBridgeString($actor['gender'] ?? ''),
            'race' => cleanBridgeString($actor['race'] ?? ''),
            'voice' => cleanBridgeString($actor['voiceid'] ?? ''),
            'voice_formid' => cleanBridgeString($actor['voice_formid'] ?? ''),
            'voice_name' => cleanBridgeString($actor['voice_name'] ?? ''),
            'source' => 'nearby_actors',
        ];

        synth_ensure_npc($db, $name, $profileFields['refid'], $profileFields);
        if ($native) {
            // The native seed owns its actor lock. Never mirror its observation to an unbound namesake.
            return;
        }

        $baseid = trim((string)$profileFields['baseid']);
        if ($baseid !== '') {
            \Synth\Core\DbManager\Dao\NpcDao::current($db)->fillBaseWhereEmpty($name, $baseid);
        }

        if (is_numeric($actor['x'] ?? null) && is_numeric($actor['y'] ?? null)) {
            $lastPosition = [
                'x' => floatval($actor['x']),
                'y' => floatval($actor['y']),
                'z' => is_numeric($actor['z'] ?? null) ? floatval($actor['z']) : 0.0,
                'yaw' => is_numeric($actor['yaw'] ?? null) ? floatval($actor['yaw']) : 0.0,
                'cell_formid' => cleanBridgeString($actor['cell_formid'] ?? ''),
                'worldspace_formid' => cleanBridgeString($actor['worldspace_formid'] ?? ''),
                'is_interior' => filter_var($actor['is_interior'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'location' => cleanBridgeString($worldContext['location'] ?? ''),
                'worldspace' => cleanBridgeString($worldContext['worldspace'] ?? ''),
                'updated_at' => time(),
            ];
            $encodedPosition = json_encode($lastPosition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encodedPosition !== false) {
                \Synth\Core\DbManager\Dao\NpcDao::current($db)->setLastCoordsWhereUnbound($name, $encodedPosition);
            }
        }
    };

    foreach ($actors as $actor) {
        if (!is_array($actor)) {
            continue;
        }

        $eligible = filter_var($actor['eligible'] ?? true, FILTER_VALIDATE_BOOLEAN);
        if (!$eligible) {
            continue;
        }
        if ($native) {
            $ensureActorProfileFromPayload($actor);
        } else {
            // Hold the seed's row lock through the base and coordinate writes for this actor.
            $db->withManagementTransaction(static fn() => $ensureActorProfileFromPayload($actor));
        }
    }

    $autoGreeting = synthBuildAutoGreetingDirective($data, $previousSnapshot, $npcMaster);

    $peoplePipe = empty($peopleNames) ? '' : '|' . implode('|', $peopleNames) . '|';
    $payloadJson = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $baseRow = [
        'ts' => $ts,
        'gamets' => $gamets,
        'sess' => 'synth',
        'localts' => time(),
        'people' => $peoplePipe,
        'location' => '',
        'party' => $payloadJson ?: '',
        'delivery_state' => 'received',
    ];

    (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(array_merge($baseRow, [
        'type' => 'nearby_actors',
        'data' => "nearby actors: {$peoplePipe}",
    ]));

    $buildPartyRows = static function ($members): array {
        $partyRows = [];
        if (!is_array($members)) {
            return $partyRows;
        }

        foreach ($members as $member) {
            if (!is_array($member)) {
                continue;
            }

            $name = cleanBridgeString($member['name'] ?? '');
            if ($name === '' || $name === '<no name>') {
                continue;
            }

            $partyRows[$name] = [
                'name' => $name,
                'level' => intval($member['level'] ?? 0),
                'gender' => cleanBridgeString($member['gender'] ?? ''),
                'race' => cleanBridgeString($member['race'] ?? ''),
                'refid' => cleanBridgeString($member['refid'] ?? ''),
                'baseid' => cleanBridgeString($member['baseid'] ?? ''),
                'voiceid' => cleanBridgeString($member['voiceid'] ?? ''),
            ];
        }

        return $partyRows;
    };

    $partyMembers = $data['party_members'] ?? [];
    if (is_array($partyMembers)) {
        $partyRows = $buildPartyRows($partyMembers);
        $partySource = 'party_members';

        if (empty($partyRows) && is_array($actors)) {
            $actorPartyMembers = [];
            foreach ($actors as $actor) {
                if (!is_array($actor)) {
                    continue;
                }

                $isTeammate = filter_var($actor['is_player_teammate'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($isTeammate) {
                    $actorPartyMembers[] = $actor;
                }
            }
            $partyRows = $buildPartyRows($actorPartyMembers);
            $partySource = 'actors.is_player_teammate';
        }

        if (!empty($partyRows)) {
            $partyFragments = [];
            foreach ($partyRows as $partyRow) {
                $partyFragments[] = json_encode($partyRow, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $partyValue = implode(',', $partyFragments) . ',';
            \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', 'CurrentParty', $partyValue);
            Logger::debug("[gamedata.php] Updated CurrentParty from nearby_actors {$partySource}: " . implode(', ', array_keys($partyRows)));
        } else {
            Logger::debug("[gamedata.php] Kept existing CurrentParty; nearby_actors {$partySource} had no party members");
        }
    }

    Logger::debug("[gamedata.php] Updated nearby_actors from structured payload: {$peoplePipe}");
    if ($autoGreeting !== null) {
        Logger::info("[AUTO_GREETING] Queued greeting directive" . Logger::formatContext([
            'npc' => $autoGreeting['npc'] ?? '',
            'refid' => $autoGreeting['npc_refid'] ?? '',
            'gamets' => $autoGreeting['gamets'] ?? 0,
            'runtime_generation' => $autoGreeting['runtime_generation'] ?? 0,
        ]));
        return ['auto_greeting' => $autoGreeting];
    }

    return [];
}

function synthNearbyItemFirstString(array $item, array $keys): string
{
    foreach ($keys as $key) {
        if (!array_key_exists($key, $item)) {
            continue;
        }
        $value = cleanBridgeString($item[$key]);
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

function synthNearbyItemNormalize(array $item): ?array
{
    $refId = synthNearbyItemFirstString($item, ['refid', 'ref_id', 'reference_id', 'reference', 'id']);
    $baseId = synthNearbyItemFirstString($item, ['baseid', 'base_id', 'formid', 'form_id', 'base_formid']);
    $name = synthNearbyItemFirstString($item, ['name', 'item_name', 'display_name', 'base_name']);

    if ($name === '' || strcasecmp($name, '<no name>') === 0 || strcasecmp($name, 'Missing Name') === 0) {
        return null;
    }

    if ($refId === '' && $baseId === '') {
        return null;
    }

    if ($refId === '') {
        $refId = $baseId;
    }
    if ($baseId === '' || strcasecmp($baseId, 'Unknown') === 0) {
        $baseId = $refId;
    }

    return [
        'refid' => $refId,
        'baseid' => $baseId,
        'name' => $name,
        'type' => intval($item['type'] ?? $item['base_type'] ?? 0),
        'distance' => floatval($item['distance'] ?? 0),
        'cell_formid' => cleanBridgeString($item['cell_formid'] ?? $item['cell'] ?? ''),
        'looking_at' => synthTruthy($item['looking_at'] ?? $item['lookingAt'] ?? false),
        'stealing' => synthTruthy($item['stealing'] ?? false),
        'holding' => synthTruthy($item['holding'] ?? false),
    ];
}

function synthNearbyItemsAppendUnique(array &$items, array $item): void
{
    $needle = strtolower(($item['refid'] ?? '') . '|' . ($item['name'] ?? ''));
    foreach ($items as $existing) {
        $existingKey = strtolower(($existing['refid'] ?? '') . '|' . ($existing['name'] ?? ''));
        if ($existingKey !== '' && $existingKey === $needle) {
            return;
        }
    }
    $items[] = $item;
}

function synthNormalizeNearbyItemsContainer($items): array
{
    if (!is_array($items)) {
        return [];
    }

    $hasItemFields = false;
    foreach (['refid', 'ref_id', 'reference_id', 'reference', 'id', 'baseid', 'base_id', 'formid', 'form_id', 'name', 'item_name', 'display_name'] as $field) {
        if (array_key_exists($field, $items)) {
            $hasItemFields = true;
            break;
        }
    }

    if ($hasItemFields) {
        return [$items];
    }

    return array_values($items);
}

function handleNearbyItemsUpdate(array $data): void
{
    $db = \Synth\Bootstrap::db();
    $gamets = synthGameDataGamets($data, 'nearby_items');
    if ($gamets <= 0) {
        return;
    }
    $rawItems = $data['items'] ?? [];
    $items = synthNormalizeNearbyItemsContainer($rawItems);

    $ts = intval($data['ts'] ?? time());
    if ($ts <= 0) {
        $ts = time();
    }
    $normalizedItems = [];
    $skippedSamples = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            if (count($skippedSamples) < 3) {
                $skippedSamples[] = ['non_array_item' => $item];
            }
            continue;
        }

        $normalized = synthNearbyItemNormalize($item);
        if ($normalized === null) {
            if (count($skippedSamples) < 3) {
                $skippedSamples[] = $item;
            }
            continue;
        }

        synthNearbyItemsAppendUnique($normalizedItems, $normalized);
    }

    if (isset($data['held_item']) && is_array($data['held_item'])) {
        $heldItem = synthNearbyItemNormalize($data['held_item']);
        if ($heldItem !== null) {
            $heldItem['holding'] = true;
            synthNearbyItemsAppendUnique($normalizedItems, $heldItem);
            $data['held_item'] = $heldItem;
        }
    }

    $itemCount = count($normalizedItems);
    $data['items'] = $normalizedItems;

    if (!empty($skippedSamples)) {
        Logger::debug("[gamedata.php] Skipped malformed nearby item rows" . Logger::formatContext([
            'skipped_count' => count($skippedSamples),
            'samples' => Logger::summarizePayload($skippedSamples),
        ]));
    }
    if ($itemCount === 0 && !empty($rawItems)) {
        $data['raw_items_debug'] = $rawItems;
        Logger::debug("[gamedata.php] nearby_items normalized to zero after processing" . Logger::formatContext([
            'raw_items_sample' => substr(json_encode(array_slice(synthNormalizeNearbyItemsContainer($rawItems), 0, 3), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 1200),
        ]));
    }

    $player = cleanBridgeString($data['player'] ?? '');
    $peoplePipe = $player !== '' ? "|{$player}|" : '';
    $payloadJson = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $baseRow = [
        'ts' => $ts,
        'gamets' => $gamets,
        'sess' => 'synth',
        'localts' => time(),
        'people' => $peoplePipe,
        'location' => '',
        'party' => $payloadJson ?: '',
        'delivery_state' => 'received',
    ];

    (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(array_merge($baseRow, [
        'type' => 'nearby_items',
        'data' => 'nearby items: ' . $itemCount,
    ]));

    Logger::debug("[gamedata.php] Updated nearby_items from structured payload: {$itemCount}");
}

function handlePointsOfInterestUpdate(array $data): void
{
    $db = \Synth\Bootstrap::db();
    $gamets = synthGameDataGamets($data, 'points_of_interest');
    if ($gamets <= 0) {
        return;
    }
    $pois = $data['pois'] ?? [];
    if (!is_array($pois)) {
        $pois = [];
    }

    $ts = intval($data['ts'] ?? time());
    if ($ts <= 0) {
        $ts = time();
    }
    $player = cleanBridgeString($data['player'] ?? '');
    $poiNames = [];
    $skippedPoiSamples = [];
    foreach ($pois as $poiKey => $poi) {
        if (is_string($poi) || is_numeric($poi)) {
            $displayName = cleanBridgeString($poi);
            $poi = [];
        } elseif (is_array($poi)) {
            $displayName = firstNonEmptyString([
                $poi['display_name'] ?? '',
                $poi['displayName'] ?? '',
                $poi['destination_name'] ?? '',
                $poi['destinationName'] ?? '',
                $poi['destination'] ?? '',
                $poi['dest_name'] ?? '',
                $poi['name'] ?? '',
                $poi['label'] ?? '',
                is_string($poiKey) ? $poiKey : '',
            ]);
        } else {
            $displayName = '';
        }

        if ($displayName === '' || $displayName === 'Unknown') {
            if (count($skippedPoiSamples) < 3) {
                $skippedPoiSamples[] = Logger::summarizePayload($poi);
            }
            continue;
        }

        if (is_array($poi) && filter_var($poi['locked'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $displayName .= ' (locked)';
        }
        if (is_array($poi) && filter_var($poi['looking_at'] ?? false, FILTER_VALIDATE_BOOLEAN) && $player !== '') {
            $displayName .= " ({$player} is looking at this)";
        }

        if (!in_array($displayName, $poiNames, true)) {
            $poiNames[] = $displayName;
        }
    }

    $peoplePipe = $player !== '' ? "|{$player}|" : '';
    $payloadJson = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $baseRow = [
        'ts' => $ts,
        'gamets' => $gamets,
        'sess' => 'synth',
        'localts' => time(),
        'people' => $peoplePipe,
        'location' => '',
        'party' => $payloadJson ?: '',
        'delivery_state' => 'received',
    ];

    (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(array_merge($baseRow, [
        'type' => 'points_of_interest',
        'data' => 'points of interest: ' . implode(', ', $poiNames),
    ]));

    if (empty($poiNames) && !empty($pois)) {
        Logger::warn("[gamedata.php] points_of_interest payload had entries but no display names" . Logger::formatContext([
            'poi_count' => count($pois),
            'samples' => $skippedPoiSamples,
        ]));
    }
    Logger::debug("[gamedata.php] Updated points_of_interest from structured payload: " . implode(', ', $poiNames));
}

function handleActiveQuestsUpdate(array $data): void
{
    $db = \Synth\Bootstrap::db();
    $gamets = synthGameDataGamets($data, 'active_quests');
    if ($gamets <= 0) {
        return;
    }
    $quests = $data['quests'] ?? [];
    if (!is_array($quests)) {
        $quests = [];
    }

    $ts = intval($data['ts'] ?? time());
    if ($ts <= 0) {
        $ts = time();
    }
    // Legacy telemetry owns only its projection, never a native playthrough's journal.
    \Synth\Core\DbManager\Dao\QuestDao::current($db)->deleteBySession('synth_active_quest');

    $inserted = 0;
    foreach ($quests as $quest) {
        if (!is_array($quest)) {
            continue;
        }

        $questId = firstNonEmptyString([
            $quest['id_quest'] ?? '',
            $quest['formid'] ?? '',
            $quest['quest_id'] ?? '',
        ]);
        $name = firstNonEmptyString([
            $quest['name'] ?? '',
            $quest['editor_id'] ?? '',
            $questId,
        ]);
        if ($questId === '' || $name === '') {
            continue;
        }

        $objectives = $quest['objectives'] ?? [];
        if (!is_array($objectives)) {
            $objectives = [];
        }

        $objectiveTexts = [];
        foreach ($objectives as $objective) {
            if (!is_array($objective)) {
                continue;
            }
            $objectiveText = cleanBridgeString($objective['text'] ?? '');
            if ($objectiveText !== '') {
                $objectiveTexts[] = $objectiveText;
            }
        }

        $briefing = cleanBridgeString($quest['briefing'] ?? '');
        if ($briefing === '' && !empty($objectiveTexts)) {
            $briefing = implode('; ', $objectiveTexts);
        }
        if ($briefing === '') {
            $briefing = $name;
        }

        $stage = intval($quest['stage'] ?? 0);
        $selected = synthGameDataBool($quest['selected'] ?? ($quest['active_selected'] ?? false));
        $status = $selected ? 'selected' : cleanBridgeString($quest['status'] ?? 'active');
        if ($status === '') {
            $status = 'active';
        }
        $objectivesJson = json_encode($objectives, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $questJson = json_encode($quest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        \Synth\Core\DbManager\Dao\QuestDao::current($db)->record([
            'ts' => (string)$ts,
            'gamets' => $gamets,
            'name' => $name,
            'editor_id' => cleanBridgeString($quest['editor_id'] ?? ''),
            'briefing' => $briefing,
            'briefing2' => $objectivesJson ?: '',
            'data' => $questJson ?: '',
            'stage' => $stage,
            'giver_actor_id' => cleanBridgeString($quest['giver_actor_id'] ?? ''),
            'id_quest' => $questId,
            'sess' => 'synth_active_quest',
            'status' => $status,
            'localts' => time(),
        ]);
        $inserted++;
    }

    Logger::info("[gamedata.php] Updated active_quests" . Logger::formatContext([
        'count' => $inserted,
        'source' => cleanBridgeString($data['source'] ?? ''),
        'gamets' => $gamets,
    ]));
}

function handleTradeSummaryUpdate(array $data): void
{
    $db = \Synth\Bootstrap::db();
    $gamets = synthGameDataGamets($data, 'trade_summary');
    if ($gamets <= 0) {
        return;
    }

    $speaker = cleanBridgeString($data['speaker'] ?? '');
    $player = cleanBridgeString($data['player'] ?? (\Synth\Bootstrap::config('PLAYER_NAME') ?? ''));
    $text = cleanBridgeString($data['text'] ?? '');
    if ($text === '') {
        $text = 'A trade was completed.';
    }

    $ts = intval($data['ts'] ?? time());
    if ($ts <= 0) {
        $ts = time();
    }
    $people = [];
    foreach ([$speaker, $player] as $name) {
        if ($name !== '' && !in_array($name, $people, true)) {
            $people[] = $name;
        }
    }
    $peoplePipe = empty($people) ? '' : '|' . implode('|', $people) . '|';
    $payloadJson = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent([
        'ts' => $ts,
        'gamets' => $gamets,
        'type' => 'itemtransfer',
        'data' => $text,
        'sess' => 'synth',
        'localts' => time(),
        'people' => $peoplePipe,
        'location' => cleanBridgeString($data['location'] ?? ''),
        'party' => $payloadJson ?: '',
        'delivery_state' => 'received',
    ]);

    Logger::info("[gamedata.php] Logged trade_summary" . Logger::formatContext([
        'speaker' => $speaker,
        'player' => $player,
        'caps_delta' => intval($data['caps_delta'] ?? 0),
        'received_count' => is_array($data['player_received_items'] ?? null) ? count($data['player_received_items']) : 0,
        'gave_count' => is_array($data['player_gave_items'] ?? null) ? count($data['player_gave_items']) : 0,
    ]));
}

function buildEquipmentMetadataValue(array $equipment): array
{
    $equipmentData = [];
    foreach ($equipment as $slot => $item) {
        $equipmentData[$slot] = isset($item['name']) ? $item['name'] : '';
        $equipmentData[$slot . '_baseid'] = isset($item['baseid']) ? $item['baseid'] : '';
        if (array_key_exists('slot', $item)) {
            $equipmentData[$slot . '_slot'] = intval($item['slot']);
        }
        if (array_key_exists('condition', $item) && $item['condition'] !== null && $item['condition'] !== '') {
            $equipmentData[$slot . '_condition'] = floatval($item['condition']);
        }
    }

    return $equipmentData;
}

function buildInventoryMetadataValue(array $items): array
{
    $inventoryData = [];
    foreach ($items as $item) {
        if (isset($item['name']) && isset($item['baseid']) && isset($item['count'])) {
            $inventoryItem = [
                'name' => $item['name'],
                'baseid' => $item['baseid'],
                'count' => intval($item['count']),
            ];

            if (array_key_exists('equipped', $item)) {
                $inventoryItem['equipped'] = filter_var($item['equipped'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('condition', $item) && $item['condition'] !== null && $item['condition'] !== '') {
                $inventoryItem['condition'] = floatval($item['condition']);
            }
            if (array_key_exists('type', $item) && $item['type'] !== null && $item['type'] !== '') {
                $inventoryItem['type'] = intval($item['type']);
            }
            if (array_key_exists('value', $item) && is_numeric($item['value'])) {
                $inventoryItem['value'] = max(0, intval($item['value']));
            }
            if (array_key_exists('ammo', $item) && $item['ammo'] !== null && $item['ammo'] !== '') {
                $inventoryItem['ammo'] = (string)$item['ammo'];
            }
            if (array_key_exists('mods', $item) && is_array($item['mods'])) {
                $inventoryItem['mods'] = array_values(array_filter(array_map('strval', $item['mods']), function ($modName) {
                    return trim($modName) !== '';
                }));
            }

            $inventoryData[] = $inventoryItem;
        }
    }

    return $inventoryData;
}

function firstNonEmptyString(array $values): string
{
    foreach ($values as $value) {
        $text = cleanBridgeString($value);
        if ($text !== '') {
            return $text;
        }
    }
    return '';
}

function synthGameDataBool($value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_numeric($value)) {
        return intval($value) !== 0;
    }
    $text = strtolower(trim((string)$value));
    return in_array($text, ['1', 'true', 'yes', 'on', 'selected'], true);
}

function cleanBridgeString($value): string
{
    $text = trim((string)$value);
    while (str_ends_with($text, '\\n') || str_ends_with($text, '\\r')) {
        $text = trim(substr($text, 0, -2));
    }
    return $text;
}

function synthTruthy($value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_numeric($value)) {
        return intval($value) !== 0;
    }
    $text = strtolower(trim((string)$value));
    return in_array($text, ['1', 'true', 'yes', 'on', 'selected'], true);
}

function normalizeWorldDataFormIdBigint($value): ?string
{
    $text = cleanBridgeString($value);
    if ($text === '') {
        return null;
    }

    if (str_starts_with(strtolower($text), '0x')) {
        $text = substr($text, 2);
    }

    if (preg_match('/^[0-9A-Fa-f]+$/', $text) && preg_match('/[A-Fa-f]/', $text)) {
        return (string)hexdec($text);
    }

    if (preg_match('/^[0-9]+$/', $text)) {
        return ltrim($text, '0') === '' ? '0' : ltrim($text, '0');
    }

    return null;
}

function cleanWorldDataListField($value): string
{
    if (is_array($value)) {
        $parts = [];
        foreach ($value as $entry) {
            $clean = cleanBridgeString($entry);
            if ($clean !== '') {
                $parts[] = $clean;
            }
        }
        return implode(',', array_values(array_unique($parts)));
    }

    return cleanBridgeString($value);
}

/** The x and y of a location payload as floats, or [null, null] when it carries no numeric coordinates. @return array{0: ?float, 1: ?float} */
function worldDataPointCoordinates(array $location): array
{
    $x = $location['x'] ?? null;
    $y = $location['y'] ?? null;
    if (($x === null || $y === null) && isset($location['coords']) && is_array($location['coords'])) {
        $x = $location['coords']['x'] ?? null;
        $y = $location['coords']['y'] ?? null;
    }

    if (!is_numeric($x) || !is_numeric($y)) {
        return [null, null];
    }

    return [(float)$x, (float)$y];
}

function cleanBridgePayloadValue($value)
{
    if (is_string($value) || is_numeric($value)) {
        return cleanBridgeString($value);
    }
    if (is_array($value)) {
        $cleaned = [];
        foreach ($value as $key => $nestedValue) {
            $cleaned[$key] = cleanBridgePayloadValue($nestedValue);
        }
        return $cleaned;
    }
    return $value;
}

function synthMaybeSyncPlayerNameFromGameData(array $data): void
{
    $identity = is_array($data['identity'] ?? null) ? $data['identity'] : [];
    foreach ([
        $data['player_name'] ?? null,
        $data['playerName'] ?? null,
        $identity['player_name'] ?? null,
        $identity['playerName'] ?? null,
        $identity['name'] ?? null,
        $data['actor_name'] ?? null,
    ] as $candidate) {
        if (is_string($candidate) && synthMaybeSyncPlayerName($candidate)) {
            return;
        }
    }
}

function synthNormalizeSurvivalValue($value): float
{
    if (!is_numeric($value)) {
        return 0.0;
    }
    return max(0.0, min(1000000.0, (float)$value));
}

function synthSurvivalStageFromValue(float $value): int
{
    return max(0, min(5, (int)floor(max(0.0, $value) / 200.0)));
}

function handlePlayerSurvivalUpdate(array $data): void
{
    $schema = cleanBridgeString($data['schema'] ?? '');
    if ($schema !== 'synth.player_survival.v1') {
        throw new InvalidArgumentException('Unsupported player survival schema');
    }

    $needs = is_array($data['needs'] ?? null) ? $data['needs'] : [];
    $radiationPayload = is_array($data['radiation'] ?? null) ? $data['radiation'] : [];
    $normalizedNeeds = [];
    foreach (['hunger', 'dehydration', 'sleep_deprivation'] as $need) {
        $payload = is_array($needs[$need] ?? null) ? $needs[$need] : [];
        $value = synthNormalizeSurvivalValue($payload['value'] ?? 0);
        $normalizedNeeds[$need] = [
            'value' => $value,
            'stage' => synthSurvivalStageFromValue($value),
        ];
    }

    $radiationValue = synthNormalizeSurvivalValue($radiationPayload['value'] ?? 0);
    $survival = [
        'schema' => 'synth.player_survival.v1',
        'hardcore_enabled' => synthGameDataBool($data['hardcore_enabled'] ?? false),
        'needs' => $normalizedNeeds,
        'radiation' => [
            'value' => $radiationValue,
            'stage' => synthSurvivalStageFromValue($radiationValue),
        ],
        'gamets' => max(0, (int)($data['gamets'] ?? 0)),
        'captured_at' => max(0, (int)($data['timestamp'] ?? 0)),
        'updated_at' => time(),
    ];

    $player = new \Synth\Core\DbManager\Settings\Player();
    if (!$player->setJson('survival', $survival)) {
        throw new RuntimeException('Unable to store player survival state');
    }

    Logger::debug('[gamedata.php] Updated player survival state' . Logger::formatContext([
        'hardcore' => $survival['hardcore_enabled'],
        'hunger_stage' => $normalizedNeeds['hunger']['stage'],
        'dehydration_stage' => $normalizedNeeds['dehydration']['stage'],
        'sleep_stage' => $normalizedNeeds['sleep_deprivation']['stage'],
        'radiation_stage' => $survival['radiation']['stage'],
    ]));
}

/**
 * Handle NPC voice metadata resolved from activation-time game data.
 */
function handleNpcVoiceUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void {
    $actorName = cleanBridgeString($data['actor_name'] ?? '');
    $actorType = cleanBridgeString($data['actor_type'] ?? '');

    if ($actorType === 'player' || $actorName === '') {
        return;
    }

    $currentData = findNpcForGameData($npcMaster, $actorName, $data);
    if (!$currentData) {
        Logger::debug("[gamedata.php] NPC voice update skipped; NPC not found: {$actorName}");
        return;
    }

    $voiceId = cleanBridgeString($data['voiceid'] ?? '');
    $voiceFormId = cleanBridgeString($data['voice_formid'] ?? '');
    $voiceName = cleanBridgeString($data['voice_name'] ?? '');
    $source = cleanBridgeString($data['source'] ?? 'fo4_snapshot');

    if ($voiceId === '' && $voiceName !== '') {
        $voiceId = $voiceName;
    }

    $voiceKey = strtolower(preg_replace('/[^a-z0-9]+/i', '', $voiceId . ' ' . $voiceName));
    if (
        str_contains($voiceKey, 'nodialogue') ||
        str_contains($voiceKey, 'donotrecord') ||
        str_contains($voiceKey, 'nvdlec01femaleunquenodialogue') ||
        str_contains($voiceKey, 'nvdlc01femaleunquenodialogue')
    ) {
        Logger::info("[gamedata.php] Ignored temporary/silent NPC voice metadata for {$currentData['npc_name']} ({$voiceId} / {$voiceName})");
        return;
    }

    $isRawFormId = preg_match('/^(0x)?[0-9a-f]{8}$/i', $voiceId) === 1;
    $attachableVoiceId = (!$isRawFormId && $voiceId !== '') ? strtolower($voiceId) : '';
    $currentVoiceId = strtolower(trim(strval($currentData['voiceid'] ?? '')));
    $currentVoiceIsTemporarySilent = function_exists('synth_is_temporary_silent_voice') &&
        synth_is_temporary_silent_voice($currentVoiceId);
    if ($attachableVoiceId !== '' && $currentVoiceId !== '' && !$currentVoiceIsTemporarySilent && $currentVoiceId !== $attachableVoiceId) {
        Logger::info("[gamedata.php] Ignored NPC voice metadata change for {$currentData['npc_name']} existing={$currentData['voiceid']} incoming={$voiceId}");
        return;
    }

    $extended = $npcMaster->getExtendedData($currentData);
    $extended['voice_metadata'] = [
        'voiceid' => $attachableVoiceId !== '' ? $attachableVoiceId : $voiceId,
        'voice_formid' => $voiceFormId,
        'voice_name' => $voiceName,
        'source' => $source !== '' ? $source : 'fo4_snapshot',
        'updated_at' => time(),
    ];

    if ($attachableVoiceId !== '') {
        unset($extended['voice_refresh_requested_at']);
        $extended['voice_refresh_last_result'] = 'metadata_resolved';
        $extended['voice_refresh_last_resolved_at'] = time();

        $currentData['voiceid'] = $attachableVoiceId;
    } else {
        $extended['voice_refresh_last_result'] = 'metadata_formid_only';
    }

    $currentData = $npcMaster->setExtendedData($currentData, $extended);
    $npcMaster->updateByArray($currentData);

    Logger::debug("[gamedata.php] Updated NPC voice metadata for {$currentData['npc_name']} ({$voiceFormId})");
}

function findNpcForGameData(\Synth\Core\DbManager\Characters\NpcMaster $npcMaster, string $actorName, array $data): ?array
{
    $currentData = $npcMaster->getByName($actorName);
    if ($currentData) {
        return $currentData;
    }

    $refid = trim((string)($data['refid'] ?? ''));
    if ($refid === '') {
        return null;
    }

    $refCandidates = [$refid];
    if (str_starts_with(strtolower($refid), '0x')) {
        $refCandidates[] = substr($refid, 2);
    } else {
        $refCandidates[] = '0x' . $refid;
    }

    foreach (array_values(array_unique($refCandidates)) as $candidate) {
        $currentData = $npcMaster->getByRefId($candidate);
        if ($currentData) {
            return $currentData;
        }
    }

    return null;
}

function buildSkillsMetadataValue(array $skills): array
{
    $skillsData = [];
    foreach ($skills as $skillName => $skillValue) {
        $skillsData[$skillName] = floatval($skillValue);
    }

    return $skillsData;
}

function buildStatsMetadataValue(array $stats): array
{
    return [
        'level' => isset($stats['level']) ? intval($stats['level']) : 1,
        'health' => isset($stats['health']) ? floatval($stats['health']) : 0,
        'health_max' => isset($stats['health_max']) ? floatval($stats['health_max']) : 0,
        'action_points' => isset($stats['action_points']) ? floatval($stats['action_points']) : 0,
        'action_points_max' => isset($stats['action_points_max']) ? floatval($stats['action_points_max']) : 0,
        'scale' => isset($stats['scale']) ? floatval($stats['scale']) : 1.0,
        'xp' => isset($stats['xp']) ? intval($stats['xp']) : 0,
        'karma' => isset($stats['karma']) ? intval($stats['karma']) : 0,
    ];
}

/**
 * Handle inventory update
 */
function handleInventoryUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void {
    $actorName = $data['actor_name'];
    $actorType = $data['actor_type'];
    
    if (!isset($data['items'])) {
        Logger::error("[gamedata.php] Inventory update missing items data");
        return;
    }
    
    $items = $data['items'];
    
    // If this is a player, save directly to core_player table (player doesn't need NPC record)
    if ($actorType === 'player') {
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();

            $inventoryData = buildInventoryMetadataValue($items);
            $player->setJson('inventory', $inventoryData);
            Logger::debug("[gamedata.php] Saved player inventory to core_player table");
        } catch (Exception $e) {
            Logger::warn("[gamedata.php] Could not save player inventory to core_player: " . $e->getMessage());
        }
        
        $currentData = $npcMaster->getByName($actorName);
        if ($currentData) {
            $npcMaster->updateMetadataKeysByName($actorName, [
                'inventory' => buildInventoryMetadataValue($items),
                'inventory_updated' => time(),
            ]);
        }
        
        $itemCount = count($items);
        Logger::debug("[gamedata.php] Updated inventory for player: {$actorName} ({$itemCount} items)");
        return; // Done with player, exit early
    }
    
    // Handle NPC inventory
    $currentData = findNpcForGameData($npcMaster, $actorName, $data);
    
    if (!$currentData) {
        // NPC not in database yet - this is normal, they haven't been encountered
        Logger::debug("[gamedata.php] Inventory update skipped; NPC not found: {$actorName}");
        return;
    }
    
    $npcMaster->updateMetadataKeysByName($currentData['npc_name'], [
        'inventory' => buildInventoryMetadataValue($items),
        'inventory_updated' => time(),
    ]);
    
    $itemCount = count($items);
    Logger::debug("[gamedata.php] Updated inventory for {$actorType}: {$actorName} ({$itemCount} items)");
}

/**
 * Handle skills update
 */
function handleSkillsUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void {
    $actorName = $data['actor_name'];
    $actorType = $data['actor_type'];
    
    if (!isset($data['skills'])) {
        Logger::error("[gamedata.php] Skills update missing skills data");
        return;
    }
    
    $skills = $data['skills'];
    
    // If this is a player, save directly to core_player table (player doesn't need NPC record)
    if ($actorType === 'player') {
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();

            $skillsData = buildSkillsMetadataValue($skills);
            $player->setJson('skills', $skillsData);
            Logger::debug("[gamedata.php] Saved player skills to core_player table");
        } catch (Exception $e) {
            Logger::warn("[gamedata.php] Could not save player skills to core_player: " . $e->getMessage());
        }
        
        $currentData = $npcMaster->getByName($actorName);
        if ($currentData) {
            $npcMaster->updateMetadataKeysByName($actorName, [
                'skills' => buildSkillsMetadataValue($skills),
            ]);
        }
        
        Logger::debug("[gamedata.php] Updated skills for player: {$actorName}");
        return; // Done with player, exit early
    }
    
    // Handle NPC skills
    $currentData = $npcMaster->getByName($actorName);
    
    if (!$currentData) {
        // NPC not in database yet - this is normal, they haven't been encountered
        return;
    }
    
    $npcMaster->updateMetadataKeysByName($actorName, [
        'skills' => buildSkillsMetadataValue($skills),
    ]);
    
    Logger::debug("[gamedata.php] Updated skills for {$actorType}: {$actorName}");
}

/**
 * Handle stats update
 */
function handleStatsUpdate(array $data, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void {
    $actorName = $data['actor_name'];
    $actorType = $data['actor_type'];
    
    if (!isset($data['stats'])) {
        Logger::error("[gamedata.php] Stats update missing stats data");
        return;
    }
    
    $stats = $data['stats'];
    
    // If this is a player, save directly to core_player table (player doesn't need NPC record)
    if ($actorType === 'player') {
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();

            $statsData = buildStatsMetadataValue($stats);
            $player->setJson('stats', $statsData);
            Logger::debug("[gamedata.php] Saved player stats to core_player table");
        } catch (Exception $e) {
            Logger::warn("[gamedata.php] Could not save player stats to core_player: " . $e->getMessage());
        }
        
        $currentData = $npcMaster->getByName($actorName);
        if ($currentData) {
            $npcMaster->updateMetadataKeysByName($actorName, [
                'stats' => buildStatsMetadataValue($stats),
            ]);
        }
        
        Logger::debug("[gamedata.php] Updated stats for player: {$actorName}");
        return; // Done with player, exit early
    }
    
    // Handle NPC stats
    $currentData = $npcMaster->getByName($actorName);
    
    if (!$currentData) {
        // NPC not in database yet - this is normal, they haven't been encountered
        return;
    }
    
    $npcMaster->updateMetadataKeysByName($actorName, [
        'stats' => buildStatsMetadataValue($stats),
    ]);
    
    Logger::debug("[gamedata.php] Updated stats for {$actorType}: {$actorName}");
}

/** Store a validated Fallout player-stat snapshot for player tooling and the dashboard. */
function handleFalloutStatsUpdate(array $data): void {
    if (!isset($data['stats']) || !is_array($data['stats'])) {
        Logger::error("[gamedata.php] Fallout stats update missing stats data");
        return;
    }

    $schema = trim((string)($data['schema'] ?? ''));
    if ($schema !== 'synth.fallout_stats.v1') {
        Logger::warn("[gamedata.php] Rejected Fallout stats update with unsupported schema" . Logger::formatContext([
            'schema' => $schema,
        ]));
        return;
    }

    $allowed = array_fill_keys(synthFalloutStatNames(), true);
    $stats = [];
    foreach ($data['stats'] as $statKey => $statValue) {
        $statKey = trim((string)$statKey);
        if (!isset($allowed[$statKey]) || !is_numeric($statValue)) {
            continue;
        }
        $stats[$statKey] = max(0, min(2147483647, (int)$statValue));
    }
    if ($stats === []) {
        Logger::warn("[gamedata.php] Fallout stats update contained no supported values");
        return;
    }

    try {
        $db = \Synth\Bootstrap::db();
        $statValues = [];
        foreach ($stats as $statKey => $statValue) {
            $statValues[$statKey] = (string)$statValue;
        }

        $settings = \Synth\Managers\ConfigManager\ConfigManager::shared();
        if (!$settings->setMany('player', $statValues)) {
            throw new RuntimeException('Could not update core_player Fallout statistics');
        }
        if (!$settings->setMany('conf', $statValues)) {
            throw new RuntimeException('Could not update conf_opts Fallout statistics');
        }

        $snapshot = [
            'schema' => 'synth.fallout_stats.v1',
            'actor_name' => trim((string)($data['actor_name'] ?? '')),
            'refid' => trim((string)($data['refid'] ?? '0x00000014')),
            'gamets' => (int)($data['gamets'] ?? 0),
            'updated_at' => time(),
            'stats' => $stats,
        ];
        $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($snapshotJson !== false) {
            if (!$settings->set('player', 'fallout_stats', $snapshotJson)) {
                throw new RuntimeException('Could not update Fallout statistics snapshot');
            }
        }

        Logger::info("[FALLOUT_STATS_UPDATE] Stored Fallout player stats" . Logger::formatContext([
            'count' => count($stats),
            'actor' => $data['actor_name'] ?? '',
            'gamets' => $data['gamets'] ?? 0,
        ]));
    } catch (Exception $e) {
        Logger::error("[gamedata.php] Failed to save Fallout stats: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Handle market stock update
 * Updates the stock JSONB column on the factions table for the given faction formid.
 * Expected payload:
 *   { "type": "market_stock", "faction": "0x01", "list": [ { "itemid": "0x02", "name": "item_name", "count": 2, "caps": 12 } ] }
 */
function handleMarketStockUpdate(array $data): void {
    if (!isset($data['faction']) || !isset($data['list']) || !is_array($data['list'])) {
        Logger::error("[gamedata.php] market_stock update missing faction or list data");
        return;
    }

    $db = \Synth\Bootstrap::db();
    $factionFormId = strtoupper($data['faction']);

    // Build normalised stock array from the incoming list
    $stock = [];
    $caps=0;
    $rank=isset($data['player_rank']) ? intval($data['player_rank']) : -1;
    foreach ($data['list'] as $item) {
        if (isset($item['itemid'], $item['name'], $item['count'])) {
            $itemCaps = intval($item['caps'] ?? $item['value'] ?? 0);
            $itemId = strtoupper(preg_replace('/^0X/i', '', trim(strval($item['itemid']))));
            $stock[] = [
                'itemid' => $item['itemid'],
                'name'   => trim($item['name']),
                'count'  => intval($item['count']),
                'caps'  => $itemCaps,
                'condition' => isset($item['condition']) ? $item['condition'] : null,
                'ammo' => isset($item['ammo']) ? $item['ammo'] : null,
                'mods' => isset($item['mods']) && is_array($item['mods']) ? $item['mods'] : []
                
            ];
            if (ltrim($itemId, '0') === 'F') { // Bottle caps item
                $caps=intval($item['count']);
            } 

        }
    }

    $result = \Synth\Core\DbManager\Dao\FactionDao::current($db)->updateStock($factionFormId, json_encode($stock), $caps, $rank);

    if ($result) {
        
        Logger::debug("[gamedata.php] Updated market stock for faction '{$data['faction']}': "
            . count($stock) . " item(s)");
    }
}
