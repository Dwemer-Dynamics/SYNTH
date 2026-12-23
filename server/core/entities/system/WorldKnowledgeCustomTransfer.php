<?php

// Reviewed native JSON authored World Knowledge transfers (export, preview/apply import, preview/apply remove).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeImporter;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues;

final class WorldKnowledgeCustomTransfer
{
    public const MAX_DOCUMENT_BYTES = 16777216;
    public const MAX_BODY_BYTES = 34603008;

    /** Returns every authored row in a native JSON string. */
    public static function export(?object $db = null): array
    {
        return WorldKnowledgeCatalogStateDao::current($db)->withLock(static function () use ($db): array {
            $document = self::snapshot(new DateTimeImmutable('now', new DateTimeZone('UTC')), $db);

            return ['document' => self::encode($document), 'rows' => count($document['rows'])];
        });
    }

    /** Uses dry-run validation for review and preview-digest binding for apply; conflicts never overwrite. */
    public static function import(array $body, bool $apply, ?object $db = null): array
    {
        self::fields($body, $apply ? ['document', 'preview_digest'] : ['document']);
        $raw = $body['document'] ?? null;
        $document = self::readDocument($raw);
        self::digestInput($body, $apply);

        try {
            return WorldKnowledgeCatalogStateDao::current($db)->withLock(static function () use ($body, $document, $raw, $apply, $db): array {
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $saved = self::snapshot($now, $db);
                $plan = WorldKnowledgeImporter::importCustom($raw, $now, true, $db);
                $rows = [];
                foreach ($plan['rows'] as $index => $row) {
                    foreach (['created_at', 'updated_at'] as $field) {
                        $row[$field] = $row[$field]->format('Y-m-d\TH:i:s.uP');
                    }
                    $rows[] = array_replace($document['rows'][$index], $row);
                }
                $normalized = [...$document, 'rows' => $rows];
                $encoded = self::encode($normalized);
                $known = array_column($saved['rows'], null, 'topic');
                $merged = $known;
                foreach ($rows as $row) {
                    if (!isset($merged[$row['topic']])) {
                        $merged[$row['topic']] = [...$row, 'factory_row_sha256' => str_repeat('0', 64)];
                    }
                }
                self::encode([...$saved, 'rows' => array_values($merged)]);
                $digest = self::revision(['import', $encoded], $saved, $db);
                self::requireDigest($body, $digest, $apply);

                if ($apply) {
                    $result = WorldKnowledgeImporter::importCustom($encoded, $now, false, $db);

                    return ['applied' => true, 'preview_digest' => $digest, ...$result];
                }

                return [
                    'applied' => false,
                    'preview_digest' => $digest,
                    'document' => $encoded,
                    'inserted' => $plan['inserted'],
                    'unchanged' => $plan['unchanged'],
                    'catalog_version' => $saved['catalog_version'],
                    'backup' => self::encode($saved),
                    'items' => array_map(static function (array $row) use ($known): array {
                        $item = self::reviewRow($row);

                        return [
                            'action' => isset($known[$row['topic']]) ? 'unchanged' : 'insert',
                            'current_timestamps' => isset($known[$row['topic']])
                                ? array_intersect_key($known[$row['topic']], array_flip(['created_at', 'updated_at']))
                                : null,
                            ...$item,
                        ];
                    }, $rows),
                ];
            });
        } catch (DomainException $exception) {
            throw EditError::conflict(str_starts_with($exception->getMessage(), WorldKnowledgeCustom::CONFLICT)
                ? $exception->getMessage()
                : 'Authored import conflicts with saved rows, kinds or capacity. Nothing was imported.');
        } catch (RuntimeException $exception) {
            if (str_starts_with($exception->getMessage(), WorldKnowledgeCatalogState::NOT_IMPORTED)) {
                throw EditError::conflict('Import the native World Knowledge catalog before importing authored additions.');
            }
            throw $exception;
        }
    }

    /** Reviews and removes one or every authored row, returning a native backup for explicit re-import. */
    public static function remove(array $body, bool $apply, ?object $db = null): array
    {
        self::fields($body, $apply ? ['operation', 'topic', 'preview_digest'] : ['operation', 'topic']);
        $operation = $body['operation'] ?? null;
        if (!in_array($operation, ['one', 'all'], true) || ($operation === 'all' && array_key_exists('topic', $body))) {
            throw new InvalidArgumentException('Removal needs operation one with an exact topic, or all without a topic.');
        }
        $topic = $operation === 'one' ? WorldKnowledgeValues::validateTopic($body['topic'] ?? null) : null;
        self::digestInput($body, $apply);

        return WorldKnowledgeCatalogStateDao::current($db)->withLock(static function () use ($body, $operation, $topic, $apply, $db): array {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $saved = self::snapshot($now, $db);
            $rows = array_values(array_filter($saved['rows'], static fn (array $row): bool => $operation === 'all' || $row['topic'] === $topic));
            if ($rows === []) {
                throw $operation === 'one'
                    ? EditError::notFound('No authored row exists for this topic.')
                    : EditError::conflict('There are no authored rows to remove.');
            }
            $digest = self::revision(['remove', $operation, $topic], $saved, $db);
            self::requireDigest($body, $digest, $apply);
            $backup = self::encode([...$saved, 'rows' => $rows]);

            try {
                WorldKnowledgeImporter::importCustom($backup, $now, true, $db);
            } catch (DomainException|InvalidArgumentException) {
                throw EditError::conflict('These authored rows need manual recovery review. Nothing was removed.');
            } catch (RuntimeException $exception) {
                if (str_starts_with($exception->getMessage(), WorldKnowledgeCatalogState::NOT_IMPORTED)) {
                    throw EditError::conflict('Import the native catalog before reviewing recoverable authored removal.');
                }
                throw $exception;
            }

            if ($apply) {
                foreach ($rows as $row) {
                    WorldKnowledgeCustom::remove($row['topic'], null, $db);
                }
            }

            return [
                'applied' => $apply,
                'preview_digest' => $digest,
                'removed' => count($rows),
                'topics' => array_column($rows, 'topic'),
                'backup' => $backup,
                ...($apply ? [] : ['items' => array_map(self::reviewRow(...), $rows)]),
            ];
        });
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function reviewRow(array $row): array
    {
        $item = $row;
        $item['provenance_json'] = json_encode((object) $row['provenance'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        unset($item['provenance']);

        return $item;
    }

    /** @return array<string, mixed> */
    private static function snapshot(DateTimeImmutable $now, ?object $db): array
    {
        WorldKnowledgeCustomDao::current($db)->checkTransfer(WorldKnowledgeCustom::MAX_ROWS, self::MAX_DOCUMENT_BYTES);
        $document = WorldKnowledgeImporter::exportCustom($now, $db);
        self::readDocument(self::encode($document));

        return $document;
    }

    /** @param list<mixed> $operation @param array<string, mixed> $saved */
    private static function revision(array $operation, array $saved, ?object $db): string
    {
        unset($saved['exported_at']);
        $catalog = WorldKnowledgeCatalogState::status($db);
        $catalog['imported_at'] = WorldKnowledgeCatalogState::current($db)?->getImportedAt()?->format('Y-m-d\TH:i:s.uP');
        ksort($catalog['custom_rows'], SORT_STRING);

        return hash('sha256', json_encode([$operation, $saved, $catalog], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array<string, mixed> */
    private static function readDocument(mixed $raw): array
    {
        if (!is_string($raw) || strlen($raw) > self::MAX_DOCUMENT_BYTES) {
            throw new InvalidArgumentException('Supply a native JSON document string up to 16 MiB.');
        }
        $document = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if ($document !== json_decode($raw, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)) {
            throw new InvalidArgumentException('Native provenance integers must fit 64 bits; larger identifiers must be JSON strings.');
        }
        if (!is_array($document) || array_is_list($document)) {
            throw new InvalidArgumentException('The native document must be an object.');
        }
        $pending = [$document];
        while ($pending !== []) {
            foreach (array_pop($pending) as $key => $value) {
                if ((is_string($key) && str_contains($key, "\0")) || (is_string($value) && str_contains($value, "\0"))) {
                    throw new InvalidArgumentException('Authored World Knowledge documents cannot contain NUL characters.');
                }
                if (is_array($value)) {
                    $pending[] = $value;
                }
            }
        }
        self::fields($document, ['format', 'format_version', 'exported_at', 'catalog_version', 'rows']);
        if (($document['format'] ?? null) !== WorldKnowledgeImporter::CUSTOM_FORMAT
            || ($document['format_version'] ?? null) !== 1
            || !isset($document['rows']) || !is_array($document['rows']) || !array_is_list($document['rows'])
            || count($document['rows']) > WorldKnowledgeCustom::MAX_ROWS) {
            throw new InvalidArgumentException('Supply a ' . WorldKnowledgeImporter::CUSTOM_FORMAT . ' version 1 native document with at most 5000 rows.');
        }
        foreach ($document['rows'] as $index => $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException('Native authored rows must be objects.');
            }
            self::fields($row, [
                'topic', 'kind', 'source', 'provenance', 'created_at', 'updated_at', 'factory_row_sha256',
                ...array_keys(WorldKnowledgeCustom::AUTHORED_FIELDS),
                ...array_keys(WorldKnowledgeCustom::RETIRED_RETRIEVAL_FIELDS),
            ]);
            if (isset($row['factory_row_sha256']) && (!is_string($row['factory_row_sha256']) || preg_match('/\A[a-f0-9]{64}\z/', $row['factory_row_sha256']) !== 1)) {
                throw new InvalidArgumentException('Factory row checksum must be null or a SHA-256 string.');
            }
            $document['rows'][$index] = array_diff_key($row, WorldKnowledgeCustom::RETIRED_RETRIEVAL_FIELDS);
        }

        return $document;
    }

    /** @param array<string, mixed> $document */
    private static function encode(array $document): string
    {
        foreach ($document['rows'] as &$row) {
            if (($row['provenance'] ?? null) === []) {
                $row['provenance'] = (object) [];
            }
        }
        unset($row);
        $raw = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($raw) > self::MAX_DOCUMENT_BYTES) {
            throw new InvalidArgumentException('Complete authored World Knowledge document exceeds 16 MiB; no partial result is available.');
        }

        return $raw;
    }

    /** @param array<string, mixed> $body */
    private static function digestInput(array $body, bool $apply): void
    {
        if ($apply && (!is_string($body['preview_digest'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $body['preview_digest']) !== 1)) {
            throw new InvalidArgumentException('Apply requires the reviewed preview_digest.');
        }
    }

    /** @param array<string, mixed> $body */
    private static function requireDigest(array $body, string $digest, bool $apply): void
    {
        if ($apply && !hash_equals($digest, $body['preview_digest'])) {
            throw EditError::conflict('The reviewed document, catalog or authored data changed. Preview again.');
        }
    }

    /** @param array<string, mixed> $value @param list<string> $allowed */
    private static function fields(array $value, array $allowed): void
    {
        if (array_diff(array_keys($value), $allowed) !== []) {
            throw new InvalidArgumentException('Unknown authored World Knowledge transfer fields.');
        }
    }
}
