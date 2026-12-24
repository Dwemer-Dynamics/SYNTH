<?php

declare(strict_types=1);

namespace Synth\Tests\Drivers;

use PHPUnit\Framework\TestCase;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;
use Synth\Drivers\Llm\Response\JsonReplyStream;

final class OpenRouterSseTrailerTest extends TestCase
{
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
}
