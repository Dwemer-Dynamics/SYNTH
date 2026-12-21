<?php

declare(strict_types=1);

/**
 * Serves the Gameplay World Knowledge Rumor & Learned admin API:
 *
 * - GET  edit/worldknowledge/rumor  (alias: edit/worldknowledge/rumors)
 *        Happening-grouped rumors list (DynamicWorldKnowledgeRumorAdmin::listRumors) with
 *        reach timeline, severity badge, judge status (pending/spread/none/lore), expiry/days
 *        remaining, renewal history, and optimistic revision/load_key; or unified learned view
 *        when ?view=learned.
 * - GET  edit/worldknowledge/rumor/status
 *        Gameplay status strip (WorldKnowledgeGameplayStatus::describe): cursors, counts,
 *        shadow flags, and full settings snapshot.
 * - POST edit/worldknowledge/rumor
 *        Adds a manual rumor or fact: {where, type?, text, lifetime_days?, severity?, playthrough?, load_key?}.
 * - POST edit/worldknowledge/rumor/{id}/extend
 *        Extends one live rumor by {days: 1..365} (once per game day).
 * - POST edit/worldknowledge/rumor/{id}/suppress | /restore
 *        Requires {playthrough, load_key, revision (32-hex)} optimistic concurrency guard.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Managers\WorldKnowledgeManager\DynamicWorldKnowledgeRumorAdmin;
use Synth\Managers\WorldKnowledgeManager\RumorSeverity;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplayStatus;

if (!function_exists('synthDispatchWorldKnowledgeRumorApi')) {
    /**
     * Pure testable dispatcher for edit/worldknowledge/rumor* routes.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>, allow?: string}
     */
    function synthDispatchWorldKnowledgeRumorApi(
        string $method,
        string $route,
        array $query = [],
        ?array $body = null,
        ?object $db = null
    ): array {
        $parts = array_map('rawurldecode', explode('/', trim($route, '/')));
        if (count($parts) < 3 || $parts[0] !== 'edit' || $parts[1] !== 'worldknowledge'
            || !in_array($parts[2], ['rumor', 'rumors'], true)) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        }
        $playthrough = is_string($query['playthrough_id'] ?? null) && trim($query['playthrough_id']) !== ''
            ? trim($query['playthrough_id'])
            : (is_string($query['playthrough'] ?? null) && trim($query['playthrough']) !== ''
                ? trim($query['playthrough']) : null);

        try {
            // 1. GET edit/worldknowledge/rumor/status
            if (count($parts) === 4 && $parts[3] === 'status') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (array_diff(array_keys($query), ['playthrough', 'playthrough_id']) !== []) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Unknown query parameter.', 'code' => 'unknown_parameter']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeGameplayStatus::describe($playthrough, $db)];
            }

            // 2. Collection: GET or POST edit/worldknowledge/rumor(s)
            if (count($parts) === 3) {
                if (in_array($method, ['GET', 'HEAD'], true)) {
                    $view = is_string($query['view'] ?? null) ? strtolower(trim($query['view'])) : 'rumors';
                    $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
                    $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
                    $q = is_string($query['q'] ?? null) ? $query['q'] : null;
                    if ($limit === false || $offset === false || ($q !== null && mb_strlen($q, 'UTF-8') > 200)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid pagination or query.', 'code' => 'invalid_parameter']];
                    }

                    if ($view === 'learned') {
                        $kind = is_string($query['kind'] ?? null) ? $query['kind'] : null;
                        $status = is_string($query['status'] ?? null) ? $query['status'] : null;

                        return ['status' => 200, 'body' => ['ok' => true, 'view' => 'learned'] + DynamicWorldKnowledgeRumorAdmin::listLearned($kind, $status, $q, $limit, $offset, $playthrough, $db)];
                    }

                    $filters = is_array($query['filter'] ?? null) ? $query['filter'] : [];
                    $statusRaw = is_string($query['status'] ?? null) ? $query['status'] : (is_string($filters['status'] ?? null) ? $filters['status'] : '');
                    $states = $statusRaw !== '' ? array_values(array_filter(array_map('trim', explode(',', $statusRaw)))) : [];
                    foreach ($states as $st) {
                        if (!in_array(strtolower($st), DynamicWorldKnowledgeRumorAdmin::STATES, true)) {
                            return ['status' => 400, 'body' => ['ok' => false, 'error' => "Unsupported rumor state '{$st}'.", 'code' => 'invalid_parameter']];
                        }
                    }
                    $source = is_string($query['source'] ?? null) ? $query['source'] : (is_string($filters['source'] ?? null) ? $filters['source'] : null);
                    $severity = is_string($query['severity'] ?? null) ? $query['severity'] : (is_string($filters['severity'] ?? null) ? $filters['severity'] : null);
                    if ($severity !== null && $severity !== '' && !in_array(strtolower($severity), RumorSeverity::LEVELS, true)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => "Unsupported severity '{$severity}'.", 'code' => 'invalid_parameter']];
                    }
                    $region = is_string($query['region'] ?? null) ? $query['region'] : (is_string($filters['region'] ?? null) ? $filters['region'] : null);

                    return ['status' => 200, 'body' => ['ok' => true, 'view' => 'rumors'] + DynamicWorldKnowledgeRumorAdmin::listRumors($states, $source, $severity, $region, $q, $limit, $offset, $playthrough, $db)];
                }

                if ($method === 'POST') {
                    if ($query !== []) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'This route accepts no query parameters.', 'code' => 'unknown_parameter']];
                    }
                    if (!is_array($body)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'The request body must be a JSON object', 'code' => 'bad_body']];
                    }

                    return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeRumorAdmin::addRumor($body, $playthrough, $db)];
                }

                return ['status' => 405, 'allow' => 'GET, HEAD, POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
            }

            // 3. Row actions: POST edit/worldknowledge/rumor/{id}/extend|suppress|restore
            if (count($parts) === 5 && in_array($parts[4], ['extend', 'suppress', 'restore'], true)
                && preg_match('/\A[1-9][0-9]{0,17}\z/', $parts[3]) === 1) {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if ($query !== []) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'This route accepts no query parameters.', 'code' => 'unknown_parameter']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'The request body must be a JSON object', 'code' => 'bad_body']];
                }
                $id = (int) $parts[3];
                $res = match ($parts[4]) {
                    'extend' => DynamicWorldKnowledgeRumorAdmin::extendRumor($id, $body, $playthrough, $db),
                    'suppress' => DynamicWorldKnowledgeRumorAdmin::suppressRumor($id, $body, $playthrough, $db),
                    'restore' => DynamicWorldKnowledgeRumorAdmin::restoreRumor($id, $body, $playthrough, $db),
                };

                return ['status' => 200, 'body' => ['ok' => true] + $res];
            }

            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        } catch (EditError $refused) {
            return ['status' => $refused->getStatus(), 'body' => ['ok' => false, 'error' => $refused->getMessage(), 'code' => $refused->errorCode()]];
        } catch (\InvalidArgumentException $bad) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => $bad->getMessage(), 'code' => 'invalid_input']];
        } catch (\OutOfBoundsException $missing) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => $missing->getMessage(), 'code' => 'not_found']];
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
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $decoded = null;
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
        $result = synthDispatchWorldKnowledgeRumorApi((string) $method, (string) $route, $_GET, $body, \Synth\Bootstrap::db());
        if (isset($result['allow']) && !headers_sent()) {
            header('Allow: ' . $result['allow']);
        }
        synthApiSend($result['status'], $result['body']);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'world knowledge rumor request failed: ' . get_class($error));
        synthApiRefuse(500, 'The rumor request could not be completed. A change may or may not have been stored.', 'edit_failed');
    }
})();
