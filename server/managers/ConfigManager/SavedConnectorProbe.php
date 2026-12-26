<?php

// One synthetic request through the selected driver. No game context, transcript or generated media leaves this class.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Bootstrap;
use Synth\Core\DbManager\Connectors\{ITTConnector, LLMConnector, STTConnector, TTSConnector};
use Synth\Drivers\Itt\{IttRequest, IttWrapper};
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;
use Synth\Drivers\Llm\PlayerRewriteDriver;
use Synth\Drivers\Stt\{SttRequest, SttWrapper};
use Synth\Managers\DecisionManager\{ChoiceQuestion, TypedChoice};
use Synth\Managers\TtsStudio\{VoicePreviewManager, VoiceSampleStore};

final class SavedConnectorProbe
{
    // Saved tests must never fill missing destinations from runtime globals or schema defaults.
    public static function hasDestination(string $kind, array $row): bool
    {
        $url = trim((string) ($row['url'] ?? ''));
        if ($kind !== 'tts' && $kind !== 'stt') {
            return LLMConnector::validEndpoint($url);
        }

        $store = $kind === 'tts' ? new TTSConnector() : new STTConnector();
        $driver = $store->normalizeDriverValue($row['driver'] ?? '');
        if ($store instanceof TTSConnector && $store->isSchemaSeedRow($row)) {
            return false;
        }
        if ($store->driverSupportsEditableUrl($driver)) {
            return LLMConnector::validEndpoint($url);
        }
        // Fixed providers ignore custom URLs. One speech input driver also checks the origin.
        if ($kind === 'stt' && $driver === 'deepgram') {
            return STTConnector::deepgramEndpoint($row) !== null;
        }
        if ($url !== '') {
            return false;
        }
        if ($driver === 'azure') {
            $region = $store->decodeMetadata($row['metadata'] ?? null)['region'] ?? null;
            return is_string($region) && preg_match('/^[a-z][a-z0-9-]{0,39}$/iD', $region) === 1;
        }
        return true;
    }

    // Only single-request drivers that honor the selected voice. Other auditions may sync samples or retry.
    public static function supportsVoice(array $row, array $voice): bool
    {
        $driver = strtolower(trim((string) ($row['driver'] ?? '')));
        $name = $voice[0] ?? null;
        if (!VoiceSampleStore::isValidId($name) || $name === '0') {
            return false;
        }
        $speaker = $voice[1] ?? '';
        return match ($driver) {
            '11labs', 'azure', 'deepgram', 'kokoro', 'mimic3', 'openai', 'pockettts', 'omnivoice' => true,
            // Both drivers replace the narrator alias. The second also casts the speaker ID to an integer.
            'melotts' => strcasecmp($name, 'thenarrator') !== 0,
            'piper-tts' => strcasecmp($name, 'thenarrator') !== 0
                && ($speaker === '' || ((string) (int) $speaker === $speaker && (int) $speaker > 0)),
            default => false,
        };
    }

    // Each POST has its own runtime globals. Reuse the exact row checked by the plan.
    public static function run(string $kind, array $row, array $voice): bool
    {
        if (!self::hasDestination($kind, $row) || ($kind === 'tts' && !self::supportsVoice($row, $voice))) {
            return false;
        }
        require_once dirname(__DIR__, 2) . '/drivers/llm/Native/provider_stream.php';
        Bootstrap::set('SYNTH_SAVED_CONNECTOR_TEST', true);
        if ($kind === 'llm') {
            return trim(self::chat($row, [['role' => 'user', 'content' => 'Reply with OK.']], 15000, 16)) !== '';
        }
        if ($kind === 'decision' || $kind === 'choice') {
            return self::decision($row, $kind === 'decision');
        }
        if ($kind === 'tts') {
            [$name, $id, $language] = $voice;
            Bootstrap::set('PATCH_OVERRIDE_VOICE_ID', $id);
            Bootstrap::set('PATCH_OVERRIDE_TTS_LANGUAGE', $language);
            if (isset($voice[3])) {
                Bootstrap::set('PATCH_OVERRIDE_TTS_OPTIONS', $voice[3]);
            } else {
                Bootstrap::forget('PATCH_OVERRIDE_TTS_OPTIONS');
            }
            $preview = new VoicePreviewManager(Bootstrap::enginePath());
            return $preview->audition((int) $row['id'], $name, 'Hello there.', $row)['audio'] !== '';
        }
        return self::media($kind, $row);
    }

    // Keep the saved transport and model, but cap time and output and disallow redirects and alternate providers.
    private static function chat(array $row, array $messages, int $milliseconds, int $tokens): string
    {
        $active = static function (): void {
            if (connection_aborted()) {
                throw new \RuntimeException('cancelled');
            }
        };
        $open = static function (string $url, $context) use ($active, $row): \SynthProviderStream {
            stream_context_set_option($context, 'http', 'follow_location', 0);
            if ($row['driver'] === 'openrouterjson') {
                $http = stream_context_get_options($context)['http'];
                $body = json_decode($http['content'], true, 32, JSON_THROW_ON_ERROR);
                $body['provider']['allow_fallbacks'] = false;
                stream_context_set_option($context, 'http', 'content', json_encode($body, JSON_THROW_ON_ERROR));
            }
            return new \SynthProviderStream($url, $context, 65536, $active, (int) $row['id']);
        };
        $driver = new PlayerRewriteDriver($active, static fn (array $stored): array =>
            ['max_tokens' => $tokens, 'temperature' => 0] + (new LLMConnector())->dialogueProviderConfig($stored),
            65536, $open, $milliseconds / 1000);
        $text = '';
        $driver->stream($row, $messages, static function (string $chunk) use (&$text): void {
            $text .= $chunk;
        });
        return $text;
    }

    // The ordinary local fallback is never evidence of a provider reply.
    private static function decision(array $row, bool $dedicated): bool
    {
        $question = new ChoiceQuestion('connector.test', 'Pick the color of a clear daytime sky.', [], [
            ['id' => 'blue', 'description' => 'Blue'], ['id' => 'red', 'description' => 'Red'],
        ], 'red', timeoutMs: 10000);
        if ($dedicated) {
            $route = JevDecisionsDriver::fromSavedRow($row);
            if (!$route) {
                return false;
            }
            $test = new TypedChoice(decide: static fn (ChoiceQuestion $q, int $ms): array =>
                JevDecisionsDriver::post(JevDecisionsDriver::requestBody($q, $route['model']), $route['key'], $ms));
        } else {
            $test = new TypedChoice(complete: static fn (array $messages, int $ms): string =>
                self::chat($row, $messages, $ms, 96));
        }
        return $test->choose($question)->isFromModel();
    }

    // Fixed local samples only. Neither a user upload nor a microphone or screenshot is accepted.
    private static function media(string $kind, array $row): bool
    {
        $speech = $kind === 'stt';
        $file = tmpfile();
        if (!$file) {
            return false;
        }
        try {
            // Synthetic 16 kHz mono greeting and a blue circle on white. Both ship as text assets.
            $name = $speech ? 'hello.wav.gz.b64' : 'circle.png.b64';
            $bytes = base64_decode(file_get_contents(__DIR__ . '/' . $name), true);
            if ($speech) {
                $bytes = gzdecode($bytes, 65536);
            }
            if (!$bytes || fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)) {
                return false;
            }
            $path = stream_get_meta_data($file)['uri'];
            $connector = $speech ? new STTConnector() : new ITTConnector();
            $connector->setOldGlobals($row);
            if ($speech) {
                $driver = Bootstrap::config('STTFUNCTION');
                $settings = Bootstrap::config('STT')[$connector->getProviderKeyFromDriver($driver)];
                $config = ['api_key' => $settings['API_KEY'] ?? '', 'timeout' => 20];
                if ($driver === 'localwhisper') {
                    $config['url'] = $settings['URL'] ?? '';
                    $config['form_field'] = $settings['FORMFIELD'] ?? 'file';
                    if ((!empty($row['url']) && trim($row['url']) !== trim($config['url']))
                        || !LLMConnector::validEndpoint($config['url']) || !preg_match('/^[\w.-]{1,64}$/D', $config['form_field'])) {
                        return false;
                    }
                }
                $config['language'] = $settings['LANG'] ?? $settings['LANGUAGE'] ?? (in_array($driver, ['azure', 'inworld'], true) ? 'en-US' : 'en');
                $config['region'] = $settings['region'] ?? 'eastus';
                if (!preg_match('/^[a-z0-9-]{1,40}$/iD', $config['region'])
                    || !preg_match('/^[a-z0-9_-]{1,40}$/iD', $config['language'])) {
                    return false;
                }
                if (isset($settings['MODEL']) || isset($settings['MODEL_ID'])) {
                    $config['model'] = $settings['MODEL'] ?? $settings['MODEL_ID'];
                }
                $text = SttWrapper::transcribe($driver, $config, new SttRequest($path))->text;
            } else {
                $driver = Bootstrap::config('ITTFUNCTION');
                $settings = Bootstrap::config('ITT')[$driver];
                $text = IttWrapper::describe($driver, [
                    'url' => $settings['url'] ?? $settings['URL'] ?? '', 'api_key' => $settings['API_KEY'] ?? '',
                    'model' => $settings['model'] ?? '', 'detail' => 'low', 'max_tokens' => 64,
                    'prompt' => 'Name the shape and color in a few words.', 'timeout' => 20,
                ], new IttRequest($path, ''));
            }
            return trim($text) !== '' && strlen($text) <= 4096 && preg_match('//u', $text) === 1;
        } finally {
            fclose($file);
        }
    }
}
