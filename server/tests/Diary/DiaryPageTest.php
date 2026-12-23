<?php

declare(strict_types=1);

namespace Synth\Tests\Diary;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Synth\Managers\Diary\DiaryPage;
use Synth\Managers\Diary\DiaryRequestEvent;
use Synth\Workers\WaitDiary\WaitDiaryWorker;

final class DiaryPageTest extends TestCase
{
    public function testHistoryEventLimitClampsBetweenFiveAndSixty(): void
    {
        self::assertSame(30, DiaryPage::historyEventLimit([], []));
        self::assertSame(60, DiaryPage::historyEventLimit(['DIARY_HISTORY_EVENTS' => 60], []));
        self::assertSame(60, DiaryPage::historyEventLimit(['DIARY_HISTORY_EVENTS' => 120], []));
        self::assertSame(5, DiaryPage::historyEventLimit([], ['DIARY_HISTORY_EVENTS' => 2]));
        self::assertSame(45, DiaryPage::historyEventLimit([], ['CONTEXT_HISTORY_DIARY' => 45]));
        self::assertSame(60, WaitDiaryWorker::maxHistoryEvents());
    }

    public function testBuildNpcProfileContextIncludesIdentityAndFactions(): void
    {
        $context = DiaryPage::buildNpcProfileContext([
            'npc_name' => 'Paladin Danse',
            'race' => 'Synth',
            'gender' => 'Male',
            'occupation' => 'Brotherhood Paladin',
            'core' => 'Dedicated officer at Cambridge Police Station.',
            'personality' => 'Disciplined, loyal, and stern.',
            'worldknowledge_tags' => 'faction:Brotherhood of Steel, place:Cambridge',
            'extended_data' => json_encode(['factions' => ['Recon Squad Gladius']], JSON_THROW_ON_ERROR),
        ]);

        self::assertStringContainsString('Name: Paladin Danse', $context);
        self::assertStringContainsString('Race: Synth', $context);
        self::assertStringContainsString('Gender: Male', $context);
        self::assertStringContainsString('Factions: Brotherhood of Steel, Recon Squad Gladius', $context);
        self::assertStringContainsString('Summary: Dedicated officer at Cambridge Police Station.', $context);
    }

    public function testUpgradeDiaryPromptIncludesRecollectionPrivateRuleAndNoHeading(): void
    {
        $npc = [
            'npc_name' => 'Piper Wright',
            'race' => 'Human',
            'gender' => 'Female',
            'core' => 'Investigative journalist in Diamond City.',
            'worldknowledge_tags' => 'faction:Publick Occurrences',
            'extended_data' => ['middle_term_memory' => ['Exposed Mayor McDonough rumors.']],
        ];

        $upgraded = DiaryPage::upgradeDiaryPrompt(
            'Start the entry with the current date and time. Write about today.',
            $npc,
            'Yesterday we searched Fort Hagen.'
        );

        self::assertStringNotContainsString('Start the entry with the current date and time', $upgraded);
        self::assertStringContainsString('Write about today.', $upgraded);
        self::assertStringContainsString('Name: Piper Wright', $upgraded);
        self::assertStringContainsString('Factions: Publick Occurrences', $upgraded);
        self::assertStringContainsString('Previous diary page:', $upgraded);
        self::assertStringContainsString('Yesterday we searched Fort Hagen.', $upgraded);
        self::assertStringContainsString('Recollections since the last page:', $upgraded);
        self::assertStringContainsString('Exposed Mayor McDonough rumors.', $upgraded);
        self::assertStringContainsString(DiaryPage::PRIVATE_DIARY, $upgraded);
        self::assertStringContainsString(DiaryPage::NO_HEADING, $upgraded);
    }

    public function testStripLeadingDateHeadingRemovesRedundantDateLine(): void
    {
        self::assertSame(
            'We finally made it back to Sanctuary Hills before nightfall.',
            DiaryPage::stripLeadingDateHeading("2287-10-23\nWe finally made it back to Sanctuary Hills before nightfall.")
        );
        self::assertSame(
            'Long day on the road to Goodneighbor.',
            DiaryPage::stripLeadingDateHeading('Long day on the road to Goodneighbor.')
        );
    }

    public function testPhysicalDiaryRejectsMalformedRevision(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DiaryPage::read(new \stdClass(), [
            'type' => 'diary.physical',
            'context_request_id' => 'req-1',
            'context_sequence' => 1,
            'generation' => 1,
            'playthrough_id' => 'pt-1',
            'request_id' => 'req-2',
            'session_id' => 'sess-1',
            'revision' => 'not-a-sha256',
        ]);
    }

    public function testDiaryRequestEventNormalizesReasons(): void
    {
        self::assertSame('wait', DiaryRequestEvent::normalizeReason('WAIT'));
        self::assertSame('sleep', DiaryRequestEvent::normalizeReason('sleep'));
        self::assertSame('manual', DiaryRequestEvent::normalizeReason('unexpected'));
    }
}
