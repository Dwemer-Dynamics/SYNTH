<?php

declare(strict_types=1);

namespace Synth\Tests\BglManager;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Synth\Core\DbManager\Dao\BglLifeDao;
use Synth\Managers\BglManager\BglJournal;

// Offline coverage of BglJournal letter delivery status wording and non-letter entry formatting; no database.
final class BglJournalStatusTest extends TestCase
{
    protected function tearDown(): void
    {
        BglLifeDao::inject(null);
        parent::tearDown();
    }

    /** @return array<string, array{0: ?string, 1: string}> */
    public static function letterStatusCases(): array
    {
        return [
            'read receipt' => ['read', 'To you · read'],
            'delivered receipt' => ['delivered', 'To you · delivered'],
            'missing receipt (null)' => [null, 'To you · on its way'],
            'raw stored value' => ['stored', 'To you · on its way'],
            'queued courier value' => ['queued', 'To you · on its way'],
            'empty value' => ['', 'To you · on its way'],
            'unknown value' => ['pending_dispatch', 'To you · on its way'],
        ];
    }

    #[DataProvider('letterStatusCases')]
    public function testLetterStatusFormatsCourierWordingWithoutStored(?string $state, string $expected): void
    {
        $formatted = BglJournal::letterStatus($state);
        $this->assertSame($expected, $formatted);
        $this->assertStringNotContainsStringIgnoringCase('stored', $formatted);
    }

    public function testEntriesFormatIncomingLettersAndPreserveOtherEntryKinds(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['entry_id' => 101, 'read' => true],
            ['entry_id' => 102, 'read' => false],
        ]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        BglLifeDao::configure($entityManager);

        $load = ['session_id' => 'sess-bgl', 'generation' => 1, 'sequence' => 4, 'gamets' => 100_000];
        $names = ['0x0002F25E' => 'Piper'];
        $created = '2026-12-20T12:00:00+00:00';
        $rows = [
            [
                'id' => 101, 'npc_form_id' => '0x0002F25E', 'kind' => 'letter', 'gamets' => 50_000, 'created_at' => $created,
                'detail' => json_encode(['title' => 'News', 'place' => 'Diamond City', 'text' => 'Read this soon.'], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 102, 'npc_form_id' => '0x0002F25E', 'kind' => 'letter', 'gamets' => 60_000, 'created_at' => $created,
                'detail' => json_encode(['title' => 'Update', 'place' => 'Diamond City', 'text' => 'Dropped off at camp.'], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 103, 'npc_form_id' => '0x0002F25E', 'kind' => 'letter', 'gamets' => 70_000, 'created_at' => $created,
                'detail' => json_encode(['title' => 'Dispatched', 'place' => 'Goodneighbor', 'text' => 'Still with the courier.'], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 201, 'npc_form_id' => '0x0002F25E', 'kind' => 'sent', 'gamets' => 80_000, 'created_at' => $created,
                'detail' => json_encode(['text' => 'Reply one.', 'read' => true, 'arrives' => 85_000], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 202, 'npc_form_id' => '0x0002F25E', 'kind' => 'sent', 'gamets' => 85_000, 'created_at' => $created,
                'detail' => json_encode(['text' => 'Reply two.', 'read' => false, 'arrives' => 95_000], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 203, 'npc_form_id' => '0x0002F25E', 'kind' => 'sent', 'gamets' => 90_000, 'created_at' => $created,
                'detail' => json_encode(['text' => 'Reply three.', 'read' => false, 'arrives' => 120_000], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 301, 'npc_form_id' => '0x0002F25E', 'kind' => 'activity', 'gamets' => 91_000, 'created_at' => $created,
                'detail' => json_encode([
                    'npc_name' => 'Piper', 'action' => 'sell', 'status' => 'done', 'refusal' => null,
                    'place_name' => 'Diamond City', 'other_name' => 'Myrna', 'goods' => 'scrap',
                    'goods_count' => 2, 'caps' => 4, 'reason' => 'needed caps',
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 302, 'npc_form_id' => '0x0002F25E', 'kind' => 'activity', 'gamets' => 92_000, 'created_at' => $created,
                'detail' => json_encode([
                    'npc_name' => 'Piper', 'action' => 'travel', 'status' => 'done', 'refusal' => null,
                    'place_name' => 'Goodneighbor', 'other_name' => null, 'goods' => null,
                    'goods_count' => 0, 'caps' => 0, 'reason' => 'following a lead',
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 401, 'npc_form_id' => '0x0002F25E', 'kind' => 'meeting', 'gamets' => 93_000, 'created_at' => $created,
                'detail' => json_encode([
                    'partner' => 'Nick', 'summary' => 'Compared notes.', 'place' => 'Diamond City',
                    'lines' => [['speaker' => 'Piper', 'text' => 'Any news?']],
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 402, 'npc_form_id' => '0x0002F25E', 'kind' => 'meeting', 'gamets' => 94_000, 'created_at' => $created,
                'detail' => json_encode([
                    'partner' => 'Nick', 'summary' => '', 'place' => 'Diamond City', 'lines' => [],
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 501, 'npc_form_id' => '0x0002F25E', 'kind' => 'diary', 'gamets' => 95_000, 'created_at' => $created,
                'detail' => json_encode(['title' => 'Evening', 'place' => 'Publick Occurrences', 'text' => 'Quiet shift.'], JSON_THROW_ON_ERROR),
            ],
        ];

        $entries = BglJournal::entries('pt-test', $load, $names, $rows);
        $this->assertCount(11, $entries);

        // Incoming letters map courier receipts cleanly and never leak raw 'stored'.
        $this->assertSame('letter', $entries[0]['kind']);
        $this->assertSame('To you · read', $entries[0]['status']);
        $this->assertSame('letter', $entries[1]['kind']);
        $this->assertSame('To you · delivered', $entries[1]['status']);
        $this->assertSame('letter', $entries[2]['kind']);
        $this->assertSame('To you · on its way', $entries[2]['status']);
        foreach ([$entries[0], $entries[1], $entries[2]] as $incoming) {
            $this->assertStringNotContainsStringIgnoringCase('stored', $incoming['status']);
        }

        // Outgoing player letters preserve read / arrived / travelling status and title.
        $this->assertSame(['letter', 'From you to Piper', 'read'], [$entries[3]['kind'], $entries[3]['title'], $entries[3]['status']]);
        $this->assertSame(['letter', 'From you to Piper', 'arrived'], [$entries[4]['kind'], $entries[4]['title'], $entries[4]['status']]);
        $this->assertSame(['letter', 'From you to Piper', 'travelling'], [$entries[5]['kind'], $entries[5]['title'], $entries[5]['status']]);

        // Activities, meetings, and diary entries remain intact.
        $this->assertSame(['deal', 'done', 'needed caps'], [$entries[6]['kind'], $entries[6]['status'], $entries[6]['reason']]);
        $this->assertStringContainsString('Piper sold', $entries[6]['text']);
        $this->assertSame(['move', 'done'], [$entries[7]['kind'], $entries[7]['status']]);
        $this->assertSame(['conversation', 'With Nick', 'Compared notes.'], [$entries[8]['kind'], $entries[8]['title'], $entries[8]['text']]);
        $this->assertSame([['speaker' => 'Piper', 'text' => 'Any news?']], $entries[8]['lines']);
        $this->assertSame(['meeting', 'With Nick'], [$entries[9]['kind'], $entries[9]['title']]);
        $this->assertSame(['diary', 'Evening', 'Publick Occurrences', 'Quiet shift.'],
            [$entries[10]['kind'], $entries[10]['title'], $entries[10]['place'], $entries[10]['text']]);
        $this->assertArrayNotHasKey('status', $entries[10]);
    }
}
