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
 * - relationships: {playthrough_id, character_id} of the NPC's actor identity, the keys of the sentiment relationships
 *   (`player-sentiments*`), schedules, and tasks routes, or null when the NPC has no identity.
 *
 * Gates: the edit API's read rules (the dashboard's management guard: allowed host, same-origin evidence); the path must name
 * one NPC id (404); GET or HEAD only (405). Answers are never cached and carry fixed texts; a failure logs only its class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/ConfigManager/ConfigManager.php';

use Synth\Core\DbManager\Dao\ActorIdentityDao;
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
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if (preg_match('#^edit/npc/([1-9][0-9]{0,9})/settings$#D', (string) $route, $match) !== 1 || (int) $match[1] > 2147483647) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $npc = NpcDiarySettings::saved((int) $match[1]);
        if ($npc === null) {
            synthApiRefuse(404, 'NPC not found', 'not_found');
            return;
        }
        $object = static fn (mixed $value): array => is_array($value) ? $value
            : (is_string($value) && is_array($decoded = json_decode($value, true)) ? $decoded : []);
        $profileMetadata = $npc['profile_metadata'];
        $npcMetadata = $object($npc['metadata'] ?? null);
        $config = ConfigManager::shared();
        // PrivateThoughts::truthy(): what the dialogue pipeline counts as on.
        $on = static fn (mixed $value): bool => $value === true || $value === 1
            || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true));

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

        $relationships = null;
        if ($npc['actor_identity_id'] !== null && (int) $npc['actor_identity_id'] <= 2147483647) {
            $identity = ActorIdentityDao::current()->find($npc['actor_identity_id'])?->toArray();
            if ($identity !== null && is_string($identity['playthrough_id'] ?? null)) {
                $relationships = ['playthrough_id' => $identity['playthrough_id'], 'character_id' => (int) $npc['actor_identity_id']];
            }
        }
    } catch (\Throwable $exception) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'NPC settings read failed (' . $exception::class . ').');
        synthApiRefuse(500, 'The NPC settings could not be read', 'failed');
        return;
    }

    synthApiSend(200, [
        'ok' => true,
        'npc_id' => (int) $npc['id'],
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
    ]);
})();
