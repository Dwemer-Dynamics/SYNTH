<?php

// One row of core_worldknowledge_article as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\Entities\Base\AbstractWorldknowledgeArticle;

/** One row of core_worldknowledge_article. */
final class WorldknowledgeArticle extends AbstractWorldknowledgeArticle
{
    use CopiesMappedEntity;

    // One bounded window and a lookahead row in stable primary key order.
    public static function mapCandidates(int $after = 0): array
    {
        return WorldknowledgeArticleDao::current()->mapCandidates($after);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractWorldknowledgeArticle $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Rebuilds the text search vector of the custom article with this canonical topic, as the World Knowledge page does after a save. */
    public static function refreshCustomVector(string $canonicalTopic): void
    {
        WorldknowledgeArticleDao::current()->refreshCustomVector($canonicalTopic);
    }
}
