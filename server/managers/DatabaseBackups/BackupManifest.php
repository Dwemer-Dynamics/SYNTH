<?php

/**
 * The manifest.json written beside each database dump, format 1.
 *
 * It says what a backup holds without opening the dump: when and why it was made, the database and PostgreSQL server
 * version, the newest applied migration, the dump's size and SHA-256 and a few row counts. A restore compares
 * database and schema_version with the running install before doing anything.
 */
declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

final class BackupManifest
{
    public const FORMAT = 1;

    public const LABEL_MAX = 80;

    private const SHA256 = '/\A[0-9a-f]{64}\z/';

    /** Checks a decoded manifest against the folder it was read from. */
    public static function valid(array $manifest, string $id): bool
    {
        if (($manifest['format'] ?? null) !== self::FORMAT || ($manifest['id'] ?? null) !== $id
            || !in_array($manifest['kind'] ?? null, BackupStore::KINDS, true) || !str_contains($id, '-' . $manifest['kind'] . '-')) {
            return false;
        }
        foreach (['created_at', 'label', 'database', 'schema_version'] as $field) {
            if (!is_string($manifest[$field] ?? null)) {
                return false;
            }
        }
        foreach (['bytes', 'migration_count', 'server_version'] as $field) {
            if (!is_int($manifest[$field] ?? null) || $manifest[$field] < 0) {
                return false;
            }
        }

        return is_string($manifest['sha256'] ?? null) && preg_match(self::SHA256, $manifest['sha256']) === 1
            && ($manifest['verified'] ?? null) === true && is_bool($manifest['request_logs_included'] ?? null)
            && is_array($manifest['row_counts'] ?? null);
    }

    /**
     * The fields the Database page shows. Nothing here names a file path.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    public static function publicFields(array $manifest): array
    {
        $counts = [];
        foreach ($manifest['row_counts'] as $table => $count) {
            if (is_string($table) && is_int($count)) {
                $counts[$table] = $count;
            }
        }

        return [
            'id' => $manifest['id'],
            'kind' => $manifest['kind'],
            'created_at' => $manifest['created_at'],
            'label' => $manifest['label'],
            'database' => $manifest['database'],
            'schema_version' => $manifest['schema_version'],
            'migration_count' => $manifest['migration_count'],
            'bytes' => $manifest['bytes'],
            'sha256' => $manifest['sha256'],
            'request_logs_included' => $manifest['request_logs_included'],
            'row_counts' => $counts,
        ];
    }

    /**
     * Normalizes a person's label: trimmed, one line, at most LABEL_MAX characters.
     *
     * @throws \InvalidArgumentException When it is not text or too long.
     */
    public static function label(mixed $value): string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            throw new \InvalidArgumentException('The label must be text.');
        }
        $label = trim((string) preg_replace(['/\s+/u', '/\p{Cc}/u'], [' ', ''], $value));
        if (mb_strlen($label) > self::LABEL_MAX) {
            throw new \InvalidArgumentException('The label can be at most ' . self::LABEL_MAX . ' characters.');
        }

        return $label;
    }
}
