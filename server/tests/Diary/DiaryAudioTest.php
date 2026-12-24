<?php

declare(strict_types=1);

namespace Synth\Tests\Diary;

use DomainException;
use InvalidArgumentException;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NarratorDiary;
use Synth\Managers\Diary\DiaryAudio;
use Synth\Managers\TtsStudio\VoicePreviewException;
use Synth\Managers\TtsStudio\VoicePreviewManager;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class DiaryAudioTest extends \DatabaseTestCase
{
    private const DEF_ID = 'nd-cccccccccccccccccccccccccccccccc';

    public function testSectionChunksOnWordBoundariesWithinLimit(): void
    {
        $words = implode(' ', array_fill(0, 80, 'Commonwealth'));
        [$part0, $more0] = DiaryAudio::section($words, 0);
        self::assertTrue($more0);
        self::assertLessThanOrEqual(VoicePreviewManager::MAX_TEXT_CHARACTERS, mb_strlen($part0, 'UTF-8'));
        self::assertStringEndsWith('Commonwealth', $part0);

        [$part1, $more1] = DiaryAudio::section($words, 1);
        self::assertNotSame('', $part1);
        self::assertLessThanOrEqual(VoicePreviewManager::MAX_TEXT_CHARACTERS, mb_strlen($part1, 'UTF-8'));
        self::assertIsBool($more1);

        // Unbroken long word splits cleanly at exact max character limit.
        $giant = str_repeat('X', 350);
        [$g0, $gMore0] = DiaryAudio::section($giant, 0);
        [$g1, $gMore1] = DiaryAudio::section($giant, 1);
        self::assertSame(300, mb_strlen($g0, 'UTF-8'));
        self::assertTrue($gMore0);
        self::assertSame(50, mb_strlen($g1, 'UTF-8'));
        self::assertFalse($gMore1);

        try {
            DiaryAudio::section('Short entry.', 1);
            self::fail('Out-of-range part must throw entry_unavailable');
        } catch (DomainException $e) {
            self::assertSame('entry_unavailable', $e->getMessage());
        }
    }

    public function testReadRejectsInvalidInputAndInactiveSession(): void
    {
        $db = new \sql();
        \Synth\Bootstrap::set('db', $db);
        Database::boot($db);

        try {
            DiaryAudio::read([
                'playthrough_id' => 'pt-1',
                'session_id' => 'sess-1',
                'author_kind' => 'unknown',
                'character_id' => 1,
                'entry_id' => '1',
                'part' => 0,
            ], null, $db);
            self::fail('Invalid author_kind must throw');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            DiaryAudio::read([
                'playthrough_id' => 'pt-1',
                'session_id' => 'sess-1',
                'author_kind' => 'npc',
                'character_id' => 1,
                'entry_id' => '1',
                'part' => 32,
            ], null, $db);
            self::fail('part=32 must throw');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            DiaryAudio::read([
                'playthrough_id' => 'pt-inactive',
                'session_id' => 'sess-inactive',
                'author_kind' => 'npc',
                'character_id' => 1,
                'entry_id' => '1',
                'part' => 0,
            ], static fn () => 'RIFF....WAVE', $db);
            self::fail('Inactive session must throw no_loaded_game');
        } catch (DomainException $e) {
            self::assertSame('no_loaded_game', $e->getMessage());
        }
    }

    public function testReadNarratorAndNpcEntriesReverifiesEntryAndSessionAfterSynthesis(): void
    {
        $db = new \sql();
        \Synth\Bootstrap::set('db', $db);
        Database::boot($db);
        $conn = Database::getEntityManager()->getConnection();

        $playthrough = 'pt-audio-' . bin2hex(random_bytes(4));
        $session = 'sess-audio-' . bin2hex(random_bytes(4));
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0', '1.0', 1, '[]'::jsonb, 'active')",
            [$session, $playthrough]
        );

        // Seed narrator definition, revision, event, and published narrator diary entry.
        $conn->executeStatement("INSERT INTO public.core_narrator_definition (definition_id, scope) VALUES (?, 'narrator')", [self::DEF_ID]);
        $revId = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_definition_revision
                (definition_id, prior_revision_id, name, personality, background, style, voice)
             VALUES (?, NULL, 'Radio Host', 'Warm', 'Diamond City DJ', 'Smooth', 'dj_voice')
             RETURNING revision_id",
            [self::DEF_ID]
        );
        $eventId = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
             VALUES ('chat', 'Sole Survivor: Good morning Commonwealth.', ?, CAST(? AS bigint), ?, ?, '', 'Diamond City', '', 'emitted') RETURNING rowid",
            [$playthrough, '5000010000', time(), time()]
        );
        $entryBody = str_repeat('Patrolling the Commonwealth with the Sole Survivor. ', 8);
        $narratorEntryId = NarratorDiary::publish($playthrough, self::DEF_ID, $revId, 'Radio Host', $eventId, 5000010000, trim($entryBody), $db);

        // Read part 0 of narrator diary entry.
        $capturedTarget = null;
        $fakeWav = "RIFF\x24\x00\x00\x00WAVEfmt " . str_repeat("\x00", 36);
        [$wav0, $more0] = DiaryAudio::read([
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'author_kind' => 'narrator',
            'definition_id' => self::DEF_ID,
            'entry_id' => (string) $narratorEntryId,
            'part' => 0,
        ], static function (array $target, string $section) use (&$capturedTarget, $fakeWav): string {
            $capturedTarget = $target;
            return $fakeWav;
        }, $db);
        self::assertSame($fakeWav, $wav0);
        self::assertTrue($more0);
        self::assertSame('dj_voice', $capturedTarget['voice']);

        // Read part 1 (final chunk).
        [$wav1, $more1] = DiaryAudio::read([
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'author_kind' => 'narrator',
            'definition_id' => self::DEF_ID,
            'entry_id' => (string) $narratorEntryId,
            'part' => 1,
        ], static fn (): string => $fakeWav, $db);
        self::assertSame($fakeWav, $wav1);
        self::assertFalse($more1);

        // If the entry is deleted while synthesis runs, post-synthesis check rejects with entry_unavailable.
        try {
            DiaryAudio::read([
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'author_kind' => 'narrator',
                'definition_id' => self::DEF_ID,
                'entry_id' => (string) $narratorEntryId,
                'part' => 0,
            ], static function () use ($conn, $narratorEntryId, $fakeWav): string {
                $conn->executeStatement('DELETE FROM public.core_narrator_diary WHERE id = ?', [$narratorEntryId]);
                return $fakeWav;
            }, $db);
            self::fail('Deleted entry mid-synthesis must fail with entry_unavailable');
        } catch (DomainException $e) {
            self::assertSame('entry_unavailable', $e->getMessage());
        }

        // Seed NPC memory diary entry and test NPC audio playback + mid-synthesis session halt check.
        $npcId = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, voiceid, core) VALUES ('Piper Wright', 'piper_voice', 'Journalist') RETURNING id"
        );
        $memId = (int) $conn->fetchOne(
            "INSERT INTO public.core_memory (source_type, gamets, gamets_truncated, ts, topic, summary, tags, companions, location, sess, localts)
             VALUES ('diary', CAST(? AS bigint), CAST(? AS bigint), ?, 'Evening Notes', 'Mayor McDonough was dodging questions again.', 'Native-diary', 'Piper Wright', 'Diamond City', 'native', ?)
             RETURNING rowid",
            ['5000010000', '5000010000', '5000010000', time()]
        );

        [$npcWav, $npcMore] = DiaryAudio::read([
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'author_kind' => 'npc',
            'npc_name' => 'Piper Wright',
            'entry_id' => (string) $memId,
            'part' => 0,
        ], static function (array $target, string $section) use ($npcId, $fakeWav): string {
            self::assertSame($npcId, $target['npc_id']);
            self::assertSame('Mayor McDonough was dodging questions again.', $section);
            return $fakeWav;
        }, $db);
        self::assertSame($fakeWav, $npcWav);
        self::assertFalse($npcMore);

        // Halting the session mid-synthesis must reject with no_loaded_game.
        try {
            DiaryAudio::read([
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'author_kind' => 'npc',
                'npc_name' => 'Piper Wright',
                'entry_id' => (string) $memId,
                'part' => 0,
            ], static function () use ($conn, $session, $fakeWav): string {
                $conn->executeStatement("UPDATE public.core_runtime_session SET state = 'halted' WHERE session_id = ?", [$session]);
                return $fakeWav;
            }, $db);
            self::fail('Halted session mid-synthesis must throw no_loaded_game');
        } catch (DomainException $e) {
            self::assertSame('no_loaded_game', $e->getMessage());
        }
    }

    public function testVoicePreviewManagerRejectsBlankPrivateVoice(): void
    {
        $manager = new VoicePreviewManager(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
        try {
            $manager->previewForVoice('Vault Chronicler', 0, '   ', 'Checking private voice refusal.', privateText: true);
            self::fail('Blank voice must throw 422 voice_not_spoken');
        } catch (VoicePreviewException $e) {
            self::assertSame(422, $e->status);
            self::assertSame('voice_not_spoken', $e->reason);
        }
    }
}
