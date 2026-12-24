<?php

declare(strict_types=1);

namespace Synth\Tests\MemoryManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\MemoryManager\MemoryRecall;
use Synth\Managers\MemoryManager\MiniMe\MiniMeClient;

final class MemoryRecallAuditTest extends TestCase
{
    public function tearDown(): void
    {
        MemoryRecall::resetAudits();
        parent::tearDown();
    }

    public function testMiniMeClientRecordsCallDiagnostics(): void
    {
        $vector = array_fill(0, MiniMeClient::DIMENSIONS, 0.1);
        $client = new MiniMeClient(
            ['USE_TEXT2VEC' => true, 'TXTAI_URL' => 'http://127.0.0.1:8082'],
            static fn (string $url, string $json): string => json_encode(['embedding' => $vector], JSON_THROW_ON_ERROR)
        );
        self::assertSame($vector, $client->embed('Diamond City market'));
        $calls = $client->lastCalls();
        self::assertCount(1, $calls);
        self::assertSame(['embed', 200, 'ok', null], [$calls[0]['path'], $calls[0]['http_code'], $calls[0]['status'], $calls[0]['error']]);

        $failing = new MiniMeClient(
            ['USE_TEXT2VEC' => true, 'TXTAI_URL' => 'http://127.0.0.1:8082'],
            static fn (string $url, string $json): false => false
        );
        self::assertNull($failing->embed('Diamond City market'));
        self::assertSame('http_error', $failing->lastCalls()[0]['status']);
    }

    public function testScoreCandidatesMarksPassedByAndDroppedRules(): void
    {
        $now = 100 * 10_000_000;
        $rows = [
            ['id' => 11, 'recall_score' => 0.72, 'distance' => 0.25, 'gamets_truncated' => $now],
            ['id' => 12, 'recall_score' => 0.60, 'distance' => 0.35, 'gamets_truncated' => $now],
            ['id' => 13, 'recall_score' => 0.20, 'distance' => 0.75, 'gamets_truncated' => $now],
        ];
        $scored = MemoryRecall::scoreCandidates($rows, $now, false, 1);
        self::assertCount(1, $scored['selected']);
        self::assertSame(11, $scored['selected'][0]['id']);
        self::assertSame('threshold', $scored['candidates'][0]['passed_by']);
        self::assertSame('rank_limit', $scored['candidates'][1]['dropped']);
        self::assertSame('below_threshold', $scored['candidates'][2]['dropped']);

        // Best-match leader rule passes a clear hybrid leader below threshold before reply.
        $leaderRows = [
            ['id' => 21, 'recall_score' => 0.42, 'distance' => 0.50, 'gamets_truncated' => $now],
            ['id' => 22, 'recall_score' => 0.30, 'distance' => 0.65, 'gamets_truncated' => $now],
        ];
        $leaderResult = MemoryRecall::scoreCandidates($leaderRows, $now, false, 1);
        self::assertCount(1, $leaderResult['selected']);
        self::assertSame(21, $leaderResult['selected'][0]['id']);
        self::assertSame('best_match_leader', $leaderResult['candidates'][0]['passed_by']);

        // Margin too tight drops the leader with below_leader_margin.
        $tightRows = [
            ['id' => 31, 'recall_score' => 0.42, 'distance' => 0.50, 'gamets_truncated' => $now],
            ['id' => 32, 'recall_score' => 0.39, 'distance' => 0.53, 'gamets_truncated' => $now],
        ];
        $tightResult = MemoryRecall::scoreCandidates($tightRows, $now, false, 1);
        self::assertSame([], $tightResult['selected']);
        self::assertSame('below_leader_margin', $tightResult['candidates'][0]['dropped']);
    }

    public function testSearchRecordsAuditWhenDisabled(): void
    {
        MemoryRecall::resetAudits();
        \Synth\Bootstrap::forget('SYNTH_CLAIMED_REQUEST');
        self::assertSame([], MemoryRecall::search('Remember Sanctuary Hills?', 'Piper Wright', 0, false));
        $audit = MemoryRecall::lastAudit();
        self::assertNotNull($audit);
        self::assertSame(['prompt', 'disabled'], [$audit['phase'], $audit['outcome']]);
    }
}
