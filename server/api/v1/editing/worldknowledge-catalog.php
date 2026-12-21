<?php

declare(strict_types=1);

/**
 * World Knowledge Stock Catalog Administration API (backed by WorldKnowledgeCatalogAdmin).
 *
 * - GET  /api/v1/edit/worldknowledge-catalog/status        (alias: /edit/worldknowledge-catalog)
 * - POST /api/v1/edit/worldknowledge-catalog/sync/preview  (alias: /bundled/preview)
 * - POST /api/v1/edit/worldknowledge-catalog/sync/apply    (alias: /bundled)  {"preview_digest": "<64-hex>"}
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\WorldKnowledgeCatalogAdmin;

if (!function_exists('synthDispatchWorldKnowledgeCatalogApi')) {
    /**
     * Pure testable dispatcher for edit/worldknowledge-catalog routes.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>, allow?: string}
     */
    function synthDispatchWorldKnowledgeCatalogApi(
        string $method,
        string $route,
        array $query = [],
        ?array $body = null,
        ?object $db = null,
        ?string $rootPath = null
    ): array {
        $parts = array_map('rawurldecode', explode('/', trim($route, '/')));
        if (count($parts) < 2 || $parts[0] !== 'edit' || $parts[1] !== 'worldknowledge-catalog') {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        }
        if ($query !== []) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'This route accepts no query parameters.', 'code' => 'unknown_parameter']];
        }
        $op = implode('/', array_slice($parts, 2));

        try {
            if ($op === '' || $op === 'status') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCatalogAdmin::status($db)];
            }

            if ($op === 'sync/preview' || $op === 'bundled/preview') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCatalogAdmin::bundled($body ?? [], false, $db, $rootPath)];
            }

            if ($op === 'sync/apply' || $op === 'bundled') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object with preview_digest.', 'code' => 'bad_body']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCatalogAdmin::bundled($body, true, $db, $rootPath)];
            }

            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        } catch (EditError $refused) {
            return ['status' => $refused->getStatus(), 'body' => ['ok' => false, 'error' => $refused->getMessage(), 'code' => $refused->errorCode()]];
        } catch (\InvalidArgumentException $bad) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => $bad->getMessage(), 'code' => 'invalid_input']];
        } catch (\DomainException $conflict) {
            return ['status' => 409, 'body' => ['ok' => false, 'error' => $conflict->getMessage(), 'code' => 'conflict']];
        }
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
    $write = !in_array($method, ['GET', 'HEAD'], true);
    if (PHP_SAPI !== 'cli') {
        if (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        if ($write && ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }

    $body = null;
    if ($write) {
        $limit = 16384;
        $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
        if ($status !== null) {
            synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
                $status === 411 ? 'length_required' : 'too_large');
            return;
        }
        if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
            synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
            return;
        }
        \Synth\Lib\RequestBody::limit($limit);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : [];
        } catch (\JsonException) {
            synthApiRefuse(400, 'The request body must be valid JSON', 'bad_body');
            return;
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded)) || !str_starts_with(ltrim((string) $raw), '{')) {
            synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
            return;
        }
        $body = $decoded;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $result = synthDispatchWorldKnowledgeCatalogApi((string) $method, (string) $route, $_GET, $body, \Synth\Bootstrap::db());
        if (isset($result['allow']) && !headers_sent()) {
            header('Allow: ' . $result['allow']);
        }
        synthApiSend($result['status'], $result['body']);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'worldknowledge-catalog failed: ' . get_class($error));
        synthApiRefuse(500, 'The World Knowledge catalog request could not be completed.', 'edit_failed');
    }
})();
