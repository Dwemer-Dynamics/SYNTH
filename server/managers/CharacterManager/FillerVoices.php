<?php

/** Manage Studio filler lines and cached previews for a selected NPC. */

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use DomainException;
use Synth\Bootstrap;
use Synth\Core\AdmittedTurn;
use Synth\Core\CharacterKey;
use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\RequestExecution;
use Synth\Core\Entities\System\TtsFiller;
use Synth\Drivers\Tts\ProfileSpeechDriver;
use Synth\Drivers\Tts\SpeechAudio;
use Synth\Managers\TtsStudio\VoiceSampleStore;

final class FillerVoices {
    private const ROOT = __DIR__.'/../..';

    /** Only the explicit generation action may capture a speech plan or contact a driver. */
    public static function studio(array $input): array {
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
            // A rejected file still occupies its shared speech key. Do not offer Generate again.
            $ready = [];
            $blocked = [];
            foreach ($lines as $line) {
                if (!$line['enabled']) {
                    continue;
                }
                $clip = self::clip($bank, $line);
                if (isset($clip['audio'])) {
                    $ready[] = (int) $line['id'];
                } elseif (isset($clip['error'])) {
                    $blocked[$line['id']] = $clip['error'];
                }
            }
            return ['binding' => $bank['binding'], 'driver' => $bank['settings']['TTSFUNCTION'],
                'lines' => $lines, 'ready' => $ready, 'blocked' => $blocked];
        }
        $row = self::selected($bank, $lines, $input);
        if ($action === 'preview') {
            $clip = self::clip($bank, $row);
            $bytes = $clip['audio'] ?? throw new DomainException($clip['error'] ?? 'cache_miss');
            return ['audio' => base64_encode($bytes)];
        }

        $dir = self::ROOT.'/data/tmp';
        $dir = is_dir($dir) && is_writable($dir) ? $dir : sys_get_temp_dir();
        $lock = @fopen($dir.'/synth-voice-preview.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new DomainException('busy');
        }
        try {
            $clip = self::clip($bank, $row);
            if (isset($clip['error'])) {
                throw new DomainException($clip['error']);
            }
            if ($clip === []) {
                @set_time_limit(45);
                @ini_set('default_socket_timeout', '20');
                self::generate($bank, $row);
            }
            $fresh = self::bank($npc);
            self::selected($fresh, TtsFiller::library()['lines'], $input);
            $clip = self::clip($fresh, $row);
            if (!isset($clip['audio'])) {
                throw new DomainException($clip['error'] ?? 'clip_unusable');
            }
            return ['ready' => true];
        } finally {
            fclose($lock);
        }
    }

    /** Reject missing or unexpected fields before dispatching a Studio action. */
    private static function fields(array $input, array $keys): void {
        if (count($input) !== count($keys) || array_diff(array_keys($input), $keys)) {
            throw new DomainException('invalid_input');
        }
    }

    /** A changed voice or disabled line invalidates an open preview. */
    private static function selected(array $bank, array $lines, array $input): array {
        if ($bank['binding'] === $input['binding']) {
            foreach ($lines as $row) {
                if ((int) $row['id'] === $input['id'] && (int) $row['revision'] === $input['revision'] && $row['enabled']) {
                    return $row;
                }
            }
        }
        throw new DomainException('filler_changed');
    }

    /** Require one exact filename across all roots searched by the legacy voice resolver. */
    private static function exactSample(string $voice): string {
        $key = synth_voice_clone_normalize_key($voice);
        $sample = null;
        // The resolver also indexes nested WAVs and ignores case and punctuation. Reject those collisions.
        foreach (synth_voice_clone_dirs(dirname(__DIR__, 2)) as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (strtolower($file->getExtension()) !== 'wav' || synth_voice_clone_normalize_key($file->getFilename()) !== $key) {
                    continue;
                }
                if ($sample !== null || $file->getPath() !== $dir || $file->getFilename() !== $voice.'.wav'
                    || $file->isLink() || !$file->isFile()) {
                    throw new DomainException('voice_missing');
                }
                $sample = $file->getPathname();
            }
        }
        return $sample ?? throw new DomainException('voice_missing');
    }

    /** Resolve locally. Only a profile-backed sample can be verified without provider discovery. */
    public static function bank(int $npc): array {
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
        $sample = self::exactSample($actor['voiceid']);
        $profile = ['id' => $actor['profile_id'], 'tts_connector_id' => $actor['tts_connector_id']];
        $settings = ProfileSpeechDriver::profileSettings($actor, $profile, [
            'LANG_LLM_XTTS' => Bootstrap::config('LANG_LLM_XTTS') ?? false,
            'TTS_FFMPEG_FILTERS' => Bootstrap::config('TTS_FFMPEG_FILTERS') ?? [],
        ]);
        if (!in_array($settings['TTSFUNCTION'] ?? '', ['xtts-fastapi', 'pockettts', 'chatterbox'], true)
            || $sample !== ($settings['TTS_NPC_RESOLVED_VOICE_SAMPLE'] ?? null) || $sample !== ($settings['PATCH_OVERRIDE_VOICE'] ?? null)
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

    /** Reuse a clip only for unchanged text and voice inputs. */
    public static function seed(array $bank, array $row): string {
        return 'synth.filler.v1.'.hash('sha256', $bank['identity']."\n".$row['line']);
    }

    /**
     * One internal cache probe for an admitted, plain /talk request. The caller supplies recent
     * line-text and audio SHA-256s and must still want silence filled. No reservation or playback authority.
     */
    public static function cachedForTurn(
        \SYNTHClaimedRequest $claim,
        AdmittedTurn $turn,
        int $id,
        int $revision,
        int $deadlineNs,
        array $recentDigests,
        callable $waiting
    ): ?string {
        $ticket = self::snapshot($claim, $turn);
        return $ticket ? self::readTicket($ticket, $id, $revision, $deadlineNs, $recentDigests, $waiting) : null;
    }

    // Only the admitted request can mint this internal snapshot. No cache IO on the dialogue lane.
    public static function snapshot(\SYNTHClaimedRequest $claim, AdmittedTurn $turn): ?array {
        $event = $claim->event;
        $character = $turn->character;
        $target = $turn->request->context['target'] ?? null;
        $type = $event['type'] ?? null;
        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : null;
        $isText = $type === 'input_text';
        $isVoice = $type === 'input_audio';
        $allowedPayloadKeys = $isVoice
            ? ['media' => true, 'conversation_id' => true, 'control' => true, 'name_candidates' => true,
               'rechat_roster' => true, 'performer_role' => true]
            : ['intent' => true, 'text' => true, 'conversation_id' => true, 'control' => true,
               'text_origin' => true, 'rechat_roster' => true, 'performer_role' => true];
        if ($event !== $turn->request->event || (!$isText && !$isVoice) || $payload === null
            || array_diff_key($payload, $allowedPayloadKeys)) {
            return null;
        }
        if (array_key_exists('control', $payload)) {
            $control = $payload['control'];
            if (!is_array($control)
                || !isset($control['mode']) || !is_string($control['mode'])
                || !in_array($control['mode'], ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)
                || (array_key_exists('audience', $control) && $control['audience'] !== 'normal')) {
                return null;
            }
        }
        if ($isText) {
            $intent = $payload['intent'] ?? null;
            if (($intent !== null && $intent !== 'conversation' && $intent !== 'unmarked')
                || !is_string($payload['text'] ?? null) || trim($payload['text']) === '') {
                return null;
            }
        } else {
            $media = $payload['media'] ?? null;
            if (!is_array($media)
                || !is_string($media['content_type'] ?? null)
                || !in_array($media['content_type'], ['audio/wav', 'audio/ogg'], true)
                || !is_int($media['size'] ?? null) || $media['size'] < 1) {
                return null;
            }
            if (array_key_exists('name_candidates', $payload)) {
                $candidates = $payload['name_candidates'];
                if (!is_array($candidates) || !array_is_list($candidates)
                    || count($candidates) < 2 || count($candidates) > 8) {
                    return null;
                }
                foreach ($candidates as $candidate) {
                    if (!is_array($candidate)) return null;
                }
            }
        }
        if (!synth_protocol_owns_dialogue_turn($event)
            || !in_array('dialogue.native_turn', $event['capabilities'], true)
            || $turn->speech === null || $target !== $character->identity
            || CharacterKey::of($target) !== $character->key || isset($target['runtime_actor_id'])
            || ($target['reference_kind'] ?? '') === 'runtime_actor') {
            return null;
        }
        foreach ([$character->connector, ...$character->fallbackConnectors] as $connector) {
            if (str_starts_with(strtolower(trim($connector['driver'] ?? '')), 'player2')) return null;
        }

        $settings = $turn->speech;
        unset($settings['TTS_NPC_FALLBACK_VOICE'], $settings['SYNTH_CORE_CURRENT_NPC_DATA'], $settings['SYNTH_CORE_CURRENT_PROFILE_DATA']);
        return [
            'event' => array_intersect_key($event, array_flip(['session_id', 'request_id', 'turn_id', 'generation',
                'protocol_version', 'context_sequence'])),
            'digest' => hash('sha256', synth_protocol_canonical_json($event)),
            'context' => hash('sha256', serialize($turn->request->context)),
            'npc' => (int) ($character->npc['id'] ?? 0),
            'actor' => $character->identityId,
            'profile' => (int) $character->profile['id'],
            'save' => $target['playthrough_id'],
            'form' => $target['form_id'],
            'plugin' => $target['origin_plugin'],
            'settings' => hash('sha256', serialize($settings)),
        ];
    }

    // Internal snapshot from snapshot() only. Never accept a client-supplied selection or owner.
    public static function readTicket(array $ticket, int $id, int $revision, int $deadlineNs,
                                      array $recentDigests, callable $waiting): ?string {
        $event = $ticket['event'];
        $db = Bootstrap::db();
        if (!$db || hrtime(true) >= $deadlineNs) return null;
        $active = static function () use ($event, $ticket, $db, $waiting, $deadlineNs): bool {
            if (hrtime(true) >= $deadlineNs || $waiting() !== true) return false;
            $session = AiQuest::loadedSession();
            return ($session['session_id'] ?? null) === $event['session_id']
                && (int) $session['active_generation'] === $event['generation']
                && $session['playthrough_id'] === $ticket['save']
                && RequestExecution::awaitingDirectReply($db, $event, $ticket['actor'], $ticket['digest'])
                && hrtime(true) < $deadlineNs;
        };
        if (!$active() || hash('sha256', serialize(synth_protocol_original_context($db, $event))) !== $ticket['context']) return null;

        $npc = $ticket['npc'];
        try {
            $bank = self::bank($npc);
        } catch (DomainException) {
            return null;
        }
        $owner = $bank['owner'];
        if ((int) $owner['actor_identity_id'] !== $ticket['actor']
            || (int) $owner['profile_id'] !== $ticket['profile']
            || $owner['playthrough_id'] !== $ticket['save']
            || strcasecmp($owner['form_id'], $ticket['form']) !== 0
            || strcasecmp($owner['origin_plugin'], $ticket['plugin']) !== 0
            || hash('sha256', serialize($bank['settings'])) !== $ticket['settings']) return null;

        return self::cachedLine($npc, $bank['binding'], $id, $revision, $deadlineNs, $active, $recentDigests);
    }

    /**
     * Read one previously selected Studio clip for an internal worker. Never enqueue or synthesize.
     * The caller owns the turn and must check cancellation and primary speech priority in $stillOwned.
     * The deadline uses the local monotonic clock. Neither the selection nor the bytes are wire data.
     */
    public static function cachedLine(
        int $npc,
        string $binding,
        int $id,
        int $revision,
        int $deadlineNs,
        callable $stillOwned,
        array $recentDigests = []
    ): ?string {
        if ($npc <= 0 || $id <= 0 || $revision <= 0 || hrtime(true) >= $deadlineNs || $stillOwned() !== true) {
            return null;
        }
        $selection = compact('binding', 'id', 'revision');
        try {
            $bank = self::bank($npc);
            $row = self::selected($bank, TtsFiller::library()['lines'], $selection);
            if (in_array(hash('sha256', $row['line']), $recentDigests, true)) return null;
            $audio = self::clip($bank, $row)['audio'] ?? null;
        } catch (DomainException) {
            return null;
        }
        if ($audio === null || hrtime(true) >= $deadlineNs || $stillOwned() !== true
            || in_array(hash('sha256', $audio), $recentDigests, true)) {
            return null;
        }

        // Restrict runtime use to a single canonical mono PCM16 payload. Check duration on the
        // returned bytes themselves, even if the cache file changed after its header was scanned.
        $size = strlen($audio);
        $rate = unpack('V', $audio, 24)[1];
        $header = 'RIFF'.pack('V', $size - 8).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
            .'data'.pack('V', $size - 44);
        if ($rate < 8000 || $rate > 48000 || $size - 44 > 6 * $rate || !str_starts_with($audio, $header)) {
            return null;
        }

        // Local sample resolution and disk reads can span a load, voice change or library edit.
        try {
            $fresh = self::bank($npc);
            $current = self::selected($fresh, TtsFiller::library()['lines'], $selection);
        } catch (DomainException) {
            return null;
        }
        return $current['line'] === $row['line'] && $stillOwned() === true && hrtime(true) < $deadlineNs
            ? $audio : null;
    }

    /** Only read the server-computed cache key, with the same WAV checks as speech. */
    private static function clip(array $bank, array $row): array {
        $path = self::ROOT.'/soundcache/'.md5(self::seed($bank, $row)).'.wav';
        clearstatcache(true, $path);
        // Only a genuinely absent key permits synthesis. Studio never removes shared speech files.
        if (!file_exists($path) && !is_link($path)) {
            return [];
        }
        $info = VoiceSampleStore::wavInfo($path);
        if ($info && $info['data_bytes'] > 3 * $info['rate'] * $info['channels'] * intdiv($info['bits'], 8)) {
            return ['error' => 'clip_too_long'];
        }
        if ($info && filesize($path) <= 2097152) {
            $bytes = @file_get_contents($path, false, null, 0, 2097153);
            if (is_string($bytes) && strlen($bytes) <= 2097152 && SpeechAudio::bytesUsable($bytes)) {
                return ['audio' => $bytes];
            }
        }
        return ['error' => 'cache_invalid'];
    }

    /** Bind the portable speech plan to the exact sample inspected by Studio. */
    private static function generate(array $bank, array $row): void {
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
        // Keep any legacy provider output out of the API response.
        ob_start();
        try {
            synth_with_tts_plan($plan, $plan['cache_seed'], $speaker, $root,
                static fn() => callConfiguredTts($text, 'default', $seed));
        } finally {
            ob_end_clean();
        }
    }
}
