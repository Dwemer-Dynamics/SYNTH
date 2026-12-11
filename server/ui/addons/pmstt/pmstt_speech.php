<?php
header('Content-Type: application/json; charset=utf-8');
// Same-origin only: the add-on page posts from this server, so no CORS grant or preflight answer is needed.

error_reporting(E_ERROR);
$enginePath = __DIR__.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR;;

require_once($enginePath . "lib".DIRECTORY_SEPARATOR."runtime_bootstrap.php");
synthRuntimeBootstrap($enginePath, [
    'load_general_settings' => true,
    'load_player_name' => true,
    'load_narrator' => true,
]);

require_once($enginePath . "drivers/llm/Native/model_dynmodel.php");
require_once($enginePath . "lib" .DIRECTORY_SEPARATOR."chat_helper_functions.php");
require_once($enginePath . "lib" .DIRECTORY_SEPARATOR."data_functions.php");
require_once($enginePath . "managers/ActionsManager/Native/synth_command_payload.php");

$db = \Synth\Bootstrap::db();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'schema' => 'synth.pmstt.response.v1',
        'ok' => false,
        'error' => 'Method Not Allowed',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = json_decode(is_string($rawBody) ? $rawBody : '', true);
if (!is_array($payload) || trim(strval($payload['text'] ?? '')) === '') {
    http_response_code(400);
    echo json_encode([
        'schema' => 'synth.pmstt.response.v1',
        'ok' => false,
        'error' => 'Missing text',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit;
}

// Quotes are doubled as the session's escape() did before this page stopped using it; the queue escapes them again on insert.
$speech=str_replace("'", "''", trim(strval($payload['text'])));

synthQueueCommandResponse(
    "rolemaster",
    "ImpersonatePlayer",
    ["speech" => $speech, "request_type" => "inputtext"]
);

echo json_encode([
    'schema' => 'synth.pmstt.response.v1',
    'ok' => true,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;

?>
