<?php

declare(strict_types=1);

/**
 * Serves the Locations page's game location overrides (core_location_override, managers/LocationManager/README.md "Game
 * location overrides"): the shown name, description and Hidden flag the player sets for one catalog location. The catalog row
 * itself is never changed, and a catalog re-sync never touches the override.
 *
 * - GET   edit/locations/overrides/{location_id}  {"override": {location_id, game_name, shown_name, description, hidden,
 *         revision, updated_at}}; revision 0 and no values when the location has no override. 404 not_found.
 * - PATCH edit/locations/overrides/{location_id}  body exactly {"expected_revision", "shown_name", "description", "hidden"}:
 *         200 {"override"}; 400 bad_body, 404 not_found, 409 stale (changed since it was read). "Use game values" sends
 *         {"shown_name": null, "description": null, "hidden": false}; the row is kept, so the revision only grows.
 *
 * A shown name is 1 to 80 characters without control characters (null or "" for the game's own; a name equal to the game's is
 * stored as none), a description at most 1000 characters (line breaks kept, null or "" for none).
 *
 * Gates (the P09a edit API conventions, as location-places.php): every request passes the dashboard's management guard
 * (allowed host, same-origin); PATCH also needs LocalAccess::allows(), the header "X-Synth-Request: edit-api" and an
 * application/json object body of at most 4 KiB, checked before the body is read. Answers are never cached and carry fixed
 * texts; a failure logs only its exception class. Nothing here calls a model.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\LocationOverride;

if (!isset($route, $method)) {
    // Run on its own (not through api/index.php): there is nothing here.
    http_response_code(404);
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $parts = explode('/', (string) $route);
    $id = $parts[3] ?? '';
    if (count($parts) !== 4 || preg_match('/\A[1-9][0-9]{0,17}\z/', $id) !== 1) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $locationId = (int) $id;
    $allowed = ['GET', 'HEAD', 'PATCH'];
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }
    $body = [];
    if ($method === 'PATCH') {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, 4096);
        if ($status !== null) {
            synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
                $status === 411 ? 'length_required' : 'too_large');
            return;
        }
        if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
            synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
            return;
        }
        \Synth\Lib\RequestBody::limit(4096);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        if (!is_array($body) || array_is_list($body)) {
            synthApiRefuse(400, 'The body must be a JSON object.', 'bad_body');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $outcome = $method === 'PATCH' ? LocationOverride::save(null, $locationId, $body) : (LocationOverride::find(null, $locationId) ?? 'not_found');
        if (is_string($outcome)) {
            synthApiRefuse(match ($outcome) {
                'bad_body' => 400,
                'not_found' => 404,
                default => 409,
            }, match ($outcome) {
                'bad_body' => 'Send expected_revision, shown_name (1 to ' . LocationOverride::NAME_CHARS . ' characters, or null), description'
                    . ' (at most ' . LocationOverride::DESCRIPTION_CHARS . ' characters, or null) and hidden (true or false).',
                'not_found' => 'That location is not in the catalog.',
                default => 'This location changed since it was read. Reload and try again.',
            }, $outcome);
            return;
        }
        synthApiSend(200, ['ok' => true, 'override' => $outcome]);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'location override request failed: ' . get_class($error));
        synthApiRefuse(500, 'The location override request could not complete. A change may or may not have been stored.', 'edit_failed');
    }
})();
