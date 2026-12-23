<?php

/**
 * The stock Interact recipes (managers/InteractManager/InteractCompositionEditor); included by routes.php.
 *
 * - GET  edit/interact-compositions              every recipe with its default, stored and effective values
 * - GET  edit/interact-compositions/{id}         one recipe, such as synth:mend
 * - PUT  edit/interact-compositions/{id}         {expected_revision, set, clear}
 * - POST edit/interact-compositions/{id}/reset   {expected_revision}
 * - POST edit/interact-compositions/batch        {changes: [...]}, all or none
 *
 * Gates as the Action Catalog: the management guard for every request; a write also needs LocalAccess, the browser guard
 * for writes and "X-Synth-Request: edit-api". A refused write answers 409 with the recipe as it stands.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';

use Synth\Managers\InteractManager\InteractCompositionEditor;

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
    $rest = substr($route, strlen('edit/interact-compositions'));
    $path = InteractCompositionEditor::readPath($rest === '' ? [] : array_map('rawurldecode', explode('/', substr($rest, 1))));
    if ($path === null) {
        synthApiRefuse(404, 'There is no such recipe.', 'not_found');
        return;
    }
    $methods = InteractCompositionEditor::methods($path);
    if (in_array('GET', $methods, true)) $methods[] = 'HEAD';
    if (!in_array($method, $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    $changes = null;
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        \Synth\Lib\RequestBody::limit(InteractCompositionEditor::MAX_BODY_BYTES);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $changes = InteractCompositionEditor::readBody(is_string($raw) ? $raw : false, $path);
        } catch (\InvalidArgumentException $error) {
            synthApiRefuse(400, $error->getMessage(), 'invalid');
            return;
        }
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $answer = InteractCompositionEditor::answer($path, $changes);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'interact-compositions', ($changes === null ? 'read' : 'write') . ' failed: ' . get_class($error));
        synthApiRefuse($changes === null ? 503 : 500, 'The Interact recipes are unavailable right now.', 'unavailable');
        return;
    }
    synthApiSend($answer['status'], $answer['body']);
})((string) $route, (string) $method);
