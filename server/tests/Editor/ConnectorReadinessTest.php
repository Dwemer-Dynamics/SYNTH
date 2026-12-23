<?php declare(strict_types=1);

namespace Synth\Tests\Editor;

use PHPUnit\Framework\TestCase;
use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Editor\ConnectorReadiness;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\ApiBadge;

// Connector readiness from stored rows and in-memory keys. No database, no driver and no network.
final class ConnectorReadinessTest extends TestCase
{
    private const SECRET = 'sk-SECRET-READINESS-0042';
    private const SHARED_UUID = '0f0e0d0c-0b0a-4908-8706-050403020100';

    /** @var array<string, ApiBadge> keys by reference string */
    private array $keys = [];

    /** @var array<string, ApiBadge> global keys by lower-case provider label */
    private array $defaults = [];

    private function readiness(?array $row = null): ConnectorReadiness
    {
        return new ConnectorReadiness(
            static fn (string $type, int $id): ?array => $row,
            fn (ApiKeyRef $ref): ?ApiBadge => $this->keys[$ref->toString()] ?? null,
            fn (string $label): ?ApiBadge => $this->defaults[strtolower($label)] ?? null,
            fn (): array => array_values($this->keys),
        );
    }

    private function addKey(ApiKeyRef $ref, string $label, bool $hasKey, string $provider = '', string $origin = ''): ApiBadge
    {
        return $this->keys[$ref->toString()] = new ApiBadge($ref, $label, $provider, $origin, 0, $hasKey);
    }

    private static function stateOf(array $result): string
    {
        return $result['readiness']['status'];
    }

    public function testKeylessProvidersAreConfiguredWithoutAKey(): void
    {
        $readiness = $this->readiness();
        $local = $readiness->evaluate('llm', ['id' => 1, 'driver' => 'openaijson', 'model' => 'qwen',
            'url' => 'http://127.0.0.1:1234/v1/chat/completions']);
        $this->assertSame('configured', self::stateOf($local));
        $this->assertSame('optional', $local['key']['requirement']);
        $this->assertNull($local['key']['badge']);

        $this->assertSame('configured', self::stateOf($readiness->evaluate('llm', ['driver' => 'koboldcppjson', 'model' => 'm',
            'url' => 'http://127.0.0.1:5001/v1/chat/completions'])));
        $this->assertSame('configured', self::stateOf($readiness->evaluate('tts', ['driver' => 'pockettts', 'url' => ''])));
        $this->assertSame('configured', self::stateOf($readiness->evaluate('stt', ['driver' => 'parakeet'])));
        $this->assertSame('configured', self::stateOf($readiness->evaluate('itt', ['driver' => 'llamacpp', 'url' => 'http://127.0.0.1:8080/completion'])));
    }

    public function testAMissingRequiredKeyIsIncomplete(): void
    {
        $readiness = $this->readiness();
        $remote = $readiness->evaluate('llm', ['driver' => 'openrouterjson', 'model' => 'x/y', 'url' => 'https://openrouter.ai/api/v1/chat/completions']);
        $this->assertSame('incomplete', self::stateOf($remote));
        $this->assertSame('key_needed', $remote['readiness']['reason']);
        $this->assertSame('required', $remote['key']['requirement']);

        // openaijson at a public endpoint needs a key even though it needs none locally.
        $this->assertSame('key_needed', $readiness->evaluate('llm', ['driver' => 'openaijson', 'model' => 'gpt',
            'url' => 'https://api.openai.com/v1/chat/completions'])['readiness']['reason']);
        $this->assertSame('key_needed', $readiness->evaluate('stt', ['driver' => 'gemini'])['readiness']['reason']);
        $this->assertSame('key_needed', $readiness->evaluate('tts', ['driver' => '11labs'])['readiness']['reason']);

        // A named key that no store has, and a SYNTH-only key with nothing saved.
        $this->assertSame('key_missing', $readiness->evaluate('itt', ['driver' => 'openrouter', 'local_api_key_id' => 77])['readiness']['reason']);
        $this->addKey(ApiKeyRef::local(5), 'Empty', false);
        $empty = $readiness->evaluate('stt', ['driver' => 'deepgram', 'local_api_key_id' => 5]);
        $this->assertSame('key_empty', $empty['readiness']['reason']);
        $this->assertSame(['id' => 'local:5', 'store' => 'local', 'label' => 'Empty', 'configured' => false], $empty['key']['badge']);
    }

    public function testASavedKeyOrTheProviderDefaultMakesItConfigured(): void
    {
        $readiness = $this->readiness();
        $this->addKey(ApiKeyRef::local(3), 'Mine', true);
        $row = ['driver' => 'openrouterjson', 'model' => 'x/y', 'url' => 'https://openrouter.ai/api/v1/chat/completions'];
        $bound = $readiness->evaluate('llm', $row + ['local_api_key_id' => 3]);
        $this->assertSame('configured', self::stateOf($bound));
        $this->assertSame('selected', $bound['key']['source']);

        // TTS, STT and ITT fall back to the global key of their provider; an LLM needs a saved service to do so.
        $this->defaults['elevenlabs'] = new ApiBadge(ApiKeyRef::shared(self::SHARED_UUID), 'ElevenLabs', 'elevenlabs',
            'https://api.elevenlabs.io:443', 1, true);
        $fallback = $readiness->evaluate('tts', ['driver' => '11labs']);
        $this->assertSame('configured', self::stateOf($fallback));
        $this->assertSame('provider_default', $fallback['key']['source']);
        $this->defaults['openrouter'] = new ApiBadge(ApiKeyRef::shared(self::SHARED_UUID), 'OpenRouter', 'openrouter',
            'https://openrouter.ai:443', 1, true);
        $this->assertSame('key_needed', $readiness->evaluate('llm', $row)['readiness']['reason']);
    }

    public function testAGlobalKeyIsRefusedAtAnotherOrigin(): void
    {
        $readiness = $this->readiness();
        $this->addKey(ApiKeyRef::shared(self::SHARED_UUID), 'OpenAI', true, 'openai', 'https://api.openai.com:443');
        $row = ['driver' => 'openaijson', 'model' => 'gpt', 'api_key_id' => self::SHARED_UUID];
        $this->assertSame('configured', self::stateOf($readiness->evaluate('llm', $row + ['url' => 'https://api.openai.com/v1/chat/completions'])));
        $this->assertSame('key_origin', $readiness->evaluate('llm', $row + ['url' => 'https://elsewhere.example/v1/chat/completions'])['readiness']['reason']);
    }

    public function testDisabledConnectors(): void
    {
        $readiness = $this->readiness();
        foreach ([['tts', 'none'], ['tts', ''], ['stt', 'none'], ['stt', ' ']] as [$type, $driver]) {
            $result = $readiness->evaluate($type, ['driver' => $driver]);
            $this->assertSame('disabled', self::stateOf($result), "{$type} '{$driver}'");
            $this->assertFalse($result['readiness']['provider_tested']);
        }
        // LLM and ITT connectors have no off switch: a blank driver is incomplete.
        $this->assertSame('no_driver', $readiness->evaluate('llm', ['driver' => ''])['readiness']['reason']);
        $this->assertSame('no_driver', $readiness->evaluate('itt', ['driver' => null])['readiness']['reason']);
    }

    public function testIncompleteConfiguration(): void
    {
        $readiness = $this->readiness();
        $this->assertSame('unknown_driver', $readiness->evaluate('tts', ['driver' => 'no-such'])['readiness']['reason']);
        $this->assertSame('no_model', $readiness->evaluate('llm', ['driver' => 'koboldcppjson', 'model' => ' '])['readiness']['reason']);
        $this->assertSame('no_url', $readiness->evaluate('itt', ['driver' => 'custom'])['readiness']['reason']);
        $this->assertSame('bad_url', $readiness->evaluate('tts', ['driver' => 'pockettts', 'url' => 'ftp://127.0.0.1/x'])['readiness']['reason']);
        $this->assertSame('bad_url', $readiness->evaluate('tts', ['driver' => 'pockettts', 'url' => 'http://u:p@127.0.0.1:8024'])['readiness']['reason']);
    }

    public function testSecretsNeverReachAnAnswer(): void
    {
        $this->addKey(ApiKeyRef::local(9), 'Probe', true);
        $readiness = $this->readiness(['id' => 4, 'label' => 'Probe', 'driver' => 'openrouter', 'local_api_key_id' => 9,
            'url' => 'https://user:' . self::SECRET . '@openrouter.ai/api/v1/chat/completions#' . self::SECRET,
            'metadata' => json_encode(['API_KEY' => self::SECRET, 'model' => 'm', 'token' => self::SECRET])]);
        $answers = [$readiness->inspect('itt', 4)];
        foreach (ConnectorReadiness::TYPES as $type) {
            $answers[] = $readiness->setup($type);
        }
        $json = json_encode($answers, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::SECRET, $json);
        $this->assertStringNotContainsString('"API_KEY"', $json);
        $this->assertStringNotContainsString('"apikey"', $json);
        $this->assertSame('bad_url', $answers[0]['readiness']['reason']);
        $this->assertSame(['id' => 'local:9', 'store' => 'local', 'label' => 'Probe', 'provider' => '', 'origin' => '',
            'revision' => 0, 'configured' => true, 'key_id' => '9'], $answers[1]['badges'][0]);
    }

    public function testEveryAnswerIsAFixedMessageAndNeverProviderTested(): void
    {
        $readiness = $this->readiness();
        foreach (ConnectorReadiness::TYPES as $type) {
            foreach (ConnectorReadiness::driverNames($type) as $driver) {
                foreach ([[], ['url' => 'http://127.0.0.1:9/v1/chat/completions', 'model' => 'm']] as $extra) {
                    $state = $readiness->evaluate($type, ['driver' => $driver] + $extra)['readiness'];
                    $this->assertContains($state['message'], ConnectorReadiness::MESSAGES, "{$type}/{$driver}");
                    $this->assertFalse($state['provider_tested']);
                }
            }
        }
    }

    public function testSetupDescribesDriversAndKeyNeeds(): void
    {
        $setup = $this->readiness()->setup('stt');
        $drivers = array_column($setup['drivers'], null, 'name');
        $this->assertSame('required', $drivers['gemini']['api_key']);
        $this->assertSame('Google', $drivers['gemini']['default_key_provider']);
        $this->assertSame('optional', $drivers['parakeet']['api_key']);
        $this->assertTrue($drivers['none']['disables']);
        $this->assertFalse($setup['provider_tested']);

        $llm = array_column($this->readiness()->setup('llm')['drivers'], null, 'name');
        $this->assertSame('unless_local', $llm['openaijson']['api_key']);
        $this->assertNull($llm['openrouterjson']['default_key_provider']);
    }

    public function testUnknownTypeAndMissingRecord(): void
    {
        $this->assertSame('llm', ConnectorReadiness::typeOf('llm-connector'));
        $this->assertNull(ConnectorReadiness::typeOf('npc'));
        $this->assertNull(ConnectorReadiness::typeOf('x-connector'));
        try {
            $this->readiness(null)->inspect('tts', 12);
            $this->fail('A missing record must be refused.');
        } catch (EditError $refused) {
            $this->assertSame(404, $refused->getStatus());
        }
    }

    // The fallback labels mirror private maps of the legacy connector classes; this fails when the two drift apart.
    public function testDefaultKeyLabelsMatchTheLegacyConnectors(): void
    {
        $legacy = [
            'tts' => (new \ReflectionProperty(\Synth\Core\DbManager\Connectors\TTSConnector::class, 'apiBadgeLabelMap'))->getValue(),
            'stt' => (new \ReflectionProperty(\Synth\Core\DbManager\Connectors\STTConnector::class, 'apiBadgeLabelMap'))->getValue(),
            'itt' => (new \ReflectionClass(\Synth\Core\DbManager\Connectors\ITTConnector::class))->getConstant('API_BADGE_LABELS'),
        ];
        $this->assertSame($legacy, ConnectorReadiness::DEFAULT_KEY_LABELS);
        foreach (['tts', 'stt', 'itt'] as $type) {
            foreach (ConnectorReadiness::driverNames($type) as $driver) {
                $required = ConnectorReadiness::keyRequired($type, $driver, []);
                $this->assertSame($required, ConnectorReadiness::defaultKeyLabel($type, $driver) !== '', "{$type}/{$driver}");
            }
        }
    }
}
