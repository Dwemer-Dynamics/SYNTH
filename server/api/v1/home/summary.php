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
