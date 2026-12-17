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
     * @return list<array{plugin:string,baseid:string,description:?string,origin:string}>
     */
    public function catalogueRows(array $ids): array
    {
        if (!$ids || count($ids) > 3) {
            throw new \InvalidArgumentException('Expected one to three item keys.');
        }
        $filter = ' WHERE upper(baseid) IN ('.implode(', ', array_fill(0, count($ids), '?')).')';

        return $this->connection()->fetchAllAssociative(
            'SELECT plugin, baseid, description, origin FROM public.core_item_description_custom'.$filter
            ." UNION ALL SELECT plugin, baseid, description, 'stock' AS origin FROM public.core_item_description".$filter,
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

    /** Reset only entries owned by authors. */
    public function deleteAuthored(): void
    {
        $this->connection()->executeStatement("DELETE FROM public.core_item_description_custom WHERE origin IN ('manual', 'import')");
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
            $row = $this->connection()->fetchAssociative('SELECT plugin, baseid, name, description, origin FROM public.core_item_description_custom WHERE plugin = ? AND baseid = ? LIMIT 1', [$plugin, $baseid]);
        } catch (DbalException|DriverException $error) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /**
     * The non-empty description of one item, or null when absent. Read errors propagate so the captured-equipment caller
     * can stop at the first unreadable catalogue, as the legacy execQuery() === false check did.
     */
    public function descriptionByKey(string $plugin, string $baseid): ?string
    {
        $value = $this->connection()->fetchOne("SELECT c.description FROM public.core_item_description_custom c
            WHERE c.plugin = ? AND c.baseid = ? AND c.description <> ''
              AND (c.origin IN ('manual', 'import') OR (
                  c.baseid <> '00000000' AND c.description ~ '[^[:space:]]' AND NOT EXISTS (
                      SELECT 1 FROM public.core_item_description i
                      WHERE i.plugin = c.plugin AND i.baseid = c.baseid AND i.description ~ '[^[:space:]]'
                  )
              ))", [$plugin, $baseid]);

        return is_string($value) ? $value : null;
    }
}
