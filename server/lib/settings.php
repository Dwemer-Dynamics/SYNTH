<?php

use Synth\Managers\ConfigManager\CommentChance;

require_once dirname(__DIR__) . '/managers/ConfigManager/CommentChance.php';

// The DAOs this file's statements run through; required here so they load even before the autoloader can find them.
require_once dirname(__DIR__) . '/core/dbmanager/dao/GeneralSettingsDao.php';
require_once dirname(__DIR__) . '/core/dbmanager/dao/NpcRowsDao.php';
require_once dirname(__DIR__) . '/core/dbmanager/dao/TtsConnectorUsageDao.php';

if (!function_exists('synthSettingsDb')) {
    function synthSettingsDb()
    {
        return \Synth\Bootstrap::db() ?? null;
    }
}

if (!function_exists('synthSettingsManagerUsable')) {
    // ConfigManager needs the real legacy session (execQuery and a catalogue connection); lightweight stand-ins keep the SQL path.
    function synthSettingsManagerUsable(): bool
    {
        $db = synthSettingsDb();
        return is_object($db) && method_exists($db, 'execQuery') && method_exists($db, 'getCatalogueSqlConnection');
    }
}

if (!function_exists('synthSettingsManager')) {
    // The ConfigManager over the legacy session; the class itself loads this file, so it is required lazily.
    function synthSettingsManager(): \Synth\Managers\ConfigManager\ConfigManager
    {
        require_once dirname(__DIR__) . '/managers/ConfigManager/ConfigManager.php';
        static $managers = null;
        $managers ??= new \WeakMap();
        $db = synthSettingsDb();
        // One manager per session object, so a page that reads many settings builds one EntityManager.
        return $managers[$db] ??= \Synth\Managers\ConfigManager\ConfigManager::forSession($db);
    }
}

if (!function_exists('synthSettingsStringifyValue')) {
    function synthSettingsStringifyValue($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if ($value === null) {
            return '';
        }

        return strval($value);
    }
}

if (!function_exists('synthSettingsNormalizeScalar')) {
    function synthSettingsNormalizeScalar(string $rawValue, array $definition = [])
    {
        $type = strtolower(trim(strval($definition['type'] ?? 'string')));

        if ($type === 'boolean') {
            $normalized = strtolower(trim($rawValue));
            return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
        }

        if ($type === 'integer' || $type === 'int') {
            return intval($rawValue);
        }

        if ($type === 'number' || $type === 'float' || $type === 'double') {
            return floatval($rawValue);
        }

        if ($type === 'selectmultiple') {
            $decoded = json_decode($rawValue, true);
            return is_array($decoded) ? $decoded : [];
        }

        return $rawValue;
    }
}

if (!function_exists('synthLoadRawConfSchema')) {
    function synthLoadRawConfSchema(): array
    {
        static $schema = null;
        if (is_array($schema)) {
            return $schema;
        }

        $schemaPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . "conf" . DIRECTORY_SEPARATOR . "conf_schema.json";
        $decoded = @json_decode(@file_get_contents($schemaPath), true);
        $schema = is_array($decoded) ? $decoded : [];
        return $schema;
    }
}

if (!function_exists('synthFlattenConfSchema')) {
    function synthFlattenConfSchema(?array $node = null, string $prefix = ''): array
    {
        if ($node === null) {
            $node = synthLoadRawConfSchema();
        }

        $flat = [];
        foreach ($node as $key => $value) {
            if (!is_array($value) || strpos(strval($key), '_') === 0) {
                continue;
            }

            $flatKey = ($prefix === '') ? strval($key) : ($prefix . '@' . strval($key));
            if (array_key_exists('type', $value)) {
                $flat[$flatKey] = $value;
            }

            foreach ($value as $childKey => $childValue) {
                if (strpos(strval($childKey), '_') === 0) {
                    continue;
                }

                if (is_array($childValue) && array_key_exists('type', $childValue)) {
                    $childFlatKey = $flatKey . '@' . strval($childKey);
                    $flat[$childFlatKey] = $childValue;
                } elseif (is_array($childValue)) {
                    $flat = array_merge($flat, synthFlattenConfSchema([$childKey => $childValue], $flatKey));
                }
            }
        }

        return $flat;
    }
}

if (!function_exists('synthGetSchemaDefinition')) {
    function synthGetSchemaDefinition(string $id): array
    {
        static $definitions = null;
        if (!is_array($definitions)) {
            $definitions = synthFlattenConfSchema();
        }

        return $definitions[$id] ?? [];
    }
}

if (!function_exists('synthGetSchemaDescription')) {
    function synthGetSchemaDescription(string $id): string
    {
        $definition = synthGetSchemaDefinition($id);
        return strval($definition['description'] ?? '');
    }
}

if (!function_exists('synthGetManagedGeneralSettingIds')) {
    function synthGetManagedGeneralSettingIds(): array
    {
        return [
            'AUTO_LOCK_PROFILE',
            'CONTEXT_HISTORY',
            'CONTEXT_HISTORY_DIARY',
            'CONTEXT_HISTORY_DYNAMIC_PROFILE',
            'DIARY_COOLDOWN',
            'DYNAMIC_PROFILE',
            'DYNAMIC_PROFILE_FIELDS',
            'AUTOFILL_CUSTOM_PROFILES',
            'AUTOFILL_CUSTOM_PROFILES_TRIGGER',
            'BIOGRAPHY_AUTOFILL_ENABLED',
            'BIOGRAPHY_AUTOFILL_MIN_LINES',
            'NPC_HYPNOSIS_ENABLED',
            'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY',
            'FEATURES@MEMORY_EMBEDDING@ENABLED',
            'FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC',
            'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL',
            'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARYS',
            'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_MIN_EVENTS',
            'FEATURES@MEMORY_EMBEDDING@TXTAI_URL',
            'PROMPT_HEAD',
            'EMOTEMOODS',
            'LOCATION_BLACKLIST',
            'ITEM_BLACKLIST',
            'SHORTER_NEARBY_ITEM_LIST',
            'EVENT_TYPE_FILTER',
            'GROUND_ITEMS_DESCRIPTIONS_ONLY',
            'INVENTORY_ITEMS_DESCRIPTIONS_ONLY',
            'ITEM_AUTO_DESCRIPTIONS_ENABLED',
            'ITEM_AUTO_DESCRIPTIONS_PER_HOUR',
            'HIDE_AMBIENT_COMBAT',
            'PROMPT_TIMESTAMP',
            'COMPACT_NPC_CONTEXT_HISTORY',
            'SHORT_TERM_MEMORY_IN_COMPACT_CHAT',
            'PROMPT_HEAD_MARKDOWN_ENABLED',
            'PROMPT_CONTEXT_OPTIONS',
            'RECHAT_MODE',
            'ENFORCE_STRICT_RECHAT_RESPONSE',
            'CORE_CONNECTOR_PLAYER',
            'CORE_CONNECTOR_SUMMARY',
            'CORE_CONNECTOR_MEDIUMTERM',
            'CORE_CONNECTOR_SCENECLASSIFIER',
            'JEV_ACTIONS_ENABLED',
            'CORE_CONNECTOR_DECISION',
            'JEV_ACTION_TIMEOUT_MS',
            'JEV_ACTION_MIN_CONFIDENCE',
            'TWO_STEP_ACTIONS_ENABLED',
            'CORE_CONNECTOR_TWO_STEP',
            'TWO_STEP_ACTION_TIMEOUT_MS',
            'CORE_CONNECTOR_PROFILES',
            'CORE_CONNECTOR_DIRECTOR',
            'RELLLM_CONNECTOR',
            'NEVER_CLEAR_RELATIONSHIP_DATA',
            'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM',
            'RELATIONSHIP_SYSTEM_ENABLED',
            'RELATIONSHIPS_UPDATE_CHANCE',
            'AUTHORED_RELATIONSHIPS_ENABLED',
            'PRIVATE_THOUGHTS_ENABLED',
            'SCENE_CLASSIFIER_ENABLED',
            'POWER_AWARENESS_ENABLED',
            'CONDITION_CONTEXT_ENABLED',
            'WORLDKNOWLEDGE_CUSTOM',
            'WORLDKNOWLEDGE_INFINIUM',
            'WORLDKNOWLEDGE_AMOUNT',
            'WORLDKNOWLEDGE_RESULT_LIMIT',
            'LOCATION_WORLDKNOWLEDGE',
            'RACE_WORLDKNOWLEDGE',
            'FACTION_WORLDKNOWLEDGE',
            'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK',
            'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS',
            'GLOBAL_ITT_CONNECTOR_ID',
            'VISUAL_CONTEXT_SCENE_TTL_MINUTES',
            'VISUAL_CONTEXT_PROMPT_MAX_CHARS',
            'PIPVISION_IMAGE_QUALITY',
            'PIPVISION_REQUEST_TIMEOUT_SECONDS',
        ];
    }
}

if (!function_exists('synthReadLegacyGlobalValue')) {
    function synthReadLegacyGlobalValue(string $flatId, $default = null)
    {
        if (strpos($flatId, '@') === false) {
            return \Synth\Bootstrap::exists($flatId) ? \Synth\Bootstrap::config($flatId) : $default;
        }

        $parts = explode('@', $flatId);
        $cursor = \Synth\Bootstrap::snapshot();
        foreach ($parts as $part) {
            if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$part];
        }

        return $cursor;
    }
}

if (!function_exists('synthGetManagedGeneralSettingDescriptions')) {
    function synthGetManagedGeneralSettingDescriptions(): array
    {
        $descriptions = [];
        foreach (synthGetManagedGeneralSettingIds() as $id) {
            $description = synthGetSchemaDescription($id);
            if ($description !== '') {
                $descriptions[$id] = $description;
            }
        }

        $descriptions['FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARYS'] = 'Controls whether automatic memory summaries are created by the memory embedding system.';
        $descriptions['PROMPT_CONTEXT_OPTIONS'] = 'Controls which XML-like prompt context sections are included in the final system prompt sent to the LLM. Managed from Global Settings.';
        $descriptions['GLOBAL_STT_CONNECTOR_ID'] = 'Active global STT connector. Only one STT connector is used globally for player speech-to-text.';
        $descriptions['GLOBAL_ITT_CONNECTOR_ID'] = 'Default PipVision connector for untargeted captures and NPCs without a profile vision override.';

        return $descriptions;
    }
}

if (!function_exists('synthPrettySettingLabel')) {
    function synthPrettySettingLabel(string $flatName): string
    {
        $customLabels = [
            'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' => 'Short-Term Memory (Compact)',
            'CORE_CONNECTOR_PLAYER' => 'Reword My Lines Model',
            'CORE_CONNECTOR_AUTO_CHAT' => 'Auto Chat Model',
            'CORE_CONNECTOR_QUEST_PROGRESS' => 'Quest Progress Model',
            'SPEECH_TARGET_AI' => 'AI Voice Targeting',
            'CORE_CONNECTOR_SPEECH_TARGET' => 'Voice Targeting Model',
            'CORE_CONNECTOR_CONVERSATIONS' => 'Who Answers Model',
            'ACTIONS_BACKUP_ALWAYS' => 'Always Use Actions Backup',
            'ACTIONS_SHORT_CHOICES' => 'Shorten Action Choices',
            'RECHAT_AI_PICKS' => 'AI Picks Who Answers',
            'CORE_CONNECTOR_DIARY' => 'Diary Model',
            'FOLLOWER_PROFILE_ID' => 'Follower profile',
            'CORE_CONNECTOR_SUMMARY' => 'Event Summaries Model',
            'CORE_CONNECTOR_MEDIUMTERM' => 'Recollections Model',
            'CORE_CONNECTOR_SCENECLASSIFIER' => 'Scene Mood Model',
            'JEV_ACTIONS_ENABLED' => 'Decision Actions',
            'SINGLE_MODEL_MODE' => 'Single Model Mode',
            'DECISIONS_ENABLED' => 'Enable Decisions',
            'CORE_CONNECTOR_SMALL' => 'Small Tasks Model',
            'CORE_CONNECTOR_LARGE' => 'Large Tasks Model',
            'CORE_CONNECTOR_CHAT_BACKUP' => 'Backup Chat Model',
            'CHAT_BACKUP_AFTER_SECONDS' => 'Switch To Backup After',
            'CORE_CONNECTOR_DECISION' => 'Decision Model',
            'JEV_ACTION_TIMEOUT_MS' => 'Decision Time Budget (ms)',
            'JEV_ACTION_MIN_CONFIDENCE' => 'Decision Minimum Confidence',
            'TWO_STEP_ACTIONS_ENABLED' => 'Use Actions Backup',
            'CORE_CONNECTOR_TWO_STEP' => 'Actions Backup',
            'TWO_STEP_ACTION_TIMEOUT_MS' => 'Actions Backup Time Limit (ms)',
            'COMBAT_DECIDE_FIRST' => 'Combat Orders First',
            'SCENE_CLASSIFIER_ENABLED' => 'Scene Mood',
            'CONDITION_CONTEXT_ENABLED' => 'Condition Awareness',
            'CORE_CONNECTOR_PROFILES' => 'Biography Model',
            'BIOGRAPHY_AUTOFILL_ENABLED' => 'Automatic First Biography',
            'BIOGRAPHY_AUTOFILL_MIN_LINES' => 'Lines Before The First Biography',
            'ITEM_AUTO_DESCRIPTIONS_ENABLED' => 'Automatic Item Descriptions',
            'ITEM_AUTO_DESCRIPTIONS_PER_HOUR' => 'Item Descriptions Per Hour',
            'NPC_HYPNOSIS_ENABLED' => 'NPC Hypnosis',
            'NPC_DRUNK_ENABLED' => 'Drunk NPCs',
            'NPC_DRUNK_DRINKS' => 'Drinks To Get Drunk',
            'NPC_DRUNK_WINDOW_HOURS' => 'Drinking Window (game hours)',
            'NPC_DRUNK_DURATION_HOURS' => 'Drunk Duration (game hours)',
            'NPC_DRUNK_VOICE' => 'Drunk Voice',
            'NPC_DRUNK_STUMBLE' => 'Drunk Stumble',
            'CORE_CONNECTOR_DIRECTOR' => 'Director Model',
            'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM' => 'Lore Lookup Model',
            'WORLDKNOWLEDGE_INFINIUM' => 'World Knowledge Enabled',
            'WORLDKNOWLEDGE_AMOUNT' => 'Lore Topics Per Turn',
            'WORLDKNOWLEDGE_RESULT_LIMIT' => 'Lore Articles Per Turn',
            'LOCATION_WORLDKNOWLEDGE' => 'Always Add Local Lore',
            'RACE_WORLDKNOWLEDGE' => 'Always Add Race Lore',
            'FACTION_WORLDKNOWLEDGE' => 'Always Add Faction Lore',
            'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK' => 'Explicit Request Fallback',
            'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS' => 'Fallback Timeout (ms)',
            'RELLLM_CONNECTOR' => 'Relationship Model',
            'EMOTEMOODS' => 'Reply Emotions',
            'PROMPT_HEAD' => 'Roleplay Guidance',
            'PROMPT_HEAD_MARKDOWN_ENABLED' => 'Markdown Prompt Headings',
            'RELATIONSHIP_SYSTEM_ENABLED' => 'Relationship Changes',
            'POWER_AWARENESS_ENABLED' => 'Power Awareness',
            'HIDE_AMBIENT_COMBAT' => 'Hide Background Fights',
            'GROUND_ITEMS_DESCRIPTIONS_ONLY' => 'Only Described Ground Items',
            'INVENTORY_ITEMS_DESCRIPTIONS_ONLY' => 'Only Described Inventory Items',
            'ITEM_BLACKLIST' => 'Hidden Items',
            'LOCATION_BLACKLIST' => 'Hidden Places',
            'EVENT_TYPE_FILTER' => 'Events NPCs Remember',
            'NPC_GO_TO_DISCOVERED' => 'Travel To Discovered Places',
            'NPC_MEETINGS_ENABLED' => 'NPC Meetings',
            'RECHAT_H' => 'Rechat Rounds',
            'RECHAT_P' => 'Rechat Probability',
            'RECHAT_MODE' => 'Rechat Mode',
            'ENFORCE_STRICT_RECHAT_RESPONSE' => 'Strict Rechat Targeting',
            'RECHAT_ALLOW_ACTIONS' => 'Allow Rechat Actions',
            'CONVERSATIONS_DELAY_SECONDS' => 'Next Conversation Delay',
            'CONVERSATIONS_NEARBY_VOLUME' => 'Nearby Talk Volume',
            'CONVERSATIONS_INTERRUPT' => 'NPCs Interrupt',
            'CONVERSATIONS_TALK_OVER' => 'NPCs Talk Over',
            'CONVERSATIONS_NEARBY_SIZE' => 'Nearby Conversation Size',
            'CONVERSATIONS_YOUR_SIZE' => 'Your Conversation Size',
            'CONVERSATIONS_LINE_GAP' => 'Line Start Gap',
            'CONVERSATIONS_TIMING_VARIATION' => 'Timing Variation',
            'CONVERSATIONS_OVERLAP_CHANCE' => 'Overlap Chance',
            'CONVERSATIONS_OVERLAP_MS' => 'Max Overlap',
            'CONVERSATIONS_VOICES' => 'Simultaneous Voices',
            'CONVERSATIONS_QUIET_SNEAKING' => 'Quiet While Sneaking',
            'CONVERSATIONS_CANCEL_COMBAT' => 'Cancel On Player Combat',
            'CONVERSATIONS_BACKGROUND' => 'Background Conversations',
            'CONVERSATIONS_REPLIES_AT_ONCE' => 'Concurrent AI Requests',
            'REPLY_LANGUAGE' => 'Reply Language',
            'ACTIONS_FAMILY_LINES' => 'One Prompt Line Per Action Group',
            'REPLY_IN_VOICE_LANGUAGE' => 'Match Voice Language',
            'TTS_VOICE_SOUNDS' => 'Voice Sounds',
            'TTS_BUILTIN_PRONUNCIATIONS' => 'Built-In Pronunciations',
            'SILENT_LINES_VOICE' => 'Voice Silent Game Lines',
            'SILENT_LINES_SCOPE' => 'Lines To Voice',
            'SILENT_LINES_WAIT' => 'Unready Line Wait',
            'SILENT_LINES_HOLD_CHOICE' => 'Hold Next Choice',
            'SPEECH_OPEN_MIC' => 'Open Mic',
            'SPEECH_OPEN_MIC_NPC_POLICY' => 'While NPCs Speak',
            'SPEECH_OPEN_MIC_COMBAT_PAUSE' => 'Pause In Combat',
            'SPEECH_OPEN_MIC_END_DELAY' => 'Pause Before Sending',
            'SPEECH_OPEN_MIC_MIN_SPEECH' => 'Shortest Speech',
            'SPEECH_OPEN_MIC_SENSITIVITY' => 'Voice Sensitivity',
            'SPEECH_OPEN_MIC_PER_MINUTE' => 'Lines Per Minute Limit',
            'SPEECH_ECHO_GUARD' => 'Ignore NPC Echo',
            'SPEECH_FILLER_FILTER' => 'Ignore Phantom Phrases',
            'RPG_COMMENTS_RULES' => 'Per-Event Chance And Wait',
            'RPG_COMMENTS_NPC_WAIT_SECONDS' => 'Per-NPC Event Comment Wait',
            'RPG_COMMENTS_MIN_GAP_SECONDS' => 'Gap Between Unprompted Lines',
            'RPG_COMMENTS_MAX_PER_10_MINUTES' => 'Unprompted Line Limit',
            'RPG_COMMENTS_QUEST_WAIT_SECONDS' => 'Quest Comment Wait',
            'COMBAT_BARK_COOLDOWN' => 'Combat Callout Wait',
            'GROUP_ORDER_LIMIT' => 'Companions Per Group Order',
            'SHORTER_NEARBY_ITEM_LIST' => 'Group Matching Items',
            'SMALL_GAMEPLAY_EVENTS' => 'Record Small Gameplay Events',
            'PLAYER_CONSUME_REPEAT_SECONDS' => 'Same Chem Or Food Counts Once Within',
            'HARVEST_REPEAT_SECONDS' => 'Same Plant Counts Once Within',
            'WORLD_EVENTS_IGNORED' => 'Small Gameplay Events',
            'PICKUP_MIN_CAPS' => 'Record Pickups Worth At Least',
            'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY' => 'Focus Chat Context',
            'CONTEXT_HISTORY_MAX_TOKENS' => 'History Size Cap',
            'GLOBAL_STT_CONNECTOR_ID' => 'Speech Recognition',
            'GLOBAL_ITT_CONNECTOR_ID' => 'Vision Model',
            'VISUAL_CONTEXT_SCENE_TTL_MINUTES' => 'PipVision Scene Lifetime',
            'VISUAL_CONTEXT_PROMPT_MAX_CHARS' => 'PipVision Prompt Limit',
            'PIPVISION_IMAGE_QUALITY' => 'PipVision Image Quality',
            'VISION_BACKGROUND_PLACES' => 'Background Place Descriptions',
            'VISION_BACKGROUND_NPCS' => 'Background NPC Descriptions',
            'PIPVISION_REQUEST_TIMEOUT_SECONDS' => 'PipVision Request Timeout',
            'PLAYER_CONSUME_HISTORY' => 'Companions Notice Chems and Food',
            'NOTABLE_KILL_RACES' => 'Notable Kill Races',
            'FEATURES@MEMORY_EMBEDDING@ENABLED' => 'Recall Old Memories',
            'FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC' => 'Use MiniMe',
            'FEATURES@MEMORY_EMBEDDING@TXTAI_URL' => 'MiniMe Address',
            'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARYS' => 'Memory Summaries',
            'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL' => 'Time Per Summary',
            'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_MIN_EVENTS' => 'Events Per Summary',
            'FIRST_MEETING_EXCHANGES' => 'First-Meeting Length',
            'GAME_START_DATE' => 'Game Start Date',
            'PROMPT_TIMESTAMP' => 'History Time Labels',
            'PROMPT_TIMESTAMP_EXACT' => 'Exact Dates In Labels',
            'COMPACT_NPC_CONTEXT_HISTORY' => 'History Style',
            'CONTEXT_HISTORY' => 'History Length',
            'CONTEXT_HISTORY_DIARY' => 'Events Read Per Diary Entry',
            'CONTEXT_HISTORY_DYNAMIC_PROFILE' => 'Events Read Per Update',
            'DYNAMIC_PROFILE_MIN_EVENTS' => 'Events Before A Scheduled Update',
            'DYNAMIC_PROFILE_SKIP_BELOW_EVENTS' => 'Skip Updates With Fewer Events Than',
            'DYNAMIC_PROFILE_MAX_TOKENS' => 'Text Read Per Update',
            'DYNAMIC_PROFILE_INTERVAL_HOURS' => 'Time Between Updates',
            'BRIDGING_MEMORIES' => 'Bridging Memories (Line By Line)',
            'SHORT_TERM_MEMORY_SCENES' => 'Short-Term Memory Scenes',
            'MEMORY_RECALL_LIMIT' => 'Memories Recalled Per Reply',
            'MIDDLE_TERM_MEMORY_ENABLED' => 'Recollections',
            'MIDDLE_TERM_MEMORY_MIN_MEMORIES' => 'Memories Per Refresh',
            'SAVE_ROLLBACK_PROMPT_DAYS' => 'Ask On Loads Older Than',
            'SAVED_TIMELINES_KEPT' => 'Saved Timelines Per Playthrough',
            'NEVER_CLEAR_RELATIONSHIP_DATA' => 'Keep Relationships On Reload',
            'LOCATION_VICINITY' => 'Name The Current Place',
            'LOCATION_BESIDE_METRES' => 'Near Distance',
            'LOCATION_NEAR_METRES' => 'Surroundings Distance',
            'NPC_PERCEPTION_ENABLED' => 'NPC Sight',
            'NPC_PERCEPTION_REMEMBER' => 'Remember Notable Sights',
            'NPC_PERCEPTION_MAX_AGE_SECONDS' => 'Sight Stays Current For',
            'NPC_VIEW_PICTURE_MODE' => 'NPC View Picture',
            'NPC_VIEW_PICTURE_COOLDOWN_MINUTES' => 'View Picture Cooldown',
            'NPC_VIEW_PICTURES_PER_HOUR' => 'View Pictures Per Hour',
            'DYNAMIC_PROFILE' => 'Default On For NPCs',
            'DYNAMIC_PROFILE_FIELDS' => 'Dynamic Profile Fields',
            'DIARY_COOLDOWN' => 'Time Between Diary Entries',
            'AUTO_DIARY_ENABLED' => 'Auto Diary',
            'AUTO_DIARY_WAIT_ENABLED' => 'Auto Diary Wait',
            'AUTO_DIARY_NEARBY_ENABLED' => 'Nearby Waits & Sleeps',
            'WORLDKNOWLEDGE_RUMORS_IN_PROMPT' => 'Rumors An NPC Mentions',
            'WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS' => 'Rumor Age Limit',
            'AUTHORED_RELATIONSHIPS_ENABLED' => 'Authored Relationships',
            'BGL_ENABLED' => 'Background Life',
        ];
        if (isset($customLabels[$flatName])) {
            return $customLabels[$flatName];
        }
        if (strpos($flatName, 'FEATURES@MEMORY_EMBEDDING@') === 0) {
            $parts = explode('@', $flatName);
            $last = end($parts) ?: $flatName;
            return ucwords(str_replace('_', ' ', strtolower(trim($last))));
        }

        $parts = explode('@', $flatName);
        $prettyParts = [];
        foreach ($parts as $part) {
            $prettyParts[] = ucwords(str_replace('_', ' ', strtolower(trim($part))));
        }
        return implode(' -> ', $prettyParts);
    }
}

if (!function_exists('synthGetOverrideableGeneralSettingCategory')) {
    function synthGetOverrideableGeneralSettingCategory(string $flatId): string
    {
        if (
            strpos($flatId, 'PIPVISION_') === 0
            || strpos($flatId, 'VISUAL_CONTEXT_') === 0
            || $flatId === 'GLOBAL_ITT_CONNECTOR_ID'
        ) {
            return 'PipVision';
        }

        if (in_array($flatId, ['WORLDKNOWLEDGE_INFINIUM', 'WORLDKNOWLEDGE_AMOUNT', 'WORLDKNOWLEDGE_RESULT_LIMIT', 'LOCATION_WORLDKNOWLEDGE', 'RACE_WORLDKNOWLEDGE', 'FACTION_WORLDKNOWLEDGE', 'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK', 'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS', 'WORLDKNOWLEDGE_CUSTOM', 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM'], true)) {
            return 'World Knowledge';
        }

        if (
            strpos($flatId, 'PROMPT_') === 0
            || in_array($flatId, ['EMOTEMOODS', 'LOCATION_BLACKLIST', 'ITEM_BLACKLIST', 'EVENT_TYPE_FILTER'], true)
        ) {
            return 'Prompt';
        }

        if (strpos($flatId, 'JEV_ACTION') === 0 || strpos($flatId, 'TWO_STEP_ACTION') === 0 || in_array($flatId, ['CORE_CONNECTOR_TWO_STEP', 'CHAT_BACKUP_AFTER_SECONDS', 'SINGLE_MODEL_MODE', 'DECISIONS_ENABLED', 'ACTIONS_BACKUP_ALWAYS', 'ACTIONS_SHORT_CHOICES', 'SPEECH_TARGET_AI'], true)) return 'Global Connectors';

        if (strpos($flatId, 'RECHAT') === 0) {
            return 'Rechat';
        }

        if (strpos($flatId, 'FEATURES@MEMORY_EMBEDDING@') === 0) {
            return 'Memory';
        }

        if (
            strpos($flatId, 'CORE_CONNECTOR_') === 0
            || in_array($flatId, ['RELLLM_CONNECTOR', 'GLOBAL_STT_CONNECTOR_ID'], true)
        ) {
            return 'Global Connectors';
        }

        if (
            in_array($flatId, [
                'GROUND_ITEMS_DESCRIPTIONS_ONLY',
                'INVENTORY_ITEMS_DESCRIPTIONS_ONLY',
                'ITEM_AUTO_DESCRIPTIONS_ENABLED',
                'ITEM_AUTO_DESCRIPTIONS_PER_HOUR',
                'HIDE_AMBIENT_COMBAT',
                'POWER_AWARENESS_ENABLED',
                'CONDITION_CONTEXT_ENABLED',
                'SCENE_CLASSIFIER_ENABLED',
                'RELATIONSHIP_SYSTEM_ENABLED',
            ], true)
        ) {
            return 'Context';
        }

        return 'Misc';
    }
}

if (!function_exists('synthGetSelectOptionsForOverrideSetting')) {
    function synthGetSelectOptionsForOverrideSetting(string $flatId): array
    {
        $db = synthSettingsDb();
        if (!$db) {
            return [];
        }

        $connectorDaos = [
            'GLOBAL_STT_CONNECTOR_ID' => \Synth\Core\DbManager\Dao\SttConnectorDao::class,
            'GLOBAL_ITT_CONNECTOR_ID' => \Synth\Core\DbManager\Dao\IttConnectorDao::class,
        ];
        if (strpos($flatId, 'CORE_CONNECTOR_') === 0 || $flatId === 'RELLLM_CONNECTOR') {
            $connectorDaos[$flatId] = \Synth\Core\DbManager\Dao\LlmConnectorDao::class;
        }

        if (!isset($connectorDaos[$flatId])) {
            return [];
        }

        try {
            $rows = $connectorDaos[$flatId]::current($db)->settingOptions();
        } catch (\Throwable $e) {
            return [];
        }

        $values = [];
        $valueLabels = [];
        foreach ((array)$rows as $row) {
            $id = strval($row['id'] ?? '');
            if ($id === '') {
                continue;
            }

            $values[] = $id;
            $valueLabels[$id] = strval($row['option_label'] ?? $id);
        }

        return [
            'values' => $values,
            'value_labels' => $valueLabels,
        ];
    }
}

if (!function_exists('synthGetGlobalOnlySettingIds')) {
    // Their consumers read the general scope of core_config_setting directly rather than the runtime globals, so a profile
    // or NPC override would be stored but never applied. They are edited on the global pages only.
    function synthGetGlobalOnlySettingIds(): array
    {
        return [
            'GLOBAL_STT_CONNECTOR_ID',
            'GLOBAL_ITT_CONNECTOR_ID',
            'CORE_CONNECTOR_DIARY',
            'SINGLE_MODEL_MODE',
            'DECISIONS_ENABLED',
            'CORE_CONNECTOR_SMALL',
            'CORE_CONNECTOR_LARGE',
            'CORE_CONNECTOR_CHAT_BACKUP',
            'CHAT_BACKUP_AFTER_SECONDS',
            'CORE_CONNECTOR_AUTO_CHAT',
            'CORE_CONNECTOR_QUEST_PROGRESS',
            'SPEECH_TARGET_AI',
            'CORE_CONNECTOR_SPEECH_TARGET',
            'CORE_CONNECTOR_CONVERSATIONS',
            'ACTIONS_BACKUP_ALWAYS',
            'ACTIONS_SHORT_CHOICES',
            'RECHAT_AI_PICKS',
            'FOLLOWER_PROFILE_ID',
            'NEVER_CLEAR_RELATIONSHIP_DATA',
            'PROMPT_CONTEXT_OPTIONS',
            'PIPVISION_IMAGE_QUALITY',
            'PIPVISION_REQUEST_TIMEOUT_SECONDS',
            'VISUAL_CONTEXT_PROMPT_MAX_CHARS',
            'VISUAL_CONTEXT_SCENE_TTL_MINUTES',
        ];
    }
}

if (!function_exists('synthDescribeInheritedSettings')) {
    // What an override would replace for each catalog key, mirroring the runtime order: stored global row,
    // then a profile metadata value that CoreProfile::setOldGlobals applies (not null or ''). With an NPC row,
    // NpcMaster::setOldGlobalsFromCurrentNpcData then applies the emote_moods and prompt_head fields and the
    // NPC metadata (not null, '' or []) before extended_data, so those replace the profile and global values.
    function synthDescribeInheritedSettings(array $catalog, ?array $profileRow = null, ?array $npcRow = null): array
    {
        $profileMetadata = [];
        if (is_array($profileRow)) {
            $decoded = json_decode(strval($profileRow['metadata'] ?? '{}'), true);
            $profileMetadata = is_array($decoded) ? $decoded : [];
        }
        $profileLabel = is_array($profileRow) ? trim(strval($profileRow['label'] ?? '')) : '';
        if ($profileLabel === '' && is_array($profileRow)) {
            $profileLabel = 'Profile ' . intval($profileRow['id'] ?? 0);
        }

        $npcMetadata = [];
        $npcFields = [];
        if (is_array($npcRow)) {
            $decoded = json_decode(strval($npcRow['metadata'] ?? '{}'), true);
            $npcMetadata = is_array($decoded) ? $decoded : [];
            foreach (['REMOVE_ASTERISKS_FROM_PLAYER_INPUT', 'REMOVE_ASTERISKS_FROM_NPC_OUTPUT', 'INLINE_NARRATION_MODE',
                'REMOVE_PLAYER_AUTOCHAT_ASTERISKS', 'READ_PLAYER_ACTIONS_AS_TYPED', 'PRESERVE_ASTERISKS_IN_CONTEXT'] as $narratorKey) {
                unset($npcMetadata[$narratorKey]);
            }
            $moods = $npcRow['emote_moods'] ?? null;
            if ($moods !== null && !empty(trim(strval($moods)))) {
                $npcFields['EMOTEMOODS'] = ['NPC Emote Moods field', $moods];
            }
            $head = $npcRow['prompt_head'] ?? null;
            if ($head !== null && trim(strval($head)) !== '') {
                $npcFields['PROMPT_HEAD'] = ['NPC Prompt Head field', $head];
            }
        }

        $inherited = [];
        foreach ($catalog as $id => $entry) {
            $value = $profileMetadata[$id] ?? null;
            $npcValue = $npcMetadata[$id] ?? null;
            if (array_key_exists($id, $npcMetadata) && (!empty($npcValue) || is_numeric($npcValue) || is_bool($npcValue))) {
                $inherited[$id] = ['scope' => 'npc_metadata', 'source' => 'NPC metadata', 'value' => $npcValue];
            } elseif (isset($npcFields[$id])) {
                $inherited[$id] = ['scope' => 'npc_field', 'source' => $npcFields[$id][0], 'value' => $npcFields[$id][1]];
            } elseif ($value !== null && $value !== '') {
                $inherited[$id] = ['scope' => 'profile', 'source' => $profileLabel, 'value' => $value];
            } elseif (($entry['global_value'] ?? null) !== null) {
                $inherited[$id] = ['scope' => 'global', 'source' => 'Global', 'value' => $entry['global_value']];
            } else {
                $inherited[$id] = ['scope' => 'config', 'source' => 'Server config', 'value' => null];
            }
        }
        return $inherited;
    }
}

if (!function_exists('synthGetOverrideableGeneralSettingsCatalog')) {
    function synthGetOverrideableGeneralSettingsCatalog(): array
    {
        $descriptions = synthGetManagedGeneralSettingDescriptions();
        $rowMap = [];
        foreach (synthGetAllGeneralSettings() as $row) {
            $id = strval($row['id'] ?? '');
            if ($id !== '') {
                $rowMap[$id] = $row;
            }
        }

        $candidateIds = array_values(array_unique(array_merge(
            synthGetManagedGeneralSettingIds(),
            array_keys($rowMap)
        )));

        $profileNativeIds = [
            'RECHAT_H',
            'RECHAT_P',
            'RECHAT_ALLOW_ACTIONS',
        ];
        $managedIds = array_flip(synthGetManagedGeneralSettingIds());
        $globalOnlyIds = array_flip(synthGetGlobalOnlySettingIds());

        $catalog = [];
        foreach ($candidateIds as $id) {
            if (in_array($id, $profileNativeIds, true) || isset($globalOnlyIds[$id])) {
                continue;
            }

            $definition = synthGetSchemaDefinition($id);
            if (!isset($managedIds[$id]) && empty($definition)) {
                continue;
            }

            $type = strtolower(trim(strval($definition['type'] ?? '')));
            if ($type === '') {
                $currentValue = strval($rowMap[$id]['value'] ?? '');
                if (in_array(strtolower($currentValue), ['true', 'false'], true)) {
                    $type = 'boolean';
                } elseif ($currentValue !== '' && preg_match('/^-?\d+$/', $currentValue)) {
                    $type = 'integer';
                } else {
                    $type = 'string';
                }
            }

            if ($type === 'selectmultiple') {
                continue;
            }

            if (in_array($type, ['int'], true)) {
                $type = 'integer';
            } elseif (in_array($type, ['float', 'double'], true)) {
                $type = 'number';
            } elseif ($type === 'url') {
                $type = 'string';
            }

            $entry = [
                'type' => $type,
                'description' => trim(strval($rowMap[$id]['description'] ?? ($descriptions[$id] ?? synthGetSchemaDescription($id)))),
                'category' => synthGetOverrideableGeneralSettingCategory($id),
                'ui_label' => synthPrettySettingLabel($id),
                // Stored global value, or null when no row exists and the server configuration applies.
                'global_value' => isset($rowMap[$id]) ? strval($rowMap[$id]['value'] ?? '') : null,
            ];

            if (!empty($definition['values']) && is_array($definition['values'])) {
                $entry['values'] = array_map('strval', $definition['values']);
            }

            $selectOptions = synthGetSelectOptionsForOverrideSetting($id);
            if (!empty($selectOptions['values'])) {
                $entry['type'] = 'select';
                $entry['values'] = $selectOptions['values'];
                $entry['value_labels'] = $selectOptions['value_labels'];
            }

            $catalog[$id] = $entry;
        }

        ksort($catalog);
        return $catalog;
    }
}

if (!function_exists('synthGetPromptContextOptionCatalog')) {
    function synthGetPromptContextOptionCatalog(): array
    {
        return [
            'enabled_sections' => [
                'roleplay_instructions' => [
                    'label' => '<roleplay_instructions>',
                    'description' => 'Core roleplay rules, system preamble, and scene-director framing.',
                ],
                'world' => [
                    'label' => '<world>',
                    'description' => 'Current location, weather, date, and time context.',
                ],
                'knowledge' => [
                    'label' => '<knowledge>',
                    'description' => 'Injected WorldKnowledge or lore knowledge for the active subject.',
                ],
                'available_actions_list' => [
                    'label' => '<available_actions_list>',
                    'description' => 'Available in-game actions the actor may choose from.',
                ],
                'nearby_actors' => [
                    'label' => '<nearby_actors>',
                    'description' => 'Nearby NPCs, creatures, and party members in the current scene.',
                ],
                'actors_nearby' => [
                    'label' => '<actors_nearby>',
                    'description' => 'Compact nearby actor list generated from current scene awareness.',
                ],
                'group_descriptions' => [
                    'label' => '<group_descriptions>',
                    'description' => 'Faction and group descriptions for nearby actors.',
                ],
                'nearby_items' => [
                    'label' => '<nearby_items>',
                    'description' => 'Ground items and item descriptions near the actor.',
                ],
                'adventuring_party' => [
                    'label' => '<adventuring_party>',
                    'description' => 'Companion-party framing and who counts as part of the active group.',
                ],
                'points_of_interest' => [
                    'label' => '<points_of_interest>',
                    'description' => 'Nearby doors, passages, and notable destinations.',
                ],
                'scene_notes' => [
                    'label' => '<scene_notes>',
                    'description' => 'Temporary director or rolemaster scene notes.',
                ],
                'paralinguistic_tags' => [
                    'label' => '<paralinguistic_tags>',
                    'description' => 'TTS-specific paralinguistic tag guidance when enabled.',
                ],
            ],
            'enabled_world_details' => [
                'worldspace' => [
                    'label' => '<worldspace>',
                    'description' => 'Which map you are on.',
                ],
                'location' => [
                    'label' => '<location>',
                    'description' => 'The current place.',
                ],
                'weather' => [
                    'label' => '<weather>',
                    'description' => 'The current weather.',
                ],
                'date' => [
                    'label' => '<date>',
                    'description' => 'The in-game date.',
                ],
                'time' => [
                    'label' => '<time>',
                    'description' => 'The in-game time of day.',
                ],
                'interior' => [
                    'label' => '<interior>',
                    'description' => 'Whether you are inside or outside.',
                    'default_enabled' => false,
                ],
                'place' => [
                    'label' => '<place>',
                    'description' => 'What kind of place it is, and what it belongs to.',
                    'default_enabled' => false,
                ],
                'nearby_places' => [
                    'label' => '<nearby_places>',
                    'description' => 'The discovered places nearest to you.',
                    'default_enabled' => false,
                ],
                'named_place' => [
                    'label' => '<named_place>',
                    'description' => 'The place you named that you are standing in.',
                    'default_enabled' => false,
                ],
                'location_about' => [
                    'label' => '<location_about>',
                    'description' => 'Your own description of this location.',
                    'default_enabled' => false,
                ],
            ],
            'enabled_character_subsections' => [
                'basic_summary' => [
                    'label' => '<basic_summary>',
                    'description' => 'Core background summary or short biography.',
                ],
                'groups' => [
                    'label' => '<groups>',
                    'description' => 'Faction membership summary inside the character sheet.',
                ],
                'personality' => [
                    'label' => '<personality>',
                    'description' => 'Behavioral traits, psychology, and temperament.',
                ],
                'relationships' => [
                    'label' => '<relationships>',
                    'description' => 'Named relationships and relevant social ties.',
                ],
                'occupation' => [
                    'label' => '<occupation>',
                    'description' => 'Job, societal role, or current profession.',
                ],
                'skills' => [
                    'label' => '<skills>',
                    'description' => 'Narrative skills, talents, and expertise.',
                ],
                'rpg_skills' => [
                    'label' => '<rpg_skills>',
                    'description' => 'RPG-style skill proficiencies and levels.',
                ],
                'speech_style' => [
                    'label' => '<speech_style>',
                    'description' => 'Speaking style and communication habits.',
                ],
                'goals' => [
                    'label' => '<goals>',
                    'description' => 'Current ambitions, motivations, and long-term aims.',
                ],
                'middle_term_memory' => [
                    'label' => '<middle_term_memory>',
                    'description' => 'Recollections built from many older memories.',
                ],
                'group' => [
                    'label' => '<group>',
                    'description' => 'Profile-level group membership prompt fragment.',
                ],
                'storyline_starring' => [
                    'label' => '<storyline_starring>',
                    'description' => 'Quest or storyline currently starring this actor.',
                ],
                'quest_topics' => [
                    'label' => '<quest_topics>',
                    'description' => 'Quest topics this actor specifically knows about.',
                ],
            ],
            'enabled_appearance_subsections' => [
                'appearance' => [
                    'label' => '<appearance>',
                    'description' => 'Physical appearance and identifying features.',
                ],
                'equipment' => [
                    'label' => '<equipment>',
                    'description' => 'Currently equipped gear and worn items.',
                ],
                'target_equipment' => [
                    'label' => '<target_equipment>',
                    'description' => 'Equipment summary for the current dialogue target when available.',
                ],
                'nearby_equipment' => [
                    'label' => '<nearby_equipment>',
                    'description' => 'What the other people present visibly wear and wield (flat only). Off by default.',
                    'default_enabled' => false,
                ],
                'inventory' => [
                    'label' => '<inventory>',
                    'description' => 'Inventory listing.',
                ],
                'current_activity' => [
                    'label' => '<activity>',
                    'description' => 'What the actor is doing.',
                ],
                'current_condition' => [
                    'label' => '<condition>',
                    'description' => 'Health, action points, karma, visible condition, and player survival needs.',
                ],
            ],
            'enabled_general_subsections' => [
                'active_quests' => [
                    'label' => '<active_quests>',
                    'description' => 'Current active quest list.',
                ],
            ],
            'enabled_extra_sections' => [
                'player_character' => [
                    'label' => '<player_character>',
                    'description' => 'Your character\'s background, from the Player page.',
                ],
                'in_sight' => [
                    'label' => '<in_sight>',
                    'description' => 'What the NPC can see from where it stands.',
                ],
                'action_outcomes' => [
                    'label' => '<action_outcomes>',
                    'description' => 'What came of the NPC\'s own recent actions.',
                ],
                'combat' => [
                    'label' => '<combat>',
                    'description' => 'Who is fighting whom.',
                ],
                'enemy_awareness' => [
                    'label' => '<enemy_awareness>',
                    'description' => 'Enemies the NPC knows about in a fight.',
                ],
                'npc_tasks' => [
                    'label' => '<npc_tasks>',
                    'description' => 'The NPC\'s own plans, routine and remembered places.',
                ],
                'background_life' => [
                    'label' => '<background_life>',
                    'description' => 'What the NPC did, thought and wrote away from you.',
                ],
                'gameplay_knowledge' => [
                    'label' => '<gameplay_knowledge>',
                    'description' => 'How the NPC knows the people present, and news it has heard.',
                ],
                'authored_quests' => [
                    'label' => '<authored_quests>',
                    'description' => 'Your AI quests this NPC takes part in.',
                ],
                'quest_progress' => [
                    'label' => '<quest_progress>',
                    'description' => 'Your quest history, for the Narrator.',
                ],
                'quest_memory' => [
                    'label' => '<quest_memory>',
                    'description' => 'Quest steps a companion saw happen.',
                ],
                'latest_diary_entry' => [
                    'label' => '<latest_diary_entry>',
                    'description' => 'The NPC\'s newest diary entry, where its profile allows it.',
                ],
                'drunk' => [
                    'label' => '<drunk>',
                    'description' => 'That the NPC is drunk, and how it shows.',
                ],
            ],
            'enabled_added_sections' => [
                'first_meeting' => [
                    'label' => '<first_meeting>',
                    'description' => 'That the NPC has barely talked with you. Needs First-Meeting Length.',
                ],
                'nearby_audience_observation' => [
                    'label' => '<nearby_audience_observation>',
                    'description' => 'Who the game saw near you when you spoke.',
                ],
                'nearby_actor_states' => [
                    'label' => '<nearby_actor_states>',
                    'description' => 'The health, activity and belongings of people nearby.',
                ],
                'nearby_public_profiles' => [
                    'label' => '<nearby_public_profiles>',
                    'description' => 'What everyone knows about saved NPCs nearby.',
                ],
                'world_state' => [
                    'label' => '<world_state>',
                    'description' => 'The scene details the game sent with your line.',
                ],
                'current_observed_equipment' => [
                    'label' => '<current_observed_equipment>',
                    'description' => 'What you and the NPC wear and hold right now.',
                ],
                'character_form_context' => [
                    'label' => '<character_form_context>',
                    'description' => 'How characters who cannot talk normally, or hide who they are, should answer.',
                ],
            ],
            'enabled_nearby_actor_subsections' => [
                'basic_summary' => [
                    'label' => 'Basic summary',
                    'description' => 'Nearby actor profile summary or short biography.',
                ],
                'appearance' => [
                    'label' => 'Appearance',
                    'description' => 'Nearby actor physical appearance and visible traits.',
                ],
                'equipment' => [
                    'label' => 'Equipment',
                    'description' => 'Nearby actor currently equipped gear and worn items.',
                ],
                'equipment_descriptions' => [
                    'label' => 'Equipment descriptions',
                    'description' => 'Adds item descriptions to nearby actor equipment when available.',
                ],
                'current_activity' => [
                    'label' => 'Current activity',
                    'description' => 'What nearby actors are currently doing.',
                ],
                'power_awareness' => [
                    'label' => 'Power awareness',
                    'description' => 'Relative strength assessment for nearby actors when power awareness is enabled.',
                ],
                'factions' => [
                    'label' => 'Factions',
                    'description' => 'Faction names and group descriptions for nearby actors.',
                ],
                'custom_state' => [
                    'label' => 'Plugin state',
                    'description' => 'Custom plugin state attached to nearby actor profile lines.',
                ],
            ],
        ];
    }
}

if (!function_exists('synthGetDefaultPromptContextOptions')) {
    function synthGetDefaultPromptContextOptions(): array
    {
        $catalog = synthGetPromptContextOptionCatalog();
        $defaults = [];
        foreach ($catalog as $bucket => $options) {
            $defaults[$bucket] = array_keys(array_filter($options,
                static fn(array $option): bool => ($option['default_enabled'] ?? true) !== false));
        }

        return $defaults;
    }
}

if (!function_exists('synthNormalizePromptContextOptions')) {
    function synthNormalizePromptContextOptions($rawOptions): array
    {
        $catalog = synthGetPromptContextOptionCatalog();
        $defaults = synthGetDefaultPromptContextOptions();

        if (is_string($rawOptions) && trim($rawOptions) !== '') {
            $decoded = json_decode($rawOptions, true);
            if (is_array($decoded)) {
                $rawOptions = $decoded;
            }
        }

        if (!is_array($rawOptions)) {
            return $defaults;
        }

        $appearanceSubsectionIds = [
            'appearance',
            'equipment',
            'inventory',
            'current_activity',
            'current_condition',
        ];
        $normalized = [];
        foreach ($defaults as $bucket => $defaultIds) {
            $hasBucket = array_key_exists($bucket, $rawOptions);
            $rawIds = $hasBucket ? $rawOptions[$bucket] : $defaultIds;
            if (
                !$hasBucket
                && $bucket === 'enabled_appearance_subsections'
                && isset($rawOptions['enabled_character_subsections'])
                && is_array($rawOptions['enabled_character_subsections'])
            ) {
                $characterIds = array_values(array_filter($rawOptions['enabled_character_subsections'], 'is_string'));
                $rawIds = $defaultIds;
                foreach ($appearanceSubsectionIds as $subsectionId) {
                    if (!in_array($subsectionId, $characterIds, true)) {
                        $rawIds = array_values(array_diff($rawIds, [$subsectionId]));
                    }
                }
            }
            if ($hasBucket && !is_array($rawIds)) {
                $rawIds = [];
            } elseif (!$hasBucket && !is_array($rawIds)) {
                $rawIds = $defaultIds;
            }

            $allowedIds = array_keys($catalog[$bucket] ?? []);
            $enabled = [];
            foreach ($rawIds as $id) {
                if (!is_string($id)) continue;
                if ($bucket === 'enabled_sections' && $id === 'traveling_party') {
                    $id = 'adventuring_party';
                }
                if ($id !== '' && in_array($id, $allowedIds, true) && !in_array($id, $enabled, true)) {
                    $enabled[] = $id;
                }
            }
            if (
                $hasBucket
                && $bucket === 'enabled_sections'
                && in_array('actors_nearby', $allowedIds, true)
                && !in_array('actors_nearby', $enabled, true)
            ) {
                $enabled[] = 'actors_nearby';
            }

            $normalized[$bucket] = $hasBucket
                ? $enabled
                : (!empty($enabled) ? $enabled : $defaultIds);
        }

        return $normalized;
    }
}

if (!function_exists('synthGetPromptContextOptions')) {
    function synthGetPromptContextOptions(): array
    {
        $rawValue = synthGetGeneralSetting('PROMPT_CONTEXT_OPTIONS', '');
        return synthNormalizePromptContextOptions($rawValue);
    }
}

if (!function_exists('synthPromptContextOptionEnabled')) {
    function synthPromptContextOptionEnabled(string $bucket, string $id): bool
    {
        $options = synthGetPromptContextOptions();
        $enabled = $options[$bucket] ?? [];
        return in_array($id, $enabled, true);
    }
}

if (!function_exists('synthGetGeneralSettingRowLegacy')) {
    function synthGetGeneralSettingRowLegacy(string $id): array
    {
        $db = synthSettingsDb();
        if (!$db) {
            return [];
        }

        $safeId = trim($id);
        if ($safeId === '') {
            return [];
        }

        return \Synth\Core\DbManager\Dao\GeneralSettingsDao::current($db)->legacyRow($safeId);
    }
}

if (!function_exists('synthGetGeneralSettingRow')) {
    function synthGetGeneralSettingRow(string $id): array
    {
        if (!synthSettingsManagerUsable()) {
            return synthGetGeneralSettingRowLegacy($id);
        }

        // Thin hook over ConfigManager (managers/ConfigManager); the row shape is the legacy one.
        if (!synthSettingsDb() || trim($id) === '') {
            return [];
        }

        foreach (synthSettingsManager()->all('general') as $row) {
            if ($row['id'] === trim($id)) {
                return $row;
            }
        }
        return [];
    }
}

if (!function_exists('synthGetGeneralSetting')) {
    function synthGetGeneralSetting(string $id, string $default = ''): string
    {
        $row = synthGetGeneralSettingRow($id);
        if (!$row) {
            return $default;
        }

        return strval($row['value'] ?? $default);
    }
}

if (!function_exists('synthGetGeneralSettingBool')) {
    function synthGetGeneralSettingBool(string $id, bool $default = false): bool
    {
        $value = synthGetGeneralSetting($id, $default ? 'true' : 'false');
        return (bool)synthSettingsNormalizeScalar($value, ['type' => 'boolean']);
    }
}

if (!function_exists('synthGetGeneralSettingInt')) {
    function synthGetGeneralSettingInt(string $id, int $default = 0): int
    {
        $value = synthGetGeneralSetting($id, strval($default));
        return intval(synthSettingsNormalizeScalar($value, ['type' => 'integer']));
    }
}

if (!function_exists('synthGetGeneralSettingFloat')) {
    function synthGetGeneralSettingFloat(string $id, float $default = 0.0): float
    {
        $value = synthGetGeneralSetting($id, strval($default));
        return floatval(synthSettingsNormalizeScalar($value, ['type' => 'number']));
    }
}

if (!function_exists('synthGetAllGeneralSettingsLegacy')) {
    function synthGetAllGeneralSettingsLegacy(): array
    {
        $db = synthSettingsDb();
        if (!$db) {
            return [];
        }

        try {
            $rows = \Synth\Core\DbManager\Dao\GeneralSettingsDao::current($db)->legacyRows();
        } catch (\Throwable $e) {
            return [];
        }

        return is_array($rows) ? $rows : [];
    }
}

if (!function_exists('synthGetAllGeneralSettings')) {
    function synthGetAllGeneralSettings(): array
    {
        if (!synthSettingsManagerUsable()) {
            return synthGetAllGeneralSettingsLegacy();
        }

        if (!synthSettingsDb()) {
            return [];
        }

        try {
            return synthSettingsManager()->all('general');
        } catch (\Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('synthSetGeneralSettingLegacy')) {
    function synthSetGeneralSettingLegacy(string $id, $value, ?string $description = null): bool
    {
        $db = synthSettingsDb();
        if (!$db) {
            return false;
        }

        $safeId = trim($id);
        if ($safeId === '') {
            return false;
        }

        return \Synth\Core\DbManager\Dao\GeneralSettingsDao::current($db)->legacyUpsert($safeId, synthSettingsStringifyValue($value), $description);
    }
}

if (!function_exists('synthSetGeneralSetting')) {
    function synthSetGeneralSetting(string $id, $value, ?string $description = null): bool
    {
        if (!synthSettingsManagerUsable()) {
            return synthSetGeneralSettingLegacy($id, $value, $description);
        }

        if (!synthSettingsDb()) {
            return false;
        }

        try {
            return synthSettingsManager()->set('general', $id, $value, $description);
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('synthSetGeneralSettingDescription')) {
    function synthSetGeneralSettingDescription(string $id, string $description): bool
    {
        $db = synthSettingsDb();
        if (!$db) {
            return false;
        }

        $safeId = trim($id);
        if ($safeId === '') {
            return false;
        }

        return \Synth\Core\DbManager\Dao\GeneralSettingsDao::current($db)->legacyUpsertDescription($safeId, $description);
    }
}

if (!function_exists('synthGeneralSettingsToRuntimeGlobals')) {
    function synthGeneralSettingsToRuntimeGlobals(array $rows): void
    {
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }

            $flatId = strval($row['id']);
            $rawValue = strval($row['value'] ?? '');
            // Preserve nonnumeric legacy text for the two existing readers with different invalid-value rules.
            $normalizedValue = isset(CommentChance::LABELS[$flatId])
                && ($flatId !== CommentChance::SHARED || is_numeric($rawValue))
                ? CommentChance::stored($flatId, $rawValue)
                : synthSettingsNormalizeScalar($rawValue, synthGetSchemaDefinition($flatId));

            if (strpos($flatId, '@') === false) {
                \Synth\Bootstrap::set($flatId, $normalizedValue);
                continue;
            }

            $parts = explode('@', $flatId);
            synthAssignNestedGlobalValueToGlobals($parts, $normalizedValue);
        }
    }
}

if (!function_exists('synthAssignNestedGlobalValueToGlobals')) {
    function synthAssignNestedGlobalValueToGlobals(array $parts, $value): void
    {
        if (empty($parts)) {
            return;
        }

        $rootKey = strval(array_shift($parts));
        if ($rootKey === '') {
            return;
        }

        if (empty($parts)) {
            \Synth\Bootstrap::set($rootKey, $value);
            return;
        }

        if (!\Synth\Bootstrap::has($rootKey) || !is_array(\Synth\Bootstrap::config($rootKey))) {
            \Synth\Bootstrap::set($rootKey, []);
        }

        $cursor =& \Synth\Bootstrap::ref($rootKey);
        $lastIndex = count($parts) - 1;
        foreach ($parts as $index => $part) {
            $part = strval($part);
            if ($part === '') {
                return;
            }

            if ($index === $lastIndex) {
                $cursor[$part] = $value;
                return;
            }

            if (!isset($cursor[$part]) || !is_array($cursor[$part])) {
                $cursor[$part] = [];
            }
            $cursor =& $cursor[$part];
        }
    }
}

if (!function_exists('synthApplyOverrideValueToGlobals')) {
    function synthApplyOverrideValueToGlobals(string $rawKey, $value): bool
    {
        $rawKey = trim($rawKey);
        if ($rawKey === '') {
            return false;
        }

        $schemaKey = strpos($rawKey, '@') !== false
            ? $rawKey
            : str_replace(' ', '@', $rawKey);
        $path = explode('@', $schemaKey);
        if (!\Synth\Core\DbManager\Connectors\LLMConnector::allowsProfileOverride($path)) {
            return false;
        }
        $definition = synthGetSchemaDefinition($schemaKey);
        if (!empty($definition)) {
            $value = synthSettingsNormalizeScalar(synthSettingsStringifyValue($value), $definition);
        } elseif ($value === 'true') {
            $value = true;
        } elseif ($value === 'false') {
            $value = false;
        }

        synthAssignNestedGlobalValueToGlobals($path, $value);
        return true;
    }
}

if (!function_exists('synthAssignNestedGlobalValue')) {
    function synthAssignNestedGlobalValue(array &$target, array $parts, $value, int $index = 0): void
    {
        $part = strval($parts[$index] ?? '');
        if ($part === '') {
            return;
        }

        if ($index >= (count($parts) - 1)) {
            $target[$part] = $value;
            return;
        }

        if (!isset($target[$part]) || !is_array($target[$part])) {
            $target[$part] = [];
        }

        synthAssignNestedGlobalValue($target[$part], $parts, $value, $index + 1);
    }
}

if (!function_exists('synthLoadGeneralSettingsIntoGlobals')) {
    function synthLoadGeneralSettingsIntoGlobals(): void
    {
        try {
            $rows = synthGetAllGeneralSettings();
        } catch (\Throwable $e) {
            $rows = [];
        }

        if (!empty($rows)) {
            synthGeneralSettingsToRuntimeGlobals($rows);
        }
    }
}

if (!function_exists('synthLoadActiveSttConnectorIntoGlobals')) {
    function synthLoadActiveSttConnectorIntoGlobals(): void
    {
        $connectorId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        if ($connectorId <= 0) {
            return;
        }

        if (!class_exists(\Synth\Core\DbManager\Connectors\STTConnector::class)) {
            }

        $connector = new \Synth\Core\DbManager\Connectors\STTConnector();
        try {
            $row = $connector->getById($connectorId);
        } catch (\Throwable $e) {
            $row = [];
        }
        if ($row) {
            $connector->setOldGlobals($row);
        }
    }
}

if (!function_exists('synthLoadActiveIttConnectorIntoGlobals')) {
    function synthLoadActiveIttConnectorIntoGlobals(): void
    {
        $connectorId = synthGetGeneralSettingInt('GLOBAL_ITT_CONNECTOR_ID', 0);
        if ($connectorId <= 0) {
            return;
        }

        if (!class_exists(\Synth\Core\DbManager\Connectors\ITTConnector::class)) {
            }

        try {
            $row = (new \Synth\Core\DbManager\Connectors\ITTConnector())->getById($connectorId);
        } catch (Throwable $e) {
            $row = null;
        }
        if ($row) {
            (new \Synth\Core\DbManager\Connectors\ITTConnector())->setOldGlobals($row);
        }
    }
}

if (!function_exists('synthResolvePreferredTtsConnectorRow')) {
    function synthResolvePreferredTtsConnectorRow(string $driver = ''): ?array
    {
        if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
            }

        $connector = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $normalizedDriver = $driver !== '' ? $connector->normalizeDriverValue($driver) : '';
        $rows = $connector->readAll();
        if (!is_array($rows) || empty($rows)) {
            return null;
        }

        if ($normalizedDriver !== '') {
            $rows = array_values(array_filter($rows, static function ($row) use ($connector, $normalizedDriver) {
                return $connector->normalizeDriverValue($row['driver'] ?? '') === $normalizedDriver;
            }));
            if (empty($rows)) {
                return null;
            }
        }

        $profileUsageMap = [];
        try {
            $usageRows = \Synth\Core\DbManager\Dao\TtsConnectorUsageDao::current(\Synth\Bootstrap::db())->profileCounts();
            foreach ($usageRows as $usageRow) {
                $profileUsageMap[intval($usageRow['tts_connector_id'] ?? 0)] = intval($usageRow['c'] ?? 0);
            }
        } catch (\Throwable $e) {
        }

        $playerConnectorId = 0;
        try {
            $playerRow = \Synth\Core\DbManager\Dao\TtsConnectorUsageDao::current(\Synth\Bootstrap::db())->playerConnectorRow();
            if (is_array($playerRow)) {
                $playerConnectorId = intval($playerRow['value'] ?? 0);
            }
        } catch (\Throwable $e) {
        }

        usort($rows, static function ($a, $b) use ($profileUsageMap, $playerConnectorId) {
            $aId = intval($a['id'] ?? 0);
            $bId = intval($b['id'] ?? 0);

            $aIsPlayer = ($aId > 0 && $aId === $playerConnectorId) ? 1 : 0;
            $bIsPlayer = ($bId > 0 && $bId === $playerConnectorId) ? 1 : 0;
            if ($aIsPlayer !== $bIsPlayer) {
                return $bIsPlayer <=> $aIsPlayer;
            }

            $aUsage = $profileUsageMap[$aId] ?? 0;
            $bUsage = $profileUsageMap[$bId] ?? 0;
            if ($aUsage !== $bUsage) {
                return $bUsage <=> $aUsage;
            }

            $aLabel = strtolower(trim(strval($a['label'] ?? '')));
            $bLabel = strtolower(trim(strval($b['label'] ?? '')));
            if ($aLabel !== $bLabel) {
                return $aLabel <=> $bLabel;
            }

            return $aId <=> $bId;
        });

        return $connector->getById(intval($rows[0]['id'] ?? 0)) ?: null;
    }
}

if (!function_exists('synthLoadPreferredTtsConnectorIntoGlobals')) {
    function synthLoadPreferredTtsConnectorIntoGlobals(string $driver = ''): void
    {
        if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
            }

        $row = synthResolvePreferredTtsConnectorRow($driver);
        if (!$row) {
            return;
        }

        $connector = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $connector->setOldGlobals($row);
    }
}

if (!function_exists('synthEnsureTtsConnectorGlobals')) {
    function synthEnsureTtsConnectorGlobals(string $driver): void
    {
        if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
            }

        $connector = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $normalizedDriver = $connector->normalizeDriverValue($driver);
        if ($normalizedDriver === '') {
            return;
        }

        $currentDriver = $connector->normalizeDriverValue(\Synth\Bootstrap::config("TTSFUNCTION") ?? '');
        $providerKey = $connector->getProviderKeyFromDriver($normalizedDriver);
        $hasProviderGlobals = ($providerKey !== '' && !empty(\Synth\Bootstrap::config('TTS')[$providerKey]) && is_array(\Synth\Bootstrap::config("TTS")[$providerKey]));
        if ($currentDriver === $normalizedDriver && $hasProviderGlobals) {
            return;
        }

        synthLoadPreferredTtsConnectorIntoGlobals($normalizedDriver);
    }
}

if (!function_exists('synthLoadPlayerNameIntoGlobals')) {
    function synthLoadPlayerNameIntoGlobals(): void
    {
        if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
            }

        try {
            $player = new \Synth\Core\DbManager\Settings\Player();
            $playerNameFromTable = $player->get('player_name');
            if ($playerNameFromTable !== null && $playerNameFromTable !== '') {
                \Synth\Bootstrap::set('PLAYER_NAME', $playerNameFromTable);
                return;
            }
        } catch (\Throwable $e) {
        }

        $db = synthSettingsDb();
        if (!$db) {
            return;
        }

        try {
            $playerNameFromDb = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'PLAYER_NAME')];
        } catch (\Throwable $e) {
            $playerNameFromDb = [];
        }

        if ($playerNameFromDb && !empty($playerNameFromDb['value'])) {
            \Synth\Bootstrap::set('PLAYER_NAME', $playerNameFromDb['value']);
        }
    }
}

if (!function_exists('synthLoadNarratorSettingsIntoGlobals')) {
    function synthLoadNarratorSettingsIntoGlobals(bool $seedMissing = true): void
    {
        try {
            $narrator = new \Synth\Core\DbManager\Settings\Narrator();
            $narrator->loadIntoGlobals($seedMissing);
        } catch (\Throwable $e) {
        }
    }
}

if (!function_exists('synthNormalizeDetectedPlayerName')) {
    function synthNormalizeDetectedPlayerName($candidateName): ?string
    {
        if (!is_string($candidateName)) return null;
        $candidate = trim($candidateName);
        $candidate = trim($candidate, " \t\r\n\"'{}[]()");
        $candidate = preg_replace('/\s+/u', ' ', $candidate);
        $candidate = is_string($candidate) ? trim($candidate) : '';
        if ($candidate === '') return null;

        $invalid = [
            'The Narrator',
            'Player',
            'Sole Survivor',
            'Prisoner',
            'Unknown',
            'Unknown Player',
            'null',
            'none',
            '{}',
            '[]',
        ];
        foreach ($invalid as $placeholder) {
            if (strcasecmp($candidate, $placeholder) === 0) {
                return null;
            }
        }

        if (strlen($candidate) > 80) {
            return null;
        }

        return $candidate;
    }
}

if (!function_exists('synthSeedMissingManagedGeneralSettings')) {
    function synthSeedMissingManagedGeneralSettings(): array
    {
        $result = [
            'inserted' => 0,
            'normalized' => 0,
            'missing' => [],
        ];
        $managedDescriptions = synthGetManagedGeneralSettingDescriptions();
        $missingValue = new \stdClass();
        $fallbacks = [
            'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM' => 0,
            'RELATIONSHIP_SYSTEM_ENABLED' => true,
            'PROMPT_CONTEXT_OPTIONS' => synthGetDefaultPromptContextOptions(),
        ];

        foreach (synthGetManagedGeneralSettingIds() as $settingId) {
            $existingRow = synthGetGeneralSettingRow($settingId);
            if ($existingRow) {
                if ($settingId === 'PROMPT_CONTEXT_OPTIONS') {
                    $normalized = synthNormalizePromptContextOptions(strval($existingRow['value'] ?? ''));
                    $normalizedValue = synthSettingsStringifyValue($normalized);
                    if ($normalizedValue !== strval($existingRow['value'] ?? '')) {
                        $description = $managedDescriptions[$settingId] ?? synthGetSchemaDescription($settingId);
                        if (!synthSetGeneralSetting($settingId, $normalized, $description)) {
                            $result['missing'][] = $settingId;
                        } else {
                            $result['normalized']++;
                        }
                    }
                }
                continue;
            }

            $definition = synthGetSchemaDefinition($settingId);
            $value = synthReadLegacyGlobalValue($settingId, $missingValue);
            if ($value === $missingValue) {
                if (array_key_exists('default', $definition)) {
                    $value = $definition['default'];
                } elseif (array_key_exists($settingId, $fallbacks)) {
                    $value = $fallbacks[$settingId];
                } else {
                    $result['missing'][] = $settingId;
                    continue;
                }
            }

            $description = $managedDescriptions[$settingId] ?? synthGetSchemaDescription($settingId);
            if (!synthSetGeneralSetting($settingId, $value, $description)) {
                $result['missing'][] = $settingId;
                continue;
            }
            $result['inserted']++;
        }

        return $result;
    }
}

if (!function_exists('synthExtractPlayerNameFromGamePayload')) {
    function synthExtractPlayerNameFromGamePayload($payload): ?string
    {
        if (is_array($payload)) {
            foreach (['player_name', 'playerName', 'player', 'name', 'Name'] as $key) {
                if (array_key_exists($key, $payload)) {
                    if (!is_scalar($payload[$key])) {
                        continue;
                    }
                    $candidate = synthNormalizeDetectedPlayerName(strval($payload[$key]));
                    if ($candidate !== null) {
                        return $candidate;
                    }
                }
            }
            foreach (['player', 'identity'] as $key) {
                if (isset($payload[$key]) && is_array($payload[$key])) {
                    $candidate = synthExtractPlayerNameFromGamePayload($payload[$key]);
                    if ($candidate !== null) {
                        return $candidate;
                    }
                }
            }
            return null;
        }

        if (!is_string($payload)) {
            return null;
        }

        $raw = trim($payload);
        if ($raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return synthExtractPlayerNameFromGamePayload($decoded);
        }

        foreach ([
            '/(?:^|[,|\s])(?:player_name|playerName|player|name|Name)\s*:\s*"([^"]+)"/u',
            "/(?:^|[,|\s])(?:player_name|playerName|player|name|Name)\s*:\s*'([^']+)'/u",
            '/(?:^|[,|\s])(?:player_name|playerName|player|name|Name)\s*:\s*([^,|]+)/u',
        ] as $pattern) {
            if (preg_match($pattern, $raw, $matches)) {
                $candidate = synthNormalizeDetectedPlayerName(strval($matches[1]));
                if ($candidate !== null) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}

if (!function_exists('synthMaybeSyncPlayerNameFromGamePayload')) {
    function synthMaybeSyncPlayerNameFromGamePayload($payload): bool
    {
        $candidate = synthExtractPlayerNameFromGamePayload($payload);
        return $candidate !== null ? synthMaybeSyncPlayerName($candidate) : false;
    }
}

if (!function_exists('synthMaybeSyncPlayerName')) {
    // Self-heal core_player.player_name when game's player differs from configured name.
    // Trusted only when candidate is non-empty, not a placeholder, and not in core_npc_master.
    function synthMaybeSyncPlayerName($candidateName): bool
    {
        $candidate = synthNormalizeDetectedPlayerName($candidateName);
        if ($candidate === null) return false;

        $current = trim((string)(\Synth\Bootstrap::config("PLAYER_NAME") ?? ''));
        if ($current !== '' && strcasecmp($current, $candidate) === 0) return false;

        static $cache = [];
        $key = strtolower($candidate);
        if (array_key_exists($key, $cache)) return $cache[$key];

        if (!\Synth\Bootstrap::has('db') || !is_object(\Synth\Bootstrap::db())) {
            $cache[$key] = false;
            return false;
        }

        try {
            $row = \Synth\Core\DbManager\Dao\NpcRowsDao::current(\Synth\Bootstrap::db())->withName($candidate);
            if ($row) {
                $cache[$key] = false;
                return false;
            }
        } catch (\Throwable $e) {
            $cache[$key] = false;
            return false;
        }

        if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
            }

        try {
            $player = new \Synth\Core\DbManager\Settings\Player();
            $player->set('player_name', $candidate);
            \Synth\Bootstrap::set('PLAYER_NAME', $candidate);
            Logger::info("[SYNTH] Auto-synced player_name: '{$current}' -> '{$candidate}'");
            $cache[$key] = true;
            return true;
        } catch (\Throwable $e) {
            Logger::warn("[SYNTH] synthMaybeSyncPlayerName failed: " . $e->getMessage());
            $cache[$key] = false;
            return false;
        }
    }
}

?>
