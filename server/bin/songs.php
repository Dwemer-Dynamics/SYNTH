<?php

// Manage a placed actor's repertoire from a trusted operator shell only.
declare(strict_types=1);

use Synth\Drivers\Tts\Drivers\AceStepMusicDriver;
use Synth\Managers\DialogueManager\SongAuthoring;

$started = hrtime(true);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__).'/managers/ListenerManager/Native/synth_ingress.php';
require_once dirname(__DIR__).'/core/contracts/dialogue.php';

try {
    $input = '';
    if (($argv[1] ?? '') === 'manage' && $argc === 5) {
        $songs = new SongAuthoring(new AceStepMusicDriver());
        \Synth\Managers\DialogueManager\SongMenu::open($songs, array_slice($argv, 2));
        exit(0);
    }
    if (($argv[1] ?? '') === 'await') {
        // A partial pipe write does not grant another consent window while we wait for EOF.
        $deadline = SongAuthoring::deadline($argv[5] ?? '', $started);
        while (!feof(STDIN) && strlen($input) <= 16384) {
            $read = [STDIN];
            $write = $except = null;
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0 || !stream_select($read, $write, $except,
                intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1000))) {
                throw new RuntimeException('Consent expired');
            }
            $chunk = fread(STDIN, 16385 - strlen($input));
            if ($chunk === false || ($chunk === '' && !feof(STDIN))) {
                throw new RuntimeException('Invalid song input');
            }
            $input .= $chunk;
        }
    } elseif (in_array($argv[1] ?? '', ['generate', 'compose', 'preview', 'search', 'lyrics'], true)) {
        $input = stream_get_contents(STDIN, 16385);
    }
    if (!is_string($input) || strlen($input) > 16384) {
        throw new RuntimeException('Invalid song input');
    }
    if (($argv[1] ?? '') === 'lyrics' && $argc === 8 && $argv[7] === '--accept-lyrics-cost') {
        require_once dirname(__DIR__).'/lib/runtime_bootstrap.php';
        synthRuntimeBootstrap(dirname(__DIR__).DIRECTORY_SEPARATOR,
            ['run_db_updates' => false, 'throw_db_connection_errors' => true]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
    }
    $songs = new SongAuthoring(new AceStepMusicDriver());
    echo json_encode($songs->run(array_slice($argv, 1), $input, $started), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $error) {
    // Never print provider responses, lyrics or stack traces.
    fwrite(STDERR, "Song command failed. Check the performer directory, consent, digest and local music service.\n");
    exit(1);
}
