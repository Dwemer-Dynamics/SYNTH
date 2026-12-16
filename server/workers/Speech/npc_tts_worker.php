<?php

use Synth\Drivers\Tts\SpeechStorage;

require_once __DIR__ . '/../../lib/autoload.php';
error_reporting(E_ALL);
ini_set("display_errors", "0");
ini_set("log_errors", "1");

$jobPath = strval($argv[1] ?? "");
if ($jobPath === "" || !is_file($jobPath)) {
    exit(1);
}

$job = json_decode((string)@file_get_contents($jobPath), true);
if (!is_array($job)) {
    exit(1);
}

$root = dirname(__DIR__, 2);
$path = $root . DIRECTORY_SEPARATOR;
require_once $path . 'managers/MessageHandler/Native/synth_protocol_state.php';
// Native five-provider jobs must be admitted and leased in PostgreSQL. Never
// resurrect an old file envelope after cutover or delete its recovery evidence.
$owner = $job['protocol_event'] ?? [];
$driver = $job['tts_plan']['inputs']['TTSFUNCTION'] ?? $job['tts_function'] ?? '';
if (is_array($owner) && synth_protocol_owns_dialogue_turn($owner)
    && in_array($driver, ['xtts-fastapi', 'chatterbox', 'pockettts', 'cartesia', 'inworld'], true)) {
    \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'SYNTH TTS', 'Legacy native speech job retained; durable admission required.');
    exit(0);
}
// Only attempt envelopes in this server's job directory are disposable. Old job
// files are retained for explicit recovery; never unlink a path from their payload.
$ownedAttempt = realpath(dirname($jobPath)) === realpath($root . '/data/tmp/npc_tts_jobs')
    && !is_link($jobPath)
    && preg_match('/^[a-f0-9]{32}(?:-[a-f0-9]{24})?-attempt-[a-f0-9]{32}\.json$/D', basename($jobPath)) === 1;

$speaker = trim(strval($job["speaker"] ?? ""));
$text = trim(strval($job["text"] ?? ""));
$mood = trim(strval($job["mood"] ?? "default"));
$cacheSeed = trim(strval($job["cache_seed"] ?? ($job["cache_key"] ?? "")));
$cacheKey = trim(strval($job["cache_key"] ?? ""));

if ($speaker === "" || $text === "" || $cacheSeed === "") {
    if ($ownedAttempt) @unlink($jobPath);
    exit(0);
}

\Synth\Bootstrap::set('ENGINE_PATH', $path);
\Synth\Bootstrap::set('SYNTH_RESPONSE_FORMAT', "json");
\Synth\Bootstrap::set('SYNTH_RESPONSE_STREAMING', false);
\Synth\Bootstrap::set('SYNTH_GAME_ID', "fo4");
\Synth\Bootstrap::set('SYNTH_WORLD_NAME', "Commonwealth");
\Synth\Bootstrap::set('SYNTH_NAME', $speaker);
\Synth\Bootstrap::set('TTS_FFMPEG_FILTERS', []);
\Synth\Bootstrap::set('AUDIT_RUNID_REQUEST', "npc_tts_worker");
\Synth\Bootstrap::set('gameRequest', [
    "npc_tts_worker",
    strval(time()),
    strval(time()),
    $speaker . ": " . $text,
]);

require_once($path . "lib" . DIRECTORY_SEPARATOR . "runtime_bootstrap.php");
require_once($path . "managers/MessageHandler/Native/response.php");
require_once($path . "managers/MessageHandler/Native/synth_protocol_state.php");
require_once($path . "managers/ServerStatus/Native/auditing.php");
require_once($path . "lib/legacy_logger.php");
require_once($path . "managers/TtsStudio/Native/synth_tts.php");
require_once($path . "managers/TtsStudio/Native/npc_tts_status.php");
require_once($path . "lib" . DIRECTORY_SEPARATOR . "chat_helper_functions.php");
require_once($path . "managers/TtsStudio/Native/synth_tts_plan.php");

if (synth_npc_tts_status_key($cacheKey) === "") {
    $cacheKey = md5($cacheSeed);
}

$cacheLocked = false;
$failurePublished = null;
try {
    if (class_exists("Logger")) {
        $requestId = trim(strval($job["request_id"] ?? ""));
        if ($requestId !== "") {
            Logger::setRequestId($requestId);
        } else {
            Logger::bootstrapRequestId("npc_tts_worker");
        }
    }

    synthRuntimeBootstrap($path, [
        "load_general_settings" => true,
        "load_stt_connector" => false,
        "load_tts_connector" => true,
        "load_player_name" => true,
        "load_narrator" => false,
        "run_db_updates" => false,
    ]);
    if (is_array($job['protocol_event'] ?? null)) {
        \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $job['protocol_event']]);
        \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
        synth_protocol_assert_request_active();
    }

    $ttsPlan = $job['tts_plan'] ?? null;
    if ($ttsPlan !== null) {
        if (!is_array($ttsPlan) || empty($ttsPlan['portable'])) throw new RuntimeException('Nonportable queued speech plan');
        synth_validate_tts_plan($ttsPlan, $cacheSeed, $speaker, $root);
        if (!hash_equals(md5($cacheSeed), $cacheKey)) throw new RuntimeException('Queued speech cache identity mismatch');
        if (($ttsPlan['text'] ?? null) !== $text || ($ttsPlan['mood'] ?? null) !== $mood) {
            throw new RuntimeException('Queued speech content does not match its plan');
        }
    }
    if ($ttsPlan === null && !empty($job["connector_data"]) && is_array($job["connector_data"])) {
        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $connector->setOldGlobals($job["connector_data"]);
    }
    if ($ttsPlan === null && !empty($job["profile_data"]) && is_array($job["profile_data"])) {
        $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
        $profile->setOldGlobals($job["profile_data"]);
    }
    if ($ttsPlan === null && !empty($job["npc_data"]) && is_array($job["npc_data"])) {
        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $job["npc_data"]);
        \Synth\Bootstrap::set('SYNTH_NAME', trim(strval($job["npc_data"]["npc_name"] ?? $speaker)));
        if (\Synth\Bootstrap::config("SYNTH_NAME") === "") {
            \Synth\Bootstrap::set('SYNTH_NAME', $speaker);
        }
        $npcMaster->setOldGlobalsFromCurrentNpcData($job["npc_data"], true);
    }
    if (trim(strval($job["tts_function"] ?? "")) !== "") {
        \Synth\Bootstrap::set('TTSFUNCTION', trim(strval($job["tts_function"])));
    }

    $correlation = [
        'request_id' => $job['request_id'] ?? '',
        'turn_id' => $job['turn_id'] ?? '',
        'utterance_id' => $job['utterance_id'] ?? '',
        'generation' => $job['generation'] ?? null,
        'speaker_identity_id' => $job['speaker_identity_id'] ?? null,
    ];
    $statusMetadata = array_merge($correlation, [
        'speaker_identity' => $job['speaker_identity'] ?? null,
        'speaker' => \Synth\Bootstrap::config('SYNTH_NAME') ?? $speaker,
    ]);

    $cachePath = $path . "soundcache" . DIRECTORY_SEPARATOR . $cacheKey . ".wav";
    // Per-turn jobs can share media: serialize generation/publication without holding a DB lock.
    $lockDeadline = hrtime(true) + 60_000_000_000;
    while (!SpeechStorage::tryLockCache($cacheKey, $root)) {
        synth_protocol_assert_request_active();
        if (hrtime(true) >= $lockDeadline) throw new RuntimeException('Shared speech cache lock timed out');
        usleep(50000);
    }
    $cacheLocked = true;
    synth_protocol_assert_request_active();
    if ($correlation['utterance_id'] !== ''
        && !SpeechStorage::writeStatus($cacheKey, 'pending', $statusMetadata, $root,
            claimLegacy: (string)($job['reservation_id'] ?? ''))) {
        synth_protocol_assert_request_active();
        // A newer reservation has its own producer. Do not synthesize or publish a failure for it.
        return;
    }
    clearstatcache(true, $cachePath);
    if (is_file($cachePath) && filesize($cachePath) > 44) {
        if (synth_register_npc_tts_media($cacheKey, \Synth\Bootstrap::db() ?? null, $correlation, $root, $statusMetadata) !== null) {
            Logger::debug("[TTS] NPC deferred worker found existing cache" . Logger::formatContext([
                "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? $speaker,
                "cache_key" => $cacheKey,
            ]));
        } else {
            $failurePublished = synth_write_npc_tts_status($cacheKey, "failed", array_merge($statusMetadata, [
                'reason' => 'media_publication_failed',
            ]), $root);
        }
    } else {
        $phaseName = "npc_tts_worker:" . substr(md5($speaker . "|" . $cacheKey), 0, 8);
        Logger::phaseStart($phaseName, [
            "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? $speaker,
            "connector" => \Synth\Bootstrap::config("TTSFUNCTION") ?? "",
            "cache_key" => $cacheKey,
            "chars" => strlen($text),
        ]);

        $ttsOutput = synth_call_planned_npc_tts($ttsPlan, $text, $ttsPlan !== null ? $mood : ($mood !== '' ? $mood : 'default'), $cacheSeed);

        synth_protocol_assert_request_active();
        $cacheReady = is_file($cachePath) && @filesize($cachePath) > 44;
        $published = $ttsOutput && $cacheReady
            ? synth_register_npc_tts_media($cacheKey, \Synth\Bootstrap::db() ?? null, $correlation, $root, array_merge($statusMetadata,['output'=>$ttsOutput]))
            : null;
        if ($published !== null) {
            Logger::phaseEnd($phaseName, [
                "status" => "ok",
                "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? $speaker,
                "output" => $ttsOutput,
            ], "info");
        } else {
            $failurePublished = synth_write_npc_tts_status($cacheKey, "failed", array_merge($statusMetadata, [
                "reason" => $ttsOutput
                    ? ($cacheReady ? "media_publication_failed" : "expected_wav_missing")
                    : "generation_failed",
            ]), $root);
            Logger::phaseEnd($phaseName, [
                "status" => "failed",
                "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? $speaker,
                "cache_key" => $cacheKey,
            ], "warn");
        }
    }
} catch (SYNTHProtocolCancelled $e) {
    SpeechStorage::withdrawPending($cacheKey, (string)($job['utterance_id'] ?? ''), $root);
    Logger::info('[TTS] Discarded deferred work for a cancelled or superseded turn');
} catch (Throwable $e) {
    if (function_exists("synth_write_npc_tts_status") && $cacheKey !== "") {
        $failurePublished = synth_write_npc_tts_status($cacheKey, "failed", [
            "request_id" => $job['request_id'] ?? '',
            "turn_id" => $job['turn_id'] ?? '',
            "utterance_id" => $job['utterance_id'] ?? '',
            "generation" => $job['generation'] ?? null,
            "speaker_identity_id" => $job['speaker_identity_id'] ?? null,
            "speaker_identity" => $job['speaker_identity'] ?? null,
            "speaker" => $speaker,
            "reason" => "worker_exception",
            "error" => $e->getMessage(),
        ], $root);
    }
    if (class_exists("Logger")) {
        Logger::error("[TTS] NPC deferred worker failed: " . $e->getMessage());
    }
} finally {
    // A late cancellation can reject the failure write without throwing. Release only our pending line.
    if ($failurePublished === false) {
        SpeechStorage::withdrawPending($cacheKey, (string)($job['utterance_id'] ?? ''), $root);
    }
    if ($cacheLocked) SpeechStorage::unlockCache($cacheKey, $root);
    if ($ownedAttempt) @unlink($jobPath);
}

?>
