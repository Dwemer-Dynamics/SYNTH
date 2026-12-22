<?php

declare(strict_types=1);

/**
 * World Knowledge Dynamic Updates, Rules & World State Editing API.
 *
 * Routes under /api/v1/edit/worldknowledge-updates:
 * - GET    edit/worldknowledge-updates/world-state
 * - GET    edit/worldknowledge-updates/gameplay
 * - GET    edit/worldknowledge-updates/rules
 * - GET    edit/worldknowledge-updates/rules/choices
 * - GET    edit/worldknowledge-updates/rules/export
 * - GET    edit/worldknowledge-updates/rules/{rule_id}
 * - POST   edit/worldknowledge-updates/rules
 * - POST   edit/worldknowledge-updates/rules/import
 * - POST   edit/worldknowledge-updates/rules/{rule_id}/enable | /disable
 * - DELETE edit/worldknowledge-updates/rules/{rule_id}
 * - POST   edit/worldknowledge-updates/reapply
 * - GET    edit/worldknowledge-updates  (and /updates)
 * - GET    edit/worldknowledge-updates/milestones  (the playthrough's quest milestones and their append counts)
 * - POST   edit/worldknowledge-updates/updates  (and /manual)
 * - PATCH  edit/worldknowledge-updates/updates/{update_id}
 * - DELETE edit/worldknowledge-updates/updates/{update_id}
 * - POST   edit/worldknowledge-updates/{update_id}/suppress | /restore
 *          (and /updates/{update_id}/suppress | /restore)
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Managers\WorldKnowledgeManager\DynamicWorldKnowledgeAdmin;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplayStatus;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeWorldState;

if (!function_exists('synthDispatchWorldKnowledgeUpdatesApi')) {
    /**
     * Pure testable dispatcher for edit/worldknowledge-updates routes.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>, allow?: string}
     */
    function synthDispatchWorldKnowledgeUpdatesApi(
        string $method,
        string $route,
        array $query = [],
        ?array $body = null,
        ?object $db = null
    ): array {
        $parts = array_map('rawurldecode', explode('/', trim($route, '/')));
        if (count($parts) < 2 || $parts[0] !== 'edit' || $parts[1] !== 'worldknowledge-updates') {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        }
        $op = implode('/', array_slice($parts, 2));
        $ruleIdPattern = '[a-z0-9][a-z0-9_.-]{0,95}';
        $playthrough = is_string($query['playthrough_id'] ?? null) && trim($query['playthrough_id']) !== ''
            ? trim($query['playthrough_id'])
            : (is_array($body) && is_string($body['playthrough_id'] ?? null) && trim($body['playthrough_id']) !== ''
                ? trim($body['playthrough_id']) : null);

        try {
            // 1. World State Dashboard
            if ($op === 'world-state') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (array_diff(array_keys($query), ['playthrough_id']) !== []) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Unknown query parameter.', 'code' => 'unknown_parameter']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeWorldState::describe($playthrough, $db)];
            }

            // 2. Gameplay Status Strip
            if ($op === 'gameplay') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (array_diff(array_keys($query), ['playthrough_id']) !== []) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Unknown query parameter.', 'code' => 'unknown_parameter']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + WorldKnowledgeGameplayStatus::describe($playthrough, $db)];
            }

            // 3. Reapply rules
            if ($op === 'reapply') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::reapply($playthrough, $db)];
            }

            // 4. Rules sub-routes
            if ($op === 'rules') {
                if (in_array($method, ['GET', 'HEAD'], true)) {
                    $filters = is_array($query['filter'] ?? null) ? $query['filter'] : [];
                    $source = is_string($query['source'] ?? null) ? $query['source'] : (is_string($filters['source'] ?? null) ? $filters['source'] : null);
                    $state = is_string($query['state'] ?? null) ? $query['state'] : (is_string($filters['state'] ?? null) ? $filters['state'] : null);
                    $q = is_string($query['q'] ?? null) ? $query['q'] : null;
                    $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
                    $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
                    if ($limit === false || $offset === false
                        || ($source !== null && $source !== '' && !in_array($source, DynamicWorldKnowledgeAdmin::SOURCES, true))
                        || ($state !== null && $state !== '' && !in_array($state, ['applies', 'active', 'off', 'disabled', 'reached', 'waiting', 'not_reached'], true))
                        || ($q !== null && mb_strlen($q, 'UTF-8') > 200)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid rules filter or pagination parameters.', 'code' => 'invalid_parameter']];
                    }

                    return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::listRules($q, $source, $state, $limit, $offset, $playthrough, $db)];
                }
                if ($method === 'POST') {
                    if (!is_array($body)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                    }
                    $rawRule = is_array($body['rule'] ?? null) ? $body['rule'] : array_diff_key($body, ['playthrough_id' => true]);

                    return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::saveRule($rawRule, $playthrough, $db)];
                }

                return ['status' => 405, 'allow' => 'GET, HEAD, POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
            }

            if ($op === 'rules/choices') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::choices($db)];
            }

            if ($op === 'rules/export') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::exportRules($db)];
            }

            if ($op === 'rules/import') {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object with document.', 'code' => 'bad_body']];
                }
                $preview = ($body['preview'] ?? true) !== false;
                $replaceManual = ($body['replace_manual'] ?? false) === true;

                return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::importRules($body['document'] ?? null, $preview, $replaceManual, $playthrough, $db)];
            }

            if (preg_match('#\Arules/(' . $ruleIdPattern . ')/(enable|disable)\z#', $op, $m) === 1) {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::toggleRule($m[1], $m[2] === 'enable', $playthrough, $db)];
            }

            if (preg_match('#\Arules/(' . $ruleIdPattern . ')\z#', $op, $m) === 1) {
                if (in_array($method, ['GET', 'HEAD'], true)) {
                    $found = DynamicWorldKnowledgeAdmin::getRule($m[1], $db);
                    if ($found === null) {
                        return ['status' => 404, 'body' => ['ok' => false, 'error' => "Rule {$m[1]} not found.", 'code' => 'not_found']];
                    }

                    return ['status' => 200, 'body' => ['ok' => true] + $found];
                }
                if ($method === 'DELETE') {
                    return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::deleteRule($m[1], $playthrough, $db)];
                }

                return ['status' => 405, 'allow' => 'GET, HEAD, DELETE', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
            }

            // Quest milestones of the active (or named) playthrough, newest first, with how many appends each caused.
            if ($op === 'milestones') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    return ['status' => 405, 'allow' => 'GET, HEAD', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
                $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
                if ($limit === false || $offset === false) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid pagination parameters.', 'code' => 'invalid_parameter']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::listMilestones($playthrough, $limit, $offset, $db)];
            }

            // 5. Updates / Manual Playthrough Facts
            if ($op === '' || $op === 'updates' || $op === 'manual') {
                if (in_array($method, ['GET', 'HEAD'], true) && $op !== 'manual') {
                    $filters = is_array($query['filter'] ?? null) ? $query['filter'] : [];
                    $topic = is_string($query['topic'] ?? null) ? $query['topic'] : (is_string($filters['topic'] ?? null) ? $filters['topic'] : null);
                    $status = is_string($query['status'] ?? null) ? $query['status'] : (is_string($filters['status'] ?? null) ? $filters['status'] : null);
                    $source = is_string($query['source'] ?? null) ? $query['source'] : (is_string($filters['source'] ?? null) ? $filters['source'] : null);
                    $kind = is_string($query['kind'] ?? null) ? $query['kind'] : (is_string($filters['kind'] ?? null) ? $filters['kind'] : null);
                    $q = is_string($query['q'] ?? null) ? $query['q'] : null;
                    $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
                    $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
                    if ($limit === false || $offset === false) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid pagination parameters.', 'code' => 'invalid_parameter']];
                    }

                    return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::listUpdates($playthrough, $topic, $status, $source, $kind, $q, $limit, $offset, $db)];
                }
                if ($method === 'POST') {
                    if (!is_array($body)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                    }

                    return ['status' => 201, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::addManualFact($body, $playthrough, $db)];
                }

                return ['status' => 405, 'allow' => $op === 'manual' ? 'POST' : 'GET, HEAD, POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
            }

            if (preg_match('#\A(?:updates/)?([1-9][0-9]{0,17})/(suppress|restore)\z#', $op, $m) === 1) {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }

                return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::setUpdateStatus((int) $m[1], $m[2] === 'restore', $playthrough, $db)];
            }

            if (preg_match('#\Aupdates/([1-9][0-9]{0,17})\z#', $op, $m) === 1) {
                if ($method === 'PATCH') {
                    if (!is_array($body)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                    }

                    return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::editManualFact((int) $m[1], $body, $playthrough, $db)];
                }
                if ($method === 'DELETE') {
                    return ['status' => 200, 'body' => ['ok' => true] + DynamicWorldKnowledgeAdmin::deleteUpdate((int) $m[1], $playthrough, $db)];
                }

                return ['status' => 405, 'allow' => 'PATCH, DELETE', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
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
    if ($write && $method !== 'DELETE') {
        $limit = 1048576;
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
        $result = synthDispatchWorldKnowledgeUpdatesApi((string) $method, (string) $route, $_GET, $body, \Synth\Bootstrap::db());
        if (isset($result['allow']) && !headers_sent()) {
            header('Allow: ' . $result['allow']);
        }
        synthApiSend($result['status'], $result['body']);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'worldknowledge-updates failed: ' . get_class($error));
        synthApiRefuse(500, 'The World Knowledge updates request could not be completed.', 'edit_failed');
    }
})();
