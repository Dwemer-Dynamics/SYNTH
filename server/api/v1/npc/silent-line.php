<?php

declare(strict_types=1);

use Synth\Core\Entities\System\RuntimeSession;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\Conversation\SilentLineVoice;

// POST /api/v1/npc/silent-line: Voice Silent Game Lines for the flat client (client/silent_line_voice.hpp).
// `synth.npc_voice.silent_line.v1` (protocol/v2/schemas/npc-silent-line.schema.json) names the speaker and the words of one
// game line without a voice file. Answers 200 audio/wav in the NPC's own voice, or `synth.npc_voice.silent_line.result.v1`
// with `disabled`, `skipped` (no profile or no voice) or `failed`. 400 for a malformed document, 409 when the session or
// generation is not the active one, 503 when the database is unavailable.

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$synthSilentLineRaw = \Synth\Lib\RequestBody::read();
try {
    $synthSilentLine = is_string($synthSilentLineRaw) ? json_decode($synthSilentLineRaw, true, 4, JSON_THROW_ON_ERROR) : null;
} catch (\JsonException) {
    $synthSilentLine = null;
}
$synthSilentLineText = static fn(mixed $value, int $limit): bool => is_string($value) && $value !== '' && strlen($value) <= $limit
    && preg_match('//u', $value) === 1 && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
if (!is_array($synthSilentLine)
    || array_keys($synthSilentLine) !== ['schema', 'session_id', 'generation', 'form_id', 'origin_plugin', 'playthrough_id', 'text']
    || $synthSilentLine['schema'] !== 'synth.npc_voice.silent_line.v1'
    || !$synthSilentLineText($synthSilentLine['session_id'], 128)
    || !is_int($synthSilentLine['generation']) || $synthSilentLine['generation'] < 1
    || !is_string($synthSilentLine['form_id']) || preg_match('/\A0x[0-9A-F]{8}\z/', $synthSilentLine['form_id']) !== 1
    || !$synthSilentLineText($synthSilentLine['origin_plugin'], 255)
    || !$synthSilentLineText($synthSilentLine['playthrough_id'], 128)
    || !$synthSilentLineText($synthSilentLine['text'], 1000)) {
    synthApiRefuse(400, 'A synth.npc_voice.silent_line.v1 document is required', 'invalid_request');
    return;
}

// A line the game has stopped waiting for is still finished, so it is ready the next time it is said.
ignore_user_abort(true);
@set_time_limit(60);

try {
    $synthSilentLineEngine = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
    \Synth\Bootstrap::set('ENGINE_PATH', $synthSilentLineEngine);
    synthRuntimeBootstrap($synthSilentLineEngine, [
        'load_general_settings' => true,
        'load_stt_connector' => false,
        'load_tts_connector' => false,
        'load_player_name' => true,
        'load_narrator' => false,
        'run_db_updates' => false,
    ]);
    $synthSilentLineDb = \Synth\Bootstrap::db();
    if (!is_object($synthSilentLineDb)) throw new \LogicException('no database');
    \Synth\Core\DbManager\Database::boot($synthSilentLineDb);
    if (!RuntimeSession::isCurrentGeneration($synthSilentLineDb, $synthSilentLine['session_id'], $synthSilentLine['generation'])) {
        synthApiRefuse(409, 'The session or generation is not active', 'stale_session');
        return;
    }
    $synthSilentLineOn = ConfigManager::shared()->effectiveMany(['SILENT_LINES_VOICE'])['SILENT_LINES_VOICE'] === true;
} catch (Throwable $error) {
    error_log('[npc] silent line unavailable: ' . get_class($error));
    synthApiRefuse(503, 'Service unavailable', 'unavailable');
    return;
}

$synthSilentLineOutcome = 'disabled';
$synthSilentLineWav = '';
if ($synthSilentLineOn) {
    $synthSilentLineBuffers = ob_get_level();
    ob_start();
    try {
        require_once $synthSilentLineEngine . 'lib/legacy_logger.php';
        require_once $synthSilentLineEngine . 'managers/ServerStatus/Native/auditing.php';
        require_once $synthSilentLineEngine . 'managers/TtsStudio/Native/synth_tts.php';
        require_once $synthSilentLineEngine . 'managers/TtsStudio/Native/synth_tts_plan.php';
        require_once $synthSilentLineEngine . 'managers/TtsStudio/Native/speech_cache.php';
        require_once $synthSilentLineEngine . 'drivers/llm/Native/model_dynmodel.php';
        require_once $synthSilentLineEngine . 'lib/data_functions.php';
        require_once $synthSilentLineEngine . 'lib/chat_helper_functions.php';
        [$synthSilentLineOutcome, $synthSilentLinePath] = SilentLineVoice::speak($synthSilentLineDb, rtrim($synthSilentLineEngine, '/\\'),
            array_intersect_key($synthSilentLine, ['form_id' => 1, 'origin_plugin' => 1, 'playthrough_id' => 1]), $synthSilentLine['text']);
        if ($synthSilentLineOutcome === 'voiced' && filesize($synthSilentLinePath) <= 8 * 1024 * 1024) {
            $synthSilentLineWav = (string) file_get_contents($synthSilentLinePath);
        }
    } catch (Throwable $error) {
        error_log('[npc] silent line failed: ' . get_class($error));
        $synthSilentLineOutcome = 'failed';
    }
    while (ob_get_level() > $synthSilentLineBuffers) ob_end_clean();
}

if (!str_starts_with($synthSilentLineWav, 'RIFF') || substr($synthSilentLineWav, 8, 4) !== 'WAVE') {
    synthApiSend(200, ['schema' => 'synth.npc_voice.silent_line.result.v1',
        'outcome' => $synthSilentLineOutcome === 'voiced' ? 'failed' : $synthSilentLineOutcome]);
    return;
}
http_response_code(200);
header('Content-Type: audio/wav');
header('Content-Length: ' . strlen($synthSilentLineWav));
echo $synthSilentLineWav;
