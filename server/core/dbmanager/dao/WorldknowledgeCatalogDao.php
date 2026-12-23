<?php

// Reads core_worldknowledge_catalog. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use RuntimeException;
use Synth\Core\Entities\Base\AbstractWorldknowledgeCatalog;

/** Finds rows of core_worldknowledge_catalog. */
class WorldknowledgeCatalogDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $catalogId, string $catalogVersion): ?AbstractWorldknowledgeCatalog
    {
        return $this->fresh()->find(AbstractWorldknowledgeCatalog::class, ['catalogId' => $catalogId, 'catalogVersion' => $catalogVersion]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractWorldknowledgeCatalog> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractWorldknowledgeCatalog::class)->findBy([], ['catalogId' => 'ASC', 'catalogVersion' => 'ASC'], max(1, $limit)));
    }

    /** The primary active catalog row (catalog_id, catalog_version, display_name, checksum_sha256, row_count, activated_at), or null. @return array<string, mixed>|null */
    public function active(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT catalog_id, catalog_version, display_name, checksum_sha256, row_count, activated_at '
            . 'FROM public.core_worldknowledge_catalog WHERE is_active '
            . "ORDER BY (COALESCE(manifest ->> 'supplement', '') <> '') ASC, activated_at DESC NULLS LAST, installed_at DESC "
            . 'LIMIT 1'
        );

        return $row === false ? null : $row;
    }

    /** The sha256 checksum recorded for one catalog version, or null when there is no such catalog row. */
    public function checksum(string $catalogId, string $catalogVersion): ?string
    {
        $checksum = $this->connection()->fetchOne(
            'SELECT checksum_sha256 FROM public.core_worldknowledge_catalog WHERE catalog_id = ? AND catalog_version = ? LIMIT 1',
            [$catalogId, $catalogVersion]
        );

        return $checksum === false || $checksum === null ? null : (string) $checksum;
    }

    /**
     * The expected and installed factory row counts of one catalogue; [] when it is not installed or the read fails.
     *
     * @return array<string, mixed>
     */
    public function completeness(string $catalogId, string $catalogVersion): array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                'SELECT catalog.row_count AS expected_rows, count(article.entry_id) AS installed_rows'
                .' FROM public.core_worldknowledge_catalog AS catalog'
                ." LEFT JOIN public.core_worldknowledge_article AS article ON article.source_kind='factory'"
                .' AND article.catalog_id=catalog.catalog_id AND article.catalog_version=catalog.catalog_version'
                .' WHERE catalog.catalog_id=? AND catalog.catalog_version=? GROUP BY catalog.row_count',
                [$catalogId, $catalogVersion]
            );
        } catch (DbalException|DriverException $error) {
            return [];
        }

        return $row === false ? [] : $row;
    }

    /**
     * Inserts or updates a catalog version row without violating the per-catalog active index.
     * New versions start inactive until activateVersion() runs after article rows are written;
     * an already-active (catalog_id, catalog_version) stays active. Throws on any database error.
     */
    public function upsertCatalog(
        string $catalogId,
        string $catalogVersion,
        string $displayName,
        string $checksum,
        int $rowCount,
        string $manifestJson
    ): void {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_worldknowledge_catalog '
            . '(catalog_id, catalog_version, display_name, checksum_sha256, row_count, manifest, is_active, activated_at) '
            . 'VALUES (?, ?, ?, ?, ?, CAST(? AS jsonb), FALSE, NULL) '
            . 'ON CONFLICT (catalog_id, catalog_version) DO UPDATE SET '
            . 'display_name = EXCLUDED.display_name, '
            . 'checksum_sha256 = EXCLUDED.checksum_sha256, '
            . 'row_count = EXCLUDED.row_count, '
            . 'manifest = EXCLUDED.manifest',
            [$catalogId, $catalogVersion, $displayName, $checksum, $rowCount, $manifestJson]
        );
    }

    /** Activates one version of $catalogId and deactivates all other versions of that $catalogId. Throws on error. */
    public function activateVersion(string $catalogId, string $catalogVersion): void
    {
        $connection = $this->connection();
        $connection->executeStatement(
            'UPDATE public.core_worldknowledge_catalog SET is_active = FALSE WHERE catalog_id = ? AND catalog_version <> ? AND is_active',
            [$catalogId, $catalogVersion]
        );
        $updated = $connection->executeStatement(
            'UPDATE public.core_worldknowledge_catalog SET is_active = TRUE, activated_at = CURRENT_TIMESTAMP WHERE catalog_id = ? AND catalog_version = ?',
            [$catalogId, $catalogVersion]
        );
        if ($updated < 1) {
            throw new RuntimeException("World Knowledge catalog row {$catalogId}/{$catalogVersion} was not found for activation.");
        }
    }

    /** Deactivates all versions of $catalogId. Throws on error. */
    public function deactivateCatalog(string $catalogId): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_worldknowledge_catalog SET is_active = FALSE WHERE catalog_id = ? AND is_active',
            [$catalogId]
        );
    }

    /**
     * Deletes stale versions of $catalogId that are no longer referenced by any core_worldknowledge_article row.
     * Throws on error.
     */
    public function pruneUnreferencedVersions(string $catalogId, ?string $keepVersion = null): int
    {
        $sql = 'DELETE FROM public.core_worldknowledge_catalog c '
            . 'WHERE c.catalog_id = ? '
            . 'AND NOT EXISTS ('
            . '    SELECT 1 FROM public.core_worldknowledge_article a '
            . '    WHERE a.catalog_id = c.catalog_id AND a.catalog_version = c.catalog_version'
            . ')';
        $params = [$catalogId];
        if ($keepVersion !== null) {
            $sql .= ' AND c.catalog_version <> ?';
            $params[] = $keepVersion;
        }

        return (int) $this->connection()->executeStatement($sql, $params);
    }

    /** Deletes every catalogue row; false when the statement fails. */
    public function deleteAll(): bool
    {
        return $this->run('DELETE FROM public.core_worldknowledge_catalog', []);
    }

    /** Records one catalogue manifest as the active catalogue; false when the statement fails. */
    public function insertActive(string $catalogId, string $catalogVersion, string $displayName, string $checksum, int $rowCount, string $manifestJson): bool
    {
        return $this->run(
            'INSERT INTO public.core_worldknowledge_catalog '
            .'(catalog_id,catalog_version,display_name,checksum_sha256,row_count,manifest,is_active,activated_at) VALUES '
            .'(?,?,?,?,?,CAST(? AS jsonb),TRUE,CURRENT_TIMESTAMP)',
            [$catalogId, $catalogVersion, $displayName, $checksum, $rowCount, $manifestJson]
        );
    }

    /** @param list<mixed> $parameters */
    private function run(string $sql, array $parameters): bool
    {
        try {
            $this->connection()->executeStatement($sql, $parameters);

            return true;
        } catch (DbalException|DriverException $error) {
            return false;
        }
    }
}
