<?php

/**
 * GET and PATCH narrator/settings: the Narrator page's settings (managers/Narrator/NarratorSettings); included by routes.php.
 *
 * - GET    {"settings": {...}, "inline_modes": [...], "dynamic_fields": [...]}: every field, stored or default.
 * - PATCH  a JSON object of the fields to change -> {"settings": {...}} after the save; 400 with the reason when a field
 *          is unknown or invalid (nothing is written then).
 *
 * Gates: the management guard (allowed host, same-origin) for both; a PATCH also takes the edit API's write gate
 * (LocalAccess and "X-Synth-Request: edit-api"). Answers are never cached; a failure logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/ConfigManager/ConfigManager.php';

use Synth\Managers\Narrator\NarratorSettings;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $isWrite = $method === 'PATCH';
    if (PHP_SAPI !== 'cli' && (synthManagementRequestRefusal($_SERVER, 'browser', $isWrite) !== null || ($isWrite && (
        !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')))) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }
    $body = [];
    if ($isWrite) {
        \Synth\Lib\RequestBody::limit(262144);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        if (!is_array($body) || $body === []) {
            synthApiRefuse(400, 'The request body must be a JSON object of narrator settings.', 'bad_body');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $settings = $isWrite ? NarratorSettings::save($body) : NarratorSettings::read();
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
        return;
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'narrator', 'settings ' . strtolower($method) . ' failed: ' . get_class($error));
        synthApiRefuse(500, 'The narrator settings could not be ' . ($isWrite ? 'saved' : 'read') . '.', 'internal');
        return;
    }
    synthApiSend(200, ['ok' => true, 'settings' => $settings, 'inline_modes' => NarratorSettings::INLINE_MODES,
        'dynamic_fields' => NarratorSettings::DYNAMIC_FIELDS]);
})((string) $method);
