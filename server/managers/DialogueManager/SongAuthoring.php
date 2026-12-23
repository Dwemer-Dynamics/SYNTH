<?php

// Operator-only management of one placed performer's recordings, outside the game request lifecycle.
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use RuntimeException;
use Synth\Drivers\Llm\ModelBusy;
use Synth\Drivers\Tts\Drivers\AceStepMusicDriver;

final class SongAuthoring {
    // The operator must provision the exact directory first. No inference from actor names or dialogue.
    public function __construct(private readonly AceStepMusicDriver $music,
        private readonly string $root = '/var/lib/synth/songs') {}

    // Use the same monotonic start for stdin, queue waiting and dispatch.
    public static function deadline(string $seconds, int $started): int {
        if (!preg_match('/^[1-9][0-9]{0,2}$/D', $seconds) || (int) $seconds > 300) {
            throw new RuntimeException('Invalid consent window');
        }
        return $started + (int) $seconds * 1_000_000_000;
    }

    // Both the terminal player and authoring commands require a provisioned binding.
    public function folder(string $save, string $profile, string $actor): string {
        if (!\synth_protocol_valid_id($save) || !preg_match('/^[1-9][0-9]{0,18}$/D', $profile)
            || !preg_match('/^[1-9][0-9]{0,18}$/D', $actor)) {
            throw new RuntimeException('Invalid performer');
        }
        $folder = "$this->root/$save/$profile/$actor";
        if (realpath($folder) !== $folder || !is_dir($folder)) {
            throw new RuntimeException('No performer directory');
        }
        return $folder;
    }

    // Serialize edits and generation for this binding without locking any gameplay reads.
    public function run(array $args, string $input = '', ?int $started = null): array {
        $started ??= hrtime(true);
        [$action, $save, $profile, $actor, $name, $proof] = array_pad($args, 6, '');
        $folder = $this->folder($save, $profile, $actor);
        if ($action === 'preview' && count($args) === 4) {
            return SongLibrary::parseRequest(rtrim($input, "\r\n"));
        }
        $deadline = null;
        if ($action === 'await' || $action === 'compose') {
            // A shell can commission a refrain directly or preapprove one exact game submission.
            if (count($args) !== 6 || $proof !== '--accept-generation-cost') {
                throw new RuntimeException('Missing operator consent');
            }
            $command = rtrim($input, "\r\n");
            $expected = SongLibrary::parseRequest($command);
            if ($action === 'compose') {
                if (!str_starts_with($command, '/song compose ') || $name !== $expected['name']) {
                    throw new RuntimeException('Unexpected composition');
                }
                unset($expected['name']);
                $input = json_encode($expected, JSON_THROW_ON_ERROR);
                $action = 'generate';
            } else {
                $deadline = self::deadline($name, $started);
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('Consent expired');
                }
                $slot = $folder.'/request.txt';
                // Wait without holding the performer lock. Reopen and compare under lock below.
                do {
                    clearstatcache(true);
                    if (realpath($slot) !== $slot || !is_file($slot) || !is_readable($slot)) {
                        throw new RuntimeException('Request slot unavailable');
                    }
                    if (filesize($slot) > 0) {
                        break;
                    }
                    usleep(250000);
                } while (hrtime(true) < $deadline);
            }
        }
        $lock = fopen($folder, 'r');
        if (!$lock) {
            throw new RuntimeException('Performer unavailable');
        }
        try {
            // A game request can become visible while its writer still holds the directory lock.
            while (!flock($lock, LOCK_EX | LOCK_NB, $blocked)) {
                if (!$blocked || $deadline === null) {
                    throw new RuntimeException('Performer busy');
                }
                $remaining = $deadline - hrtime(true);
                if ($remaining <= 0) {
                    throw new RuntimeException('Consent expired');
                }
                usleep(min(25000, intdiv($remaining, 1000)));
            }
            if ($deadline !== null && hrtime(true) >= $deadline) {
                throw new RuntimeException('Consent expired');
            }
            clearstatcache(true);
            $generated = $folder.'/generated';
            if ((is_link($generated) || file_exists($generated))
                && (realpath($generated) !== $generated || !is_dir($generated))) {
                throw new RuntimeException('Invalid generated directory');
            }
            if ($action === 'browse' && count($args) === 4) {
                return self::catalog($folder, $generated, '');
            }
            if ($action === 'list' && count($args) === 4) {
                return self::catalog($folder, $generated);
            }
            if ($action === 'search' && count($args) === 4) {
                $query = trim($input);
                if ($query === '' || strlen($query) > 512 || preg_match('/\p{C}/u', $query) !== 0) {
                    throw new RuntimeException('Invalid song search');
                }
                return self::catalog($folder, $generated, $query);
            }
            if ($action === 'lyrics') {
                $topic = trim(rtrim($input, "\r\n"), ' ');
                $deadline = $started + 60_000_000_000;
                if (count($args) !== 7 || $args[6] !== '--accept-lyrics-cost'
                    || !preg_match('/^[1-9][0-9]{0,8}$/D', $name)
                    || !preg_match('/^[1-9][0-9]{1,2}$/D', $proof) || (int) $proof > 180
                    || strlen($topic) > 320 || !preg_match('/[\p{L}\p{N}]/u', $topic)
                    || preg_match('/\p{C}/u', $topic) || hrtime(true) >= $deadline) {
                    throw new RuntimeException('Invalid lyric request');
                }
                $receipt = $folder.'/.lyrics-'.hash('sha256', $proof."\n".$topic);
                self::reserve($receipt);
                $transportStarted = false;
                try {
                    $reply = SongLyrics::write((int) $name, $topic, (int) $proof, $deadline, $transportStarted);
                } catch (ModelBusy $error) {
                    // A scheduler interruption can also arrive after the first send.
                    if (!$transportStarted) {
                        unlink($receipt);
                    }
                    throw $error;
                }
                $lines = explode("\n", rtrim(str_replace("\r\n", "\n", $reply), "\n"));
                if (count($lines) !== 4) {
                    throw new RuntimeException('Expected four lines');
                }
                foreach ($lines as $line) {
                    if (strlen($line) > 240 || !preg_match('/[\p{L}\p{N}]/u', $line)
                        || preg_match('/[\p{C}<>\[\]{}|\x60]/u', $line)) {
                        throw new RuntimeException('Invalid lyric line');
                    }
                }
                return ['style' => 'acoustic folk', 'lyrics' => implode("\n", $lines), 'seconds' => (int) $proof];
            }
            // Only a direct operator request may change the style. Never alter a pending ticket.
            $match = $action === 'generate' && count($args) === 7 ? array_pop($args) : null;
            $ticket = null;
            if (in_array($action, ['pending', 'decline', 'fulfill', 'await'], true)) {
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
                if ($action === 'await') {
                    if ($expected !== $spec || hrtime(true) >= $deadline) {
                        throw new RuntimeException('Request outside consent');
                    }
                    $action = 'fulfill';
                } elseif (!hash_equals($ticket, $name)) {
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
            $notes = "$generated/.synth-song-$name.json";
            if ($action === 'remove' || $action === 'discard') {
                $path = $action === 'remove' ? $active : $draft;
                self::reviewed($path, $proof);
                if (self::notes($notes, $proof) && !unlink($notes)) {
                    throw new RuntimeException('Cannot remove song notes');
                }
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
                || is_link($draft) || file_exists($draft) || is_link($notes) || file_exists($notes)) {
                throw new RuntimeException('Generation requires consent and a new name');
            }
            if (!is_dir($generated) && !mkdir($generated, 0750)) {
                throw new RuntimeException('Cannot create generated directory');
            }
            $spec = self::validate($input);
            $checkVoice = null;
            if ($match !== null) {
                $checkVoice = static function () use ($folder, $match): string {
                    clearstatcache(true);
                    $path = $folder.'/.singing-voice';
                    $voice = substr($match, strlen('--match-voice='));
                    if (!preg_match('/^--match-voice=(bass|baritone|tenor|alto|mezzo|soprano)-(warm|clear|raspy|airy)$/D', $match)
                        || realpath($path) !== $path || !is_file($path) || (fileperms($path) & 0022)
                        || fileowner($path) !== fileowner($folder)
                        || file_get_contents($path, false, null, 0, 64) !== $voice."\n") {
                        throw new RuntimeException('Unapproved performer voice');
                    }
                    return $voice;
                };
                $voice = $checkVoice();
                [$range, $tone] = explode('-', $voice);
                $spec['style'] = "$tone $range solo vocals, ".$spec['style'];
                if (strlen($spec['style']) > 512) {
                    throw new RuntimeException('Vocal style too long');
                }
            }
            // Keep a second claim across names, transport IDs and operator entry points.
            $content = [$spec['style'], $spec['lyrics'], $spec['seconds']];
            $fingerprint = hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));
            $receipt = "$generated/.submission-$fingerprint";
            if (file_exists($receipt) || is_link($receipt)) {
                throw new RuntimeException('Already submitted');
            }
            return $this->generate($spec, $draft, $notes, $receipt, $deadline, $ticket, $checkVoice);
        } finally {
            fclose($lock);
        }
    }

    // Clear a declined or dispatched request while still holding the performer lock.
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
    private static function catalog(string $folder, string $generated, ?string $query = null): array {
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
                if ($query !== null) {
                    // Search private notes only for the exact recording. Never attach them to curated files.
                    $spec = [];
                    if ($kind !== 'curated' && isset($track['sha256'])) {
                        $spec = self::notes($generated.'/.synth-song-'.$parts[1].'.json', $track['sha256']);
                    }
                    $fields = [$parts[1], $spec['style'] ?? '', $spec['lyrics'] ?? ''];
                    if (mb_stripos(implode("\n", $fields), $query) === false) {
                        continue;
                    }
                    if ($spec) {
                        $track['request'] = $spec;
                    }
                }
                $tracks[] = $track;
            }
        }
        return $tracks;
    }

    // Older recordings and damaged notes remain discoverable by name alone.
    private static function notes(string $path, string $digest): array {
        if (realpath($path) !== $path || !is_file($path)) {
            return [];
        }
        $json = file_get_contents($path, false, null, 0, 65537);
        if (!$json || strlen($json) > 65536) {
            return [];
        }
        $data = json_decode($json, true, 8);
        if (($data['sha256'] ?? null) !== $digest || !is_array($data['request'] ?? null)) {
            return [];
        }
        try {
            return self::validate(json_encode($data['request'], JSON_THROW_ON_ERROR));
        } catch (RuntimeException | \JsonException) {
            return [];
        }
    }

    // Validate operator input before reserving any submission.
    private static function validate(string $input): array {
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
        return $spec;
    }

    // A crash or uncertain transport outcome must never authorize a second charge.
    private static function reserve(string $receipt): void {
        $claim = @fopen($receipt, 'x');
        $directory = fopen(dirname($receipt), 'r');
        if (!$claim || !$directory || !fsync($claim) || !fsync($directory)) {
            throw new RuntimeException('Cannot reserve submission');
        }
        fclose($claim);
        fclose($directory);
    }

    // Stage only canonical audio. An incomplete write must never become a selectable recording.
    private function generate(array $spec, string $draft, string $notes, string $receipt, ?int $deadline,
        ?string $ticket, ?\Closure $checkVoice): array {
        $temp = tempnam(dirname($draft), '.pending-');
        if (!$temp || dirname($temp) !== dirname($draft)) {
            if ($temp) {
                unlink($temp);
            }
            throw new RuntimeException('Cannot stage recording');
        }
        try {
            $claimPath = dirname($receipt).'/.claimed-'.$ticket;
            if ($ticket !== null) {
                $request = @fopen($claimPath, 'x');
                if (!$request) {
                    throw new RuntimeException('Request already claimed');
                }
                fclose($request);
            }
            self::reserve($receipt);
            $started = false;
            $beforeSubmit = static function () use ($deadline, $checkVoice, &$started): void {
                $checkVoice?->__invoke();
                if ($deadline !== null && hrtime(true) >= $deadline) {
                    throw new RuntimeException('Consent expired');
                }
                $started = true;
            };
            try {
                $wav = $this->music->generate($spec['style'], $spec['lyrics'], $spec['seconds'], $beforeSubmit);
            } finally {
                // Only release our exclusive reservations when transport definitely never started.
                if (!$started) {
                    if ($ticket !== null) {
                        unlink($claimPath);
                    }
                    unlink($receipt);
                } elseif ($ticket !== null) {
                    self::consume(dirname($draft, 2).'/request.txt');
                }
            }
            if (file_put_contents($temp, $wav) !== strlen($wav)) {
                throw new RuntimeException('Cannot write recording');
            }
            $digest = hash('sha256', SongLibrary::read($temp, true));
            // Install private notes first so the server's read group receives only approved audio.
            $record = json_encode(['sha256' => $digest, 'request' => $spec], JSON_THROW_ON_ERROR);
            $sidecar = tempnam(dirname($notes), '.notes-');
            if (!$sidecar) {
                throw new RuntimeException('Cannot stage song notes');
            }
            try {
                if (dirname($sidecar) !== dirname($notes) || file_put_contents($sidecar, $record) !== strlen($record)
                    || !rename($sidecar, $notes)) {
                    throw new RuntimeException('Cannot save song notes');
                }
            } finally {
                if (file_exists($sidecar)) {
                    unlink($sidecar);
                }
            }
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
