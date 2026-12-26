<?php

// Reads and writes core_item_description_custom: reads by key, and the import, reset and export the description manager page uses.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractItemDescriptionCustom;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;

/** Finds rows of core_item_description_custom. */
final class ItemDescriptionCustomDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $plugin, string $baseid): ?AbstractItemDescriptionCustom
    {
        return $this->fresh()->find(AbstractItemDescriptionCustom::class, ['plugin' => $plugin, 'baseid' => $baseid]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractItemDescriptionCustom> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractItemDescriptionCustom::class)->findBy([], ['plugin' => 'ASC', 'baseid' => 'ASC'], max(1, $limit)));
    }

    /** Read both sources in one snapshot. A failed read must never look like an empty catalogue.
     * @param list<string> $ids
     * @return list<array{plugin:string,baseid:string,name:?string,description:?string,origin:string}>
     */
    public function catalogueRows(array $ids): array
    {
        if (!$ids || count($ids) > 3) {
            throw new \InvalidArgumentException('Expected one to three item keys.');
        }
        $filter = ' WHERE upper(baseid) IN ('.implode(', ', array_fill(0, count($ids), '?')).')';

        return $this->connection()->fetchAllAssociative(
            'SELECT plugin, baseid, name, description, origin FROM public.core_item_description_custom'.$filter
            ." UNION ALL SELECT plugin, baseid, name, description, 'stock' AS origin FROM public.core_item_description".$filter,
            array_merge($ids, $ids)
        );
    }

    /** Batch-read both sources in chunks of 256 upper-case item/mod IDs without truncating large sets.
     * @param list<string> $ids
     * @return list<array{plugin:string,baseid:string,name:?string,description:?string,origin:string}>
     */
    public function catalogueRowsBatch(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => strtoupper(trim((string) $id)),
            $ids
        ), static fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return [];
        }
        $allRows = [];
        foreach (array_chunk($ids, 256) as $chunk) {
            $filter = ' WHERE upper(baseid) IN ('.implode(', ', array_fill(0, count($chunk), '?')).')';
            $rows = $this->connection()->fetchAllAssociative(
                'SELECT plugin, baseid, name, description, origin FROM public.core_item_description_custom'.$filter
                ." UNION ALL SELECT plugin, baseid, name, description, 'stock' AS origin FROM public.core_item_description".$filter,
                array_merge($chunk, $chunk)
            );
            foreach ($rows as $row) {
                $allRows[] = $row;
            }
        }
        return $allRows;
    }

    /** Which of these upper-case IDs have a custom or stock row under any plugin, in one read.
     * @param list<string> $ids
     * @return list<string>
     */
    public function describedIds(array $ids): array
    {
        if (!$ids || count($ids) > 128) {
            throw new \InvalidArgumentException('Expected one to 128 item IDs.');
        }
        $filter = ' WHERE upper(baseid) IN ('.implode(', ', array_fill(0, count($ids), '?')).')';

        return $this->connection()->fetchFirstColumn(
            'SELECT upper(baseid) FROM public.core_item_description_custom'.$filter
            .' UNION SELECT upper(baseid) FROM public.core_item_description'.$filter,
            array_merge($ids, $ids)
        );
    }

    /**
     * Serialize absent keys and aliases even with ordinary, uncoordinated CSV and stock DML.
     * Both callbacks must be local, read-only and use this configured catalogue session.
     */
    public function insertGameText(
        string $plugin,
        string $baseid,
        string $name,
        string $text,
        \Closure $eligible,
        \Closure $stillCurrent,
    ): bool {
        $db = $this->connection();
        if ($db->isTransactionActive()) {
            throw new \LogicException('Item text requires its own transaction.');
        }

        return $this->inTransaction(static function () use ($db, $plugin, $baseid, $name, $text, $eligible, $stillCurrent): bool {
            $db->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->executeStatement("SET LOCAL lock_timeout = '2s'");
            // Separate statements ensure the eligibility snapshot follows any conflicting commit.
            $db->executeStatement('LOCK TABLE public.core_item_description IN SHARE MODE');
            $db->executeStatement('LOCK TABLE public.core_item_description_custom IN SHARE ROW EXCLUSIVE MODE');
            if ($eligible() !== true) {
                return false;
            }

            $changed = $db->executeStatement(
                'INSERT INTO public.core_item_description_custom AS target (plugin, baseid, name, description, origin) '
                ."VALUES (?, ?, ?, ?, 'game') ON CONFLICT (plugin, baseid) DO UPDATE "
                ."SET name = EXCLUDED.name, description = EXCLUDED.description, origin = 'game' "
                ."WHERE target.origin = 'picture' AND target.description = ''",
                [$plugin, $baseid, $name, $text]
            );
            if ($changed === 1 && $stillCurrent() !== true) {
                throw new \RuntimeException('Item observation expired before commit.');
            }

            return $changed === 1;
        });
    }

    /** Stores an automatic description only into a gap: no row of any origin for the key and no stock text. */
    public function insertAuto(string $plugin, string $baseid, string $name, string $text): bool
    {
        return $this->connection()->executeStatement(
            'INSERT INTO public.core_item_description_custom (plugin, baseid, name, description, origin) '
            ."SELECT ?, ?, ?, ?, 'auto' WHERE NOT EXISTS (SELECT 1 FROM public.core_item_description "
            ."WHERE plugin = ? AND baseid = ? AND description ~ '[^[:space:]]') "
            .'ON CONFLICT (plugin, baseid) DO NOTHING',
            [$plugin, $baseid, $name, $text, $plugin, $baseid]
        ) === 1;
    }

    /** Removes one automatic description; never an authored, game or picture row. */
    public function deleteAuto(string $plugin, string $baseid): bool
    {
        return $this->connection()->executeStatement(
            "DELETE FROM public.core_item_description_custom WHERE plugin = ? AND baseid = ? AND origin = 'auto'",
            [$plugin, $baseid]
        ) === 1;
    }

    /** An explicit CSV row owns its exact key, even when its text is blank. */
    public function importRow(string $plugin, string $baseid, string $name, string $description): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_item_description_custom (plugin, baseid, name, description, origin) '
            ."VALUES (?, ?, ?, ?, 'import') "
            .'ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, origin = EXCLUDED.origin',
            [$plugin, $baseid, $name, $description]
        );
    }

    /** Every authored description for the CSV export, ordered by plugin then baseid. @return list<array<string, mixed>> */
    public function exportRows(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT plugin, baseid, name, description FROM public.core_item_description_custom '
            ."WHERE origin IN ('manual', 'import') ORDER BY plugin ASC, baseid ASC");
    }

    /**
     * Plugin, base id, name and description of one item; null when absent or unreadable, so the prompt lookup can fall back
     * to the other catalogue as the legacy fetchOne() read did. @return array<string, mixed>|null
     */
    public function recordByKey(string $plugin, string $baseid): ?array
    {
        try {
            return $this->requireReadableRecord($plugin, $baseid);
        } catch (DbalException|DriverException $error) {
            return null;
        }
    }

    /** Captured equipment must stop on a read error rather than fall through to stock. */
    public function requireReadableRecord(string $plugin, string $baseid): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT plugin, baseid, name, description, origin FROM public.core_item_description_custom WHERE plugin = ? AND baseid = ? LIMIT 1', [$plugin, $baseid]);
        return $row === false ? null : $row;
    }
}
