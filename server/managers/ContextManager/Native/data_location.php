<?php

// Moved from lib/data_functions.php: traveling party, world context and location/region/weather text
// The original file requires this one, so every caller is unchanged.

function synthGetLatestTravelingPartyMemberNames(): array
{
    $party = json_decode(DataGetCurrentPartyConf(), true);
    if (!is_array($party)) {
        return [];
    }

    $names = [];
    foreach (array_keys($party) as $name) {
        $name = trim((string)$name);
        if ($name === '' || $name === '<no name>') {
            continue;
        }

        $names[] = $name;
    }

    return array_values(array_unique($names));
}

function synthIsActorInCurrentTravelingParty(string $actorName): bool
{
    $actorName = trim($actorName);
    if ($actorName === '') {
        return false;
    }

    foreach (synthGetLatestTravelingPartyMemberNames() as $memberName) {
        if (strcasecmp(trim((string)$memberName), $actorName) === 0) {
            return true;
        }
    }

    return false;
}

function DataGetCurrentTask(string $scope = 'journal')
{
    $db = \Synth\Bootstrap::db();

    if (!in_array($scope,['journal','speaker'],true)) throw new InvalidArgumentException('Unknown quest prompt scope.');

    $includeActiveQuests = function_exists('synthPromptContextOptionEnabled')
        ? synthPromptContextOptionEnabled('enabled_general_subsections', 'active_quests')
        : true;

    if (!$includeActiveQuests) {
        return "";
    }

    $event=\Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($event['protocol_version'] ?? 1)===2) {
        require_once dirname(__DIR__, 3).'/managers/QuestManager/Native/quest_knowledge.php';
        $context=synth_protocol_current_context($db,$event);
        return synthQuestKnowledgePrompt(synthQuestKnowledgeView($db,$event,$context ?? [],null,
            synth_protocol_quest_response_is_narrator($db,$event)));
    }

    $data = "";

    // Explicit journal readers retain the player's view. Automatic NPC prompts
    // use only the request-bound change authorized by quest reaction admission.
    $snapshot = $scope==='speaker' ? synth_protocol_speaker_quest_snapshot($db) : synth_protocol_prompt_snapshot($db);
    if (($snapshot['_synth_quest_prompt_scope'] ?? '')==='none') return '';
    $results = $snapshot !== null ? array_slice(synthSnapshotQuestRows($snapshot), 0, 8)
        : \Synth\Core\DbManager\Dao\QuestDao::current($db)->topActiveQuests();
    if (!$results) {
        if ($snapshot !== null) {
            return "\n\n#Active Quests\n" . (array_key_exists('active_quests', $snapshot)
                ? 'No active quests in the captured journal snapshot.' : 'Quest journal observation unavailable.');
        }
        Logger::info("No quests ".__FILE__." ".__LINE__." ".__FUNCTION__);
        return $data . "\n\n#Active Quests\nNo active quests right now.";
    }

    // dont think we need to limit it now since we dont require exactly two to format Current: xxx Previous: yyy
    //    if (sizeof($results)>2) {
    //        Logger::info("Too much quests ".__FILE__);
    //        return $data;
    //    }

    $heading=($snapshot['_synth_quest_prompt_scope'] ?? '')==='reaction' ? 'Observed Quest Change' : 'Active Quests';
    $data .= "\n\n<active_quests>\n#{$heading}\n";
    foreach ($results as $row) {
        $questDesc = trim($row["description"]);
        if (strcasecmp($questDesc, trim((string)$row["name"])) === 0) {
            $questDesc = "";
        }
        $questPrefix = (($row["status"] ?? '') === 'selected') ? 'Current: ' : '';
        if (!empty($questDesc)) {
            $data .= "## {$questPrefix}{$row["name"]}: $questDesc\n";
        } else {
            $data .= "## {$questPrefix}{$row["name"]}\n";
        }
    }
    $data .="</active_quests>\n";
    return $data;
}

function DataLastRetFunc($actor, $lastNelements = -2)
{
    $db = \Synth\Bootstrap::db();
    $lastDialogFull = array();
    $funcRetData = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestFunctionReturnData((string)$actor);
    $results = $funcRetData === null ? [] : [['data' => $funcRetData]];
    $lastData = "";
    foreach ($results as $row) {
        $pattern = "/\{(.*?)\(/";
        preg_match($pattern, $row["data"], $matches);
        $functionName = $matches[1];
        $lastDialogFull[] = array('role' => 'function', 'name' => $functionName, 'content' => $row["data"]);

    }

    $lastDialogFullReversed = array_reverse($lastDialogFull);
    $lastDialog = array_slice($lastDialogFullReversed, $lastNelements);
    $last_location = null;

    // Remove Context Location part when repeated
    foreach ($lastDialog as $k => $message) {
        preg_match('/\(Context location: [^)]+?\)/', $message['content'], $matches);
        $current_location = isset($matches[1]) ? $matches[1] : null;
        if ($current_location === $last_location) {
            $message['content'] = preg_replace('/\(Context location: [^)]+?\)/', '', $message['content']);
        } else {
            $last_location = $current_location;
        }
        $lastDialog[$k]["content"] = $message['content'];
    }


    return $lastDialog;

}

function DataLastAction($actor)
{
    $db = \Synth\Bootstrap::db();

    $lastDialogFull = array();
    $results = \Synth\Core\DbManager\Dao\ActionIssuedDao::current($db)->lastForActor((string)$actor);

    return $results;

}

function DataActorHasDied($actor)
{
    $db = \Synth\Bootstrap::db();

    $lastDialogFull = array();
    return \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->actorHasDied((string)$actor);

}

function DataLastKnowDate()
{
    $snapshot = synth_protocol_prompt_snapshot(\Synth\Bootstrap::db() ?? null);
    if ($snapshot !== null) return synthWorldContextDateText($snapshot['world'] ?? null);
    if (\Synth\Bootstrap::has('CACHE_LAST_KNOW_DATE')) {
        return \Synth\Bootstrap::config("CACHE_LAST_KNOW_DATE");
    }

    $payloadDate = synthWorldContextDateText(synthLatestWorldContextPayload());
    if ($payloadDate !== "") {
        \Synth\Bootstrap::set('CACHE_LAST_KNOW_DATE', $payloadDate);
        return \Synth\Bootstrap::config("CACHE_LAST_KNOW_DATE");
    }

    \Synth\Bootstrap::set('CACHE_LAST_KNOW_DATE', "");
    return "";
}

function DataLastKnownLocation()
{
    $snapshot = synth_protocol_prompt_snapshot(\Synth\Bootstrap::db() ?? null);
    if ($snapshot !== null) return synthWorldContextLocationFromPayload($snapshot['world'] ?? null);
    if (\Synth\Bootstrap::has('CACHE_LAST_KNOWN_LOCATION')) {
        return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION");
    }

    $location = synthWorldContextLocationFromPayload(synthLatestWorldContextPayload());
    \Synth\Bootstrap::set('CACHE_LAST_KNOWN_LOCATION', $location);
    return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION");

}

function synthWorldContextIsUnknown($value): bool
{
    return \Synth\Managers\WorldManager\WorldManager::isUnknown($value);
}

function synthLatestWorldContextPayload(): ?array
{
    $db = \Synth\Bootstrap::db();
    $snapshot = synth_protocol_prompt_snapshot($db);
    if ($snapshot !== null) return is_array($snapshot['world'] ?? null) ? synthWorldContextWithLocationOverride($snapshot['world']) : null;

    $latestWorld = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestWorldContextRow();
    $rows = $latestWorld === null ? [] : [$latestWorld];
    if (empty($rows)) {
        return null;
    }

    $payload = json_decode($rows[0]['party'] ?? '', true);
    if (!is_array($payload)) {
        return null;
    }

    $contextText = (string)($rows[0]['data'] ?? '');
    if ($contextText !== '' && preg_match('/\(\s*Context\s+location:\s*([^,\)]+)/iu', $contextText, $matches)) {
        $contextLocation = trim((string)($matches[1] ?? ''));
        $payloadLocation = trim((string)($payload['location'] ?? ''));
        $payloadWorldspace = trim((string)($payload['worldspace'] ?? ''));
        if ($contextLocation !== ''
            && !synthWorldContextIsUnknown($contextLocation)
            && (synthWorldContextIsUnknown($payloadLocation) || strcasecmp($payloadLocation, $payloadWorldspace) === 0)
        ) {
            $payload['location'] = $contextLocation;
        }
    }

    return synthWorldContextWithLocationOverride($payload);
}

// The world payload with the player's override of the current catalog location applied to its location string (shown name,
// or none when hidden, so WorldManager falls back to the worldspace); unchanged unless location_ref names an overridden row.
function synthWorldContextWithLocationOverride(?array $payload): ?array
{
    if (!is_array($payload) || !is_string($payload['location'] ?? null) || !is_array($payload['location_ref'] ?? null)) return $payload;
    $db = \Synth\Bootstrap::db();
    $payload['location'] = \Synth\Managers\LocationManager\LocationVicinity::worldLocation($payload, $payload['location'],
        is_object($db) ? $db : null);
    return $payload;
}

function synthWorldContextLocationFromPayload(?array $payload): string
{
    return \Synth\Managers\WorldManager\WorldManager::fromPayload(synthWorldContextWithLocationOverride($payload))->location();
}

function synthWorldContextWorldspaceFromPayload(?array $payload): string
{
    return \Synth\Managers\WorldManager\WorldManager::fromPayload($payload)->worldspace();
}

function synthWorldContextDateText(?array $payload): string
{
    return \Synth\Managers\WorldManager\WorldManager::fromPayload($payload)->date();
}

function synthWorldContextTimeText(?array $payload): string
{
    return \Synth\Managers\WorldManager\WorldManager::fromPayload($payload)->time();
}

function normalizeLocationContextToken($value, $stripStateSuffix = false)
{
    $value = trim((string) $value);
    if ($value === "") {
        return "";
    }

    $value = preg_replace('/\s+/u', ' ', $value);
    $value = trim((string) $value, " \t\n\r\0\x0B,");

    if ($stripStateSuffix) {
        $value = preg_replace('/\s+(outdoors|interior)\s*$/iu', '', $value);
        $value = trim((string) $value, " \t\n\r\0\x0B,");
    }

    return $value;
}

function getCanonicalRegionGroups()
{
    return [
        "Commonwealth" => ["Commonwealth", "Boston", "Massachusetts"],
        "Far Harbor" => ["Far Harbor", "The Island", "Mount Desert Island"],
        "Nuka-World" => ["Nuka-World", "Nuka World"],
    ];
}

function canonicalizeRegionName($value)
{
    static $aliasMap = null;

    if ($aliasMap === null) {
        $aliasMap = [];
        foreach (getCanonicalRegionGroups() as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                $aliasKey = strtolower(normalizeLocationContextToken($alias, true));
                if ($aliasKey !== "") {
                    $aliasMap[$aliasKey] = $canonical;
                }
            }
        }
    }

    $valueKey = strtolower(normalizeLocationContextToken($value, true));
    if ($valueKey === "") {
        return "";
    }

    return $aliasMap[$valueKey] ?? "";
}

function getCanonicalRegionAliases($value)
{
    $canonical = canonicalizeRegionName($value);
    $groups = getCanonicalRegionGroups();

    if ($canonical !== "" && isset($groups[$canonical])) {
        return $groups[$canonical];
    }

    $value = normalizeLocationContextToken($value, true);
    return $value !== "" ? [$value] : [];
}

function DataLastKnownLocationContextParts($cached = false)
{
    $snapshot = synth_protocol_prompt_snapshot(\Synth\Bootstrap::db() ?? null);
    if ($snapshot !== null) {
        $location = synthWorldContextLocationFromPayload($snapshot['world'] ?? null);
        return ['location' => $location, 'location_base' => normalizeLocationContextToken($location, true), 'region_raw' => ''];
    }
    if (\Synth\Bootstrap::has('CACHE_LAST_KNOWN_LOCATION_CONTEXT_PARTS')) {
        return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION_CONTEXT_PARTS");
    }

    $payload = synthLatestWorldContextPayload();
    $payloadLocation = synthWorldContextLocationFromPayload($payload);
    if ($payloadLocation !== "") {
        \Synth\Bootstrap::set('CACHE_LAST_KNOWN_LOCATION_CONTEXT_PARTS', [
            "location" => $payloadLocation,
            "location_base" => normalizeLocationContextToken($payloadLocation, true),
            "region_raw" => "",
        ]);
        return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION_CONTEXT_PARTS");
    }

    \Synth\Bootstrap::set('CACHE_LAST_KNOWN_LOCATION_CONTEXT_PARTS', [
        "location" => "",
        "location_base" => "",
        "region_raw" => "",
    ]);

    return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION_CONTEXT_PARTS");
}

function DataLastKnownLocationBaseHuman($cached = false)
{
    $parts = DataLastKnownLocationContextParts($cached);
    return $parts["location_base"] ?? "";
}

function locationFieldMatchesCandidate($row, $field, $candidateKey)
{
    if (!isset($row[$field])) {
        return false;
    }

    return strtolower(normalizeLocationContextToken($row[$field], true)) === $candidateKey;
}

function resolveCanonicalRegionFromLocationRows($rows, $candidateKey)
{
    if (!is_array($rows) || empty($rows) || $candidateKey === "") {
        return "";
    }

    $prioritizedMatches = [
        ["matchField" => "name", "valueField" => "region"],
        ["matchField" => "region", "valueField" => "region"],
    ];

    foreach ($prioritizedMatches as $rule) {
        foreach ($rows as $row) {
            if (locationFieldMatchesCandidate($row, $rule["matchField"], $candidateKey)) {
                $canonical = canonicalizeRegionName($row[$rule["valueField"]] ?? "");
                if ($canonical !== "") {
                    return $canonical;
                }
            }
        }
    }

    foreach (["region", "name"] as $field) {
        foreach ($rows as $row) {
            $canonical = canonicalizeRegionName($row[$field] ?? "");
            if ($canonical !== "") {
                return $canonical;
            }
        }
    }

    return "";
}

function locationsTableColumns()
{
    $db = \Synth\Bootstrap::db();

    if (\Synth\Bootstrap::has('CACHE_LOCATIONS_TABLE_COLUMNS')) {
        return \Synth\Bootstrap::config("CACHE_LOCATIONS_TABLE_COLUMNS");
    }

    $columns = [];
    try {
        $rows = array_map(static fn($name) => ['column_name' => $name], \Synth\Core\DbManager\Dao\LocationLegacyDao::current($db)->columnNames());
        foreach ($rows as $row) {
            $column = strtolower((string) ($row["column_name"] ?? ""));
            if ($column !== "") {
                $columns[$column] = true;
            }
        }
    } catch (Throwable $e) {
        Logger::warn("[locations] Could not inspect locations table columns: " . $e->getMessage());
    }

    if (empty($columns)) {
        $columns["name"] = true;
    }

    \Synth\Bootstrap::set('CACHE_LOCATIONS_TABLE_COLUMNS', $columns);
    return $columns;
}

function lookupCanonicalRegionByLocationCandidate($candidate)
{
    $db = \Synth\Bootstrap::db();

    $candidateKey = trim(strtolower(normalizeLocationContextToken($candidate, true)));
    if ($candidateKey === "") {
        return "";
    }

    if (isset(\Synth\Bootstrap::config('CACHE_CANONICAL_REGION_BY_LOCATION_CANDIDATE')[$candidateKey])) {
        return \Synth\Bootstrap::config("CACHE_CANONICAL_REGION_BY_LOCATION_CANDIDATE")[$candidateKey];
    }

    $columns = locationsTableColumns();
    $regionColumn = "";
    $whereFields = ["name"];

    if (isset($columns["region"])) {
        $regionColumn = "region";
        $whereFields[] = "region";
    } elseif (isset($columns["worldspace"])) {
        $regionColumn = "worldspace";
        $whereFields[] = "worldspace";
    }

    $matchColumns = [];
    foreach (array_unique($whereFields) as $field) {
        if (isset($columns[strtolower($field)])) {
            $matchColumns[] = $field;
        }
    }

    if (empty($matchColumns)) {
        \Synth\Bootstrap::setAt('CACHE_CANONICAL_REGION_BY_LOCATION_CANDIDATE', $candidateKey, "");
        return "";
    }

    $rows = \Synth\Core\DbManager\Dao\LocationLegacyDao::current($db)->rowsMatchingCandidate($regionColumn, $matchColumns, $candidateKey);

    $canonical = resolveCanonicalRegionFromLocationRows($rows, $candidateKey);
    if ($canonical === "" && is_array($rows)) {
        foreach ($rows as $row) {
            if (!locationFieldMatchesCandidate($row, "name", $candidateKey)) {
                continue;
            }

            $parentCandidate = normalizeLocationContextToken($row["region"] ?? "", true);
            if ($parentCandidate !== "" && $parentCandidate !== $candidateKey) {
                $canonical = lookupCanonicalRegionByLocationCandidate($parentCandidate);
                if ($canonical !== "") {
                    break;
                }
            }
        }
    }
    \Synth\Bootstrap::setAt('CACHE_CANONICAL_REGION_BY_LOCATION_CANDIDATE', $candidateKey, $canonical);

    return $canonical;
}

function DataLastKnownCanonicalRegionHuman($cached = false)
{
    $cacheKey = "REGION_CANONICAL";
    if (isset(\Synth\Bootstrap::config('CACHE_LAST_KNOWN_LOCATION_HUMAN')[$cacheKey])) {
        return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION_HUMAN")[$cacheKey];
    }

    $parts = DataLastKnownLocationContextParts($cached);
    $canonical = "";

    $currentLocation = $parts["location_base"] ?? "";
    if ($currentLocation !== "") {
        $canonical = lookupCanonicalRegionByLocationCandidate($currentLocation);
    }

    $reportedRegion = $parts["region_raw"] ?? "";
    if ($canonical === "" && $reportedRegion !== "") {
        $canonical = canonicalizeRegionName($reportedRegion);
    }
    if ($canonical === "" && $reportedRegion !== "") {
        $canonical = lookupCanonicalRegionByLocationCandidate($reportedRegion);
    }
    if ($canonical === "" && $reportedRegion !== "") {
        $canonical = normalizeLocationContextToken($reportedRegion, true);
    }

    \Synth\Bootstrap::setAt('CACHE_LAST_KNOWN_LOCATION_HUMAN', $cacheKey, $canonical);
    return $canonical;
}

function DataLastKnownLocationHuman($region=false,$cached=false)
{

    $cache_key = $region ? "REGION" : "LOC";
    if (isset(\Synth\Bootstrap::config('CACHE_LAST_KNOWN_LOCATION_HUMAN')[$cache_key]))
        return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION_HUMAN")[$cache_key];

    $parts = DataLastKnownLocationContextParts($cached);
    $val = $region ? ($parts["region_raw"] ?? "") : ($parts["location"] ?? "");

    \Synth\Bootstrap::setAt('CACHE_LAST_KNOWN_LOCATION_HUMAN', $cache_key, $val);
    return $val;

}

function buildWorldPrompt($gamets = 0)
{
    $world = \Synth\Managers\WorldManager\WorldManager::fromPayload(synthLatestWorldContextPayload());
    // The older lookups run only when the latest world_context payload has no location or weather.
    $fallbackLocation = trim($world->location()) === '' ? trim(DataLastKnownLocationHuman(false, false)) : '';
    $fallbackWeather = $world->weather() === '' ? trim(DataLastKnownWeatherHuman()) : '';
    $details = synthWorldPlaceDetails();
    // The settlement the player is in (context.settlements.v1): its name and workshop ratings.
    $db = \Synth\Bootstrap::db();
    $snapshot = is_object($db) ? synth_protocol_prompt_snapshot($db) : null;
    $settlement = \Synth\Managers\WorldManager\SettlementContext::promptLine(is_array($snapshot) ? $snapshot : null);
    if ($settlement !== '') $details['settlement'] = $settlement;
    return $world->promptBlock($fallbackLocation, $fallbackWeather, $details);
}

// The place details picked in Prompt Sections > World Details, by tag. All are off until picked.
function synthWorldPlaceDetails(): array
{
    $picked = array_filter(['interior' => '', 'place' => 'place', 'nearby_places' => 'near', 'named_place' => 'named', 'location_about' => 'about'],
        static fn (string $tag): bool => synthPromptContextOptionEnabled('enabled_world_details', $tag), ARRAY_FILTER_USE_KEY);
    $db = \Synth\Bootstrap::db();
    $snapshot = $picked === [] || !is_object($db) ? null : synth_protocol_prompt_snapshot($db);
    if ($snapshot === null) return [];
    $details = [];
    if (isset($picked['interior']) && is_bool($snapshot['world']['interior'] ?? null)) {
        $details['interior'] = $snapshot['world']['interior'] ? 'inside' : 'outside';
    }
    unset($picked['interior']);
    if ($picked === [] || !\Synth\Managers\LocationManager\LocationVicinity::enabled($db)) return $details;
    $lines = \Synth\Managers\LocationManager\LocationVicinity::lines($snapshot, $db);
    foreach ($picked as $tag => $line) $details[$tag] = (string) ($lines[$line] ?? '');
    return $details;
}

function DataLastKnownWeatherHuman()
{
    $snapshot = synth_protocol_prompt_snapshot(\Synth\Bootstrap::db() ?? null);
    if ($snapshot !== null) return trim(strval($snapshot['world']['weather'] ?? ''));
    $cacheKey = "WEATHER";
    if (isset(\Synth\Bootstrap::config('CACHE_LAST_KNOWN_LOCATION_HUMAN')[$cacheKey])) {
        return \Synth\Bootstrap::config("CACHE_LAST_KNOWN_LOCATION_HUMAN")[$cacheKey];
    }

    $db = \Synth\Bootstrap::db();

    $payload = synthLatestWorldContextPayload();
    if (is_array($payload)) {
        $payloadWeather = trim((string)($payload['weather'] ?? ''));
        if ($payloadWeather !== "") {
            \Synth\Bootstrap::setAt('CACHE_LAST_KNOWN_LOCATION_HUMAN', $cacheKey, $payloadWeather);
            return $payloadWeather;
        }
    }

    \Synth\Bootstrap::setAt('CACHE_LAST_KNOWN_LOCATION_HUMAN', $cacheKey, "");
    return "";
}
