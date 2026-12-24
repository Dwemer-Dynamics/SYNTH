<?php

use Synth\Managers\Diary\DiaryConnector;
use Synth\Managers\Diary\DiaryConsent;

require_once dirname(__DIR__, 3).'/lib' . '/../lib/autoload.php';
require_once __DIR__.'/synth_profile_jobs.php';
require_once dirname(__DIR__, 3).'/managers/MemoryManager/Native/synth_diary_scope.php';
// Function to process diary entries for all nearby NPCs (triggered by C++ with 400 unit range)
function processNearbyDiary($gameRequest, $eventType) {
    $db = \Synth\Bootstrap::db();
    
    // Note: The C++ code handles the 400 unit range filtering and sends individual diary requests
    // This function processes the diary_nearby event type but won't actually be called for bulk processing
    // Individual diary requests will come through the normal diary handler
    
    Logger::info("DIARY_NEARBY: diary_nearby event received - C++ will handle individual NPCs within 400 units");
    
    // Just log that the nearby diary was triggered
    synth_buffer_command_response_line(
        "The Narrator",
        "DebugNotification",
        ["message" => "Checking for nearby NPCs within 400 units..."]
    );
}

// Function to generate diary entry for a nearby NPC (similar to followers but for any NPC)
function generateNearbyDiary($npcName, $gameRequest, $eventType) {
    $db = \Synth\Bootstrap::db();
    if (synth_diary_requires_owned_context()) {
        Logger::warn('Native diary requires an owned generation pipeline; legacy nearby writer refused.');
        return false;
    }
    // This legacy driver has no grantable destination. Only an explicit manual request may use it.
    if (!in_array($eventType, ['manual_nearby', 'manual', 'diary'], true)) return false;

    $defaultDiaryConnector = function_exists('synthResolveDiaryConnectorName') ? synthResolveDiaryConnectorName() : null;
    if ($defaultDiaryConnector === null) {
        Logger::info("DIARY_NEARBY: No diary connector configured for $npcName");
        return false;
    }
    
    // Temporarily switch context to this NPC
    $originalSYNTHName = \Synth\Bootstrap::config("SYNTH_NAME");
    \Synth\Bootstrap::set('SYNTH_NAME', $npcName);
    
    try {
        $NPC_CONF = [
            "SYNTH_NAME" => $npcName,
            "PLAYER_NAME" => \Synth\Bootstrap::config("PLAYER_NAME"),
            "SYNTH_PERS" => "An NPC in the world of Fallout.",
            "PROMPT_HEAD" => \Synth\Bootstrap::has('PROMPT_HEAD') ? \Synth\Bootstrap::config("PROMPT_HEAD") : "You are an NPC in the world of Fallout.",
            "COMMAND_PROMPT" => \Synth\Bootstrap::has('COMMAND_PROMPT') ? \Synth\Bootstrap::config("COMMAND_PROMPT") : "",
            "CONTEXT_HISTORY" => \Synth\Bootstrap::has('CONTEXT_HISTORY') ? \Synth\Bootstrap::config("CONTEXT_HISTORY") : 25,
            "CONTEXT_HISTORY_DIARY" => \Synth\Bootstrap::has('CONTEXT_HISTORY_DIARY') ? \Synth\Bootstrap::config("CONTEXT_HISTORY_DIARY") : 0,
            "CONNECTORS_DIARY" => $defaultDiaryConnector
        ];

        if ($npcName === "The Narrator") {
            $narrator = new \Synth\Core\DbManager\Settings\Narrator();
            $profileData = $narrator->getNarratorData();
        } else {
            $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
            $profileData = $npcMaster->getByName($npcName);
        }

        if (is_array($profileData) && !empty($profileData)) {
            $NPC_CONF["SYNTH_PERS"] = $profileData["core"] ?? $profileData["npc_static_bio"] ?? $NPC_CONF["SYNTH_PERS"];
            $NPC_CONF["PROMPT_HEAD"] = $profileData["prompt_head"] ?? $NPC_CONF["PROMPT_HEAD"];
            $NPC_CONF["SYNTH_BACKGROUND"] = $profileData["npc_static_bio"] ?? "";
            $NPC_CONF["SYNTH_PERSONALITY"] = $profileData["personality"] ?? "";
            $NPC_CONF["SYNTH_APPEARANCE"] = $profileData["appearance"] ?? "";
            $NPC_CONF["SYNTH_OCCUPATION"] = $profileData["occupation"] ?? "";
            $NPC_CONF["SYNTH_SKILLS"] = $profileData["skills"] ?? "";
            $NPC_CONF["SYNTH_SPEECHSTYLE"] = $profileData["speechstyle"] ?? "";
            $NPC_CONF["SYNTH_GOALS"] = $profileData["goals"] ?? "";
            Logger::info("DIARY_NEARBY: Loaded database profile for $npcName");
        } else {
            Logger::info("DIARY_NEARBY: Using default profile for $npcName");
        }

        $resolvedDiaryConnector = function_exists('synthResolveDiaryConnectorName')
            ? synthResolveDiaryConnectorName($NPC_CONF["CONNECTORS_DIARY"] ?? $defaultDiaryConnector)
            : $defaultDiaryConnector;
        if ($resolvedDiaryConnector === null) {
            Logger::warn("DIARY_NEARBY: Unable to resolve diary connector for $npcName");
            return false;
        }
        $NPC_CONF["CONNECTORS_DIARY"] = $resolvedDiaryConnector;

        // Always enforce PLAYER_NAME from database-synced global, overriding any stale value in profiles
        // Ensures all '#PLAYER_NAME#' replacements resolve to current in-game name
        $NPC_CONF["PLAYER_NAME"] = \Synth\Bootstrap::config("PLAYER_NAME");
        
        // Use centralized function from data_functions.php
        $dynamicBio = buildDynamicBiography($NPC_CONF);
        
        $head = [
            ["role" => "system", "content" => strtr(
                $NPC_CONF["PROMPT_HEAD"] . "\n" . $NPC_CONF["SYNTH_PERS"] . $dynamicBio . "\n" . $NPC_CONF["COMMAND_PROMPT"],
                ["#PLAYER_NAME#" => $NPC_CONF["PLAYER_NAME"]]
            )]
        ];
        
        // Use diary-specific context history if this is a diary request and CONTEXT_HISTORY_DIARY is set
        if (isset($NPC_CONF["CONTEXT_HISTORY_DIARY"]) && $NPC_CONF["CONTEXT_HISTORY_DIARY"] > 0) {
            $lastNDataForContext = $NPC_CONF["CONTEXT_HISTORY_DIARY"] + 0;
        } else {
            $lastNDataForContext = (isset($NPC_CONF["CONTEXT_HISTORY"])) ? ($NPC_CONF["CONTEXT_HISTORY"] + 0) : 25;
        }

        $sqlfilter = " and type<>'prechat'";
        $contextDataHistoric = DataLastDataExpandedFor("{$NPC_CONF["SYNTH_NAME"]}", $lastNDataForContext * -1, $sqlfilter);
        $historyData = "";
        foreach ($contextDataHistoric as $element) {
            $historyData .= trim("{$element["content"]}") . PHP_EOL . PHP_EOL;
        }

        // Build user prompt for diary generation (like regular diary)
        $prompt = [];
        if (!empty($contextDataHistoric)) {
            $prompt[] = ["role" => "user", "content" => "Recent context: " . $historyData];
        }

        $diaryPrompt = strtr(\Synth\Bootstrap::config("DIARY_PROMPT"), ['#SYNTH_NAME#'=>$npcName,'#PLAYER_NAME#'=>$NPC_CONF["PLAYER_NAME"]]);
        $prompt[] = ["role" => "user", "content" => $diaryPrompt];

        $contextData = array_merge($head, $prompt);
        
        // Generate diary entry using LLM
        require_once(dirname(__DIR__, 3).'/lib' . '/../drivers/llm/LlmWrapper.php');
        $connectionHandler = \Synth\Drivers\Llm\LlmWrapper::legacyConnector($resolvedDiaryConnector);
        // Prefer connector's configured max_tokens; fallback to memory max token config; then a sane default
        $maxTokens = null;
        if (isset(\Synth\Bootstrap::config('CONNECTOR')[$resolvedDiaryConnector]["max_tokens"]) && \Synth\Bootstrap::config("CONNECTOR")[$resolvedDiaryConnector]["max_tokens"] !== '') {
            $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$resolvedDiaryConnector]["max_tokens"];
        } elseif (isset(\Synth\Bootstrap::config('CONNECTOR')[$resolvedDiaryConnector]["MAX_TOKENS_MEMORY"])) {
            $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$resolvedDiaryConnector]["MAX_TOKENS_MEMORY"];
        } else {
            $maxTokens = 2048;
        }

        $hadRequest = \Synth\Bootstrap::exists('gameRequest');
        $originalGameRequest = \Synth\Bootstrap::gameRequest();
        try {
            \Synth\Bootstrap::set('gameRequest', [0 => "diary", 1 => time(), 2 => $gameRequest[2], 3 => "Auto diary for " . $npcName]);
            $buffer = (string) $connectionHandler->fast_request($contextData, ["MAX_TOKENS" => $maxTokens], "diary");
        } finally {
            if ($hadRequest) \Synth\Bootstrap::set('gameRequest', $originalGameRequest);
            else \Synth\Bootstrap::forget('gameRequest');
        }
        
        if (!empty(trim($buffer))) {
            // Save diary entry to database
            $topic = DataLastKnowDate();
            $location = DataLastKnownLocation();
            $momentum=time();
            \Synth\Core\DbManager\Dao\MemoryDao::current($db)->insertDiaryEntry(array(
                    'source_type' => 'diary',
                    'ts' => $gameRequest[1],
                    'gamets' => $gameRequest[2],
                    'gamets_truncated' => $gameRequest[2],
                    'topic' => $topic . " (Nearby diary: $eventType)",
                    'summary' => trim($buffer),
                    'tags' => "Nearby-diary,$eventType",
                    'companions' => $npcName,
                    'location' => $location,
                    'sess' => $momentum,
                    'localts' => time()
                )
            );
            
            // Log memory
            if (function_exists('logMemory')) {
                logMemory($npcName, $npcName, trim($buffer), $momentum, $gameRequest[2], 'nearby_diary', $gameRequest[1]);
            }
            
            return true;
        }
        
    } catch (Exception $e) {
        Logger::error("DIARY_NEARBY: Error generating diary for $npcName: " . $e->getMessage());
    } finally {
        // Restore original context
        \Synth\Bootstrap::set('SYNTH_NAME', $originalSYNTHName);
    }
    
    return false;
}

// Function to process AUTO_DIARY for nearby NPCs with auto_diary_enabled
function synthAutoDiaryNormalizeAudienceName($rawName): string
{
    $name = trim((string)$rawName, " \t\n\r\0\x0B|");
    if ($name === '' || strcasecmp($name, '<no name>') === 0) {
        return '';
    }

    if (preg_match('/\s*\((dead|disabled|unavailable|invalid_actor|invalid_position|different_interior_cells|interior_exterior_boundary)\)\s*$/i', $name)) {
        return '';
    }

    if (function_exists('synthDataStripActorStateSuffix')) {
        $name = synthDataStripActorStateSuffix($name);
    } else {
        $name = preg_replace('/\s*\((?:busy|hostile|in combat|far away|too far away|too_far|too_quiet|closed_door|navmesh_no_path|path_unavailable|restrained|audible|checking(?: hearing|: [^)]+)?|can hear you(?:, muffled|: [^)]+)?)\)\s*$/i', '', $name);
    }

    return trim((string)$name);
}

function synthAutoDiaryAudienceNames(array $gameRequest, bool $partyOnly = false): array
{
    $snapshot = [];
    if (!empty($gameRequest[4])) {
        $decoded = json_decode((string)$gameRequest[4], true);
        if (is_array($decoded)) {
            $snapshot = $decoded;
        }
    }

    $rawNames = [];
    $appendNames = static function ($value) use (&$rawNames): void {
        if (is_string($value)) {
            foreach (preg_split('/[|,]/', $value) ?: [] as $name) {
                $rawNames[] = $name;
            }
            return;
        }
        if (is_array($value)) {
            foreach ($value as $entry) {
                if (is_array($entry)) {
                    if (array_key_exists('eligible', $entry) && !filter_var($entry['eligible'], FILTER_VALIDATE_BOOLEAN)) {
                        continue;
                    }
                    $rawNames[] = $entry['name'] ?? '';
                } else {
                    $rawNames[] = $entry;
                }
            }
        }
    };

    $appendNames($snapshot['people'] ?? null);
    $appendNames($snapshot['companions'] ?? null);
    $appendNames($snapshot['actors'] ?? null);

    $source = 'event_snapshot';
    if ($partyOnly) {
        // Intersect the nearby audience with this event's party. A stale cached roster cannot authorize a wait.
        $source = 'event_party';
        $partyNames = [];
        $hasRoster = array_key_exists('party_members', $snapshot);
        $members = $hasRoster ? $snapshot['party_members'] : ($snapshot['actors'] ?? []);
        foreach (is_array($members) ? $members : [] as $member) {
            if (!is_array($member) || !is_string($member['name'] ?? null)) continue;
            if (array_key_exists('eligible', $member) && !filter_var($member['eligible'], FILTER_VALIDATE_BOOLEAN)) continue;
            if ((!$hasRoster || array_key_exists('is_player_teammate', $member))
                && !in_array($member['is_player_teammate'] ?? null, [true, 1, '1'], true)) continue;
            $partyNames[trim($member['name'])] = true;
        }
    }

    $playerName = trim((string)(\Synth\Bootstrap::config('PLAYER_NAME') ?? ''));
    $names = [];
    $seen = [];
    foreach ($rawNames as $rawName) {
        if (!is_string($rawName)) continue;
        $name = synthAutoDiaryNormalizeAudienceName($rawName);
        if ($partyOnly && !isset($partyNames[$name])) continue;
        if ($name === '' || ($playerName !== '' && strcasecmp($name, $playerName) === 0)) {
            continue;
        }
        $key = strtolower($name);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $names[] = $name;
    }

    return ['names' => $names, 'source' => $source];
}

function buildPlayerDiaryPrompt(string $playerName): string
{
    $template = trim((string)(\Synth\Bootstrap::config("PLAYER_DIARY_PROMPT") ?? ''));
    if ($template === '') {
        $template = "Please write a short summary of #PLAYER_NAME#'s recent dialogues and events written above into #PLAYER_NAME#'s diary. WRITE AS IF YOU WERE #PLAYER_NAME#. Use first person and start the diary entry with the current date and time.";
    }

    return strtr($template, ['#PLAYER_NAME#' => $playerName]);
}

function getConfiguredPlayerDiaryName(\Synth\Core\DbManager\Settings\Player $player): string
{
    $playerName = trim((string)($player->get('player_name') ?? (\Synth\Bootstrap::config("PLAYER_NAME") ?? '')));
    if ($playerName === '') {
        $playerName = 'Player';
    }

    return $playerName;
}

function isPlayerDiaryEnabled(): bool
{
    if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
        }

    try {
        $player = new \Synth\Core\DbManager\Settings\Player();
        return $player->getBool('diary_enabled', false);
    } catch (Throwable $e) {
        Logger::error("PLAYER_DIARY: Failed to read player diary setting: " . $e->getMessage());
        return false;
    }
}

function isPlayerAutoDiaryEnabled(): bool
{
    if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
        }

    try {
        $player = new \Synth\Core\DbManager\Settings\Player();
        return $player->getBool('auto_diary_enabled', false);
    } catch (Throwable $e) {
        Logger::error("PLAYER_DIARY: Failed to read player auto diary setting: " . $e->getMessage());
        return false;
    }
}

function isPlayerAutoDiaryWaitEnabled(): bool
{
    if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
        }

    try {
        $player = new \Synth\Core\DbManager\Settings\Player();
        return $player->getBool('auto_diary_wait_enabled', false);
    } catch (Throwable $e) {
        Logger::error("PLAYER_DIARY: Failed to read player auto diary wait setting: " . $e->getMessage());
        return false;
    }
}

function generatePlayerDiary($gameRequest, $eventType)
{
    $db = \Synth\Bootstrap::db();
    if (synth_diary_requires_owned_context()) {
        Logger::warn('Native diary requires an owned generation pipeline; legacy player writer refused.');
        return false;
    }

    if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
        }
    if (!class_exists(\Synth\Core\DbManager\Connectors\LLMConnector::class)) {
        }

    $player = new \Synth\Core\DbManager\Settings\Player();
    $playerName = getConfiguredPlayerDiaryName($player);
    $allPlayerData = $player->getAll();

    $playerAppearance = trim((string)($allPlayerData['appearance'] ?? ''));
    $playerBackground = trim((string)($allPlayerData['background'] ?? ''));
    if ($playerBackground === '') {
        $playerBackground = trim((string)($allPlayerData['bio'] ?? ''));
    }
    $playerSpeechStyle = trim((string)($allPlayerData['speech_style'] ?? ''));

    $playerAppearance = strtr($playerAppearance, ['#PLAYER_NAME#' => $playerName]);
    $playerBackground = strtr($playerBackground, ['#PLAYER_NAME#' => $playerName]);
    $playerSpeechStyle = strtr($playerSpeechStyle, ['#PLAYER_NAME#' => $playerName]);

    $systemParts = [
        "You are writing {$playerName}'s private diary in the world of Fallout.",
        "Write in first person as {$playerName}.",
        "Do not write as The Narrator or as any NPC companion.",
        "Ground the entry in the recent dialogue and events provided.",
        "Use the provided background and speech style details to keep the entry consistent with {$playerName}'s history and voice."
    ];

    $resolvedPromptHead = trim(strtr((string)(\Synth\Bootstrap::config("PROMPT_HEAD") ?? ''), [
        '#PLAYER_NAME#' => $playerName,
        '#SYNTH_NAME#' => $playerName
    ]));
    if ($resolvedPromptHead !== '') {
        $systemParts[] = $resolvedPromptHead;
    }

    $playerDetails = [];
    if ($playerAppearance !== '') {
        $playerDetails[] = "#Appearance\n{$playerAppearance}";
    }
    if ($playerBackground !== '') {
        $playerDetails[] = "#Background\n{$playerBackground}";
    }
    if ($playerSpeechStyle !== '') {
        $playerDetails[] = "#Speech Style\n{$playerSpeechStyle}";
    }
    if (!empty($playerDetails)) {
        $systemParts[] = "#Character Details\n" . implode("\n\n", $playerDetails);
    }

    $head[] = [
        'role' => 'system',
        'content' => implode("\n\n", $systemParts)
    ];

    if (\Synth\Bootstrap::has('CONTEXT_HISTORY_DIARY') && \Synth\Bootstrap::config("CONTEXT_HISTORY_DIARY") > 0) {
        $lastNDataForContext = \Synth\Bootstrap::config("CONTEXT_HISTORY_DIARY") + 0;
    } else {
        $lastNDataForContext = \Synth\Bootstrap::has('CONTEXT_HISTORY') ? (\Synth\Bootstrap::config("CONTEXT_HISTORY") + 0) : 25;
    }

    $sqlfilter = " and type<>'prechat' and type<>'itemfound' and type<>'infoaction' ";
    $contextDataHistoric = DataLastDataExpandedFor($playerName, $lastNDataForContext * -1, $sqlfilter);
    $historyData = "";
    foreach ($contextDataHistoric as $element) {
        $historyData .= trim((string)($element["content"] ?? '')) . PHP_EOL . PHP_EOL;
    }

    $prompt = [];
    if (!empty($contextDataHistoric)) {
        $prompt[] = ["role" => "user", "content" => "Recent context: " . $historyData];
    }

    $prompt[] = [
        "role" => "user",
        "content" => buildPlayerDiaryPrompt($playerName)
    ];

    $contextData = array_merge($head, $prompt);

    $originalGameRequest = \Synth\Bootstrap::gameRequest() ?? null;
    \Synth\Bootstrap::set('gameRequest', [0 => "diary_player", 1 => time(), 2 => $gameRequest[2], 3 => "Diary for " . $playerName]);

    $hadForce = \Synth\Bootstrap::exists('FORCE_MAX_TOKENS');
    $prevForce = $hadForce ? \Synth\Bootstrap::config('FORCE_MAX_TOKENS') : null;
    if ($hadForce) {
        \Synth\Bootstrap::forget('FORCE_MAX_TOKENS');
    }

    $buffer = "";

    try {
        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
        [$coreConnectorId, $source] = DiaryConnector::select('player', $allPlayerData, [], DiaryConnector::environment(\Synth\Bootstrap::snapshot()));
        $currentConnectorData = $coreConnectorId > 0 ? $connector->getById($coreConnectorId) : null;
        if (!$currentConnectorData && !DiaryConnector::allowsLegacy($source)) {
            Logger::warn('PLAYER_DIARY: Selected diary connector unavailable.');
            return false;
        }

        if (!empty($currentConnectorData)) {
            Logger::info("PLAYER_DIARY: Using core connector {$coreConnectorId} ({$currentConnectorData["driver"]}/{$currentConnectorData["model"]})");
            $connector->setOldGlobals($currentConnectorData);
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);
            \Synth\Bootstrap::unsetPath('SYNTH_CORE_CURRENT_CONNECTOR_DATA', ["stop"]);

            $maxTokens = null;
            if (isset($currentConnectorData["max_tokens"]) && $currentConnectorData["max_tokens"] !== null && $currentConnectorData["max_tokens"] !== '') {
                $maxTokens = (int)$currentConnectorData["max_tokens"];
            } elseif (isset(\Synth\Bootstrap::config('CONNECTOR')[$currentConnectorData["driver"]]["max_tokens"])) {
                $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$currentConnectorData["driver"]]["max_tokens"];
            } elseif (isset(\Synth\Bootstrap::config('CONNECTOR')[$currentConnectorData["driver"]]["MAX_TOKENS_MEMORY"])) {
                $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$currentConnectorData["driver"]]["MAX_TOKENS_MEMORY"];
            } else {
                $maxTokens = 2048;
            }

            $connectionHandler = $connector->getConnector($currentConnectorData);
            $buffer = (string)$connectionHandler->fast_request($contextData, ["MAX_TOKENS" => $maxTokens], "diary");
        } else {
            $diaryConnector = function_exists('synthResolveDiaryConnectorName') ? synthResolveDiaryConnectorName() : null;
            if ($diaryConnector === null) {
                Logger::warn("PLAYER_DIARY: No diary connector configured");
                return false;
            }

            Logger::warn("PLAYER_DIARY: Falling back to configured diary connector '{$diaryConnector}'");
            require_once(dirname(__DIR__, 3).'/lib' . '/../drivers/llm/LlmWrapper.php');

            $maxTokens = null;
            if (isset(\Synth\Bootstrap::config('CONNECTOR')[$diaryConnector]["max_tokens"]) && \Synth\Bootstrap::config("CONNECTOR")[$diaryConnector]["max_tokens"] !== '') {
                $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$diaryConnector]["max_tokens"];
            } elseif (isset(\Synth\Bootstrap::config('CONNECTOR')[$diaryConnector]["MAX_TOKENS_MEMORY"])) {
                $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$diaryConnector]["MAX_TOKENS_MEMORY"];
            } else {
                $maxTokens = 2048;
            }

            $connectionHandler = \Synth\Drivers\Llm\LlmWrapper::legacyConnector($diaryConnector);
            $buffer = (string)$connectionHandler->fast_request($contextData, ["MAX_TOKENS" => $maxTokens], "diary");
        }
    } catch (Throwable $e) {
        Logger::error("PLAYER_DIARY: Error generating diary for {$playerName}: " . $e->getMessage());
    } finally {
        if (isset($connectionHandler) && is_object($connectionHandler) && method_exists($connectionHandler, 'close')) {
            try {
                $connectionHandler->close("generatePlayerDiary");
            } catch (Throwable $closeError) {
                Logger::debug("PLAYER_DIARY: Connector close warning for {$playerName}: " . $closeError->getMessage());
            }
        }

        if ($hadForce) {
            \Synth\Bootstrap::set('FORCE_MAX_TOKENS', $prevForce);
        }

        if ($originalGameRequest !== null) {
            \Synth\Bootstrap::set('gameRequest', $originalGameRequest);
        } else {
            \Synth\Bootstrap::forget('gameRequest');
        }
    }

    if (!empty(trim($buffer))) {
        $topic = DataLastKnowDate();
        $location = DataLastKnownLocation();
        $momentum = time();

        \Synth\Core\DbManager\Dao\MemoryDao::current($db)->insertDiaryEntry(array(
                'source_type' => 'diary',
                'ts' => $gameRequest[1],
                'gamets' => $gameRequest[2],
                'gamets_truncated' => $gameRequest[2],
                'topic' => $topic . " (Player diary: $eventType)",
                'summary' => trim($buffer),
                'tags' => "Player-diary,$eventType",
                'companions' => $playerName,
                'location' => $location,
                'sess' => $momentum,
                'localts' => time()
            )
        );

        if (function_exists('logMemory')) {
            logMemory($playerName, $playerName, trim($buffer), $momentum, $gameRequest[2], 'player_diary', $gameRequest[1]);
        }

        synth_buffer_command_response_line($playerName, "DebugNotification", [
            "message" => "Diary Entry Written for " . $playerName,
        ]);

        return true;
    }

    return false;
}

function processAutoDiary($gameRequest, $eventType) {
    $db = \Synth\Bootstrap::db();
    
    Logger::info("AUTO_DIARY: Function called for event type: $eventType");
    $playerDiaryEnabled = isPlayerDiaryEnabled();
    $playerAutoDiaryEnabled = isPlayerAutoDiaryEnabled();
    $playerAutoDiaryWaitEnabled = isPlayerAutoDiaryWaitEnabled();
    $shouldProcessPlayerDiary = ($eventType === "goodnight" && $playerDiaryEnabled && $playerAutoDiaryEnabled)
        || ($eventType === "waitstart" && $playerDiaryEnabled && $playerAutoDiaryEnabled && $playerAutoDiaryWaitEnabled);
    
    $audience = synthAutoDiaryAudienceNames((array)$gameRequest, $eventType === 'waitstart');
    $nearbyNpcs = $audience['names'];
    Logger::info("AUTO_DIARY: Resolved " . count($nearbyNpcs) . " eligible nearby NPC name(s) from " . $audience['source']);
    
    // Add The Narrator if auto diary is enabled for narrator
    // The Narrator is always "nearby" (conceptually omnipresent)
    if (!empty(\Synth\Bootstrap::config('NARRATOR_AUTO_DIARY_ENABLED'))) {
        $nearbyNpcs[] = "The Narrator";
        Logger::info("AUTO_DIARY: Added The Narrator to auto diary processing (auto toggle enabled)");
    }
    
    if (empty($nearbyNpcs) && !$shouldProcessPlayerDiary) {
        Logger::info("AUTO_DIARY: No nearby NPCs, narrator, or player diary entries to process");
        return;
    }
    
    $processedCount = 0;
    $generatedCount = 0;
    $diaryCooldownPeriod = \Synth\Bootstrap::has('DIARY_COOLDOWN') ? intval(\Synth\Bootstrap::config("DIARY_COOLDOWN")) : 30;
    
    if ($shouldProcessPlayerDiary) {
        try {
            if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
                }

            $player = new \Synth\Core\DbManager\Settings\Player();
            $playerName = getConfiguredPlayerDiaryName($player);
            $playerNameSafe = preg_replace('/[^a-zA-Z0-9_]/', '_', $playerName);
            $cooldownKey = "DIARY_LAST_TIMESTAMP_PLAYER_" . $playerNameSafe;

            $diaryRecord = (static function ($stored) { return $stored === null ? [] : [['value' => $stored]]; })(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', $cooldownKey));
            if (!empty($diaryRecord) && isset($diaryRecord[0]['value'])) {
                $lastTimestamp = intval($diaryRecord[0]['value']);
                $timeSinceLastDiary = time() - $lastTimestamp;

                if ($timeSinceLastDiary < $diaryCooldownPeriod) {
                    $remaining = $diaryCooldownPeriod - $timeSinceLastDiary;
                    Logger::debug("AUTO_DIARY: {$playerName} is on diary cooldown (remaining: {$remaining}s), skipping");
                } else {
                    $processedCount++;
                    if (generatePlayerDiary($gameRequest, $eventType)) {
                        $generatedCount++;
                        \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $cooldownKey, (string)time());
                        Logger::info("AUTO_DIARY: Successfully generated player diary for {$playerName}");
                    } else {
                        Logger::warn("AUTO_DIARY: Failed to generate player diary for {$playerName}");
                    }
                }
            } else {
                $processedCount++;
                if (generatePlayerDiary($gameRequest, $eventType)) {
                    $generatedCount++;
                    \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $cooldownKey, (string)time());
                    Logger::info("AUTO_DIARY: Successfully generated player diary for {$playerName}");
                } else {
                    Logger::warn("AUTO_DIARY: Failed to generate player diary for {$playerName}");
                }
            }
        } catch (Throwable $e) {
            Logger::error("AUTO_DIARY: Error processing player diary: " . $e->getMessage());
        }
    }

    Logger::info("AUTO_DIARY: Processing $eventType event for " . count($nearbyNpcs) . " nearby NPCs/entities");
    
    foreach ($nearbyNpcs as $npcName) {
        if (empty($npcName)) {
            continue;
        }
        
        // Special handling for The Narrator
        if ($npcName === "The Narrator") {
            // Check if narrator auto diary is enabled
            if (empty(\Synth\Bootstrap::config('NARRATOR_AUTO_DIARY_ENABLED'))) {
                Logger::debug("AUTO_DIARY: The Narrator auto diary is disabled, skipping");
                continue;
            }
            
            // Check narrator's diary cooldown
            $cooldownKey = "DIARY_LAST_TIMESTAMP_The_Narrator";
            $diaryRecord = (static function ($stored) { return $stored === null ? [] : [['value' => $stored]]; })(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', $cooldownKey));
            
            if (!empty($diaryRecord) && isset($diaryRecord[0]['value'])) {
                $lastTimestamp = intval($diaryRecord[0]['value']);
                $timeSinceLastDiary = time() - $lastTimestamp;
                
                if ($timeSinceLastDiary < $diaryCooldownPeriod) {
                    $remaining = $diaryCooldownPeriod - $timeSinceLastDiary;
                    Logger::debug("AUTO_DIARY: The Narrator is on diary cooldown (remaining: {$remaining}s), skipping");
                    continue;
                }
            }
            
            $processedCount++;
            
            // Generate diary for The Narrator
            Logger::info("AUTO_DIARY: Generating diary for The Narrator");
            $success = generateFollowerDiary("The Narrator", $gameRequest, $eventType);
            
            if ($success) {
                $generatedCount++;
                // Update cooldown timestamp
                \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $cooldownKey, (string)time());
                Logger::info("AUTO_DIARY: Successfully generated diary for The Narrator");
            } else {
                Logger::warn("AUTO_DIARY: Failed to generate diary for The Narrator");
            }
            
            continue; // Skip to next NPC
        }
        
        // Regular NPC processing
        // Get NPC data from database
        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
        $currentNpcData = $npcMaster->getByName($npcName);
        
        if (empty($currentNpcData)) {
            Logger::debug("AUTO_DIARY: NPC '$npcName' not found in database, skipping");
            continue;
        }
        
        // Load profile first so we can check profile defaults
        $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
        // Read eligibility without projecting an unapproved actor into the next diary.
        $currentProfileData = isset($currentNpcData['profile_id']) ? $profile->getById($currentNpcData['profile_id']) : [];
        if (!is_array($currentProfileData) || (isset($currentNpcData['profile_id']) && !$currentProfileData)) continue;
        
        // The NPC's own choice wins, then its profile, then the global settings.
        $profileMeta = json_decode($currentProfileData['metadata'] ?? '{}', true);
        $profileMeta = is_array($profileMeta) ? $profileMeta : [];
        $extendedData = json_decode($currentNpcData['extended_data'] ?? '{}', true);
        $diarySwitches = \Synth\Managers\Diary\NpcDiarySettings::switches(is_array($extendedData) ? $extendedData : [], $profileMeta);

        if (!$diarySwitches['auto_diary_enabled']['effective']) {
            Logger::debug("AUTO_DIARY: NPC '$npcName' does not have auto_diary_enabled (checked NPC, profile and global), skipping");
            continue;
        }
        
        $processedCount++;
        
        // Check diary cooldown for this specific NPC
        $npcNameSafe = preg_replace('/[^a-zA-Z0-9_]/', '_', $npcName);
        $cooldownKey = "DIARY_LAST_TIMESTAMP_" . $npcNameSafe;
        $npcDiaryCooldownPeriod = array_key_exists('DIARY_COOLDOWN', $profileMeta)
            ? max(0, intval($profileMeta['DIARY_COOLDOWN']))
            : $diaryCooldownPeriod;
        
        $diaryRecord = (static function ($stored) { return $stored === null ? [] : [['value' => $stored]]; })(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', $cooldownKey));
        
        if (!empty($diaryRecord)) {
            $lastTrigger = (int) $diaryRecord[0]['value'];
            $timeElapsed = time() - $lastTrigger;

            if ($timeElapsed < $npcDiaryCooldownPeriod) {
                Logger::info("AUTO_DIARY: Skipping $npcName (cooldown active: " . ($npcDiaryCooldownPeriod - $timeElapsed) . " seconds remaining)");
                continue;
            }
        }

        // Wait candidates already came from the event's party roster.
        $shouldGenerate = ($eventType === "goodnight" && ($diarySwitches['auto_diary_nearby_enabled']['effective']
                || in_array($npcName, synthAutoDiaryAudienceNames((array)$gameRequest, true), true))) || ($eventType === "waitstart" && $diarySwitches['auto_diary_wait_enabled']['effective']);
        
        Logger::info("AUTO_DIARY: $npcName - eventType=$eventType, autoDiaryWait=" . 
                    ($diarySwitches['auto_diary_wait_enabled']['effective'] ? 'true' : 'false') . 
                    ", shouldGenerate=" . ($shouldGenerate ? 'true' : 'false'));

        if ($shouldGenerate) {
            // Generate diary entry for this NPC
            if (generateFollowerDiary($npcName, $gameRequest, $eventType)) {
                $generatedCount++;
                \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $cooldownKey, time());
                Logger::info("AUTO_DIARY: Generated diary entry for $npcName");
            } else {
                Logger::warn("AUTO_DIARY: Failed to generate diary entry for $npcName; cooldown was not started");
            }
        } else {
            Logger::info("AUTO_DIARY: Skipped $npcName - automatic diaries of this kind are off");
        }
    }
    
    Logger::info("AUTO_DIARY: Processed $processedCount NPCs with auto_diary_enabled, generated $generatedCount diary entries");
}

// Function to process a single NPC's dynamic profile
function processSingleDynamicProfile($npcName, $gameRequest, bool $prepareOnly = false) {
    $db = \Synth\Bootstrap::db();
    synth_profile_assert_write_target($db,$npcName);
    
    // Ensure required dependencies are loaded
    if (!function_exists('DataSpeechJournal') || !function_exists('buildDynamicProfileDisplay')) {
        require_once(dirname(__DIR__, 3).'/lib' . "/../lib/data_functions.php");
    }
    
    // Handle The Narrator separately
    if ($npcName === "The Narrator") {
        return processNarratorDynamicProfile($db,$prepareOnly);
    }
    
    // Check if profile exists for this NPC
    $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
    $npcData=$npcMaster->getByName($npcName);
    if (!$npcData) {
        Logger::debug("processSingleDynamicProfile: No profile found for $npcName");
        return false;
    }

    // Load profile, maybe DYNAMIC_PROFILE_FIELDS is defined there
    $profile=new \Synth\Core\DbManager\Characters\CoreProfile();
    $currentProfileData=$profile->getById($npcData["profile_id"] ?? null);

    $npcDataMetadata=json_decode($npcData["metadata"] ?? "{}",true);
    if (!is_array($npcDataMetadata)) {
        $npcDataMetadata = [];
    }
    $profileMetadata=json_decode($currentProfileData["metadata"] ?? "{}",true);
    if (!is_array($profileMetadata)) {
        $profileMetadata = [];
    }
    if (empty($npcDataMetadata["DYNAMIC_PROFILE_FIELDS"])) {
        $npcData["DYNAMIC_PROFILE_FIELDS"]=$profileMetadata["DYNAMIC_PROFILE_FIELDS"] ?? null;
    } else
        $npcData["DYNAMIC_PROFILE_FIELDS"]=$npcDataMetadata["DYNAMIC_PROFILE_FIELDS"];

   
    try {
        $characterDynamicProfile = $npcData["dynamic_profile"] ?? \Synth\Bootstrap::config("DYNAMIC_PROFILE") ?? false;
        
        if (($npcData["dynamic_profile"] ?? null) === null
            && isset($profileMetadata["DYNAMIC_PROFILE_ENABLED"])
            && $profileMetadata["DYNAMIC_PROFILE_ENABLED"]==1) {
            $characterDynamicProfile=true;
        }

        // restores logic now that DYNAMIC_PROFILE_FIELDS is in npcData
        $characterDynamicProfileFields = $npcData["DYNAMIC_PROFILE_FIELDS"] ??
            \Synth\Bootstrap::config("DYNAMIC_PROFILE_FIELDS") ?? // use default conf.php settings
            ["personality", "speechstyle", "goals"]; //fallback

        // Check if DYNAMIC_PROFILE is enabled for this NPC
        if (!$characterDynamicProfile) {
            Logger::debug("processSingleDynamicProfile: DYNAMIC_PROFILE disabled for $npcName");
            return false;
        }
        
       
        // Check if core connector is configured for dynamic profile updates
        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $currentConnectorData = $connector->getById(\Synth\Drivers\Llm\ModelSlot::role("CORE_CONNECTOR_PROFILES"));
        if (!$currentConnectorData) {
            Logger::debug("processSingleDynamicProfile: No core connector configured while updating profile for $npcName");
            if ($prepareOnly) throw new RuntimeException('Native profile connector unavailable.');
            return false;
        }
        
        // Get dynamic profile fields to update
        require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_biography.php';
        $fieldsToUpdate = synth_biography_dynamic_npc_fields($characterDynamicProfileFields);
        
        if (empty($fieldsToUpdate)) {
            Logger::debug("processSingleDynamicProfile: No fields selected for dynamic updates for $npcName");
            return false;
        }
        
        synth_profile_capture_input($db,$npcName,$npcData);
        if (!synth_profile_due($db,$npcName)) return false;
        $historyData = getDynamicProfileHistoryData($npcName);
        if ($prepareOnly) return synth_profile_prepare_fields($npcName,$fieldsToUpdate,$historyData);
        $updatedFields = [];
        $successCount = 0;
        
        foreach ($fieldsToUpdate as $field) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'processSingleDynamicProfile', "Updating $npcName $field");

            $result = updateDynamicProfileField($npcName, $field, $historyData);

            if ($result !== false) {
                $updatedFields[$field] = $result;
                $successCount++;
            }
        }
        
        if ($successCount > 0) {
            // Save the updated profile
            $success = saveDynamicProfileUpdates($npcName, $updatedFields, $db);
            if ($success) {
                Logger::info("processSingleDynamicProfile: Successfully updated $successCount fields for $npcName: " . implode(', ', array_keys($updatedFields)));
                return true;
            }
        }
        
    } catch (Exception $e) {
        Logger::error("processSingleDynamicProfile: Error processing $npcName: " . $e->getMessage());
        if ($prepareOnly) throw $e;
        return false;
    }
    
    return false;
}

/**
 * Process dynamic profile updates for The Narrator
 * @param object $db Database connection
 * @return bool Success status
 */
function processNarratorDynamicProfile($db, bool $prepareOnly = false) {
    
if (!function_exists('DataSpeechJournal') || !function_exists('buildDynamicProfileDisplay')) {
        require_once(dirname(__DIR__, 3).'/lib' . "/../lib/data_functions.php");
    }
    
    $narrator = new \Synth\Core\DbManager\Settings\Narrator();
    
    // Check if dynamic profile is enabled for narrator
    if (!$narrator->getBool('dynamic_profile', false)) {
        Logger::debug("processNarratorDynamicProfile: DYNAMIC_PROFILE disabled for The Narrator");
        return false;
    }
    
    // Get dynamic profile fields
    $fieldsToUpdate = $narrator->getDynamicProfileFields();
    
    if (empty($fieldsToUpdate)) {
        Logger::debug("processNarratorDynamicProfile: No fields selected for dynamic updates for The Narrator");
        return false;
    }
    
    try {
        // Check if core connector is configured
        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $currentConnectorData = $connector->getById(\Synth\Drivers\Llm\ModelSlot::role("CORE_CONNECTOR_PROFILES"));
        if (!$currentConnectorData) {
            Logger::debug("processNarratorDynamicProfile: No core connector configured");
            if ($prepareOnly) throw new RuntimeException('Native profile connector unavailable.');
            return false;
        }
        
        synth_profile_capture_input($db,'The Narrator',array_replace($narrator->getNarratorData(),$narrator->getAll()));
        if (!synth_profile_due($db,'The Narrator')) return false;
        // Get history data for narrator
        $historyData = getDynamicProfileHistoryData("The Narrator");
        if ($prepareOnly) return synth_profile_prepare_fields('The Narrator',$fieldsToUpdate,$historyData);
        $updatedFields = [];
        $successCount = 0;
        
        foreach ($fieldsToUpdate as $field) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'processNarratorDynamicProfile', "Updating The Narrator $field");
            
            $result = updateDynamicProfileField("The Narrator", $field, $historyData);
            
            if ($result !== false) {
                $updatedFields[$field] = $result;
                $successCount++;
            }
        }
        
        if ($successCount > 0) {
            // Save the updated profile to narrator table
            $success = saveNarratorDynamicProfileUpdates($updatedFields);
            if ($success) {
                Logger::info("processNarratorDynamicProfile: Successfully updated $successCount fields for The Narrator: " . implode(', ', array_keys($updatedFields)));
                return true;
            }
        }
        
    } catch (Exception $e) {
        Logger::error("processNarratorDynamicProfile: Error processing The Narrator: " . $e->getMessage());
        if ($prepareOnly) throw $e;
        return false;
    }
    
    return false;
}

/**
 * Save narrator dynamic profile updates to core_narrator table
 * @param array $updatedFields Associative array of field => value
 * @return bool Success status
 */
function saveNarratorDynamicProfileUpdates($updatedFields) {
    if (\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')) return synth_profile_record_result(\Synth\Bootstrap::db(),'The Narrator',$updatedFields);
    synth_profile_assert_write_target(\Synth\Bootstrap::db(),'The Narrator');
    
    try {
        $narrator = new \Synth\Core\DbManager\Settings\Narrator();
        $success = true;
        
        foreach ($updatedFields as $field => $value) {
            // Map field names to narrator table keys
            $fieldKey = $field; // personality, speechstyle, goals are stored directly
            
            if (!$narrator->set($fieldKey, $value)) {
                $success = false;
                Logger::error("saveNarratorDynamicProfileUpdates: Failed to save field '$field'");
            } else {
                Logger::info("saveNarratorDynamicProfileUpdates: Saved field '$field' for The Narrator");
            }
        }
        
        // Update timestamp
        $stamp=\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')
            ? intval(synth_protocol_current_context(\Synth\Bootstrap::db(),\Synth\Bootstrap::requestEvent()['json'])['payload']['world']['game_time_ticks'] ?? 0) : time();
        if (!$narrator->set('gamets_last_updated', (string)$stamp)) $success=false;
        
        return $success;
        
    } catch (Exception $e) {
        Logger::error("saveNarratorDynamicProfileUpdates: Error saving updates: " . $e->getMessage());
        return false;
    }
}

// Function to generate diary entry for a specific follower
function generateFollowerDiary($followerName, $gameRequest, $eventType) {
    if (synth_diary_requires_owned_context()) {
        Logger::warn('Native diary requires an owned generation pipeline; legacy follower/narrator writer refused.');
        return false;
    }
    $promptCharacterName = $followerName;
    $dispatch = null;
    \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'dynamic_update_util', "generateFollowerDiary called for $followerName");
    
    // Special handling for The Narrator
    if ($followerName === "The Narrator") {
        // Load narrator data
        $narrator = new \Synth\Core\DbManager\Settings\Narrator();
        
        // Load settings into GLOBALS first
        $narrator->loadIntoGlobals();
        
        // Get narrator data for profile/connector lookup
        $narratorData = $narrator->getNarratorData();
        
        if (empty($narratorData) || !isset($narratorData["profile_id"])) {
            Logger::warn("generateFollowerDiary: Failed to load narrator data or no profile_id");
            return false;
        }
        
        // Load narrator character data (SYNTH_NAME, SYNTH_PERS, etc.)
        $narrator->loadCharacterIntoGlobals();
        $promptCharacterName = $narrator->getRoleplayName();
        
        // Load the profile to get connector information
        $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
        $currentProfileData = $profile->getById($narratorData["profile_id"]);
        
        if (empty($currentProfileData)) {
            Logger::warn("generateFollowerDiary: Failed to load narrator profile");
            return false;
        }
        
        // Load the narrator's connector for diary generation
        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
        
        [$connectorId] = DiaryConnector::select('narrator', [], $currentProfileData, [], DiaryConnector::forcedId());
        if ($connectorId < 1) {
            Logger::warn("generateFollowerDiary: No connector configured in narrator profile");
            return false;
        }
        
        $currentConnectorData = $connector->getById($connectorId);
        
        if (empty($currentConnectorData)) {
            Logger::warn("generateFollowerDiary: Failed to load connector data for The Narrator");
            return false;
        }
        
        $connector->setOldGlobals($currentConnectorData);
        $profile->setOldGlobals($currentProfileData);
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);
        \Synth\Bootstrap::unsetPath('SYNTH_CORE_CURRENT_CONNECTOR_DATA', ["stop"]);
        
    } else {
        $reason = match ($eventType) {
            'goodnight' => 'sleep',
            'waitstart' => 'wait',
            'diary', 'manual' => 'manual',
            default => null,
        };
        if ($reason === null || ($reason !== 'manual'
            && !in_array($followerName, synthAutoDiaryAudienceNames((array)$gameRequest, $reason === 'wait')['names'], true))) {
            return false;
        }
        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
        $currentNpcData = $npcMaster->getByName($followerName);
        
        if (empty($currentNpcData)) {
            Logger::warn("generateFollowerDiary: NPC '$followerName' not found in database");
            return false;
        }
        
        $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
        $currentProfileData = isset($currentNpcData['profile_id']) ? $profile->getById($currentNpcData['profile_id']) : [];
        if (!is_array($currentProfileData) || (isset($currentNpcData['profile_id']) && !$currentProfileData)) return false;

        try {
            [$diaryConnectorId] = DiaryConnector::npc($currentProfileData);
            if ($diaryConnectorId < 1) return false;
            if ($reason !== 'manual') {
                if (($currentNpcData['npc_name'] ?? null) !== $followerName) return false;
                $dispatch = DiaryConsent::approvedDispatch((int) $currentNpcData['id'], $reason, $diaryConnectorId);
                if ($dispatch === null) return false;
                $currentConnectorData = $dispatch->connector();
            } else {
                $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                $currentConnectorData = $connector->getById($diaryConnectorId);
                if (!$currentConnectorData) return false;
                $connector->setOldGlobals($currentConnectorData);
            }
        } catch (Throwable) {
            Logger::warn('Follower diary destination unavailable.');
            return false;
        }
    }

    if ($dispatch !== null) {
        // Profile metadata can override arbitrary settings. Capture by value, including bound request variables.
        $snapshot = static fn() => array_map(static fn($value) => $value, \Synth\Bootstrap::snapshot());
        $before = $snapshot();
        try {
            $profile->setOldGlobals($currentProfileData);
            $npcMaster->setOldGlobalsFromCurrentNpcData($currentNpcData, false);
            // Metadata may override SYNTH_NAME. Keep the prompt and history bound to the approved NPC.
            \Synth\Bootstrap::set('SYNTH_NAME', $followerName);
            $projected = $snapshot();
            return synthWriteFollowerDiary($followerName, $promptCharacterName, $gameRequest, $eventType, $currentConnectorData, null, $dispatch);
        } catch (Throwable) {
            Logger::warn('Automatic NPC diary unavailable.');
            return false;
        } finally {
            // Only roll back the profile/NPC projection, never unrelated work done during dispatch.
            $projected ??= $snapshot();
            foreach ($before + $projected as $key => $_) {
                if (!array_key_exists($key, $before)) {
                    \Synth\Bootstrap::forget($key);
                } elseif (!array_key_exists($key, $projected) || $projected[$key] !== $before[$key]) {
                    \Synth\Bootstrap::set($key, $before[$key]);
                }
            }
        }
    }

    if ($followerName !== 'The Narrator') {
        $profile->setOldGlobals($currentProfileData);
        $npcMaster->setOldGlobalsFromCurrentNpcData($currentNpcData);
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);
        \Synth\Bootstrap::unsetPath('SYNTH_CORE_CURRENT_CONNECTOR_DATA', ["stop"]);
    }
    return synthWriteFollowerDiary($followerName, $promptCharacterName, $gameRequest, $eventType, $currentConnectorData, $connector, null);
}

// Share prompt and persistence while keeping automatic NPCs on their approved dispatch.
function synthWriteFollowerDiary($followerName, $promptCharacterName, $gameRequest, $eventType, $currentConnectorData, $connector, $dispatch)
{
    if ($dispatch === null && $followerName !== 'The Narrator' && !in_array($eventType, ['diary', 'manual'], true)) {
        return false;
    }
    $db = \Synth\Bootstrap::db();
    // Use the same prompt system as regular diary entries
    // Build standard system prompt like main.php does
        
    // Use centralized function from data_functions.php
    $dynamicBiography = buildDynamicBiography(\Synth\Bootstrap::snapshot());
        
    $head[] = array('role' => 'system', 'content' =>  
    strtr(\Synth\Bootstrap::config("PROMPT_HEAD") . "\n\n#Character details\n".\Synth\Bootstrap::config("SYNTH_PERS") . $dynamicBiography . "\n\n#General Instructions\n". \Synth\Bootstrap::config("COMMAND_PROMPT"),
        [
            "#PLAYER_NAME#" => \Synth\Bootstrap::config("PLAYER_NAME"),
            "#SYNTH_NAME#" => $promptCharacterName,
            "#NARRATOR_NAME#" => function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator',
        ])
    );
        
    // Use diary-specific context history if this is a diary request and CONTEXT_HISTORY_DIARY is set
    if (\Synth\Bootstrap::has('CONTEXT_HISTORY_DIARY') && \Synth\Bootstrap::config("CONTEXT_HISTORY_DIARY") > 0) {
        $lastNDataForContext = \Synth\Bootstrap::config("CONTEXT_HISTORY_DIARY")+0;
    } else {
        $lastNDataForContext = (\Synth\Bootstrap::has('CONTEXT_HISTORY')) ? (\Synth\Bootstrap::config("CONTEXT_HISTORY")+0) : 25;
    }

    $sqlfilter=" and type<>'prechat' and type<>'itemfound' and type<>'infoaction' ";
    $historyAuthor = $dispatch !== null ? $followerName : (string)\Synth\Bootstrap::config('SYNTH_NAME');
    $contextDataHistoric = DataLastDataExpandedFor($historyAuthor, $lastNDataForContext * -1,$sqlfilter);
    $contextDataHistoric = filterHistoricContextForNarratorVisibility($contextDataHistoric, $historyAuthor);
    $historyData="";
    foreach ($contextDataHistoric as $element) {
    
        $historyData.=trim("{$element["content"]}").PHP_EOL.PHP_EOL;
        
    }

    if (function_exists('synthRenderNarratorContextText')) {
        $historyData = synthRenderNarratorContextText($historyData);
    }


    // Build user prompt for diary generation (like regular diary)
    
    if (!empty($contextDataHistoric)) {
        $prompt[] = ["role" => "user", "content" => "Recent context: " . $historyData];
    }

    $diaryPrompt=strtr(\Synth\Bootstrap::config("DIARY_PROMPT"),['{$GLOBALS["SYNTH_NAME"]}'=>$promptCharacterName,'{$GLOBALS["PLAYER_NAME"]}'=>\Synth\Bootstrap::config("PLAYER_NAME"),"#PLAYER_NAME#"=>\Synth\Bootstrap::config("PLAYER_NAME"),"#SYNTH_NAME#"=>$promptCharacterName,"#NARRATOR_NAME#"=>function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator']);

    $prompt[] = 
        ["role" => "user", "content" => $diaryPrompt
        ]
    ;
    

    $contextData = array_merge($head, $prompt);
    if (function_exists('synthApplyNarratorRoleplayNameToContext')) {
        $contextData = synthApplyNarratorRoleplayNameToContext($contextData);
    }
    
    // Determine max tokens: prefer DB connector setting; fallback to driver config; then memory config; then default
    $maxTokens = null;
    if (isset($currentConnectorData["max_tokens"]) && $currentConnectorData["max_tokens"] !== null && $currentConnectorData["max_tokens"] !== '') {
        $maxTokens = (int)$currentConnectorData["max_tokens"];
    } elseif (isset(\Synth\Bootstrap::config('CONNECTOR')[$currentConnectorData["driver"]]["max_tokens"])) {
        $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$currentConnectorData["driver"]]["max_tokens"];
    } elseif (isset(\Synth\Bootstrap::config('CONNECTOR')[$currentConnectorData["driver"]]["MAX_TOKENS_MEMORY"])) {
        $maxTokens = (int)\Synth\Bootstrap::config("CONNECTOR")[$currentConnectorData["driver"]]["MAX_TOKENS_MEMORY"];
    } else {
        $maxTokens = 2048;
    }

    $hadRequest = \Synth\Bootstrap::exists('gameRequest');
    $originalGameRequest = \Synth\Bootstrap::gameRequest();
    $hadForce = \Synth\Bootstrap::exists('FORCE_MAX_TOKENS');
    $prevForce = \Synth\Bootstrap::config('FORCE_MAX_TOKENS');
    try {
        \Synth\Bootstrap::set('gameRequest', [0 => "diary", 1 => time(), 2 => $gameRequest[2], 3 => "Auto diary for " . $followerName]);
        \Synth\Bootstrap::forget('FORCE_MAX_TOKENS');
        if ($dispatch !== null) {
            $buffer = $dispatch->send($contextData, (int) $maxTokens);
        } else {
            $connectionHandler = $connector->getConnector(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_CONNECTOR_DATA"));
            $buffer = $connectionHandler->fast_request($contextData, ["MAX_TOKENS" => $maxTokens], "diary");
        }
    } finally {
        if ($hadForce) \Synth\Bootstrap::set('FORCE_MAX_TOKENS', $prevForce);
        else \Synth\Bootstrap::forget('FORCE_MAX_TOKENS');
        if ($hadRequest) \Synth\Bootstrap::set('gameRequest', $originalGameRequest);
        else \Synth\Bootstrap::forget('gameRequest');
    }

    if (is_string($buffer) && trim($buffer) !== '') {
        // Save diary entry to database
        $topic = DataLastKnowDate();
        $location = DataLastKnownLocation();
        $momentum=time();
        \Synth\Core\DbManager\Dao\MemoryDao::current($db)->insertDiaryEntry(array(
                'source_type' => 'diary',
                'ts' => $gameRequest[1],
                'gamets' => $gameRequest[2],
                'gamets_truncated' => $gameRequest[2],
                'topic' => $topic . " (Auto-diary: $eventType)",
                'summary' => trim($buffer),
                'tags' => "Auto-diary,$eventType",
                'companions' => $followerName,
                'location' => $location,
                'sess' => $momentum,
                'localts' => time()
            )
        );
            
        // Log memory
        if (function_exists('logMemory')) {
            logMemory($followerName, $followerName, trim($buffer),  $momentum, $gameRequest[2], 'auto_diary', $gameRequest[1]);
        }
        
        synth_buffer_command_response_line($followerName, "DebugNotification", [
            "message" => "Diary Entry Written for " . $followerName,
        ]);
        
        return true;
    }
    
    
    return false;
}

// Whether a native update of this character may run now (DynamicProfileGate); a legacy update always may.
function synth_profile_due($db, string $npcName): bool {
    if (!\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')) return true;
    $identityId=\Synth\Bootstrap::config('SYNTH_NATIVE_PROFILE_BINDINGS')[$npcName]['actor_identity_id'] ?? null;
    return \Synth\Managers\CharacterManager\DynamicProfileGate::allows($db,$npcName,
        synth_protocol_history_cte($db,\Synth\Bootstrap::requestEvent()['json'],'',$identityId,$npcName==='The Narrator'));
}

function getDynamicProfileHistoryData($npcName) {
    if (\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')) {
        $db=\Synth\Bootstrap::db();synth_profile_assert_write_target($db,$npcName);
        $identityId=\Synth\Bootstrap::config('SYNTH_NATIVE_PROFILE_BINDINGS')[$npcName]['actor_identity_id'] ?? null;
        $limit=max(1,min(200,intval(\Synth\Bootstrap::config('CONTEXT_HISTORY_DYNAMIC_PROFILE') ?? \Synth\Bootstrap::config('CONTEXT_HISTORY') ?? 50)));
        $rows=(new \Synth\Core\DbManager\Dao\ProfileHistoryDao($db))->recentHistory(
            synth_protocol_history_cte($db,\Synth\Bootstrap::requestEvent()['json'],'',$identityId,$npcName==='The Narrator'),$limit);
        $rows=\Synth\Managers\CharacterManager\DynamicProfileGate::fit($rows ?: []);
        $history=json_encode(['schema'=>'synth.profile.history.v1','scope'=>$identityId===null ? 'canonical_player' : 'canonical_actor',
            'events'=>array_reverse($rows)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if (isset(\Synth\Bootstrap::config('SYNTH_NATIVE_PROFILE_INPUTS')[$npcName])) \Synth\Bootstrap::setPath('SYNTH_NATIVE_PROFILE_INPUTS', [$npcName, 'history'], $history);
        return $history;
    }
    $historyData = "";
    $lastPlace = "";
    $lastListener = "";
    $lastDateTime = "";
    $isNarratorTarget = ($npcName === "The Narrator");
    
    // Determine how much context history to use for dynamic profiles
    $dynamicProfileContextHistory = 50; // Default value
    if (\Synth\Bootstrap::has('CONTEXT_HISTORY_DYNAMIC_PROFILE') && \Synth\Bootstrap::config("CONTEXT_HISTORY_DYNAMIC_PROFILE") > 0) {
        $dynamicProfileContextHistory = \Synth\Bootstrap::config("CONTEXT_HISTORY_DYNAMIC_PROFILE");
    } elseif (\Synth\Bootstrap::has('CONTEXT_HISTORY') && \Synth\Bootstrap::config("CONTEXT_HISTORY") > 0) {
        $dynamicProfileContextHistory = \Synth\Bootstrap::config("CONTEXT_HISTORY");
    }
    
    foreach (json_decode(DataSpeechJournal($npcName, $dynamicProfileContextHistory), true) as $element) {
        $listenerName = trim((string)($element["listener"] ?? ""));
        $speakerName = trim((string)($element["speaker"] ?? ""));
        if (!$isNarratorTarget && ($listenerName == "The Narrator" || $speakerName == "The Narrator")) {
            continue;
        }
        if ($lastListener != $listenerName) {
            $listener = " (talking to {$listenerName})";
            $lastListener = $listenerName;
        } else {
            $listener = "";
        }
        
        if ($lastPlace != $element["location"]) {
            $place = " (at {$element["location"]})";
            $lastPlace = $element["location"];
        } else {
            $place = "";
        }

        if ($lastDateTime != substr($element["fallout_date"], 0, 15)) {
            $date = substr($element["fallout_date"], 0, 10);
            $time = substr($element["fallout_date"], 11);
            $dateTime = "(on date {$date} at {$time})";
            $lastDateTime = substr($element["fallout_date"], 0, 15);
        } else {
            $dateTime = "";
        }
        
        $historyData .= trim("{$speakerName}:".trim((string)($element["speech"] ?? ""))." $listener $place $dateTime").PHP_EOL;
    }
    
    return $historyData;
}


/**
 * Reads the NPC's learned feelings toward the player via SentimentManager::promptBlock() for dynamic profile context.
 * Returns null if sentiment data is unavailable, disabled, or throws.
 */
function synthDynamicProfilePlayerSentiment(array $npcData, string $npcName, ?callable $reader = null): ?string
{
    $npcId = isset($npcData['id']) && is_numeric($npcData['id']) ? (int) $npcData['id'] : 0;
    if ($npcId <= 0) {
        return null;
    }
    try {
        $db = $reader === null ? \Synth\Bootstrap::db() : null;
        $playthroughId = '';
        $requestEvent = \Synth\Bootstrap::requestEvent();
        $eventJson = is_array($requestEvent) && is_array($requestEvent['json'] ?? null) ? $requestEvent['json'] : [];
        if (is_string($eventJson['payload']['playthrough_id'] ?? null)) {
            $playthroughId = trim($eventJson['payload']['playthrough_id']);
        }
        if ($playthroughId === '' && is_string($npcData['scope_playthrough_id'] ?? null)) {
            $playthroughId = trim($npcData['scope_playthrough_id']);
        }
        if ($playthroughId === '' && $reader === null) {
            $playthroughId = (string) (\Synth\Core\DbManager\Dao\NpcSentimentDao::current($db)->activePlaythroughId() ?? '');
        }
        if ($playthroughId === '') {
            return null;
        }
        $rawGamets = $eventJson['payload']['world']['game_time_ticks']
            ?? $eventJson['payload']['gamets']
            ?? null;
        if (is_numeric($rawGamets) && (int) $rawGamets > 0) {
            $gamets = (int) $rawGamets;
        } else {
            $gameRequest = \Synth\Bootstrap::config('gameRequest');
            if (is_array($gameRequest) && isset($gameRequest[2]) && is_numeric($gameRequest[2])) {
                $gamets = (int) $gameRequest[2];
            } elseif ($reader === null) {
                $gamets = (int) (\Synth\Core\DbManager\Dao\NpcSentimentDao::current($db)->findLatestGamets($playthroughId) ?? 0);
            } else {
                $gamets = 0;
            }
        }
        $playerName = trim((string) (\Synth\Bootstrap::config('PLAYER_NAME') ?? ''));
        if ($playerName === '') {
            $playerName = $reader === null
                ? \Synth\Managers\SentimentManager\SentimentManager::playerNamesFor($playthroughId, null, $db)['display']
                : 'Player';
        }
        $block = $reader !== null
            ? $reader($playthroughId, $npcId, $gamets, $npcName, $playerName)
            : \Synth\Managers\SentimentManager\SentimentManager::promptBlock(null, $playthroughId, $npcId, $gamets, $npcName, $playerName, $db);

        return is_string($block) && trim($block) !== '' ? $block : null;
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(
            \Synth\Lib\Logger::WARN,
            'dynamic_update_util',
            "npc:{$npcId} player sentiment unavailable: {$error->getMessage()}"
        );

        return null;
    }
}

function updateDynamicProfileField($npcName, $field, $historyData, bool $prepareOnly = false) {
    synth_profile_assert_write_target(\Synth\Bootstrap::db(),$npcName);
    // Map field names to their corresponding SYNTH prompts
    $fieldMapping = [
        'personality' => 'DYNAMIC_PROMPT_PERSONALITY',
        'occupation' => 'DYNAMIC_PROMPT_OCCUPATION',
        'skills' => 'DYNAMIC_PROMPT_SKILLS',
        'speechstyle' =>'DYNAMIC_PROMPT_SPEECHSTYLE',
        'goals' => 'DYNAMIC_PROMPT_GOALS'
    ];
    
    if (!isset($fieldMapping[$field])) {
        Logger::warn("updateDynamicProfileField: Unknown field '$field' for $npcName");
        return false;
    }

    $isNarrator = ($npcName === "The Narrator");
    $promptNpcName = $npcName;

    if ($isNarrator) {
        $narrator = new \Synth\Core\DbManager\Settings\Narrator();
        $npcData = $narrator->getNarratorData();
        \Synth\Bootstrap::set('NARRATOR_ROLEPLAY_NAME', $narrator->getRoleplayName());
        $promptNpcName = $narrator->getRoleplayName();
    } else {
        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
        $npcData = $npcMaster->getByName($npcName);
    }

    if (\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')) {
        $input=\Synth\Bootstrap::config('SYNTH_NATIVE_PROFILE_INPUTS')[$npcName] ?? null;
        if (!is_array($input) || $input['history']!==$historyData) throw new LogicException('Native profile prompt has no frozen input.');
        $npcData=$input['profile'];
    }
    if (!$npcData) {
        Logger::debug("updateDynamicProfileField: No profile found for $npcName");
        return false;
    }
    
    $promptName = $fieldMapping[$field];

    // Get current field value
    $currentValue = $npcData[$field] ?? '';
    
    // Map to database prompt keys (lowercase with underscores)
    $dbPromptKeyMapping = [
        'DYNAMIC_PROMPT_PERSONALITY' => 'dynamic_prompt_personality',
        'DYNAMIC_PROMPT_OCCUPATION' => 'dynamic_prompt_occupation',
        'DYNAMIC_PROMPT_SKILLS' => 'dynamic_prompt_skills',
        'DYNAMIC_PROMPT_SPEECHSTYLE' => 'dynamic_prompt_speechstyle',
        'DYNAMIC_PROMPT_GOALS' => 'dynamic_prompt_goals'
    ];
    
    // Load prompt from database with fallback to $GLOBALS
    $updatePrompt = null;
    if (isset($dbPromptKeyMapping[$promptName])) {
        try {
            $promptData = \Synth\Core\DbManager\Dao\PromptDao::current()->texts((string)$dbPromptKeyMapping[$promptName]);
            if ($promptData) {
                $updatePrompt = (!empty($promptData['custom_prompt'])) ? $promptData['custom_prompt'] : $promptData['default_prompt'];
            }
        } catch (Exception $e) {
            Logger::warn("Failed to load {$promptName} from database, using fallback: " . $e->getMessage());
        }
    }
    
    // Fallback to $GLOBALS if database load failed
    if (empty($updatePrompt)) {
        $updatePrompt = \Synth\Bootstrap::config($promptName) ?? '';
    }
    
    if (empty($updatePrompt)) {
        Logger::warn("updateDynamicProfileField: No prompt configured for field '$field' ($promptName)");
        return false;
    }
    
    // Replace placeholders in the prompt
    $updatePrompt = strtr($updatePrompt, [
        '{SYNTH_NAME}' => $promptNpcName,
        '{NARRATOR_NAME}' => function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator',
    ]);
    
    try {
        // Collect other profile fields for context (excluding the current field)
        $profileContext = [];
        if ($isNarrator) {
            $profileFields = [
                'core' => 'Core Identity',
                'npc_static_bio' => 'Basic Summary',
                'prompt_head' => 'Prompt Head / Style Rules',
                'personality' => 'Personality Traits',
                'speechstyle' => 'Speech Style',
                'goals' => 'Goals & Aspirations'
            ];
        } else {
            $profileFields = [
                'core' => 'Core Identity',
                'npc_static_bio' => 'Basic Summary',
                'personality' => 'Personality Traits',
                'appearance' => 'Physical Appearance',
                'occupation' => 'Occupation & Role',
                'skills' => 'Skills & Abilities',
                'speechstyle' => 'Speech Style',
                'goals' => 'Goals & Aspirations'
            ];
        }

        // Remove the current field from context
        unset($profileFields[$field]);

        foreach ($profileFields as $fieldName => $fieldLabel) {
            if (!empty(trim($npcData[$fieldName]))) {
                $profileValue = trim($npcData[$fieldName]);
                if ($isNarrator && function_exists('synthRenderNarratorRoleplayText')) {
                    $profileValue = synthRenderNarratorRoleplayText($profileValue);
                }
                $profileContext[] = "**{$fieldLabel}**: " . $profileValue;
            }
        }

        if (!$isNarrator && is_array($npcData)) {
            $playerSentiment = synthDynamicProfilePlayerSentiment($npcData, $promptNpcName);
            if ($playerSentiment !== null) {
                $profileContext[] = "**Feelings Toward #PLAYER_NAME#**:\n" . $playerSentiment;
            }
        }

        $profileContextString = !empty($profileContext) ? "\n\n* Current Character Profile:\n" . implode("\n\n", $profileContext) : '';

        $request = strtolower($field) === 'personality' ? 'dynamic_personality' : 'dynamic_profile';
        $focus = \Synth\Managers\PromptManager\PromptControls::fixed($request, '', ['{name}' => $promptNpcName]);
        // Build prompt for this specific field
        $head = [
            ["role" => "system", "content" => "You are an assistant. Analyze the dialogue history and character profile to update ONLY the " . ucfirst($field) . " for the character named '$promptNpcName'. $focus"]
        ];

        \Synth\Bootstrap::set('SYNTH_NAME', $npcName); //note none of these prompts will contain #SYNTH_NAME, as the dialogue flow doesnt do this replacement (which may be a bug)
        $prompt = [
            ["role" => "user", "content" => "* Dialogue history:\n" . $historyData . ReplacePlayerNamePlaceholder($profileContextString)],
            ["role" => "user", "content" => "Character name: " . $promptNpcName . "\nCurrent " . ucfirst($field) . ":\n" . ReplacePlayerNamePlaceholder($isNarrator && function_exists('synthRenderNarratorRoleplayText') ? synthRenderNarratorRoleplayText($currentValue) : $currentValue)],
            ["role" => "user", "content" => ReplacePlayerNamePlaceholder($updatePrompt)]
        ];
        
        $contextData = array_merge($head, $prompt);
        if (function_exists('synthApplyNarratorRoleplayNameToContext')) {
            $contextData = synthApplyNarratorRoleplayNameToContext($contextData);
        }
        
        $connector=new \Synth\Core\DbManager\Connectors\LLMConnector();
        $currentConnectorData = $connector->getById(\Synth\Drivers\Llm\ModelSlot::role("CORE_CONNECTOR_PROFILES"));
        if (!$currentConnectorData) throw new RuntimeException('Profile connector unavailable.');
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);
        if (!$prepareOnly) $connector->setOldGlobals($currentConnectorData);

        // Get max tokens from core connector configuration (no hardcoded cap)
        $maxTokens = !empty($currentConnectorData["max_tokens"]) ? (int)$currentConnectorData["max_tokens"] : 4000;
        $override = \Synth\Managers\PromptManager\PromptControls::tokens($request);
        $maxTokens = $override ?? $maxTokens;
        
        if (\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')) {
            if (intval(\Synth\Drivers\Llm\ModelSlot::role('CORE_CONNECTOR_PROFILES'))!==$input['connector_id']) throw new LogicException('Native profile connector changed.');
            \Synth\Bootstrap::setPath('SYNTH_NATIVE_PROFILE_INPUTS', [$npcName, 'prompts', $field], json_encode($contextData,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            if ($prepareOnly) \Synth\Bootstrap::setPath('SYNTH_NATIVE_PROFILE_INPUTS', [$npcName, 'options', $field], ['max_tokens'=>$maxTokens]);
            if (strlen(json_encode(\Synth\Bootstrap::config('SYNTH_NATIVE_PROFILE_INPUTS')[$npcName],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))>1048576) {
                throw new LengthException('Native profile input exceeds its bound before provider dispatch.');
            }
        }
        if ($prepareOnly) return true;
        $connectionHandler = $connector->getConnector($currentConnectorData);
        $tokenOption = $override === null ? 'max_tokens' : 'MAX_TOKENS';
        $buffer=$connectionHandler->fast_request($contextData, [$tokenOption => $maxTokens],"profile");
        synth_profile_assert_write_target(\Synth\Bootstrap::db(),$npcName);
        
        //$connectionHandler->close();
        
        // Clean up the response
        $buffer = trim($buffer);
        
        if (!empty($buffer)) {
            Logger::debug("updateDynamicProfileField: Updated $field for $npcName");
            return $buffer;
        } else {
            Logger::info("updateDynamicProfileField: Empty response for field '$field' for $npcName");
            return false;
        }
        
    } catch (Exception $e) {
        Logger::error("updateDynamicProfileField: Error updating field '$field' for $npcName: " . $e->getMessage());
        if ($prepareOnly) throw $e;
        return false;
    }
}

function saveDynamicProfileUpdates($npcName, $updatedFields, $db, $updateTimeStamp = true, $generationSource = null, ?array $attempt = null) {
    if (\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')) return synth_profile_record_result($db,$npcName,$updatedFields);
    synth_profile_assert_write_target($db,$npcName);
    try {
        return \Synth\Core\Entities\System\NpcProfileRevision::saveGenerated(
            $npcName, $updatedFields, $updateTimeStamp, $generationSource, DataLastKnownGameTS(), $attempt
        );
    } catch (\Throwable $e) {
        Logger::error("saveDynamicProfileUpdates: Error saving updates for $npcName");
        return false;
    }
}

function queueDynamicProfileBatch(array $npcNames, array $gameRequest): string {
    $db = \Synth\Bootstrap::db();

    $npcNames = array_values(array_unique(array_filter(
        array_map(static fn($name) => trim((string)$name), $npcNames),
        static fn($name) => $name !== ''
    )));
    if (empty($npcNames)) {
        throw new InvalidArgumentException('Cannot queue an empty dynamic profile batch');
    }

    $queueData = [
        'timestamp' => time(),
        'npcs' => $npcNames,
        'gameRequest' => $gameRequest,
    ];
    $requestEvent=\Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($requestEvent['protocol_version'] ?? 1)===2) {
        if (empty(\Synth\Bootstrap::claimedRequest()) || ($requestEvent['type'] ?? '')!=='profile_refresh') {
            throw new LogicException('Native profile queue requires its claimed profile refresh.');
        }
        synth_protocol_assert_request_active();
        $bindings=synth_profile_refresh_bindings($db,$requestEvent,true);
        foreach ($npcNames as $name) if (!isset($bindings[$name])) throw new RuntimeException('Native profile batch contains an unbound name.');
        $queueData['native_owner']=$requestEvent;
        $queueData['native_bindings']=array_intersect_key($bindings,array_flip($npcNames));
    } elseif (($requestEvent['protocol_version'] ?? null)===1) {
        $queueData['legacy_protocol_version']=1;
    }
    $encoded = json_encode($queueData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $queueId = 'dynamic_profiles_queue_' . time() . '_' . uniqid();

    if (\Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $queueId, $encoded) === false) {
        throw new RuntimeException('Could not persist the dynamic profile batch');
    }

    return $queueId;
}

function synthPostgresBoolean($value): bool {
    return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
}

function triggerImmediateProfileProcessing(?callable $profileProcessor = null, ?callable $nativePrepare = null, ?callable $nativeGenerate = null): array {
    $db = \Synth\Bootstrap::db();

    $result = [
        'locked' => false,
        'jobs' => 0,
        'npcs' => 0,
        'updated' => 0,
    ];

    $session = new \Synth\Core\DbManager\Dao\SessionControlDao($db);
    $lockRows = $session->tryDynamicProfileLock();
    if (empty($lockRows) || !synthPostgresBoolean($lockRows[0]['acquired'] ?? false)) {
        Logger::debug("triggerImmediateProfileProcessing: Another worker owns the queue lock");
        return $result;
    }

    $result['locked'] = true;
    $profileProcessor = $profileProcessor ?? 'processSingleDynamicProfile';

    try {
        $queueResults = \Synth\Managers\ConfigManager\ConfigManager::shared()->getByPrefix('conf', 'dynamic_profiles_queue_', 5);
        if (empty($queueResults)) {
            Logger::debug("triggerImmediateProfileProcessing: No queue entries found");
            $result['updated']=synth_profile_dispatch_jobs($db,$nativePrepare,$nativeGenerate);
            return $result;
        }

        Logger::info("triggerImmediateProfileProcessing: Processing " . count($queueResults) . " queue entries");

        foreach ($queueResults as $queueRow) {
            $queueId = $queueRow['id'];
            $queueJson = $queueRow['value'];

            $queueData = json_decode($queueJson, true);
            if (is_array($queueData) && isset($queueData['native_owner'])) {
                try {
                    synth_profile_enqueue_batch($db,$queueId,$queueData);
                    $result['jobs']++;
                    $result['npcs']+=count($queueData['npcs']);
                } catch (Throwable $error) {
                    if (synth_profile_origin_rejected($error)) {
                        $owner=$queueData['native_owner'];
                        $state=\Synth\Core\DbManager\Dao\RequestExecutionDao::current($db)->stateOf(strval($owner['session_id'] ?? ''),strval($owner['request_id'] ?? ''));
                        // A just-admitted refresh can be queued before its response completes; keep waiting for it.
                        if ($state!==null && !in_array($state,['claimed','streaming'],true)) {
                            \Synth\Managers\ConfigManager\ConfigManager::shared()->rename('conf', $queueId, 'dynamic_profiles_failed_'.hash('sha256',$queueId));
                        }
                    }
                    Logger::warn('Native profile queue transfer failed; batch retained.');
                }
                continue;
            }
            if (!$queueData || !isset($queueData['npcs']) || !isset($queueData['gameRequest'])) {
                Logger::error("triggerImmediateProfileProcessing: Invalid queue data for $queueId");
                \Synth\Managers\ConfigManager\ConfigManager::shared()->delete('conf', $queueId);
                continue;
            }

            $npcs = is_array($queueData['npcs']) ? $queueData['npcs'] : [];
            $gameRequest = $queueData['gameRequest'];
            Logger::info("triggerImmediateProfileProcessing: Processing " . count($npcs) . " NPCs");

            $successCount = 0;
            $processBatch=static function() use($npcs,$gameRequest,$profileProcessor,&$successCount) {
                foreach ($npcs as $npcName) {
                    try {
                        synth_profile_assert_write_target(\Synth\Bootstrap::db(),$npcName);
                        if ($profileProcessor($npcName, $gameRequest)) {
                            $successCount++;
                            Logger::debug("triggerImmediateProfileProcessing: Updated profile for $npcName");
                        }
                    } catch (Throwable $e) {
                        Logger::error("triggerImmediateProfileProcessing: Error processing $npcName: " . $e->getMessage());
                    }
                }
            };
            try {
                if (isset($queueData['native_owner'])) synth_profile_with_origin($db,$queueData,$processBatch);
                else {
                    // Old native queue payloads lost the snapshot; never reinterpret them as legacy work.
                    $legacyPayload=json_decode(strval($gameRequest[3] ?? ''),true);
                    if (is_array($legacyPayload) && (isset($legacyPayload['native_owner'])
                        || (isset($legacyPayload['session_id']) && ($queueData['legacy_protocol_version'] ?? null)!==1))) {
                        throw new RuntimeException('Unowned legacy-format native profile queue requires a fresh refresh.');
                    }
                    $processBatch();
                }
            } catch (Throwable $error) {
                Logger::warn('Native profile batch rejected: '.$error->getMessage());
            }

            // Keep a job durable until every queued NPC has been attempted.
            \Synth\Managers\ConfigManager\ConfigManager::shared()->delete('conf', $queueId);
            Logger::info("triggerImmediateProfileProcessing: Completed job - updated $successCount of " . count($npcs) . " profiles");
            $result['jobs']++;
            $result['npcs'] += count($npcs);
            $result['updated'] += $successCount;
        }

        $result['updated']+=synth_profile_dispatch_jobs($db,$nativePrepare,$nativeGenerate);
        Logger::info("triggerImmediateProfileProcessing: Total processed: {$result['jobs']} jobs, {$result['npcs']} NPCs");
    } catch (Throwable $e) {
        Logger::error("triggerImmediateProfileProcessing: Fatal error: " . $e->getMessage());
    } finally {
        $session->releaseDynamicProfileLock();
    }

    return $result;
}
?>
