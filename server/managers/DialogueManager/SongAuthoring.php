<?php

// Operator-only management of one placed performer's recordings, outside the game request lifecycle.
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use RuntimeException;
use Synth\Drivers\Tts\Drivers\AceStepMusicDriver;

final class SongAuthoring {
    // The operator must provision the exact directory first. No inference from actor names or dialogue.
    public function __construct(private readonly AceStepMusicDriver $music,
        private readonly string $root = '/var/lib/synth/songs') {}

    // Serialize edits and generation for this binding without locking any gameplay reads.
    public function run(array $args, string $input = ''): array {
        [$action, $save, $profile, $actor, $name, $proof] = array_pad($args, 6, '');
        if (!\synth_protocol_valid_id($save) || !preg_match('/^[1-9][0-9]{0,18}$/D', $profile)
            || !preg_match('/^[1-9][0-9]{0,18}$/D', $actor)) {
            throw new RuntimeException('Invalid performer');
        }
        $folder = "$this->root/$save/$profile/$actor";
        if (realpath($folder) !== $folder || !is_dir($folder)) {
            throw new RuntimeException('No performer directory');
        }
        $lock = fopen($folder, 'r');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Performer busy');
        }
        try {
            clearstatcache(true);
            $generated = $folder.'/generated';
            if ((is_link($generated) || file_exists($generated))
                && (realpath($generated) !== $generated || !is_dir($generated))) {
                throw new RuntimeException('Invalid generated directory');
            }
            if ($action === 'list' && count($args) === 4) {
                return self::catalog($folder, $generated);
            }
            $ticket = null;
            if (in_array($action, ['pending', 'decline', 'fulfill'], true)) {
                $slot = $folder.'/request.txt';
                $body = realpath($slot) === $slot && is_file($slot) ? file_get_contents($slot, false, null, 0, 8193) : false;
                if (!$body || strlen($body) > 8192 || !str_contains($body, "\n")) {
                    throw new RuntimeException('No pending request');
                }
                [$id, $command] = explode("\n", $body, 2);
                if (!\synth_protocol_valid_id($id)) {
                    throw new RuntimeException('Invalid request');
                }
                $spec = SongLibrary::parseRequest($command);
                $ticket = hash('sha256', $save."\n".$profile."\n".$actor."\n".$body);
                if ($action === 'pending' && count($args) === 4) {
                    return ['request_sha256' => $ticket, 'request_id' => $id] + $spec;
                }
                if (!hash_equals($ticket, $name)) {
                    throw new RuntimeException('Request changed');
                }
                if ($action === 'decline' && count($args) === 5) {
                    self::consume($slot);
                    return ['declined' => $ticket];
                }
                if ($action !== 'fulfill') {
                    throw new RuntimeException('Invalid request action');
                }
                $action = 'generate';
                $name = $spec['name'];
                unset($spec['name']);
                $input = json_encode($spec, JSON_THROW_ON_ERROR);
            }
            if (count($args) !== 6 || !preg_match('/^[a-z0-9][a-z0-9_-]{0,47}$/D', $name)) {
                throw new RuntimeException('Invalid song command');
            }
            $draft = "$generated/$name.draft.wav";
            $active = "$generated/$name.wav";
            if ($action === 'remove' || $action === 'discard') {
                $path = $action === 'remove' ? $active : $draft;
                self::reviewed($path, $proof);
                if (!unlink($path)) {
                    throw new RuntimeException('Cannot remove recording');
                }
                return ['removed' => $name];
            }
            foreach (["$folder/$name.wav", $active] as $path) {
                if (file_exists($path) || is_link($path)) {
                    throw new RuntimeException('Name already in use');
                }
            }
            if ($action === 'approve') {
                self::reviewed($draft, $proof, true);
                if (!chmod($draft, 0640) || !rename($draft, $active)) {
                    throw new RuntimeException('Cannot publish recording');
                }
                return ['approved' => $name, 'sha256' => $proof];
            }
            if ($action !== 'generate' || $proof !== '--accept-generation-cost'
                || is_link($draft) || file_exists($draft)) {
                throw new RuntimeException('Generation requires consent and a new name');
            }
            if (!is_dir($generated) && !mkdir($generated, 0750)) {
                throw new RuntimeException('Cannot create generated directory');
            }
            if ($ticket !== null) {
                // Reserve before submission, including uncertain outcomes. Never release on timeout or removal.
                $claim = @fopen("$generated/.claimed-$ticket", 'x');
                if (!$claim) {
                    throw new RuntimeException('Request already claimed');
                }
                fclose($claim);
                self::consume($slot);
            }
            return $this->generate($input, $draft);
        } finally {
            fclose($lock);
        }
    }

    // Flush the cleared slot before crossing the provider boundary under the performer lock.
    private static function consume(string $slot): void {
        $file = fopen($slot, 'r+');
        if (!$file || !ftruncate($file, 0) || !fsync($file)) {
            throw new RuntimeException('Cannot clear request');
        }
        fclose($file);
    }

    // Only an exact digest authorizes publication or deletion of a generated file.
    private static function reviewed(string $path, string $digest, bool $approve = false): void {
        if (!hash_equals(hash('sha256', SongLibrary::read($path, $approve)), $digest)) {
            throw new RuntimeException('Recording changed');
        }
    }

    // Keep invalid media visible for manual repair without exposing unrelated filenames.
    private static function catalog(string $folder, string $generated): array {
        $tracks = [];
        foreach ([$folder, $generated] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (new \DirectoryIterator($dir) as $entry) {
                if (!preg_match('/^([a-z0-9][a-z0-9_-]{0,47})(\.draft)?\.wav$/D', $entry->getFilename(), $parts)
                    || ($dir === $folder && isset($parts[2]))) {
                    continue;
                }
                $kind = $dir === $folder ? 'curated' : (isset($parts[2]) ? 'draft' : 'generated');
                $track = ['name' => $parts[1], 'source' => $kind];
                try {
                    $wav = SongLibrary::read($entry->getPathname());
                    $track['sha256'] = hash('sha256', $wav);
                    $track['seconds'] = round((strlen($wav) - 44) / 48000, 2);
                } catch (\Synth\Core\TurnRejected) {
                    $track['invalid'] = true;
                }
                $tracks[] = $track;
            }
        }
        return $tracks;
    }

    // Stage only canonical audio. An incomplete write must never become a selectable recording.
    private function generate(string $input, string $draft): array {
        $spec = json_decode($input, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($spec) || count($spec) !== 3 || !is_int($spec['seconds'] ?? null)
            || $spec['seconds'] < 10 || $spec['seconds'] > 180) {
            throw new RuntimeException('Invalid duration');
        }
        foreach (['style' => 512, 'lyrics' => 6000] as $field => $limit) {
            $value = $spec[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || strlen($value) > $limit
                || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value)) {
                throw new RuntimeException('Invalid song text');
            }
        }
        $temp = tempnam(dirname($draft), '.pending-');
        if (!$temp || dirname($temp) !== dirname($draft)) {
            if ($temp) {
                unlink($temp);
            }
            throw new RuntimeException('Cannot stage recording');
        }
        try {
            $wav = $this->music->generate($spec['style'], $spec['lyrics'], $spec['seconds']);
            if (file_put_contents($temp, $wav) !== strlen($wav)) {
                throw new RuntimeException('Cannot write recording');
            }
            $digest = hash('sha256', SongLibrary::read($temp, true));
            if (!rename($temp, $draft)) {
                throw new RuntimeException('Cannot save draft');
            }
            return ['draft' => $draft, 'sha256' => $digest];
        } finally {
            if (file_exists($temp)) {
                unlink($temp);
            }
        }
    }
}
