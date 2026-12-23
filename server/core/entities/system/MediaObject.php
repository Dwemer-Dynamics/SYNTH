<?php

// One row of core_media_object as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\MediaObjectDao;
use Synth\Core\Entities\Base\AbstractMediaObject;

/** One row of core_media_object. */
final class MediaObject extends AbstractMediaObject
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractMediaObject $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Deletes one image nothing refers to any more; true when the caller must remove its file. */
    public static function dropUnusedImage(string $mediaId): bool
    {
        return MediaObjectDao::current()->dropUnusedImage($mediaId);
    }
}
