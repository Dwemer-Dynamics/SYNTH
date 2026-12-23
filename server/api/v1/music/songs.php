<?php

/**
 * GET|POST /api/v1/music/songs
 *
 * - GET: paginated song library omitting audio bytes, with performers & playthroughs facets and Fallout 4 game_date.
 * - GET ?audio=<id>: streams full audio/wav bytes for seeking/download.
 * - POST {id, playthrough_id, action: favourite|unfavourite|delete, csrf_token?}: mutates one song row
 *   under LocalAccess + same-origin + X-Synth-Request + CSRF guard, unlinking the local WAV cache on delete.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Dao\SongDao;
use Synth\Core\Entities\System\MusicConnector;
use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\Music\SongPerformance;
use Synth\Managers\Music\SongRepertoire;

$enginePath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'management_request_guard.php';
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'RequestBody.php';

if (!headers_sent()) {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

$httpMethod = strtoupper((string) ($method ?? $_SERVER['REQUEST_METHOD'] ?? ''));
if (!in_array($httpMethod, ['GET', 'POST'], true)) {
    if (!headers_sent()) {
        header('Allow: GET, POST');
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    return;
}

if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
    || synthManagementRequestRefusal($_SERVER, 'browser', $httpMethod === 'POST') !== null) {
    http_response_code(403);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Request not allowed.']);
    return;
}

if ($httpMethod === 'POST') {
    if (!in_array((string) ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? ''), ['music-songs', 'edit-api'], true)) {
        http_response_code(403);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => 'Request not allowed.']);
        return;
    }
}

try {
    \Synth\Bootstrap::set('ENGINE_PATH', $enginePath);
    require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';
    synthRuntimeBootstrap($enginePath, [
        'rotate_logs' => false,
        'load_general_settings' => false,
        'load_stt_connector' => false,
        'load_tts_connector' => false,
        'load_player_name' => false,
        'seed_narrator' => false,
    ]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());

    $dao = SongDao::shared();

    if ($httpMethod === 'POST') {
        RequestBody::limit(1024);
        $raw = RequestBody::read();
        $input = is_string($raw) ? json_decode($raw, true, 4) : null;
        if (!is_array($input) || array_is_list($input)
            || array_diff_key($input, ['id' => true, 'playthrough_id' => true, 'action' => true, 'csrf_token' => true]) !== []
            || !is_int($input['id'] ?? null) || $input['id'] < 1
            || !is_string($input['playthrough_id'] ?? null) || trim($input['playthrough_id']) === ''
            || !is_string($input['action'] ?? null)
            || !in_array($input['action'], ['favourite', 'unfavourite', 'delete'], true)) {
            throw new InvalidArgumentException('Invalid song action payload.');
        }

        $csrfToken = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!synthManagementCsrfValid($csrfToken)) {
            http_response_code(403);
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['error' => 'The page expired. Reload it and try again.']);
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $id = $input['id'];
        $playthroughId = $input['playthrough_id'];
        $action = $input['action'];

        if ($action === 'delete') {
            $hash = $dao->deleteById($id, $playthroughId);
            $changed = $hash !== null;
            if ($hash !== null) {
                SongRepertoire::unlinkCached(SongPerformance::storageDir() . DIRECTORY_SEPARATOR . 'cache', $hash);
            }
        } else {
            $changed = $dao->setFavourite($id, $playthroughId, $action === 'favourite');
        }

        http_response_code($changed ? 200 : 404);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['changed' => $changed], JSON_THROW_ON_ERROR);
        return;
    }

    // Stream full bounded WAV audio for player seeking and download.
    if (isset($_GET['audio'])) {
        $id = filter_var($_GET['audio'], FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new InvalidArgumentException('Invalid song audio id.');
        }
        $wav = $dao->audioBytesById((int) $id);
        if ($wav === null) {
            http_response_code(404);
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['error' => 'Song not found.']);
            return;
        }
        http_response_code(200);
        if (!headers_sent()) {
            header('Content-Type: audio/wav');
            header('Content-Length: ' . strlen($wav));
        }
        echo $wav;
        return;
    }

    // Paginated library listing omitting audio bytes.
    $filters = [];
    foreach (['performer', 'playthrough_id', 'q'] as $key) {
        $val = $_GET[$key] ?? '';
        if (!is_string($val) || mb_strlen($val) > 300) {
            throw new InvalidArgumentException("Invalid {$key} filter.");
        }
        $filters[$key] = $val;
    }
    $filters['favourites'] = ($_GET['favourites'] ?? '') === '1';
    $offset = max(0, (int) ($_GET['offset'] ?? 0));

    $page = $dao->listPage($filters, $offset, 50);
    require_once $enginePath . 'managers' . DIRECTORY_SEPARATOR . 'ContextManager' . DIRECTORY_SEPARATOR . 'Native' . DIRECTORY_SEPARATOR . 'utils_game_timestamp.php';

    $items = [];
    foreach ($page['items'] as $row) {
        $driver = (string) $row['provider'];
        $gamets = $row['gamets'];
        $row['game_date'] = $gamets === null ? null : (function_exists('convert_gamets2fallout_long_date_no_time')
            ? convert_gamets2fallout_long_date_no_time((int) $gamets)
            : null);
        $row['driver'] = $driver;
        $row['provider'] = MusicConnector::SERVICES[$driver] ?? $driver;
        $items[] = $row;
    }

    http_response_code(200);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'items' => $items,
        'total' => $page['total'],
        'performers' => $dao->performers(),
        'playthroughs' => $dao->playthroughs(),
    ], JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException) {
    http_response_code(400);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Invalid request parameters.']);
} catch (Throwable) {
    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Song library unavailable.']);
}
