<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Bootstrap;
use Synth\Managers\MessageHandler\MediaObjects;

/** Reads only the bound NPC's existing selections, in dashboard fallback order. */
final class ChatPortrait
{
    private const MAX_BYTES = 4194304;

    public static function thumbnail(?string $picture, ?string $media): ?string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return null;
        }
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + self::MAX_BYTES + 8388608 > $limit) {
            return null;
        }
        $root = dirname(__DIR__, 2);
        if ($picture !== null && strlen($picture) <= 263
            && preg_match('~^profile/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp|gif)$~D', $picture)) {
            preg_match('~^profile/npc_[0-9]+_([a-f0-9]{64})\.~D', $picture, $match);
            $jpeg = self::render($root.'/data/pictures/'.$picture, $match[1] ?? null);
            if ($jpeg !== null) {
                return $jpeg;
            }
        }
        if ($media === null || !preg_match('~^media/[a-f0-9]{64}$~D', $media)) {
            return null;
        }

        require_once $root.'/drivers/tts/Native/media_store.php';
        try {
            [$path] = synth_media_storage($root, $media);
            // Bound both files before the store hashes the object and reads its sidecar.
            if ($path !== $root.'/soundcache/'.$media || !self::regularFile($path, self::MAX_BYTES)
                || !self::regularFile($path.'.json', 4096)) {
                return null;
            }
            $ready = MediaObjects::ready($root, Bootstrap::db(), $media);

            return self::render($path, $ready['sha256'], $ready['content_type']);
        } catch (\SynthMediaException) {
            return null;
        }
    }

    private static function regularFile(string $path, int $limit): bool
    {
        clearstatcache(true);
        $stat = @lstat($path);
        return $stat && ($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1
            && $stat['size'] > 0 && $stat['size'] <= $limit && realpath($path) === $path;
    }

    private static function render(string $path, ?string $digest, ?string $mime = null): ?string
    {
        if (!self::regularFile($path, self::MAX_BYTES)) {
            return null;
        }
        $file = @fopen($path, 'rb');
        if (!$file) {
            return null;
        }
        try {
            // Check the opened file against the canonical entry before reading any bytes.
            $opened = fstat($file);
            if (!$opened || !self::regularFile($path, self::MAX_BYTES) || $opened !== @lstat($path)) {
                return null;
            }
            $bytes = @stream_get_contents($file, self::MAX_BYTES + 1);
        } finally {
            fclose($file);
        }
        if (!$bytes || strlen($bytes) !== $opened['size']
            || ($digest !== null && !hash_equals($digest, hash('sha256', $bytes)))) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)
            || ($mime !== null && $mime !== $info['mime'])) {
            return null;
        }
        [$width, $height] = $info;
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($width < 1 || $height < 1 || $width > 4096 || $height > 4096 || $width * $height > 8000000
            || ($limit > 0 && memory_get_usage(true) + $width * $height * 8 + 8388608 > $limit)) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        unset($bytes);
        if (!$source || imagesx($source) !== $width || imagesy($source) !== $height) {
            return null;
        }
        $scale = min(1, 128 / $width, 192 / $height);
        $w = max(1, (int) floor($width * $scale));
        $h = max(1, (int) floor($height * $scale));
        $thumb = imagecreatetruecolor($w, $h);
        if (!$thumb || !imagecopyresampled($thumb, $source, 0, 0, 0, 0, $w, $h, $width, $height)) {
            return null;
        }
        unset($source);
        ob_start();
        try {
            $jpeg = @imagejpeg($thumb, null, 82) ? ob_get_contents() : false;
            return $jpeg && strlen($jpeg) <= 24576 ? $jpeg : null;
        } finally {
            ob_end_clean();
        }
    }
}
