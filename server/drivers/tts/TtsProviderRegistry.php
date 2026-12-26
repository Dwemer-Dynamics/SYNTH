<?php

declare(strict_types=1);

namespace Synth\Drivers\Tts;

use Synth\Core\DbManager\Connectors\TTSConnector;
use Synth\Drivers\Llm\Logging\MediaRequestRecorder;

/**
 * Loads a provider driver by its TTS key and registers it as the legacy speech callable.
 *
 * The speech plan (managers/TtsStudio/Native/synth_tts_plan.php) and lib/chat_helper_functions.php still look a
 * provider up through \Synth\Bootstrap::config('SYNTH_TTS_DRIVERS')[<key>] and \Synth\Bootstrap::config('TTS_IN_USE').
 * load() includes the driver file (its global helper functions come with it) and calls register() the first time a key
 * is asked for in the process, so those callers keep working unchanged.
 */
final class TtsProviderRegistry
{
    /** TTS key (TTSFUNCTION, a TTS connector's driver, as saved configs store it) => class in drivers/tts/Drivers/. */
    public const PROVIDER_DRIVERS = [
        '11labs' => 'ElevenLabsDriver',
        'azure' => 'AzureDriver',
        'cartesia' => 'CartesiaDriver',
        'chatterbox' => 'ChatterboxDriver',
        'deepgram' => 'DeepgramDriver',
        'inworld' => 'InworldDriver',
        'koboldcpp' => 'KoboldCppDriver',
        'kokoro' => 'KokoroDriver',
        'melotts' => 'MeloTtsDriver',
        'mimic3' => 'Mimic3Driver',
        'omnivoice' => 'OmniVoiceDriver',
        'openai' => 'OpenAiDriver',
        'piper-tts' => 'PiperTtsDriver',
        'pockettts' => 'PocketTtsDriver',
        'xtts-fastapi' => 'XttsFastApiDriver',
        'xvasynth' => 'XvaSynthDriver',
        'zonos_gradio' => 'ZonosGradioDriver',
    ];

    /** @var array<string, TtsProviderInterface> */
    private static array $providers = [];

    /** @var array<string, \Closure> callables registered by register(), to detect test/extension mocks */
    private static array $registeredCallables = [];

    /** @var array<string, true> keys load() has already included and registered */
    private static array $loaded = [];

    public static function register(TtsProviderInterface $provider): void
    {
        self::$providers[$provider->key()] = $provider;
        $callable = static fn($textString, $mood = 'default', $stringforhash = '') => MediaRequestRecorder::measure(
            'tts',
            static fn() => $provider->synthesize($textString, $mood, $stringforhash),
            static fn(mixed $path, ?\Throwable $error): array => self::logEntry($provider->key(), $textString, $mood, $stringforhash, $path, $error)
        );
        self::$registeredCallables[$provider->key()] = $callable;
        \Synth\Bootstrap::setAt('SYNTH_TTS_DRIVERS', $provider->key(), $callable);
        \Synth\Bootstrap::set('TTS_IN_USE', $callable);
    }

    /**
     * True when no custom or mocked callable or provider override has replaced the native driver.
     */
    public static function isNativeCallable(string $key): bool
    {
        if (!self::has($key)) {
            return false;
        }
        $expectedClass = __NAMESPACE__ . '\\Drivers\\' . self::PROVIDER_DRIVERS[$key];
        if (isset(self::$providers[$key]) && get_class(self::$providers[$key]) !== $expectedClass) {
            return false;
        }
        $drivers = \Synth\Bootstrap::config('SYNTH_TTS_DRIVERS');
        if (!is_array($drivers) || !array_key_exists($key, $drivers)) {
            return true;
        }

        return isset(self::$registeredCallables[$key]) && $drivers[$key] === self::$registeredCallables[$key];
    }

    /**
     * What the media request log keeps of one spoken line: the text, the voice and the size of the audio, never the audio.
     *
     * @return array<string, mixed> see MediaRequestRecorder::measure()
     */
    private static function logEntry(string $key, mixed $text, mixed $mood, mixed $hash, mixed $path, ?\Throwable $error): array
    {
        $connector = new TTSConnector();
        $settings = \Synth\Bootstrap::config('TTS')[$connector->getProviderKeyFromDriver($key)] ?? [];
        $settings = is_array($settings) ? $settings : [];
        $voice = \Synth\Bootstrap::config('PATCH_OVERRIDE_VOICE') ?: ($settings[$connector->getVoiceFieldForDriver($key)] ?? '');
        $spoken = is_string($path) && $path !== '';
        // Drivers answer with soundcache/<key>.wav under the server root, or an absolute path for a cached line.
        $file = $spoken && !str_starts_with($path, '/') ? dirname(__DIR__, 2) . '/' . $path : $path;
        // Only these two drivers keep the provider's own reason.
        $reason = ['cartesia' => 'CARTESIA_LAST_ERROR_MESSAGE', 'inworld' => 'INWORLD_LAST_ERROR_MESSAGE'][$key] ?? null;
        $reason = $reason === null ? '' : trim((string) (\Synth\Bootstrap::config($reason) ?? ''));

        return [
            'driver' => $key,
            'model' => (string) ($settings['model'] ?? $settings['model_id'] ?? ''),
            'connector_id' => (int) (\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID') ?? 0),
            'input_text' => (string) $text,
            'details' => [
                'voice' => is_scalar($voice) ? basename((string) $voice) : '',
                'language' => (string) (\Synth\Bootstrap::config('PATCH_OVERRIDE_TTS_LANGUAGE') ?: ($settings['language'] ?? '')),
                'mood' => (string) $mood,
                'cache_key' => md5(trim((string) $hash)),
                'from_cache' => $spoken ? !MediaRequestRecorder::calledProvider() : null,
                'audio_bytes' => $spoken ? (@filesize($file) ?: null) : null,
            ],
            'error' => $spoken || $error !== null ? null : ($reason ?: 'The provider returned no audio.'),
            'secrets' => MediaRequestRecorder::secretsIn($settings),
        ];
    }

    /** True when $key names a provider in PROVIDER_DRIVERS. Only an exact key is accepted, never a path. */
    public static function has(string $key): bool
    {
        return isset(self::PROVIDER_DRIVERS[$key]);
    }

    /**
     * Includes the provider driver for $key and registers it, once per process.
     *
     * A later call for a key already loaded changes nothing (TTS_IN_USE stays as it is), as including a provider file a
     * second time did. Returns false, and loads nothing, when $key is not in PROVIDER_DRIVERS.
     */
    public static function load(string $key): bool
    {
        if (!self::has($key)) {
            return false;
        }
        if (!isset(self::$loaded[$key])) {
            self::$loaded[$key] = true;
            require_once dirname(__DIR__, 2) . '/lib/autoload.php';
            $class = self::PROVIDER_DRIVERS[$key];
            require_once __DIR__ . '/Drivers/' . $class . '.php';
            $class = __NAMESPACE__ . '\\Drivers\\' . $class;
            self::register(new $class());
        }

        return true;
    }

    public static function get(string $key): ?TtsProviderInterface
    {
        return self::$providers[$key] ?? null;
    }

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::$providers);
    }
}
