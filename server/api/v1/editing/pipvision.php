<?php

declare(strict_types=1);

/**
 * Serves /api/v1/edit/pipvision/{id}: changing or deleting one PipVision capture from the Roleplay page's gallery
 * (managers/VisualContext/PipVisionGallery).
 *
 * - PATCH  edit/pipvision/{id}  {"description"?, "locked"?, "active"?}; a native capture's description is
 *                               refused (400), only its flags change.
 * - DELETE edit/pipvision/{id}  removes the capture and its legacy picture file.
 * - POST   edit/pipvision/{id}/portrait     {"npc_id"}: Use as portrait; {"ok", "media_id"}.
 * - POST   edit/pipvision/{id}/appearance   {"npc_id"}: Describe appearance, one call to the PipVision vision connector;
 *                                           {"ok", "description", "worn", "stored"} (stored false: the NPC's look is locked).
 * - POST   edit/pipvision/{id}/place-look   {}: the description becomes its place's authored, locked look.
 * 404 for an unknown capture. Gates, before the runtime boots: a direct loopback peer, the dashboard's host and
 * same-origin checks, and "X-Synth-Request: edit-api" (the edit API's write guards). Answers are never cached.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\VisualContext\PipVisionGallery;

(static function () use ($route, $method): void {
    $action = preg_match('#/(portrait|appearance|place-look)$#D', (string) $route, $found) === 1 ? $found[1] : null;
    $allowed = $action === null ? ['PATCH', 'DELETE'] : ['POST'];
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
    $idText = substr((string) $route, strlen('edit/pipvision/'), $action === null ? null : -(strlen($action) + 1));
    if (preg_match('/\A[1-9][0-9]{0,17}\z/', $idText) !== 1) {
        synthApiRefuse(404, 'No such capture', 'not_found');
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
        // Keep as place look takes an empty object, which decodes to an empty list.
        if (!is_array($body) || (array_is_list($body) && ($body !== [] || $action !== 'place-look'))) {
            synthApiRefuse(400, 'Send a JSON object', 'invalid');
            return;
        }
    }

    $npcId = 0;
    if ($action === 'place-look' && $body !== []) {
        synthApiRefuse(400, 'Send an empty JSON object', 'invalid');
        return;
    }
    if ($action === 'portrait' || $action === 'appearance') {
        $npcId = $body['npc_id'] ?? null;
        if (array_keys($body) !== ['npc_id'] || !is_int($npcId) || $npcId < 1) {
            synthApiRefuse(400, 'Send {"npc_id": the NPC id}', 'invalid');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false, 'load_itt_connector' => $action === 'appearance']);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $gallery = new PipVisionGallery(dirname(__DIR__, 3));
        $id = (int) $idText;
        $answer = match ($action) {
            null => ($method === 'PATCH' ? $gallery->edit($id, $body) : $gallery->delete($id)) ? [] : null,
            'portrait' => ($media = $gallery->usePortrait($id, $npcId)) === null ? null : ['media_id' => $media],
            'appearance' => $gallery->describeAppearance($id, $npcId),
            'place-look' => $gallery->keepPlaceLook($id) ? [] : null,
        };
        if ($answer === null) {
            synthApiRefuse(404, 'No such capture', 'not_found');
            return;
        }
        synthApiSend(200, ['ok' => true] + $answer);
    } catch (\InvalidArgumentException $error) {
        synthApiRefuse(400, $error->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        if ($action === 'appearance' && $error instanceof \RuntimeException) {
            // Only synthIttDescribe's own messages (no connector, unsupported driver, empty answer) are shown; a provider's
            // error text is logged by class only, as it may echo its request.
            $message = $error->getMessage();
            $own = str_starts_with($message, 'No PipVision ITT') || str_starts_with($message, 'PipVision ITT');
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'roleplay', 'pipvision appearance failed: ' . get_class($error));
            synthApiRefuse(502, $own ? $message . '.' : 'The vision connector could not describe this capture.', 'provider_failed');
            return;
        }
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'pipvision edit failed: ' . get_class($error));
        synthApiRefuse(500, 'The capture could not be changed', 'internal');
    }
})();
