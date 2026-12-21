<?php

// Application-facing operations for authored World Knowledge additions (public.core_worldknowledge_custom).
// Server decides kind (addition vs custom_only) under the World Knowledge catalog lock, validates text/tags,
// protects supplied factory rows from mutation, and enforces standalone custom_only text & default tag rules.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use OutOfBoundsException;
use RuntimeException;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao;
use Synth\Core\Entities\Base\AbstractWorldknowledgeCustom;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues;

class WorldKnowledgeCustom extends AbstractWorldknowledgeCustom
{
    use CopiesMappedEntity;

    public const KIND_ADDITION = 'addition';
    public const KIND_CUSTOM_ONLY = 'custom_only';

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_LEGACY = 'legacy';
    public const SOURCE_IMPORT = 'import';
    public const SOURCES = [self::SOURCE_MANUAL, self::SOURCE_LEGACY, self::SOURCE_IMPORT];

    public const AUTHORED_FIELDS = [
        'basic_text' => WorldKnowledgeValues::LEVEL_BASIC,
        'basic_tags' => WorldKnowledgeValues::LEVEL_BASIC,
        'advanced_text' => WorldKnowledgeValues::LEVEL_ADVANCED,
        'advanced_tags' => WorldKnowledgeValues::LEVEL_ADVANCED,
    ];

    public const RETIRED_RETRIEVAL_FIELDS = [
        'known_by_races' => true,
        'known_by_factions' => true,
        'always_include' => true,
        'version_key' => true,
        'version_priority' => true,
    ];

    public const SERVER_FIELDS = ['kind', 'source', 'provenance', 'plugin_id', 'created_at', 'updated_at'];

    public const PLUGIN_PROVENANCE = 'plugin';

    public const CONFLICT = 'worldknowledge_custom_conflict';

    public const MAX_ROWS = 5000;
    private const MAX_PROVENANCE_BYTES = 16384;
    private const EXPORT_TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

    public static function find(string $topic, ?object $db = null): ?self
    {
        $custom = WorldKnowledgeCustomDao::current($db)->find($topic);

        return $custom === null ? null : self::copyOf($custom);
    }

    /**
     * Stores new authored additions for a topic and returns them as stored.
     *
     * @param array<string, mixed> $values
     */
    public static function create(array $values, DateTimeImmutable $now, ?string $pluginId = null, ?object $db = null): self
    {
        foreach (array_keys($values) as $column) {
            if (in_array($column, self::SERVER_FIELDS, true)) {
                throw new InvalidArgumentException("{$column} is set by the server and cannot be given.");
            }
        }
        $topic = WorldKnowledgeValues::validateTopic($values['topic'] ?? null);
        unset($values['topic']);
        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);
        $articleDao = WorldknowledgeArticleDao::current($db);

        $stateDao->withLock(static function () use ($topic, $values, $now, $pluginId, $customDao, $articleDao, $db): void {
            WorldKnowledgeCatalogState::requireImported($db);
            if ($customDao->find($topic) !== null) {
                throw new DomainException(self::CONFLICT . ": topic '{$topic}' already has additions; change them instead.");
            }
            if ($customDao->count() >= self::MAX_ROWS) {
                throw new DomainException(self::CONFLICT . ': at most ' . self::MAX_ROWS . ' topics can have additions.');
            }
            $kind = $articleDao->existsFactoryTopic($topic) ? self::KIND_ADDITION : self::KIND_CUSTOM_ONLY;
            $authored = self::validateAuthored($values, $kind === self::KIND_CUSTOM_ONLY);
            $row = [
                'topic' => $topic,
                'kind' => $kind,
                'source' => $pluginId === null ? self::SOURCE_MANUAL : self::SOURCE_IMPORT,
                'provenance' => [],
                'plugin_id' => $pluginId,
            ] + $authored + array_fill_keys(array_keys(self::AUTHORED_FIELDS), null);
            self::requireTextForCustomOnly($row);
            $customDao->insert(self::withDefaultTags($row), $now, $now);
        });

        return self::find($topic, $db) ?? throw new OutOfBoundsException("No additions for topic '{$topic}'.");
    }

    /**
     * Changes only the given authored columns of a topic; null or blank clears one.
     *
     * @param array<string, mixed> $values
     */
    public static function update(string $topic, array $values, DateTimeImmutable $now, ?string $pluginId = null, ?object $db = null): self
    {
        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);

        $stateDao->withLock(static function () use ($topic, $values, $now, $pluginId, $customDao, $db): void {
            $current = self::find($topic, $db);
            if ($current === null || ($pluginId !== null && !$current->isRuntimeRowOf($pluginId))) {
                throw new OutOfBoundsException("No additions for topic '{$topic}'.");
            }
            $stored = $current->exportRow() + ['plugin_id' => $current->getPluginId()];
            unset($values['created_at'], $values['updated_at']);
            foreach (['topic', 'kind', 'source', 'provenance', 'plugin_id'] as $column) {
                if (array_key_exists($column, $values)) {
                    $same = $column === 'provenance' ? $values[$column] == $stored[$column] : $values[$column] === $stored[$column];
                    if (!$same) {
                        throw new InvalidArgumentException("{$column} is set by the server and cannot be changed.");
                    }
                    unset($values[$column]);
                }
            }
            $changes = self::validateAuthored($values, $stored['kind'] === self::KIND_CUSTOM_ONLY);
            $merged = array_replace($stored, $changes);
            self::requireTextForCustomOnly($merged);
            $normalized = self::withDefaultTags($merged);
            $changes = array_replace($changes, array_diff_assoc(
                array_intersect_key($normalized, self::AUTHORED_FIELDS),
                array_intersect_key($merged, self::AUTHORED_FIELDS)
            ));
            if ($changes !== []) {
                $customDao->updateAuthored($topic, $changes, $now);
            }
        });

        return self::find($topic, $db) ?? throw new OutOfBoundsException("No additions for topic '{$topic}'.");
    }

    /** Deletes all additions of a topic (or the whole topic for custom_only). */
    public static function remove(string $topic, ?string $pluginId = null, ?object $db = null): void
    {
        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);

        $stateDao->withLock(static function () use ($topic, $pluginId, $customDao, $db): void {
            if ($pluginId !== null && !(self::find($topic, $db)?->isRuntimeRowOf($pluginId) ?? false)) {
                throw new OutOfBoundsException("No additions for topic '{$topic}'.");
            }
            if (!$customDao->delete($topic)) {
                throw new OutOfBoundsException("No additions for topic '{$topic}'.");
            }
        });
    }

    /**
     * Returns the imported catalog version and every non-plugin authored row for export under the lock.
     *
     * @return array{catalog_version: ?string, rows: list<array<string, mixed>>}
     */
    public static function exportAll(?object $db = null): array
    {
        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $articleDao = WorldknowledgeArticleDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);

        return $stateDao->withLock(static function () use ($articleDao, $customDao, $db): array {
            $rows = [];
            $checksums = $articleDao->checksums();
            foreach ($customDao->all() as $row) {
                if (self::pluginOf($row) !== null || $row['plugin_id'] !== null) {
                    continue;
                }
                $row = self::withDefaultTags($row);
                $rows[] = [
                    'topic' => (string) $row['topic'],
                    'kind' => (string) $row['kind'],
                    'source' => (string) $row['source'],
                    'basic_text' => $row['basic_text'],
                    'basic_tags' => $row['basic_tags'],
                    'advanced_text' => $row['advanced_text'],
                    'advanced_tags' => $row['advanced_tags'],
                    'provenance' => $row['provenance'],
                    'created_at' => (new DateTimeImmutable((string) $row['created_at']))->format(self::EXPORT_TIME_FORMAT),
                    'updated_at' => (new DateTimeImmutable((string) $row['updated_at']))->format(self::EXPORT_TIME_FORMAT),
                    'factory_row_sha256' => $checksums[(string) $row['topic']] ?? null,
                ];
            }

            return ['catalog_version' => WorldKnowledgeCatalogState::current($db)?->getCatalogVersion(), 'rows' => $rows];
        });
    }

    /**
     * Stores exported or reviewed rows atomically (all or none); conflicts refuse the whole import.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{inserted: int, unchanged: int, rows?: list<array<string, mixed>>}
     */
    public static function importRows(array $rows, DateTimeImmutable $now, bool $dryRun = false, ?object $db = null): array
    {
        $valid = [];
        foreach ($rows as $index => $row) {
            $checked = self::validateImportRow($row, $index, $now);
            if (isset($valid[$checked['topic']])) {
                throw new InvalidArgumentException("Row {$index} repeats topic '{$checked['topic']}'.");
            }
            $valid[$checked['topic']] = $checked;
        }

        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $articleDao = WorldknowledgeArticleDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);

        return $stateDao->withLock(static function () use ($valid, $dryRun, $articleDao, $customDao, $db): array {
            WorldKnowledgeCatalogState::requireImported($db);
            $stored = [];
            foreach ($customDao->all() as $row) {
                $stored[(string) $row['topic']] = self::withDefaultTags($row);
            }
            $conflicts = [];
            $new = [];
            foreach ($valid as $topic => $row) {
                $expectedKind = $articleDao->existsFactoryTopic($topic) ? self::KIND_ADDITION : self::KIND_CUSTOM_ONLY;
                if ($row['kind'] !== $expectedKind) {
                    $conflicts[] = "{$topic} (file says {$row['kind']}, catalog makes it {$expectedKind})";
                } elseif (isset($stored[$topic]) && !self::sameAuthoredRow($stored[$topic], $row)) {
                    $conflicts[] = "{$topic} (stored with other values)";
                } elseif (!isset($stored[$topic])) {
                    $new[] = $row;
                }
            }
            if ($conflicts !== []) {
                throw new DomainException(
                    self::CONFLICT . ': ' . count($conflicts) . ' topic(s) clash; nothing was imported: '
                    . implode('; ', array_slice($conflicts, 0, 50))
                );
            }
            if (count($stored) + count($new) > self::MAX_ROWS) {
                throw new DomainException(self::CONFLICT . ': at most ' . self::MAX_ROWS . ' topics can have additions; nothing was imported.');
            }
            if ($dryRun) {
                return ['inserted' => count($new), 'unchanged' => count($valid) - count($new), 'rows' => array_values($valid)];
            }
            foreach ($new as $row) {
                $customDao->insert($row, $row['created_at'], $row['updated_at']);
            }

            return ['inserted' => count($new), 'unchanged' => count($valid) - count($new)];
        });
    }

    /**
     * Returns this row in export form.
     *
     * @return array<string, mixed>
     */
    public function exportRow(): array
    {
        return [
            'topic' => $this->topic,
            'kind' => $this->kind,
            'source' => $this->source,
            'basic_text' => $this->basicText,
            'basic_tags' => $this->basicTags,
            'advanced_text' => $this->advancedText,
            'advanced_tags' => $this->advancedTags,
            'provenance' => $this->provenance,
            'created_at' => $this->createdAt->format(self::EXPORT_TIME_FORMAT),
            'updated_at' => $this->updatedAt->format(self::EXPORT_TIME_FORMAT),
        ];
    }

    /** @param array<string, mixed> $values @return array<string, string|null> */
    private static function validateAuthored(array $values, bool $standalone): array
    {
        $valid = [];
        foreach ($values as $column => $value) {
            $column = (string) $column;
            if (array_key_exists($column, self::RETIRED_RETRIEVAL_FIELDS)) {
                continue;
            }
            $level = self::AUTHORED_FIELDS[$column] ?? throw new InvalidArgumentException("Unknown or read-only column '{$column}'.");
            $valid[$column] = str_ends_with($column, '_tags')
                ? WorldKnowledgeValues::validateTags($value, $column, $level, $standalone)
                : WorldKnowledgeValues::validateText($value, $column);
        }

        return $valid;
    }

    /** Gives text on standalone topics an explicit public tag when no tags are supplied. */
    public static function withDefaultTags(array $row): array
    {
        if (($row['kind'] ?? null) === self::KIND_CUSTOM_ONLY) {
            foreach ([WorldKnowledgeValues::LEVEL_BASIC, WorldKnowledgeValues::LEVEL_ADVANCED] as $level) {
                if (trim((string) ($row[$level . '_text'] ?? '')) !== ''
                    && WorldKnowledgeValues::parseTags($row[$level . '_tags'] ?? null) === []) {
                    $row[$level . '_tags'] = WorldKnowledgeValues::TAG_COMMON;
                }
            }
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private static function requireTextForCustomOnly(array $row): void
    {
        if ($row['kind'] === self::KIND_CUSTOM_ONLY && $row['basic_text'] === null && $row['advanced_text'] === null) {
            throw new InvalidArgumentException(
                "Custom-only topic '{$row['topic']}' needs basic_text or advanced_text; delete it to remove it."
            );
        }
    }

    /** @return array<string, mixed> */
    private static function validateImportRow(mixed $row, int|string $index, DateTimeImmutable $now): array
    {
        if (!is_array($row) || array_is_list($row)) {
            throw new InvalidArgumentException("Row {$index} must be an object.");
        }
        $topic = WorldKnowledgeValues::validateTopic($row['topic'] ?? null);
        $kind = $row['kind'] ?? null;
        if (!in_array($kind, [self::KIND_ADDITION, self::KIND_CUSTOM_ONLY], true)) {
            throw new InvalidArgumentException("Row {$index} ('{$topic}') has no valid kind.");
        }
        $source = $row['source'] ?? null;
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException("Row {$index} ('{$topic}') has no valid source.");
        }
        $provenance = $row['provenance'] ?? [];
        if (!is_array($provenance) || ($provenance !== [] && array_is_list($provenance))
            || strlen(json_encode((object) $provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_PROVENANCE_BYTES) {
            throw new InvalidArgumentException("Row {$index} ('{$topic}') needs provenance as an object of at most " . self::MAX_PROVENANCE_BYTES . ' bytes.');
        }

        $authored = self::validateAuthored(array_intersect_key($row, self::AUTHORED_FIELDS), $kind === self::KIND_CUSTOM_ONLY)
            + array_fill_keys(array_keys(self::AUTHORED_FIELDS), null);
        $checked = [
            'topic' => $topic,
            'kind' => $kind,
            'source' => self::SOURCE_IMPORT,
            'provenance' => $provenance,
        ] + $authored;
        self::requireTextForCustomOnly($checked);
        foreach (['created_at', 'updated_at'] as $column) {
            $checked[$column] = $now;
            if (($row[$column] ?? null) !== null) {
                $time = is_string($row[$column]) ? DateTimeImmutable::createFromFormat(self::EXPORT_TIME_FORMAT, $row[$column]) : false;
                $errors = DateTimeImmutable::getLastErrors();
                $checked[$column] = $time !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                    ? $time
                    : throw new InvalidArgumentException("Row {$index} ('{$topic}') has an invalid {$column}.");
            }
        }

        return self::withDefaultTags($checked);
    }

    /** @param array<string, mixed> $stored @param array<string, mixed> $imported */
    private static function sameAuthoredRow(array $stored, array $imported): bool
    {
        foreach (['kind', ...array_keys(self::AUTHORED_FIELDS)] as $column) {
            if ($stored[$column] !== $imported[$column]) {
                return false;
            }
        }

        return $stored['provenance'] == $imported['provenance'];
    }

    /** @param array<string, mixed> $row */
    private static function pluginOf(array $row): ?string
    {
        $owner = is_array($row['provenance'] ?? null) ? ($row['provenance'][self::PLUGIN_PROVENANCE] ?? null) : null;

        return ($row['source'] ?? null) === self::SOURCE_IMPORT && is_string($owner) && $owner !== '' ? $owner : null;
    }

    private function isRuntimeRowOf(string $pluginId): bool
    {
        return $this->pluginId === $pluginId && self::pluginOf(['source' => $this->source, 'provenance' => $this->provenance]) === null;
    }
}
