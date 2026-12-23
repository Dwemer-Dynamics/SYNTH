<?php

// A fixed snapshot of global settings. Neither the request nor the schema can add fields.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\RuntimeContext;

final class NativeGlobals {
    public const KEYS = [
        'BGL_ENABLED', 'BGL_AUTO_ENROLL', 'BGL_ENCOUNTERS', 'BGL_LIFE_ENABLED',
        'BGL_LIFE_LETTERS', 'BGL_CONVERSATIONS', 'BGL_DRIVE', 'BGL_ECONOMY',
    ];
    // Chat and Context settings follow the switches in this fixed order. Same keys and ranges as the
    // web Settings page: [key, 'boolean'], [key, 'integer', min, max] or [key, 'select', options].
    public const SETTINGS = [
        ['RECHAT_MODE', 'select', ['tight', 'conversational', 'group', 'random']],
        ['ENFORCE_STRICT_RECHAT_RESPONSE', 'boolean'], ['COMPACT_NPC_CONTEXT_HISTORY', 'boolean'],
        ['SHORT_TERM_MEMORY_IN_COMPACT_CHAT', 'boolean'], ['PROMPT_HEAD_MARKDOWN_ENABLED', 'boolean'],
        ['RPG_COMMENTS_PARTY_CHANCE', 'integer', 0, 100],
        ['GROUND_ITEMS_DESCRIPTIONS_ONLY', 'boolean'], ['INVENTORY_ITEMS_DESCRIPTIONS_ONLY', 'boolean'],
        ['ITEM_AUTO_DESCRIPTIONS_ENABLED', 'boolean'], ['ITEM_AUTO_DESCRIPTIONS_PER_HOUR', 'integer', 1, 120],
        ['HIDE_AMBIENT_COMBAT', 'boolean'], ['POWER_AWARENESS_ENABLED', 'boolean'],
        ['CONDITION_CONTEXT_ENABLED', 'boolean'], ['NPC_PERCEPTION_ENABLED', 'boolean'], ['PROMPT_TIMESTAMP', 'boolean'],
        ['NPC_DRUNK_ENABLED', 'boolean'], ['NPC_DRUNK_DRINKS', 'integer', 1, 20],
        ['NPC_DRUNK_WINDOW_HOURS', 'integer', 1, 24], ['NPC_DRUNK_DURATION_HOURS', 'integer', 1, 24],
        ['NPC_DRUNK_VOICE', 'boolean'], ['NPC_DRUNK_STUMBLE', 'boolean'], ['SHORTER_NEARBY_ITEM_LIST', 'boolean'],
        ['REPLY_LANGUAGE', 'select', ['auto', 'en', 'de', 'es', 'fr', 'ja', 'it', 'pt', 'pl', 'ru', 'zh', 'ko']],
        ['RECHAT_P', 'integer', 0, 100], ['RECHAT_H', 'integer', 0, 10],
        ['CONVERSATIONS_BACKGROUND', 'boolean'], ['RPG_COMMENTS_MAX_PER_10_MINUTES', 'integer', 0, 60],
        ['RPG_COMMENTS_COMPANION_CHANCE', 'integer', 0, 100], ['BORED_EVENT', 'integer', 0, 100],
        ['SPEECH_OPEN_MIC', 'select', ['game', 'on', 'off']],
        ['SPEECH_OPEN_MIC_NPC_POLICY', 'select', ['interrupt', 'ignore']],
        ['SPEECH_OPEN_MIC_COMBAT_PAUSE', 'boolean'],
        ['VISION_BACKGROUND_PLACES', 'boolean'], ['VISION_BACKGROUND_NPCS', 'boolean'],
    ];

    /** Defaults from conf.php/conf.sample.php for settings whose schema default is null. */
    private const CONFIG_FALLBACKS = [
        'RECHAT_P' => 50,
        'RECHAT_H' => 2,
        'BORED_EVENT' => 30,
    ];

    /** Every key of the snapshot: the eight switches (star positions 1-8), then SETTINGS. */
    public static function all(): array {
        return [...self::KEYS, ...array_column(self::SETTINGS, 0)];
    }

    /**
     * Decode a draft: eight switch digits, then ":" and one token per SETTINGS entry (0 or 1, a whole
     * number in range, or the option index). Commas never occur, so the owner comma count still holds.
     */
    public static function decode(string $code): array {
        $tokens = explode(':', $code);
        if (count($tokens) !== count(self::SETTINGS) + 1 || !preg_match('/^[01]{8}$/D', $tokens[0])) {
            throw new \InvalidArgumentException();
        }
        $values = [];
        foreach (self::KEYS as $index => $key) {
            $values[$key] = $tokens[0][$index] === '1';
        }
        foreach (self::SETTINGS as $index => $setting) {
            $token = $tokens[$index + 1];
            if (!preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $token)) {
                throw new \InvalidArgumentException();
            }
            $number = (int) $token;
            [$min, $max] = match ($setting[1]) {
                'boolean' => [0, 1], 'integer' => [$setting[2], $setting[3]], default => [0, count($setting[2]) - 1],
            };
            if ($number < $min || $number > $max) {
                throw new \InvalidArgumentException();
            }
            $values[$setting[0]] = match ($setting[1]) {
                'boolean' => $number === 1, 'integer' => $number, default => $setting[2][$number],
            };
        }
        return $values;
    }

    /** Reject malformed owners before bootstrap. No allowed scalar contains a comma, so duplicates cannot hide. */
    public static function parse(string $body): array {
        if (strlen($body) > 1024 || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        $save = ($input['type'] ?? null) === 'settings.globals.save.v1';
        if (substr_count($body, ',') !== ($save ? 9 : 7)) {
            throw new \InvalidArgumentException();
        }
        $owner = $input;
        if ($save) {
            if (!is_string($input['expected'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['expected'])
                || !is_string($input['switches'] ?? null) || strlen($input['switches']) > 192) {
                throw new \InvalidArgumentException();
            }
            self::decode($input['switches']);
            unset($owner['expected'], $owner['switches']);
        }
        $keys = array_keys($owner);
        sort($keys);
        if ($keys !== ['context_request_id', 'context_sequence', 'generation', 'opening', 'playthrough_id',
            'request_id', 'session_id', 'type'] || (!$save && $input['type'] !== 'settings.globals.v1')) {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'opening', 'request_id'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }
        return $input;
    }

    /** Require the negotiated offer before issuing a one-use, revision-bound membership receipt. */
    public static function favorite(string $body, array $server): array {
        if (!\Synth\Lib\LocalAccess::allowsNativePanel($server)
            || ($server['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            || !\Synth\Lib\LocalAccess::allows($server) || \Synth\Lib\SameOriginRequest::refusal($server, true) !== null
            || ($server['QUERY_STRING'] ?? '') !== '') {
            throw new \DomainException();
        }
        if (strlen($body) > 1024 || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        $type = $input['type'] ?? null;
        $starsHeader = $server['HTTP_X_SYNTH_GLOBALS_STARS'] ?? '';
        $v2 = $type === 'settings.star.v2' || $type === 'settings.star.save.v2';
        $v1 = $type === 'settings.star.v1' || $type === 'settings.star.save.v1';
        if ((!$v1 && !$v2)
            || ($v2 && $starsHeader !== 'independent-v2')
            || ($v1 && $starsHeader !== '' && $starsHeader !== 'independent-v1')) {
            throw new \InvalidArgumentException();
        }
        $save = $type === 'settings.star.save.v1' || $type === 'settings.star.save.v2';
        if (substr_count($body, ',') !== ($save ? 10 : 8)
            || !is_string($input['expected'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['expected'])) {
            throw new \InvalidArgumentException();
        }
        if ($save) {
            if ($v2) {
                if (!is_string($input['key'] ?? null) || strlen($input['key']) > 64
                    || !preg_match('/^[A-Z][A-Z0-9_]*(?:@[A-Z][A-Z0-9_]*)*$/D', $input['key'])
                    || !is_bool($input['favorite'] ?? null)) {
                    throw new \InvalidArgumentException();
                }
            } elseif (!is_int($input['position'] ?? null) || $input['position'] < 1 || $input['position'] > 8
                || !is_bool($input['favorite'] ?? null)) {
                throw new \InvalidArgumentException();
            }
        }
        $owner = $input;
        unset($owner['expected'], $owner['position'], $owner['key'], $owner['favorite']);
        self::parse(json_encode(['type' => 'settings.globals.v1'] + $owner, JSON_THROW_ON_ERROR));

        return RuntimeContext::withFavoriteLock($owner['session_id'], ConfigManager::EDITABLE_SCOPE, self::all(),
            static function (\Closure $favoriteOwner) use ($owner, $input, $save, $v2): array {
                // A successful star must leave the switch draft usable. Globals negotiation or switch save retires both.
                $starsMode = $v2 ? 'independent-v2' : 'independent-v1';
                $globals = self::snapshot($owner, true, true, stars: $starsMode);
                if (!isset($globals['edit'], $globals['stars'])
                    || (!$save && !hash_equals($globals['stars'], $starsMode . ':' . $input['expected']))) {
                    throw new \DomainException();
                }
                $manager = new FavoriteSettings();
                if ($v2) {
                    $current = $manager->read();
                    $nonce = $favoriteOwner(!$save);
                    $receipt = hash_hmac('sha256', 'star.v2:' . $globals['edit'] . $current['revision'], $nonce);
                    if (!$save) {
                        return $owner + ['ok' => true, 'keys' => $current['favorites'], 'star' => $receipt];
                    }
                    if (!hash_equals($receipt, $input['expected'])) {
                        throw new \DomainException();
                    }
                    // setKeyFlat compares the full revision again under the web writer's row lock.
                    $result = $manager->setKeyFlat($current['revision'], $input['key'], $input['favorite']);
                    $favoriteOwner(true);
                    return $owner + ['ok' => true, 'keys' => $result['favorites']];
                }
                $flat = $manager->flat();
                $nonce = $favoriteOwner(!$save);
                $receipt = hash_hmac('sha256', 'star.v1:' . $globals['edit'] . $flat['revision'], $nonce);
                if (!$save) {
                    return $owner + ['ok' => true, 'positions' => $flat['favorites'], 'star' => $receipt];
                }
                if (!hash_equals($receipt, $input['expected'])) {
                    throw new \DomainException();
                }
                $digit = (string) $input['position'];
                if (str_contains($flat['favorites'], $digit) === $input['favorite']) {
                    throw new \InvalidArgumentException();
                }
                // setFlat compares the full revision again under the web writer's row lock.
                $result = $manager->setFlat($flat['revision'], str_replace($digit, '', $flat['favorites']),
                    $input['favorite'] ? $digit : '');
                // Consume under the same lock, even if a later dashboard edit restores this order.
                $favoriteOwner(true);
                return $owner + ['ok' => true, 'positions' => $result['favorites']];
            });
    }

    /** The native management gate is checked by the handler on every request, including retries. */
    public static function save(array $input): array {
        return RuntimeContext::withGlobalsLock($input['session_id'], ConfigManager::EDITABLE_SCOPE, self::all(), static function () use ($input): array {
            $owner = $input;
            unset($owner['expected'], $owner['switches']);
            $before = self::snapshot($owner, true, true);
            if (!isset($before['edit']) || !hash_equals($before['edit'], $input['expected'])) {
                throw new \DomainException();
            }
            $wanted = self::decode($input['switches']);
            $manager = ConfigManager::shared();
            $stored = $manager->getMany(ConfigManager::EDITABLE_SCOPE, array_column(self::SETTINGS, 0));
            foreach ($wanted as $key => $value) {
                // A stored number outside its range or an unknown choice is shown adjusted. Any save stores the shown value.
                $adjusted = false;
                if (isset($stored[$key])) {
                    $definition = $manager->definition($key);
                    if (($definition['type'] ?? null) !== 'boolean') {
                        $normalized = isset(CommentChance::LABELS[$key])
                            ? CommentChance::stored($key, $stored[$key])
                            : \synthSettingsNormalizeScalar($stored[$key], $definition);
                        $adjusted = $normalized !== $before['values'][$key];
                    }
                }
                if ($value !== $before['values'][$key] || $adjusted) {
                    $manager->setEditable($key, $value);
                }
            }
            $after = self::snapshot($owner, true, true, rotate: true);
            if ($after['values'] !== $wanted || $wanted === $before['values'] || !isset($after['edit'])) {
                throw new \DomainException();
            }
            return $after;
        });
    }

    /** Bind the read to the acknowledged flat context. Check again before releasing the snapshot. */
    public static function read(array $input, bool $negotiate = false, bool|string $favorites = false,
        bool|string $stars = false): array {
        return RuntimeContext::withGlobalsRead($input['session_id'], $negotiate,
            static fn (bool $editable): array => self::snapshot($input, $editable, false, rotate: true,
                favorites: $favorites, stars: $stars));
    }

    /** Save already holds the exclusive session guard and additionally locks the compared rows. */
    private static function snapshot(array $input, bool $negotiate, bool $lock, bool $rotate = false,
        bool|string $favorites = false, bool|string $stars = false): array {
        if (!RuntimeContext::canReadGlobals($input, $lock)) {
            throw new \DomainException();
        }

        $favoritesMode = $favorites === true ? 'positions-v1' : (is_string($favorites) ? $favorites : '');
        $starsMode = $stars === true ? 'independent-v1' : (is_string($stars) ? $stars : '');

        // One query keeps the two display pages consistent. Match ConfigManager::effective for booleans.
        $manager = ConfigManager::shared();
        $keys = self::all();
        $stamp = $negotiate ? RuntimeContext::globalsRevision($input, $lock, ConfigManager::EDITABLE_SCOPE, $keys) : '';
        $stored = $manager->getMany(ConfigManager::EDITABLE_SCOPE, $keys);
        $configDefaults = array_intersect_key(
            \Synth\Bootstrap::readConfiguration(dirname(__DIR__, 2)),
            self::CONFIG_FALLBACKS
        );
        $values = [];
        $editable = $negotiate;
        foreach (self::KEYS as $key) {
            $definition = $manager->definition($key);
            if (($definition['type'] ?? null) !== 'boolean' || !$definition['global_only']
                || !is_bool($definition['default'])) {
                throw new \DomainException();
            }
            $editable = $editable && !$definition['readonly'];
            $values[$key] = isset($stored[$key])
                ? \synthSettingsNormalizeScalar($stored[$key], $definition) : $definition['default'];
        }
        // Show what the web Settings page shows: an unset switch is Off, an out-of-range number is
        // clamped and an unknown choice shows the default. Save writes only the keys the player changed.
        foreach (self::SETTINGS as $setting) {
            [$key, $type] = $setting;
            $definition = $manager->definition($key);
            if ($definition === null || ($definition['type'] ?? null) !== $type
                || ($type === 'select' && $definition['options'] !== $setting[2])) {
                throw new \DomainException();
            }
            $editable = $editable && !$definition['readonly'];
            if (isset($stored[$key])) {
                $value = isset(CommentChance::LABELS[$key])
                    ? CommentChance::stored($key, $stored[$key])
                    : \synthSettingsNormalizeScalar($stored[$key], $definition);
            } else {
                $value = $definition['default'] ?? $configDefaults[$key] ?? self::CONFIG_FALLBACKS[$key] ?? null;
            }
            $values[$key] = match ($type) {
                'boolean' => $value === true,
                'integer' => max($setting[2], min($setting[3], is_int($value) ? $value : $setting[2])),
                default => in_array($value, $setting[2], true) ? $value : $definition['default'],
            };
        }
        // Only project a negotiated read, inside both publication checks. Never expose the web revision.
        if ($favoritesMode === 'keys-v2') {
            try {
                $input['favorites_keys'] = (new FavoriteSettings())->read()['favorites'];
            } catch (\RuntimeException) {
                // Invalid preference storage must not replace the snapshot with an empty Common list.
            }
        } elseif ($favoritesMode === 'positions-v1') {
            try {
                $input['favorites'] = (new FavoriteSettings())->flat()['favorites'];
            } catch (\RuntimeException) {
                // Invalid preference storage must not replace the switch snapshot with an empty Common list.
            }
        }
        if (!RuntimeContext::canReadGlobals($input, $lock)) {
            throw new \DomainException();
        }
        // Bind the comparison to stored presence as well as displayed defaults and the exact publication.
        if ($editable && $stamp !== '') {
            // A recovery read must retire even a save that has not reached the database yet.
            $nonce = RuntimeContext::globalsOwner($input['session_id'], $rotate);
            $input['edit'] = hash('sha256', json_encode([$nonce, $stamp, $input['opening'], $input['context_request_id'],
                $input['context_sequence'], $input['playthrough_id'], $values,
                array_map(static fn ($key) => $stored[$key] ?? null, $keys)], JSON_THROW_ON_ERROR));
            // A legacy switch grant alone cannot request an independent star receipt.
            if ($starsMode === 'independent-v2' && ($lock || isset($input['favorites_keys']))) {
                $input['stars'] = 'independent-v2:' . hash_hmac('sha256', 'offer.v2:' . $input['edit'], $nonce);
            } elseif ($starsMode === 'independent-v1' && ($lock || isset($input['favorites']))) {
                $input['stars'] = 'independent-v1:' . hash_hmac('sha256', 'offer.v1:' . $input['edit'], $nonce);
            }
        }
        return $input + ['ok' => true, 'values' => $values,
            'revision' => hash('sha256', json_encode($values, JSON_THROW_ON_ERROR))];
    }
}
