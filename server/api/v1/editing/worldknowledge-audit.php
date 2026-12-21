<?php

declare(strict_types=1);

/**
 * Privacy-preserving, request_id-correlated World Knowledge Retrieval Audit API.
 *
 * - GET /api/v1/edit/worldknowledge-audit?limit=&offset=&request_id=&status=&routing_outcome=
 *   (also accepts filter[outcome]= and filter[request_id]= filter keys).
 *
 * Returns bounded ring-buffer rows (up to 1,000 slots) with ZERO PII: no input_text,
 * no normalized_input, no npc_name, no context_tags, and no article text.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\WorldknowledgeAudit;

if (!function_exists('synthDispatchWorldKnowledgeAuditApi')) {
    /**
     * Pure testable dispatcher for GET edit/worldknowledge-audit.
     *
     * @param array<string, mixed> $query
     * @return array{status: int, body: array<string, mixed>, allow?: string}
     */
    function synthDispatchWorldKnowledgeAuditApi(string $method, string $route, array $query = [], ?object $db = null): array
    {
        if (trim($route, '/') !== 'edit/worldknowledge-audit') {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
        }

        $allowedKeys = ['limit', 'offset', 'request_id', 'status', 'routing_outcome', 'filter'];
        if (array_diff(array_keys($query), $allowedKeys) !== []) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Unknown query parameter.', 'code' => 'unknown_parameter']];
        }

        $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => WorldknowledgeAudit::RETAINED]]);
        $filters = $query['filter'] ?? [];
        if ($limit === false || $offset === false || !is_array($filters)
            || array_diff(array_keys($filters), ['outcome', 'request_id', 'status']) !== []) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid audit pagination or filter parameters.', 'code' => 'invalid_parameter']];
        }

        $routing = $query['routing_outcome'] ?? ($filters['outcome'] ?? null);
        $requestId = $query['request_id'] ?? ($filters['request_id'] ?? null);
        $statusFilter = $query['status'] ?? ($filters['status'] ?? null);

        if ($routing !== null && $routing !== '') {
            if (!is_string($routing) || !in_array($routing, WorldknowledgeAudit::ROUTING, true)) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Unsupported routing_outcome.', 'code' => 'invalid_parameter']];
            }
        } else {
            $routing = null;
        }

        if ($requestId !== null && $requestId !== '') {
            if (!is_string($requestId) || !WorldknowledgeAudit::validRequestId($requestId)) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Use a valid UUID request_id.', 'code' => 'invalid_parameter']];
            }
        } else {
            $requestId = null;
        }

        $allowedStatuses = ['ok', 'grounded', 'fallback_succeeded', 'no_match', 'disabled', 'unavailable', 'catalog_missing', 'error'];
        if ($statusFilter !== null && $statusFilter !== '') {
            if (!is_string($statusFilter) || !in_array($statusFilter, $allowedStatuses, true)) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Unsupported audit status filter.', 'code' => 'invalid_parameter']];
            }
        } else {
            $statusFilter = null;
        }

        // Read from bounded 1,000-slot ring buffer with SQL-level filtering across all retained slots.
        $page = WorldknowledgeAudit::pageRing($limit, $offset, $routing, $requestId, $db, $statusFilter);

        // Enforce strict zero-PII response projection on every returned audit item.
        $safeItems = array_map(static function (array $item): array {
            return [
                'id' => (int) ($item['id'] ?? $item['audit_id'] ?? 0),
                'slot' => isset($item['slot']) ? (int) $item['slot'] : null,
                'request_id' => $item['request_id'] ?? null,
                'created_at' => (string) ($item['created_at'] ?? ''),
                'status' => (string) ($item['status'] ?? ''),
                'routing_outcome' => (string) ($item['routing_outcome'] ?? 'not_attempted'),
                'topics' => is_array($item['topics'] ?? null) ? $item['topics'] : [],
            ];
        }, $page['items']);

        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'retained' => WorldknowledgeAudit::RETAINED,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => (bool) ($page['has_more'] ?? false),
                'items' => $safeItems,
            ],
        ];
    }
}

if (!isset($route, $method)) {
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', false) !== null)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $result = synthDispatchWorldKnowledgeAuditApi((string) $method, (string) $route, $_GET, \Synth\Bootstrap::db());
        if (isset($result['allow']) && !headers_sent()) {
            header('Allow: ' . $result['allow']);
        }
        synthApiSend($result['status'], $result['body']);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'worldknowledge-audit failed: ' . get_class($error));
        synthApiRefuse(503, 'The World Knowledge audit is temporarily unavailable.', 'audit_unavailable');
    }
})();
