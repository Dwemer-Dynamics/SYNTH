<?php

declare(strict_types=1);

/**
 * Serves the writes of the World Knowledge library page (managers/WorldKnowledgeManager/WorldKnowledgeLibrary). The page
 * reads its rows through the generic entity worldknowledge-article (GET /edit/worldknowledge-article); these routes add
 * the article rules the generic editor does not run (topic and alias normalisation, stock replacement, recoverable
 * removal and the search vector).
 *
 * - POST edit/worldknowledge-library                  saves one article. Body: origin (the entry_id edited, or absent for a
 *        new article), topic, aliases, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category.
 *        Answers {entry_id, mode: created|replaced|updated, rejected_aliases}.
 * - POST edit/worldknowledge-library/{entry_id}/remove   takes one of your articles out of use; it can be recovered.
 * - POST edit/worldknowledge-library/{entry_id}/recover  puts a removed article of yours back into use.
 *
 * Gates (the P09a edit API conventions): the dashboard's management guard (allowed host, same-origin), LocalAccess::allows()
 * (a web-server login, or a loopback peer naming this machine), the header "X-Synth-Request: edit-api" and an
 * application/json object body of at most 256 KiB, all checked before the body is read. Answers are never cached and carry
 * fixed texts; a failure logs only its exception class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Editor\EditError;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeLibrary;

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
    $parts = array_map('rawurldecode', explode('/', (string) $route));
    $action = $parts[3] ?? null;
    if (!(count($parts) === 2 || (count($parts) === 4 && in_array($action, ['remove', 'recover'], true)))) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    if ($method !== 'POST') {
        header('Allow: POST');
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }

    $limit = 262144;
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
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    if (!is_array($body) || ($body !== [] && array_is_list($body)) || !str_starts_with(ltrim((string) $raw), '{')) {
        synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $library = new WorldKnowledgeLibrary(\Synth\Core\DbManager\Dao\WorldknowledgeArticleDao::current(\Synth\Bootstrap::db()));
        if ($action === null) {
            synthApiSend(200, ['ok' => true] + $library->save($body));
            return;
        }
        if ($body !== []) {
            throw EditError::invalid('Send an empty JSON object.', 'bad_body');
        }
        $action === 'remove' ? $library->remove($parts[2]) : $library->recover($parts[2]);
        synthApiSend(200, ['ok' => true, 'entry_id' => (int) $parts[2], 'active' => $action === 'recover']);
    } catch (EditError $refused) {
        synthApiRefuse($refused->getStatus(), $refused->getMessage(), $refused->errorCode());
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'world knowledge library write failed: ' . get_class($error));
        synthApiRefuse(500, 'The article could not be saved. A change may or may not have been stored.', 'edit_failed');
    }
})();
