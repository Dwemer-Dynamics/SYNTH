<?php

declare(strict_types=1);

/**
 * Serves /api/v1/edit/memory-edits: memory administration for the Memories page and local tools.
 *
 * - GET  edit/memory-edits[?before=<audit id>]  what the memory chain still has to do, and the newest recorded changes.
 * - POST edit/memory-edits                      one action, as a JSON object with "action":
 *     forget | restore     {"store": "legacy"|"native", "ids": [...]}
 *     edit                 {"id": n, "revision": n, "fields": {"summary"?, "tags"?, "companions"?}} (legacy store)
 *     undo                 {"audit_id": n}
 *     sync                 {} wakes the memory workers
 *     digest.legacy        {"npc_name": "..."} rebuilds a legacy NPC's middle-term digest
 *     digest.plan          {"scope": {session_id, generation, context_sequence, actor_identity_id, narrative_id}}
 *     digest.rebuild       {"scope": {... as above, expected_revision, expected_plan_sha256, approval_token}}
 *     delete_summaries     {"confirm": "DELETE ALL MEMORY SUMMARIES"} -> {"deleted"}; every summary memory, not undoable
 *
 * Gates, all before the runtime boots: the peer must be this machine (no forwarding header), the request must pass the
 * dashboard's host and same-origin checks, and a POST must carry "X-Synth-Request: memory-admin", which no cross-site
 * form can send. Answers carry fixed messages, never exception text or memory contents beyond what the caller sent.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\MemoryManager\MemoryEditor;
use Synth\Managers\MemoryManager\MemoryEditRefused;
use Synth\Managers\MemoryManager\MemorySync;

(static function () use ($method): void {
    $isWrite = $method === 'POST';
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
        header('Allow: GET, HEAD, POST');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    if (PHP_SAPI !== 'cli') {
        if (!\Synth\Lib\LocalAccess::isDirectLoopbackClient($_SERVER)
            || synthManagementRequestRefusal($_SERVER, 'browser', $isWrite) !== null
            || ($isWrite && ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'memory-admin')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }

    $body = [];
    if ($isWrite) {
        \Synth\Lib\RequestBody::limit(262144);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        if (!is_array($body) || !is_string($body['action'] ?? null)) {
            synthApiRefuse(400, 'Send a JSON object with an action', 'invalid');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        $db = \Synth\Bootstrap::db();
        $channel = PHP_SAPI === 'cli' ? 'cli' : 'web';
        $remote = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? substr($_SERVER['REMOTE_ADDR'], 0, 64) : null;
        $editor = new MemoryEditor($db, $channel, $remote);
        $sync = new MemorySync($db, $channel, $remote);

        if (!$isWrite) {
            $before = $_GET['before'] ?? null;
            $before = is_string($before) && preg_match('/^[1-9][0-9]{0,17}$/D', $before) === 1 ? (int) $before : null;
            synthApiSend(200, ['ok' => true, 'status' => $sync->status(), 'history' => $editor->history(50, $before)]);
            return;
        }

        $int = static fn (mixed $value): int => is_int($value) ? $value
            : (is_string($value) && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $value) === 1 ? (int) $value : -1);
        $result = match ($body['action']) {
            'forget' => $editor->forget((string) ($body['store'] ?? ''), is_array($body['ids'] ?? null) ? array_values($body['ids']) : []),
            'restore' => $editor->restore((string) ($body['store'] ?? ''), is_array($body['ids'] ?? null) ? array_values($body['ids']) : []),
            'edit' => $editor->edit($int($body['id'] ?? null), $int($body['revision'] ?? null), is_array($body['fields'] ?? null) ? $body['fields'] : []),
            'undo' => $editor->undo($int($body['audit_id'] ?? null)),
            'sync' => ['woken' => $sync->syncNow()],
            'digest.legacy' => $sync->rebuildLegacyDigest(is_string($body['npc_name'] ?? null) ? $body['npc_name'] : ''),
            'digest.plan' => ['plan' => $sync->planNativeDigest(is_array($body['scope'] ?? null) ? $body['scope'] : [])],
            'digest.rebuild' => $sync->rebuildNativeDigest(is_array($body['scope'] ?? null) ? $body['scope'] : []),
            'delete_summaries' => $editor->deleteAllSummaries(is_string($body['confirm'] ?? null) ? $body['confirm'] : ''),
            default => throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Unknown action.'),
        };
        synthApiSend(200, ['ok' => true] + $result);
    } catch (MemoryEditRefused $refused) {
        $status = match ($refused->reason) {
            MemoryEditRefused::NOT_FOUND => 404,
            MemoryEditRefused::CONFLICT, MemoryEditRefused::ALREADY_UNDONE => 409,
            MemoryEditRefused::UNSUPPORTED => 422,
            default => 400,
        };
        synthApiRefuse($status, $refused->getMessage(), $refused->reason);
    } catch (\Throwable $error) {
        if (class_exists('Logger')) {
            \Logger::error('[memory-edits] ' . $error::class);
        }
        synthApiRefuse(500, 'Memory administration failed', 'internal');
    }
})();
