<?php

// Keep Player gallery choices separate from NPC looks and Player form edits, while supporting automatic Afterglow
// player portraits, pinning any gallery upload/tool/capture, saving copies, queuing refreshes, and describing appearance.
declare(strict_types=1);

namespace Synth\Managers\VisualContext;

use InvalidArgumentException;
use Synth\Core\Entities\System\VisualContext;
use Synth\Managers\ImageGallery\ImageGallery;

final class PlayerPortrait
{
    /** Only an explicit null clears a pin. Keep bigint capture IDs as decimal strings. */
    public static function validSelection(mixed $body): bool
    {
        if (!is_array($body) || count($body) !== 2 || !array_key_exists('selected', $body)
            || !is_string($body['revision'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $body['revision'])
            || ($body['selected'] !== null && (!is_string($body['selected'])
                || !preg_match('/\A[1-9][0-9]{0,18}\z/', $body['selected'])))) {
            return false;
        }

        return true;
    }

    /** A read has no selection. A write must carry the revision of the gallery the player saw. */
    public static function gallery(?array $selection): ?array
    {
        if ($selection === null) {
            return VisualContext::playerPortrait();
        }
        $result = VisualContext::playerPortrait($selection['revision'], $selection['selected']);
        if (is_array($result) && is_string($result['playthrough'] ?? null)) {
            PlayerPortraitMeta::save($result['playthrough'], ['pinned_file' => null]);
        }

        return $result;
    }

    /**
     * Full enriched player portrait state for the Player page and PipVision gallery, supporting both the loaded
     * playthrough (when $playthroughId is null) and any saved playthrough.
     *
     * @return array<string, mixed>|null
     */
    public static function fullState(string $root, ?string $playthroughId = null): ?array
    {
        $base = VisualContext::playerPortrait();
        $activePlaythrough = is_array($base) ? (string) ($base['playthrough'] ?? '') : '';
        $target = $playthroughId !== null && $playthroughId !== '' ? $playthroughId : $activePlaythrough;
        if ($target === '' || !PlayerPortraitMeta::validId($target)) {
            return null;
        }

        $isActive = $activePlaythrough !== '' && $target === $activePlaythrough;
        $meta = PlayerPortraitMeta::get($target);
        $pins = VisualContext::allPlayerPortraitPins();
        $pinRow = $pins[$target] ?? ['capture_row' => null, 'media_id' => null];
        $selectedCapture = $isActive ? ($base['selected'] ?? $pinRow['capture_row']) : $pinRow['capture_row'];
        $pinnedMedia = $pinRow['media_id'];
        $pinnedFile = $meta['pinned_file'];
        $autoMedia = $meta['auto_media_id'];

        $effectiveUrl = PlayerPortraitMeta::resolveUrl($root, $pinnedFile, $pinnedMedia, $autoMedia);
        $autoUrl = ($autoMedia !== null) ? 'media.php/' . $autoMedia : null;
        $pinned = ($pinnedFile !== null && $effectiveUrl === 'data/pictures/gallery/' . $pinnedFile)
            || ($selectedCapture !== null && $pinnedMedia !== null);

        $files = array_values(array_filter(
            (new ImageGallery($root))->items(200),
            static fn (array $item): bool => ($item['type'] ?? '') !== 'mp4'
        ));

        return [
            'playthrough' => $target,
            'active' => $isActive,
            'scope' => $isActive ? ($base['scope'] ?? null) : null,
            'revision' => $isActive ? ($base['revision'] ?? null) : null,
            'selected' => $selectedCapture,
            'selected_file' => $pinnedFile,
            'pinned' => $pinned,
            'auto_capture_row' => $meta['auto_capture_row'],
            'auto_url' => $autoUrl,
            'effective_url' => $effectiveUrl,
            'refresh_requested' => $meta['refresh_requested'],
            'items' => $isActive ? ($base['items'] ?? []) : [],
            'files' => $files,
        ];
    }

    /**
     * Handles POST /api/v1/player/portrait actions: choose, automatic, refresh, copy, describe.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function applyAction(string $root, array $body): array
    {
        $action = is_string($body['action'] ?? null) ? $body['action'] : '';
        $requestedPt = is_string($body['playthrough_id'] ?? null) ? trim($body['playthrough_id']) : '';
        $active = VisualContext::playerPortrait();
        $activePt = is_array($active) ? (string) ($active['playthrough'] ?? '') : '';
        $pt = $requestedPt !== '' ? $requestedPt : $activePt;
        if ($pt === '' || !PlayerPortraitMeta::validId($pt)) {
            throw new InvalidArgumentException('No active playthrough is available.');
        }

        if ($action === 'choose') {
            $captureId = isset($body['capture_id']) ? trim((string) $body['capture_id']) : '';
            $filePath = isset($body['file_path']) ? trim((string) $body['file_path']) : '';
            if (($captureId === '') === ($filePath === '')) {
                throw new InvalidArgumentException('Send either capture_id or file_path.');
            }
            if ($captureId !== '') {
                if (preg_match('/\A[1-9][0-9]{0,18}\z/', $captureId) !== 1) {
                    throw new InvalidArgumentException('Invalid capture_id.');
                }
                VisualContext::setPlayerPortraitPin($pt, $captureId);
                PlayerPortraitMeta::save($pt, ['pinned_file' => null]);
            } else {
                $gallery = new ImageGallery($root);
                $gallery->resolve($filePath, ['jpg', 'jpeg', 'png', 'webp', 'gif']);
                VisualContext::setPlayerPortraitPin($pt, null);
                PlayerPortraitMeta::save($pt, ['pinned_file' => ltrim(str_replace('\\', '/', $filePath), '/')]);
            }

            return ['portrait' => self::fullState($root, $pt)];
        }

        if ($action === 'automatic') {
            VisualContext::setPlayerPortraitPin($pt, null);
            PlayerPortraitMeta::save($pt, ['pinned_file' => null]);

            return ['portrait' => self::fullState($root, $pt)];
        }

        if ($action === 'refresh') {
            if ($activePt === '' || $pt !== $activePt) {
                throw new InvalidArgumentException('Refresh portrait requires the active playthrough.');
            }
            PlayerPortraitMeta::requestRefresh($pt);
            self::publishRefreshWake($pt);

            return ['portrait' => self::fullState($root, $pt)];
        }

        if ($action === 'copy') {
            $gallery = new ImageGallery($root);
            $storage = new GalleryStorage($root);
            if ($storage->full()) {
                throw new \DomainException('gallery_full');
            }
            $captureId = isset($body['capture_id']) ? trim((string) $body['capture_id']) : '';
            if ($captureId !== '') {
                if (preg_match('/\A[1-9][0-9]{0,18}\z/', $captureId) !== 1) {
                    throw new InvalidArgumentException('Invalid capture_id.');
                }
                $path = (new PipVisionGallery($root))->copyToGallery((int) $captureId, 'uploads/player_');

                return ['path' => $path, 'portrait' => self::fullState($root, $pt)];
            }
            $state = self::fullState($root, $pt);
            $file = self::resolveCurrentPortraitFile($root, $state);
            $bytes = (string) @file_get_contents($file);
            if ($bytes === '') {
                throw new InvalidArgumentException('No portrait picture is available to copy.');
            }
            $path = $gallery->store($bytes, 'uploads/player_');

            return ['path' => $path, 'portrait' => self::fullState($root, $pt)];
        }

        if ($action === 'describe') {
            $state = self::fullState($root, $pt);
            $file = self::resolveCurrentPortraitFile($root, $state);
            require_once $root . '/drivers/itt/Native/itt_service.php';
            $result = VisionLooks::describe($file, [
                'instruction' => 'Describe this player character\'s physical appearance concisely in 2 to 4 plain sentences: '
                    . 'build, face, hair, eyes, distinguishing marks, and visible outfit or armor. '
                    . 'Write neutrally in the third person, with no preamble, no markdown, and no game HUD commentary.',
            ]);
            $description = trim((string) ($result['description'] ?? ''));
            if ($description === '') {
                throw new \RuntimeException('The vision connector returned an empty description.');
            }

            return ['description' => $description];
        }

        throw new InvalidArgumentException('Unknown player portrait action.');
    }

    /** @return array<string, string> */
    public static function thumbnails(string $root): array
    {
        return PlayerPortraitMeta::thumbnails($root);
    }

    /** @param array<string, mixed>|null $state */
    private static function resolveCurrentPortraitFile(string $root, ?array $state): string
    {
        $url = is_array($state) ? (string) ($state['effective_url'] ?? '') : '';
        if ($url === '') {
            throw new InvalidArgumentException('This character does not have a portrait yet.');
        }
        if (str_starts_with($url, 'data/pictures/gallery/')) {
            return (new ImageGallery($root))->resolve(substr($url, strlen('data/pictures/gallery/')), ['jpg', 'jpeg', 'png', 'webp', 'gif']);
        }
        if (str_starts_with($url, 'media.php/')) {
            require_once $root . '/drivers/tts/Native/media_store.php';
            $media = synth_media_resolve($root, substr($url, strlen('media.php/')), ['image/jpeg', 'image/png', 'image/webp']);

            return $media['path'];
        }
        throw new InvalidArgumentException('This character does not have a readable portrait file.');
    }

    /** Best-effort wake hint so a connected game session notices a queued player portrait refresh immediately. */
    private static function publishRefreshWake(string $playthroughId): void
    {
        try {
            if (class_exists(\Synth\Managers\Notification\NotifyPublisher::class)) {
                \Synth\Managers\Notification\NotifyPublisher::publish('player.portrait.refresh', ['playthrough_id' => $playthroughId]);
            }
        } catch (\Throwable) {
            // Optional wake channel; client also checks status on init/poll.
        }
    }
}
