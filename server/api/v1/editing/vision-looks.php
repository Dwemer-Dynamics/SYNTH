<?php

declare(strict_types=1);

/**
 * Serves /api/v1/edit/looks/{id}: changing one stored description from PipVision Gallery’s Descriptions view
 * (managers/VisualContext/VisionLooks). No provider is called and no picture is read.
 *
 * - PATCH  edit/looks/{id}         {"authored": string|null, "locked": bool, "expected": updated_at as read} writes the
 *                                  authored text (blank for none) and the lock together; 409 when the look changed since.
 * - POST   edit/looks/{id}/forget  {} forgets the described text of an unlocked look so the next capture describes it
 *                                  again; the authored text and the lock stay. {"ok", "changed"}.
 * - DELETE edit/looks/{id}         removes the look.
 * 404 for an unknown look. Gates, before the runtime boots: a direct loopback peer, the dashboard's host and same-origin
 * checks, and "X-Synth-Request: edit-api" (the edit API's write guards). Answers are never cached.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\VisionLook;
use Synth\Managers\VisualContext\VisionLooks;

(static function () use ($route, $method): void {
    $forget = str_ends_with((string) $route, '/forget');
    $allowed = $forget ? ['POST'] : ['PATCH', 'DELETE'];
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::isDirectLoopbackClient($_SERVER)
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $idText = substr((string) $route, strlen('edit/looks/'), $forget ? -strlen('/forget') : null);
    if (preg_match('/\A[1-9][0-9]{0,17}\z/', $idText) !== 1) {
        synthApiRefuse(404, 'No such description', 'not_found');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options', 'unknown_parameter');
        return;
    }
    $body = [];
    if ($method !== 'DELETE') {
        \Synth\Lib\RequestBody::limit(65536);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) ? json_decode($raw, true, 4) : null;
        // Forget takes an empty object, which decodes to an empty list.
        if (!is_array($body) || ($forget ? $body !== [] : array_is_list($body))) {
            synthApiRefuse(400, $forget ? 'Send an empty JSON object' : 'Send a JSON object', 'invalid');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $looks = new VisionLooks();
        $id = (int) $idText;
        if (VisionLook::row($id) === null) {
            synthApiRefuse(404, 'No such description', 'not_found');
            return;
        }
        if ($forget) {
            synthApiSend(200, ['ok' => true, 'changed' => $looks->forget($id)]);
            return;
        }
        if ($method === 'DELETE') {
            synthApiSend(200, ['ok' => $looks->delete($id)]);
            return;
        }
        if (!$looks->edit($id, $body)) {
            synthApiRefuse(409, 'This description changed since you opened the page. Reload and try again.', 'changed');
            return;
        }
        synthApiSend(200, ['ok' => true]);
    } catch (\InvalidArgumentException $error) {
        synthApiRefuse(400, $error->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'look edit failed: ' . get_class($error));
        synthApiRefuse(500, 'The description could not be changed', 'internal');
    }
})();
