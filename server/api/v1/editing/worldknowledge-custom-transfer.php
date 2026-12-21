<?php

declare(strict_types=1);

/**
 * World Knowledge Custom Transfer & Legacy Converter Editing API
 * (backed by WorldKnowledgeCustomTransfer and WorldKnowledgeLegacyReview).
 *
 * - GET  /api/v1/edit/worldknowledge-custom-transfer/export
 * - POST /api/v1/edit/worldknowledge-custom-transfer/import/preview
 * - POST /api/v1/edit/worldknowledge-custom-transfer/import/apply    (alias: /import)
 * - POST /api/v1/edit/worldknowledge-custom-transfer/remove/preview
 * - POST /api/v1/edit/worldknowledge-custom-transfer/remove/apply    (alias: /remove)
 * - POST /api/v1/edit/worldknowledge-custom-transfer/legacy/review
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\WorldKnowledgeCustomTransfer;
use Synth\Core\Entities\System\WorldKnowledgeLegacyReview;

if (!function_exists('synthDispatchWorldKnowledgeCustomTransferApi')) {
    /**
     * Pure testable dispatcher for edit/worldknowledge-custom-transfer routes.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>, allow?: string}
     */
    function synthDispatchWorldKnowledgeCustomTransferApi(
        string $method,
        string $route,
        array $query = [],
        ?array $body = null,
        ?object $db = null,
        ?string $rootPath = null
    ): array {
        $parts = array_map('rawurldecode', explode('/', trim($route, '/')));
        if (count($parts) < 2 || $parts[0] !== 'edit' || $parts[1] !== 'worldknowledge-custom-transfer') {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        }
        if ($query !== []) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'This route accepts no query parameters.', 'code' => 'unknown_parameter']];
        }
        $op = implode('/', array_slice($parts, 2));

        try {
            if ($op === 'export') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCustomTransfer::export($db)];
            }

            if ($op === 'import/preview') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCustomTransfer::import($body, false, $db)];
            }

            if ($op === 'import/apply' || $op === 'import') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCustomTransfer::import($body, true, $db)];
            }

            if ($op === 'remove/preview') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCustomTransfer::remove($body, false, $db)];
            }

            if ($op === 'remove/apply' || $op === 'remove') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeCustomTransfer::remove($body, true, $db)];
            }

            if ($op === 'legacy/review') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object with format and content.', 'code' => 'bad_body']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeLegacyReview::convert($body, $rootPath)];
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
        $isLegacy = str_ends_with((string) $route, '/legacy/review');
        $limit = $isLegacy ? WorldKnowledgeLegacyReview::MAX_BODY_BYTES : WorldKnowledgeCustomTransfer::MAX_BODY_BYTES;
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
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : [];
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
        $result = synthDispatchWorldKnowledgeCustomTransferApi((string) $method, (string) $route, $_GET, $body, \Synth\Bootstrap::db());
        if (isset($result['allow']) && !headers_sent()) {
            header('Allow: ' . $result['allow']);
        }
        synthApiSend($result['status'], $result['body']);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'worldknowledge-custom-transfer failed: ' . get_class($error));
        synthApiRefuse(500, 'The World Knowledge transfer request could not be completed.', 'edit_failed');
    }
})();
