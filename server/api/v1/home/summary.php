<?php

/**
 * Home's and the Player page's reads; included by routes.php. All routes are GET or HEAD only and write nothing.
 *
 * - GET home/summary    the dashboard figures: event count and newest event time, the five newest dialogue lines, the
 *                       latest reported world state, the quests the game reported, location and mod counts, and the
 *                       recorded LLM requests (Ok and total) over 24h, 72h, 7d and lifetime, the word cloud
 *                       (the most used words of the newest 500 dialogue lines) and shared Fallout counters with legacy and nullable values.
 * - GET home/stats      only the nullable counters from shared settings.
 * - GET player/summary  the player's background and voice (player-scope settings), what the game last reported (stats,
 *                       inventory, equipment, skills, survival), the newest player diary entries, the
 *                       reported quests and the newest note, terminal, magazine and holotape reads.
 *
 * These reads use no provider or game. Gates: the dashboard's management guard (allowed host, same-origin), as the
 * edit API's reads. The answers hold private playthrough text, so they are never cached. Any query option answers
 * 400. The handler returns 503 on database failure.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/ConfigManager/ConfigManager.php';
require_once dirname(__DIR__, 3) . '/managers/WorldKnowledgeManager/Fallout/fallout_stats.php';

use Synth\Core\DbManager\Dao\DiaryResultDao;
use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\AuditRequest;
use Synth\Core\Entities\System\ContextEvent;
use Synth\Core\Entities\System\DiaryResult;
use Synth\Core\Entities\System\LocationLegacy;
use Synth\Core\Entities\System\Plugins;
use Synth\Core\Entities\System\Quest;
use Synth\Core\Entities\System\VisualContext;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\WorldKnowledgeManager\Fallout\StoredStats;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    try {
        $statsOnly = $route === 'home/stats';
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
            'run_db_updates' => false,
            'load_general_settings' => !$statsOnly,
            'load_stt_connector' => !$statsOnly,
            'throw_db_connection_errors' => $statsOnly,
        ]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        if ($statsOnly || $route === 'home/summary') {
            $settings = ConfigManager::shared()->getMany('conf', synthFalloutStatNames());
            $stored = StoredStats::grouped($settings);
            if ($statsOnly) {
                synthApiSend(200, ['ok' => true, 'scope' => 'shared_settings', 'fallout_stats_stored' => $stored]);
                return;
            }

            $answer = ContextEvent::homeSummary(5) + [
                'quests' => Quest::activeList(6),
                'locations' => LocationLegacy::count(),
                'mods' => Plugins::count(),
                'llm_requests' => AuditRequest::outcomeCounts(),
                'words' => ContextEvent::dialogueWords(),
            ];
            // Keep the original numeric coercion and zero filling for existing Home readers.
            $saved = array_filter($settings, 'is_numeric');
            $stats = [];
            foreach ($saved === [] ? [] : synthFalloutStatCategories() as $category => $names) {
                foreach ($names as $name) {
                    $stats[$category][$name] = max(0, (int) ($saved[$name] ?? 0));
                }
            }
            $answer['fallout_stats'] = $stats === [] ? new \stdClass() : $stats;
            $answer['fallout_stats_stored'] = $stored;

            // Enriched Home dashboard metadata: Chronicle counts, active STT/mode summary, Hero details, latest player diary, and stats capture time.
            $conn = \Synth\Core\DbManager\Database::getEntityManager()->getConnection();
            try {
                $statNames = synthFalloutStatNames();
                $capturedAt = $statNames === [] ? null : $conn->fetchOne(
                    "SELECT MAX(updated_at)::text FROM public.core_config_setting WHERE scope = 'conf' AND config_key = ANY(CAST(? AS text[]))",
                    ['{' . implode(',', array_map(static fn (string $k): string => '"' . str_replace('"', '\"', $k) . '"', $statNames)) . '}']
                );
                $answer['fallout_stats_captured_at'] = is_string($capturedAt) && trim($capturedAt) !== '' ? trim($capturedAt) : null;
            } catch (\Throwable) {
                $answer['fallout_stats_captured_at'] = null;
            }

            try {
                $typeMap = [];
                foreach (ContextEvent::typeCounts() as $tRow) {
                    $typeMap[$tRow['type']] = (int) $tRow['total'];
                }
                $daysCount = count(ContextEvent::adventureGameDays());
                $npcCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_npc');
                $memCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_memory');
                $playerDiary = DiaryResult::playerEntries(1);
                $playerDiaryCount = DiaryResultDao::current()->browserCount(['role' => 'player']);
                $answer['chronicle'] = [
                    'days' => $daysCount,
                    'npcs' => $npcCount,
                    'lines' => ($typeMap['chat'] ?? 0) + ($typeMap['backgroundchat'] ?? 0) + ($typeMap['rechat'] ?? 0),
                    'player_words' => ($typeMap['inputtext'] ?? 0) + ($typeMap['inputtext_s'] ?? 0),
                    'memories' => $memCount,
                    'player_diary' => max($playerDiaryCount, count($playerDiary)),
                    'readables' => $typeMap['reading_event'] ?? 0,
                    'deaths' => $typeMap['death'] ?? 0,
                ];
                $answer['latest_player_diary'] = $playerDiary[0] ?? null;
            } catch (\Throwable) {
                $answer['chronicle'] = [];
                $answer['latest_player_diary'] = null;
            }

            try {
                $loadedPt = AiQuest::loadedPlaythroughId();
                $answer['active_playthrough_id'] = is_string($loadedPt) && trim($loadedPt) !== '' ? trim($loadedPt) : null;
            } catch (\Throwable) {
                $answer['active_playthrough_id'] = null;
            }

            try {
                $cfg = ConfigManager::shared();
                $sttId = (int) ($cfg->effective('GLOBAL_STT_CONNECTOR_ID') ?? 0);
                $sttRow = null;
                if ($sttId > 0) {
                    $row = $conn->fetchAssociative('SELECT id, label, driver FROM public.core_stt_connector WHERE id = ? LIMIT 1', [$sttId]);
                    if (is_array($row)) {
                        $sttRow = ['id' => (int) $row['id'], 'label' => (string) ($row['label'] ?? ''), 'driver' => (string) ($row['driver'] ?? '')];
                    }
                }
                $mode = trim((string) ($cfg->effective('CONVERSATION_MODE') ?? $cfg->effective('LLM_CONVERSATION_MODE') ?? 'Standard'));
                $answer['connectors_summary'] = [
                    'stt_connector_id' => $sttId > 0 ? $sttId : null,
                    'stt_connector' => $sttRow,
                    'conversation_mode' => $mode !== '' ? $mode : 'Standard',
                ];
            } catch (\Throwable) {
                $answer['connectors_summary'] = ['stt_connector_id' => null, 'stt_connector' => null, 'conversation_mode' => 'Standard'];
            }

            try {
                $playerStatsRaw = ConfigManager::shared()->getMany('player', ['stats']);
                $pStats = is_string($playerStatsRaw['stats'] ?? null) ? json_decode($playerStatsRaw['stats'], true) : null;
                $race = is_array($pStats) && is_string($pStats['race'] ?? null) ? trim($pStats['race']) : '';
                $level = is_array($pStats) && is_numeric($pStats['level'] ?? null) ? (int) $pStats['level'] : null;
                $portrait = VisualContext::playerPortrait();
                $selectedId = is_array($portrait) && is_string($portrait['selected'] ?? null) && $portrait['selected'] !== ''
                    ? $portrait['selected'] : null;
                $portraitMediaId = null;
                if ($selectedId !== null && is_array($portrait['items'] ?? null)) {
                    foreach ($portrait['items'] as $pItem) {
                        if (is_array($pItem) && (string) ($pItem['id'] ?? '') === $selectedId) {
                            $candidate = (string) ($pItem['media_id'] ?? '');
                            if (preg_match('#^media/[a-f0-9]{64}$#D', $candidate) === 1) {
                                $portraitMediaId = $candidate;
                            }
                            break;
                        }
                    }
                }
                $answer['player_hero'] = [
                    'race' => $race !== '' ? $race : null,
                    'level' => $level !== null && $level > 0 ? $level : null,
                    'portrait_media_id' => $portraitMediaId,
                    'portrait_url' => $portraitMediaId !== null ? ('media.php/' . $portraitMediaId) : null,
                    'portrait_id' => $selectedId,
                ];
            } catch (\Throwable) {
                $answer['player_hero'] = ['race' => null, 'level' => null, 'portrait_media_id' => null, 'portrait_url' => null, 'portrait_id' => null];
            }
        } else {
            $voiceKeys = ['tts_connector_id', 'tts_voice_override', 'tts_elevenlabs_model_id', 'tts_elevenlabs_speed',
                'tts_elevenlabs_stability', 'tts_elevenlabs_similarity_boost', 'tts_elevenlabs_style',
                'tts_elevenlabs_use_speaker_boost', 'tts_elevenlabs_v3_audio_tags'];
            $gameKeys = ['stats', 'inventory', 'equipment', 'skills', 'survival'];
            // A load transition during the summary must not authorize a gallery on either side.
            $scope = VisualContext::playerPortraitScope();
            $snapshot = ConfigManager::playerSummary(array_merge(['appearance', 'bio', 'bio_known_by_all',
                'speech_style', 'diary_enabled', 'auto_diary_enabled', 'auto_diary_wait_enabled'], $voiceKeys),
                array_merge(['player_name'], $gameKeys));
            $settings = $snapshot['values'];
            $flag = static fn (string $key): bool => in_array(strtolower(trim($settings[$key] ?? '')), ['1', 'true', 'yes', 'on'], true);
            $answer = [
                'revisions' => $snapshot['revisions'],
                'player' => [
                    'name' => trim($settings['player_name'] ?? ''),
                    'appearance' => $settings['appearance'] ?? '',
                    'bio' => $settings['bio'] ?? '',
                    'bio_known_by_all' => $flag('bio_known_by_all'),
                    'speech_style' => $settings['speech_style'] ?? '',
                    'diary_enabled' => $flag('diary_enabled'),
                    'auto_diary_enabled' => $flag('auto_diary_enabled'),
                    'auto_diary_wait_enabled' => $flag('auto_diary_wait_enabled'),
                ],
                // R13c: the player voice (player-scope strings) and what the game last reported (JSON objects).
                'voice' => array_combine($voiceKeys, array_map(static fn (string $key): string => trim((string) ($settings[$key] ?? '')), $voiceKeys)),
                'game' => array_combine($gameKeys, array_map(static function (string $key) use ($settings): array {
                    $decoded = json_decode((string) ($settings[$key] ?? ''), true);
                    return is_array($decoded) ? $decoded : [];
                }, $gameKeys)),
                'diary' => DiaryResult::playerEntries(5),
                'quests' => Quest::activeList(50),
                'readables' => ContextEvent::readingEvents(25),
            ];
            $answer['portrait_scope'] = $scope !== null && $scope === VisualContext::playerPortraitScope($answer['player']['name'])
                ? $scope : null;
        }
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'home', $route . ' read failed: ' . get_class($error));
        synthApiRefuse(503, 'The data could not be read right now.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $answer);
})((string) $route);
