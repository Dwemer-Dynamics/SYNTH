<?php

/**
 * The Image Gallery & Unified Capture Tools routes (managers/ImageGallery + VisualContext); included by routes.php.
 *
 * - GET  gallery/files                       {"items": [{path, name, type, size, modified}]}, newest first.
 * - POST gallery/upload                      multipart: csrf_token, picture (one JPEG or PNG, at most 20 MB, checked by content).
 * - POST gallery/delete                      {csrf_token, path}
 * - POST gallery/copy-capture                {csrf_token, capture_id}: saves a copy of a PipVision capture into uploads/.
 * - POST gallery/appearance                  {csrf_token, path, npc_id}: describes an NPC's appearance from a gallery file.
 * - POST gallery/reimagine/{gpt|replicate|openrouter|comfyui}  {csrf_token, path|capture_id, hint?, traits?}
 * - POST gallery/animate                     {csrf_token, path|capture_id, hint?}
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\ImageGallery\Animate;
use Synth\Managers\ImageGallery\ImageGallery;
use Synth\Managers\ImageGallery\Reimagine;
use Synth\Managers\VisualContext\PipVisionGallery;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $write = $method === 'POST';
    if (PHP_SAPI !== 'cli' && (synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null || ($write && (
        !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')))) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }
    $provider = str_starts_with($route, 'gallery/reimagine/') ? substr($route, strlen('gallery/reimagine/'))
        : ($route === 'gallery/animate' ? 'animate' : null);
    $body = [];
    if ($route === 'gallery/upload') {
        if ($_POST === [] && $_FILES === []) {
            synthApiRefuse(413, 'The picture is larger than this server accepts.', 'too_large');
            return;
        }
        $body = $_POST;
    } elseif ($write) {
        \Synth\Lib\RequestBody::limit(8192);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 3) : null;
        $allowed = match (true) {
            $provider !== null => ['csrf_token', 'path', 'capture_id', 'hint', 'traits'],
            $route === 'gallery/copy-capture' => ['csrf_token', 'capture_id'],
            $route === 'gallery/appearance' => ['csrf_token', 'path', 'npc_id'],
            default => ['csrf_token', 'path'],
        };
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== []) {
            synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $allowed) . '.', 'bad_body');
            return;
        }
        if ($route === 'gallery/delete' && !is_string($body['path'] ?? null)) {
            synthApiRefuse(400, 'Send a JSON object with csrf_token, path.', 'bad_body');
            return;
        }
        if ($provider !== null) {
            $hasPath = is_string($body['path'] ?? null) && trim($body['path']) !== '';
            $hasCap = isset($body['capture_id']) && preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $body['capture_id']) === 1;
            if ((!$hasPath && !$hasCap) || !is_string($body['hint'] ?? '')
                || (array_key_exists('traits', $body) && !is_bool($body['traits']))) {
                synthApiRefuse(400, 'Send path or capture_id, optional hint string, and optional traits boolean.', 'bad_body');
                return;
            }
        }
    }
    if ($write) {
        if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        session_write_close();
    }

    $root = dirname(__DIR__, 3);
    $gallery = new ImageGallery($root);
    try {
        if (!$write) {
            synthApiSend(200, ['ok' => true, 'items' => $gallery->items()]);
            return;
        }
        $roomy = static function (bool $loadItt = false) use ($root): bool {
            synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false, 'load_general_settings' => true, 'load_itt_connector' => $loadItt]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            if (!(new \Synth\Managers\VisualContext\GalleryStorage($root))->full()) {
                return true;
            }
            synthApiRefuse(409, 'The gallery is full. Delete pictures, or raise Gallery Size Limit in Settings, World & Lore.', 'gallery_full');

            return false;
        };
        if ($route === 'gallery/upload') {
            if (!$roomy()) {
                return;
            }
            synthApiSend(200, ['ok' => true, 'path' => $gallery->upload(is_array($_FILES['picture'] ?? null) ? $_FILES['picture'] : [])]);
            return;
        }
        if ($route === 'gallery/delete') {
            $gallery->delete($body['path']);
            synthApiSend(200, ['ok' => true]);
            return;
        }
        if ($route === 'gallery/copy-capture') {
            $capId = (string) ($body['capture_id'] ?? '');
            if (preg_match('/\A[1-9][0-9]{0,17}\z/', $capId) !== 1) {
                throw new \InvalidArgumentException('Choose a capture to copy.');
            }
            if (!$roomy()) {
                return;
            }
            $path = (new PipVisionGallery($root))->copyToGallery((int) $capId);
            synthApiSend(200, ['ok' => true, 'path' => $path]);
            return;
        }
        if ($route === 'gallery/appearance') {
            $npcId = $body['npc_id'] ?? null;
            if (!is_string($body['path'] ?? null) || !is_int($npcId) || $npcId < 1) {
                throw new \InvalidArgumentException('Send path and npc_id.');
            }
            synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false, 'load_itt_connector' => true]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $result = (new PipVisionGallery($root))->describeGalleryFile($body['path'], $npcId);
            synthApiSend(200, ['ok' => true] + $result);
            return;
        }
        if ($provider === null || ($provider !== 'animate' && !isset(Reimagine::PROVIDERS[$provider]))) {
            synthApiRefuse(404, 'No such route.', 'not_found');
            return;
        }
        @set_time_limit($provider === 'animate' ? 600 : 300);
        $readTraits = ($body['traits'] ?? false) === true;
        if (!$roomy($readTraits)) {
            return;
        }
        $hint = trim((string) ($body['hint'] ?? ''));
        $file = null;
        if (isset($body['capture_id']) && preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $body['capture_id']) === 1) {
            $file = (new PipVisionGallery($root))->resolvePicturePath((int) $body['capture_id']);
            if ($file === null) {
                throw new \InvalidArgumentException('No such capture.');
            }
        } else {
            $file = $gallery->resolve((string) $body['path'], ['jpg', 'jpeg', 'png', 'webp']);
        }
        if ($provider === 'animate') {
            synthApiSend(200, ['ok' => true, 'path' => (new Animate($gallery))->runFile($file, $hint)]);
            return;
        }
        $out = (new Reimagine($gallery))->runFile($provider, $file, $hint, $readTraits, $root);
        synthApiSend(200, ['ok' => true, 'path' => $out['path'], 'traits' => $out['traits']]);
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'gallery', $route . ' failed: ' . get_class($error));
        if ($provider !== null || $route === 'gallery/appearance') {
            $msg = $error->getMessage();
            $own = str_starts_with($msg, 'No PipVision ITT') || str_starts_with($msg, 'PipVision ITT');
            synthApiRefuse(502, $msg === 'provider_key' ? 'The provider refused the API key. Check it under API Keys.'
                : ($own ? $msg . '.' : 'The provider did not return a ' . ($provider === 'animate' ? 'video' : 'picture') . '. Try again, or check the key and your provider account.'), 'provider_failed');
            return;
        }
        synthApiRefuse(500, $write ? 'The gallery change failed.' : 'The gallery could not be read.', 'internal');
    }
})((string) $route, (string) $method);
