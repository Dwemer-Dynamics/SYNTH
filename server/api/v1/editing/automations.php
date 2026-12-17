<?php

/** Read the current automation overview for the management dashboard. */

declare(strict_types=1);

use Synth\Managers\NpcTaskManager\Automations;

if (!isset($route, $method) || $route !== 'edit/automations') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
    synthApiRefuse(403, 'Request not allowed', 'forbidden');
    return;
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
    return;
}
if ($_GET !== []) {
    synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
    return;
}

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    $db = \Synth\Bootstrap::db();
    \Synth\Core\DbManager\Database::boot($db);
    synthApiSend(200, ['ok' => true, 'overview' => Automations::overview($db)]);
} catch (\Throwable $error) {
    \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'Automations read failed: ' . get_class($error));
    synthApiRefuse(500, 'Could not read automations.', 'read_failed');
}
