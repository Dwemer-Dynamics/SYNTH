<?php 
require_once(__DIR__ . '/../../../../../lib/legacy_logger.php');
require_once(__DIR__ . '/../../../../../managers/ActionsManager/Native/synth_command_payload.php');

if (!empty(\Synth\Bootstrap::config('argv')[3])) {
    $speech=(new \Synth\Core\DbManager\Dao\RolemasterDao(\Synth\Bootstrap::db()))->escape(\Synth\Bootstrap::config("argv")[3]);
} else {
    Logger::error("No speech parameter provided for impersonation command");
    die("No speech");
}

Logger::info("Processing impersonation command with speech: " . $speech);

synthQueueCommandResponse(
    "rolemaster",
    "ImpersonatePlayer",
    ["speech" => $speech, "request_type" => "inputtext"]
);

Logger::info("Successfully logged impersonation command to responselog");
?>
