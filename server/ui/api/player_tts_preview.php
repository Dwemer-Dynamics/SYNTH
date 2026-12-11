<?php

require_once __DIR__ . '/../../lib/autoload.php';

ob_start();

$enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
\Synth\Bootstrap::set('ENGINE_PATH', $enginePath);

require_once($enginePath . "lib" . DIRECTORY_SEPARATOR . "runtime_bootstrap.php");
synthRuntimeBootstrap($enginePath, [
    'load_general_settings' => true,
    'load_stt_connector' => false,
    'load_tts_connector' => false,
    'load_player_name' => true,
    'load_narrator' => true,
]);

require_once($enginePath . "lib/legacy_logger.php");
require_once($enginePath . "managers/ServerStatus/Native/auditing.php");
require_once($enginePath . "managers/TtsStudio/Native/synth_tts.php");
require_once($enginePath . "drivers/llm/Native/model_dynmodel.php");
require_once($enginePath . "lib" . DIRECTORY_SEPARATOR . "data_functions.php");
require_once($enginePath . "lib" . DIRECTORY_SEPARATOR . "chat_helper_functions.php");
\Synth\Managers\PromptManager\TurnPrompts::loadOnce();

function synthPlayerTtsPreviewRespond(array $payload, int $statusCode = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $player = new \Synth\Core\DbManager\Settings\Player();
    $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
    $connectorId = intval($player->get('tts_connector_id') ?? 0);
    $connector = $connectorId > 0 ? $ttsConnector->getById($connectorId) : null;

    if (!$connector || strtolower(trim(strval($connector['driver'] ?? 'none'))) === 'none') {
        synthPlayerTtsPreviewRespond([
            'status' => 'error',
            'message' => 'Player TTS is disabled. Select and save a Player TTS connector first.',
        ], 400);
    }

    $testText = 'Patrolling the Commonwealth almost makes you wish for a Nuclear Winter.';
    $playerName = trim(strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? 'Player'));
    if ($playerName === '') {
        $playerName = 'Player';
    }

    \Synth\Bootstrap::set('gameRequest', [
        "player_tts_preview",
        strval(time()),
        strval(time()),
        $playerName . ": " . $testText,
    ]);
    $gameRequest = &\Synth\Bootstrap::ref('gameRequest');
    \Synth\Bootstrap::set('PLAYER_TTS_WRITE_OUTPUT', false);
    \Synth\Bootstrap::set('AVOID_TTS_CACHE', false);
    \Synth\Bootstrap::set('TTS_FFMPEG_FILTERS', []);
    \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', "");
    \Synth\Bootstrap::set('SCRIPTLINE_LISTENER_ATOMIC', "");
    \Synth\Bootstrap::set('SCRIPTLINE_EXPRESSION', "");
    \Synth\Bootstrap::set('SCRIPTLINE_ANIMATION', "");
    \Synth\Bootstrap::set('SYNTH_ANIMATIONS', false);
    \Synth\Bootstrap::set('DEBUG_DATA', []);
    \Synth\Bootstrap::set('TRACK', []);
    \Synth\Bootstrap::set('FEATURES', \Synth\Bootstrap::config("FEATURES") ?? []);
    \Synth\Bootstrap::setAt('FEATURES', "MISC", \Synth\Bootstrap::config("FEATURES")["MISC"] ?? []);
    \Synth\Bootstrap::setPath('FEATURES', ["MISC", "TTS_RANDOM_PITCH"], false);
    \Synth\Bootstrap::set('PATCH_DONT_STORE_SPEECH_ON_DB', true);

    require($enginePath . "processor" . DIRECTORY_SEPARATOR . "player_tts.php");

    $generated = trim(strval(\Synth\Bootstrap::config("TRACK")["FILES_GENERATED"][0] ?? ''));
    if ($generated === '' || !file_exists($generated)) {
        $cachePath = trim(strval(\Synth\Bootstrap::config("PLAYER_TTS_LAST_CACHE_PATH") ?? ''));
        if ($cachePath !== '' && file_exists($cachePath)) {
            $generated = $cachePath;
        }
    }
    if ($generated === '' || !file_exists($generated)) {
        synthPlayerTtsPreviewRespond([
            'status' => 'error',
            'message' => 'Player TTS did not produce a WAV file.',
        ], 500);
    }

    $scriptPath = $_SERVER['SCRIPT_NAME'] ?? '';
    $uiPos = strpos($scriptPath, '/ui/');
    $webRoot = $uiPos !== false ? substr($scriptPath, 0, $uiPos) : '';
    if ($webRoot === '/') {
        $webRoot = '';
    }
    $webRoot = rtrim($webRoot, '/');

    synthPlayerTtsPreviewRespond([
        'status' => 'success',
        'text' => $testText,
        'url' => $webRoot . '/soundcache/' . rawurlencode(basename($generated)) . '?ts=' . filemtime($generated),
    ]);
} catch (Throwable $e) {
    synthPlayerTtsPreviewRespond([
        'status' => 'error',
        'message' => $e->getMessage(),
    ], 500);
}

?>
