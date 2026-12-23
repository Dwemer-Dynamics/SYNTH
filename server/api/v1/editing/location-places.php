<?php

declare(strict_types=1);

/**
 * Serves the Locations page's custom locations (managers/LocationManager/LocationPlaces): the places the player named in one
 * playthrough and those shared by every one ("shared": true). The playthrough id is percent-encoded in the path.
 *
 * - GET    edit/locations/places/{pt}         {"playthroughs", "loaded_playthrough_id", "playthrough_id", "places", "limit"}:
 *          every named place the playthrough sees, by name. "current" (or an unknown id) picks the loaded, else the newest,
 *          playthrough with actors; with none, only shared places are listed.
 * - POST   edit/locations/places/{pt}/here    body {"name", "radius"?, "description"?, "shared"?}: names the spot the player stands on.
 *          The server asks the running flat game bound to this playthrough where the player is (one actors.positions call,
 *          never stored). 201 {"place"}. 409 no_game (no game bound), no_position (no answer, or a worldspace the catalog
 *          does not know), interior, name_taken, limit (LocationPlace::MAX_PER_PLAYTHROUGH places) or shared_limit (MAX_SHARED).
 * - PATCH  edit/locations/places/{pt}/{id}    body {"name"?, "radius"?, "description"?, "shared"?, "expected_updated_at"}: 200
 *          {"place"}; "shared": true gives it to every playthrough, for good. 404 not_found, 409 stale (changed since it was
 *          read), name_taken, one_way ("shared": false) or shared_limit.
 * - DELETE edit/locations/places/{pt}/{id}    200 {"removed": true}; 404 not_found.
 *
 * A name is 1 to 80 characters without control characters, a radius 256 to 20000 game units (default 2048), a description at
 * most 1000 characters (null or "" clears it). Bad bodies answer 400 bad_body.
 *
 * Gates (the P09a edit API conventions): every request passes the dashboard's management guard (allowed host, same-origin);
 * POST, PATCH and DELETE also need LocalAccess::allows() and the header "X-Synth-Request: edit-api", and POST and PATCH an
 * application/json object body of at most 4 KiB, checked before the body is read. Answers are never cached and carry fixed
 * texts; a failure logs only its exception class. Nothing here calls a model.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\LocationPlace;
use Synth\Managers\LocationManager\LocationPlaces;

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
    $parts = array_map('rawurldecode', explode('/', (string) $route));
    $count = count($parts);
    $pt = $parts[3] ?? '';
    $tail = $count === 5 ? $parts[4] : null;
    $placeId = $tail !== null && preg_match('/\A[1-9][0-9]{0,17}\z/', $tail) === 1 ? (int) $tail : null;
    if (($count !== 4 && $tail !== 'here' && $placeId === null) || $count > 5
        || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $pt) !== 1) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $allowed = $count === 4 ? ['GET', 'HEAD'] : ($tail === 'here' ? ['POST'] : ['PATCH', 'DELETE']);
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
    if ($count === 5) {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        if ($method !== 'DELETE') {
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
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        if ($count === 4) {
            $playthroughs = AiQuest::playthroughs();
            $known = array_column($playthroughs, 'playthrough_id');
            $loaded = AiQuest::loadedPlaythroughId();
            $chosen = in_array($pt, $known, true) ? $pt : (in_array($loaded, $known, true) ? $loaded : ($known[0] ?? null));
            synthApiSend(200, ['ok' => true, 'playthroughs' => $playthroughs, 'loaded_playthrough_id' => $loaded,
                'playthrough_id' => $chosen, 'places' => LocationPlaces::all($chosen),
                'limit' => LocationPlace::MAX_PER_PLAYTHROUGH]);
            return;
        }
        if ($method === 'DELETE') {
            if (!LocationPlaces::delete($pt, $placeId)) {
                synthApiRefuse(404, 'That place was not found.', 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true, 'removed' => true]);
            return;
        }
        $outcome = $tail === 'here' ? LocationPlaces::here($pt, $body) : LocationPlaces::update($pt, $placeId, $body);
        if (is_string($outcome)) {
            synthApiRefuse(match ($outcome) {
                'bad_body' => 400,
                'not_found' => 404,
                default => 409,
            }, match ($outcome) {
                'bad_body' => 'Give a name of 1 to 80 characters, a radius of ' . (int) LocationPlaces::MIN_RADIUS . ' to '
                    . (int) LocationPlaces::MAX_RADIUS . ' units and a description of at most 1000 characters.',
                'not_found' => 'That place was not found.',
                'stale' => 'That place changed since it was read. Reload and try again.',
                'no_game' => 'No running game is connected for this playthrough. Load the game first.',
                'no_position' => 'The game did not say where the player is, or that map is not in the location catalog yet.',
                'interior' => 'The player is indoors. Places can only be named outdoors.',
                'name_taken' => 'Another custom location already has that name.',
                'one_way' => 'A shared custom location cannot be moved back into one save.',
                'shared_limit' => 'There are already ' . LocationPlace::MAX_SHARED . ' shared places. Delete one first.',
                'limit' => 'This playthrough already has ' . LocationPlace::MAX_PER_PLAYTHROUGH . ' places. Delete one first.',
                default => 'The place could not be saved.',
            }, $outcome);
            return;
        }
        synthApiSend($tail === 'here' ? 201 : 200, ['ok' => true, 'place' => $outcome]);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'named place request failed: ' . get_class($error));
        synthApiRefuse(500, 'The place request could not complete. A change may or may not have been stored.', 'edit_failed');
    }
})();
