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

    /** @internal Seed validated pack keys on the installer's open transaction, without reconnecting. */
    public function seedItemDescriptions(array $items): void
    {
        if ($items === []) {
            return;
        }
        $link = $this->db->getCatalogueSqlConnection();
        if (pg_transaction_status($link) !== PGSQL_TRANSACTION_INTRANS
            || !($isolation = pg_query($link, 'SHOW transaction_isolation'))
            || pg_fetch_result($isolation, 0, 0) !== 'read committed') {
            throw new \RuntimeException('Item import requires an active READ COMMITTED transaction');
        }

        // Match the game writer's lock order. Read actual conflicts in a fresh statement after waiting.
        // Trim Unicode White_Space explicitly, including in a C locale, as in the resolver's /\S/u.
        $rows = [json_encode($items, JSON_THROW_ON_ERROR)];
        if (!pg_query($link, 'LOCK TABLE public.core_item_description, public.core_item_description_custom IN SHARE ROW EXCLUSIVE MODE')
            || !pg_query_params($link, <<<'SQL'
                INSERT INTO public.core_item_description (plugin, baseid, name, description)
                SELECT plugin, baseid, name, description
                FROM jsonb_to_recordset($1) AS item(plugin text, baseid text, name text, description text)
                ON CONFLICT (plugin, baseid) DO NOTHING
                SQL, $rows)
            || !pg_query_params($link, <<<'SQL'
                DELETE FROM public.core_item_description_custom c
                USING public.core_item_description s, jsonb_to_recordset($1) AS item(plugin text, baseid text)
                WHERE s.plugin = item.plugin AND s.baseid = item.baseid
                  AND c.plugin = s.plugin AND c.baseid = s.baseid AND c.origin IN ('game', 'picture', 'auto')
                  AND btrim(s.description, U&'\0009\000A\000B\000C\000D\0020\0085\00A0\1680\2000\2001\2002\2003\2004\2005\2006\2007\2008\2009\200A\2028\2029\202F\205F\3000') <> ''
                SQL, $rows)) {
            throw new \RuntimeException('Unable to import item descriptions');
        }
    }

    private const BOOTSTRAP_KEY = "hashtextextended('synth-database-bootstrap', 0)";

    /** The migration owner has its own session and lock. Only the bootstrap CLI takes this session lock. */
    public function lockBootstrap(): void
    {
        $this->db->fetchAll('SELECT pg_advisory_lock(' . self::BOOTSTRAP_KEY . ')');
    }

    /** Explicit reinstalls wait for bootstrap, but always run when requested. */
    public function lockBundle(bool $starterOnly = false): void
    {
        // The advisory SELECT must not pin a snapshot from before the table locks.
        if ($starterOnly && $this->db->execQuery('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false) {
            throw new \RuntimeException('Unable to set starter content transaction isolation');
        }
        $this->db->fetchAll('SELECT pg_advisory_xact_lock(' . self::BOOTSTRAP_KEY . ')');
    }

    // SHA-256 of the Version20261117000000.fresh.sql catalog and ordered articles, including
    // the custom seed. Only CURRENT_TIMESTAMP varies between installs; check it separately.
    private const STARTER_SHA256 = '8bc1f6d954831d1d33510efdadd5c540271fc41777fd8d12f401081ea1916f4a';

    /** Ordinary reruns can skip the write locks. This hint never authorizes a replacement. */
    public function hasStarterCatalog(): bool
    {
        $rows = $this->db->fetchAll("SELECT count(*) AS starter FROM public.core_worldknowledge_catalog
            WHERE catalog_id = 'fallout-4-starter-official' AND catalog_version = 'content-v4-2026-10-08'");
        return (int) $rows[0]['starter'] === 1;
    }

    /**
     * Independent editors need not take the advisory lock. Wait for their writes, then read
     * a fresh snapshot and exclude updates and inserts through the bundle commit. A restore
     * can give every row the same xmin, so writer identity alone cannot prove pristine content.
     */
    public function lockAndCheckStarterContent(): bool
    {
        if ($this->db->execQuery('LOCK TABLE public.core_worldknowledge_article,
            public.core_worldknowledge_catalog, public.core_catalog_version IN SHARE ROW EXCLUSIVE MODE') === false) {
            throw new \RuntimeException('Unable to lock starter content');
        }
        $rows = $this->db->fetchAll("SELECT encode(sha256(convert_to(jsonb_build_array(
                to_jsonb(c) - 'installed_at' - 'activated_at',
                (SELECT jsonb_agg(to_jsonb(a) - 'created_at' - 'updated_at' ORDER BY a.entry_id)
                 FROM public.core_worldknowledge_article a))::text, 'UTF8')), 'hex') AS digest
            FROM public.core_worldknowledge_catalog c
            WHERE c.activated_at = c.installed_at
              AND (SELECT count(*) FROM public.core_worldknowledge_catalog) = 1
              AND (SELECT count(*) FROM public.core_worldknowledge_article) = 126
              AND NOT EXISTS (SELECT 1 FROM public.core_worldknowledge_article a
                  WHERE a.created_at <> c.installed_at OR a.updated_at <> c.installed_at OR a.xmin <> c.xmin)
              AND EXISTS (SELECT 1 FROM synth_meta.doctrine_migration_versions m
                  WHERE m.version = 'Synth\\Migrations\\Version20261117000000' AND m.xmin = c.xmin)
              AND (SELECT count(*) FROM public.core_catalog_version WHERE catalog_key = 'fallout4_content_pack') = 1
              AND EXISTS (SELECT 1 FROM public.core_catalog_version v
                  WHERE v.catalog_key = 'fallout4_content_pack' AND v.version = 20261008003 AND v.xmin = c.xmin)");
        return ($rows[0]['digest'] ?? null) === self::STARTER_SHA256;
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
