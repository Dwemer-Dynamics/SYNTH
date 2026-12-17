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

    $query = $_SERVER['QUERY_STRING'] ?? '';
    $cursor = $_GET['cursor'] ?? null;
    if (($query !== '' || $_GET !== []) && (!is_string($cursor) || array_keys($_GET) !== ['cursor']
        || preg_match('/^(?:0|[1-9][0-9]{0,18})\.[a-f0-9]{64}$/D', $cursor) !== 1
        || $query !== 'cursor=' . $cursor || filter_var(explode('.', $cursor)[0], FILTER_VALIDATE_INT) === false)) {
        synthApiRefuse(400, 'Invalid knowledge cursor', 'invalid');
        return;
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $map = NpcKnowledgeMap::read((int) $match[1], $cursor);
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
