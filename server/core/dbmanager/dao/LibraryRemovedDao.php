<?php

// Reads and writes core_library_removed: the owner's deleted biographies and descriptions. A row holds the whole deleted
// record; the newest deletion of a key wins. Moves and restores are all-or-nothing.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\Base\AbstractLibraryRemoved;

/** Finds, keeps and restores rows of core_library_removed. */
final class LibraryRemovedDao
{
    use UsesEntityManager;

    /** library => its table, key columns (in LibraryCsv::COLUMNS order), other columns and the rows an owner may delete. */
    private const LIBRARIES = [
        'npcbio' => [
            'table' => 'public.core_npc_biography_template_custom',
            'plugin' => "''",
            'entry_key' => 't.npc_name',
            'keys' => 'npc_name',
            'columns' => 'core, worldknowledge_tags, npc_static_bio, personality, appearance, relationships, occupation, skills,'
                . ' speechstyle, goals, voiceid, gender, race, refid',
            'owned' => 'true',
        ],
        'items' => [
            'table' => 'public.core_item_description_custom',
            'plugin' => 't.plugin',
            'entry_key' => 't.baseid',
            'keys' => 'plugin, baseid',
            'columns' => 'name, description',
            'owned' => "t.origin IN ('manual', 'import')",
        ],
    ];

    /** One deleted entry, or null. */
    public function find(string $library, string $plugin, string $entryKey): ?AbstractLibraryRemoved
    {
        return $this->fresh()->find(AbstractLibraryRemoved::class, ['library' => $library, 'plugin' => $plugin, 'entryKey' => $entryKey]);
    }

    /** Copies one live row here, on the caller's own transaction, just before the caller deletes it. */
    public static function keep(Connection $connection, string $library, string $plugin, string $entryKey): void
    {
        $of = self::LIBRARIES[$library];
        $kept = $connection->executeStatement(
            "INSERT INTO public.core_library_removed (library, plugin, entry_key, record)
             SELECT ?, {$of['plugin']}, {$of['entry_key']}, to_jsonb(t) FROM {$of['table']} t
             WHERE {$of['plugin']} = ? AND {$of['entry_key']} = ? AND {$of['owned']}
             ON CONFLICT (library, plugin, entry_key) DO UPDATE SET record = EXCLUDED.record, removed_at = EXCLUDED.removed_at",
            [$library, $plugin, $entryKey]
        );
        if ((int) $kept !== 1) {
            throw new \RuntimeException('The deleted entry could not be kept.');
        }
    }

    /** Moves every entry the owner typed or uploaded here in one statement. Returns how many moved. */
    public function moveAll(string $library): int
    {
        $of = self::LIBRARIES[$library];

        return (int) $this->connection()->executeStatement(
            "WITH gone AS (DELETE FROM {$of['table']} t WHERE {$of['owned']}
                RETURNING {$of['plugin']} AS plugin, {$of['entry_key']} AS entry_key, to_jsonb(t) AS record)
             INSERT INTO public.core_library_removed (library, plugin, entry_key, record)
             SELECT ?, plugin, entry_key, record FROM gone
             ON CONFLICT (library, plugin, entry_key) DO UPDATE SET record = EXCLUDED.record, removed_at = EXCLUDED.removed_at",
            [$library]
        );
    }

    /**
     * The deleted entries for the page, newest first: the key, the source and enough text to tell them apart (long text is cut).
     *
     * @return list<array<string, mixed>>
     */
    public function listed(string $library, int $limit = 20000): array
    {
        $fields = $library === 'npcbio'
            ? "r.entry_key AS npc_name, left(r.record->>'core', 400) AS core, r.record->>'worldknowledge_tags' AS worldknowledge_tags"
            : "r.plugin, r.entry_key AS baseid, r.record->>'name' AS name, left(r.record->>'description', 400) AS description";

        return $this->connection()->fetchAllAssociative(
            "SELECT $fields, r.record->>'origin' AS origin,
                    to_char(r.removed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS removed_at
             FROM public.core_library_removed r WHERE r.library = ?
             ORDER BY r.removed_at DESC, r.plugin, r.entry_key LIMIT " . max(1, $limit),
            [$library]
        );
    }

    /**
     * Puts one deleted entry back, or all of them, with the text and source they had. When any of them clashes with a current
     * entry of the owner's, nothing changes and the clashes are named. Text the game supplied for an item gives way, as it
     * does to an edited copy.
     *
     * @param list<string>|null $key the entry's key columns, or null for every deleted entry of the library
     * @return array{restored: int, clashes: list<string>}
     */
    public function restore(string $library, ?array $key): array
    {
        $of = self::LIBRARIES[$library];
        $where = 'r.library = ?' . ($key === null ? '' : ' AND r.plugin = ? AND r.entry_key = ?');
        $params = $key === null ? [$library] : [$library, ...($library === 'npcbio' ? ['', $key[0]] : [$key[0], $key[1]])];

        return $this->inTransaction(function () use ($library, $key, $of, $where, $params): array {
            $db = $this->connection();
            // As an import does: no other writer may add a clashing entry between the check and the insert.
            $db->executeStatement("LOCK TABLE {$of['table']} IN EXCLUSIVE MODE");
            $wanted = count($db->fetchFirstColumn("SELECT 1 FROM public.core_library_removed r WHERE $where FOR UPDATE", $params));
            if ($wanted === 0) {
                return ['restored' => 0, 'clashes' => []];
            }
            if ($library === 'npcbio') {
                // The editor and the importer treat names that differ only in case or padding as one biography.
                $deleted = $key === null
                    ? ' UNION ALL SELECT entry_key FROM public.core_library_removed WHERE library = r.library AND entry_key <> r.entry_key'
                    : '';
                $clashes = $db->fetchFirstColumn(
                    "SELECT r.entry_key FROM public.core_library_removed r WHERE $where
                       AND lower(btrim(r.entry_key, ?)) IN (
                           SELECT lower(btrim(other.name, ?)) FROM (SELECT npc_name::text AS name FROM {$of['table']}$deleted) other)
                     ORDER BY r.entry_key LIMIT 5",
                    [...$params, EntityEditor::BIO_PADDING, EntityEditor::BIO_PADDING]
                );
            } else {
                $clashes = $db->fetchFirstColumn(
                    "SELECT r.plugin || ' ' || r.entry_key FROM public.core_library_removed r
                     JOIN {$of['table']} t ON t.plugin = r.plugin AND t.baseid = r.entry_key AND {$of['owned']}
                     WHERE $where ORDER BY 1 LIMIT 5",
                    $params
                );
            }
            if ($clashes !== []) {
                return ['restored' => 0, 'clashes' => $clashes];
            }
            $columns = $of['columns'] . ', origin';
            $supplied = $library === 'npcbio' ? '' : " ON CONFLICT (plugin, baseid) DO UPDATE SET ($columns) = (EXCLUDED."
                . str_replace(', ', ', EXCLUDED.', $columns) . ") WHERE core_item_description_custom.origin IN ('game', 'picture', 'auto')";
            $restored = (int) $db->executeStatement(
                "INSERT INTO {$of['table']} ({$of['keys']}, $columns)
                 SELECT {$of['keys']}, $columns FROM (
                    SELECT (jsonb_populate_record(NULL::{$of['table']}, r.record)).* FROM public.core_library_removed r WHERE $where
                 ) kept$supplied",
                $params
            );
            $consumed = (int) $db->executeStatement("DELETE FROM public.core_library_removed r WHERE $where", $params);
            if ($restored !== $wanted || $consumed !== $wanted) {
                throw new \RuntimeException('Incomplete library restore.');
            }

            return ['restored' => $wanted, 'clashes' => []];
        });
    }
}
