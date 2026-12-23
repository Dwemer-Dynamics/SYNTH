<?php

declare(strict_types=1);

namespace Synth\Tests\Llm;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Drivers\Llm\Drivers\OpenRouterJsonDriver;

require_once dirname(__DIR__, 2) . '/drivers/llm/Drivers/OpenRouterJsonDriver.php';

final class OpenRouterReasoningMetadataTest extends TestCase
{
    protected function tearDown(): void
    {
        Bootstrap::forget('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
        Bootstrap::forget('CONNECTOR');
        parent::tearDown();
    }

    /**
     * metadata.reasoning becomes OpenRouter's reasoning object; max_tokens wins over effort.
     *
     * @param array<string, mixed> $metadata
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('reasoningSettings')]
    public function testResolveReasoningPayload(array $metadata, bool $reasoningModel, ?array $expected): void
    {
        $connectorConfig = ['reasoning_model' => $reasoningModel];
        if (array_key_exists('reasoning', $metadata)) {
            $connectorConfig['metadata'] = $metadata;
        }
        $actual = OpenRouterJsonDriver::resolveReasoningPayload($connectorConfig);
        self::assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool, 2: array<string, mixed>|null}>
     */
    public static function reasoningSettings(): array
    {
        return [
            'nothing set' => [[], false, null],
            'reasoning model fix only' => [[], true, ['exclude' => true]],
            'effort and mode' => [['reasoning' => ['effort' => 'low', 'mode' => 'pro']], false, ['effort' => 'low', 'mode' => 'pro']],
            'max tokens wins over effort' => [['reasoning' => ['effort' => 'high', 'max_tokens' => 800]], false, ['max_tokens' => 800]],
            'explicit exclude false beats the fix' => [['reasoning' => ['enabled' => true, 'exclude' => false]], true, ['enabled' => true, 'exclude' => false]],
            'disabled sends only enabled and exclude' => [['reasoning' => ['enabled' => false, 'effort' => 'high', 'mode' => 'pro']], true, ['enabled' => false, 'exclude' => true]],
            'empty object' => [['reasoning' => []], false, null],
        ];
    }

    public function testExtractsReasoningFromCurrentConnectorRowJsonMetadata(): void
    {
        Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', [
            'driver' => 'openrouterjson',
            'metadata' => json_encode(['reasoning' => ['enabled' => true, 'effort' => 'medium', 'exclude' => true, 'mode' => 'standard']], JSON_THROW_ON_ERROR),
        ]);

        $resolved = OpenRouterJsonDriver::resolveReasoningPayload(['reasoning_model' => false]);
        self::assertSame([
            'enabled' => true,
            'exclude' => true,
            'effort' => 'medium',
            'mode' => 'standard',
        ], $resolved);
    }

    public function testIgnoresNonOpenRouterCurrentConnectorRow(): void
    {
        Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', [
            'driver' => 'openaijson',
            'metadata' => json_encode(['reasoning' => ['effort' => 'high']], JSON_THROW_ON_ERROR),
        ]);

        self::assertNull(OpenRouterJsonDriver::resolveReasoningPayload(['reasoning_model' => false]));
    }

    #[DataProvider('invalidReasoningSettings')]
    public function testInvalidOpenRouterReasoningIsRejected(mixed $reasoning, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        OpenRouterJsonDriver::validateReasoning($reasoning);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidReasoningSettings(): array
    {
        return [
            'not an object' => ['high', 'must be an object'],
            'list instead of object' => [['low'], 'must be an object'],
            'unknown key' => [['budget' => 100], 'unknown keys: budget'],
            'effort' => [['effort' => 'extreme'], 'effort must be one of'],
            'max tokens zero' => [['max_tokens' => 0], 'max_tokens must be a whole number'],
            'max tokens string' => [['max_tokens' => '256'], 'max_tokens must be a whole number'],
            'enabled not bool' => [['enabled' => 'yes'], 'enabled must be true or false'],
            'exclude not bool' => [['exclude' => 1], 'exclude must be true or false'],
            'mode' => [['mode' => 'deep'], 'mode must be standard or pro'],
        ];
    }
}
