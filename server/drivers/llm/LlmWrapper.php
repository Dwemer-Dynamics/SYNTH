<?php

declare(strict_types=1);

namespace Synth\Drivers\Llm;

use Synth\Core\LlmDriver;
use Synth\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Synth\Drivers\Llm\Logging\LlmCallLog;
use Synth\Drivers\Llm\Logging\LlmRequestRecorder;
use Synth\Drivers\Llm\Logging\LoggedLegacyConnector;

require_once dirname(__DIR__, 2) . '/core/contracts/dialogue.php';

/**
 * The single entry point application code uses for an LLM call.
 *
 * Two shapes live here:
 * - Typed drivers (OpenAiCompatibleDriver, PlayerRewriteDriver): the wrapper is itself the Synth\Core\LlmDriver the
 *   managers receive. It asks each driver in order whether it supports the stored connector row and streams through
 *   the first that does; none is "provider_unsupported", the same refusal a lone driver gave.
 * - Stateful providers: legacyConnector() maps the stored driver name (a connector row's "driver", the name saved
 *   configs use) through PROVIDER_DRIVERS and returns that provider driver from Drivers/
 *   (open/process/close/fast_request). A name that is not in the map is not a provider.
 *
 * Both shapes are logged to core_llm_request_log (Logging/): stream() here, and the stateful drivers through
 * LoggedLegacyConnector. The log is redacted and bounded, never breaks the request, and complements the per-request files
 * in log/ (which stay).
 */
final class LlmWrapper implements LlmDriver
{
    /** Provider name (the connector row's driver, as saved configs store it) => class in drivers/llm/Drivers/. */
    public const PROVIDER_DRIVERS = [
        'openaijson' => 'OpenAiJsonDriver',
        'openrouterjson' => 'OpenRouterJsonDriver',
        'groqjson' => 'GroqJsonDriver',
        'koboldcppjson' => 'KoboldCppJsonDriver',
        'player2json' => 'Player2JsonDriver',
        'google_openaijson' => 'GoogleOpenAiJsonDriver',
    ];

    /** Separate internal transport bounds from fields a fast request sends to the model. */
    public static function takeFastOptions(array &$parameters, int $byteLimit = 16 * 1024 * 1024): array
    {
        $http = [];
        foreach (['TIMEOUT' => 'timeout', 'CONNECT_TIMEOUT' => 'connect_timeout', 'READ_TIMEOUT' => 'read_timeout'] as $key => $name) {
            if (isset($parameters[$key]) && is_numeric($parameters[$key])) {
                $http[$name] = max(1.0, (float) $parameters[$key]);
            }
            unset($parameters[$key]);
        }
        $maxBytes = max(1, min($byteLimit, (int) ($parameters['MAX_RESPONSE_BYTES'] ?? $byteLimit)));
        $omitLogs = !empty($parameters['OMIT_PAYLOAD_LOGS']);
        unset($parameters['MAX_RESPONSE_BYTES'], $parameters['OMIT_PAYLOAD_LOGS']);

        return [$http, $maxBytes, $omitLogs];
    }

    /**
     * @param list<LlmDriver> $drivers asked in order; the first one that supports a connector streams it
     * @param string $purpose the request-log purpose of every call (a decision's provider call names its own)
     */
    public function __construct(
        private readonly array $drivers,
        private readonly ?LlmRequestRecorder $recorder = null,
        private readonly string $purpose = 'dialogue',
    ) {
        if ($drivers === []) {
            throw new \InvalidArgumentException('LlmWrapper needs at least one driver.');
        }
    }

    public function supports(array $connector): bool
    {
        return $this->driverFor($connector) !== null;
    }

    public function stream(array $connector, array $messages, callable $onText, ?int &$callId = null): void
    {
        $driver = $this->driverFor($connector);
        if ($driver === null) {
            throw new \DomainException('provider_unsupported');
        }
        $log = new LlmCallLog($this->recorder ?? new DatabaseLlmRequestRecorder(), generatedText: true);
        $reply = '';
        $providerUsage = null;
        $name = method_exists($driver, 'getName') ? (string) $driver->getName() : $driver::class;
        // Capture this attempt before any text callback can start a nested provider call.
        $callId = $log->begin('stream', $name, (string) ($connector['model'] ?? ''), isset($connector['id']) ? (int) $connector['id'] : null,
            $this->purpose, ['call' => 'stream', 'usage_source' => 'provider_trailer_v1',
                'connector' => self::connectorSummary($connector), 'messages' => $messages]);
        try {
            $deliver = static function ($text) use ($onText, &$reply): void {
                $reply .= (string) $text;
                $onText($text);
            };
            // Other drivers still implement only the three-argument text interface.
            if ($driver instanceof OpenAiCompatibleDriver || $driver instanceof PlayerRewriteDriver) {
                $driver->stream($connector, $messages, $deliver, $providerUsage);
            } else {
                $driver->stream($connector, $messages, $deliver);
            }
        } catch (\Throwable $error) {
            $log->end(LlmCallLog::statusFor($error), $reply, $error);
            throw $error;
        }
        $log->end('completed', $reply, providerUsage: $providerUsage);
    }

    /**
     * The connector fields a replay needs to find its connector again, without any key.
     *
     * @return array<string, mixed>
     */
    private static function connectorSummary(array $connector): array
    {
        $summary = [];
        foreach (['id', 'driver', 'model', 'url', 'label'] as $field) {
            if (isset($connector[$field]) && is_scalar($connector[$field])) {
                $summary[$field] = $connector[$field];
            }
        }

        return $summary;
    }

    /** Returns the first driver that supports the connector row, or null. */
    public function driverFor(array $connector): ?LlmDriver
    {
        foreach ($this->drivers as $driver) {
            if ($driver->supports($connector)) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * True when $driver names a stateful provider in PROVIDER_DRIVERS.
     *
     * Only an exact provider name is accepted, never a path.
     */
    public static function hasLegacyConnector(string $driver): bool
    {
        return isset(self::PROVIDER_DRIVERS[$driver]);
    }

    /**
     * Returns a new instance of the provider driver that PROVIDER_DRIVERS maps $driver to.
     *
     * Wrapped in LoggedLegacyConnector unless $logged is false (the replay tool's own control calls, and callers that
     * never logged); $connectorRow is the stored connector row, which tells the log the connector id and model.
     *
     * @throws \InvalidArgumentException When the name is not a provider in PROVIDER_DRIVERS.
     */
    public static function legacyConnector(string $driver, ?array $connectorRow = null, bool $logged = true, ?DiaryDispatch $diary = null): object
    {
        $provider = self::loadLegacyConnector($driver);

        return $logged || $diary !== null ? new LoggedLegacyConnector($provider, $driver, $connectorRow, diary: $diary) : $provider;
    }

    private static function loadLegacyConnector(string $driver): object
    {
        if (!self::hasLegacyConnector($driver)) {
            throw new \InvalidArgumentException("LLM connector \"{$driver}\" is not available.");
        }
        $class = self::PROVIDER_DRIVERS[$driver];
        require_once __DIR__ . '/Drivers/' . $class . '.php';
        $class = __NAMESPACE__ . '\\Drivers\\' . $class;

        return new $class();
    }
}
