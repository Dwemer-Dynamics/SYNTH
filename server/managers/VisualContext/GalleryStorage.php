<?php

/**
 * What the PipVision gallery may keep on disk: PIPVISION_KEEP_PICTURES decides whether a new capture's picture stays
 * once it was described, and PIPVISION_GALLERY_MAX_MB (0 = no limit) is the disk space of captures and gallery files together.
 *
 * Neither ever refuses a capture or deletes a picture that was already kept. A picture that may not stay is released
 * after its capture was answered: the row, its description and the NPC portrait cut from it remain.
 */
declare(strict_types=1);

namespace Synth\Managers\VisualContext;

use Synth\Core\Entities\System\MediaObject;
use Synth\Core\Entities\System\VisualContext;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ImageGallery\ImageGallery;

final class GalleryStorage
{
    public const KEEP_SETTING = 'PIPVISION_KEEP_PICTURES';
    public const LIMIT_SETTING = 'PIPVISION_GALLERY_MAX_MB';

    public function __construct(private readonly string $root)
    {
    }

    /** What the gallery page shows. @return array{used_bytes: int, limit_bytes: int, keep: bool} */
    public function usage(): array
    {
        return ['used_bytes' => $this->usedBytes(), 'limit_bytes' => self::limitBytes(),
            'keep' => ConfigManager::shared()->effective(self::KEEP_SETTING) !== false];
    }

    /** Whether the gallery has reached its size limit, so uploads and tool results are refused. */
    public function full(): bool
    {
        $limit = self::limitBytes();

        return $limit > 0 && $this->usedBytes() >= $limit;
    }

    /** Releases a finished capture's picture when saving is off or it does not fit. Never throws. */
    public function settle(int $captureRow, string $mediaId): void
    {
        try {
            $limit = self::limitBytes();
            // The new picture is already counted in usedBytes().
            if (ConfigManager::shared()->effective(self::KEEP_SETTING) !== false && ($limit === 0 || $this->usedBytes() <= $limit)) {
                return;
            }
            if (VisualContext::clearMedia($captureRow)) {
                $this->drop($mediaId);
            }
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'pipvision', 'capture picture not released: ' . get_class($error));
        }
    }

    /** Deletes a stored picture that no capture, pending portrait or NPC refers to any more. */
    public function drop(string $mediaId): void
    {
        require_once $this->root . '/drivers/tts/Native/media_store.php';
        if (!MediaObject::dropUnusedImage($mediaId)) {
            return;
        }
        $path = synth_media_resolve($this->root, $mediaId, ['image/jpeg', 'image/png', 'image/webp'])['path'];
        @unlink($path);
        @unlink($path . '.json');
    }

    private function usedBytes(): int
    {
        return VisualContext::pictureBytes() + array_sum(array_column((new ImageGallery($this->root))->items(PHP_INT_MAX), 'size'));
    }

    private static function limitBytes(): int
    {
        return max(0, (int) ConfigManager::shared()->effective(self::LIMIT_SETTING)) * 1048576;
    }
}
