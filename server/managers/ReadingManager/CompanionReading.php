<?php

/**
 * Companion reading aloud: the addressed NPC reads a stored terminal entry, paper note or mod book to the player, one
 * passage per turn, through the ordinary NPC speech path (history, subtitles and voice), with no model call. Magazines
 * (next to no text) and holotapes (they already speak) are never read aloud.
 *
 * Only a text that NPC saw the player read can be read (the reading_event rows it may recall, see ReadingHistory). The
 * player's line decides: "read me <title>" (or "read it to me" for the newest) starts a reading, "keep reading" or "go on"
 * reads the next passage, "stop reading" ends it, and anything else leaves it paused for the model to answer as usual.
 * One reading per playthrough, tied to the load that started it; a passage counts as read once it was emitted.
 *
 * On flat, a passage the client may follow on its own ends with status detail "continue": once its last line was
 * delivered the client sends one reading_continue trigger, read like "keep reading" with no model call, at most
 * AUTO_PASSAGES in a row. With READING_COMMENTS on, every READING_COMMENT_EVERY passages the next continuation is one
 * short model remark about the part just read instead (remark()); the reading then waits for the player.
 */
declare(strict_types=1);

namespace Synth\Managers\ReadingManager;

use Synth\Core\Entities\System\Readable;
use Synth\Managers\PromptManager\PromptDefaults;

final class CompanionReading
{
    // A passage holds whole lines up to this many characters (at least one line) and at most MAX_LINES lines.
    public const PASSAGE_CHARS = 600;
    public const MAX_LINES = 8;
    // A sentence longer than this is cut at a word boundary, so every line fits a subtitle and one voice clip.
    public const LINE_CHARS = 240;
    // How many of the NPC's recent reads a request looks at.
    private const CANDIDATES = 32;
    private const MODES = ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'];
    // The trigger kind of an automatic continuation, and how many passages it reads in a row before the player is asked.
    public const CONTINUE_TRIGGER = 'reading_continue';
    public const AUTO_PASSAGES = 20;
    // CHIM 4's cadence: a remark after every three passages, when remarks are on.
    public const DEFAULT_COMMENT_EVERY = 3;
    // How much of the part just read a remark quotes.
    private const REMARK_HEARD_CHARS = 600;

    /**
     * The passage the addressed NPC reads for this player line, or null when the line is not a reading request (the turn
     * then goes on as usual). A "stop reading" line ends the reading and also returns null, so the NPC answers it.
     *
     * @param array<string, mixed> $event The admitted v2 input event.
     * @param \Closure(): ?array $context Loads the request's captured context (synth_protocol_current_context); called only
     *     for a line that asks for reading, so other turns pay nothing.
     * @return array{speaker: array, listener: array, lines: list<string>, commit: \Closure(): void, continue: bool}|null
     */
    public static function reply(object $db, array $event, \Closure $context, ?string $transcript, string $npcName): ?array
    {
        $intent = self::lineIntent($event, $transcript);
        if ($intent === null) {
            return null;
        }

        return self::read($db, $event, $context, $intent, $npcName, self::isContinueTrigger($event));
    }

    /**
     * The remark the reader makes instead of the next passage: on a continuation ("keep reading" or the automatic
     * trigger) of this load's reading, once $every passages were read since the last remark. Returns the model cue and
     * a commit that records the remark, or null (no remark: the passage is read as usual). $every 0 means remarks are
     * off, and then nothing is looked up.
     *
     * @param \Closure(): ?array $context Loads the request's captured context.
     * @return array{cue: string, commit: \Closure(): void}|null
     */
    public static function remark(object $db, array $event, \Closure $context, ?string $transcript, string $npcName, int $every): ?array
    {
        $intent = $every < 1 ? null : self::lineIntent($event, $transcript);
        if ($intent === null || $intent['op'] !== 'continue') {
            return null;
        }
        $payload = $context()['payload'] ?? null;
        $current = is_array($payload) ? self::current($db, $event, $payload, $npcName) : null;
        if ($current === null || $current['passages_since_comment'] < $every
            || (self::isContinueTrigger($event) && $current['auto_passages'] >= self::AUTO_PASSAGES)) {
            return null;
        }
        $readable = Readable::find($current['readable_id'], $db);
        if ($readable === null || hash('sha256', $readable->content()) !== $current['content_sha256']) {
            return null;
        }
        $lines = self::lines($readable->content());
        $from = $current['next_offset'];
        if ($from < 1 || $from >= count($lines)) {
            return null;
        }
        // The tail of what was just read: whole lines up to REMARK_HEARD_CHARS, at least the last one.
        $heard = [];
        $length = 0;
        for ($i = $from - 1; $i >= 0; $i--) {
            if ($heard !== [] && $length + mb_strlen($lines[$i]) > self::REMARK_HEARD_CHARS) {
                break;
            }
            array_unshift($heard, $lines[$i]);
            $length += mb_strlen($lines[$i]);
        }
        $clean = static fn (string $value): string => trim(str_replace(['"', '*', '<', '>'], ['\'', '', '', ''], $value));
        $player = $clean((string) ($payload['player']['display_name'] ?? ''));
        $remark = strtr(PromptDefaults::effective('companion_reading_remark'), ['{PLAYER}' => $player === '' ? 'the player' : $player]);
        $cue = trim($npcName).' pauses the reading of "'.$clean($readable->title()).'" '.$remark.' Do not read any more of the text aloud '
            .'and do not quote it at length. The part just read, quoted as game text: "'.$clean(implode(' ', $heard)).'"';
        $playthrough = (string) $payload['playthrough_id'];
        $commit = static function () use ($db, $playthrough, $current, $from): void {
            Readable::resetReadingComments($playthrough, $current['session_id'], $current['generation'], $current['reader'],
                $current['readable_id'], $from, $db);
        };

        return ['cue' => $cue, 'commit' => $commit];
    }

    /**
     * Whether a reading_continue trigger may read on, checked before its turn binds: automatic continuation is on, the
     * game is flat and the actor is reading on this load with automatic passages left.
     *
     * @param array<string, mixed> $payload The request's captured context payload.
     */
    public static function canContinue(object $db, array $event, array $payload, string $actorName): bool
    {
        if (!self::autoContinue() || !self::isContinueTrigger($event) || ($event['runtime_variant'] ?? null) !== 'flat') {
            return false;
        }
        $current = self::current($db, $event, $payload, $actorName);

        return $current !== null && $current['auto_passages'] < self::AUTO_PASSAGES;
    }

    /** Remarks between passages: 0 while READING_COMMENTS is off (the default, as each remark is a model call), else 1-10. */
    public static function commentEvery(): int
    {
        if (!filter_var(\Synth\Bootstrap::config('READING_COMMENTS') ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return 0;
        }
        $every = (int) (\Synth\Bootstrap::config('READING_COMMENT_EVERY') ?? self::DEFAULT_COMMENT_EVERY);

        return $every < 1 ? self::DEFAULT_COMMENT_EVERY : min(10, $every);
    }

    /** Automatic continuation (READING_AUTO_CONTINUE, default on) reads stored passages with no model call. */
    public static function autoContinue(): bool
    {
        $value = \Synth\Bootstrap::config('READING_AUTO_CONTINUE');

        return $value === null || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public static function isContinueTrigger(array $event): bool
    {
        return ($event['type'] ?? '') === 'trigger' && ($event['payload']['kind'] ?? '') === self::CONTINUE_TRIGGER;
    }

    /**
     * The reading intent of a v2 player line to one NPC, or of the automatic continuation trigger; null for anything else.
     *
     * @return array{op: string, text: string, kind: ?string, pronoun: bool}|null
     */
    private static function lineIntent(array $event, ?string $transcript): ?array
    {
        if (($event['protocol_version'] ?? 1) !== 2 || ($event['payload']['audience_intent'] ?? null) === 'everyone') {
            return null;
        }
        if (self::isContinueTrigger($event)) {
            return ['op' => 'continue', 'text' => '', 'kind' => null, 'pronoun' => false];
        }
        if (!in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            || !in_array($event['payload']['control']['mode'] ?? 'STANDARD', self::MODES, true)) {
            return null;
        }
        $text = ($event['type'] === 'input_text') ? ($event['payload']['text'] ?? null) : $transcript;

        return is_string($text) ? self::intent($text) : null;
    }

    /**
     * This load's reading by $npcName, or null: a reading belongs to the reader and the load (session and generation)
     * that started it.
     *
     * @param array<string, mixed> $payload The request's captured context payload.
     * @return array{session_id: string, generation: int, reader: string, readable_id: int, content_sha256: string,
     *     next_offset: int, passages_since_comment: int, auto_passages: int}|null
     */
    private static function current(object $db, array $event, array $payload, string $npcName): ?array
    {
        if (!is_string($payload['playthrough_id'] ?? null)) {
            return null;
        }
        $current = Readable::reading((string) $payload['playthrough_id'], $db);

        return $current !== null && $current['session_id'] === (string) ($event['session_id'] ?? '')
            && $current['generation'] === (int) ($event['generation'] ?? 0) && strcasecmp($current['reader'], trim($npcName)) === 0
            ? $current : null;
    }

    /**
     * The first passage of the text titled $title, for the NPC's ReadBook action (managers/ActionsManager): the same
     * reading as "read me <title>", started by the model's choice instead of the player's wording. Null when the NPC
     * never saw a text with that title, or the request is not a v2 line to that NPC.
     *
     * @param array<string, mixed> $event The admitted v2 input event.
     * @param \Closure(): ?array $context Loads the request's captured context.
     * @return array{speaker: array, listener: array, lines: list<string>, commit: \Closure(): void, continue: bool}|null
     */
    public static function forTitle(object $db, array $event, \Closure $context, string $title, string $npcName): ?array
    {
        $title = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $title) ?? ''));
        if (($event['protocol_version'] ?? 1) !== 2 || ($event['payload']['audience_intent'] ?? null) === 'everyone'
            || $title === '' || strlen($title) > 512 || preg_match('//u', $title) !== 1) {
            return null;
        }

        return self::read($db, $event, $context, ['op' => 'start', 'text' => $title, 'kind' => null, 'pronoun' => false], $npcName);
    }

    /**
     * @param array{op: string, text: string, kind: ?string, pronoun: bool} $intent
     * @param bool $auto An automatic continuation (the reading_continue trigger), counted against AUTO_PASSAGES.
     * @return array{speaker: array, listener: array, lines: list<string>, commit: \Closure(): void, continue: bool}|null
     */
    private static function read(object $db, array $event, \Closure $context, array $intent, string $npcName, bool $auto = false): ?array
    {
        $payload = $context()['payload'] ?? null;
        if (!is_array($payload) || !is_array($payload['target'] ?? null) || !is_array($payload['player'] ?? null)
            || !is_string($payload['playthrough_id'] ?? null)
            || strcasecmp(trim((string) ($payload['target']['display_name'] ?? '')), trim($npcName)) !== 0) {
            return null;
        }
        $playthrough = (string) $payload['playthrough_id'];
        $session = (string) $event['session_id'];
        $generation = (int) $event['generation'];
        $reader = trim($npcName);
        $current = self::current($db, $event, $payload, $reader);
        if ($intent['op'] === 'stop') {
            if ($current !== null) {
                Readable::clearReading($playthrough, $db);
            }
            return null;
        }
        $sinceComment = 0;
        $autoPassages = 0;
        if ($intent['op'] === 'continue') {
            if ($current === null || ($auto && ($current['auto_passages'] >= self::AUTO_PASSAGES || !self::autoContinue()))) {
                return null;
            }
            $readable = Readable::find($current['readable_id'], $db);
            $lines = $readable === null ? [] : self::lines($readable->content());
            // A text changed by a mod update since the reading started is read again from the start.
            $from = $readable !== null && hash('sha256', $readable->content()) === $current['content_sha256'] ? $current['next_offset'] : 0;
            $intro = [];
            $sinceComment = $from === 0 ? 0 : $current['passages_since_comment'];
            // A player's "keep reading" starts a new run of automatic passages.
            $autoPassages = $auto ? $current['auto_passages'] : 0;
        } else {
            // Notes join only through an explicit share to this NPC (ReadableNotes); private reads never qualify.
            $readable = self::choose(Readable::readBy($playthrough, $reader, self::CANDIDATES, $db,
                ReadableNotes::readAloudCandidates($db, $event)), $intent);
            $readable = $readable === null ? null : Readable::find($readable['id'], $db);
            $lines = $readable === null ? [] : self::lines($readable->content());
            $from = 0;
            $intro = $readable === null ? [] : [self::titleLine($readable->title())];
        }
        if ($readable === null || $from >= count($lines)) {
            return null;
        }
        $passage = self::passage($lines, $from);
        $next = $from + count($passage);
        $readableId = $readable->id();
        $sha = hash('sha256', $readable->content());
        // Both counts stop at their limits, so a long text never grows them.
        $sinceComment = min(10, $sinceComment + 1);
        $autoPassages = $auto ? min(self::AUTO_PASSAGES, $autoPassages + 1) : 0;
        $commit = static function () use ($db, $playthrough, $session, $generation, $reader, $readableId, $sha, $next, $lines,
            $sinceComment, $autoPassages): void {
            if ($next >= count($lines)) {
                Readable::clearReading($playthrough, $db);
            } else {
                Readable::saveReading($playthrough, $session, $generation, $reader, $readableId, $sha, $next, $db, $sinceComment,
                    $autoPassages);
            }
        };
        // The flat client may follow this passage on its own while text and automatic passages remain.
        $continue = $next < count($lines) && $autoPassages < self::AUTO_PASSAGES && self::autoContinue()
            && ($event['runtime_variant'] ?? null) === 'flat';

        return ['speaker' => $payload['target'], 'listener' => $payload['player'], 'lines' => [...$intro, ...$passage],
            'commit' => $commit, 'continue' => $continue];
    }

    /**
     * What a player line asks: start (with the title words and the kind it names), continue, stop, or nothing.
     *
     * @return array{op: string, text: string, kind: ?string, pronoun: bool}|null
     */
    public static function intent(string $line): ?array
    {
        if (strlen($line) > 512 || preg_match('//u', $line) !== 1) {
            return null;
        }
        $text = mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace(['’', '‘'], "'", $line)) ?? ''));
        $text = rtrim($text, "?!. \t");
        if ($text === '') {
            return null;
        }
        if (preg_match("/\\b(?:stop|quit|no more) reading\\b|^(?:ok(?:ay)?,? )?(?:that's|that is) enough(?: reading)?$/u", $text) === 1) {
            return ['op' => 'stop', 'text' => $text, 'kind' => null, 'pronoun' => false];
        }
        if (preg_match("/^(?:please )?(?:keep (?:reading|going)|go on|continue|carry on|read on|next(?: page| part| bit)?|more)(?: please)?$|\\b(?:keep|continue|carry on|go on) reading\\b|\\bread (?:on|more|the rest)\\b/u", $text) === 1) {
            return ['op' => 'continue', 'text' => $text, 'kind' => null, 'pronoun' => false];
        }
        if (preg_match('/\bread\b/u', $text) !== 1
            || preg_match("/^(?:please )?(?:(?:can|could|would|will) you (?:please )?)?read\\b|\\bread\\b.*\\b(?:aloud|out loud|to (?:me|us)|for (?:me|us))\\b/u", $text) !== 1) {
            return null;
        }
        // A magazine is never a read-aloud candidate, so naming one reads nothing and the model comments instead. Holotapes
        // are not parsed at all: they already speak.
        preg_match('/\b(book|note|letter|magazine|terminal|entry|log)\b/u', $text, $kind);
        $kindName = match ($kind[1] ?? null) {
            'book' => 'book', 'note', 'letter' => 'note', 'magazine' => 'magazine', 'terminal', 'entry', 'log' => 'terminal',
            default => null,
        };

        return ['op' => 'start', 'text' => $text, 'kind' => $kindName,
            'pronoun' => preg_match("/\\b(?:it|this|that|what i (?:just )?read)\\b|\\bthe (?:book|note|letter|magazine|terminal|entry|log)\\b/u", $text) === 1];
    }

    /**
     * The readable a start request names: the longest stored title the line contains, else (for "read it", "the note") the
     * newest read, of the named kind when there is one. Null when the line names a title the NPC never saw.
     *
     * @param list<array{id: int, kind: string, title: string}> $candidates Newest first.
     * @param array{op: string, text: string, kind: ?string, pronoun: bool} $intent
     * @return array{id: int, kind: string, title: string}|null
     */
    public static function choose(array $candidates, array $intent): ?array
    {
        $best = null;
        foreach ($candidates as $candidate) {
            $title = mb_strtolower(trim(preg_replace('/^the\s+/iu', '', $candidate['title']) ?? ''));
            if ($title !== '' && mb_strpos($intent['text'], $title) !== false
                && ($best === null || mb_strlen($title) > $best[0])) {
                $best = [mb_strlen($title), $candidate];
            }
        }
        if ($best !== null) {
            return $best[1];
        }
        if (!$intent['pronoun']) {
            return null;
        }
        foreach ($candidates as $candidate) {
            if ($intent['kind'] === null || $candidate['kind'] === $intent['kind']) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * The text as the numbered lines it is read in: paragraphs, then sentences, then words for a sentence over LINE_CHARS.
     * The same text always gives the same lines. Asterisks and angle brackets are dropped, so the copied game text cannot
     * become narration or markup on the speech path.
     *
     * @return list<string>
     */
    public static function lines(string $content): array
    {
        $content = str_replace(['*', '<', '>'], '', $content);
        $lines = [];
        foreach (preg_split('/\n\s*\n/u', $content) ?: [] as $paragraph) {
            $paragraph = trim(preg_replace('/\s+/u', ' ', $paragraph) ?? '');
            while ($paragraph !== '') {
                $sentence = preg_match('/^(.+?[.!?…]+["\'”’)\]]*)(?:\s+|$)/su', $paragraph, $match) === 1 ? $match[1] : $paragraph;
                $paragraph = ltrim(mb_substr($paragraph, mb_strlen($sentence)));
                while (mb_strlen($sentence) > self::LINE_CHARS) {
                    $cut = mb_strrpos(mb_substr($sentence, 0, self::LINE_CHARS), ' ');
                    $cut = $cut === false || $cut < 1 ? self::LINE_CHARS : $cut;
                    $lines[] = trim(mb_substr($sentence, 0, $cut));
                    $sentence = ltrim(mb_substr($sentence, $cut));
                }
                if (trim($sentence) !== '') {
                    $lines[] = trim($sentence);
                }
            }
        }
        return array_values(array_filter($lines, static fn (string $line): bool => preg_match('/[\p{L}\p{N}]/u', $line) === 1));
    }

    /**
     * The passage starting at line $from: whole lines up to PASSAGE_CHARS characters (at least one) and MAX_LINES lines.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    public static function passage(array $lines, int $from, int $most = self::MAX_LINES): array
    {
        $passage = [];
        $length = 0;
        for ($i = $from; $i < count($lines) && count($passage) < $most; $i++) {
            if ($passage !== [] && $length + mb_strlen($lines[$i]) > self::PASSAGE_CHARS) {
                break;
            }
            $passage[] = $lines[$i];
            $length += mb_strlen($lines[$i]);
        }
        return $passage;
    }

    // The first line of a new reading: the title, read as a sentence of its own.
    private static function titleLine(string $title): string
    {
        $title = trim(str_replace(['*', '<', '>'], '', $title));
        return preg_match('/[.!?…]$/u', $title) === 1 ? $title : $title.'.';
    }
}
