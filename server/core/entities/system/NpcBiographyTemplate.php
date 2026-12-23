<?php

// One row of core_npc_biography_template as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcBiographyTemplateDao;
use Synth\Core\Entities\Base\AbstractNpcBiographyTemplate;

/** One row of core_npc_biography_template. */
final class NpcBiographyTemplate extends AbstractNpcBiographyTemplate
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractNpcBiographyTemplate $mapped): self
    {
        return self::copyOf($mapped);
    }

    // Read only the access column from the same combined view used by registration.
    public static function knowledgeTags(?object $db, string $name): string
    {
        $row = NpcBiographyTemplateDao::current($db)->worldknowledgeTagsByName($name);

        return (string) ($row['worldknowledge_tags'] ?? '');
    }

    /** The stock or custom template whose name matches without case, as a column row, or null. @return array<string, mixed>|null */
    public static function combinedByName(string $npcName): ?array
    {
        return NpcBiographyTemplateDao::current()->combinedByNameIgnoreCase($npcName);
    }
}
