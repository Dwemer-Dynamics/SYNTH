<?php

declare(strict_types=1);

// Speaks one short line with an NPC's saved voice so the dashboard can check a voice without the game.
// Nothing is saved: no speech row, memory, event or NPC change. Every preview is one provider call that may be
// charged, so one runs at a time and the text is bounded.
//
// NPC, profile and connector rows are read through the existing legacy classes (NpcMaster, CoreProfile,
// TTSConnector) until the system entity classes exist; this manager is the single place that knows that.

namespace Synth\Managers\TtsStudio;

use Synth\Core\DbManager\Characters\CoreProfile;
use Synth\Core\DbManager\Characters\NpcMaster;
use Throwable;
use Synth\Core\DbManager\Connectors\TTSConnector;

final class VoicePreviewManager
{
    public const MAX_TEXT_CHARACTERS = 300;
    public const DEFAULT_TEXT = 'Patrolling the Commonwealth almost makes you wish for a Nuclear Winter.';
    private const MAX_AUDIO_BYTES = 8388608;
    private const SOCKET_TIMEOUT_SECONDS = '20';

    // Files this preview may have created; a shutdown function removes them when a fatal error skips `finally`.
    /** @var list<string> */
    private array $pendingFiles = [];
    private bool $shutdownRegistered = false;

    public function __construct(private readonly string $enginePath)
    {
    }

    /**
     * Validates preview text: 1 to 300 characters of UTF-8 without control characters other than tab and line break.
     *
     * @throws VoicePreviewException 400 when the text is not acceptable.
     */
    public function cleanText(string $text): string
    {
        $text = trim($text);
        if ($text === '' || preg_match('//u', $text) !== 1 || mb_strlen($text, 'UTF-8') > self::MAX_TEXT_CHARACTERS
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            throw new VoicePreviewException(400, 'invalid_input', 'The text must have 1 to ' . self::MAX_TEXT_CHARACTERS . ' characters.');
        }
        return $text;
    }

    /**
     * Finds an NPC row by id, or null when there is none.
     *
     * @return array<string,mixed>|null
     */
    public function findNpc(int $npcId): ?array
    {
        $this->loadLegacyClasses();
        $npc = (new NpcMaster())->getById($npcId);
        return is_array($npc) && !empty($npc['id']) ? $npc : null;
    }

    /**
     * Lists the NPCs that have a saved voice, for the Studio picker.
     *
     * @return list<array{id:int,npc_name:string,voiceid:string}>
     */
    public function listNpcsWithVoice(int $limit = 500): array
    {
        try {
            $rows = (new \Synth\Core\DbManager\Dao\TtsStudioDao(\Synth\Bootstrap::db()))->npcsWithVoice(max(1, min(1000, $limit)));
        } catch (Throwable) {
            return [];
        }
        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Speaks $text with the saved voice of an NPC through the connector dialogue would use.
     *
     * The audio is written under a random name in soundcache, read back and deleted with the driver's request log.
     * When $privateText is true (e.g. diary audio playback), text hooks are bypassed, payload logging is omitted,
     * and blank or silent voices fail with 422 voice_not_spoken.
     *
     * @return array{audio:string,usedFallback:bool} WAV bytes, and whether the connector's fallback voice spoke.
     * @throws VoicePreviewException with the status and fixed text the route sends.
     */
    public function preview(int $npcId, string $text, bool $privateText = false): array
    {
        return $this->bounded($text, function (string $text) use ($npcId, $privateText): array {
            $npc = $this->findNpc($npcId) ?? throw new VoicePreviewException(404, 'unknown_npc', 'Unknown NPC.');
            $connector = $this->connectorFor($npc);
            [$voice, $usedFallback] = $this->voiceFor($npc, $connector, $privateText);
            return ['path' => $this->speak((string) ($npc['npc_name'] ?? 'NPC'), $voice, $text, $privateText), 'usedFallback' => $usedFallback];
        });
    }

    /**
     * Speaks $text with one explicit speaker voice through a saved TTS connector (or preferred default when $connectorId <= 0).
     * Used for private narrator diary entries where voice metadata comes from an immutable narrator revision.
     *
     * @return array{audio:string,usedFallback:bool} WAV bytes; usedFallback is true only when a connector fallback voice spoke.
     * @throws VoicePreviewException with the status and fixed text the route sends.
     */
    public function previewForVoice(
        string $speakerName,
        int $connectorId,
        string $voiceId,
        string $text,
        bool $privateText = true
    ): array {
        $speaker = trim($speakerName) !== '' ? trim($speakerName) : 'Narrator';
        $voice = trim($voiceId);
        return $this->bounded($text, function (string $text) use ($speaker, $connectorId, $voice, $privateText): array {
            $this->loadLegacyClasses();
            if ($privateText && ($voice === '' || synth_tts_is_temporary_silent_voice($voice))) {
                throw new VoicePreviewException(422, 'voice_not_spoken', 'This voice is silent or unset.');
            }
            $connectors = new TTSConnector();
            $connector = $connectorId > 0 ? $connectors->getById($connectorId) : synthResolvePreferredTtsConnectorRow();
            if (!is_array($connector)) {
                throw new VoicePreviewException(422, 'connector_missing', 'No TTS connector is configured for this voice.');
            }
            $this->applyConnector($connector, 'This TTS connector cannot speak. Check it in TTS Connectors.');
            if ($voice === '' || synth_tts_is_temporary_silent_voice($voice)) {
                throw new VoicePreviewException(422, 'voice_not_spoken', 'This voice is silent or unset.');
            }
            return ['path' => $this->speak($speaker, $voice, $text, $privateText), 'usedFallback' => false];
        });
    }

    /**
     * Speaks $text with one voice ID through one saved TTS connector, for TTS Studio's Audition. Nothing is saved or
     * assigned to an NPC; the voice resolves to its local sample as dialogue resolves it.
     *
     * @return array{audio:string,usedFallback:bool} WAV bytes; usedFallback is always false.
     * @throws VoicePreviewException with the status and fixed text the route sends.
     */
    public function audition(int $connectorId, string $voice, string $text, ?array $savedRow = null): array
    {
        if (!VoiceSampleStore::isValidId($voice)) {
            throw new VoicePreviewException(400, 'invalid_input', 'Choose a voice ID to audition.');
        }
        return $this->bounded($text, function (string $text) use ($connectorId, $voice, $savedRow): array {
            $this->loadLegacyClasses();
            if (synth_tts_is_temporary_silent_voice($voice)) {
                throw new VoicePreviewException(422, 'no_voice', 'This voice ID is a silent marker and has nothing to audition.');
            }
            $connector = $savedRow ?? (new TTSConnector())->getById($connectorId);
            if (!is_array($connector) || (int) ($connector['id'] ?? 0) !== $connectorId || $connectorId < 1) {
                throw new VoicePreviewException(404, 'unknown_connector', 'Unknown TTS connector.');
            }
            $this->applyConnector($connector, 'This TTS connector cannot speak. Check it in TTS Connectors.');
            return ['path' => $this->speak('TTS Studio', $voice, $text), 'usedFallback' => false];
        });
    }

    /**
     * Runs one speech call under the one-preview lock, the time limits and the file clean-up, and reads the audio back.
     *
     * @param callable(string):array{path:string,usedFallback:bool} $speak
     * @return array{audio:string,usedFallback:bool}
     */
    private function bounded(string $text, callable $speak): array
    {
        $text = $this->cleanText($text);
        $lock = $this->takeLock();
        $this->registerShutdownCleanup();
        $audioPath = '';
        try {
            @set_time_limit(45);
            @ini_set('default_socket_timeout', self::SOCKET_TIMEOUT_SECONDS);
            $spoken = $speak($text);
            $audioPath = $spoken['path'];
            return ['audio' => $this->readAudio($audioPath), 'usedFallback' => $spoken['usedFallback']];
        } catch (VoicePreviewException $failure) {
            throw $failure;
        } catch (Throwable $error) {
            // Provider exception messages can carry endpoint URLs, so only the class name is logged; the client gets fixed text.
            \Logger::error('[SYNTH voice preview] ' . get_class($error));
            throw new VoicePreviewException(502, 'provider_failed', 'The voice preview failed. Check the connector in TTS Connectors.');
        } finally {
            $this->removeFiles($audioPath);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Takes the one-preview-at-a-time lock without waiting.
     *
     * @return resource
     * @throws VoicePreviewException 429 while another preview runs.
     */
    private function takeLock()
    {
        $directory = $this->enginePath . 'data' . DIRECTORY_SEPARATOR . 'tmp';
        $directory = is_dir($directory) && is_writable($directory) ? $directory : sys_get_temp_dir();
        $lock = @fopen($directory . DIRECTORY_SEPARATOR . 'synth-voice-preview.lock', 'c');
        if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new VoicePreviewException(429, 'busy', 'Another voice preview is running. Try again in a moment.');
        }
        return $lock;
    }

    /**
     * Selects the connector dialogue would use (the NPC's profile first, then the preferred default) and applies it.
     *
     * @param array<string,mixed> $npc
     * @return array<string,mixed> the connector row.
     * @throws VoicePreviewException 422 when no usable TTS connector exists.
     */
    private function connectorFor(array $npc): array
    {
        $connectors = new TTSConnector();
        $connector = null;
        $profileId = (int) ($npc['profile_id'] ?? 0);
        if ($profileId > 0) {
            $profile = (new CoreProfile())->getById($profileId);
            $connectorId = is_array($profile) ? (int) ($profile['tts_connector_id'] ?? 0) : 0;
            $connector = $connectorId > 0 ? $connectors->getById($connectorId) : null;
        }
        if (!is_array($connector)) {
            $connector = synthResolvePreferredTtsConnectorRow();
        }
        $driver = is_array($connector) ? strtolower(trim((string) ($connector['driver'] ?? ''))) : '';
        if ($driver === '' || $driver === 'none') {
            throw new VoicePreviewException(422, 'tts_not_configured', 'No TTS connector is configured for this NPC. Set one up in TTS Connectors first.');
        }
        $this->applyConnector($connector, 'The TTS connector for this NPC is not available.');
        return $connector;
    }

    /**
     * Makes $connector the configured TTS connector of this request, refusing one SYNTH has no driver for.
     *
     * @param array<string,mixed> $connector
     * @throws VoicePreviewException 422 with $unavailable when the connector cannot speak.
     */
    private function applyConnector(array $connector, string $unavailable): void
    {
        $driver = strtolower(trim((string) ($connector['driver'] ?? '')));
        if ($driver === '' || $driver === 'none') {
            throw new VoicePreviewException(422, 'tts_not_configured', $unavailable);
        }
        (new TTSConnector())->setOldGlobals($connector);
        $function = (string) (\Synth\Bootstrap::config('TTSFUNCTION') ?? '');
        if (preg_match('/^[a-z0-9_-]+$/Di', $function) !== 1 || !\Synth\Drivers\Tts\TtsProviderRegistry::has($function)) {
            throw new VoicePreviewException(422, 'tts_not_configured', $unavailable);
        }
    }

    /**
     * Resolves the voice to speak: the NPC's saved voice, or the connector's fallback voice as dialogue does.
     *
     * @param array<string,mixed> $npc
     * @param array<string,mixed> $connector
     * @return array{0:string,1:bool} the voice id and whether it is the fallback voice.
     * @throws VoicePreviewException 422 when there is no voice, or only a silent-marker voice.
     */
    private function voiceFor(array $npc, array $connector, bool $privateText = false): array
    {
        $resolved = (new TTSConnector())->resolveNpcVoiceForConnector($npc, $connector);
        $voice = trim((string) ($resolved['resolved_voice'] ?? ''));
        if ($voice === '' || synth_tts_is_temporary_silent_voice($voice)) {
            throw new VoicePreviewException(
                422,
                $privateText ? 'voice_not_spoken' : 'no_voice',
                $privateText ? 'This author has no spoken voice configured.' : 'This NPC has no saved voice to preview.'
            );
        }
        return [$voice, !empty($resolved['used_fallback'])];
    }

    /**
     * Calls the configured TTS driver once as speaker $name and returns the path the driver wrote the audio to.
     */
    private function speak(string $name, string $voice, string $text, bool $privateText = false): string
    {
        $hadSkipHooks = \Synth\Bootstrap::exists('SYNTH_SKIP_TEXT_HOOKS');
        $prevSkipHooks = $hadSkipHooks ? \Synth\Bootstrap::config('SYNTH_SKIP_TEXT_HOOKS') : null;
        $hadOmitLogs = \Synth\Bootstrap::exists('SYNTH_OMIT_TTS_PAYLOAD_LOGS');
        $prevOmitLogs = $hadOmitLogs ? \Synth\Bootstrap::config('SYNTH_OMIT_TTS_PAYLOAD_LOGS') : null;
        $hadHooks = \Synth\Bootstrap::exists('HOOKS');
        $prevHooks = $hadHooks ? \Synth\Bootstrap::config('HOOKS') : null;
        $hadTrainAudio = \Synth\Bootstrap::exists('DEVELOP_STORE_AUDIO_FOR_TRANING');
        $prevTrainAudio = $hadTrainAudio ? \Synth\Bootstrap::config('DEVELOP_STORE_AUDIO_FOR_TRANING') : null;

        \Synth\Bootstrap::set('SYNTH_NAME', $name);
        \Synth\Bootstrap::set('PATCH_OVERRIDE_VOICE', synth_resolve_tts_voice_reference($voice, [
            'root' => rtrim($this->enginePath, DIRECTORY_SEPARATOR), 'actor_name' => $name, 'sync_sample' => false,
        ]));
        \Synth\Bootstrap::set('AVOID_TTS_CACHE', true);
        \Synth\Bootstrap::set('TTS_FFMPEG_FILTERS', []);
        \Synth\Bootstrap::set('PATCH_DONT_STORE_SPEECH_ON_DB', true);
        \Synth\Bootstrap::setPath('FEATURES', ['MISC', 'TTS_RANDOM_PITCH'], false);
        \Synth\Bootstrap::set('TRACK', []);
        if ($privateText) {
            \Synth\Bootstrap::set('SYNTH_SKIP_TEXT_HOOKS', true);
            \Synth\Bootstrap::set('SYNTH_OMIT_TTS_PAYLOAD_LOGS', true);
            \Synth\Bootstrap::set('DEVELOP_STORE_AUDIO_FOR_TRANING', false);
            if (is_array($prevHooks)) {
                $strippedHooks = $prevHooks;
                foreach (array_keys($strippedHooks) as $hookKey) {
                    if (stripos((string) $hookKey, 'TEXTMODIFIER') !== false) {
                        unset($strippedHooks[$hookKey]);
                    }
                }
                \Synth\Bootstrap::set('HOOKS', $strippedHooks);
            }
        }

        $directory = $this->enginePath . 'soundcache';
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new VoicePreviewException(503, 'unavailable', 'The speech cache directory is unavailable.');
        }
        // The random seed names the one soundcache file this preview may create, read back and delete.
        $seed = ($privateText ? 'diary-audio|' : 'voice-preview|') . bin2hex(random_bytes(16));
        $path = $directory . DIRECTORY_SEPARATOR . md5(trim($seed)) . '.wav';
        $this->pendingFiles[] = $path;
        ob_start();
        try {
            $returned = callConfiguredTts($text, 'default', $seed);
        } finally {
            ob_end_clean();
            if ($privateText) {
                if ($hadSkipHooks) {
                    \Synth\Bootstrap::set('SYNTH_SKIP_TEXT_HOOKS', $prevSkipHooks);
                } else {
                    \Synth\Bootstrap::forget('SYNTH_SKIP_TEXT_HOOKS');
                }
                if ($hadOmitLogs) {
                    \Synth\Bootstrap::set('SYNTH_OMIT_TTS_PAYLOAD_LOGS', $prevOmitLogs);
                } else {
                    \Synth\Bootstrap::forget('SYNTH_OMIT_TTS_PAYLOAD_LOGS');
                }
                if ($hadHooks) {
                    \Synth\Bootstrap::set('HOOKS', $prevHooks);
                } else {
                    \Synth\Bootstrap::forget('HOOKS');
                }
                if ($hadTrainAudio) {
                    \Synth\Bootstrap::set('DEVELOP_STORE_AUDIO_FOR_TRANING', $prevTrainAudio);
                } else {
                    \Synth\Bootstrap::forget('DEVELOP_STORE_AUDIO_FOR_TRANING');
                }
            }
        }
        // Every shipped driver writes soundcache/<md5(seed)>.wav and returns that path. Should one answer with another
        // file inside soundcache, that file is cleaned up too and is the one read back.
        if (is_string($returned) && $returned !== '') {
            $candidate = realpath($this->enginePath . ltrim(str_replace('\\', '/', $returned), '/')) ?: realpath($returned);
            $root = realpath($directory);
            if ($candidate !== false && $root !== false && dirname($candidate) === $root && $candidate !== realpath($path)) {
                $this->pendingFiles[] = $candidate;
                return $candidate;
            }
        }
        return $path;
    }

    /**
     * Reads the generated audio back, refusing anything that is not a WAV of sane size.
     *
     * @throws VoicePreviewException 502 when the provider produced no usable audio.
     */
    private function readAudio(string $path): string
    {
        $size = is_file($path) ? filesize($path) : 0;
        $audio = $size > 44 && $size <= self::MAX_AUDIO_BYTES ? file_get_contents($path) : false;
        if (!is_string($audio) || !str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
            throw new VoicePreviewException(502, 'provider_failed', 'The TTS provider did not return audio. Check the connector in TTS Connectors.');
        }
        return $audio;
    }

    /**
     * Deletes the audio and the driver's request log (.txt, or .err on failure) named by the same hash, for every
     * file this preview created.
     */
    private function removeFiles(string $audioPath): void
    {
        $paths = array_unique(array_filter(array_merge([$audioPath], $this->pendingFiles)));
        foreach ($paths as $path) {
            foreach ([$path, substr($path, 0, -4) . '.txt', substr($path, 0, -4) . '.err'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
        $this->pendingFiles = [];
    }

    /**
     * Registers cleanup that also runs after a fatal error such as the execution time limit, which skips `finally`.
     */
    private function registerShutdownCleanup(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function(function (): void {
            $this->removeFiles('');
        });
    }

    /**
     * Loads the legacy classes and helpers this manager calls; the entry point has already bootstrapped the runtime.
     */
    private function loadLegacyClasses(): void
    {
        $lib = $this->enginePath . 'lib' . DIRECTORY_SEPARATOR;
        foreach (['legacy_logger', 'data_functions', 'chat_helper_functions'] as $file) {
            require_once $lib . $file . '.php';
        }
        // The TTS helpers left lib/ in R03; they are loaded from their current homes.
        require_once $this->enginePath . 'drivers' . DIRECTORY_SEPARATOR . 'llm' . DIRECTORY_SEPARATOR . 'Native' . DIRECTORY_SEPARATOR . 'model_dynmodel.php';
        foreach (['voice_clone_resolver', 'synth_tts'] as $file) {
            require_once $this->enginePath . 'managers' . DIRECTORY_SEPARATOR . 'TtsStudio' . DIRECTORY_SEPARATOR . 'Native' . DIRECTORY_SEPARATOR . $file . '.php';
        }
    }
}
