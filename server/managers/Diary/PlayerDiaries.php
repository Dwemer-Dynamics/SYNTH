<?php

/**
 * Manual Player Diary preview and writing from the Player web page (CHIM 4 player-diary.js parity).
 *
 * - preview: reads recent context events + active player profile + resolved diary connector without calling any model.
 * - write: verifies diary_enabled is on, calls the diary connector once to write a first-person entry, and stores it in
 *          core_memory (source_type = 'diary') so it appears immediately on Player, Home, and Diaries.
 */
declare(strict_types=1);

namespace Synth\Managers\Diary;

use DomainException;
use InvalidArgumentException;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\Entities\System\ContextEvent;
use Synth\Core\Entities\System\Memory;
use Synth\Drivers\Llm\ModelSlot;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ContextManager\AdventureJournal;

final class PlayerDiaries
{
    public const MAX_EVENTS = 25;

    /** @return array<string, mixed> */
    public static function preview(): array
    {
        $cfg = ConfigManager::shared();
        $playerName = trim((string) ($cfg->get('player', 'player_name') ?? '')) ?: 'The Sole Survivor';
        $enabled = in_array(strtolower(trim((string) ($cfg->get('player', 'diary_enabled') ?? ''))), ['1', 'true', 'yes', 'on'], true);

        $summary = ContextEvent::homeSummary(self::MAX_EVENTS);
        $dialogue = is_array($summary['dialogue'] ?? null) ? $summary['dialogue'] : [];
        $events = [];
        foreach (array_reverse($dialogue) as $row) {
            $text = trim((string) ($row['data'] ?? $row['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $events[] = [
                'type' => (string) ($row['type'] ?? 'dialogue'),
                'text' => mb_substr($text, 0, 500, 'UTF-8'),
                'location' => (string) ($row['location'] ?? ''),
                'gamets' => isset($row['gamets']) ? (int) $row['gamets'] : 0,
            ];
        }

        $connector = self::resolveConnector();
        $fingerprint = hash('sha256', json_encode(['player' => $playerName, 'events' => $events], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return [
            'player_name' => $playerName,
            'diary_enabled' => $enabled,
            'connector' => $connector ? ['id' => (int) $connector['id'], 'label' => (string) ($connector['label'] ?? ''), 'model' => (string) ($connector['model'] ?? '')] : null,
            'events' => $events,
            'fingerprint' => $fingerprint,
        ];
    }

    /** @return array<string, mixed> */
    public static function write(?string $expectedFingerprint = null): array
    {
        $plan = self::preview();
        if (!$plan['diary_enabled']) {
            throw new DomainException('disabled');
        }
        if ($plan['events'] === []) {
            throw new DomainException('no_sources');
        }
        if ($expectedFingerprint !== null && $expectedFingerprint !== '' && !hash_equals($plan['fingerprint'], $expectedFingerprint)) {
            throw new DomainException('stale_source');
        }

        $connector = self::resolveConnector();
        if ($connector === null) {
            throw new DomainException('no_connector');
        }

        $cfg = ConfigManager::shared();
        $playerName = $plan['player_name'];
        $bio = trim((string) ($cfg->get('player', 'bio') ?? ''));
        $style = trim((string) ($cfg->get('player', 'speech_style') ?? ''));

        $lines = [];
        $latestLocation = '';
        $latestGamets = (int) (ContextEvent::latestGamets() ?? 0);
        foreach ($plan['events'] as $event) {
            if ($event['location'] !== '') {
                $latestLocation = $event['location'];
            }
            if ($event['gamets'] > $latestGamets) {
                $latestGamets = $event['gamets'];
            }
            $loc = $event['location'] !== '' ? '[' . $event['location'] . '] ' : '';
            $lines[] = '- ' . $loc . $event['text'];
        }

        $system = "You are {$playerName} writing a private first-person diary entry in the Fallout 4 Commonwealth.\n"
            . ($bio !== '' ? "Character background: " . mb_substr($bio, 0, 1200, 'UTF-8') . "\n" : '')
            . ($style !== '' ? "Voice and style: " . mb_substr($style, 0, 400, 'UTF-8') . "\n" : '')
            . DiaryPage::PRIVATE_DIARY . ' ' . DiaryPage::NO_HEADING
            . ' Keep it vivid, grounded in the recent events, and 1 to 3 paragraphs.';

        $user = "Recent events to reflect on:\n" . implode("\n", $lines) . "\n\nWrite your diary entry now.";

        $llm = new LLMConnector();
        $llm->setOldGlobals($connector);
        \Synth\Bootstrap::set('COMMAND_PROMPT', '');
        $answer = $llm->getConnector($connector)->fast_request([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], ['MAX_TOKENS' => 900], 'player_diary_manual');

        $content = trim((string) $answer);
        if ($content === '') {
            throw new DomainException('provider_failed');
        }
        $content = mb_substr($content, 0, 12000, 'UTF-8');
        $topic = 'Manual entry';
        $now = time();
        $rowid = Memory::insertManualDiaryEntry($playerName, $topic, $content, $latestLocation, $latestGamets, $now);
        $date = (new AdventureJournal())->dateTimeOf($latestGamets > 0 ? $latestGamets : null) ?? gmdate('Y-m-d H:i', $now);

        return [
            'entry' => [
                'rowid' => $rowid,
                'author' => $playerName,
                'topic' => $topic,
                'content' => $content,
                'location' => $latestLocation,
                'written_at' => $date,
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private static function resolveConnector(): ?array
    {
        $connector = new LLMConnector();
        foreach (['CORE_CONNECTOR_DIARY', 'CORE_CONNECTOR_MEDIUMTERM', 'CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_DIRECTOR'] as $role) {
            $id = (int) (ModelSlot::role($role) ?? 0);
            if ($id > 0) {
                $row = $connector->getById($id);
                if (is_array($row) && !empty($row['id'])) {
                    return $row;
                }
            }
        }

        return null;
    }
}
