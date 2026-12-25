<?php

declare(strict_types=1);

/**
 * Serves the Background Life page (managers/BglManager): the roster of one playthrough and the player's own enrolment.
 * The playthrough id is percent-encoded in the path; "current" asks for the loaded (else newest) playthrough with actors.
 *
 * - GET  edit/bgl/{pt}          the playthroughs, the loaded one, the chosen one's roster (BglRoster::overview, removed
 *        NPCs included, each enrolled NPC with its newest thoughts, diary entries, letters and meetings), the NPCs that may be
 *        enrolled by hand and the settings that shape the roster and its inner life, drive mode and economy.
 * - GET  edit/bgl/{pt}/map      the map page (BglMap): the same playthroughs, the enrolled roster (BglRoster::overview), the
 *        maps, the catalog's places on them and a marker per NPC and story trip.
 * - GET  edit/bgl/{pt}/history  the newest 100 visible entries, optionally narrowed to ?npc=0x........ before limiting.
 * - GET  edit/bgl/{pt}/player   where the player is (BglMap::player): asked of the running flat game, else the newest
 *        context's place. The page asks again every half minute while it is shown.
 * - GET  edit/bgl/map-image/{id}  the user's own picture of a map (data/bgl-maps, resources/bgl-maps/README.md); 404 without one.
 * - POST edit/bgl/{pt}/enroll   body {"identity_id": N}: puts that NPC of the playthrough on the roster (also one the
 *        player removed). 409 roster_full when the roster holds BGL_ROSTER_MAX NPCs.
 * - POST edit/bgl/{pt}/remove   body {"form_id": "0x........", "plugin": "Example.esm"}: takes the NPC off the roster; automatic enrolment never
 *        adds it back.
 * - POST edit/bgl/{pt}/letter   body {"form_id": "0x........", "body": "..."}: the player's letter to an enrolled NPC
 *        (BglLetters::write, 1 to 2000 characters); answers its letter_id, travel_hours and fee (the courier's caps, asked for in
 *        the game before the letter leaves; 0 is free). 409 letter_pending while the NPC has not read the last one, daily_limit
 *        (BGL_LETTERS_PER_DAY), not_on_roster, no_game_time or disabled (Background Life off).
 * - POST edit/bgl/{pt}/rules    body {"form_id": "0x........", "drive": "...", "job": "...", "merchant": "..."}: the NPC's drive
 *        mode, job and shop (BglDrive::setRule; the words are the GET's settings.choices). 409 not_on_roster, 400 bad_rule.
 * - POST edit/bgl/{pt}/run      body {"form_id": "0x........"}: Run now (BglInnerLife::requestRun). The next bgl-life pass runs
 *        that enrolled NPC first, whatever the slot and the player's presence, within the hourly budget. 202 {queued, created};
 *        a second request while one waits answers it with created false. 409 no_playthrough, not_on_roster, no_game_time or
 *        life_disabled (Background Life or its inner life off). The GET lists the waiting ones as run_pending.
 * - POST edit/bgl/{pt}/refresh  body {}: Refresh Positions. Asks the running flat game bound to the channel for that
 *        playthrough where its roster NPCs are now (BglTracker::read: one actors.positions call for at most 20 NPCs, oldest
 *        read first) and stores the answer. 200 {asked, stored}; 409 game_unavailable when no such game answers, stale when a
 *        save or load happened during the read.
 *
 * Gates (the P09a edit API conventions): every request passes the dashboard's management guard (allowed host,
 * same-origin); POST also needs LocalAccess::allows(), the header "X-Synth-Request: edit-api" and an application/json
 * object body of at most 1 KiB (16 KiB for a letter), checked before the body is read. Answers are never cached and carry fixed texts; a failure
 * logs only its exception class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglLife;
use Synth\Core\Entities\System\BglPosition;
use Synth\Managers\BglManager\BglConversation;
use Synth\Managers\BglManager\BglDrive;
use Synth\Managers\BglManager\BglEconomy;
use Synth\Managers\BglManager\BglEncounters;
use Synth\Managers\BglManager\BglInception;
use Synth\Managers\BglManager\BglInnerLife;
use Synth\Managers\BglManager\BglJournal;
use Synth\Managers\BglManager\BglLetters;
use Synth\Managers\BglManager\BglMap;
use Synth\Managers\BglManager\BglRoster;
use Synth\Managers\BglManager\BglScheduledTrips;
use Synth\Managers\BglManager\BglTracker;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcBridge;
use Synth\Managers\GameRpc\RpcLoopback;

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
    $pt = $parts[2] ?? '';
    $image = $count === 4 && $pt === 'map-image' ? $parts[3] : null;
    $view = $image === null && $count === 4 && in_array($parts[3], ['map', 'player', 'history', 'trips'], true) ? $parts[3] : null;
    $read = $count === 3 || $view !== null || $image !== null;
    $operation = $image === null && $view === null && $count === 4 && in_array($parts[3], ['enroll', 'remove', 'letter', 'rules', 'run', 'refresh', 'inception', 'drive'], true)
        ? $parts[3] : null;
    if ((!$read && $operation === null) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $pt) !== 1
        || ($image !== null && preg_match(BglMap::ID, $image) !== 1)) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $allowed = $read ? ['GET', 'HEAD'] : ['POST'];
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    $npc = $_GET['npc'] ?? null;
    if ($view === 'history') {
        if (array_diff_key($_GET, ['npc' => true]) !== [] || ($npc !== null
            && (!is_string($npc) || preg_match('/\A0x[0-9A-F]{8}\z/', $npc) !== 1))) {
            synthApiRefuse(400, 'Invalid history filter.', 'bad_filter');
            return;
        }
    } elseif ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }
    $body = [];
    if (!$read) {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $limit = match ($operation) {
            'letter' => 16384,
            'inception' => 4096,
            default => 1024,
        };
        $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
        if ($status !== null) {
            synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
                $status === 411 ? 'length_required' : 'too_large');
            return;
        }
        if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
            synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
            return;
        }
        \Synth\Lib\RequestBody::limit($limit);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        $formId = is_array($body) && is_string($body['form_id'] ?? null) && preg_match('/\A0x[0-9A-F]{8}\z/', $body['form_id']) === 1;
        $valid = is_array($body) && match ($operation) {
            'enroll' => count($body) === 1 && is_int($body['identity_id'] ?? null) && $body['identity_id'] >= 1,
            'remove' => count($body) === 2 && $formId && is_string($body['plugin'] ?? null)
                && preg_match('/\A[^\x00]{5,255}\z/u', $body['plugin']) === 1,
            'letter' => count($body) === 2 && $formId && is_string($body['body'] ?? null),
            'rules' => count($body) === 4 && $formId && is_string($body['drive'] ?? null) && is_string($body['job'] ?? null)
                && is_string($body['merchant'] ?? null),
            'run' => count($body) === 1 && $formId,
            'refresh' => $body === [],
            'inception' => count($body) === 2 && $formId && is_string($body['thought'] ?? null),
            'drive' => count($body) === 2 && $formId && in_array($body['operation'] ?? null, ['resend', 'release'], true),
        };
        if (!$valid) {
            synthApiRefuse(400, match ($operation) {
                'enroll' => 'The body must be {"identity_id": N}.',
                'remove' => 'The body must be {"form_id": "0x........", "plugin": "Example.esm"}.',
                'letter' => 'The body must be {"form_id": "0x........", "body": "..."}.',
                'rules' => 'The body must be {"form_id": "0x........", "drive": "...", "job": "...", "merchant": "..."}.',
                'run' => 'The body must be {"form_id": "0x........"}.',
                'refresh' => 'The body must be {}.',
                'inception' => 'The body must be {"form_id": "0x........", "thought": "..."}.',
                'drive' => 'The body must be {"form_id": "0x........", "operation": "resend"|"release"}.',
            }, 'bad_body');
            return;
        }
    }

    if ($image !== null) {
        $file = BglMap::imageFile($image);
        if ($file === null) {
            synthApiRefuse(404, 'That map has no picture.', 'not_found');
            return;
        }
        header('Content-Type: ' . $file['type']);
        header('Content-Length: ' . filesize($file['path']));
        if ($method === 'GET') {
            readfile($file['path']);
        }
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $playthroughs = AiQuest::playthroughs();
        $known = array_column($playthroughs, 'playthrough_id');
        if ($view === 'player') {
            synthApiSend(200, ['ok' => true, 'player' => in_array($pt, $known, true) ? BglMap::player($pt) : null]);
            return;
        }
        if ($read) {
            $loaded = AiQuest::loadedPlaythroughId();
            $chosen = in_array($pt, $known, true) ? $pt : (in_array($loaded, $known, true) ? $loaded : ($known[0] ?? null));
            if ($view === 'history') {
                if ($pt !== 'current' && !in_array($pt, $known, true)) {
                    synthApiRefuse(404, 'The playthrough was not found.', 'unknown_playthrough');
                    return;
                }
                $history = $chosen === null ? ['roster' => [], 'entries' => []] : BglJournal::view($chosen, $npc);
                if ($history === null) {
                    synthApiRefuse(404, 'NPC is not on this roster.', 'unknown_npc');
                    return;
                }
                synthApiSend(200, ['ok' => true, 'playthroughs' => $playthroughs,
                    'loaded_playthrough_id' => $loaded, 'playthrough_id' => $chosen] + $history);
                return;
            }
            if ($view === 'trips') {
                $roster = $chosen === null ? null : BglRoster::overview($chosen, false, false);
                $mapView = $roster === null ? null : BglMap::view($chosen, $roster);
                synthApiSend(200, [
                    'ok' => true,
                    'playthrough_id' => $chosen,
                    'as_of' => $mapView['trips_as_of'] ?? null,
                    'trips' => $mapView['trips'] ?? [],
                ]);
                return;
            }
            if ($view === 'map') {
                $roster = $chosen === null ? null : BglRoster::overview($chosen, false);
                synthApiSend(200, ['ok' => true, 'playthroughs' => $playthroughs, 'loaded_playthrough_id' => $loaded,
                    'playthrough_id' => $chosen, 'enabled' => BglRoster::enabled()]
                    + ($roster === null ? [] : ['roster' => $roster] + BglMap::view($chosen, $roster)));
                return;
            }
            $settings = ['enabled' => BglRoster::enabled(), 'auto_enroll' => BglRoster::autoEnrollEnabled(),
                'min_lines' => BglRoster::minLines(), 'track_minutes' => intdiv(BglRoster::trackSeconds(), 60),
                'life' => BglInnerLife::enabled(), 'letters' => BglInnerLife::lettersEnabled(), 'life_hours' => BglInnerLife::periodHours(),
                'letter_hours' => BglLetters::travelHours(), 'letter_max' => BglLetters::MAX_PLAYER_LETTER,
                'encounters' => BglEncounters::enabled(), 'conversations' => BglConversation::enabled(),
                'drive' => BglDrive::enabled(), 'economy' => BglEconomy::enabled(), 'choices' => BglDrive::choices()];
            synthApiSend(200, ['ok' => true, 'playthroughs' => $playthroughs, 'loaded_playthrough_id' => $loaded,
                'playthrough_id' => $chosen, 'settings' => $settings] + ($chosen === null ? [] : [
                    'roster' => BglRoster::overview($chosen, true),
                    'pickable' => BglEnrollment::pickable(null, $chosen, 500),
                    'run_pending' => BglLife::waitingRunRequests(null, $chosen),
                ]));
            return;
        }
        if (!in_array($pt, $known, true)) {
            if ($operation === 'inception') {
            $outcome = BglInception::plant($pt, $body['form_id'], $body['thought']);
            if (is_string($outcome)) {
                synthApiRefuse($outcome === 'bad_thought' ? 400 : 409, match ($outcome) {
                    'bad_thought' => 'A thought must be 1 to ' . BglInception::MAX_LENGTH . ' characters.',
                    'not_on_roster' => 'That NPC is not on the roster.',
                    'no_game_time' => 'The playthrough has no game time yet. Play a little first.',
                    default => 'Background Life inner life is off (Settings › World & Lore).',
                }, $outcome);
                return;
            }
            synthApiSend(202, ['ok' => true, 'thought' => $outcome['thought'], 'queued' => $outcome['request_id'], 'created' => $outcome['created']]);
            return;
        }
        if ($operation === 'drive') {
            $outcome = BglDrive::command($pt, $body['form_id'], $body['operation']);
            if (is_string($outcome)) {
                synthApiRefuse($outcome === 'bad_operation' ? 400 : 409, match ($outcome) {
                    'not_on_roster' => 'That NPC is not on the roster.',
                    'no_game_time' => 'The playthrough has no game time yet. Play a little first.',
                    'not_driven' => 'This NPC has no active travel or stay to resend or release.',
                    default => 'The drive command could not run.',
                }, $outcome);
                return;
            }
            synthApiSend(200, ['ok' => true] + $outcome);
            return;
        }
        if ($operation === 'run') {
                synthApiRefuse(409, 'The playthrough was not found.', 'no_playthrough');
                return;
            }
            synthApiRefuse(404, 'The playthrough was not found.', 'unknown_playthrough');
            return;
        }
        if ($operation === 'inception') {
            $outcome = BglInception::plant($pt, $body['form_id'], $body['thought']);
            if (is_string($outcome)) {
                synthApiRefuse($outcome === 'bad_thought' ? 400 : 409, match ($outcome) {
                    'bad_thought' => 'A thought must be 1 to ' . BglInception::MAX_LENGTH . ' characters.',
                    'not_on_roster' => 'That NPC is not on the roster.',
                    'no_game_time' => 'The playthrough has no game time yet. Play a little first.',
                    default => 'Background Life inner life is off (Settings › World & Lore).',
                }, $outcome);
                return;
            }
            synthApiSend(202, ['ok' => true, 'thought' => $outcome['thought'], 'queued' => $outcome['request_id'], 'created' => $outcome['created']]);
            return;
        }
        if ($operation === 'drive') {
            $outcome = BglDrive::command($pt, $body['form_id'], $body['operation']);
            if (is_string($outcome)) {
                synthApiRefuse($outcome === 'bad_operation' ? 400 : 409, match ($outcome) {
                    'not_on_roster' => 'That NPC is not on the roster.',
                    'no_game_time' => 'The playthrough has no game time yet. Play a little first.',
                    'not_driven' => 'This NPC has no active travel or stay to resend or release.',
                    default => 'The drive command could not run.',
                }, $outcome);
                return;
            }
            synthApiSend(200, ['ok' => true] + $outcome);
            return;
        }
        if ($operation === 'run') {
            $outcome = BglInnerLife::requestRun($pt, $body['form_id']);
            if (is_string($outcome)) {
                synthApiRefuse(409, match ($outcome) {
                    'not_on_roster' => 'That NPC is not on the roster.',
                    'no_game_time' => 'The playthrough has no game time yet. Play a little first.',
                    default => 'Background Life inner life is off (Settings › World rules › Background Life).',
                }, $outcome);
                return;
            }
            synthApiSend(202, ['ok' => true, 'queued' => $outcome['request_id'], 'created' => $outcome['created']]);
            return;
        }
        if ($operation === 'refresh') {
            // The game bound to the channel for this playthrough, found as BglTracker::livePlayer finds it.
            $session = null;
            foreach (array_slice(RpcLoopback::boundSessions(), 0, RpcBridge::MAX_SESSIONS) as $bound) {
                if (BglEnrollment::playthroughOfSession(null, $bound) === $pt) {
                    $session = $bound;
                    break;
                }
            }
            $client = $session === null ? null : new NotifyGameRpcClient($session);
            $guard = $session === null ? null : BglPosition::trackGuard(null, $session, $pt);
            if ($client === null || $guard === null || !BglTracker::supported($client)) {
                synthApiRefuse(409, 'The game is not answering. Load the save and try again.', 'game_unavailable');
                return;
            }
            $due = BglEnrollment::due(null, $pt, 0, GameRpcMethods::MAX_POSITION_ACTORS);
            try {
                $stored = BglTracker::read($client, $session, $pt, $due, $guard);
            } catch (\DomainException) {
                synthApiRefuse(409, 'A save or load happened during the read. Refresh again.', 'stale');
                return;
            } catch (GameRpcException) {
                synthApiRefuse(409, 'The game is not answering. Load the save and try again.', 'game_unavailable');
                return;
            }
            synthApiSend(200, ['ok' => true, 'asked' => count($due), 'stored' => $stored]);
            return;
        }
        if ($operation === 'enroll') {
            $outcome = BglRoster::enrollByHand($pt, $body['identity_id']);
            if ($outcome !== 'enrolled') {
                synthApiRefuse($outcome === 'full' ? 409 : 404, $outcome === 'full'
                    ? 'The roster is full. Remove an NPC or raise Background Life: Roster Size.' : 'That NPC is not in this playthrough.',
                    $outcome === 'full' ? 'roster_full' : 'unknown_npc');
                return;
            }
            synthApiSend(200, ['ok' => true, 'outcome' => $outcome]);
            return;
        }
        if ($operation === 'rules') {
            $outcome = BglDrive::setRule($pt, $body['form_id'], $body['drive'], $body['job'], $body['merchant']);
            if ($outcome !== 'set') {
                synthApiRefuse($outcome === 'bad_rule' ? 400 : 409, $outcome === 'bad_rule'
                    ? 'Choose a drive, job and shop from the lists.' : 'That NPC is not on the roster.', $outcome);
                return;
            }
            synthApiSend(200, ['ok' => true, 'outcome' => $outcome]);
            return;
        }
        if ($operation === 'letter') {
            $outcome = BglLetters::write($pt, $body['form_id'], $body['body']);
            if (is_string($outcome)) {
                synthApiRefuse($outcome === 'bad_body' ? 400 : 409, match ($outcome) {
                    'bad_body' => 'A letter is 1 to ' . BglLetters::MAX_PLAYER_LETTER . ' characters.',
                    'letter_pending' => 'That NPC has not read your last letter yet.',
                    'daily_limit' => 'You have sent all the letters allowed for this game day.',
                    'not_on_roster' => 'That NPC is not on the roster.',
                    'no_game_time' => 'The playthrough has no game time yet. Play a little first.',
                    default => 'Background Life is off.',
                }, $outcome);
                return;
            }
            synthApiSend(200, ['ok' => true] + $outcome);
            return;
        }
        synthApiSend(200, ['ok' => true, 'removed' => BglRoster::remove($pt, $body['form_id'], $body['plugin'])]);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'background life roster request failed: ' . get_class($error));
        synthApiRefuse(500, 'The Background Life request could not complete. A change may or may not have been stored.', 'edit_failed');
    }
})();
