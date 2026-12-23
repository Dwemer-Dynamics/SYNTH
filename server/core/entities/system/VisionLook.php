<?php

// One PipVision look as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\VisionLookDao;
use Synth\Core\Entities\Base\AbstractVisionLook;

/** One row of core_vision_look: the look of a place (every playthrough) or of an NPC (one playthrough). */
final class VisionLook extends AbstractVisionLook
{
    use CopiesMappedEntity;

    public const KINDS = ['npc', 'location'];

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractVisionLook $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** One look as a row, or null. @return array<string, mixed>|null */
    public static function row(int $id): ?array
    {
        return VisionLookDao::current()->row($id);
    }

    /** Every look, places first, at most $limit. @return list<array<string, mixed>> */
    public static function all(int $limit): array
    {
        return VisionLookDao::current()->listAll($limit);
    }

    /** Whether a place already has a look: authored text, a lock, or a description within $maxAgeHours (0: ever). */
    public static function placeKnown(string $placeKey, int $maxAgeHours): bool
    {
        return VisionLookDao::current()->placeKnown($placeKey, $maxAgeHours);
    }

    /** The keys of places that already have a look, most recently changed first. @return list<string> */
    public static function knownPlaceKeys(int $limit, int $maxBytes, int $maxAgeHours): array
    {
        return VisionLookDao::current()->knownPlaceKeys($limit, $maxBytes, $maxAgeHours);
    }

    /** Whether an NPC already has a look in this playthrough, by the same rule as placeKnown(). */
    public static function npcKnown(string $npcKey, string $playthroughId, int $maxAgeHours): bool
    {
        return VisionLookDao::current()->npcKnown($npcKey, $playthroughId, $maxAgeHours);
    }

    /** The playthrough|plugin|form id keys of NPCs that already have a look. @return list<string> */
    public static function knownNpcKeys(int $limit, int $maxBytes, int $maxAgeHours): array
    {
        return VisionLookDao::current()->knownNpcKeys($limit, $maxBytes, $maxAgeHours);
    }

    /** Stores a capture's description of a subject unless its look is locked; false when locked. */
    public static function describe(string $kind, string $key, string $playthroughId, string $name, string $description, string $worn, ?int $captureId): bool
    {
        return VisionLookDao::current()->describe($kind, $key, $playthroughId, $name, $description, $worn, $captureId);
    }

    /** Makes $text the subject's authored, locked look. */
    public static function keepAuthored(string $kind, string $key, string $playthroughId, string $name, string $text, ?int $captureId): void
    {
        VisionLookDao::current()->keepAuthored($kind, $key, $playthroughId, $name, $text, $captureId);
    }

    /** Writes the authored text and lock while the look is unchanged since $expected; false when missing or changed. */
    public static function edit(int $id, ?string $authored, bool $locked, string $expected): bool
    {
        return VisionLookDao::current()->edit($id, $authored, $locked, $expected);
    }

    /** Forgets the described text of an unlocked look; false when nothing changed. */
    public static function forget(int $id): bool
    {
        return VisionLookDao::current()->forget($id);
    }

    /** Deletes one look; false when it does not exist. */
    public static function delete(int $id): bool
    {
        return VisionLookDao::current()->delete($id);
    }

    /** The place's look and the NPC's look in a playthrough, for a prompt. @return list<array<string, mixed>> */
    public static function forPrompt(string $placeKey, ?string $npcKey, string $playthroughId): array
    {
        return VisionLookDao::current()->forPrompt($placeKey, $npcKey, $playthroughId);
    }
}
