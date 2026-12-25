<?php
require_once dirname(__DIR__, 3).'/lib' . '/autoload.php';
require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_combat_target.php';
require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_social_contract.php';
require_once __DIR__.'/synth_location.php';

const SYNTH_PROTOCOL_MAX_JSON_BYTES = 1048576;
const SYNTH_PROTOCOL_MAX_JSON_DEPTH = 32;

// Reports a closed-contract validation issue without echoing request data.
function synth_protocol_fail(string $code, int $status, array $issues = []): void
{
    $extra = ['code' => $code, 'retryable' => false];
    if ($issues !== []) {
        $extra['issues'] = $issues;
    }
    synth_reject_json_request($status, 'Request does not match the SYNTH event contract', $extra);
}

function synth_protocol_is_object($value): bool
{
    return is_array($value) && !array_is_list($value);
}

function synth_protocol_valid_id($value): bool
{
    return is_string($value)
        && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $value) === 1;
}

function synth_protocol_expect_exact_keys(array $value, array $required, array $optional, string $field): void
{
    $issues = [];
    foreach ($required as $key) {
        if (!array_key_exists($key, $value)) {
            $issues[] = ['field' => $field . '.' . $key, 'issue' => 'required'];
        }
    }
    $allowed = array_fill_keys(array_merge($required, $optional), true);
    foreach (array_keys($value) as $key) {
        if (!isset($allowed[$key])) {
            $issues[] = ['field' => $field . '.' . strval($key), 'issue' => 'unknown'];
        }
    }
    if ($issues !== []) {
        synth_protocol_fail('invalid_envelope', 422, $issues);
    }
}

function synth_protocol_validate_identity($value, string $field): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_identity', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys($value, ['form_id', 'origin_plugin', 'playthrough_id'], ['display_name'], $field);
    if (!is_string($value['form_id']) || preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value['form_id']) !== 1) {
        synth_protocol_fail('invalid_identity', 422, [['field' => $field . '.form_id', 'issue' => 'invalid']]);
    }
    if (!is_string($value['origin_plugin'])
        || strlen($value['origin_plugin']) > 255
        || preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $value['origin_plugin']) !== 1) {
        synth_protocol_fail('invalid_identity', 422, [['field' => $field . '.origin_plugin', 'issue' => 'invalid']]);
    }
    if (!synth_protocol_valid_id($value['playthrough_id'])) {
        synth_protocol_fail('invalid_identity', 422, [['field' => $field . '.playthrough_id', 'issue' => 'invalid']]);
    }
    if (array_key_exists('display_name', $value)
        && (!is_string($value['display_name']) || trim($value['display_name']) === '' || strlen($value['display_name']) > 255)) {
        synth_protocol_fail('invalid_identity', 422, [['field' => $field . '.display_name', 'issue' => 'invalid']]);
    }
    return $value;
}

function synth_protocol_validate_media($value, string $field): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_media', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['schema', 'media_id', 'content_type', 'sha256', 'size'],
        [],
        $field
    );
    $valid = $value['schema'] === 'synth.media.v1'
        && is_string($value['media_id'])
        && preg_match('#^media/[a-f0-9]{64}$#D', $value['media_id']) === 1
        && in_array($value['content_type'], ['audio/wav', 'audio/ogg'], true)
        && is_string($value['sha256'])
        && preg_match('/^[a-f0-9]{64}$/D', $value['sha256']) === 1
        && hash_equals(substr($value['media_id'], 6), $value['sha256'])
        && is_int($value['size'])
        && $value['size'] >= 1
        && $value['size'] <= 16777216;
    if (!$valid) {
        synth_protocol_fail('invalid_media', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    return $value;
}

function synth_protocol_validate_action_result($value, string $field, int $version = 1): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_action_result', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    $transfer = ($value['schema'] ?? '') === 'synth.action.transfer-result.v2';
    $observed = $transfer || ($value['schema'] ?? '') === 'synth.action.result.v2';
    // A player-confirmed action's result always carries the receipt; the v2 results may carry one.
    $confirm = $version === 2 && ($value['schema'] ?? '') === 'synth.action.confirm-result.v2';
    if ($confirm) {
        synth_protocol_expect_exact_keys($value, ['schema', 'action_id', 'idempotency_key', 'status', 'detail', 'receipt'], [], $field);
    } else {
        synth_protocol_expect_exact_keys(
            $value,
            $transfer ? ['schema', 'action_id', 'idempotency_key', 'status', 'detail', 'inventory', 'recipient_inventory']
                : ($observed ? ['schema', 'action_id', 'idempotency_key', 'status', 'detail', 'inventory']
                : ['schema', 'action_id', 'idempotency_key', 'status', 'detail']),
            $observed && $version === 2 ? ['receipt'] : [],
            $field
        );
    }
    if (array_key_exists('receipt', $value)) {
        try {
            $value['receipt'] = \Synth\Managers\ActionsManager\ActionReceipt::validate($value['receipt']);
        } catch (InvalidArgumentException) {
            synth_protocol_fail('invalid_action_receipt', 422, [['field' => $field.'.receipt', 'issue' => 'invalid']]);
        }
        if ($value['receipt']['reason'] === null) unset($value['receipt']['reason']);
    }
    $statuses = [
        'succeeded', 'rejected', 'unavailable', 'timed_out', 'cancelled', 'failed',
        'unsupported_without_esp', 'unsupported_runtime',
    ];
    $valid = ($value['schema'] === 'synth.action.result.v1' || ($version === 2 && ($observed || $confirm)))
        && synth_protocol_valid_id($value['action_id'])
        && synth_protocol_valid_id($value['idempotency_key'])
        && in_array($value['status'], $statuses, true)
        && is_string($value['detail'])
        && strlen($value['detail']) <= 1024;
    if (!$valid) {
        synth_protocol_fail('invalid_action_result', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    foreach ($transfer ? ['inventory', 'recipient_inventory'] : ($observed ? ['inventory'] : []) as $key) {
        $inventory = $value[$key];
        if (!synth_protocol_is_object($inventory)) synth_protocol_fail('invalid_action_inventory', 422);
        synth_protocol_expect_exact_keys($inventory, ['actor', 'items', 'observation'], [], $field.'.'.$key);
        $inventory['actor'] = synth_protocol_validate_identity($inventory['actor'], $field.'.'.$key.'.actor');
        if (!is_array($inventory['items']) || !array_is_list($inventory['items']) || count($inventory['items']) > 512
            || !in_array($inventory['observation'], ['complete','partial','unavailable'], true)
            || ($inventory['observation'] === 'unavailable' && $inventory['items'] !== []))
            synth_protocol_fail('invalid_action_inventory', 422);
        foreach ($inventory['items'] as $index => $item)
            $inventory['items'][$index] = synth_protocol_validate_inventory_item($item, $field.'.'.$key.'.items.'.$index);
        $value[$key] = $inventory;
    }
    if ($transfer && ($value['inventory']['actor']['playthrough_id'] !== $value['recipient_inventory']['actor']['playthrough_id']
        || strcasecmp($value['inventory']['actor']['form_id'], $value['recipient_inventory']['actor']['form_id']) === 0))
        synth_protocol_fail('invalid_transfer_actors', 422);
    return $value;
}

// $mods admits a v2 actor state's optional fitted mod FormIDs (context.item_effects.v1) on an equipped weapon or armor.
function synth_protocol_validate_inventory_item($value, string $field, bool $mods = false): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_inventory_item', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['form_id', 'origin_plugin', 'display_name', 'count', 'value', 'weight', 'form_type', 'equipped'],
        $mods ? ['mod_form_ids'] : [],
        $field
    );
    $modIds = $value['mod_form_ids'] ?? [];
    if (array_key_exists('mod_form_ids', $value) && (!is_array($modIds) || !array_is_list($modIds) || $modIds === []
        || count($modIds) > 32 || ($value['equipped'] ?? null) !== true || !in_array($value['form_type'] ?? null, [29, 43], true)
        || array_filter($modIds, static fn($id): bool => !is_string($id) || preg_match('/^0x[0-9A-Fa-f]{8}$/D', $id) !== 1) !== []
        || count(array_unique(array_map('strtoupper', $modIds))) !== count($modIds))) {
        synth_protocol_fail('invalid_inventory_item', 422, [['field' => $field . '.mod_form_ids', 'issue' => 'invalid']]);
    }
    $valid = is_string($value['form_id'] ?? null)
        && preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value['form_id']) === 1
        && is_string($value['origin_plugin'] ?? null)
        && strlen($value['origin_plugin']) <= 255
        && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $value['origin_plugin']) === 1
        && is_string($value['display_name'] ?? null)
        && trim($value['display_name']) !== ''
        && strlen($value['display_name']) <= 255
        && is_int($value['count'] ?? null) && $value['count'] >= 1 && $value['count'] <= 2147483647
        && is_int($value['value'] ?? null) && $value['value'] >= 0 && $value['value'] <= 2147483647
        && (is_int($value['weight'] ?? null) || is_float($value['weight'] ?? null))
        && is_finite((float)$value['weight']) && $value['weight'] >= 0 && $value['weight'] <= 100000
        && is_int($value['form_type'] ?? null) && $value['form_type'] >= 0 && $value['form_type'] <= 65535
        && is_bool($value['equipped'] ?? null);
    if (!$valid) {
        synth_protocol_fail('invalid_inventory_item', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    return $value;
}

function synth_protocol_validate_faction_membership($value, string $field): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_faction_membership', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['form_id', 'origin_plugin', 'display_name', 'editor_id', 'rank'],
        [],
        $field
    );
    $valid = is_string($value['form_id'] ?? null)
        && preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value['form_id']) === 1
        && is_string($value['origin_plugin'] ?? null)
        && strlen($value['origin_plugin']) <= 255
        && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $value['origin_plugin']) === 1
        && is_string($value['display_name'] ?? null)
        && trim($value['display_name']) !== ''
        && strlen($value['display_name']) <= 255
        && is_string($value['editor_id'] ?? null)
        && strlen($value['editor_id']) <= 255
        && is_int($value['rank'] ?? null)
        && $value['rank'] >= 0
        && $value['rank'] <= 127;
    if (!$valid) {
        synth_protocol_fail('invalid_faction_membership', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    return $value;
}

function synth_protocol_validate_package_state($value, string $field): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_package_state', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['available', 'form_id', 'origin_plugin', 'display_name', 'editor_id'],
        [],
        $field
    );
    if (!is_bool($value['available'] ?? null)) {
        synth_protocol_fail('invalid_package_state', 422, [['field' => $field . '.available', 'issue' => 'boolean_required']]);
    }
    foreach (['form_id', 'origin_plugin', 'display_name', 'editor_id'] as $label) {
        if (!is_string($value[$label] ?? null) || strlen($value[$label]) > 255) {
            synth_protocol_fail('invalid_package_state', 422, [['field' => $field . '.' . $label, 'issue' => 'invalid']]);
        }
    }
    if (!$value['available']) {
        if ($value['form_id'] !== '' || $value['origin_plugin'] !== '' ||
            $value['display_name'] !== '' || $value['editor_id'] !== '') {
            synth_protocol_fail('invalid_package_state', 422, [['field' => $field, 'issue' => 'unavailable_must_be_empty']]);
        }
        return $value;
    }
    if (preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value['form_id']) !== 1 ||
        preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $value['origin_plugin']) !== 1 ||
        trim($value['display_name']) === '') {
        synth_protocol_fail('invalid_package_state', 422, [['field' => $field, 'issue' => 'invalid_identity']]);
    }
    return $value;
}

// Validate bounded runtime state without accepting engine pointers or arbitrary objects.
function synth_protocol_validate_actor_state($value, string $field, int $version = 1, array $player = []): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['actor', 'base_form_id', 'base_origin_plugin', 'position', 'distance', 'alive', 'disabled', 'in_combat', 'hostile_to_player', 'sneaking', 'level',
         'race', 'sex', 'voice_type', 'teammate', 'health_percent', 'action_points_percent', 'inventory',
         'line_of_sight', 'factions', 'faction_observation', 'life_state', 'posture',
         'weapon_drawn', 'movement_speed', 'sprinting', 'talking_to_player', 'in_power_armor',
         'current_package'],
        array_merge(['inventory_observation', 'faction_completeness', 'health_percent_available', 'action_points_percent_available'],
            $version === 2 ? ['combat_target','combat_contacts','enemy_awareness','conversation_held','wait_held','actor_stats','actor_condition'] : []),
        $field
    );
    $value['actor'] = synth_protocol_validate_identity($value['actor'] ?? null, $field . '.actor');
    if (array_key_exists('combat_target', $value)) {
        $value['combat_target'] = synth_protocol_validate_combat_target($value['combat_target'], $field . '.combat_target', $value);
    }
    if (array_key_exists('combat_contacts',$value)) {
        $value['combat_contacts']=synth_protocol_validate_combat_contacts($value['combat_contacts'],$field.'.combat_contacts',$value,$player);
    }
    if (array_key_exists('conversation_held',$value)) {
        if (!is_bool($value['conversation_held']) || ($value['conversation_held'] &&
            (($value['life_state'] ?? '')!=='restrained' || ($value['alive'] ?? false)!==true ||
             ($value['disabled'] ?? true)!==false || ($value['actor']['form_id'] ?? '')==='0x00000014')))
            synth_protocol_fail('invalid_conversation_hold',422,[['field'=>$field.'.conversation_held','issue'=>'live_restrained_npc_required']]);
    }
    if (array_key_exists('wait_held',$value)) {
        if (!is_bool($value['wait_held']) || ($value['wait_held'] &&
            (!in_array($value['life_state'] ?? '',['alive','restrained'],true) || ($value['alive'] ?? false)!==true ||
             ($value['disabled'] ?? true)!==false || ($value['actor']['form_id'] ?? '')==='0x00000014')))
            synth_protocol_fail('invalid_wait_state',422,[['field'=>$field.'.wait_held','issue'=>'live_owned_npc_required']]);
    }
    if (array_key_exists('actor_stats',$value)) {
        require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_biography.php';
        $value['actor_stats']=synth_protocol_validate_actor_stats($value['actor_stats'],$field.'.actor_stats');
    }
    if (array_key_exists('actor_condition',$value)) {
        $value['actor_condition']=\Synth\Managers\ContextManager\ActorConditionValidator::validate($value['actor_condition'],$field.'.actor_condition');
    }
    if (array_key_exists('enemy_awareness',$value)) {
        $value['enemy_awareness']=synth_protocol_validate_enemy_awareness($value['enemy_awareness'],$field.'.enemy_awareness',$value,$player);
    }
    foreach (['health_percent_available','action_points_percent_available'] as $availability) {
        if (array_key_exists($availability, $value) && !is_bool($value[$availability])) {
            synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.' . $availability, 'issue' => 'boolean_required']]);
        }
    }
    if (!is_string($value['base_form_id'] ?? null) ||
        preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value['base_form_id']) !== 1 ||
        !is_string($value['base_origin_plugin'] ?? null) ||
        strlen($value['base_origin_plugin']) > 255 ||
        preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $value['base_origin_plugin']) !== 1) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.base_identity', 'issue' => 'invalid']]);
    }
    $position = $value['position'] ?? null;
    if (!synth_protocol_is_object($position)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.position', 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys($position, ['x', 'y', 'z'], [], $field . '.position');
    foreach (['x', 'y', 'z'] as $axis) {
        if ((!is_int($position[$axis] ?? null) && !is_float($position[$axis] ?? null)) || !is_finite((float)$position[$axis])) {
            synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.position.' . $axis, 'issue' => 'invalid']]);
        }
    }
    if ((!is_int($value['distance'] ?? null) && !is_float($value['distance'] ?? null)) ||
        !is_finite((float)$value['distance']) || $value['distance'] < 0 || $value['distance'] > 1000000 ||
        !is_int($value['level'] ?? null) || $value['level'] < 0 || $value['level'] > 32767 ||
        (!is_int($value['health_percent'] ?? null) && !is_float($value['health_percent'] ?? null)) ||
        !is_finite((float)$value['health_percent']) || $value['health_percent'] < 0 || $value['health_percent'] > 100 ||
        (!is_int($value['action_points_percent'] ?? null) && !is_float($value['action_points_percent'] ?? null)) ||
        !is_finite((float)$value['action_points_percent']) || $value['action_points_percent'] < 0 ||
        $value['action_points_percent'] > 100 ||
        (!is_int($value['movement_speed'] ?? null) && !is_float($value['movement_speed'] ?? null)) ||
        !is_finite((float)$value['movement_speed']) || $value['movement_speed'] < 0 ||
        $value['movement_speed'] > 100000) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field, 'issue' => 'invalid_range']]);
    }
    foreach (['race', 'voice_type'] as $label) {
        if (!is_string($value[$label] ?? null) || strlen($value[$label]) > 255) {
            synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.' . $label, 'issue' => 'invalid']]);
        }
    }
    if (!is_string($value['sex'] ?? null) ||
        !in_array($value['sex'], ['', 'male', 'female', 'unknown'], true)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.sex', 'issue' => 'invalid']]);
    }
    if (!is_string($value['line_of_sight'] ?? null) ||
        !in_array($value['line_of_sight'], ['visible', 'blocked', 'unknown'], true)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.line_of_sight', 'issue' => 'invalid']]);
    }
    if (!is_string($value['faction_observation'] ?? null) ||
        !in_array($value['faction_observation'], ['effective', 'base_only', 'unavailable'], true)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.faction_observation', 'issue' => 'invalid']]);
    }
    if (array_key_exists('faction_completeness', $value) &&
        (!in_array($value['faction_completeness'], ['complete', 'partial', 'unavailable'], true) ||
         (($value['faction_observation'] === 'unavailable') !== ($value['faction_completeness'] === 'unavailable')))) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.faction_completeness', 'issue' => 'invalid']]);
    }
    if (!is_string($value['life_state'] ?? null) || !in_array($value['life_state'], [
        'alive', 'dying', 'dead', 'unconscious', 'reanimate', 'recycle', 'restrained',
        'essential_down', 'bleedout', 'unknown',
    ], true)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.life_state', 'issue' => 'invalid']]);
    }
    if (!is_string($value['posture'] ?? null) || !in_array($value['posture'], [
        'normal', 'want_to_sit', 'waiting_for_sit', 'sitting', 'want_to_stand',
        'want_to_sleep', 'waiting_for_sleep', 'sleeping', 'want_to_wake', 'unknown',
    ], true)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.posture', 'issue' => 'invalid']]);
    }
    foreach ([
        'alive', 'disabled', 'in_combat', 'hostile_to_player', 'sneaking', 'teammate',
        'weapon_drawn', 'sprinting', 'talking_to_player', 'in_power_armor',
    ] as $flag) {
        if (!is_bool($value[$flag] ?? null)) {
            synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.' . $flag, 'issue' => 'boolean_required']]);
        }
    }
    if (!is_array($value['inventory'] ?? null) || !array_is_list($value['inventory']) ||
        count($value['inventory']) > ($version === 2 ? 512 : 32)) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.inventory', 'issue' => 'invalid']]);
    }
    if (array_key_exists('inventory_observation',$value) &&
        (!in_array($value['inventory_observation'],['complete','partial','unavailable'],true) ||
         ($value['inventory_observation']==='unavailable' && $value['inventory']!==[]))) {
        synth_protocol_fail('invalid_actor_state',422,[['field'=>$field.'.inventory_observation','issue'=>'invalid']]);
    }
    foreach ($value['inventory'] as $index => $item) {
        $value['inventory'][$index] = synth_protocol_validate_inventory_item(
            $item,
            $field . '.inventory.' . $index,
            $version === 2
        );
    }
    if (!is_array($value['factions'] ?? null) || !array_is_list($value['factions']) ||
        count($value['factions']) > 32 ||
        ($value['faction_observation'] === 'unavailable' && $value['factions'] !== [])) {
        synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.factions', 'issue' => 'invalid']]);
    }
    $factionKeys = [];
    foreach ($value['factions'] as $index => $faction) {
        $faction = synth_protocol_validate_faction_membership(
            $faction,
            $field . '.factions.' . $index
        );
        $key = strtoupper($faction['form_id']) . '|' . strtolower($faction['origin_plugin']);
        if (isset($factionKeys[$key])) {
            synth_protocol_fail('invalid_actor_state', 422, [['field' => $field . '.factions', 'issue' => 'duplicate_identity']]);
        }
        $factionKeys[$key] = true;
        $value['factions'][$index] = $faction;
    }
    $value['current_package'] = synth_protocol_validate_package_state(
        $value['current_package'] ?? null,
        $field . '.current_package'
    );
    return $value;
}

function synth_protocol_validate_world_state($value, string $field, int $version = 1): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_world_state', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['location', 'cell', 'worldspace', 'weather', 'interior', 'game_time_ticks'],
        $version===2 ? ['scene','location_ref','location_ancestry','radstorm'] : [],
        $field
    );
    foreach (['location', 'cell', 'worldspace', 'weather'] as $label) {
        if (!is_string($value[$label] ?? null) || strlen($value[$label]) > 255) {
            synth_protocol_fail('invalid_world_state', 422, [['field' => $field . '.' . $label, 'issue' => 'invalid']]);
        }
    }
    if (!is_bool($value['interior'] ?? null) || !is_int($value['game_time_ticks'] ?? null) ||
        $value['game_time_ticks'] < 1 || $value['game_time_ticks'] > 9007199254740991) {
        synth_protocol_fail('invalid_world_state', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    // Present only while a radstorm is under way outdoors.
    if (array_key_exists('radstorm',$value) && ($value['radstorm']!==true || $value['interior']))
        synth_protocol_fail('invalid_world_state',422,[['field'=>$field.'.radstorm','issue'=>'invalid']]);
    if (array_key_exists('location_ref',$value) && !synth_social_ref_valid($value['location_ref']))
        synth_protocol_fail('invalid_world_state',422,[['field'=>$field.'.location_ref','issue'=>'invalid_reference']]);
    if (array_key_exists('location_ancestry',$value))
        synth_location_validate_ancestry($value['location_ancestry'],$value['location_ref'] ?? null,$field.'.location_ancestry');
    if (array_key_exists('scene',$value)) {
        if (!synth_protocol_is_object($value['scene']))
            synth_protocol_fail('invalid_world_state',422,[['field'=>$field.'.scene','issue'=>'object_required']]);
        synth_protocol_expect_exact_keys($value['scene'],['cell','worldspace'],[],$field.'.scene');
        foreach (['cell','worldspace'] as $kind) {
            $reference=$value['scene'][$kind];
            if ($kind==='worldspace' && $value['interior'] && $reference===null) continue;
            if (!synth_protocol_is_object($reference) || ($kind==='worldspace' && $value['interior']))
                synth_protocol_fail('invalid_world_state',422,[['field'=>$field.'.scene.'.$kind,'issue'=>'invalid_reference']]);
            synth_protocol_expect_exact_keys($reference,['form_id','origin_plugin'],[],$field.'.scene.'.$kind);
            synth_protocol_validate_identity($reference+['playthrough_id'=>'scene'],$field.'.scene.'.$kind);
            if ($reference['form_id']==='0x00000000')
                synth_protocol_fail('invalid_world_state',422,[['field'=>$field.'.scene.'.$kind,'issue'=>'zero_reference']]);
        }
    }
    return $value;
}

function synth_protocol_validate_loaded_plugin($value, string $field): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_loaded_plugin', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['plugin_name', 'is_light', 'compile_index', 'small_file_compile_index', 'partial_index', 'formid_prefix'],
        [],
        $field
    );
    $validName = is_string($value['plugin_name'] ?? null) &&
        strlen($value['plugin_name']) <= 255 &&
        preg_match('/^[^\/\\\\]+\.(esm|esp|esl)$/Di', $value['plugin_name']) === 1;
    if (!$validName || !is_bool($value['is_light'] ?? null)) {
        synth_protocol_fail('invalid_loaded_plugin', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    foreach (['compile_index' => 255, 'small_file_compile_index' => 4095, 'partial_index' => 4095] as $key => $maximum) {
        if (!is_int($value[$key] ?? null) || $value[$key] < 0 || $value[$key] > $maximum) {
            synth_protocol_fail('invalid_loaded_plugin', 422, [['field' => $field . '.' . $key, 'issue' => 'invalid']]);
        }
    }
    $prefix = strval($value['formid_prefix'] ?? '');
    $expected = $value['is_light']
        ? sprintf('FE%03X', $value['small_file_compile_index'])
        : sprintf('%02X', $value['compile_index']);
    if ($prefix !== $expected || $value['partial_index'] !==
        ($value['is_light'] ? $value['small_file_compile_index'] : $value['compile_index'])) {
        synth_protocol_fail('invalid_loaded_plugin', 422, [['field' => $field, 'issue' => 'index_mismatch']]);
    }
    return $value;
}

function synth_protocol_validate_quest_state($value, string $field, int $version = 1): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_quest_state', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    synth_protocol_expect_exact_keys(
        $value,
        ['form_id', 'origin_plugin', 'display_name', 'editor_id', 'current_stage', 'active_objectives', 'objectives'],
        $version === 2 ? ['objectives_observation','tracked','vr_journal'] : ['objectives_observation'],
        $field
    );
    $valid = is_string($value['form_id'] ?? null)
        && preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value['form_id']) === 1
        && is_string($value['origin_plugin'] ?? null)
        && strlen($value['origin_plugin']) <= 255
        && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $value['origin_plugin']) === 1
        && is_string($value['display_name'] ?? null)
        && trim($value['display_name']) !== ''
        && strlen($value['display_name']) <= 255
        && is_string($value['editor_id'] ?? null) && strlen($value['editor_id']) <= 255
        && is_int($value['current_stage'] ?? null)
        && $value['current_stage'] >= 0 && $value['current_stage'] <= 65535
        && is_int($value['active_objectives'] ?? null)
        && $value['active_objectives'] >= 0 && $value['active_objectives'] <= 65535
        && is_array($value['objectives'] ?? null)
        && array_is_list($value['objectives'])
        && count($value['objectives']) <= 8;
    if (!$valid) {
        synth_protocol_fail('invalid_quest_state', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    if (array_key_exists('objectives_observation',$value) &&
        (!in_array($value['objectives_observation'],['complete','partial','unavailable'],true) ||
         ($value['objectives_observation']==='unavailable' && ($value['objectives']!==[] || $value['active_objectives']!==0)))) {
        synth_protocol_fail('invalid_quest_state',422,[['field'=>$field.'.objectives_observation','issue'=>'invalid']]);
    }
    $objectiveSeen = [];
    if (array_key_exists('tracked',$value) && !is_bool($value['tracked'])) {
        synth_protocol_fail('invalid_quest_state',422,[['field'=>$field.'.tracked','issue'=>'boolean_required']]);
    }
    foreach ($value['objectives'] as $index => $objective) {
        if (!is_string($objective) || trim($objective) === '' || strlen($objective) > 255
            || isset($objectiveSeen[$objective])) {
            synth_protocol_fail('invalid_quest_state', 422, [[
                'field' => $field . '.objectives.' . $index,
                'issue' => 'invalid_or_duplicate',
            ]]);
        }
        $objectiveSeen[$objective] = true;
    }
    return $value;
}

// Validate the canonical reference, cell identity and bounded position shared by nearby world objects.
function synth_protocol_validate_spatial_reference($value, string $field, array $extraKeys): array
{
    if (!synth_protocol_is_object($value)) {
        synth_protocol_fail('invalid_spatial_reference', 422, [['field' => $field, 'issue' => 'object_required']]);
    }
    $common = [
        'reference_id', 'reference_origin_plugin', 'base_form_id', 'base_origin_plugin',
        'cell_form_id', 'cell_origin_plugin', 'display_name', 'position', 'distance',
    ];
    synth_protocol_expect_exact_keys($value, array_merge($common, $extraKeys), [], $field);
    foreach (['reference_id', 'base_form_id', 'cell_form_id'] as $id) {
        if (!is_string($value[$id] ?? null) ||
            preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value[$id]) !== 1) {
            synth_protocol_fail('invalid_spatial_reference', 422, [['field' => $field . '.' . $id, 'issue' => 'invalid']]);
        }
    }
    foreach (['base_origin_plugin', 'cell_origin_plugin'] as $plugin) {
        if (!is_string($value[$plugin] ?? null) || strlen($value[$plugin]) > 255 ||
            preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $value[$plugin]) !== 1) {
            synth_protocol_fail('invalid_spatial_reference', 422, [['field' => $field . '.' . $plugin, 'issue' => 'invalid']]);
        }
    }
    $referencePlugin = $value['reference_origin_plugin'] ?? null;
    if (!is_string($referencePlugin) || strlen($referencePlugin) > 255 ||
        ($referencePlugin !== '' && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di', $referencePlugin) !== 1)) {
        synth_protocol_fail('invalid_spatial_reference', 422, [['field' => $field . '.reference_origin_plugin', 'issue' => 'invalid']]);
    }
    if (!is_string($value['display_name'] ?? null) || trim($value['display_name']) === '' ||
        strlen($value['display_name']) > 255 || !synth_protocol_is_object($value['position'] ?? null)) {
        synth_protocol_fail('invalid_spatial_reference', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    synth_protocol_expect_exact_keys($value['position'], ['x', 'y', 'z'], [], $field . '.position');
    foreach (['x', 'y', 'z'] as $axis) {
        if ((!is_int($value['position'][$axis] ?? null) && !is_float($value['position'][$axis] ?? null)) ||
            !is_finite((float)$value['position'][$axis])) {
            synth_protocol_fail('invalid_spatial_reference', 422, [['field' => $field . '.position.' . $axis, 'issue' => 'invalid']]);
        }
    }
    if ((!is_int($value['distance'] ?? null) && !is_float($value['distance'] ?? null)) ||
        !is_finite((float)$value['distance']) || $value['distance'] < 0 || $value['distance'] > 1000000) {
        synth_protocol_fail('invalid_spatial_reference', 422, [['field' => $field . '.distance', 'issue' => 'invalid']]);
    }
    return $value;
}

function synth_protocol_validate_nearby_item($value, string $field): array
{
    $value = synth_protocol_validate_spatial_reference($value, $field, [
        'count', 'value', 'weight', 'form_type', 'stealing', 'looking_at', 'held',
    ]);
    $valid = is_int($value['count'] ?? null) && $value['count'] >= 1 && $value['count'] <= 2147483647
        && is_int($value['value'] ?? null) && $value['value'] >= 0 && $value['value'] <= 2147483647
        && (is_int($value['weight'] ?? null) || is_float($value['weight'] ?? null))
        && is_finite((float)$value['weight']) && $value['weight'] >= 0 && $value['weight'] <= 100000
        && is_int($value['form_type'] ?? null) && $value['form_type'] >= 0 && $value['form_type'] <= 65535
        && is_bool($value['stealing'] ?? null) && is_bool($value['looking_at'] ?? null)
        && is_bool($value['held'] ?? null);
    if (!$valid) {
        synth_protocol_fail('invalid_nearby_item', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    return $value;
}

function synth_protocol_validate_point_of_interest($value, string $field): array
{
    $value = synth_protocol_validate_spatial_reference(
        $value,
        $field,
        ['kind', 'locked', 'looking_at']
    );
    $kinds = ['door', 'container', 'activator', 'flora', 'furniture', 'terminal', 'map_marker'];
    if (!is_string($value['kind'] ?? null) || !in_array($value['kind'], $kinds, true) ||
        !is_bool($value['locked'] ?? null) || !is_bool($value['looking_at'] ?? null)) {
        synth_protocol_fail('invalid_point_of_interest', 422, [['field' => $field, 'issue' => 'invalid']]);
    }
    return $value;
}

// A native batch keeps exact transitions separate from the journal used to establish visibility.
function synth_protocol_validate_quest_events($batch): array
{
    if (!synth_protocol_is_object($batch)) synth_protocol_fail('invalid_quest_events',422);
    synth_protocol_expect_exact_keys($batch,['batch_id','events'],[],'payload.quest_events');
    if (!synth_protocol_valid_id($batch['batch_id']) || !is_array($batch['events'])
        || !array_is_list($batch['events']) || count($batch['events'])<1 || count($batch['events'])>32)
        synth_protocol_fail('invalid_quest_events',422);
    foreach ($batch['events'] as $index=>$record) {
        $field='payload.quest_events.events.'.$index;
        if (!synth_protocol_is_object($record)) synth_protocol_fail('invalid_quest_events',422);
        synth_protocol_expect_exact_keys($record,
            ['kind','form_id','origin_plugin','visibility_sequence','stage','item','failed'],[],$field);
        synth_protocol_validate_identity(['form_id'=>$record['form_id'],'origin_plugin'=>$record['origin_plugin'],
            'playthrough_id'=>'validation-only'],$field);
        if (!in_array($record['kind'],['stage','started','stopped'],true)
            || in_array(strtoupper($record['form_id']),['0X00000000','0XFFFFFFFF'],true)
            || !is_int($record['visibility_sequence']) || $record['visibility_sequence']<0
            || $record['visibility_sequence']>9007199254740991
            || !is_int($record['stage']) || $record['stage']<0 || $record['stage']>65535
            || !is_int($record['item']) || $record['item']<0 || $record['item']>255
            || !is_bool($record['failed'])
            || ($record['kind']==='stage' ? $record['failed'] : ($record['stage']!==0 || $record['item']!==0)))
            synth_protocol_fail('invalid_quest_events',422,[['field'=>$field,'issue'=>'invalid']]);
    }
    return $batch;
}

function synth_protocol_validate_payload(string $type, $payload, int $version = 1): array|stdClass
{
    if ($type === 'halt' && $payload instanceof stdClass && get_object_vars($payload) === []) {
        return $payload;
    }
    if (!synth_protocol_is_object($payload) || count($payload) > 64) {
        synth_protocol_fail('invalid_payload', 422, [['field' => 'payload', 'issue' => 'object_required']]);
    }

    if ($type === 'init') {
        synth_protocol_expect_exact_keys($payload, ['locale'], ['hmd_pose_fresh', 'plugins', 'plugin_actions'], 'payload');
        if (array_key_exists('plugin_actions', $payload)) {
            try {
                $payload['plugin_actions'] = \Synth\Managers\ActionsManager\PluginActions::validate($payload['plugin_actions']);
            } catch (DomainException) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.plugin_actions', 'issue' => 'invalid']]);
            }
        }
        $locale = $payload['locale'] ?? null;
        if (!is_string($locale) || strlen($locale) > 35
            || preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $locale) !== 1
            || (isset($payload['hmd_pose_fresh']) && !is_bool($payload['hmd_pose_fresh']))) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload', 'issue' => 'invalid_init']]);
        }
        if (array_key_exists('plugins', $payload)) {
            if (!is_array($payload['plugins']) || !array_is_list($payload['plugins']) ||
                count($payload['plugins']) < 1 || count($payload['plugins']) > 512) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.plugins', 'issue' => 'invalid']]);
            }
            $seenNames = [];
            $seenPrefixes = [];
            foreach ($payload['plugins'] as $index => $plugin) {
                $plugin = synth_protocol_validate_loaded_plugin($plugin, 'payload.plugins.' . $index);
                $nameKey = strtolower($plugin['plugin_name']);
                $prefixKey = $plugin['formid_prefix'];
                if (isset($seenNames[$nameKey]) || isset($seenPrefixes[$prefixKey])) {
                    synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.plugins', 'issue' => 'duplicate']]);
                }
                $seenNames[$nameKey] = true;
                $seenPrefixes[$prefixKey] = true;
                $payload['plugins'][$index] = $plugin;
            }
        }
    } elseif ($type === 'control') {
        synth_protocol_expect_exact_keys($payload, ['setting', 'value'], [], 'payload');
        require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/synth_control.php';
        if (!synth_control_valid_change($payload['setting'], $payload['value']))
            synth_protocol_fail('invalid_control', 422);
    } elseif ($type === 'input_text') {
        synth_protocol_expect_exact_keys($payload, ['text'],
            $version === 2 ? ['rechat_roster', 'control', 'intent', 'text_origin', 'selected_reply', 'audience_intent', 'audience_reset_epoch', 'player_action', 'performer_role', 'group_roster_selected', 'routing', ...\Synth\Managers\Conversation\ConversationManager::payloadKeys($type, $version)] : [], 'payload');
        if (array_key_exists('group_roster_selected', $payload) && !is_bool($payload['group_roster_selected'])) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.group_roster_selected', 'issue' => 'boolean_required']]);
        }
        if (array_key_exists('routing', $payload)) {
            if (!synth_protocol_is_object($payload['routing'])) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.routing', 'issue' => 'object_required']]);
            }
            synth_protocol_expect_exact_keys($payload['routing'], ['reason'], [], 'payload.routing');
            if (!in_array($payload['routing']['reason'] ?? null, ['crosshair', 'chosen', 'nearest', 'named', 'direct'], true)) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.routing.reason', 'issue' => 'invalid']]);
            }
        }
        if (!is_string($payload['text']) || trim($payload['text']) === '' || strlen($payload['text']) > 4096) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.text', 'issue' => 'invalid']]);
        }
        // Explicit per-turn conversation intent (client /talk); capability alone never selects the native route.
        if (array_key_exists('intent', $payload) && $payload['intent'] !== 'conversation')
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.intent', 'issue' => 'unknown']]);
        if (array_key_exists('performer_role', $payload) && !in_array($payload['performer_role'], ['musician', 'other'], true)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.performer_role', 'issue' => 'invalid']]);
        }
    } elseif ($type === 'input_audio') {
        synth_protocol_expect_exact_keys($payload, ['media'],
            $version === 2 ? ['rechat_roster', 'control', 'audience_intent', 'audience_reset_epoch', 'name_candidates', 'performer_role', 'group_roster_selected', 'routing', ...\Synth\Managers\Conversation\ConversationManager::payloadKeys($type, $version)] : [], 'payload');
        if (array_key_exists('group_roster_selected', $payload) && !is_bool($payload['group_roster_selected'])) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.group_roster_selected', 'issue' => 'boolean_required']]);
        }
        if (array_key_exists('routing', $payload)) {
            if (!synth_protocol_is_object($payload['routing'])) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.routing', 'issue' => 'object_required']]);
            }
            synth_protocol_expect_exact_keys($payload['routing'], ['reason'], [], 'payload.routing');
            if (!in_array($payload['routing']['reason'] ?? null, ['crosshair', 'chosen', 'nearest', 'named', 'direct'], true)) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.routing.reason', 'issue' => 'invalid']]);
            }
        }
        $payload['media'] = synth_protocol_validate_media($payload['media'] ?? null, 'payload.media');
        if (array_key_exists('performer_role', $payload) && !in_array($payload['performer_role'], ['musician', 'other'], true)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.performer_role', 'issue' => 'invalid']]);
        }
        // Voice name addressing: two to eight distinct named listeners (capability and binding are checked per event).
        if (array_key_exists('name_candidates', $payload)) {
            $candidates = $payload['name_candidates'];
            if (!is_array($candidates) || !array_is_list($candidates) || count($candidates) < 2 || count($candidates) > 8)
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.name_candidates', 'issue' => 'invalid']]);
            $seenCandidates = [];
            foreach ($candidates as $index => $candidate) {
                $candidate = synth_protocol_validate_identity($candidate, 'payload.name_candidates.'.$index);
                $candidateKey = $candidate['playthrough_id'].'|'.strtolower($candidate['origin_plugin']).'|'.strtoupper($candidate['form_id']);
                if (!isset($candidate['display_name']) || isset($seenCandidates[$candidateKey]))
                    synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.name_candidates', 'issue' => 'invalid']]);
                $seenCandidates[$candidateKey] = true;
            }
        }
    } elseif ($type === 'context') {
        synth_protocol_expect_exact_keys(
            $payload,
            ['playthrough_id', 'snapshot_sequence', 'player', 'audience', 'active_quests',
             'nearby_items', 'points_of_interest'],
            $version === 2 ? ['target', 'actor_states', 'world', 'loaded_context', 'active_quests_observation', 'nearby_items_observation', 'points_of_interest_observation', 'audience_observation', 'quest_events', 'player_event', 'actor_events', 'observed_dialogue', 'reading_event', 'world_events', 'schedule_arrival', 'ways_out', 'player_standing', 'settlements', 'merchant_stock', 'power_armor_detail', 'player_stats']
                : ['target', 'actor_states', 'world', 'active_quests_observation', 'nearby_items_observation', 'points_of_interest_observation', 'audience_observation'],
            'payload'
        );
        if (!synth_protocol_valid_id($payload['playthrough_id'] ?? null)
            || !is_int($payload['snapshot_sequence'] ?? null)
            || $payload['snapshot_sequence'] < 1
            || $payload['snapshot_sequence'] > 9007199254740991
            || !is_array($payload['audience'])
            || !array_is_list($payload['audience'])
            || count($payload['audience']) > 16
            || !is_array($payload['active_quests'])
            || !array_is_list($payload['active_quests'])
            || count($payload['active_quests']) > 16
            || !is_array($payload['nearby_items']) || !array_is_list($payload['nearby_items'])
            || count($payload['nearby_items']) > 32
            || !is_array($payload['points_of_interest']) || !array_is_list($payload['points_of_interest'])
            || count($payload['points_of_interest']) > 16) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload', 'issue' => 'invalid_context']]);
        }
        $payload['player'] = synth_protocol_validate_identity($payload['player'] ?? null, 'payload.player');
        if (array_key_exists('quest_events',$payload)) {
            $payload['quest_events']=synth_protocol_validate_quest_events($payload['quest_events']);
            foreach ($payload['quest_events']['events'] as $record) {
                if ($record['visibility_sequence'] >= $payload['snapshot_sequence'])
                    synth_protocol_fail('invalid_quest_events',422,[['field'=>'visibility_sequence','issue'=>'must_precede_context_or_zero']]);
            }
        }
        if (array_key_exists('player_event',$payload)) {
            require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/player_event.php';
            try {$payload['player_event']=synthValidatePlayerEvent($payload['player_event']);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422);}
        }
        if (array_key_exists('actor_events',$payload)) {
            require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/actor_event.php';
            try {$payload['actor_events']=synthValidateActorEvents($payload['actor_events']);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422);}
        }
        if (array_key_exists('audience_observation',$payload) &&
            (!in_array($payload['audience_observation'],['complete','partial','unavailable'],true) ||
             ($payload['audience_observation']==='unavailable' && $payload['audience']!==[]))) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload.audience_observation','issue'=>'invalid']]);
        }
        if (array_key_exists('loaded_context', $payload)) {
            $anchor = $payload['loaded_context'];
            if (!synth_protocol_is_object($anchor)) {
                synth_protocol_fail('invalid_payload', 422, [['field'=>'payload.loaded_context','issue'=>'expected_object']]);
            }
            synth_protocol_expect_exact_keys($anchor,
                ['playthrough_id', 'session_id', 'generation', 'context_sequence'], [], 'payload.loaded_context');
            if (!synth_protocol_valid_id($anchor['playthrough_id']) || !synth_protocol_valid_id($anchor['session_id'])
                || $anchor['playthrough_id'] !== $payload['playthrough_id']
                || !is_int($anchor['generation']) || $anchor['generation'] < 1 || $anchor['generation'] > 9007199254740991
                || !is_int($anchor['context_sequence']) || $anchor['context_sequence'] < 1
                || $anchor['context_sequence'] > 9007199254740991) {
                synth_protocol_fail('invalid_payload', 422, [['field'=>'payload.loaded_context','issue'=>'invalid_anchor']]);
            }
        }
        $playerKey = strtoupper($payload['player']['form_id']) . '|' .
            strtolower($payload['player']['origin_plugin']) . '|' . $payload['player']['playthrough_id'];
        // A typed runtime-actor reference is accepted here only under identity.runtime_actors (RuntimeActorWire).
        if (array_key_exists('target', $payload)) {
            $payload['target'] = \Synth\Managers\NpcRegistration\RuntimeActorWire::validateReference($payload['target'], 'payload.target', 'synth_protocol_validate_identity');
        }
        $seen = [];
        foreach ($payload['audience'] as $index => $actor) {
            $actor = \Synth\Managers\NpcRegistration\RuntimeActorWire::validateReference($actor, 'payload.audience.' . $index, 'synth_protocol_validate_identity');
            $key = strtoupper($actor['form_id']) . '|' . strtolower($actor['origin_plugin']) . '|' . $actor['playthrough_id'];
            if (isset($seen[$key])) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.audience', 'issue' => 'duplicate_identity']]);
            }
            $seen[$key] = true;
            $payload['audience'][$index] = $actor;
        }
        if (array_key_exists('actor_states', $payload)) {
            if (!is_array($payload['actor_states']) || !array_is_list($payload['actor_states']) ||
                count($payload['actor_states']) > 16) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.actor_states', 'issue' => 'invalid']]);
            }
            $stateSeen = [];
            foreach ($payload['actor_states'] as $index => $state) {
                $state = synth_protocol_validate_actor_state($state, 'payload.actor_states.' . $index, $version, $payload['player']);
                $actor = $state['actor'];
                $key = strtoupper($actor['form_id']) . '|' . strtolower($actor['origin_plugin']) . '|' . $actor['playthrough_id'];
                if ((!isset($seen[$key]) && $key !== $playerKey) || isset($stateSeen[$key])) {
                    synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.actor_states', 'issue' => 'identity_mismatch']]);
                }
                $stateSeen[$key] = true;
                $payload['actor_states'][$index] = $state;
            }
        }
        if (array_key_exists('world', $payload)) {
            $payload['world'] = synth_protocol_validate_world_state($payload['world'], 'payload.world', $version);
        }
        // Bound after audience and world validation: the witnesses must be exactly this published scene.
        if (array_key_exists('observed_dialogue',$payload)) {
            require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/observed_dialogue.php';
            try {$payload['observed_dialogue']=synthValidateObservedDialogue($payload['observed_dialogue'],$payload);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422);}
        }
        if (array_key_exists('player_standing',$payload)) {
            try {$payload['player_standing']=\Synth\Managers\ContextManager\PlayerStanding::validate($payload['player_standing']);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422,[['field'=>'payload.player_standing','issue'=>'invalid']]);}
        }
        if (array_key_exists('merchant_stock',$payload)) {
            try {$payload['merchant_stock']=\Synth\Managers\ContextManager\MerchantStock::validate($payload['merchant_stock']);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422,[['field'=>'payload.merchant_stock','issue'=>'invalid']]);}
        }
        if (array_key_exists('power_armor_detail',$payload)) {
            try {$payload['power_armor_detail']=\Synth\Managers\ContextManager\PowerArmorDetail::validate($payload['power_armor_detail']);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422,[['field'=>'payload.power_armor_detail','issue'=>'invalid']]);}
        }
        if (array_key_exists('player_stats',$payload)) {
            try {$payload['player_stats']=\Synth\Managers\ContextManager\PlayerCareerStats::validate($payload['player_stats']);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422,[['field'=>'payload.player_stats','issue'=>'invalid']]);}
        }
        if (array_key_exists('schedule_arrival',$payload)
            && !\Synth\Managers\NpcTaskManager\NpcSchedules::validArrival($payload['schedule_arrival'])) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload.schedule_arrival','issue'=>'invalid']]);
        }
        if (array_key_exists('ways_out', $payload)) {
            $waysOut = $payload['ways_out'];
            if (!is_array($waysOut) || !array_is_list($waysOut)
                || count($waysOut) > \Synth\Managers\ActionsManager\GoThroughAction::MAX_TARGETS) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.ways_out', 'issue' => 'invalid']]);
            }
        }
        // The player's settlements (context.settlements.v1), as context.schema.json allows them.
        if (array_key_exists('settlements', $payload)) {
            try {\Synth\Managers\WorldManager\SettlementContext::validate($payload['settlements']);}
            catch (DomainException) {synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.settlements', 'issue' => 'invalid']]);}
        }
        if (array_key_exists('reading_event',$payload)) {
            require_once dirname(__DIR__, 3).'/lib'.'/../managers/ReadingManager/ReadingEvent.php';
            try {$payload['reading_event']=\Synth\Managers\ReadingManager\ReadingEvent::validate($payload['reading_event']);}
            catch (DomainException $error) {synth_protocol_fail($error->getMessage(),422);}
        }
        if (array_key_exists('world_events',$payload)) {
            require_once dirname(__DIR__, 3).'/managers/ContextManager/WorldEvent.php';
            try {
                $payload['world_events'] = \Synth\Managers\ContextManager\WorldEvent::validate($payload['world_events'], $refusal);
            } catch (DomainException $error) {
                if ($refusal !== null) {
                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'WorldEvent', $refusal);
                }
                synth_protocol_fail($error->getMessage(), 422);
            }
        }
        foreach (['nearby_items','points_of_interest'] as $collection) {
            $field=$collection.'_observation';
            if (array_key_exists($field,$payload) &&
                (!in_array($payload[$field],['complete','partial','cached','unavailable'],true) ||
                 ($payload[$field]==='unavailable' && $payload[$collection]!==[]))) {
                synth_protocol_fail('invalid_payload',422,[['field'=>'payload.'.$field,'issue'=>'invalid']]);
            }
        }
        $questSeen = [];
        if (array_key_exists('active_quests_observation',$payload) &&
            (!in_array($payload['active_quests_observation'],['complete','partial','cached','unavailable'],true) ||
             ($payload['active_quests_observation']==='unavailable' && $payload['active_quests']!==[]))) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload.active_quests_observation','issue'=>'invalid']]);
        }
        foreach ($payload['active_quests'] as $index => $quest) {
            $quest = synth_protocol_validate_quest_state($quest, 'payload.active_quests.' . $index, $version);
            $key = strtoupper($quest['form_id']) . '|' . strtolower($quest['origin_plugin']);
            if (isset($questSeen[$key])) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.active_quests', 'issue' => 'duplicate_identity']]);
            }
            $questSeen[$key] = true;
            $payload['active_quests'][$index] = $quest;
        }
        $referenceSeen = [];
        foreach ($payload['nearby_items'] as $index => $item) {
            $item = synth_protocol_validate_nearby_item($item, 'payload.nearby_items.' . $index);
            $key = strtoupper($item['reference_id']);
            if (isset($referenceSeen[$key])) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.nearby_items', 'issue' => 'duplicate_reference']]);
            }
            $referenceSeen[$key] = true;
            $payload['nearby_items'][$index] = $item;
        }
        foreach ($payload['points_of_interest'] as $index => $poi) {
            $poi = synth_protocol_validate_point_of_interest($poi, 'payload.points_of_interest.' . $index);
            $key = strtoupper($poi['reference_id']);
            if (isset($referenceSeen[$key])) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.points_of_interest', 'issue' => 'duplicate_reference']]);
            }
            $referenceSeen[$key] = true;
            $payload['points_of_interest'][$index] = $poi;
        }
    } elseif ($type === 'activate') {
        synth_protocol_expect_exact_keys($payload, ['actor', 'source'], [], 'payload');
        $payload['actor'] = synth_protocol_validate_identity($payload['actor'] ?? null, 'payload.actor');
        $allowedSources = $version === 2 ? ['manual', 'automatic', 'manual_off'] : ['manual', 'automatic'];
        if (!in_array($payload['source'] ?? null, $allowedSources, true)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.source', 'issue' => 'invalid']]);
        }
    } elseif ($type === 'trigger') {
        synth_protocol_expect_exact_keys($payload, ['kind', 'actor'],
            $version === 2 ? ['game_time_ticks', 'instruction', 'text', 'capture_id', 'previous_context_sequence', 'event_id', 'candidates', 'reply_to_request_id', 'reply_to_line_id', 'scene_context_sequence', 'performer_role', 'last_interaction_gamets', 'meeting_place', ...\Synth\Managers\Conversation\ConversationManager::payloadKeys($type, $version)] : ['game_time_ticks', 'instruction', 'text'], 'payload');
        if (array_key_exists('last_interaction_gamets', $payload)
            && (($payload['kind'] ?? null) !== 'auto_greeting'
                || !is_int($payload['last_interaction_gamets'])
                || $payload['last_interaction_gamets'] < 0
                || $payload['last_interaction_gamets'] > 9007199254740991)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.last_interaction_gamets', 'issue' => 'invalid']]);
        }
        if (array_key_exists('meeting_place', $payload)
            && (($payload['kind'] ?? null) !== 'auto_greeting'
                || !is_string($payload['meeting_place'])
                || trim($payload['meeting_place']) === ''
                || strlen($payload['meeting_place']) > 255)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.meeting_place', 'issue' => 'invalid']]);
        }
        $payload['actor'] = synth_protocol_validate_identity($payload['actor'] ?? null, 'payload.actor');
        if (!in_array($payload['kind'] ?? null, [
            'auto_greeting', 'bored', 'combat_bark', 'rechat',
            'external_comment', 'external_reaction', 'external_tts', ...($version === 2 ? ['quest_updated','player_reaction','companion_combat_comment','world_reaction','overheard_reaction','reading_continue'] : []),
        ], true)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.kind', 'issue' => 'invalid']]);
        }
        if (array_key_exists('performer_role', $payload)
            && (!in_array($payload['kind'] ?? null, ['bored', 'rechat'], true)
                || !in_array($payload['performer_role'], ['musician', 'other'], true))) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.performer_role', 'issue' => 'invalid']]);
        }
        if (array_key_exists('game_time_ticks', $payload) &&
            (!is_int($payload['game_time_ticks']) || $payload['game_time_ticks'] < 1 ||
             $payload['game_time_ticks'] > 9007199254740991)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.game_time_ticks', 'issue' => 'invalid']]);
        }
        // Companion read-aloud continuation (ReadingManager\CompanionReading): the reader and nothing else.
        if (($payload['kind'] ?? null) === 'reading_continue' && array_key_exists('game_time_ticks', $payload)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.game_time_ticks', 'issue' => 'invalid']]);
        }
        if (($payload['kind'] ?? null) === 'auto_greeting' && !array_key_exists('game_time_ticks', $payload)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.game_time_ticks', 'issue' => 'required']]);
        }
        foreach (['instruction', 'text'] as $field) {
            if (array_key_exists($field, $payload)
                && (!is_string($payload[$field]) || trim($payload[$field]) === '' || strlen($payload[$field]) > 1000)) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.' . $field, 'issue' => 'invalid']]);
            }
        }
        $kind = strval($payload['kind'] ?? '');
        if (array_key_exists('scene_context_sequence',$payload)
            && ($kind!=='rechat' || !isset($payload['reply_to_request_id'],$payload['reply_to_line_id'])
                || !is_int($payload['scene_context_sequence']) || $payload['scene_context_sequence']<1
                || $payload['scene_context_sequence']>9007199254740991)) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload.scene_context_sequence','issue'=>'invalid']]);
        }
        if (array_key_exists('reply_to_request_id',$payload) || array_key_exists('reply_to_line_id',$payload)) {
            foreach (['reply_to_request_id','reply_to_line_id'] as $field) {
                if ($kind!=='rechat' || !is_string($payload[$field] ?? null)
                    || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$payload[$field])) {
                    synth_protocol_fail('invalid_payload',422,[['field'=>'payload.'.$field,'issue'=>'invalid_rechat_parent']]);
                }
            }
        }
        if (in_array($kind,['player_reaction','companion_combat_comment','world_reaction','overheard_reaction'],true)
            ? (!is_string($payload['event_id'] ?? null)
                || !preg_match(match ($kind) {'world_reaction' => '/^world:([1-9][0-9]{0,15})$/D',
                    'overheard_reaction' => '/^dialogue:([1-9][0-9]{0,15})$/D', default => '/^player:([1-9][0-9]{0,15})$/D'},$payload['event_id'],$eventNumber)
                || intval($eventNumber[1])>9007199254740991 || array_key_exists('game_time_ticks',$payload))
            : array_key_exists('event_id',$payload)) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload.event_id','issue'=>'invalid']]);
        }
        // Offered speakers: shapes here, the actor among them and one playthrough in EventCommentSpeaker.
        if (array_key_exists('candidates',$payload) || in_array($kind,['world_reaction','overheard_reaction'],true)) {
            if (!in_array($kind,['player_reaction','world_reaction','overheard_reaction','quest_updated'],true) || !is_array($payload['candidates'] ?? null))
                synth_protocol_fail('invalid_payload',422,[['field'=>'payload.candidates','issue'=>'invalid']]);
            foreach ($payload['candidates'] as $index=>$candidate)
                $payload['candidates'][$index]=synth_protocol_validate_identity($candidate,'payload.candidates.'.$index);
            if (\Synth\Managers\ContextManager\EventCommentSpeaker::offeredKeys($payload)===null)
                synth_protocol_fail('invalid_payload',422,[['field'=>'payload.candidates','issue'=>'invalid']]);
        }
        if ($kind === 'quest_updated'
            ? (!is_int($payload['previous_context_sequence'] ?? null) || $payload['previous_context_sequence'] < 1
                || $payload['previous_context_sequence'] > 9007199254740991)
            : array_key_exists('previous_context_sequence', $payload)) {
            synth_protocol_fail('invalid_payload', 422, [['field'=>'payload.previous_context_sequence','issue'=>'invalid']]);
        }
        if (array_key_exists('capture_id', $payload) && ($kind !== 'external_reaction'
            || !is_string($payload['capture_id'])
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $payload['capture_id']))) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.capture_id', 'issue' => 'invalid']]);
        }
        if ($kind === 'external_reaction' && !array_key_exists('instruction', $payload)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.instruction', 'issue' => 'required']]);
        }
        if ($kind === 'external_tts' && !array_key_exists('text', $payload)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.text', 'issue' => 'required']]);
        }
        if (($kind === 'external_reaction' && array_key_exists('text', $payload))
            || ($kind === 'external_tts' && array_key_exists('instruction', $payload))
            || (!in_array($kind, ['external_reaction', 'external_tts'], true)
                && (array_key_exists('instruction', $payload) || array_key_exists('text', $payload)))) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload', 'issue' => 'unexpected_external_text']]);
        }
    } elseif ($type === 'social_task_request') {
        if ($version!==2 || !synth_social_request_valid($payload))synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'explicit_social_instruction_required']]);
        $payload['performer']=synth_protocol_validate_identity($payload['performer'],'payload.performer');
    } elseif ($type === 'social_task_progress') {
        if ($version!==2 || !synth_social_progress_valid($payload))synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'owned_social_progress_required']]);
    } elseif ($type === 'diary_request') {
        synth_protocol_expect_exact_keys($payload,['actors','include_player','include_narrator','reason'],[],'payload');
        if ($version!==2 || !is_array($payload['actors'] ?? null) || !array_is_list($payload['actors'])
            || count($payload['actors'])>16 || !is_bool($payload['include_player'] ?? null)
            || !is_bool($payload['include_narrator'] ?? null) || !in_array($payload['reason'] ?? '',['manual','sleep','wait'],true)
            || (!$payload['actors'] && !$payload['include_narrator'] && !$payload['include_player'])) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'character_diary_required']]);
        }
        $seen=[];
        foreach ($payload['actors'] as $index=>$actor) {
            $actor=synth_protocol_validate_identity($actor,'payload.actors.'.$index);
            $key=strtoupper($actor['form_id']).'|'.strtolower($actor['origin_plugin']).'|'.$actor['playthrough_id'];
            if (isset($seen[$key])) synth_protocol_fail('invalid_payload',422,[['field'=>'payload.actors','issue'=>'duplicate_identity']]);
            $seen[$key]=true;$payload['actors'][$index]=$actor;
        }
    } elseif ($type === 'profile_refresh') {
        // v2 `requested`: the refresh answers an "Update now" from the NPC editor (profile.refresh_requested).
        synth_protocol_expect_exact_keys($payload, ['actors', 'include_narrator'], $version === 2 ? ['requested'] : [], 'payload');
        if (!is_array($payload['actors'] ?? null) || !array_is_list($payload['actors']) ||
            count($payload['actors']) > 16 || !is_bool($payload['include_narrator'] ?? null)
            || (array_key_exists('requested', $payload) && !is_bool($payload['requested']))) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload', 'issue' => 'invalid']]);
        }
        $seen = [];
        foreach ($payload['actors'] as $index => $actor) {
            $actor = synth_protocol_validate_identity($actor, 'payload.actors.' . $index);
            $key = strtoupper($actor['form_id']) . '|' . strtolower($actor['origin_plugin']) . '|' .
                $actor['playthrough_id'];
            if (isset($seen[$key])) {
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.actors', 'issue' => 'duplicate_identity']]);
            }
            $seen[$key] = true;
            $payload['actors'][$index] = $actor;
        }
    } elseif ($type === 'action_result') {
        synth_protocol_expect_exact_keys($payload, ['result'], [], 'payload');
        $payload['result'] = synth_protocol_validate_action_result($payload['result'] ?? null, 'payload.result', $version);
    } elseif ($type === 'speech_receipt') {
        synth_protocol_expect_exact_keys($payload,['dialogue_request_id','line_id','character','outcome'],[],'payload');
        if ($version!==2 || !synth_protocol_valid_id($payload['dialogue_request_id'] ?? null)
            || !is_string($payload['line_id'] ?? null) || strlen($payload['line_id'])>160
            || preg_match('/^'.preg_quote($payload['dialogue_request_id'],'/').':dialogue:[1-9][0-9]{0,5}$/D',$payload['line_id'])!==1
            || !in_array($payload['outcome'] ?? '',['audio_completed','text_presented','interrupted','failed','skipped'],true)) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'owned_speech_receipt_required']]);
        }
        $payload['character']=synth_protocol_validate_identity($payload['character'] ?? null,'payload.character');
    } elseif ($type === 'note_read' || $type === 'note_share') {
        // Readable notes (managers/ReadingManager/ReadableNotes): v2 only, closed payloads.
        if ($version!==2) synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'note_v2_required']]);
        synth_protocol_expect_exact_keys($payload,$type==='note_share' ? ['mode'] : ['book','body'],$type==='note_share' ? [] : ['title'],'payload');
        try {$payload=\Synth\Managers\ReadingManager\ReadableNotes::validatePayload($type,$payload);}
        catch (DomainException $error) {synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>$error->getMessage()]]);}
    } elseif ($type === 'npc_add') {
        // Object NPCs (managers/NpcRegistration/ObjectNpcWire): v2 only, a closed register or list payload.
        if ($version!==2) synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'npc_add_v2_required']]);
        if (array_key_exists('actor',$payload)) $payload['actor']=synth_protocol_validate_identity($payload['actor'],'payload.actor');
        try {$payload=\Synth\Managers\NpcRegistration\ObjectNpcWire::validatePayload($payload);}
        catch (DomainException $error) {synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>$error->getMessage()]]);}
    } elseif ($type === 'place_name') {
        // `/place` from the game chat and the Custom Location card (managers/LocationManager/LocationPlaceWire): v2 only, a name and
        // an optional description, or a card action with its fields.
        if ($version!==2) synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'place_name_v2_required']]);
        try {$payload=\Synth\Managers\LocationManager\LocationPlaceWire::validatePayload($payload);}
        catch (DomainException $error) {synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>$error->getMessage()]]);}
    } elseif ($type === 'npc_hypnosis') {
        // In-game Hypnosis (managers/CharacterManager/NpcHypnosisWire): v2 only, a closed apply or undo payload.
        if ($version!==2) synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'npc_hypnosis_v2_required']]);
        if (!array_key_exists('actor',$payload)) synth_protocol_fail('invalid_payload',422,[['field'=>'payload.actor','issue'=>'required']]);
        $payload['actor']=synth_protocol_validate_identity($payload['actor'],'payload.actor');
        try {$payload=\Synth\Managers\CharacterManager\NpcHypnosisWire::validatePayload($payload);}
        catch (DomainException $error) {synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>$error->getMessage()]]);}
    } elseif (in_array($type,['narrator_command','narrator_turn','narrator_receipt'],true)) {
        require_once dirname(__DIR__, 3).'/lib'.'/synth_private_narrator.php';
        $payload=synth_private_narrator_validate_payload($type,$payload);
    } elseif ($type === 'location_catalog') {
        $payload = \Synth\Managers\LocationManager\LocationCatalog::validatePayload($payload);
    } elseif (in_array($type, \Synth\Managers\NpcRegistration\RuntimeActorWire::TYPES, true)) {
        if ($version !== 2) synth_protocol_fail('invalid_payload', 422, [['field' => 'payload', 'issue' => 'v2_required']]);
        $payload = \Synth\Managers\NpcRegistration\RuntimeActorWire::validatePayload($type, $payload);
    } elseif ($type === 'save_created') {
        synth_protocol_expect_exact_keys($payload, ['playthrough_id'], [], 'payload');
        if ($version !== 2 || !synth_protocol_valid_id($payload['playthrough_id'] ?? null)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.playthrough_id', 'issue' => 'invalid_id']]);
        }
    } elseif ($type === 'save_rollback') {
        $check = ($payload['decision'] ?? null) === 'check';
        synth_protocol_expect_exact_keys($payload, $check ? ['playthrough_id', 'decision'] : ['playthrough_id', 'decision', 'through'], [], 'payload');
        if ($version !== 2 || !synth_protocol_valid_id($payload['playthrough_id'] ?? null)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.playthrough_id', 'issue' => 'invalid_id']]);
        }
        if (!in_array($payload['decision'], ['check', 'keep', 'delete'], true))
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.decision', 'issue' => 'invalid_enum']]);
        if (!$check && (!is_int($payload['through']) || $payload['through'] < 1 || $payload['through'] > 9007199254740991))
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.through', 'issue' => 'invalid_range']]);
    } elseif ($type === 'cancel') {
        $extended = $version === 2 && (array_key_exists('scope', $payload) || array_key_exists('reason', $payload)
            || array_key_exists('conversation_id', $payload));
        synth_protocol_expect_exact_keys($payload, $extended ? [] : ['cancel_request_id'],
            $extended ? ['cancel_request_id', 'conversation_id', 'scope', 'reason'] : [], 'payload');
        \Synth\Managers\Conversation\ConversationManager::validateCancel($payload);
    } elseif ($type === 'halt') {
        synth_protocol_expect_exact_keys($payload, [], [], 'payload');
    }

    return $payload;
}

function synth_protocol_validate_event(array $event): array
{
    $required = [
        'schema', 'protocol_version', 'type', 'session_id', 'request_id', 'turn_id', 'generation', 'game',
        'runtime_variant', 'client_version', 'runtime_version', 'capabilities', 'payload',
    ];
    $version = $event['protocol_version'] ?? null;
    if ($version === 2) $required[] = 'context_sequence';
    synth_protocol_expect_exact_keys($event, $required, [], 'event');

    $types = ['init', 'input_text', 'input_audio', 'context', 'activate', 'trigger', 'profile_refresh', 'diary_request', 'action_result', 'cancel', 'halt'];
    if ($version === 2) array_push($types,'control','social_task_request','social_task_progress','speech_receipt',
        'narrator_command','narrator_turn','narrator_receipt','location_catalog','save_created','save_rollback','note_read','note_share','npc_hypnosis','npc_add','place_name',
        ...\Synth\Managers\NpcRegistration\RuntimeActorWire::TYPES);
    $valid = in_array($version, [1, 2], true)
        && $event['schema'] === 'synth.event.v' . $version
        && in_array($event['type'], $types, true)
        && synth_protocol_valid_id($event['session_id'])
        && synth_protocol_valid_id($event['request_id'])
        && synth_protocol_valid_id($event['turn_id'])
        && is_int($event['generation'])
        && $event['generation'] >= 1
        && $event['generation'] <= 9007199254740991
        && $event['game'] === 'fo4'
        && in_array($event['runtime_variant'], ['flat', 'vr'], true)
        && is_string($event['client_version'])
        && strlen($event['client_version']) >= 1
        && strlen($event['client_version']) <= 64
        && is_string($event['runtime_version'])
        && strlen($event['runtime_version']) >= 1
        && strlen($event['runtime_version']) <= 64;
    if (!$valid) {
        synth_protocol_fail('invalid_envelope', 422, [['field' => 'event', 'issue' => 'invalid']]);
    }
    if ($version === 2) {
        $bound = in_array($event['type'], ['input_text', 'input_audio', 'activate', 'trigger', 'profile_refresh', 'diary_request', 'action_result','social_task_request','social_task_progress','speech_receipt','narrator_command','narrator_turn','narrator_receipt','note_read','note_share','npc_hypnosis'], true);
        $sequence = $event['context_sequence'];
        if (!is_int($sequence) || $sequence > 9007199254740991
            || ($bound ? $sequence < 1 : $sequence !== 0)) {
            synth_protocol_fail('invalid_context_binding', 422, [['field' => 'context_sequence', 'issue' => 'invalid']]);
        }
    }
    // v2 accepts up to 256 capabilities (advertised as capabilities_max); v1 keeps 128.
    if (!is_array($event['capabilities']) || !array_is_list($event['capabilities'])
        || count($event['capabilities']) > ($version === 2 ? 256 : 128)) {
        synth_protocol_fail('invalid_capabilities', 422, [['field' => 'event.capabilities', 'issue' => 'invalid']]);
    }
    $seen = [];
    foreach ($event['capabilities'] as $capability) {
        if (!is_string($capability)
            || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $capability) !== 1
            || isset($seen[$capability])) {
            synth_protocol_fail('invalid_capabilities', 422, [['field' => 'event.capabilities', 'issue' => 'invalid']]);
        }
        $seen[$capability] = true;
    }
    if ((isset($seen['action.worn_gear.v1']) || isset($seen['action.vr_worn_gear.v1']))
        && !\Synth\Managers\ActionsManager\WornGear::supported($event))
        synth_protocol_fail('invalid_worn_gear_capability', 422);
    if (isset($seen['action.vr_exchange.v1']) && !\Synth\Managers\ActionsManager\ActionEligibility::vrExchangeAvailable($event))
        synth_protocol_fail('invalid_vr_exchange_capability', 422);
    if (isset($seen['action.consume_inventory']) && ($version !== 2 || $event['runtime_variant'] !== 'flat'
        || !isset($seen['action.consume'], $seen['action.inventory_observation'], $seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_consumption_capability', 422);
    if (isset($seen['action.transfer_inventory']) && ($version !== 2 || $event['runtime_variant'] !== 'flat'
        || !isset($seen['action.give_item_to'], $seen['action.inventory_observation'], $seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_transfer_capability', 422);
    if (isset($seen['action.caps_inventory']) && ($version !== 2 || $event['runtime_variant'] !== 'flat'
        || !isset($seen['action.transfer_inventory'], $seen['action.give_caps_to'], $seen['action.give_item_to'],
            $seen['action.inventory_observation'], $seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_caps_capability', 422);
    if (isset($seen['action.player_caps_inventory']) && ($version !== 2 || $event['runtime_variant'] !== 'flat'
        || !isset($seen['action.take_caps_from_player'], $seen['action.caps_inventory'], $seen['action.give_caps_to'],
            $seen['action.transfer_inventory'], $seen['action.give_item_to'], $seen['action.inventory_observation'], $seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_player_caps_capability', 422);
    if (isset($seen['action.player_item_inventory']) && ($version !== 2 || $event['runtime_variant'] !== 'flat'
        || !isset($seen['action.take_item_from_player'], $seen['action.transfer_inventory'], $seen['action.give_item_to'],
            $seen['action.inventory_observation'], $seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_player_item_capability', 422);
    if (isset($seen['action.gift_menu_inventory']) && ($version!==2 || $event['runtime_variant']!=='flat'
        || !isset($seen['action.open_inventory'],$seen['action.transfer_inventory'],$seen['action.give_item_to'],
            $seen['action.inventory_observation'],$seen['dialogue.turn_ownership']))) synth_protocol_fail('invalid_gift_menu_capability',422);
    if (isset($seen['action.trade_confirmation']) && ($version!==2 || $event['runtime_variant']!=='flat'
        || !isset($seen['action.barter'],$seen['action.player_caps_inventory'],$seen['action.give_item_to'],$seen['action.transfer_inventory'],
            $seen['action.inventory_observation'],$seen['dialogue.turn_ownership']))
        // VR sells over its exchange, approved once in its VR approval flow.
        && ($event['runtime_variant']!=='vr' || !isset($seen['action.barter'])
            || !\Synth\Managers\ActionsManager\ActionEligibility::vrExchangeAvailable($event))) synth_protocol_fail('invalid_trade_capability',422);
    // The game asks the player before a narrator cheat action and answers with a receipt (managers/ActionsManager).
    // VR 1.2.72 asks in its one VR approval flow.
    $confirmRuntime = $event['runtime_variant']==='flat' || ($event['runtime_variant']==='vr' && ($event['runtime_version'] ?? '')==='1.2.72');
    if (isset($seen['action.player_confirm']) && ($version!==2 || !$confirmRuntime
        || !isset($seen['dialogue.turn_ownership']))) synth_protocol_fail('invalid_player_confirm_capability',422);
    if ($event['type'] === 'action_result' && ($event['payload']['result']['schema'] ?? '') === 'synth.action.confirm-result.v2'
        && ($version !== 2 || !$confirmRuntime || intval($event['context_sequence'] ?? 0) < 1
            || !isset($seen['action.player_confirm'], $seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_player_confirm_capability', 422);
    if ((isset($seen['social.tasks.v1']) || in_array($event['type'],['social_task_request','social_task_progress'],true)) && !synth_social_supported($event))
        synth_protocol_fail('invalid_social_capability',422);
    if ($event['type'] === 'location_catalog' && !\Synth\Managers\LocationManager\LocationCatalog::isSupported($event))
        synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'location_catalog_capability_required']]);
    if (in_array($event['type'], \Synth\Managers\NpcRegistration\RuntimeActorWire::TYPES, true)
        && (!\Synth\Managers\NpcRegistration\RuntimeActorWire::isSupported($event) || intval($event['context_sequence'] ?? -1) !== 0))
        synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'runtime_actors_capability_required']]);
    \Synth\Managers\NpcRegistration\RuntimeActorWire::beginEvent($event);
    $event['payload'] = synth_protocol_validate_payload($event['type'], $event['payload'], $event['protocol_version']);
    if ($event['type'] === 'save_created' && (!isset($seen['session.save_created']) || intval($event['context_sequence'] ?? -1) !== 0))
        synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'save_created_capability_required']]);
    if ($event['type'] === 'save_rollback' && (!isset($seen['session.save_rollback']) || !isset($seen['context.saved_anchor'])
        || intval($event['context_sequence'] ?? -1) !== 0))
        synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'save_rollback_capability_required']]);
    \Synth\Managers\Conversation\ConversationManager::validateEvent($event, $seen);
    if ($event['type'] === 'action_result' && in_array($event['payload']['result']['schema'] ?? '',
        ['synth.action.result.v2', 'synth.action.transfer-result.v2'], true)) {
        if ($event['protocol_version'] !== 2 || intval($event['context_sequence'] ?? 0) < 1 || !in_array('action.inventory_observation', $event['capabilities'], true)
            || !in_array('dialogue.turn_ownership', $event['capabilities'], true))
            synth_protocol_fail('invalid_action_inventory_capability', 422);
        $transfer = $event['payload']['result']['schema'] === 'synth.action.transfer-result.v2';
        if ($transfer && !isset($seen['action.transfer_inventory']) && !isset($seen['action.vr_exchange.v1'])) synth_protocol_fail('invalid_transfer_capability', 422);
        foreach ($transfer ? ['inventory', 'recipient_inventory'] : ['inventory'] as $key)
            if (count($event['payload']['result'][$key]['items']) > 32 && (($event['runtime_variant'] !== 'flat'
                && ($event['runtime_variant'] !== 'vr' || ($event['runtime_version'] ?? '') !== '1.2.72'))
                || !isset($seen['context.inventory_512']))) synth_protocol_fail('invalid_action_inventory_limit', 422);
    }
    if ($event['type']==='context' && array_key_exists('location_ref',$event['payload']['world']??[]) && !isset($seen['context.location_identity']))
        synth_protocol_fail('invalid_payload',422,[['field'=>'payload.world.location_ref','issue'=>'location_identity_capability_required']]);
    if ($event['type']==='context' && array_key_exists('settlements',$event['payload']) && !\Synth\Managers\WorldManager\SettlementContext::supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'payload.settlements','issue'=>'settlements_capability_required']]);
    if ($event['type']==='context' && array_key_exists('location_ancestry',$event['payload']['world']??[]) && !synth_location_ancestry_supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'payload.world.location_ancestry','issue'=>'location_ancestry_capability_required']]);
    $vrWait = isset($seen['context.vr_wait_state.v1']) || isset($seen['action.vr_wait_verified.v1']);
    $flatWait = isset($seen['context.wait_state']) || isset($seen['action.wait_verified']);
    if (($vrWait && $event['runtime_variant'] !== 'vr') || ($flatWait && $event['runtime_variant'] !== 'flat'))
        synth_protocol_fail('invalid_wait_capability',422);
    if ($vrWait || $flatWait ||
        ($event['runtime_variant']==='vr' && (isset($seen['action.wait_here']) || isset($seen['action.release_wait'])))) {
        require_once dirname(__DIR__,3).'/managers/ActionsManager/Native/synth_wait_actions.php';
        if ($event['protocol_version']!==2 || !synth_wait_runtime_supported($event) || !isset($seen['dialogue.turn_ownership']))
            synth_protocol_fail('invalid_wait_capability',422);
    }
    if ($event['type']==='context') foreach($event['payload']['actor_states'] ?? [] as $state) {
        if(array_key_exists('wait_held',$state) && !isset($seen[$event['runtime_variant']==='vr'?'context.vr_wait_state.v1':'context.wait_state']))
            synth_protocol_fail('invalid_wait_state',422,[['field'=>'capabilities','issue'=>'wait_state_capability_required']]);
    }
    $conversationIntent=$event['type']==='input_text' && is_array($event['payload']) && array_key_exists('intent',$event['payload']);
    if ($conversationIntent && intval($event['context_sequence'] ?? 0)<1)
        synth_protocol_fail('invalid_payload',422,[['field'=>'context_sequence','issue'=>'conversation_intent_unbound']]);
    // A speech receipt is owned by either receipt contract: /talk (native_turn) or ordinary delivery receipts.
    $deliveryReceipts=isset($seen['dialogue.delivery_receipts']);
    if ($deliveryReceipts && ($event['protocol_version']!==2 || !isset($seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'delivery_receipts_capability_required']]);
    if ((($event['type']==='speech_receipt' && !$deliveryReceipts) || $conversationIntent || isset($seen['dialogue.native_turn']))
        && ($event['protocol_version']!==2 || !isset($seen['dialogue.native_turn']) || !isset($seen['dialogue.turn_ownership'])))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'native_turn_capability_required']]);
    // Readable notes are flat-only; a VR or partial declaration is refused rather than silently ignored.
    if ((isset($seen['note.read.v1']) || isset($seen['note.share.v1']) || str_starts_with($event['type'],'note_'))
        && !\Synth\Managers\ReadingManager\ReadableNotes::supported($event,isset($seen['note.share.v1']) || $event['type']==='note_share'))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_note_capability_required']]);
    // Object NPCs are flat-only; a VR, v1 or undeclared use is refused rather than silently ignored.
    if ((isset($seen[\Synth\Managers\NpcRegistration\ObjectNpcWire::CAPABILITY]) || $event['type']==='npc_add')
        && !\Synth\Managers\NpcRegistration\ObjectNpcWire::supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_object_npc_capability_required']]);
    // `/place` reads the position over game RPC, so it needs that capability.
    if ($event['type']==='place_name' && !\Synth\Managers\LocationManager\LocationPlaceWire::supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'place_name_capability_required']]);
    // In-game Hypnosis is flat-only; a VR, v1 or undeclared use is refused rather than silently ignored.
    if ((isset($seen[\Synth\Managers\CharacterManager\NpcHypnosisWire::CAPABILITY]) || $event['type']==='npc_hypnosis')
        && !\Synth\Managers\CharacterManager\NpcHypnosisWire::supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_npc_hypnosis_capability_required']]);
    if (isset($seen[\Synth\Managers\CharacterManager\DrunkState::STUMBLE_CAPABILITY])
        && ($event['protocol_version'] !== 2
            || ($event['runtime_variant'] !== 'flat'
                && ($event['runtime_variant'] !== 'vr' || ($event['runtime_version'] ?? '') !== '1.2.72'))))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_drunk_stumble_required']]);
    // Sleep runs on flat and VR 1.2.72 (VrNpcAction cell bed scan + VR SYNTHWait.pex SleepByFormIds).
    if (isset($seen['action.sleep']) && $event['runtime_variant'] !== 'flat'
        && ($event['runtime_variant'] !== 'vr' || ($event['runtime_version'] ?? '') !== '1.2.72'))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_sleep_capability_required']]);
    if (isset($seen[\Synth\Managers\ContextManager\WorldEvent::VR_DETAIL_CAPABILITY])
        && ($event['protocol_version'] !== 2 || $event['runtime_variant'] !== 'vr' || ($event['runtime_version'] ?? '') !== '1.2.72'))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'vr_detail_capability_required']]);
    if (isset($seen['runtime.frik']) && $event['runtime_variant'] !== 'vr')
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'vr_frik_capability_required']]);
    // Gesture idles are flat-only; a VR or v1 declaration is refused rather than silently ignored.
    if ((isset($seen[\Synth\Managers\DialogueManager\GestureCatalog::CAPABILITY])
        || isset($seen[\Synth\Managers\DialogueManager\GestureCatalog::CUSTOM_CAPABILITY])) && !\Synth\Managers\DialogueManager\GestureCatalog::supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_speech_gesture_capability_required']]);
    // Voice name addressing is flat-only; a VR or v1 declaration is refused rather than silently ignored. Candidates ride
    // only on a bound voice turn of a session that listed it.
    if (in_array(\Synth\Managers\ListenerManager\TurnAdmission::NAME_TARGETING_CAPABILITY, $event['capabilities'], true)
        && !\Synth\Managers\ListenerManager\TurnAdmission::nameTargetingSupported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_name_targeting_capability_required']]);
    if ($event['type']==='input_audio' && is_array($event['payload']) && array_key_exists('name_candidates',$event['payload'])
        && (!\Synth\Managers\ListenerManager\TurnAdmission::nameTargetingSupported($event) || intval($event['context_sequence'] ?? 0)<1))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'name_targeting_capability_required']]);
    if ($event['type'] === 'input_text' && is_array($event['payload']) && array_key_exists('selected_reply', $event['payload'])
        && ($event['payload']['selected_reply'] !== true || ($event['protocol_version'] ?? null) !== 2
            || ($event['runtime_variant'] === 'vr'
                ? $event['runtime_version'] !== '1.2.72' || !isset($seen['dialogue.vr_suggestions.v1'], $seen['control.menu'])
                : !isset($seen['dialogue.suggestions.v1'], $seen['menu.profile_scene.v1']))
            || ($event['payload']['control']['mode'] ?? null) !== 'AUTOCHAT' || isset($event['payload']['intent'])
            || ($event['payload']['text_origin'] ?? 'typed') !== 'typed' || ($event['context_sequence'] ?? 0) < 1
            || array_key_exists('audience_intent', $event['payload']))) {
        synth_protocol_fail('invalid_payload', 422, [['field'=>'payload.selected_reply','issue'=>'invalid']]);
    }
    // A described Interact action (flat wheel) rides on the wheel's grants; InteractManager owns its rules.
    $actionIssue = \Synth\Managers\InteractManager\PlayerAction::issue($event);
    if ($actionIssue !== null) synth_protocol_fail('invalid_payload', 422, [$actionIssue]);
    $actionRefusal = \Synth\Managers\InteractManager\PlayerAction::refusal($event);
    if ($actionRefusal !== null) synth_protocol_fail($actionRefusal, $actionRefusal === 'rate_limited' ? 429 : 409);
    $originIssue = \Synth\Managers\ListenerManager\TurnAdmission::textOriginIssue($event);
    if ($originIssue !== null) synth_protocol_fail('invalid_payload',422,[$originIssue]);
    // Daily routines are applied by the flat game only; a VR or v1 declaration is refused rather than silently ignored.
    if (isset($seen[\Synth\Managers\NpcTaskManager\NpcSchedules::CAPABILITY]) && !\Synth\Managers\NpcTaskManager\NpcSchedules::supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_npc_schedules_capability_required']]);
    // Music performer_role rides only on v2 events that advertise music.performance.v1 (both flat and VR).
    if (is_array($event['payload']) && array_key_exists('performer_role', $event['payload'])
        && (($event['protocol_version'] ?? null) !== 2 || !isset($seen[\Synth\Managers\ActionsManager\PerformSongAction::CAPABILITY]))) {
        synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'music_performance_capability_required']]);
    }
    if (str_starts_with($event['type'],'narrator_') && !synth_private_narrator_supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'private_narrator_capability_required']]);
    if (\Synth\Managers\Narrator\NarratorObjectIdentity::grantMissing($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'narrator_object_capability_required']]);
    if (($narratorGrant=\Synth\Managers\Narrator\PrivateNarratorProtocol::grantMissing($event))!==null)
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>str_replace('.','_',$narratorGrant).'_required']]);
    $ownedRechat=in_array('dialogue.rechat.ownership',$event['capabilities'],true);
    $sceneRechat=in_array('dialogue.rechat.scene',$event['capabilities'],true);
    if (in_array($event['type'], ['input_text', 'input_audio'], true) && array_key_exists('rechat_roster', $event['payload'])) {
        $roster = $event['payload']['rechat_roster'];
        if (!$sceneRechat || !isset($seen['dialogue.manual_group.v1']) || $event['runtime_variant'] !== 'flat'
            || ($event['context_sequence'] ?? 0) < 1 || isset($event['payload']['audience_intent'])
            || ($event['payload']['control']['mode'] ?? '') === 'WHISPER'
            || !is_array($roster) || !array_is_list($roster) || !$roster || count($roster) > 6)
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.rechat_roster', 'issue' => 'invalid']]);
        $members = [];
        foreach ($roster as $index => $member) {
            $actor = synth_protocol_validate_identity($member, 'payload.rechat_roster.'.$index);
            $key = strtoupper($actor['form_id']).'|'.strtolower($actor['origin_plugin']).'|'.$actor['playthrough_id'];
            if (isset($members[$key]))
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.rechat_roster', 'issue' => 'duplicate']]);
            $members[$key] = true;
        }
    }
    if ($event['type']==='context' && array_key_exists('scene',$event['payload']['world'] ?? []) && !$sceneRechat) {
        synth_protocol_fail('invalid_payload',422,[['field'=>'payload.world.scene','issue'=>'scene_capability_required']]);
    }
    if ($sceneRechat && ($event['protocol_version']!==2 || !$ownedRechat)) {
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'rechat_scene_owner_required']]);
    }
    if ($event['protocol_version']===2 && $ownedRechat && !in_array('dialogue.turn_ownership',$event['capabilities'],true)) {
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'rechat_turn_owner_required']]);
    }
    if ($event['type']==='trigger' && $event['payload']['kind']==='rechat') {
        $hasScene=array_key_exists('scene_context_sequence',$event['payload']);
        if ($hasScene!==$sceneRechat || ($hasScene && $event['payload']['scene_context_sequence']<=$event['context_sequence'])) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload.scene_context_sequence','issue'=>'fresh_scene_required']]);
        }
        $hasParent=isset($event['payload']['reply_to_request_id'],$event['payload']['reply_to_line_id']);
        if ($hasParent!==($event['protocol_version']===2 && $ownedRechat)
            || ($hasParent && (intval($event['context_sequence'] ?? 0)<1
                || $event['payload']['reply_to_request_id']===$event['request_id']))) {
            synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'owned_rechat_parent_required']]);
        }
    }
    if (in_array('context.combat_contacts',$event['capabilities'],true) && !synth_combat_contacts_supported($event)) {
        synth_protocol_fail('invalid_combat_contacts',422,[['field'=>'capabilities','issue'=>'owned_flat_capabilities_required']]);
    }
    if (in_array('context.enemy_awareness',$event['capabilities'],true) && !synth_enemy_awareness_supported($event)) {
        synth_protocol_fail('invalid_enemy_awareness',422,[['field'=>'capabilities','issue'=>'owned_flat_capabilities_required']]);
    }
    if ($event['type'] === 'context') foreach ($event['payload']['actor_states'] ?? [] as $index => $state) {
        if (array_key_exists('combat_contacts',$state) && !synth_combat_contacts_supported($event)) {
            synth_protocol_fail('invalid_combat_contacts',422,[['field'=>'payload.actor_states.'.$index.'.combat_contacts','issue'=>'owned_flat_capabilities_required']]);
        }
        if (array_key_exists('actor_stats',$state) && !in_array('context.actor_stats',$event['capabilities'],true)) {
            synth_protocol_fail('invalid_actor_stats',422,[['field'=>'payload.actor_states.'.$index.'.actor_stats','issue'=>'capability_required']]);
        }
        if (array_key_exists('actor_condition',$state) && !in_array('context.actor_condition',$event['capabilities'],true)) {
            synth_protocol_fail('invalid_actor_condition',422,[['field'=>'payload.actor_states.'.$index.'.actor_condition','issue'=>'capability_required']]);
        }
        // Survival needs: the player's row only, and only with context.actor_condition.survival.v1.
        if (is_array($state['actor_condition'] ?? null) && array_key_exists('survival',$state['actor_condition'])
            && (!\Synth\Managers\ContextManager\ActorConditionValidator::survivalSupported($event) || ($state['actor']['form_id'] ?? '')!=='0x00000014')) {
            synth_protocol_fail('invalid_actor_condition',422,[['field'=>'payload.actor_states.'.$index.'.actor_condition.survival','issue'=>'player_capability_required']]);
        }
        if (array_key_exists('enemy_awareness',$state) && !synth_enemy_awareness_supported($event)) {
            synth_protocol_fail('invalid_enemy_awareness',422,[['field'=>'payload.actor_states.'.$index.'.enemy_awareness','issue'=>'owned_flat_capabilities_required']]);
        }
        if (array_key_exists('combat_target', $state) && ($event['protocol_version'] !== 2 || !in_array('context.combat_targets', $event['capabilities'], true))) {
            synth_protocol_fail('invalid_combat_target', 422, [['field' => 'payload.actor_states.' . $index . '.combat_target', 'issue' => 'capability_required']]);
        }
        // VR 1.2.72 takes the same 512-row extension as flat.
        if (count($state['inventory']) > 32 && ($event['protocol_version'] !== 2 || ($event['runtime_variant'] !== 'flat'
            && ($event['runtime_variant'] !== 'vr' || ($event['runtime_version'] ?? '') !== '1.2.72'))
            || !in_array('context.inventory_512', $event['capabilities'], true))) {
            synth_protocol_fail('invalid_actor_state', 422,
                [['field'=>'payload.actor_states.'.$index.'.inventory','issue'=>'flat_inventory_512_required']]);
        }
    }
    if ($event['type']==='trigger' && $event['payload']['kind']==='player_reaction'
        && ($event['protocol_version']!==2 || ($event['runtime_variant']!=='flat' && !\Synth\Managers\ContextManager\VrPlayerEvents::admits($event))
            || !in_array('context.player_events',$event['capabilities'],true)
            || !in_array('dialogue.player_reactions',$event['capabilities'],true)))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'owned_flat_player_reaction_required']]);
    if ($event['type']==='trigger' && $event['payload']['kind']==='companion_combat_comment'
        && ($event['protocol_version']!==2 || ($event['runtime_variant']!=='flat' && !\Synth\Managers\ContextManager\VrPlayerEvents::admits($event))
            || count(array_diff(['context.player_events','dialogue.player_reactions','dialogue.companion_combat_comments'],
                $event['capabilities']))!==0))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'owned_flat_companion_comment_required']]);
    // Automatic read-aloud continuation is flat only: VR does not wire reading receipts.
    if ($event['type']==='trigger' && $event['payload']['kind']==='reading_continue'
        && ($event['protocol_version']!==2 || $event['runtime_variant']!=='flat'))
        synth_protocol_fail('invalid_payload',422,[['field'=>'runtime_variant','issue'=>'flat_reading_continue_required']]);
    if ($event['type']==='trigger' && (in_array($event['payload']['kind'],['world_reaction','overheard_reaction'],true) || array_key_exists('candidates',$event['payload']))
        && ($event['protocol_version']!==2 || ($event['runtime_variant']!=='flat'
            && ($event['payload']['kind']==='overheard_reaction' || !\Synth\Managers\ContextManager\VrPlayerEvents::eventCommentsAdmitted($event)))
            || !in_array('dialogue.event_comments',$event['capabilities'],true)
            || ($event['payload']['kind']==='world_reaction' && !in_array('context.world_events',$event['capabilities'],true))
            || ($event['payload']['kind']==='overheard_reaction' && !in_array('dialogue.overheard_reactions',$event['capabilities'],true))))
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'flat_event_comments_required']]);
    if ($event['type']==='context' && isset($event['payload']['player_event']['participants'])
        && !in_array('dialogue.companion_combat_comments',$event['capabilities'],true))
        synth_protocol_fail('invalid_player_event',422,[['field'=>'capabilities','issue'=>'companion_combat_comments_required']]);
    if ($event['type']==='context') foreach ($event['payload']['player_event']['participants'] ?? [] as $participant) {
        if ($participant['playthrough_id']!==$event['payload']['playthrough_id']
            || in_array($participant['form_id'],['0x00000000',$event['payload']['player']['form_id']],true))
            synth_protocol_fail('invalid_player_event',422,[['field'=>'participants','issue'=>'foreign_or_invalid_actor']]);
    }
    if ($event['type']==='context') foreach (array_merge($event['payload']['player_event']['joined'] ?? [],
        $event['payload']['player_event']['left'] ?? []) as $member) {
        if ($member['playthrough_id']!==$event['payload']['playthrough_id']
            || in_array($member['form_id'],['0x00000000',$event['payload']['player']['form_id']],true))
            synth_protocol_fail('invalid_player_event',422,[['field'=>'party','issue'=>'foreign_or_invalid_actor']]);
    }
    if ($event['type']==='trigger' && $event['payload']['kind']==='quest_updated'
        && ($event['protocol_version']!==2
            || (($event['runtime_variant']==='flat'
                ? (!in_array('dialogue.quest_reactions',$event['capabilities'],true)
                    || !in_array('context.quest_tracking',$event['capabilities'],true))
                : !\Synth\Managers\QuestManager\VrQuestStage::admitsReactions($event)))
            || $event['payload']['previous_context_sequence'] >= $event['context_sequence'])) {
        synth_protocol_fail('invalid_payload',422,[['field'=>'payload','issue'=>'owned_flat_quest_reaction_required']]);
    }
    if ($event['type']==='diary_request' &&
        (($event['payload']['reason']!=='manual' && !in_array('diary.automatic.'.$event['payload']['reason'],$event['capabilities'],true))
        || ($event['payload']['actors'] && !in_array('diary.manual.npc',$event['capabilities'],true))
        || ($event['payload']['include_narrator'] && !in_array('diary.manual.narrator',$event['capabilities'],true))
        || ($event['payload']['include_player'] && !in_array('diary.manual.player',$event['capabilities'],true)))) {
        synth_protocol_fail('invalid_payload',422,[['field'=>'capabilities','issue'=>'diary_capability_required']]);
    }
    if ($event['type'] === 'context' && array_key_exists('loaded_context', $event['payload'])
        && !in_array('context.saved_anchor', $event['capabilities'], true)) {
        synth_protocol_fail('invalid_payload', 422, [['field'=>'payload.loaded_context','issue'=>'capability_required']]);
    }
    if ($event['type'] === 'context' && array_key_exists('actor_events', $event['payload'])) {
        try {
            \Synth\Managers\ContextManager\ActorObservations::validateBatch($event);
        } catch (DomainException $error) {
            synth_protocol_fail($error->getMessage(), 422);
        }
    }
    if ($event['type']==='context' && array_key_exists('observed_dialogue',$event['payload'])
        && ($event['protocol_version']!==2 || $event['runtime_variant']!=='flat'
            || !in_array('context.observed_dialogue',$event['capabilities'],true)
            || (isset($event['payload']['observed_dialogue']['topic_kind']) && !in_array('context.dialogue_topic',$event['capabilities'],true))))
        synth_protocol_fail('invalid_observed_dialogue',422,[['field'=>'capabilities','issue'=>'flat_observed_dialogue_required']]);
    // The player's live faction standing needs context.player_standing.v1 (player_standing grant).
    if ($event['type']==='context' && array_key_exists('player_standing',$event['payload'])
        && !\Synth\Managers\ContextManager\PlayerStanding::isAllowedOn($event))
        synth_protocol_fail('invalid_player_standing',422,[['field'=>'capabilities','issue'=>'capability_required']]);
    // Live merchant vendor-chest stock needs context.merchant_stock.v1 and a merchant actor present in the scene.
    if ($event['type']==='context' && array_key_exists('merchant_stock',$event['payload'])
        && !\Synth\Managers\ContextManager\MerchantStock::isAllowedOn($event))
        synth_protocol_fail('invalid_merchant_stock',422,[['field'=>'payload.merchant_stock','issue'=>'capability_or_actor_required']]);
    // Detailed player Power Armor telemetry needs context.power_armor_detail.v1.
    if ($event['type']==='context' && array_key_exists('power_armor_detail',$event['payload'])
        && !\Synth\Managers\ContextManager\PowerArmorDetail::isAllowedOn($event))
        synth_protocol_fail('invalid_power_armor_detail',422,[['field'=>'payload.power_armor_detail','issue'=>'capability_required']]);
    // Real Fallout 4 career Pip-Boy misc stats need context.player_stats.v1.
    if ($event['type']==='context' && array_key_exists('player_stats',$event['payload'])
        && !\Synth\Managers\ContextManager\PlayerCareerStats::isAllowedOn($event))
        synth_protocol_fail('invalid_player_stats',422,[['field'=>'payload.player_stats','issue'=>'capability_required']]);
    // A meeting arrival comes only from a flat game that applies routines (NpcTaskManager).
    if ($event['type']==='context' && array_key_exists('schedule_arrival',$event['payload'])
        && !\Synth\Managers\NpcTaskManager\NpcSchedules::supported($event))
        synth_protocol_fail('invalid_payload',422,[['field'=>'payload.schedule_arrival','issue'=>'capability_required']]);
    if ($event['type']==='context' && array_key_exists('reading_event',$event['payload'])
        && !\Synth\Managers\ReadingManager\ReadingEvent::isAllowedOn($event))
        synth_protocol_fail('invalid_reading_event',422,[['field'=>'capabilities','issue'=>'reading_events_required']]);
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && !\Synth\Managers\ContextManager\WorldEvent::isAllowedOn($event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_required']]);
    // Lock picked, terminal hacked, items crafted and location cleared need their own listing (detail_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsDetail($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_detail_required']]);
    // Settlement built and items harvested need context.world_events.detail.v2 (detail_events_v2 grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsDetailV2($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_detail_v2_required']]);
    // The player getting addicted needs context.world_events.detail.v3 (detail_events_v3 grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsDetailV3($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_detail_v3_required']]);
    // Activator use (object_activated) needs context.world_events.activation.v1 (activation_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsActivation($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_activation_required']]);
    // A perk the player took (player_perk_gained) needs context.world_events.perk.v1 (perk_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsPerk($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_perk_required']]);
    // A survival illness (player_illness) needs context.world_events.illness.v1 (illness_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsIllness($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_illness_required']]);
    // A perk magazine the player read (player_magazine_read) needs context.world_events.magazine.v1 (magazine_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsMagazine($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_magazine_required']]);
    // A speech challenge result (player_speech_challenge) needs context.world_events.speech.v1 (speech_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsSpeech($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_speech_required']]);
    // A place the player discovered (location_discovered) needs context.world_events.discovery.v1 (discovery_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsDiscovery($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_discovery_required']]);
    // A radstorm starting or ending (weather_radstorm_*) needs flat context.world_events.radstorm.v1 (radstorm_events grant).
    if ($event['type']==='context' && array_key_exists('world_events',$event['payload'])
        && \Synth\Managers\ContextManager\WorldEvent::needsRadstorm($event['payload']['world_events'],$event))
        synth_protocol_fail('invalid_world_events',422,[['field'=>'capabilities','issue'=>'world_events_radstorm_required']]);
    // world.radstorm rides the same flat capability.
    if ($event['type']==='context' && is_array($event['payload']['world'] ?? null) && array_key_exists('radstorm',$event['payload']['world'])
        && ($event['runtime_variant']!=='flat'
            || !in_array(\Synth\Managers\ContextManager\WorldEvent::RADSTORM_CAPABILITY,$event['capabilities'],true)))
        synth_protocol_fail('invalid_world_state',422,[['field'=>'payload.world.radstorm','issue'=>'world_events_radstorm_required']]);
    if ($event['type']==='init' && array_key_exists('plugin_actions',$event['payload'])
        && !\Synth\Managers\ActionsManager\PluginActions::isAllowedOn($event))
        synth_protocol_fail('invalid_plugin_actions',422,[['field'=>'capabilities','issue'=>'plugin_actions_capability_required']]);
    if ($event['type']==='context' && array_key_exists('player_event',$event['payload'])
        && ($event['protocol_version']!==2 || ($event['runtime_variant']!=='flat' && !\Synth\Managers\ContextManager\VrPlayerEvents::admits($event))
            || !in_array('context.player_events',$event['capabilities'],true)))
        synth_protocol_fail('invalid_player_event',422,[['field'=>'capabilities','issue'=>'flat_player_events_required']]);
    if ($event['type']==='context' && array_key_exists('quest_events',$event['payload'])
        && !($event['protocol_version']===2 && $event['runtime_variant']==='flat'
            && in_array('context.quest_events',$event['capabilities'],true))
        && !\Synth\Managers\QuestManager\VrQuestStage::admits($event))
        synth_protocol_fail('invalid_quest_events',422,[['field'=>'capabilities','issue'=>'quest_event_contract_required']]);
    if ($event['type']==='context') foreach ($event['payload']['active_quests'] as $quest) {
        if (array_key_exists('vr_journal', $quest)
            && !\Synth\Managers\QuestManager\VrQuestStage::admitsJournal($event, $quest)) {
            synth_protocol_fail('invalid_quest_state', 422, [['field'=>'vr_journal','issue'=>'invalid_observation']]);
        }
        if (array_key_exists('tracked',$quest) && ($event['protocol_version']!==2 || $event['runtime_variant']!=='flat'
            || !in_array('context.quest_tracking',$event['capabilities'],true))) {
            synth_protocol_fail('invalid_quest_state',422,[['field'=>'capabilities','issue'=>'flat_quest_tracking_required']]);
        }
    }
    if ($event['type'] === 'control' || (is_array($event['payload']) && isset($event['payload']['control']))) {
        require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/synth_control.php';
        if ($version !== 2 || !in_array('control.menu', $event['capabilities'], true))
            synth_protocol_fail('control_capability_required', 422);
        if (isset($event['payload']['control'])) {
            $control = $event['payload']['control'];
            synth_protocol_expect_exact_keys($control, ['mode', 'model_slot'], ['model_mode', 'player_mood', 'player_mood_custom'], 'payload.control');
            if (!\Synth\Managers\ContextManager\PlayerMood::valid($event)) synth_protocol_fail('invalid_player_mood', 422);
            if (array_key_exists('model_mode', $control)
                && (!\Synth\Managers\CharacterManager\ChatModes::supported($event)
                    || !\Synth\Managers\CharacterManager\ChatModes::validKey($control['model_mode'])
                    || $control['mode'] === 'NARRATOR')) synth_protocol_fail('invalid_control', 422);
            if (!synth_control_valid_change('mode', $control['mode']) ||
                !is_int($control['model_slot']) || $control['model_slot'] < 1 || $control['model_slot'] > 4)
                synth_protocol_fail('invalid_control', 422);
        }
        if ($event['type'] === 'control' && $event['payload']['setting'] === 'model_mode'
            && !\Synth\Managers\CharacterManager\ChatModes::supported($event))
            synth_protocol_fail('control_capability_required', 422);
        if ($event['type'] === 'control' && $event['payload']['setting'] === 'audience'
            && !in_array('dialogue.everyone', $event['capabilities'], true))
            synth_protocol_fail('audience_capability_required', 422);
    }
    // Explicit public audience on ordinary input only: the paired acknowledged epoch, the negotiated capability,
    // an explicit Standard/Shout selection and a bound context. An epoch alone or any other intent is refused.
    if (in_array($event['type'], ['input_text', 'input_audio'], true) && is_array($event['payload'])
        && (array_key_exists('audience_intent', $event['payload']) || array_key_exists('audience_reset_epoch', $event['payload']))) {
        require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/synth_control.php';
        $epoch = $event['payload']['audience_reset_epoch'] ?? null;
        if (($event['payload']['audience_intent'] ?? null) !== 'everyone'
            || !is_int($epoch) || $epoch < 0 || $epoch > 9007199254740991)
            synth_protocol_fail('invalid_audience', 422, [['field' => 'payload.audience_intent', 'issue' => 'invalid']]);
        if (!synth_control_everyone_supported($event))
            synth_protocol_fail('audience_capability_required', 422);
        if (!in_array($event['payload']['control']['mode'] ?? null, ['STANDARD', 'SHOUT'], true)
            || intval($event['context_sequence'] ?? 0) < 1)
            synth_protocol_fail('invalid_audience', 422, [['field' => 'payload.control.mode', 'issue' => 'standard_or_shout_with_context_required']]);
    }
    if ($event['type'] === 'activate' && ($event['payload']['source'] ?? null) === 'manual_off') {
        if ($version !== 2 || intval($event['context_sequence'] ?? 0) < 1
            || !in_array('agents.deactivate.v1', $event['capabilities'], true)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'agents_deactivate_capability_required']]);
        }
    }
    return $event;
}

function synth_protocol_sort_keys($value)
{
    if (!is_array($value)) {
        return $value;
    }
    if (array_is_list($value)) {
        return array_map('synth_protocol_sort_keys', $value);
    }
    ksort($value, SORT_STRING);
    foreach ($value as $key => $child) {
        $value[$key] = synth_protocol_sort_keys($child);
    }
    return $value;
}

function synth_protocol_canonical_json(array $event): string
{
    $encoded = json_encode(
        synth_protocol_sort_keys($event),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
    return is_string($encoded) ? $encoded : '';
}

function synth_protocol_internal_type(string $type): string
{
    return [
        'input_text' => 'inputtext',
        'input_audio' => 'input_audio',
        'action_result' => 'funcret',
        'context' => 'context',
        'activate' => 'activate',
        'trigger' => 'trigger',
        'profile_refresh' => 'updateprofiles_batch_async',
        'cancel' => 'cancel',
        'halt' => 'halt',
    ][$type] ?? $type;
}
