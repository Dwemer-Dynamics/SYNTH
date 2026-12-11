<?php

/**
 * Validates one authored relationship edit (docs/AUTHORED-RELATIONSHIPS.md#fields), as chevo's RelationshipConfig does:
 * every edit sends all six fields and expected_revision, signals may be added, and any missing or unknown field is refused.
 * Text is stored byte for byte (valid UTF-8, no NUL, nothing trimmed); booleans and integers must be real ones; a type alias
 * is stored as the type it names. Messages name the rule, never the value, so they are safe to answer to the client.
 */
declare(strict_types=1);

namespace Synth\Managers\Relationships;

use InvalidArgumentException;

final class AuthoredRelationshipEdit
{
    public const TEXT_LIMITS = ['relation_detail' => 512, 'custom_info' => 4096, 'private_notes' => 4096];
    public const SIGNAL_TEXT = 240;
    public const FIELDS = ['relation_detail', 'custom_info', 'private_notes', 'automatic_updates_locked', 'baseline_affinity', 'baseline_type'];

    /**
     * @return array{fields: array<string, mixed>, signals: ?array<string, mixed>, expected_revision: int}
     */
    public static function body(array $body): array
    {
        $allowed = [...self::FIELDS, 'expected_revision', 'signals'];
        if (array_diff(array_keys($body), $allowed) !== []) {
            throw new InvalidArgumentException('Unknown field. An edit sends the six relationship fields, expected_revision and optionally signals.');
        }
        foreach ([...self::FIELDS, 'expected_revision'] as $key) {
            if (!array_key_exists($key, $body)) {
                throw new InvalidArgumentException('Missing field ' . $key . '. Every edit sends all six fields and expected_revision.');
            }
        }
        $fields = [];
        foreach (self::TEXT_LIMITS as $key => $limit) {
            $fields[$key] = self::text($body[$key], $key, $limit);
        }
        if (!is_bool($body['automatic_updates_locked'])) {
            throw new InvalidArgumentException('automatic_updates_locked must be true or false.');
        }
        $fields['automatic_updates_locked'] = $body['automatic_updates_locked'];
        if (!is_int($body['baseline_affinity']) || $body['baseline_affinity'] < -100 || $body['baseline_affinity'] > 100) {
            throw new InvalidArgumentException('baseline_affinity must be an integer from -100 to 100.');
        }
        $fields['baseline_affinity'] = $body['baseline_affinity'];
        $fields['baseline_type'] = self::type($body['baseline_type']);
        if (!is_int($body['expected_revision']) || $body['expected_revision'] < 0) {
            throw new InvalidArgumentException('expected_revision must be an integer of 0 or more.');
        }
        $signals = array_key_exists('signals', $body) ? self::signals($body['signals']) : null;

        return ['fields' => $fields, 'signals' => $signals, 'expected_revision' => $body['expected_revision']];
    }

    /** A relationship type: the catalogue type an alias names, or an author's own lower-case type of 1 to 50 characters. */
    public static function type(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('baseline_type must be a string.');
        }
        $type = AuthoredRelationships::TYPE_ALIASES[$value] ?? $value;
        if (preg_match('/^[a-z][a-z0-9_-]{0,49}$/D', $type) !== 1) {
            throw new InvalidArgumentException('baseline_type must be lower case letters, digits, _ or -, starting with a letter, at most 50 characters.');
        }

        return $type;
    }

    /**
     * Exactly last, best, worst (texts of at most 240 characters) and best_delta, worst_delta (null or an integer from -100 to 100).
     *
     * @return array{last: string, best: string, worst: string, best_delta: ?int, worst_delta: ?int}
     */
    public static function signals(mixed $value): array
    {
        $keys = ['last', 'best', 'worst', 'best_delta', 'worst_delta'];
        if (!is_array($value) || array_is_list($value) || array_diff(array_keys($value), $keys) !== [] || array_diff($keys, array_keys($value)) !== []) {
            throw new InvalidArgumentException('signals must hold exactly last, best, worst, best_delta and worst_delta.');
        }
        $signals = [];
        foreach (['last', 'best', 'worst'] as $key) {
            $signals[$key] = self::text($value[$key], 'signals.' . $key, self::SIGNAL_TEXT);
        }
        foreach (['best_delta', 'worst_delta'] as $key) {
            if ($value[$key] !== null && (!is_int($value[$key]) || $value[$key] < -100 || $value[$key] > 100)) {
                throw new InvalidArgumentException('signals.' . $key . ' must be null or an integer from -100 to 100.');
            }
            $signals[$key] = $value[$key];
        }

        return $signals;
    }

    private static function text(mixed $value, string $key, int $limit): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new InvalidArgumentException($key . ' must be valid UTF-8 text without NUL characters.');
        }
        if (mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($key . ' is longer than ' . $limit . ' characters.');
        }

        return $value;
    }
}
