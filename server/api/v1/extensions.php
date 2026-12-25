<?php

declare(strict_types=1);

// /api/v1/extensions: list installed extensions, scan the extensions folder, serve manifest images, and switch extensions.
//   GET  /api/v1/extensions                  -> {"ok": true, "extensions": [...]}
//   GET  /api/v1/extensions?fields=summary   -> {"ok": true, "plugins": [...], "extensions": [...]}
//   GET  /api/v1/extensions?fields=sync      -> {"ok": true, "plugins": [...], "status": {...}, "settings": {...}}
//   POST /api/v1/extensions/scan             -> {"ok": true, "scanned": {...}, "plugins": [...], "extensions": [...]}
//   GET  /api/v1/extensions/{id}/image       -> manifest image bytes, or 404
//   POST /api/v1/extensions/{id}/enable      -> {"ok": true, "extension": {...}, "plugin": {...}}
//   POST /api/v1/extensions/{id}/disable     -> {"ok": true, "extension": {...}, "plugin": {...}}
//
// Writes use SameOriginRequest::checkMarker($_SERVER, 'plugins') (also accepting legacy 'edit-api' on enable/disable)
// so both Server Plugins and remote LAN game PCs can manage extensions while blocking cross-site web pages.

require_once __DIR__ . '/../../lib/autoload.php';
require_once dirname(__DIR__, 2) . '/managers/ExtensionManager/ExtensionManager.php';
require_once dirname(__DIR__, 2) . '/lib/management_request_guard.php';

use Synth\Lib\SameOriginRequest;
use Synth\Managers\AutomationManager\PluginAutomations;
use Synth\Managers\ExtensionManager\ExtensionManager;

(static function () use ($route, $method): void {
    $parts = explode('/', $route);
    $isList = $route === 'extensions';
    $isScan = $route === 'extensions/scan';
    $action = $parts[2] ?? '';
    $isImage = count($parts) === 3 && $action === 'image';
    $isAction = count($parts) === 3 && in_array($action, ['enable', 'disable'], true);

    if (!$isList && !$isScan && !$isImage && !$isAction) {
        synthApiRefuse(404, 'Route not found');
        return;
    }

    $allowed = ($isList || $isImage) ? ['GET', 'HEAD'] : ['POST'];
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed');
        return;
    }

    if (($isList || $isImage) && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'invalid_origin', 'invalid_origin');
        return;
    }

    try {
        $root = dirname(__DIR__, 2);
        $manager = new ExtensionManager($root);

        if ($isList) {
            $fields = $_GET['fields'] ?? null;
            if ($fields === null || $fields === '') {
                synthApiSend(200, ['ok' => true, 'extensions' => $manager->summary()]);
                return;
            }
            if ($fields === 'summary') {
                synthApiSend(200, [
                    'ok' => true,
                    'plugins' => $manager->summaries(),
                    'extensions' => $manager->summary(),
                ]);
                return;
            }
            if ($fields === 'sync') {
                $snapshot = $manager->syncSnapshot();
                $settings = [];
                foreach ($snapshot['settings'] as $extId => $values) {
                    $settings[$extId] = (object) $values;
                }
                synthApiSend(200, [
                    'ok' => true,
                    'plugins' => $snapshot['plugins'],
                    'status' => (object) $snapshot['status'],
                    'settings' => (object) $settings,
                ]);
                return;
            }
            synthApiRefuse(400, '"fields" must be summary or sync.', 'bad_fields');
            return;
        }

        if ($isImage) {
            $id = $parts[1];
            $manifest = $manager->manifestFor($id);
            $image = is_string($manifest['image'] ?? null) ? $manifest['image'] : null;
            if ($image === null) {
                synthApiRefuse(404, 'Image not found', 'image_not_found');
                return;
            }
            $extensionsBase = realpath($root . DIRECTORY_SEPARATOR . 'extensions');
            $extPath = $extensionsBase === false ? '' : $extensionsBase . DIRECTORY_SEPARATOR . $id;
            $extRoot = ($extensionsBase === false || is_link($extPath)) ? false : realpath($extPath);
            $assetsPath = $extRoot === false ? '' : $extRoot . DIRECTORY_SEPARATOR . 'assets';
            $assetsRoot = ($extRoot === false || $extRoot !== $extPath || is_link($assetsPath)) ? false : realpath($assetsPath);
            $file = ($assetsRoot === false || $assetsRoot !== $assetsPath) ? false : realpath($extRoot . DIRECTORY_SEPARATOR . $image);
            if ($file === false || !is_file($file) || !str_starts_with($file, $assetsRoot . DIRECTORY_SEPARATOR)) {
                synthApiRefuse(404, 'Image not found', 'image_not_found');
                return;
            }
            $mime = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
                'png' => 'image/png',
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
                default => null,
            };
            if ($mime === null) {
                synthApiRefuse(404, 'Image not found', 'image_not_found');
                return;
            }
            if (!headers_sent()) {
                http_response_code(200);
                header('Content-Type: ' . $mime);
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: no-cache');
            }
            if ($method !== 'HEAD') {
                readfile($file);
            }
            return;
        }

        if ($isScan) {
            if (!SameOriginRequest::checkMarker($_SERVER, 'plugins')) {
                synthApiRefuse(403, 'invalid_origin', 'invalid_origin');
                return;
            }
            $manager->migrateSettings();
            $scanned = [];
            foreach ($manager->summary() as $row) {
                $scanned[$row['id']] = $row['status'];
            }
            synthApiSend(200, [
                'ok' => true,
                'scanned' => (object) $scanned,
                'plugins' => $manager->summaries(),
                'extensions' => $manager->summary(),
            ]);
            return;
        }

        // Enable / disable action: validate id first so unknown extensions still answer 404.
        $id = $parts[1];
        if (!in_array($id, $manager->knownIds(), true)) {
            synthApiRefuse(404, 'Extension not found', 'extension_not_found');
            return;
        }

        if (!SameOriginRequest::checkMarker($_SERVER, 'plugins') && !SameOriginRequest::checkMarker($_SERVER, 'edit-api')) {
            synthApiRefuse(403, 'invalid_origin', 'invalid_origin');
            return;
        }

        // File-only extensions must remain manageable without a database connection.
        $bootDatabase = static function () use ($root): void {
            require_once $root . '/lib/runtime_bootstrap.php';
            synthRuntimeBootstrapIfNeeded($root, [
                'run_db_updates' => false, 'load_general_settings' => false, 'load_stt_connector' => false,
                'rotate_logs' => false, 'throw_db_connection_errors' => true,
            ]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        };
        if ($action === 'enable') {
            try {
                $manager->enable($id, $bootDatabase);
            } catch (\InvalidArgumentException | \RuntimeException) {
                synthApiRefuse(422, 'Extension cannot be enabled', 'extension_not_enableable');
                return;
            }
        } else {
            $manager->disable($id, $bootDatabase);
        }
        PluginAutomations::switched($manager, $id, $bootDatabase);
        $row = array_values(array_filter($manager->summary(), static fn (array $item): bool => $item['id'] === $id))[0]
            ?? ['id' => $id, 'enabled' => false, 'status' => 'disabled'];
        $plugin = array_values(array_filter($manager->summaries(), static fn (array $item): bool => $item['id'] === $id))[0]
            ?? $row;
        synthApiSend(200, ['ok' => true, 'extension' => $row, 'plugin' => $plugin]);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'extensions', 'api failed: ' . get_class($error));
        synthApiRefuse(500, 'Extension request failed', 'extension_request_failed');
    }
})();
