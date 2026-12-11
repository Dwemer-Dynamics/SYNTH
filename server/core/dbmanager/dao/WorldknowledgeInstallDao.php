<?php

// The two schema-touching statements of the Fallout content and World Knowledge installers
// (managers/WorldKnowledgeManager): the catalog version lock and the obsolete index drop. Same statements, same legacy
// session, same false-on-failure result.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Installer statements on one legacy session. */
final class WorldknowledgeInstallDao
{
    public function __construct(private readonly object $db) {}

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
