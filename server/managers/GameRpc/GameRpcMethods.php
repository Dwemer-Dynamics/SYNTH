<?php

// The closed list of calls the server may make to the running game, and the bounds of their parameters. The same list is the
// `method` enum of protocol/v2/schemas/rpc-frame.schema.json. A method here is only a request the game may answer: the client
// answers `method_unavailable` for one whose game feature it does not have, so nothing in this list is guaranteed to succeed.

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

/** Allowlist and parameter validation for game calls. */
final class GameRpcMethods
{
    public const PING = 'ping';
    public const SESSION_INFO = 'session.info';
    public const INVENTORY_PLAYER = 'inventory.player';
    public const NEARBY_ITEMS = 'world.nearby_items';
    public const GAME_STATE = 'game.state';
    public const QUESTS_ACTIVE = 'quests.active';
    public const ACTOR_INVENTORY = 'actor.inventory';
    public const ACTOR_PERCEPTION = 'actor.perception';
    public const ACTORS_POSITIONS = 'actors.positions';
    public const BGL_LETTER_DELIVER = 'bgl.letter.deliver';
    public const ACTORS_POSITIONS_SNAPSHOT = 'actors.positions.snapshot';
    public const NPC_TRAVEL = 'npc.travel';
    public const NPC_SAY = 'npc.say';
    public const GESTURE_CHECK = 'gesture.check';
    public const CHARACTER_SPAWN = 'character.spawn';
    public const NPC_ORDER = 'npc.order';
    public const AUTOMATION_STATE = 'automation.state';
    public const BGL_TRAVEL = 'bgl.travel';
    public const NARRATOR_CUE = 'narrator.cue';
    public const BGL_LETTER_COLLECT = 'bgl.letter.collect';
    public const BGL_ENCOUNTER_OBSERVE = 'bgl.encounter.observe';
    public const BGL_ENCOUNTER_APPLY = 'bgl.encounter.apply';
    public const BGL_ENCOUNTER_LOOT = 'bgl.encounter.loot';
    public const METHODS = [self::PING, self::SESSION_INFO, self::INVENTORY_PLAYER, self::NEARBY_ITEMS, self::GAME_STATE,
        self::QUESTS_ACTIVE, self::ACTOR_INVENTORY, self::ACTOR_PERCEPTION, self::ACTORS_POSITIONS, self::BGL_LETTER_DELIVER,
        self::ACTORS_POSITIONS_SNAPSHOT, self::NPC_TRAVEL, self::NPC_SAY, self::GESTURE_CHECK,
        self::CHARACTER_SPAWN, self::NPC_ORDER, self::AUTOMATION_STATE, self::BGL_TRAVEL, self::NARRATOR_CUE,
        self::BGL_LETTER_COLLECT, self::BGL_ENCOUNTER_OBSERVE, self::BGL_ENCOUNTER_APPLY, self::BGL_ENCOUNTER_LOOT];
    /** Most NPCs one bgl.encounter.observe call may name. */
    public const MAX_ENCOUNTER_ACTORS = 6;
    /** Most plain items one bgl.encounter.loot call may transfer. */
    public const MAX_ENCOUNTER_LOOT_COUNT = 999;
    /** Allowed bgl.encounter.apply outcome values. */
    public const ENCOUNTER_OUTCOMES = [
        'unhurt', 'minor_wound', 'serious_wound', 'incapacitated', 'surrendered', 'escaped', 'dead',
    ];
    /** Most caps the courier may ask for one letter. */
    public const MAX_LETTER_FEE = 10000;
    /** Most IDLE records one gesture.check may name; keeps the frame within the client's 1024-byte receive limit. */
    public const MAX_GESTURE_FORMS = 32;
    /** The NPC editor's moves (npc.travel `action`). */
    public const TRAVEL_ACTIONS = ['visit', 'teleport', 'return'];
    /** The closed orders of the automations (npc.order `action`), each with the keys its `arguments` must have. */
    public const ORDER_ARGUMENTS = [
        'wait_here' => [], 'release_wait' => [], 'follow_player' => [], 'stop_following' => [], 'take_a_seat' => [],
        'come_closer' => [], 'return_home' => [], 'sleep' => [],
        'move_to' => ['target_form_id', 'target_origin_plugin'],
        'go_to_place' => ['location', 'location_form_id', 'location_origin_plugin'],
        'give_item' => ['target_form_id', 'target_origin_plugin', 'item', 'amount'],
        'give_caps' => ['target_form_id', 'target_origin_plugin', 'amount'],
    ];
    /** Most NPCs one automation.state call may name. */
    public const MAX_STATE_ACTORS = 8;
    /** Longest npc.say line, in characters; it also stays within MAX_SAY_BYTES. */
    public const MAX_SAY_TEXT = 500;
    public const MAX_SAY_BYTES = 1000;
    /** Most NPCs one actors.positions call may name. */
    public const MAX_POSITION_ACTORS = 20;
    /** Longest texts of a bgl.letter.deliver call, in characters; the body also stays within MAX_LETTER_BYTES. */
    public const MAX_LETTER_FROM = 128;
    public const MAX_LETTER_TITLE = 120;
    public const MAX_LETTER_BODY = 4000;
    public const MAX_LETTER_BYTES = 8000;
    /** The `error` codes a game may answer with; no free text crosses the wire. */
    public const ERRORS = ['method_unavailable', 'invalid_params', 'busy', 'failed'];
    public const MIN_TIMEOUT_MS = 100;
    public const MAX_TIMEOUT_MS = 10000;

    /** Whether the method is on the allowlist. */
    public static function isAllowed(string $method): bool
    {
        return in_array($method, self::METHODS, true);
    }

    /**
     * The parameters a method accepts, or null when they are not acceptable. Unknown keys are refused, not dropped.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public static function cleanParams(string $method, array $params): ?array
    {
        if ($method === self::QUESTS_ACTIVE) {
            if (array_key_exists('dialogue', $params)) {
                return in_array($params['dialogue'], ['choices.v1', 'choices.v2'], true)
                    ? self::cleanScoped($params, ['playthrough_id', 'request_id', 'dialogue'], []) : null;
            }
            return self::cleanScoped($params, [], ['playthrough_id', 'request_id']);
        }
        if ($method === self::ACTOR_INVENTORY || $method === self::ACTOR_PERCEPTION) {
            $clean = self::cleanScoped($params, ['form_id', 'origin_plugin', 'playthrough_id'], ['request_id']);
            if ($clean === null || !self::validActor($clean['form_id'], $clean['origin_plugin'])) {
                return null;
            }

            return $clean;
        }
        if ($method === self::ACTORS_POSITIONS_SNAPSHOT) {
            foreach (['generation', 'context_sequence'] as $key) {
                if (!is_int($params[$key] ?? null) || $params[$key] < 1 || $params[$key] > 9007199254740991) {
                    return null;
                }
            }
            foreach (['request_id', 'session_id', 'context_request_id', 'playthrough_id'] as $key) {
                if (!is_string($params[$key] ?? null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $params[$key])) {
                    return null;
                }
            }
            if (count($params) !== 7 || $params['playthrough_id'] === 'unknown' || str_starts_with($params['playthrough_id'], 'unbound:')) {
                return null;
            }
            $legacy = self::cleanParams(self::ACTORS_POSITIONS, ['actors' => $params['actors'] ?? null,
                'playthrough_id' => $params['playthrough_id']]);
            if ($legacy === null) {
                return null;
            }
            $seen = [];
            foreach ($legacy['actors'] as $actor) {
                $form = $actor['form_id'];
                if (isset($seen[$form]) || str_starts_with($form, '0xFF') || in_array($form, ['0x00000000', '0x00000014'], true)
                    || !preg_match('/^[^\x00-\x1f\x7f]+$/uD', $actor['origin_plugin'])) {
                    return null;
                }
                $seen[$form] = true;
            }

            return $params;
        }
        if ($method === self::ACTORS_POSITIONS && (array_key_exists('merchant_generation', $params)
            || array_key_exists('session_id', $params) || array_key_exists('restock', $params))) {
            $generation = $params['merchant_generation'] ?? null;
            $session = $params['session_id'] ?? null;
            // Only an explicitly scoped single vendor may request a live or recent quantity display.
            $barter = array_key_exists('barter', $params);
            $mode = $params['barter'] ?? null;
            if ($barter && !in_array($mode, ['quantity', 'recent', 'history', 'selection'], true)) {
                return null;
            }
            // Optional merchant container restock check before reading vendor stock (flat client).
            $hasRestock = array_key_exists('restock', $params);
            $restock = $params['restock'] ?? null;
            if ($hasRestock && !is_bool($restock)) {
                return null;
            }
            unset($params['merchant_generation'], $params['session_id'], $params['barter'], $params['restock']);
            $clean = self::cleanParams(self::ACTORS_POSITIONS, $params);
            if (!is_int($generation) || $generation < 1 || $generation > 9007199254740991
                || !is_string($session) || $session === '' || strlen($session) > 128 || !isset($clean['request_id'])
                || count($clean['actors']) > ($barter ? 1 : 2) || $clean['playthrough_id'] === 'unknown' || str_starts_with($clean['playthrough_id'], 'unbound:')) {
                return null;
            }
            $seen = [];
            foreach ($clean['actors'] as $actor) {
                $id = $actor['form_id'];
                if (isset($seen[$id]) || str_starts_with($id, '0xFF') || in_array($id, ['0x00000000', '0x00000014'], true)) {
                    return null;
                }
                $seen[$id] = true;
            }

            return $clean + ['merchant_generation' => $generation, 'session_id' => $session]
                + ($barter ? ['barter' => $mode] : [])
                + ($hasRestock ? ['restock' => $restock] : []);
        }
        if ($method === self::ACTORS_POSITIONS) {
            $actors = $params['actors'] ?? null;
            unset($params['actors']);
            $clean = self::cleanScoped($params, ['playthrough_id'], ['request_id']);
            if ($clean === null || !is_array($actors) || !array_is_list($actors) || $actors === []
                || count($actors) > self::MAX_POSITION_ACTORS) {
                return null;
            }
            foreach ($actors as $actor) {
                if (!is_array($actor) || count($actor) !== 2 || !is_string($actor['form_id'] ?? null)
                    || !is_string($actor['origin_plugin'] ?? null) || !self::validActor($actor['form_id'], $actor['origin_plugin'])) {
                    return null;
                }
            }

            return ['actors' => array_map(static fn (array $actor): array => ['form_id' => $actor['form_id'],
                'origin_plugin' => $actor['origin_plugin']], $actors)] + $clean;
        }
        if ($method === self::BGL_LETTER_DELIVER) {
            return self::cleanLetter($params);
        }
        if ($method === self::BGL_LETTER_COLLECT) {
            return self::cleanLetterFee($params);
        }
        if ($method === self::NPC_TRAVEL || $method === self::NPC_SAY) {
            return self::cleanNpcEditor($method, $params);
        }
        if ($method === self::BGL_TRAVEL) {
            return self::cleanTravel($params);
        }
        if ($method === self::BGL_ENCOUNTER_OBSERVE) {
            return self::cleanEncounterObserve($params);
        }
        if ($method === self::BGL_ENCOUNTER_APPLY) {
            return self::cleanEncounterApply($params);
        }
        if ($method === self::BGL_ENCOUNTER_LOOT) {
            return self::cleanEncounterLoot($params);
        }
        if ($method === self::GESTURE_CHECK) {
            $forms = $params['form_ids'] ?? null;
            unset($params['form_ids']);
            $clean = self::cleanScoped($params, ['session_id', 'request_id', 'plugin'], []);
            if ($clean === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,118}\.(esm|esp|esl)$/D', $clean['plugin']) !== 1
                || !is_array($forms) || !array_is_list($forms) || $forms === [] || count($forms) > self::MAX_GESTURE_FORMS) {
                return null;
            }
            foreach ($forms as $form) {
                if (!is_string($form) || preg_match('/^0x(?!000000)[0-9A-F]{6}$/D', $form) !== 1) {
                    return null;
                }
            }

            return $clean + ['form_ids' => $forms];
        }
        if ($method === self::CHARACTER_SPAWN) {
            return self::cleanCharacterSpawn($params);
        }
        if ($method === self::NPC_ORDER) {
            return self::cleanOrder($params);
        }
        if ($method === self::NARRATOR_CUE) {
            return self::cleanScoped($params, ['playthrough_id', 'session_id', 'request_id'], []);
        }
        if ($method === self::AUTOMATION_STATE) {
            $actors = $params['actors'] ?? null;
            unset($params['actors']);
            $clean = self::cleanScoped($params, ['playthrough_id', 'session_id', 'request_id'], []);
            if ($clean === null || !is_array($actors) || !array_is_list($actors) || count($actors) > self::MAX_STATE_ACTORS) {
                return null;
            }
            foreach ($actors as $actor) {
                if (!is_array($actor) || count($actor) !== 2 || !self::validNpc($actor['form_id'] ?? null, $actor['origin_plugin'] ?? null)) {
                    return null;
                }
            }

            return $clean + ['actors' => $actors];
        }
        if ($method === self::NEARBY_ITEMS) {
            $clean = [];
            foreach ($params as $key => $value) {
                if ($key === 'radius' && is_int($value) && $value >= 1 && $value <= 5000) {
                    $clean['radius'] = $value;
                } elseif ($key === 'limit' && is_int($value) && $value >= 1 && $value <= 50) {
                    $clean['limit'] = $value;
                } else {
                    return null;
                }
            }

            return $clean;
        }

        return self::isAllowed($method) && $params === [] ? [] : null;
    }

    /**
     * character.spawn (Create Character): the load, the menu's request id, the placement's creation key, the name,
     * `character` (the Fallout4.esm face donor, race, sex, protection and disposition), up to 64 distinct Fallout4.esm
     * items, and optional placement `location`, `destination` and `background` fields. Whether a key or marker is
     * acceptable to place is the game's check.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanCharacterSpawn(array $params): ?array
    {
        $required = ['allow_new', 'character', 'creation_key', 'items', 'name', 'playthrough_id', 'request_id', 'session_id'];
        $optional = ['background', 'destination', 'location'];
        $given = array_keys($params);
        $character = $params['character'] ?? null;
        $traits = is_array($character) ? array_keys($character) : [];
        sort($traits);
        if (array_diff($required, $given) !== [] || array_diff($given, array_merge($required, $optional)) !== []
            || $traits !== ['disposition', 'face', 'protection', 'race', 'sex']) {
            return null;
        }
        $uuid = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';
        if (!is_bool($params['allow_new']) || !is_string($params['request_id']) || !preg_match($uuid, $params['request_id'])
            || !is_string($params['creation_key']) || !preg_match($uuid, $params['creation_key'])
            || !is_string($character['face']) || !preg_match('/^[0-9A-F]{6}$/D', $character['face'])
            || !in_array($character['race'], ['human', 'ghoul'], true) || !in_array($character['sex'], ['male', 'female'], true)
            || !in_array($character['protection'], ['normal', 'protected', 'essential'], true)
            || !in_array($character['disposition'], ['neutral', 'friendly', 'hostile'], true)
            || !is_array($params['items']) || !array_is_list($params['items']) || count($params['items']) > 64) {
            return null;
        }
        foreach (['playthrough_id', 'session_id'] as $key) {
            if (!is_string($params[$key]) || $params[$key] === '' || strlen($params[$key]) > 128) {
                return null;
            }
        }
        $name = $params['name'];
        if (!is_string($name) || trim($name) === '' || mb_strlen($name, 'UTF-8') > 240 || !preg_match('/^[^\x00-\x1f\x7f]+$/uD', $name)) {
            return null;
        }
        $seen = [];
        foreach ($params['items'] as $item) {
            if (!is_array($item) || array_keys($item) !== ['id', 'count', 'equip'] || !is_string($item['id'])
                || !preg_match('/^[0-9A-F]{6}$/D', $item['id']) || isset($seen[$item['id']]) || !is_int($item['count'])
                || $item['count'] < 1 || $item['count'] > 1000000 || !is_bool($item['equip'])) {
                return null;
            }
            $seen[$item['id']] = true;
        }
        foreach (['location', 'destination'] as $field) {
            if (!array_key_exists($field, $params) || $params[$field] === null) {
                continue;
            }
            $place = $params[$field];
            if (is_string($place)) {
                if (preg_match('/^[a-z0-9_]{1,64}$/D', $place) !== 1) {
                    return null;
                }
                continue;
            }
            if (!is_array($place) || count($place) !== 2
                || !is_string($place['plugin'] ?? null) || !is_string($place['baseid'] ?? null)
                || strlen($place['plugin']) > 255
                || preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#D', $place['plugin']) !== 1
                || preg_match('/^00(?!000000)[0-9A-F]{6}$/D', $place['baseid']) !== 1) {
                return null;
            }
        }
        if (array_key_exists('background', $params) && !is_bool($params['background'])) {
            return null;
        }

        return $params;
    }

    /**
     * bgl.letter.collect: exactly the playthrough, the load's generation, a positive letter id, the mode (`ask` or `release`),
     * the recipient's name and the fee in caps.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanLetterFee(array $params): ?array
    {
        $keys = ['playthrough_id', 'errand_generation', 'letter_id', 'mode', 'to_name', 'fee'];
        if (count($params) !== count($keys) || array_diff($keys, array_keys($params)) !== []) {
            return null;
        }
        ['playthrough_id' => $playthrough, 'to_name' => $name, 'fee' => $fee] = $params;
        foreach (['errand_generation', 'letter_id'] as $key) {
            if (!is_int($params[$key]) || $params[$key] < 1) {
                return null;
            }
        }

        return is_string($playthrough) && $playthrough !== '' && strlen($playthrough) <= 128
            && in_array($params['mode'], ['ask', 'release'], true) && is_int($fee) && $fee >= 1 && $fee <= self::MAX_LETTER_FEE
            && is_string($name) && trim($name) !== '' && mb_check_encoding($name, 'UTF-8')
            && mb_strlen($name, 'UTF-8') <= self::MAX_LETTER_FROM ? $params : null;
    }

    /**
     * bgl.letter.deliver: the playthrough, a positive letter id and the mode; `deliver` also carries the sender's name, the
     * title and the body, `status` none of them. Texts are non-empty UTF-8 within their bounds.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanLetter(array $params): ?array
    {
        $mode = $params['mode'] ?? null;
        $texts = ['from_name' => self::MAX_LETTER_FROM, 'title' => self::MAX_LETTER_TITLE, 'body' => self::MAX_LETTER_BODY];
        $keys = array_merge(['playthrough_id', 'letter_id', 'mode'], $mode === 'deliver' ? array_keys($texts) : []);
        if (($mode !== 'deliver' && $mode !== 'status') || array_diff(array_keys($params), $keys) !== []
            || array_diff($keys, array_keys($params)) !== []) {
            return null;
        }
        $playthrough = $params['playthrough_id'];
        $id = $params['letter_id'];
        if (!is_string($playthrough) || $playthrough === '' || strlen($playthrough) > 128 || !is_int($id) || $id < 1) {
            return null;
        }
        $clean = ['playthrough_id' => $playthrough, 'letter_id' => $id, 'mode' => $mode];
        if ($mode === 'status') {
            return $clean;
        }
        foreach ($texts as $key => $max) {
            $text = $params[$key];
            if (!is_string($text) || trim($text) === '' || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text, 'UTF-8') > $max
                || ($key === 'body' && strlen($text) > self::MAX_LETTER_BYTES)) {
                return null;
            }
            $clean[$key] = $text;
        }

        return $clean;
    }

    /**
     * npc.travel and npc.say: exactly the playthrough, session and request ids, a placed NPC (not the player, not a form
     * created in the save) and the action or the line (non-blank UTF-8 within MAX_SAY_TEXT characters and MAX_SAY_BYTES).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanNpcEditor(string $method, array $params): ?array
    {
        // Errands require a generation even when a reload retains the same session and actor.
        if (array_key_exists('errand_generation', $params)) {
            $generation = $params['errand_generation'];
            if (!is_int($generation) || $generation < 1 || $generation > 9007199254740991) {
                return null;
            }
            unset($params['errand_generation']);
        }
        $extra = $method === self::NPC_TRAVEL ? 'action' : 'text';
        $keys = ['playthrough_id', 'session_id', 'request_id', 'form_id', 'origin_plugin', $extra];
        if (count($params) !== count($keys) || array_diff($keys, array_keys($params)) !== []) {
            return null;
        }
        $clean = self::cleanScoped(array_diff_key($params, [$extra => true]), array_slice($keys, 0, 5), []);
        if ($clean === null || !self::validActor($clean['form_id'], $clean['origin_plugin'])
            || $clean['form_id'] === '0x00000014' || str_starts_with($clean['form_id'], '0xFF')) {
            return null;
        }
        if (isset($generation)) {
            $clean['errand_generation'] = $generation;
        }
        $value = $params[$extra];
        if ($method === self::NPC_TRAVEL) {
            return in_array($value, self::TRAVEL_ACTIONS, true) ? $clean + ['action' => $value] : null;
        }
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > self::MAX_SAY_TEXT || strlen($value) > self::MAX_SAY_BYTES) {
            return null;
        }

        return $clean + ['text' => $value];
    }

    /**
     * bgl.travel: exactly the ids, the load's generation, a placed NPC (not the player, not a form created in the save) and
     * the Location it goes to.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanTravel(array $params): ?array
    {
        $generation = $params['errand_generation'] ?? null;
        unset($params['errand_generation']);
        $clean = self::cleanScoped($params, ['playthrough_id', 'session_id', 'request_id', 'form_id', 'origin_plugin',
            'location_form_id', 'location_origin_plugin'], []);

        return $clean !== null && is_int($generation) && $generation >= 1 && $generation <= 9007199254740991
            && self::validActor($clean['form_id'], $clean['origin_plugin']) && $clean['form_id'] !== '0x00000014'
            && !str_starts_with($clean['form_id'], '0xFF') && self::validActor($clean['location_form_id'], $clean['location_origin_plugin'])
            ? $clean + ['errand_generation' => $generation] : null;
    }

    /**
     * npc.order: exactly the playthrough, session and request ids, a placed NPC, one action of ORDER_ARGUMENTS and, for the
     * actions that need them, exactly its arguments. Only a gift may name the player as its target.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanOrder(array $params): ?array
    {
        $action = $params['action'] ?? null;
        $arguments = $params['arguments'] ?? [];
        $clean = self::cleanScoped(array_diff_key($params, ['arguments' => true]),
            ['playthrough_id', 'session_id', 'request_id', 'form_id', 'origin_plugin', 'action'], []);
        if ($clean === null || !self::validNpc($clean['form_id'], $clean['origin_plugin']) || !isset(self::ORDER_ARGUMENTS[$action])
            || !is_array($arguments) || count($arguments) !== count(self::ORDER_ARGUMENTS[$action])
            || array_diff(self::ORDER_ARGUMENTS[$action], array_keys($arguments)) !== []) {
            return null;
        }
        if ($arguments === []) {
            return $clean;
        }
        $kind = isset($arguments['location_form_id']) ? 'location' : 'target';
        $form = $arguments["{$kind}_form_id"] ?? null;
        $plugin = $arguments["{$kind}_origin_plugin"] ?? null;
        if (!is_string($form) || !is_string($plugin) || !self::validActor($form, $plugin) || str_starts_with($form, '0xFF')
            || ($action === 'move_to' && $form === '0x00000014')) {
            return null;
        }
        foreach (['location', 'item'] as $key) {
            if (array_key_exists($key, $arguments) && (!is_string($arguments[$key]) || trim($arguments[$key]) === ''
                || !mb_check_encoding($arguments[$key], 'UTF-8') || strlen($arguments[$key]) > 255)) {
                return null;
            }
        }
        if (array_key_exists('amount', $arguments) && (!is_int($arguments['amount']) || $arguments['amount'] < 1 || $arguments['amount'] > 1000000)) {
            return null;
        }

        return $clean + ['arguments' => $arguments];
    }

    /**
     * bgl.encounter.observe: playthrough_id, session_id, UUID request_id, and 1 to 6 ordered {plugin, refid} actors.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanEncounterObserve(array $params): ?array
    {
        $actors = $params['actors'] ?? null;
        unset($params['actors']);
        $clean = self::cleanScoped($params, ['playthrough_id', 'session_id', 'request_id'], []);
        if ($clean === null || !self::validUuid($clean['request_id'])
            || !is_array($actors) || !array_is_list($actors) || $actors === []
            || count($actors) > self::MAX_ENCOUNTER_ACTORS) {
            return null;
        }
        $normalized = [];
        foreach ($actors as $actor) {
            $pair = self::cleanEncounterRef($actor, 'refid');
            if ($pair === null) {
                return null;
            }
            $normalized[] = $pair;
        }

        return $clean + ['actors' => $normalized];
    }

    /**
     * bgl.encounter.apply: playthrough_id, session_id, UUID operation_id & observation_id, distinct {plugin, refid}
     * actor/other, valid outcome enum, and boolean allowed consent flag.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanEncounterApply(array $params): ?array
    {
        $keys = ['actor', 'allowed', 'observation_id', 'operation_id', 'other', 'outcome', 'playthrough_id', 'session_id'];
        $given = array_keys($params);
        sort($given);
        if ($given !== $keys) {
            return null;
        }
        $scoped = self::cleanScoped(
            array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'operation_id', 'observation_id'])),
            ['playthrough_id', 'session_id', 'operation_id', 'observation_id'],
            []
        );
        if ($scoped === null || !self::validUuid($scoped['operation_id']) || !self::validUuid($scoped['observation_id'])
            || !is_bool($params['allowed']) || !is_string($params['outcome'])
            || !in_array($params['outcome'], self::ENCOUNTER_OUTCOMES, true)) {
            return null;
        }
        $actor = self::cleanEncounterRef($params['actor'], 'refid');
        $other = self::cleanEncounterRef($params['other'], 'refid');
        if ($actor === null || $other === null || self::sameEncounterActor($actor, $other)) {
            return null;
        }

        return $scoped + [
            'actor' => $actor,
            'other' => $other,
            'outcome' => $params['outcome'],
            'allowed' => $params['allowed'],
        ];
    }

    /**
     * bgl.encounter.loot: playthrough_id, session_id, UUID operation_id & observation_id, distinct {plugin, refid}
     * source/recipient, {plugin, baseid} item, count 1..999, and boolean allowed consent flag.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function cleanEncounterLoot(array $params): ?array
    {
        $keys = ['allowed', 'count', 'item', 'observation_id', 'operation_id', 'playthrough_id', 'recipient', 'session_id', 'source'];
        $given = array_keys($params);
        sort($given);
        if ($given !== $keys) {
            return null;
        }
        $scoped = self::cleanScoped(
            array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'operation_id', 'observation_id'])),
            ['playthrough_id', 'session_id', 'operation_id', 'observation_id'],
            []
        );
        if ($scoped === null || !self::validUuid($scoped['operation_id']) || !self::validUuid($scoped['observation_id'])
            || !is_bool($params['allowed']) || !is_int($params['count'])
            || $params['count'] < 1 || $params['count'] > self::MAX_ENCOUNTER_LOOT_COUNT) {
            return null;
        }
        $source = self::cleanEncounterRef($params['source'], 'refid');
        $recipient = self::cleanEncounterRef($params['recipient'], 'refid');
        $item = self::cleanEncounterRef($params['item'], 'baseid');
        if ($source === null || $recipient === null || $item === null || self::sameEncounterActor($source, $recipient)) {
            return null;
        }

        return $scoped + [
            'source' => $source,
            'recipient' => $recipient,
            'item' => $item,
            'count' => $params['count'],
            'allowed' => $params['allowed'],
        ];
    }

    /** @return array<string, string>|null */
    private static function cleanEncounterRef(mixed $value, string $idKey): ?array
    {
        if (!is_array($value) || count($value) !== 2
            || !is_string($value['plugin'] ?? null) || !is_string($value[$idKey] ?? null)) {
            return null;
        }
        $plugin = $value['plugin'];
        $id = $value[$idKey];
        if (strlen($plugin) < 5 || strlen($plugin) > 255
            || preg_match('#^[^/\\\\\x00-\x1f\x7f]+\.[eE][sS][mMpPlL]$#D', $plugin) !== 1
            || preg_match('/^(?:0x)?00(?!000000)[0-9A-F]{6}$/D', $id) !== 1) {
            return null;
        }

        return ['plugin' => $plugin, $idKey => $id];
    }

    /** @param array<string, string> $left @param array<string, string> $right */
    private static function sameEncounterActor(array $left, array $right): bool
    {
        $leftId = str_starts_with($left['refid'], '0x') ? substr($left['refid'], 2) : $left['refid'];
        $rightId = str_starts_with($right['refid'], '0x') ? substr($right['refid'], 2) : $right['refid'];

        return strcasecmp($left['plugin'], $right['plugin']) === 0 && $leftId === $rightId;
    }

    private static function validUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $value) === 1;
    }

    /** A placed NPC: an actor that is not the player and not a form created in the save. */
    private static function validNpc(mixed $formId, mixed $plugin): bool
    {
        return is_string($formId) && is_string($plugin) && self::validActor($formId, $plugin)
            && $formId !== '0x00000014' && !str_starts_with($formId, '0xFF');
    }

    /** A runtime form id (`0x` and eight uppercase hex digits) with the plugin file that defines it. */
    private static function validActor(string $formId, string $plugin): bool
    {
        return preg_match('/^0x[0-9A-F]{8}$/D', $formId) === 1 && strlen($plugin) <= 255
            && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#D', $plugin) === 1;
    }

    /**
     * String parameters of a scoped read: every required key present, optional keys allowed, nothing else. Each value is a
     * string of 1 to 128 bytes; the format of form ids and plugins is checked by the caller.
     *
     * @param array<string, mixed> $params
     * @param list<string> $required
     * @param list<string> $optional
     * @return array<string, string>|null
     */
    private static function cleanScoped(array $params, array $required, array $optional): ?array
    {
        $clean = [];
        foreach ($params as $key => $value) {
            if (!in_array($key, $required, true) && !in_array($key, $optional, true)) {
                return null;
            }
            if (!is_string($value) || $value === '' || strlen($value) > ($key === 'origin_plugin' ? 255 : 128)) {
                return null;
            }
            $clean[$key] = $value;
        }
        foreach ($required as $key) {
            if (!isset($clean[$key])) {
                return null;
            }
        }

        return $clean;
    }

    /** A timeout inside the bounds the protocol allows. */
    public static function clampTimeout(int $milliseconds): int
    {
        return max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, $milliseconds));
    }
}
