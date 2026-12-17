<?php

// Dispatch guarded faction list and edit requests to the dashboard editor.

declare(strict_types=1);

use Synth\Managers\FactionManager\FactionEditor;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!isset($route, $method)) {
    // Run on its own (not through api/index.php): there is nothing here.
    http_response_code(404);
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $read = $route === 'edit/factions';
    $bulk = $route === 'edit/factions/bulk';
    if (!$read && !$bulk && !preg_match('#\Aedit/factions/([a-f0-9]{64})\z#', $route, $matches)) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $allowed = $read ? ['GET'] : ($bulk ? ['POST'] : ['PATCH']);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if (!$read && $_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }
    if (!$read) {
        if (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $limit = FactionEditor::MAX_BODY_BYTES;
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
    }
    try {
        $input = $read ? FactionEditor::readListQuery($_GET)
            : ($bulk ? FactionEditor::readBulk($raw) : FactionEditor::readPatch($raw));
    } catch (InvalidArgumentException $error) {
        synthApiRefuse(400, $error->getMessage(), 'invalid_input');
        return;
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false, 'load_general_settings' => false, 'load_stt_connector' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $editor = new FactionEditor();
        synthApiSend(200, ['ok' => true] + ($read ? $editor->page($input)
            : ['updated' => $editor->save($bulk ? null : $matches[1], $input)]));
    } catch (OutOfBoundsException) {
        synthApiRefuse(404, 'Faction no longer available.', 'unknown_faction');
    } catch (DomainException) {
        synthApiRefuse(409, 'Factions changed. Reload and review the current values.', 'list_changed');
    } catch (Throwable) {
        synthApiRefuse(500, 'Unable to complete the faction request. Refresh before retrying.', 'edit_failed');
    }
})();
