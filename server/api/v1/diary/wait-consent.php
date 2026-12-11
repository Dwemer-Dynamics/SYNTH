<?php

declare(strict_types=1);

/**
 * Serves /api/v1/diary/wait-consent: the player's standing consent for automatic NPC diaries after a wait or a sleep.
 *
 * - POST diary/wait-consent         {"npc_id", "scope"?}  what a grant would bind (connector label, driver, host, model and the
 *                                                         consent_fingerprint) and whether one holds.
 * - POST diary/wait-consent/grant   {"npc_id", "scope"?, "consent_fingerprint", "consent": true}
 * - POST diary/wait-consent/revoke  {"npc_id", "scope"?}
 * "scope" is party_wait (default), nearby_wait or nearby_sleep.
 *
 * Gates, before the runtime boots: the peer must be this machine (no forwarding header), the request must pass the dashboard's
 * host and same-origin checks, and it must carry "X-Synth-Request: wait-consent", which no cross-site form can send. Answers carry
 * fixed messages; the connector URL is reduced to its host and no key is ever returned.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\Diary\DiaryConsent;
use Synth\Managers\Diary\DiaryConsentRefused;
use Synth\Managers\Diary\DiaryConsentScope;

(static function () use ($route, $method): void {
    $operation = match ($route) {
        'diary/wait-consent' => 'status',
        'diary/wait-consent/grant' => 'grant',
        'diary/wait-consent/revoke' => 'revoke',
        default => null,
    };
    if ($operation === null) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    if ($method !== 'POST') {
        header('Allow: POST');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::isDirectLoopbackClient($_SERVER)
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'wait-consent')) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    \Synth\Lib\RequestBody::limit(16384);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $body = is_string($raw) ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    $npcId = is_array($body) ? ($body['npc_id'] ?? null) : null;
    if (is_string($npcId) && preg_match('/^[1-9][0-9]{0,9}$/D', $npcId) === 1) {
        $npcId = (int) $npcId;
    }
    if (!is_int($npcId) || $npcId < 1 || $npcId > 2147483647) {
        synthApiRefuse(400, 'Send a JSON object with npc_id', 'invalid');
        return;
    }

    try {
        $scope = DiaryConsentScope::fromExact($body['scope'] ?? DiaryConsentScope::PartyWait->value);
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        $consent = new DiaryConsent(\Synth\Bootstrap::db());
        $result = match ($operation) {
            'status' => $consent->status($npcId, $scope),
            'grant' => $consent->grant($npcId, $scope, $body['consent_fingerprint'] ?? null, $body['consent'] ?? null),
            'revoke' => $consent->revoke($npcId, $scope),
        };
        synthApiSend(200, ['ok' => true] + $result);
    } catch (DiaryConsentRefused $refused) {
        $status = match ($refused->reason) {
            DiaryConsentRefused::NOT_FOUND => 404,
            DiaryConsentRefused::CHANGED => 409,
            DiaryConsentRefused::NO_CONNECTOR => 422,
            default => 400,
        };
        synthApiRefuse($status, $refused->getMessage(), $refused->reason);
    } catch (\Throwable $error) {
        if (class_exists('Logger')) {
            \Logger::error('[wait-consent] ' . $error::class);
        }
        synthApiRefuse(500, 'Diary consent failed', 'internal');
    }
})();
