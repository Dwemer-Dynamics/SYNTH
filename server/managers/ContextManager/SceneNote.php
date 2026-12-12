<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\Entities\System\ChatPanel;

/**
 * The player's scene note from the in-game chat panel (P48): one short note that every NPC prompt shows in its
 * `<scene_notes>` section, next to the rolemaster's scene notes, until the player clears it or it expires. Saving replaces
 * the previous note. Reads and writes need the active load of the named playthrough, as the history read does.
 */
final class SceneNote
{
    public const MAX_CHARS = 500;
    /** A note lasts one play session's scene: an hour of real time. */
    public const TTL_SECONDS = 3600;
    private const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';

    /**
     * Answers one scene note request: `scene.note.read`, `scene.note.save` (with `text`) or `scene.note.clear`.
     *
     * @param object $db The legacy sql session.
     * @throws \InvalidArgumentException When an id, the type or the text is malformed.
     * @throws \DomainException When the session is not the active load of that playthrough.
     * @return array{type: string, text: ?string, expires_in: int}
     */
    public static function handle(object $db, array $input, int $now): array
    {
        $playthroughId = $input['playthrough_id'] ?? null;
        $sessionId = $input['session_id'] ?? null;
        if (!is_string($playthroughId) || !is_string($sessionId)
            || preg_match(self::ID_PATTERN, $playthroughId) !== 1 || preg_match(self::ID_PATTERN, $sessionId) !== 1) {
            throw new \InvalidArgumentException('scene note ids');
        }
        $type = $input['type'] ?? null;
        $expected = $type === 'scene.note.save' ? ['type', 'playthrough_id', 'session_id', 'text'] : ['type', 'playthrough_id', 'session_id'];
        if (!in_array($type, ['scene.note.read', 'scene.note.save', 'scene.note.clear'], true) || array_diff(array_keys($input), $expected) !== []
            || count($input) !== count($expected)) {
            throw new \InvalidArgumentException('scene note request');
        }
        $session = \Synth\Core\DbManager\Dao\RuntimeSessionDao::current($db)->activeInPlaythrough($sessionId, $playthroughId);
        if (!is_array($session) || $session === []) {
            throw new \DomainException('session not active');
        }

        if ($type === 'scene.note.save') {
            $text = self::clean($input['text']);
            ChatPanel::replacePlayerNote($text, $now, self::TTL_SECONDS);
            \Logger::info('[scene_note] saved playthrough=' . $playthroughId . ' chars=' . mb_strlen($text));
        } elseif ($type === 'scene.note.clear') {
            ChatPanel::replacePlayerNote(null, $now, self::TTL_SECONDS);
            \Logger::info('[scene_note] cleared playthrough=' . $playthroughId);
        }
        $note = ChatPanel::playerNote($now);

        return ['type' => 'scene.note', 'text' => $note['text'] ?? null, 'expires_in' => $note === null ? 0 : max(0, $note['expires_at'] - $now)];
    }

    // One line of plain text: control characters become spaces and angle brackets are dropped, so the note can neither
    // close the prompt section it sits in nor open another.
    private static function clean(mixed $text): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) throw new \InvalidArgumentException('scene note text');
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace(['<', '>'], '', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text))));
        if ($text === '' || mb_strlen($text) > self::MAX_CHARS) throw new \InvalidArgumentException('scene note text');

        return $text;
    }
}
