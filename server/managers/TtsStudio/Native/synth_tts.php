<?php

require_once dirname(__DIR__, 3).'/lib' . '/../lib/autoload.php';
require_once dirname(__DIR__, 3).'/lib' . DIRECTORY_SEPARATOR . "runtime_bootstrap.php";
require_once __DIR__ . DIRECTORY_SEPARATOR . "voice_clone_resolver.php";
require_once dirname(__DIR__, 3).'/lib/legacy_logger.php';

function synth_tts_cache_seed(string $root, string $speaker, string $text, ?array $canonicalActor = null): string
{
    $speaker = trim($speaker);
    $text = trim($text);
    $ttsFunction = trim(strval(\Synth\Bootstrap::config("TTSFUNCTION") ?? ''));
    $voice = '';

    try {
        if (!\Synth\Bootstrap::has('TTSFUNCTION')) {
            synthRuntimeBootstrapIfNeeded($root, [
                'load_tts_connector' => true,
                'run_db_updates' => false,
                'load_general_settings' => true,
            ]);
            $ttsFunction = trim(strval(\Synth\Bootstrap::config("TTSFUNCTION") ?? ''));
        }

        $currentSpeaker = trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? ''));
        if ($canonicalActor === null && $speaker !== '' && $currentSpeaker !== '' && strcasecmp($speaker, $currentSpeaker) === 0) {
            $voice = trim(strval(\Synth\Bootstrap::config("PATCH_OVERRIDE_VOICE") ?? ''));
            if ($voice === '') {
                $voice = trim(strval(\Synth\Bootstrap::config("TTS_NPC_RESOLVED_VOICE_SAMPLE") ?? ''));
            }
            if ($voice === '') {
                $voice = trim(strval(\Synth\Bootstrap::config("TTS_NPC_RESOLVED_VOICE") ?? ''));
            }
        }

        $db = \Synth\Bootstrap::db() ?? null;
        if ($voice === '' && is_object($db)) {
            $voiceData = synth_tts_load_npc_voice_data($db, $speaker, $canonicalActor);
            $voice = trim(strval($voiceData['voiceid'] ?? ''));
            if ($voice !== '') {
                $streaming = function_exists('synth_response_stream_requested')
                    ? synth_response_stream_requested()
                    : (function_exists('synth_json_streaming_enabled') && synth_json_streaming_enabled());
                if (!$streaming) {
                    $voice = synth_resolve_tts_voice_reference($voice, [
                        'root' => $root,
                        'actor_name' => $canonicalActor===null ? $speaker : '',
                        'voice_name' => $voiceData['voice_name'] ?? '',
                        'voice_formid' => $voiceData['voice_formid'] ?? '',
                    ]);
                }
            }
        }
    } catch (Throwable $e) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'SYNTH TTS', "Could not resolve cache voice for {$speaker}: " . $e->getMessage());
    }

    $sample = $voice !== '' ? synth_resolve_voice_clone_wav($voice, [
        'root' => $root, 'sync_sample' => false, 'allow_game_scan' => false,
    ]) : '';
    $sampleHash = is_file($sample) ? (hash_file('sha256', $sample) ?: '') : '';
    return "synth.tts.v5\n" . $ttsFunction . "\n" . $speaker . "\n" . $voice . "\n" . $sampleHash . "\n" . $text
        . synth_tts_actor_seed($canonicalActor);
}

// Placed-character component of a cache identity; empty for legacy name-only callers.
function synth_tts_actor_seed(?array $canonicalActor): string
{
    return $canonicalActor===null ? '' : "\nactor:".hash('sha256',json_encode([
        strtoupper($canonicalActor['form_id'] ?? ''),strtolower($canonicalActor['origin_plugin'] ?? ''),
        $canonicalActor['playthrough_id'] ?? ''],JSON_THROW_ON_ERROR));
}

function synth_tts_cache_key(string $root, string $speaker, string $text, ?array $canonicalActor = null): string
{
    return md5(synth_tts_cache_seed($root, $speaker, $text, $canonicalActor));
}

function synth_tts_soundcache_path(string $root, string $speaker, string $text): string
{
    return $root . DIRECTORY_SEPARATOR . "soundcache" . DIRECTORY_SEPARATOR . synth_tts_cache_key($root, $speaker, $text) . ".wav";
}

function synth_tts_is_temporary_silent_voice(string $voiceId, string $voiceName = ''): bool
{
    if (function_exists('synth_is_temporary_silent_voice')) {
        return synth_is_temporary_silent_voice($voiceId, $voiceName);
    }

    $voiceKey = strtolower(preg_replace('/[^a-z0-9]+/i', '', $voiceId . ' ' . $voiceName));
    if ($voiceKey === '') {
        return false;
    }

    return str_contains($voiceKey, 'nodialogue') ||
        str_contains($voiceKey, 'donotrecord') ||
        str_contains($voiceKey, 'nvdlec01femaleunquenodialogue') ||
        str_contains($voiceKey, 'nvdlc01femaleunquenodialogue');
}

function synth_tts_find_actor_voiceid_from_local_samples(string $speaker): string
{
    $speakerKey = function_exists('synth_voice_clone_normalize_key')
        ? synth_voice_clone_normalize_key($speaker)
        : strtolower(preg_replace('/[^a-z0-9]+/i', '', $speaker));
    if ($speakerKey === '' || strlen($speakerKey) < 4) {
        return '';
    }

    $voiceDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'voices';
    if (!is_dir($voiceDir)) {
        return '';
    }

    $matches = [];
    foreach (glob($voiceDir . DIRECTORY_SEPARATOR . '*.wav') ?: [] as $path) {
        if (!is_file($path) || @filesize($path) <= 44) {
            continue;
        }
        $voiceId = pathinfo($path, PATHINFO_FILENAME);
        $voiceKey = function_exists('synth_voice_clone_normalize_key')
            ? synth_voice_clone_normalize_key($voiceId)
            : strtolower(preg_replace('/[^a-z0-9]+/i', '', $voiceId));
        if ($voiceKey !== '' && str_contains($voiceKey, $speakerKey)) {
            $matches[$voiceId] = true;
        }
    }

    return count($matches) === 1 ? (string)array_key_first($matches) : '';
}

function synth_tts_load_npc_voice(object $db, string $speaker): string
{
    $voiceData = synth_tts_load_npc_voice_data($db, $speaker);
    return trim(strval($voiceData['voiceid'] ?? ''));
}

function synth_tts_load_npc_voice_data(object $db, string $speaker, ?array $canonicalActor = null): array
{
    if ($speaker === '' || !method_exists($db, 'fetchOne')) {
        return [];
    }

    if ($canonicalActor !== null) {
        if (!method_exists($db,'escapeLiteral') || !is_string($canonicalActor['form_id'] ?? null)
            || preg_match('/^0x[0-9a-f]{8}$/Di',$canonicalActor['form_id'])!==1
            || strtoupper($canonicalActor['form_id'])==='0X00000000'
            || !is_string($canonicalActor['origin_plugin'] ?? null) || strlen($canonicalActor['origin_plugin'])>255
            || str_contains($canonicalActor['origin_plugin'],"\0") || preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#Di',$canonicalActor['origin_plugin'])!==1
            || !is_string($canonicalActor['playthrough_id'] ?? null) || $canonicalActor['playthrough_id']===''
            || strlen($canonicalActor['playthrough_id'])>128 || str_contains($canonicalActor['playthrough_id'],"\0")
            || preg_match('//u',$canonicalActor['playthrough_id'])!==1) return [];
        $row=\Synth\Core\DbManager\Dao\NpcDao::current($db)->voiceByActor($canonicalActor['form_id'],$canonicalActor['origin_plugin'],$canonicalActor['playthrough_id']);
    } else {
        $row = \Synth\Core\DbManager\Dao\NpcDao::current($db)->voiceByName($speaker);
    }
    if (!is_array($row)) {
        return [];
    }

    $voiceData = [
        'voiceid' => trim(strval($row['voiceid'] ?? '')),
        'voice_name' => '',
        'voice_formid' => '',
    ];

    $extended = $row['extended_data'] ?? null;
    if (is_string($extended) && trim($extended) !== '') {
        $decoded = json_decode($extended, true);
        $extended = is_array($decoded) ? $decoded : [];
    }

    if (is_array($extended)) {
        $metadata = $extended['voice_metadata'] ?? [];
        if (is_array($metadata)) {
            $voiceData['voice_name'] = trim(strval($metadata['voice_name'] ?? ''));
            $voiceData['voice_formid'] = trim(strval($metadata['voice_formid'] ?? ''));
            if ($voiceData['voiceid'] === '') {
                $voiceData['voiceid'] = trim(strval($metadata['voiceid'] ?? $metadata['voice_id'] ?? ''));
            }
        }
    }

    if (synth_tts_is_temporary_silent_voice($voiceData['voiceid'], $voiceData['voice_name'])) {
        $voiceData['voiceid'] = '';
        $voiceData['voice_name'] = '';
        $voiceData['voice_formid'] = '';
    }

    if ($voiceData['voiceid'] === '' && $canonicalActor === null) {
        $fallbackVoiceId = synth_tts_find_actor_voiceid_from_local_samples($speaker);
        if ($fallbackVoiceId !== '') {
            $voiceData['voiceid'] = $fallbackVoiceId;
        }
    }

    return $voiceData;
}

function synth_tts_generate_for_response(string $root, string $speaker, string $text, ?array $canonicalActor = null): bool
{
    $text = trim($text);
    if ($text === '') {
        return false;
    }

    $phaseName = "npc_tts_direct:" . substr(md5($speaker . "|" . $text), 0, 8);
    $oldName = \Synth\Bootstrap::config("SYNTH_NAME") ?? null;
    $oldVoice = \Synth\Bootstrap::config("PATCH_OVERRIDE_VOICE") ?? null;
    $hadName = \Synth\Bootstrap::exists('SYNTH_NAME');
    $hadVoice = \Synth\Bootstrap::exists('PATCH_OVERRIDE_VOICE');
    $canonicalKeys=['SYNTH_CORE_CURRENT_NPC_DATA','SYNTH_CORE_CURRENT_PROFILE_DATA','SYNTH_SPEECH_ROLE',
        'TTS_NPC_RESOLVED_VOICE','TTS_NPC_RESOLVED_VOICE_SAMPLE','TTS_NPC_ORIGINAL_VOICE','TTS_NPC_FALLBACK_VOICE',
        'PATCH_OVERRIDE_VOICE_ID','SYNTH_ACTIVE_TTS_PLAN','LAST_LLM_RESPONSE','TTS_FALLBACK_FNCT'];
    $canonicalSaved=[];
    if ($canonicalActor!==null)foreach($canonicalKeys as $key) {
        $canonicalSaved[$key]=[\Synth\Bootstrap::exists($key),\Synth\Bootstrap::config($key)??null];\Synth\Bootstrap::forget($key);
    }
    Logger::phaseStart($phaseName, [
        "speaker" => $speaker,
        "chars" => strlen($text),
    ]);

    try {
        synthRuntimeBootstrapIfNeeded($root, [
            'load_tts_connector' => true,
            'run_db_updates' => false,
            'load_general_settings' => true,
        ]);

        require_once $root . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "chat_helper_functions.php";

        if (!\Synth\Bootstrap::has('TTS_FFMPEG_FILTERS') || !is_array(\Synth\Bootstrap::config("TTS_FFMPEG_FILTERS"))) {
            \Synth\Bootstrap::set('TTS_FFMPEG_FILTERS', []);
        }

        \Synth\Bootstrap::set('SYNTH_NAME', $speaker);
        if ($canonicalActor!==null) \Synth\Bootstrap::set('SYNTH_SPEECH_ROLE', 'npc');

        $canonicalVoice=null;
        if ($canonicalActor!==null) {
            $db=\Synth\Bootstrap::db()??null;
            $canonicalVoice=is_object($db)?synth_tts_load_npc_voice_data($db,$speaker,$canonicalActor):[];
            if (trim(strval($canonicalVoice['voiceid']??''))==='') return false;
        }

        $cacheSeed = synth_tts_cache_seed($root, $speaker, $text, $canonicalActor);
        $cacheKey = md5($cacheSeed);
        $cachePath = $root . DIRECTORY_SEPARATOR . "soundcache" . DIRECTORY_SEPARATOR . $cacheKey . ".wav";
        $cacheReady = is_file($cachePath) && filesize($cachePath) > 44;

        if (!$cacheReady) {
            $db = \Synth\Bootstrap::db() ?? null;
            if (is_object($db)) {
                $voiceData = $canonicalVoice ?? synth_tts_load_npc_voice_data($db, $speaker, $canonicalActor);
                $voice = trim(strval($voiceData['voiceid'] ?? ''));
                if ($voice !== '') {
                    \Synth\Bootstrap::set('PATCH_OVERRIDE_VOICE', synth_resolve_tts_voice_reference($voice, [
                        'root' => $root,
                        'actor_name' => $canonicalActor===null ? $speaker : '',
                        'voice_name' => $voiceData['voice_name'] ?? '',
                        'voice_formid' => $voiceData['voice_formid'] ?? '',
                    ]));
                } elseif ($canonicalActor !== null) {
                    \Synth\Bootstrap::forget('PATCH_OVERRIDE_VOICE');
                }
            }

            if ($canonicalActor!==null) {
                // The existing immutable plan prevents provider-time name/profile lookups.
                // Only this exact canonical row's voice may cross the generation boundary.
                require_once __DIR__.'/synth_tts_plan.php';
                $plan=synth_capture_tts_plan($root,$speaker,$text,'default');
                $result=synth_with_tts_plan($plan,$plan['cache_seed'],$speaker,$root,
                    static fn()=>callConfiguredTts($text,'default',$cacheSeed));
            } else $result = callConfiguredTts($text, "default", $cacheSeed);
        } else {
            $result = $cachePath;
        }

        $ok = is_file($cachePath) && filesize($cachePath) > 44;
        if (!$ok) {
            Logger::warn("[SYNTH TTS] TTS generation did not create expected WAV" . Logger::formatContext([
                "speaker" => $speaker,
                "result" => strval($result),
                "cache_path" => $cachePath,
            ]));
        }

        Logger::phaseEnd($phaseName, [
            "status" => $ok ? "ok" : "failed",
            "speaker" => $speaker,
            "connector" => \Synth\Bootstrap::config("TTSFUNCTION") ?? "",
            "cache_ready_before" => $cacheReady ? "true" : "false",
            "cache_path" => $cachePath,
        ], $ok ? "info" : "warn");

        return $ok;
    } catch (Throwable $e) {
        if ($e instanceof SYNTHProtocolCancelled) throw $e;
        Logger::error("[SYNTH TTS] TTS generation failed" . Logger::formatContext([
            "speaker" => $speaker,
            "error" => $e->getMessage(),
        ]));
        Logger::phaseEnd($phaseName, [
            "status" => "error",
            "speaker" => $speaker,
            "error" => $e->getMessage(),
        ], "error");
        return false;
    } finally {
        // Restore temporary speaker overrides on success, provider failure and cancellation.
        if ($hadName) \Synth\Bootstrap::set('SYNTH_NAME', $oldName);
        else \Synth\Bootstrap::forget('SYNTH_NAME');
        if ($hadVoice) \Synth\Bootstrap::set('PATCH_OVERRIDE_VOICE', $oldVoice);
        else \Synth\Bootstrap::forget('PATCH_OVERRIDE_VOICE');
        foreach($canonicalSaved as $key=>[$exists,$value]) {
            if($exists)\Synth\Bootstrap::set($key, $value);else \Synth\Bootstrap::forget($key);
        }
    }
}

?>
