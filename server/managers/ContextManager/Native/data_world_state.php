<?php

// Moved from lib/data_functions.php: event queue, points of interest, conditions, equipment and quest rows
// The original file requires this one, so every caller is unchanged.

function DataDequeue($timestamp = 0)
{
    $db = \Synth\Bootstrap::db();
    if ($timestamp !== 0) {
        $clause="and localts<={$timestamp} ";
    } else {
        $clause="";
    }
    // Use atomic UPDATE...RETURNING to prevent race conditions where multiple concurrent
    // requests could fetch the same dialogue before it's marked as sent
    $results = \Synth\Core\DbManager\Dao\ResponseLogDao::current($db)->claimUnsent($timestamp !== 0 ? intval($timestamp) : 0);

    $finalData = array();
    foreach ($results as $row) {
        if (\Synth\Managers\ContextManager\Spectator::rejectQueuedCommand($db, $row)) continue;
        $finalData[] = $row;
    }

    return $finalData;

}

function DataLastDataFor($actor, $lastNelements = -10)
{
    $db = \Synth\Bootstrap::db();
    $lastDialogFull = array();
    $results = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->eventDataMentioning((string)$actor);
    $lastData = "";


    foreach ($results as $row) {

        if ($lastData != md5($row["data"])) {
            if ((strpos($row["data"], (\Synth\Bootstrap::config('SYNTH_NAME') . ":")) !== false) || ((strpos($row["data"], (\Synth\Bootstrap::config('PLAYER_NAME') . ":")) !== false))) {
                $pattern = "/\(Context location:[^)]+?\)/"; // Remove only the exact context location pattern
                $replacement = "";
                $row["data"] = preg_replace($pattern, $replacement, $row["data"]); // // assistant vs user war
                if ((strpos($row["data"], (\Synth\Bootstrap::config('SYNTH_NAME') . ":")) !== false)) {
                    $role = "assistant";
                } else {
                    $role = "user";
                }

                $lastDialogFull[] = array('role' => $role, 'content' => $row["data"]);

            } else {
                $lastDialogFull[] = array('role' => 'user', 'content' => $row["data"]);
            }

        }
        $lastData = md5($row["data"]);

    }

    // Date issues

    foreach ($lastDialogFull as $n => $line) {

        $pattern = '/(\w+), (\d{1,2}:\d{2} (?:AM|PM)), (\d{1,2})(?:st|nd|rd|th) of ([A-Za-z\'\ ]+), (\d+)/';
        $replacement = 'Day name: $1, Hour: $2, Day Number: $3, Month: $4, Year: $5';
        $result = preg_replace($pattern, $replacement, $line["content"]);
        $lastDialogFull[$n]["content"] = $result;
    }


    // Clean context locations for SYNTHs dialog.


    $lastDialogFullReversed = array_reverse($lastDialogFull);
    $lastDialog = array_slice($lastDialogFullReversed, $lastNelements);
    $last_location = null;


    return $lastDialog;

}

/**
 * Get context for actor to send to llm
 */
function synthCleanNearbyActorPromptText($text): string
{
    $text = trim((string)$text);
    if ($text === '') {
        return '';
    }

    $text = str_replace("''", "'", $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

function synthAppendNearbyActorSentence(string $base, string $sentence): string
{
    $sentence = synthCleanNearbyActorPromptText($sentence);
    if ($sentence === '') {
        return $base;
    }

    $base = rtrim($base);
    if ($base === '') {
        return $sentence;
    }

    if (!preg_match('/[.!?]$/', $base)) {
        $base .= '.';
    }

    return $base . ' ' . $sentence;
}

function synthNormalizeUnknownProfileValue($value): string
{
    $value = trim((string)$value);
    if ($value === '' || strcasecmp($value, 'unknown') === 0 || strcasecmp($value, 'unknown unknown') === 0) {
        return '';
    }

    return $value;
}

function DataLastInfoFor($actorBeingCalled, $lastNelements = -2,$includeActorDescriptions=false,$excludeBusy=false, array $turnEvent = [])
{

    // Rebuild for each caller so a worker cannot carry a previous turn's scene notes into the next prompt.
    \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', '');
    $lastDialog = array(); // Initialize the return array
    $followers=[];
    $actorsInRangeList=DataBeingsInCloseRange();
    $spectating = \Synth\Managers\ContextManager\Spectator::npcTurn();
    if ($spectating) $actorsInRangeList = implode('|', \Synth\Managers\ContextManager\Spectator::npcNames(explode('|', $actorsInRangeList)));
    $actorsInRange=strtr($actorsInRangeList,["|"=>"\n* "]);
    $actorDetailedList=explode("|",$actorsInRangeList);
    // Deterministic ordering preserves LLM prompt prefix caching across turns.
    // error_log("[DataLastInfoFor] $actorsInRangeList");

    $nearbyContextOptionEnabled = static function (string $id): bool {
        if (function_exists('synthPromptContextOptionEnabled')) {
            return synthPromptContextOptionEnabled('enabled_nearby_actor_subsections', $id);
        }
        return true;
    };
    $nearbyActorsIncludeBasicSummary = $nearbyContextOptionEnabled('basic_summary');
    $nearbyActorsIncludeAppearance = $nearbyContextOptionEnabled('appearance');
    $nearbyActorsIncludeEquipment = $nearbyContextOptionEnabled('equipment');
    $nearbyActorsEquipmentDescriptions = $nearbyContextOptionEnabled('equipment_descriptions');
    $nearbyActorsIncludeActivity = $nearbyContextOptionEnabled('current_activity');
    $nearbyActorsIncludePower = $nearbyContextOptionEnabled('power_awareness');
    $nearbyActorsIncludeFactions = $nearbyContextOptionEnabled('factions');
    $nearbyActorsIncludeCustomState = $nearbyContextOptionEnabled('custom_state');

    $nearbyEquipmentDescriptionResolver = null;
    if ($nearbyActorsEquipmentDescriptions) {
        $nearbyEquipmentDescriptionResolver = static function ($itemName, $baseid = null) {
            $db = \Synth\Bootstrap::db();

            if (!empty($baseid)) {
                $record = lookupDescriptionByFormID((string)$baseid);
                if (($record['description'] ?? '') !== '') {
                    return (string)$record['description'];
                }
            }

            $itemName = trim((string)$itemName);
            if ($itemName !== '' && $itemName !== '<Missing Name>' && isset($db)) {
                $combinedDescription = \Synth\Core\DbManager\Dao\ItemDescriptionDao::current($db)->combinedDescriptionByName($itemName);
                if ($combinedDescription !== null && $combinedDescription !== '') {
                    return $combinedDescription;
                }
            }

            return null;
        };
    }

    $factionSnapshots = [];
    $factionDescriptions = [];
    // Actors
    if ($actorsInRange && $includeActorDescriptions) {
        $actorDetailedListWithProfile=[];
        $playerNameConfig = \Synth\Bootstrap::config("PLAYER_NAME");
        $synthNameConfig = \Synth\Bootstrap::config("SYNTH_NAME");
        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();

        // Batch-load nearby NPC rows in 1-2 queries instead of N per-actor queries.
        $eligibleActors = [];
        $nearbyNpcNames = [];
        foreach ($actorDetailedList as $actor) {
            if (empty($actor)) {
                continue;
            }
            if ($excludeBusy && ((strpos($actor, "(busy)") > 0) || (strpos($actor, "(dead)") > 0))) {
                continue;
            }
            $actorName = trim(str_replace("(far away)", "", $actor));
            if ($actorName == $synthNameConfig) {
                continue;
            }
            $eligibleActors[] = $actor;
            if ($actor != $playerNameConfig) {
                $cleanName = preg_replace("/\s*\(.*?\)\s*/", "", $actor);
                if (is_string($cleanName) && $cleanName !== '') {
                    $nearbyNpcNames[] = $cleanName;
                }
            }
        }
        $npcRowsByName = $nearbyNpcNames !== [] ? $npcMaster->getByNames($nearbyNpcNames) : [];

        // Batch DirectConversationsWith counts only for non-player actors that have no core_npc profile
        // (the only branch where $ittext is actually emitted).
        $directConversationCounts = [];
        $canCountConversations = ($synthNameConfig != "The Narrator") && (strpos((string)$synthNameConfig, "actor") === false);
        if ($canCountConversations) {
            $listenersBeforeGamets = [];
            $currentGamets = \Synth\Bootstrap::gameRequest()[2] ?? 0;
            foreach ($eligibleActors as $actor) {
                if ($actor == $playerNameConfig || strpos($actor, "(") !== false) {
                    continue;
                }
                $cleanName = preg_replace("/\s*\(.*?\)\s*/", "", $actor);
                $row = is_string($cleanName) ? ($npcRowsByName[$cleanName] ?? null) : null;
                if (is_array($row) && !empty($row["core"])) {
                    continue;
                }
                $listenersBeforeGamets[$actor] = round($currentGamets - (getGametsLimitFor($actor) / 0.0000024), 0);
            }
            if ($listenersBeforeGamets !== []) {
                $speakerName = GetOriginalSYNTHName();
                $directConversationCounts = \Synth\Core\DbManager\Dao\SpeechDao::current(\Synth\Bootstrap::db())
                    ->countDirectConversationsBatch(strval($speakerName), $listenersBeforeGamets);
            }
        }

        // Hoist assessor level lookup outside the per-actor loop when power awareness is enabled.
        $powerAwarenessEnabled = $nearbyActorsIncludePower
            && \Synth\Bootstrap::has('POWER_AWARENESS_ENABLED')
            && \Synth\Bootstrap::config("POWER_AWARENESS_ENABLED");
        $assessorLevel = null;
        if ($powerAwarenessEnabled && !empty($synthNameConfig)) {
            require_once(dirname(__DIR__, 3).'/managers/ActionsManager/Native/power_awareness.php');
            $assessorLevel = getNpcLevel($synthNameConfig);
        }

        foreach ($eligibleActors as $actor) {
            $actorName=trim(str_replace("(far away)","",$actor));

            if ($actor==$playerNameConfig) {
                // Player - read from core_player table (don't reveal they're "the player character")
                $profileString = "$actor";

                try {
                    $player = new \Synth\Core\DbManager\Settings\Player();

                    // Add appearance if available
                    $appearance = $player->get('appearance');
                    if ($nearbyActorsIncludeAppearance && !empty($appearance)) {
                        $profileString .= ": " . synthCleanNearbyActorPromptText($appearance);
                    }

                    $playerBio = ResolvePlayerBackstory($player);
                    $bioKnownByAll = filter_var((string)($player->get('bio_known_by_all') ?? ''), FILTER_VALIDATE_BOOLEAN);
                    $isNarrator = \Synth\Bootstrap::has('SYNTH_NAME') && strcasecmp((string)$synthNameConfig, "The Narrator") === 0;
                    if ($nearbyActorsIncludeBasicSummary && $playerBio !== "" && ($bioKnownByAll || $isNarrator)) {
                        $profileString = synthAppendNearbyActorSentence($profileString, "Backstory: " . $playerBio);
                    }

                    // Add equipment if available
                    $playerMetadata = [
                        'equipment_structured' => $player->getJson('equipment_structured'),
                        'equipment' => $player->getJson('equipment'),
                    ];
                    $equipmentLines = $nearbyActorsIncludeEquipment
                        ? synthBuildEquipmentLinesFromMetadata($playerMetadata, $nearbyEquipmentDescriptionResolver)
                        : [];
                    if ($nearbyActorsIncludeEquipment && !empty($equipmentLines)) {
                        $equipmentText = implode(', ', array_map(static function ($line) {
                            return preg_replace('/^-\s*/', '', $line);
                        }, $equipmentLines));
                        $profileString = synthAppendNearbyActorSentence($profileString, "Equipment: " . $equipmentText);
                    }

                    if ($nearbyActorsIncludeCustomState) {
                        $profileExtra = synthBuildActorProfileEnrichmentText($actor, "player", [
                            "source" => "nearby_actors",
                        ]);
                        if ($profileExtra !== "") {
                            $profileString = synthAppendNearbyActorSentence($profileString, $profileExtra);
                        }
                    }

                    // Power Awareness: Add relative power assessment for player
                    if ($powerAwarenessEnabled && $assessorLevel !== null) {
                        $playerLevel = getPlayerLevel();
                        if ($playerLevel !== null) {
                            $powerComparison = calculatePowerComparison($assessorLevel, $playerLevel);
                            $profileString .= " ({$powerComparison})";
                        }
                    }

                } catch (Exception $e) {
                    Logger::debug("Could not load player data for context: " . $e->getMessage());
                }

                // Don't append $ittext for player - profileString already starts with player name
                $actorDetailedListWithProfile[] = $profileString;

            } else {

                $actorName = preg_replace("/\s*\(.*?\)\s*/", "", $actor);
                $codename = npcNameToCodename($actorName);
                $currentNpcData = $npcRowsByName[$actorName] ?? null;


                if (isset($currentNpcData["core"]) && !empty($currentNpcData["core"])) {
                    // NPC name should always be at core section.
                    $npcName = $currentNpcData["npc_name"];
                    error_log("[DataLastInfoFor] Actors around, Checking NPC Name: " . $npcName." actors in range: ".$actorsInRangeList);
                    // Format gender (capitalize first letter)
                    $gender = synthNormalizeUnknownProfileValue($currentNpcData["gender"] ?? "");
                    if ($gender !== "") {
                        $gender = ucfirst(strtolower($gender));
                    }
                    $race = synthNormalizeUnknownProfileValue($currentNpcData["race"] ?? "");

                    // Build name with race/gender in parentheses
                    $nameWithRaceGender = $npcName;
                    if (!empty($gender) && !empty($race)) {
                        $nameWithRaceGender .= " ({$gender} {$race})";
                    } elseif (!empty($race)) {
                        $nameWithRaceGender .= " ({$race})";
                    }

                    $profileString = $nearbyActorsIncludeBasicSummary
                        ? "{$nameWithRaceGender}: " . synthCleanNearbyActorPromptText($currentNpcData["core"] ?? "")
                        : $nameWithRaceGender;

                    // Add appearance if available
                    if ($nearbyActorsIncludeAppearance && !empty($currentNpcData["appearance"])) {
                        $profileString = synthAppendNearbyActorSentence($profileString, "Appearance: " . $currentNpcData["appearance"]);
                    }

                    // Get metadata once for both scale and equipment
                    $metaData = $npcMaster->getMetaData($currentNpcData);

                    // Add height description based on scale
                    if ($nearbyActorsIncludeAppearance && isset($metaData["stats"]["scale"])) {
                        $heightDesc = getHeightDescription(floatval($metaData["stats"]["scale"]));
                        if (!empty($heightDesc)) {
                            $profileString = synthAppendNearbyActorSentence($profileString, $heightDesc);
                        }
                    }

                    // Power Awareness: Add relative power assessment
                    if ($powerAwarenessEnabled && $assessorLevel !== null) {
                        $npcLevel = isset($metaData["stats"]["level"]) ? intval($metaData["stats"]["level"]) : null;
                        if ($npcLevel !== null) {
                            $powerComparison = calculatePowerComparison($assessorLevel, $npcLevel);
                            $profileString .= " ({$powerComparison})";
                        }
                    }

                    $activityStatus = synthNormalizeActivityStatus($metaData);
                    if ($nearbyActorsIncludeActivity && !empty($activityStatus['fresh']) && !empty($activityStatus['summary'])) {
                        $profileString = synthAppendNearbyActorSentence($profileString, "Current activity: " . $activityStatus['summary']);
                    }

                    // Add equipment if available
                    $equipmentLines = $nearbyActorsIncludeEquipment
                        ? synthBuildEquipmentLinesFromMetadata($metaData, $nearbyEquipmentDescriptionResolver)
                        : [];
                    if ($nearbyActorsIncludeEquipment && !empty($equipmentLines)) {
                        $equipmentText = implode(', ', array_map(static function ($line) {
                            return preg_replace('/^-\s*/', '', $line);
                        }, $equipmentLines));
                        $profileString = synthAppendNearbyActorSentence($profileString, "Equipment: " . $equipmentText);
                    }

                    if ($nearbyActorsIncludeCustomState) {
                        $profileExtra = synthBuildActorProfileEnrichmentText($npcName, "npc", [
                            "source" => "nearby_actors",
                            "metadata" => $metaData,
                            "npc_data" => $currentNpcData,
                        ]);
                        if ($profileExtra !== "") {
                            $profileString = synthAppendNearbyActorSentence($profileString, $profileExtra);
                        }
                    }

                    // Add faction information after equipment
                    $extendedData = $npcMaster->getExtendedData($currentNpcData);
                    if ($nearbyActorsIncludeFactions && isset($extendedData['factions']) && is_array($extendedData['factions']) && count($extendedData['factions']) > 0) {
                        $factionSnapshots[count($actorDetailedListWithProfile)] = $extendedData;
                    }

                    $actorDetailedListWithProfile[] = $profileString;

                }
                else {
                    if ($canCountConversations && strpos($actor, "(") === false) {
                        $interactions = $directConversationCounts[$actor] ?? 0;
                        if ($interactions == 0) {
                            $ittext = "{$actor} ({$synthNameConfig} never talked to {$actorName} before, {$synthNameConfig} should speak to this person as to a stranger or traveler...)";
                        } else if ($interactions < 5) {
                            $ittext = "{$actor} ({$synthNameConfig} has talked to {$actorName} a couple of times before)";
                        } else {
                            $ittext = "{$actor}";
                        }
                    } else {
                        $ittext = "{$actor}";
                    }
                    error_log("[DataLastInfoFor] Actors around, Checking NPC Name: " . $ittext. " with no profile data, actors in range: ".$actorsInRangeList);
                    $actorDetailedListWithProfile[] = $ittext;
                }

            }
        }
        if ($factionSnapshots) {
            $groups = \Synth\Managers\FactionManager\FactionCatalog::promptGroups($factionSnapshots, true);
            foreach ($groups['lines'] as $index => $names) {
                $label = synth_protocol_faction_prompt_label($factionSnapshots[$index], count($names));
                $actorDetailedListWithProfile[$index] .= ". " . $label . ": " . implode(", ", $names);
            }
            $factionDescriptions = $groups['descriptions'];
        }
        $actorDetailedListWithProfileSanitized=[];
        foreach ($actorDetailedListWithProfile as $e)
            if (!empty($e))
                $actorDetailedListWithProfileSanitized[]=$e;

        if (!empty($actorDetailedListWithProfileSanitized))
            $actorsInRange=implode("\n## ",$actorDetailedListWithProfileSanitized);
        else
            $actorsInRange="\nNo more actors in scene";// Catch
    }


    //Followers

    foreach (json_decode(DataGetCurrentPartyConf(),JSON_OBJECT_AS_ARRAY) as $followername=>$followerdata) {
        if (!$followername)
            continue;

        if ($followername==\Synth\Bootstrap::config("PLAYER_NAME")) {
            $followers[]="$followername (roleplayed by player)";

        } else {
            if (isset($followerdata["core"]))
                $followers[]="{$followerdata["core"]} level {$followerdata["level"]},{$followerdata["gender"]} {$followerdata["race"]}";
            else
                $followers[]="$followername, level {$followerdata["level"]},{$followerdata["gender"]} {$followerdata["race"]}";

            $followersV2[]=$followername;

        }

    }

    $followers[]=((string)\Synth\Bootstrap::config('PLAYER_NAME'));
    $followersV2[]=\Synth\Bootstrap::config("PLAYER_NAME");

    if (!\Synth\Bootstrap::has('PROMPT_NEARBY_SECTIONS')) {
        \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', "");
    }
    \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', \Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS') . ("\n<nearby_actors>\n# NEARBY ACTORS/NPC IN THE SCENE \n## $actorsInRange\n</nearby_actors>"));

    if ($factionDescriptions && synthPromptContextSectionEnabled('enabled_sections', 'group_descriptions')) {
        $section = "\n<group_descriptions>\n# GROUP/FACTION DESCRIPTIONS\n"
            . implode("\n", $factionDescriptions) . "\n</group_descriptions>";
        \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', \Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS') . $section);
    }

    // Add nearby items to context if available
    $itemsInRange = DataItemsInCloseRange();

    if ($spectating) $itemsInRange = \Synth\Managers\ContextManager\Spectator::withoutPlayerFocus($itemsInRange);
    if (!empty($itemsInRange)) {
        $itemsList = explode(',', $itemsInRange);
        $formattedItems = [];
        $seenBaseIDs = [];
        $itemDescriptions = [];
        $groupedItems = [];
        $playerName = \Synth\Bootstrap::config("PLAYER_NAME") ?? "Player";
        $playerLookingTag = " ({$playerName} is looking at this)";
        $playerHoldingTag = " ({$playerName} is holding this)";
        $shorterNearbyItemList = !empty(\Synth\Bootstrap::config('SHORTER_NEARBY_ITEM_LIST'));

        foreach ($itemsList as $item) {
            $trimmedItem = trim($item);
            if (empty($trimmedItem)) continue;

            // Parse nearby item strings derived from structured game data.
            $parts = explode(':', $trimmedItem, 3);

            if (count($parts) >= 3) {
                // RefID, BaseID, and item name.
                $refID = $parts[0];
                $baseID = $parts[1];
                $itemName = $parts[2];

                // Strip prompt-only tags for blacklist and description lookup.
                $itemNameClean = str_replace([' (STEALING)', $playerLookingTag, $playerHoldingTag], '', $itemName);

                // Skip blacklisted items
                if (isItemBlacklisted($itemNameClean)) {
                    continue;
                }

                // Track unique base IDs for descriptions
                $hasDescription = false;
                if (!in_array($baseID, $seenBaseIDs)) {
                    $seenBaseIDs[] = $baseID;

                    // The result is shared by name, so omit identity-bound generated text.
                    $descRecord = lookupDescriptionRecordByCandidates(synthBuildDescriptionBaseIdCandidates($baseID));

                    if (($descRecord['description'] ?? '') !== '') {
                        // Store description under clean name (without STEALING tag)
                        $itemDescriptions[$itemNameClean] = $descRecord['description'];
                        $hasDescription = true;
                    }
                }

                // If filter is enabled and item has no description, skip it
                if (\Synth\Bootstrap::has('GROUND_ITEMS_DESCRIPTIONS_ONLY') && \Synth\Bootstrap::config("GROUND_ITEMS_DESCRIPTIONS_ONLY") && !$hasDescription) {
                    continue;
                }

                if ($shorterNearbyItemList) {
                    $groupKey = $itemName;
                    if (!isset($groupedItems[$groupKey])) {
                        $groupedItems[$groupKey] = [
                            'count' => 0,
                            'sample_refid' => $refID,
                            'sample_baseid' => $baseID,
                            'sample_item_name' => $itemName,
                            'description' => $itemDescriptions[$itemNameClean] ?? '',
                        ];
                    }
                    $groupedItems[$groupKey]['count']++;
                    if ($groupedItems[$groupKey]['description'] === '' && ($itemDescriptions[$itemNameClean] ?? '') !== '') {
                        $groupedItems[$groupKey]['description'] = $itemDescriptions[$itemNameClean];
                    }
                } else {
                    $safeName = synthEscapePromptItemText($itemName);
                    $normalizedRefId = synthNormalizePromptFormId($refID);
                    $normalizedBaseId = synthNormalizePromptFormId($baseID);
                    $displayItem = $normalizedRefId !== null
                        ? "- `{$normalizedRefId}:{$safeName}`"
                        : "- {$safeName}";
                    if ($normalizedBaseId !== null) {
                        $displayItem .= " [BaseID: `{$normalizedBaseId}`]";
                    }
                    $formattedItems[] = $displayItem;
                }
            } elseif (count($parts) == 2) {
                // RefID and item name only.
                $refID = $parts[0];
                $itemName = $parts[1];

                // Strip prompt-only tags for blacklist checks.
                $itemNameClean = str_replace([' (STEALING)', $playerLookingTag, $playerHoldingTag], '', $itemName);

                // Skip blacklisted items
                if (isItemBlacklisted($itemNameClean)) {
                    continue;
                }

                if ($shorterNearbyItemList) {
                    $groupKey = $itemName;
                    if (!isset($groupedItems[$groupKey])) {
                        $groupedItems[$groupKey] = [
                            'count' => 0,
                            'sample_refid' => $refID,
                            'sample_item_name' => $itemName,
                            'description' => '',
                        ];
                    }
                    $groupedItems[$groupKey]['count']++;
                } else {
                    $safeName = synthEscapePromptItemText($itemName);
                    $normalizedRefId = synthNormalizePromptFormId($refID);
                    $displayItem = $normalizedRefId !== null
                        ? "- `{$normalizedRefId}:{$safeName}`"
                        : "- {$safeName}";
                    $formattedItems[] = $displayItem;
                }
            }
        }

        if ($shorterNearbyItemList && !empty($groupedItems)) {
            foreach ($groupedItems as $group) {
                $safeName = synthEscapePromptItemText($group['sample_item_name']);
                $normalizedRefId = synthNormalizePromptFormId($group['sample_refid']);
                $normalizedBaseId = synthNormalizePromptFormId($group['sample_baseid'] ?? '');
                $displayItem = $normalizedRefId !== null
                    ? "- `{$normalizedRefId}:{$safeName}` ({$group['count']})"
                    : "- {$safeName} ({$group['count']})";
                if ($normalizedBaseId !== null) {
                    $displayItem .= " [BaseID: `{$normalizedBaseId}`]";
                }
                if (($group['description'] ?? '') !== '') {
                    $displayItem .= ' - ' . synthEscapePromptItemText($group['description']);
                }
                $formattedItems[] = $displayItem;
            }
        }

        if (!empty($formattedItems)) {
            $itemsText = implode("\n", $formattedItems);

            // Add descriptions for unique items if available
            $descriptionText = "";
            if ($shorterNearbyItemList) {
                // Grouped items already carry their description inline.
            } elseif (!empty($itemDescriptions)) {
                $descParts = [];
                foreach ($itemDescriptions as $name => $desc) {
                    $descParts[] = synthEscapePromptItemText($name) . ': ' . synthEscapePromptItemText($desc);
                }
                $descriptionText = "\n\n# ITEM DESCRIPTIONS\n## " . implode("\n## ", $descParts);
            }

            $nearbyItemsHeader = $shorterNearbyItemList
                ? "# NEARBY ITEMS\nFormat: RefID:ItemName (quantity); use the RefID for PickupItem"
                : "# NEARBY ITEMS\nFormat: RefID:ItemName; use the RefID for PickupItem";
            $contextContent = "<nearby_items>\n{$nearbyItemsHeader}\n\n{$itemsText}{$descriptionText}\n</nearby_items>";
            if (!\Synth\Bootstrap::has('PROMPT_NEARBY_SECTIONS')) {
                \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', "");
            }
            \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', \Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS') . ("\n" . $contextContent));
        }
    }

    /*
    if (!isset(\Synth\Bootstrap::config("IS_NPC")) || !\Synth\Bootstrap::config("IS_NPC"))
        $lastDialog[] = array('role' => 'user', 'content' => "# PARTY STATUS\n## ". (implode("\n## ",$followers)));
    else
        $lastDialog[] = array('role' => 'user', 'content' => "# YOU'RE NOT PART OF THE GROUP FORMED BY\n## ". (implode("\n## ",$followers)));

    $arr_poi = DataPosibleLocationsToGo();
    if (isset($arr_poi) && is_array($arr_poi) && (count($arr_poi) > 0)) {
        $lastDialog[] = array('role' => 'user', 'content' => "# POIs - Points of Interest nearby \n## ". (implode("\n## ",$arr_poi)));
    }
    */
    if (!empty($followersV2)) {
        $lastFollower = array_pop($followersV2);
        if (!empty($followersV2)) {
            $followersString = implode(", ", $followersV2) . " and " . $lastFollower;
        } else {
            $followersString = $lastFollower;
        }
    } else {
        $followersString = "";
    }

	if (!$spectating && $followersString!=\Synth\Bootstrap::config("PLAYER_NAME") && !empty($followersString)) {
	    if (!\Synth\Bootstrap::has('PROMPT_NEARBY_SECTIONS')) {
	        \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', "");
	    }
	    \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', \Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS') . ("\n<adventuring_party>
        # ADVENTURING PARTY
	     $followersString are together as an **adventuring party**, acting as close companions.
	     - The others **can know each other**, but they are **not part** of {$followersString}'s group.
	     - Generally speaking, any mention of **plans, missions, or objectives** refers **only to the adventuring party**, never to the other NPCs.
	     </adventuring_party>"));
	}
    $arr_poi = DataPosibleLocationsToGo();
    if (isset($arr_poi) && is_array($arr_poi) && (count($arr_poi) > 0)) {
        if ($spectating) $arr_poi = array_map([\Synth\Managers\ContextManager\Spectator::class, 'withoutPlayerFocus'], $arr_poi);
        // Filter blacklisted locations
        if (\Synth\Bootstrap::has('LOCATION_BLACKLIST') && !empty(\Synth\Bootstrap::config('LOCATION_BLACKLIST'))) {
            $blacklistedLocations = array_map('trim', explode(',', strtolower(\Synth\Bootstrap::config("LOCATION_BLACKLIST"))));
            $arr_poi = array_filter($arr_poi, function($poi) use ($blacklistedLocations) {
                $poiLower = strtolower($poi);
                foreach ($blacklistedLocations as $blacklistedLocation) {
                    if (!empty($blacklistedLocation) && strpos($poiLower, $blacklistedLocation) !== false) {
                        return false;
                    }
                }
                return true;
            });
        }

        if (count($arr_poi) > 0) {
            if (!\Synth\Bootstrap::has('PROMPT_NEARBY_SECTIONS')) {
                \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', "");
            }
            \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', \Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS') . ("\n<points_of_interest>\n# POIs - Points of Interest nearby \n## ". (implode("\n## ",$arr_poi))."\n</points_of_interest>"));
        }
    }

    \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', \Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS')
        . \Synth\Managers\ContextManager\SceneNote::promptSection($turnEvent, time()));

    // Compact CHIM-style nearby actor list from the latest structured game snapshot.
    $nearbyActorsList = !empty(\Synth\Bootstrap::config('SYNTH_ROLEMASTER_BORED_ACTORS')) &&
        is_array(\Synth\Bootstrap::config("SYNTH_ROLEMASTER_BORED_ACTORS"))
        ? array_values(\Synth\Bootstrap::config("SYNTH_ROLEMASTER_BORED_ACTORS"))
        : synthNearbyActorNamesFromPayload(false, false);
    if ($spectating) $nearbyActorsList = \Synth\Managers\ContextManager\Spectator::npcNames($nearbyActorsList);
    if (!empty($nearbyActorsList)) {
        if (!\Synth\Bootstrap::has('PROMPT_NEARBY_SECTIONS')) {
            \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', "");
        }
        \Synth\Bootstrap::set('PROMPT_NEARBY_SECTIONS', \Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS') . ("\n<actors_nearby>\n" . implode(", ", $nearbyActorsList) . "\n</actors_nearby>"));
    }


    $lastDialog=[];
    // This function originally returned an array, now it's directly filling PROMPT_NEARBY_SECTIONS.
    // MUST return an array, even if empty; Review where is called to ensure it's handled properly
    // Proposal: $lastDialog[]=array('role' => 'user', 'content' => \Synth\Bootstrap::config("PROMPT_NEARBY_SECTIONS"));
    return $lastDialog;

}

function DataLocationsAround($current_location = "") {
    $locations = DataPosibleLocationsToGo();
    if (!is_array($locations) || empty($locations)) {
        return "";
    }

    if (strlen($current_location) > 0) {
        $currentLocation = strtolower(trim($current_location));
        $locations = array_values(array_filter($locations, static function ($location) use ($currentLocation) {
            return stripos((string)$location, $currentLocation) !== false;
        }));
    }

    return implode(",", $locations);
}

function DataPosibleLocationsToGo()
{
    if (\Synth\Bootstrap::has('CACHE_POSIBLE_LOCATIONS_TO_GO')) {
        return \Synth\Bootstrap::config("CACHE_POSIBLE_LOCATIONS_TO_GO");
    }

    $retData = synthPointsOfInterestFromStructuredPayload();

    // Location blacklist // $LOCATION_BLACKLIST
    if (\Synth\Bootstrap::has('LOCATION_BLACKLIST') && (strlen(\Synth\Bootstrap::config("LOCATION_BLACKLIST"))>0)) {
        $LOCATION_BLACKLIST_ARRAY = explode(",", \Synth\Bootstrap::config("LOCATION_BLACKLIST"));
        //$LOCATION_BLACKLIST_ARRAY = empty(\Synth\Bootstrap::config("LOCATION_BLACKLIST")) ? [] : explode(",", \Synth\Bootstrap::config("LOCATION_BLACKLIST"));
        if (count($LOCATION_BLACKLIST_ARRAY) > 0) {
            foreach ($retData as $k => $v) {
                foreach ($LOCATION_BLACKLIST_ARRAY as $blacklistedLocation) {
                    $blacklistedLocationTrimmed = trim($blacklistedLocation);
                    if (!empty($blacklistedLocationTrimmed) && (stripos($v, $blacklistedLocationTrimmed) !== false)) {
                        unset($retData[$k]);
                        break; // No need to check other blacklisted locations
                    }
                }
            }
        }
    }

    foreach ($retData as $k => $v) {
        if ($v=="Fallout") {
            $retData[$k].=" (exit)";
        }
    }
    \Synth\Bootstrap::set('CACHE_POSIBLE_LOCATIONS_TO_GO', array_values($retData));
    return \Synth\Bootstrap::config("CACHE_POSIBLE_LOCATIONS_TO_GO");
}

function synthLatestPointsOfInterestPayload()
{
    $db = \Synth\Bootstrap::db();

    $latestParty = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestPartyRow('points_of_interest');
    $rows = $latestParty === null ? [] : [$latestParty];
    if (!is_array($rows) || empty($rows)) {
        return null;
    }

    $payload = json_decode($rows[0]['party'] ?? '', true);
    return is_array($payload) ? $payload : null;
}

function synthPointsOfInterestFromStructuredPayload()
{
    $payload = synthLatestPointsOfInterestPayload();
    if (!is_array($payload)) {
        return [];
    }

    $pois = $payload['pois'] ?? [];
    if (!is_array($pois) || empty($pois)) {
        return [];
    }

    $playerName = trim((string)($payload['player'] ?? (\Synth\Bootstrap::config("PLAYER_NAME") ?? "Player")));
    $retData = [];
    foreach ($pois as $poi) {
        if (!is_array($poi)) {
            continue;
        }

        $displayName = trim((string)($poi['display_name'] ?? ''));
        if ($displayName === "") {
            $displayName = trim((string)($poi['destination_name'] ?? ''));
        }
        if ($displayName === "") {
            $displayName = trim((string)($poi['name'] ?? ''));
        }
        if ($displayName === "" || $displayName === "Unknown") {
            continue;
        }

        if (filter_var($poi['locked'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $displayName .= " (locked)";
        }
        if (filter_var($poi['looking_at'] ?? false, FILTER_VALIDATE_BOOLEAN) && $playerName !== "") {
            $displayName .= " ({$playerName} is looking at this)";
        }

        if (!in_array($displayName, $retData, true)) {
            $retData[] = $displayName;
        }
    }

    return $retData;
}

function DataPosibleMoveToTargets()
{
    if (\Synth\Bootstrap::has('CACHE_POSIBLE_MOVETO_TARGETS')) {
        return \Synth\Bootstrap::config("CACHE_POSIBLE_MOVETO_TARGETS");
    }

    $retData = synthNearbyActorNamesFromPayload(true, false);

    \Synth\Bootstrap::set('CACHE_POSIBLE_MOVETO_TARGETS', array_values($retData));
    return \Synth\Bootstrap::config("CACHE_POSIBLE_MOVETO_TARGETS");
}

function DataPosibleInspectTargets($pack=true)
{
    if (isset(\Synth\Bootstrap::config('CACHE_POSIBLE_INSPECT_TARGETS')[(int)$pack])) {
        return \Synth\Bootstrap::config("CACHE_POSIBLE_INSPECT_TARGETS")[(int)$pack];
    }

    $retData = synthNearbyActorNamesFromPayload(false, false);

    $compData=[];

    if ($pack) {
        foreach ($retData as $k => $v) {
            if (strlen($v) < 2) {
                unset($retData[$k]);
            } else {
                $retData[$k] = preg_replace("/\([^)]+\)/", '', $v);
                $retData[$k] = $v;
                if (!isset($compData[$v]))
                    $compData[$v]=0;
                $compData[$v]++; // Reduce same names (Chicken, Chicken -> Chicken)
                //$retData[$k]=$v;

            }

        }
        $retData=[];
        foreach ($compData as $l=>$n) {
            if ($n==1)
                $retData[]="$l";
            else
                $retData[]="$n $l";
        }


    }

    \Synth\Bootstrap::setAt('CACHE_POSIBLE_INSPECT_TARGETS', (int)$pack, array_values($retData));
    return \Synth\Bootstrap::config("CACHE_POSIBLE_INSPECT_TARGETS")[(int)$pack];
}

function synthDescribeConditionStat(string $kind, float $cur, float $max): string
{
    if ($max <= 0) {
        return "Unknown";
    }

    $pct = ($cur < 0 ? 0.0 : ($cur > $max ? $max : $cur)) / $max * 100.0;
    if ($kind === 'health') {
        if ($pct >= 75.0) {
            return "Near full health";
        }
        if ($pct >= 50.0) {
            return "Wounded";
        }
        if ($pct >= 25.0) {
            return "Badly wounded";
        }
        return "On the brink of collapse";
    }

    if ($kind === 'action_points') {
        if ($pct >= 75.0) {
            return "Ready";
        }
        if ($pct >= 50.0) {
            return "Partly spent";
        }
        if ($pct >= 25.0) {
            return "Low";
        }
        return "Nearly spent";
    }

    if ($pct >= 75.0) {
        return "Strong";
    }
    if ($pct >= 50.0) {
        return "Winded";
    }
    if ($pct >= 25.0) {
        return "Exhausted";
    }
    return "Spent";
}

function synthCleanSceneObservationName($text, int $limit = 80): string
{
    if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
        return '';
    }
    $line = preg_replace(['/\p{Cf}+/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $text);
    if (!is_string($line)) {
        return '';
    }
    $clean = trim(mb_substr(trim($line), 0, max(1, $limit), 'UTF-8'));

    return $clean;
}

/**
 * Finds one actor row in v2 actor_states by exact identity (form_id, origin_plugin, playthrough_id),
 * falling back to display_name when the identity has no form_id.
 *
 * @param list<array<string, mixed>> $actorStates
 * @param array<string, mixed> $identity
 * @return array<string, mixed>|null
 */
function synthMatchActorState(array $actorStates, array $identity, string $fallbackName = ''): ?array
{
    $wantForm = strtoupper(trim((string) ($identity['form_id'] ?? '')));
    $wantPlugin = strtolower(trim((string) ($identity['origin_plugin'] ?? '')));
    $wantPlaythrough = trim((string) ($identity['playthrough_id'] ?? ''));
    $wantName = mb_strtolower(trim((string) ($identity['display_name'] ?? $fallbackName)), 'UTF-8');

    foreach (array_slice($actorStates, 0, 16) as $state) {
        if (!is_array($state) || !is_array($state['actor'] ?? null)) {
            continue;
        }
        $actor = $state['actor'];
        if ($wantForm !== '' && $wantPlugin !== '') {
            $form = strtoupper(trim((string) ($actor['form_id'] ?? '')));
            $plugin = strtolower(trim((string) ($actor['origin_plugin'] ?? '')));
            $playthrough = trim((string) ($actor['playthrough_id'] ?? ''));
            if ($form === $wantForm && $plugin === $wantPlugin
                && ($wantPlaythrough === '' || $playthrough === '' || $playthrough === $wantPlaythrough)) {
                return $state;
            }
        } elseif ($wantName !== '') {
            $name = mb_strtolower(trim((string) ($actor['display_name'] ?? '')), 'UTF-8');
            if ($name !== '' && $name === $wantName) {
                return $state;
            }
        }
    }

    return null;
}

/**
 * Words what an actor is physically doing from a live v2 actor_state (CHIM 4 SceneObservation::activityText parity),
 * adapted for Fallout 4 (Power Armor, conversation_held restraint distinction, furniture, posture, sneaking, combat).
 *
 * @param array<string, mixed> $state
 */
function synthDescribeLiveActorActivity(array $state, bool $secondPerson = true, bool $hidePlayer = false): string
{
    $parts = [];
    $lifeState = strtolower(trim((string) ($state['life_state'] ?? '')));
    $alive = ($state['alive'] ?? true) !== false;
    $conversationHeld = ($state['conversation_held'] ?? false) === true;
    $waitHeld = ($state['wait_held'] ?? false) === true;

    if (!$alive || $lifeState === 'dead' || $lifeState === 'dying') {
        $parts[] = $secondPerson ? 'You are dead.' : 'dead';
    } elseif ($lifeState === 'unconscious' || ($state['unconscious'] ?? false) === true) {
        $parts[] = $secondPerson ? 'You are unconscious.' : 'unconscious';
    } elseif ($lifeState === 'bleedout' || $lifeState === 'essential_down' || ($state['bleeding_out'] ?? false) === true) {
        $parts[] = $secondPerson ? 'You are down on the ground, badly hurt.' : 'down on the ground, badly hurt';
    } elseif (($lifeState === 'restrained' || ($state['restrained'] ?? false) === true) && !$conversationHeld && !$waitHeld) {
        $parts[] = $secondPerson ? 'You are restrained and cannot move freely.' : 'restrained';
    }

    $furniture = synthCleanSceneObservationName($state['furniture'] ?? ($state['furniture_name'] ?? null), 80);
    $posture = strtolower(trim((string) ($state['posture'] ?? '')));
    if ($posture === 'sleeping') {
        if ($secondPerson) {
            $parts[] = $furniture === '' ? 'You are asleep.' : "You are asleep ({$furniture}).";
        } else {
            $parts[] = $furniture === '' ? 'asleep' : "asleep ({$furniture})";
        }
    } elseif ($posture === 'sitting') {
        if ($secondPerson) {
            $parts[] = $furniture === '' ? 'You are sitting.' : "You are sitting ({$furniture}).";
        } else {
            $parts[] = $furniture === '' ? 'sitting' : "sitting ({$furniture})";
        }
    } elseif ($furniture !== '') {
        $parts[] = $secondPerson ? "You are using this: {$furniture}." : "using {$furniture}";
    }

    if (($state['in_power_armor'] ?? false) === true) {
        $parts[] = $secondPerson ? 'You are wearing Power Armor.' : 'in Power Armor';
    }
    if (($state['sneaking'] ?? false) === true) {
        $parts[] = $secondPerson ? 'You are sneaking.' : 'sneaking';
    }
    $combatTargetName = '';
    if (is_array($state['combat_target'] ?? null) && ($state['combat_target']['observation'] ?? '') === 'identified') {
        $combatTargetName = synthCleanSceneObservationName(
            $state['combat_target']['actor']['display_name'] ?? ($state['combat_target']['display_name'] ?? null),
            80
        );
    } elseif (is_string($state['combat_target'] ?? null)) {
        $combatTargetName = synthCleanSceneObservationName($state['combat_target'], 80);
    }
    if (($state['in_combat'] ?? false) === true) {
        if ($secondPerson) {
            $parts[] = $combatTargetName === '' ? 'You are in combat.' : "You are in combat with {$combatTargetName}.";
        } else {
            $parts[] = $combatTargetName === '' ? 'in combat' : "in combat with {$combatTargetName}";
        }
    } elseif (($state['hostile_to_player'] ?? false) === true && !$secondPerson && !$hidePlayer) {
        $parts[] = 'hostile to the player';
    }
    if (($state['weapon_drawn'] ?? false) === true) {
        $parts[] = $secondPerson ? 'Your weapon is drawn and ready.' : 'weapon drawn';
    }
    if (($state['sprinting'] ?? false) === true) {
        $parts[] = $secondPerson ? 'You are sprinting.' : 'sprinting';
    }
    if (($state['in_scene'] ?? false) === true || ($state['busy'] ?? false) === true) {
        $parts[] = $secondPerson ? 'You are in the middle of a staged scene with others.' : 'busy in a scene';
    }

    return $secondPerson ? implode(' ', $parts) : implode(', ', $parts);
}

/**
 * Qualitative condition lines from a live v2 actor_state (health/AP availability + actor_condition),
 * mirroring synthBuildCurrentConditionLinesFromMetadata() for native v2 turns.
 *
 * @param array<string, mixed> $state
 * @return list<string>
 */
function synthDescribeLiveActorCondition(array $state): array
{
    $lines = [];
    if (($state['health_percent_available'] ?? false) === true && is_numeric($state['health_percent'] ?? null)) {
        $health = synthDescribeConditionStat('health', (float) $state['health_percent'], 100.0);
        if ($health !== 'Unknown') {
            $lines[] = "- Health: {$health}";
        }
    }
    if (($state['action_points_percent_available'] ?? false) === true && is_numeric($state['action_points_percent'] ?? null)) {
        $ap = synthDescribeConditionStat('action_points', (float) $state['action_points_percent'], 100.0);
        if ($ap !== 'Unknown') {
            $lines[] = "- Action Points: {$ap}";
        }
    }
    $condition = is_array($state['actor_condition'] ?? null) ? $state['actor_condition'] : null;
    if ($condition !== null && ($condition['observation'] ?? '') === 'observed') {
        $rad = $condition['radiation_percent'] ?? null;
        if (is_numeric($rad) && (float) $rad >= 10.0) {
            $lines[] = '- Radiation: ' . (int) round((float) $rad) . '% irradiated';
        }
        $crippled = array_values(array_filter(
            is_array($condition['crippled_limbs'] ?? null) ? $condition['crippled_limbs'] : [],
            static fn ($limb): bool => is_string($limb) && trim($limb) !== ''
        ));
        if ($crippled !== []) {
            $labels = array_map(static fn (string $limb): string => str_replace('_', ' ', strtolower(trim($limb))), array_slice($crippled, 0, 6));
            $lines[] = '- Crippled limbs: ' . implode(', ', $labels);
        }
        $addictions = [];
        foreach (array_slice(is_array($condition['addictions'] ?? null) ? $condition['addictions'] : [], 0, 4) as $entry) {
            $name = synthCleanSceneObservationName(is_array($entry) ? ($entry['display_name'] ?? ($entry['name'] ?? null)) : $entry, 60);
            if ($name !== '') {
                $addictions[] = $name;
            }
        }
        if ($addictions !== []) {
            $lines[] = '- Addictions: ' . implode(', ', $addictions);
        }
    }

    return array_slice($lines, 0, 6);
}

/**
 * Builds compact, zero-jitter live scene observation blocks from v2 actor_states:
 * - speaker_activity: CHIM 4-style second-person physical activity sentences for the speaker's <activity> block
 * - speaker_condition: qualitative condition lines for the speaker's <condition> block
 * - scene_observation: <scene_observation> block with live player state + notable nearby actor marks (capped at 1200 chars)
 *
 * @param list<array<string, mixed>> $actorStates
 * @param array<string, mixed> $playerIdentity
 * @param array<string, mixed> $targetIdentity
 * @return array{speaker_activity: string, speaker_condition: list<string>, scene_observation: string}
 */
function synthBuildLiveSceneObservation(
    array $actorStates,
    array $playerIdentity,
    array $targetIdentity,
    bool $spectating = false,
    bool $isNarrator = false
): array {
    $empty = ['speaker_activity' => '', 'speaker_condition' => [], 'scene_observation' => ''];
    if ($actorStates === []) {
        return $empty;
    }

    $speakerActivity = '';
    $speakerCondition = [];
    $speakerState = !$isNarrator ? synthMatchActorState($actorStates, $targetIdentity) : null;
    if ($speakerState !== null) {
        $speakerActivity = synthDescribeLiveActorActivity($speakerState, true);
        $speakerCondition = synthDescribeLiveActorCondition($speakerState);
    }

    $sceneLines = [];
    if (!$spectating) {
        $playerState = synthMatchActorState($actorStates, $playerIdentity);
        if ($playerState !== null) {
            $playerName = synthCleanSceneObservationName(
                $playerIdentity['display_name'] ?? ($playerState['actor']['display_name'] ?? 'The player'),
                80
            );
            if ($playerName === '') {
                $playerName = 'The player';
            }
            $sex = strtolower(trim((string) ($playerState['sex'] ?? '')));
            $race = synthCleanSceneObservationName($playerState['race'] ?? null, 40);
            $identityBits = trim((in_array($sex, ['male', 'female'], true) ? $sex : '') . ' ' . $race);
            $playerActivity = synthDescribeLiveActorActivity($playerState, false);
            $playerCues = [];
            if ($playerActivity !== '') {
                $playerCues[] = $playerActivity;
            }
            if (($playerState['health_percent_available'] ?? false) === true && is_numeric($playerState['health_percent'] ?? null)) {
                $hp = (float) $playerState['health_percent'];
                if ($hp < 75.0) {
                    $playerCues[] = strtolower(synthDescribeConditionStat('health', $hp, 100.0));
                }
            }
            $pCond = is_array($playerState['actor_condition'] ?? null) ? $playerState['actor_condition'] : null;
            if ($pCond !== null && ($pCond['observation'] ?? '') === 'observed') {
                if (is_numeric($pCond['radiation_percent'] ?? null) && (float) $pCond['radiation_percent'] >= 20.0) {
                    $playerCues[] = (int) round((float) $pCond['radiation_percent']) . '% irradiated';
                }
                $pCrippled = array_values(array_filter(
                    is_array($pCond['crippled_limbs'] ?? null) ? $pCond['crippled_limbs'] : [],
                    static fn ($limb): bool => is_string($limb) && trim($limb) !== ''
                ));
                if ($pCrippled !== []) {
                    $playerCues[] = 'crippled ' . implode(', ', array_map(
                        static fn (string $limb): string => str_replace('_', ' ', strtolower(trim($limb))),
                        array_slice($pCrippled, 0, 3)
                    ));
                }
            }
            if ($identityBits !== '' || $playerCues !== []) {
                $line = '- ' . $playerName . ($identityBits !== '' ? " ({$identityBits})" : '');
                if ($playerCues !== []) {
                    $line .= ': ' . implode('; ', $playerCues);
                }
                $sceneLines[] = $line;
            }
        }
    }

    $playerForm = strtoupper(trim((string) ($playerIdentity['form_id'] ?? '0x00000014')));
    $targetForm = strtoupper(trim((string) ($targetIdentity['form_id'] ?? '')));
    $targetPlugin = strtolower(trim((string) ($targetIdentity['origin_plugin'] ?? '')));
    $nearbyAdded = 0;
    foreach (array_slice($actorStates, 0, 16) as $state) {
        if ($nearbyAdded >= 8 || !is_array($state) || !is_array($state['actor'] ?? null)) {
            continue;
        }
        $actor = $state['actor'];
        $form = strtoupper(trim((string) ($actor['form_id'] ?? '')));
        $plugin = strtolower(trim((string) ($actor['origin_plugin'] ?? '')));
        if ($form === '' || $form === '0X00000014' || $form === $playerForm) {
            continue;
        }
        if (!$isNarrator && $targetForm !== '' && $form === $targetForm && ($targetPlugin === '' || $plugin === $targetPlugin)) {
            continue;
        }
        $marks = synthDescribeLiveActorActivity($state, false, $spectating);
        if ($marks === '') {
            continue;
        }
        $name = synthCleanSceneObservationName($actor['display_name'] ?? null, 80);
        if ($name === '') {
            continue;
        }
        $sceneLines[] = "- {$name}: {$marks}";
        $nearbyAdded++;
    }

    $sceneObservation = '';
    if ($sceneLines !== []) {
        $body = htmlspecialchars(implode("\n", $sceneLines), ENT_QUOTES | ENT_XML1, 'UTF-8');
        if (mb_strlen($body, 'UTF-8') > 1200) {
            $body = rtrim(mb_substr($body, 0, 1199, 'UTF-8')) . '…';
        }
        $sceneObservation = "<scene_observation>\n" . $body . "\n</scene_observation>";
    }

    return [
        'speaker_activity' => $speakerActivity,
        'speaker_condition' => $speakerCondition,
        'scene_observation' => $sceneObservation,
    ];
}

function synthBuildCurrentConditionLinesFromMetadata($stats, array $metadata = [])
{
    $lines = [];

    if (is_array($stats) && !empty($stats)) {
        $health = synthDescribeConditionStat(
            'health',
            (float)($stats['health'] ?? 0),
            (float)($stats['health_max'] ?? 0)
        );
        $actionPoints = synthDescribeConditionStat(
            'action_points',
            (float)($stats['action_points'] ?? 0),
            (float)($stats['action_points_max'] ?? 0)
        );

        if ($health !== 'Unknown') {
            $lines[] = "- Health: {$health}";
        }
        if ($actionPoints !== 'Unknown') {
            $lines[] = "- Action Points: {$actionPoints}";
        }
    }

    $activityStatus = synthNormalizeActivityStatus($metadata);
    if (!empty($activityStatus['is_dead'])) {
        $lines[] = "- State: Dead";
    } elseif (!empty($activityStatus['is_unconscious'])) {
        $lines[] = "- State: Unconscious";
    } elseif (!empty($activityStatus['is_in_combat'])) {
        $lines[] = "- State: In combat";
    }
    if (!empty($activityStatus['is_weapon_drawn'])) {
        $lines[] = "- Weapon: Drawn";
    }

    return $lines;
}

function synthBuildCurrentConditionBlockFromMetadata($stats, array $metadata = [])
{
    $lines = synthBuildCurrentConditionLinesFromMetadata($stats, $metadata);
    if (empty($lines)) {
        return '';
    }

    return "<condition>\n#Condition\n" . implode("\n", $lines) . "\n</condition>";
}

function synthPromptContextSectionEnabled(string $bucket, string $id): bool
{
    if (function_exists('synthPromptContextOptionEnabled')) {
        return synthPromptContextOptionEnabled($bucket, $id);
    }
    return true;
}

function synthFO4EquipmentSlotLabel(string $slot): string
{
    $labels = [
        'face' => 'Face',
        'head' => 'Head',
        'hair' => 'Head',
        'body' => 'Body',
        'upper_body' => 'Body',
        'left_hand' => 'Left Hand',
        'right_hand' => 'Right Hand',
        'weapon' => 'Weapon',
        'pip_boy' => 'Pip-Boy',
        'backpack' => 'Backpack',
        'necklace' => 'Necklace',
        'headband' => 'Headband',
        'hat' => 'Hat',
        'eyeglasses' => 'Eyeglasses',
        'nosering' => 'Nose Ring',
        'earrings' => 'Earrings',
        'mask' => 'Mask',
        'choker' => 'Choker',
        'mouth_object' => 'Mouth Object',
        'body_addon_1' => 'Body Addon 1',
        'body_addon_2' => 'Body Addon 2',
        'body_addon_3' => 'Body Addon 3',
        'upper_body_addon' => 'Upper Body Addon',
        'lower_body_addon' => 'Lower Body Addon',
    ];

    return $labels[$slot] ?? ucwords(str_replace('_', ' ', $slot));
}

function synthNormalizeFO4EquipmentSlots(array $equipment): array
{
    $hasOldHairSlot = array_key_exists('hair', $equipment);
    $hasOldBodySlot = array_key_exists('upper_body', $equipment);
    $looksLikeOldFO4SlotNames = $hasOldHairSlot || $hasOldBodySlot;

    if ($looksLikeOldFO4SlotNames && !array_key_exists('face', $equipment) && array_key_exists('head', $equipment)) {
        $equipment['face'] = $equipment['head'];
        unset($equipment['head']);
    }

    if (!array_key_exists('head', $equipment) && $hasOldHairSlot) {
        $equipment['head'] = $equipment['hair'];
        unset($equipment['hair']);
    }

    if (!array_key_exists('body', $equipment) && $hasOldBodySlot) {
        $equipment['body'] = $equipment['upper_body'];
        unset($equipment['upper_body']);
    }

    return $equipment;
}

function synthFormatEquipmentCondition($condition): string
{
    if ($condition === null || $condition === '' || !is_numeric($condition)) {
        return '';
    }

    $value = (float)$condition;
    if ($value < 0) {
        return '';
    }
    if ($value <= 1.0) {
        return 'condition ' . (int)round($value * 100.0) . '%';
    }

    return 'condition ' . (int)round($value);
}

function synthBuildEquipmentLinesFromMetadata(array $metadata, ?callable $getItemDescription = null): array
{
    $equipment = [];
    if (isset($metadata['equipment_structured']) && is_array($metadata['equipment_structured'])) {
        $equipment = $metadata['equipment_structured'];
    } elseif (isset($metadata['equipment']) && is_array($metadata['equipment'])) {
        foreach ($metadata['equipment'] as $slot => $value) {
            $slot = (string)$slot;
            if (str_ends_with($slot, '_baseid') || str_ends_with($slot, '_slot') || str_ends_with($slot, '_condition')) {
                continue;
            }

            $equipment[$slot] = is_array($value)
                ? $value
                : [
                    'name' => (string)$value,
                    'baseid' => (string)($metadata['equipment'][$slot . '_baseid'] ?? ''),
                    'slot' => $metadata['equipment'][$slot . '_slot'] ?? null,
                    'condition' => $metadata['equipment'][$slot . '_condition'] ?? null,
                ];
        }
    }

    if (empty($equipment)) {
        return [];
    }
    $equipment = synthNormalizeFO4EquipmentSlots($equipment);

    $lines = [];
    $describedBaseids = [];
    foreach ($equipment as $slot => $item) {
        if (!is_array($item)) {
            continue;
        }

        $name = trim((string)($item['name'] ?? ''));
        if ($name === '' || $name === '<Missing Name>' || $name === '<no name>' || isItemBlacklisted($name)) {
            continue;
        }

        $baseid = trim((string)($item['baseid'] ?? ''));
        $detailParts = [];
        $conditionText = synthFormatEquipmentCondition($item['condition'] ?? null);
        if ($conditionText !== '') {
            $detailParts[] = $conditionText;
        }

        if ($getItemDescription !== null && $baseid !== '' && !in_array($baseid, $describedBaseids, true)) {
            $description = $getItemDescription($name, $baseid);
            if (is_string($description) && $description !== '') {
                $detailParts[] = (string)$description;
                $describedBaseids[] = $baseid;
            }
        }

        $line = '- ' . synthFO4EquipmentSlotLabel((string)$slot) . ": {$name}";
        if (!empty($detailParts)) {
            $line .= ' (' . implode('; ', $detailParts) . ')';
        }
        $lines[] = $line;
    }

    return $lines;
}

function synthBuildEquipmentBlockFromMetadata(array $metadata, ?callable $getItemDescription = null, string $actorName = ''): string
{
    $lines = synthBuildEquipmentLinesFromMetadata($metadata, $getItemDescription);
    if (empty($lines)) {
        return '';
    }

    $heading = trim($actorName) !== ''
        ? "#{$actorName}'s Current Equipment"
        : '#Current Equipment';

    return "\n<equipment>\n{$heading}\nCurrently wearing/wielding:\n" . implode("\n", $lines) . "\n</equipment>";
}

function synthBuildNpcInspectSummary(string $npcName)
{
    $npcName = trim($npcName);
    if ($npcName === '') {
        return '';
    }

    $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
    $currentNpcData = $npcMaster->getByName($npcName);
    if (!is_array($currentNpcData) || empty($currentNpcData)) {
        return '';
    }

    $metaData = $npcMaster->getMetaData($currentNpcData);
    if (!is_array($metaData)) {
        $metaData = [];
    }

    $sections = [];

    $conditionBlock = synthBuildCurrentConditionBlockFromMetadata($metaData['stats'] ?? null, $metaData);
    if ($conditionBlock !== '') {
        $sections[] = $conditionBlock;
    }

    $activityStatus = synthNormalizeActivityStatus($metaData);
    if (!empty($activityStatus['summary'])) {
        $sections[] = "<activity>\n#Activity\n" . ucfirst($activityStatus['summary']) . ".\n</activity>";
    }

    return implode("\n", $sections);
}

// Adapt the request-owned journal to legacy format without reading another session's mutable quest projection.
function synthSnapshotQuestRows(array $snapshot): array
{
    $rows = [];
    foreach (array_slice($snapshot['active_quests'] ?? [], 0, 16) as $quest) {
        $objectives = array_values(array_filter($quest['objectives'] ?? [],
            static fn($value): bool => is_string($value) && trim($value) !== ''));
        $briefing = $objectives !== [] ? implode('; ', array_slice($objectives, 0, 8))
            : 'Stage '.intval($quest['current_stage'] ?? 0).'; '.match ($quest['objectives_observation'] ?? '') {
                'unavailable' => 'active objective observation unavailable',
                'partial' => 'observed active objectives (partial) '.intval($quest['active_objectives'] ?? 0),
                default => 'active objective count '.intval($quest['active_objectives'] ?? 0),
            };
        $tracking = $quest['tracked'] ?? null;
        $briefing .= $tracking === true ? ' [Tracked by player]' :
            ($tracking === false ? ' [Not tracked by player]' : ' [Quest tracking unavailable]');
        $rows[] = ['id_quest' => $quest['form_id'], 'name' => $quest['display_name'],
            'briefing' => $briefing, 'description' => $briefing, 'notes' => '', 'status' => 'active'];
    }
    return $rows;
}

function DataQuestJournal($quest)
{
    $db = \Synth\Bootstrap::db();
    $event=\Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($event['protocol_version'] ?? 1)===2) {
        require_once dirname(__DIR__, 3).'/managers/QuestManager/Native/quest_knowledge.php';
        $context=synth_protocol_current_context($db,$event);
        $view=synthQuestKnowledgeView($db,$event,$context ?? [],null,
            synth_protocol_quest_response_is_narrator($db,$event));
        // The same bounded, attributed view is used by the tool and by ordinary dialogue.
        return json_encode(['quest_knowledge'=>synthQuestKnowledgePrompt($view)],
            JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
    $snapshot = synth_protocol_prompt_snapshot($db);
    if (empty($quest)||($quest=="None")||true) {

        $results = $snapshot !== null ? synthSnapshotQuestRows($snapshot)
            : \Synth\Core\DbManager\Dao\QuestDao::current($db)->allQuestsSelectedFirst();
        $finalRow = [];
        foreach ($results as $row) {
            if (isset($finalRow[$row["id_quest"]])) {
                continue;
            } else {
                $finalRow[$row["id_quest"]] = ["name"=>$row["name"],"briefing"=>$row["briefing"],"personal notes"=>$row["notes"],"status"=>$row["status"]];
            }
        }

        if (sizeof($finalRow) == 0) {
            $data[] = $snapshot !== null && !array_key_exists('active_quests', $snapshot)
                ? 'Quest journal observation unavailable.' : 'no active quests';
        } else {
            $data = array_values($finalRow);
        }

        $extraData = DataGetCurrentTask();

        $data[] = ["side note" => "$extraData"];

        return json_encode($data);

    } else {
        $lastDialogFull = array();
        $results = \Synth\Core\DbManager\Dao\QuestDao::current($db)->findByIdOrName((string)$quest);
        $lastOne = -1;
        $data = array();
        if (!$results) {
            $data["error"] = "quest not found, make sure you use id_quest";
            return json_encode($data);

        }
        foreach ($results as $row) {
            $lastOne++;
            $data[] = $row;
        }
        if ($lastOne >= 0) {
            $data[$lastOne]["stage_completed"] = "no";
        }

        if (sizeof($data) == 0) {
            $data["error"] = "quest not found, make sure you use id_quest";

        }

        return json_encode($data);

    }
}
