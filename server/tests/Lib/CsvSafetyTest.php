<?php

declare(strict_types=1);

namespace Synth\Tests\Lib;

use DatabaseTestCase;
use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\NpcBiographyTemplateCustomDao;
use Synth\Core\DbManager\Database;
use Synth\Lib\CsvSafety;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\DialogueManager\ReplyReview;
use Synth\Managers\LibraryManager\LibraryCsv;
use Synth\Managers\MemoryManager\DiaryBook;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class CsvSafetyTest extends DatabaseTestCase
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

    public function testGuardAndUnguardFormulaCellsAndPlainNumbers(): void
    {
        $guarded = [
            '=SUM(A1:A2)',
            '+1+1',
            '- Protect Diamond City',
            '@cmd',
            ' =spaced',
            "\xEF\xBB\xBF=bom",
            "\ttabbed",
            "\ncrlf",
            "\rleading-cr",
            "'already-quoted",
        ];
        foreach ($guarded as $value) {
            $safe = CsvSafety::guard($value);
            self::assertSame("'" . $value, $safe, "Expected leading apostrophe for: {$value}");
            self::assertSame($value, CsvSafety::unguard($safe));
        }

        // Plain numbers (including negative calendar days and scientific notation) stay unprefixed.
        $numbers = ['0', '42', '-5', '-123.45', '1.5e-3', '-2E+4'];
        foreach ($numbers as $number) {
            self::assertSame($number, CsvSafety::guard($number));
            self::assertSame($number, CsvSafety::unguard($number));
        }

        // Ordinary text, multiline '* ' bullets, and JSON stay unchanged.
        $plain = [
            '',
            'Diamond City',
            "* Protect Diamond City\n  stay vigilant at night\n* Help Nick Valentine",
            '{"format":"synth-sentiment-seed-1","targets":{}}',
        ];
        foreach ($plain as $text) {
            self::assertSame($text, CsvSafety::guard($text));
            self::assertSame($text, CsvSafety::unguard($text));
        }
    }

    public function testBiographyCsvRoundTripGuardsFormulasAndPreservesMultilineStarGoals(): void
    {
        $db = $this->freshPgDb();

        $multilineGoals = "* Protect Diamond City\n  watch the gates after dusk\n* Track down missing caravans";
        $formulaGoals = "- Keep the Minutemen supplied\n- Scout Concord";
        $dao = NpcBiographyTemplateCustomDao::current($db);
        $dao->upsert([
            'npc_name' => 'Piper Formula Test',
            'core' => '=HYPERLINK("http://example.test","Reporter")',
            'worldknowledge_tags' => 'diamond_city',
            'npc_static_bio' => "'Quoted opener",
            'personality' => '+Curious and persistent',
            'appearance' => '@trenchcoat',
            'sentiments' => '{"format":"synth-sentiment-seed-1","targets":{}}',
            'occupation' => 'Journalist',
            'skills' => 'Investigating',
            'speechstyle' => 'Direct',
            'goals' => $multilineGoals,
            'voiceid' => '',
            'gender' => 'female',
            'race' => 'human',
            'refid' => '',
        ]);
        $dao->upsert([
            'npc_name' => 'Preston Dash Test',
            'core' => 'Minutemen officer',
            'worldknowledge_tags' => 'minutemen',
            'npc_static_bio' => 'Steadfast defender.',
            'personality' => 'Dutiful',
            'appearance' => 'Duster coat',
            'sentiments' => null,
            'occupation' => 'Minuteman',
            'skills' => 'Laser musket',
            'speechstyle' => 'Calm',
            'goals' => $formulaGoals,
            'voiceid' => '',
            'gender' => 'male',
            'race' => 'human',
            'refid' => '',
        ]);

        $library = new LibraryCsv('npcbio');
        $out = fopen('php://temp', 'w+');
        self::assertIsResource($out);
        $library->export($out);
        rewind($out);
        $csvText = (string) stream_get_contents($out);
        fclose($out);

        // Exported CSV contains formula-guarded cells for =, +, -, @, and leading '.
        self::assertStringContainsString("'=HYPERLINK(", $csvText);
        self::assertStringContainsString("''Quoted opener", $csvText);
        self::assertStringContainsString("'+Curious and persistent", $csvText);
        self::assertStringContainsString("'@trenchcoat", $csvText);
        self::assertStringContainsString("'- Keep the Minutemen supplied", $csvText);

        // Wipe custom rows, then review + apply the exported CSV and confirm lossless round-trip.
        $db->execQuery('DELETE FROM public.core_npc_biography_template_custom');
        $tmp = tempnam(sys_get_temp_dir(), 'synth-bio-rt-');
        self::assertIsString($tmp);
        file_put_contents($tmp, $csvText);
        try {
            $preview = $library->review('biographies.csv', $tmp, 'test-secret', null);
            self::assertIsArray($preview);
            self::assertSame(0, $preview['invalid']);
            self::assertSame(2, $preview['creates']);
            self::assertIsString($preview['review_token']);

            $applied = $library->review('biographies.csv', $tmp, 'test-secret', $preview['review_token']);
            self::assertIsArray($applied);
            self::assertSame(2, $applied['imported']);
        } finally {
            @unlink($tmp);
        }

        $rows = [];
        foreach ($dao->exportRows() as $exported) {
            $rows[strtolower((string) $exported['npc_name'])] = $exported;
        }
        self::assertArrayHasKey('piper formula test', $rows);
        self::assertSame('=HYPERLINK("http://example.test","Reporter")', $rows['piper formula test']['core']);
        self::assertSame("'Quoted opener", $rows['piper formula test']['npc_static_bio']);
        self::assertSame('+Curious and persistent', $rows['piper formula test']['personality']);
        self::assertSame('@trenchcoat', $rows['piper formula test']['appearance']);
        self::assertSame($multilineGoals, $rows['piper formula test']['goals']);
        self::assertSame($formulaGoals, $rows['preston dash test']['goals']);
    }

    public function testHeaderlessBiographyDetectsColumn7DonorRelationshipsVsSentimentsJson(): void
    {
        $db = $this->freshPgDb();
        $library = new LibraryCsv('npcbio');

        // Case 1: Headerless donor CSV with plain text in col 7 -> treated as ignored relationships, not invalid sentiments.
        $donorCsv = implode("\n", [
            '"Nick Donor","Synth detective in Diamond City","diamond_city","Old-school gumshoe","Dry wit","Battered fedora","Friends with Piper Wright; distrusts the Institute","Detective"',
            '"Ellie Donor","Assistant at Valentine Detective Agency","diamond_city","Sharp organizer","Helpful","Casual clothes","Loyal to Nick Valentine","Secretary"',
        ]) . "\n";
        $tmpDonor = tempnam(sys_get_temp_dir(), 'synth-bio-donor-');
        self::assertIsString($tmpDonor);
        file_put_contents($tmpDonor, $donorCsv);
        try {
            $preview = $library->review('donor.csv', $tmpDonor, 'test-secret', null);
            self::assertIsArray($preview);
            self::assertSame(0, $preview['invalid'], 'Donor relationships text in col 7 must be accepted.');
            self::assertSame(2, $preview['creates']);
        } finally {
            @unlink($tmpDonor);
        }

        // Case 2: Headerless CSV with '{' JSON in col 7 -> treated as sentiments seed JSON.
        $seedJson = '{"format":"synth-sentiment-seed-1","targets":{}}';
        $seedCsv = implode("\n", [
            '"Cait Seed","Combat Zone fighter","goodneighbor","Tough brawler","Blunt","Leather armor","' . str_replace('"', '""', $seedJson) . '","Fighter"',
        ]) . "\n";
        $tmpSeed = tempnam(sys_get_temp_dir(), 'synth-bio-seed-');
        self::assertIsString($tmpSeed);
        file_put_contents($tmpSeed, $seedCsv);
        try {
            $preview = $library->review('seed.csv', $tmpSeed, 'test-secret', null);
            self::assertIsArray($preview);
            self::assertSame(0, $preview['invalid']);
            self::assertIsString($preview['review_token']);

            $applied = $library->review('seed.csv', $tmpSeed, 'test-secret', $preview['review_token']);
            self::assertIsArray($applied);
            self::assertSame(1, $applied['imported']);
        } finally {
            @unlink($tmpSeed);
        }

        $rows = [];
        foreach (NpcBiographyTemplateCustomDao::current($db)->exportRows() as $exported) {
            $rows[strtolower((string) $exported['npc_name'])] = $exported;
        }
        self::assertArrayHasKey('cait seed', $rows);
        self::assertNotNull($rows['cait seed']['sentiments']);
        $decoded = json_decode((string) $rows['cait seed']['sentiments'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('synth-sentiment-seed-1', $decoded['format']);
    }

    public function testRoleplayExportsGuardFormulasAndKeepNumericCalendarCells(): void
    {
        $db = $this->freshPgDb();

        // Seed events with negative and positive game days plus formula-like text.
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, people, location)
             VALUES ('chat', '=CMD()', -5000000, 1765270000, '+Piper', '@Diamond City'),
                    ('chat', '-Attack', 15000000, 1765270060, '=Preston', '+Sanctuary')"
        );
        $conn->executeStatement(
            "INSERT INTO public.core_memory (source_type, summary, companions, location, gamets, gamets_truncated, ts, localts, topic)
             VALUES ('diary', '=DIARY()', '+Piper', '-Sanctuary', 10000000, 10000000, '1765270000', 1765270000, '@Note')"
        );
        $conn->executeStatement(
            "INSERT INTO public.core_log (response, prompt, url, localts)
             VALUES ('=REPLY()', '+PROMPT()', '@http://example.test', 1765270000)"
        );

        // AdventureJournal CSV: negative day stays numeric (-1), formula strings get prefixed.
        $journalOut = fopen('php://temp', 'w+');
        self::assertIsResource($journalOut);
        (new AdventureJournal('2287-10-23'))->exportCsv($journalOut, -1);
        rewind($journalOut);
        $journalHeader = fgetcsv($journalOut, 0, ',', '"', '');
        $journalRow = fgetcsv($journalOut, 0, ',', '"', '');
        fclose($journalOut);
        self::assertSame('day', $journalHeader[0]);
        self::assertSame('-1', $journalRow[0], 'Negative calendar day must stay numeric and unprefixed.');
        self::assertSame("'=CMD()", $journalRow[4]);
        self::assertSame("'+Piper", $journalRow[5]);
        self::assertSame("'@Diamond City", $journalRow[6]);

        // Positive day via full journal export also stays numeric and guards formulas.
        $allOut = fopen('php://temp', 'w+');
        self::assertIsResource($allOut);
        (new AdventureJournal('2287-10-23'))->exportCsv($allOut);
        rewind($allOut);
        fgetcsv($allOut, 0, ',', '"', '');
        $allRow = fgetcsv($allOut, 0, ',', '"', '');
        fclose($allOut);
        self::assertSame('1', $allRow[0]);
        self::assertSame("'-Attack", $allRow[4]);
        self::assertSame("'=Preston", $allRow[5]);
        self::assertSame("'+Sanctuary", $allRow[6]);

        // DiaryBook CSV: rowid numeric, formula strings guarded.
        $diaryOut = fopen('php://temp', 'w+');
        self::assertIsResource($diaryOut);
        (new DiaryBook())->exportCsv($diaryOut);
        rewind($diaryOut);
        fgetcsv($diaryOut, 0, ',', '"', '');
        $diaryRow = fgetcsv($diaryOut, 0, ',', '"', '');
        fclose($diaryOut);
        self::assertMatchesRegularExpression('/^\d+$/', (string) $diaryRow[0]);
        self::assertSame("'+Piper", $diaryRow[3]);
        self::assertSame("'-Sanctuary", $diaryRow[4]);
        self::assertSame("'@Note", $diaryRow[5]);
        self::assertSame("'=DIARY()", $diaryRow[6]);

        // ReplyReview CSV: rowid numeric, formula strings guarded.
        $replyOut = fopen('php://temp', 'w+');
        self::assertIsResource($replyOut);
        (new ReplyReview())->exportCsv($replyOut);
        rewind($replyOut);
        fgetcsv($replyOut, 0, ',', '"', '');
        $replyRow = fgetcsv($replyOut, 0, ',', '"', '');
        fclose($replyOut);
        self::assertMatchesRegularExpression('/^\d+$/', (string) $replyRow[0]);
        self::assertSame("'=REPLY()", $replyRow[2]);
        self::assertSame("'+PROMPT()", $replyRow[3]);
        self::assertSame("'@http://example.test", $replyRow[4]);
    }
}
