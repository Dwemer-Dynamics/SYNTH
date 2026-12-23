<?php

declare(strict_types=1);

use Synth\Core\Entities\System\RuntimeSession;
use Synth\Managers\ConfigManager\ConfigManager;

// POST /api/v1/player/menu-voice: Voice My Dialogue Choices for the flat client (client/player_menu_voice.hpp).
// `synth.player_voice.menu_line.v1` (protocol/v2/schemas/player-menu-voice.schema.json). A probe answers
// `synth.player_voice.menu_line.result.v1` with `enabled` (and skip_goodbye) or `disabled`. A line is spoken with the
// player's voice (managers/TtsStudio/Native/player_tts.php, cache only) and answers 200 audio/wav, or the result JSON
// with `disabled`, `skipped` or `failed`. On means Speak My Lines (PLAYER_TTS), Voice My Dialogue Choices
// (PLAYER_MENU_VOICE) and a player Voice Service. 400 for a malformed document, 409 when the session or generation is not
// the active one, 503 when the database is unavailable.

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$synthMenuVoiceResult = 'synth.player_voice.menu_line.result.v1';

$synthMenuVoiceRaw = \Synth\Lib\RequestBody::read();
try {
    $synthMenuVoice = is_string($synthMenuVoiceRaw) ? json_decode($synthMenuVoiceRaw, true, 4, JSON_THROW_ON_ERROR) : null;
} catch (\JsonException) {
    $synthMenuVoice = null;
}
$synthMenuVoiceKind = is_array($synthMenuVoice) ? ($synthMenuVoice['kind'] ?? null) : null;
$synthMenuVoiceKeys = $synthMenuVoiceKind === 'line'
    ? ['schema', 'session_id', 'generation', 'kind', 'info_form_id', 'text', 'goodbye']
    : ['schema', 'session_id', 'generation', 'kind'];
if (!is_array($synthMenuVoice) || !in_array($synthMenuVoiceKind, ['probe', 'line'], true)
    || array_keys($synthMenuVoice) !== $synthMenuVoiceKeys
    || $synthMenuVoice['schema'] !== 'synth.player_voice.menu_line.v1'
    || !is_string($synthMenuVoice['session_id']) || $synthMenuVoice['session_id'] === '' || strlen($synthMenuVoice['session_id']) > 128
    || !is_int($synthMenuVoice['generation']) || $synthMenuVoice['generation'] < 1
    || ($synthMenuVoiceKind === 'line' && (!is_string($synthMenuVoice['info_form_id'])
        || preg_match('/\A[0-9A-F]{8}\z/', $synthMenuVoice['info_form_id']) !== 1 || $synthMenuVoice['info_form_id'] === '00000000'
        || !is_string($synthMenuVoice['text']) || $synthMenuVoice['text'] === '' || strlen($synthMenuVoice['text']) > 1000
        || preg_match('//u', $synthMenuVoice['text']) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $synthMenuVoice['text']) === 1
        || !is_bool($synthMenuVoice['goodbye'])))) {
    synthApiRefuse(400, 'A synth.player_voice.menu_line.v1 document is required', 'invalid_request');
    return;
}

try {
    $synthMenuVoiceEngine = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
    \Synth\Bootstrap::set('ENGINE_PATH', $synthMenuVoiceEngine);
    synthRuntimeBootstrap($synthMenuVoiceEngine, [
        'load_general_settings' => true,
        'load_stt_connector' => false,
        'load_tts_connector' => false,
        'load_player_name' => true,
        'load_narrator' => true,
        'run_db_updates' => false,
    ]);
    $synthMenuVoiceDb = \Synth\Bootstrap::db();
    if (!is_object($synthMenuVoiceDb)) throw new \LogicException('no database');
    \Synth\Core\DbManager\Database::boot($synthMenuVoiceDb);
    if (!RuntimeSession::isCurrentGeneration($synthMenuVoiceDb, $synthMenuVoice['session_id'], $synthMenuVoice['generation'])) {
        synthApiRefuse(409, 'The session or generation is not active', 'stale_session');
        return;
    }
    $synthMenuVoiceSettings = ConfigManager::shared()->effectiveMany(['PLAYER_TTS', 'PLAYER_MENU_VOICE', 'PLAYER_MENU_VOICE_SKIP_GOODBYE']);
    $synthMenuVoiceConnectorId = intval((new \Synth\Core\DbManager\Settings\Player())->get('tts_connector_id') ?? 0);
    $synthMenuVoiceConnector = $synthMenuVoiceConnectorId > 0
        ? (new \Synth\Core\DbManager\Connectors\TTSConnector())->getById($synthMenuVoiceConnectorId) : null;
    $synthMenuVoiceOn = $synthMenuVoiceSettings['PLAYER_TTS'] === true && $synthMenuVoiceSettings['PLAYER_MENU_VOICE'] === true
        && is_array($synthMenuVoiceConnector) && strtolower(trim(strval($synthMenuVoiceConnector['driver'] ?? 'none'))) !== 'none';
    $synthMenuVoiceSkip = $synthMenuVoiceSettings['PLAYER_MENU_VOICE_SKIP_GOODBYE'] !== false;
} catch (Throwable $error) {
    error_log('[player] menu voice unavailable: ' . get_class($error));
    synthApiRefuse(503, 'Service unavailable', 'unavailable');
    return;
}

if ($synthMenuVoiceKind === 'probe' || !$synthMenuVoiceOn) {
    synthApiSend(200, ['schema' => $synthMenuVoiceResult, 'outcome' => $synthMenuVoiceOn ? 'enabled' : 'disabled']
        + ($synthMenuVoiceOn ? ['skip_goodbye' => $synthMenuVoiceSkip] : []));
    return;
}
if ($synthMenuVoice['goodbye'] && $synthMenuVoiceSkip) {
    synthApiSend(200, ['schema' => $synthMenuVoiceResult, 'outcome' => 'skipped']);
    return;
}

// The line as written, through the same player voice as Preview: cache only, nothing is sent to the game's queue.
$synthMenuVoiceWav = '';
$synthMenuVoiceBuffers = ob_get_level();
ob_start();
try {
    require_once $synthMenuVoiceEngine . 'lib/legacy_logger.php';
    require_once $synthMenuVoiceEngine . 'managers/ServerStatus/Native/auditing.php';
    require_once $synthMenuVoiceEngine . 'managers/TtsStudio/Native/synth_tts.php';
    require_once $synthMenuVoiceEngine . 'drivers/llm/Native/model_dynmodel.php';
    require_once $synthMenuVoiceEngine . 'lib/data_functions.php';
    require_once $synthMenuVoiceEngine . 'lib/chat_helper_functions.php';
    \Synth\Managers\PromptManager\TurnPrompts::loadOnce();
    $synthMenuVoicePlayer = trim(strval(\Synth\Bootstrap::config('PLAYER_NAME') ?? 'Player')) ?: 'Player';
    \Synth\Bootstrap::set('gameRequest', ['player_menu_voice', strval(time()), strval(time()), $synthMenuVoicePlayer . ': ' . $synthMenuVoice['text']]);
    $gameRequest = &\Synth\Bootstrap::ref('gameRequest');
    \Synth\Bootstrap::set('PLAYER_TTS_WRITE_OUTPUT', false);
    \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', '');
    \Synth\Bootstrap::set('SCRIPTLINE_LISTENER_ATOMIC', '');
    \Synth\Bootstrap::set('DEBUG_DATA', []);
    \Synth\Bootstrap::set('TRACK', []);
    \Synth\Bootstrap::set('PATCH_DONT_STORE_SPEECH_ON_DB', true);
    require $synthMenuVoiceEngine . 'managers/TtsStudio/Native/player_tts.php';
    foreach ([\Synth\Bootstrap::config('TRACK')['FILES_GENERATED'][0] ?? '', \Synth\Bootstrap::config('PLAYER_TTS_LAST_CACHE_PATH') ?? ''] as $synthMenuVoiceFile) {
        $synthMenuVoiceFile = trim(strval($synthMenuVoiceFile));
        if ($synthMenuVoiceFile !== '' && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $synthMenuVoiceFile) && !str_starts_with($synthMenuVoiceFile, DIRECTORY_SEPARATOR)) {
            $synthMenuVoiceFile = $synthMenuVoiceEngine . ltrim($synthMenuVoiceFile, '\\/');
        }
        if ($synthMenuVoiceFile !== '' && is_file($synthMenuVoiceFile) && filesize($synthMenuVoiceFile) > 44 && filesize($synthMenuVoiceFile) <= 8 * 1024 * 1024) {
            $synthMenuVoiceWav = (string) file_get_contents($synthMenuVoiceFile);
            break;
        }
    }
} catch (Throwable $error) {
    error_log('[player] menu voice failed: ' . get_class($error));
    $synthMenuVoiceWav = '';
}
while (ob_get_level() > $synthMenuVoiceBuffers) ob_end_clean();

if (!str_starts_with($synthMenuVoiceWav, 'RIFF') || substr($synthMenuVoiceWav, 8, 4) !== 'WAVE') {
    synthApiSend(200, ['schema' => $synthMenuVoiceResult, 'outcome' => 'failed']);
    return;
}
http_response_code(200);
header('Content-Type: audio/wav');
header('Content-Length: ' . strlen($synthMenuVoiceWav));
echo $synthMenuVoiceWav;
