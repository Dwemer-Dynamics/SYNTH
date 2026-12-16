<?php

declare(strict_types=1);

namespace Synth\Managers\SaveState;

use Synth\Core\DbManager\Dao\SaveDao;
use Synth\Core\Entities\System\ChatPanel;

require_once __DIR__ . '/SaveState.php';

/**
 * A read-only view of the conversation history of the active load: the lines the session's current target NPC may read
 * (the player's own input, heard lines, first-observed vanilla lines), through the same saved-ancestry reader a dialogue
 * turn uses. Nothing is written and nothing outside that reader's visibility is returned. Each line carries its history
 * event `id`, its `speaker` and whether the in-game chat panel may delete it (HistoryDelete); the answer also carries the
 * target's latest `mood` in this load.
 */
final class HistoryRead
{
    public const MAX_LIMIT = 100;
    public const DEFAULT_LIMIT = 50;
    private const LINE_CHARS = 500;
    private const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';

    /**
     * Oldest first. Returns an empty list while the session has no target yet.
     *
     * @param object $db The legacy sql session.
     * @throws \InvalidArgumentException When an id or the limit is malformed.
     * @throws \DomainException When the session is not the active load of that playthrough.
     * @return array{type: string, playthrough_id: string, session_id: string, generation: int, target: ?string, mood: ?string, messages: list<array{id: int, role: string, speaker: ?string, text: string, deletable: bool}>}
     */
    public static function read(object $db, mixed $playthroughId, mixed $sessionId, mixed $limit = null, ?array &$deleteContext = null): array
    {
        if (!is_string($playthroughId) || !is_string($sessionId)
            || preg_match(self::ID_PATTERN, $playthroughId) !== 1 || preg_match(self::ID_PATTERN, $sessionId) !== 1) {
            throw new \InvalidArgumentException('history ids');
        }
        if ($limit !== null && (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT)) {
            throw new \InvalidArgumentException('history limit');
        }
        $session = \Synth\Core\DbManager\Dao\RuntimeSessionDao::current($db)->activeInPlaythrough($sessionId, $playthroughId);
        if (!is_array($session) || $session === []) {
            throw new \DomainException('session not active');
        }
        $generation = intval($session['active_generation']);
        $context = \Synth\Core\DbManager\Dao\RuntimeContextDao::current($db)->newestTarget($sessionId, $generation);
        // Keep the exact snapshot for Delete without exposing identity keys in the history response.
        $deleteContext = $context === null ? null : $context + ['runtime_variant' => $session['runtime_variant']];
        $target = is_array($context) && trim(strval($context['target'] ?? '')) !== '' ? trim(strval($context['target'])) : null;
        $answer = ['type' => 'history.result', 'playthrough_id' => $playthroughId, 'session_id' => $sessionId,
            'generation' => $generation, 'target' => $target, 'mood' => null, 'messages' => []];
        if ($target === null) {
            return $answer;
        }

        $capabilities = is_array($session['capabilities']) ? $session['capabilities'] : (json_decode(strval($session['capabilities']), true) ?: []);
        $event = ['protocol_version' => 2, 'type' => 'context', 'session_id' => $sessionId, 'runtime_variant' => strval($session['runtime_variant']),
            'generation' => $generation, 'context_sequence' => intval($context['snapshot_sequence']), 'capabilities' => $capabilities, 'payload' => []];
        $rows = (new SaveState(new SaveDao($db)))->conversationRows($event, $target, $limit ?? self::DEFAULT_LIMIT);
        $ids = array_map(static fn (array $row): int => intval($row['history_event_id']), $rows);
        $names = ChatPanel::speakerNames(array_values(array_unique(array_filter(
            array_map(static fn (array $row): int => intval($row['speaker_identity_id'] ?? 0), $rows)))));
        $deletable = array_flip(ChatPanel::classify($sessionId, $generation, $playthroughId, $ids)['deletable']);
        foreach (array_reverse($rows) as $row) {
            $id = intval($row['history_event_id']);
            $role = $row['type'] === 'inputtext' ? 'player' : (intval($row['own'] ?? 0) === 1 ? 'npc' : 'other');
            $answer['messages'][] = ['id' => $id, 'role' => $role, 'speaker' => $names[intval($row['speaker_identity_id'] ?? 0)] ?? null,
                'text' => mb_substr(strval($row['data']), 0, self::LINE_CHARS), 'deletable' => isset($deletable[$id])];
        }
        $answer['mood'] = ChatPanel::mood($sessionId, $generation, $target);

        return $answer;
    }
}
