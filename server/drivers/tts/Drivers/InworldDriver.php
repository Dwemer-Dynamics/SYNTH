<?php

// Inworld speech provider (TTS key "inworld"). TtsProviderRegistry::load('inworld') includes and registers it.
// The provider logic is unchanged: it reads the connector's own TTS settings from the legacy globals and writes
// the speech cache exactly as before.

namespace {
    // Any directory directly under the server root: providers build paths as SYNTH_TTS_SCRIPT_DIR/../<path>.
    if (!defined('SYNTH_TTS_SCRIPT_DIR')) define('SYNTH_TTS_SCRIPT_DIR', dirname(__DIR__, 3) . '/drivers');
}

namespace {

require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/managers/TtsStudio/Native/speech_cache.php';

require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/drivers/llm/Native/provider_stream.php';
require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/managers/TtsStudio/Native/voice_clone_resolver.php';

require_once(SYNTH_TTS_SCRIPT_DIR.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."managers/CharacterManager/Native/emote_moods.php");
require_once(SYNTH_TTS_SCRIPT_DIR.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."drivers/tts/Native/wav_utils.php");

/**
 * Inworld TTS Implementation
 * 
 * This implementation supports:
 * - Voice cloning from local voice samples
 * - Text-to-speech generation using cloned voices
 * - Automatic voice cloning when first needed (like XTTS)
 * - Connector-scoped caching of Inworld voice IDs in conf_opts
 */


/**
 * is this TTS service capable to express emotions?
 * @return: boolean
*/
function isEmotionCapable() {
    // inworld-tts-1 is not yet capable to handle emotions consistently, max is
    $modelId = \Synth\Bootstrap::config("TTS")["INWORLD"]["model_id"] ?? 'inworld-tts-1';
    if ($modelId == 'inworld-tts-1')
        return false;
    else 
        return true;
}

/**
 * is this TTS service capable to handle non-verbal vocalization markups?
 * @return: boolean
*/
function isNonVerbalVocalizationCapable() {
    // inworld-tts-1 is not yet capable to handle non-verbal vocalization consistently, max is
    $modelId = \Synth\Bootstrap::config("TTS")["INWORLD"]["model_id"] ?? 'inworld-tts-1';
    if ($modelId == 'inworld-tts-1')
        return false;
    else 
        return true;
}

//Delivery Style: [laughing], [whispering]

/**
 * list of accepted emotions
 * @return: string
*/
function getEmotionsList() {
    // inworld documented emotions: happy sad calm angry surprised fearful disgusted
    // inworld (max) could handle also other emotions with mixed results
    $s_emo = "[happy] [sad] [calm] [angry] [surprised] [fearful] [disgusted] ". // documented
        " [desire] [desiring] [love] [loving] [arousal] [aroused] [panic] [envy] [envious] ".
        " [jealousy] [jealous] [shame] [ashamed] [gratitude] [proud} "; 
    return $s_emo;
}

/**
 * is in accepted emotions list
 * @param string $s_emotion 
 * @return: string
*/
function isInEmotionsList($s_emotion) {
    $b_res = false;
    $s_list = getEmotionsList();
    if (!stripos($s_list, $s_emotion) === false)
        $b_res = true;
    return $b_res;
}

/**
 * convert emotion to closest emotion from accepted emotions list
 * @param string $s_emotion - emotion
 * @return: string
*/
function convertEmotion($s_emotion) {
    //documented: [happy], [sad], [angry], [surprised], [fearful], [disgusted]
    //inworld tts (not max) most frequent refusals: aroused anxious nervous worried embarrassed resentful
    $s_emo = strtolower(trim($s_emotion));
    $s_res = "";
    if (strlen($s_emo) > 2) {
        if ($s_emo == 'aroused') 
            $s_res = 'happy';
        if ($s_emo == 'arousal') 
            $s_res = 'happy';
        elseif ($s_emo == 'anxious') 
            $s_res = 'fearful';
        elseif ($s_emo == 'nervous') 
            $s_res = 'fearful';
        elseif ($s_emo == 'worried') 
            $s_res = 'fearful';
        elseif ($s_emo == 'embarrassed') 
            $s_res = 'ashamed';
        elseif ($s_emo == 'resentful') 
            $s_res = 'angry';
        elseif ($s_emo == 'offended') 
            $s_res = 'angry';
        elseif ($s_emo == 'grieving') 
            $s_res = 'sad';
        elseif ($s_emo == 'disappointed') 
            $s_res = 'sad';
        elseif ($s_emo == 'joy') 
            $s_res = 'happy';
        elseif ($s_emo == 'joyful') 
            $s_res = 'happy';
    }
    return $s_res;
}

/**
 * list of accepted non-verbal vocalization markups
 * @return: string
*/
function getNonVerbalVocalizationList() {
    //non-verbal vocalization markups add in non-verbal sounds based on where they are placed in the text.
    //[breathe] [clear_throat] [cough] [laugh] [sigh] [yawn]
    return "[breathe] [clear_throat] [cough] [laugh] [sigh] [yawn]";
}

/**
 * is in accepted non-verbal vocalization markups list
 * @param string - markup string
 * @return: boolean
*/
function isInNonVerbalVocalizationList($s_markup) {
    $b_res = false;
    $s_list = getNonVerbalVocalizationList();
    if (!stripos($s_list, $s_markup) === false)
        $b_res = true;
    return $b_res;
}

function setInworldLastError(string $message): void {
    \Synth\Bootstrap::set('INWORLD_LAST_ERROR_MESSAGE', trim($message));
}

function getInworldLastError(): string {
    return trim(strval(\Synth\Bootstrap::config("INWORLD_LAST_ERROR_MESSAGE") ?? ''));
}

function clearInworldLastError(): void {
    \Synth\Bootstrap::forget('INWORLD_LAST_ERROR_MESSAGE');
}

function findInworldVoiceSamplePath(string $voiceName): string {
    $candidate = SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'data' .
        DIRECTORY_SEPARATOR . 'voices' . DIRECTORY_SEPARATOR . $voiceName . '.wav';
    $resolved = realpath($candidate);
    return ($resolved !== false && is_file($resolved) && filesize($resolved) > 44) ? $resolved : '';
}

function ensureInworldDb() {
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        require_once(SYNTH_TTS_SCRIPT_DIR . ("/../lib/" . \Synth\Bootstrap::config('DBDRIVER') . ".class.php"));
    }
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        \Synth\Bootstrap::set('db', new sql());
    }
    return \Synth\Bootstrap::db() ?? null;
}

function normalizeInworldWorkspaceName($workspace): string {
    $workspace = trim(strval($workspace));
    if (strpos($workspace, 'workspaces/') === 0) {
        $workspace = substr($workspace, strlen('workspaces/'));
    }
    return trim($workspace, "/ \t\n\r\0\x0B");
}

function resolveInworldConnectorRow(): ?array {
    if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) return null;
    $db = ensureInworldDb();
    if (!$db) {
        return null;
    }
    if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
        }

    $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
    $candidateIds = [
        intval(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID") ?? 0),
        intval(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_PROFILE_DATA")['tts_connector_id'] ?? 0),
    ];

    foreach ($candidateIds as $candidateId) {
        if ($candidateId <= 0) {
            continue;
        }
        $row = $ttsConnector->getById($candidateId);
        if (is_array($row) && $ttsConnector->normalizeDriverValue($row['driver'] ?? '') === 'inworld') {
            return $row;
        }
    }

    $rows = array_values(array_filter($ttsConnector->readAll(), function ($row) use ($ttsConnector) {
        return $ttsConnector->normalizeDriverValue($row['driver'] ?? '') === 'inworld';
    }));
    if (empty($rows)) {
        return null;
    }

    $profileUsageMap = [];
    $usageRows = \Synth\Core\DbManager\Dao\ProfileDao::current($db)->ttsConnectorUsage();
    foreach ($usageRows as $usageRow) {
        $profileUsageMap[intval($usageRow['tts_connector_id'] ?? 0)] = intval($usageRow['c'] ?? 0);
    }

    $playerConnectorId = 0;
    $playerRow = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('player', 'tts_connector_id')];
    if (is_array($playerRow)) {
        $playerConnectorId = intval($playerRow['value'] ?? 0);
    }

    usort($rows, function ($a, $b) use ($profileUsageMap, $playerConnectorId) {
        $aId = intval($a['id'] ?? 0);
        $bId = intval($b['id'] ?? 0);
        $aPlayer = ($aId > 0 && $aId === $playerConnectorId) ? 1 : 0;
        $bPlayer = ($bId > 0 && $bId === $playerConnectorId) ? 1 : 0;
        if ($aPlayer !== $bPlayer) {
            return $bPlayer <=> $aPlayer;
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

    return $ttsConnector->getById(intval($rows[0]['id'] ?? 0));
}

function hydrateInworldConnectorGlobals(): ?array {
    $row = resolveInworldConnectorRow();
    if (!is_array($row)) {
        return null;
    }
    if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
        }
    $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
    $ttsConnector->setOldGlobals($row);
    return $row;
}

function getInworldActiveConfig(): array {
    // Do not discover a replacement connector or workspace after a reply has been queued.
    $plan = \Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN') ?? null;
    if (is_array($plan)) {
        $inputs = $plan['inputs'] ?? [];
        if (($inputs['TTSFUNCTION'] ?? '') !== 'inworld') throw new RuntimeException('Queued speech provider mismatch');
        $workspace = normalizeInworldWorkspaceName($inputs['TTS']['INWORLD']['workspace'] ?? '');
        return [
            'connector_id' => intval($inputs['SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID'] ?? 0),
            'workspace' => $workspace,
            'workspace_path' => $workspace !== '' ? "workspaces/{$workspace}" : '',
            'api_key' => trim(strval($inputs['TTS']['INWORLD']['API_KEY'] ?? '')),
            'row' => null,
        ];
    }
    $row = null;
    $connectorId = intval(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID") ?? 0);
    $workspace = normalizeInworldWorkspaceName(\Synth\Bootstrap::config("TTS")["INWORLD"]["workspace"] ?? '');
    $apiCredential = trim(strval(\Synth\Bootstrap::config("TTS")["INWORLD"]["API_KEY"] ?? ''));

    if ($connectorId <= 0 || $workspace === '' || $apiCredential === '') {
        $row = hydrateInworldConnectorGlobals();
        $connectorId = intval(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID") ?? ($row['id'] ?? 0));
        $workspace = normalizeInworldWorkspaceName(\Synth\Bootstrap::config("TTS")["INWORLD"]["workspace"] ?? '');
        $apiCredential = trim(strval(\Synth\Bootstrap::config("TTS")["INWORLD"]["API_KEY"] ?? ''));
    } else {
        $row = resolveInworldConnectorRow();
    }

    if (is_array($row)) {
        if ($workspace === '') {
            if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
                }
            $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
            $metadata = $ttsConnector->decodeMetadata($row['metadata'] ?? '{}');
            $workspace = normalizeInworldWorkspaceName($metadata['workspace'] ?? '');
        }
        if ($apiCredential === '') {
            $db = ensureInworldDb();
            if ($db && is_array($row)) {
                // The key the connector names, else the global Inworld key.
                $apiCredential = trim(\Synth\Core\DbManager\Connectors\ApiBadge::keyForConnector($row, 'Inworld'));
            }
        }
    }

    return [
        'connector_id' => $connectorId,
        'workspace' => $workspace,
        'workspace_path' => $workspace !== '' ? "workspaces/{$workspace}" : '',
        'api_key' => $apiCredential,
        'row' => $row,
    ];
}

function inworldVoiceIdMatchesWorkspace($voiceId, $workspace): bool {
    $voiceId = trim(strval($voiceId));
    $workspace = normalizeInworldWorkspaceName($workspace);
    if ($voiceId === '') {
        return false;
    }
    if ($workspace === '') {
        return true;
    }
    return strpos($voiceId, $workspace . '__') === 0;
}

function getInworldVoiceCachePrefix(?array $config = null): string {
    $config = is_array($config) ? $config : getInworldActiveConfig();
    $connectorId = intval($config['connector_id'] ?? 0);
    $workspace = normalizeInworldWorkspaceName($config['workspace'] ?? '');
    // Keep persistent and process-local voice caches isolated across credential rotation too.
    $scopeHash = substr(hash('sha256', json_encode([
        'connector_id' => $connectorId,
        'workspace' => $workspace,
        'credential_sha256' => hash('sha256', trim(strval($config['api_key'] ?? ''))),
    ])), 0, 32);

    return "inworld_voice_scope_v2_{$scopeHash}__";
}

function getInworldVoiceCacheKey($voiceName, ?array $config = null): string {
    return getInworldVoiceCachePrefix($config) . synth_planned_cloud_voice_cache_name('inworld', $voiceName);
}

function getCachedInworldVoiceId($voiceName, ?array $config = null): string {
    $db = ensureInworldDb();
    if (!$db) {
        return '';
    }

    $config = is_array($config) ? $config : getInworldActiveConfig();
    return trim(strval(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', getInworldVoiceCacheKey($voiceName, $config), '')));
}

function storeCachedInworldVoiceId($voiceName, $voiceId, ?array $config = null): void {
    $db = ensureInworldDb();
    if (!$db) {
        return;
    }

    \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', getInworldVoiceCacheKey($voiceName, $config), strval($voiceId));
}

function deleteCachedInworldVoiceId($voiceName, ?array $config = null): void {
    $db = ensureInworldDb();
    if (!$db) {
        return;
    }

    $settings = \Synth\Managers\ConfigManager\ConfigManager::shared();
    $settings->delete('conf', getInworldVoiceCacheKey($voiceName, $config));
    // Remove obsolete fingerprint rows left by the older SYNTH clone flow.
    $settings->delete('conf', getInworldVoiceCacheKey($voiceName, $config) . '__sample_sha256');
}

function getInworldVoiceMetadataKey($voiceName, ?array $config = null): string {
    return 'inworld_voice_meta_' . substr(md5(getInworldVoiceCachePrefix($config)), 0, 12) . '__' . synth_planned_cloud_voice_cache_name('inworld', $voiceName);
}

function getInworldVoiceMetadata($voiceName, ?array $config = null): array {
    $db = ensureInworldDb();
    if (!$db) return [];
    $decoded = json_decode(strval(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', getInworldVoiceMetadataKey($voiceName, $config), '')), true);
    return is_array($decoded) ? $decoded : [];
}

function storeInworldVoiceMetadata($voiceName, $voiceId, $samplePath, bool $managed, ?array $config = null): void {
    $db = ensureInworldDb();
    if (!$db) return;
    $metadata = ['voice_id' => trim(strval($voiceId)), 'managed' => $managed, 'sample_sha256' => is_file($samplePath) ? hash_file('sha256', $samplePath) : '', 'created_at' => gmdate('c')];
    \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', getInworldVoiceMetadataKey($voiceName, $config), json_encode($metadata, JSON_UNESCAPED_SLASHES));
}

function deleteInworldVoiceMetadata($voiceName, ?array $config = null): void {
    $db = ensureInworldDb();
    if (!$db) return;
    \Synth\Managers\ConfigManager\ConfigManager::shared()->delete('conf', getInworldVoiceMetadataKey($voiceName, $config));
}

function getInworldCachedVoicesMap(?array $config = null): array {
    $db = ensureInworldDb();
    if (!$db) {
        return [];
    }

    $config = is_array($config) ? $config : getInworldActiveConfig();
    $workspace = $config['workspace'] ?? '';
    $cloned = [];

    $prefix = getInworldVoiceCachePrefix($config);
    $rows = \Synth\Managers\ConfigManager\ConfigManager::shared()->getByPrefix('conf', $prefix);
    foreach ($rows as $row) {
        $voiceName = substr(strval($row['id'] ?? ''), strlen($prefix));
        if (str_ends_with($voiceName, '__sample_sha256')) {
            continue;
        }
        $voiceId = trim(strval($row['value'] ?? ''));
        if ($voiceName === '' || $voiceId === '') {
            continue;
        }
        if ($prefix === 'inworld_voice_id_' && !inworldVoiceIdMatchesWorkspace($voiceId, $workspace)) {
            continue;
        }
        $cloned[$voiceName] = $voiceId;
    }

    return $cloned;
}

function normalizeInworldVoiceLookupToken($value): string {
    $value = strtolower(trim(strval($value)));
    if ($value === '') {
        return '';
    }

    return preg_replace('/[^a-z0-9]+/', '', $value);
}

function getInworldRemoteVoicesCacheKey(?array $config = null): string {
    return getInworldVoiceCachePrefix($config);
}

function inworldVoiceRowMatchesWorkspace(array $voiceRow, string $workspace): bool {
    $workspace = normalizeInworldWorkspaceName($workspace);
    if ($workspace === '') {
        return true;
    }

    $voiceId = trim(strval($voiceRow['voiceId'] ?? ''));
    if ($voiceId !== '' && inworldVoiceIdMatchesWorkspace($voiceId, $workspace)) {
        return true;
    }

    $name = trim(strval($voiceRow['name'] ?? ''));
    if ($name !== '' && strpos($name, "workspaces/{$workspace}/") === 0) {
        return true;
    }

    foreach (['workspace', 'workspaceId', 'workspace_id'] as $field) {
        $workspaceValue = normalizeInworldWorkspaceName($voiceRow[$field] ?? '');
        if ($workspaceValue !== '' && $workspaceValue === $workspace) {
            return true;
        }
    }

    return false;
}

function listExistingInworldWorkspaceVoices(?array $config = null): array {
    $config = is_array($config) ? $config : getInworldActiveConfig();
    $apiCredential = trim(strval($config['api_key'] ?? ''));
    $workspace = normalizeInworldWorkspaceName($config['workspace'] ?? '');
    if ($apiCredential === '') {
        return [];
    }

    $cacheKey = getInworldRemoteVoicesCacheKey($config);
    if (isset(\Synth\Bootstrap::config('INWORLD_REMOTE_VOICES_CACHE')[$cacheKey]) && is_array(\Synth\Bootstrap::config('INWORLD_REMOTE_VOICES_CACHE')[$cacheKey])) {
        return \Synth\Bootstrap::config('INWORLD_REMOTE_VOICES_CACHE')[$cacheKey];
    }

    $voices = [];
    $pageToken = '';
    $seenPages = [];
    $deadline = \Synth\Bootstrap::config('SYNTH_CLOUD_VOICE_LOOKUP_DEADLINE') ?? (microtime(true) + 30);

    do {
        $timeout = $deadline - microtime(true);
        if ($timeout <= 0 || isset($seenPages[$pageToken])) return [];
        $seenPages[$pageToken] = true;
        $query = [
            'filter' => 'source = "IVC"',
            'orderBy' => 'created_at desc',
            'pageSize' => 2000,
        ];
        if ($pageToken !== '') {
            $query['pageToken'] = $pageToken;
        }

        $url = 'https://api.inworld.ai/voices/v1/voices?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Authorization: Basic {$apiCredential}\r\n",
                'ignore_errors' => true,
                'timeout' => $timeout,
            ],
        ]);

        $response = @synth_speech_fetch($url, $context, $http_response_header);
        $httpStatusLine = $http_response_header[0] ?? '';
        $httpCode = 0;
        if (preg_match('/\s(\d{3})\s/', $httpStatusLine, $matches)) {
            $httpCode = intval($matches[1]);
        }

        if ($response === false) {
            $error = error_get_last();
            Logger::warn("Failed to list Inworld voices: " . ($error['message'] ?? 'Unknown error'));
            break;
        }

        if ($httpCode >= 400) {
            Logger::warn("Inworld list voices API returned HTTP {$httpCode}: " . substr($response, 0, 500));
            break;
        }

        $result = json_decode($response, true);
        if (!is_array($result)) {
            Logger::warn("Invalid response from Inworld list voices API: " . substr($response, 0, 500));
            break;
        }

        foreach (($result['voices'] ?? []) as $voiceRow) {
            if (is_array($voiceRow) && inworldVoiceRowMatchesWorkspace($voiceRow, $workspace)) {
                $voices[] = $voiceRow;
            }
        }

        $pageToken = trim(strval($result['nextPageToken'] ?? ''));
    } while ($pageToken !== '');

    \Synth\Bootstrap::setAt('INWORLD_REMOTE_VOICES_CACHE', $cacheKey, $voices);
    return $voices;
}

function getExistingInworldVoiceIdByName($voiceName, ?array $config = null): string {
    $normalizedNeedle = normalizeInworldVoiceLookupToken($voiceName);
    if ($normalizedNeedle === '') {
        return '';
    }

    foreach (listExistingInworldWorkspaceVoices($config) as $voiceRow) {
        $candidates = [
            $voiceRow['displayName'] ?? '',
            $voiceRow['voiceId'] ?? '',
        ];

        $fullName = trim(strval($voiceRow['name'] ?? ''));
        if ($fullName !== '') {
            $parts = explode('/', $fullName);
            $candidates[] = end($parts);
        }

        foreach ($candidates as $candidate) {
            if (normalizeInworldVoiceLookupToken($candidate) === $normalizedNeedle) {
                return trim(strval($voiceRow['voiceId'] ?? ''));
            }
        }
    }

    return '';
}

function getInworldVoiceStatus(string $voiceName, ?array $config = null): array {
    $config = is_array($config) ? $config : getInworldActiveConfig();
    $samplePath = findInworldVoiceSamplePath($voiceName);
    $cachedVoiceId = getCachedInworldVoiceId($voiceName, $config);
    $remoteVoiceId = getExistingInworldVoiceIdByName($voiceName, $config);

    return [
        'voice' => $voiceName,
        'local_sample' => $samplePath !== '',
        'sample_path' => $samplePath,
        'cached' => $cachedVoiceId !== '',
        'cached_voice_id' => $cachedVoiceId,
        'remote' => $remoteVoiceId !== '',
        'remote_voice_id' => $remoteVoiceId,
    ];
}


/**
 * Get or create Inworld voice ID for a given voice sample
 * 
 * @param string $voiceName The name of the voice (without extension)
 * @return string|false The Inworld voice ID or false on error
 */
function getOrCreateInworldVoice($voiceName) {
    $db = ensureInworldDb();
    if (!$db) {
        return false;
    }

    clearInworldLastError();
    $config = getInworldActiveConfig();

    if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) return synth_get_planned_cloud_voice('inworld', strval($voiceName), $config);

    $cachedVoiceId = getCachedInworldVoiceId($voiceName, $config);
    if ($cachedVoiceId !== '') {
        Logger::info("Using cached Inworld voice ID for {$voiceName}: {$cachedVoiceId}");
        return $cachedVoiceId;
    }

    $voiceSamplePath = findInworldVoiceSamplePath($voiceName);
    $existingVoiceId = getExistingInworldVoiceIdByName($voiceName, $config);
    if ($existingVoiceId !== '') {
        Logger::info("Found existing Inworld voice for {$voiceName}: {$existingVoiceId}");
        storeCachedInworldVoiceId($voiceName, $existingVoiceId, $config);
        storeInworldVoiceMetadata($voiceName, $existingVoiceId, $voiceSamplePath, false, $config);
        return $existingVoiceId;
    }
    
    // No cached voice ID, need to clone the voice
    Logger::info("No cached Inworld voice ID found for {$voiceName}, cloning voice...");

    if ($voiceSamplePath === '') {
        $message = "Voice sample not found for {$voiceName} in data/voices.";
        setInworldLastError($message);
        Logger::error($message);
        return false;
    }
    
    $fileSize = filesize($voiceSamplePath);
    Logger::info("Found voice sample at {$voiceSamplePath} (size: " . number_format($fileSize) . " bytes)");
    
    $inworldVoiceId = cloneVoiceToInworld($voiceName, $voiceSamplePath, $config);
    
    if ($inworldVoiceId === false) {
        if (getInworldLastError() === '') {
            setInworldLastError("Failed to clone voice {$voiceName} to Inworld.");
        }
        Logger::error("Failed to clone voice {$voiceName} to Inworld");
        return false;
    }
    
    storeCachedInworldVoiceId($voiceName, $inworldVoiceId, $config);
    storeInworldVoiceMetadata($voiceName, $inworldVoiceId, $voiceSamplePath, true, $config);
    clearInworldLastError();
    
    Logger::info("Successfully cloned voice {$voiceName} to Inworld with ID: {$inworldVoiceId}");
    
    return $inworldVoiceId;
}

/**
 * Clone a voice to Inworld
 * 
 * @param string $voiceName The name to give the voice
 * @param string $voiceSamplePath Path to the voice sample file
 * @param array|null $config Resolved connector-scoped Inworld configuration
 * @return string|false The Inworld voice ID or false on error
 */
function cloneVoiceToInworld($voiceName, $voiceSamplePath, ?array $config = null, string $displayName = '') {
    $config = is_array($config) ? $config : getInworldActiveConfig();
    $apiCredential = trim(strval($config['api_key'] ?? ''));

    if (empty($apiCredential)) {
        setInworldLastError('Inworld API credential not found. Please set it in the API Badge page.');
        Logger::error("Inworld API credential not found. Please set it in the API Badge page.");
        return false;
    }

    $workspace = normalizeInworldWorkspaceName($config['workspace'] ?? '');
    if (empty($workspace)) {
        setInworldLastError('Inworld workspace ID not configured. Please set it on the active Inworld TTS connector.');
        Logger::error("Inworld workspace ID not configured. Please set it in TTS settings.");
        return false;
    }

    $workspacePath = trim(strval($config['workspace_path'] ?? ''));
    if ($workspacePath === '') {
        $workspacePath = "workspaces/{$workspace}";
    }
    
    Logger::info("Cloning voice {$voiceName} to Inworld...");
    
    $url = "https://api.inworld.ai/voices/v1/{$workspacePath}/voices:clone";
    
    // Get language from config
    $language = \Synth\Bootstrap::config("TTS")["INWORLD"]["language"] ?? 'en-US';
    
    // Override language if set globally
    if (\Synth\Bootstrap::has('PATCH_OVERRIDE_TTS_LANGUAGE')) {
        $language = mapLanguageToInworld(\Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE"));
    } else {
        $language = mapLanguageToInworld($language);
    }
    
    // Read audio file and encode to base64
    $audioContent = file_get_contents($voiceSamplePath);
    if ($audioContent === false) {
        Logger::error("Failed to read voice file: {$voiceSamplePath}");
        return false;
    }
    Logger::info("Read " . number_format(strlen($audioContent)) . " bytes from voice file");
    
    $audioBase64 = base64_encode($audioContent);
    if ($displayName === '') {
        $displayName = $voiceName;
    }
    
    // Prepare request data
    $data = array(
        'displayName' => $displayName,
        'langCode' => $language,
        'voiceSamples' => array(
            array(
                'audioData' => $audioBase64
            )
        ),
        'description' => "Voice generated by SYNTH for NPC: {$voiceName}"
    );
    
    // Prepare request with Basic Auth
    $authHeader = "Basic " . $apiCredential;
    $options = array(
        'http' => array(
            'method' => 'POST',
            'header' => "Authorization: {$authHeader}\r\n" .
                       "Content-Type: application/json\r\n",
            'content' => json_encode($data),
            'ignore_errors' => true,
            'timeout' => 60
        )
    );
    
    $context = stream_context_create($options);
    $response = @synth_speech_fetch($url, $context, $http_response_header);
    $httpStatusLine = $http_response_header[0] ?? '';
    $httpCode = 0;
    if (preg_match('/\s(\d{3})\s/', $httpStatusLine, $matches)) {
        $httpCode = intval($matches[1]);
    }
    
    if ($response === false) {
        $error = error_get_last();
        $errorMsg = $error['message'] ?? 'Unknown error';
        setInworldLastError($errorMsg);
        Logger::error("Failed to clone voice to Inworld: " . $errorMsg);
        
        // Log HTTP response headers for debugging
        if (isset($http_response_header)) {
            Logger::error("HTTP Response Headers: " . json_encode($http_response_header));
        }
        
        // Provide helpful message for common errors
        if (strpos($errorMsg, '401') !== false) {
            Logger::error("Inworld returned 401 Unauthorized. Your API credential may be invalid.");
        } else if (strpos($errorMsg, '403') !== false) {
            Logger::error("Inworld returned 403 Forbidden. Please check your workspace ID and API permissions.");
        } else if (strpos($errorMsg, '404') !== false) {
            Logger::error("Inworld returned 404 Not Found. Please verify your workspace ID is correct.");
        }
        
        return false;
    }

    if ($httpCode >= 400) {
        Logger::error("Inworld clone API returned HTTP {$httpCode}");
        $errorBody = json_decode($response, true);
        if (is_array($errorBody) && !empty($errorBody['message'])) {
            setInworldLastError(strval($errorBody['message']));
            Logger::error("Inworld clone API message: " . $errorBody['message']);
        } else {
            setInworldLastError("Inworld clone API returned HTTP {$httpCode}.");
            Logger::error("Inworld clone API response: " . substr($response, 0, 500));
        }
        return false;
    }
    
    $result = json_decode($response, true);
    
    if (!isset($result['voice']['voiceId'])) {
        $validationErrors = [];
        foreach (($result['audioSamplesValidated'] ?? []) as $validatedSample) {
            foreach (($validatedSample['errors'] ?? []) as $validationError) {
                $text = trim(strval(is_array($validationError) ? ($validationError['text'] ?? '') : $validationError));
                if ($text !== '') {
                    $validationErrors[] = $text;
                }
            }
        }
        $message = !empty($validationErrors)
            ? 'Inworld rejected the voice sample: ' . implode('; ', array_unique($validationErrors))
            : 'Invalid response from Inworld clone API.';
        setInworldLastError($message);
        Logger::error("Invalid response from Inworld clone API: " . $response);
        return false;
    }

    clearInworldLastError();
    
    return $result['voice']['voiceId'];
}

function deleteInworldRemoteVoice($voiceId, ?array $config = null): bool {
    $config = is_array($config) ? $config : getInworldActiveConfig();
    $apiCredential = trim(strval($config['api_key'] ?? ''));
    $voiceId = trim(strval($voiceId));
    if ($apiCredential === '' || $voiceId === '') return false;
    $context = stream_context_create(['http' => ['method' => 'DELETE', 'header' => "Authorization: Basic {$apiCredential}\r\nAccept: application/json\r\n", 'ignore_errors' => true, 'timeout' => 30]]);
    $response = @synth_speech_fetch('https://api.inworld.ai/voices/v1/voices/' . rawurlencode($voiceId), $context, $http_response_header);
    $statusLine = $http_response_header[0] ?? '';
    $httpCode = preg_match('/\s(\d{3})\s/', $statusLine, $matches) ? intval($matches[1]) : 0;
    if ($httpCode >= 200 && $httpCode < 300) {
        \Synth\Bootstrap::forget('INWORLD_REMOTE_VOICES_CACHE');
        return true;
    }
    setInworldLastError("Inworld delete API returned HTTP {$httpCode}.");
    Logger::warn("Failed to delete Inworld voice {$voiceId}: HTTP {$httpCode}; " . substr(strval($response), 0, 500));
    return false;
}

function rebuildInworldVoice($voiceName) {
    clearInworldLastError();
    $config = getInworldActiveConfig();
    $samplePath = findInworldVoiceSamplePath($voiceName);
    if ($samplePath === '') {
        setInworldLastError("Voice sample not found for {$voiceName}.");
        return false;
    }
    $oldVoiceId = getCachedInworldVoiceId($voiceName, $config);
    $oldMetadata = getInworldVoiceMetadata($voiceName, $config);
    $displayName = $voiceName . '_r' . gmdate('YmdHis');
    $newVoiceId = cloneVoiceToInworld($voiceName, $samplePath, $config, $displayName);
    if ($newVoiceId === false || $newVoiceId === '') return false;
    $audio = generateInworldTTS('Voice synchronization test.', $newVoiceId);
    if (!is_string($audio) || $audio === '') {
        $error = getInworldLastError();
        deleteInworldRemoteVoice($newVoiceId, $config);
        setInworldLastError($error !== '' ? $error : 'The new Inworld clone failed validation.');
        return false;
    }
    storeCachedInworldVoiceId($voiceName, $newVoiceId, $config);
    storeInworldVoiceMetadata($voiceName, $newVoiceId, $samplePath, true, $config);
    if ($oldVoiceId !== '' && $oldVoiceId !== $newVoiceId && !empty($oldMetadata['managed']) && trim(strval($oldMetadata['voice_id'] ?? '')) === $oldVoiceId) deleteInworldRemoteVoice($oldVoiceId, $config);
    clearInworldLastError();
    return $newVoiceId;
}

function deleteManagedInworldVoice($voiceName): bool {
    clearInworldLastError();
    $config = getInworldActiveConfig();
    $voiceId = getCachedInworldVoiceId($voiceName, $config);
    $metadata = getInworldVoiceMetadata($voiceName, $config);
    if ($voiceId === '' || empty($metadata['managed']) || trim(strval($metadata['voice_id'] ?? '')) !== $voiceId) {
        setInworldLastError('This Inworld voice is not marked as managed by this installation; only its cached ID can be forgotten.');
        return false;
    }
    if (!deleteInworldRemoteVoice($voiceId, $config)) return false;
    deleteCachedInworldVoiceId($voiceName, $config);
    deleteInworldVoiceMetadata($voiceName, $config);
    clearInworldLastError();
    return true;
}

/**
 * Generate TTS audio from Inworld
 * 
 * @param string $text The text to synthesize
 * @param string $voiceId The Inworld voice ID
 * @param string $mood The mood/emotion for the voice (not used by Inworld currently)
 * @return string|false The audio data or false on error
 */
function generateInworldTTS($text, $voiceId, $mood = 'normal') {
    $config = getInworldActiveConfig();
    $apiCredential = trim(strval($config['api_key'] ?? ''));

    if (empty($apiCredential)) {
        Logger::error("Inworld API credential not found");
        return false;
    }
    
    $url = "https://api.inworld.ai/tts/v1/voice:stream";
    
    // Get model ID
    $modelId = \Synth\Bootstrap::config("TTS")["INWORLD"]["model_id"] ?? 'inworld-tts-1';
    
    // Get speed setting (speakingRate: 0.5-1.5, default 1.0)
    $speed = \Synth\Bootstrap::config("TTS")["INWORLD"]["speed"] ?? 1.0;
    $speed = floatval($speed);
    if ($speed < 0.5) $speed = 0.5;
    if ($speed > 1.5) $speed = 1.5;
    
    // Get temperature
    $temperature = \Synth\Bootstrap::config("TTS")["INWORLD"]["temperature"] ?? 1.0;
    $temperature = floatval($temperature);
    if ($temperature < 0.0) $temperature = 0.0;
    if ($temperature > 2.0) $temperature = 2.0;
    
    // Get language from config
    $language = \Synth\Bootstrap::config("TTS")["INWORLD"]["language"] ?? 'en-US';
    
    // Override language if set globally
    if (\Synth\Bootstrap::has('PATCH_OVERRIDE_TTS_LANGUAGE')) {
        $language = mapLanguageToInworld(\Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE"));
    } else {
        $language = mapLanguageToInworld($language);
    }
    
    // Prepare audio config
    // Inworld returns LINEAR16 PCM (signed 16-bit little-endian) at 22050 Hz, mono
    $audioConfig = array(
        'audioEncoding' => 'LINEAR16',
        'sampleRateHertz' => 22050,
        'speakingRate' => $speed
    );
    
    // Store audio format for FFmpeg processing
    \Synth\Bootstrap::set('INWORLD_AUDIO_FORMAT', array(
        'format' => 's16le',      // signed 16-bit little-endian
        'sample_rate' => 22050,   // 22050 Hz
        'channels' => 1           // mono
    ));
    
    // Prepare request data
    $data = array(
        'text' => $text,
        'voiceId' => $voiceId,
        'modelId' => $modelId,
        'language' => $language,        
        'audioConfig' => $audioConfig,
        //'applyTextNormalization' => 'ON', // APPLY_TEXT_NORMALIZATION_UNSPECIFIED (default), ON, OFF 
        'temperature' => $temperature
    );
    
    // Prepare request with Basic Auth
    $authHeader = "Basic " . $apiCredential;
    
    // Make a simple POST request and get the complete response
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); // Return the response
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        "Authorization: {$authHeader}",
        "Content-Type: application/json"
    ));
    curl_setopt($ch, CURLOPT_TIMEOUT, 120); // Timeout for longer audio
    
    // Execute request
    $response = synth_speech_curl_exec($ch, 120000, $speechHttp);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = $speechHttp['error'];
    curl_close($ch);
    
    if (!empty($curlError)) {
        Logger::error("Failed to generate TTS from Inworld: " . $curlError);
        Logger::error("Request data: " . json_encode($data));
        return false;
    }
    
    if ($httpCode !== 200) {
        Logger::error("Inworld API returned HTTP code {$httpCode}");
        Logger::error("Response: " . substr($response, 0, 500));
        return false;
    }
    
    if (empty($response)) {
        Logger::error("Empty response from Inworld TTS");
        return false;
    }
    
    Logger::debug("Inworld TTS response received: " . number_format(strlen($response)) . " bytes");
    $decoded=synth_inworld_decode_audio_chunks($response);
    if ($decoded===false) return false;
    \Synth\Bootstrap::set('INWORLD_AUDIO_FORMAT', $decoded['format']);
    return $decoded['audio'];
}

// Decode one bounded, format-consistent PCM stream; never silently drop malformed audio chunks.
function synth_inworld_decode_audio_chunks(string $response): array|false
{
    // Parse SSE response to extract audio chunks
    $audioData = '';
    $chunkCount = 0;
    $streamFormat = null;
    $lines = explode("\n", $response);
    
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) continue;
        
        // Skip SSE data prefix if present
        if (strpos($line, 'data: ') === 0) {
            $line = substr($line, 6);
        }
        
        // Skip SSE event and comment lines
        if (strpos($line, 'event:') === 0 || $line === ':') {
            continue;
        }
        
        // Try to decode as JSON
        $chunk = json_decode($line, true);
        if (is_array($chunk)) {
            if (isset($chunk['error'])) {
                Logger::error("Inworld API error: " . json_encode($chunk['error']));
                return false;
            }
            if (isset($chunk['result']['audioContent'])) {
                // Decode base64 audio content
                if (!is_string($chunk['result']['audioContent'])) return false;
                $chunkAudio = base64_decode($chunk['result']['audioContent'], true);
                if ($chunkAudio !== false) {
                    $chunkCount++;
                    $chunkFormat=['format'=>'s16le','sample_rate'=>22050,'channels'=>1];
                    
                    // Inworld returns an independent WAV for each streamed chunk. Parse the
                    // RIFF chunks instead of assuming a fixed 44-byte header; metadata chunks
                    // left in the PCM stream produce clicks/static and corrupt timing.
                    if (substr($chunkAudio, 0, 4) === 'RIFF') {
                        if (!synth_media_is_wave($chunkAudio)) return false;
                        $parsedWav = synthWavExtractPcmData($chunkAudio);
                        if (empty($parsedWav['ok'])) {
                            Logger::warn("Invalid Inworld WAV chunk #{$chunkCount}: " . strval($parsedWav['error'] ?? 'unknown'));
                            return false;
                        }
                        if (intval($parsedWav['channels'] ?? 0) !== 1 || intval($parsedWav['sample_rate'] ?? 0) < 8000
                            || intval($parsedWav['sample_rate'] ?? 0)>192000) {
                            Logger::warn("Unsupported Inworld WAV chunk #{$chunkCount} format: " . json_encode($parsedWav));
                            return false;
                        }
                        $chunkFormat = [
                            'format' => 's16le',
                            'sample_rate' => intval($parsedWav['sample_rate']),
                            'channels' => intval($parsedWav['channels']),
                        ];
                        Logger::trace(
                            "Chunk #{$chunkCount} WAV parsed rate={$parsedWav['sample_rate']} channels={$parsedWav['channels']} pcm_bytes=" .
                            strlen(strval($parsedWav['data'] ?? ''))
                        );
                        $chunkAudio = strval($parsedWav['data'] ?? '');
                    }
                    
                    if (($streamFormat!==null && $streamFormat!==$chunkFormat)
                        || strlen($audioData)+strlen($chunkAudio)>SYNTH_MEDIA_MAX_BYTES) {
                        Logger::error('Inworld audio chunks changed format or exceeded the speech size limit');
                        return false;
                    }
                    $streamFormat=$chunkFormat;
                    $audioData .= $chunkAudio;
                } else {
                    Logger::warn("Failed to decode base64 audio chunk #{$chunkCount}");
                    return false;
                }
            }
        }
    }
    
    Logger::debug("Extracted {$chunkCount} audio chunks, total PCM size: " . number_format(strlen($audioData)) . " bytes");
    
    if ($audioData==='' || strlen($audioData)%2!==0) {
        Logger::error("No audio data extracted from Inworld response");
        return false;
    }
    return ['audio'=>$audioData,'format'=>$streamFormat];
}

/**
 * Map language code to Inworld format
 * Converts ISO 639-1 codes to Inworld regional codes
 * 
 * @param string $langCode ISO 639-1 language code (e.g., 'en', 'fr')
 * @return string Inworld language code (e.g., 'en-US', 'fr-FR')
 */
function mapLanguageToInworld($langCode) {
    $langMap = array(
        'en' => 'en-US',
        'zh' => 'zh-CN',
        'ko' => 'ko-KR',
        'ja' => 'ja-JP',
        'ru' => 'ru-RU',
        'it' => 'it-IT',
        'es' => 'es-ES',
        'pt' => 'pt-BR',
        'de' => 'de-DE',
        'fr' => 'fr-FR',
        'ar' => 'ar-SA',
        'pl' => 'pl-PL',
        'nl' => 'nl-NL',
        'hi' => 'hi-IN',
        'he' => 'he-IL'
    );
    $underscoreLangMap = array(
        'EN_US' => 'en-US',
        'ZH_CN' => 'zh-CN',
        'KO_KR' => 'ko-KR',
        'JA_JP' => 'ja-JP',
        'RU_RU' => 'ru-RU',
        'IT_IT' => 'it-IT',
        'ES_ES' => 'es-ES',
        'PT_BR' => 'pt-BR',
        'DE_DE' => 'de-DE',
        'FR_FR' => 'fr-FR',
        'AR_SA' => 'ar-SA',
        'PL_PL' => 'pl-PL',
        'NL_NL' => 'nl-NL',
        'HI_IN' => 'hi-IN',
        'HE_IL' => 'he-IL'
    );
    $langCode = trim((string) $langCode);
    $langLower = strtolower($langCode);

    if ($langCode === '') {
        return 'en-US';
    }

    // Convert underscore locale codes to BCP-47 format.
    if (isset($underscoreLangMap[$langCode])) {
        return $underscoreLangMap[$langCode];
    }

    // If already in BCP-47 format, preserve the configured value.
    if (preg_match('/^[a-z]{2}-[A-Z]{2}$/', $langCode)) {
        return $langCode;
    }

    // Map ISO 639-1 to Inworld format
    if (isset($langMap[$langLower])) {
        return $langMap[$langLower];
    }
    // Try tolerant normalization for inputs like en_us or EN-US.
    $langNormalized = str_replace('_', '-', $langCode);
    if (preg_match('/^([A-Za-z]{2})-([A-Za-z]{2})$/', $langNormalized, $matches)) {
        return strtolower($matches[1]) . '-' . strtoupper($matches[2]);
    }

    // Default to en-US if unknown
    Logger::info("Unknown Inworld language code '{$langCode}', defaulting to en-US");
    return 'en-US';
}

/**
 * Get voice name to use for TTS
 * 
 * @return string The voice name
 */
function getInworldVoiceName() {
    if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) return trim(strval(\Synth\Bootstrap::config('PATCH_OVERRIDE_VOICE') ?? ''));
    require_once(SYNTH_TTS_SCRIPT_DIR . "/../lib/utils.php");
    
    $voice = isset(\Synth\Bootstrap::config('TTS')["FORCED_VOICE_DEV"]) 
        ? \Synth\Bootstrap::config("TTS")["FORCED_VOICE_DEV"] 
        : (\Synth\Bootstrap::config("TTS")["INWORLD"]["voiceid"] ?? '');
    
    // If voiceid is blank, try to get voicetype from database
    if (empty($voice)) {
        // Get codename from SYNTH_NAME (NPC name)
        $codename = npcNameToCodename(\Synth\Bootstrap::config("SYNTH_NAME") ?? '');
        
        if (!empty($codename)) {
            // Try to get voiceid from NPC profile first
            try {
                if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
                    require_once(SYNTH_TTS_SCRIPT_DIR . ("/../lib/" . \Synth\Bootstrap::config('DBDRIVER') . ".class.php"));
                    \Synth\Bootstrap::set('db', new sql());
                }
                $npcRow = (new \Synth\Core\DbManager\Dao\DriverLookupDao(\Synth\Bootstrap::db()))->npcVoiceId(\Synth\Bootstrap::config("SYNTH_NAME") ?? '');
                if (is_array($npcRow) && !empty($npcRow['voiceid'])) {
                    $voice = trim($npcRow['voiceid']);
                }
            } catch (Throwable $_e) {}
            
        }
        
        // Final fallback to synth_name if no profile voice is available.
        if (empty($voice)) {
            $voice = str_replace(" ", "_", mb_strtolower(\Synth\Bootstrap::config("SYNTH_NAME") ?? '', 'UTF-8'));
            $voice = str_replace("'", "+", $voice);
            $voice = preg_replace('/[^a-zA-Z0-9_+]/u', '', $voice);
        }
    }
    
    if (\Synth\Bootstrap::has('PATCH_OVERRIDE_VOICE')) {
        $voice = \Synth\Bootstrap::config("PATCH_OVERRIDE_VOICE");
    }
    
    return $voice;
}

// Main TTS function
}

namespace Synth\Drivers\Tts\Drivers {


    use Logger;

    use Synth\Drivers\Tts\TtsProviderInterface;

    final class InworldDriver implements TtsProviderInterface
    {
        public const KEY = 'inworld';

        public function key(): string
        {
            return self::KEY;
        }

        /** @return string|false cache path of the synthesized speech, or false when the provider failed */
        public function synthesize($textString, $mood, $stringforhash)
        {
    // Check cache first
    if (\Synth\Bootstrap::has('AVOID_TTS_CACHE') && \Synth\Bootstrap::config("AVOID_TTS_CACHE") === false) {
        $cacheFile = SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . 
                    "soundcache/" . md5(trim($stringforhash)) . ".wav";
        if (synth_speech_cache_valid($cacheFile)) {
            return $cacheFile;
        }
    }
    
    $startTime = microtime(true);
    
    // Get voice name
    $voiceName = getInworldVoiceName();
    $config = getInworldActiveConfig();
    
    // Get or create Inworld voice ID
    $inworldVoiceId = getOrCreateInworldVoice($voiceName);
    
    if ($inworldVoiceId === false || empty($inworldVoiceId)) {
        $fallbackVoiceId = trim(strval($config['fallback_voice_id'] ?? ''));
        if ($fallbackVoiceId !== '' && strpos($fallbackVoiceId, '__') !== false) {
            Logger::warn("Using configured Inworld fallback voice for {$voiceName}: {$fallbackVoiceId}");
            $inworldVoiceId = $fallbackVoiceId;
        } else {
            Logger::error("Failed to get or create Inworld voice for {$voiceName}: " . getInworldLastError());
            return false;
        }
    }

    // Validate voice ID format (should be workspace__voice format)
    if (strpos($inworldVoiceId, '__') === false) {
        Logger::error("Invalid Inworld voice ID format for {$voiceName}: {$inworldVoiceId}");
        // A queued remote-only selection must not delete or rebind the caller's current alias.
        if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')
            && (\Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN')['samples'][$voiceName] ?? null) === null) return false;
        // Clear invalid cache and retry
        try {
            deleteCachedInworldVoiceId($voiceName, $config);
            Logger::info("Cleared invalid voice ID cache for {$voiceName}, retrying...");
            $inworldVoiceId = getOrCreateInworldVoice($voiceName);
            if ($inworldVoiceId === false || empty($inworldVoiceId)) {
                Logger::error("Failed to get valid Inworld voice ID after cache clear for {$voiceName}");
                return false;
            }
        } catch (Throwable $e) {
            if ($e instanceof SYNTHProtocolCancelled) throw $e;
            Logger::error("Error clearing invalid voice ID cache: " . $e->getMessage());
            return false;
        }
    }
    
    // pronunciation: 
    $textString = str_ireplace(
        ['SYNTH',    'Aeter',      'f-f-f' ], // Change from
        ['/hËˆÉ›É¹Éª.kÉ™/','/ËˆiËÎ¸É™(r)/', 'f... f'], // to this. Could be International Phonetic Alphabet (IPA) format, wrapped in slashes. 
        $textString
    );
    
    // emotions:
    $b_emotions = \Synth\Bootstrap::has('LAST_LLM_RESPONSE') && (\Synth\Bootstrap::config('use_emotions_expression') ?? false);
    if (isEmotionCapable() && $b_emotions) {
        $s_mood = strtolower(extractFirstEmoteMood(\Synth\Bootstrap::config("LAST_LLM_RESPONSE")["mood"] ?? ""));
        if (\Synth\Bootstrap::has('FORCE_MOOD') && (strlen(\Synth\Bootstrap::config("FORCE_MOOD")) > 0)) {
            $s_mood = strtolower(extractFirstEmoteMood(\Synth\Bootstrap::config("FORCE_MOOD")));
        }
        
        if (($s_mood == "whispering") || ($s_mood == "laughing"))  {
            $textString = "[{$s_mood}] " . $textString; 
        } else {  
            $s_emo_int = \Synth\Bootstrap::config("LAST_LLM_RESPONSE")["emotion_intensity"] ?? "";
            if (($s_emo_int == "strong") || ($s_emo_int == "moderate")) {
                $s_emo = strtolower(\Synth\Bootstrap::config("LAST_LLM_RESPONSE")["emotion"] ?? "");
                if (strlen($s_emo) > 0) {
                    if (isInEmotionsList($s_emo)) {
                        $textString = "[$s_emo] " . $textString; 
                    } else {
                        $s_emo2 = convertEmotion($s_emo);
                        if (strlen($s_emo2) > 0)
                            $textString = "[$s_emo2] " . $textString; 
                    }
                    
                    $b_inject = (\Synth\Bootstrap::config("TTS_INJECT_NONVERBAL_VOCALIZATION") ?? false) && isNonVerbalVocalizationCapable() && ($s_emo_int == "strong"); // spice with non-verbals 
                    if ($b_inject) { // add some random non-verbal vocalization
                        $n_rnd = rand(0,19); // 
                        if ($n_rnd == 0) { 
                            if (isInNonVerbalVocalizationList("sigh")) {
                                $i_pos = strrpos($textString, '...'); // last ellipsis
                                if ($i_pos !== false) {
                                    if (($i_pos > 16) && ($i_pos < (strlen($textString) - 16))) { // not close to begining, not at the end
                                        $textString = substr_replace($textString, '... [sigh] ', $i_pos, 3);
                                        //error_log(" sigh "); // debug
                                    }
                                }
                            }
                        } elseif ($n_rnd == 1) { 
                            if (isInNonVerbalVocalizationList("breathe")) {
                                $i_pos = strrpos($textString, '...'); // last ellipsis
                                if ($i_pos !== false) {
                                    if (($i_pos > 16) && ($i_pos < (strlen($textString) - 16))) { // not close to begining, not at the end
                                        $textString = substr_replace($textString, '... [breathe] ', $i_pos, 3);
                                        //error_log(" breathe "); // debug
                                    }
                                }
                            }
                        } elseif ($n_rnd == 2) { 
                            if (isInNonVerbalVocalizationList("laugh")) {
                                // joy happy amusement: laugh
                                //$b_laugh = true; // debug 
                                $b_laugh = (!strpos('playful,delighted,amused', $s_mood) === false) || 
                                           (!strpos('happy,happiness,amusement,amused,joy,joyful', $s_emo) === false); 
                                if ($b_laugh) {
                                    $i_pos = strrpos($textString, '...'); // last ellipsis
                                    if ($i_pos !== false) {
                                        if (($i_pos > 16) && ($i_pos < (strlen($textString) - 16))) { // not close to begining, not at the end
                                            $textString = substr_replace($textString, '... [laugh] ', $i_pos, 3);
                                            //error_log(" laugh "); // debug
                                        }
                                    }
                                }
                            }
                        }
                        //2do: Emphasis Markers: Asterisks around a word (e.g. *really*)
                    }
                }
            }
        } 
    } // --- endif emotions

    // Keep decoded PCM private until cancellable conversion and owned cache publication.
    $response = generateInworldTTS($textString, $inworldVoiceId, $mood);
    
    if ($response === false) {
        Logger::error("Failed to generate TTS from Inworld for voice {$voiceName} (ID: {$inworldVoiceId})");
        if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')
            && (\Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN')['samples'][$voiceName] ?? null) === null) return false;
        // If TTS generation fails, the voice ID might be invalid - clear cache and retry once
        try {
            $cachedId = getCachedInworldVoiceId($voiceName, $config);
            // Only retry if we had a cached ID (not a fresh clone attempt)
            if ($cachedId !== '' && $cachedId === $inworldVoiceId) {
                Logger::info("TTS generation failed with cached voice ID, clearing cache and retrying clone for {$voiceName}...");
                deleteCachedInworldVoiceId($voiceName, $config);
                $inworldVoiceId = getOrCreateInworldVoice($voiceName);
                if ($inworldVoiceId !== false && !empty($inworldVoiceId)) {
                    $response = generateInworldTTS($textString, $inworldVoiceId, $mood);
                    if ($response === false) {
                        Logger::error("Failed to generate TTS from Inworld after retry for {$voiceName}");
                        return false;
                    }
                } else {
                    Logger::error("Failed to get valid Inworld voice ID after retry for {$voiceName}");
                    return false;
                }
            } else {
                return false;
            }
        } catch (Throwable $e) {
            if ($e instanceof SYNTHProtocolCancelled) throw $e;
            Logger::error("Error during voice ID retry: " . $e->getMessage());
            return false;
        }
    }
    
    // Apply FFMPEG filters if configured
    // Keep it simple - just add adelay like Cartesia does
    if (is_array(\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS") ?? null)) {
        \Synth\Bootstrap::setAt('TTS_FFMPEG_FILTERS', "adelay", "adelay=150|150");
        $FFMPEG_FILTER = '-af "' . implode(",", \Synth\Bootstrap::config("TTS_FFMPEG_FILTERS")) . '"';
    } else {
        $FFMPEG_FILTER = '-filter:a "adelay=150|150"';
    }
    
    $size = strlen($response);
    $fname = SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . 
            "soundcache/" . md5(trim($stringforhash)) . ".wav";
    $audioFormat = \Synth\Bootstrap::config('INWORLD_AUDIO_FORMAT') ?? array('format' => 's16le', 'sample_rate' => 22050, 'channels' => 1);
    $filter=!empty(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) && is_array(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS'))
        ? implode(',',\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) : 'adelay=150|150';
    $startTimeTrans = microtime(true);
    if (!synth_transcode_speech_cache($response,$fname,$filter,pcmInput:$audioFormat)) return false;
    $endTimeTrans = microtime(true) - $startTimeTrans;
    Logger::debug("FFmpeg processing took " . number_format($endTimeTrans, 3) . " seconds");
    
    $finalAudioSize = filesize($fname);
    Logger::debug("Final audio file size: " . number_format($finalAudioSize) . " bytes after FFmpeg processing");
    
    // Save debug info
    file_put_contents(
        SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . 
        "soundcache/" . md5(trim($stringforhash)) . ".txt",
        trim($textString) . "\n$FFMPEG_FILTER\n\rtotal call time:" . 
        (microtime(true) - $startTime) . " ms\n\rffmpeg transcoding: $endTimeTrans secs\n\r" .
        "size of wav ($size)\n\rfunction tts(\$textString,\$mood,\$stringforhash)"
    );
    
    \Synth\Bootstrap::append('DEBUG_DATA', (microtime(true) - $startTime) . " secs in Inworld TTS call");
    
    return "soundcache/" . md5(trim($stringforhash)) . ".wav";
        }
    }
}
