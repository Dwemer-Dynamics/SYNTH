<?php

/**
 * The library pages' file tools (managers/LibraryManager/LibraryCsv, R13c); included by routes.php. {kind} is npcbio
 * (NPC Biographies), items (Descriptions) or worldknowledge (World Knowledge).
 *
 * - GET  library/{kind}/export.csv    your entries as CSV (the import's columns).
 * - GET  library/{kind}/example.csv   the example file.
 * - GET  library/{items|npcbio}/export.json   your entries as a JSON transfer file the import takes back; 400 when there are
 *                                     none, or more than one file may hold.
 * - GET  library/{items|npcbio}/removed       Recently Deleted: {rows: [...]}, newest first, long text cut.
 * - POST library/{items|npcbio}/restore       {csrf_token, key: [npc_name] or [plugin, baseid]}: puts one deleted entry back.
 * - POST library/{items|npcbio}/restore-all   {csrf_token}: puts every deleted entry back. A clash with a current entry of
 *                                     yours restores nothing (409).
 * - POST library/{items|npcbio}/import/review   multipart csrf_token, file, action=preview|apply and review_token on apply;
 *                                     a .csv file, or a .json file from export.json.
 * - POST library/worldknowledge/import          multipart csrf_token and file.
 * - POST library/{kind}/delete-all    {csrf_token, confirm}: deletes all your entries (biographies and descriptions move
 *                                     to Recently Deleted); confirm must be the typed words
 *                                     (DELETE ALL BIOGRAPHIES, DELETE ALL DESCRIPTIONS or DELETE ALL ARTICLES). Stock stays.
 * - POST library/worldknowledge/catalog-sync  {csrf_token}: reinstalls the shipped World Knowledge catalog; your articles stay.
 * - POST library/items/auto-delete    {csrf_token, plugin, baseid}: deletes one automatic item description (origin auto).
 *
 * Gates: the management guard (allowed host, same-origin) for every route; a POST also takes the edit API's write gate
 * (LocalAccess and "X-Synth-Request: edit-api") and the dashboard session token. Answers are never cached; a failure logs
 * only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\LibraryRemoved;
use Synth\Managers\LibraryManager\LibraryCsv;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $root = dirname(__DIR__, 3);
    [, $kind, $action] = array_pad(explode('/', $route, 3), 3, '');
    $words = ['npcbio' => 'DELETE ALL BIOGRAPHIES', 'items' => 'DELETE ALL DESCRIPTIONS', 'worldknowledge' => 'DELETE ALL ARTICLES'];
    $isWrite = $method === 'POST';
    $authored = $action === 'import/review' && $kind !== 'worldknowledge';
    $known = $isWrite
        ? ($kind === 'worldknowledge' ? ['import', 'delete-all', 'catalog-sync']
            : ['import/review', 'delete-all', 'restore', 'restore-all', ...($kind === 'items' ? ['auto-delete'] : [])])
        : ['export.csv', 'example.csv', ...($kind === 'worldknowledge' ? [] : ['export.json', 'removed'])];
    if (!isset($words[$kind]) || !in_array($action, $known, true)) {
        synthApiRefuse(404, 'Unknown library route.', 'unknown_route');
        return;
    }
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
    if ($authored || $action === 'import') {
        // PHP drops the whole form when it exceeds post_max_size, token included; say so instead of "page expired".
        if ($_POST === [] && $_FILES === []) {
            synthApiRefuse(413, 'The upload is larger than this server accepts. Send a smaller file.', 'too_large');
            return;
        }
        $body = $_POST;
    } elseif ($isWrite) {
        \Synth\Lib\RequestBody::limit(4096);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4) : null;
        $allowed = match ($action) {
            'delete-all' => ['csrf_token', 'confirm'],
            'auto-delete' => ['csrf_token', 'plugin', 'baseid'],
            'restore' => ['csrf_token', 'key'],
            default => ['csrf_token'],
        };
        $key = static fn (mixed $part): bool => is_string($part) && $part !== '' && strlen($part) <= 512
            && preg_match('/[\x00-\x1f\x7f]/', $part) !== 1;
        // A stored key may be odd (an old upload, or an item without a plugin); it only has to be text.
        $parts = $action === 'restore' ? $body['key'] ?? null : [];
        $badKey = $action === 'restore' && (!is_array($parts) || !array_is_list($parts) || count($parts) !== ($kind === 'items' ? 2 : 1)
            || array_filter($parts, static fn (mixed $part): bool => !is_string($part) || str_contains($part, "\0")) !== []);
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== [] || $badKey
            || ($action === 'auto-delete' && (!$key($body['plugin'] ?? null) || !$key($body['baseid'] ?? null)))) {
            synthApiRefuse(400, 'Send a JSON object with ' . implode(' and ', $allowed) . '.', 'bad_body');
            return;
        }
    }
    if ($isWrite) {
        if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        if ($authored) {
            $apply = ($body['action'] ?? null) === 'apply';
            $allowed = $apply ? ['csrf_token', 'action', 'review_token'] : ['csrf_token', 'action'];
            if ((!$apply && ($body['action'] ?? null) !== 'preview')
                || ($apply && (!is_string($body['review_token'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $body['review_token'])))
                || array_diff(array_keys($body), $allowed) || array_diff(array_keys($_FILES), ['file'])) {
                synthApiRefuse(400, 'Preview the file, then apply that review.', 'bad_body');
                return;
            }
            // One outstanding review per library in this session. Consume before releasing the session lock.
            if ($apply) {
                $secret = $_SESSION['library_review'][$kind] ?? null;
                unset($_SESSION['library_review'][$kind]);
            } else {
                $secret = $_SESSION['library_review'][$kind] = bin2hex(random_bytes(32));
            }
        }
        session_write_close();
        if ($action === 'delete-all' && ($body['confirm'] ?? null) !== $words[$kind]) {
            synthApiRefuse(400, 'Type ' . $words[$kind] . ' to confirm.', 'confirm');
            return;
        }
    }
    $file = null;
    if ($authored || $action === 'import') {
        $upload = $_FILES['file'] ?? null;
        if (!is_array($upload) || !is_string($upload['name'] ?? null) || !is_string($upload['tmp_name'] ?? null)) {
            synthApiRefuse(400, $kind === 'worldknowledge' ? 'Choose one .csv file.' : 'Choose a CSV or JSON file.', 'bad_body');
            return;
        }
        if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (PHP_SAPI !== 'cli' && !is_uploaded_file($upload['tmp_name']))) {
            synthApiRefuse(400, 'The upload failed (code ' . (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) . ').', 'upload');
            return;
        }
        $file = [basename(str_replace('\\', '/', $upload['name'])), $upload['tmp_name']];
    }

    try {
        synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $library = new LibraryCsv($kind);
        if ($authored) {
            $result = $secret === null ? null : $library->review($file[0], $file[1], $secret, $body['review_token'] ?? null);
            if ($result === null) {
                synthApiRefuse(409, 'The review expired or the data changed. Preview the file again.', 'stale_review');
                return;
            }
            synthApiSend(200, ['ok' => true] + $result);
        } elseif ($action === 'import') {
            synthApiSend(200, ['ok' => true] + $library->import($file[0], $file[1]));
        } elseif ($action === 'delete-all') {
            $library->deleteAll();
            synthApiSend(200, ['ok' => true]);
        } elseif ($action === 'restore' || $action === 'restore-all') {
            $noun = $kind === 'npcbio' ? ['biography', 'biographies'] : ['description', 'descriptions'];
            $result = LibraryRemoved::restore(\Synth\Bootstrap::db(), $kind, $action === 'restore' ? $body['key'] : null);
            if ($result['clashes'] !== []) {
                synthApiRefuse(409, "Nothing was restored. These clash with a current or another deleted {$noun[0]}: "
                    . implode(', ', $result['clashes']) . '. Delete or rename the current one, or restore them one at a time.', 'clash');
                return;
            }
            if ($result['restored'] === 0) {
                synthApiRefuse(404, $action === 'restore' ? "That deleted {$noun[0]} is no longer in Recently Deleted."
                    : "There are no deleted {$noun[1]} to restore.", 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true, 'restored' => $result['restored']]);
        } elseif ($action === 'removed') {
            synthApiSend(200, ['rows' => LibraryRemoved::listed(\Synth\Bootstrap::db(), $kind)]);
        } elseif ($action === 'export.json') {
            $json = $library->exportTransfer();
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="synth_' . $kind . '_custom.json"');
            echo $json;
        } elseif ($action === 'auto-delete') {
            if (!\Synth\Core\Entities\System\ItemDescriptionCustom::deleteAuto(\Synth\Bootstrap::db(), $body['plugin'], $body['baseid'])) {
                synthApiRefuse(404, 'That automatic description no longer exists.', 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true]);
        } elseif ($action === 'catalog-sync') {
            require_once $root . '/managers/WorldKnowledgeManager/Native/worldknowledge_catalog.php';
            $result = synthWorldKnowledgeInstallFactoryCatalog(\Synth\Bootstrap::db(), $root . DIRECTORY_SEPARATOR);
            synthApiSend(200, ['ok' => true, 'catalog_id' => (string) $result['catalog_id'],
                'catalog_version' => (string) $result['catalog_version'], 'articles' => (int) $result['row_count']]);
        } else {
            $out = fopen('php://temp', 'w+b');
            $action === 'export.csv' ? $library->export($out) : $library->example($out, $root);
            rewind($out);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="synth_' . $kind . '_' . ($action === 'export.csv' ? 'custom' : 'example') . '.csv"');
            fpassthru($out);
            fclose($out);
        }
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'library', $kind . ' ' . $action . ' failed: ' . get_class($error));
        synthApiRefuse(500, $isWrite ? 'The library change failed.' : 'The library could not be read.', 'internal');
    }
})((string) $route, (string) $method);
