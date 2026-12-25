<?php

/**
 * Validates and encodes NPC biography sentiment seed documents (`synth-sentiment-seed-1`).
 *
 * A sentiment seed (`core_npc.sentiments`, `core_npc_biography_template*.sentiments`) holds an NPC's authored
 * starting feelings toward other named NPCs, never groups:
 *   {"format": "synth-sentiment-seed-1", "targets": {"<Name>": {"kind": "npc", "vector": {...}, "evidence": [...], ...}}}
 *
 * The player is never a seed target, and evidence records may only claim Context or History sources (never Behaviour).
 * SentimentSeeds turns validated targets into NPC -> NPC start snapshot rows in each active playthrough.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use InvalidArgumentException;
use JsonException;
use stdClass;

final class SentimentSeed
{
    public const FORMAT = 'synth-sentiment-seed-1';
    public const KINDS = ['npc'];
    /** Evidence sources a seed may claim: what the author knows of the pair, never observed behaviour. */
    public const SOURCES = ['Context', 'History'];
    private const TEXT_FIELDS = ['relation', 'note', 'best', 'worst'];
    private const TARGET_KEYS = ['kind', 'vector', 'evidence', ...self::TEXT_FIELDS];

    /**
     * Returns a sentiment seed document, decoded and normalized, after checking it; null stays null.
     *
     * Accepts null, a JSON string, a decoded stdClass object, or an associative array. JSON lists (such as `[]` for
     * the root, `targets`, a target object, `vector`, or an evidence item) are strictly rejected.
     *
     * @return array{format: string, targets: array<string, array<string, mixed>>}|null
     * @throws InvalidArgumentException When the value is not a valid synth-sentiment-seed-1 document.
     */
    public static function validate(mixed $seed): ?array
    {
        if ($seed === null) {
            return null;
        }
        $strictObjects = false;
        if (is_string($seed)) {
            $strictObjects = true;
            try {
                $seed = json_decode($seed, false, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new InvalidArgumentException(
                    'Sentiments must be a valid ' . self::FORMAT . ' JSON document.',
                    0,
                    $error
                );
            }
        } elseif ($seed instanceof stdClass) {
            $strictObjects = true;
        }

        $doc = self::requireObject($seed, $strictObjects, 'Sentiments must be a ' . self::FORMAT . ' document with an object of targets.');
        if (count($doc) !== 2 || !array_key_exists('format', $doc) || !array_key_exists('targets', $doc)
            || $doc['format'] !== self::FORMAT) {
            throw new InvalidArgumentException('Sentiments must be a ' . self::FORMAT . ' document with an object of targets.');
        }

        $rawTargets = self::requireObject(
            $doc['targets'],
            $strictObjects,
            'Sentiments must be a ' . self::FORMAT . ' document with an object of targets.'
        );

        static $classifier = new SentimentClassifier();
        $normalizedTargets = [];
        foreach ($rawTargets as $name => $rawTarget) {
            $name = (string) $name;
            if (trim($name) === '' || !mb_check_encoding($name, 'UTF-8') || str_contains($name, "\0")
                || mb_strlen($name, 'UTF-8') > 128 || strcasecmp(trim($name), 'player') === 0) {
                throw new InvalidArgumentException('Each sentiment target needs a name of at most 128 characters, never the player.');
            }
            $target = self::requireObject(
                $rawTarget,
                $strictObjects,
                "Sentiment target '{$name}' needs a kind, a vector and a list of evidence."
            );
            if (array_diff(array_keys($target), self::TARGET_KEYS) !== []
                || !array_key_exists('kind', $target)
                || !array_key_exists('vector', $target)
                || !array_key_exists('evidence', $target)
                || !in_array($target['kind'], self::KINDS, true)
                || !is_array($target['evidence'])
                || !array_is_list($target['evidence'])) {
                throw new InvalidArgumentException("Sentiment target '{$name}' needs a kind, a vector and a list of evidence.");
            }
            $vector = self::requireObject(
                $target['vector'],
                $strictObjects,
                "Sentiment target '{$name}' needs a vector object with all 17 feelings."
            );
            $evidence = [];
            foreach ($target['evidence'] as $record) {
                $item = self::requireObject(
                    $record,
                    $strictObjects,
                    "Sentiment target '{$name}' has an invalid evidence record."
                );
                if (!in_array($item['source'] ?? null, self::SOURCES, true)) {
                    throw new InvalidArgumentException("Sentiment target '{$name}' has evidence without a Context or History source.");
                }
                $evidence[] = $item;
            }
            $texts = [];
            foreach (self::TEXT_FIELDS as $key) {
                if (array_key_exists($key, $target)) {
                    if (!is_string($target[$key]) || !mb_check_encoding($target[$key], 'UTF-8')
                        || str_contains($target[$key], "\0") || mb_strlen($target[$key], 'UTF-8') > 2000) {
                        throw new InvalidArgumentException("Sentiment target '{$name}' has an invalid {$key}.");
                    }
                    $texts[$key] = $target[$key];
                }
            }
            // The classifier checks exact 17 integer 0..100 dimensions and every evidence record.
            $classifier->classify($vector, $evidence);

            $normalizedTargets[$name] = [
                'kind' => $target['kind'],
                'vector' => $vector,
                'evidence' => $evidence,
            ] + $texts;
        }

        return [
            'format' => self::FORMAT,
            'targets' => $normalizedTargets,
        ];
    }

    /**
     * Validates and encodes a sentiment seed to canonical JSON, preserving empty targets as `{}`.
     *
     * @throws InvalidArgumentException
     */
    public static function encode(mixed $seed): ?string
    {
        $valid = self::validate($seed);
        if ($valid === null) {
            return null;
        }
        $targets = [];
        foreach ($valid['targets'] as $name => $target) {
            $encoded = [
                'kind' => $target['kind'],
                'vector' => (object) $target['vector'],
                'evidence' => array_map(static fn (array $record): stdClass => (object) $record, $target['evidence']),
            ];
            foreach (self::TEXT_FIELDS as $key) {
                if (array_key_exists($key, $target)) {
                    $encoded[$key] = $target[$key];
                }
            }
            $targets[$name] = (object) $encoded;
        }

        return json_encode(
            ['format' => $valid['format'], 'targets' => (object) $targets],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Validates and converts a sentiment seed to a stdClass object tree so Doctrine/json_encode always emits `{}` for empty maps.
     *
     * @throws InvalidArgumentException
     */
    public static function toObject(mixed $seed): ?stdClass
    {
        $json = self::encode($seed);
        if ($json === null) {
            return null;
        }
        $decoded = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        assert($decoded instanceof stdClass);

        return $decoded;
    }

    /** Compares two sentiment seed values canonically, ignoring JSON object key order. */
    public static function same(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }
        try {
            $a = self::canonicalize(self::validate($left));
            $b = self::canonicalize(self::validate($right));
        } catch (InvalidArgumentException) {
            return false;
        }

        return $a === $b;
    }

    /** @return array<string, mixed> */
    private static function requireObject(mixed $value, bool $strictObjects, string $message): array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }
        if ($strictObjects || !is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /** @param array<string, mixed>|null $value */
    private static function canonicalize(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = is_array($v) ? self::canonicalize($v) : $v;
        }
        if (!array_is_list($out)) {
            ksort($out);
        }

        return $out;
    }
}
