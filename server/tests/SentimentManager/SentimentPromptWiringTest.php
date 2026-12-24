<?php

declare(strict_types=1);

namespace Synth\Tests\SentimentManager;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Managers\ActionsManager\CompanionOrders;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/workers/Profiles/Native/dynamic_update_util.php';

/**
 * Verifies SentimentManager::promptBlock() wiring in CompanionOrders and dynamic_update_util:
 * returns formatted sentiment text when available and degrades cleanly to null on exceptions.
 */
final class SentimentPromptWiringTest extends TestCase
{
    private array $savedKeys = [];

    protected function setUp(): void
    {
        $this->savedKeys = [];
        foreach (['PLAYER_NAME', 'gameRequest', 'SYNTH_REQUEST_EVENT'] as $key) {
            if (Bootstrap::has($key)) {
                $this->savedKeys[$key] = Bootstrap::config($key);
            }
            Bootstrap::forget($key);
        }
    }

    protected function tearDown(): void
    {
        foreach (['PLAYER_NAME', 'gameRequest', 'SYNTH_REQUEST_EVENT'] as $key) {
            if (array_key_exists($key, $this->savedKeys)) {
                Bootstrap::set($key, $this->savedKeys[$key]);
            } else {
                Bootstrap::forget($key);
            }
        }
    }

    public function testCompanionOrdersReadPlayerAttitudeReturnsSentimentText(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Nate');
        $captured = null;
        $reader = static function (string $pt, int $npcId, int $gamets, string $npcName, string $playerName) use (&$captured): string {
            $captured = [$pt, $npcId, $gamets, $npcName, $playerName];
            return 'Piper Wright regards Nate as Friend (Affection: 72, Trust: 65).';
        };

        $event = ['payload' => ['world' => ['game_time_ticks' => 987654]]];
        $result = CompanionOrders::readPlayerAttitude(null, $event, 'pt-main', 42, 'Piper Wright', $reader);

        self::assertSame('Piper Wright regards Nate as Friend (Affection: 72, Trust: 65).', $result);
        self::assertSame(['pt-main', 42, 987654, 'Piper Wright', 'Nate'], $captured);
    }

    public function testCompanionOrdersReadPlayerAttitudeReturnsNullOnException(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Nate');
        $throwingReader = static function (): string {
            throw new \RuntimeException('simulated sentiment database failure');
        };

        $result = CompanionOrders::readPlayerAttitude(
            null,
            ['payload' => ['world' => ['game_time_ticks' => 12345]]],
            'pt-main',
            42,
            'Piper Wright',
            $throwingReader
        );

        self::assertNull($result);
    }

    public function testCompanionOrdersReadPlayerAttitudeReturnsNullOnBlankBlock(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Nate');
        $emptyReader = static fn (): ?string => '   ';

        self::assertNull(CompanionOrders::readPlayerAttitude(null, [], 'pt-main', 42, 'Piper Wright', $emptyReader));
    }

    public function testDynamicProfilePlayerSentimentReturnsSentimentText(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Nora');
        Bootstrap::set('SYNTH_REQUEST_EVENT', [
            'json' => ['payload' => ['playthrough_id' => 'pt-profile', 'world' => ['game_time_ticks' => 54321]]],
        ]);
        $captured = null;
        $reader = static function (string $pt, int $npcId, int $gamets, string $npcName, string $playerName) use (&$captured): string {
            $captured = [$pt, $npcId, $gamets, $npcName, $playerName];
            return 'Nick Valentine regards Nora as Trusted Partner (Trust: 80).';
        };

        $result = \synthDynamicProfilePlayerSentiment(['id' => 17], 'Nick Valentine', $reader);

        self::assertSame('Nick Valentine regards Nora as Trusted Partner (Trust: 80).', $result);
        self::assertSame(['pt-profile', 17, 54321, 'Nick Valentine', 'Nora'], $captured);
    }

    public function testDynamicProfilePlayerSentimentReturnsNullOnException(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Nora');
        Bootstrap::set('SYNTH_REQUEST_EVENT', [
            'json' => ['payload' => ['playthrough_id' => 'pt-profile', 'world' => ['game_time_ticks' => 54321]]],
        ]);
        $throwingReader = static function (): string {
            throw new \RuntimeException('sentiment read failed');
        };

        self::assertNull(\synthDynamicProfilePlayerSentiment(['id' => 17], 'Nick Valentine', $throwingReader));
    }

    public function testDynamicProfilePlayerSentimentReturnsNullWhenNpcIdOrPlaythroughMissing(): void
    {
        $neverCalled = static function (): string {
            self::fail('Reader should not be invoked without npc id and playthrough');
        };

        self::assertNull(\synthDynamicProfilePlayerSentiment([], 'Nick Valentine', $neverCalled));
        self::assertNull(\synthDynamicProfilePlayerSentiment(['id' => 17], 'Nick Valentine', $neverCalled));
    }
}
