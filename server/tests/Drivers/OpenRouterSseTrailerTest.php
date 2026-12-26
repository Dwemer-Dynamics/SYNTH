<?php

declare(strict_types=1);

namespace Synth\Tests\Drivers;

use PHPUnit\Framework\TestCase;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;
use Synth\Drivers\Llm\Response\JsonReplyStream;

final class OpenRouterSseTrailerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 2) . '/lib/legacy_logger.php';
        require_once dirname(__DIR__, 2) . '/drivers/llm/Drivers/OpenRouterJsonDriver.php';
    }

    public function testParseSseLineAcceptsOpenRouterRepeatedEmptyStopUsageTrailer(): void
    {
        $terminal = null;
        $usageCounts = null;

        $first = OpenAiCompatibleDriver::parseSseLine(
            'data: {"id":"gen-1","choices":[{"index":0,"delta":{"content":"{\"message\":\"ok\"}","role":"assistant"},"finish_reason":null}]}',
            $terminal,
            $usageCounts
        );
        self::assertSame('{"message":"ok"}', $first);
        self::assertNull($terminal);

        $stop = OpenAiCompatibleDriver::parseSseLine(
            'data: {"id":"gen-1","choices":[{"index":0,"delta":{"content":"","role":"assistant"},"finish_reason":"stop","native_finish_reason":"stop"}]}',
            $terminal,
            $usageCounts
        );
        self::assertSame('', $stop);
        self::assertSame('stop', $terminal);

        $trailer = OpenAiCompatibleDriver::parseSseLine(
            'data: {"id":"gen-1","provider":"DeepInfra","service_tier":"default","choices":[{"index":0,"delta":{"content":"","role":"assistant"},"finish_reason":"stop","native_finish_reason":"stop"}],"usage":{"prompt_tokens":24,"completion_tokens":16,"total_tokens":40,"cost":0.00001}}',
            $terminal,
            $usageCounts
        );
        self::assertSame('', $trailer);
        self::assertSame('usage', $terminal);
        self::assertSame(['prompt_tokens' => 24, 'completion_tokens' => 16, 'total_tokens' => 40], $usageCounts);

        $done = OpenAiCompatibleDriver::parseSseLine('data: [DONE]', $terminal, $usageCounts);
        self::assertSame('', $done);
        self::assertSame('done', $terminal);
    }

    public function testJsonReplyStreamAcceptsOpenRouterUsageTrailerAndRejectsAdversarialTrailers(): void
    {
        $raw = implode("\n", [
            'data: {"id":"gen-1","choices":[{"index":0,"delta":{"content":"{\"character\":\"Preston\",\"message\":\"Stay sharp.\"}","role":"assistant"},"finish_reason":null}]}',
            '',
            'data: {"id":"gen-1","choices":[{"index":0,"delta":{"content":"","role":"assistant"},"finish_reason":"stop"}]}',
            '',
            'data: {"id":"gen-1","choices":[{"index":0,"delta":{"content":"","role":"assistant"},"finish_reason":"stop"}],"usage":{"prompt_tokens":24,"completion_tokens":16,"total_tokens":40}}',
            '',
            'data: [DONE]',
            '',
        ]);

        $stream = new JsonReplyStream();
        $fp = fopen('php://memory', 'r+');
        self::assertIsResource($fp);
        fwrite($fp, $raw);
        rewind($fp);

        $buffer = '';
        while (!feof($fp)) {
            $line = fgets($fp);
            $event = $stream->event($fp, $line, true);
            self::assertNotFalse($event, 'Valid OpenRouter SSE stream with repeated empty stop usage trailer must not fail.');
            if (is_array($event)) {
                $buffer .= (string) ($event['choices'][0]['delta']['content'] ?? '');
            }
        }
        fclose($fp);

        $reply = $stream->snapshot($buffer, true, '');
        self::assertIsArray($reply);
        self::assertSame('Stay sharp.', $reply['message']);

        // Adversarial 1: post-stop trailer carrying non-empty delta.content must fail.
        $terminal = 'stop';
        try {
            OpenAiCompatibleDriver::parseSseLine(
                'data: {"id":"gen-2","choices":[{"index":0,"delta":{"content":"injected"},"finish_reason":"stop"}],"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}',
                $terminal
            );
            self::fail('Expected post-stop trailer with content to be rejected.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Adversarial 2: post-stop trailer with finish_reason=length must fail.
        $terminal = 'stop';
        try {
            OpenAiCompatibleDriver::parseSseLine(
                'data: {"id":"gen-3","choices":[{"index":0,"delta":{"content":""},"finish_reason":"length"}],"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}',
                $terminal
            );
            self::fail('Expected post-stop trailer with finish_reason=length to be rejected.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Adversarial 3: duplicate usage trailer after terminal=usage must fail.
        $terminal = 'usage';
        try {
            OpenAiCompatibleDriver::parseSseLine(
                'data: {"id":"gen-4","choices":[{"index":0,"delta":{"content":""},"finish_reason":"stop"}],"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}',
                $terminal
            );
            self::fail('Expected second usage trailer to be rejected.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Adversarial 4: post-stop duplicate choice without usage must fail.
        $terminal = 'stop';
        try {
            OpenAiCompatibleDriver::parseSseLine(
                'data: {"id":"gen-5","choices":[{"index":0,"delta":{"content":""},"finish_reason":"stop"}]}',
                $terminal
            );
            self::fail('Expected post-stop duplicate choice without usage to be rejected.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testOpenRouterDriverResetsStreamStateCapturesTrailingUsageAndKeepsBaseTimeout(): void
    {
        $driver = new \Synth\Drivers\Llm\Drivers\OpenRouterJsonDriver();
        $ref = new \ReflectionClass($driver);

        $streamRaw = implode("\n", [
            'data: {"id":"gen-u1","model":"test/model","choices":[{"index":0,"delta":{"content":"{\"character\":\"Piper\",\"message\":\"Hello.\"}","role":"assistant"},"finish_reason":null}]}',
            '',
            'data: {"id":"gen-u1","model":"test/model","choices":[{"index":0,"delta":{"content":"","role":"assistant"},"finish_reason":"stop"}],"usage":{"prompt_tokens":15,"completion_tokens":5,"total_tokens":20}}',
            '',
            'data: [DONE]',
            '',
        ]);
        $fp = fopen('php://memory', 'r+');
        self::assertIsResource($fp);
        fwrite($fp, $streamRaw);
        rewind($fp);

        $reset = $ref->getMethod('resetReply');
        $reset->invoke($driver);
        self::assertNull($ref->getProperty('_lastStreamedObject')->getValue($driver));
        self::assertNull($ref->getProperty('_streamUsage')->getValue($driver));

        $driver->primary_handler = $fp;
        while (!feof($fp)) {
            $driver->process();
        }
        fclose($fp);

        $lastObj = $ref->getProperty('_lastStreamedObject')->getValue($driver);
        $usage = $ref->getProperty('_streamUsage')->getValue($driver);
        self::assertIsArray($lastObj);
        self::assertSame('gen-u1', $lastObj['id'] ?? null);
        self::assertSame(['prompt_tokens' => 15, 'completion_tokens' => 5, 'total_tokens' => 20], $usage);

        // Resetting for a second stream clears both _lastStreamedObject and _streamUsage.
        $reset->invoke($driver);
        self::assertNull($ref->getProperty('_lastStreamedObject')->getValue($driver));
        self::assertNull($ref->getProperty('_streamUsage')->getValue($driver));
    }

    public function testOpenRouterDriverDoesNotRecordOkForUsageOnlyOrEmptyStream(): void
    {
        $driver = new \Synth\Drivers\Llm\Drivers\OpenRouterJsonDriver();
        $recordedAudit = [];
        $capturedTimeout = null;

        $fakeDb = new class($recordedAudit) {
            public function __construct(public array &$rows) {}
            public function escape(string $value): string { return addslashes($value); }
            public function fetchOne(string $query = ''): array { return []; }
            public function fetchAll(string $query = ''): array { return []; }
            public function insert(string $table, array $row): bool
            {
                $this->rows[] = [$table, $row];
                return true;
            }
        };

        $prevDb = \Synth\Bootstrap::config('db');
        $prevConnector = \Synth\Bootstrap::config('CONNECTOR');
        $prevFuncs = \Synth\Bootstrap::config('FUNCTIONS_ARE_ENABLED');
        $prevResp = \Synth\Bootstrap::config('responseTemplate');
        $prevPlayer = \Synth\Bootstrap::config('PLAYER_NAME');
        $prevSynthName = \Synth\Bootstrap::config('SYNTH_NAME');
        $prevTimeout = \Synth\Bootstrap::config('HTTP_TIMEOUT');
        $prevMock = \Synth\Bootstrap::config('mockConnectorSend');
        $prevMeta = \Synth\Bootstrap::config('mockConnectorResponseMetaData');

        try {
            \Synth\Bootstrap::set('db', $fakeDb);
            \Synth\Bootstrap::set('PLAYER_NAME', 'Sole Survivor');
            \Synth\Bootstrap::set('SYNTH_NAME', 'Piper');
            \Synth\Bootstrap::set('HTTP_TIMEOUT', 15);
            \Synth\Bootstrap::set('CONNECTOR', [
                'openrouterjson' => [
                    'model' => 'openai/gpt-4o-mini',
                    'reasoning_model' => true,
                    'url' => 'https://openrouter.ai/api/v1/chat/completions',
                    'API_KEY' => 'test-key',
                    'max_tokens' => 64,
                    'temperature' => 1.0,
                    'presence_penalty' => 0.0,
                    'frequency_penalty' => 0.0,
                    'repetition_penalty' => 1.0,
                    'top_p' => 1.0,
                    'min_p' => 0.0,
                    'top_a' => 0.0,
                    'top_k' => 0,
                    'ENFORCE_JSON' => false,
                ],
            ]);
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
            \Synth\Bootstrap::set('responseTemplate', ['character' => '', 'message' => '']);
            \Synth\Bootstrap::set('mockConnectorSend', static function (string $url, $context) use (&$capturedTimeout) {
                $opts = stream_context_get_options($context);
                $capturedTimeout = $opts['http']['timeout'] ?? null;
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, implode("\n", [
                    'data: {"id":"gen-empty","choices":[{"index":0,"delta":{"content":"","role":"assistant"},"finish_reason":"stop"}],"usage":{"prompt_tokens":10,"completion_tokens":0,"total_tokens":10}}',
                    '',
                    'data: [DONE]',
                    '',
                ]));
                rewind($stream);
                return $stream;
            });
            \Synth\Bootstrap::set('mockConnectorResponseMetaData', static fn (): array => [
                'wrapper_data' => ['HTTP/1.1 200 OK'],
            ]);

            $contextData = [
                ['role' => 'system', 'content' => '<roleplay_instructions>Stay in character.</roleplay_instructions>'],
                ['role' => 'user', 'content' => 'Hello.'],
            ];
            $driver->open($contextData, []);
            while ($driver->primary_handler && !feof($driver->primary_handler)) {
                $driver->process();
            }
            $driver->close('usage_only_stream_test');

            // With HTTP_TIMEOUT=15 and a reasoning model, timeout matches base max(15, 90) = 90.
            self::assertSame(90, $capturedTimeout);

            // Usage-only stream with no reply content must record ERROR|INVALID JSON RESPONSE while preserving provider usage.
            self::assertNotEmpty($recordedAudit);
            [$table, $row] = end($recordedAudit);
            self::assertSame('core_audit_request', $table);
            self::assertSame('ERROR|INVALID JSON RESPONSE', $row['result'] ?? null);
            self::assertSame(
                json_encode(['prompt_tokens' => 10, 'completion_tokens' => 0, 'total_tokens' => 10]),
                $row['usage'] ?? null
            );
        } finally {
            \Synth\Bootstrap::set('db', $prevDb);
            \Synth\Bootstrap::set('CONNECTOR', $prevConnector);
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', $prevFuncs);
            \Synth\Bootstrap::set('responseTemplate', $prevResp);
            if ($prevPlayer === null) {
                \Synth\Bootstrap::forget('PLAYER_NAME');
            } else {
                \Synth\Bootstrap::set('PLAYER_NAME', $prevPlayer);
            }
            if ($prevSynthName === null) {
                \Synth\Bootstrap::forget('SYNTH_NAME');
            } else {
                \Synth\Bootstrap::set('SYNTH_NAME', $prevSynthName);
            }
            if ($prevTimeout === null) {
                \Synth\Bootstrap::forget('HTTP_TIMEOUT');
            } else {
                \Synth\Bootstrap::set('HTTP_TIMEOUT', $prevTimeout);
            }
            if ($prevMock === null) {
                \Synth\Bootstrap::forget('mockConnectorSend');
            } else {
                \Synth\Bootstrap::set('mockConnectorSend', $prevMock);
            }
            if ($prevMeta === null) {
                \Synth\Bootstrap::forget('mockConnectorResponseMetaData');
            } else {
                \Synth\Bootstrap::set('mockConnectorResponseMetaData', $prevMeta);
            }
        }
    }
}
