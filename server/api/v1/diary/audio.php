<?php

/**
 * Bounded on-demand diary audio endpoint (POST /api/v1/diary/audio).
 *
 * Enforces POST-only, same-origin + X-Synth-Request: diary-audio (or direct local game client with the same header),
 * 4096-byte body cap, Cache-Control: no-store, and returns audio/wav with X-Synth-More: 0|1 on success.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\Diary\DiaryAudio;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if ($method !== 'POST') {
        if (!headers_sent()) {
            header('Allow: POST');
        }
        synthApiRefuse(405, 'Use POST.', 'method_not_allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (
        ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'diary-audio'
        || (!LocalAccess::allowsNativePanel($_SERVER) && (
            synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        ))
    )) {
        synthApiRefuse(403, 'Open Diaries from SYNTH.', 'forbidden');
        return;
    }

    try {
        RequestBody::limit(4096);
        $raw = RequestBody::read();
        if (!is_string($raw) || strlen($raw) > 4096 || !str_starts_with(ltrim($raw), '{')) {
            throw new InvalidArgumentException();
        }
        $input = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_is_list($input)) {
            throw new InvalidArgumentException();
        }
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        [$wav, $more] = DiaryAudio::read($input);
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: audio/wav');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header('X-Synth-More: ' . ($more ? '1' : '0'));
        }
        echo $wav;
    } catch (InvalidArgumentException | JsonException) {
        synthApiRefuse(400, 'Invalid diary audio request.', 'invalid_input');
    } catch (DomainException $error) {
        $code = match ($error->getMessage()) {
            'busy', 'voice_busy' => 'voice_busy',
            'unknown_npc', 'unknown_connector', 'tts_not_configured', 'no_voice', 'connector_missing', 'connector_unusable', 'voice_not_spoken', 'voice_unavailable' => 'voice_unavailable',
            'provider_timeout', 'provider_failed', 'filter_failed', 'audio_failed' => 'audio_failed',
            'no_loaded_game', 'entry_unavailable' => $error->getMessage(),
            default => 'unavailable',
        };
        $map = [
            'entry_unavailable' => [404, 'This diary entry is no longer available. Refresh Diaries.'],
            'no_loaded_game' => [409, 'This game is no longer the one loaded. Reload the page.'],
            'voice_unavailable' => [422, 'This author’s voice is unavailable. Check the voice and TTS connector.'],
            'voice_busy' => [429, 'Another voice request is in progress. Try again shortly.'],
            'audio_failed' => [502, 'Could not generate diary audio. Check the speech service and try again.'],
            'unavailable' => [503, 'Diary audio is unavailable right now.'],
        ];
        [$status, $message] = $map[$code];
        synthApiRefuse($status, $message, $code);
    } catch (Throwable $error) {
        Logger::log(Logger::ERROR, 'DiaryAudio', 'Request failed: ' . $error::class);
        synthApiRefuse(503, 'Diary audio is unavailable right now.', 'unavailable');
    }
})((string) $method);
