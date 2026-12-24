<?php

declare(strict_types=1);

namespace Synth\Tests\Diary;

use DomainException;
use InvalidArgumentException;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NarratorDiary;
use Synth\Managers\Diary\NarratorDiaries;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class NarratorDiariesTest extends \DatabaseTestCase
{
    private const DEF_A = 'nd-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testFullConsentPreviewPublishRewindAndRetiredHistoryFlow(): void
    {
        $db = new \sql();
        \Synth\Bootstrap::set('db', $db);
        Database::boot($db);
        $conn = Database::getEntityManager()->getConnection();

        $playthrough = 'pt-ndiary-' . bin2hex(random_bytes(4));
        $session = 'sess-ndiary-' . bin2hex(random_bytes(4));

        // Active game session + diary connector + profile.
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0', '1.0', 1, '[]'::jsonb, 'active')",
            [$session, $playthrough]
        );
        $connectorId = (int) $conn->fetchOne(
            "INSERT INTO public.core_llm_connector (label, driver, url, model)
             VALUES ('Commonwealth Diary LLM', 'openaijson', 'https://api.example.invalid/v1/chat/completions', 'wasteland-writer')
             RETURNING id"
        );
        $profileId = (int) $conn->fetchOne(
            "INSERT INTO public.core_profiles (label, llm_primary_id, diary_connector_id)
             VALUES ('Narrator Diary Profile', ?, ?) RETURNING id",
            [$connectorId, $connectorId]
        );

        // Seed narrator A (live).
        $conn->executeStatement("INSERT INTO public.core_narrator_definition (definition_id, scope) VALUES (?, 'narrator')", [self::DEF_A]);
        $revA = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_definition_revision
                (definition_id, prior_revision_id, name, personality, background, style, voice, profile_id)
             VALUES (?, NULL, 'Vault Chronicler', 'Dry and observant', 'Old Vault-Tec archivist', 'Crisp field notes', 'vault_voice', ?)
             RETURNING revision_id",
            [self::DEF_A, $profileId]
        );
        $stateA = (int) $conn->fetchOne(
            "INSERT INTO public.core_narrator_state
                (parent_state_id, playthrough_id, applied_revisions, selected_definition_id, cause, session_id, generation, request_id)
             VALUES (NULL, ?, CAST(? AS jsonb), ?, 'select', ?, 1, 'req-a') RETURNING state_id",
            [$playthrough, json_encode([self::DEF_A => $revA], JSON_THROW_ON_ERROR), self::DEF_A, $session]
        );

        // Unconfirmed target must not show an active author.
        NarratorDiary::target($playthrough, $session, $stateA, false, $db);
        $bookUnconfirmed = NarratorDiaries::handle('book', [], null, $db);
        self::assertNull($bookUnconfirmed['active']);
        self::assertSame($playthrough, $bookUnconfirmed['playthrough_id']);
        self::assertSame($session, $bookUnconfirmed['session_id']);

        // Confirm target -> active narrator appears, opt-in starts disabled.
        NarratorDiary::confirm($playthrough, $session, $stateA, $db);
        $book = NarratorDiaries::handle('book', ['playthrough_id' => $playthrough, 'session_id' => $session], null, $db);
        self::assertSame(self::DEF_A, $book['active']);
        self::assertFalse($book['enabled']);
        self::assertSame(0, $book['revision']);

        // Preview refused while disabled.
        try {
            NarratorDiaries::handle('preview', [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'definition_id' => self::DEF_A,
            ], null, $db);
            self::fail('Expected disabled refusal');
        } catch (DomainException $e) {
            self::assertSame('disabled', $e->getMessage());
        }

        // Enable opt-in with optimistic revision 0 -> advances to revision 1.
        $enabledBook = NarratorDiaries::handle('settings', [
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'definition_id' => self::DEF_A,
            'revision' => 0,
            'enabled' => true,
        ], null, $db);
        self::assertTrue($enabledBook['enabled']);
        self::assertSame(1, $enabledBook['revision']);

        // Seed public player dialogue, quest objective, completed sleep, and one private whisper (excluded).
        $now = time();
        $event1 = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
             VALUES ('inputtext', 'Sole Survivor: Any word from Diamond City?', ?, CAST(? AS bigint), ?, ?, 'Piper', 'Diamond City', '', 'emitted') RETURNING rowid",
            [$playthrough, '5000001000', $now - 60, $now - 60]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
             VALUES ('chat', 'Piper: Keep this off the record. (whispering to Sole Survivor)', ?, CAST(? AS bigint), ?, ?, 'Piper', 'Diamond City', '', 'emitted')",
            [$playthrough, '5000001500', $now - 50, $now - 50]
        );
        $event2 = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
             VALUES ('quest_objective', 'Jewel of the Commonwealth: Talk to Ellie Perkins', ?, CAST(? AS bigint), ?, ?, '', 'Diamond City', '', 'emitted') RETURNING rowid",
            [$playthrough, '5000002000', $now - 30, $now - 30]
        );
        $event3 = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
             VALUES ('sleep', 'Slept', ?, CAST(? AS bigint), ?, ?, '', 'Diamond City', ?, 'emitted') RETURNING rowid",
            [$playthrough, '5000003000', $now - 10, $now - 10, json_encode(['cause' => 'sleep', 'hours' => 6, 'interrupted' => false], JSON_THROW_ON_ERROR)]
        );

        // Preview returns Fallout 4 instructions, witnessed lines (excluding whisper), connector host, and SHA-256 fingerprint.
        $preview = NarratorDiaries::handle('preview', [
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'definition_id' => self::DEF_A,
        ], null, $db);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $preview['source_fingerprint']);
        self::assertStringContainsString('Wasteland', $preview['instructions']);
        self::assertStringContainsString('Sole Survivor', $preview['instructions']);
        self::assertSame('Commonwealth Diary LLM', $preview['connector_label']);
        self::assertSame('api.example.invalid', $preview['connector_host']);
        self::assertCount(3, $preview['lines']);
        self::assertStringNotContainsString('whispering', implode("\n", $preview['lines']));

        // Request without consent=true fails with InvalidArgumentException.
        try {
            NarratorDiaries::handle('request', [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'definition_id' => self::DEF_A,
                'consent' => false,
                'source_fingerprint' => $preview['source_fingerprint'],
            ], static fn () => 'Should not run', $db);
            self::fail('Expected InvalidArgumentException when consent is false');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Request with stale fingerprint fails with stale_source without calling provider.
        try {
            NarratorDiaries::handle('request', [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'definition_id' => self::DEF_A,
                'consent' => true,
                'source_fingerprint' => str_repeat('0', 64),
            ], static fn () => self::fail('Provider must not run on stale fingerprint'), $db);
            self::fail('Expected stale_source');
        } catch (DomainException $e) {
            self::assertSame('stale_source', $e->getMessage());
        }

        // Request discards result if state/events change mid-generation.
        try {
            NarratorDiaries::handle('request', [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'definition_id' => self::DEF_A,
                'consent' => true,
                'source_fingerprint' => $preview['source_fingerprint'],
            ], static function () use ($conn, $playthrough, $now): string {
                $conn->executeStatement(
                    "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
                     VALUES ('chat', 'Nick Valentine: New case came in.', ?, CAST(? AS bigint), ?, ?, 'Nick Valentine', 'Diamond City', '', 'emitted')",
                    [$playthrough, '5000004000', $now, $now]
                );
                return 'Entry written before mid-call change.';
            }, $db);
            self::fail('Expected cancelled when events changed mid-call');
        } catch (DomainException $e) {
            self::assertSame('cancelled', $e->getMessage());
        }
        self::assertSame([], NarratorDiary::entries($playthrough, self::DEF_A, 0, 10, $db));

        // Fresh preview + valid request publishes one entry anchored to the newest event (64-bit gamets preserved).
        $preview2 = NarratorDiaries::handle('preview', [
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'definition_id' => self::DEF_A,
        ], null, $db);
        $afterWrite = NarratorDiaries::handle('request', [
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'definition_id' => self::DEF_A,
            'consent' => true,
            'source_fingerprint' => $preview2['source_fingerprint'],
        ], static fn (): string => "2287-10-23\nDust settled over Diamond City as Nick brought word of a new lead.", $db);
        self::assertCount(1, $afterWrite['entries']);
        self::assertSame('Dust settled over Diamond City as Nick brought word of a new lead.', $afterWrite['entries'][0]['text']);
        self::assertSame('Vault Chronicler', $afterWrite['entries'][0]['author_name']);
        self::assertSame(5000004000, $afterWrite['entries'][0]['gamets']);

        // Repeating preview without new events refuses with already_written.
        try {
            NarratorDiaries::handle('preview', [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'definition_id' => self::DEF_A,
            ], null, $db);
            self::fail('Expected already_written');
        } catch (DomainException $e) {
            self::assertSame('already_written', $e->getMessage());
        }

        // Retiring narrator A keeps its historical entries readable via book!
        $conn->executeStatement('UPDATE public.core_narrator_definition SET retired_at = now() WHERE definition_id = ?', [self::DEF_A]);
        $retiredBook = NarratorDiaries::handle('book', [
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'definition_id' => self::DEF_A,
        ], null, $db);
        self::assertNull($retiredBook['active']);
        self::assertCount(1, $retiredBook['entries']);
        self::assertArrayHasKey(self::DEF_A, (array) $retiredBook['authors']);

        // Save-rewind discards entries newer than the rewound gamets.
        self::assertSame(1, NarratorDiary::discardAfterSave($playthrough, 5000002500, $db));
        self::assertSame([], NarratorDiary::entries($playthrough, self::DEF_A, 0, 10, $db));

        self::assertGreaterThan(0, $event1);
        self::assertGreaterThan($event1, $event2);
        self::assertGreaterThan($event2, $event3);
    }

    public function testStaleSessionRefusesWithNoLoadedGame(): void
    {
        $db = new \sql();
        \Synth\Bootstrap::set('db', $db);
        Database::boot($db);

        try {
            NarratorDiaries::handle('book', [
                'playthrough_id' => 'pt-missing',
                'session_id' => 'sess-missing',
            ], null, $db);
            self::fail('Expected no_loaded_game');
        } catch (DomainException $e) {
            self::assertSame('no_loaded_game', $e->getMessage());
        }
    }
}
