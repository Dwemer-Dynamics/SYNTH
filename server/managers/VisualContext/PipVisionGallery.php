<?php

/**
 * The Roleplay page's PipVision gallery: what PipVision captured in game (core_visual_context), locked captures first.
 *
 * Each row is shaped for the page: place, subject, time, service, description, the locked ("keep as the look of this
 * place") and active ("use in prompts") flags, and the picture's address below the application root (the media object of
 * a native capture, or the legacy file under data/pictures/gallery). A native capture's description is the game's own
 * observation and cannot be edited here, only its flags; deleting removes the row and its picture, unless an NPC portrait or
 * another capture still uses it. Same rules as the legacy ui/pipvision_gallery.php.
 *
 * Capture actions (P26, chevo's gallery tools): Use as portrait, Describe appearance (the only provider call, on
 * an explicit click) and Keep as place look; the looks themselves are VisionLooks.
 */
declare(strict_types=1);

namespace Synth\Managers\VisualContext;

use InvalidArgumentException;
use Synth\Core\Entities\System\Profile;
use Synth\Core\Entities\System\VisualContext;

final class PipVisionGallery
{
    public const LIMIT = 500;
    public const MAX_DESCRIPTION_CHARS = 12000;
    private const NATIVE_SCHEMA = 'synth.visual_context.capture.v2';

    public function __construct(private readonly string $root)
    {
    }

    /** The gallery, locked first, newest first. @return list<array<string, mixed>> */
    public function items(): array
    {
        $portraitMap = \Synth\Core\Entities\System\Npc::portraitMediaMap();
        return array_map(static function (array $row) use ($portraitMap): array {
            $metadata = json_decode((string) ($row['metadata'] ?? '{}'), true);
            $media = (string) ($row['media_id'] ?? '');
            $path = str_replace('\\', '/', (string) ($row['image_path'] ?? ''));
            $image = null;
            if (preg_match('#^media/[a-f0-9]{64}$#D', $media) === 1) {
                $image = 'media.php/' . $media;
            } elseif (preg_match('#^data/pictures/gallery/[A-Za-z0-9_./-]+$#D', $path) === 1 && !in_array('..', explode('/', $path), true)) {
                $image = $path;
            }
            $flag = static fn (mixed $value): bool => $value === true || $value === 't' || $value === 1 || $value === '1';
            $mode = is_array($metadata) ? (string) ($metadata['interaction_mode'] ?? '') : '';

            return [
                'id' => (int) $row['id'],
                'interaction_mode' => $mode,
                'subject_type' => (string) ($row['subject_type'] ?? ''),
                'subject_name' => (string) ($row['subject_name'] ?? ''),
                'location_name' => (string) ($row['location_name'] ?? ''),
                'worldspace_name' => (string) ($row['worldspace_name'] ?? ''),
                'captured_at' => (string) ($row['captured_at'] ?? ''),
                'provider' => (string) ($row['provider'] ?? ''),
                'model' => (string) ($row['model'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'locked' => $flag($row['locked'] ?? false),
                'active' => $flag($row['active'] ?? false),
                'user_edited' => $flag($row['user_edited'] ?? false),
                'native' => is_array($metadata) && ($metadata['schema'] ?? '') === self::NATIVE_SCHEMA,
                'image' => $image,
                'portrait_of' => $media !== '' ? ($portraitMap[$media] ?? []) : [],
            ];
        }, VisualContext::galleryRows(self::LIMIT));
    }

    /** Resolves a capture row's readable image file path on disk (for unified Reimagine, Animate, Copy, and Appearance tools). */
    public function resolvePicturePath(int $id): ?string
    {
        $capture = VisualContext::row($id);
        if ($capture === null) {
            return null;
        }
        [$path] = $this->picture($capture);

        return $path;
    }

    /** Copies a capture's image into data/pictures/gallery/uploads so it survives automatic replacement and works as a standalone file. */
    public function copyToGallery(int $id, string $prefix = 'uploads/capture_'): string
    {
        $path = $this->resolvePicturePath($id);
        if ($path === null) {
            throw new InvalidArgumentException('No such capture.');
        }
        $bytes = (string) @file_get_contents($path);
        if ($bytes === '') {
            throw new InvalidArgumentException('This capture has no usable picture.');
        }

        return (new \Synth\Managers\ImageGallery\ImageGallery($this->root))->store($bytes, $prefix);
    }

    /** Describes an NPC's appearance from an uploaded/tool image in data/pictures/gallery/ and records it in VisionLooks. */
    public function describeGalleryFile(string $galleryPath, int $npcId): array
    {
        $npc = \Synth\Core\DbManager\Dao\NpcDao::current()->row($npcId);
        if ($npc === null) {
            throw new InvalidArgumentException('No such NPC.');
        }
        $name = trim((string) ($npc['npc_name'] ?? ''));
        $file = (new \Synth\Managers\ImageGallery\ImageGallery($this->root))->resolve($galleryPath, ['jpg', 'jpeg', 'png', 'webp']);
        require_once $this->root . '/drivers/itt/Native/itt_service.php';
        $result = VisionLooks::describe($file, [
            'subject' => ['name' => $name],
            'instruction' => strtr(\Synth\Managers\PromptManager\PromptDefaults::effective('vision_npc_appearance'), ['{name}' => $name])
                . ' Ignore interface text, subtitles and the HUD. If ' . $name . ' cannot be seen, answer UNSEEN.',
        ], Profile::visionOverride(Profile::npcMetadata($npc)));
        $description = trim((string) $result['description']);
        if ($description === '' || strcasecmp(trim($description, " .\t\n"), 'UNSEEN') === 0) {
            throw new InvalidArgumentException($name . ' could not be seen in this picture.');
        }
        $active = VisualContext::playerPortrait();
        $playthrough = is_array($active) ? (string) ($active['playthrough'] ?? '') : '';
        $stored = VisionLooks::recordNpc($npcId, $playthrough, $name, $description, '', null);

        return ['description' => $description, 'worn' => '', 'stored' => $stored];
    }

    /**
     * Changes a capture's description (legacy captures only) and its locked and active flags. False when it does not exist.
     *
     * @param array<string, mixed> $changes description (text), locked and active (booleans); others are refused.
     * @throws InvalidArgumentException When a value is invalid, or the description of a native capture is sent.
     */
    public function edit(int $id, array $changes): bool
    {
        if (array_diff(array_keys($changes), ['description', 'locked', 'active']) !== [] || $changes === []) {
            throw new InvalidArgumentException('Send description, locked or active.');
        }
        foreach (['locked', 'active'] as $flag) {
            if (array_key_exists($flag, $changes) && !is_bool($changes[$flag])) {
                throw new InvalidArgumentException($flag . ' must be true or false.');
            }
        }
        if (!VisualContext::exists($id)) {
            return false;
        }
        $description = null;
        if (array_key_exists('description', $changes)) {
            $metadata = json_decode((string) (VisualContext::metadataJson($id) ?? '{}'), true);
            if (is_array($metadata) && ($metadata['schema'] ?? '') === self::NATIVE_SCHEMA) {
                throw new InvalidArgumentException('This description is the game\'s own observation and cannot be edited; change its flags only.');
            }
            if (!is_string($changes['description']) || mb_strlen($changes['description']) > self::MAX_DESCRIPTION_CHARS) {
                throw new InvalidArgumentException('description must be text of at most ' . self::MAX_DESCRIPTION_CHARS . ' characters.');
            }
            $description = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $changes['description']) ?? '');
        }
        if (!VisualContext::editGallery($id, $description, $changes['locked'] ?? null, $changes['active'] ?? null)) {
            throw new \RuntimeException('The capture could not be changed.');
        }

        return true;
    }

    /**
     * Use as portrait: crops the capture's picture to a 2:3 portrait, publishes it as media and makes it the NPC's portrait
     * (metadata.portrait_media_id, as the in-game portrait capture does). Answers the media id; null when the capture does
     * not exist. No provider is called.
     *
     * @throws InvalidArgumentException For an unknown NPC or a capture without a usable picture.
     */
    public function usePortrait(int $id, int $npcId): ?string
    {
        $capture = VisualContext::row($id);
        if ($capture === null) {
            return null;
        }
        $npc = \Synth\Core\DbManager\Dao\NpcDao::current()->row($npcId);
        if ($npc === null) {
            throw new InvalidArgumentException('No such NPC.');
        }
        [$path, $width, $height] = $this->picture($capture);
        require_once $this->root . '/drivers/tts/Native/media_store.php';
        require_once $this->root . '/managers/VisualContext/Native/visual_context_request.php';
        try {
            $portrait = CaptureProcessor::portraitJpeg($path, $width, $height);
        } catch (\SynthVisualRequestException) {
            throw new InvalidArgumentException('This capture has no usable picture.');
        }
        $media = synth_media_publish_bytes($this->root, $portrait, 'image/jpeg');
        synth_media_register(\Synth\Bootstrap::db(), $media);
        if (!\Synth\Core\DbManager\Dao\NpcDao::current()->setPortraitMedia($npcId, (string) $media['media_id'])) {
            throw new InvalidArgumentException('No such NPC.');
        }

        return (string) $media['media_id'];
    }

    /**
     * Describe appearance: asks the PipVision vision connector once to describe how the NPC looks in this capture and
     * stores the answer as the NPC's look in the capture's playthrough (VisionLooks), with the equipment the game saw the
     * NPC wearing. An explicit click; the only provider call here. Answers {description, worn, stored}; stored is false when
     * the NPC's look is locked. Null when the capture does not exist.
     *
     * @return array{description: string, worn: string, stored: bool}|null
     * @throws InvalidArgumentException For an unknown NPC or a capture without a usable picture.
     */
    public function describeAppearance(int $id, int $npcId): ?array
    {
        $capture = VisualContext::row($id);
        if ($capture === null) {
            return null;
        }
        $npc = \Synth\Core\DbManager\Dao\NpcDao::current()->row($npcId);
        if ($npc === null) {
            throw new InvalidArgumentException('No such NPC.');
        }
        $name = trim((string) ($npc['npc_name'] ?? ''));
        [$path] = $this->picture($capture);
        $request = is_array($capture['metadata']) ? $capture['metadata'] : [];
        $subject = is_array($request['subject'] ?? null) ? $request['subject'] : [];
        $sameActor = (int) ($capture['actor_identity_id'] ?? 0) > 0 && (int) ($capture['actor_identity_id'] ?? 0) === (int) ($npc['actor_identity_id'] ?? -1);
        $worn = '';
        if (isset($request['session_id'], $request['generation'], $request['context_sequence'])) {
            try {
                $context = \Synth\Core\DbManager\Dao\RuntimeContextDao::current()->payload(
                    (string) $request['session_id'], (int) $request['generation'], (int) $request['context_sequence']);
            } catch (\Throwable) {
                $context = null;
            }
            $worn = $context === null ? '' : VisionLooks::worn($context, $sameActor ? $subject : ['display_name' => $name]);
        }

        require_once $this->root . '/drivers/itt/Native/itt_service.php';
        $result = VisionLooks::describe($path, [
            'worldspace' => (string) ($capture['worldspace_name'] ?? ''),
            'location' => (string) ($capture['location_name'] ?? ''),
            'subject' => ['name' => $name],
            'worn' => $worn === '' ? [] : [$name => $worn],
            'instruction' => strtr(\Synth\Managers\PromptManager\PromptDefaults::effective('vision_npc_appearance'), ['{name}' => $name])
                . ' Ignore interface text, subtitles and the HUD. If ' . $name . ' cannot be seen, answer UNSEEN.',
        ], Profile::visionOverride(Profile::npcMetadata($npc)));
        $description = trim((string) $result['description']);
        if ($description === '' || strcasecmp(trim($description, " .\t\n"), 'UNSEEN') === 0) {
            throw new InvalidArgumentException($name . ' could not be seen in this capture.');
        }
        $playthrough = is_string($subject['playthrough_id'] ?? null) ? $subject['playthrough_id'] : '';
        $stored = VisionLooks::recordNpc($npcId, $playthrough, $name, $description, $worn, $id);

        return ['description' => $description, 'worn' => $worn, 'stored' => $stored];
    }

    /**
     * Keep as place look: the capture's description becomes the authored, locked look of its place. False when the capture
     * does not exist.
     *
     * @throws InvalidArgumentException When the capture has no place or no description.
     */
    public function keepPlaceLook(int $id): bool
    {
        $capture = VisualContext::row($id);
        if ($capture === null) {
            return false;
        }
        VisionLooks::keepPlace((string) ($capture['worldspace_name'] ?? ''), (string) ($capture['location_name'] ?? ''),
            (string) ($capture['description'] ?? ''), $id);

        return true;
    }

    /**
     * The capture's picture file and size: its published media object, else its legacy file under data/pictures/gallery.
     *
     * @param array<string, mixed> $capture
     * @return array{0: string, 1: int, 2: int}
     * @throws InvalidArgumentException When there is no readable, bounded picture.
     */
    private function picture(array $capture): array
    {
        $path = false;
        $media = (string) ($capture['media_id'] ?? '');
        if (preg_match('#^media/[a-f0-9]{64}$#D', $media) === 1) {
            require_once $this->root . '/drivers/tts/Native/media_store.php';
            try {
                $path = synth_media_resolve($this->root, $media, ['image/jpeg', 'image/png', 'image/webp'])['path'];
            } catch (\Throwable) {
                $path = false;
            }
        } else {
            $galleryRoot = realpath($this->root . '/data/pictures/gallery');
            $relative = str_replace('\\', '/', (string) ($capture['image_path'] ?? ''));
            $candidate = preg_match('#^data/pictures/gallery/[A-Za-z0-9_./-]+$#D', $relative) === 1
                ? realpath($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative)) : false;
            $path = $galleryRoot !== false && $candidate !== false && str_starts_with($candidate, $galleryRoot . DIRECTORY_SEPARATOR) ? $candidate : false;
        }
        $size = is_string($path) ? @getimagesize($path) : false;
        $width = (int) ($size[0] ?? 0);
        $height = (int) ($size[1] ?? 0);
        if ($size === false || $width < 1 || $height < 1 || $width > 8192 || $height > 8192 || $width * $height > 32000000) {
            throw new InvalidArgumentException('This capture has no usable picture.');
        }

        return [$path, $width, $height];
    }

    /** Deletes a capture and its picture, unless something else still uses it. False when it does not exist. */
    public function delete(int $id): bool
    {
        if (!VisualContext::exists($id)) {
            return false;
        }
        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) (VisualContext::imagePath($id) ?? ''));
        $media = (string) (VisualContext::row($id)['media_id'] ?? '');
        if (!VisualContext::deleteRow($id)) {
            throw new \RuntimeException('The capture could not be deleted.');
        }
        $galleryRoot = realpath($this->root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'pictures' . DIRECTORY_SEPARATOR . 'gallery');
        $candidate = $relative === '' ? false : realpath($this->root . DIRECTORY_SEPARATOR . $relative);
        if ($galleryRoot !== false && $candidate !== false && str_starts_with($candidate, $galleryRoot . DIRECTORY_SEPARATOR)) {
            @unlink($candidate);
        }
        if ($media !== '') {
            try {
                (new GalleryStorage($this->root))->drop($media);
            } catch (\Throwable $error) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'pipvision', 'picture file not removed: ' . get_class($error));
            }
        }

        return true;
    }
}
