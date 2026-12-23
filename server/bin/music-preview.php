#!/usr/bin/env php
<?php

/** Local operator music preview and authorised voice cloning CLI. Creates no game turn or NPC history. */
declare(strict_types=1);

use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\Music\MusicProvider;
use Synth\Managers\Music\SongPerformance;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$clone = $argc === 4 && ($argv[1] ?? '') === '--clone-authorised-wav';
$generate = $argc === 3 && ($argv[1] ?? '') === '--generate' && trim((string) ($argv[2] ?? '')) !== '';
if (!$clone && !$generate) {
    fwrite(STDERR, "Usage: php bin/music-preview.php --clone-authorised-wav 'voice name' /path/to/sample.wav (uploads to ElevenLabs and creates an account voice)\n");
    fwrite(STDERR, "Usage: php bin/music-preview.php --generate 'public song topic' (may use provider credits)\n");
    exit(2);
}

$enginePath = dirname(__DIR__) . DIRECTORY_SEPARATOR;
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';

try {
    \Synth\Bootstrap::set('ENGINE_PATH', $enginePath);
    synthRuntimeBootstrap($enginePath, [
        'rotate_logs' => false,
        'load_general_settings' => true,
        'load_stt_connector' => false,
        'load_tts_connector' => false,
        'load_player_name' => false,
        'seed_narrator' => false,
    ]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());

    if ($clone) {
        $provider = new MusicProvider('eleven', '', static fn (): bool => false);
        $voice = $provider->cloneAuthorisedWav((string) $argv[2], (string) $argv[3]);
        echo 'ElevenLabs voice ID: ' . $voice['voice_id'] . PHP_EOL;
        if (($voice['requires_verification'] ?? true) === true) {
            echo 'Complete verification in ElevenLabs before assigning this voice.' . PHP_EOL;
        }
        exit(0);
    }

    $config = ConfigManager::shared();
    $connectorId = (int) $config->effective('MUSIC_CONNECTOR_ID');
    if ($connectorId <= 0) {
        throw new RuntimeException('No music preset selected in Global Settings.');
    }
    $song = SongPerformance::prepare(
        musicId: $connectorId,
        topic: trim((string) $argv[2]),
        playthrough: 'admin-preview',
        npcId: 0,
        performerName: 'Musician',
        llmConnectorId: null,
        requestId: 'music-' . bin2hex(random_bytes(12)),
        cancelled: static fn (): bool => false,
        config: $config
    );
    echo $song['audio']['audio_path'] . PHP_EOL;
    exit(0);
} catch (Throwable) {
    if ($clone) {
        fwrite(STDERR, "Could not confirm voice creation. Check ElevenLabs before retrying, then check the global key and WAV file.\n");
        exit(1);
    }
    fwrite(STDERR, "Preview unavailable. Check the music preset, global key, dialogue model, limits and ffmpeg.\n");
    exit(1);
}
