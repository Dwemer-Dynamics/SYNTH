<?php

/**
 * Covers Interact narration, supported-effect checks, receipt evidence, catalog projection,
 * and PostgreSQL-backed InteractRuns admission, receipt recording, and InteractDelivery handoff.
 */
declare(strict_types=1);

namespace Synth\Tests\Interact;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\InteractManager\InteractCompositions;
use Synth\Managers\InteractManager\InteractDelivery;
use Synth\Managers\InteractManager\InteractEffects;
use Synth\Managers\InteractManager\InteractPlugins;
use Synth\Managers\InteractManager\InteractRuns;

final class InteractRunsTest extends \DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new class extends \sql {
            private bool $inTx = false;

            public function isTransactionIdle(): bool
            {
                return !$this->inTx;
            }

            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                $this->inTx = true;
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    $this->execQuery('ROLLBACK');
                    throw $error;
                } finally {
                    $this->inTx = false;
                }
            }
        };
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
    }

    public function tearDown(): void
    {
        Database::reset();
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testARefusalDoesNotNarrateTheFailureLine(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('refused', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('skipped', 'The crippled limb moves again.', 'The limb stays crippled.'),
        ]);

        self::assertSame(['text' => '', 'parts' => []], $narration);
    }

    public function testAFailedStepKeepsItsFailureLineBesideARefusal(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('failed', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('refused', 'The crippled limb moves again.', 'The limb stays crippled.'),
        ]);

        self::assertSame(
            ['text' => 'The wound does not close.', 'parts' => ['The wound does not close.']],
            $narration
        );
    }

    public function testEveryFailedStepUsesTheCompositionLine(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('failed', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('failed', 'The crippled limb moves again.', 'The limb stays crippled.'),
        ]);

        self::assertSame(
            ['text' => 'The body does not answer.', 'parts' => ['The body does not answer.']],
            $narration
        );
    }

    public function testAnAppliedStepKeepsItsLineBesideARefusal(): void
    {
        $narration = InteractRuns::narrate('The body does not answer.', [
            $this->step('applied', 'The wound closes and color returns to the face.', 'The wound does not close.'),
            $this->step('refused', 'The crippled limb moves again.', 'The limb stays crippled.'),
        ]);

        self::assertSame([
            'text' => 'The wound closes and color returns to the face.',
            'parts' => ['The wound closes and color returns to the face.'],
        ], $narration);
    }

    public function testAnUnknownAdvertisedEffectIsIgnoredAndRegisteredEffectsKeepVersions(): void
    {
        $effects = InteractRuns::supportedEffects([
            ['name' => 'heal', 'v' => 1],
            ['name' => 'future_effect', 'v' => 1],
            ['name' => 'future_effect', 'v' => 1],
            ['name' => 'restore_limbs', 'v' => 1],
            ['name' => 'cure_rads', 'v' => 2],
        ]);

        self::assertSame(['heal' => 1, 'restore_limbs' => 1, 'cure_rads' => 2], $effects);
    }

    public function testAnEmptyPlanNarratesItsFailureLine(): void
    {
        self::assertSame(
            ['text' => 'Nothing came of it.', 'parts' => ['Nothing came of it.']],
            InteractRuns::narrate('Nothing came of it.', [])
        );
    }

    public function testActorValueEvidenceChecksDirectionAndCanonicalShape(): void
    {
        self::assertSame(
            ['av' => 'health', 'before' => 40, 'after' => 60],
            InteractEffects::acceptedEvidence(['effect' => 'heal', 'value' => 25], ['kind' => 'actor_value', 'av' => 'health', 'before' => 40, 'after' => 60.0])
        );
        self::assertSame(
            ['av' => 'limbs', 'before' => 10, 'after' => 35],
            InteractEffects::acceptedEvidence(['effect' => 'restore_limbs', 'value' => 25], ['av' => 'limbs', 'before' => 10, 'after' => 35])
        );
        self::assertSame(
            ['av' => 'rads', 'before' => 120, 'after' => 70],
            InteractEffects::acceptedEvidence(['effect' => 'cure_rads', 'value' => 50], ['kind' => 'actor_value', 'av' => 'rads', 'before' => 120, 'after' => 70])
        );
        // Wrong direction or wrong actor value is rejected.
        self::assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'heal', 'value' => 25],
            ['kind' => 'actor_value', 'av' => 'health', 'before' => 60, 'after' => 40]
        ));
        self::assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'cure_rads', 'value' => 50],
            ['kind' => 'actor_value', 'av' => 'rads', 'before' => 70, 'after' => 120]
        ));
        self::assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'heal', 'value' => 25],
            ['kind' => 'actor_value', 'av' => 'limbs', 'before' => 40, 'after' => 60]
        ));
        self::assertNull(InteractEffects::acceptedEvidence(
            ['effect' => 'heal', 'value' => 25],
            ['kind' => 'none']
        ));
    }

    public function testPluginReceiptLabelsAndTheNothingLine(): void
    {
        self::assertTrue(InteractPlugins::receiptFits('unknown', 'plugin_succeeded'));
        self::assertTrue(InteractPlugins::receiptFits('failed', 'plugin_failed'));
        self::assertTrue(InteractPlugins::receiptFits('unknown', 'interrupted'));
        self::assertFalse(InteractPlugins::receiptFits('applied', 'plugin_succeeded'));
        self::assertFalse(InteractPlugins::receiptFits('failed', 'plugin_succeeded'));
        self::assertFalse(InteractPlugins::receiptFits('unknown', 'plugin_made_up'));
        self::assertTrue(InteractPlugins::receiptFits('unknown', 'handler_timeout'));
        self::assertTrue(InteractPlugins::sourceFits('plugin_reported', 'plugin_failed'));
        self::assertFalse(InteractPlugins::sourceFits('native', 'plugin_succeeded'));
        self::assertTrue(InteractPlugins::reportedSuccess(['plugin' => ['rev' => 1]], 'unknown', 'plugin_succeeded'));
        self::assertFalse(InteractPlugins::reportedSuccess(['effect' => 'heal'], 'unknown', 'plugin_succeeded'));

        self::assertSame(
            ['text' => InteractRuns::NOTHING_CONFIRMED, 'parts' => [InteractRuns::NOTHING_CONFIRMED]],
            InteractRuns::narrate('Nothing came of it.', [$this->step('unknown', 'The door opened.', 'It stuck.')], InteractRuns::NOTHING_CONFIRMED)
        );
    }

    public function testABadSupportedEffectVersionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A supported effect version is not usable.');

        InteractRuns::supportedEffects([['name' => 'heal', 'v' => 0]]);
    }

    public function testALongSupportedEffectNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A supported effect is not registered.');

        InteractRuns::supportedEffects([['name' => str_repeat('a', 65), 'v' => 1]]);
    }

    public function testARepeatedRegisteredEffectIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A supported effect is not registered.');

        InteractRuns::supportedEffects([
            ['name' => 'heal', 'v' => 1],
            ['name' => 'heal', 'v' => 1],
        ]);
    }

    public function testCatalogOmitsNarrationAndComputesDeterministicRevSet(): void
    {
        $catalog = InteractCompositions::catalog();
        self::assertSame('interact.compositions', $catalog['type']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $catalog['rev_set']);
        self::assertSame($catalog['rev_set'], InteractCompositions::revSet());
        self::assertCount(3, $catalog['compositions']);
        foreach ($catalog['compositions'] as $entry) {
            self::assertArrayNotHasKey('failure_narration', $entry);
            foreach ($entry['steps'] as $step) {
                self::assertSame(['effect', 'value'], array_keys($step));
            }
        }
    }

    public function testAdmitRecordDuplicateMismatchLateAndDeliveryEndToEndOnPostgres(): void
    {
        $playthroughId = '11111111-1111-4111-8111-111111111111';
        $sessionId = '22222222-2222-4222-8222-222222222222';
        $requestId = '33333333-3333-4333-8333-333333333333';
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));

        $admitInput = [
            'composition_id' => 'synth:mend',
            'rev' => 1,
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'target_rid' => '0001A4D7',
            'target_kind' => 'living',
            'effects_supported' => [
                ['name' => 'heal', 'v' => 1],
                ['name' => 'restore_limbs', 'v' => 1],
            ],
            'request_id' => $requestId,
        ];

        // Before an active runtime session exists, admission returns 409 inactive_playthrough.
        $inactive = InteractRuns::admit($admitInput, $now);
        self::assertSame(409, $inactive['status']);
        self::assertSame('inactive_playthrough', $inactive['body']['error']);

        // Activate runtime session on Postgres.
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, game, runtime_variant, runtime_version, client_version, active_generation, playthrough_id, state, capabilities)
             VALUES (?, 'fo4', 'flat', '1.11.240.0', '1.0.0', 1, ?, 'active', '[]'::jsonb)",
            [$sessionId, $playthroughId]
        );

        // Wrong session id returns 409 interact_session_mismatch.
        $wrongSession = InteractRuns::admit(array_merge($admitInput, ['session_id' => '44444444-4444-4444-8444-444444444444']), $now);
        self::assertSame(409, $wrongSession['status']);
        self::assertSame('interact_session_mismatch', $wrongSession['body']['error']);

        // First valid admission returns 200 recorded with bounds echoed and deadline = 15 * 2 = 30s.
        $admitted = InteractRuns::admit($admitInput, $now);
        self::assertSame(200, $admitted['status']);
        self::assertSame('interact.composition_run', $admitted['body']['type']);
        self::assertSame('recorded', $admitted['body']['status']);
        self::assertSame('2026-12-26T12:00:30Z', $admitted['body']['expires_at']);
        self::assertCount(2, $admitted['body']['steps']);
        self::assertSame('heal', $admitted['body']['steps'][0]['effect']);
        self::assertSame(1, $admitted['body']['steps'][0]['min']);
        self::assertSame(100, $admitted['body']['steps'][0]['max']);
        $runId = $admitted['body']['run_id'];

        // Exact repeat returns 200 duplicate with the same run_id.
        $dup = InteractRuns::admit($admitInput, $now->modify('+5 seconds'));
        self::assertSame(200, $dup['status']);
        self::assertSame('duplicate', $dup['body']['status']);
        self::assertSame($runId, $dup['body']['run_id']);

        // Same request_id with different target_rid returns 409 interact_run_mismatch.
        $mismatch = InteractRuns::admit(array_merge($admitInput, ['target_rid' => '0002F1F2']), $now);
        self::assertSame(409, $mismatch['status']);
        self::assertSame('interact_run_mismatch', $mismatch['body']['error']);

        // Late receipt past expires_at is refused with 409 interact_receipt_late.
        $receiptInput = [
            'run_id' => $runId,
            'request_id' => $requestId,
            'session_id' => $sessionId,
            'playthrough_id' => $playthroughId,
            'target_rid' => '0001A4D7',
            'steps' => [
                ['index' => 0, 'effect' => 'heal', 'outcome' => 'applied', 'observed' => ['av' => 'health', 'before' => 50, 'after' => 75]],
                ['index' => 1, 'effect' => 'restore_limbs', 'outcome' => 'refused', 'reason' => 'full'],
            ],
        ];
        $late = InteractRuns::record($receiptInput, $now->modify('+31 seconds'));
        self::assertSame(409, $late['status']);
        self::assertSame('interact_receipt_late', $late['body']['error']);

        // First timely receipt is recorded and returns recorded handoff for InteractDelivery.
        $recorded = InteractRuns::record($receiptInput, $now->modify('+10 seconds'));
        self::assertSame(200, $recorded['status']);
        self::assertSame('interact.composition_receipt', $recorded['body']['type']);
        self::assertSame('recorded', $recorded['body']['status']);
        self::assertSame('The wound closes and color returns to the face.', $recorded['body']['narration']['text']);
        self::assertSame(InteractRuns::NO_DELIVERY, $recorded['body']['delivery']);
        self::assertArrayHasKey('recorded', $recorded);

        // InteractDelivery records the player.action context event and prepares narration message.
        InteractDelivery::recordContext($recorded['recorded']);
        $eventRow = $conn->fetchAssociative(
            "SELECT type, data, party FROM public.core_context_event WHERE type = 'player.action' AND synth_request_id = ?",
            [$runId]
        );
        self::assertIsArray($eventRow);
        self::assertStringContainsString('The wound closes and color returns to the face.', (string) $eventRow['data']);

        $prepared = InteractDelivery::prepare($recorded['recorded']);
        self::assertSame('narrator', $prepared['delivery']['narration']);
        self::assertSame('none', $prepared['delivery']['reaction']);

        // Duplicate identical receipt returns 200 duplicate without 'recorded' handoff.
        $dupReceipt = InteractRuns::record($receiptInput, $now->modify('+12 seconds'));
        self::assertSame(200, $dupReceipt['status']);
        self::assertSame('duplicate', $dupReceipt['body']['status']);
        self::assertArrayNotHasKey('recorded', $dupReceipt);

        // Conflicting receipt for same run_id returns 409 interact_receipt_mismatch.
        $badReceipt = $receiptInput;
        $badReceipt['steps'][0] = ['index' => 0, 'effect' => 'heal', 'outcome' => 'failed'];
        $conflictReceipt = InteractRuns::record($badReceipt, $now->modify('+12 seconds'));
        self::assertSame(409, $conflictReceipt['status']);
        self::assertSame('interact_receipt_mismatch', $conflictReceipt['body']['error']);
    }

    /**
     * @return array{outcome: string, narration: string, failure_narration: string}
     */
    private function step(string $outcome, string $narration, string $failureNarration): array
    {
        return [
            'outcome' => $outcome,
            'narration' => $narration,
            'failure_narration' => $failureNarration,
        ];
    }
}
