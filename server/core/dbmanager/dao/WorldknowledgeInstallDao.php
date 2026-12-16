<?php

// The schema-touching statements of the Fallout content and World Knowledge installers
// (managers/WorldKnowledgeManager): the catalog version lock and the obsolete index drop. Same statements, same legacy
// session, same false-on-failure result.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Installer statements on one legacy session. */
final class WorldknowledgeInstallDao
{
    public function __construct(private readonly object $db) {}

    private const BOOTSTRAP_KEY = "hashtextextended('synth-database-bootstrap', 0)";

    /** The migration owner has its own session and lock. Only the bootstrap CLI takes this session lock. */
    public function lockBootstrap(): void
    {
        $this->db->fetchAll('SELECT pg_advisory_lock(' . self::BOOTSTRAP_KEY . ')');
    }

    /** Explicit reinstalls wait for bootstrap, but always run when requested. */
    public function lockBundle(): void
    {
        $this->db->fetchAll('SELECT pg_advisory_xact_lock(' . self::BOOTSTRAP_KEY . ')');
    }

    /**
     * The baseline already records the pack version. Retry only its untouched starter catalog.
     * A recovered ledger or edited factory rows have a different writer and require explicit --apply.
     */
    public function hasPendingBaselineContent(): bool
    {
        $rows = $this->db->fetchAll("SELECT count(*) AS pending
            FROM public.core_worldknowledge_catalog c
            WHERE c.catalog_id = 'fallout-4-starter-official' AND c.catalog_version = 'content-v4-2026-10-08'
              AND c.is_active AND c.row_count = 125
              AND EXISTS (SELECT 1 FROM synth_meta.doctrine_migration_versions m
                          WHERE m.version = 'Synth\\Migrations\\Version20261117000000' AND m.xmin = c.xmin)
              AND (SELECT count(*) FROM public.core_worldknowledge_catalog) = 1
              AND (SELECT count(*) FROM public.core_worldknowledge_article WHERE source_kind = 'factory') = c.row_count
              AND (SELECT count(*) FROM public.core_worldknowledge_article a
                   WHERE a.source_kind = 'factory' AND a.catalog_id = c.catalog_id
                     AND a.catalog_version = c.catalog_version AND a.xmin = c.xmin) = c.row_count");
        return (int) $rows[0]['pending'] === 1;
    }

    /** Locks core_catalog_version against concurrent version writes for the rest of the transaction. */
    public function lockCatalogVersions(): mixed
    {
        return $this->db->execQuery('LOCK TABLE public.core_catalog_version IN SHARE ROW EXCLUSIVE MODE');
    }

    /** Drops one obsolete World Knowledge index in the synth schema if it exists. */
    public function dropLegacyIndex(string $index): mixed
    {
        return $this->db->execQuery('DROP INDEX IF EXISTS synth.' . $index);
    }
}
