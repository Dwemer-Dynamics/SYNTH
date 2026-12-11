<?php 

require_once(dirname(__DIR__) . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "management_request_guard.php");

header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1
header("Pragma: no-cache"); // HTTP 1.0
header("Expires: 0"); // Proxies

error_reporting(E_ERROR);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Without PHP's PostgreSQL extension the setup guidance (/ui/setup, a Slim page that needs no database) opens instead.
if (!function_exists('pg_connect')) {
    $setupUiPos = strpos(strval($_SERVER['SCRIPT_NAME'] ?? ''), '/ui/');
    header('Location: ' . ($setupUiPos === false ? '' : substr(strval($_SERVER['SCRIPT_NAME']), 0, $setupUiPos)) . '/ui/setup', true, 302);
    exit;
}

ob_start();

$profileLoaderReadOnly = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
$url = 'core/config_hub.php';
$rootPath = __DIR__.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR;
require_once($rootPath . "lib" .DIRECTORY_SEPARATOR."runtime_bootstrap.php");
synthRuntimeBootstrapIfNeeded($rootPath, [
    'load_general_settings' => true,
    'load_stt_connector' => false,
    'load_tts_connector' => false,
    'load_player_name' => true,
    'load_narrator' => true,
    // Dashboard page views neither rotate logs nor seed narrator rows; native and write requests keep the defaults.
    'rotate_logs' => !$profileLoaderReadOnly,
    'seed_narrator' => !$profileLoaderReadOnly,
]);

require_once($rootPath . "drivers/llm/Native/model_dynmodel.php");

require_once(__DIR__.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."conf".DIRECTORY_SEPARATOR.'conf_loader.php');

synthRuntimeApplyBootstrapOptions($rootPath, [
    'load_general_settings' => true,
    'load_stt_connector' => false,
    'load_tts_connector' => false,
    'load_player_name' => true,
    'load_narrator' => true,
    'seed_narrator' => !$profileLoaderReadOnly,
]);

// Initialize automatic backup system (after profiles are loaded)
require_once($rootPath . "managers/ServerStatus/Native/automatic_backup.php");
require_once($rootPath . "managers/ServerStatus/Native/log_trim.php");
