<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\Entities\System\ChatPanel;

/**
 * The player's scene note from the in-game chat panel (P48): one short note per playthrough shown in the
 * `<scene_notes>` section, next to the rolemaster's scene notes, until the player clears it or it expires. Saving replaces
 * the previous note. Reads and writes need the active load of the named playthrough, with an acknowledged context.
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
     * @throws \InvalidArgumentException When an id, generation, type or text is malformed.
     * @throws \DomainException When the session is not the active load of that playthrough.
     * @return array{type: string, text: ?string, expires_in: int}
     */
    public static function handle(object $db, array $input, int $now): array
    {
        $playthroughId = $input['playthrough_id'] ?? null;
        $sessionId = $input['session_id'] ?? null;
        $generation = $input['generation'] ?? null;
        $contextRequestId = $input['context_request_id'] ?? null;
        if (!is_string($contextRequestId) || preg_match(self::ID_PATTERN, $contextRequestId) !== 1
            || !is_string($playthroughId) || !is_string($sessionId)
            || preg_match(self::ID_PATTERN, $playthroughId) !== 1 || preg_match(self::ID_PATTERN, $sessionId) !== 1) {
            throw new \InvalidArgumentException('scene note ids');
        }
        $type = $input['type'] ?? null;
        $expected = ['type', 'playthrough_id', 'session_id', 'generation', 'context_request_id'];
        if ($type === 'scene.note.save') $expected[] = 'text';
        if (!is_int($generation) || $generation < 1 || $generation > 9007199254740991
            || !in_array($type, ['scene.note.read', 'scene.note.save', 'scene.note.clear'], true)
            || array_diff(array_keys($input), $expected) !== [] || count($input) !== count($expected)) {
            throw new \InvalidArgumentException('scene note request');
        }
        $text = $type === 'scene.note.save' ? self::clean($input['text']) : null;
        $note = ChatPanel::playerNote($db, $sessionId, $generation, $playthroughId, $contextRequestId,
            $now, $type !== 'scene.note.read', $text, self::TTL_SECONDS);
        if ($type === 'scene.note.save') {
            \Logger::info('[scene_note] saved playthrough=' . $playthroughId . ' chars=' . mb_strlen($text));
        } elseif ($type === 'scene.note.clear') {
            \Logger::info('[scene_note] cleared playthrough=' . $playthroughId);
        }

        return ['type' => 'scene.note', 'text' => $note['text'] ?? null, 'expires_in' => $note === null ? 0 : max(0, $note['expires_at'] - $now)];
    }

    // Only an admitted v2 turn names a frozen capture. Global notes have no verifiable cast while spectating.
    public static function promptSection(array $event, int $now): string
    {
        $session = $event['session_id'] ?? null;
        $generation = $event['generation'] ?? null;
        $sequence = $event['context_sequence'] ?? null;
        $bound = ($event['protocol_version'] ?? null) === 2 && is_string($session) && preg_match(self::ID_PATTERN, $session) === 1
            && is_int($generation) && $generation > 0 && is_int($sequence) && $sequence > 0;
        $notes = ChatPanel::liveSceneNotes($now, $bound ? $session : '', $bound ? $generation : 0, $bound ? $sequence : 0,
            !Spectator::npcTurn() && !Spectator::enabled(\Synth\Bootstrap::db()));

        return $notes === [] ? '' : "\n<scene_notes>\n# SCENE NOTES \n## ".implode('.', $notes).'</scene_notes>';
    }

    // One line of plain text: control characters become spaces and angle brackets are dropped, so the note can neither
    // close the prompt section it sits in nor open another.
    private static function clean(mixed $text): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_CHARS) throw new \InvalidArgumentException('scene note text');
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace(['<', '>'], '', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text))));
        if ($text === '' || mb_strlen($text) > self::MAX_CHARS) throw new \InvalidArgumentException('scene note text');

        return $text;
    }
}
