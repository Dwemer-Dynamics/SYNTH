<?php

// An NPC's automatic first-biography attempts as pages and managers see them, copied out of the mapped row so changing it
// never touches the database, plus the reads and writes of a first biography (see NpcBiographyGenerationDao).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcBiographyGenerationDao;
use Synth\Core\Entities\Base\AbstractNpcBiographyGeneration;

/** One row of core_npc_biography_generation. */
final class NpcBiographyGeneration extends AbstractNpcBiographyGeneration
{
    use CopiesMappedEntity;

    /** The core_npc columns a first biography writes. */
    public const FIELDS = NpcBiographyGenerationDao::FIELDS;
    /** The core_npc columns an Item NPC profile autofill fills into blank slots. */
    public const OBJECT_FIELDS = NpcBiographyGenerationDao::OBJECT_FIELDS;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractNpcBiographyGeneration $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The attempt record of one NPC, or null when none was made. */
    public static function findByNpcId(int $npcId): ?self
    {
        $mapped = NpcBiographyGenerationDao::current()->find($npcId);

        return $mapped === null ? null : self::fromMapped($mapped);
    }

    /**
     * NPCs due for a first biography, lowest id first.
     *
     * @return list<array{npc_id: int, name: string, lines: int}>
     */
    public static function findAutofillCandidates(int $minLines, int $limit): array
    {
        return NpcBiographyGenerationDao::current()->autofillCandidates($minLines, $limit);
    }

    /**
     * Newly registered Item NPCs waiting for their automatic profile fill, lowest id first.
     *
     * @return list<array{npc_id: int, name: string, lines: int}>
     */
    public static function findPendingObjects(int $limit): array
    {
        return NpcBiographyGenerationDao::current()->pendingObjects($limit);
    }

    /** Stops scheduling an Item NPC whose profile request ended in a terminal refusal. */
    public static function retireObject(int $npcId): void
    {
        NpcBiographyGenerationDao::current()->retireObject($npcId);
    }

    /**
     * What a first biography is written from and whether one may be written now; null when the NPC does not exist.
     *
     * @return array{name: string, race: ?string, gender: ?string, locked: bool, has_actor: bool, has_biography: bool, has_template: bool}|null
     */
    public static function findSubject(int $npcId): ?array
    {
        return NpcBiographyGenerationDao::current()->subject($npcId);
    }

    /**
     * Stores the biography only into an unlocked NPC whose biography fields are all still empty. Call inside a transaction.
     *
     * @param array<string, string> $fields
     */
    public static function fillEmpty(int $npcId, array $fields): bool
    {
        return NpcBiographyGenerationDao::current()->fillEmpty($npcId, $fields);
    }

    /** Records a failed attempt (a fixed error code) and holds the NPC back before its next one. */
    public static function recordFailure(int $npcId, string $errorCode): void
    {
        NpcBiographyGenerationDao::current()->recordFailure($npcId, $errorCode);
    }

    /** How many attempts in a row failed. */
    public function failures(): int
    {
        return $this->failures;
    }

    /** The fixed code of the last failure, or null. */
    public function lastError(): ?string
    {
        return $this->lastError;
    }
}
