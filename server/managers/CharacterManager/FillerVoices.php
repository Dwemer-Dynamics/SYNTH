<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use DomainException;
use Synth\Bootstrap;
use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\TtsFiller;
use Synth\Drivers\Tts\ProfileSpeechDriver;
use Synth\Drivers\Tts\SpeechAudio;
use Synth\Managers\TtsStudio\VoiceSampleStore;

final class FillerVoices
{
    private const ROOT = __DIR__.'/../..';

    /** Only the explicit generation action may capture a speech plan or contact a driver. */
    public static function studio(array $input): array
    {
        $action = $input['action'] ?? null;
        if ($input === []) {
            $save = AiQuest::loadedSession()['playthrough_id'] ?? '';
            return TtsFiller::library() + ['actors' => $save === '' ? [] : TtsFiller::actors($save)];
        }
        if (in_array($action, ['add', 'edit', 'toggle', 'delete'], true)) {
            self::fields($input, ['action', 'id', 'revision', 'value']);
            TtsFiller::save($input);
            return TtsFiller::library();
        }
        if (!in_array($action, ['inspect', 'preview', 'generate'], true)) {
            throw new DomainException('invalid_input');
        }
        self::fields($input, $action === 'inspect' ? ['action', 'npc'] : ['action', 'npc', 'id', 'revision', 'binding']);
        $npc = $input['npc'];
        if (!is_int($npc) || $npc <= 0 || $npc > 2147483647) {
            throw new DomainException('invalid_input');
        }
        $bank = self::bank($npc);
        $lines = TtsFiller::library()['lines'];
        if ($action === 'inspect') {
            return ['binding' => $bank['binding'], 'driver' => $bank['settings']['TTSFUNCTION'], 'lines' => $lines,
                'ready' => array_values(array_map('intval', array_column(array_filter($lines,
                    static fn(array $row): bool => $row['enabled'] && self::audio($bank, $row) !== null), 'id')))];
        }
        $row = self::selected($bank, $lines, $input);
        if ($action === 'preview') {
            $bytes = self::audio($bank, $row) ?? throw new DomainException('cache_miss');
            return ['audio' => base64_encode($bytes)];
        }

        $dir = self::ROOT.'/data/tmp';
        $dir = is_dir($dir) && is_writable($dir) ? $dir : sys_get_temp_dir();
        $lock = @fopen($dir.'/synth-voice-preview.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new DomainException('busy');
        }
        try {
            if (self::audio($bank, $row) === null) {
                @set_time_limit(45);
                @ini_set('default_socket_timeout', '20');
                self::generate($bank, $row);
            }
            $fresh = self::bank($npc);
            self::selected($fresh, TtsFiller::library()['lines'], $input);
            if (self::audio($fresh, $row) === null) {
                throw new DomainException('clip_unusable');
            }
            return ['ready' => true];
        } finally {
            fclose($lock);
        }
    }

    private static function fields(array $input, array $keys): void
    {
        if (count($input) !== count($keys) || array_diff(array_keys($input), $keys)) {
            throw new DomainException('invalid_input');
        }
    }

    private static function selected(array $bank, array $lines, array $input): array
    {
        if ($bank['binding'] === $input['binding']) {
            foreach ($lines as $row) {
                if ((int) $row['id'] === $input['id'] && (int) $row['revision'] === $input['revision'] && $row['enabled']) {
                    return $row;
                }
            }
        }
        throw new DomainException('filler_changed');
    }

    /** Resolve locally. Only a profile-backed sample can be verified without provider discovery. */
    public static function bank(int $npc): array
    {
        $session = AiQuest::loadedSession();
        $save = $session['playthrough_id'] ?? '';
        $actor = $save === '' ? null : (TtsFiller::actors($save, $npc)[0] ?? null);
        if (!$actor) {
            throw new DomainException('actor_missing');
        }
        require_once self::ROOT.'/managers/TtsStudio/Native/synth_tts_plan.php';
        if (!VoiceSampleStore::isValidId($actor['voiceid'] ?? null)
            || synth_tts_is_temporary_silent_voice($actor['voiceid'])) {
            throw new DomainException('voice_missing');
        }
        $profile = ['id' => $actor['profile_id'], 'tts_connector_id' => $actor['tts_connector_id']];
        $settings = ProfileSpeechDriver::profileSettings($actor, $profile, [
            'LANG_LLM_XTTS' => Bootstrap::config('LANG_LLM_XTTS') ?? false,
            'TTS_FFMPEG_FILTERS' => Bootstrap::config('TTS_FFMPEG_FILTERS') ?? [],
        ]);
        $sample = $settings['TTS_NPC_RESOLVED_VOICE_SAMPLE'] ?? '';
        if (!in_array($settings['TTSFUNCTION'] ?? '', ['xtts-fastapi', 'pockettts', 'chatterbox'], true)
            || $sample === '' || $sample !== ($settings['PATCH_OVERRIDE_VOICE'] ?? null)
            || !in_array(dirname($sample), synth_voice_clone_dirs(dirname(__DIR__, 2)), true)
            || is_link($sample) || !is_file($sample) || !($digest = hash_file('sha256', $sample))
            || synth_tts_is_temporary_silent_voice($settings['TTS_NPC_RESOLVED_VOICE'] ?? '')
            || ($settings['TTS_NPC_RESOLVED_VOICE'] ?? '') !== $actor['voiceid']
            || synth_resolve_voice_clone_wav($actor['voiceid'], ['sync_sample' => false, 'allow_game_scan' => false]) !== $sample || AiQuest::loadedSession() !== $session) {
            throw new DomainException('voice_missing');
        }
        // Pin the resolved choice. Never let a missing sample switch to another voice during generation.
        unset($settings['TTS_NPC_FALLBACK_VOICE'], $settings['SYNTH_CORE_CURRENT_NPC_DATA'], $settings['SYNTH_CORE_CURRENT_PROFILE_DATA']);
        $owner = array_intersect_key($actor, array_flip(['id', 'actor_identity_id', 'profile_id', 'npc_name', 'form_id', 'origin_plugin', 'playthrough_id']));
        $identity = hash('sha256', serialize([$owner, $settings, $digest]));
        $binding = hash('sha256', serialize([$identity, $session]));
        return compact('owner', 'settings', 'digest', 'identity', 'binding');
    }

    public static function seed(array $bank, array $row): string
    {
        return 'synth.filler.v1.'.hash('sha256', $bank['identity']."\n".$row['line']);
    }

    /** Only read the server-computed cache key, with the same WAV checks as speech. */
    public static function audio(array $bank, array $row): ?string
    {
        $path = self::ROOT.'/soundcache/'.md5(self::seed($bank, $row)).'.wav';
        clearstatcache(true, $path);
        $info = VoiceSampleStore::wavInfo($path);
        if (!$info || $info['data_bytes'] > 3 * $info['rate'] * $info['channels'] * intdiv($info['bits'], 8) || filesize($path) > 2097152) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, 2097153);
        return is_string($bytes) && strlen($bytes) <= 2097152 && SpeechAudio::bytesUsable($bytes) ? $bytes : null;
    }

    private static function generate(array $bank, array $row): void
    {
        require_once self::ROOT.'/managers/TtsStudio/Native/chat_tts.php';
        $root = dirname(__DIR__, 2);
        $text = $row['line'];
        $speaker = $bank['owner']['npc_name'];
        $plan = synth_capture_tts_plan($root, $speaker, $text, 'default', $text, $bank['settings'], $bank['owner']);
        $voice = $bank['settings']['PATCH_OVERRIDE_VOICE'];
        if (empty($plan['portable']) || ($plan['samples'][$voice]['sha256'] ?? null) !== $bank['digest']) {
            throw new DomainException('voice_missing');
        }
        $seed = self::seed($bank, $row);
        $directory = $root.'/soundcache';
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new DomainException('clip_unusable');
        }
        ob_start();
        try {
            synth_with_tts_plan($plan, $plan['cache_seed'], $speaker, $root,
                static fn() => callConfiguredTts($text, 'default', $seed));
        } finally {
            ob_end_clean();
        }
    }
}
