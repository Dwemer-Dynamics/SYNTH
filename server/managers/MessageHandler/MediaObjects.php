<?php

declare(strict_types=1);

namespace Synth\Managers\MessageHandler;

use Synth\Core\Entities\System\VisualContext;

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
    public static function publish(string $root, $db, string $id, string $bytes, string $contentType, array $headers = []): array
    {
        $session = $headers['HTTP_X_SYNTH_PORTRAIT_SESSION'] ?? null;
        $generation = $headers['HTTP_X_SYNTH_PORTRAIT_GENERATION'] ?? null;
        $capture = $headers['HTTP_X_SYNTH_PORTRAIT_CAPTURE'] ?? null;
        $portrait = $session !== null || $generation !== null || $capture !== null;
        if ($portrait) {
            $identifier = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';
            if (!is_string($session) || !preg_match($identifier, $session)
                || !is_string($capture) || !preg_match($identifier, $capture)
                || !is_string($generation) || !preg_match('/^[1-9][0-9]{0,18}$/D', $generation)
                || (string)(int)$generation !== $generation) {
                throw new \SynthMediaException(422, 'invalid_portrait_binding', 'Invalid portrait upload identifiers.');
            }
            $image = strlen($bytes) <= 2097152 && $contentType === 'image/jpeg' ? @getimagesizefromstring($bytes) : false;
            if (!$image || $image[0] !== 512 || $image[1] !== 768 || $image[2] !== IMAGETYPE_JPEG) {
                throw new \SynthMediaException(422, 'invalid_portrait_image', 'Expected a 512 by 768 JPEG up to 2 MiB.');
            }
        }
        [$target] = synth_media_storage($root, $id, true);
        $replayed = is_file($target);
        $published = synth_media_publish_bytes($root, $bytes, $contentType);
        synth_media_register($db, $published);
        // Even a duplicate PUT must supply the actual bytes and get its own runtime claim.
        if ($portrait && !VisualContext::reservePortrait($session, (int)$generation, $capture, $published['media_id'])) {
            throw new \SynthMediaException(409, 'portrait_upload_conflict', 'Portrait session or capture is no longer eligible.');
        }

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
