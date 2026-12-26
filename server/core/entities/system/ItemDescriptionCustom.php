<?php

// One row of core_item_description_custom as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ItemDescriptionCustomDao;
use Synth\Core\Entities\Base\AbstractItemDescriptionCustom;

/** One row of core_item_description_custom. */
final class ItemDescriptionCustom extends AbstractItemDescriptionCustom
{
    use CopiesMappedEntity;

    /** @param list<string> $ids
     * @return list<array{plugin:string,baseid:string,name:?string,description:?string,origin:string}>
     */
    public static function catalogueRows(?object $db, array $ids): array
    {
        return ItemDescriptionCustomDao::current($db)->catalogueRows($ids);
    }

    /** @param list<string> $ids
     * @return list<array{plugin:string,baseid:string,name:?string,description:?string,origin:string}>
     */
    public static function catalogueRowsBatch(?object $db, array $ids): array
    {
        return ItemDescriptionCustomDao::current($db)->catalogueRowsBatch($ids);
    }

    /** @param list<string> $ids upper-case IDs @return list<string> the ones with a custom or stock row */
    public static function describedIds(?object $db, array $ids): array
    {
        return ItemDescriptionCustomDao::current($db)->describedIds($ids);
    }

    /** Internal transaction boundary for ItemGameTextWriter. */
    public static function insertGameText(
        string $plugin,
        string $baseid,
        string $name,
        string $text,
        \Closure $eligible,
        \Closure $stillCurrent,
    ): bool {
        return ItemDescriptionCustomDao::current()->insertGameText($plugin, $baseid, $name, $text, $eligible, $stillCurrent);
    }

    /** Stores an automatic description only where the item has no row and no stock text. */
    public static function insertAuto(string $plugin, string $baseid, string $name, string $text): bool
    {
        return ItemDescriptionCustomDao::current()->insertAuto($plugin, $baseid, $name, $text);
    }

    /** Deletes one automatic description. */
    public static function deleteAuto(?object $db, string $plugin, string $baseid): bool
    {
        return ItemDescriptionCustomDao::current($db)->deleteAuto($plugin, $baseid);
    }

    /** @return list<array<string, mixed>> */
    public static function exportAuthored(?object $db): array
    {
        return ItemDescriptionCustomDao::current($db)->exportRows();
    }

    public static function importRow(?object $db, string $plugin, string $baseid, string $name, string $description): void
    {
        ItemDescriptionCustomDao::current($db)->importRow($plugin, $baseid, $name, $description);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractItemDescriptionCustom $mapped): self
    {
        return self::copyOf($mapped);
    }
}
