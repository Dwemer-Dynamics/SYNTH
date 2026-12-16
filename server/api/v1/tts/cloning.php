<?php

/**
 * TTS Studio's provider voice cloning (managers/TtsStudio/VoiceCloning, VoiceSampleUpload); included by routes.php.
 * <provider> is xtts, chatterbox, pockettts, omnivoice, cartesia or inworld.
 *
 * - GET  tts/cloning/<provider>?connector=<id>&language=<id>  no provider call: the provider's saved connectors, the one
 *        in use, the local samples, the tab's state (endpoint and language, or a cloud provider's configuration and
 *        cached clones) and the speaker list last read in this session (null when none).
 * - POST tts/cloning/<provider>/<action>  {csrf_token, connector_id?, voice?, language?, refresh?}; each calls the provider:
 *        check     the engine at the endpoint (PocketTTS mode, OmniVoice libraries) or Inworld's workspace voices;
 *        speakers  read the voice server's speaker list (kept in the session for the GET);
 *        sync      send one local sample (voice server upload, or a cloud clone found or created);
 *        resync    clone a cloud voice again from its sample, or upload a voice server's sample again;
 *        delete    remove the provider's copy (voice server) or the clone SYNTH made (cloud, requires expected_id); the sample stays;
 *        forget    forget one cloud voice's cached clone ID (voice) or all of them (no voice); no provider call.
 *        After sync, resync and delete a voice server's speaker list is read again unless refresh is false (batches).
 *        Answers {"ok", "message", ...}; a provider refusal is 502 with its message, a rate limit 429.
 * - POST tts/voice-samples/upload  multipart: csrf_token, replace (1 to overwrite), file[] (.wav or .zip); stores the
 *        samples in data/voices (no provider call) and answers {"ok", "stored", "replaced", "errors"}.
 *
 * Gates: the GET takes the management guard; every POST takes the edit API's write gate (LocalAccess, the management
 * guard with origin evidence, "X-Synth-Request: edit-api") and the dashboard session token.
 */
declare(strict_types=1);

use Synth\Managers\TtsStudio\VoiceCloning;
use Synth\Managers\TtsStudio\VoiceSampleStore;
use Synth\Managers\TtsStudio\VoiceSampleUpload;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $engine = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
    $upload = $route === 'tts/voice-samples/upload';
    $parts = explode('/', $route);
    $provider = $upload ? '' : ($parts[2] ?? '');
    $action = $upload ? 'upload' : ($parts[3] ?? '');
    if (!$upload && (!isset(VoiceCloning::PROVIDERS[$provider]) || count($parts) > 4
        || ($method === 'POST') !== in_array($action, ['check', 'speakers', 'sync', 'resync', 'delete', 'forget'], true))) {
        synthApiRefuse(404, 'Unknown voice cloning route.', 'unknown_route');
        return;
    }
    $write = $method === 'POST';
    if (PHP_SAPI !== 'cli' && ($write
        ? (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')
        : synthManagementRequestRefusal($_SERVER, 'browser') !== null)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    // The request: query options for the GET, the multipart form for an upload, a small JSON object otherwise.
    $body = [];
    if ($upload) {
        // PHP drops the whole form when it exceeds post_max_size, token included; say so instead of "page expired".
        if ($_POST === [] && $_FILES === []) {
            synthApiRefuse(413, 'The upload is larger than this server accepts. Send fewer or smaller files.', 'too_large');
            return;
        }
        $body = $_POST;
    } elseif ($write) {
        \Synth\Lib\RequestBody::limit(4096);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4) : null;
        if (!is_array($body) || array_diff(array_keys($body), ['csrf_token', 'connector_id', 'voice', 'language', 'refresh', 'expected_id'])) {
            synthApiRefuse(400, 'Send a JSON object with csrf_token and optional connector_id, voice, language and refresh.', 'bad_body');
            return;
        }
    } elseif (array_diff(array_keys($_GET), ['connector', 'language'])) {
        synthApiRefuse(400, 'This route takes connector and language only.', 'unknown_parameter');
        return;
    }
    if ($write) {
        if (!synthManagementCsrfValid($body['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null))) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
    } elseif (session_status() === PHP_SESSION_NONE && isset($_COOKIE[session_name()])) {
        session_start(['read_and_close' => true]);
    }
    $cached = is_array($_SESSION['synth_tts_studio_speakers'] ?? null) ? $_SESSION['synth_tts_studio_speakers'] : [];
    session_write_close();

    if ($upload) {
        $files = $_FILES['file'] ?? null;
        $list = [];
        if (is_array($files) && is_array($files['name'] ?? null)) {
            foreach ($files['name'] as $index => $name) {
                if (!is_string($name) || !is_string($files['tmp_name'][$index] ?? null)) {
                    continue;
                }
                $list[] = ['name' => (string) $name, 'tmp_name' => (string) ($files['tmp_name'][$index] ?? ''), 'error' => (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE)];
            }
        }
        if ($list === []) {
            synthApiRefuse(400, 'No file arrived. Choose .wav files or a .zip archive; a very large upload can exceed the server\'s upload limit.', 'bad_body');
            return;
        }
        $result = (new VoiceSampleUpload($engine . 'data' . DIRECTORY_SEPARATOR . 'voices' . DIRECTORY_SEPARATOR, ($body['replace'] ?? '') === '1'))->store($list);
        synthApiSend(200, ['ok' => true] + $result);
        return;
    }

    $connectorId = $write ? ($body['connector_id'] ?? null)
        : (isset($_GET['connector']) ? (is_string($_GET['connector']) && ctype_digit($_GET['connector']) ? (int) $_GET['connector'] : 0) : null);
    $voice = $body['voice'] ?? null;
    $language = VoiceCloning::cleanLanguage($write ? ($body['language'] ?? '') : ($_GET['language'] ?? ''));
    $cloud = VoiceCloning::PROVIDERS[$provider]['cloud'];
    if (($connectorId !== null && (!is_int($connectorId) || $connectorId < 1))
        || (isset($body['expected_id']) && (!is_string($body['expected_id']) || $action !== 'delete' || !$cloud))
        || ($voice !== null && !VoiceSampleStore::isValidId($voice))
        || (array_key_exists('refresh', $body) && !is_bool($body['refresh']))
        || (in_array($action, ['sync', 'resync', 'delete'], true) && $voice === null)
        || ($action === 'forget' && !$cloud) || ($action === 'speakers' && $cloud)) {
        synthApiRefuse(422, 'Check the connector, the voice id (letters, digits, "_", "-" and ".") and the action for this provider.', 'invalid_value');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded($engine, ['run_db_updates' => false]);
        $cloning = new VoiceCloning($engine);
        $connector = $cloning->connector($provider, $connectorId);
        if ($connector === null && !$write && $connectorId === null) {
            synthApiSend(200, ['ok' => true, 'connector_id' => null, 'local' => $cloning->localVoices(), 'state' => null, 'speakers' => null]);
            return;
        }
        if ($connector === null) {
            synthApiRefuse(404, 'No saved ' . VoiceCloning::PROVIDERS[$provider]['label'] . ' connector has that id.', 'no_connector');
            return;
        }
        $cacheKey = $provider . ':' . $connector['id'] . ':' . $language;
        // Keeps a voice server's speaker list for this session, so the tab shows it again without calling the server.
        $remember = static function (array $speakers) use ($cacheKey): void {
            if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
                session_start();
                $_SESSION['synth_tts_studio_speakers'] = array_slice([$cacheKey => $speakers] + (array) ($_SESSION['synth_tts_studio_speakers'] ?? []), 0, 24, true);
                session_write_close();
            }
        };

        if (!$write) {
            $state = $cloning->state($provider, $connector, $language);
            $key = $provider . ':' . $connector['id'] . ':' . ($state['language'] ?? '');
            synthApiSend(200, ['ok' => true, 'connector_id' => (int) $connector['id'], 'local' => $cloning->localVoices(), 'state' => $state,
                'speakers' => $cloud ? null : ($cached[$key] ?? ($cached[$cacheKey] ?? null))]);
            return;
        }

        @set_time_limit(180);
        $answer = match ($action) {
            'check' => ['ok' => true] + $cloning->check($provider, $connector),
            'speakers' => ['ok' => true, 'speakers' => $cloning->speakers($provider, $connector, $language)],
            'sync', 'resync' => $cloning->sync($provider, $connector, $voice, $language, $action === 'resync'),
            'delete' => $cloning->delete($provider, $connector, $voice, $language, $body['expected_id'] ?? ''),
            'forget' => ['ok' => true, 'message' => $cloning->forget($provider, $connector, $voice)],
        };
        if (!$cloud && $answer['ok'] && in_array($action, ['sync', 'resync', 'delete'], true) && ($body['refresh'] ?? true)) {
            $answer['speakers'] = $cloning->speakers($provider, $connector, $language);
        }
        if (isset($answer['speakers'])) {
            $remember($answer['speakers']);
        }
        if (!$answer['ok']) {
            synthApiSend(!empty($answer['rate_limited']) ? 429 : 502, ['ok' => false, 'code' => !empty($answer['rate_limited']) ? 'rate_limited' : 'provider_refused',
                'error' => $answer['message']]);
            return;
        }
    } catch (\Throwable $error) {
        if ($action === 'forget' && $error instanceof \RuntimeException && $error->getCode() === 409) {
            synthApiRefuse(409, 'Voice bindings are busy. Wait for speech and syncing to finish, then retry.', 'voice_busy');
            return;
        }
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'tts cloning', $provider . ' ' . $action . ' failed: ' . get_class($error));
        synthApiRefuse(503, 'The ' . ($write ? 'voice action' : 'voice list') . ' failed on the server. See the server log.', 'unavailable');
        return;
    }
    synthApiSend(200, $answer);
})($route, $method);
