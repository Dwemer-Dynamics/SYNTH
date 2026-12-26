<?php

declare(strict_types=1);

namespace Synth\Managers\SpeechManager;

use CurlHandle;
use CurlMultiHandle;
use Logger;
use RuntimeException;
use Synth\Bootstrap;
use Synth\Drivers\Tts\SpeechAudio;
use Synth\Drivers\Tts\SpeechStorage;
use Synth\Drivers\Tts\TtsProviderRegistry;
use SYNTHProtocolCancelled;
use Throwable;

/**
 * One in-process non-blocking TTS synthesis transfer backed by curl_multi.
 *
 * Mirrors CHIM 4's CurlTtsConnection + PendingNpcAudio lifecycle while preserving SYNTH's
 * frozen speech plan, OS cache locks, atomic direct-WAV/ffmpeg publication, media registry,
 * and immediate protocol cancellation invariants.
 */
final class PendingSpeech
{
    public const SUPPORTED_DRIVERS = [
        'pockettts',
        'xtts-fastapi',
        'chatterbox',
        'omnivoice',
        'cartesia',
        'inworld',
    ];

    private const MAX_HEADER_BYTES = 65536;
    private const MAX_RESPONSE_BYTES = 67108864; // 64 MiB (matches synth_speech_fetch)
    private const CONNECT_TIMEOUT_MS = 10000;
    private const SEND_WARMUP_MS = 50;
    private const ACTIVE_CHECK_INTERVAL_NS = 100_000_000; // 100 ms

    private ?CurlMultiHandle $multi = null;
    private ?CurlHandle $handle = null;
    /** @var resource|null Shared cloud voice binding lock kept alive across the in-flight transfer. */
    private $cloudPin = null;

    private string $body = '';
    private int $receivedBytes = 0;
    private int $statusCode = 0;
    /** @var list<string> */
    private array $responseHeaders = [];
    private int $headerBytes = 0;
    private bool $headerLimitExceeded = false;
    private bool $sizeLimitExceeded = false;
    private bool $transferDone = false;
    private ?string $transferError = null;
    private string $lastFailureDetail = '';
    private int $nextActiveCheckNs = 0;

    private string $responseMode = 'wav';
    private string $currentVoice = '';
    private int $attemptIndex = 0;
    private bool $usedFallbackVoice = false;

    private bool $locked = false;
    private bool $reserved = false;
    private bool $closed = false;
    private bool $completed = false;
    private bool $succeeded = false;
    private ?array $media = null;
    private ?string $outputPath = null;
    private ?string $error = null;

    /**
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $correlation
     * @param array<string, mixed> $metadata
     * @param list<string> $voiceCandidates
     */
    private function __construct(
        private readonly string $cacheKey,
        private readonly string $cacheSeed,
        private readonly string $utteranceId,
        private readonly string $speaker,
        private readonly string $text,
        private readonly string $mood,
        private readonly string $root,
        private readonly array $plan,
        private readonly array $correlation,
        private readonly array $metadata,
        private readonly string $driver,
        private readonly array $voiceCandidates,
        private readonly bool $singleAttemptOnly,
    ) {
    }

    public static function supportsDriver(string $driver): bool
    {
        return in_array(self::normalizeDriver($driver), self::SUPPORTED_DRIVERS, true);
    }

    public static function normalizeDriver(string $driver): string
    {
        $driver = strtolower(trim($driver));
        $driver = str_replace('_', '-', $driver);
        if ($driver === 'xtts' || $driver === 'xttsfastapi') {
            return 'xtts-fastapi';
        }

        return $driver;
    }

    /**
     * True when a captured plan can be synthesized in-process without bypassing custom hooks or mocks.
     */
    public static function canStartPlan(?array $plan): bool
    {
        if (!is_array($plan) || empty($plan['portable'])) {
            return false;
        }
        $driver = self::normalizeDriver(strval($plan['inputs']['TTSFUNCTION'] ?? ''));
        if (!self::supportsDriver($driver)) {
            return false;
        }
        require_once dirname(__DIR__, 2) . '/drivers/tts/TtsProviderRegistry.php';

        return TtsProviderRegistry::isNativeCallable($driver);
    }

    /**
     * Starts non-blocking synthesis for a captured entry.
     *
     * Returns null when the entry is ineligible or the cache lock / status reservation belongs to
     * another worker (caller should fall back to StreamedSpeech::dispatch() or shared status).
     * Returns an already-completed PendingSpeech on an instant cache hit.
     */
    public static function start(array $entry, string $root): ?self
    {
        $root = rtrim($root, '/\\');
        $plan = $entry['tts_plan'] ?? null;
        if (!self::canStartPlan(is_array($plan) ? $plan : null)) {
            return null;
        }

        $codeRoot = dirname(__DIR__, 2);
        require_once $codeRoot . '/managers/TtsStudio/Native/speech_cache.php';
        require_once $codeRoot . '/managers/TtsStudio/Native/synth_tts_plan.php';
        require_once $codeRoot . '/managers/TtsStudio/Native/npc_tts_status.php';
        require_once $codeRoot . '/drivers/tts/TtsProviderRegistry.php';

        $text = trim(strval($entry['text'] ?? ($plan['text'] ?? '')));
        $mood = strval($entry['mood'] ?? ($plan['mood'] ?? 'default'));
        $cacheSeed = trim(strval($entry['cache_seed'] ?? ($plan['cache_seed'] ?? '')));
        $cacheKey = SpeechStorage::statusKey(strval($entry['cache_key'] ?? ''));
        if ($cacheKey === '' && $cacheSeed !== '') {
            $cacheKey = md5($cacheSeed);
        }
        $speaker = trim(strval($entry['speaker'] ?? ($plan['speaker'] ?? '')));
        $utteranceId = trim(strval($entry['utterance_id'] ?? ''));
        if ($text === '' || $cacheSeed === '' || $cacheKey === '' || $speaker === '' || $utteranceId === '') {
            return null;
        }

        if (($plan['text'] ?? null) !== $text || ($plan['mood'] ?? null) !== $mood) {
            return null;
        }

        if (function_exists('synth_protocol_assert_request_active')) {
            synth_protocol_assert_request_active();
        }
        synth_validate_tts_plan($plan, $cacheSeed, $speaker, $root);

        $driver = self::normalizeDriver(strval($plan['inputs']['TTSFUNCTION'] ?? ''));
        $event = Bootstrap::requestEvent()['json'] ?? [];
        $singleAttemptOnly = synth_tts_requires_single_attempt($plan, is_array($event) ? $event : []);
        $voiceCandidates = self::resolveVoiceCandidates($plan, $driver, $singleAttemptOnly);
        if ($voiceCandidates === []) {
            return null;
        }

        $correlation = [
            'request_id' => strval($entry['request_id'] ?? ''),
            'turn_id' => strval($entry['turn_id'] ?? ''),
            'utterance_id' => $utteranceId,
            'generation' => $entry['generation'] ?? null,
            'speaker_identity_id' => $entry['speaker_identity_id'] ?? null,
        ];
        $metadata = [
            'speaker' => $speaker,
            'speaker_identity' => $entry['speaker_identity'] ?? null,
        ];

        $pending = new self(
            $cacheKey,
            $cacheSeed,
            $utteranceId,
            $speaker,
            $text,
            $mood,
            $root,
            $plan,
            $correlation,
            $metadata,
            $driver,
            $voiceCandidates,
            $singleAttemptOnly,
        );

        try {
            if (!SpeechStorage::tryLockCache($cacheKey, $root)) {
                return null;
            }
            $pending->locked = true;

            $reserved = SpeechStorage::reserveInline($cacheKey, $utteranceId, $root, false);
            if (function_exists('synth_protocol_assert_request_active')) {
                synth_protocol_assert_request_active();
            }
            if (!$reserved) {
                $db = Bootstrap::db() ?? null;
                if (is_object($db)) {
                    $completed = SpeechStorage::completedStatus($cacheKey, $root, $db);
                    if (($completed['status'] ?? '') === 'ready' && is_array($completed['media'] ?? null)) {
                        $pending->media = $completed['media'];
                        $pending->outputPath = 'soundcache/' . $cacheKey . '.wav';
                        $pending->succeeded = true;
                        $pending->completed = true;
                        $pending->releaseLock();
                        return $pending;
                    }
                }
                $pending->releaseLock();
                return null;
            }
            $pending->reserved = true;

            $avoidCache = !empty($plan['inputs']['AVOID_TTS_CACHE']);
            $cacheRelPath = 'soundcache/' . $cacheKey . '.wav';
            if (!$avoidCache && synth_speech_cache_valid($root . '/' . $cacheRelPath)) {
                if (function_exists('synth_protocol_assert_request_active')) {
                    synth_protocol_assert_request_active();
                }
                $media = synth_register_npc_tts_media(
                    $cacheKey,
                    Bootstrap::db(),
                    $correlation,
                    $root,
                    $metadata + ['output' => $cacheRelPath]
                );
                if ($media !== null) {
                    $pending->reserved = false;
                    $pending->media = $media;
                    $pending->outputPath = $cacheRelPath;
                    $pending->succeeded = true;
                    $pending->completed = true;
                    $pending->releaseLock();
                    return $pending;
                }
            }

            if (!$pending->startNextAttempt()) {
                $pending->markFailed('generation_failed');
            }

            return $pending;
        } catch (SYNTHProtocolCancelled $error) {
            $pending->cancel();
            throw $error;
        } catch (Throwable $error) {
            $pending->cancel();
            throw $error;
        }
    }

    /**
     * Drives the underlying curl_multi transfer without blocking.
     * Returns true once synthesis has reached a terminal state (succeeded or failed).
     */
    public function poll(): bool
    {
        if ($this->completed) {
            return true;
        }

        $this->checkActive(false);

        if ($this->multi === null || $this->handle === null) {
            $this->markFailed('transfer_unavailable');
            return true;
        }

        if (!$this->transferDone) {
            $this->pumpMulti();
        }

        if (!$this->transferDone) {
            return false;
        }

        $this->closeTransferHandles();

        try {
            $this->checkActive(true);
            if ($this->finalizeCurrentAttempt()) {
                return true;
            }

            $failedVoice = $this->currentVoice;
            $failureDetail = $this->describeFailure();

            $this->attemptIndex++;
            if ($this->attemptIndex < count($this->voiceCandidates)) {
                $this->usedFallbackVoice = true;
                if (class_exists(Logger::class)) {
                    Logger::warn('[TTS FALLBACK] Retrying async NPC TTS for ' . $this->speaker
                        . " with fallback voice '{$this->voiceCandidates[$this->attemptIndex]}'"
                        . " after primary voice '{$failedVoice}' failed ({$failureDetail}).");
                }
                if ($this->startNextAttempt()) {
                    return false;
                }
            }

            $this->markFailed('generation_failed');
            return true;
        } catch (SYNTHProtocolCancelled $error) {
            $this->cancel();
            throw $error;
        } catch (Throwable $error) {
            if (class_exists(Logger::class)) {
                Logger::warn('[TTS] Async synthesis finalization error: ' . get_class($error));
            }
            $this->markFailed('generation_failed');
            return true;
        }
    }

    /**
     * Waits until synthesis completes, checking protocol cancellation on every short slice.
     */
    public function finish(int $sliceMs = 10, ?callable $onTick = null): bool
    {
        $sliceSeconds = max(1, min(100, $sliceMs)) / 1000.0;
        while (!$this->completed) {
            if ($this->poll()) {
                break;
            }
            if ($onTick !== null) {
                $onTick();
            }
            if ($this->completed) {
                break;
            }
            if ($this->multi !== null && !$this->transferDone) {
                $start = hrtime(true);
                $ready = curl_multi_select($this->multi, $sliceSeconds);
                if ($ready <= 0 && (hrtime(true) - $start) < 1_000_000) {
                    usleep(1000);
                }
            }
        }

        return $this->succeeded;
    }

    /**
     * Immediately aborts any in-flight transfer, withdraws unadmitted pending status, and unlocks the cache.
     * Safe to call multiple times.
     */
    public function cancel(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->completed = true;
        $this->succeeded = false;

        $this->closeTransferHandles();

        if ($this->reserved) {
            $this->reserved = false;
            SpeechStorage::withdrawPending($this->cacheKey, $this->utteranceId, $this->root);
        }
        $this->releaseLock();
    }

    public function __destruct()
    {
        try {
            if (!$this->completed) {
                $this->cancel();
            } else {
                $this->closeTransferHandles();
                $this->releaseLock();
            }
        } catch (Throwable) {
            // Never throw out of a destructor.
        }
    }

    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public function isSucceeded(): bool
    {
        return $this->succeeded;
    }

    public function media(): ?array
    {
        return $this->media;
    }

    public function outputPath(): ?string
    {
        return $this->outputPath;
    }

    public function cacheKey(): string
    {
        return $this->cacheKey;
    }

    public function utteranceId(): string
    {
        return $this->utteranceId;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function usedFallbackVoice(): bool
    {
        return $this->usedFallbackVoice;
    }

    /**
     * Builds the ordered list of captured voices allowed by the frozen plan (primary + optional NPC fallback).
     *
     * @param array<string, mixed> $plan
     * @return list<string>
     */
    private static function resolveVoiceCandidates(array $plan, string $driver, bool $singleAttemptOnly): array
    {
        $inputs = is_array($plan['inputs'] ?? null) ? $plan['inputs'] : [];
        $providerKey = match ($driver) {
            'pockettts' => 'POCKETTTS',
            'xtts-fastapi' => 'XTTSFASTAPI',
            'chatterbox' => 'CHATTERBOX',
            'omnivoice' => 'OMNIVOICE',
            'cartesia' => 'CARTESIA',
            'inworld' => 'INWORLD',
            default => '',
        };
        if ($providerKey === '') {
            return [];
        }

        $primary = trim(strval(
            $inputs['PATCH_OVERRIDE_VOICE']
            ?? $inputs['TTS']['FORCED_VOICE_DEV']
            ?? $inputs['TTS'][$providerKey]['voiceid']
            ?? ''
        ));
        if ($primary === '' && in_array($driver, ['pockettts', 'xtts-fastapi', 'chatterbox', 'omnivoice'], true)) {
            $primary = trim(strval($inputs['TTS'][$providerKey]['voiceid'] ?? ''));
        }
        $candidates = [$primary];

        if (!$singleAttemptOnly && ($inputs['SYNTH_SPEECH_ROLE'] ?? 'npc') === 'npc') {
            $npcData = $inputs['SYNTH_CORE_CURRENT_NPC_DATA'] ?? null;
            $speaker = trim(strval($inputs['SYNTH_NAME'] ?? ''));
            $originalVoice = trim(strval($inputs['TTS_NPC_ORIGINAL_VOICE'] ?? ''));
            $fallbackVoice = trim(strval($inputs['TTS_NPC_FALLBACK_VOICE'] ?? ''));
            if (is_array($npcData)
                && $speaker !== ''
                && strcasecmp(trim(strval($npcData['npc_name'] ?? '')), $speaker) === 0
                && $originalVoice !== ''
                && $fallbackVoice !== ''
                && strcasecmp($originalVoice, $fallbackVoice) !== 0
                && strcasecmp($primary, $fallbackVoice) !== 0
                && ($driver === 'omnivoice' || array_key_exists($fallbackVoice, $plan['samples'] ?? []))) {
                $candidates[] = $fallbackVoice;
            }
        }

        return $candidates;
    }

    private function startNextAttempt(): bool
    {
        while ($this->attemptIndex < count($this->voiceCandidates)) {
            $voice = $this->voiceCandidates[$this->attemptIndex];
            $this->currentVoice = $voice;
            $spec = $this->buildHttpRequestForVoice($voice);
            if ($spec !== null && $this->openTransfer($spec)) {
                return true;
            }
            $failedReason = $spec === null ? 'request_build_failed' : 'transfer_open_failed';
            $this->attemptIndex++;
            if ($this->attemptIndex < count($this->voiceCandidates)) {
                $this->usedFallbackVoice = true;
                if (class_exists(Logger::class)) {
                    Logger::warn('[TTS FALLBACK] Retrying async NPC TTS for ' . $this->speaker
                        . " with fallback voice '{$this->voiceCandidates[$this->attemptIndex]}'"
                        . " after primary voice '{$voice}' failed (driver={$this->driver}, reason={$failedReason}).");
                }
            }
        }

        return false;
    }

    /**
     * Builds the exact provider HTTP request inside the frozen plan scope (never leaking globals
     * or discovering uncaptured endpoints/voices).
     *
     * @return array{url:string, method:string, headers:list<string>, body:string, timeout_ms:int, follow_location:bool, response_mode:string}|null
     */
    private function buildHttpRequestForVoice(string $voice): ?array
    {
        $driver = $this->driver;
        $text = $this->text;
        $mood = $this->mood;
        $root = $this->root;
        $singleAttempt = $this->singleAttemptOnly;
        $plan = $this->plan;

        return synth_with_tts_plan($plan, $this->cacheSeed, $this->speaker, $root,
            static function () use ($driver, $text, $mood, $voice, $root, $singleAttempt, $plan): ?array {
                if (function_exists('synth_protocol_assert_request_active')) {
                    synth_protocol_assert_request_active();
                }
                TtsProviderRegistry::load($driver);
                if ($voice !== '') {
                    Bootstrap::set('PATCH_OVERRIDE_VOICE', $voice);
                }

                $inputs = $plan['inputs'];
                if ($driver === 'pockettts') {
                    $lang = self::resolveXttsStyleLanguage($inputs, 'POCKETTTS', false);
                    $preparedText = $lang === 'ja' ? self::replaceJapaneseDigits($text, 'pockettts_num2kan_decimal') : $text;
                    $endpoint = pockettts_normalize_endpoint_url($inputs['TTS']['POCKETTTS']['endpoint'] ?? '');
                    if ($endpoint === '') {
                        return null;
                    }
                    $apiFormat = is_scalar($inputs['TTS']['POCKETTTS']['api_format'] ?? null)
                        ? trim(strval($inputs['TTS']['POCKETTTS']['api_format']))
                        : '';
                    try {
                        $preparedVoice = pockettts_prepare_voice($endpoint, $voice, $root, $apiFormat);
                        if ($preparedVoice === false) {
                            return null;
                        }
                        $request = pockettts_build_request($endpoint, $preparedText, $preparedVoice, $lang, $apiFormat);
                    } catch (\RuntimeException|\InvalidArgumentException $error) {
                        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'PendingSpeech', 'PocketTTS request build failed: ' . $error->getMessage());
                        return null;
                    }
                    $encoded = isset($request['body']) && is_string($request['body'])
                        ? $request['body']
                        : json_encode($request['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    if (!is_string($encoded)) {
                        return null;
                    }
                    if (is_array($request['data']['voice_ref'] ?? null)
                        && defined('POCKETTTS_MAX_INLINE_REQUEST_BYTES')
                        && strlen($encoded) > POCKETTTS_MAX_INLINE_REQUEST_BYTES) {
                        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'PendingSpeech', 'PocketTTS inline voice sample exceeds request limit.');
                        return null;
                    }

                    return [
                        'url' => strval($request['url']),
                        'method' => 'POST',
                        'headers' => ['Content-Type: application/json', 'Accept: audio/wav'],
                        'body' => $encoded,
                        'timeout_ms' => 30000,
                        'follow_location' => !$singleAttempt,
                        'response_mode' => 'wav',
                    ];
                }

                if ($driver === 'xtts-fastapi') {
                    $baseEndpoint = xtts_fastapi_normalize_endpoint_url($inputs['TTS']['XTTSFASTAPI']['endpoint'] ?? '');
                    if ($baseEndpoint === '') {
                        return null;
                    }
                    $url = $baseEndpoint . '/tts_to_audio';
                    $lang = self::resolveXttsStyleLanguage($inputs, 'XTTSFASTAPI', str_contains($url, ':8021'));
                    $preparedText = $lang === 'ja' ? self::replaceJapaneseDigits($text, 'xtts_fastapi_num2kan_decimal') : $text;
                    $speakerVoice = synth_prepare_planned_clone_voice('xtts-fastapi', $baseEndpoint, $voice, $root);
                    if ($speakerVoice === false) {
                        return null;
                    }
                    $encoded = json_encode([
                        'text' => $preparedText,
                        'speaker_wav' => $speakerVoice,
                        'language' => $lang ?: 'en',
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    if (!is_string($encoded)) {
                        return null;
                    }

                    return [
                        'url' => $url,
                        'method' => 'POST',
                        'headers' => ['Content-Type: application/json', 'Accept: audio/wav'],
                        'body' => $encoded,
                        'timeout_ms' => 60000,
                        'follow_location' => !$singleAttempt,
                        'response_mode' => 'wav',
                    ];
                }

                if ($driver === 'chatterbox') {
                    $baseEndpoint = chatterbox_endpoint_url($inputs['TTS']['CHATTERBOX']['endpoint'] ?? '');
                    if ($baseEndpoint === '') {
                        return null;
                    }
                    $lang = self::resolveXttsStyleLanguage($inputs, 'CHATTERBOX', false);
                    $preparedText = $lang === 'ja' ? self::replaceJapaneseDigits($text, 'chatterbox_num2kan_decimal') : $text;
                    $speakerVoice = synth_prepare_planned_clone_voice('chatterbox', $baseEndpoint, $voice, $root);
                    if ($speakerVoice === false) {
                        return null;
                    }
                    $encoded = json_encode([
                        'text' => $preparedText,
                        'speaker_wav' => $speakerVoice,
                        'language' => $lang ?: 'en',
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    if (!is_string($encoded)) {
                        return null;
                    }

                    return [
                        'url' => $baseEndpoint . '/tts_to_audio/',
                        'method' => 'POST',
                        'headers' => ['Content-Type: application/json', 'Accept: audio/wav'],
                        'body' => $encoded,
                        'timeout_ms' => 60000,
                        'follow_location' => !$singleAttempt,
                        'response_mode' => 'wav',
                    ];
                }

                if ($driver === 'omnivoice') {
                    $endpoint = omnivoice_normalize_endpoint_url($inputs['TTS']['OMNIVOICE']['endpoint'] ?? 'http://127.0.0.1:8021');
                    if ($endpoint === '') {
                        return null;
                    }
                    $lang = omnivoice_sanitize_language(omnivoice_first_non_empty(
                        $inputs['PATCH_OVERRIDE_TTS_LANGUAGE'] ?? '',
                        (!empty($inputs['LANG_LLM_XTTS']) ? ($inputs['LLM_LANG'] ?? '') : ''),
                        $inputs['TTS']['FORCED_LANG_DEV'] ?? '',
                        $inputs['TTS']['OMNIVOICE']['language'] ?? ''
                    ));
                    if ($lang !== '') {
                        omnivoice_switch_language($endpoint, $lang);
                    }
                    $payload = [
                        'text' => $text,
                        'speaker_wav' => $voice,
                    ];
                    if ($lang !== '') {
                        $payload['language'] = $lang;
                    }
                    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    if (!is_string($encoded)) {
                        return null;
                    }

                    return [
                        'url' => $endpoint . '/tts_to_audio',
                        'method' => 'POST',
                        'headers' => ['Content-Type: application/json', 'Accept: audio/wav'],
                        'body' => $encoded,
                        'timeout_ms' => 60000,
                        'follow_location' => !$singleAttempt,
                        'response_mode' => 'wav',
                    ];
                }

                if ($driver === 'cartesia') {
                    $pin = \Synth\Managers\TtsStudio\CloudVoiceClone::speechPin('cartesia');
                    $releasePin = static function () use (&$pin): void {
                        if (is_resource($pin)) {
                            fclose($pin);
                        }
                        $pin = null;
                    };
                    try {
                        $config = getCartesiaActiveConfig();
                        $apiKey = trim(strval($config['api_key'] ?? ''));
                        if ($apiKey === '') {
                            $releasePin();
                            return null;
                        }
                        $cartesiaVoiceId = getOrCreateCartesiaVoice($voice);
                        if ($cartesiaVoiceId === false || $cartesiaVoiceId === '') {
                            $releasePin();
                            return null;
                        }
                        $language = strval($inputs['PATCH_OVERRIDE_TTS_LANGUAGE'] ?? $inputs['TTS']['CARTESIA']['language'] ?? 'en');
                        $request = synth_cartesia_generation_request(
                            $text,
                            strval($cartesiaVoiceId),
                            $mood,
                            is_array($inputs['TTS']['CARTESIA'] ?? null) ? $inputs['TTS']['CARTESIA'] : [],
                            $language
                        );
                        $encoded = json_encode($request['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (!is_string($encoded)) {
                            $releasePin();
                            return null;
                        }
                        $authHeader = $request['modern'] ? "Authorization: Bearer {$apiKey}" : "X-API-Key: {$apiKey}";

                        return [
                            'url' => 'https://api.cartesia.ai/tts/bytes',
                            'method' => 'POST',
                            'headers' => [
                                $authHeader,
                                "Cartesia-Version: {$request['api_version']}",
                                'Content-Type: application/json',
                            ],
                            'body' => $encoded,
                            'timeout_ms' => 30000,
                            'follow_location' => false,
                            'response_mode' => 'wav',
                            'cloud_pin' => $pin,
                        ];
                    } catch (Throwable $error) {
                        $releasePin();
                        throw $error;
                    }
                }

                if ($driver === 'inworld') {
                    $pin = \Synth\Managers\TtsStudio\CloudVoiceClone::speechPin('inworld');
                    $releasePin = static function () use (&$pin): void {
                        if (is_resource($pin)) {
                            fclose($pin);
                        }
                        $pin = null;
                    };
                    try {
                        $config = getInworldActiveConfig();
                        $apiCredential = trim(strval($config['api_key'] ?? ''));
                        if ($apiCredential === '') {
                            $releasePin();
                            return null;
                        }
                        $inworldVoiceId = getOrCreateInworldVoice($voice);
                        if ($inworldVoiceId === false || $inworldVoiceId === '') {
                            $releasePin();
                            return null;
                        }
                        [$workspace, $suffix] = array_pad(explode('__', strval($inworldVoiceId), 2), 2, '');
                        if ($workspace === '' || $suffix === '' || preg_match('/[\x00-\x20\/\x7f]/', strval($inworldVoiceId))) {
                            $releasePin();
                            return null;
                        }
                        if (!inworldVoiceIdMatchesWorkspace($inworldVoiceId, $config['workspace'])) {
                            $releasePin();
                            return null;
                        }
                        $preparedText = self::prepareInworldText($text, $inputs);
                        $modelId = strval($inputs['TTS']['INWORLD']['model_id'] ?? 'inworld-tts-1');
                        $speed = max(0.5, min(1.5, floatval($inputs['TTS']['INWORLD']['speed'] ?? 1.0)));
                        $temperature = max(0.0, min(2.0, floatval($inputs['TTS']['INWORLD']['temperature'] ?? 1.0)));
                        $rawLang = $inputs['PATCH_OVERRIDE_TTS_LANGUAGE'] ?? ($inputs['TTS']['INWORLD']['language'] ?? 'en-US');
                        $language = mapLanguageToInworld($rawLang);
                        $encoded = json_encode([
                            'text' => $preparedText,
                            'voiceId' => $inworldVoiceId,
                            'modelId' => $modelId,
                            'language' => $language,
                            'audioConfig' => [
                                'audioEncoding' => 'LINEAR16',
                                'sampleRateHertz' => 22050,
                                'speakingRate' => $speed,
                            ],
                            'temperature' => $temperature,
                        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (!is_string($encoded)) {
                            $releasePin();
                            return null;
                        }

                        return [
                            'url' => 'https://api.inworld.ai/tts/v1/voice:stream',
                            'method' => 'POST',
                            'headers' => [
                                "Authorization: Basic {$apiCredential}",
                                'Content-Type: application/json',
                            ],
                            'body' => $encoded,
                            'timeout_ms' => 120000,
                            'follow_location' => false,
                            'response_mode' => 'inworld_sse',
                            'cloud_pin' => $pin,
                        ];
                    } catch (Throwable $error) {
                        $releasePin();
                        throw $error;
                    }
                }

                return null;
            }
        );
    }

    /**
     * @param array{url:string, method:string, headers:list<string>, body:string, timeout_ms:int, follow_location:bool, response_mode:string, cloud_pin?:mixed} $spec
     */
    private function openTransfer(array $spec): bool
    {
        $this->closeTransferHandles();
        $this->cloudPin = is_resource($spec['cloud_pin'] ?? null) ? $spec['cloud_pin'] : null;

        $scheme = strtolower(strval(parse_url($spec['url'], PHP_URL_SCHEME) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $this->closeTransferHandles();
            return false;
        }

        $this->body = '';
        $this->receivedBytes = 0;
        $this->statusCode = 0;
        $this->responseHeaders = [];
        $this->headerBytes = 0;
        $this->headerLimitExceeded = false;
        $this->sizeLimitExceeded = false;
        $this->transferDone = false;
        $this->transferError = null;
        $this->lastFailureDetail = '';
        $this->responseMode = $spec['response_mode'];

        $handle = curl_init();
        $multi = curl_multi_init();
        if ($handle === false || $multi === false) {
            if ($handle instanceof CurlHandle) {
                curl_close($handle);
            }
            if ($multi instanceof CurlMultiHandle) {
                curl_multi_close($multi);
            }
            $this->closeTransferHandles();
            return false;
        }

        $this->handle = $handle;
        $this->multi = $multi;

        $timeoutMs = max(1000, min(120000, $spec['timeout_ms']));
        $headers = array_merge($spec['headers'], ['Expect:']);
        curl_setopt_array($handle, [
            CURLOPT_URL => $spec['url'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $spec['body'],
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => $spec['follow_location'],
            CURLOPT_MAXREDIRS => $spec['follow_location'] ? 5 : 0,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, self::CONNECT_TIMEOUT_MS),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_HEADERFUNCTION => $this->receiveHeader(...),
            CURLOPT_WRITEFUNCTION => $this->receiveBody(...),
        ]);

        $addStatus = curl_multi_add_handle($multi, $handle);
        if ($addStatus !== CURLM_OK) {
            $this->closeTransferHandles();
            return false;
        }

        // Pump briefly so the HTTP POST body is written to the socket immediately (CHIM 4 CurlTtsConnection::start).
        $bodyLength = strlen($spec['body']);
        $warmupDeadlineNs = hrtime(true) + self::SEND_WARMUP_MS * 1_000_000;
        do {
            $this->pumpMulti();
            if ($this->transferDone || curl_getinfo($handle, CURLINFO_SIZE_UPLOAD_T) >= $bodyLength) {
                break;
            }
            if (hrtime(true) >= $warmupDeadlineNs) {
                break;
            }
            curl_multi_select($multi, 0.005);
        } while (!$this->transferDone);

        return true;
    }

    private function pumpMulti(): void
    {
        if ($this->multi === null || $this->transferDone) {
            return;
        }

        $stillRunning = 0;
        do {
            $code = curl_multi_exec($this->multi, $stillRunning);
        } while ($code === CURLM_CALL_MULTI_PERFORM);

        if ($code !== CURLM_OK) {
            $this->transferDone = true;
            $this->transferError = curl_multi_strerror($code);
            return;
        }

        while (($info = curl_multi_info_read($this->multi)) !== false) {
            if ($info['msg'] === CURLMSG_DONE) {
                $this->transferDone = true;
                $result = $info['result'];
                if ($this->headerLimitExceeded) {
                    $this->transferError = 'Response headers exceeded limit';
                } elseif ($this->sizeLimitExceeded) {
                    $this->transferError = 'Response body exceeded size limit';
                } elseif ($result !== CURLE_OK) {
                    $this->transferError = curl_strerror($result);
                }
            }
        }
    }

    private function receiveHeader(CurlHandle $handle, string $headerLine): int
    {
        $length = strlen($headerLine);
        $this->headerBytes += $length;
        if ($this->headerBytes > self::MAX_HEADER_BYTES) {
            $this->headerLimitExceeded = true;
            return 0;
        }
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $headerLine, $matches) === 1) {
            $this->statusCode = intval($matches[1]);
            $this->responseHeaders = [rtrim($headerLine, "\r\n")];
        } elseif (trim($headerLine) !== '') {
            $this->responseHeaders[] = rtrim($headerLine, "\r\n");
        }

        return $length;
    }

    private function receiveBody(CurlHandle $handle, string $chunk): int
    {
        $length = strlen($chunk);
        if ($this->receivedBytes + $length > self::MAX_RESPONSE_BYTES) {
            $this->sizeLimitExceeded = true;
            return 0;
        }
        $this->receivedBytes += $length;
        $this->body .= $chunk;

        return $length;
    }

    private function finalizeCurrentAttempt(): bool
    {
        $this->lastFailureDetail = '';
        if (function_exists('synth_speech_note_transport')) {
            synth_speech_note_transport($this->statusCode);
        }
        if ($this->transferError !== null || $this->statusCode < 200 || $this->statusCode >= 300 || $this->body === '') {
            $this->error = $this->transferError ?? ('HTTP ' . $this->statusCode);
            if ($this->statusCode >= 400
                || ($this->transferError !== null
                    && !($this->statusCode >= 200 && $this->statusCode < 300 && str_starts_with($this->body, 'RIFF')))) {
                $this->lastFailureDetail = self::sanitizeFailureSnippet($this->body);
            }
            $this->body = '';
            return false;
        }

        $soundcacheDir = $this->root . '/soundcache';
        if (!is_dir($soundcacheDir)) {
            @mkdir($soundcacheDir, 0775, true);
            @chmod($soundcacheDir, 0775);
        }
        $target = $soundcacheDir . '/' . $this->cacheKey . '.wav';
        $configuredFilters = $this->plan['inputs']['TTS_FFMPEG_FILTERS'] ?? null;
        $hasCustomFilters = is_array($configuredFilters) && count($configuredFilters) > 0;

        $published = false;
        if ($this->responseMode === 'inworld_sse') {
            TtsProviderRegistry::load('inworld');
            $decoded = synth_inworld_decode_audio_chunks($this->body);
            if ($decoded === false) {
                $this->error = 'inworld_decode_failed';
                return false;
            }
            $pcm = $decoded['audio'];
            $format = $decoded['format'];
            if (!$hasCustomFilters
                && ($format['format'] ?? '') === 's16le'
                && intval($format['channels'] ?? 0) === 1
                && intval($format['sample_rate'] ?? 0) >= 8000) {
                $wavBytes = self::wrapPcmAsWav($pcm, intval($format['sample_rate']), 1);
                $published = SpeechAudio::publish($wavBytes, $target);
            } else {
                $filters = $hasCustomFilters ? $configuredFilters : [];
                $filters['adelay'] = 'adelay=150|150';
                $published = SpeechAudio::transcode($pcm, $target, implode(',', $filters), pcmInput: $format);
            }
        } else {
            if (!$hasCustomFilters) {
                $published = SpeechAudio::publish($this->body, $target);
                if (!$published) {
                    // Valid WAV that is digital silence must fail immediately instead of invoking ffmpeg.
                    if (synth_media_is_wave($this->body) && synth_media_wave_is_silent($this->body)) {
                        $this->error = 'silent_audio';
                        return false;
                    }
                    $published = SpeechAudio::transcode($this->body, $target, 'adelay=150|150');
                }
            } else {
                $filters = $configuredFilters;
                $filters['adelay'] = 'adelay=150|150';
                $published = SpeechAudio::transcode($this->body, $target, implode(',', $filters));
            }
        }

        // Release raw response buffer immediately after publication attempt.
        $this->body = '';

        if (!$published) {
            $this->error = 'audio_publication_failed';
            return false;
        }

        $this->checkActive(true);
        $relPath = 'soundcache/' . $this->cacheKey . '.wav';
        $media = synth_register_npc_tts_media(
            $this->cacheKey,
            Bootstrap::db(),
            $this->correlation,
            $this->root,
            $this->metadata + ['output' => $relPath]
        );
        if ($media === null) {
            $this->error = 'media_publication_failed';
            return false;
        }

        $this->reserved = false;
        $this->media = $media;
        $this->outputPath = $relPath;
        $this->succeeded = true;
        $this->completed = true;
        $this->error = null;
        $this->releaseLock();

        Bootstrap::appendPath('TRACK', ['FILES_GENERATED'], $relPath);
        if ($this->usedFallbackVoice && $this->currentVoice !== ''
            && strcasecmp(trim(strval(Bootstrap::config('SYNTH_NAME') ?? '')), $this->speaker) === 0) {
            Bootstrap::set('TTS_NPC_RESOLVED_VOICE', $this->currentVoice);
        }

        return true;
    }

    private function markFailed(string $reason): void
    {
        $this->closeTransferHandles();
        $this->body = '';
        $this->error = $reason;
        $this->completed = true;
        $this->succeeded = false;

        if ($this->reserved) {
            $written = synth_write_npc_tts_status(
                $this->cacheKey,
                'failed',
                $this->correlation + $this->metadata + ['reason' => $reason],
                $this->root
            );
            if ($written) {
                $this->reserved = false;
            } else {
                $this->reserved = false;
                SpeechStorage::withdrawPending($this->cacheKey, $this->utteranceId, $this->root);
            }
        }
        $this->releaseLock();
    }

    private function checkActive(bool $force): void
    {
        if (!function_exists('synth_protocol_assert_request_active')) {
            return;
        }
        $now = hrtime(true);
        if (!$force && $this->nextActiveCheckNs > 0 && $now < $this->nextActiveCheckNs) {
            return;
        }
        $this->nextActiveCheckNs = $now + self::ACTIVE_CHECK_INTERVAL_NS;
        try {
            synth_protocol_assert_request_active();
        } catch (SYNTHProtocolCancelled $error) {
            $this->cancel();
            throw $error;
        }
    }

    private function closeTransferHandles(): void
    {
        if ($this->multi !== null && $this->handle !== null) {
            curl_multi_remove_handle($this->multi, $this->handle);
        }
        if ($this->handle !== null) {
            // Drop closures capturing $this immediately instead of waiting for cyclic GC.
            curl_reset($this->handle);
            curl_close($this->handle);
            $this->handle = null;
        }
        if ($this->multi !== null) {
            curl_multi_close($this->multi);
            $this->multi = null;
        }
        if (is_resource($this->cloudPin)) {
            fclose($this->cloudPin);
        }
        $this->cloudPin = null;
    }

    private function describeFailure(): string
    {
        $parts = ['driver=' . $this->driver];
        if ($this->statusCode > 0) {
            $parts[] = 'http=' . $this->statusCode;
        }
        $reason = $this->transferError ?? $this->error ?? 'unknown';
        $parts[] = 'reason=' . $reason;
        if ($this->lastFailureDetail !== '') {
            $parts[] = 'body=' . $this->lastFailureDetail;
        }

        return implode(', ', $parts);
    }

    private static function sanitizeFailureSnippet(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $sample = substr($raw, 0, 2048);
        if (preg_match('//u', $sample) !== 1) {
            $sample = preg_replace('/[^\x20-\x7E]+/', ' ', $sample) ?? '';
        } else {
            $sample = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $sample) ?? '';
        }
        $sample = trim(preg_replace('/\s+/', ' ', $sample) ?? '');
        if ($sample === '') {
            return '';
        }
        if (class_exists(\Synth\Lib\Logger::class)) {
            $sample = \Synth\Lib\Logger::redact($sample);
        } else {
            $sample = preg_replace(
                '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i',
                '$1 [REDACTED]',
                $sample
            ) ?? $sample;
        }
        if (strlen($sample) > 200) {
            $sample = (function_exists('mb_strcut') ? mb_strcut($sample, 0, 197, 'UTF-8') : substr($sample, 0, 197)) . '...';
        }

        return $sample;
    }

    private function releaseLock(): void
    {
        if ($this->locked) {
            $this->locked = false;
            SpeechStorage::unlockCache($this->cacheKey, $this->root);
        }
    }

    private static function wrapPcmAsWav(string $pcm, int $sampleRate, int $channels): string
    {
        $bitsPerSample = 16;
        $byteRate = $sampleRate * $channels * ($bitsPerSample >> 3);
        $blockAlign = $channels * ($bitsPerSample >> 3);
        $dataLen = strlen($pcm);

        return pack(
            'a4Va4a4VvvVVvva4V',
            'RIFF',
            36 + $dataLen,
            'WAVE',
            'fmt ',
            16,
            1,
            $channels,
            $sampleRate,
            $byteRate,
            $blockAlign,
            $bitsPerSample,
            'data',
            $dataLen
        ) . $pcm;
    }

    /**
     * @param array<string, mixed> $inputs
     */
    private static function resolveXttsStyleLanguage(array $inputs, string $providerKey, bool $allowNonXtts): string
    {
        $lang = $inputs['TTS']['FORCED_LANG_DEV'] ?? ($inputs['TTS'][$providerKey]['language'] ?? 'en');
        if (!empty($inputs['LANG_LLM_XTTS']) && !empty($inputs['LLM_LANG'])) {
            $lang = $inputs['LLM_LANG'];
        }
        if (isset($inputs['PATCH_OVERRIDE_TTS_LANGUAGE']) && trim(strval($inputs['PATCH_OVERRIDE_TTS_LANGUAGE'])) !== '') {
            $lang = $inputs['PATCH_OVERRIDE_TTS_LANGUAGE'];
        }
        if (empty($lang)) {
            $lang = $inputs['TTS'][$providerKey]['language'] ?? 'en';
        }
        $validLangs = ['en', 'es', 'fr', 'de', 'it', 'pt', 'pl', 'tr', 'ru', 'nl', 'cs', 'ar', 'zh-cn', 'ja', 'hu', 'ko', 'hi'];
        $lang = preg_replace('/[^a-z\-]/i', '', strtolower(trim(strval($lang ?? ''))));
        if (!$allowNonXtts && !in_array($lang, $validLangs, true)) {
            return 'en';
        }

        return $lang !== '' ? $lang : 'en';
    }

    private static function replaceJapaneseDigits(string $text, callable $converter): string
    {
        $text = preg_replace('/(?<=\d),(?=\d)/', '', $text) ?? $text;

        return preg_replace_callback('/\d+/', static fn(array $m): string => strval($converter($m[0])), $text) ?? $text;
    }

    /**
     * @param array<string, mixed> $inputs
     */
    private static function prepareInworldText(string $text, array $inputs): string
    {
        $text = str_ireplace(['SYNTH', 'Aeter', 'f-f-f'], ['/hˈɛɹɪ.kə/', '/ˈiːθə(r)/', 'f... f'], $text);
        $lastLlm = is_array($inputs['LAST_LLM_RESPONSE'] ?? null) ? $inputs['LAST_LLM_RESPONSE'] : null;
        $useEmotions = $lastLlm !== null && !empty($inputs['use_emotions_expression']);
        if (isEmotionCapable() && $useEmotions) {
            $mood = strtolower(extractFirstEmoteMood(strval($lastLlm['mood'] ?? '')));
            if (!empty($inputs['FORCE_MOOD'])) {
                $mood = strtolower(extractFirstEmoteMood(strval($inputs['FORCE_MOOD'])));
            }
            if ($mood === 'whispering' || $mood === 'laughing') {
                return "[{$mood}] " . $text;
            }
            $intensity = strval($lastLlm['emotion_intensity'] ?? '');
            if ($intensity === 'strong' || $intensity === 'moderate') {
                $emotion = strtolower(strval($lastLlm['emotion'] ?? ''));
                if ($emotion !== '') {
                    if (isInEmotionsList($emotion)) {
                        $text = "[{$emotion}] " . $text;
                    } else {
                        $mapped = convertEmotion($emotion);
                        if ($mapped !== '') {
                            $text = "[{$mapped}] " . $text;
                        }
                    }
                }
            }
        }

        return $text;
    }
}
