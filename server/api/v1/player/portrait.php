<?php

// Read or change the loaded playthrough's gallery selection without saving the Player form.
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\VisualContext;
use Synth\Lib\RequestBody;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (bool $write): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && (
        synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null
        || ($write && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'))
    )) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }
    $body = null;
    if ($write) {
        RequestBody::limit(1024);
        $raw = RequestBody::read();
        $body = is_string($raw) && strlen($raw) <= 1024 ? json_decode($raw, true, 3) : null;
        if (!is_array($body) || count($body) !== 2 || !array_key_exists('selected', $body)
            || !is_string($body['revision'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $body['revision'])
            || ($body['selected'] !== null && (!is_string($body['selected'])
                || !preg_match('/\A[1-9][0-9]{0,18}\z/', $body['selected'])))) {
            synthApiRefuse(400, 'Send a gallery selection and revision.', 'bad_selection');
            return;
        }
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $portrait = VisualContext::playerPortrait($body['revision'] ?? null, $body['selected'] ?? null);
    } catch (\DomainException) {
        synthApiRefuse(409, 'The load, portrait or gallery changed. Check the gallery again.', 'revision_conflict');
        return;
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'player', 'portrait failed: ' . get_class($error));
        synthApiRefuse(503, 'The player portrait is unavailable.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true, 'portrait' => $portrait]);
})($method === 'PATCH');
