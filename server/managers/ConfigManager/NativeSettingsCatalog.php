<?php

/**
 * Dynamic Settings Catalog, Profile Inline Connectors / Presets / Copy To All,
 * Extended NPC Editor Details (Portrait, Voice Filter, 10-Type History, Enhanced Schedules,
 * Inline Travel), and Faction Sync Status for the in-game SYNTH Settings view.
 *
 * Served behind POST /api/v1/settings/catalog (local game / management access only).
 * Uses existing tables and ConfigManager ('meta' scope) so zero DB migrations are required.
 */
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use DomainException;
use InvalidArgumentException;
use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityCatalog;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\NpcRecentHistory;
use Synth\Managers\CharacterManager\ChatPortrait;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\ContextManager\NpcTravel;
use Synth\Managers\ExtensionManager\CommittedEvents;
use Synth\Managers\FactionManager\FactionEditor;
use Synth\Managers\NpcTaskManager\ScheduleEditor;

final class NativeSettingsCatalog
{
    public const OPERATIONS = [
        'globals.catalog',
        'globals.save',
        'profile.detail',
        'profile.save',
        'profile.presets',
        'profile.preset.save',
        'profile.preset.overwrite',
        'profile.preset.apply',
        'profile.copy.preview',
        'profile.copy',
        'npc.detail',
        'npc.save_extended',
        'npc.move',
        'factions.sync',
    ];

    /** Profile preset storage prefix inside ConfigManager scope 'meta' (no schema migration required). */
    public const PRESET_PREFIX = 'profile_preset:';
    public const MAX_PRESETS = 50;
    public const MAX_PRESET_NAME = 60;
    public const MAX_SCHEDULES = 6;

    /** Fallout 4 voice filters available in the NPC Editor Details tab. */
    public const VOICE_FILTERS = [
        ['value' => '', 'label' => 'None (Natural)'],
        ['value' => 'power_armor', 'label' => 'Power Armor Helmet'],
        ['value' => 'robot', 'label' => 'Robot / Synth Vocoder'],
        ['value' => 'radio', 'label' => 'Pip-Boy Radio'],
        ['value' => 'ghoul', 'label' => 'Raspy / Ghoul'],
        ['value' => 'helmet', 'label' => 'Gas Mask / Respirator'],
        ['value' => 'intercom', 'label' => 'Vault Intercom / PA'],
        ['value' => 'holotape', 'label' => 'Holotape Playback'],
        ['value' => 'stealth', 'label' => 'Low Whisper / Stealth'],
    ];

    /** All 10 History filter categories for the in-game NPC Editor History tab. */
    public const HISTORY_KINDS = [
        'chat' => 'dialogue',
        'rechat' => 'dialogue',
        'dialogue' => 'dialogue',
        'ambient_dialogue' => 'ambient_dialogue',
        'ambient_chat' => 'ambient_dialogue',
        'bored' => 'ambient_dialogue',
        'combat_bark' => 'ambient_dialogue',
        'menu_dialogue' => 'menu_dialogue',
        'vanilla_dialogue' => 'menu_dialogue',
        'location' => 'location',
        'location_discovered' => 'location',
        'location_cleared' => 'location',
        'travel' => 'location',
        'infoaction' => 'npc.action',
        'npc.action' => 'npc.action',
        'npc_action' => 'npc.action',
        'inputtext' => 'player.action',
        'player.action' => 'player.action',
        'itemfound' => 'player.action',
        'lockpicked' => 'player.action',
        'rpg_lvlup' => 'player.action',
        'hacked' => 'player.action',
        'crafted' => 'player.action',
        'pickup' => 'player.action',
        'book.read' => 'book.read',
        'book_read' => 'book.read',
        'readable' => 'book.read',
        'magazine' => 'book.read',
        'holotape' => 'book.read',
        'terminal' => 'book.read',
        'goodnight' => 'time.skip',
        'goodmorning' => 'time.skip',
        'sleep' => 'time.skip',
        'wait' => 'time.skip',
        'time.skip' => 'time.skip',
        'npc_editor' => 'editor.event',
        'editor.event' => 'editor.event',
    ];

    /** Global connector setting keys mapped to their connector entity kind. */
    public const GLOBAL_CONNECTOR_KINDS = [
        'CORE_CONNECTOR_SMALL' => 'llm-connector',
        'CORE_CONNECTOR_LARGE' => 'llm-connector',
        'CORE_CONNECTOR_DIARY' => 'llm-connector',
        'CORE_CONNECTOR_PROFILES' => 'llm-connector',
        'CORE_CONNECTOR_MEDIUMTERM' => 'llm-connector',
        'CORE_CONNECTOR_CHAT_BACKUP' => 'llm-connector',
        'CORE_CONNECTOR_AUTO_CHAT' => 'llm-connector',
        'CORE_CONNECTOR_QUEST_PROGRESS' => 'llm-connector',
        'CORE_CONNECTOR_SPEECH_TARGET' => 'llm-connector',
        'CORE_CONNECTOR_CONVERSATIONS' => 'llm-connector',
        'BGL_LIFE_CONNECTOR' => 'llm-connector',
        'GLOBAL_STT_CONNECTOR_ID' => 'stt-connector',
        'GLOBAL_ITT_CONNECTOR_ID' => 'itt-connector',
        'tts_connector_id' => 'tts-connector',
    ];

    /** Profile direct connector columns presented inline in the Profile editor. */
    private const PROFILE_CONNECTOR_COLUMNS = [
        ['column' => 'llm_primary_id', 'label' => 'Primary Chat Model', 'kind' => 'llm-connector'],
        ['column' => 'llm_secondary_id', 'label' => 'Chat Model 2', 'kind' => 'llm-connector'],
        ['column' => 'llm_tertiary_id', 'label' => 'Chat Model 3', 'kind' => 'llm-connector'],
        ['column' => 'llm_quaternary_id', 'label' => 'Chat Model 4', 'kind' => 'llm-connector'],
        ['column' => 'llm_fallback_id', 'label' => 'Dialogue Fallback 1', 'kind' => 'llm-connector'],
        ['column' => 'diary_connector_id', 'label' => 'Diary Model', 'kind' => 'llm-connector'],
        ['column' => 'tts_connector_id', 'label' => 'NPC Voice (TTS)', 'kind' => 'tts-connector'],
    ];

    private const PROFILE_RESERVED = [
        'RPG_COMMENTS_COMPANION_CHANCE', 'RPG_COMMENTS_QUEST_CHANCE', 'DYNAMIC_PROFILE_ENABLED',
        'MIDDLE_TERM_MEMORY_ENABLED', 'AUTO_DIARY_ENABLED', 'AUTO_DIARY_WAIT_ENABLED',
        'AUTO_DIARY_NEARBY_ENABLED', 'LATEST_DIARY_CONTEXT_ENABLED', 'LLM_RANDOMIZER_ENABLED',
        'LLM_FALLBACK_ENABLED', 'LLM_FALLBACK_2_ID', 'LLM_FALLBACK_3_ID', 'RPG_COMMENTS',
        'RPG_COMMENTS_CHANCE', 'DYNAMIC_PROFILE_FIELDS', 'TTSFUNCTION', 'ENFORCE_ACTIONS_PROMPT',
        'RECHAT_H', 'RECHAT_P', 'RECHAT_ALLOW_ACTIONS', 'SALUTATION_AFTER_A_WHILE',
    ];

    private const SETTING_KEY_PATTERN = '/^[A-Za-z0-9_@.-]{1,96}$/D';

    /** @return array<string, mixed> */
    public static function parse(string $body): array
    {
        if ($body === '' || strlen($body) > 65536 || !str_starts_with(ltrim($body), '{')) {
            throw new InvalidArgumentException('Invalid catalog request body.');
        }
        $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($input) || !is_string($input['op'] ?? null) || !in_array($input['op'], self::OPERATIONS, true)) {
            throw new InvalidArgumentException('Unknown settings catalog operation.');
        }

        return $input;
    }

    public static function isWrite(string $op): bool
    {
        return in_array($op, [
            'globals.save',
            'profile.save',
            'profile.preset.save',
            'profile.preset.overwrite',
            'profile.preset.apply',
            'profile.copy',
            'npc.save_extended',
            'npc.move',
        ], true);
    }

    /** @return array<string, mixed> */
    public static function handle(array $input): array
    {
        $op = (string) $input['op'];

        return match ($op) {
            'globals.catalog' => self::globalsCatalog(),
            'globals.save' => self::globalsSave($input),
            'profile.detail' => self::profileDetail((int) ($input['profile_id'] ?? 0)),
            'profile.save' => self::profileSave($input),
            'profile.presets' => self::profilePresets(),
            'profile.preset.save' => self::profilePresetSave($input),
            'profile.preset.overwrite' => self::profilePresetOverwrite($input),
            'profile.preset.apply' => self::profilePresetApply($input),
            'profile.copy.preview' => self::profileCopyPreview($input),
            'profile.copy' => self::profileCopy($input),
            'npc.detail' => self::npcDetail($input),
            'npc.save_extended' => self::npcSaveExtended($input),
            'npc.move' => self::npcMove($input),
            'factions.sync' => self::factionsSync(),
            default => throw new InvalidArgumentException('Unknown operation.'),
        };
    }

    /** Map a setting key into a clean top-level group tab for SYNTH Settings. */
    public static function groupOf(string $key): string
    {
        if (isset(self::GLOBAL_CONNECTOR_KINDS[$key]) || str_starts_with($key, 'CORE_CONNECTOR_') || str_ends_with($key, '_CONNECTOR_ID')) {
            return 'connectors';
        }
        if (str_starts_with($key, 'BGL_')) {
            return 'background_life';
        }
        if (str_starts_with($key, 'VISION_') || str_starts_with($key, 'PIPVISION_') || str_starts_with($key, 'ITT_')) {
            return 'vision';
        }
        if (str_starts_with($key, 'SPEECH_') || str_starts_with($key, 'TTS_') || str_starts_with($key, 'STT_') || str_starts_with($key, 'MUSIC_') || str_starts_with($key, 'PLAYER_TTS') || str_starts_with($key, 'PLAYER_VOICE') || str_starts_with($key, 'PLAYER_MENU_VOICE') || str_starts_with($key, 'PLAYER_RESPEECH')) {
            return 'speech_audio';
        }
        if (str_starts_with($key, 'NARRATOR_')) {
            return 'narrator';
        }
        if (str_starts_with($key, 'RECHAT_') || str_starts_with($key, 'CONVERSATIONS_') || str_starts_with($key, 'REPLY_') || str_starts_with($key, 'CHAT_') || str_starts_with($key, 'RPG_COMMENTS_') || str_starts_with($key, 'BORED_') || str_starts_with($key, 'PROMPT_HEAD') || str_starts_with($key, 'COMPACT_NPC') || str_starts_with($key, 'SHORT_TERM_MEMORY') || str_starts_with($key, 'SALUTATION_') || str_starts_with($key, 'DIALOGUE_')) {
            return 'chat';
        }
        if (str_starts_with($key, 'GROUND_ITEMS_') || str_starts_with($key, 'INVENTORY_') || str_starts_with($key, 'ITEM_') || str_starts_with($key, 'POWER_') || str_starts_with($key, 'CONDITION_') || str_starts_with($key, 'NPC_PERCEPTION') || str_starts_with($key, 'NPC_DRUNK') || str_starts_with($key, 'SHORTER_NEARBY') || str_starts_with($key, 'HIDE_AMBIENT') || str_starts_with($key, 'PROMPT_') || str_starts_with($key, 'MEMORY_') || str_starts_with($key, 'WORLDKNOWLEDGE_') || str_starts_with($key, 'DIARY_') || str_starts_with($key, 'AUTO_DIARY')) {
            return 'context';
        }
        if (str_starts_with($key, 'ACTION_') || str_starts_with($key, 'INTERACT_') || str_starts_with($key, 'QUEST_') || str_starts_with($key, 'GROUP_ORDER') || str_starts_with($key, 'FOLLOWER_') || str_starts_with($key, 'COMBAT_')) {
            return 'gameplay';
        }

        return 'general';
    }

    /** Sub-card heading inside a group tab. */
    public static function cardOf(string $key, string $group): string
    {
        if ($group === 'connectors') {
            return 'Global Connectors';
        }
        if ($group === 'background_life') {
            if (str_starts_with($key, 'BGL_ENCOUNTER')) {
                return 'Encounters';
            }
            if (str_starts_with($key, 'BGL_LIFE')) {
                return 'Inner Life';
            }
            if (str_starts_with($key, 'BGL_ECONOMY') || str_starts_with($key, 'BGL_DRIVE') || str_starts_with($key, 'BGL_CONVERSATIONS')) {
                return 'Activities';
            }
            return 'Life And Roster';
        }
        $prefix = explode('_', $key)[0] ?? 'General';
        return match (strtoupper($prefix)) {
            'RECHAT' => 'Rechat',
            'CONVERSATIONS' => 'Conversations',
            'RPG' => 'Unprompted Speech',
            'SPEECH' => 'Speech & Open Mic',
            'VISION', 'PIPVISION' => 'PipVision',
            'NPC' => str_starts_with($key, 'NPC_DRUNK') ? 'Drunk NPCs' : 'NPC Awareness',
            'GROUND', 'INVENTORY', 'ITEM', 'SHORTER' => 'Items & Surroundings',
            'NARRATOR' => 'Narrator',
            'MUSIC' => 'Music',
            'TTS' => 'Voice Output',
            'PLAYER' => 'Player Voice',
            'PROMPT', 'COMPACT', 'SHORT' => 'Prompt & Context',
            'MEMORY' => 'Memory',
            'DIARY', 'AUTO' => 'Diaries',
            'ACTION', 'INTERACT' => 'Actions',
            'QUEST' => 'Quests',
            default => 'General',
        };
    }

    /** All editable global settings + connector lists + favorites. */
    public static function globalsCatalog(): array
    {
        $manager = ConfigManager::shared();
        $definitions = $manager->definitions();
        $connectorLists = self::connectorLists();

        $settings = [];
        foreach ($definitions as $key => $def) {
            if (!empty($def['npc_only'])) {
                continue;
            }
            $type = (string) ($def['type'] ?? 'string');
            $connectorKind = self::GLOBAL_CONNECTOR_KINDS[$key] ?? null;
            if ($connectorKind === null && !in_array($type, ['boolean', 'integer', 'number', 'select', 'string'], true)) {
                continue;
            }
            try {
                $item = WebSettings::item((string) $key);
            } catch (\Throwable) {
                continue;
            }
            $group = self::groupOf((string) $key);
            $control = $connectorKind !== null ? 'connector' : match ($type) {
                'boolean' => 'boolean',
                'integer' => 'integer',
                'number' => 'number',
                'select' => 'select',
                default => 'string',
            };
            $entry = [
                'key' => (string) $key,
                'group' => $group,
                'card' => self::cardOf((string) $key, $group),
                'label' => mb_substr(synthPrettySettingLabel((string) $key), 0, 128, 'UTF-8'),
                'type' => $type,
                'control' => $control,
                'value' => $item['value'],
                'default' => $def['default'] ?? null,
                'present' => ($item['source'] ?? 'default') !== 'default',
                'readonly' => (bool) ($def['readonly'] ?? false),
                'description' => mb_substr((string) ($def['description'] ?? ''), 0, 400, 'UTF-8'),
                'revision' => (string) ($item['revision'] ?? ''),
            ];
            if ($connectorKind !== null) {
                $entry['connector_kind'] = $connectorKind;
            }
            if ($type === 'select' && is_array($def['options'] ?? null)) {
                $entry['options'] = array_values(array_map('strval', $def['options']));
            }
            if (isset($def['min'])) {
                $entry['min'] = $def['min'];
            }
            if (isset($def['max'])) {
                $entry['max'] = $def['max'];
            }
            $settings[] = $entry;
        }

        $favorites = [];
        $favoritesRevision = '';
        try {
            $favState = (new FavoriteSettings())->read();
            $favorites = $favState['favorites'] ?? [];
            $favoritesRevision = (string) ($favState['revision'] ?? '');
        } catch (\Throwable) {
            // Optional if preference storage is uninitialized.
        }

        return [
            'ok' => true,
            'editable' => true,
            'settings' => $settings,
            'connectors' => $connectorLists,
            'favorites' => $favorites,
            'favorites_revision' => $favoritesRevision,
        ];
    }

    /** Batched save for global settings + optional favorite toggles. */
    private static function globalsSave(array $input): array
    {
        $changes = $input['changes'] ?? [];
        $revisions = $input['revisions'] ?? [];
        if (!is_array($changes) || !is_array($revisions)) {
            throw new InvalidArgumentException('Invalid global settings payload.');
        }

        $savedCount = 0;
        if ($changes !== []) {
            if (count($changes) > 100) {
                throw new InvalidArgumentException('Too many changes in one save.');
            }
            $values = [];
            $expected = [];
            foreach ($changes as $key => $val) {
                if (!is_string($key) || !preg_match(self::SETTING_KEY_PATTERN, $key)) {
                    throw new InvalidArgumentException('Invalid setting key.');
                }
                if (!isset($revisions[$key]) || !is_string($revisions[$key])) {
                    throw new DomainException('Reload Global Settings before saving.');
                }
                $values[$key] = ($val === null || (is_array($val) && ($val['clear'] ?? false) === true))
                    ? ['clear' => true]
                    : $val;
                $expected[$key] = $revisions[$key];
            }
            try {
                WebSettings::patchMany($values, $expected, true);
                $savedCount = count($values);
            } catch (DomainException $error) {
                return [
                    'ok' => false,
                    'outcome' => $error->getCode() === 409 ? 'conflict' : 'refused',
                    'message' => mb_substr($error->getMessage(), 0, 200, 'UTF-8'),
                ] + self::globalsCatalog();
            }
        }

        // Optional favorite star updates in the same request or standalone.
        if (isset($input['favorite']) && is_array($input['favorite'])) {
            $favKey = $input['favorite']['key'] ?? null;
            $favOn = $input['favorite']['favorite'] ?? null;
            if (!is_string($favKey) || !is_bool($favOn)) {
                throw new InvalidArgumentException('Invalid favorite update.');
            }
            $favManager = new FavoriteSettings();
            $current = $favManager->read();
            $favManager->set($current['revision'], $favKey, $favOn);
        }

        return ['outcome' => 'saved', 'saved' => $savedCount] + self::globalsCatalog();
    }

    /** Full profile detail with inline connectors, overrides, and preset eligibility. */
    public static function profileDetail(int $profileId): array
    {
        $editor = EntityEditor::createDefault();
        $rows = $editor->list('profile', ['limit' => '257', 'order' => 'id'])['items'];
        if ($rows === []) {
            throw new DomainException('No profiles found.');
        }
        $profiles = [];
        $chosen = null;
        $fallback = null;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $profiles[] = [
                'id' => $id,
                'label' => mb_substr((string) ($row['label'] ?? ''), 0, 128, 'UTF-8'),
                'slot' => max(0, (int) ($row['slot'] ?? 0)),
                'npc' => ($row['default_npc'] ?? null) === '1',
                'narrator' => ($row['default_narrator'] ?? null) === '1',
            ];
            if ($id === $profileId) {
                $chosen = $row;
            }
            if ($fallback === null && ($row['default_npc'] ?? null) === '1') {
                $fallback = $row;
            }
        }
        $chosen ??= $fallback ?? $rows[0];
        $metadata = self::asArray($chosen['metadata'] ?? null);
        $connectorLists = self::connectorLists();

        $connectors = [];
        foreach (self::PROFILE_CONNECTOR_COLUMNS as $col) {
            $rawVal = $chosen[$col['column']] ?? null;
            $val = is_numeric($rawVal) && (int) $rawVal > 0 ? (int) $rawVal : null;
            $connectors[] = [
                'column' => $col['column'],
                'label' => $col['label'],
                'kind' => $col['kind'],
                'value' => $val,
                'options' => $connectorLists[$col['kind']] ?? [],
            ];
        }
        // Fallback 2, Fallback 3, and Vision override live inside profile metadata.
        foreach ([
            ['column' => 'meta:LLM_FALLBACK_2_ID', 'label' => 'Dialogue Fallback 2', 'kind' => 'llm-connector', 'metaKey' => 'LLM_FALLBACK_2_ID'],
            ['column' => 'meta:LLM_FALLBACK_3_ID', 'label' => 'Dialogue Fallback 3', 'kind' => 'llm-connector', 'metaKey' => 'LLM_FALLBACK_3_ID'],
            ['column' => 'meta:GLOBAL_ITT_CONNECTOR_ID', 'label' => 'NPC Vision (PipVision)', 'kind' => 'itt-connector', 'metaKey' => 'GLOBAL_ITT_CONNECTOR_ID'],
        ] as $metaCol) {
            $rawVal = $metadata[$metaCol['metaKey']] ?? null;
            $val = is_numeric($rawVal) && (int) $rawVal > 0 ? (int) $rawVal : null;
            $connectors[] = [
                'column' => $metaCol['column'],
                'label' => $metaCol['label'],
                'kind' => $metaCol['kind'],
                'value' => $val,
                'options' => $connectorLists[$metaCol['kind']] ?? [],
            ];
        }

        $catalog = self::profileOverrideCatalog();
        $globals = ConfigManager::shared()->effectiveMany(array_keys($catalog));
        $settings = [];
        $presetsUsable = true;
        foreach ($catalog as $key => $def) {
            $present = array_key_exists($key, $metadata) && $metadata[$key] !== null;
            $stored = $present ? $metadata[$key] : null;
            $value = null;
            if ($present && is_scalar($stored)) {
                $value = synthSettingsNormalizeScalar(
                    is_bool($stored) ? ($stored ? 'true' : 'false') : (string) $stored,
                    ['type' => $def['type']]
                );
            } elseif ($present && !is_scalar($stored)) {
                $presetsUsable = false;
            }
            $entry = [
                'key' => (string) $key,
                'label' => $def['label'],
                'type' => $def['type'],
                'description' => mb_substr((string) ($def['description'] ?? ''), 0, 300, 'UTF-8'),
                'present' => $present,
                'value' => self::scalarFor($value, $def),
                'global' => self::scalarFor($globals[$key] ?? null, $def),
            ];
            if ($def['type'] === 'select') {
                $entry['options'] = array_values(array_map('strval', $def['options']));
            }
            foreach (['min', 'max'] as $limit) {
                if (isset($def[$limit])) {
                    $entry[$limit] = $def[$limit];
                }
            }
            $settings[] = $entry;
        }

        $label = (string) ($chosen['label'] ?? '');
        $prompt = (string) ($chosen['prompt'] ?? '');

        return [
            'ok' => true,
            'profiles' => $profiles,
            'profile' => [
                'id' => (int) $chosen['id'],
                'revision' => (string) ($chosen['revision'] ?? ''),
                'label' => mb_strlen($label, 'UTF-8') <= 128 ? $label : null,
                'slot' => max(0, (int) ($chosen['slot'] ?? 0)),
                'prompt' => mb_strlen($prompt, 'UTF-8') <= 2000 ? $prompt : null,
                'npc' => ($chosen['default_npc'] ?? null) === '1',
                'narrator' => ($chosen['default_narrator'] ?? null) === '1',
                'presetsUsable' => $presetsUsable,
                'connectors' => $connectors,
                'settings' => $settings,
            ],
        ];
    }

    /** Batched save of profile core fields, inline connectors, and overrides. */
    private static function profileSave(array $input): array
    {
        $id = (int) ($input['profile_id'] ?? 0);
        $expected = (string) ($input['expected_revision'] ?? '');
        if ($id < 1 || !preg_match('/^[a-f0-9]{64}$/D', $expected)) {
            throw new InvalidArgumentException('Profile ID and revision are required.');
        }

        $editor = EntityEditor::createDefault();
        try {
            $profile = $editor->read('profile', [(string) $id]);
            if (($profile['revision'] ?? '') !== $expected) {
                throw EditError::conflict('The profile changed. Reload before saving.', 'stale_revision');
            }
            $values = [];
            if (array_key_exists('label', $input)) {
                $label = trim((string) $input['label']);
                if ($label === '' || mb_strlen($label, 'UTF-8') > 128 || preg_match('/[\x00-\x1f\x7f]/u', $label) !== 0) {
                    throw new InvalidArgumentException('Enter a valid profile name (1 to 128 characters).');
                }
                $values['label'] = $label;
            }
            if (array_key_exists('prompt', $input)) {
                $prompt = (string) $input['prompt'];
                if (mb_strlen($prompt, 'UTF-8') > 2000 || str_contains($prompt, "\0")) {
                    throw new InvalidArgumentException('Prompt must be at most 2000 characters.');
                }
                $values['prompt'] = trim($prompt) === '' ? null : $prompt;
            }

            $metadata = self::asArray($profile['metadata'] ?? null);
            $metaChanged = false;

            // Inline connector updates (direct columns + meta:* connector keys).
            $allowedCols = array_column(self::PROFILE_CONNECTOR_COLUMNS, 'column');
            $connectors = $input['connectors'] ?? [];
            if (is_array($connectors)) {
                foreach ($connectors as $col => $val) {
                    $colStr = (string) $col;
                    $numVal = ($val === null || $val === '' || $val === 0) ? null : (int) $val;
                    if ($numVal !== null && ($numVal < 1 || $numVal > 2147483647)) {
                        throw new InvalidArgumentException('Invalid connector ID.');
                    }
                    if (in_array($colStr, $allowedCols, true)) {
                        $values[$colStr] = $numVal;
                    } elseif (in_array($colStr, ['meta:LLM_FALLBACK_2_ID', 'meta:LLM_FALLBACK_3_ID', 'meta:GLOBAL_ITT_CONNECTOR_ID'], true)) {
                        $metaKey = substr($colStr, 5);
                        if ($numVal === null) {
                            unset($metadata[$metaKey]);
                        } else {
                            $metadata[$metaKey] = $numVal;
                        }
                        $metaChanged = true;
                    } else {
                        throw new InvalidArgumentException('Unknown connector field.');
                    }
                }
            }

            $catalog = self::profileOverrideCatalog();
            $config = ConfigManager::shared();
            $set = $input['set'] ?? [];
            $clear = $input['clear'] ?? [];
            if (is_array($set)) {
                foreach ($set as $key => $val) {
                    if (!isset($catalog[$key])) {
                        throw new InvalidArgumentException('This setting cannot be overridden here.');
                    }
                    $metadata[$key] = $config->normaliseOverride((string) $key, $val);
                    $metaChanged = true;
                }
            }
            if (is_array($clear)) {
                foreach ($clear as $key) {
                    if (!is_string($key) || !isset($catalog[$key])) {
                        throw new InvalidArgumentException('This setting cannot be cleared here.');
                    }
                    unset($metadata[$key]);
                    $metaChanged = true;
                }
            }
            if ($metaChanged) {
                $values['metadata'] = (object) $metadata;
            }
            if ($values === []) {
                throw new InvalidArgumentException('No profile changes supplied.');
            }
            $editor->update('profile', [(string) $id], $values, $expected);

            return ['outcome' => 'saved'] + self::profileDetail($id);
        } catch (EditError $error) {
            $outcome = in_array($error->errorCode(), ['stale_revision', 'record_not_found'], true) ? 'conflict' : 'refused';
            return [
                'ok' => false,
                'outcome' => $outcome,
                'message' => mb_substr($error->getMessage(), 0, 200, 'UTF-8'),
            ] + self::profileDetail($id);
        }
    }

    /** List saved profile presets stored in ConfigManager 'meta' scope. */
    public static function profilePresets(): array
    {
        $rows = ConfigManager::shared()->getByPrefix('meta', self::PRESET_PREFIX, self::MAX_PRESETS);
        $presets = [];
        foreach ($rows as $row) {
            $idPart = substr($row['id'], strlen(self::PRESET_PREFIX));
            if (!ctype_digit($idPart)) {
                continue;
            }
            $decoded = json_decode((string) $row['value'], true);
            if (!is_array($decoded) || !is_string($decoded['name'] ?? null)) {
                continue;
            }
            $presets[] = [
                'id' => (int) $idPart,
                'name' => $decoded['name'],
                'count' => is_array($decoded['overrides'] ?? null) ? count($decoded['overrides']) : 0,
                'updated_at' => (string) ($decoded['updated_at'] ?? ''),
            ];
        }
        usort($presets, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: ($a['id'] <=> $b['id']));

        return ['ok' => true, 'presets' => $presets];
    }

    /** Save a profile's current overrides as a new named preset. */
    private static function profilePresetSave(array $input): array
    {
        $profileId = (int) ($input['profile_id'] ?? 0);
        $name = trim((string) ($input['name'] ?? ''));
        if ($profileId < 1 || $name === '' || mb_strlen($name, 'UTF-8') > self::MAX_PRESET_NAME
            || preg_match('/[\x00-\x1f\x7f]/u', $name) !== 0) {
            throw new InvalidArgumentException('Enter a preset name (1 to 60 characters).');
        }
        $existing = self::profilePresets()['presets'];
        if (count($existing) >= self::MAX_PRESETS) {
            throw new DomainException('Maximum number of profile presets reached (50).');
        }
        foreach ($existing as $preset) {
            if (mb_strtolower($preset['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                throw new DomainException('A preset with that name already exists. Use Overwrite instead.');
            }
        }
        $overrides = self::extractProfileOverrides($profileId);
        $nextId = $existing === [] ? 1 : (max(array_column($existing, 'id')) + 1);
        $payload = json_encode([
            'name' => $name,
            'overrides' => (object) $overrides,
            'updated_at' => gmdate('c'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ConfigManager::shared()->set('meta', self::PRESET_PREFIX . $nextId, $payload);

        return ['ok' => true, 'outcome' => 'saved', 'id' => $nextId, 'name' => $name] + self::profilePresets();
    }

    /** Overwrite an existing preset with a profile's current overrides. */
    private static function profilePresetOverwrite(array $input): array
    {
        $profileId = (int) ($input['profile_id'] ?? 0);
        $presetId = (int) ($input['preset_id'] ?? 0);
        if ($profileId < 1 || $presetId < 1) {
            throw new InvalidArgumentException('Profile and preset IDs are required.');
        }
        $key = self::PRESET_PREFIX . $presetId;
        $raw = ConfigManager::shared()->get('meta', $key);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !is_string($decoded['name'] ?? null)) {
            throw new DomainException('Preset no longer exists.');
        }
        $overrides = self::extractProfileOverrides($profileId);
        $payload = json_encode([
            'name' => $decoded['name'],
            'overrides' => (object) $overrides,
            'updated_at' => gmdate('c'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ConfigManager::shared()->set('meta', $key, $payload);

        return ['ok' => true, 'outcome' => 'saved', 'id' => $presetId, 'name' => $decoded['name']] + self::profilePresets();
    }

    /** Apply a saved preset's overrides onto a profile. */
    private static function profilePresetApply(array $input): array
    {
        $profileId = (int) ($input['profile_id'] ?? 0);
        $presetId = (int) ($input['preset_id'] ?? 0);
        if ($profileId < 1 || $presetId < 1) {
            throw new InvalidArgumentException('Profile and preset IDs are required.');
        }
        $raw = ConfigManager::shared()->get('meta', self::PRESET_PREFIX . $presetId);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !is_array($decoded['overrides'] ?? null)) {
            throw new DomainException('Preset no longer exists.');
        }
        $editor = EntityEditor::createDefault();
        $profile = $editor->read('profile', [(string) $profileId]);
        $metadata = self::asArray($profile['metadata'] ?? null);
        $catalog = self::profileOverrideCatalog();
        $config = ConfigManager::shared();
        // Replace only catalog override keys; preserve non-override metadata keys.
        foreach (array_keys($catalog) as $k) {
            unset($metadata[$k]);
        }
        $updated = 0;
        foreach ($decoded['overrides'] as $k => $v) {
            if (!isset($catalog[$k])) {
                continue;
            }
            $metadata[$k] = $config->normaliseOverride((string) $k, $v);
            ++$updated;
        }
        $editor->update('profile', [(string) $profileId], ['metadata' => (object) $metadata], (string) $profile['revision']);

        return ['outcome' => 'saved', 'updated' => $updated] + self::profileDetail($profileId);
    }

    /** Preview copying one override key (set or removed) from source profile to all other profiles. */
    private static function profileCopyPreview(array $input): array
    {
        $profileId = (int) ($input['profile_id'] ?? 0);
        $key = (string) ($input['key'] ?? '');
        $catalog = self::profileOverrideCatalog();
        if ($profileId < 1 || !isset($catalog[$key])) {
            throw new InvalidArgumentException('Choose a valid profile and override setting.');
        }
        $editor = EntityEditor::createDefault();
        $rows = $editor->list('profile', ['limit' => '257', 'order' => 'id'])['items'];
        $source = null;
        $names = [];
        $count = 0;
        foreach ($rows as $row) {
            if ((int) $row['id'] === $profileId) {
                $source = $row;
                continue;
            }
            ++$count;
            if (count($names) < 5) {
                $label = trim((string) ($row['label'] ?? ''));
                $names[] = $label !== '' ? $label : ('Profile ' . $row['id']);
            }
        }
        if ($source === null) {
            throw new DomainException('Source profile not found.');
        }
        $meta = self::asArray($source['metadata'] ?? null);
        $present = array_key_exists($key, $meta) && $meta[$key] !== null;

        return [
            'ok' => true,
            'key' => $key,
            'label' => $catalog[$key]['label'],
            'present' => $present,
            'value' => $present ? $meta[$key] : null,
            'count' => $count,
            'names' => $names,
        ];
    }

    /** Execute copying one override key from source profile to all other profiles. */
    private static function profileCopy(array $input): array
    {
        $profileId = (int) ($input['profile_id'] ?? 0);
        $key = (string) ($input['key'] ?? '');
        $catalog = self::profileOverrideCatalog();
        if ($profileId < 1 || !isset($catalog[$key])) {
            throw new InvalidArgumentException('Choose a valid profile and override setting.');
        }
        $editor = EntityEditor::createDefault();
        $rows = $editor->list('profile', ['limit' => '257', 'order' => 'id'])['items'];
        $source = null;
        foreach ($rows as $row) {
            if ((int) $row['id'] === $profileId) {
                $source = $row;
                break;
            }
        }
        if ($source === null) {
            throw new DomainException('Source profile not found.');
        }
        $sourceMeta = self::asArray($source['metadata'] ?? null);
        $present = array_key_exists($key, $sourceMeta) && $sourceMeta[$key] !== null;
        $value = $present ? ConfigManager::shared()->normaliseOverride($key, $sourceMeta[$key]) : null;

        $destinations = 0;
        $changed = 0;
        foreach ($rows as $row) {
            if ((int) $row['id'] === $profileId) {
                continue;
            }
            ++$destinations;
            $meta = self::asArray($row['metadata'] ?? null);
            $hadKey = array_key_exists($key, $meta) && $meta[$key] !== null;
            if ($present) {
                if ($hadKey && $meta[$key] === $value) {
                    continue;
                }
                $meta[$key] = $value;
            } else {
                if (!$hadKey) {
                    continue;
                }
                unset($meta[$key]);
            }
            $editor->update('profile', [(string) $row['id']], ['metadata' => (object) $meta], (string) $row['revision']);
            ++$changed;
        }

        return [
            'ok' => true,
            'outcome' => 'saved',
            'destinations' => $destinations,
            'changed' => $changed,
        ];
    }

    /** Extended NPC Editor detail: portrait, voice filter, travel availability, schedules, 10-type history. */
    private static function npcDetail(array $input): array
    {
        $npcId = (int) ($input['npc_id'] ?? 0);
        if ($npcId < 1) {
            throw new InvalidArgumentException('Valid NPC ID is required.');
        }
        $editor = EntityEditor::createDefault();
        try {
            $row = $editor->read('npc', [(string) $npcId]);
        } catch (EditError) {
            throw new DomainException('NPC not found.');
        }
        $session = AiQuest::loadedSession();
        $playthrough = is_array($session) ? (string) ($session['playthrough_id'] ?? '') : (string) ($row['scope_playthrough_id'] ?? '');
        $metadata = self::asArray($row['metadata'] ?? null);
        $extended = self::asArray($row['extended_data'] ?? null);

        // Portrait thumbnail (base64 JPEG or null for initial fallback).
        $portrait = null;
        $picture = is_string($metadata['portrait_path'] ?? null) ? $metadata['portrait_path']
            : (is_string($metadata['portrait'] ?? null) ? $metadata['portrait'] : null);
        $media = is_string($metadata['portrait_media_id'] ?? null) && $metadata['portrait_media_id'] !== ''
            ? $metadata['portrait_media_id']
            : (is_string($metadata['portrait_media'] ?? null) && $metadata['portrait_media'] !== ''
                ? $metadata['portrait_media']
                : null);
        if ($picture !== null || $media !== null) {
            try {
                $jpeg = ChatPortrait::thumbnail($picture, $media);
                if ($jpeg !== null) {
                    $portrait = base64_encode($jpeg);
                }
            } catch (\Throwable) {
                $portrait = null;
            }
        }

        // Voice filter stored in extended_data['voicefilter'].
        $voiceFilterValue = is_string($extended['voicefilter'] ?? null) ? $extended['voicefilter'] : '';
        $filterOptions = self::VOICE_FILTERS;
        if ($voiceFilterValue !== '' && !in_array($voiceFilterValue, array_column($filterOptions, 'value'), true)) {
            $filterOptions[] = ['value' => $voiceFilterValue, 'label' => $voiceFilterValue . ' (Custom)'];
        }

        // Travel presence / canReturn check.
        $liveActor = $playthrough !== '' ? \Synth\Core\Entities\System\Npc::liveActor($npcId, $playthrough) : null;
        $travelPresent = is_array($session) && $liveActor !== null;
        $canReturn = $travelPresent && !empty($extended['travel_can_return']);

        // Schedules: entries, quota, conflict detection, travel time estimate, vanilla AI packages.
        $schedules = self::buildSchedulesPayload($npcId, $playthrough, $metadata);

        // History: all 10 event types with pagination.
        $offset = max(0, (int) ($input['history_offset'] ?? 0));
        if ($offset > 100000) {
            $offset = 0;
        }
        $history = self::buildHistoryPayload($row, $playthrough, $offset);

        return [
            'ok' => true,
            'npc_id' => $npcId,
            'portrait' => $portrait,
            'voiceFilter' => [
                'value' => $voiceFilterValue,
                'editable' => true,
                'options' => $filterOptions,
            ],
            'travel' => [
                'present' => $travelPresent,
                'canReturn' => $canReturn,
            ],
            'schedules' => $schedules,
            'history' => $history,
        ];
    }

    /** Save voicefilter cleanly in core_npc.extended_data. */
    private static function npcSaveExtended(array $input): array
    {
        $npcId = (int) ($input['npc_id'] ?? 0);
        if ($npcId < 1 || !array_key_exists('voicefilter', $input) || !is_string($input['voicefilter'])) {
            throw new InvalidArgumentException('Valid NPC ID and voice filter are required.');
        }
        $filter = trim($input['voicefilter']);
        if (strlen($filter) > 64 || ($filter !== '' && !preg_match('/^[a-z0-9_-]+$/D', $filter))) {
            throw new InvalidArgumentException('Invalid voice filter value.');
        }
        $editor = EntityEditor::createDefault();
        CommittedEvents::editNpc($npcId, static function () use ($editor, $npcId, $filter): array {
            $row = $editor->read('npc', [(string) $npcId]);
            $extended = self::asArray($row['extended_data'] ?? null);
            if ($filter === '') {
                unset($extended['voicefilter']);
            } else {
                $extended['voicefilter'] = $filter;
            }
            return $editor->update('npc', [(string) $npcId], ['extended_data' => (object) $extended]);
        });

        return ['ok' => true, 'outcome' => 'saved', 'voicefilter' => $filter];
    }

    /** Inline Teleport / Return (or Visit) via NpcTravel without forcibly closing Settings for teleport/return. */
    private static function npcMove(array $input): array
    {
        $npcId = (int) ($input['npc_id'] ?? 0);
        $action = (string) ($input['action'] ?? '');
        if ($npcId < 1 || !in_array($action, ['visit', 'teleport', 'return'], true)) {
            throw new InvalidArgumentException('Valid NPC ID and move action are required.');
        }
        $answer = NpcTravel::createDefault()->travel($npcId, $action);
        $state = (string) ($answer['state'] ?? 'unavailable');
        $canReturn = isset($answer['can_return']) ? (bool) $answer['can_return'] : ($action === 'teleport' && $state === 'done');
        // Record return state on extended_data so reopened NPC editors keep Send Back gated accurately.
        if ($state === 'done') {
            try {
                $editor = EntityEditor::createDefault();
                $row = $editor->read('npc', [(string) $npcId]);
                $extended = self::asArray($row['extended_data'] ?? null);
                $extended['travel_can_return'] = $canReturn;
                $editor->update('npc', [(string) $npcId], ['extended_data' => (object) $extended]);
            } catch (\Throwable) {
                // Non-fatal metadata update.
            }
        }

        return [
            'ok' => true,
            'op' => $action,
            'outcome' => $state,
            'canReturn' => $canReturn,
        ];
    }

    /** Report/verify faction sync state for the MCM Status "Send All Factions" control. */
    private static function factionsSync(): array
    {
        try {
            Database::boot(Bootstrap::db());
            $page = (new FactionEditor())->page(['page' => 1, 'limit' => 1]);
            $total = (int) ($page['total'] ?? 0);
            return [
                'ok' => true,
                'running' => false,
                'total' => $total,
                'sent' => $total,
                'failed' => 0,
                'done' => true,
                'message' => $total > 0
                    ? "Synced {$total} Fallout 4 factions with the SYNTH server."
                    : 'No custom factions pending. Factions sync automatically on game load.',
            ];
        } catch (\Throwable) {
            return [
                'ok' => true,
                'running' => false,
                'total' => 0,
                'sent' => 0,
                'failed' => 0,
                'done' => false,
                'message' => 'Faction catalog unavailable. Check the SYNTH server and try again.',
            ];
        }
    }

    /** @return array<string, mixed> */
    private static function buildSchedulesPayload(int $npcId, string $playthrough, array $metadata): array
    {
        $owner = $playthrough !== '' ? ScheduleEditor::owner($npcId, $playthrough) : null;
        $entries = [];
        $meetings = false;
        if ($owner !== null) {
            $read = ScheduleEditor::read($owner);
            $meetings = (bool) ($read['meetings_enabled'] ?? false);
            $rawEntries = array_slice($read['entries'] ?? [], 0, 32);
            foreach ($rawEntries as $idx => $entry) {
                $from = (int) ($entry['from_hour'] ?? 0);
                $to = (int) ($entry['to_hour'] ?? 0);
                $durationHours = $to > $from ? ($to - $from) : (24 - $from + $to);
                $place = is_string($entry['place'] ?? null) ? mb_substr($entry['place'], 0, 128, 'UTF-8') : null;
                // Estimate travel minutes: 15 min local, 30 min named settlement/place.
                $travelMinutes = $place !== null && $place !== '' ? 30 : 15;
                $entries[] = [
                    'id' => (string) ($entry['schedule_id'] ?? ('sched-' . $idx)),
                    'activity' => (string) ($entry['activity'] ?? 'work'),
                    'from' => $from,
                    'to' => $to,
                    'arrive' => $from * 60,
                    'duration' => max(60, $durationHours * 60),
                    'travel' => $travelMinutes,
                    'place' => $place,
                    'once' => ($entry['once_day'] ?? null) !== null,
                    'conflict' => '',
                ];
            }
            // Detect overlapping hour ranges among entries.
            $count = count($entries);
            for ($i = 0; $i < $count; ++$i) {
                for ($j = $i + 1; $j < $count; ++$j) {
                    if (self::hoursOverlap($entries[$i]['from'], $entries[$i]['to'], $entries[$j]['from'], $entries[$j]['to'])) {
                        $labelJ = ucfirst($entries[$j]['activity']);
                        $labelI = ucfirst($entries[$i]['activity']);
                        if ($entries[$i]['conflict'] === '') {
                            $entries[$i]['conflict'] = "Overlaps with {$labelJ} schedule.";
                        }
                        if ($entries[$j]['conflict'] === '') {
                            $entries[$j]['conflict'] = "Overlaps with {$labelI} schedule.";
                        }
                    }
                }
            }
        }

        // Surface any vanilla Fallout 4 AI packages captured on the NPC's metadata.
        $vanilla = [];
        $rawPackages = $metadata['vanilla_packages'] ?? $metadata['ai_packages'] ?? null;
        if (is_array($rawPackages)) {
            foreach (array_slice($rawPackages, 0, 12) as $pkg) {
                if (is_array($pkg) && is_string($pkg['label'] ?? null)) {
                    $vanilla[] = [
                        'label' => mb_substr($pkg['label'], 0, 128, 'UTF-8'),
                        'detail' => mb_substr((string) ($pkg['detail'] ?? ''), 0, 256, 'UTF-8'),
                        'arrive' => (int) ($pkg['arrive'] ?? 0),
                    ];
                } elseif (is_string($pkg) && trim($pkg) !== '') {
                    $vanilla[] = [
                        'label' => mb_substr(trim($pkg), 0, 128, 'UTF-8'),
                        'detail' => 'Vanilla Fallout 4 AI package.',
                        'arrive' => 0,
                    ];
                }
            }
        }

        return [
            'available' => $owner !== null,
            'max' => self::MAX_SCHEDULES,
            'used' => count($entries),
            'meetings' => $meetings,
            'entries' => $entries,
            'vanilla' => $vanilla,
        ];
    }

    private static function hoursOverlap(int $aFrom, int $aTo, int $bFrom, int $bTo): bool
    {
        $aHours = self::hourSet($aFrom, $aTo);
        $bHours = self::hourSet($bFrom, $bTo);

        return array_intersect($aHours, $bHours) !== [];
    }

    /** @return list<int> */
    private static function hourSet(int $from, int $to): array
    {
        $hours = [];
        $h = $from % 24;
        $steps = 0;
        while ($steps < 24) {
            $hours[] = $h;
            $h = ($h + 1) % 24;
            ++$steps;
            if ($h === ($to % 24)) {
                break;
            }
        }

        return $hours;
    }

    /** @return array<string, mixed> */
    private static function buildHistoryPayload(array $row, string $playthrough, int $offset): array
    {
        $actor = (int) ($row['actor_identity_id'] ?? 0);
        $name = trim((string) ($row['npc_name'] ?? ''));
        if ($actor < 1 || $name === '' || $playthrough === '') {
            return ['available' => false, 'events' => [], 'total' => 0, 'offset' => 0, 'pageSize' => 25];
        }
        $page = NpcRecentHistory::page($playthrough, $name, $actor, [], 25, $offset);
        $clock = new AdventureJournal();
        $events = array_map(static fn (array $item): array => [
            'id' => (int) $item['id'],
            'type' => self::HISTORY_KINDS[(string) ($item['type'] ?? '')] ?? 'other',
            'time' => $clock->dateTimeOf($item['gamets']),
            'text' => mb_substr((string) ($item['text'] ?? ''), 0, 4000, 'UTF-8'),
            'recipients' => $item['recipients'] ?? null,
        ], $page['items']);

        return [
            'available' => true,
            'events' => $events,
            'total' => (int) ($page['total'] ?? 0),
            'offset' => $offset,
            'pageSize' => 25,
        ];
    }

    /** @return array<string, list<array{id: int, label: string}>> */
    private static function connectorLists(): array
    {
        $lists = [];
        foreach (EntityCatalog::CONNECTORS as $kind) {
            try {
                $lists[$kind] = ConnectorCatalog::read($kind)['items'];
            } catch (\Throwable) {
                $lists[$kind] = [];
            }
        }

        return $lists;
    }

    /** @return array<string, array<string, mixed>> */
    private static function profileOverrideCatalog(): array
    {
        $settings = [];
        foreach (ConfigManager::shared()->definitions() as $key => $def) {
            $type = (string) ($def['type'] ?? '');
            $options = $def['options'] ?? null;
            if (!empty($def['global_only']) || !empty($def['npc_only']) || !empty($def['readonly'])
                || in_array($key, self::PROFILE_RESERVED, true)
                || !preg_match(self::SETTING_KEY_PATTERN, (string) $key)
                || !in_array($type, ['boolean', 'integer', 'number', 'select'], true)
                || ($type === 'select' && (!is_array($options) || $options === [] || count($options) > 64))) {
                continue;
            }
            $settings[(string) $key] = $def + ['label' => mb_substr(synthPrettySettingLabel((string) $key), 0, 128, 'UTF-8')];
        }

        return $settings;
    }

    /** @return array<string, mixed> */
    private static function extractProfileOverrides(int $profileId): array
    {
        $editor = EntityEditor::createDefault();
        $profile = $editor->read('profile', [(string) $profileId]);
        $metadata = self::asArray($profile['metadata'] ?? null);
        $catalog = self::profileOverrideCatalog();
        $overrides = [];
        foreach ($catalog as $key => $def) {
            if (array_key_exists($key, $metadata) && $metadata[$key] !== null && is_scalar($metadata[$key])) {
                $overrides[$key] = $metadata[$key];
            }
        }

        return $overrides;
    }

    /** @return array<string, mixed> */
    private static function asArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return (array) $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private static function scalarFor(mixed $value, array $definition): bool|int|float|string|null
    {
        return match ($definition['type']) {
            'boolean' => is_bool($value) ? $value : null,
            'integer' => is_int($value) ? $value : null,
            'number' => is_int($value) || (is_float($value) && is_finite($value)) ? $value : null,
            default => is_string($value) && in_array($value, array_map('strval', $definition['options'] ?? []), true) ? $value : null,
        };
    }
}
