<?php

/**
 * Per-playthrough extended player portrait state (automatic Afterglow headshot, pinned gallery file, and live refresh
 * request), stored in ConfigManager scope 'meta' so no schema migration is required.
 */
declare(strict_types=1);

namespace Synth\Managers\VisualContext;

use Synth\Core\Entities\System\VisualContext;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ImageGallery\ImageGallery;

final class PlayerPortraitMeta
{
    public const SCOPE = 'meta';
    public const PREFIX = 'player_portrait.';

    /** @return array{auto_capture_row: ?string, auto_media_id: ?string, pinned_file: ?string, refresh_requested: bool, refresh_at: int} */
    public static function get(string $playthroughId): array
    {
        $empty = [
            'auto_capture_row' => null,
            'auto_media_id' => null,
            'pinned_file' => null,
            'refresh_requested' => false,
            'refresh_at' => 0,
        ];
        if (!self::validId($playthroughId)) {
            return $empty;
        }
        try {
            $raw = ConfigManager::shared()->get(self::SCOPE, self::PREFIX . $playthroughId);
        } catch (\Throwable) {
            return $empty;
        }
        if (!is_string($raw) || $raw === '') {
            return $empty;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $empty;
        }

        $autoRow = is_string($decoded['auto_capture_row'] ?? null) && preg_match('/\A[1-9][0-9]{0,18}\z/', $decoded['auto_capture_row']) === 1
            ? $decoded['auto_capture_row'] : null;
        $autoMedia = is_string($decoded['auto_media_id'] ?? null) && preg_match('#\Amedia/[a-f0-9]{64}\z#D', $decoded['auto_media_id']) === 1
            ? $decoded['auto_media_id'] : null;
        $pinnedFile = is_string($decoded['pinned_file'] ?? null) && self::validGalleryPath($decoded['pinned_file'])
            ? $decoded['pinned_file'] : null;

        return [
            'auto_capture_row' => $autoRow,
            'auto_media_id' => $autoMedia,
            'pinned_file' => $pinnedFile,
            'refresh_requested' => ($decoded['refresh_requested'] ?? false) === true,
            'refresh_at' => max(0, (int) ($decoded['refresh_at'] ?? 0)),
        ];
    }

    /** @param array{auto_capture_row?: ?string, auto_media_id?: ?string, pinned_file?: ?string, refresh_requested?: bool, refresh_at?: int} $state */
    public static function save(string $playthroughId, array $state): void
    {
        if (!self::validId($playthroughId)) {
            throw new \InvalidArgumentException('Invalid playthrough identifier.');
        }
        $merged = array_merge(self::get($playthroughId), $state);
        $payload = json_encode([
            'auto_capture_row' => $merged['auto_capture_row'],
            'auto_media_id' => $merged['auto_media_id'],
            'pinned_file' => $merged['pinned_file'],
            'refresh_requested' => (bool) $merged['refresh_requested'],
            'refresh_at' => (int) $merged['refresh_at'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        ConfigManager::shared()->set(self::SCOPE, self::PREFIX . $playthroughId, $payload);
    }

    /** Records a newly captured automatic Afterglow player portrait and clears any pending refresh flag. Returns the replaced capture row ID if any. */
    public static function recordAutomatic(string $playthroughId, int $captureRow, string $mediaId): ?int
    {
        $prev = self::get($playthroughId);
        $oldRow = $prev['auto_capture_row'] !== null ? (int) $prev['auto_capture_row'] : null;
        self::save($playthroughId, [
            'auto_capture_row' => (string) $captureRow,
            'auto_media_id' => $mediaId,
            'refresh_requested' => false,
            'refresh_at' => 0,
        ]);

        return ($oldRow !== null && $oldRow !== $captureRow) ? $oldRow : null;
    }

    /** Queues an automatic player portrait refresh for the active playthrough. */
    public static function requestRefresh(string $playthroughId): void
    {
        self::save($playthroughId, [
            'refresh_requested' => true,
            'refresh_at' => time(),
        ]);
    }

    /** True when the flat client should capture a fresh player portrait via Afterglow on resume or load. */
    public static function needsCapture(string $playthroughId): bool
    {
        if (!self::validId($playthroughId)) {
            return false;
        }
        $meta = self::get($playthroughId);
        if ($meta['refresh_requested']) {
            return true;
        }
        if ($meta['auto_media_id'] !== null) {
            return false;
        }

        return true;
    }

    /** Resolves the effective player portrait URL (relative to app root) for one playthrough. */
    public static function resolveUrl(string $root, ?string $pinnedFile, ?string $pinnedMediaId, ?string $autoMediaId): ?string
    {
        if (is_string($pinnedFile) && self::validGalleryPath($pinnedFile)) {
            try {
                (new ImageGallery($root))->resolve($pinnedFile, ['jpg', 'jpeg', 'png', 'webp', 'gif']);
                return 'data/pictures/gallery/' . $pinnedFile;
            } catch (\Throwable) {
                // Fall through if the gallery file was deleted.
            }
        }
        if (is_string($pinnedMediaId) && preg_match('#\Amedia/[a-f0-9]{64}\z#D', $pinnedMediaId) === 1) {
            return 'media.php/' . $pinnedMediaId;
        }
        if (is_string($autoMediaId) && preg_match('#\Amedia/[a-f0-9]{64}\z#D', $autoMediaId) === 1) {
            return 'media.php/' . $autoMediaId;
        }

        return null;
    }

    /**
     * Batch map of playthrough_id => relative portrait URL for Home hero, Home Saves dialog, and Manage Saves.
     *
     * @return array<string, string>
     */
    public static function thumbnails(string $root): array
    {
        $pins = VisualContext::allPlayerPortraitPins();
        $metaRows = [];
        try {
            $allMeta = ConfigManager::shared()->getByPrefix(self::SCOPE, self::PREFIX);
        } catch (\Throwable) {
            $allMeta = [];
        }
        foreach ($allMeta as $key => $raw) {
            $pt = substr($key, strlen(self::PREFIX));
            if (!self::validId($pt) || !is_string($raw)) {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $metaRows[$pt] = $decoded;
            }
        }

        $ids = array_unique(array_merge(array_keys($pins), array_keys($metaRows)));
        $out = [];
        foreach ($ids as $pt) {
            $meta = $metaRows[$pt] ?? [];
            $pinnedFile = is_string($meta['pinned_file'] ?? null) ? $meta['pinned_file'] : null;
            $pinnedMedia = $pins[$pt]['media_id'] ?? null;
            $autoMedia = is_string($meta['auto_media_id'] ?? null) ? $meta['auto_media_id'] : null;
            $url = self::resolveUrl($root, $pinnedFile, $pinnedMedia, $autoMedia);
            if ($url !== null) {
                $out[$pt] = $url;
            }
        }

        return $out;
    }

    public static function validId(string $playthroughId): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $playthroughId) === 1;
    }

    public static function validGalleryPath(string $path): bool
    {
        return $path !== '' && strlen($path) <= 512 && !str_contains($path, "\0")
            && !str_contains($path, '..')
            && preg_match('#\A[A-Za-z0-9_./-]+\.(?:jpe?g|png|webp|gif)\z#Di', $path) === 1;
    }
}
