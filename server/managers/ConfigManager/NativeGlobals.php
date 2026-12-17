<?php

// A fixed snapshot of global switches. Neither the request nor the schema can add fields.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\RuntimeContext;

final class NativeGlobals {
    public const KEYS = [
        'BGL_ENABLED', 'BGL_AUTO_ENROLL', 'BGL_ENCOUNTERS', 'BGL_LIFE_ENABLED',
        'BGL_LIFE_LETTERS', 'BGL_CONVERSATIONS', 'BGL_DRIVE', 'BGL_ECONOMY',
    ];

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
                || !is_string($input['switches'] ?? null) || !preg_match('/^[01]{8}$/D', $input['switches'])) {
                throw new \InvalidArgumentException();
            }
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

    /** The native management gate is checked by the handler on every request, including retries. */
    public static function save(array $input): array {
        return RuntimeContext::withGlobalsLock($input['session_id'], ConfigManager::EDITABLE_SCOPE, self::KEYS, static function () use ($input): array {
            $owner = $input;
            unset($owner['expected'], $owner['switches']);
            $before = self::snapshot($owner, true, true);
            if (!isset($before['edit']) || !hash_equals($before['edit'], $input['expected'])) {
                throw new \DomainException();
            }
            $wanted = $before['values'];
            foreach (self::KEYS as $index => $key) {
                $wanted[$key] = $input['switches'][$index] === '1';
                if ($wanted[$key] !== $before['values'][$key]) {
                    ConfigManager::shared()->setEditable($key, $wanted[$key]);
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
    public static function read(array $input, bool $negotiate = false, bool $favorites = false): array {
        return RuntimeContext::withGlobalsRead($input['session_id'], $negotiate,
            static fn (bool $editable): array => self::snapshot($input, $editable, false, rotate: true, favorites: $favorites));
    }

    /** Save already holds the exclusive session guard and additionally locks the compared rows. */
    private static function snapshot(array $input, bool $negotiate, bool $lock, bool $rotate = false,
        bool $favorites = false): array {
        if (!RuntimeContext::canReadGlobals($input, $lock)) {
            throw new \DomainException();
        }

        // One query keeps the two display pages consistent. Match ConfigManager::effective for booleans.
        $manager = ConfigManager::shared();
        $stamp = $negotiate ? RuntimeContext::globalsRevision($input, $lock, ConfigManager::EDITABLE_SCOPE, self::KEYS) : '';
        $stored = $manager->getMany(ConfigManager::EDITABLE_SCOPE, self::KEYS);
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
        // Only project a negotiated read, inside both publication checks. Never expose the web revision.
        if ($favorites) {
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
                array_map(static fn ($key) => $stored[$key] ?? null, self::KEYS)], JSON_THROW_ON_ERROR));
        }
        return $input + ['ok' => true, 'values' => $values,
            'revision' => hash('sha256', json_encode($values, JSON_THROW_ON_ERROR))];
    }
}
