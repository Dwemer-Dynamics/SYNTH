<?php

/**
 * The SYNTH NPCs page's admin routes (managers/CharacterManager/NpcAdmin, R13c); included by routes.php.
 *
 * - GET  npcs/pictures                 the image gallery's pictures: {"pictures": [{path, name, modified}]}, newest first.
 * - POST npcs/bulk/{action}/preview    Review all matches with csrf_token and the action options.
 * - POST npcs/bulk/{action}            Add preview_digest and confirm: unlock, delete (every unlocked NPC) or switch-profile
 *                                      (source_profile_id, target_profile_id, include_locked); confirm is the typed word.
 * - POST npcs/{id}/picture             {csrf_token, source}: makes a gallery picture the NPC's portrait.
 * - GET  npcs/{id}/template            the biography template with the NPC's saved name: {"template": {...}|null} (R13d).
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

use Synth\Managers\CharacterManager\NpcAdmin;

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
    $isWrite = $method === 'POST';
    $bulk = preg_match('#^npcs/bulk/([a-z-]+)(/preview)?$#D', $route, $bulkMatch) === 1 ? $bulkMatch[1] : null;
    $preview = isset($bulkMatch[2]);
    $pictureId = preg_match('#^npcs/([1-9][0-9]{0,9})/picture$#D', $route, $pictureMatch) === 1 ? (int) $pictureMatch[1] : null;
    $templateId = preg_match('#^npcs/([1-9][0-9]{0,9})/template$#D', $route, $templateMatch) === 1 ? (int) $templateMatch[1] : null;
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
        \Synth\Lib\RequestBody::limit(4096);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && strlen($raw) <= 4096 && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4) : null;
        $allowed = ['csrf_token'];
        if ($bulk === null) {
            array_push($allowed, 'source', 'capture_id');
        } else {
            if ($bulk === 'switch-profile') {
                array_push($allowed, 'source_profile_id', 'target_profile_id', 'include_locked');
            }
            if (!$preview) {
                array_push($allowed, 'confirm', 'preview_digest');
            }
        }
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== []) {
            synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $allowed) . '.', 'bad_body');
            return;
        }
        if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        if ($bulk !== null) {
            // Keep the signing key server-side and release the session before taking database locks.
            $key = $_SESSION['npc_bulk_key'] ??= bin2hex(random_bytes(32));
        }
        session_write_close();
    }

    try {
        if (!$isWrite && $templateId === null) {
            synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $captures = array_values(array_filter(
                (new \Synth\Managers\VisualContext\PipVisionGallery($root))->items(),
                static fn (array $item): bool => is_string($item['image'] ?? null) && $item['image'] !== ''
            ));
            synthApiSend(200, ['ok' => true, 'pictures' => NpcAdmin::galleryPictures($root), 'captures' => array_slice($captures, 0, 200)]);
            return;
        }
        synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        if ($templateId !== null) {
            synthApiSend(200, ['ok' => true, 'template' => NpcAdmin::template($templateId)]);
            return;
        }
        if ($bulk !== null) {
            synthApiSend(200, ['ok' => true] + NpcAdmin::bulk($bulk, $body, $preview, $key));
            return;
        }
        if (isset($body['capture_id']) && preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $body['capture_id']) === 1) {
            $mediaId = (new \Synth\Managers\VisualContext\PipVisionGallery($root))->usePortrait((int) $body['capture_id'], (int) $pictureId);
            if ($mediaId === null) {
                throw new \InvalidArgumentException('No such capture.');
            }
            synthApiSend(200, ['ok' => true, 'media_id' => $mediaId]);
            return;
        }
        if (!is_string($body['source'] ?? null)) {
            throw new \InvalidArgumentException('Choose a picture from the image gallery.');
        }
        synthApiSend(200, ['ok' => true, 'portrait' => NpcAdmin::setPicture((int) $pictureId, $body['source'], $root)]);
    } catch (\Synth\Core\DbManager\Editor\EditError $error) {
        synthApiRefuse($error->getStatus(), $error->getMessage(), $error->errorCode());
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'npc', 'admin ' . $route . ' failed: ' . get_class($error));
        synthApiRefuse(500, $isWrite ? 'The NPC change failed.' : ($templateId !== null ? 'The template could not be read.' : 'The pictures could not be read.'), 'internal');
    }
})((string) $route, (string) $method);
