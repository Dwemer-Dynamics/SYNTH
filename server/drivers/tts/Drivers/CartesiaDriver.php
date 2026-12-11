<?php

// Cartesia speech provider (TTS key "cartesia"). TtsProviderRegistry::load('cartesia') includes and registers it.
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
require_once dirname(SYNTH_TTS_SCRIPT_DIR) . '/managers/TtsStudio/Native/cartesia_generation.php';

/**
 * Cartesia TTS Implementation
 * 
 * This implementation supports:
 * - Voice cloning from local voice samples
 * - Text-to-speech generation using cloned voices
 * - Automatic voice cloning when first needed (like XTTS)
 * - Connector-scoped caching of Cartesia voice IDs in conf_opts
 */

function ensureCartesiaDb() {
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        require_once(SYNTH_TTS_SCRIPT_DIR . ("/../lib/" . \Synth\Bootstrap::config('DBDRIVER') . ".class.php"));
    }
    if (!\Synth\Bootstrap::has('db') || !\Synth\Bootstrap::db()) {
        \Synth\Bootstrap::set('db', new sql());
    }
    return \Synth\Bootstrap::db() ?? null;
}

function setCartesiaLastError(string $message): void {
    \Synth\Bootstrap::set('CARTESIA_LAST_ERROR_MESSAGE', trim($message));
}

function getCartesiaLastError(): string {
    return trim(strval(\Synth\Bootstrap::config("CARTESIA_LAST_ERROR_MESSAGE") ?? ''));
}

function clearCartesiaLastError(): void {
    \Synth\Bootstrap::forget('CARTESIA_LAST_ERROR_MESSAGE');
}

function resolveCartesiaConnectorRow(): ?array {
    if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) return null;
    $db = ensureCartesiaDb();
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
        if (is_array($row) && $ttsConnector->normalizeDriverValue($row['driver'] ?? '') === 'cartesia') {
            return $row;
        }
    }

    $rows = array_values(array_filter($ttsConnector->readAll(), function ($row) use ($ttsConnector) {
        return $ttsConnector->normalizeDriverValue($row['driver'] ?? '') === 'cartesia';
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

function hydrateCartesiaConnectorGlobals(): ?array {
    $row = resolveCartesiaConnectorRow();
    if (!is_array($row)) {
        return null;
    }
    if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
        }
    $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
    $ttsConnector->setOldGlobals($row);
    return $row;
}

function getCartesiaActiveConfig(): array {
    // Deferred speech owns its effective settings, including deliberately missing credentials.
    $plan = \Synth\Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN') ?? null;
    if (is_array($plan)) {
        $inputs = $plan['inputs'] ?? [];
        if (($inputs['TTSFUNCTION'] ?? '') !== 'cartesia') throw new RuntimeException('Queued speech provider mismatch');
        return [
            'connector_id' => intval($inputs['SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID'] ?? 0),
            'api_key_id' => null,
            'api_key' => trim(strval($inputs['TTS']['CARTESIA']['API_KEY'] ?? '')),
            'row' => null,
        ];
    }
    $row = null;
    $connectorId = intval(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID") ?? 0);
    $apiKey = trim(strval(\Synth\Bootstrap::config("TTS")["CARTESIA"]["API_KEY"] ?? ''));

    if ($connectorId <= 0 || $apiKey === '') {
        $row = hydrateCartesiaConnectorGlobals();
        $connectorId = intval(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID") ?? ($row['id'] ?? 0));
        $apiKey = trim(strval(\Synth\Bootstrap::config("TTS")["CARTESIA"]["API_KEY"] ?? ''));
    } else {
        $row = resolveCartesiaConnectorRow();
    }

    $apiBadgeId = \Synth\Core\Contracts\ApiKeyRef::normalize($row['api_key_id'] ?? null);
    if ($apiKey === '' && is_array($row) && ensureCartesiaDb()) {
        // The key the connector names, else the global Cartesia key.
        $apiKey = trim(\Synth\Core\DbManager\Connectors\ApiBadge::keyForConnector($row, 'Cartesia'));
    }

    return [
        'connector_id' => $connectorId,
        'api_key_id' => $apiBadgeId,
        'api_key' => $apiKey,
        'row' => $row,
    ];
}

function getCartesiaVoiceCachePrefix(?array $config = null): string {
    $config = is_array($config) ? $config : getCartesiaActiveConfig();
    $connectorId = intval($config['connector_id'] ?? 0);
    // A connector/badge can be edited in place; never reuse another credential's remote voice IDs.
    $scopeHash = substr(hash('sha256', json_encode([
        'connector_id' => $connectorId,
        'credential_sha256' => hash('sha256', trim(strval($config['api_key'] ?? ''))),
    ])), 0, 32);

    return "cartesia_voice_scope_v2_{$scopeHash}__";
}

function getCachedCartesiaVoiceId($voiceName, ?array $config = null): string {
    $db = ensureCartesiaDb();
    if (!$db) {
        return '';
    }

    $config = is_array($config) ? $config : getCartesiaActiveConfig();
    return trim(strval(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', getCartesiaVoiceCachePrefix($config) . synth_planned_cloud_voice_cache_name('cartesia', $voiceName), '')));
}

function storeCachedCartesiaVoiceId($voiceName, $voiceId, ?array $config = null): void {
    $db = ensureCartesiaDb();
    if (!$db) {
        return;
    }

    \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', getCartesiaVoiceCachePrefix($config) . synth_planned_cloud_voice_cache_name('cartesia', $voiceName), strval($voiceId));
}

function deleteCachedCartesiaVoiceId($voiceName, ?array $config = null): void {
    $db = ensureCartesiaDb();
    if (!$db) {
        return;
    }

    \Synth\Managers\ConfigManager\ConfigManager::shared()->delete('conf', getCartesiaVoiceCachePrefix($config) . synth_planned_cloud_voice_cache_name('cartesia', $voiceName));
}

function getCartesiaVoiceMetadataKey($voiceName, ?array $config = null): string {
    return 'cartesia_voice_meta_' . substr(md5(getCartesiaVoiceCachePrefix($config)), 0, 12) . '__' . synth_planned_cloud_voice_cache_name('cartesia', $voiceName);
}

function getCartesiaVoiceMetadata($voiceName, ?array $config = null): array {
    $db = ensureCartesiaDb();
    if (!$db) return [];
    $decoded = json_decode(strval(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', getCartesiaVoiceMetadataKey($voiceName, $config), '')), true);
    return is_array($decoded) ? $decoded : [];
}

function storeCartesiaVoiceMetadata($voiceName, $voiceId, $samplePath, bool $managed, ?array $config = null): void {
    $db = ensureCartesiaDb();
    if (!$db) return;
    $metadata = ['voice_id' => trim(strval($voiceId)), 'managed' => $managed, 'sample_sha256' => is_file($samplePath) ? hash_file('sha256', $samplePath) : '', 'created_at' => gmdate('c')];
    \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', getCartesiaVoiceMetadataKey($voiceName, $config), json_encode($metadata, JSON_UNESCAPED_SLASHES));
}

function deleteCartesiaVoiceMetadata($voiceName, ?array $config = null): void {
    $db = ensureCartesiaDb();
    if (!$db) return;
    \Synth\Managers\ConfigManager\ConfigManager::shared()->delete('conf', getCartesiaVoiceMetadataKey($voiceName, $config));
}

function findCartesiaVoiceSamplePath($voiceName): string {
    foreach ([SYNTH_TTS_SCRIPT_DIR . "/../data/voices/{$voiceName}.wav", "/var/www/html/synth/data/voices/{$voiceName}.wav"] as $path) {
        $resolved = realpath($path);
        if ($resolved !== false && is_file($resolved)) return $resolved;
    }
    return '';
}

function getCartesiaCachedVoicesMap(?array $config = null): array {
    $db = ensureCartesiaDb();
    if (!$db) {
        return [];
    }

    $config = is_array($config) ? $config : getCartesiaActiveConfig();
    $cloned = [];
    $prefix = getCartesiaVoiceCachePrefix($config);
    $rows = \Synth\Managers\ConfigManager\ConfigManager::shared()->getByPrefix('conf', $prefix);
    foreach ($rows as $row) {
        $voiceName = substr(strval($row['id'] ?? ''), strlen($prefix));
        $voiceId = trim(strval($row['value'] ?? ''));
        if ($voiceName === '' || $voiceId === '') {
            continue;
        }
        $cloned[$voiceName] = $voiceId;
    }

    return $cloned;
}

function normalizeCartesiaVoiceLookupToken($value): string {
    $value = strtolower(trim(strval($value)));
    if ($value === '') {
        return '';
    }

    return preg_replace('/[^a-z0-9]+/', '', $value);
}

function getCartesiaRemoteVoicesCacheKey(?array $config = null): string {
    return getCartesiaVoiceCachePrefix($config);
}

function listExistingCartesiaVoices(?array $config = null, string $query = ''): array {
    $config = is_array($config) ? $config : getCartesiaActiveConfig();
    $apiKey = trim(strval($config['api_key'] ?? ''));
    if ($apiKey === '') {
        return [];
    }

    $query = trim($query);
    $cacheKey = getCartesiaRemoteVoicesCacheKey($config) . '|' . strtolower($query);
    if (isset(\Synth\Bootstrap::config('CARTESIA_REMOTE_VOICES_CACHE')[$cacheKey]) && is_array(\Synth\Bootstrap::config('CARTESIA_REMOTE_VOICES_CACHE')[$cacheKey])) {
        return \Synth\Bootstrap::config('CARTESIA_REMOTE_VOICES_CACHE')[$cacheKey];
    }

    $voices = [];
    $startingAfter = '';
    $seenPages = [];
    $deadline = \Synth\Bootstrap::config('SYNTH_CLOUD_VOICE_LOOKUP_DEADLINE') ?? (microtime(true) + 30);

    do {
        $timeout = $deadline - microtime(true);
        if ($timeout <= 0 || isset($seenPages[$startingAfter])) return [];
        $seenPages[$startingAfter] = true;
        $params = [
            'is_owner' => 'true',
            'limit' => 100,
        ];
        if ($query !== '') {
            $params['q'] = $query;
        }
        if ($startingAfter !== '') {
            $params['starting_after'] = $startingAfter;
        }

        $url = 'https://api.cartesia.ai/voices?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Authorization: Bearer {$apiKey}\r\n" .
                            "X-API-Key: {$apiKey}\r\n" .
                            "Cartesia-Version: 2026-03-01\r\n" .
                            "Accept: application/json\r\n",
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
            Logger::warn("Failed to list Cartesia voices: " . ($error['message'] ?? 'Unknown error'));
            break;
        }

        if ($httpCode >= 400) {
            Logger::warn("Cartesia list voices API returned HTTP {$httpCode}: " . substr($response, 0, 500));
            break;
        }

        $result = json_decode($response, true);
        if (!is_array($result)) {
            Logger::warn("Invalid response from Cartesia list voices API: " . substr($response, 0, 500));
            break;
        }

        foreach (($result['voices'] ?? []) as $voiceRow) {
            if (is_array($voiceRow)) {
                $voices[] = $voiceRow;
            }
        }

        $hasMore = !empty($result['has_more']);
        $startingAfter = $hasMore ? trim(strval($result['next_page'] ?? '')) : '';
    } while ($startingAfter !== '');

    \Synth\Bootstrap::setAt('CARTESIA_REMOTE_VOICES_CACHE', $cacheKey, $voices);
    return $voices;
}

function getExistingCartesiaVoiceIdByName($voiceName, ?array $config = null): string {
    $normalizedNeedle = normalizeCartesiaVoiceLookupToken($voiceName);
    if ($normalizedNeedle === '') {
        return '';
    }

    foreach (listExistingCartesiaVoices($config, $voiceName) as $voiceRow) {
        foreach ([$voiceRow['name'] ?? '', $voiceRow['id'] ?? ''] as $candidate) {
            if (normalizeCartesiaVoiceLookupToken($candidate) === $normalizedNeedle) {
                return trim(strval($voiceRow['id'] ?? ''));
            }
        }
    }

    return '';
}

/**
 * Get or create Cartesia voice ID for a given voice sample
 * 
 * @param string $voiceName The name of the voice (without extension)
 * @return string|false The Cartesia voice ID or false on error
 */
function getOrCreateCartesiaVoice($voiceName) {
    $db = ensureCartesiaDb();
    if (!$db) {
        return false;
    }

    clearCartesiaLastError();
    $config = getCartesiaActiveConfig();

    if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) return synth_get_planned_cloud_voice('cartesia', strval($voiceName), $config);

    $cachedVoiceId = getCachedCartesiaVoiceId($voiceName, $config);
    if ($cachedVoiceId !== '') {
        Logger::info("Using cached Cartesia voice ID for {$voiceName}: {$cachedVoiceId}");
        return $cachedVoiceId;
    }

    $existingVoiceId = getExistingCartesiaVoiceIdByName($voiceName, $config);
    if ($existingVoiceId !== '') {
        Logger::info("Found existing Cartesia voice for {$voiceName}: {$existingVoiceId}");
        storeCachedCartesiaVoiceId($voiceName, $existingVoiceId, $config);
        storeCartesiaVoiceMetadata($voiceName, $existingVoiceId, '', false, $config);
        return $existingVoiceId;
    }
    
    // No cached voice ID, need to clone the voice
    Logger::info("No cached Cartesia voice ID found for {$voiceName}, cloning voice...");
    
    $baseDir = SYNTH_TTS_SCRIPT_DIR;
    $possiblePaths = array(
        $baseDir . "/../data/voices/{$voiceName}.wav",
        $baseDir . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "data" . DIRECTORY_SEPARATOR . "voices" . DIRECTORY_SEPARATOR . "{$voiceName}.wav",
        SYNTH_TTS_SCRIPT_DIR . "/../data/voices/{$voiceName}.wav"
    );

    $voiceSamplePath = null;
    foreach ($possiblePaths as $testPath) {
        $normalized = realpath($testPath);
        if ($normalized !== false && file_exists($normalized)) {
            $voiceSamplePath = $normalized;
            break;
        }
    }

    if ($voiceSamplePath === null || !file_exists($voiceSamplePath)) {
        setCartesiaLastError("Voice sample not found for {$voiceName}.");
        Logger::error("Voice sample not found: {$voiceName}.wav");
        Logger::error("Searched paths:");
        foreach ($possiblePaths as $testPath) {
            $normalized = realpath($testPath);
            Logger::error("  - {$testPath} " . ($normalized !== false && file_exists($normalized) ? "(found)" : "(not found)"));
        }
        return false;
    }
    
    $fileSize = filesize($voiceSamplePath);
    Logger::info("Found voice sample at {$voiceSamplePath} (size: " . number_format($fileSize) . " bytes)");
    
    $cartesiaVoiceId = cloneVoiceToCartesia($voiceName, $voiceSamplePath, $config);
    
    if ($cartesiaVoiceId === false) {
        if (getCartesiaLastError() === '') {
            setCartesiaLastError("Failed to clone voice {$voiceName} to Cartesia.");
        }
        Logger::error("Failed to clone voice {$voiceName} to Cartesia");
        return false;
    }
    
    storeCachedCartesiaVoiceId($voiceName, $cartesiaVoiceId, $config);
    storeCartesiaVoiceMetadata($voiceName, $cartesiaVoiceId, $voiceSamplePath, true, $config);
    clearCartesiaLastError();
    
    Logger::info("Successfully cloned voice {$voiceName} to Cartesia with ID: {$cartesiaVoiceId}");
    
    return $cartesiaVoiceId;
}

/**
 * Clone a voice to Cartesia
 * 
 * @param string $voiceName The name to give the voice
 * @param string $voiceSamplePath Path to the voice sample file
 * @param array|null $config Resolved connector-scoped Cartesia configuration
 * @return string|false The Cartesia voice ID or false on error
 */
function cloneVoiceToCartesia($voiceName, $voiceSamplePath, ?array $config = null) {
    $config = is_array($config) ? $config : getCartesiaActiveConfig();
    $apiKey = trim(strval($config['api_key'] ?? ''));

    if (empty($apiKey)) {
        setCartesiaLastError("Cartesia API key not found. Please set it on the active Cartesia TTS connector.");
        Logger::error("Cartesia API key not found. Please set it in the API Badge page.");
        return false;
    }
    
    Logger::info("Cloning voice {$voiceName} to Cartesia...");
    
    $url = "https://api.cartesia.ai/voices/clone";
    
    // Get language from config
    $language = \Synth\Bootstrap::config("TTS")["CARTESIA"]["language"] ?? 'en';
    
    // Override language if set globally
    if (\Synth\Bootstrap::has('PATCH_OVERRIDE_TTS_LANGUAGE')) {
        $language = \Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE");
    }
    
    // Use similarity mode for best voice cloning results
    $mode = 'similarity';
    
    // Prepare multipart form data
    $boundary = '----WebKitFormBoundary' . uniqid();
    $eol = "\r\n";
    
    $data = '';
    
    // Add clip file
    $data .= '--' . $boundary . $eol;
    $data .= 'Content-Disposition: form-data; name="clip"; filename="' . basename($voiceSamplePath) . '"' . $eol;
    $data .= 'Content-Type: audio/wav' . $eol . $eol;
    $audioContent = file_get_contents($voiceSamplePath);
    if ($audioContent === false) {
        Logger::error("Failed to read voice file: {$voiceSamplePath}");
        return false;
    }
    Logger::info("Read " . number_format(strlen($audioContent)) . " bytes from voice file");
    $data .= $audioContent . $eol;
    
    // Add name
    $data .= '--' . $boundary . $eol;
    $data .= 'Content-Disposition: form-data; name="name"' . $eol . $eol;
    $data .= $voiceName . $eol;
    
    // Add description
    $data .= '--' . $boundary . $eol;
    $data .= 'Content-Disposition: form-data; name="description"' . $eol . $eol;
    $data .= "Voice generated by SYNTH for NPC: {$voiceName}" . $eol;
    
    // Add language
    $data .= '--' . $boundary . $eol;
    $data .= 'Content-Disposition: form-data; name="language"' . $eol . $eol;
    $data .= $language . $eol;
    
    // Add mode
    $data .= '--' . $boundary . $eol;
    $data .= 'Content-Disposition: form-data; name="mode"' . $eol . $eol;
    $data .= $mode . $eol;
    
    $data .= '--' . $boundary . '--' . $eol;
    
    // Prepare request
    $options = array(
        'http' => array(
            'method' => 'POST',
            'header' => "X-API-Key: {$apiKey}\r\n" .
                       "Cartesia-Version: 2024-11-13\r\n" .
                       "Content-Type: multipart/form-data; boundary={$boundary}\r\n",
            'content' => $data,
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
        setCartesiaLastError($errorMsg);
        Logger::error("Failed to clone voice to Cartesia: " . $errorMsg);
        
        // Provide helpful message for common errors
        if (strpos($errorMsg, '402') !== false) {
            Logger::error("Cartesia returned 402 Payment Required. Please check:");
            Logger::error("1. Your API key is valid and set in the API Badge");
            Logger::error("2. Your Cartesia account has credits/payment method");
            Logger::error("3. Visit https://play.cartesia.ai/console to manage your account");
        } else if (strpos($errorMsg, '401') !== false) {
            Logger::error("Cartesia returned 401 Unauthorized. Your API key may be invalid.");
        }
        
        return false;
    }

    if ($httpCode >= 400) {
        $errorBody = json_decode($response, true);
        if (is_array($errorBody)) {
            $message = trim(strval($errorBody['message'] ?? ($errorBody['error'] ?? '')));
            if ($message !== '') {
                setCartesiaLastError($message);
                Logger::error("Cartesia clone API message: " . $message);
            } else {
                setCartesiaLastError("Cartesia clone API returned HTTP {$httpCode}.");
                Logger::error("Cartesia clone API response: " . substr($response, 0, 500));
            }
        } else {
            setCartesiaLastError("Cartesia clone API returned HTTP {$httpCode}.");
            Logger::error("Cartesia clone API response: " . substr($response, 0, 500));
        }
        return false;
    }
    
    $result = json_decode($response, true);
    
    if (!isset($result['id'])) {
        setCartesiaLastError('Invalid response from Cartesia clone API.');
        Logger::error("Invalid response from Cartesia clone API: " . $response);
        return false;
    }
    
    clearCartesiaLastError();
    return $result['id'];
}

function deleteCartesiaRemoteVoice($voiceId, ?array $config = null): bool {
    $config = is_array($config) ? $config : getCartesiaActiveConfig();
    $apiKey = trim(strval($config['api_key'] ?? ''));
    $voiceId = trim(strval($voiceId));
    if ($apiKey === '' || $voiceId === '') return false;
    $context = stream_context_create(['http' => ['method' => 'DELETE', 'header' => "X-API-Key: {$apiKey}\r\nCartesia-Version: 2026-03-01\r\nAccept: application/json\r\n", 'ignore_errors' => true, 'timeout' => 30]]);
    $response = @synth_speech_fetch('https://api.cartesia.ai/voices/' . rawurlencode($voiceId), $context, $http_response_header);
    $statusLine = $http_response_header[0] ?? '';
    $httpCode = preg_match('/\s(\d{3})\s/', $statusLine, $matches) ? intval($matches[1]) : 0;
    if ($httpCode >= 200 && $httpCode < 300) {
        \Synth\Bootstrap::forget('CARTESIA_REMOTE_VOICES_CACHE');
        return true;
    }
    setCartesiaLastError("Cartesia delete API returned HTTP {$httpCode}.");
    Logger::warn("Failed to delete Cartesia voice {$voiceId}: HTTP {$httpCode}; " . substr(strval($response), 0, 500));
    return false;
}

function rebuildCartesiaVoice($voiceName) {
    clearCartesiaLastError();
    $config = getCartesiaActiveConfig();
    $samplePath = findCartesiaVoiceSamplePath($voiceName);
    if ($samplePath === '') {
        setCartesiaLastError("Voice sample not found for {$voiceName}.");
        return false;
    }
    $oldVoiceId = getCachedCartesiaVoiceId($voiceName, $config);
    $oldMetadata = getCartesiaVoiceMetadata($voiceName, $config);
    $newVoiceId = cloneVoiceToCartesia($voiceName, $samplePath, $config);
    if ($newVoiceId === false || $newVoiceId === '') return false;
    $audio = generateCartesiaTTS('Voice synchronization test.', $newVoiceId);
    if (!is_string($audio) || $audio === '') {
        $error = getCartesiaLastError();
        deleteCartesiaRemoteVoice($newVoiceId, $config);
        setCartesiaLastError($error !== '' ? $error : 'The new Cartesia clone failed validation.');
        return false;
    }
    storeCachedCartesiaVoiceId($voiceName, $newVoiceId, $config);
    storeCartesiaVoiceMetadata($voiceName, $newVoiceId, $samplePath, true, $config);
    if ($oldVoiceId !== '' && $oldVoiceId !== $newVoiceId && !empty($oldMetadata['managed']) && trim(strval($oldMetadata['voice_id'] ?? '')) === $oldVoiceId) deleteCartesiaRemoteVoice($oldVoiceId, $config);
    clearCartesiaLastError();
    return $newVoiceId;
}

function deleteManagedCartesiaVoice($voiceName): bool {
    clearCartesiaLastError();
    $config = getCartesiaActiveConfig();
    $voiceId = getCachedCartesiaVoiceId($voiceName, $config);
    $metadata = getCartesiaVoiceMetadata($voiceName, $config);
    if ($voiceId === '' || empty($metadata['managed']) || trim(strval($metadata['voice_id'] ?? '')) !== $voiceId) {
        setCartesiaLastError('This Cartesia voice is not marked as managed by this installation; only its cached ID can be forgotten.');
        return false;
    }
    if (!deleteCartesiaRemoteVoice($voiceId, $config)) return false;
    deleteCachedCartesiaVoiceId($voiceName, $config);
    deleteCartesiaVoiceMetadata($voiceName, $config);
    clearCartesiaLastError();
    return true;
}

/**
 * Generate TTS audio from Cartesia
 * 
 * @param string $text The text to synthesize
 * @param string $voiceId The Cartesia voice ID
 * @param string $mood The mood/emotion for the voice
 * @return string|false The audio data or false on error
 */
function generateCartesiaTTS($text, $voiceId, $mood = 'normal') {
    $config = getCartesiaActiveConfig();
    $apiKey = trim(strval($config['api_key'] ?? ''));

    if (empty($apiKey)) {
        setCartesiaLastError('Cartesia API key not found.');
        Logger::error("Cartesia API key not found");
        return false;
    }
    
    $url = "https://api.cartesia.ai/tts/bytes";
    
    // Get language from config
    $language = \Synth\Bootstrap::config("TTS")["CARTESIA"]["language"] ?? 'en';
    
    // Override language if set globally
    if (\Synth\Bootstrap::has('PATCH_OVERRIDE_TTS_LANGUAGE')) {
        $language = \Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE");
    }
    
    // Queued workers restore their captured settings before entering this driver.
    $request = synth_cartesia_generation_request(strval($text), strval($voiceId), $mood,
        \Synth\Bootstrap::config('TTS')['CARTESIA'] ?? [], strval($language));
    $data = $request['body'];
    $authorization = $request['modern'] ? "Authorization: Bearer {$apiKey}\r\n" : "X-API-Key: {$apiKey}\r\n";
    
    // Prepare request
    $options = array(
        'http' => array(
            'method' => 'POST',
            'header' => $authorization .
                       "Cartesia-Version: {$request['api_version']}\r\n" .
                       "Content-Type: application/json\r\n",
            'content' => json_encode($data),
            'ignore_errors' => true,
            'timeout' => 30
        )
    );
    
    $context = stream_context_create($options);
    Logger::phaseStart('cartesia_provider', ['text_bytes' => strlen(strval($text))]);
    $response = false;
    try {
        $response = @synth_speech_fetch($url, $context, $http_response_header);
    } finally {
        Logger::phaseEnd('cartesia_provider', [
            'status' => $response === false ? 'failed' : 'received',
            'audio_bytes' => is_string($response) ? strlen($response) : 0,
        ]);
    }
    $httpStatusLine = $http_response_header[0] ?? '';
    $httpCode = 0;
    if (preg_match('/\s(\d{3})\s/', $httpStatusLine, $matches)) {
        $httpCode = intval($matches[1]);
    }
    
    if ($response === false) {
        $error = error_get_last();
        setCartesiaLastError($error['message'] ?? 'Unknown error');
        Logger::error("Failed to generate TTS from Cartesia: " . ($error['message'] ?? 'Unknown error'));
        
        // Log request details for debugging
        Logger::error("Request data: " . json_encode($data));
        
        // Check HTTP response headers for error details
        if (isset($http_response_header)) {
            foreach ($http_response_header as $header) {
                if (stripos($header, 'HTTP/') === 0 || stripos($header, 'content-type') === 0) {
                    Logger::error("Response header: " . $header);
                }
            }
        }
        
        return false;
    }

    if ($httpCode >= 400) {
        $jsonCheck = json_decode($response, true);
        if (is_array($jsonCheck)) {
            $message = trim(strval($jsonCheck['message'] ?? ($jsonCheck['error'] ?? '')));
            if ($message !== '') {
                setCartesiaLastError($message);
                Logger::error("Cartesia API error: " . $message);
            } else {
                setCartesiaLastError("Cartesia TTS API returned HTTP {$httpCode}.");
                Logger::error("Cartesia API error: " . json_encode($jsonCheck));
            }
        } else {
            setCartesiaLastError("Cartesia TTS API returned HTTP {$httpCode}.");
            Logger::error("Cartesia API response: " . substr($response, 0, 500));
        }
        return false;
    }
    
    // Check if response is JSON error
    $jsonCheck = json_decode($response, true);
    if (is_array($jsonCheck) && isset($jsonCheck['error'])) {
        setCartesiaLastError(trim(strval($jsonCheck['error'])));
        Logger::error("Cartesia API error: " . json_encode($jsonCheck));
        return false;
    }
    
    clearCartesiaLastError();
    return $response;
}

/**
 * Map mood to Cartesia emotion string
 * Based on Cartesia's emotion list: https://docs.cartesia.ai/api-reference/tts/bytes
 * Primary emotions (best results): neutral, angry, excited, content, sad, scared
 * 
 * @param string $mood The mood string
 * @return string|null The Cartesia emotion string or null if no mapping
 */
function mapMoodToCartesiaEmotion($mood) {
    // Handle multiple moods separated by pipe - use first one
    $moodArray = explode('|', $mood);
    $primaryMood = strtolower(trim($moodArray[0]));
    
    // Map common moods to Cartesia emotions
    switch ($primaryMood) {
        // Anger/Frustration emotions
        case 'angry':
        case 'furious':
        case 'enraged':
        case 'mad':
            return 'angry';
        case 'outraged':
            return 'outraged';
        case 'irritated':
        case 'annoyed':
        case 'frustrated':
            return 'frustrated';
        case 'agitated':
            return 'agitated';
        case 'threatened':
            return 'threatened';
        case 'disgusted':
            return 'disgusted';
        case 'contempt':
            return 'contempt';
        case 'envious':
            return 'envious';
            
        // Happy/Positive emotions
        case 'happy':
        case 'cheerful':
        case 'joyful':
            return 'happy';
        case 'excited':
        case 'enthusiastic':
            return 'excited';
        case 'elated':
            return 'elated';
        case 'euphoric':
            return 'euphoric';
        case 'triumphant':
            return 'triumphant';
        case 'playful':
        case 'amused':
        case 'joking':
        case 'comedic':
            return 'joking/comedic';
        case 'flirtatious':
            return 'flirtatious';
        case 'content':
        case 'peaceful':
            return 'content';
        case 'serene':
            return 'serene';
        case 'grateful':
            return 'grateful';
        case 'affectionate':
            return 'affectionate';
        case 'proud':
            return 'proud';
        case 'confident':
            return 'confident';
            
        // Sad/Negative emotions
        case 'sad':
        case 'melancholy':
        case 'gloomy':
            return 'sad';
        case 'dejected':
            return 'dejected';
        case 'melancholic':
            return 'melancholic';
        case 'depressed':
        case 'disappointed':
            return 'disappointed';
        case 'sorrowful':
        case 'hurt':
            return 'hurt';
        case 'guilty':
            return 'guilty';
        case 'rejected':
            return 'rejected';
        case 'nostalgic':
            return 'nostalgic';
        case 'wistful':
            return 'wistful';
        case 'bored':
            return 'bored';
        case 'tired':
            return 'tired';
        case 'resigned':
            return 'resigned';
            
        // Surprise/Curiosity emotions
        case 'surprised':
        case 'shocked':
        case 'astonished':
            return 'surprised';
        case 'amazed':
            return 'amazed';
        case 'curious':
        case 'inquisitive':
        case 'interested':
            return 'curious';
        case 'anticipation':
            return 'anticipation';
        case 'mysterious':
            return 'mysterious';
            
        // Fear/Anxiety emotions
        case 'scared':
        case 'afraid':
        case 'fearful':
            return 'scared';
        case 'anxious':
        case 'worried':
            return 'anxious';
        case 'panicked':
            return 'panicked';
        case 'alarmed':
            return 'alarmed';
        case 'hesitant':
            return 'hesitant';
        case 'insecure':
            return 'insecure';
        case 'confused':
            return 'confused';
            
        // Other emotions
        case 'sarcastic':
            return 'sarcastic';
        case 'ironic':
            return 'ironic';
        case 'apologetic':
            return 'apologetic';
        case 'sympathetic':
            return 'sympathetic';
        case 'trust':
            return 'trust';
        case 'distant':
            return 'distant';
        case 'skeptical':
            return 'skeptical';
        case 'contemplative':
            return 'contemplative';
        case 'determined':
            return 'determined';
            
        // Neutral/Calm
        case 'neutral':
        case 'default':
        case 'calm':
            return 'neutral';
            
        default:
            // Check if the mood directly matches a Cartesia emotion
            $cartesiaEmotions = [
                'happy', 'excited', 'enthusiastic', 'elated', 'euphoric', 'triumphant',
                'amazed', 'surprised', 'flirtatious', 'joking/comedic', 'curious',
                'content', 'peaceful', 'serene', 'calm', 'grateful', 'affectionate',
                'trust', 'sympathetic', 'anticipation', 'mysterious', 'angry', 'mad',
                'outraged', 'frustrated', 'agitated', 'threatened', 'disgusted',
                'contempt', 'envious', 'sarcastic', 'ironic', 'sad', 'dejected',
                'melancholic', 'disappointed', 'hurt', 'guilty', 'bored', 'tired',
                'rejected', 'nostalgic', 'wistful', 'apologetic', 'hesitant',
                'insecure', 'confused', 'resigned', 'anxious', 'panicked', 'alarmed',
                'scared', 'neutral', 'proud', 'confident', 'distant', 'skeptical',
                'contemplative', 'determined'
            ];
            
            if (in_array($primaryMood, $cartesiaEmotions)) {
                return $primaryMood;
            }
            
            // Default to neutral if no match
            return 'neutral';
    }
}

/**
 * Map speed setting to Cartesia format
 * 
 * @param string $speed The speed setting
 * @return string|float The Cartesia speed value
 */
function mapSpeedToCartesia($speed) {
    switch (strtolower($speed)) {
        case 'slowest':
            return 'slowest';
        case 'slow':
            return 'slow';
        case 'fast':
            return 'fast';
        case 'fastest':
            return 'fastest';
        case 'normal':
        default:
            return 'normal';
    }
}

/**
 * Get voice name to use for TTS
 * Uses voicetype from database instead of NPC name
 * 
 * @return string The voice name
 */
function getCartesiaVoiceName() {
    if (\Synth\Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) return trim(strval(\Synth\Bootstrap::config('PATCH_OVERRIDE_VOICE') ?? ''));
    require_once(SYNTH_TTS_SCRIPT_DIR . "/../lib/utils.php");
    
    $voice = isset(\Synth\Bootstrap::config('TTS')["FORCED_VOICE_DEV"]) 
        ? \Synth\Bootstrap::config("TTS")["FORCED_VOICE_DEV"] 
        : (\Synth\Bootstrap::config("TTS")["CARTESIA"]["voiceid"] ?? '');
    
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

    final class CartesiaDriver implements TtsProviderInterface
    {
        public const KEY = 'cartesia';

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
    $voiceName = getCartesiaVoiceName();
    
    // Get or create Cartesia voice ID
    $cartesiaVoiceId = getOrCreateCartesiaVoice($voiceName);
    
    if ($cartesiaVoiceId === false) {
        Logger::error("Failed to get or create Cartesia voice for {$voiceName}");
        return false;
    }
    
    // Generate TTS
    $response = generateCartesiaTTS($textString, $cartesiaVoiceId, $mood);
    
    if ($response === false) {
        Logger::error("Failed to generate TTS from Cartesia");
        return false;
    }
    
    // Apply FFMPEG filters if configured
    if (is_array(\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS") ?? null)) {
        \Synth\Bootstrap::setAt('TTS_FFMPEG_FILTERS', "adelay", "adelay=150|150");
        $FFMPEG_FILTER = '-af "' . implode(",", \Synth\Bootstrap::config("TTS_FFMPEG_FILTERS")) . '"';
    } else {
        $FFMPEG_FILTER = '-filter:a "adelay=150|150"';
    }
    
    // Save audio files
    $size = strlen($response);
    $fname = SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . 
            "soundcache/" . md5(trim($stringforhash)) . ".wav";
    
    
    $startTimeTrans = microtime(true);
    $filter=!empty(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) && is_array(\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS'))
        ? implode(',',\Synth\Bootstrap::config('TTS_FFMPEG_FILTERS')) : 'adelay=150|150';
    if (!synth_transcode_speech_cache($response,$fname,$filter)) {
        Logger::error('cartesia audio conversion or owned cache publication failed');
        return false;
    }
    $endTimeTrans = microtime(true) - $startTimeTrans;
    
    // Save debug info
    file_put_contents(
        SYNTH_TTS_SCRIPT_DIR . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . 
        "soundcache/" . md5(trim($stringforhash)) . ".txt",
        trim($textString) . "\n$FFMPEG_FILTER\n\rtotal call time:" . 
        (microtime(true) - $startTime) . " ms\n\rffmpeg transcoding: $endTimeTrans secs\n\r" .
        "size of wav ($size)\n\rfunction tts(\$textString,\$mood,\$stringforhash)"
    );
    
    \Synth\Bootstrap::append('DEBUG_DATA', (microtime(true) - $startTime) . " secs in Cartesia TTS call");
    
    return "soundcache/" . md5(trim($stringforhash)) . ".wav";
        }
    }
}
