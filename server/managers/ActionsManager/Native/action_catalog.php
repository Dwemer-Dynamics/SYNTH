<?php

require_once dirname(__DIR__, 3).'/lib/core' . '/../../lib/autoload.php';
require_once(dirname(__DIR__, 3).'/lib/core' . DIRECTORY_SEPARATOR . 'game_plugins.php');
// Loads NpcMaster with the NPC identity, voice clone and game plugin helpers its file requires.
class_exists(\Synth\Core\DbManager\Characters\NpcMaster::class);

function synthActionCatalogCanonicalActionCodes()
{
    if (function_exists('synthCanonicalActionCodes')) {
        return synthCanonicalActionCodes();
    }

    $seedRows = synthLoadActionCatalogBaseSeedRowsFromSeedFile();
    return array_keys($seedRows);
}

function synthActionCatalogCanonicalActionCodeSet()
{
    return array_fill_keys(synthActionCatalogCanonicalActionCodes(), true);
}

function synthActionCatalogDecodeSqlQuotedText($value)
{
    $text = trim(strval($value));
    if ($text === '' || strcasecmp($text, 'NULL') === 0) {
        return null;
    }

    if (strlen($text) >= 2 && $text[0] === "'" && substr($text, -1) === "'") {
        $text = substr($text, 1, -1);
    }

    return str_replace("''", "'", $text);
}

function synthActionCatalogSplitSqlTuple($tuple)
{
    $fields = [];
    $current = '';
    $inString = false;
    $length = strlen($tuple);

    for ($index = 0; $index < $length; $index++) {
        $char = $tuple[$index];

        if ($char === "'") {
            $current .= $char;
            if ($inString && $index + 1 < $length && $tuple[$index + 1] === "'") {
                $current .= "'";
                $index++;
                continue;
            }

            $inString = !$inString;
            continue;
        }

        if (!$inString && $char === ',') {
            $fields[] = trim($current);
            $current = '';
            continue;
        }

        $current .= $char;
    }

    if (trim($current) !== '') {
        $fields[] = trim($current);
    }

    return $fields;
}

function synthActionCatalogSplitSqlInsertTuples($sql)
{
    $valuesPos = stripos($sql, 'VALUES');
    $conflictPos = stripos($sql, 'ON CONFLICT');
    if ($valuesPos === false || $conflictPos === false || $conflictPos <= $valuesPos) {
        return [];
    }

    $valuesSql = trim(substr($sql, $valuesPos + strlen('VALUES'), $conflictPos - ($valuesPos + strlen('VALUES'))));
    if ($valuesSql === '') {
        return [];
    }

    $tuples = [];
    $current = '';
    $depth = 0;
    $inString = false;
    $length = strlen($valuesSql);

    for ($index = 0; $index < $length; $index++) {
        $char = $valuesSql[$index];

        if ($char === "'") {
            $current .= $char;
            if ($inString && $index + 1 < $length && $valuesSql[$index + 1] === "'") {
                $current .= "'";
                $index++;
                continue;
            }

            $inString = !$inString;
            continue;
        }

        if (!$inString) {
            if ($char === '(') {
                if ($depth > 0) {
                    $current .= $char;
                }
                $depth++;
                continue;
            }

            if ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    $tuples[] = $current;
                    $current = '';
                    continue;
                }
            }
        }

        if ($depth > 0) {
            $current .= $char;
        }
    }

    return $tuples;
}

function synthLoadActionCatalogBaseSeedRowsFromSeedFile()
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $cache = [];
    $seedFile = synthGetActionCatalogBaseSeedFilePath();
    if (!file_exists($seedFile)) {
        return $cache;
    }

    $sql = trim(strval(file_get_contents($seedFile)));
    if ($sql === '') {
        return $cache;
    }

    foreach (synthActionCatalogSplitSqlInsertTuples($sql) as $tuple) {
        $fields = synthActionCatalogSplitSqlTuple($tuple);
        if (count($fields) < 8) {
            continue;
        }

        $codeName = synthActionCatalogDecodeSqlQuotedText($fields[0] ?? '');
        if ($codeName === null || trim($codeName) === '') {
            continue;
        }

        $cache[$codeName] = [
            'code_name' => $codeName,
            'action_name' => synthActionCatalogDecodeSqlQuotedText($fields[1] ?? ''),
            'description' => synthActionCatalogDecodeSqlQuotedText($fields[2] ?? ''),
            'return_message' => synthActionCatalogDecodeSqlQuotedText($fields[3] ?? ''),
            'available_to_npc' => synthActionCatalogToBool($fields[4] ?? false),
            'available_to_followers' => synthActionCatalogToBool($fields[5] ?? false),
            'available_to_narrator' => synthActionCatalogToBool($fields[6] ?? false),
            'is_activated' => synthActionCatalogToBool($fields[7] ?? false),
        ];
    }

    return $cache;
}

// The catalog statements, on the request's session.
function synthActionCatalogDao(): \Synth\Core\DbManager\Dao\ActionCatalogDao
{
    return new \Synth\Core\DbManager\Dao\ActionCatalogDao(\Synth\Bootstrap::db());
}

function synthActionCatalogNormalizeImportVersion($value)
{
    if ($value === null) {
        return 0;
    }

    if (is_bool($value)) {
        return $value ? 1 : 0;
    }

    if (is_numeric($value)) {
        return max(0, intval(floor(floatval($value))));
    }

    $text = trim(strval($value));
    if ($text === '') {
        return 0;
    }

    if (is_numeric($text)) {
        return max(0, intval(floor(floatval($text))));
    }

    return 0;
}

function synthActionCatalogShouldOverwriteImportVersion($incomingVersion, $existingVersion)
{
    return synthActionCatalogNormalizeImportVersion($incomingVersion)
        > synthActionCatalogNormalizeImportVersion($existingVersion);
}

function synthActionCatalogJsonEncode($value)
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($json) ? $json : '';
}

function synthActionCatalogDecodeJson($value, $default = [])
{
    if (is_array($value)) {
        return $value;
    }

    $text = trim(strval($value));
    if ($text === '') {
        return $default;
    }

    $decoded = json_decode($text, true);
    return is_array($decoded) ? $decoded : $default;
}

function synthActionCatalogMergePreservedCustomMetadata($baseMetadata, $existingMetadata)
{
    $baseMetadata = synthActionCatalogDecodeJson($baseMetadata, []);
    $existingMetadata = synthActionCatalogDecodeJson($existingMetadata, []);

    if (isset($existingMetadata['custom_config']) && is_array($existingMetadata['custom_config']) && count($existingMetadata['custom_config']) > 0) {
        $baseMetadata['custom_config'] = $existingMetadata['custom_config'];
    }

    return $baseMetadata;
}

function synthActionCatalogNormalizeEditorFieldOptions($options)
{
    if (!is_array($options)) {
        return [];
    }

    $normalized = [];
    foreach ($options as $key => $option) {
        if (is_array($option)) {
            $value = strval($option['value'] ?? '');
            if ($value === '') {
                $value = is_string($key) ? $key : '';
            }
            if ($value === '') {
                continue;
            }

            $normalized[] = [
                'value' => $value,
                'label' => strval($option['label'] ?? $value),
            ];
            continue;
        }

        if (is_string($key) && $key !== '') {
            $normalized[] = [
                'value' => $key,
                'label' => strval($option),
            ];
            continue;
        }

        $value = strval($option);
        if ($value === '') {
            continue;
        }

        $normalized[] = [
            'value' => $value,
            'label' => $value,
        ];
    }

    return $normalized;
}

function synthActionCatalogGetSharedEditorFields()
{
    return [
        [
            'key' => 'followup_enabled',
            'label' => 'Follow-up Enabled',
            'type' => 'boolean',
            'default' => false,
            'metadata_default_path' => 'followup.enabled',
            'help' => 'If enabled, this action may trigger a follow-up LLM response when a funcret result arrives.',
        ],
        [
            'key' => 'followup_arg_name',
            'label' => 'Follow-up Argument Name',
            'type' => 'text',
            'default' => 'target',
            'metadata_default_path' => 'followup.arg_name',
            'placeholder' => 'target',
            'help' => 'Tool-call argument name to use in the synthetic follow-up context.',
        ],
        [
            'key' => 'followup_prompt',
            'label' => 'Follow-up Prompt',
            'type' => 'textarea',
            'default' => '',
            'metadata_default_path' => 'followup.prompt',
            'placeholder' => 'Reply with one short in-character line reacting to the tool result below. Do not ask follow-up questions.',
            'help' => 'The full instruction used to generate the follow-up response.',
        ],
        [
            'key' => 'followup_use_functions_again',
            'label' => 'Allow Follow-up Actions',
            'type' => 'boolean',
            'default' => false,
            'metadata_default_path' => 'followup.use_functions_again',
            'help' => 'If enabled, the follow-up response may call another action.',
        ],
    ];
}

function synthActionCatalogNormalizeEditorField($field)
{
    if (!is_array($field)) {
        return null;
    }

    $key = trim(strval($field['key'] ?? ''));
    if ($key === '') {
        return null;
    }

    $type = strtolower(trim(strval($field['type'] ?? 'text')));
    if (!in_array($type, ['text', 'textarea', 'integer', 'number', 'boolean', 'select'], true)) {
        $type = 'text';
    }

    $normalized = [
        'key' => $key,
        'label' => trim(strval($field['label'] ?? $key)),
        'type' => $type,
        'default' => $field['default'] ?? null,
        'global_default_key' => trim(strval($field['global_default_key'] ?? '')),
        'metadata_default_path' => trim(strval($field['metadata_default_path'] ?? '')),
        'minimum' => array_key_exists('minimum', $field) ? $field['minimum'] : null,
        'maximum' => array_key_exists('maximum', $field) ? $field['maximum'] : null,
        'step' => array_key_exists('step', $field) ? $field['step'] : null,
        'format' => trim(strval($field['format'] ?? '')),
        'placeholder' => strval($field['placeholder'] ?? ''),
        'help' => strval($field['help'] ?? ''),
        'options' => synthActionCatalogNormalizeEditorFieldOptions($field['options'] ?? []),
    ];

    if ($normalized['label'] === '') {
        $normalized['label'] = $key;
    }

    return $normalized;
}

function synthActionCatalogGetEditorFields($rowOrCode = null)
{
    $row = null;
    if (is_array($rowOrCode)) {
        $row = $rowOrCode;
    } elseif ($rowOrCode !== null) {
        $row = synthGetActionCatalogRow($rowOrCode);
    }

    if (!is_array($row)) {
        return [];
    }

    $metadata = synthActionCatalogDecodeJson($row['metadata'] ?? [], []);
    $fields = $metadata['editor_fields'] ?? [];
    if (!is_array($fields)) {
        return [];
    }

    $normalized = [];
    foreach (synthActionCatalogGetSharedEditorFields() as $field) {
        $normalizedField = synthActionCatalogNormalizeEditorField($field);
        if ($normalizedField === null) {
            continue;
        }

        $normalized[$normalizedField['key']] = $normalizedField;
    }

    foreach ($fields as $field) {
        $normalizedField = synthActionCatalogNormalizeEditorField($field);
        if ($normalizedField === null) {
            continue;
        }

        $normalized[$normalizedField['key']] = $normalizedField;
    }

    return array_values($normalized);
}

function synthActionCatalogCastEditorFieldValue($field, $value)
{
    $field = synthActionCatalogNormalizeEditorField($field);
    if ($field === null) {
        return $value;
    }

    $type = $field['type'];
    if ($type === 'boolean') {
        return synthActionCatalogToBool($value);
    }

    if ($type === 'integer') {
        if (is_bool($value) || $value === null || trim(strval($value)) === '' || !is_numeric($value)) {
            $value = $field['default'] ?? 0;
        }

        $normalizedValue = intval(round(floatval($value)));
        if (is_numeric($field['minimum'])) {
            $normalizedValue = max($normalizedValue, intval($field['minimum']));
        }
        if (is_numeric($field['maximum'])) {
            $normalizedValue = min($normalizedValue, intval($field['maximum']));
        }
        return $normalizedValue;
    }

    if ($type === 'number') {
        if (is_bool($value) || $value === null || trim(strval($value)) === '' || !is_numeric($value)) {
            $value = $field['default'] ?? 0;
        }

        $normalizedValue = floatval($value);
        if (is_numeric($field['minimum'])) {
            $normalizedValue = max($normalizedValue, floatval($field['minimum']));
        }
        if (is_numeric($field['maximum'])) {
            $normalizedValue = min($normalizedValue, floatval($field['maximum']));
        }
        return $normalizedValue;
    }

    if ($type === 'select') {
        $textValue = trim(strval($value));
        foreach ($field['options'] as $option) {
            if ($textValue === strval($option['value'] ?? '')) {
                return $textValue;
            }
        }

        if (count($field['options']) > 0) {
            return strval($field['options'][0]['value'] ?? '');
        }

        return '';
    }

    return strval($value ?? '');
}

function synthActionCatalogGetEditorFieldDefaultValue($field, $row = null)
{
    $field = synthActionCatalogNormalizeEditorField($field);
    if ($field === null) {
        return null;
    }

    $defaultValue = $field['default'] ?? null;
    $globalDefaultKey = trim(strval($field['global_default_key'] ?? ''));
    if ($globalDefaultKey !== '' && \Synth\Bootstrap::exists($globalDefaultKey)) {
        $defaultValue = \Synth\Bootstrap::config($globalDefaultKey);
    }

    $metadataDefaultPath = trim(strval($field['metadata_default_path'] ?? ''));
    if ($metadataDefaultPath !== '' && is_array($row)) {
        $rowMetadata = synthActionCatalogDecodeJson($row['metadata'] ?? [], []);
        $metadataDefaultValue = synthActionCatalogResolveContextPath($rowMetadata, $metadataDefaultPath);
        if ($metadataDefaultValue !== null) {
            $defaultValue = $metadataDefaultValue;
        }
    }

    return synthActionCatalogCastEditorFieldValue($field, $defaultValue);
}

function synthActionCatalogGetResolvedCustomConfig($codeName, $row = null)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return [];
    }

    if (!is_array($row)) {
        $row = synthGetActionCatalogRow($codeName);
    }
    if (!is_array($row)) {
        return [];
    }

    $metadata = synthActionCatalogDecodeJson($row['metadata'] ?? [], []);
    $customConfig = is_array($metadata['custom_config'] ?? null) ? $metadata['custom_config'] : [];
    $resolvedConfig = [];

    foreach (synthActionCatalogGetEditorFields($row) as $field) {
        $fieldKey = $field['key'];
        if (array_key_exists($fieldKey, $customConfig)) {
            $resolvedConfig[$fieldKey] = synthActionCatalogCastEditorFieldValue($field, $customConfig[$fieldKey]);
        } else {
            $resolvedConfig[$fieldKey] = synthActionCatalogGetEditorFieldDefaultValue($field, $row);
        }
    }

    foreach ($customConfig as $fieldKey => $fieldValue) {
        if (!array_key_exists($fieldKey, $resolvedConfig)) {
            $resolvedConfig[$fieldKey] = $fieldValue;
        }
    }

    return $resolvedConfig;
}

function synthActionCatalogToBool($value)
{
    if (is_bool($value)) {
        return $value;
    }

    $text = strtolower(trim(strval($value)));
    return in_array($text, ['1', 'true', 't', 'yes', 'on'], true);
}

function synthNormalizeActionCatalogDisplayToken($text, $token, $replacement)
{
    $token = trim(strval($token));
    if ($token === '') {
        return $text;
    }

    $quotedToken = preg_quote($token, '/');
    $text = preg_replace('/\b[Tt]he\s+' . $quotedToken . '\b/u', $replacement, $text);
    return str_replace($token, $replacement, $text);
}

function synthNormalizeActionCatalogDisplayText($text)
{
    $text = strval($text);
    if ($text === '') {
        return '';
    }

    $text = synthNormalizeActionCatalogDisplayToken($text, \Synth\Bootstrap::config("SYNTH_NAME") ?? '', 'NPC');
    $text = synthNormalizeActionCatalogDisplayToken($text, \Synth\Bootstrap::config("PLAYER_NAME") ?? '', 'PLAYER');
    $text = synthNormalizeActionCatalogDisplayToken($text, 'The Narrator', 'NPC');
    $text = synthNormalizeActionCatalogDisplayToken($text, 'Narrator', 'NPC');

    $text = preg_replace('/\b[Tt]he\s+NPC\b/u', 'NPC', $text);
    $text = preg_replace('/\b[Tt]he\s+PLAYER\b/u', 'PLAYER', $text);

    return $text;
}

function synthNormalizeActionCatalogDisplayActionName($text)
{
    $text = strval($text);
    if ($text === '') {
        return '';
    }

    $text = synthNormalizeActionCatalogDisplayToken($text, \Synth\Bootstrap::config("SYNTH_NAME") ?? '', 'Npc');
    $text = synthNormalizeActionCatalogDisplayToken($text, \Synth\Bootstrap::config("PLAYER_NAME") ?? '', 'Player');
    $text = synthNormalizeActionCatalogDisplayToken($text, 'The Narrator', 'Npc');
    $text = synthNormalizeActionCatalogDisplayToken($text, 'Narrator', 'Npc');

    $text = preg_replace('/\b[Tt]he\s+Npc\b/u', 'Npc', $text);
    $text = preg_replace('/\b[Tt]he\s+Player\b/u', 'Player', $text);

    $text = preg_replace('/[\s\-]+/u', '_', $text);
    $text = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/u', '_', $text);
    $text = preg_replace('/(?<=[A-Z])(?=[A-Z][a-z])/u', '_', $text);
    $text = preg_replace('/(?<=[A-Za-z])(?=\d)/u', '_', $text);
    $text = preg_replace('/(?<=\d)(?=[A-Za-z])/u', '_', $text);
    $text = preg_replace('/_+/u', '_', $text);
    $text = trim($text, '_');

    return $text;
}

function synthActionCatalogNormalizeParameterSchema($parameters)
{
    if (!is_array($parameters)) {
        return [
            'type' => 'object',
            'properties' => [],
            'required' => [],
        ];
    }

    if (($parameters['type'] ?? '') !== 'object') {
        $parameters['type'] = 'object';
    }

    if (!isset($parameters['properties']) || !is_array($parameters['properties'])) {
        $parameters['properties'] = [];
    }

    if (!isset($parameters['required']) || !is_array($parameters['required'])) {
        $parameters['required'] = [];
    }

    $normalizedRequired = [];
    foreach ($parameters['required'] as $requiredField) {
        $requiredField = trim(strval($requiredField));
        if ($requiredField !== '' && !in_array($requiredField, $normalizedRequired, true)) {
            $normalizedRequired[] = $requiredField;
        }
    }
    $parameters['required'] = $normalizedRequired;

    return $parameters;
}

function synthActionCatalogGetBaseScriptProxyPrograms()
{
    static $programs = null;
    if ($programs !== null) {
        return $programs;
    }

    $programs = [];

    return $programs;
}

function synthActionCatalogGetBuiltinEditorFields($codeName)
{
    return [];
}

function synthActionCatalogGetBuiltinParameterTemplate($codeName)
{
    return null;
}

function synthActionCatalogGetBuiltinCooldownSeconds($codeName)
{
    $cooldowns = [
        'ComeCloser' => 30,
        'WaitHere' => 30,
        'Follow' => 60,
        'FollowPlayer' => 60,
        'StopFollowing' => 30,
    ];

    return $cooldowns[$codeName] ?? null;
}

function synthActionCatalogGetBuiltinRequirements($codeName)
{
    $requirements = [
        'SheatheWeapon' => [
            'activity' => [
                'require_fresh' => true,
                'is_weapon_drawn' => true,
                'current_action_not_in' => ['dead', 'unconscious', 'sleeping'],
            ],
        ],
        'TakeASeat' => [
            'activity' => [
                'current_action_not_in' => ['dead', 'unconscious', 'sleeping', 'sitting', 'using', 'leaning'],
            ],
        ],
    ];

    return $requirements[$codeName] ?? [];
}

function synthActionCatalogBuildBaseMetadata($codeName, $scriptProxyProgram = null)
{
    $dispatch = 'plugin_command';
    if ($scriptProxyProgram !== null) {
        $dispatch = 'script_proxy';
    }

    $metadata = [
        'dispatch' => $dispatch,
        'builtin' => true,
        'status' => 'active',
        'source' => 'functions.php',
    ];

    $editorFields = synthActionCatalogGetBuiltinEditorFields($codeName);
    if (count($editorFields) > 0) {
        $metadata['editor_fields'] = $editorFields;
    }

    $parameterTemplate = synthActionCatalogGetBuiltinParameterTemplate($codeName);
    if ($parameterTemplate !== null) {
        $metadata['parameter_template'] = $parameterTemplate;
    }

    $requirements = synthActionCatalogGetBuiltinRequirements($codeName);
    if (count($requirements) > 0) {
        $metadata['requirements'] = $requirements;
    }

    $cooldownSeconds = synthActionCatalogGetBuiltinCooldownSeconds($codeName);
    if ($cooldownSeconds !== null) {
        $metadata['cooldown_seconds'] = intval($cooldownSeconds);
    }

    $followupConfig = synthActionCatalogBuildBaseFollowupConfig($codeName);
    if (count($followupConfig) > 0) {
        $metadata['followup'] = $followupConfig;
    }

    return $metadata;
}

function synthActionCatalogNormalizeFollowupConfig($config)
{
    if (!is_array($config)) {
        return [];
    }

    $normalized = [];
    if (array_key_exists('enabled', $config)) {
        $normalized['enabled'] = synthActionCatalogToBool($config['enabled']);
    }

    $prompt = trim(strval($config['prompt'] ?? ''));
    if ($prompt !== '') {
        $normalized['prompt'] = $prompt;
    }

    $argName = trim(strval($config['arg_name'] ?? ''));
    if ($argName !== '') {
        $normalized['arg_name'] = $argName;
    }

    if (array_key_exists('use_functions_again', $config)) {
        $normalized['use_functions_again'] = synthActionCatalogToBool($config['use_functions_again']);
    }

    return $normalized;
}

function synthActionCatalogGetFollowupChainLimit()
{
    return 1;
}

function synthActionCatalogGetFollowupChainMarkerPrefix()
{
    return '__synth_followup_chain__';
}

function synthActionCatalogParseActionsIssuedOriginalValue($value)
{
    $value = strval($value);
    $parsed = [
        'is_followup_chain' => false,
        'followup_chain_depth' => 0,
        'original' => $value,
    ];

    if ($value === '') {
        return $parsed;
    }

    $prefix = synthActionCatalogGetFollowupChainMarkerPrefix();
    if (strpos($value, $prefix) !== 0) {
        return $parsed;
    }

    $payload = json_decode(substr($value, strlen($prefix)), true);
    if (!is_array($payload)) {
        return $parsed;
    }

    $depth = max(0, intval($payload['depth'] ?? 0));
    $parsed['is_followup_chain'] = $depth > 0;
    $parsed['followup_chain_depth'] = $depth;
    $parsed['original'] = strval($payload['original'] ?? '');

    return $parsed;
}

function synthActionCatalogEncodeActionsIssuedOriginalValue($originalValue, $depth)
{
    $depth = max(0, intval($depth));
    if ($depth <= 0) {
        return strval($originalValue);
    }

    $payload = [
        'depth' => $depth,
    ];

    $originalValue = strval($originalValue);
    if ($originalValue !== '') {
        $payload['original'] = $originalValue;
    }

    return synthActionCatalogGetFollowupChainMarkerPrefix()
        . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function synthActionCatalogApplyFollowupChainToActionsIssuedOriginal($originalValue)
{
    $depth = intval(\Synth\Bootstrap::config("FOLLOWUP_CHAIN_NEXT_DEPTH") ?? 0);
    if ($depth <= 0) {
        return strval($originalValue);
    }

    return synthActionCatalogEncodeActionsIssuedOriginalValue($originalValue, $depth);
}

function synthActionCatalogBuildBaseFollowupConfig($codeName)
{
    $disabledFollowUpCodes = [
        'Attack',
        'Consume',
        'FollowPlayer',
        'GiveCapsTo',
        'GiveItemTo',
        'MoveTo',
        'StopFollowing',
        'TakeCapsFromPlayer',
        'TakeItemFromPlayer',
    ];

    $promptMap = [
        'GetTopicInfo' => ['arg_name' => 'topic', 'prompt' => 'Reply with one short in-character line about the requested topic using the tool result below. Do not ask follow-up questions.'],
        'MoveTo' => ['arg_name' => 'target', 'prompt' => 'Reply with one short in-character line acknowledging that you moved to the target. Do not ask follow-up questions.'],
        'Attack' => ['arg_name' => 'target', 'prompt' => 'Reply with one short in-character combat line reacting to the attack outcome. Do not ask follow-up questions.'],
        'Inspect' => ['arg_name' => 'target', 'prompt' => 'Reply with one short in-character observation using the inspect result below. Do not ask follow-up questions.'],
        'InspectSurroundings' => ['arg_name' => 'target', 'prompt' => 'Reply with one short in-character observation about the surroundings using the tool result below. Do not ask follow-up questions.'],
        'GetTime' => ['arg_name' => 'datestring', 'prompt' => 'Reply with one short in-character line acknowledging the reported time. Do not ask follow-up questions.'],
        'get_current_mission' => ['arg_name' => 'description', 'prompt' => 'Reply with one short in-character line about the current mission using the tool result below. Do not ask follow-up questions.'],
        'CheckInventory' => ['arg_name' => 'target', 'prompt' => 'Reply with one short in-character line about the inventory result below. Do not ask follow-up questions.'],
        'ReadQuests' => ['arg_name' => 'id_quest', 'prompt' => 'Reply with one short in-character line about the quest result below. Do not ask follow-up questions.'],
        'GiveItemTo' => ['arg_name' => 'target', 'prompt' => 'Reply with one short in-character line reacting to the item handoff result below. Do not ask follow-up questions.'],
        'GiveCapsTo' => ['arg_name' => 'target', 'prompt' => 'Reply with one short in-character line reacting to the caps transfer result below. Do not ask follow-up questions.'],
        'TakeItemFromPlayer' => ['arg_name'=>'target','prompt'=>'React in character to the gift result below. Only a verified successful handoff is a received gift. Judge its personal value using your biography, personality, goals and current needs, not price alone. No fixed gratitude or relationship bonus is required.'],
        'TakeCapsFromPlayer' => ['arg_name' => 'amount', 'prompt' => 'Reply with one short in-character line reacting to the caps transfer result below. Do not ask follow-up questions.'],
        'Barter' => ['arg_name' => 'target', 'prompt' => 'React in one short in-character line to the sale outcome below. Only a completed, verified outcome means the item and caps changed hands. Do not ask follow-up questions or re-offer.'],
    ];

    if (in_array($codeName, $disabledFollowUpCodes, true)) {
        $config = $promptMap[$codeName] ?? [];
        return synthActionCatalogNormalizeFollowupConfig([
            'enabled' => false,
        ] + $config);
    }

    if (isset($promptMap[$codeName])) {
        return synthActionCatalogNormalizeFollowupConfig([
            'enabled' => true,
        ] + $promptMap[$codeName]);
    }

    return [];
}

function synthActionCatalogGetResolvedFollowupConfig($codeName, $row = null)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return [];
    }

    if (!is_array($row)) {
        $row = synthGetActionCatalogRow($codeName);
    }
    if (!is_array($row)) {
        return [];
    }

    $metadata = synthActionCatalogDecodeJson($row['metadata'] ?? [], []);
    $resolvedConfig = synthActionCatalogNormalizeFollowupConfig($metadata['followup'] ?? []);

    $customConfig = is_array($metadata['custom_config'] ?? null) ? $metadata['custom_config'] : [];
    $resolvedCustomConfig = synthActionCatalogGetResolvedCustomConfig($codeName, $row);
    $customKeyToConfigKeyMap = [
        'followup_enabled' => 'enabled',
        'followup_arg_name' => 'arg_name',
        'followup_prompt' => 'prompt',
        'followup_use_functions_again' => 'use_functions_again',
    ];

    foreach ($customKeyToConfigKeyMap as $customKey => $configKey) {
        if (!array_key_exists($customKey, $customConfig) || !array_key_exists($customKey, $resolvedCustomConfig)) {
            continue;
        }

        $resolvedConfig[$configKey] = $resolvedCustomConfig[$customKey];
    }

    if (!empty($resolvedConfig['prompt']) && function_exists('synthFormatActionPromptTemplate')) {
        $resolvedConfig['prompt'] = synthFormatActionPromptTemplate(
            strval($resolvedConfig['prompt']),
            [],
            $row
        );
    }

    \Synth\Managers\PromptManager\PromptControls::applyFollowUp($codeName, $resolvedConfig, $customConfig);
    if ($codeName === 'InspectSurroundings' && !empty($resolvedConfig['prompt'])) {
        $resolvedConfig['prompt'] = synthInspectSurroundingsFollowUpPrompt(strval($resolvedConfig['prompt']));
    }
    return synthActionCatalogNormalizeFollowupConfig($resolvedConfig);
}

/**
 * Fixed non-editable rule appended after InspectSurroundings editable wording so the follow-up builds on
 * the NPC's earlier line rather than repeating or rephrasing it.
 */
function synthInspectSurroundingsFollowUpRules(): string
{
    return 'Your last line, already in the history, answered the player before you looked around. '
        . 'Do not repeat or rephrase it: build on it with what the result shows that you have not said yet. '
        . 'Do not ask follow-up questions.';
}

function synthInspectSurroundingsFollowUpPrompt(string $editablePrompt): string
{
    $rules = synthInspectSurroundingsFollowUpRules();
    $prompt = trim($editablePrompt);
    if ($prompt === '') {
        return $rules;
    }
    if (str_contains($prompt, 'Do not repeat or rephrase it')) {
        return $prompt;
    }
    $prompt = trim((string) preg_replace('/\s*Do not ask follow-up questions\.?\s*$/i', '', $prompt));

    return $prompt === '' ? $rules : $prompt . ' ' . $rules;
}

function synthActionCatalogGetLastIssuedActionFollowupChainDepth($codeName)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return 0;
    }

    $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($event['protocol_version'] ?? 1) === 2) {
        require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';
        $depth = synth_protocol_action_followup_depth(\Synth\Bootstrap::db(), $event, $codeName);
        if ($depth === null) {
            Logger::warn('Native action follow-up ancestry unavailable; further action chaining disabled.');
            return synthActionCatalogGetFollowupChainLimit();
        }
        return $depth;
    }

    $rows = synthActionCatalogGetLastActionsIssuedMap();
    $row = is_array($rows) ? ($rows[$codeName] ?? null) : null;
    if (!is_array($row)) {
        return 0;
    }

    $parsed = synthActionCatalogParseActionsIssuedOriginalValue($row['original'] ?? '');
    return max(0, intval($parsed['followup_chain_depth'] ?? 0));
}

function synthActionCatalogIsGameFunction($metadata)
{
    $dispatch = strtolower(trim(strval($metadata['dispatch'] ?? 'plugin_command')));
    return !in_array($dispatch, ['server_action', 'server_query'], true);
}

function synthActionCatalogNormalizeRequirementStringList($values)
{
    if (is_string($values)) {
        $values = explode(',', $values);
    }

    if (!is_array($values)) {
        return [];
    }

    $normalized = [];
    foreach ($values as $value) {
        $text = strtolower(trim(strval($value)));
        if ($text === '') {
            continue;
        }

        $normalized[] = $text;
    }

    return array_values(array_unique($normalized));
}

function synthActionCatalogRequirementListContains($needle, $values)
{
    $needle = strtolower(trim(strval($needle)));
    if ($needle === '') {
        return false;
    }

    return in_array($needle, synthActionCatalogNormalizeRequirementStringList($values), true);
}

function synthActionCatalogGetCurrentNpcLookup()
{
    static $cachedKey = null;
    static $cachedLookup = null;

    $synthName = trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? ''));
    if ($cachedKey === $synthName && is_array($cachedLookup)) {
        return $cachedLookup;
    }

    $cachedKey = $synthName;
    $cachedLookup = [
        'npc_master' => null,
        'npc_data' => [],
        'metadata' => [],
        'extended' => [],
    ];

    if ($synthName === '' || $synthName === '(actor)' || !class_exists(\Synth\Core\DbManager\Characters\NpcMaster::class)) {
        return $cachedLookup;
    }

    $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
    $npcData = $npcMaster->getByName($synthName);
    if (!is_array($npcData) || count($npcData) === 0) {
        return $cachedLookup;
    }

    $cachedLookup['npc_master'] = $npcMaster;
    $cachedLookup['npc_data'] = $npcData;
    $cachedLookup['metadata'] = $npcMaster->getMetadata($npcData);
    $cachedLookup['extended'] = $npcMaster->getExtendedData($npcData);

    return $cachedLookup;
}

function synthActionCatalogGetRuntimeRequirementContext()
{
    static $cachedKey = null;
    static $cachedContext = null;

    $requestType = strtolower(trim(strval(\Synth\Bootstrap::gameRequest()[0] ?? '')));
    $cacheKey = implode('|', [
        trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? '')),
        trim(strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? '')),
        !empty(\Synth\Bootstrap::config('IS_NPC')) ? '1' : '0',
        $requestType,
        strval(\Synth\Bootstrap::gameRequest()[2] ?? ''),
        !empty(\Synth\Bootstrap::config('is_rolemastered')) ? '1' : '0',
    ]);

    if ($cachedKey === $cacheKey && is_array($cachedContext)) {
        return $cachedContext;
    }

    require_once dirname(__DIR__, 3).'/lib/core' . DIRECTORY_SEPARATOR . 'activity_status.php';

    $lookup = synthActionCatalogGetCurrentNpcLookup();
    $metadata = is_array($lookup['metadata']) ? $lookup['metadata'] : [];
    $extended = is_array($lookup['extended']) ? $lookup['extended'] : [];
    $activityStatus = synthNormalizeActivityStatus($metadata);

    $cachedKey = $cacheKey;
    $cachedContext = [
        'npc_name' => trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? '')),
        'player_name' => trim(strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? '')),
        'request_type' => $requestType,
        'is_rechat' => in_array($requestType, ['rechat', 'narration'], true),
        'is_npc_mode' => !empty(\Synth\Bootstrap::config('IS_NPC')),
        'is_rolemastered' => synthResolveNpcRolemasterState(\Synth\Bootstrap::config("SYNTH_NAME") ?? '', [
            'metadata' => $metadata,
            'extended' => $extended,
            'npc_data' => $lookup['npc_data'],
            'load_lookup' => false,
        ]),
        'npc_master' => $lookup['npc_master'],
        'npc_data' => $lookup['npc_data'],
        'npc_metadata' => $metadata,
        'npc_extended' => $extended,
        'activity_status' => $activityStatus,
    ];

    return $cachedContext;
}

function synthActionCatalogGetConfigListValues($definition)
{
    $configKey = '';
    $fallbackCsv = '';
    $fallbackValues = [];

    if (is_string($definition)) {
        $configKey = trim($definition);
    } elseif (is_array($definition)) {
        $configKey = trim(strval($definition['config_key'] ?? ''));
        $fallbackCsv = trim(strval($definition['fallback_csv'] ?? ''));
        $fallbackValues = $definition['fallback_values'] ?? [];
    }

    $rawValues = '';
    if ($configKey !== '' && \Synth\Bootstrap::has($configKey)) {
        $rawValues = trim(strval(\Synth\Bootstrap::config($configKey)));
    }
    if ($rawValues === '') {
        $rawValues = $fallbackCsv;
    }

    $values = synthActionCatalogNormalizeRequirementStringList($rawValues);
    if (count($fallbackValues) > 0) {
        $values = array_values(array_unique(array_merge(
            $values,
            synthActionCatalogNormalizeRequirementStringList($fallbackValues)
        )));
    }

    return $values;
}

function synthActionCatalogGetActionConfigListValues($config, $definition)
{
    $config = is_array($config) ? $config : [];
    $configKey = '';
    $fallbackCsv = '';
    $fallbackValues = [];

    if (is_string($definition)) {
        $configKey = trim($definition);
    } elseif (is_array($definition)) {
        $configKey = trim(strval($definition['config_key'] ?? ''));
        $fallbackCsv = trim(strval($definition['fallback_csv'] ?? ''));
        $fallbackValues = $definition['fallback_values'] ?? [];
    }

    $rawValues = '';
    if ($configKey !== '' && array_key_exists($configKey, $config)) {
        $rawValues = strval($config[$configKey]);
    }
    if (trim($rawValues) === '') {
        $rawValues = $fallbackCsv;
    }

    $values = synthActionCatalogNormalizeRequirementStringList(preg_split('/[\r\n,]+/', $rawValues) ?: []);
    if (count($fallbackValues) > 0) {
        $values = array_values(array_unique(array_merge(
            $values,
            synthActionCatalogNormalizeRequirementStringList($fallbackValues)
        )));
    }

    return $values;
}

function synthActionCatalogNpcMatchesFactionRequirement($npcMaster, $npcData, $factionIds, $requireAll = false)
{
    $factionIds = synthActionCatalogNormalizeRequirementStringList($factionIds);
    if (count($factionIds) === 0) {
        return true;
    }

    if (!$npcMaster || !is_array($npcData) || count($npcData) === 0) {
        return false;
    }

    $npcFactions = $npcMaster->getNpcFactions($npcData, true);

    foreach ($factionIds as $factionId) {
        $matches = false;
        $stableReference = synthParseStableFormReference($factionId);

        if ($stableReference) {
            foreach ($npcFactions as $npcFaction) {
                if (synthFactionEntryMatchesStableFormReference($npcFaction, $stableReference['stable_key'])) {
                    $matches = true;
                    break;
                }
            }

            if (!$matches) {
                $runtimeFormId = synthResolveStableFormReferenceToRuntimeFormId($stableReference['stable_key']);
                if ($runtimeFormId !== null) {
                    $matches = $npcMaster->isNpcInFaction($npcData, $runtimeFormId);
                }
            }
        } else {
            $matches = $npcMaster->isNpcInFaction($npcData, strtoupper($factionId));
        }

        if ($requireAll && !$matches) {
            return false;
        }
        if (!$requireAll && $matches) {
            return true;
        }
    }

    return $requireAll;
}

function synthActionCatalogMatchesActivityRequirements($requirements, $status)
{
    $requirements = synthActionCatalogDecodeJson($requirements, []);
    if (!is_array($requirements) || count($requirements) === 0) {
        return true;
    }

    $status = is_array($status) ? $status : [];
    $available = !empty($status['available']);
    $fresh = !empty($status['fresh']);

    if (!empty($requirements['require_available']) && !$available) {
        return false;
    }
    if (!empty($requirements['require_fresh']) && !$fresh) {
        return false;
    }

    $boolKeys = [
        'is_in_combat',
        'is_attacking',
        'is_moving',
        'is_running',
        'is_sneaking',
        'is_sitting',
        'is_sleeping',
        'is_unconscious',
        'is_dead',
        'is_weapon_drawn',
    ];

    foreach ($boolKeys as $boolKey) {
        if (!array_key_exists($boolKey, $requirements)) {
            continue;
        }

        $expected = synthActionCatalogToBool($requirements[$boolKey]);
        if (!$available) {
            if ($expected) {
                return false;
            }
            continue;
        }

        if (synthActionCatalogToBool($status[$boolKey] ?? false) !== $expected) {
            return false;
        }
    }

    $currentAction = strtolower(trim(strval($status['current_action'] ?? '')));
    $useType = strtolower(trim(strval($status['use_type'] ?? '')));

    if (isset($requirements['current_action'])) {
        $expectedAction = strtolower(trim(strval($requirements['current_action'])));
        if ($expectedAction !== '' && $currentAction !== $expectedAction) {
            return false;
        }
    }

    $currentActionIn = synthActionCatalogNormalizeRequirementStringList($requirements['current_action_in'] ?? []);
    if (count($currentActionIn) > 0) {
        if ($currentAction === '' || !in_array($currentAction, $currentActionIn, true)) {
            return false;
        }
    }

    $currentActionNotIn = synthActionCatalogNormalizeRequirementStringList($requirements['current_action_not_in'] ?? []);
    if ($currentAction !== '' && in_array($currentAction, $currentActionNotIn, true)) {
        return false;
    }

    if (isset($requirements['use_type'])) {
        $expectedUseType = strtolower(trim(strval($requirements['use_type'])));
        if ($expectedUseType !== '' && $useType !== $expectedUseType) {
            return false;
        }
    }

    $useTypeIn = synthActionCatalogNormalizeRequirementStringList($requirements['use_type_in'] ?? []);
    if (count($useTypeIn) > 0) {
        if ($useType === '' || !in_array($useType, $useTypeIn, true)) {
            return false;
        }
    }

    $useTypeNotIn = synthActionCatalogNormalizeRequirementStringList($requirements['use_type_not_in'] ?? []);
    if ($useType !== '' && in_array($useType, $useTypeNotIn, true)) {
        return false;
    }

    return true;
}

function synthActionCatalogRequirementsMatch($requirements, $context)
{
    $requirements = synthActionCatalogDecodeJson($requirements, []);
    if (!is_array($requirements) || count($requirements) === 0) {
        return true;
    }

    $context = is_array($context) ? $context : synthActionCatalogGetRuntimeRequirementContext();

    if (!empty($requirements['hide_in_rechat']) && !empty($context['is_rechat'])) {
        return false;
    }
    if (!empty($requirements['show_only_in_rechat']) && empty($context['is_rechat'])) {
        return false;
    }

    $requestTypesAny = synthActionCatalogNormalizeRequirementStringList($requirements['request_types_any'] ?? []);
    if (count($requestTypesAny) > 0 && !in_array(strtolower(trim(strval($context['request_type'] ?? ''))), $requestTypesAny, true)) {
        return false;
    }

    $requestTypesNone = synthActionCatalogNormalizeRequirementStringList($requirements['request_types_none'] ?? []);
    if (count($requestTypesNone) > 0 && in_array(strtolower(trim(strval($context['request_type'] ?? ''))), $requestTypesNone, true)) {
        return false;
    }

    $npcNamesAny = synthActionCatalogNormalizeRequirementStringList($requirements['npc_names_any'] ?? []);
    if (count($npcNamesAny) > 0 && !in_array(strtolower(trim(strval($context['npc_name'] ?? ''))), $npcNamesAny, true)) {
        return false;
    }

    if (isset($requirements['npc_name_in_config_list'])) {
        $allowedNpcNames = synthActionCatalogGetConfigListValues($requirements['npc_name_in_config_list']);
        if (count($allowedNpcNames) > 0 && !in_array(strtolower(trim(strval($context['npc_name'] ?? ''))), $allowedNpcNames, true)) {
            return false;
        }
    }

    if (isset($requirements['npc_name_in_action_config_list'])) {
        $allowedNpcNames = synthActionCatalogGetActionConfigListValues(
            $context['action_config'] ?? [],
            $requirements['npc_name_in_action_config_list']
        );
        if (count($allowedNpcNames) > 0 && !in_array(strtolower(trim(strval($context['npc_name'] ?? ''))), $allowedNpcNames, true)) {
            return false;
        }
    }

    if (!synthActionCatalogNpcMatchesFactionRequirement(
        $context['npc_master'] ?? null,
        $context['npc_data'] ?? [],
        $requirements['npc_factions_any'] ?? [],
        false
    )) {
        return false;
    }

    if (!synthActionCatalogNpcMatchesFactionRequirement(
        $context['npc_master'] ?? null,
        $context['npc_data'] ?? [],
        $requirements['npc_factions_all'] ?? [],
        true
    )) {
        return false;
    }

    if (!synthActionCatalogMatchesActivityRequirements($requirements['activity'] ?? [], $context['activity_status'] ?? [])) {
        return false;
    }

    return true;
}

function synthActionCatalogGetLastActionsIssuedMap()
{
    static $cachedKey = null;
    static $cachedRows = null;

    if (!\Synth\Bootstrap::has('db') || !(\Synth\Bootstrap::db() instanceof sql)) {
        return [];
    }

    $localActorName = trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? ''));
    if ($localActorName === '') {
        return [];
    }

    $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($event['protocol_version'] ?? 1) === 2) {
        require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';
        // Current-turn issuance can advance after a read; never reuse the legacy name-only cache.
        return synth_protocol_last_actions_issued(\Synth\Bootstrap::db(), $event, $localActorName);
    }

    if ($cachedKey === $localActorName && is_array($cachedRows)) {
        return $cachedRows;
    }

    $rows = synthActionCatalogDao()->lastIssuedForActor($localActorName);

    $cachedKey = $localActorName;
    $cachedRows = [];
    foreach ($rows as $row) {
        $actionCode = trim(strval($row['action'] ?? ''));
        if ($actionCode === '') {
            continue;
        }

        $cachedRows[$actionCode] = $row;
    }

    return $cachedRows;
}

function synthActionCatalogIsActionOnCooldown($codeName, $cooldownSeconds)
{
    $codeName = trim(strval($codeName));
    $cooldownSeconds = intval($cooldownSeconds);
    if ($codeName === '' || $cooldownSeconds <= 0 || empty(\Synth\Bootstrap::gameRequest()[2])) {
        return false;
    }

    require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/utils_game_timestamp.php';

    $lastActionsIssuedMap = synthActionCatalogGetLastActionsIssuedMap();
    if (!isset($lastActionsIssuedMap[$codeName])) {
        return false;
    }

    $ingameNow = convert_gamets2seconds(\Synth\Bootstrap::gameRequest()[2]);
    $lastTriggered = convert_gamets2seconds($lastActionsIssuedMap[$codeName]["gamets"] ?? 0);
    if ($ingameNow <= 0 || $lastTriggered <= 0) {
        return false;
    }

    return ($ingameNow - $lastTriggered) < $cooldownSeconds;
}

function synthActionCatalogRowMatchesRequirements($row, $context = null)
{
    if (!is_array($row)) {
        return true;
    }

    $metadata = synthActionCatalogDecodeJson($row['metadata'] ?? [], []);
    $context = is_array($context) ? $context : synthActionCatalogGetRuntimeRequirementContext();
    $context['action_config'] = function_exists('synthActionCatalogGetResolvedCustomConfig')
        ? synthActionCatalogGetResolvedCustomConfig($row['code_name'] ?? '', $row)
        : [];

    if (!synthActionCatalogRequirementsMatch($metadata['requirements'] ?? [], $context)) {
        return false;
    }

    $cooldownSeconds = intval($metadata['cooldown_seconds'] ?? 0);
    if ($cooldownSeconds > 0 && synthActionCatalogIsActionOnCooldown($row['code_name'] ?? '', $cooldownSeconds)) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'FUNCTIONS COOLDOWN', "Action '{$row['code_name']}' is on cooldown for {$cooldownSeconds} seconds.");
        return false;
    }

    return true;
}

function synthActionCatalogResetCache()
{
    \Synth\Bootstrap::forget('SYNTH_ACTION_CATALOG_DB_READY');
    \Synth\Bootstrap::forget('SYNTH_ACTION_CATALOG_ROWS_BY_CODE');
}

function synthActionCatalogDbReady()
{
    if (\Synth\Bootstrap::has('SYNTH_ACTION_CATALOG_DB_READY')) {
        return \Synth\Bootstrap::config("SYNTH_ACTION_CATALOG_DB_READY");
    }

    if ((\Synth\Bootstrap::config("DBDRIVER") ?? '') !== 'postgresql') {
        \Synth\Bootstrap::set('SYNTH_ACTION_CATALOG_DB_READY', false);
        return false;
    }

    if (!\Synth\Bootstrap::has('db') || !(\Synth\Bootstrap::db() instanceof sql)) {
        \Synth\Bootstrap::set('SYNTH_ACTION_CATALOG_DB_READY', false);
        return false;
    }

    $ready = synthActionCatalogDao()->tablesExist();
    \Synth\Bootstrap::set('SYNTH_ACTION_CATALOG_DB_READY', $ready);
    return $ready;
}

function synthActionCatalogGetExistingCustomImportVersion($codeName)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '' || !synthActionCatalogDbReady()) {
        return null;
    }

    $row = synthActionCatalogDao()->customImportVersion($codeName);

    if (!is_array($row) || !array_key_exists('import_version', $row)) {
        return null;
    }

    return synthActionCatalogNormalizeImportVersion($row['import_version']);
}

function synthActionCatalogResolveFunctionCodeName($functionName)
{
    $resolver = \Synth\Bootstrap::config('SYNTH_ACTION_CODE_RESOLVER') ?? null;
    if (is_callable($resolver)) {
        return $resolver($functionName);
    }

    return function_exists('getFunctionCodeName') ? getFunctionCodeName($functionName) : false;
}

function synthBuildActionCatalogFunctionDefinitionsByCode($runtimeFunctions = null)
{
    $definitions = [];
    $runtimeFunctions = is_array($runtimeFunctions) ? $runtimeFunctions : (\Synth\Bootstrap::config("FUNCTIONS") ?? []);
    $canonicalCodes = synthActionCatalogCanonicalActionCodeSet();

    foreach ($runtimeFunctions as $functionEntry) {
        if (!is_array($functionEntry) || empty($functionEntry['name'])) {
            continue;
        }

        $codeName = synthActionCatalogResolveFunctionCodeName($functionEntry['name']);
        if ($codeName === false || !isset($canonicalCodes[$codeName])) {
            continue;
        }

        $definitions[$codeName] = $functionEntry;
    }

    return $definitions;
}

function synthBuildActionCatalogSeedRows($actionNames, $descriptions, $returnMessages, $currentEnabledCodes = [], $defaultEnabledCodes = [], $functionDefinitionsByCode = [], $seedDefaultsByCode = null)
{
    $seedDefaultsByCode = is_array($seedDefaultsByCode) ? $seedDefaultsByCode : synthLoadActionCatalogBaseSeedRowsFromSeedFile();
    $activationDefaults = count($defaultEnabledCodes) > 0
        ? $defaultEnabledCodes
        : array_unique(array_merge(
            array_keys($seedDefaultsByCode),
            is_array($currentEnabledCodes) ? $currentEnabledCodes : []
        ));
    $allCodeNames = array_unique(array_merge(
        array_keys(is_array($actionNames) ? $actionNames : []),
        array_keys(is_array($descriptions) ? $descriptions : []),
        array_keys(is_array($returnMessages) ? $returnMessages : []),
        is_array($currentEnabledCodes) ? $currentEnabledCodes : [],
        $activationDefaults,
        array_keys($seedDefaultsByCode),
        array_keys(is_array($functionDefinitionsByCode) ? $functionDefinitionsByCode : [])
    ));

    natcasesort($allCodeNames);

    $canonicalCodes = synthActionCatalogCanonicalActionCodeSet();
    $scriptProxyPrograms = synthActionCatalogGetBaseScriptProxyPrograms();
    $rows = [];

    foreach ($allCodeNames as $codeName) {
        $codeName = trim(strval($codeName));
        if ($codeName === '' || !isset($canonicalCodes[$codeName])) {
            continue;
        }

        $seedDefaults = is_array($seedDefaultsByCode[$codeName] ?? null) ? $seedDefaultsByCode[$codeName] : [];
        $availableToNpc = synthActionCatalogToBool($seedDefaults['available_to_npc'] ?? false);
        $availableToFollowers = synthActionCatalogToBool($seedDefaults['available_to_followers'] ?? false);
        $availableToNarrator = synthActionCatalogToBool($seedDefaults['available_to_narrator'] ?? false);
        $isActivated = array_key_exists('is_activated', $seedDefaults)
            ? synthActionCatalogToBool($seedDefaults['is_activated'])
            : (in_array($codeName, $activationDefaults, true) || in_array($codeName, $currentEnabledCodes, true));
        $functionDefinition = is_array($functionDefinitionsByCode[$codeName] ?? null) ? $functionDefinitionsByCode[$codeName] : [];
        $parameters = synthActionCatalogNormalizeParameterSchema($functionDefinition['parameters'] ?? null);
        $scriptProxyProgram = $scriptProxyPrograms[$codeName] ?? null;
        $metadata = synthActionCatalogBuildBaseMetadata($codeName, $scriptProxyProgram);

        $rows[$codeName] = [
            'code_name' => $codeName,
            'action_name' => isset($actionNames[$codeName]) && trim(strval($actionNames[$codeName])) !== ''
                ? synthNormalizeActionCatalogDisplayActionName($actionNames[$codeName])
                : $codeName,
            'description' => isset($descriptions[$codeName]) ? synthNormalizeActionCatalogDisplayText($descriptions[$codeName]) : '',
            'return_message' => isset($returnMessages[$codeName]) ? synthNormalizeActionCatalogDisplayText($returnMessages[$codeName]) : '',
            'available_to_npc' => $availableToNpc,
            'available_to_followers' => $availableToFollowers,
            'available_to_narrator' => $availableToNarrator,
            'is_activated' => $isActivated,
            'parameters_json' => $parameters,
            'metadata' => $metadata,
            'game_function' => synthActionCatalogIsGameFunction($metadata),
            'import_version' => 0,
            'script_proxy_program' => $scriptProxyProgram,
        ];
    }

    return $rows;
}

function synthDeleteNonCanonicalActionCatalogRows($updateCustomRows = true)
{
    if (!synthActionCatalogDbReady()) {
        return;
    }

    $canonicalCodes = synthActionCatalogCanonicalActionCodes();
    if (count($canonicalCodes) === 0) {
        return;
    }

    synthActionCatalogDao()->deleteExcept(array_values($canonicalCodes), (bool) $updateCustomRows);
}

function synthSyncActionCatalogBaseRows($rowsByCode, $updateCustomRows = true)
{
    if (!synthActionCatalogDbReady()) {
        return;
    }

    synthDeleteNonCanonicalActionCatalogRows($updateCustomRows);
    synthDeleteUnexpectedBaseActionCatalogRows($rowsByCode, $updateCustomRows);

    $existingCustomMetadataByCode = [];
    if ($updateCustomRows) {
        $existingCustomRows = synthActionCatalogDao()->customMetadata();
        foreach ($existingCustomRows as $existingCustomRow) {
            $existingCodeName = strtolower(trim(strval($existingCustomRow['code_name'] ?? '')));
            if ($existingCodeName === '') {
                continue;
            }

            $existingCustomMetadataByCode[$existingCodeName] = synthActionCatalogDecodeJson($existingCustomRow['metadata'] ?? [], []);
        }
    }

    foreach ($rowsByCode as $row) {
        if (!is_array($row) || empty($row['code_name'])) {
            continue;
        }

        $preservedCustomMetadata = synthActionCatalogMergePreservedCustomMetadata(
            $row['metadata'] ?? [],
            $existingCustomMetadataByCode[strtolower(trim(strval($row['code_name'])))] ?? []
        );

        $values = [
            'code_name' => $row['code_name'],
            'action_name' => $row['action_name'] ?? '',
            'description' => $row['description'] ?? '',
            'return_message' => $row['return_message'] ?? '',
            'available_to_npc' => !empty($row['available_to_npc']),
            'available_to_followers' => !empty($row['available_to_followers']),
            'available_to_narrator' => !empty($row['available_to_narrator']),
            'is_activated' => !empty($row['is_activated']),
            'parameters_json' => $row['parameters_json'] ?? [],
            'metadata' => $row['metadata'] ?? [],
            'game_function' => !empty($row['game_function']),
            'import_version' => synthActionCatalogNormalizeImportVersion($row['import_version'] ?? 0),
            'script_proxy_program' => $row['script_proxy_program'] ?? null,
        ];
        synthActionCatalogDao()->upsertBase($values);

        if ($updateCustomRows) {
            synthActionCatalogDao()->updateCustomFromBase(['metadata' => $preservedCustomMetadata] + $values);
        }
    }

    synthActionCatalogResetCache();
}

function synthDeleteUnexpectedBaseActionCatalogRows($rowsByCode, $updateCustomRows = true)
{
    if (!synthActionCatalogDbReady()) {
        return;
    }

    $seedCodeLiterals = [];
    foreach ($rowsByCode as $row) {
        if (!is_array($row) || empty($row['code_name'])) {
            continue;
        }

        $seedCodeLiterals[] = strtolower(trim(strval($row['code_name'])));
    }

    if (count($seedCodeLiterals) === 0) {
        return;
    }

    synthActionCatalogDao()->deleteBuiltinsExcept($seedCodeLiterals, (bool) $updateCustomRows);
}

// The catalog rows by code name. A built-in action's row is its declaration (managers/ActionsManager) with its Action
// Editor row merged over it (ActionRegistry::rows: text and activation only). Any other action is read from the
// combined view, as before: its custom row, else its base row.
function synthGetActionCatalogRowsByCode()
{
    if (\Synth\Bootstrap::has('SYNTH_ACTION_CATALOG_ROWS_BY_CODE')) {
        return \Synth\Bootstrap::config("SYNTH_ACTION_CATALOG_ROWS_BY_CODE");
    }

    \Synth\Bootstrap::set('SYNTH_ACTION_CATALOG_ROWS_BY_CODE', []);
    if (!synthActionCatalogDbReady()) {
        return \Synth\Bootstrap::config("SYNTH_ACTION_CATALOG_ROWS_BY_CODE");
    }

    $customRows = synthActionCatalogDao()->customRows();
    $baseRows = synthActionCatalogDao()->baseRows();

    $declaredCodeByLowerCode = [];
    foreach (\Synth\Managers\ActionsManager\ActionRegistry::codes() as $declaredCode) {
        $declaredCodeByLowerCode[strtolower($declaredCode)] = $declaredCode;
    }

    $baseByLowerCode = [];
    foreach ((array) $baseRows as $row) {
        $lowerCode = strtolower(trim(strval($row['code_name'] ?? '')));
        if ($lowerCode !== '') {
            $baseByLowerCode[$lowerCode] = $row;
        }
    }

    $declaredOverrides = [];
    $otherRows = [];
    foreach ((array) $customRows as $row) {
        $lowerCode = strtolower(trim(strval($row['code_name'] ?? '')));
        if ($lowerCode === '') {
            continue;
        }
        if (isset($declaredCodeByLowerCode[$lowerCode])) {
            $declaredOverrides[$declaredCodeByLowerCode[$lowerCode]] = synthActionCatalogEditedFields($row, $baseByLowerCode[$lowerCode] ?? null);
            continue;
        }
        $otherRows[$lowerCode] = $row;
    }
    foreach ($baseByLowerCode as $lowerCode => $row) {
        if (!isset($declaredCodeByLowerCode[$lowerCode]) && !isset($otherRows[$lowerCode])) {
            $otherRows[$lowerCode] = $row;
        }
    }

    foreach (\Synth\Managers\ActionsManager\ActionRegistry::rows($declaredOverrides) as $codeName => $row) {
        $row['action_name'] = synthNormalizeActionCatalogDisplayActionName(strval($row['action_name']));
        $row['parameters_json'] = synthActionCatalogNormalizeParameterSchema($row['parameters_json']);
        \Synth\Bootstrap::setAt('SYNTH_ACTION_CATALOG_ROWS_BY_CODE', $codeName, $row);
    }

    foreach ($otherRows as $row) {
        $codeName = trim(strval($row['code_name'] ?? ''));
        if ($codeName === '') {
            continue;
        }

        $normalizedRow = [
            'code_name' => $codeName,
            'action_name' => synthNormalizeActionCatalogDisplayActionName(strval($row['action_name'] ?? $codeName)),
            'description' => strval($row['description'] ?? ''),
            'return_message' => strval($row['return_message'] ?? ''),
            'available_to_npc' => synthActionCatalogToBool($row['available_to_npc'] ?? false),
            'available_to_followers' => synthActionCatalogToBool($row['available_to_followers'] ?? false),
            'available_to_narrator' => synthActionCatalogToBool($row['available_to_narrator'] ?? false),
            'is_activated' => synthActionCatalogToBool($row['is_activated'] ?? false),
            'parameters_json' => synthActionCatalogNormalizeParameterSchema(
                synthActionCatalogDecodeJson($row['parameters_json'] ?? [], [])
            ),
            'metadata' => synthActionCatalogDecodeJson($row['metadata'] ?? [], []),
            'game_function' => synthActionCatalogToBool($row['game_function'] ?? false),
            'import_version' => synthActionCatalogNormalizeImportVersion($row['import_version'] ?? 0),
            'script_proxy_program' => synthActionCatalogDecodeJson($row['script_proxy_program'] ?? null, []),
        ];
        \Synth\Bootstrap::setAt('SYNTH_ACTION_CATALOG_ROWS_BY_CODE', $codeName, $normalizedRow);
    }

    return \Synth\Bootstrap::config("SYNTH_ACTION_CATALOG_ROWS_BY_CODE");
}

// The fields of a built-in action's Action Editor row that the user really edited. The editor copies the whole stored
// base row when it saves a toggle, so text equal to that base row is the shipped text, not an edit, and is left out:
// the declaration's own text then stands. Activation is always kept.
function synthActionCatalogEditedFields(array $customRow, ?array $baseRow): array
{
    $edited = $customRow;
    if ($baseRow === null) {
        return $edited;
    }
    foreach (['action_name', 'description', 'return_message'] as $field) {
        if (strval($customRow[$field] ?? '') === strval($baseRow[$field] ?? '')) {
            unset($edited[$field]);
        }
    }
    $customParameters = synthActionCatalogDecodeJson($customRow['parameters_json'] ?? [], []);
    $baseParameters = synthActionCatalogDecodeJson($baseRow['parameters_json'] ?? [], []);
    $customProperties = is_array($customParameters['properties'] ?? null) ? $customParameters['properties'] : [];
    foreach (is_array($baseParameters['properties'] ?? null) ? $baseParameters['properties'] : [] as $name => $property) {
        if (isset($customProperties[$name]) && is_array($customProperties[$name]) && is_array($property)
            && strval($customProperties[$name]['description'] ?? '') === strval($property['description'] ?? '')) {
            unset($customProperties[$name]['description']);
        }
    }
    $edited['parameters_json'] = ['properties' => $customProperties];

    return $edited;
}

function synthGetActionCatalogRow($codeName)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return null;
    }

    $rowsByCode = synthGetActionCatalogRowsByCode();
    return $rowsByCode[$codeName] ?? null;
}

function synthActionCatalogMetadataFlagEnabled($codeName, $flagName): bool
{
    $flagName = trim(strval($flagName));
    if ($flagName === '') {
        return false;
    }

    $row = synthGetActionCatalogRow($codeName);
    if (!is_array($row)) {
        return false;
    }

    $metadata = $row['metadata'] ?? [];
    if (!is_array($metadata) || !array_key_exists($flagName, $metadata)) {
        return false;
    }

    return synthActionCatalogToBool($metadata[$flagName]);
}

function synthFindActionCatalogRowByNameOrCode($actionNameOrCode, $requireCurrentMode = false)
{
    $actionNameOrCode = trim(strval($actionNameOrCode));
    if ($actionNameOrCode === '') {
        return null;
    }

    $rowsByCode = synthGetActionCatalogRowsByCode();
    if (count($rowsByCode) === 0) {
        return null;
    }

    $normalizedSearchName = function_exists('synthNormalizeActionCatalogDisplayActionName')
        ? trim(strval(synthNormalizeActionCatalogDisplayActionName($actionNameOrCode)))
        : $actionNameOrCode;

    $matchedRow = null;
    foreach ($rowsByCode as $row) {
        if (!is_array($row) || empty($row['code_name'])) {
            continue;
        }
        if ($requireCurrentMode && !synthActionCatalogRowIsAvailableInCurrentMode($row)) {
            continue;
        }

        $rowCodeName = trim(strval($row['code_name'] ?? ''));
        $rawActionName = trim(strval($row['action_name'] ?? ''));
        $runtimeActionName = function_exists('synthFormatActionPromptTemplate')
            ? trim(strval(synthFormatActionPromptTemplate($rawActionName, [], $row)))
            : $rawActionName;
        $normalizedRuntimeActionName = function_exists('synthNormalizeActionCatalogDisplayActionName')
            ? trim(strval(synthNormalizeActionCatalogDisplayActionName($runtimeActionName)))
            : $runtimeActionName;

        $isMatch = strcasecmp($rowCodeName, $actionNameOrCode) === 0
            || strcasecmp($rawActionName, $actionNameOrCode) === 0
            || strcasecmp($runtimeActionName, $actionNameOrCode) === 0
            || ($normalizedSearchName !== '' && strcasecmp($normalizedRuntimeActionName, $normalizedSearchName) === 0);
        if (!$isMatch) {
            continue;
        }

        if ($matchedRow === null || synthActionCatalogShouldPreferRowForActionName($row, $matchedRow)) {
            $matchedRow = $row;
        }
    }

    return $matchedRow;
}

function synthResolveActionCatalogCodeName($actionNameOrCode, $requireCurrentMode = false)
{
    $row = synthFindActionCatalogRowByNameOrCode($actionNameOrCode, $requireCurrentMode);
    if (!is_array($row) || empty($row['code_name'])) {
        return false;
    }

    return trim(strval($row['code_name']));
}

function synthFindActionCatalogActionNameConflict($actionName, $excludeCodeName = '')
{
    $actionName = trim(strval($actionName));
    $excludeCodeName = trim(strval($excludeCodeName));
    if ($actionName === '') {
        return null;
    }

    $rowsByCode = synthGetActionCatalogRowsByCode();
    if (count($rowsByCode) === 0) {
        return null;
    }

    $normalizedSearchName = function_exists('synthNormalizeActionCatalogDisplayActionName')
        ? trim(strval(synthNormalizeActionCatalogDisplayActionName($actionName)))
        : $actionName;
    if ($normalizedSearchName === '') {
        return null;
    }

    foreach ($rowsByCode as $row) {
        if (!is_array($row) || empty($row['code_name'])) {
            continue;
        }

        $rowCodeName = trim(strval($row['code_name'] ?? ''));
        if ($rowCodeName === '') {
            continue;
        }
        if ($excludeCodeName !== '' && strcasecmp($rowCodeName, $excludeCodeName) === 0) {
            continue;
        }

        $rawActionName = trim(strval($row['action_name'] ?? ''));
        $runtimeActionName = function_exists('synthFormatActionPromptTemplate')
            ? trim(strval(synthFormatActionPromptTemplate($rawActionName, [], $row)))
            : $rawActionName;
        $normalizedCodeName = function_exists('synthNormalizeActionCatalogDisplayActionName')
            ? trim(strval(synthNormalizeActionCatalogDisplayActionName($rowCodeName)))
            : $rowCodeName;
        $normalizedRawActionName = function_exists('synthNormalizeActionCatalogDisplayActionName')
            ? trim(strval(synthNormalizeActionCatalogDisplayActionName($rawActionName)))
            : $rawActionName;
        $normalizedRuntimeActionName = function_exists('synthNormalizeActionCatalogDisplayActionName')
            ? trim(strval(synthNormalizeActionCatalogDisplayActionName($runtimeActionName)))
            : $runtimeActionName;

        if (
            ($normalizedCodeName !== '' && strcasecmp($normalizedCodeName, $normalizedSearchName) === 0) ||
            ($normalizedRawActionName !== '' && strcasecmp($normalizedRawActionName, $normalizedSearchName) === 0) ||
            ($normalizedRuntimeActionName !== '' && strcasecmp($normalizedRuntimeActionName, $normalizedSearchName) === 0)
        ) {
            return $row;
        }
    }

    return null;
}

function synthActionCatalogGetCustomConfigValue($codeName, $configKey, $default = null)
{
    $codeName = trim(strval($codeName));
    $configKey = trim(strval($configKey));
    if ($codeName === '' || $configKey === '') {
        return $default;
    }

    $row = synthGetActionCatalogRow($codeName);
    if (!is_array($row)) {
        return $default;
    }

    $config = synthActionCatalogGetResolvedCustomConfig($codeName, $row);
    if (!array_key_exists($configKey, $config)) {
        return $default;
    }

    return $config[$configKey];
}

function synthLoadEnabledActionCodesForMode($isNpc, $applyRequirements = false)
{
    $rowsByCode = synthGetActionCatalogRowsByCode();
    if (count($rowsByCode) === 0) {
        return [];
    }

    $enabledCodes = [];
    foreach ($rowsByCode as $codeName => $row) {
        if (!$row['is_activated']) {
            continue;
        }

        if ($applyRequirements && !synthActionCatalogRowMatchesRequirements($row)) {
            continue;
        }

        if (synthActionCatalogIsNarratorMode()) {
            if (!empty($row['available_to_narrator'])) {
                $enabledCodes[] = $codeName;
            }
        } elseif ($isNpc && !empty($row['available_to_npc'])) {
            $enabledCodes[] = $codeName;
        } elseif (!$isNpc && !empty($row['available_to_followers'])) {
            $enabledCodes[] = $codeName;
        }
    }

    return array_values(array_unique($enabledCodes));
}

function synthActionCatalogIsActionEnabled($codeName)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return false;
    }
    if ($codeName==='ReadQuests' && !synth_protocol_player_journal_action_allowed()) return false;

    $rowsByCode = synthGetActionCatalogRowsByCode();
    if (!isset($rowsByCode[$codeName])) {
        return true;
    }

    return !empty($rowsByCode[$codeName]['is_activated']);
}

function synthActionCatalogIsNarratorMode()
{
    $role=synth_protocol_owned_response_role();
    if ($role!==null) return $role==='narrator';
    $requestType = strtolower(trim(strval(\Synth\Bootstrap::gameRequest()[0] ?? '')));
    if (in_array($requestType, [
        'narrator_inputtext',
        'narration',
        'narrator_welcome',
        'narrator_quest_comment',
    ], true)) {
        return true;
    }

    if (!empty(\Synth\Bootstrap::config('DIRECT_NARRATOR_DIALOGUE'))) {
        return true;
    }

    return strcasecmp(trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? '')), 'The Narrator') === 0;
}

function synthActionCatalogBuildFunctionEntryFromRow($row)
{
    if (!is_array($row) || empty($row['code_name']) || trim(strval($row['action_name'] ?? '')) === '') {
        return null;
    }

    $runtimeActionName = function_exists('synthFormatActionPromptTemplate')
        ? synthFormatActionPromptTemplate(strval($row['action_name'] ?? ''), [], $row)
        : strval($row['action_name'] ?? '');
    $runtimeDescription = function_exists('synthFormatActionPromptTemplate')
        ? synthFormatActionPromptTemplate(strval($row['description'] ?? ''), [], $row)
        : strval($row['description'] ?? '');

    return [
        'name' => $runtimeActionName,
        'description' => $runtimeDescription,
        'parameters' => synthActionCatalogNormalizeParameterSchema($row['parameters_json'] ?? null),
    ];
}

function synthActionCatalogRowIsAvailableInCurrentMode($row)
{
    if (synthActionCatalogIsNarratorMode()) {
        return !empty($row['available_to_narrator']);
    }

    $isNpcMode = !empty(\Synth\Bootstrap::config('IS_NPC'));
    if ($isNpcMode) {
        return !empty($row['available_to_npc']);
    }

    return !empty($row['available_to_followers']);
}

function synthActionCatalogHasBaseRows()
{
    if (!synthActionCatalogDbReady()) {
        return false;
    }

    return synthActionCatalogDao()->hasBaseRow();
}

function synthGetActionCatalogBaseSeedFilePath()
{
    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'core_action_seed.sql';
}

function synthSeedActionCatalogBaseRowsFromSeedFile()
{
    if (!synthActionCatalogDbReady()) {
        return false;
    }

    $seedFile = synthGetActionCatalogBaseSeedFilePath();
    if (!file_exists($seedFile)) {
        return false;
    }

    $sql = trim(strval(file_get_contents($seedFile)));
    if ($sql === '') {
        return false;
    }

    try {
        synthActionCatalogDao()->runSeed($sql);
        synthActionCatalogResetCache();
        return synthActionCatalogHasBaseRows();
    } catch (Throwable $e) {
        if (class_exists('Logger')) {
            Logger::warn("core_action seed import failed: " . $e->getMessage());
        }
    }

    return false;
}

function synthEnsureActionCatalogBaseRowsSeeded($rowsByCode)
{
    if (!synthActionCatalogDbReady() || synthActionCatalogHasBaseRows()) {
        return false;
    }

    if (synthSeedActionCatalogBaseRowsFromSeedFile()) {
        return true;
    }

    synthSyncActionCatalogBaseRows($rowsByCode, false);
    synthActionCatalogResetCache();
    return true;
}

function synthActionCatalogRowIsUsableInCurrentContext($row)
{
    if (!is_array($row) || empty($row['is_activated'])) {
        return false;
    }

    if (!synthActionCatalogRowIsAvailableInCurrentMode($row)) {
        return false;
    }

    return synthActionCatalogRowMatchesRequirements($row);
}

function synthActionCatalogShouldPreferRowForActionName($candidateRow, $currentRow)
{
    $candidateAvailable = synthActionCatalogRowIsUsableInCurrentContext($candidateRow);
    $currentAvailable = synthActionCatalogRowIsUsableInCurrentContext($currentRow);
    if ($candidateAvailable !== $currentAvailable) {
        return $candidateAvailable;
    }

    $candidateEnabled = !empty($candidateRow['is_activated']);
    $currentEnabled = !empty($currentRow['is_activated']);
    if ($candidateEnabled !== $currentEnabled) {
        return $candidateEnabled;
    }

    $candidateBuiltin = !empty(($candidateRow['metadata'] ?? [])['builtin']);
    $currentBuiltin = !empty(($currentRow['metadata'] ?? [])['builtin']);
    if ($candidateBuiltin !== $currentBuiltin) {
        return !$candidateBuiltin;
    }

    $candidateDispatch = strtolower(trim(strval(($candidateRow['metadata'] ?? [])['dispatch'] ?? '')));
    $currentDispatch = strtolower(trim(strval(($currentRow['metadata'] ?? [])['dispatch'] ?? '')));
    if ($candidateDispatch !== $currentDispatch) {
        if ($candidateDispatch === 'script_proxy') {
            return true;
        }
        if ($currentDispatch === 'script_proxy') {
            return false;
        }
    }

    return false;
}

function synthActionCatalogApplyRowsToRuntimeFunctions()
{
    $rowsByCode = synthGetActionCatalogRowsByCode();
    if (count($rowsByCode) === 0) {
        return;
    }

    $runtimeFunctionMap = [];
    $fallbackBaseFunctionMap = is_array(\Synth\Bootstrap::config("SYNTH_BASE_FUNCTIONS_FALLBACK") ?? null)
        ? \Synth\Bootstrap::config("SYNTH_BASE_FUNCTIONS_FALLBACK")
        : [];
    foreach (\Synth\Bootstrap::config("FUNCTIONS") ?? [] as $functionEntry) {
        if (!is_array($functionEntry) || empty($functionEntry['name'])) {
            continue;
        }

        $codeName = synthActionCatalogResolveFunctionCodeName($functionEntry['name']);
        if ($codeName === false) {
            continue;
        }

        if (isset($fallbackBaseFunctionMap[$codeName])) {
            continue;
        }

        $runtimeFunctionMap[$codeName] = $functionEntry;
    }

    foreach ($rowsByCode as $codeName => $row) {
        $runtimeActionName = function_exists('synthFormatActionPromptTemplate')
            ? synthFormatActionPromptTemplate(strval($row['action_name'] ?? ''), [], $row)
            : strval($row['action_name'] ?? '');
        $runtimeDescription = function_exists('synthFormatActionPromptTemplate')
            ? synthFormatActionPromptTemplate($row['description'] ?? '', [], $row)
            : strval($row['description'] ?? '');

        \Synth\Bootstrap::setAt('F_NAMES', $codeName, $runtimeActionName);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, $runtimeDescription);
        \Synth\Bootstrap::setAt('F_RETURNMESSAGES', $codeName, strval($row['return_message'] ?? ''));

        $catalogFunctionEntry = synthActionCatalogBuildFunctionEntryFromRow($row);
        if ($catalogFunctionEntry === null) {
            continue;
        }

        $catalogFunctionEntry['description'] = $runtimeDescription;

        if (isset($runtimeFunctionMap[$codeName])) {
            $runtimeFunctionMap[$codeName]['name'] = $catalogFunctionEntry['name'];
            $runtimeFunctionMap[$codeName]['description'] = $runtimeDescription;
            $runtimeFunctionMap[$codeName]['parameters'] = $catalogFunctionEntry['parameters'];
        } else {
            $runtimeFunctionMap[$codeName] = $catalogFunctionEntry;
        }
    }

    $preferredCodeByActionName = [];
    foreach ($runtimeFunctionMap as $codeName => $functionEntry) {
        $actionName = trim(strval($functionEntry['name'] ?? ''));
        if ($actionName === '') {
            continue;
        }

        if (!isset($preferredCodeByActionName[$actionName])) {
            $preferredCodeByActionName[$actionName] = $codeName;
            continue;
        }

        $currentCode = $preferredCodeByActionName[$actionName];
        $candidateRow = $rowsByCode[$codeName] ?? ['metadata' => ['builtin' => true], 'is_activated' => true];
        $currentRow = $rowsByCode[$currentCode] ?? ['metadata' => ['builtin' => true], 'is_activated' => true];
        if (synthActionCatalogShouldPreferRowForActionName($candidateRow, $currentRow)) {
            $preferredCodeByActionName[$actionName] = $codeName;
        }
    }

    $dedupedRuntimeFunctionMap = [];
    foreach ($preferredCodeByActionName as $actionName => $codeName) {
        if (isset($runtimeFunctionMap[$codeName])) {
            $dedupedRuntimeFunctionMap[$codeName] = $runtimeFunctionMap[$codeName];
        }
    }

    \Synth\Bootstrap::set('SYNTH_ACTION_NAME_PREFERRED_CODE', $preferredCodeByActionName);
    \Synth\Bootstrap::set('BASE_FUNCTIONS', $dedupedRuntimeFunctionMap);
    \Synth\Bootstrap::set('FUNCTIONS', array_values($dedupedRuntimeFunctionMap));
}

function synthActionCatalogUpsertCustomToggle($codeName, $enabled)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '' || !synthActionCatalogDbReady()) {
        return false;
    }

    $row = synthActionCatalogDao()->combinedRow($codeName);

    if (!$row) {
        return false;
    }

    $result = synthActionCatalogDao()->upsertCustom(synthActionCatalogCustomValues($row, $codeName, [
        'action_name' => synthNormalizeActionCatalogDisplayActionName(strval($row['action_name'] ?? '')),
        'is_activated' => (bool) $enabled,
    ]));

    synthActionCatalogResetCache();
    return $result;
}

// A combined-view row as the custom-row upsert writes it, with the given fields replaced.
function synthActionCatalogCustomValues(array $row, string $codeName, array $replace): array
{
    return $replace + [
        'code_name' => $row['code_name'] ?? $codeName,
        'action_name' => $row['action_name'] ?? '',
        'description' => $row['description'] ?? '',
        'return_message' => $row['return_message'] ?? '',
        'available_to_npc' => synthActionCatalogToBool($row['available_to_npc'] ?? false),
        'available_to_followers' => synthActionCatalogToBool($row['available_to_followers'] ?? false),
        'available_to_narrator' => synthActionCatalogToBool($row['available_to_narrator'] ?? false),
        'is_activated' => synthActionCatalogToBool($row['is_activated'] ?? false),
        'parameters_json' => $row['parameters_json'] ?? [],
        'metadata' => $row['metadata'] ?? [],
        'game_function' => synthActionCatalogToBool($row['game_function'] ?? false),
        'import_version' => synthActionCatalogNormalizeImportVersion($row['import_version'] ?? 0),
        'script_proxy_program' => $row['script_proxy_program'] ?? null,
    ];
}

function synthActionCatalogUpsertCustomTextFields($codeName, $fieldValues)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '' || !is_array($fieldValues) || !synthActionCatalogDbReady()) {
        return false;
    }

    $row = synthActionCatalogDao()->combinedRow($codeName);

    if (!$row) {
        return false;
    }

    $actionName = synthNormalizeActionCatalogDisplayActionName(strval($fieldValues['action_name'] ?? ($row['action_name'] ?? '')));
    if ($actionName === '') {
        return false;
    }
    if (function_exists('synthFindActionCatalogActionNameConflict')) {
        $conflictingRow = synthFindActionCatalogActionNameConflict($actionName, $codeName);
        if (is_array($conflictingRow) && !empty($conflictingRow['code_name'])) {
            return false;
        }
    }

    $description = strval($fieldValues['description'] ?? ($row['description'] ?? ''));
    $returnMessage = strval($fieldValues['return_message'] ?? ($row['return_message'] ?? ''));

    $result = synthActionCatalogDao()->upsertCustom(synthActionCatalogCustomValues($row, $codeName, [
        'action_name' => $actionName,
        'description' => $description,
        'return_message' => $returnMessage,
    ]));

    synthActionCatalogResetCache();
    return $result;
}

function synthActionCatalogUpsertCustomRow($row)
{
    if (!is_array($row) || !synthActionCatalogDbReady()) {
        return false;
    }

    $codeName = trim(strval($row['code_name'] ?? ''));
    $actionName = synthNormalizeActionCatalogDisplayActionName(trim(strval($row['action_name'] ?? '')));
    if ($codeName === '' || $actionName === '') {
        return false;
    }

    $parameters = synthActionCatalogNormalizeParameterSchema(
        synthActionCatalogDecodeJson($row['parameters_json'] ?? [], [])
    );

    $metadata = synthActionCatalogDecodeJson($row['metadata'] ?? [], []);
    if (!isset($metadata['dispatch']) || trim(strval($metadata['dispatch'])) === '') {
        $metadata['dispatch'] = !empty($row['script_proxy_program']) ? 'script_proxy' : 'plugin_command';
    }
    if (!array_key_exists('builtin', $metadata)) {
        $metadata['builtin'] = false;
    }
    if (!isset($metadata['status']) || trim(strval($metadata['status'])) === '') {
        $metadata['status'] = 'active';
    }
    if (!isset($metadata['source']) || trim(strval($metadata['source'])) === '') {
        $metadata['source'] = 'core_action_custom';
    }

    $scriptProxyProgram = $row['script_proxy_program'] ?? null;
    if ($scriptProxyProgram !== null) {
        $scriptProxyProgram = synthActionCatalogDecodeJson($scriptProxyProgram, []);
    }

    $gameFunction = array_key_exists('game_function', $row)
        ? synthActionCatalogToBool($row['game_function'])
        : synthActionCatalogIsGameFunction($metadata);
    $importVersion = synthActionCatalogNormalizeImportVersion($row['import_version'] ?? 0);

    $result = synthActionCatalogDao()->upsertCustom([
        'code_name' => $codeName,
        'action_name' => $actionName,
        'description' => $row['description'] ?? '',
        'return_message' => $row['return_message'] ?? '',
        'available_to_npc' => synthActionCatalogToBool($row['available_to_npc'] ?? false),
        'available_to_followers' => synthActionCatalogToBool($row['available_to_followers'] ?? false),
        'available_to_narrator' => synthActionCatalogToBool($row['available_to_narrator'] ?? false),
        'is_activated' => synthActionCatalogToBool($row['is_activated'] ?? true),
        'parameters_json' => $parameters,
        'metadata' => $metadata,
        'game_function' => $gameFunction,
        'import_version' => $importVersion,
        'script_proxy_program' => $scriptProxyProgram,
    ]);

    synthActionCatalogResetCache();
    return $result !== false;
}

function synthActionCatalogNormalizeRefId($value)
{
    $text = trim(strval($value));
    if ($text === '') {
        return '';
    }

    return stripos($text, '0x') === 0 ? $text : ('0x' . $text);
}

function synthActionCatalogResolveContextPath($context, $path)
{
    if (!is_array($context)) {
        return null;
    }

    $currentValue = $context;
    foreach (explode('.', strval($path)) as $segment) {
        if ($segment === '') {
            continue;
        }

        if (!is_array($currentValue) || !array_key_exists($segment, $currentValue)) {
            return null;
        }

        $currentValue = $currentValue[$segment];
    }

    return $currentValue;
}

function synthActionCatalogResolveTemplateString($value, $context)
{
    if (!is_string($value) || strpos($value, '{{') === false) {
        return $value;
    }

    if (preg_match('/^\{\{\s*([^}]+)\s*\}\}$/', $value, $matches)) {
        $resolved = synthActionCatalogResolveContextPath($context, trim($matches[1]));
        if (is_array($resolved)) {
            return synthActionCatalogJsonEncode($resolved);
        }
        return $resolved;
    }

    return preg_replace_callback('/\{\{\s*([^}]+)\s*\}\}/', function ($matches) use ($context) {
        $resolved = synthActionCatalogResolveContextPath($context, trim($matches[1]));
        if (is_array($resolved)) {
            return synthActionCatalogJsonEncode($resolved);
        }
        return strval($resolved ?? '');
    }, $value);
}

function synthActionCatalogResolveTemplateValue($value, $context)
{
    if (is_array($value)) {
        $resolved = [];
        foreach ($value as $key => $item) {
            $resolved[$key] = synthActionCatalogResolveTemplateValue($item, $context);
        }
        return $resolved;
    }

    return synthActionCatalogResolveTemplateString($value, $context);
}

function synthActionCatalogBuildScriptProxyContext($actionParts, $actionParts2, $parameterDataOverride = null)
{
    $actionCodeName = trim(strval($actionParts2[0] ?? ''));
    $rawParameter = strval($actionParts2[1] ?? '');
    $parameterData = is_array($parameterDataOverride) ? $parameterDataOverride : [];
    $trimmedParameter = trim($rawParameter);
    if (empty($parameterData) && $trimmedParameter !== '' && in_array(substr($trimmedParameter, 0, 1), ['{', '['], true)) {
        $parameterData = synthActionCatalogDecodeJson($trimmedParameter, []);
    }

    if (!is_array($parameterData)) {
        $parameterData = [];
    }

    $npcData = [];
    $npcMetadata = [];
    if (class_exists(\Synth\Core\DbManager\Characters\NpcMaster::class)) {
        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
        $npcData = $npcMaster->getByName($actionParts[0]) ?: [];
        $npcMetadata = is_array($npcData) ? ($npcMaster->getMetadata($npcData) ?: []) : [];
    }

    $parameterTarget = strval($parameterData['target'] ?? $rawParameter);
    $actionRow = $actionCodeName !== '' ? synthGetActionCatalogRow($actionCodeName) : null;
    $resolvedConfig = $actionCodeName !== '' ? synthActionCatalogGetResolvedCustomConfig($actionCodeName, $actionRow) : [];

    return [
        'actor_name' => strval($actionParts[0] ?? ''),
        'actor_refid' => synthActionCatalogNormalizeRefId($npcData['refid'] ?? ''),
        'actor_furniture' => strval($npcMetadata['furniture'] ?? ''),
        'action_name' => $actionCodeName,
        'full_call' => implode('|', $actionParts),
        'parameter_raw' => $rawParameter,
        'parameter_target' => $parameterTarget,
        'parameters' => $parameterData,
        'config' => $resolvedConfig,
        'request_ts' => \Synth\Bootstrap::gameRequest()[1] ?? time(),
        'game_ts' => \Synth\Bootstrap::gameRequest()[2] ?? 0,
        'local_ts' => time(),
        'player_name' => strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? 'Player'),
        'player_refid' => defined('PLAYER_REFID') ? strval(PLAYER_REFID) : '0x00000014',
        'cache_people_limited' => strval(\Synth\Bootstrap::config("CACHE_PEOPLE_LIMITED") ?? ''),
        'cache_location' => strval(\Synth\Bootstrap::config("CACHE_LOCATION") ?? ''),
        'cache_party' => strval(\Synth\Bootstrap::config("CACHE_PARTY") ?? ''),
        'local_ts_ms' => (int) round(microtime(true) * 1000),
    ];
}

function synthActionCatalogExecuteScriptProxyCommands($commands, $context)
{
    if (!is_array($commands) || count($commands) === 0) {
        return false;
    }

    $falloutCommandBuilder = new FalloutCommandBuilder();
    $executed = false;

    foreach ($commands as $command) {
        if (!is_array($command) || !isset($command['cmd_id'])) {
            continue;
        }

        $args = synthActionCatalogResolveTemplateValue($command['args'] ?? [], $context);
        if (!is_array($args)) {
            $args = [];
        }

        $delaySeconds = synthActionCatalogResolveTemplateValue($command['delay_seconds'] ?? 0, $context);
        $localTs = null;
        if (is_numeric($delaySeconds) && floatval($delaySeconds) > 0) {
            $localTs = time() + intval(ceil(floatval($delaySeconds)));
        }

        $json = $falloutCommandBuilder->build(intval($command['cmd_id']), $args);
        $falloutCommandBuilder->send($json, $localTs);
        $executed = true;
    }

    return $executed;
}

function synthActionCatalogExecuteScriptProxyDbInserts($dbInserts, $context)
{
    if (!is_array($dbInserts) || count($dbInserts) === 0) {
        return false;
    }

    $executed = false;
    foreach ($dbInserts as $dbInsert) {
        if (!is_array($dbInsert) || empty($dbInsert['table']) || !is_array($dbInsert['data'] ?? null)) {
            continue;
        }

        $data = synthActionCatalogResolveTemplateValue($dbInsert['data'], $context);
        if (!is_array($data)) {
            continue;
        }

        if (strcasecmp(strval($dbInsert['table']), 'core_action_issued') === 0 && array_key_exists('original', $data)) {
            $data['original'] = synthActionCatalogApplyFollowupChainToActionsIssuedOriginal($data['original']);
        }

        synthActionCatalogDao()->insertRow(strval($dbInsert['table']), $data);
        $executed = true;
    }

    return $executed;
}

function synthActionCatalogExecuteScriptProxyNpcMetadataUpdates($npcMetadataUpdates, $context)
{
    if (!is_array($npcMetadataUpdates) || count($npcMetadataUpdates) === 0) {
        return false;
    }

    $resolvedUpdates = synthActionCatalogResolveTemplateValue($npcMetadataUpdates, $context);
    if (!is_array($resolvedUpdates) || count($resolvedUpdates) === 0) {
        return false;
    }

    require_once dirname(__DIR__, 3).'/lib/core' . DIRECTORY_SEPARATOR . 'activity_status.php';
    return synthApplyNpcMetadataUpdatesByName(
        trim(strval($context['actor_name'] ?? '')),
        $resolvedUpdates
    );
}

function synthActionCatalogBuildScriptProxyReturnArguments($context)
{
    $arguments = is_array($context['parameters'] ?? null) ? $context['parameters'] : [];
    $parameterTarget = trim(strval($context['parameter_target'] ?? ''));
    $parameterRaw = trim(strval($context['parameter_raw'] ?? ''));

    if (!array_key_exists('target', $arguments) && $parameterTarget !== '') {
        $arguments['target'] = $parameterTarget;
    }
    if (!array_key_exists('location', $arguments) && array_key_exists('target', $arguments)) {
        $arguments['location'] = $arguments['target'];
    }
    if (count($arguments) === 0 && $parameterRaw !== '') {
        $arguments['target'] = $parameterRaw;
        $arguments['location'] = $parameterRaw;
    }

    return $arguments;
}

function synthActionCatalogBuildScriptProxyInfoActionMessage($codeName, $context, $row)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return '';
    }

    $arguments = synthActionCatalogBuildScriptProxyReturnArguments($context);
    $actorName = trim(strval($context['actor_name'] ?? ''));
    $hadSYNTHName = \Synth\Bootstrap::exists('SYNTH_NAME');
    $previousSYNTHName = \Synth\Bootstrap::config('SYNTH_NAME') ?? null;

    if ($actorName !== '') {
        \Synth\Bootstrap::set('SYNTH_NAME', $actorName);
    }

    if (function_exists('synthBuildFuncretResultInfoActionMessage')) {
        $message = synthBuildFuncretResultInfoActionMessage($codeName, 'target', $arguments, '');
    } else {
        $template = is_array($row) ? trim(strval($row['return_message'] ?? '')) : '';
        $message = strtr($template, [
            '#TARGET#' => trim(strval($arguments['target'] ?? '')),
            '#ITEM#' => trim(strval($arguments['item'] ?? ($arguments['location'] ?? ''))),
            '#AMOUNT#' => trim(strval($arguments['amount'] ?? '')),
            '#LOCATION#' => trim(strval($arguments['location'] ?? ($arguments['item'] ?? ''))),
            '#SYNTH_NAME#' => strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? 'NPC'),
            '#PLAYER_NAME#' => strval(\Synth\Bootstrap::config('PLAYER_NAME') ?? 'Player'),
        ]);
    }

    if ($hadSYNTHName) {
        \Synth\Bootstrap::set('SYNTH_NAME', $previousSYNTHName);
    } else {
        \Synth\Bootstrap::forget('SYNTH_NAME');
    }

    return trim(strval($message));
}

function synthActionCatalogShouldLogScriptProxyInfoAction($codeName, $row)
{
    $codeName = trim(strval($codeName));
    if ($codeName === '' || !is_array($row) || trim(strval($row['return_message'] ?? '')) === '') {
        return false;
    }

    if (function_exists('isNarratorPrivateActionName') && isNarratorPrivateActionName($codeName)) {
        return false;
    }

    $metadata = $row['metadata'] ?? [];
    if (!is_array($metadata)) {
        $metadata = synthActionCatalogDecodeJson($metadata, []);
    }

    return empty($metadata['suppress_placeholder_infoaction']);
}

function synthActionCatalogLogScriptProxyInfoAction($codeName, $context, $row)
{
    if (!function_exists('logEvent') || !synthActionCatalogShouldLogScriptProxyInfoAction($codeName, $row)) {
        return false;
    }

    $message = synthActionCatalogBuildScriptProxyInfoActionMessage($codeName, $context, $row);
    if ($message === '') {
        return false;
    }

    $gameRequestCopy = \Synth\Bootstrap::gameRequest() ?? [];
    if (!is_array($gameRequestCopy)) {
        return false;
    }

    $gameRequestCopy[0] = 'infoaction';
    $gameRequestCopy[3] = $message;
    logEvent($gameRequestCopy);

    return true;
}

function synthActionCatalogRunScriptProxyProgram($program, $context)
{
    if (!is_array($program) || count($program) === 0) {
        return false;
    }

    $executed = false;

    if (isset($program['switch_on']) && is_array($program['cases'] ?? null)) {
        $switchValue = strval(synthActionCatalogResolveContextPath($context, $program['switch_on']) ?? '');
        $selectedProgram = $program['cases'][$switchValue] ?? ($program['cases']['__default'] ?? null);
        if (is_array($selectedProgram)) {
            $executed = synthActionCatalogRunScriptProxyProgram($selectedProgram, $context) || $executed;
        }
    }

    $executed = synthActionCatalogExecuteScriptProxyCommands($program['commands'] ?? [], $context) || $executed;
    $executed = synthActionCatalogExecuteScriptProxyDbInserts($program['db_inserts'] ?? [], $context) || $executed;
    $executed = synthActionCatalogExecuteScriptProxyNpcMetadataUpdates($program['npc_metadata_updates'] ?? [], $context) || $executed;

    return $executed;
}

function synthActionCatalogExecuteScriptProxyAction($action)
{
    if (!synthActionCatalogDbReady()) {
        return false;
    }

    require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_command_payload.php';
    $decodedAction = synthDecodeActionLine(strval($action));
    $codeName = trim(strval($decodedAction['action'] ?? ''));
    if ($codeName === '') {
        return false;
    }

    $actor = trim(strval($decodedAction['actor'] ?? ''));
    $rawParameter = strval($decodedAction['parameter_string'] ?? '');
    $parameterArgs = array_values($decodedAction['parameter_args'] ?? []);
    $parameterData = is_array($decodedAction['parameter'] ?? null) && !array_is_list($decodedAction['parameter'])
        ? $decodedAction['parameter']
        : [];
    if (empty($parameterData) && count($parameterArgs) === 1) {
        $parameterData = ['target' => $parameterArgs[0]];
    }
    $actionParts = [$actor, 'command', synthEncodeCommandAction($codeName, $parameterArgs)];
    $actionParts2 = array_merge([$codeName], $parameterArgs);

    $row = synthGetActionCatalogRow($codeName);
    if (!is_array($row) || empty($row['script_proxy_program'])) {
        return false;
    }

    $context = synthActionCatalogBuildScriptProxyContext($actionParts, $actionParts2, $parameterData);
    $executed = synthActionCatalogRunScriptProxyProgram($row['script_proxy_program'], $context);
    if ($executed) {
        synthActionCatalogLogScriptProxyInfoAction($codeName, $context, $row);
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'action_catalog', "[ACTION CATALOG {$codeName}] Executed server-side via ScriptProxy");
    }

    return $executed;
}
