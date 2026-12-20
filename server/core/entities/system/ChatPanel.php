<?php

// The in-game chat panel's view of saved rows (P48): speaker names of history lines, the single-line history delete, the
// addressed NPC's latest mood and the player's scene note. No mapped row.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\RuntimeContextDao;
use Synth\Core\DbManager\Dao\SaveDao;
use Synth\Core\DbManager\Dao\ChatPanelDao;

/** History lines, moods and the scene note behind the in-game chat panel. */
final class ChatPanel
{
    // A draft needs the exact acknowledged player and target, never the latest actor by name.
    public static function suggestionContext(object $db, array $request): ?array {
        return RuntimeContextDao::current($db)->payload(
            $request['session_id'], $request['generation'], $request['context_sequence']
        );
    }

    // Reuse the saved-ancestry reader with the dialogue manager's delivery states.
    public static function suggestionHistory(object $db, array $event, string $target, array $states, int $limit): array {
        return (new SaveDao($db))->conversationRows($event, $target, $states, $limit);
    }

    /** @param list<int> $ids @return array<int, string> */
    public static function speakerNames(array $ids): array
    {
        return ChatPanelDao::current()->speakerNames($ids);
    }

    /** @param list<int> $ids @return array{deletable: list<int>, kept: array<int, string>, absent: list<int>} */
    public static function classify(string $sessionId, int $generation, string $playthroughId, array $ids): array
    {
        return ChatPanelDao::current()->classify($sessionId, $generation, $playthroughId, $ids);
    }

    /** @param list<int> $ids @return array{deleted: list<int>, kept: array<int, string>, absent: list<int>} */
    public static function deleteEvents(string $sessionId, int $generation, string $playthroughId, array $ids, ?array $context): array
    {
        return ChatPanelDao::current()->deleteEvents($sessionId, $generation, $playthroughId, $ids, $context);
    }

    /** Read the panel on the same session as the offer or deletion. */
    public static function recentDelete(object $db, array $request, \Closure $read): array
    {
        return ChatPanelDao::current($db)->recentDelete($request, $read);
    }

    public static function recordMood(string $sessionId, int $generation, string $name, string $mood): void
    {
        ChatPanelDao::current()->recordMood($sessionId, $generation, $name, $mood);
    }

    public static function mood(string $sessionId, int $generation, string $name): ?string
    {
        return ChatPanelDao::current()->mood($sessionId, $generation, $name);
    }

    /** @return array{text: string, expires_at: int}|null */
    public static function playerNote(object $db, string $sessionId, int $generation, string $playthroughId, string $contextRequestId,
        int $now, bool $replace, ?string $text, int $ttl): ?array
    {
        return ChatPanelDao::current($db)->playerNote($sessionId, $generation, $playthroughId, $contextRequestId,
            $now, $replace, $text, $ttl);
    }

    /** @return list<string> */
    public static function liveSceneNotes(int $now, string $sessionId, int $generation, int $sequence, bool $includeGlobal = true): array
    {
        return ChatPanelDao::current()->liveSceneNotes($now, $sessionId, $generation, $sequence, $includeGlobal);
    }
}
