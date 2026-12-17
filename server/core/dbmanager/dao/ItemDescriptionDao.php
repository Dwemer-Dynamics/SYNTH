<?php

// Reads core_item_description and authored overrides. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractItemDescription;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;

/** Finds rows of core_item_description. */
class ItemDescriptionDao
{
    use UsesEntityManager;

    // Names cannot establish the owner and local ID required for generated text.
    private const NAME_CATALOGUE = <<<'SQL'
        WITH authored AS (
            SELECT plugin, baseid, name, description FROM public.core_item_description_custom
            WHERE origin IN ('manual', 'import')
        ), names AS (
            SELECT * FROM authored
            UNION ALL
            SELECT i.plugin, i.baseid, i.name, i.description FROM public.core_item_description i
            WHERE NOT EXISTS (SELECT 1 FROM authored c WHERE c.plugin = i.plugin AND c.baseid = i.baseid)
        )
        SQL;

    /** One row by its primary key, or null. */
    public function find(string $plugin, string $baseid): ?AbstractItemDescription
    {
        return $this->fresh()->find(AbstractItemDescription::class, ['plugin' => $plugin, 'baseid' => $baseid]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractItemDescription> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractItemDescription::class)->findBy([], ['plugin' => 'ASC', 'baseid' => 'ASC'], max(1, $limit)));
    }

    /** The description of the combined (base and custom) item whose name equals this one, ignoring case, or null. */
    public function combinedDescriptionByName(string $name): ?string
    {
        try {
            $row = $this->connection()->fetchAssociative(
                self::NAME_CATALOGUE . ' SELECT description FROM names WHERE LOWER(name) = LOWER(:name) LIMIT 1',
                ['name' => $name]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return null;
        }

        return $row === false || $row['description'] === null ? null : (string) $row['description'];
    }

    /**
     * Plugin, base id, name and description of one item; null when absent or unreadable, so the prompt lookup can fall back
     * to the other catalogue as the legacy fetchOne() read did. @return array<string, mixed>|null
     */
    public function recordByKey(string $plugin, string $baseid): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative('SELECT plugin, baseid, name, description FROM public.core_item_description WHERE plugin = ? AND baseid = ? LIMIT 1', [$plugin, $baseid]);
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
        $value = $this->connection()->fetchOne("SELECT description FROM public.core_item_description WHERE plugin = ? AND baseid = ? AND description <> '' LIMIT 1", [$plugin, $baseid]);

        return is_string($value) ? $value : null;
    }

    /**
     * The two best name matches in the combined catalogue (exact case-insensitive match first, then trigram similarity) as
     * plugin, baseid, name, score and exact_match.
     *
     * @return list<array<string, mixed>>
     */
    public function similarByName(string $name): array
    {
        return $this->connection()->fetchAllAssociative(
            self::NAME_CATALOGUE . " SELECT plugin, baseid, name,
                CASE WHEN lower(COALESCE(name, '')) = lower(?) THEN 1.0 ELSE similarity(COALESCE(name, ''), ?) END AS score,
                CASE WHEN lower(COALESCE(name, '')) = lower(?) THEN 1 ELSE 0 END AS exact_match
             FROM names WHERE COALESCE(name, '') <> '' ORDER BY exact_match DESC, score DESC, name ASC LIMIT 2",
            [$name, $name, $name]
        );
    }

    /** Inserts a standard item description unless one exists for the plugin and base id. False when the statement fails. */
    public function insertIfMissing(string $plugin, string $baseid, string $name, string $description): bool
    {
        try {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_item_description(plugin,baseid,name,description) VALUES (?,?,?,?) ON CONFLICT(plugin,baseid) DO NOTHING',
                [$plugin, $baseid, $name, $description]
            );

            return true;
        } catch (DbalException|DriverException $error) {
            return false;
        }
    }
}
