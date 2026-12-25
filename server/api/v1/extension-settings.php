<?php

declare(strict_types=1);

/**
 * Unified extension settings form API for both the Web UI and the in-game Plugins window.
 *
 *   GET   /api/v1/extensions/{id}/settings?for=web|game  -> 200 {"ok": true, "plugin": {...}, "sections": [...], "connectors": {...}}
 *   PATCH /api/v1/extensions/{id}/settings?for=web|game  -> 200 {"ok": true, "plugin": {...}, "sections": [...], "connectors": {...}, "changed": [...]}
 *
 * Runs before app.boot and extension hooks in api/index.php so extensions cannot intercept settings or secrets.
 * PATCH requires SameOriginRequest::checkMarker($_SERVER, 'plugins') (64 KiB JSON object cap) and saves atomically.
 */

use Synth\Core\DbManager\Database;
use Synth\Lib\RequestBody;
use Synth\Lib\SameOriginRequest;
use Synth\Managers\ConfigManager\ConnectorCatalog;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\ExtensionSettings;
use Synth\Managers\ExtensionManager\SettingsInvalidException;

require_once dirname(__DIR__, 2) . '/lib/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 2) . '/managers/ExtensionManager/ExtensionManager.php';

(static function (string $route, string $method): void {
    if (!preg_match('#^extensions/([^/]+)/settings$#D', $route, $match)) {
        synthApiRefuse(404, 'Route not found');
        return;
    }
    if (!in_array($method, ['GET', 'HEAD', 'PATCH'], true)) {
        header('Allow: GET, HEAD, PATCH');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }

    $target = $_GET['for'] ?? 'web';
    if (!is_string($target) || !in_array($target, ['web', 'game'], true)) {
        synthApiRefuse(400, '"for" must be web or game.', 'bad_target');
        return;
    }
    $forGame = $target === 'game';

    if ($method === 'PATCH') {
        if (!SameOriginRequest::checkMarker($_SERVER, 'plugins')) {
            synthApiRefuse(403, 'invalid_origin', 'invalid_origin');
            return;
        }
    } else {
        if (synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
            synthApiRefuse(403, 'invalid_origin', 'invalid_origin');
            return;
        }
    }

    $root = dirname(__DIR__, 2);
    $id = rawurldecode($match[1]);
    $manager = new ExtensionManager($root);

    $connectorsFor = static function (array $declarations) use ($root): object {
        $kinds = ExtensionSettings::connectorKinds($declarations);
        if ($kinds === []) {
            return (object) [];
        }
        $entityByKind = [
            'llm' => 'llm-connector',
            'decision' => 'llm-connector',
            'tts' => 'tts-connector',
            'stt' => 'stt-connector',
            'vision' => 'itt-connector',
        ];
        try {
            require_once $root . '/lib/runtime_bootstrap.php';
            synthRuntimeBootstrapIfNeeded($root, [
                'run_db_updates' => false, 'load_general_settings' => false, 'load_stt_connector' => false,
                'rotate_logs' => false, 'throw_db_connection_errors' => true,
            ]);
            Database::boot(\Synth\Bootstrap::db());
            $cache = [];
            $choices = [];
            foreach ($kinds as $kind) {
                $entity = $entityByKind[$kind] ?? null;
                if ($entity === null) {
                    continue;
                }
                $cache[$entity] ??= ConnectorCatalog::read($entity)['items'];
                $choices[$kind] = $cache[$entity];
            }

            return (object) $choices;
        } catch (\Throwable) {
            // File-only extensions stay manageable even when the database is unavailable.
            return (object) [];
        }
    };

    try {
        if ($method === 'PATCH') {
            $limit = 65536;
            $status = RequestBody::refusalStatus($_SERVER, $limit);
            if ($status !== null) {
                synthApiRefuse(
                    $status,
                    $status === 411 ? 'Content-Length is required' : 'The request body is too large',
                    $status === 411 ? 'length_required' : 'too_large'
                );
                return;
            }
            RequestBody::limit($limit);
            $raw = RequestBody::read();
            if ($raw === false || strlen($raw) > $limit) {
                synthApiRefuse(413, 'The request body is too large', 'too_large');
                return;
            }
            $trimmed = trim($raw);
            if ($trimmed === '' || $trimmed[0] !== '{') {
                synthApiRefuse(400, 'The request body must be a JSON object.', 'invalid_json');
                return;
            }
            try {
                $patch = json_decode($trimmed, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                synthApiRefuse(400, 'The request body is not valid JSON.', 'invalid_json');
                return;
            }
            if (!is_array($patch) || ($patch !== [] && array_is_list($patch))) {
                synthApiRefuse(400, 'The request body must be a JSON object.', 'invalid_json');
                return;
            }

            $changed = $manager->saveSettings($id, $patch);
            $form = $manager->settingsForm($id, $forGame);
            $manifest = $manager->manifestFor($id) ?? [];
            $declarations = is_array($manifest['settings'] ?? null) ? $manifest['settings'] : [];

            synthApiSend(200, [
                'ok' => true,
                'plugin' => $form['plugin'],
                'sections' => $form['sections'],
                'connectors' => $connectorsFor($declarations),
                'changed' => $changed,
            ]);
            return;
        }

        $form = $manager->settingsForm($id, $forGame);
        $manifest = $manager->manifestFor($id) ?? [];
        $declarations = is_array($manifest['settings'] ?? null) ? $manifest['settings'] : [];

        if ($method === 'HEAD') {
            if (!headers_sent()) {
                http_response_code(200);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }
            return;
        }

        synthApiSend(200, [
            'ok' => true,
            'plugin' => $form['plugin'],
            'sections' => $form['sections'],
            'connectors' => $connectorsFor($declarations),
        ]);
    } catch (SettingsInvalidException $exception) {
        $count = count($exception->fields);
        synthApiSend(400, [
            'schema' => 'synth.error.response.v1',
            'ok' => false,
            'error' => 'Nothing was saved: ' . $count . ($count === 1 ? ' setting is' : ' settings are') . ' not valid.',
            'code' => 'settings_invalid',
            'fields' => (object) $exception->fields,
        ]);
    } catch (\InvalidArgumentException $exception) {
        if (str_starts_with($exception->getMessage(), 'Unknown extension')) {
            synthApiRefuse(404, 'Extension not found', 'extension_not_found');
            return;
        }
        synthApiRefuse(400, $exception->getMessage(), 'invalid_request');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'extensions', 'settings api failed: ' . get_class($error));
        synthApiRefuse(500, 'Settings request failed', 'settings_failed');
    }
})($route, $method);
