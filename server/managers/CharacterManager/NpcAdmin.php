<?php

/**
 * The SYNTH NPCs page's admin actions that the edit API does not cover (R13c; formerly ui/core/npc_master.php): the bulk
 * actions (unlock all, delete every unlocked NPC, move NPCs from one profile to another) and the picture taken from the
 * image gallery. Each bulk action needs its typed word, as the classic page did. Export, import and history restore run
 * through the edit API on the page itself. R13d added the template lookup of Reset from template and the evolution report
 * (one model call on the Memory summary connector, only when pressed).
 */
declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\NpcBiographyTemplate;
use Synth\Core\Entities\System\NpcHistory;

final class NpcAdmin
{
    /** action => the word the page asks the user to type. */
    public const CONFIRM = ['unlock' => 'Unlock', 'delete' => 'Delete', 'switch-profile' => 'Switch'];
    public const PICTURE_TYPES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /**
     * Runs one bulk action and answers its counts.
     * @param array<string, mixed> $body confirm, and for switch-profile source_profile_id, target_profile_id, include_locked
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when the word, a profile or an option is wrong
     */
    public static function bulk(string $action, array $body): array
    {
        if (!isset(self::CONFIRM[$action])) {
            throw new \InvalidArgumentException('Unknown bulk action.');
        }
        if (($body['confirm'] ?? null) !== self::CONFIRM[$action]) {
            throw new \InvalidArgumentException('Type ' . self::CONFIRM[$action] . ' to confirm.');
        }
        if ($action === 'unlock') {
            return ['unlocked' => Npc::unlockAll()];
        }
        if ($action === 'delete') {
            return ['deleted' => Npc::deleteUnlocked()];
        }
        $source = $body['source_profile_id'] ?? null;
        $target = $body['target_profile_id'] ?? null;
        if (!is_int($source) || !is_int($target) || $source <= 0 || $target <= 0 || !is_bool($body['include_locked'] ?? false)) {
            throw new \InvalidArgumentException('Choose a source and a target profile.');
        }
        if ($source === $target) {
            throw new \InvalidArgumentException('Source and target profiles must be different.');
        }
        $profiles = ProfileDao::current(\Synth\Bootstrap::db());
        if (!$profiles->exists($source) || !$profiles->exists($target)) {
            throw new \InvalidArgumentException('Choose existing profiles.');
        }

        return Npc::switchProfile($source, $target, (bool) ($body['include_locked'] ?? false));
    }

    /**
     * Copies one gallery picture (a path below data/pictures/gallery) to data/pictures/profile and makes it the NPC's
     * portrait; answers the stored portrait path.
     * @throws \InvalidArgumentException for an unknown NPC or picture
     */
    public static function setPicture(int $id, string $source, string $root): string
    {
        $row = Npc::row($id);
        if ($row === null) {
            throw new \InvalidArgumentException('No such NPC.');
        }
        $gallery = realpath($root . '/data/pictures/gallery');
        $relative = ltrim(str_replace('\\', '/', $source), '/');
        $file = $gallery === false || $relative === '' || str_contains($relative, "\0") ? false
            : realpath($gallery . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        $extension = strtolower(pathinfo((string) $file, PATHINFO_EXTENSION));
        if ($file === false || !str_starts_with($file, $gallery . DIRECTORY_SEPARATOR) || !is_file($file)
            || !in_array($extension, self::PICTURE_TYPES, true)) {
            throw new \InvalidArgumentException('Choose a picture from the image gallery.');
        }
        $profileDir = $root . '/data/pictures/profile';
        if (!is_dir($profileDir) && !@mkdir($profileDir, 0775, true) && !is_dir($profileDir)) {
            throw new \RuntimeException('The profile picture folder could not be created.');
        }
        // Imports can share portrait paths. Publish a new immutable snapshot without changing earlier selections.
        $snapshot = $profileDir . '/.' . bin2hex(random_bytes(16)) . '.tmp';
        try {
            if (!@copy($file, $snapshot) || ($digest = hash_file('sha256', $snapshot)) === false) {
                throw new \RuntimeException('The picture could not be copied.');
            }
            $portrait = 'profile/npc_' . $id . '_' . $digest . '.' . $extension;
            $destination = $root . '/data/pictures/' . $portrait;
            if (!is_file($destination) && !@rename($snapshot, $destination) && !is_file($destination)) {
                throw new \RuntimeException('The picture could not be published.');
            }
        } finally {
            if (is_file($snapshot)) {
                @unlink($snapshot);
            }
        }
        if (!Npc::setPortrait($id, $portrait)) {
            throw new \InvalidArgumentException('No such NPC.');
        }

        return $portrait;
    }

    /**
     * The gallery's pictures, newest first, at most $limit: path below data/pictures/gallery, name and change time.
     * @return list<array{path: string, name: string, modified: int}>
     */
    public static function galleryPictures(string $root, int $limit = 1000): array
    {
        $gallery = realpath($root . '/data/pictures/gallery');
        if ($gallery === false) {
            return [];
        }
        $pictures = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($gallery, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), self::PICTURE_TYPES, true)) {
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen($gallery) + 1));
                $pictures[] = ['path' => $path, 'name' => $file->getFilename(), 'modified' => (int) $file->getMTime()];
                if (count($pictures) >= 5000) {
                    break;
                }
            }
        }
        usort($pictures, static fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);

        return array_slice($pictures, 0, $limit);
    }

    /**
     * The biography template carrying the NPC's saved name (stock or custom, compared without case), with legacy expertise
     * folded into the background as the classic page did; null when there is none.
     * @return array<string, mixed>|null
     * @throws \InvalidArgumentException for an unknown NPC
     */
    public static function template(int $id): ?array
    {
        $row = Npc::row($id);
        if ($row === null) {
            throw new \InvalidArgumentException('No such NPC.');
        }
        $template = NpcBiographyTemplate::combinedByName((string) ($row['npc_name'] ?? ''));
        if ($template === null) {
            return null;
        }
        require_once __DIR__ . '/Native/synth_biography.php';
        $template['npc_static_bio'] = synth_biography_background((string) ($template['npc_static_bio'] ?? ''), (string) ($template['skills'] ?? ''));
        $template['skills'] = '';

        return $template;
    }

    /**
     * Asks the Memory summary connector (CORE_CONNECTOR_MEDIUMTERM) for a Markdown report on how the NPC's personality
     * changed across its history snapshots. Nothing is stored.
     * @throws \InvalidArgumentException for an unknown NPC, no history or no connector
     * @throws \RuntimeException when the model gives no answer
     */
    public static function evolutionReport(int $id): string
    {
        $row = Npc::row($id);
        if ($row === null) {
            throw new \InvalidArgumentException('No such NPC.');
        }
        $name = (string) ($row['npc_name'] ?? '');
        $sources = NpcHistory::personalityEvolution($name);
        if ($sources === []) {
            throw new \InvalidArgumentException('This NPC has no history snapshots with a personality yet.');
        }
        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $connectorId = (int) (\Synth\Bootstrap::config('CORE_CONNECTOR_MEDIUMTERM') ?? 0);
        $settings = $connectorId > 0 ? $connector->getById($connectorId) : null;
        if (!$settings) {
            throw new \InvalidArgumentException('Choose a Memory summary connector in Settings first.');
        }
        $connector->setOldGlobals($settings);
        \Synth\Bootstrap::set('COMMAND_PROMPT', '');
        $messages = [
            ['role' => 'system', 'content' => 'You are a character assistant. Carefully read the evolution of the character\'s personality and write a report.'],
            ['role' => 'user', 'content' => implode("\n=====\n", $sources)],
            ['role' => 'user', 'content' => "Write a report showing {$name}'s evolution"],
        ];
        $text = $connector->getConnector($settings)->fast_request($messages, ['MAX_TOKENS' => 4096], 'npc_evolution_report');
        if (!is_string($text) || trim($text) === '') {
            throw new \RuntimeException('no_answer');
        }

        return $text;
    }
}
