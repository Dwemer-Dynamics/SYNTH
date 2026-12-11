<?php

declare(strict_types=1);

namespace Synth\Managers\MessageHandler;

// The media objects the game exchanges with the server (captured images, published speech): stored under the
// server's media folder by content hash and registered in the media registry. Used by media.php; the caller has
// already validated the id, content type, size and hash.
final class MediaObjects
{
    /**
     * Publishes uploaded bytes under their id and registers them. Returns the media reference and whether the
     * object was already stored (a replayed upload).
     *
     * @return array{0: array, 1: bool}
     */
    public static function publish(string $root, $db, string $id, string $bytes, string $contentType): array
    {
        [$target] = synth_media_storage($root, $id, true);
        $replayed = is_file($target);
        $published = synth_media_publish_bytes($root, $bytes, $contentType);
        synth_media_register($db, $published);

        return [$published, $replayed];
    }

    /** A stored object that the registry marks ready; throws SynthMediaException otherwise. */
    public static function ready(string $root, $db, string $id): array
    {
        $media = synth_media_resolve($root, $id);
        synth_media_require_ready($db, $media);

        return $media;
    }
}
