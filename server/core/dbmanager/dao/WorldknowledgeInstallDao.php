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

    /**
     * @internal Insert or replace validated pack keys on the installer's open transaction, without reconnecting.
     * Authored descriptions live in core_item_description_custom and are never touched here.
     */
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
                ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description
                WHERE (core_item_description.name, core_item_description.description)
                    IS DISTINCT FROM (EXCLUDED.name, EXCLUDED.description)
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

    /** Catalog sync waits for a running bootstrap, and a second sync waits for the first. */
    public function lockBundle(): void
    {
        $this->db->fetchAll('SELECT pg_advisory_xact_lock(' . self::BOOTSTRAP_KEY . ')');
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
