<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Core\DbManager\Dao\HistoryRollbackDao;
use Synth\Core\DbManager\Dao\PlaythroughDeleteDao;
use Synth\Core\DbManager\Dao\PlaythroughProfileDao;
use Synth\Core\DbManager\Dao\TimelineBranchDao;
use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\SaveState\SaveRollback;

final class SaveRollbackAndPlaythroughsTest extends DatabaseTestCase
{
    private const DAY_TICKS = 10_000_000;

    private ?sql $db = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new class extends \sql {
            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    $this->execQuery('ROLLBACK');
                    throw $error;
                }
            }
        };
        \Synth\Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
        ConfigManager::reset();
    }

    public function tearDown(): void
    {
        ConfigManager::reset();
        Database::reset();
        parent::tearDown();
    }

    private function setGlobalSetting(string $key, string $value): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_config_setting (scope, config_key, config_value, updated_at)
             VALUES (?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, updated_at = CURRENT_TIMESTAMP",
            [ConfigManager::EDITABLE_SCOPE, $key, $value]
        );
        ConfigManager::reset();
    }

    /**
     * Seeds a playthrough with an anchor event at $savedGamets in gen 1, a later event at $laterGamets in gen 1
     * (optionally with a written memory batch/summary), and a newly loaded gen 2 anchored back to gen 1 seq 1.
     *
     * @return array{pt: string, session: string, anchor_event_id: int, later_event_id: int, line_id: string}
     */
    private function seedRollbackScenario(string $pt, string $session, int $savedGamets, int $laterGamets, bool $withMemory = false): array
    {
        $conn = Database::getEntityManager()->getConnection();
        $caps = json_encode(['session.save_rollback', 'context.saved_anchor'], JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state, capabilities)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.11.240', 2, 'active', CAST(? AS jsonb))",
            [$session, $pt, $caps]
        );
        $playerIdentityId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'Nate')
             RETURNING id",
            [$pt]
        );
        $npcIdentityId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x0002F25E', 'Fallout4.esm', 'Piper')
             RETURNING id",
            [$pt]
        );

        // Anchor context (gen 1, seq 1) and its history event at $savedGamets.
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, request_id, turn_id, generation, event_type, request_sha256, state)
             VALUES (?, ?, 'turn-anchor', 1, 'input_text', ?, 'complete')",
            [$session, 'req-anchor-' . $pt, hash('sha256', 'req-anchor-' . $pt)]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload, received_at)
             VALUES (?, 1, 1, ?, ?, CAST(? AS jsonb), NOW() - INTERVAL '10 minutes')",
            [$session, $pt, $playerIdentityId, json_encode(['world' => ['game_time_ticks' => (string) $savedGamets], 'player' => ['name' => 'Nate']], JSON_THROW_ON_ERROR)]
        );
        $anchorRowId = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, people, party, location, synth_session_id, synth_generation, synth_context_sequence)
             VALUES ('chat', 'Saved anchor line', ?, ?, 1000, '', '', 'Sanctuary', ?, 1, 1) RETURNING rowid",
            [$pt, $savedGamets, $session]
        );
        $anchorEventId = (int) $conn->fetchOne(
            "INSERT INTO public.core_history_event (playthrough_id, session_id, generation, context_sequence, request_id, eventlog_rowid, event_payload)
             VALUES (?, ?, 1, 1, ?, ?, CAST(? AS jsonb)) RETURNING id",
            [$pt, $session, 'req-anchor-' . $pt, $anchorRowId, json_encode(['gamets' => $savedGamets, 'data' => 'Saved anchor line'], JSON_THROW_ON_ERROR)]
        );
        $conn->executeStatement(
            "UPDATE public.core_runtime_context SET history_event_id = ? WHERE session_id = ? AND generation = 1 AND snapshot_sequence = 1",
            [$anchorEventId, $session]
        );

        // Later event in gen 1, seq 2 (past the saved anchor).
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, request_id, turn_id, generation, event_type, request_sha256, state)
             VALUES (?, ?, 'turn-later', 1, 'input_text', ?, 'complete')",
            [$session, 'req-later-' . $pt, hash('sha256', 'req-later-' . $pt)]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload, received_at)
             VALUES (?, 1, 2, ?, ?, CAST(? AS jsonb), NOW() - INTERVAL '5 minutes')",
            [$session, $pt, $playerIdentityId, json_encode(['world' => ['game_time_ticks' => (string) $laterGamets], 'player' => ['name' => 'Nate']], JSON_THROW_ON_ERROR)]
        );
        $laterRowId = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, people, party, location, synth_session_id, synth_generation, synth_context_sequence)
             VALUES ('chat', 'Later event after save', ?, ?, 2000, '', '', 'Concord', ?, 1, 2) RETURNING rowid",
            [$pt, $laterGamets, $session]
        );
        $laterEventId = (int) $conn->fetchOne(
            "INSERT INTO public.core_history_event (playthrough_id, session_id, generation, context_sequence, request_id, eventlog_rowid, event_payload)
             VALUES (?, ?, 1, 2, ?, ?, CAST(? AS jsonb)) RETURNING id",
            [$pt, $session, 'req-later-' . $pt, $laterRowId, json_encode(['gamets' => $laterGamets, 'data' => 'Later event after save'], JSON_THROW_ON_ERROR)]
        );

        if ($withMemory) {
            $batchId = (int) $conn->fetchOne(
                "INSERT INTO public.core_memory_batch (playthrough_id, session_id, generation, context_sequence, actor_identity_id, first_gamets, last_gamets, source_hash, packed_message, input_payload)
                 VALUES (?, ?, 1, 2, ?, ?, ?, ?, 'Later memory text', '{}'::jsonb) RETURNING id",
                [$pt, $session, $npcIdentityId, $laterGamets, $laterGamets, hash('sha256', $pt . ':batch')]
            );
            $conn->executeStatement(
                "INSERT INTO public.core_memory_batch_source (batch_id, history_event_id, position) VALUES (?, ?, 1)",
                [$batchId, $laterEventId]
            );
            $jobId = (int) $conn->fetchOne(
                "INSERT INTO public.core_worker_job (job_type, state, session_id, generation, request_id, turn_id, actor_identity_id, memory_batch_id, payload)
                 VALUES ('memory', 'ready', ?, 1, ?, 'turn-later', ?, ?, '{}'::jsonb) RETURNING id",
                [$session, 'req-later-' . $pt, $npcIdentityId, $batchId]
            );
            $conn->executeStatement(
                "INSERT INTO public.core_memory_summary (batch_id, job_id, summary)
                 VALUES (?, ?, 'Piper remembered Concord.')",
                [$batchId, $jobId]
            );
        }

        // Loaded gen 2 anchored back to gen 1 seq 1.
        $loadedPayload = [
            'world' => ['game_time_ticks' => (string) $savedGamets],
            'player' => ['name' => 'Nate'],
            'loaded_context' => [
                'playthrough_id' => $pt,
                'session_id' => $session,
                'generation' => 1,
                'context_sequence' => 1,
            ],
        ];
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload, received_at)
             VALUES (?, 2, 1, ?, ?, CAST(? AS jsonb), NOW())",
            [$session, $pt, $playerIdentityId, json_encode($loadedPayload, JSON_THROW_ON_ERROR)]
        );

        return [
            'pt' => $pt,
            'session' => $session,
            'anchor_event_id' => $anchorEventId,
            'later_event_id' => $laterEventId,
            'line_id' => $session . '/1',
        ];
    }

    public function testConfSchemaDefaultsMatchParity(): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/conf/conf_schema.json';
        $schema = json_decode((string) file_get_contents($schemaPath), true, 512, JSON_THROW_ON_ERROR);

        $promptDays = $schema['SAVE_ROLLBACK_PROMPT_DAYS'] ?? null;
        self::assertIsArray($promptDays);
        self::assertSame('number', $promptDays['type']);
        self::assertEquals(1.0, $promptDays['default']);
        self::assertEquals(0.0, $promptDays['min']);
        self::assertEquals(3650.0, $promptDays['max']);

        $kept = $schema['SAVED_TIMELINES_KEPT'] ?? null;
        self::assertIsArray($kept);
        self::assertSame('integer', $kept['type']);
        self::assertSame(10, $kept['default']);
        self::assertSame(1, $kept['min']);
        self::assertSame(100, $kept['max']);
    }

    public function testZeroThresholdAlwaysDeletesSilently(): void
    {
        $this->setGlobalSetting('SAVE_ROLLBACK_PROMPT_DAYS', '0');
        $seed = $this->seedRollbackScenario('pt-rb-zero', 'sess-rb-zero', 10 * self::DAY_TICKS, 15 * self::DAY_TICKS);

        [$code, $detail] = SaveRollback::handle([
            'session_id' => $seed['session'],
            'generation' => 2,
            'runtime_variant' => 'flat',
            'payload' => ['playthrough_id' => $seed['pt'], 'decision' => 'check'],
        ]);

        self::assertSame('save_rollback_none', $code);
        self::assertSame('auto_deleted', $detail);

        $remaining = (int) Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT count(*) FROM public.core_history_event WHERE id = ?',
            [$seed['later_event_id']]
        );
        self::assertSame(0, $remaining);
    }

    public function testSpanBelowThresholdDeletesSilently(): void
    {
        $this->setGlobalSetting('SAVE_ROLLBACK_PROMPT_DAYS', '1.0');
        // 0.5 days span (< 1.0 day threshold) -> silent delete.
        $seed = $this->seedRollbackScenario('pt-rb-short', 'sess-rb-short', 10 * self::DAY_TICKS, (int) (10.5 * self::DAY_TICKS));

        $result = HistoryRollbackDao::current()->resolve($seed['session'], 2, $seed['pt'], 'flat', 'check', null);
        self::assertSame('auto_deleted', $result['status']);

        $remaining = (int) Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT count(*) FROM public.core_history_event WHERE id = ?',
            [$seed['later_event_id']]
        );
        self::assertSame(0, $remaining);
    }

    public function testSpanAtOrAboveThresholdOffersDaysAndMemories(): void
    {
        $this->setGlobalSetting('SAVE_ROLLBACK_PROMPT_DAYS', '1.0');
        // 2.5 days span (>= 1.0 day threshold) with 1 memory batch.
        $seed = $this->seedRollbackScenario('pt-rb-offer', 'sess-rb-offer', 10 * self::DAY_TICKS, (int) (12.5 * self::DAY_TICKS), true);

        [$code, $detail] = SaveRollback::handle([
            'session_id' => $seed['session'],
            'generation' => 2,
            'runtime_variant' => 'flat',
            'payload' => ['playthrough_id' => $seed['pt'], 'decision' => 'check'],
        ]);

        self::assertSame('save_rollback_offered', $code);
        $offer = json_decode($detail, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(1, $offer['events']);
        self::assertSame($seed['later_event_id'], $offer['through']);
        self::assertEquals(2.5, $offer['days']);
        self::assertSame(1, $offer['memories']);

        // Answering keep raises the watermark and keeps the later history row.
        [$keepCode] = SaveRollback::handle([
            'session_id' => $seed['session'],
            'generation' => 2,
            'runtime_variant' => 'flat',
            'payload' => ['playthrough_id' => $seed['pt'], 'decision' => 'keep', 'through' => $offer['through']],
        ]);
        self::assertSame('save_rollback_kept', $keepCode);
        $remaining = (int) Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT count(*) FROM public.core_history_event WHERE id = ?',
            [$seed['later_event_id']]
        );
        self::assertSame(1, $remaining);
    }

    public function testControlPanelKeepTimelineDeleteTimelineAndThresholdDays(): void
    {
        $this->setGlobalSetting('SAVE_ROLLBACK_PROMPT_DAYS', '2.5');
        $seed = $this->seedRollbackScenario('pt-tl-ctrl', 'sess-tl-ctrl', 5 * self::DAY_TICKS, 8 * self::DAY_TICKS);

        $hidden = TimelineBranchDao::current()->hidden();
        self::assertEquals(2.5, $hidden['threshold_days']);
        $found = array_values(array_filter($hidden['rows'], static fn (array $r): bool => $r['playthrough_id'] === $seed['pt']));
        self::assertCount(1, $found);
        self::assertFalse($found[0]['kept']);

        // keep_timeline raises watermark so row is now marked kept.
        $kept = HistoryRollbackDao::current()->keepTimeline($seed['pt'], 'flat', $found[0]['id']);
        self::assertSame('kept', $kept['status']);

        $hiddenAfterKeep = TimelineBranchDao::current()->hidden();
        $foundAfterKeep = array_values(array_filter($hiddenAfterKeep['rows'], static fn (array $r): bool => $r['playthrough_id'] === $seed['pt']));
        self::assertCount(1, $foundAfterKeep);
        self::assertTrue($foundAfterKeep[0]['kept']);

        // delete_timeline removes the abandoned line's history cleanly.
        $deleted = HistoryRollbackDao::current()->deleteTimeline($seed['pt'], 'flat', $foundAfterKeep[0]['id']);
        self::assertSame('deleted', $deleted['status']);
        self::assertSame(1, $deleted['deleted']['core_history_event'] ?? 0);

        $hiddenAfterDelete = TimelineBranchDao::current()->hidden();
        $foundAfterDelete = array_values(array_filter($hiddenAfterDelete['rows'], static fn (array $r): bool => $r['playthrough_id'] === $seed['pt']));
        self::assertCount(0, $foundAfterDelete);
    }

    public function testSaveRenameLabelsDeletableSavesAndCleanProfileDeletion(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $pt = '11111111-2222-4333-8444-555555555555';
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state, capabilities)
             VALUES ('sess-rename-1', ?, 'fo4', 'flat', '1.0.0', '1.11.240', 1, 'halted', '[]'::jsonb)",
            [$pt]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_playthrough_profile (name, size_bytes, is_active, player_name, game, last_gamets)
             VALUES (?, 1024, false, 'Nora', 'fo4', ?)",
            [$pt, 3 * self::DAY_TICKS]
        );

        // Before rename: falls back to character_name ("Nora") + Day 4.
        $labelsBefore = PlaythroughProfileDao::current()->saveLabels();
        self::assertSame('Nora', $labelsBefore[$pt]['label']);
        self::assertSame('Day 4', $labelsBefore[$pt]['label_detail']);

        // Rename save -> friendly custom name + character name in label_detail.
        $renamed = PlaythroughProfileDao::current()->renameSave($pt, 'Minutemen Survival');
        self::assertNotNull($renamed);
        self::assertSame('Minutemen Survival', $renamed['save_name']);
        self::assertSame('Minutemen Survival', $renamed['label']);
        self::assertSame('Nora · Day 4', $renamed['label_detail']);

        // Deletable saves includes Empty badge (0 save points, 0 events < 5) and friendly label.
        $deletable = PlaythroughProfileDao::current()->deletableSaves();
        $match = array_values(array_filter($deletable, static fn (array $s): bool => $s['playthrough_id'] === $pt));
        self::assertCount(1, $match);
        self::assertSame('Minutemen Survival', $match[0]['label']);
        self::assertTrue($match[0]['empty']);

        // Deleting the inactive save cleans up both the runtime rows, the matching profile row, and save_name config.
        $impact = PlaythroughProfileDao::current()->inactiveImpact($pt, '');
        self::assertNotNull($impact);
        $deleted = PlaythroughDeleteDao::current()->delete($pt, $impact['digest']);
        self::assertArrayHasKey('deleted_rows_by_table', $deleted);
        self::assertSame(1, $deleted['deleted_rows_by_table']['core_playthrough_profile'] ?? 0);
        self::assertSame(0, (int) $conn->fetchOne('SELECT count(*) FROM public.core_playthrough_profile WHERE name = ?', [$pt]));
        self::assertSame(0, (int) $conn->fetchOne("SELECT count(*) FROM public.core_config_setting WHERE scope = 'save_name' AND config_key = ?", [$pt]));
    }
}
