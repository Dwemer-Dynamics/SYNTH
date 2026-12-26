<?php

declare(strict_types=1);

/**
 * Lightweight, context-sequence-free NPC portrait status read for native AutoPortraits:
 *   GET /api/v1/edit/npc/portrait/status?playthrough=<id>&actor=<0x...>&plugin=<Fallout4.esm>
 *
 * Answers HTTP 200 {ok, has_portrait, image_id, refresh, registered} for any valid placed actor, even if the NPC has
 * no profile revision or core_npc row yet (never HTTP 409). Mirrors /api/v1/player/portrait/status access rules:
 * direct loopback clients or requests passing the management browser guard, GET/HEAD only, Cache-Control: no-store.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Dao\ActorIdentityDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Managers\VisualContext\PlayerPortraitMeta;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    if ($route !== 'edit/npc/portrait/status') {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }

    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }

    if (PHP_SAPI !== 'cli' && (
        (!LocalAccess::isDirectLoopbackClient($_SERVER)
            && !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts()))
        || synthManagementRequestRefusal($_SERVER, 'browser') !== null
    )) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    if (array_diff_key($_GET, ['playthrough' => true, 'actor' => true, 'plugin' => true]) !== []) {
        synthApiRefuse(400, 'Invalid query parameter.', 'unknown_parameter');
        return;
    }

    $playthrough = is_string($_GET['playthrough'] ?? null) ? trim($_GET['playthrough']) : '';
    $actor = is_string($_GET['actor'] ?? null) ? trim($_GET['actor']) : '';
    $plugin = is_string($_GET['plugin'] ?? null) ? trim($_GET['plugin']) : '';

    if ($playthrough === '' || !PlayerPortraitMeta::validId($playthrough)) {
        synthApiRefuse(400, 'Invalid playthrough.', 'invalid');
        return;
    }
    if (preg_match('/\A0x(?!00000000)[0-9A-Fa-f]{8}\z/', $actor) !== 1 || strtoupper(substr($actor, 2, 2)) === 'FF') {
        synthApiRefuse(400, 'Invalid actor.', 'invalid');
        return;
    }
    if ($plugin === '' || strlen($plugin) > 255 || preg_match('~^[^/\\\\\x00-\x1f]+\.es[mpl]$~iD', $plugin) !== 1) {
        synthApiRefuse(400, 'Invalid plugin.', 'invalid');
        return;
    }

    $normalizedActor = '0x' . strtoupper(substr($actor, 2));
    $root = dirname(__DIR__, 3);

    try {
        synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());

        $identityId = ActorIdentityDao::current()->findFo4IdentityId($normalizedActor, $plugin, $playthrough);
        $npc = $identityId !== null ? NpcDao::current()->rowByActorIdentity((int) $identityId) : null;

        $registered = $npc !== null;
        $imageId = '';
        $refresh = false;

        if ($npc !== null) {
            $metaRaw = $npc['metadata'] ?? null;
            $meta = is_array($metaRaw)
                ? $metaRaw
                : (is_string($metaRaw) && is_array($decoded = json_decode($metaRaw, true)) ? $decoded : []);

            $portraitMedia = is_string($meta['portrait_media_id'] ?? null) ? trim($meta['portrait_media_id']) : '';
            $portraitFile = is_string($meta['portrait'] ?? null) ? trim($meta['portrait']) : '';
            if ($portraitMedia !== '') {
                $imageId = $portraitMedia;
            } elseif ($portraitFile !== '') {
                $imageId = $portraitFile;
            }
            $refresh = ($meta['portrait_refresh_requested'] ?? false) === true;
        }

        synthApiSend(200, [
            'ok' => true,
            'has_portrait' => $imageId !== '',
            'image_id' => $imageId,
            'refresh' => $refresh,
            'registered' => $registered,
        ]);
    } catch (\Throwable $error) {
        Logger::log(Logger::ERROR, 'pipvision', 'npc portrait status failed: ' . get_class($error));
        synthApiRefuse(503, 'NPC portrait status is unavailable.', 'unavailable');
    }
})((string) $route, (string) $method);
