<?php

declare(strict_types=1);

/**
 * Entry point of the version one API (`/api/v1/<route>`), the chevo-shaped surface beside the legacy root
 * scripts. It resolves the route and method, then includes `routes.php`, which picks an `api/v1/<area>/`
 * handler. Handlers are thin adapters that call the existing implementation; the root entry points
 * (`main.php`, ...) and the game endpoint classes keep working unchanged and answer the same way.
 *
 * Served by Apache through the rewrite in `.htaccess`, by `router.php` for the development server, or
 * directly as `/api/index.php/v1/<route>`. Everything here runs in global scope on purpose: the legacy
 * scripts the handlers include read runtime globals.
 */

/**
 * Sends a JSON answer in the same envelope the legacy entry points use for refusals.
 *
 * @param array<string, mixed> $body
 */
function synthApiSend(int $status, array $body): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}

/** Sends a generic refusal; the text never carries internal detail. */
function synthApiRefuse(int $status, string $error, string $code = ''): void
{
    $body = ['schema' => 'synth.error.response.v1', 'ok' => false, 'error' => $error];
    if ($code !== '') {
        $body['code'] = $code;
    }
    synthApiSend($status, $body);
}

$synthApiPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$synthApiPath = is_string($synthApiPath) ? $synthApiPath : '/';
if (preg_match('#/api/(?:index\.php/)?v1(?:/(.*))?$#', $synthApiPath, $synthApiMatch) !== 1) {
    synthApiRefuse(404, 'Route not found');
    return;
}
$route = trim((string) ($synthApiMatch[1] ?? ''), '/');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
unset($synthApiPath, $synthApiMatch);

// A body is bounded before any handler reads it: a missing Content-Length answers 411 and one above the route's
// limit 413. A multipart recording is not readable from php://input, so its declared length is the guard; JSON
// routes also read through Synth\Lib\RequestBody, which never pulls more than the limit from the connection.
require_once dirname(__DIR__) . '/lib/autoload.php';
require_once dirname(__DIR__) . '/lib/RequestBody.php';

// Keep the Core header and private turns outside extension hooks.
if (preg_match('#^assistant/(?:pair|ask|poll|disconnect|tool)$#D', $route)) {
    require __DIR__ . '/v1/assistant/relay.php';
    return;
}

// The MCP endpoint answers before the extension hooks below, so no extension filter reads an agent's calls or the data
// they return, and no extension can answer in its place (managers/McpAdapter/README.md).
if ($route === 'mcp') {
    require __DIR__ . '/v1/mcp.php';
    return;
}

// Settings reads and edits must never reach app.boot or extension request/response filters.
if (preg_match('#^extensions/[^/]*/settings(?:/|$)#D', $route)) {
    require __DIR__ . '/v1/extension-settings.php';
    return;
}

// Extension management routes (list/summary/sync, scan, enable/disable, icon) must never reach app.boot
// or extension request/response filters, so no extension can block its own disable or tamper with sync/summary.
if ($route === 'extensions' || str_starts_with($route, 'extensions/')) {
    require __DIR__ . '/v1/extensions.php';
    return;
}

$synthApiBodyLimits = [
    'speech/transcribe' => 16777216 + 65536, // a 16 MiB recording plus multipart framing
    'narrator/transcribe' => 16777216 + 65536, // the private narrator's recording, bounded like speech/transcribe
    'context/exchange' => 2048,
    'context/history' => 1024,               // a history.read request
    'context/history-delete' => 1024,        // a history.delete request: at most 50 ids
    'context/history-recent-delete' => 2048,
    'diary/page' => 1024,
    'diary/audio' => 4096,
    'narrator-diary/book' => 512,
    'narrator-diary/settings' => 512,
    'narrator-diary/preview' => 512,
    'narrator-diary/request' => 512,
    'character/creator' => 65536,           // a character.creator request: one creator form or recipe
    'bgl/page' => 1024,
    'bgl/action' => 1024,
    'bgl/map' => 1024,
    'bgl/map-tiles' => 3145728,              // at most 8 JPEG terrain tiles (3 MiB)
    'bgl/nav-graph' => 8388608,              // uploaded Background Life navmesh graph (8 MiB)
    'health/llm' => 64,                      // Home's reply-model batch test ({})
    'narrator/native' => 49152,              // a narrator save: four text fields of at most 4000 characters
    'settings/favorites' => 512,
    'settings/globals' => 1024,
    'settings/catalog' => 65536,
    'settings/star' => 1024,
    'settings/profiles' => 32768,            // NPC editor saves (profile editor 8 KiB); inspection and models stay within 1 KiB
    'settings/known' => 1024,
    'dialogue/profile' => 20480,
    'dialogue/suggestions' => 4096,
    'dialogue/scene-note' => 4096,           // a scene.note request: a note of at most 500 characters
    'npc/view' => 1024,                      // an npc.view.read request
    'npc/silent-line' => 4096,               // a synth.npc_voice.silent_line.v1 document: a line of at most 1000 bytes
    'vision/describe' => 1048576,            // a visual-context event; the image itself goes to media.php
    'voice/preview.php' => 4096,
    'voice/samples.php' => 4096,
    'tts/fillers' => 2048,
    'tts/voice-preview' => 4096,
    'tts/voice-sample' => 4096,
    'music/connector-test' => 1024,
    'music/songs' => 1024,
    'tts/voice-samples' => 4096,
    'tts/voice-sample-audio' => 4096,
    'tts/voice-samples/upload' => 67108864 + 65536, // TTS Studio's sample upload: 64 MiB of .wav or .zip plus multipart framing
    'library/npcbio/import/review' => 8388608 + 65536,       // a library page's CSV import: one 8 MiB file plus multipart framing
    'library/items/import/review' => 8388608 + 65536,
    'library/worldknowledge/import' => 8388608 + 65536,
    'messages/ack' => 16384,                 // a synth.message.ack.v1 document: at most 64 request and 64 message ids
    'spectator/sync' => 1024,                // a synth.spectator.sync.v1 document
    'items/describe' => 16384,               // a synth.item.describe.v1 document: item text of at most 1000 characters
    'player/menu-voice' => 4096,             // a synth.player_voice.menu_line.v1 document: a line of at most 1000 bytes
    'interact/plan' => 32768,                // an interact free-text plan request (at most 32 KiB)
    'interact/runs' => 4096,                 // an interact composition run admission request
    'interact/run' => 4096,                  // alias for interact/runs
    'interact/receipt' => 4096,              // an interact per-step receipt report
];
// An extension route takes a small JSON object (api/v1/ext.php); a DELETE without a body is fine.
if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && str_starts_with($route, 'ext/')) {
    $synthApiBodyStatus = \Synth\Lib\RequestBody::refusalStatus($_SERVER, 65536);
    if ($synthApiBodyStatus !== null) {
        synthApiRefuse($synthApiBodyStatus, $synthApiBodyStatus === 411 ? 'Content-Length is required' : 'The request body is too large',
            $synthApiBodyStatus === 411 ? 'length_required' : 'too_large');
        return;
    }
    \Synth\Lib\RequestBody::limit(65536);
}
if ($method === 'POST' && isset($synthApiBodyLimits[$route])) {
    $synthApiBodyStatus = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $synthApiBodyLimits[$route]);
    if ($synthApiBodyStatus !== null) {
        synthApiRefuse(
            $synthApiBodyStatus,
            $synthApiBodyStatus === 411 ? 'Content-Length is required' : 'The request body is too large',
            $synthApiBodyStatus === 411 ? 'length_required' : 'too_large'
        );
        return;
    }
    \Synth\Lib\RequestBody::limit($synthApiBodyLimits[$route]);
}

if ($route === 'edit/factions' || str_starts_with($route, 'edit/factions/')) {
    require __DIR__ . '/v1/editing/factions.php';
    return;
}

// Keep deletion tickets, private scene notes, profile edits, acknowledgements and the Spectator binding out of extension filters.
if (in_array($route, ['settings/star', 'player/portrait', 'player/portrait/thumbnails', 'player/portrait/status', 'player/diary', 'edit/npc/portrait/status'], true)) {
    require __DIR__ . '/routes.php';
    return;
}
if (in_array($route, ['context/exchange', 'context/preview', 'context/history-recent-delete', 'dialogue/suggestions', 'dialogue/scene-note', 'dialogue/profile', 'diary/page', 'diary/audio', 'narrator-diary/book', 'narrator-diary/settings', 'narrator-diary/preview', 'narrator-diary/request', 'character/creator', 'bgl/page', 'bgl/action', 'bgl/map', 'bgl/nav-graph', 'narrator/native', 'settings/globals', 'settings/catalog', 'settings/favorites', 'settings/profiles', 'settings/known', 'spectator/sync', 'tts/fillers', 'interact/config', 'interact/compositions', 'interact/plan', 'interact/runs', 'interact/run', 'interact/receipt'], true)) {
    require __DIR__ . '/routes.php';
    return;
}

// Extension hooks (API 1.1): app.boot, api.request (may answer instead of routing) and api.response (may change a JSON answer).
// With no extension enabled each costs one is_file() check and nothing else runs.
require_once dirname(__DIR__) . '/managers/ExtensionManager/ExtensionManager.php';
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\Hooks;

ExtensionManager::publish(Hooks::APP_BOOT, ['entry_point' => 'api']);
if (ExtensionManager::wants(Hooks::API_REQUEST)) {
    $synthApiHook = ExtensionManager::filterHook(Hooks::API_REQUEST, ['method' => $method, 'route' => $route, 'respond' => null]);
    if (is_array($synthApiHook['respond'] ?? null)) {
        synthApiSend((int) $synthApiHook['respond']['status'], $synthApiHook['respond']['body']);
        return;
    }
}
// The response filter buffers the answer only for JSON routes that do not stream or answer early, and only when an
// extension listens. A stream (dialogue/request, user/input), npc/add and non-JSON answers pass through untouched.
if (ExtensionManager::wants(Hooks::API_RESPONSE)
    && !in_array($route, ['dialogue/request', 'user/input', 'npc/add'], true) && !str_starts_with($route, 'ext/')) {
    ob_start(static function (string $buffer) use ($route, $method): string {
        $type = '';
        foreach (headers_list() as $header) {
            if (stripos($header, 'Content-Type:') === 0) {
                $type = strtolower($header);
            }
        }
        $body = str_contains($type, 'application/json') ? json_decode($buffer, true) : null;
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            return $buffer;
        }
        $status = http_response_code() ?: 200;
        $result = ExtensionManager::filterHook(Hooks::API_RESPONSE, ['method' => $method, 'route' => $route, 'status' => $status, 'body' => $body]);
        if ($result['status'] !== $status) {
            http_response_code($result['status']);
        }
        return $result['body'] === $body ? $buffer : json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    });
}

require __DIR__ . '/routes.php';
return;
