<?php

// Global Settings presets (the Slim Settings page). A write also needs the edit API's request header, which no
// cross-site form can send, on top of this page's session token; host and origin are checked first.
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'management_request_guard.php';
$presetsWrite = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if (synthManagementRequestRefusal($_SERVER, 'browser', $presetsWrite) !== null
    || ($presetsWrite && ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'Request not allowed.']);
    exit;
}

// The management guard already approved this host. Reuse it for the local access check.
$approvedHost = \Synth\Lib\LocalAccess::hostName($_SERVER['HTTP_HOST'] ?? null);
ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function synthPresetsRespond(array $payload, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    synthPresetsRespond(['ok' => false, 'error' => 'Use GET or POST.'], 405);
}
if (empty($_SESSION['global_settings_presets_csrf'])) {
    $_SESSION['global_settings_presets_csrf'] = bin2hex(random_bytes(32));
}
$token = $_SESSION['global_settings_presets_csrf'];
// Reuse the presets session while it is open. Never start a session on behalf of menu help.
$hasDashboardSession = session_status() === PHP_SESSION_ACTIVE && is_string($token)
    && preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
$request = [];
if ($method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 65537);
    if ($raw === false || strlen($raw) > 65536) {
        synthPresetsRespond(['ok' => false, 'error' => 'Preset request is too large.'], 413);
    }
    $request = json_decode($raw, true, 32);
    if (!is_array($request) || !is_string($request['csrf_token'] ?? null)
        || !hash_equals($token, $request['csrf_token'])) {
        synthPresetsRespond(['ok' => false, 'error' => 'Reload Global Settings and try again.'], 403);
    }
    if (!is_string($request['action'] ?? null)
        || !in_array($request['action'], ['save', 'overwrite', 'apply', 'overwrite_v2', 'apply_v2'], true)) {
        synthPresetsRespond(['ok' => false, 'error' => 'Unknown preset action.'], 400);
    }
    // Bound repeated submissions in this admin session; storage also caps saved presets globally.
    $recent = array_filter($_SESSION['global_settings_presets_requests'] ?? [], static fn($time) => $time > time() - 60);
    if (count($recent) >= 30) {
        synthPresetsRespond(['ok' => false, 'error' => 'Too many requests. Try again in a minute.'], 429);
    }
    $recent[] = time();
    $_SESSION['global_settings_presets_requests'] = array_values($recent);
}
session_write_close();

$enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
require_once $enginePath . 'lib/runtime_bootstrap.php';
require_once $enginePath . 'lib/core/settings_presets.php';
try {
    synthRuntimeBootstrap($enginePath, ['load_general_settings' => false, 'load_stt_connector' => false]);
    if ($method === 'GET') {
        $menuHelp = false;
        try {
            $menuHelp = $hasDashboardSession && \Synth\Lib\LocalAccess::allows($_SERVER, [$approvedHost]);
        } catch (Throwable) {
            // Optional help must never prevent reading presets.
        }
        synthPresetsRespond(['ok' => true, 'revision_version' => 1, 'menu_help_authorized' => $menuHelp, 'presets' => synthSettingsPresetCatalog(),
            'csrf_token' => $token, 'setting_ids' => array_keys(synthSettingsPresetDefaults())]);
    }
    if (isset($request['preset_id']) && !is_string($request['preset_id'])) {
        throw new InvalidArgumentException('Invalid preset.');
    }
    if (in_array($request['action'], ['apply', 'overwrite'], true)
        || ($request['action'] !== 'save' && !array_key_exists('expected_revision', $request))) {
        synthPresetsRespond(['ok' => false, 'error' => 'Reload Global Settings before saving.'], 428);
    }
    if ($request['action'] !== 'save' && !is_string($request['expected_revision'])) {
        throw new InvalidArgumentException('Invalid revision.');
    }
    if ($request['action'] === 'apply_v2') {
        if (array_key_exists('expected_settings', $request) && !is_array($request['expected_settings'])) {
            throw new InvalidArgumentException('Invalid setting revisions.');
        }
        $result = synthSettingsPresetApply($request['preset_id'] ?? '', $request['expected_revision'], $request['expected_settings'] ?? null);
        synthPresetsRespond(['ok' => true] + $result);
    }
    if (!is_array($request['settings'] ?? null) || !is_array($request['prompt_context_options'] ?? null)
        || (isset($request['name']) && !is_string($request['name']))) {
        throw new InvalidArgumentException('Invalid preset settings.');
    }
    if ($request['action'] === 'overwrite_v2' && empty($request['preset_id'])) {
        throw new InvalidArgumentException('Select a saved custom preset.');
    }
    $preset = synthSettingsPresetSave($request['name'] ?? '', [
        'version' => 1, 'settings' => $request['settings'], 'prompt_context_options' => $request['prompt_context_options'],
    ], $request['action'] === 'overwrite_v2' ? $request['preset_id'] : '', $request['expected_revision'] ?? null);
    synthPresetsRespond(['ok' => true, 'preset' => $preset, 'presets' => synthSettingsPresetCatalog()]);
} catch (DomainException $error) {
    if (in_array($error->getCode(), [409, 422, 428, 503], true)) {
        synthPresetsRespond(['ok' => false, 'error' => $error->getMessage()], $error->getCode());
    }
    synthPresetsRespond(['ok' => false, 'error' => 'Could not update presets.'], 500);
} catch (InvalidArgumentException $error) {
    synthPresetsRespond(['ok' => false, 'error' => $error->getMessage()], 400);
} catch (Throwable $error) {
    Logger::error('Global settings preset operation failed: ' . $error->getMessage());
    synthPresetsRespond(['ok' => false, 'error' => 'Could not update presets. Check the server log and try again.'], 500);
}
