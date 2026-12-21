<?php

// Reads core_catalog_version. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use Synth\Core\Entities\Base\AbstractCatalogVersion;

/** Finds rows of core_catalog_version. */
class CatalogVersionDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $catalogKey): ?AbstractCatalogVersion
    {
        return $this->fresh()->find(AbstractCatalogVersion::class, $catalogKey);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractCatalogVersion> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractCatalogVersion::class)->findBy([], ['catalogKey' => 'ASC'], max(1, $limit)));
    }

    /**
     * Records that a catalogue release is installed: inserts the key when absent, then raises its version to at least
     * $version. The two statements run in this order on the caller's transaction; older populated installs have no unique
     * key, so the caller locks the table first. False when either statement fails.
     */
    public function recordVersion(string $catalogKey, int $version): bool
    {
        try {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_catalog_version(catalog_key,version) SELECT ?,? WHERE NOT EXISTS (SELECT 1 FROM public.core_catalog_version WHERE catalog_key=?)',
                [$catalogKey, $version, $catalogKey]
            );
            $this->connection()->executeStatement(
                'UPDATE public.core_catalog_version SET version=GREATEST(version,?) WHERE catalog_key=?',
                [$version, $catalogKey]
            );

            return true;
        } catch (DbalException|DriverException $error) {
            return false;
        }
    }

    /**
     * Records the exact version and content checksum of one synchronized catalog pack on the caller's transaction, which
     * has locked the table (lockCatalogVersions). Unlike recordVersion() the version may go down: a restore of an older
     * release ships older content. False when either statement fails.
     */
    public function recordPack(string $catalogKey, int $version, string $contentSha256): bool
    {
        try {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_catalog_version(catalog_key,version) SELECT ?,? WHERE NOT EXISTS (SELECT 1 FROM public.core_catalog_version WHERE catalog_key=?)',
                [$catalogKey, $version, $catalogKey]
            );
            $this->connection()->executeStatement(
                'UPDATE public.core_catalog_version SET version=?,content_sha256=?,synced_at=now() WHERE catalog_key=?',
                [$version, $contentSha256, $catalogKey]
            );

            return true;
        } catch (DbalException|DriverException $error) {
            return false;
        }
    }

    /** Row counts of the core catalog tables that readiness requires to be non-empty. @return array<string, int> */
    public function catalogCounts(): array
    {
        $connection = $this->connection();
        $row = $connection->fetchAssociative(
            'SELECT (SELECT count(*) FROM public.core_npc_biography_template) AS bio_templates,
                (SELECT count(*) FROM public.core_worldknowledge_article) AS worldknowledge_articles,
                (SELECT count(*) FROM public.core_item_description) AS item_descriptions'
        );
        $counts = array_map('intval', $row ?: []);
        if (trim((string) ($connection->fetchOne("SELECT to_regclass('public.core_worldknowledge_subject')") ?: '')) !== '') {
            $counts['worldknowledge_subjects'] = (int) $connection->fetchOne('SELECT count(*) FROM public.core_worldknowledge_subject');
        }
        if (trim((string) ($connection->fetchOne("SELECT to_regclass('public.core_worldknowledge_reader_tags')") ?: '')) !== '') {
            $counts['worldknowledge_reader_tags'] = (int) $connection->fetchOne('SELECT count(*) FROM public.core_worldknowledge_reader_tags');
        }

        return $counts;
    }
}
