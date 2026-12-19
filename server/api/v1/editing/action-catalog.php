<?php

/**
 * The Action Catalog's routes (managers/ActionsManager/ActionCatalog, ActionOverrides); included by routes.php.
 *
 * - GET edit/action-catalog                          every built-in action as declared, with its Action Editor row
 *                                                    merged over it (text and activation only), and the custom actions.
 *                                                    Each built-in carries needs (the other settings it waits on) and
 *                                                    the answer carries choosing (ActionCatalog::page(); reads only).
 * - GET edit/action-catalog/actor?name=&scope=       one NPC's view: each action's state in the scope (npc, follower or
 *                                                    narrator; default npc), cooldowns in game time from the stored
 *                                                    records, and the NPC's newest action receipts.
 * - PATCH edit/action-catalog/{code}[?scope=narrator] the Action Editor's overrides of one action (R13b, owner scope):
 *                                                    {action_name?, description?, return_message?, activated?, expected_revision?}.
 *                                                    scope=narrator refuses an action the narrator is not offered.
 *                                                    -> {code, activated, action}; 404 not_found, 409 name_taken or stale_revision.
 *
 * - POST edit/action-catalog/batch[?scope=narrator] {family, activated, changes: [{code, expected_revision}]}
 *                                                    -> {family, activated, actions} in request order.
 *
 * A PATCH or POST also needs the edit API write gate: LocalAccess, the browser guard for writes and "X-Synth-Request: edit-api".
 *
 * Gates: the dashboard's management guard (allowed host, same-origin), as the edit API's reads. The answers name NPCs
 * of a playthrough, so they are never cached. Unknown query names answer 400. A database failure answers 503 and logs
 * only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';

use Synth\Managers\ActionsManager\ActionCatalog;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $isOverride = $route !== 'edit/action-catalog' && $route !== 'edit/action-catalog/actor';
    $batchPath = $route === 'edit/action-catalog/batch';
    $batch = $batchPath && $method === 'POST';
    $methods = $batchPath ? ['PATCH', 'POST'] : ($isOverride ? ['PATCH'] : ['GET', 'HEAD']);
    if (!in_array($method, $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    if ($isOverride) {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $scope = $_GET['scope'] ?? null;
        if (array_diff(array_keys($_GET), ['scope']) !== [] || ($scope !== null && $scope !== 'narrator')) {
            synthApiRefuse(400, 'The only query option is scope=narrator.', 'unknown_parameter');
            return;
        }
        \Synth\Lib\RequestBody::limit(65536);
        $raw = \Synth\Lib\RequestBody::read();
        if ($batch && is_string($raw) && strlen($raw) > 65536) {
            synthApiRefuse(413, 'The action batch exceeds 64 KiB.', 'too_large');
            return;
        }
        try {
            $body = is_string($raw) ? json_decode($raw, !$batch, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        if ($batch ? !($body instanceof \stdClass) : (!is_array($body) || ($body !== [] && array_is_list($body)))) {
            synthApiRefuse(400, 'Send a JSON object of the fields to change', 'invalid');
            return;
        }
        try {
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $result = $batch
                ? \Synth\Managers\ActionsManager\ActionOverrides::switchFamily($body, $scope === 'narrator')
                : \Synth\Managers\ActionsManager\ActionOverrides::apply(rawurldecode(substr($route, strlen('edit/action-catalog/'))), $body, $scope === 'narrator');
        } catch (\Synth\Managers\ActionsManager\ActionOverrideRefused $refused) {
            $status = match ($refused->reason) {
                'not_found' => 404,
                'name_taken', 'stale_revision' => 409,
                'unavailable' => 503,
                'failed' => 500,
                default => 400,
            };
            synthApiRefuse($status, $refused->getMessage(), $refused->reason);
            return;
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'action-catalog', 'override failed: ' . get_class($error));
            synthApiRefuse(500, 'The action could not be changed.', 'internal');
            return;
        }
        synthApiSend(200, ['ok' => true] + $result);
        return;
    }
    $allowed = $route === 'edit/action-catalog/actor' ? ['name', 'scope'] : [];
    foreach ($_GET as $name => $value) {
        if (!in_array($name, $allowed, true) || !is_string($value)) {
            synthApiRefuse(400, 'Unknown or repeated query option: ' . (is_string($name) ? $name : '?'), 'unknown_parameter');
            return;
        }
    }
    $actor = trim((string) ($_GET['name'] ?? ''));
    $scope = (string) ($_GET['scope'] ?? 'npc');
    if ($route === 'edit/action-catalog/actor'
        && ($actor === '' || strlen($actor) > 128 || !mb_check_encoding($actor, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $actor) === 1
            || !in_array($scope, ['npc', 'follower', 'narrator'], true))) {
        synthApiRefuse(400, 'Give an NPC name (up to 128 characters) and a scope of npc, follower or narrator.', 'invalid');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $answer = $route === 'edit/action-catalog' ? ActionCatalog::page() : ActionCatalog::forActor($actor, $scope);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'action-catalog', $route . ' read failed: ' . get_class($error));
        synthApiRefuse(503, 'The action catalog could not be read right now.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $answer);
})((string) $route, (string) $method);
