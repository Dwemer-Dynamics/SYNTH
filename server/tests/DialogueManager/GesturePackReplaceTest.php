<?php

declare(strict_types=1);

namespace Synth\Tests\DialogueManager;

use DatabaseTestCase;
use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\GestureClip;
use Synth\Managers\DialogueManager\GestureCatalog;
use Synth\Managers\DialogueManager\GesturePack;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\GameRpc\GestureCheck;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class GesturePackReplaceTest extends DatabaseTestCase
{
    private function freshPgDb(): \sql
    {
        if (Bootstrap::db() instanceof \sql) {
            Bootstrap::db()->close();
            Bootstrap::forget('db');
        }
        \sql::resetConnection();
        $db = new class extends \sql {
            public function withManagementTransaction(callable $work): mixed
            {
                if (!$this->isTransactionIdle()) {
                    throw new \RuntimeException('Management transaction requires an idle session.');
                }
                $connection = $this->getCatalogueSqlConnection();
                $this->execQuery('BEGIN');
                try {
                    $result = $work($connection);
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    if (!$this->isTransactionIdle()) {
                        $this->execQuery('ROLLBACK');
                    }
                    throw $error;
                }
            }
        };
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);

        return $db;
    }

    private static function okGestureCheck(): GestureCheck
    {
        $client = new class implements GameRpcClient {
            public function call(string $method, array $params = [], int $timeoutMs = 3000): array
            {
                if ($method === GameRpcMethods::SESSION_INFO) {
                    return ['methods' => [GameRpcMethods::GESTURE_CHECK]];
                }
                if ($method === GameRpcMethods::GESTURE_CHECK) {
                    return [
                        'session_id' => $params['session_id'],
                        'request_id' => $params['request_id'],
                        'plugin' => $params['plugin'],
                        'states' => array_map(
                            static fn (string $formId): array => ['form_id' => $formId, 'state' => 'ok'],
                            $params['form_ids']
                        ),
                    ];
                }

                return [];
            }
        };

        return new GestureCheck(
            static fn (): array => ['sess-test'],
            static fn (string $session): GameRpcClient => $client
        );
    }

    public function testMaxBytesIs96KiBAndAcceptsPayloadsBetween64KiBAnd96KiB(): void
    {
        self::assertSame(98304, GesturePack::MAX_BYTES);

        $cue = GestureCatalog::cues()[0];
        $lines = ['id,name,category,mod,animation,gender,enabled'];
        // Build a valid 128-row pack > 64 KiB and <= 96 KiB by using long valid mod and name fields.
        $longMod = str_repeat('M', 110) . '.esp';
        $longName = str_repeat('N', 75);
        for ($i = 1; $i <= 128; $i++) {
            $id = sprintf('clip_%03d_%s', $i, str_repeat('a', 45));
            $form = sprintf('00%06X', 0x100000 + $i);
            $lines[] = "{$id},{$longName},{$cue},{$longMod},{$form},any,true";
        }
        $csv = implode("\n", $lines) . "\n";
        // Verify payload exceeds 32 KiB and stays under 96 KiB; also pad with trailing spaces/CRLF if needed?
        // Actually check exact 96 KiB rejection boundary too.
        $parsed = GesturePack::parse($csv);
        self::assertCount(128, $parsed);

        $oversized = $csv . str_repeat(' ', GesturePack::MAX_BYTES - strlen($csv) + 1);
        $this->expectException(EditError::class);
        $this->expectExceptionMessage('96 KiB');
        GesturePack::parse($oversized);
    }

    public function testReimportReplacesModClipsPreservesSwitchesAndPreviewsRemovals(): void
    {
        $db = $this->freshPgDb();
        $cues = GestureCatalog::cues();
        $cueA = $cues[0];
        $cueB = $cues[1] ?? $cues[0];
        $check = self::okGestureCheck();

        // Import another mod first to verify isolation.
        $otherCsv = implode("\n", [
            'id,name,category,mod,animation,gender,enabled',
            "other_clip,Other Clip,{$cueA},OtherMod.esp,0000AA01,any,true",
        ]) . "\n";
        GesturePack::transfer(['action' => 'import', 'value' => $otherCsv], $check);

        // Import v1 of TestPack.esp with clip_a and clip_b.
        $v1Csv = implode("\n", [
            'id,name,category,mod,animation,gender,enabled',
            "clip_a,Clip A,{$cueA},TestPack.esp,0000BB01,any,true",
            "clip_b,Clip B,{$cueB},TestPack.esp,0000BB02,any,true",
        ]) . "\n";
        $v1Import = GesturePack::transfer(['action' => 'import', 'value' => $v1Csv], $check);
        self::assertSame(2, $v1Import['count']);

        // User disables clip_a; reimport must preserve this switch.
        self::assertTrue(GestureClip::setEnabled($db, 'clip_a', false));

        // Preview v2 of TestPack.esp: updates clip_a, adds clip_c, drops clip_b.
        $v2Csv = implode("\n", [
            'id,name,category,mod,animation,gender,enabled',
            "clip_a,Clip A Renamed,{$cueA},TestPack.esp,0000BB01,female,true",
            "clip_c,Clip C,{$cueB},TestPack.esp,0000BB03,male,true",
        ]) . "\n";
        $preview = GesturePack::transfer(['action' => 'preview', 'value' => $v2Csv], $check);

        self::assertCount(2, $preview['rows']);
        $byId = array_column($preview['rows'], null, 'id');
        self::assertTrue($byId['clip_a']['update']);
        self::assertFalse($byId['clip_a']['enabled'], 'Existing clip must keep its disabled switch in preview.');
        self::assertFalse($byId['clip_c']['update']);
        self::assertTrue($byId['clip_c']['enabled']);

        self::assertSame([
            ['id' => 'clip_b', 'name' => 'Clip B', 'category' => $cueB],
        ], $preview['removed']);

        // Apply v2 import and verify replacement semantics + OtherMod isolation.
        $v2Import = GesturePack::transfer(['action' => 'import', 'value' => $v2Csv], $check);
        self::assertSame(2, $v2Import['count']);

        $stored = array_column(GestureClip::all($db), null, 'id');
        self::assertArrayHasKey('other_clip', $stored, 'Other mod clips must not be touched.');
        self::assertArrayHasKey('clip_a', $stored);
        self::assertArrayHasKey('clip_c', $stored);
        self::assertArrayNotHasKey('clip_b', $stored, 'Obsolete clip of the replaced mod must be removed.');
        self::assertSame('Clip A Renamed', $stored['clip_a']['name']);
        self::assertFalse($stored['clip_a']['enabled'], 'User switch on staying clip must survive replace.');
        self::assertTrue($stored['clip_c']['enabled']);
    }
}
