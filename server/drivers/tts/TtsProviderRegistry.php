<?php

declare(strict_types=1);

namespace Synth\Drivers\Tts;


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

    /** @var array<string, true> keys load() has already included and registered */
    private static array $loaded = [];

    public static function register(TtsProviderInterface $provider): void
    {
        self::$providers[$provider->key()] = $provider;
        $callable = static fn($textString, $mood = 'default', $stringforhash = '') => $provider->synthesize($textString, $mood, $stringforhash);
        \Synth\Bootstrap::setAt('SYNTH_TTS_DRIVERS', $provider->key(), $callable);
        \Synth\Bootstrap::set('TTS_IN_USE', $callable);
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
