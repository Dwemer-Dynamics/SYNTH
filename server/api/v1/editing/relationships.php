<?php

declare(strict_types=1);

/**
 * Serves the authored relationships of a playthrough (docs/AUTHORED-RELATIONSHIPS.md), in the shape of chevo's
 * /api/v1/edit/playthrough/{playthrough_id}/relationships routes. Characters are core_actor_identity ids of that playthrough;
 * the playthrough id is percent-encoded in the path (it may hold ':').
 *
 * - GET  edit/playthrough/{pt}/relationships                             the editor's pickers: the playthroughs with characters
 *        (newest first), the loaded one, and the non-player characters of {pt}, or of the loaded (else newest) playthrough
 *        when {pt} is not one of them ("current" asks for that). Answers the playthrough it chose as playthrough_id, the
 *        evaluation connector id (null when unset) and the relationship types.
 * - GET  edit/playthrough/{pt}/relationships/{source}?limit=50&offset=0   pages the source's stored rows: target, name,
 *        baseline, stance, lock, signals and revision. Private notes are not selected.
 * - GET  edit/playthrough/{pt}/relationships/{source}/{target}            reads how one character sees another, private
 *        notes included, with the source's automatic lock (core_relationship_actor_control). A pair with no row reads as the
 *        defaults at revision 0.
 * - PUT  edit/playthrough/{pt}/relationships/{source}/{target}            replaces it from the six fields and expected_revision,
 *        with optional signals. A stale expected_revision answers 409 stale_revision with the stored values.
 * - GET  edit/playthrough/{pt}/relationships/{source}/player-attitude     how the source currently sees the player: status
 *        applied, neutral or not_loaded.
 * - POST edit/playthrough/{pt}/relationships/{source}/build-preview       proposals from recent heard lines through the
 *        relationship connector. Body {"event_limit"?: 25..400, "direction"?: string}. Nothing is stored.
 *
 * Gates (the P09a edit API conventions): every request passes the dashboard's management guard (allowed host, same-origin);
 * PUT and POST also need LocalAccess::allows() (a web-server login, or a loopback peer naming this machine), the header
 * "X-Synth-Request: edit-api" and an application/json body, checked before the body is read. Answers are never cached,
 * carry fixed texts, and a failure logs only its exception class, because stored values can hold private notes.
 * There is no rate limit beyond the 1 MiB body cap (8 KiB for a preview); previews run one at a time.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Dao\RelationshipActorControlDao;
use Synth\Core\DbManager\Dao\RelationshipConfigDao;
use Synth\Managers\Relationships\AuthoredRelationshipEdit;
use Synth\Managers\Relationships\RelationshipBuildPreview;
use Synth\Managers\Relationships\RelationshipBuildRefused;
use Synth\Managers\Relationships\RelationshipPlayerAttitude;

if (!isset($route, $method)) {
    // Run on its own (not through api/index.php): there is nothing here.
    http_response_code(404);
    return;
}

if (!function_exists('synthRelationshipEditBody')) {
/** Reads a JSON object body of at most $limit bytes sent as application/json; answers the refusal itself and returns null. */
function synthRelationshipEditBody(int $limit): ?array
{
    $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
    if ($status !== null) {
        synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
            $status === 411 ? 'length_required' : 'too_large');
        return null;
    }
    $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($type !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
        return null;
    }
    \Synth\Lib\RequestBody::limit($limit);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    if (!is_array($body) || ($body !== [] && array_is_list($body)) || !str_starts_with(ltrim((string) $raw), '{')) {
        synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
        return null;
    }

    return $body;
}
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
    if ($count === 4 && $parts[3] === 'relationships' && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $pt) === 1) {
        if (!in_array($method, ['GET', 'HEAD'], true) || $_GET !== []) {
            header('Allow: GET, HEAD');
            synthApiRefuse($_GET !== [] ? 400 : 405, $_GET !== [] ? 'This route accepts no query parameters.' : 'Method not allowed',
                $_GET !== [] ? 'unknown_parameter' : 'method_not_allowed');
            return;
        }
        try {
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $dao = RelationshipConfigDao::current();
            $playthroughs = $dao->playthroughs();
            $loaded = $dao->loadedPlaythroughId();
            $known = array_column($playthroughs, 'playthrough_id');
            $chosen = in_array($pt, $known, true) ? $pt : (in_array($loaded, $known, true) ? $loaded : ($known[0] ?? null));
            synthApiSend(200, ['ok' => true, 'playthroughs' => $playthroughs, 'loaded_playthrough_id' => $loaded,
                'playthrough_id' => $chosen, 'characters' => $chosen === null ? [] : $dao->nonPlayerCharacters($chosen),
                'connector_id' => \Synth\Managers\Relationships\RelationshipSettings::connectorId(),
                'types' => class_exists(\RelationshipManager::class) ? \RelationshipManager::TYPES : []]);
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'relationship pickers read failed: ' . get_class($error));
            synthApiRefuse(500, 'The relationships could not be read.', 'internal');
        }
        return;
    }
    $id = static fn(string $text): ?int => preg_match('/\A[1-9][0-9]{0,9}\z/', $text) === 1 && (int) $text <= 2147483647 ? (int) $text : null;
    $source = $id($parts[4] ?? '');
    if ($count < 5 || $count > 6 || $parts[0] !== 'edit' || $parts[1] !== 'playthrough' || $parts[3] !== 'relationships'
        || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $pt) !== 1 || $source === null) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $leaf = $parts[5] ?? null;
    $target = $leaf === null ? null : $id($leaf);
    if ($leaf !== null && $target === null && !in_array($leaf, ['player-attitude', RelationshipBuildPreview::PATH], true)) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $allowed = match (true) {
        $leaf === RelationshipBuildPreview::PATH => ['POST'],
        $target !== null => ['GET', 'HEAD', 'PUT'],
        default => ['GET', 'HEAD'],
    };
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if ($leaf !== null && $_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }
    $body = [];
    if (in_array($method, ['PUT', 'POST'], true)) {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $body = synthRelationshipEditBody($method === 'POST' ? 8192 : 1048576);
        if ($body === null) {
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $dao = RelationshipConfigDao::current();

        if ($leaf === 'player-attitude') {
            $answer = RelationshipPlayerAttitude::current()->read($pt, $source);
            if ($answer['outcome'] === 'not_found') {
                synthApiSend(404, ['ok' => false, 'error' => 'The playthrough or source character was not found.', 'code' => 'not_found', 'exists' => $answer['exists']]);
                return;
            }
            synthApiSend(200, ['ok' => true, 'playthrough_id' => $pt, 'source_character_id' => $source] + $answer);
            return;
        }

        if ($leaf === RelationshipBuildPreview::PATH) {
            try {
                RelationshipBuildPreview::readRequest($body);
            } catch (\InvalidArgumentException $invalid) {
                synthApiRefuse(400, $invalid->getMessage(), 'invalid');
                return;
            }
            try {
                $answer = RelationshipBuildPreview::current()->preview($pt, $source, $body);
            } catch (RelationshipBuildRefused $refusal) {
                synthApiSend($refusal->reason === RelationshipBuildRefused::NOT_FOUND ? 404 : 409,
                    ['ok' => false, 'error' => $refusal->getMessage(), 'code' => $refusal->reason]);
                return;
            } catch (\Throwable $error) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'relationship build preview failed: ' . get_class($error));
                synthApiRefuse(502, 'The relationship preview could not be completed. Nothing was stored.', 'preview_failed');
                return;
            }
            synthApiSend(200, ['ok' => true] + $answer);
            return;
        }

        $characters = $dao->characters($pt, $target === null ? [$source] : [$source, $target]);
        if ($target === null) {
            if (!isset($characters[$source])) {
                synthApiRefuse(404, 'The source character was not found in this playthrough.', 'not_found');
                return;
            }
            $limit = $_GET['limit'] ?? '50';
            $offset = $_GET['offset'] ?? '0';
            if (array_diff(array_keys($_GET), ['limit', 'offset']) !== [] || !is_string($limit) || !is_string($offset)
                || preg_match('/\A[0-9]{1,4}\z/', $limit) !== 1 || preg_match('/\A[0-9]{1,6}\z/', $offset) !== 1
                || (int) $limit < 1 || (int) $limit > 200) {
                synthApiRefuse(400, 'limit is 1 to 200 and offset 0 or more; no other parameters.', 'invalid');
                return;
            }
            synthApiSend(200, ['ok' => true, 'playthrough_id' => $pt, 'source_character_id' => $source,
                'limit' => (int) $limit, 'offset' => (int) $offset] + $dao->listOutgoing($pt, $source, (int) $limit, (int) $offset));
            return;
        }

        if ($source === $target) {
            synthApiRefuse(400, 'A relationship needs two different characters.', 'invalid');
            return;
        }
        if (($characters[$source]['player'] ?? false) || ($characters[$target]['player'] ?? false)) {
            synthApiRefuse(400, 'The player has no authored relationship; read player-attitude instead.', 'player_pair');
            return;
        }
        $answer = static function (int $status, array $extra = []) use ($dao, $pt, $source, $target, $characters): void {
            $control = RelationshipActorControlDao::current()->control($source);
            synthApiSend($status, $extra + ['playthrough_id' => $pt, 'source_character_id' => $source, 'target_character_id' => $target,
                'source_name' => $characters[$source]['name'] ?? null, 'target_name' => $characters[$target]['name'] ?? null,
                'item' => $dao->readPair($pt, $source, $target),
                'automatic_lock' => ['locked' => in_array($control['locked'] ?? false, [true, 't', 1, '1'], true), 'revision' => (int) ($control['revision'] ?? 0)]]);
        };
        $stored = $dao->readPair($pt, $source, $target)['stored'];
        // A stored row stays readable and editable by its exact key even when a character is gone; a new one needs both.
        if (!$stored && (!isset($characters[$source]) || !isset($characters[$target]))) {
            synthApiRefuse(404, 'The playthrough, source or target character was not found.', 'not_found');
            return;
        }
        if ($method !== 'PUT') {
            $answer(200, ['ok' => true]);
            return;
        }
        try {
            $edit = AuthoredRelationshipEdit::body($body);
        } catch (\InvalidArgumentException $invalid) {
            synthApiRefuse(400, $invalid->getMessage(), 'invalid');
            return;
        }
        $result = $dao->replace($pt, $source, $target, $edit['fields'], $edit['signals'], $edit['expected_revision']);
        if ($result['outcome'] === RelationshipConfigDao::ACCEPTED) {
            $answer(200, ['ok' => true, 'outcome' => 'accepted', 'changed' => $result['changed']]);
            return;
        }
        $messages = [RelationshipConfigDao::STALE_REVISION => 'Another edit was saved first. Reload to see it; your draft was not stored.',
            RelationshipConfigDao::REVISION_EXHAUSTED => 'This relationship cannot take more revisions.',
            RelationshipConfigDao::BUSY => 'The relationship is being changed. Send the same edit again.'];
        $answer(409, ['ok' => false, 'outcome' => $result['outcome'], 'code' => $result['outcome'],
            'error' => $messages[$result['outcome']] ?? 'The edit was not stored.', 'retryable' => $result['outcome'] === RelationshipConfigDao::BUSY]);
    } catch (\Throwable $error) {
        // Stored values can hold private notes: only the class is logged, and the client gets a fixed text.
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'relationship edit failed: ' . get_class($error));
        synthApiRefuse(500, 'The relationship could not be read or saved. A save may or may not have been stored.', 'edit_failed');
    }
})();
