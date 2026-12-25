<?php

// One row of core_visual_context as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\VisualContextDao;
use Synth\Core\Entities\Base\AbstractVisualContext;

/** One row of core_visual_context. */
final class VisualContext extends AbstractVisualContext
{
    use CopiesMappedEntity;

    /** Bind a checked image upload to the next isolated capture from this runtime. */
    public static function reservePortrait(string $session, int $generation, string $capture, string $media): bool
    {
        return VisualContextDao::current()->reservePortrait($session, $generation, $capture, $media);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractVisualContext $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Bind the Player summary without loading images or reading the pin. */
    public static function playerPortraitScope(?string $displayedName = null): ?string {
        return VisualContextDao::current()->playerPortraitScope($displayedName);
    }

    /** The Player page never edits the underlying gallery record. */
    public static function playerPortrait(?string $expected = null, ?string $choice = null): ?array {
        return VisualContextDao::current()->playerPortrait($expected, $choice);
    }

    /** @return array<string, array{capture_row: ?string, media_id: ?string}> */
    public static function allPlayerPortraitPins(): array
    {
        return VisualContextDao::current()->allPlayerPortraitPins();
    }

    /** Updates core_player_portrait for one playthrough (null clears the capture pin). */
    public static function setPlayerPortraitPin(string $playthroughId, ?string $captureRow): void
    {
        VisualContextDao::current()->setPlayerPortraitPin($playthroughId, $captureRow);
    }

    /** Gallery rows, locked first, newest first. @return list<array<string, mixed>> */
    public static function galleryRows(int $limit): array
    {
        return VisualContextDao::current()->listRecent($limit);
    }

    /** Background place and NPC captures described in this game session, or in the last real hour when $sessionId is null. */
    public static function countBackgroundDescriptions(?string $sessionId): int
    {
        return VisualContextDao::current()->countBackgroundDescriptions($sessionId);
    }

    /** NPC view pictures described in the last real hour. */
    public static function countViewDescriptions(): int
    {
        return VisualContextDao::current()->countViewDescriptions();
    }

    /** Disk space of every picture a capture refers to, each counted once. */
    public static function pictureBytes(): int
    {
        return VisualContextDao::current()->pictureBytes();
    }

    /** Detaches a capture from its picture, unless it is the chosen player portrait; true when it was detached. */
    public static function clearMedia(int $id): bool
    {
        return VisualContextDao::current()->clearMedia($id);
    }

    /** Whether a row with this id exists. */
    public static function exists(int $id): bool
    {
        return VisualContextDao::current()->find($id) !== null;
    }

    /** One row keyed by column name, or null (the gallery's capture actions). @return array<string, mixed>|null */
    public static function row(int $id): ?array
    {
        return VisualContextDao::current()->find($id)?->toArray();
    }

    /** The metadata JSON text of one row, or null. */
    public static function metadataJson(int $id): ?string
    {
        return VisualContextDao::current()->metadataJson($id);
    }

    /** The stored image path of one row, or null. */
    public static function imagePath(int $id): ?string
    {
        return VisualContextDao::current()->imagePath($id);
    }

    /** Applies a gallery edit (null leaves a value alone); false when nothing was set or it failed. */
    public static function editGallery(int $id, ?string $description, ?bool $locked, ?bool $active): bool
    {
        return VisualContextDao::current()->edit($id, $description, $locked, $active);
    }

    /** Deletes one row; false when the statement failed. */
    public static function deleteRow(int $id): bool
    {
        return VisualContextDao::current()->delete($id);
    }
}
