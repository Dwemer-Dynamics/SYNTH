<?php

/**
 * The SYNTH NPCs editor's model calls (R13d; formerly ui/core/npc_master.php and npc_report.php); included by routes.php.
 *
 * - POST npcs/{id}/ai-profile/preview  {csrf_token, event_limit}: the events AI Generate Profile would use (no model call).
 * - POST npcs/{id}/ai-profile          {csrf_token, event_limit, selected_events, user_prompt?, connector_id?}: rewrites the
 *                                      profile with the legacy generator (one model call) and answers its JSON.
 * - POST npcs/{id}/evolution-report    {csrf_token}: a Markdown report from the Memory summary connector; nothing is stored.
 * - POST npcs/{id}/hypnosis            {csrf_token, instruction}: rewrites personality, speech style and goals from one
 *                                      instruction (NpcHypnosis, one model call) and answers {changed, fields, shadowed, undo}. Undo is
 *                                      POST /edit/npc/{id}/profile-revisions with undo. 409 disabled while
 *                                      NPC_HYPNOSIS_ENABLED is off (no model call), no_connector, profile_locked or
 *                                      changed_meanwhile; 404 not_found; 502 when the answer is unusable. Nothing is stored then.
 *
 * They run only when pressed: the edit API's write gate (LocalAccess, the management guard with origin evidence,
 * "X-Synth-Request: edit-api") and the dashboard session token come first. Answers are never cached; a failure logs only
 * the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\Npc;
use Synth\Managers\CharacterManager\BiographyGenerator;
use Synth\Managers\CharacterManager\BiographyRewrite;
use Synth\Managers\CharacterManager\NpcAdmin;
use Synth\Managers\CharacterManager\NpcHypnosis;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && (
        !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
    )) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if (preg_match('#^npcs/([1-9][0-9]{0,9})/(ai-profile/preview|ai-profile|evolution-report|hypnosis)$#D', $route, $match) !== 1 || $_GET !== []) {
        synthApiRefuse(404, 'No such route.', 'not_found');
        return;
    }
    [, $id, $action] = $match;
    // 200 selected events of a few kilobytes each.
    \Synth\Lib\RequestBody::limit($action === 'ai-profile' ? 1048576 : 4096);
    $raw = \Synth\Lib\RequestBody::read();
    $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 6) : null;
    $allowed = match ($action) {
        'ai-profile' => [
            'csrf_token', 'event_limit', 'selected_events', 'user_prompt', 'connector_id',
            'fields', 'overwrite', 'include_dialogue', 'include_events', 'include_memory',
            'include_sheet', 'preview_only', 'apply_fields',
        ],
        'ai-profile/preview' => ['csrf_token', 'event_limit'],
        'hypnosis' => ['csrf_token', 'instruction'],
        default => ['csrf_token'],
    };
    $prompt = is_array($body) ? ($body['user_prompt'] ?? '') : null;
    $rawConnectorId = is_array($body) ? ($body['connector_id'] ?? '') : null;
    $connectorId = is_int($rawConnectorId) ? (string) $rawConnectorId : $rawConnectorId;
    $boolOk = static fn (string $k): bool => !is_array($body) || !array_key_exists($k, $body) || is_bool($body[$k]);
    if (!is_array($body) || array_diff(array_keys($body), $allowed) !== []
        || !is_int($body['event_limit'] ?? 100) || !is_array($body['selected_events'] ?? [])
        || !is_string($prompt) || mb_strlen($prompt, 'UTF-8') > 4000
        || !is_string($connectorId) || preg_match('/\A(?:[1-9][0-9]{0,9})?\z/', $connectorId) !== 1
        || (array_key_exists('fields', $body) && !is_array($body['fields']))
        || (array_key_exists('apply_fields', $body) && !is_array($body['apply_fields']))
        || !$boolOk('overwrite') || !$boolOk('include_dialogue') || !$boolOk('include_events')
        || !$boolOk('include_memory') || !$boolOk('include_sheet') || !$boolOk('preview_only')) {
        synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $allowed) . '.', 'bad_body');
        return;
    }
    if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
        synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
        return;
    }
    session_write_close();

    $root = dirname(__DIR__, 3);
    try {
        synthRuntimeBootstrap($root . DIRECTORY_SEPARATOR, ['load_general_settings' => true, 'load_player_name' => true, 'load_narrator' => true]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        if ($action === 'evolution-report') {
            synthApiSend(200, ['ok' => true, 'report' => NpcAdmin::evolutionReport((int) $id)]);
            return;
        }
        if ($action === 'hypnosis') {
            try {
                $result = (new NpcHypnosis())->apply((int) $id, $body['instruction'] ?? null);
            } catch (\DomainException $refused) {
                $reason = $refused->getMessage();
                synthApiRefuse($reason === NpcHypnosis::NOT_FOUND ? 404 : 409, match ($reason) {
                    NpcHypnosis::DISABLED => 'Hypnosis is off. Turn on NPC Hypnosis in Settings first.',
                    NpcHypnosis::NO_CONNECTOR => 'Choose a Dynamic Profile connector in Settings first.',
                    NpcHypnosis::NOT_FOUND => 'No such NPC.',
                    NpcHypnosis::LOCKED => 'Unlock the NPC profile before hypnotising it.',
                    default => 'The profile changed while the model answered. Nothing was stored.',
                }, $reason);
                return;
            } catch (\RuntimeException $unusable) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'npc', 'hypnosis failed: ' . get_class($unusable));
                synthApiRefuse(502, 'Hypnosis could not be written. Nothing was stored.', 'not_generated');
                return;
            }
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'npc', 'npc_hypnosis_applied npc_id=' . $id . ' changed=' . ($result['changed'] ? 'true' : 'false'));
            synthApiSend(200, ['ok' => true] + $result);
            return;
        }
        $npc = Npc::row((int) $id);
        if ($npc === null) {
            throw new \InvalidArgumentException('No such NPC.');
        }
        $name = (string) ($npc['npc_name'] ?? '');
        $eventLimit = max(10, min(200, (int) ($body['event_limit'] ?? 100)));
        // A thin call-through to the legacy generator (frozen path), which owns the prompt, the model call and the save.
        \Synth\Bootstrap::set('ENGINE_PATH', $root . DIRECTORY_SEPARATOR);
        require_once $root . '/ui/cmd/ai_profile_generation_service.php';
        $db = \Synth\Bootstrap::db();
        if ($action === 'ai-profile/preview') {
            $legacy = new \Synth\Core\DbManager\Characters\NpcMaster();
            $current = $legacy->getByName($name);
            if (!$current) {
                throw new \InvalidArgumentException('No such NPC.');
            }
            $preview = aiProfileBuildPreviewEvents($name, $current, $db, $eventLimit);
            synthApiSend(200, ['ok' => true, 'events' => $preview['events'], 'total_available' => $preview['total_available'],
                'event_limit' => $eventLimit, 'middle_term_memory_included' => !empty($legacy->getExtendedData($current)['middle_term_memory'])]);
            return;
        }
        if (array_key_exists('apply_fields', $body)) {
            try {
                $applied = BiographyRewrite::applyPreview((int) $id, $body['apply_fields'], (bool) ($body['overwrite'] ?? true));
            } catch (\DomainException $refused) {
                $reason = $refused->getMessage();
                synthApiRefuse($reason === BiographyGenerator::NOT_FOUND ? 404 : 409, match ($reason) {
                    BiographyGenerator::NOT_FOUND => 'No such NPC.',
                    BiographyGenerator::LOCKED => 'Unlock the NPC profile before replacing its biography.',
                    default => 'The profile changed while saving. Reload and try again.',
                }, $reason);
                return;
            }
            synthApiSend(200, ['ok' => true] + $applied);
            return;
        }
        $usesOverhaul = array_key_exists('fields', $body)
            || array_key_exists('overwrite', $body)
            || array_key_exists('include_dialogue', $body)
            || array_key_exists('include_events', $body)
            || array_key_exists('include_memory', $body)
            || array_key_exists('include_sheet', $body)
            || array_key_exists('preview_only', $body);
        if ($usesOverhaul) {
            try {
                $overhaul = (new BiographyGenerator())->rewrite((int) $id, [
                    'fields' => $body['fields'] ?? null,
                    'overwrite' => (bool) ($body['overwrite'] ?? true),
                    'include_dialogue' => (bool) ($body['include_dialogue'] ?? false),
                    'include_events' => (bool) ($body['include_events'] ?? true),
                    'include_memory' => (bool) ($body['include_memory'] ?? true),
                    'include_sheet' => (bool) ($body['include_sheet'] ?? true),
                    'preview_only' => (bool) ($body['preview_only'] ?? false),
                    'event_limit' => $eventLimit,
                    'selected_events' => $body['selected_events'] ?? [],
                    'user_prompt' => trim($prompt),
                    'connector_id' => $connectorId !== '' ? (int) $connectorId : null,
                ]);
            } catch (\DomainException $refused) {
                $reason = $refused->getMessage();
                synthApiRefuse($reason === BiographyGenerator::NOT_FOUND ? 404 : 409, match ($reason) {
                    BiographyGenerator::NO_CONNECTOR => 'Choose a connector in the dialog or configure a Biography connector in Settings first.',
                    BiographyGenerator::NOT_FOUND => 'No such NPC.',
                    BiographyGenerator::LOCKED => 'Unlock the NPC profile before generating its biography.',
                    default => 'The profile changed while the model answered. Nothing was stored.',
                }, $reason);
                return;
            } catch (\RuntimeException $unusable) {
                synthApiRefuse(422, $unusable->getMessage() ?: 'The biography could not be generated.', 'not_generated');
                return;
            }
            synthApiSend(200, ['ok' => true, 'preview_only' => (bool) ($body['preview_only'] ?? false)] + $overhaul);
            return;
        }
        $result = aiProfileGenerate(['db' => $db, 'name' => $name, 'connector_id' => $connectorId, 'user_prompt' => trim($prompt), 'event_limit' => $eventLimit,
            'selected_events' => $body['selected_events'] ?? [], 'selected_events_provided' => array_key_exists('selected_events', $body), 'source' => 'manual']);
        if (empty($result['done'])) {
            synthApiRefuse(422, (string) ($result['error'] ?? 'The profile could not be generated.'), 'not_generated');
            return;
        }
        synthApiSend(200, ['ok' => true, 'fields_updated' => $result['fields_updated'] ?? null, 'events_used' => $result['events_used'] ?? null]);
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'npc', 'ai ' . $action . ' failed: ' . get_class($error));
        synthApiRefuse(500, $action === 'evolution-report' ? 'The report could not be written.' : 'The profile could not be generated.', 'internal');
    }
})((string) $route);
