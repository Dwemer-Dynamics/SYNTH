<?php

// Moved from lib/data_functions.php: party, beings in range and nearby actor/item payloads
// The original file requires this one, so every caller is unchanged.

function PackIntoSummary($onlyMissingDiary=false)
{

    $db = \Synth\Bootstrap::db();

    if ($onlyMissingDiary) {
        \Synth\Core\DbManager\Dao\MemoryDao::current($db)->packMissingDiaries();

        $maxRow=0;

    } else {
        $newestGameTs = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->newestGameTimestamp();
        $lastGameTsRecord = $newestGameTs === null ? false : ['gamets' => $newestGameTs];
        $results = \Synth\Core\DbManager\Dao\MemoryDao::current($db)->lastSummaryGameTimestamp();

        $maxRow = isset($results[0]["gamets_truncated"]) ? intval($results[0]["gamets_truncated"]) : 0;
        $minRow = intval($lastGameTsRecord["gamets"]);
        $minRowTs = intval($lastGameTsRecord["gamets"] -  ( 1 /0.0000024));

        $pfi = intval(\Synth\Bootstrap::config("FEATURES")["MEMORY_EMBEDDING"]["AUTO_CREATE_SUMMARY_INTERVAL"] ?? 10) * 100000;
        $minEventsPerSummary = intval(\Synth\Bootstrap::config("FEATURES")["MEMORY_EMBEDDING"]["AUTO_CREATE_SUMMARY_MIN_EVENTS"] ?? 5);
        if ($minEventsPerSummary < 1) {
            $minEventsPerSummary = 1;
        }
        // Queue boundaries are hard-cut by location changes. Dialogue rows inherit
        // the most recent world-context location so they remain in the scene queue.
        \Synth\Core\DbManager\Dao\MemoryDao::current($db)->packDialogueSummaries($maxRow, $minRowTs, $pfi, $minEventsPerSummary);

        \Synth\Core\DbManager\Dao\MemoryDao::current($db)->packDiariesAfter($maxRow);

    }


    return $maxRow;
}

function DataRechatHistory()
{

    $db = \Synth\Bootstrap::db();
    // Include only actual rechat turns. Player input is not part of the rechat budget.
    // Keep the row payload so callers can scope the count to the current speaker.
    $lastRechat=\Synth\Core\DbManager\Dao\ContextEventDao::current($db)->recentRechatRows(time()-120);

    return $lastRechat;

}

function extractDialogueTarget($string) {
    // Check if the string contains a directed-dialogue tag.
    if ($string && preg_match('/\((?:talking|whispering|shouting|speaking privately)\s+to\s+/i', $string)) {
        // Extract the target's name using regular expression
        preg_match('/\((?:talking|whispering|shouting|speaking privately)\s+to\s+([^\)]+)\)/i', $string, $matches);

        // Check if a match is found and extract the target's name
        if (isset($matches[1])) {
            $target = $matches[1];

            // Remove the directed-dialogue tag from the original string
            $cleanedString = preg_replace('/\((?:talking|whispering|shouting|speaking privately)\s+to\s+[^\)]+\)/i', '', $string);
            if (strpos($cleanedString,(\Synth\Bootstrap::config('SYNTH_NAME') . ":"))===0) {
                $cleanedString=str_replace((\Synth\Bootstrap::config('SYNTH_NAME') . ":"),"",$cleanedString);
            }

            return ['target' => $target, 'cleanedString' => trim($cleanedString)];
        }
    }

    // Return the original string if no target is found
    return ['target' => null, 'cleanedString' => $string];
}

function DataGetTrackedStat($stat) {
    $db = \Synth\Bootstrap::db();

    // Try to get from core_player table first
    try {
        $player = new \Synth\Core\DbManager\Settings\Player();
        $value = $player->get($stat);

        if ($value !== null) {
            return json_encode([['id' => $stat, 'value' => $value]]);
        }
    } catch (Exception $e) {
        Logger::debug("Could not read stat from core_player: " . $e->getMessage());
    }

    return json_encode([]);
}

function ResolvePlayerBackstory($player = null): string
{
    $playerBio = '';

    if ($player === null) {
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();
        } catch (Throwable $e) {
            Logger::debug("Could not initialize Player while resolving backstory: " . $e->getMessage());
        }
    }

    if ($player instanceof \Synth\Core\DbManager\Settings\Player) {
        try {
            $playerBio = trim((string)($player->get('bio') ?? ''));
        } catch (Throwable $e) {
            Logger::debug("Could not read player bio from core_player: " . $e->getMessage());
        }
    }

    if ($playerBio !== '') {
        return $playerBio;
    }

    return '';
}

function synthPartyRowsToConf(array $guys)
{
    $finalparty=[];
    foreach ($guys as $guy) {
        if (isset($guy["name"])) {
            $finalparty[$guy["name"]]=$guy;
            $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
            $currentNpcData=$npcMaster->getByName($guy["name"]);
            if (isset($currentNpcData["core"])&&!empty($currentNpcData["core"]))
                $finalparty[$guy["name"]]["core"]=$currentNpcData["core"];

        }
    }

    return json_encode($finalparty);
}

function synthGetCurrentPartyFromConfOpts()
{
    $db = \Synth\Bootstrap::db();

    $results = (static function ($stored) { return $stored === null ? [] : [['value' => $stored]]; })(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'CurrentParty'));
    if (!is_array($results) || empty($results)) {
        return json_encode([]);
    }

    $partyData = trim((string)($results[0]["value"] ?? ""));
    if ($partyData === "") {
        return json_encode([]);
    }

    $partyData = rtrim($partyData, ',');
    $guys = json_decode("[" . $partyData . "]", true);
    if (!is_array($guys)) {
        Logger::warn("DataGetCurrentPartyConf: Failed to parse CurrentParty JSON");
        return json_encode([]);
    }

    return synthPartyRowsToConf($guys);
}

function DataGetCurrentPartyConf() {
    return synthGetCurrentPartyFromConfOpts();
}

function DataBeingsInRange()
{
    if (\Synth\Bootstrap::has('CACHE_BEINGS_IN_RANGE')) {
        return \Synth\Bootstrap::config("CACHE_BEINGS_IN_RANGE");
    }

    $names = synthNearbyActorNamesFromPayload(false, true);
    \Synth\Bootstrap::set('CACHE_BEINGS_IN_RANGE', empty($names) ? "" : "|" . implode("|", $names) . "|");
    return \Synth\Bootstrap::config("CACHE_BEINGS_IN_RANGE");
}

function DataBeingsInRangeExcluding($excludeNPC="", $excludePlayer=true)
{
    if (isset(\Synth\Bootstrap::config('CACHE_BEINGS_IN_RANGE_EXCLUDING')[$excludeNPC][(int)$excludePlayer])) {
        return \Synth\Bootstrap::config("CACHE_BEINGS_IN_RANGE_EXCLUDING")[$excludeNPC][(int)$excludePlayer];
    }

    if (trim($excludeNPC) > "")
        $exNPC = trim($excludeNPC);
    else
        $exNPC = "x_y_z";

    $beingsArrayNew=[];
    foreach (synthNearbyActorNamesFromPayload(false, !$excludePlayer) as $name) {
        if (strpos($name, $exNPC) !== 0) {
            $beingsArrayNew[] = $name;
        }
    }
    if (empty($beingsArrayNew)) {
        \Synth\Bootstrap::setPath('CACHE_BEINGS_IN_RANGE_EXCLUDING', [$excludeNPC, (int)$excludePlayer], "");
        return "";
    }
    $beingsFormatted=implode("|",$beingsArrayNew);
    \Synth\Bootstrap::setPath('CACHE_BEINGS_IN_RANGE_EXCLUDING', [$excludeNPC, (int)$excludePlayer], "|".$beingsFormatted."|");
    return \Synth\Bootstrap::config("CACHE_BEINGS_IN_RANGE_EXCLUDING")[$excludeNPC][(int)$excludePlayer];
}

function DataBeingsOrDeathsInRangeExcluding($excludeNPC="", $excludePlayer=true)
{
    if (isset(\Synth\Bootstrap::config('CACHE_BEINGS_OR_DEATHS_IN_RANGE_EXCLUDING')[$excludeNPC][(int)$excludePlayer])) {
        return \Synth\Bootstrap::config("CACHE_BEINGS_OR_DEATHS_IN_RANGE_EXCLUDING")[$excludeNPC][(int)$excludePlayer];
    }

    if (trim($excludeNPC) > "")
        $exNPC = trim($excludeNPC);
    else
        $exNPC = "x_y_z";

    $beingsArrayNew=[];
    foreach (synthNearbyActorNamesFromPayload(false, !$excludePlayer) as $name) {
        if (strpos($name, $exNPC) !== 0) {
            $beingsArrayNew[] = $name;
        }
    }
    if (empty($beingsArrayNew)) {
        \Synth\Bootstrap::setPath('CACHE_BEINGS_OR_DEATHS_IN_RANGE_EXCLUDING', [$excludeNPC, (int)$excludePlayer], "");
        return "";
    }
    $beingsFormatted=implode("|",$beingsArrayNew);
    \Synth\Bootstrap::setPath('CACHE_BEINGS_OR_DEATHS_IN_RANGE_EXCLUDING', [$excludeNPC, (int)$excludePlayer], "|".$beingsFormatted."|");
    return \Synth\Bootstrap::config("CACHE_BEINGS_OR_DEATHS_IN_RANGE_EXCLUDING")[$excludeNPC][(int)$excludePlayer];
}

function synthDataActorStatusSuffixPattern()
{
    return '/\s*\((?:busy|hostile|in combat|far away|too far away|too_far|too_quiet|closed_door|different_interior_cells|interior_exterior_boundary|navmesh_no_path|path_unavailable|path_ratio_blocked|path_ratio_distance_blocked|invalid_actor|invalid_position|invalid_distance|restrained|dead|disabled|unavailable|audible|narrator|checking(?: hearing|: [^)]+)?|can hear you(?:, muffled|: [^)]+)?|can[\'"]?t hear you(?: clearly)?(?:: [^)]+)?|no (?:target|crosshair target))\)\s*$/iu';
}

function synthDataStripActorStateSuffix($name)
{
    $name = trim((string)$name);
    if ($name === "") {
        return "";
    }

    $name = trim($name, "|");
    $name = preg_replace(synthDataActorStatusSuffixPattern(), '', $name);
    return trim((string)$name);
}

function synthDataActorStatusBlocksCloseRange($token)
{
    if (!preg_match('/\s*\(([^()]*)\)\s*$/u', (string)$token, $matches)) {
        return false;
    }

    $status = strtolower(trim((string)$matches[1]));
    if ($status === "") {
        return false;
    }

    if (strpos($status, "can hear you") === 0) {
        return false;
    }

    return preg_match('/^(?:busy|hostile|in combat|far away|too far away|too_far|too_quiet|closed_door|different_interior_cells|interior_exterior_boundary|navmesh_no_path|path_unavailable|path_ratio_blocked|path_ratio_distance_blocked|invalid_actor|invalid_position|invalid_distance|restrained|dead|disabled|unavailable|checking|can[\'"]?t hear you|no target|no crosshair target)/i', $status) === 1;
}

function synthLatestNearbyActorsPayload()
{
    $db = \Synth\Bootstrap::db();

    $latestParty = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestPartyRow('nearby_actors');
    $rows = $latestParty === null ? [] : [$latestParty];
    if (!is_array($rows) || empty($rows)) {
        return null;
    }

    $payload = json_decode($rows[0]['party'] ?? '', true);
    return is_array($payload) ? $payload : null;
}

function synthPeoplePipeFromNearbyActorsPayload($excludeFarAway = false)
{
    $payload = synthLatestNearbyActorsPayload();
    if (!is_array($payload)) {
        return "";
    }

    $actors = $payload['actors'] ?? [];
    if (!is_array($actors)) {
        return "";
    }

    $names = [];
    foreach ($actors as $actor) {
        if (!is_array($actor)) {
            continue;
        }

        $name = trim((string)($actor['name'] ?? ''));
        if ($name === "" || $name === "<no name>") {
            continue;
        }

        $sceneEligible = filter_var($actor['scene_eligible'] ?? ($actor['eligible'] ?? true), FILTER_VALIDATE_BOOLEAN);
        if (!$sceneEligible) {
            continue;
        }

        $status = trim((string)($actor['status'] ?? ''));
        $token = $name;
        if ($status !== "" && stripos($status, "can hear you") !== 0) {
            $token .= " ({$status})";
        }

        if ($excludeFarAway && synthDataActorStatusBlocksCloseRange($token)) {
            continue;
        }
        if (preg_match('/\((?:dead|disabled)\)\s*$/i', $token)) {
            continue;
        }

        $cleanName = synthDataStripActorStateSuffix($token);
        if ($cleanName === "") {
            continue;
        }

        if (!in_array($cleanName, $names, true)) {
            $names[] = $cleanName;
        }
    }

    $player = trim((string)($payload['player'] ?? ''));
    if ($player !== "" && !in_array($player, $names, true)) {
        $names[] = $player;
    }

    if (empty($names)) {
        return "";
    }

    return "|" . implode("|", $names) . "|";
}

function synthNearbyActorNamesFromPayload($excludeFarAway = false, $includePlayer = true)
{
    $pipe = synthPeoplePipeFromNearbyActorsPayload($excludeFarAway);
    if ($pipe === "") {
        return [];
    }

    $names = array_values(array_filter(array_map('trim', explode('|', trim($pipe, '|'))), static function ($name) {
        return $name !== '';
    }));

    if (!$includePlayer) {
        $player = trim((string)(\Synth\Bootstrap::config("PLAYER_NAME") ?? ""));
        if ($player !== "") {
            $names = array_values(array_filter($names, static function ($name) use ($player) {
                return strcasecmp($name, $player) !== 0;
            }));
        }
    }

    return $names;
}

function DataBeingsInCloseRange($excludeFarAway=false)
{
    if (!empty(\Synth\Bootstrap::config('SYNTH_ROLEMASTER_BORED_ACTORS')) &&
        is_array(\Synth\Bootstrap::config("SYNTH_ROLEMASTER_BORED_ACTORS"))) {
        return "|" . implode("|", array_values(\Synth\Bootstrap::config("SYNTH_ROLEMASTER_BORED_ACTORS"))) . "|";
    }

    $structuredPeople = synthPeoplePipeFromNearbyActorsPayload($excludeFarAway);
    if ($structuredPeople !== "") {
        return $structuredPeople;
    }

    return "";
}

function synthLatestNearbyItemsPayload()
{
    $db = \Synth\Bootstrap::db();

    $latestParty = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestPartyRow('nearby_items');
    $rows = $latestParty === null ? [] : [$latestParty];
    if (!is_array($rows) || empty($rows)) {
        // No stored context: one live read from the game, bound to this request's deadline; null on any failure.
        return synthLiveNearbyItemsPayload();
    }

    $payload = json_decode($rows[0]['party'] ?? '', true);
    return is_array($payload) ? $payload : null;
}

function synthLiveNearbyItemsPayload(): ?array
{
    $event = \Synth\Bootstrap::has('SYNTH_REQUEST_EVENT') ? \Synth\Bootstrap::config('SYNTH_REQUEST_EVENT') : null;
    $sessionId = is_array($event) ? ($event['session_id'] ?? ($event['json']['session_id'] ?? null)) : null;
    if (!is_string($sessionId) || $sessionId === '') {
        return null;
    }

    return \Synth\Managers\GameRpc\DialogueNearbyItems::live()->fetch(
        $sessionId, \Synth\Managers\GameRpc\DialogueNearbyItems::requestDeadline());
}

function synthNearbyPayloadFirstString(array $item, array $keys): string
{
    foreach ($keys as $key) {
        if (!array_key_exists($key, $item)) {
            continue;
        }
        $value = trim((string)$item[$key]);
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

function synthNormalizeNearbyPayloadItem(array $item): ?array
{
    $refId = synthNearbyPayloadFirstString($item, ['refid', 'ref_id', 'reference_id', 'reference', 'id']);
    $baseId = synthNearbyPayloadFirstString($item, ['baseid', 'base_id', 'formid', 'form_id', 'base_formid']);
    $name = synthNearbyPayloadFirstString($item, ['name', 'item_name', 'display_name', 'base_name']);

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

    $item['refid'] = $refId;
    $item['baseid'] = $baseId;
    $item['name'] = $name;
    return $item;
}

function synthAppendUniqueNearbyPayloadItem(array &$items, array $item): void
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

function synthNormalizeNearbyPayloadItemsContainer($items): array
{
    if (!is_array($items)) {
        return [];
    }

    foreach (['refid', 'ref_id', 'reference_id', 'reference', 'id', 'baseid', 'base_id', 'formid', 'form_id', 'name', 'item_name', 'display_name'] as $field) {
        if (array_key_exists($field, $items)) {
            return [$items];
        }
    }

    return array_values($items);
}

function synthItemsStringFromNearbyItemsPayload()
{
    $payload = synthLatestNearbyItemsPayload();
    if (!is_array($payload)) {
        return "";
    }

    $items = synthNormalizeNearbyPayloadItemsContainer($payload['items'] ?? []);
    if (empty($items) && (!isset($payload['held_item']) || !is_array($payload['held_item']))) {
        return "";
    }

    $normalizedItems = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $normalized = synthNormalizeNearbyPayloadItem($item);
        if ($normalized !== null) {
            synthAppendUniqueNearbyPayloadItem($normalizedItems, $normalized);
        }
    }
    if (isset($payload['held_item']) && is_array($payload['held_item'])) {
        $heldItem = synthNormalizeNearbyPayloadItem($payload['held_item']);
        if ($heldItem !== null) {
            $heldItem['holding'] = true;
            synthAppendUniqueNearbyPayloadItem($normalizedItems, $heldItem);
        }
    }
    $items = $normalizedItems;
    if (empty($items)) {
        return "";
    }

    $playerName = trim((string)($payload['player'] ?? (\Synth\Bootstrap::config("PLAYER_NAME") ?? "Player")));
    if ($playerName === "") {
        $playerName = "Player";
    }

    $parts = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $refId = trim((string)($item['refid'] ?? ''));
        $baseId = trim((string)($item['baseid'] ?? ''));
        $name = trim((string)($item['name'] ?? ''));
        if ($refId === "" || $baseId === "" || $name === "" || $name === "<no name>") {
            continue;
        }

        if (filter_var($item['stealing'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $name .= " (STEALING)";
        }
        if (filter_var($item['looking_at'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $name .= " ({$playerName} is looking at this)";
        }
        if (filter_var($item['holding'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $name .= " ({$playerName} is holding this)";
        }

        $parts[] = "{$refId}:{$baseId}:{$name}";
    }

    return implode(',', $parts);
}

function DataItemsInCloseRange()
{
    $structuredItems = synthItemsStringFromNearbyItemsPayload();
    if ($structuredItems !== "") {
        return $structuredItems;
    }

    return "";
}
