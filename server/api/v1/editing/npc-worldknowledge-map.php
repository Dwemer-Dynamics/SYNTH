<?php

declare(strict_types=1);

/**
 * Full-catalog NPC World Knowledge Map API (backed by NpcKnowledgeMap).
 *
 * - GET /api/v1/edit/npc/{id}/worldknowledge-map           Full-catalog grouped map (common counted, collapsed)
 * - GET /api/v1/edit/npc/{id}/worldknowledge-map?common=1  Full-catalog grouped map including common articles
 * - GET /api/v1/edit/npc/{id}/worldknowledge-map?topic=x   Exact reader preview as this NPC reads topic x
 */

use Synth\Core\DbManager\Database;
use Synth\Managers\WorldKnowledgeManager\NpcKnowledgeMap;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!function_exists('synthDispatchNpcWorldKnowledgeMapApi')) {
    /**
     * Pure testable dispatcher for GET / HEAD edit/npc/{id}/worldknowledge-map.
     *
     * @param array<string, mixed> $query
     * @return array{status: int, body: array<string, mixed>, allow?: string}
     */
    function synthDispatchNpcWorldKnowledgeMapApi(
        string $method,
        string $route,
        array $query = [],
        ?object $db = null
    ): array {
        if (preg_match('#^edit/npc/([1-9][0-9]{0,9})/worldknowledge-map$#D', trim($route, '/'), $match) !== 1
            || (int) $match[1] > 2147483647) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
        }

        $allowedKeys = ['common', 'topic'];
        if (array_diff(array_keys($query), $allowedKeys) !== []) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Only common or topic query parameters are supported.', 'code' => 'invalid']];
        }
        if (isset($query['topic']) && isset($query['common'])) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Pass either topic or common, not both.', 'code' => 'invalid']];
        }

        $npcId = (int) $match[1];

        if (array_key_exists('topic', $query)) {
            $rawTopic = $query['topic'];
            if (!is_string($rawTopic) || trim($rawTopic) === '' || mb_strlen($rawTopic, 'UTF-8') > 160) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid topic parameter.', 'code' => 'invalid']];
            }
            $canonical = WorldKnowledgeValues::canonicalTopic($rawTopic);
            if ($canonical === '') {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid topic parameter.', 'code' => 'invalid']];
            }
            $item = NpcKnowledgeMap::article($npcId, $canonical, $db);
            if ($item === null) {
                return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Article not readable by this NPC or NPC not found.', 'code' => 'not_found']];
            }

            return ['status' => 200, 'body' => ['ok' => true, 'npc_id' => $npcId, 'item' => $item]];
        }

        $withCommon = false;
        if (array_key_exists('common', $query)) {
            $rawCommon = $query['common'];
            if (!is_string($rawCommon) && !is_int($rawCommon) && !is_bool($rawCommon)) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid common parameter.', 'code' => 'invalid']];
            }
            $val = strtolower(trim((string) $rawCommon));
            if (!in_array($val, ['0', '1', 'false', 'true', ''], true)) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'common must be 0 or 1.', 'code' => 'invalid']];
            }
            $withCommon = in_array($val, ['1', 'true'], true);
        }

        $map = NpcKnowledgeMap::build($npcId, $withCommon, $db);
        if ($map === null) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'NPC not found.', 'code' => 'not_found']];
        }

        return ['status' => 200, 'body' => ['ok' => true] + $map];
    }
}

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli'
        && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser') !== null)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $result = synthDispatchNpcWorldKnowledgeMapApi((string) $method, (string) $route, $_GET, \Synth\Bootstrap::db());
        if (isset($result['allow']) && !headers_sent()) {
            header('Allow: ' . $result['allow']);
        }
        synthApiSend($result['status'], $result['body']);
    } catch (\Throwable) {
        synthApiRefuse(503, 'Knowledge unavailable', 'unavailable');
    }
})();
