<?php

/**
 * The image gallery (data/pictures/gallery, R13d; formerly ui/image_gallery.php and ui/cmd/gallery_delete.php): the list,
 * uploads and deletes. Every path is relative to the gallery and confined to it with realpath; uploads must be JPEG or PNG
 * by name and by content, at most MAX_UPLOAD bytes.
 */
declare(strict_types=1);

namespace Synth\Managers\ImageGallery;

use InvalidArgumentException;
use RuntimeException;

final class ImageGallery
{
    /** File types the gallery lists. */
    public const SHOWN = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4'];
    /** Extensions an upload may have, with the image type its content must be. */
    public const UPLOAD_TYPES = ['jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG];
    public const MAX_UPLOAD = 20 * 1024 * 1024;

    public function __construct(private readonly string $root)
    {
    }

    /** The gallery folder, created when missing. */
    public function folder(): string
    {
        $folder = $this->root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'pictures' . DIRECTORY_SEPARATOR . 'gallery';
        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new RuntimeException('gallery_folder');
        }
        $real = realpath($folder);
        if ($real === false) {
            throw new RuntimeException('gallery_folder');
        }

        return $real;
    }

    /**
     * Every listed file, newest first, at most $limit.
     * @return list<array{path: string, name: string, type: string, size: int, modified: int}>
     */
    public function items(int $limit = 2000): array
    {
        $folder = $this->folder();
        $items = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $type = strtolower($file->getExtension());
            if ($file->isFile() && in_array($type, self::SHOWN, true)) {
                $items[] = ['path' => str_replace('\\', '/', substr($file->getPathname(), strlen($folder) + 1)), 'name' => $file->getFilename(),
                    'type' => $type, 'size' => (int) $file->getSize(), 'modified' => (int) $file->getMTime()];
                if (count($items) >= 10000) {
                    break;
                }
            }
        }
        usort($items, static fn (array $a, array $b): int => $b['modified'] <=> $a['modified']);

        return array_slice($items, 0, $limit);
    }

    /**
     * The absolute file of a gallery path with one of $types, confined to the gallery.
     * @param list<string> $types
     * @throws InvalidArgumentException when it is not such a file
     */
    public function resolve(string $path, array $types): string
    {
        $folder = $this->folder();
        $relative = ltrim(str_replace('\\', '/', $path), '/');
        $file = $relative === '' || strlen($relative) > 512 || str_contains($relative, "\0") ? false
            : realpath($folder . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if ($file === false || !str_starts_with($file, $folder . DIRECTORY_SEPARATOR) || !is_file($file)
            || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), $types, true)) {
            throw new InvalidArgumentException('Choose a file from the image gallery.');
        }

        return $file;
    }

    /**
     * Saves one uploaded file ($_FILES entry) under uploads/ and answers its gallery path.
     * @param array<string, mixed> $file
     * @throws InvalidArgumentException when it is missing, too large, not JPEG or PNG, or its content does not match
     */
    public function upload(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException(($file['error'] ?? null) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? null) === UPLOAD_ERR_FORM_SIZE
                ? 'The picture is larger than the server accepts.' : 'Choose a picture to upload.');
        }
        $name = (string) ($file['name'] ?? '');
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $size = (int) filesize($file['tmp_name']);
        if (!isset(self::UPLOAD_TYPES[$extension])) {
            throw new InvalidArgumentException('Only JPG and PNG pictures can be uploaded.');
        }
        if ($size <= 0 || $size > self::MAX_UPLOAD) {
            throw new InvalidArgumentException('The picture must be at most 20 MB.');
        }
        $info = @getimagesize($file['tmp_name']);
        if (!is_array($info) || $info[2] !== self::UPLOAD_TYPES[$extension]) {
            throw new InvalidArgumentException('The file is not a ' . strtoupper($extension) . ' picture.');
        }
        $uploads = $this->folder() . DIRECTORY_SEPARATOR . 'uploads';
        if (!is_dir($uploads) && !@mkdir($uploads, 0775, true) && !is_dir($uploads)) {
            throw new RuntimeException('gallery_uploads');
        }
        $base = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($name, PATHINFO_FILENAME)), '._');
        $target = gmdate('Ymd_His') . '_' . substr($base !== '' ? $base : 'image', 0, 80) . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
        if (!move_uploaded_file($file['tmp_name'], $uploads . DIRECTORY_SEPARATOR . $target)) {
            throw new RuntimeException('gallery_save');
        }

        return 'uploads/' . $target;
    }

    /** Deletes one gallery file. @throws InvalidArgumentException when it is not a gallery file */
    public function delete(string $path): void
    {
        if (!@unlink($this->resolve($path, self::SHOWN))) {
            throw new RuntimeException('gallery_delete');
        }
    }

    /**
     * Stores generated picture bytes (PNG or JPEG by content) in the gallery and answers the new path.
     * @throws RuntimeException when the bytes are not a PNG or JPEG picture
     */
    public function store(string $bytes, string $prefix): string
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
        $extension = is_array($info) ? match ($info[2]) { IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', default => null } : null;
        if ($extension === null) {
            throw new RuntimeException('not_a_picture');
        }
        $name = $prefix . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
        if (@file_put_contents($this->folder() . DIRECTORY_SEPARATOR . $name, $bytes) === false) {
            throw new RuntimeException('gallery_save');
        }

        return $name;
    }

    /**
     * Stores generated video bytes (MP4 by content: an "ftyp" box first) in the gallery and answers the new path (R13e).
     * @throws RuntimeException when the bytes are not an MP4 video
     */
    public function storeVideo(string $bytes, string $prefix): string
    {
        if (strlen($bytes) < 12 || substr($bytes, 4, 4) !== 'ftyp') {
            throw new RuntimeException('not_a_video');
        }
        $name = $prefix . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.mp4';
        if (@file_put_contents($this->folder() . DIRECTORY_SEPARATOR . $name, $bytes) === false) {
            throw new RuntimeException('gallery_save');
        }

        return $name;
    }
}
