<?php

/**
 * PATCH player/background: saves the Player page's background fields (player-scope settings); included by routes.php.
 *
 * The body is a JSON object of at least one of: appearance, bio, speech_style (strings of at most 20000 characters)
 * and bio_known_by_all, diary_enabled, auto_diary_enabled, auto_diary_wait_enabled (booleans). They are stored as
 * the legacy Player page stores them (true/false for bio_known_by_all, 1/0 for the diary switches), all in one
 * statement. The player name is the game's and is not writable here.
 * R13c added the player voice (strings, '' inherits): tts_connector_id (a connector id), tts_voice_override (at most 128
 * characters), and the ElevenLabs overrides tts_elevenlabs_model_id (64), _speed, _stability, _similarity_boost, _style
 * (numbers from 0 to 4), _use_speaker_boost ('true' or 'false') and _v3_audio_tags (2000).
 *
 * Gates: the edit API's write gate (LocalAccess, the management guard with origin evidence, and
 * "X-Synth-Request: edit-api"). Answers carry a fixed message; a failure logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/ConfigManager/ConfigManager.php';

use Synth\Managers\ConfigManager\ConfigManager;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && (
        !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
    )) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }
    \Synth\Lib\RequestBody::limit(262144);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    if (!is_array($body) || $body === []) {
        synthApiRefuse(400, 'The request body must be a JSON object of player fields.', 'bad_body');
        return;
    }

    $texts = ['appearance', 'bio', 'speech_style'];
    $flags = ['bio_known_by_all' => ['true', 'false'], 'diary_enabled' => ['1', '0'], 'auto_diary_enabled' => ['1', '0'],
        'auto_diary_wait_enabled' => ['1', '0']];
    $number = static fn (string $value): bool => is_numeric($value) && (float) $value >= 0 && (float) $value <= 4;
    $voice = [
        'tts_connector_id' => static fn (string $value): bool => preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1,
        'tts_voice_override' => static fn (string $value): bool => mb_strlen($value) <= 128,
        'tts_elevenlabs_model_id' => static fn (string $value): bool => preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $value) === 1,
        'tts_elevenlabs_speed' => $number,
        'tts_elevenlabs_stability' => $number,
        'tts_elevenlabs_similarity_boost' => $number,
        'tts_elevenlabs_style' => $number,
        'tts_elevenlabs_use_speaker_boost' => static fn (string $value): bool => in_array($value, ['true', 'false'], true),
        'tts_elevenlabs_v3_audio_tags' => static fn (string $value): bool => mb_strlen($value) <= 2000,
    ];
    $values = [];
    foreach ($body as $name => $value) {
        if (in_array($name, $texts, true) && is_string($value) && preg_match('//u', $value) === 1 && mb_strlen($value) <= 20000) {
            $values[$name] = $value;
        } elseif (isset($flags[$name]) && is_bool($value)) {
            $values[$name] = $flags[$name][$value ? 0 : 1];
        } elseif (isset($voice[$name]) && is_string($value) && preg_match('//u', $value) === 1
            && ($value === '' || $voice[$name]($value))) {
            $values[$name] = trim($value);
        } else {
            synthApiRefuse(400, 'Unknown or invalid player field: ' . (is_string($name) ? $name : '?'), 'bad_field');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        if (!ConfigManager::shared()->setMany('player', $values)) {
            throw new \RuntimeException('player settings were not stored');
        }
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'player', 'background save failed: ' . get_class($error));
        synthApiRefuse(503, 'The player background could not be saved right now.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true, 'saved' => array_keys($values)]);
})();
