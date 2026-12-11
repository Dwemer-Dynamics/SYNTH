<?php

require_once __DIR__ . '/../../lib/autoload.php';
ob_start();
error_reporting(E_ERROR);

header('Content-Type: application/json');
header('Cache-Control: no-store');

$enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
\Synth\Bootstrap::set('ENGINE_PATH', $enginePath);

require_once($enginePath . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php');

try {
    synthRuntimeBootstrap($enginePath, [
        'load_general_settings' => true,
        'load_stt_connector' => false,
        'load_itt_connector' => false,
        'load_tts_connector' => false,
        'load_player_name' => true,
        'load_narrator' => true,
    ]);

    require_once($enginePath . 'lib/legacy_logger.php');
    require_once($enginePath . 'drivers/llm/Native/model_dynmodel.php');
    require_once($enginePath . 'lib' . DIRECTORY_SEPARATOR . 'data_functions.php');
    require_once($enginePath . 'lib' . DIRECTORY_SEPARATOR . 'chat_helper_functions.php');
    
if (function_exists('requireFilesRecursively')) {
        requireFilesRecursively($enginePath . 'ext' . DIRECTORY_SEPARATOR, 'globals.php');
    }
    \Synth\Managers\PromptManager\TurnPrompts::loadOnce();

    $entryId = filter_input(INPUT_GET, 'entry', FILTER_VALIDATE_INT);
    if (!$entryId || $entryId < 1) {
        throw new InvalidArgumentException('A valid diary entry is required.');
    }

    $db = \Synth\Bootstrap::db();
    $entry = \Synth\Core\DbManager\Dao\MemoryDao::current($db)->diaryEntry(intval($entryId));
    if (!is_array($entry) || empty($entry)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Diary entry not found.']);
        exit;
    }

    $content = trim(html_entity_decode(strip_tags(strval($entry['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($content === '') {
        throw new RuntimeException('This diary entry has no readable text.');
    }

    $people = array_values(array_filter(
        array_map('trim', explode('|', trim(strval($entry['people'] ?? ''), '|'))),
        static fn($value) => $value !== ''
    ));
    $author = strval($people[0] ?? '');
    if ($author === '') {
        throw new RuntimeException('The diary author could not be determined.');
    }

    $narratorManager = new \Synth\Core\DbManager\Settings\Narrator();
    $isNarrator = in_array($author, [\Synth\Core\DbManager\Settings\Narrator::CANONICAL_NAME, $narratorManager->getRoleplayName()], true);
    $npcManager = new \Synth\Core\DbManager\Characters\NpcMaster();
    $npcData = $isNarrator ? $narratorManager->getNarratorData() : $npcManager->getByName($author);
    if (!is_array($npcData) || empty($npcData)) {
        throw new RuntimeException("No SYNTH NPC profile was found for {$author}.");
    }

    $profileManager = new \Synth\Core\DbManager\Characters\CoreProfile();
    $profileId = intval($npcData['profile_id'] ?? 0);
    $profileData = $profileId > 0 ? $profileManager->getById($profileId) : null;
    if (!is_array($profileData) || empty($profileData)) {
        $profileData = $isNarrator ? $profileManager->getDefaultNarrator() : $profileManager->getDefaultNpc();
    }
    if (!is_array($profileData) || empty($profileData)) {
        throw new RuntimeException("No TTS profile is available for {$author}.");
    }

    $connectorId = intval($profileData['tts_connector_id'] ?? 0);
    $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
    $connectorData = $connectorId > 0 ? $ttsConnector->getById($connectorId) : null;
    $driver = $ttsConnector->normalizeDriverValue($connectorData['driver'] ?? 'none');
    if (!is_array($connectorData) || empty($connectorData) || $driver === 'none' || $driver === '') {
        throw new RuntimeException("TTS is not configured for {$author}'s profile.");
    }

    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $profileData);
    $profileManager->setOldGlobals($profileData);
    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $npcData);
    if ($isNarrator) {
        $narratorManager->loadCharacterIntoGlobals();
    } else {
        $npcManager->setOldGlobalsFromCurrentNpcData($npcData);
    }

    $voiceId = trim(strval($isNarrator
        ? (\Synth\Bootstrap::config('PATCH_OVERRIDE_VOICE') ?? '')
        : (\Synth\Bootstrap::config('TTS_NPC_RESOLVED_VOICE') ?? \Synth\Bootstrap::config('PATCH_OVERRIDE_VOICE') ?? '')));
    if ($voiceId === '') {
        throw new RuntimeException("No TTS voice could be resolved for {$author}.");
    }

    $connectorSignature = json_encode([
        'id' => $connectorId,
        'driver' => $driver,
        'url' => $connectorData['url'] ?? '',
        'metadata' => $connectorData['metadata'] ?? '{}',
        'api_key_id' => $connectorData['api_key_id'] ?? null,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $cacheSeed = 'synth-diary-audio|' . hash('sha256', implode('|', [
        strval($entryId),
        $content,
        $author,
        $voiceId,
        strval($connectorSignature),
    ]));
    $expectedFile = md5(trim($cacheSeed)) . '.wav';
    $soundCachePath = $enginePath . 'soundcache' . DIRECTORY_SEPARATOR . $expectedFile;
    $wasCached = is_file($soundCachePath) && filesize($soundCachePath) > 0;

    $lockPath = \Synth\Lib\RuntimeTemp::path('synth-diary-audio-' . md5($cacheSeed) . '.lock');
    $lockHandle = fopen($lockPath, 'c');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
        throw new RuntimeException('The diary audio generator is currently unavailable.');
    }

    try {
        $wasCached = is_file($soundCachePath) && filesize($soundCachePath) > 0;
        if (!$wasCached) {
            \Synth\Bootstrap::set('AVOID_TTS_CACHE', false);
            \Synth\Bootstrap::set('PATCH_DONT_STORE_SPEECH_ON_DB', true);
            \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', '');
            \Synth\Bootstrap::set('SCRIPTLINE_EXPRESSION', '');
            \Synth\Bootstrap::set('TTS_FFMPEG_FILTERS', \Synth\Bootstrap::config('TTS_FFMPEG_FILTERS') ?? []);
            \Synth\Bootstrap::set('FEATURES', \Synth\Bootstrap::config('FEATURES') ?? []);
            \Synth\Bootstrap::setAt('FEATURES', 'MISC', \Synth\Bootstrap::config('FEATURES')['MISC'] ?? []);
            \Synth\Bootstrap::setPath('FEATURES', ['MISC', 'TTS_RANDOM_PITCH'], false);

            $ttsOutput = callNpcTtsWithFallback($content, 'default', $cacheSeed);
            $generatedFile = basename(strval($ttsOutput));
            if ($generatedFile === '' || !is_file($enginePath . 'soundcache' . DIRECTORY_SEPARATOR . $generatedFile)) {
                throw new RuntimeException('The configured TTS service did not produce diary audio.');
            }
            $expectedFile = $generatedFile;
        }
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }

    $scriptPath = strval($_SERVER['SCRIPT_NAME'] ?? '');
    $uiPosition = strpos($scriptPath, '/ui/');
    $webRoot = $uiPosition !== false ? substr($scriptPath, 0, $uiPosition) : '';
    $host = trim(strval($_SERVER['HTTP_HOST'] ?? ''));
    $isHttps = !empty($_SERVER['HTTPS']) && strtolower(strval($_SERVER['HTTPS'])) !== 'off';
    $origin = $host !== '' ? (($isHttps ? 'https' : 'http') . '://' . $host) : '';
    $audioUrl = $origin . rtrim($webRoot, '/') . '/soundcache/' . rawurlencode($expectedFile);

    if (filter_input(INPUT_GET, 'raw', FILTER_VALIDATE_BOOLEAN)) {
        $audioPath = $enginePath . 'soundcache' . DIRECTORY_SEPARATOR . $expectedFile;
        if (!is_file($audioPath) || filesize($audioPath) < 1) {
            throw new RuntimeException('The generated diary audio file is unavailable.');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: audio/wav');
        header('Content-Length: ' . filesize($audioPath));
        header('Content-Disposition: inline; filename="' . basename($expectedFile) . '"');
        readfile($audioPath);
        exit;
    }

    echo json_encode([
        'success' => true,
        'audio_url' => $audioUrl,
        'author' => $author,
        'voice' => $voiceId,
        'connector' => strval($connectorData['label'] ?? $driver),
        'cached' => $wasCached,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if (class_exists('Logger')) {
        Logger::error('[DIARY AUDIO] ' . $e->getMessage());
    } else {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'DIARY AUDIO', $e->getMessage());
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
