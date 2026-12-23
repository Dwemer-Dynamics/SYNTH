<?php

/**
 * The Image Gallery page's routes (managers/ImageGallery, R13d); included by routes.php.
 *
 * - GET  gallery/files                       {"items": [{path, name, type, size, modified}]}, newest first.
 * - POST gallery/upload                      multipart: csrf_token, picture (one JPEG or PNG, at most 20 MB, checked by content).
 * - POST gallery/delete                      {csrf_token, path}
 * - POST gallery/reimagine/{gpt|replicate|openrouter}  {csrf_token, path, hint?}: one provider call, only when pressed.
 * - POST gallery/animate                     {csrf_token, path, hint?}: a short MP4 through OpenRouter and Replicate (R13e),
 *                                            only when pressed.
 * Upload, reimagine and animate answer 409 gallery_full once PIPVISION_GALLERY_MAX_MB is used up.
 *
 * Gates: the management guard for every route; a POST also takes the edit API's write gate (LocalAccess and
 * "X-Synth-Request: edit-api") and the dashboard session token. Answers are never cached; a failure logs only the exception
 * class, never a key or a provider answer.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\ImageGallery\Animate;
use Synth\Managers\ImageGallery\ImageGallery;
use Synth\Managers\ImageGallery\Reimagine;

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
        // PHP drops the whole form when it exceeds post_max_size, token included; say so instead of "page expired".
        if ($_POST === [] && $_FILES === []) {
            synthApiRefuse(413, 'The picture is larger than this server accepts.', 'too_large');
            return;
        }
        $body = $_POST;
    } elseif ($write) {
        \Synth\Lib\RequestBody::limit(8192);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 3) : null;
        $allowed = $provider !== null ? ['csrf_token', 'path', 'hint'] : ['csrf_token', 'path'];
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== [] || !is_string($body['path'] ?? null)
            || !is_string($body['hint'] ?? '')) {
            synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $allowed) . '.', 'bad_body');
            return;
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
        // Uploads and tool results are refused, before any provider call, once the gallery has reached its size limit.
        $roomy = static function () use ($root): bool {
            synthRuntimeBootstrap($root . DIRECTORY_SEPARATOR, ['load_general_settings' => true]);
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
        if ($provider === null || ($provider !== 'animate' && !isset(Reimagine::PROVIDERS[$provider]))) {
            synthApiRefuse(404, 'No such route.', 'not_found');
            return;
        }
        // The provider may take a few minutes; a video longer.
        @set_time_limit($provider === 'animate' ? 600 : 300);
        if (!$roomy()) {
            return;
        }
        $hint = trim((string) ($body['hint'] ?? ''));
        synthApiSend(200, ['ok' => true, 'path' => $provider === 'animate' ? (new Animate($gallery))->run($body['path'], $hint)
            : (new Reimagine($gallery))->run($provider, $body['path'], $hint)]);
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'gallery', $route . ' failed: ' . get_class($error));
        if ($provider !== null) {
            synthApiRefuse(502, $error->getMessage() === 'provider_key' ? 'The provider refused the API key. Check it under API Keys.'
                : 'The provider did not return a ' . ($provider === 'animate' ? 'video' : 'picture') . '. Try again, or check the key and your provider account.', 'provider_failed');
            return;
        }
        synthApiRefuse(500, $write ? 'The gallery change failed.' : 'The gallery could not be read.', 'internal');
    }
})((string) $route, (string) $method);
