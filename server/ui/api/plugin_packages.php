<?php

declare(strict_types=1);

$enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
// Cross-origin package probes, uploads and activation are refused before any input or package state is read.
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'management_request_guard.php';

// Both read projections need neither runtime configuration nor the directory-creating package manager.
$readAction = $_GET['action'] ?? $_POST['action'] ?? '';
if ($readAction === 'browser') {
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        pluginPackageJson(['ok' => false, 'error' => 'Method not allowed.'], 405);
    }
    if (count($_GET) !== 1) {
        pluginPackageJson(['ok' => false, 'error' => 'Invalid browser query.'], 400);
    }
    pluginPackageJson(['ok' => true] + pluginBrowserCatalog($enginePath . 'cache'));
}
if ($readAction === 'catalog' || $readAction === 'inventory') {
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        pluginPackageJson(['ok' => false, 'error' => 'Method not allowed.'], 405);
    }
    if (count($_GET) !== 1) {
        pluginPackageJson(['ok' => false, 'error' => "Invalid $readAction query."], 400);
    }
    try {
        require_once $enginePath . 'managers/ExtensionManager/Native/plugin_package_manager.php';
        $result = $readAction === 'inventory'
            ? \Synth\Managers\ExtensionManager\InstalledPackageInventory::inventory()
            : \Synth\Managers\ExtensionManager\InstalledPackageInventory::catalog();
        pluginPackageJson(['ok' => true] + $result);
    } catch (Throwable) {
        pluginPackageJson(['ok' => false, 'error' => "Package $readAction unavailable."], 503);
    }
}

require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';
$configuration = [];
foreach (['conf.sample.php', 'conf.php'] as $configurationFile) {
    $configurationPath = $enginePath . 'conf' . DIRECTORY_SEPARATOR . $configurationFile;
    if (!is_file($configurationPath)) {
        continue;
    }
    $loaded = (static function (string $path): array {
        require $path;
        return get_defined_vars();
    })($configurationPath);
    unset($loaded['path']);
    $configuration = array_merge($configuration, $loaded);
}
synthRuntimeImportConfigVariables($configuration);
require_once $enginePath . 'managers/ExtensionManager/Native/plugin_package_manager.php';

header('Cache-Control: no-store');

function pluginPackageJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

/**
 * The Server Plugins page's Plugin Browser (chevo api/v1/plugins.php pluginsCatalog): public, unarchived GitHub
 * repositories tagged dwemer-synth-plugin (plain synth-plugin is a music-software tag). The list is cached in
 * cache/plugin-catalog-dwemer-synth.json for six hours; a failed search
 * keeps the last list and is retried after five minutes, so the page never waits on GitHub more than once per window.
 *
 * @return array{plugins: list<array{repo: string, name: string, description: string, url: string}>, fetched_at: int, error: ?string}
 */
function pluginBrowserCatalog(string $directory): array
{
    $file = $directory . DIRECTORY_SEPARATOR . 'plugin-catalog-dwemer-synth.json';
    $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    $cache = is_array($cached) && is_array($cached['plugins'] ?? null)
        ? $cached + ['fetched_at' => 0, 'attempted_at' => 0, 'error' => null]
        : ['plugins' => [], 'fetched_at' => 0, 'attempted_at' => 0, 'error' => null];
    $now = time();
    if ($now - (int) $cache['fetched_at'] >= 21600 && $now - (int) $cache['attempted_at'] >= 300 && function_exists('curl_init')) {
        $cache['attempted_at'] = $now;
        $handle = curl_init('https://api.github.com/search/repositories?' . http_build_query(
            ['q' => 'topic:dwemer-synth-plugin archived:false fork:false', 'sort' => 'updated', 'order' => 'desc', 'per_page' => 100],
            '', '&', PHP_QUERY_RFC3986));
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6, CURLOPT_MAXFILESIZE => 2097152,
            CURLOPT_USERAGENT => 'SYNTH-Server Plugin Browser',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'],
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $data = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($data) || !is_array($data['items'] ?? null)) {
            $cache['error'] = 'GitHub could not be reached.';
        } else {
            $plugins = [];
            foreach ($data['items'] as $item) {
                $repo = is_array($item) ? ($item['full_name'] ?? null) : null;
                if (!is_string($repo) || preg_match('#^[A-Za-z0-9_.-]{1,39}/[A-Za-z0-9_.-]{1,100}$#D', $repo) !== 1 || !empty($item['private'])) {
                    continue;
                }
                $plugins[] = ['repo' => $repo, 'name' => (string) ($item['name'] ?? $repo),
                    'description' => mb_substr(trim((string) ($item['description'] ?? '')), 0, 300), 'url' => 'https://github.com/' . $repo];
            }
            $cache = ['plugins' => $plugins, 'fetched_at' => $now, 'attempted_at' => $now, 'error' => null];
        }
        if (is_dir($directory) || @mkdir($directory, 0775, true)) {
            @file_put_contents($file, json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
    }

    return ['plugins' => array_values(array_filter($cache['plugins'], 'is_array')), 'fetched_at' => (int) $cache['fetched_at'], 'error' => $cache['error']];
}

function pluginPackageInput(): array
{
    $input = json_decode((string)file_get_contents('php://input'), true);
    return is_array($input) ? $input : [];
}

try {
    $manager = new DwemerPluginPackageManager();
    $action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

    if ($action === 'probe' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = pluginPackageInput();
        pluginPackageJson([
            'ok' => true,
            'package' => $manager->probe((string)($input['name'] ?? ''), (string)($input['version'] ?? '')),
        ]);
    }

    if ($action === 'start-upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = pluginPackageInput();
        $upload = $manager->startChunkedUpload(
            (string)($input['name'] ?? ''),
            (string)($input['version'] ?? ''),
            (string)($input['archive_name'] ?? ''),
            (int)($input['size'] ?? 0),
            (int)($input['total_chunks'] ?? 0)
        );
        pluginPackageJson(['ok' => true, 'upload' => $upload], 201);
    }

    if ($action === 'upload-chunk' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $upload = $manager->appendUploadChunk(
            (string)($_GET['upload_id'] ?? ''),
            (int)($_GET['index'] ?? -1),
            (string)file_get_contents('php://input')
        );
        pluginPackageJson(['ok' => true, 'upload' => $upload], $upload['complete'] ? 201 : 200);
    }

    if ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        pluginPackageJson(['ok' => true, 'job' => $manager->getJob((string)($_GET['job_id'] ?? ''))]);
    }

    if ($action === 'packages' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        pluginPackageJson(['ok' => true, 'packages' => $manager->installedPackages()]);
    }

    pluginPackageJson(['ok' => false, 'error' => 'Unsupported package API action.'], 404);
} catch (DwemerPluginPackageException $error) {
    pluginPackageJson(['ok' => false, 'error' => $error->getMessage()], 400);
} catch (Throwable $error) {
    Logger::error('[PLUGIN-PACKAGE] ' . $error->getMessage());
    pluginPackageJson(['ok' => false, 'error' => 'Unexpected package service failure.'], 500);
}
