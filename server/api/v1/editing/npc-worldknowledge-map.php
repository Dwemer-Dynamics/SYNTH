<?php

declare(strict_types=1);

use Synth\Managers\WorldKnowledgeManager\NpcKnowledgeMap;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!isset($route, $method)) {
    // Run on its own (not through api/index.php): there is nothing here.
    http_response_code(404);
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if (preg_match('#^edit/npc/([1-9][0-9]{0,9})/worldknowledge-map$#D', (string) $route, $match) !== 1 || (int) $match[1] > 2147483647) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }

    if (($_SERVER['QUERY_STRING'] ?? '') !== '' || $_GET !== []) {
        synthApiRefuse(400, 'No query parameters allowed', 'invalid');
        return;
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $map = NpcKnowledgeMap::read((int) $match[1]);
    } catch (Throwable) {
        synthApiRefuse(503, 'Knowledge unavailable', 'unavailable');
        return;
    }
    if ($map === null) {
        synthApiRefuse(404, 'Knowledge unavailable', 'not_found');
        return;
    }
    synthApiSend(200, ['ok' => true] + $map);
})();
