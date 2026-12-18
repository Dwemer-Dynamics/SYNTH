<?php

require_once dirname(__DIR__) . '/settings.php';

/** Explicit global-only allowlist; prompts, identities, profiles and connectors never enter a snapshot. */
function synthSettingsPresetDefaults(): array
{
    return [
        'AUTO_LOCK_PROFILE' => true,
        'AUTOFILL_CUSTOM_PROFILES' => true,
        'AUTOFILL_CUSTOM_PROFILES_TRIGGER' => 40,
        'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY' => 25,
        'FEATURES@MEMORY_EMBEDDING@ENABLED' => true,
        'FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC' => true,
        'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL' => 10,
        'COMPACT_NPC_CONTEXT_HISTORY' => true,
        'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' => true,
        'PROMPT_HEAD_MARKDOWN_ENABLED' => true,
        'RECHAT_MODE' => 'random',
        'ENFORCE_STRICT_RECHAT_RESPONSE' => false,
        'RELATIONSHIP_SYSTEM_ENABLED' => true,
        'NEVER_CLEAR_RELATIONSHIP_DATA' => false,
        'SCENE_CLASSIFIER_ENABLED' => true,
        'POWER_AWARENESS_ENABLED' => false,
        'CONDITION_CONTEXT_ENABLED' => true,
        'WORLDKNOWLEDGE_CUSTOM' => false,
        'WORLDKNOWLEDGE_INFINIUM' => true,
        'WORLDKNOWLEDGE_AMOUNT' => 1,
        'WORLDKNOWLEDGE_RESULT_LIMIT' => 3,
        'LOCATION_WORLDKNOWLEDGE' => true,
        'RACE_WORLDKNOWLEDGE' => true,
        'FACTION_WORLDKNOWLEDGE' => true,
        'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK' => false,
        'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS' => 1500,
        'GROUND_ITEMS_DESCRIPTIONS_ONLY' => false,
        'INVENTORY_ITEMS_DESCRIPTIONS_ONLY' => false,
        'HIDE_AMBIENT_COMBAT' => false,
        'PROMPT_TIMESTAMP' => false,
        'SHORTER_NEARBY_ITEM_LIST' => false,
    ];
}

function synthSettingsPresetBuiltIns(): array
{
    $defaults = synthSettingsPresetDefaults();
    $local = array_replace($defaults, [
        'AUTOFILL_CUSTOM_PROFILES' => false,
        'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY' => 15,
        'FEATURES@MEMORY_EMBEDDING@ENABLED' => false,
        'RELATIONSHIP_SYSTEM_ENABLED' => false,
        'SCENE_CLASSIFIER_ENABLED' => false,
        'WORLDKNOWLEDGE_INFINIUM' => false,
        'GROUND_ITEMS_DESCRIPTIONS_ONLY' => true,
        'INVENTORY_ITEMS_DESCRIPTIONS_ONLY' => true,
        'HIDE_AMBIENT_COMBAT' => true,
        'SHORTER_NEARBY_ITEM_LIST' => true,
    ]);
    $presets = [];
    foreach ([
        'builtin:default' => ['Default', 'Restore the standard global options included in presets.', $defaults],
        'builtin:local_llm' => ['Local LLM', 'Less context and fewer optional AI tasks. Profiles and connections stay unchanged.', $local],
    ] as $id => [$name, $description, $settings]) {
        $presets[$id] = [
            'id' => $id, 'name' => $name, 'description' => $description, 'built_in' => true,
            'snapshot' => ['version' => 1, 'settings' => $settings,
                'prompt_context_options' => synthGetDefaultPromptContextOptions()],
        ];
    }
    return $presets;
}

/** Validate before storage and again on apply; unknown fields can never expand the write scope. */
function synthSettingsPresetNormalizeSnapshot(array $snapshot): array
{
    if (($snapshot['version'] ?? null) !== 1 || !is_array($snapshot['settings'] ?? null)
        || !is_array($snapshot['prompt_context_options'] ?? null)) {
        throw new InvalidArgumentException('Invalid preset settings.');
    }
    if (array_key_exists('player.spectator', $snapshot['settings'])) {
        throw new InvalidArgumentException('Spectator cannot be applied through a preset.');
    }
    $settings = [];
    $ranges = [
        'AUTOFILL_CUSTOM_PROFILES_TRIGGER' => [10, 100],
        'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY' => [0, 10000],
        'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL' => [1, 10000],
        'WORLDKNOWLEDGE_AMOUNT' => [1, 3],
        'WORLDKNOWLEDGE_RESULT_LIMIT' => [1, 5],
        'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS' => [250, 3000],
    ];
    foreach (synthSettingsPresetDefaults() as $id => $default) {
        if (!array_key_exists($id, $snapshot['settings'])) {
            continue;
        }
        $raw = $snapshot['settings'][$id];
        if (!is_scalar($raw)) {
            throw new InvalidArgumentException('Invalid setting: ' . $id);
        }
        $value = synthSettingsStringifyValue($raw);
        if (is_bool($default)) {
            if (!in_array(strtolower(trim($value)), ['1', '0', 'true', 'false', 'yes', 'no', 'on', 'off'], true)) {
                throw new InvalidArgumentException('Invalid setting: ' . $id);
            }
            $settings[$id] = synthSettingsNormalizeScalar($value, ['type' => 'boolean']);
        } elseif (isset($ranges[$id])) {
            if (filter_var($value, FILTER_VALIDATE_INT) === false
                || (int)$value < $ranges[$id][0] || (int)$value > $ranges[$id][1]) {
                throw new InvalidArgumentException('Setting is outside its allowed range: ' . $id);
            }
            $settings[$id] = synthSettingsNormalizeScalar($value, ['type' => 'integer']);
        } else {
            if (!in_array($value, ['tight', 'conversational', 'group', 'random'], true)) {
                throw new InvalidArgumentException('Invalid rechat mode.');
            }
            $settings[$id] = $value;
        }
    }
    if (!$settings) {
        throw new InvalidArgumentException('No supported global settings were supplied.');
    }
    foreach ($snapshot['prompt_context_options'] as $values) {
        if (!is_array($values) || count($values) > 100) {
            throw new InvalidArgumentException('Invalid context selections.');
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Invalid context selections.');
            }
        }
    }
    return ['version' => 1, 'settings' => $settings,
        'prompt_context_options' => synthNormalizePromptContextOptions($snapshot['prompt_context_options'])];
}

function synthSettingsPresetEnsureStorage(): void
{
    $db = synthSettingsDb();
    if (!$db) {
        throw new RuntimeException('Database connection is unavailable.');
    }
    if (!\Synth\Core\DbManager\Dao\ConfigPresetDao::current($db)->tableExists()) {
        // The baseline migration owns this table; a missing relation means the migrations have not run.
        throw new RuntimeException('Could not prepare preset storage.');
    }
}

function synthSettingsPresetCatalog(): array
{
    return \Synth\Managers\ConfigManager\WebSettings::catalog();
}

function synthSettingsPresetCustomId(string $id): int
{
    if (!preg_match('/^custom:([1-9][0-9]{0,8})$/D', $id, $matches)) {
        throw new InvalidArgumentException('Select a saved custom preset.');
    }
    return (int)$matches[1];
}

/** Keep legacy callers on the same guarded writes. */
function synthSettingsPresetSave(string $name, array $snapshot, string $overwriteId = '', mixed $revision = null): array
{
    return \Synth\Managers\ConfigManager\WebSettings::save($name, $snapshot, $overwriteId, $revision);
}

function synthSettingsPresetApply(string $presetId, mixed $revision = null, mixed $settings = null): array
{
    return \Synth\Managers\ConfigManager\WebSettings::apply($presetId, $revision, $settings);
}
