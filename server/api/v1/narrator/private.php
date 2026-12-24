<?php

/**
 * The private narrator library of the Narration page (managers/Narrator/PrivateNarratorLibrary, R13c); included by
 * routes.php.
 *
 * - GET  narrator/private  {"ready", "narrators": [...], "profiles": [...], "rosters": [...], "retired": [...], "max"}: the live
 *        narrators, newest revision first, with their recent revisions, and the narrators retired most recently.
 * - POST narrator/private  {csrf_token, definition_id?, expected_revision?, name, personality, background, style, voice, profile_id, behaviour?}: a new
 *        narrator, or a new revision of definition_id with its required expected_revision -> {"definition_id", "revision_id"}.
 *        Creating new legacy talking objects (scope='object') is retired in favour of Item NPCs.
 *        Without behaviour (managers/Narrator/NarratorBehaviour) an edit keeps the previous revision's.
 * - POST narrator/private/import  {csrf_token, file}: creates every narrator of a narrator export (1 MiB at most), or none
 *        -> {"created": [definition ids], "unmatched": [names whose profile was not found]}.
 * - POST narrator/private/{definition_id}/retire  {csrf_token, expected_revision}: retires one narrator.
 * - POST narrator/private/{definition_id}/offer queues a switch or revision for in-game approval.
 * - POST narrator/private/conversation saves guest preferences against the displayed roster and revision; automatic
 *        ('lead', the default, or 'decide') says who makes the chorus's automatic comments.
 * 400 for an invalid field, 409 when the library refuses the change (full, retired, tables missing); nothing is written then.
 *
 * Gates: the management guard (allowed host, same-origin) for every method; a POST also takes the edit API's write gate
 * (LocalAccess and "X-Synth-Request: edit-api") and the dashboard session token. Answers are never cached; a failure logs
 * only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\Narrator\PrivateNarratorLibrary;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $retireId = preg_match('#^narrator/private/([^/]+)/retire$#D', $route, $match) === 1 ? $match[1] : null;
    $offerFor = preg_match('#^narrator/private/([^/]+)/offer$#D', $route, $match) === 1 ? $match[1] : null;
    $isImport = $route === 'narrator/private/import';
    $isWrite = $method === 'POST';
    if (PHP_SAPI !== 'cli' && (synthManagementRequestRefusal($_SERVER, 'browser', $isWrite) !== null || ($isWrite && (
        !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')))) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }
    $body = [];
    if ($isWrite) {
        \Synth\Lib\RequestBody::limit($isImport ? PrivateNarratorLibrary::IMPORT_MAX_BYTES + 1024 : 131072);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, $isImport ? 7 : 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        $allowed = match (true) {
            $isImport => ['csrf_token', 'file'],
            $retireId !== null => ['csrf_token', 'expected_revision'],
            $offerFor !== null => ['csrf_token', 'playthrough_id', 'state_id', 'revision_id', 'switch'],
            $route === 'narrator/private/conversation' => ['csrf_token', 'playthrough_id', 'state_id', 'revision', 'included', 'chance', 'limit', 'automatic'],
            $route === 'narrator/private/dynamic-profile' => ['csrf_token', 'playthrough_id', 'state_id', 'definition_id', 'enabled', 'fields', 'revision'],
            default => ['csrf_token', 'definition_id', 'expected_revision', 'profile_id', 'scope', 'object_hint', 'narrator_actions_enabled', 'behaviour', ...array_keys(PrivateNarratorLibrary::FIELDS)],
        };
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== []) {
            synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $allowed) . '.', 'bad_body');
            return;
        }
        if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        session_write_close();
        unset($body['csrf_token']);
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        if (!$isWrite) {
            synthApiSend(200, ['ok' => true] + PrivateNarratorLibrary::read());
            return;
        }
        if ($route === 'narrator/private/conversation') {
            synthApiSend(200, ['ok' => true, 'revision' => PrivateNarratorLibrary::conversation($body)]);
            return;
        }
        if ($route === 'narrator/private/dynamic-profile') {
            synthApiSend(200, ['ok' => true] + PrivateNarratorLibrary::dynamicProfile($body));
            return;
        }
        if ($isImport) {
            synthApiSend(200, ['ok' => true] + PrivateNarratorLibrary::import($body['file'] ?? null));
            return;
        }
        if ($offerFor !== null) {
            synthApiSend(200, ['ok' => true, 'offer_id' => PrivateNarratorLibrary::offer($offerFor, $body)]);
            return;
        }
        if ($retireId !== null) {
            PrivateNarratorLibrary::retire($retireId, $body['expected_revision'] ?? null);
            synthApiSend(200, ['ok' => true, 'definition_id' => $retireId]);
            return;
        }
        $definitionId = $body['definition_id'] ?? null;
        if ($definitionId !== null && !is_string($definitionId)) {
            throw new \InvalidArgumentException('definition_id must be text or null.');
        }
        $normalizedId = $definitionId === '' ? null : $definitionId;
        if ($normalizedId === null && ($body['scope'] ?? null) === 'object') {
            throw new \InvalidArgumentException('Talking objects have been retired in favour of Item NPCs. Create an Item NPC in game or manage Item NPCs under SYNTH NPCs.');
        }
        [$id, $revisionId] = PrivateNarratorLibrary::save($normalizedId, $body);
        synthApiSend(200, ['ok' => true, 'definition_id' => $id, 'revision_id' => $revisionId]);
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\DomainException $refused) {
        synthApiRefuse(409, $refused->getMessage(), 'conflict');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'narrator', 'private library ' . strtolower($method) . ' failed: ' . get_class($error));
        synthApiRefuse(500, $isWrite ? 'The private narrator change failed; nothing was saved.' : 'The private narrators could not be read.', 'internal');
    }
})((string) $route, (string) $method);
