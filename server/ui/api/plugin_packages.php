<?php

declare(strict_types=1);

$enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
// Cross-origin package probes, uploads and activation are refused before any input or package state is read.
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'management_request_guard.php';

// Both read projections need neither runtime configuration nor the directory-creating package manager.
$readAction = $_GET['action'] ?? $_POST['action'] ?? '';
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
