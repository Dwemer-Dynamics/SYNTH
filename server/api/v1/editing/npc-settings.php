<?php

declare(strict_types=1);

/**
 * Serves GET /api/v1/edit/npc/{id}/settings: what one NPC inherits, for the NPC editor (ui/assets/npcs.js), in the shape of
 * chevo's /edit/npc/{id}/settings read. Writes stay on the generic PATCH /edit/npc/{id} (dynamic_profile, metadata and
 * extended_data); this route only explains the values those overrides replace.
 *
 * Answer: {ok, npc_id, settings: {private_thoughts, recollections, auto_greeting, dynamic_profile, dynamic_profile_fields,
 * diary_overrides}, relationships}.
 * - private_thoughts: ConfigManager::explain(PRIVATE_THOUGHTS_ENABLED) for the NPC's extended_data and its profile's
 *   metadata (PrivateThoughts::enabledFor reads the same), plus `inherited`: the value without the NPC override.
 * - recollections: synth_middleterm_enabled()'s order: the NPC's middle_term_enabled, then the profile's
 *   MIDDLE_TERM_MEMORY_ENABLED, then the global one. auto_greeting: synthResolveAutoGreetingEnabled()'s order: the NPC's
 *   salutation_after_a_while, then the profile's SALUTATION_AFTER_A_WHILE, then off. Both carry `inherited` too.
 * - dynamic_profile and dynamic_profile_fields: the dynamic profile worker's own order (workers/Profiles/Native/
 *   dynamic_update_util.php): the NPC's dynamic_profile column, then the profile's DYNAMIC_PROFILE_ENABLED, then the
 *   global DYNAMIC_PROFILE; the NPC's metadata DYNAMIC_PROFILE_FIELDS, then the profile's.
 * - relationships: {playthrough_id, character_id} of the NPC's actor identity, the keys of the sentiments
 *   (`sentiments/{source}/player*`), schedules, and tasks routes, or null when the NPC has no identity.
 *
 * Gates: the edit API's read rules (the dashboard's management guard: allowed host, same-origin evidence); the path must name
 * one NPC id (404); GET or HEAD only (405). Answers are never cached and carry fixed texts; a failure logs only its class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/ConfigManager/ConfigManager.php';

use Synth\Core\DbManager\Dao\ActorIdentityDao;
use Synth\Core\DbManager\Dao\SpectatorPolicyDao;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\Npc;
use Synth\Managers\BglManager\BglRoster;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\Diary\NpcDiarySettings;
use Synth\Managers\PrivateThoughts\PrivateThoughts;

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
    $isWheelLookup = $route === 'edit/npc/wheel/settings';
    $isSpectator = $route === 'edit/npc/spectator/settings';
    $matchedId = null;
    if (!$isWheelLookup && !$isSpectator) {
        if (preg_match('#^edit/npc/([1-9][0-9]{0,9})/settings$#D', (string) $route, $match) !== 1 || (int) $match[1] > 2147483647) {
            synthApiRefuse(404, 'Route not found', 'not_found');
            return;
        }
        $matchedId = (int) $match[1];
    }

    if ($isWheelLookup) {
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD');
            synthApiRefuse(405, 'Method not allowed');
            return;
        }
    } elseif ($method !== 'GET' && $method !== 'HEAD' && $method !== 'PATCH') {
        header('Allow: GET, HEAD, PATCH');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }

    if (PHP_SAPI !== 'cli') {
        if ($method === 'PATCH') {
            if (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
                synthApiRefuse(403, 'Request not allowed', 'forbidden');
                return;
            }
        } elseif (synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }

    $object = static fn (mixed $value): array => is_array($value) ? $value
        : (is_string($value) && is_array($decoded = json_decode($value, true)) ? $decoded : []);
    // PrivateThoughts::truthy(): what the dialogue pipeline counts as on.
    $on = static fn (mixed $value): bool => $value === true || $value === 1
        || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true));

    $buildSettings = static function (array $npc) use ($object, $on): array {
        $profileMetadata = $npc['profile_metadata'];
        $npcMetadata = $object($npc['metadata'] ?? null);
        $config = ConfigManager::shared();

        $thoughtKey = PrivateThoughts::SETTING_KEY;
        $own = $object($npc['extended_data'] ?? null);
        $thoughts = $config->explain($thoughtKey, $profileMetadata, array_key_exists($thoughtKey, $own) && $own[$thoughtKey] !== '' ? [$thoughtKey => $own[$thoughtKey]] : null);
        $inherited = $config->explain($thoughtKey, $profileMetadata);

        $inheritedRecollections = isset($profileMetadata['MIDDLE_TERM_MEMORY_ENABLED'])
            ? ['value' => $on($profileMetadata['MIDDLE_TERM_MEMORY_ENABLED']), 'source' => 'profile']
            : ['value' => $on($config->effective('MIDDLE_TERM_MEMORY_ENABLED')), 'source' => 'global'];
        $recollections = array_key_exists('middle_term_enabled', $own)
            ? ['value' => $on($own['middle_term_enabled']), 'source' => 'npc'] : $inheritedRecollections;
        $inheritedGreeting = isset($profileMetadata['SALUTATION_AFTER_A_WHILE'])
            ? ['value' => $on($profileMetadata['SALUTATION_AFTER_A_WHILE']), 'source' => 'profile'] : ['value' => false, 'source' => 'default'];
        $greeting = !in_array($own['salutation_after_a_while'] ?? null, [null, ''], true)
            ? ['value' => $on($own['salutation_after_a_while']), 'source' => 'npc'] : $inheritedGreeting;

        if ($npc['dynamic_profile'] !== null) {
            $dynamic = ['value' => (bool) $npc['dynamic_profile'], 'source' => 'npc'];
        } elseif (($profileMetadata['DYNAMIC_PROFILE_ENABLED'] ?? null) == 1) {
            $dynamic = ['value' => true, 'source' => 'profile'];
        } else {
            $dynamic = ['value' => (bool) $config->effective('DYNAMIC_PROFILE'), 'source' => 'global'];
        }
        $fields = !empty($npcMetadata['DYNAMIC_PROFILE_FIELDS'])
            ? ['value' => $npcMetadata['DYNAMIC_PROFILE_FIELDS'], 'source' => 'npc']
            : (isset($profileMetadata['DYNAMIC_PROFILE_FIELDS'])
                ? ['value' => $profileMetadata['DYNAMIC_PROFILE_FIELDS'], 'source' => 'profile']
                : ['value' => $config->effective('DYNAMIC_PROFILE_FIELDS') ?? [], 'source' => 'global']);

        $identity = null;
        $relationships = null;
        if ($npc['actor_identity_id'] !== null && (int) $npc['actor_identity_id'] <= 2147483647) {
            $identity = ActorIdentityDao::current()->find($npc['actor_identity_id'])?->toArray();
            if ($identity !== null && is_string($identity['playthrough_id'] ?? null)) {
                $relationships = ['playthrough_id' => $identity['playthrough_id'], 'character_id' => (int) $npc['actor_identity_id']];
            }
        }

        // Build the 8-switch NPC wheel model (null for Item NPCs).
        $wheel = null;
        $isObjectNpc = !empty($npcMetadata['object_npc'])
            || (($npcMetadata['kind'] ?? null) === 'object');
        if (!$isObjectNpc) {
            $rev = is_string($npc['revision'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $npc['revision']) === 1
                ? $npc['revision']
                : hash('sha256', json_encode([$own, $npcMetadata]));

            // 1. Background Life
            $bglEnabled = false;
            $bglReason = '';
            if (!BglRoster::enabled()) {
                $bglReason = 'Off globally';
            } elseif ($relationships === null) {
                $bglReason = 'Not placed';
            } else {
                $playthrough = $relationships['playthrough_id'];
                $form = '0x' . strtoupper(substr((string) ($identity['full_form_id'] ?? ''), 2));
                $plugin = (string) ($identity['origin_plugin'] ?? $identity['plugin'] ?? '');
                foreach (BglEnrollment::roster(null, $playthrough, false, BglRoster::MAX_LISTED) as $row) {
                    if (strcasecmp((string) ($row['npc_form_id'] ?? ''), $form) === 0
                        && strcasecmp((string) ($row['npc_plugin'] ?? ''), $plugin) === 0
                        && ($row['state'] ?? '') === 'enrolled') {
                        $bglEnabled = true;
                        break;
                    }
                }
            }
            $bglRev = hash('sha256', $rev . ':bgl:' . ($bglEnabled ? '1' : '0'));

            // 2. Auto Diary
            $diarySwitch = $npc['diary_overrides']['auto_diary_enabled']
                ?? NpcDiarySettings::switches($own, $profileMetadata)['auto_diary_enabled'];

            // 6. Short-Term Memory (Compact NPC Context History)
            $compactGlobal = $config->effective('COMPACT_NPC_CONTEXT_HISTORY');
            $compactGlobalOn = $compactGlobal === null ? true : $on($compactGlobal);
            $compactInherited = array_key_exists('COMPACT_NPC_CONTEXT_HISTORY', $profileMetadata)
                ? $on($profileMetadata['COMPACT_NPC_CONTEXT_HISTORY'])
                : $compactGlobalOn;
            $compactHasOwn = array_key_exists('COMPACT_NPC_CONTEXT_HISTORY', $npcMetadata)
                && $npcMetadata['COMPACT_NPC_CONTEXT_HISTORY'] !== null
                && $npcMetadata['COMPACT_NPC_CONTEXT_HISTORY'] !== '';
            $compactOn = $compactHasOwn ? $on($npcMetadata['COMPACT_NPC_CONTEXT_HISTORY']) : $compactInherited;

            // 7. Memory Bank (individual_memory_enabled)
            $individualMemoryOn = !empty($own['individual_memory_enabled']);

            $dynamicExpected = $npc['dynamic_profile'] === null ? null : ((int) $npc['dynamic_profile'] ? 1 : 0);
            $dynamicReason = !empty($npc['lock_profile']) ? 'Profile locked' : '';

            $wheel = [
                'bgl.enabled' => [
                    'on' => $bglEnabled,
                    'inherited' => false,
                    'expected' => $bglRev,
                    'reason' => $bglReason,
                ],
                'diary.auto.enabled' => [
                    'on' => (bool) $diarySwitch['effective'],
                    'inherited' => ($diarySwitch['override'] ?? 'inherit') === 'inherit',
                    'expected' => $rev,
                    'reason' => '',
                ],
                'dynamic_profile' => [
                    'on' => (bool) $dynamic['value'],
                    'inherited' => $npc['dynamic_profile'] === null,
                    'expected' => $dynamicExpected,
                    'reason' => $dynamicReason,
                ],
                'dialogue.private_thoughts.enabled' => [
                    'on' => $on($thoughts['value']),
                    'inherited' => $thoughts['source'] !== 'npc',
                    'expected' => $rev,
                    'reason' => '',
                ],
                'memory.middle_term.enabled' => [
                    'on' => (bool) $recollections['value'],
                    'inherited' => $recollections['source'] !== 'npc',
                    'expected' => $rev,
                    'reason' => '',
                ],
                'memory.compact_scene_history' => [
                    'on' => $compactOn,
                    'inherited' => !$compactHasOwn,
                    'expected' => $rev,
                    'reason' => '',
                ],
                'individual_memory_enabled' => [
                    'on' => $individualMemoryOn,
                    'inherited' => false,
                    'expected' => $individualMemoryOn,
                    'reason' => '',
                ],
                'dialogue.auto_greeting.enabled' => [
                    'on' => (bool) $greeting['value'],
                    'inherited' => $greeting['source'] !== 'npc',
                    'expected' => $rev,
                    'reason' => '',
                ],
            ];
        }

        return [
            'settings' => [
                'diary_overrides' => $npc['diary_overrides'],
                'private_thoughts' => ['value' => $on($thoughts['value']), 'source' => $thoughts['source'],
                    'inherited' => ['value' => $on($inherited['value']), 'source' => $inherited['source']]],
                'recollections' => $recollections + ['inherited' => $inheritedRecollections],
                'auto_greeting' => $greeting + ['inherited' => $inheritedGreeting],
                'dynamic_profile' => $dynamic,
                'dynamic_profile_fields' => ['value' => array_values(array_filter((array) $fields['value'], 'is_string')), 'source' => $fields['source']],
            ],
            'relationships' => $relationships,
            'identity' => $identity,
            'wheel' => $wheel,
        ];
    };

    $wheelPlaythrough = '';
    $wheelActor = '';
    $wheelPlugin = '';
    $wheelRuntime = '';
    if ($isWheelLookup) {
        $wheelPlaythrough = is_string($_GET['playthrough'] ?? null) ? trim($_GET['playthrough']) : '';
        $wheelActor = is_string($_GET['actor'] ?? null) ? trim($_GET['actor']) : '';
        $wheelPlugin = is_string($_GET['plugin'] ?? null) ? trim($_GET['plugin']) : '';
        $wheelRuntime = is_string($_GET['runtime'] ?? null) ? trim($_GET['runtime']) : '';
        if ($wheelPlaythrough === '' || ($wheelActor === '' && $wheelRuntime === '')) {
            synthApiRefuse(400, 'Playthrough and actor are required', 'invalid_request');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());

        if ($isSpectator) {
            $dao = SpectatorPolicyDao::current(\Synth\Bootstrap::db());
            if ($method === 'PATCH') {
                $refusal = \Synth\Lib\RequestBody::refusalStatus($_SERVER, 4096);
                if ($refusal !== null) {
                    synthApiRefuse($refusal, $refusal === 411 ? 'Content-Length is required.' : 'The request body is too large.');
                    return;
                }
                \Synth\Lib\RequestBody::limit(4096);
                $raw = \Synth\Lib\RequestBody::read();
                $body = is_string($raw) ? json_decode($raw, true) : null;
                if (!is_array($body) || !is_bool($body['value'] ?? null)) {
                    synthApiRefuse(400, 'A boolean value is required', 'invalid_request');
                    return;
                }
                $want = $body['value'];
                $snapshot = $dao->inTransaction(static fn (): array => $dao->snapshot());
                $epoch = is_string($body['epoch'] ?? null) ? $body['epoch'] : $snapshot['epoch'];
                $revision = is_string($body['revision'] ?? null) ? $body['revision'] : $snapshot['revision'];
                $res = $dao->compareAndSet($epoch, $revision, $want);
                if (!empty($res['conflict'])) {
                    synthApiRefuse(409, 'Spectator setting changed since it was read', 'stale_revision');
                    return;
                }
                $policy = $res['policy'];
                synthApiSend(200, [
                    'ok' => true,
                    'value' => (bool) $policy['enabled'],
                    'epoch' => $policy['epoch'],
                    'revision' => $policy['revision'],
                ]);
                return;
            }
            $policy = $dao->inTransaction(static fn (): array => $dao->snapshot());
            synthApiSend(200, [
                'ok' => true,
                'value' => (bool) $policy['enabled'],
                'epoch' => $policy['epoch'],
                'revision' => $policy['revision'],
            ]);
            return;
        }

        if ($isWheelLookup) {
            $matchedId = Npc::editorIdForActor(\Synth\Bootstrap::db(), $wheelPlaythrough, $wheelActor, $wheelPlugin, $wheelRuntime);
            if ($matchedId === null) {
                synthApiRefuse(404, 'NPC not found', 'not_found');
                return;
            }
        }

        $npc = NpcDiarySettings::saved($matchedId);
        if ($npc === null) {
            synthApiRefuse(404, 'NPC not found', 'not_found');
            return;
        }

        if ($method === 'PATCH') {
            $refusal = \Synth\Lib\RequestBody::refusalStatus($_SERVER, 65536);
            if ($refusal !== null) {
                synthApiRefuse($refusal, $refusal === 411 ? 'Content-Length is required.' : 'The request body is too large.');
                return;
            }
            \Synth\Lib\RequestBody::limit(65536);
            $raw = \Synth\Lib\RequestBody::read();
            $body = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($body) || !is_string($body['key'] ?? null) || !is_bool($body['on'] ?? null) || !array_key_exists('expected', $body)) {
                synthApiRefuse(400, 'Invalid switch update', 'invalid_request');
                return;
            }
            $key = $body['key'];
            $want = $body['on'];
            $expected = $body['expected'];

            $conn = \Synth\Core\DbManager\Database::getEntityManager()->getConnection();
            if ($key === 'bgl.enabled') {
                $before = $buildSettings($npc);
                if (!is_array($before['wheel']) || !array_key_exists($key, $before['wheel'])) {
                    synthApiRefuse(400, 'Unsupported switch', 'invalid_request');
                    return;
                }
                $current = $before['wheel'][$key];
                if ($current['reason'] !== '') {
                    synthApiRefuse(409, $current['reason'], 'conflict');
                    return;
                }
                if ($current['expected'] !== $expected) {
                    synthApiRefuse(409, 'Setting changed since it was read', 'stale_revision');
                    return;
                }
                $rel = $before['relationships'];
                $identity = $before['identity'];
                if ($rel === null || $identity === null) {
                    synthApiRefuse(409, 'Not placed', 'conflict');
                    return;
                }
                if ($want) {
                    $outcome = BglRoster::enrollByHand($rel['playthrough_id'], (int) $rel['character_id']);
                    if ($outcome === 'full') {
                        synthApiRefuse(409, 'Background Life roster is full', 'roster_full');
                        return;
                    }
                    if ($outcome !== 'enrolled') {
                        synthApiRefuse(409, 'NPC cannot join Background Life', 'conflict');
                        return;
                    }
                } else {
                    $form = '0x' . strtoupper(substr((string) ($identity['full_form_id'] ?? ''), 2));
                    $plugin = (string) ($identity['origin_plugin'] ?? $identity['plugin'] ?? '');
                    BglRoster::remove($rel['playthrough_id'], $form, $plugin);
                }
            } else {
                $txError = null;
                $conn->transactional(static function () use ($conn, $matchedId, $key, $want, $expected, $buildSettings, &$txError): void {
                    $locked = $conn->fetchAssociative(
                        'SELECT id FROM public.core_npc WHERE id = ? FOR UPDATE',
                        [$matchedId]
                    );
                    if (!is_array($locked)) {
                        $txError = [404, 'NPC not found', 'not_found'];
                        return;
                    }
                    $freshNpc = NpcDiarySettings::saved($matchedId);
                    if ($freshNpc === null) {
                        $txError = [404, 'NPC not found', 'not_found'];
                        return;
                    }
                    $before = $buildSettings($freshNpc);
                    if (!is_array($before['wheel']) || !array_key_exists($key, $before['wheel'])) {
                        $txError = [400, 'Unsupported switch', 'invalid_request'];
                        return;
                    }
                    $current = $before['wheel'][$key];
                    if ($current['reason'] !== '') {
                        $txError = [409, $current['reason'], 'conflict'];
                        return;
                    }
                    if ($current['expected'] !== $expected) {
                        $txError = [409, 'Setting changed since it was read', 'stale_revision'];
                        return;
                    }
                    if ($key === 'dynamic_profile') {
                        $conn->executeStatement(
                            'UPDATE public.core_npc SET dynamic_profile = ? WHERE id = ?',
                            [$want ? 1 : 0, $matchedId]
                        );
                    } elseif ($key === 'memory.compact_scene_history') {
                        $conn->executeStatement(
                            "UPDATE public.core_npc SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), ARRAY['COMPACT_NPC_CONTEXT_HISTORY'], CAST(? AS jsonb), true) WHERE id = ?",
                            [$want ? 'true' : 'false', $matchedId]
                        );
                    } else {
                        $jsonField = match ($key) {
                            'diary.auto.enabled' => 'auto_diary_enabled',
                            'dialogue.private_thoughts.enabled' => PrivateThoughts::SETTING_KEY,
                            'memory.middle_term.enabled' => 'middle_term_enabled',
                            'individual_memory_enabled' => 'individual_memory_enabled',
                            'dialogue.auto_greeting.enabled' => 'salutation_after_a_while',
                            default => null,
                        };
                        if ($jsonField === null) {
                            $txError = [400, 'Unsupported switch', 'invalid_request'];
                            return;
                        }
                        $jsonValue = $key === 'dialogue.private_thoughts.enabled'
                            ? ($want ? 'true' : 'false')
                            : ($want ? '1' : '0');
                        $conn->executeStatement(
                            "UPDATE public.core_npc SET extended_data = jsonb_set(COALESCE(extended_data, '{}'::jsonb), ARRAY[?], CAST(? AS jsonb), true) WHERE id = ?",
                            [$jsonField, $jsonValue, $matchedId]
                        );
                    }
                });
                if ($txError !== null) {
                    synthApiRefuse($txError[0], $txError[1], $txError[2]);
                    return;
                }
            }

            $updated = NpcDiarySettings::saved($matchedId);
            if ($updated === null) {
                synthApiRefuse(404, 'NPC not found', 'not_found');
                return;
            }
            $after = $buildSettings($updated);
            synthApiSend(200, [
                'ok' => true,
                'npc_id' => $matchedId,
                'wheel' => $after['wheel'],
            ]);
            return;
        }

        $built = $buildSettings($npc);
    } catch (\Throwable $exception) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'NPC settings failed (' . $exception::class . ').');
        synthApiRefuse(500, 'The NPC settings could not be processed', 'failed');
        return;
    }

    if ($isWheelLookup || ($_GET['wheel'] ?? null) === '1') {
        synthApiSend(200, [
            'ok' => true,
            'npc_id' => (int) $npc['id'],
            'settings' => $built['settings'],
            'relationships' => $built['relationships'],
            'wheel' => $built['wheel'],
        ]);
        return;
    }

    synthApiSend(200, [
        'ok' => true,
        'npc_id' => (int) $npc['id'],
        'settings' => $built['settings'],
        'relationships' => $built['relationships'],
    ]);
})();
