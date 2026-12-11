<?php

require_once __DIR__ . '/../lib/autoload.php';

error_reporting(E_ALL);
ini_set("display_errors", "0");
ini_set("log_errors", "1");

$root = dirname(__DIR__);
$path = $root . DIRECTORY_SEPARATOR;
\Synth\Bootstrap::set('ENGINE_PATH', $path);
\Synth\Bootstrap::set('SYNTH_RESPONSE_FORMAT', "json");
\Synth\Bootstrap::set('SYNTH_RESPONSE_STREAMING', false);
\Synth\Bootstrap::set('SYNTH_GAME_ID', "fo4");
\Synth\Bootstrap::set('SYNTH_WORLD_NAME', "Commonwealth");

require_once($path . "lib" . DIRECTORY_SEPARATOR . "runtime_bootstrap.php");
require_once($path . "lib/legacy_logger.php");

if (PHP_SAPI !== "cli" && !headers_sent()) {
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-cache, must-revalidate");
}

try {
    synthRuntimeBootstrap($path, [
        "load_general_settings" => false,
        "load_stt_connector" => false,
        "load_player_name" => false,
        "load_narrator" => false,
        "run_db_updates" => false,
    ]);

    $db = \Synth\Bootstrap::db() ?? null;
    if (!$db) {
        throw new RuntimeException("Database unavailable.");
    }

    $modeRow = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'synth_mode')];
    $mode = strtoupper(trim((string)($modeRow["value"] ?? "STANDARD")));
    $allowedModes = [
        "STANDARD" => 0,
        "WHISPER" => 1,
        "CLOSE" => 2,
        "SHOUT" => 3,
        "NARRATOR" => 4,
        "DIRECTOR" => 5,
        "INJECTION_LOG" => 6,
        "INJECTION_CHAT" => 7,
        "CHEATMODE" => 8,
    ];
    if (!array_key_exists($mode, $allowedModes)) {
        $mode = "STANDARD";
    }

    $slotRow = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'synth_profile_model')];
    $profileModel = max(1, min(4, intval($slotRow["value"] ?? 1)));
    $slotLabels = [
        1 => "Standard",
        2 => "Fast",
        3 => "Powerful",
        4 => "Experimental",
    ];

    echo json_encode([
        "schema" => "synth.runtime_status.v1",
        "ok" => true,
        "synth_mode" => $mode,
        "mode" => $mode,
        "mode_index" => $allowedModes[$mode],
        "synth_profile_model" => $profileModel,
        "active_model_slot" => $profileModel,
        "model_slot_label" => $slotLabels[$profileModel] ?? "Standard",
        "native_talk_model_slot" => 1,
        "native_talk_ignores_model_slot" => true,
        "updated" => time(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} catch (Throwable $e) {
    Logger::warn("[runtime_status] Failed to read runtime status: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "schema" => "synth.runtime_status.v1",
        "ok" => false,
        "error" => "runtime_status_failed",
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}

