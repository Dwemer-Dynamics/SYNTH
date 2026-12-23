<?php

// Authored relationship configuration for one directed pair in one playthrough as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\RelationshipConfigDao;
use Synth\Core\Entities\Base\AbstractRelationshipConfig;

/** One row of core_relationship_config. */
final class RelationshipConfig extends AbstractRelationshipConfig
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractRelationshipConfig $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The playthrough id. */
    public function playthroughId(): string
    {
        return $this->playthroughId;
    }

    /** The source character id. */
    public function sourceCharacterId(): int
    {
        return $this->sourceCharacterId;
    }

    /** The target character id. */
    public function targetCharacterId(): int
    {
        return $this->targetCharacterId;
    }

    /** One directed pair's six fields, signals, revision and stored flag; the defaults at revision 0 when unset. */
    public static function pair(string $playthroughId, int $sourceCharacterId, int $targetCharacterId): array
    {
        return RelationshipConfigDao::current()->readPair($playthroughId, $sourceCharacterId, $targetCharacterId);
    }

    /**
     * The web editor's compare-and-set of the six fields (see RelationshipConfigDao::replace).
     *
     * @return array{outcome: string, changed: bool}
     */
    public static function replace(string $playthroughId, int $sourceCharacterId, int $targetCharacterId, array $fields,
        ?array $signals, int $expectedRevision): array
    {
        return RelationshipConfigDao::current()->replace($playthroughId, $sourceCharacterId, $targetCharacterId, $fields,
            $signals, $expectedRevision);
    }

    /** Names and player flags of these characters in the playthrough, by id. */
    public static function characters(string $playthroughId, array $ids): array
    {
        return RelationshipConfigDao::current()->characters($playthroughId, $ids);
    }

    /** The playthrough's non-player characters, ordered by name: [{id, name}]. */
    public static function nonPlayerCharacters(string $playthroughId, int $limit = 2000): array
    {
        return RelationshipConfigDao::current()->nonPlayerCharacters($playthroughId, $limit);
    }
}
