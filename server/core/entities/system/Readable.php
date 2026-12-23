<?php

// A note, magazine, terminal entry or mod book the player read, copied out of the mapped row, plus the reads and writes of
// readables and companion readings (see ReadableDao). Each read is not stored here: it is a reading_event history row that names
// the readable_id, so it follows the save timeline like any other event.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ReadableDao;
use Synth\Core\Entities\Base\AbstractReadable;

/** One row of core_readable. */
final class Readable extends AbstractReadable
{
    use CopiesMappedEntity;

    // Where a text comes from: a plugin's record, or (nothing writes it yet) text written outside the game.
    public const SOURCE_GAME = 'game';
    public const SOURCE_DYNAMIC = 'dynamic';

    // What an NPC may read aloud: a terminal entry, a shared paper note or a mod book. A magazine is stored but has next to
    // no text, so the NPC comments on it instead; a holotape already speaks and is never stored, only mentioned in history.
    public const READ_ALOUD_KINDS = ['terminal', 'note', 'book'];

    /**
     * Stores a plugin's text, or updates the stored copy, and returns its id. The plugin and its local form id identify it,
     * so the same text is found again whatever the load order; a terminal entry also needs its title, because one terminal
     * holds several entries.
     *
     * @param array<string, mixed> $metadata
     */
    public static function saveGameReadable(string $plugin, string $baseId, string $kind, string $title, string $content,
        array $metadata, ?object $db = null): int
    {
        $key = $plugin.':'.$baseId.($kind === 'terminal' ? '#'.$title : '');

        return ReadableDao::current($db)->save(self::SOURCE_GAME, $key, $plugin, $baseId, $kind, $title, $content, $metadata);
    }

    /** One readable, or null. */
    public static function find(int $id, ?object $db = null): ?self
    {
        $mapped = ReadableDao::current($db)->find($id);

        return $mapped === null ? null : self::copyOf($mapped);
    }

    /**
     * The readables one NPC may read aloud in a playthrough, newest first: the READ_ALOUD_KINDS it saw the player read,
     * united with the notes the player explicitly shared with it ($sharedNotes, from ReadingManager\ReadableNotes, already
     * limited to that NPC and the save's frontier). Both carry the core_history_event id of their newest read or share.
     *
     * @param list<array{id: int, kind: string, title: string, newest: int}> $sharedNotes
     * @return list<array{id: int, kind: string, title: string, newest: int}>
     */
    public static function readBy(string $playthroughId, string $npcName, int $limit, ?object $db = null, array $sharedNotes = []): array
    {
        $read = ReadableDao::current($db)->readBy($playthroughId, '|'.str_replace('|', ' ', trim($npcName)).'|',
            self::READ_ALOUD_KINDS, $limit);
        $all = array_merge($read, $sharedNotes);
        usort($all, static fn (array $a, array $b): int => $b['newest'] <=> $a['newest']);

        return array_slice($all, 0, max(1, $limit));
    }

    /**
     * The kind and title of what the player read while this companion was present but not addressed, newest first.
     *
     * @return list<array{kind: string, title: string}>
     */
    public static function readWith(string $playthroughId, string $npcName, int $limit, ?object $db = null): array
    {
        return ReadableDao::current($db)->readWith($playthroughId, str_replace('|', ' ', trim($npcName)), $limit);
    }

    /**
     * The readable an NPC is reading aloud in a playthrough, or null.
     *
     * @return array{session_id: string, generation: int, reader: string, readable_id: int, content_sha256: string, next_offset: int}|null
     */
    public static function reading(string $playthroughId, ?object $db = null): ?array
    {
        return ReadableDao::current($db)->reading($playthroughId);
    }

    /** Starts or moves the reading of a playthrough. */
    public static function saveReading(string $playthroughId, string $sessionId, int $generation, string $reader, int $readableId,
        string $contentSha256, int $nextOffset, ?object $db = null, int $sinceComment = 0, int $autoPassages = 0): void
    {
        ReadableDao::current($db)->saveReading($playthroughId, $sessionId, $generation, $reader, $readableId, $contentSha256, $nextOffset,
            $sinceComment, $autoPassages);
    }

    /** Records the reader's remark on the exact reading position it was made at. */
    public static function resetReadingComments(string $playthroughId, string $sessionId, int $generation, string $reader,
        int $readableId, int $nextOffset, ?object $db = null): void
    {
        ReadableDao::current($db)->resetCommentCount($playthroughId, $sessionId, $generation, $reader, $readableId, $nextOffset);
    }

    /** Ends the reading of a playthrough. */
    public static function clearReading(string $playthroughId, ?object $db = null): void
    {
        ReadableDao::current($db)->clearReading($playthroughId);
    }

    public function id(): int
    {
        return (int) $this->id;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function content(): string
    {
        return $this->content;
    }
}
