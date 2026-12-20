<?php

// Operator terminal for searching, auditioning and reviewing one performer's repertoire.
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use RuntimeException;
use Synth\Core\TurnRejected;

final class SongMenu {
    // Hold no locks while reading input or playing audio. Every edit rechecks the selected digest.
    public static function open(SongAuthoring $songs, array $binding): void {
        $folder = $songs->folder(...$binding);
        $query = '';
        while (true) {
            $tracks = $songs->run([$query === '' ? 'browse' : 'search', ...$binding], $query);
            echo "\nRepertoire / ".implode(' / ', $binding)." (".count($tracks)." tracks)\n";
            foreach ($tracks as $index => $track) {
                printf("%3d  %-10s %-8s %s\n", $index + 1, $track['source'],
                    isset($track['invalid']) ? 'invalid' : $track['seconds'].'s', $track['name']);
            }
            echo "Track number, /words to search, / to clear, q to quit > ";
            $choice = trim((string) fgets(STDIN));
            if ($choice === '' || $choice === 'q') {
                return;
            }
            if ($choice[0] === '/') {
                $query = trim(substr($choice, 1));
                if (strlen($query) > 512 || preg_match('/\p{C}/u', $query) !== 0) {
                    echo "Invalid search. Showing all tracks.\n";
                    $query = '';
                }
                continue;
            }
            $track = ctype_digit($choice) ? ($tracks[(int) $choice - 1] ?? null) : null;
            if (!isset($track['sha256'])) {
                echo "Choose a valid recording.\n";
                continue;
            }
            try {
                self::review($songs, $binding, $folder, $track);
            } catch (RuntimeException | TurnRejected) {
                echo "Review failed. Check the player, permissions and recording digest.\n";
            }
        }
    }

    // Only generated files have management actions. Escape all free text before terminal display.
    private static function review(SongAuthoring $songs, array $binding, string $folder, array $track): void {
        $name = $track['name'];
        $digest = $track['sha256'];
        echo "$name  $digest\n";
        if (isset($track['request'])) {
            foreach (['style', 'lyrics'] as $field) {
                foreach (explode("\n", $track['request'][$field]) as $line) {
                    echo json_encode($line, JSON_THROW_ON_ERROR)."\n";
                }
            }
        }
        $actions = match ($track['source']) {
            'draft' => ['approve', 'discard'],
            'generated' => ['remove'],
            default => [],
        };
        while (true) {
            echo implode(' / ', ['listen', ...$actions, 'back'])." > ";
            $choice = trim((string) fgets(STDIN));
            if ($choice === 'listen') {
                $path = match ($track['source']) {
                    'draft' => "$folder/generated/$name.draft.wav",
                    'generated' => "$folder/generated/$name.wav",
                    default => "$folder/$name.wav",
                };
                self::listen($path, $digest);
                continue;
            }
            if (in_array($choice, $actions, true)) {
                echo "Type $choice $name to confirm this digest > ";
                if (trim((string) fgets(STDIN)) === "$choice $name") {
                    $songs->run([$choice, ...$binding, $name, $digest]);
                    echo "Updated $name.\n";
                }
            }
            return;
        }
    }

    // Feed only verified bytes to the local player. Never pass it a path or a remote URL.
    private static function listen(string $path, string $digest): void {
        $wav = SongLibrary::read($path);
        if (!hash_equals($digest, hash('sha256', $wav))) {
            throw new RuntimeException('Recording changed');
        }
        $player = proc_open(['/usr/bin/ffplay', '-nodisp', '-autoexit', '-loglevel', 'error',
            '-protocol_whitelist', 'pipe', '-f', 'wav', 'pipe:0'], [['pipe', 'r'], STDOUT, STDERR], $pipes);
        if (!is_resource($player)) {
            throw new RuntimeException('Player unavailable');
        }
        $written = @fwrite($pipes[0], $wav);
        fclose($pipes[0]);
        if (proc_close($player) !== 0 || $written !== strlen($wav)) {
            throw new RuntimeException('Playback interrupted');
        }
    }
}
