<?php

// Manage a placed actor's repertoire from a trusted operator shell only.
declare(strict_types=1);

use Synth\Drivers\Tts\Drivers\AceStepMusicDriver;
use Synth\Managers\DialogueManager\SongAuthoring;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__).'/managers/ListenerManager/Native/synth_ingress.php';
require_once dirname(__DIR__).'/core/contracts/dialogue.php';

try {
    $input = ($argv[1] ?? '') === 'generate' ? stream_get_contents(STDIN, 16385) : '';
    if (!is_string($input) || strlen($input) > 16384) {
        throw new RuntimeException('Invalid song input');
    }
    $songs = new SongAuthoring(new AceStepMusicDriver());
    echo json_encode($songs->run(array_slice($argv, 1), $input), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $error) {
    // Never print provider responses, lyrics or stack traces.
    fwrite(STDERR, "Song command failed. Check the performer directory, consent, digest and local music service.\n");
    exit(1);
}
