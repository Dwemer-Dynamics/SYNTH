<?php

// Sentence boundaries shared by native conversation and ordinary streamed dialogue.
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

final class ReplySentences
{
    public const FIRST_LINE_MIN_CHARS = 15;
    public const LATER_LINE_MIN_CHARS = 120;
    public const MAX_SENTENCE_CHARS = 200;
    public const MIN_CUT_CHARS = 30;

    // Punctuation inside a sentence where a clause cut sounds natural (CHIM 4 ReplyChunker parity).
    // Allow unspaced em/en-dashes alongside spaced commas/semicolons/colons and CJK/Arabic equivalents.
    private const CLAUSE_MARK = '/[,;:\x{060C}\x{061B}](?=\s)|[\x{2014}\x{2013}\x{3001}\x{FF0C}\x{FF1B}\x{FF1A}]/u';

    // Match only the separator after a sentence. A following word confirms that the last sentence
    // has ended, even when the provider splits the punctuation, closing quotes and spaces across deltas.
    private const WIDE_ENDS = '。｡！？';
    private const ARABIC_ENDS = '\x{061F}\x{06D4}';
    private const ENDS = '.!?…।॥' . self::WIDE_ENDS . self::ARABIC_ENDS;
    private const CLOSERS = '"\'»”’)\]」』】》〉〕〗〙）］｝＂＇';
    private const SEPARATOR = '/(?:[' . self::ENDS . '][' . self::CLOSERS . ']*\K\s++'
        // Wide marks can end a sentence without a space, except before a Japanese quoting particle.
        . '|[' . self::WIDE_ENDS . '][' . self::ENDS . self::CLOSERS . ']*+\K(?!(?<=[' . self::CLOSERS . '])[とっ])'
        . '|[' . self::ARABIC_ENDS . '][' . self::CLOSERS . ']*+\K(?=\p{Arabic})(?=\p{L}))';
    private const SENTENCE_BREAK = self::SEPARATOR . '(?=[^\s\p{L}\p{N}]*+[\p{L}\p{N}])/u';
    private const WORD_START = '(?:^|[\s(\["\'«“‘])';
    private const ABBREVIATION = '/' . self::WORD_START . '(?:(?:\p{Lu}\.)+|z\.\s?B\.'
        . '|(?:Mr|Mrs|Ms|Dr|Dra|St|Sr|Sra|Jr|Mt|Prof|Gen|Capt|Lt|Sgt|Col|Rev|e\.g|i\.e)\.)\z/u';

    // An ellipsis or "etc." before a lowercase word is a pause. Titles and initials belong to the next word.
    // For "z. B." defer the decision if only the B has arrived.
    private static function continuesSentence(string $before, string $buffer, int $next, bool $final): bool
    {
        if (preg_match('/(?:\.\.\.|…|' . self::WORD_START . 'etc\.)\z/u', $before)
            && preg_match('/\G\p{Ll}/u', $buffer, $match, 0, $next)) {
            return true;
        }
        if (preg_match(self::ABBREVIATION, $before)) return true;
        return preg_match('/' . self::WORD_START . 'z\.\z/u', $before)
            && (substr($buffer, $next, 2) === 'B.' || (!$final && substr($buffer, $next) === 'B'));
    }

    // A provider update can stop after the next opening quote. Wait for a word to confirm
    // the split, but only if both sides still fit. The final line is checked again at emission.
    public static function pendingBoundaryFits(string $buffer, int $limit): bool
    {
        // The abbreviation check also holds a trailing B until the next character arrives.
        if (!preg_match(self::SEPARATOR . '(?=[^\s\p{L}\p{N}]*+\z)/u', $buffer, $match, PREG_OFFSET_CAPTURE)
            && !preg_match('/' . self::WORD_START . 'z\.\K\s++(?=B\z)/u', $buffer, $match, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        [$space, $end] = $match[0];
        return mb_strlen(trim(substr($buffer, 0, $end))) <= $limit
            && mb_strlen(substr($buffer, $end + strlen($space))) <= $limit;
    }

    /**
     * Returns the byte offset just after the best clause punctuation mark (,;:—– and CJK/Arabic equivalents)
     * in a sentence exceeding $maxChars (default 200), never leaving fewer than $minCutChars (default 30) before
     * the cut, and requiring at least one word character after it (CHIM 4 ReplyChunker::findCut() parity).
     */
    public static function clauseCutPosition(
        string $sentence,
        string $buffer = '',
        int $maxChars = self::MAX_SENTENCE_CHARS,
        int $minCutChars = self::MIN_CUT_CHARS,
        bool $legacy = false
    ): ?int {
        $tailSource = $buffer === '' ? $sentence : $buffer;
        if (preg_match_all(self::CLAUSE_MARK, $sentence, $marks, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }
        $best = null;
        foreach ($marks[0] as [$mark, $offset]) {
            $end = $offset + strlen($mark);
            $prefix = substr($sentence, 0, $end);
            if ($legacy && function_exists('hasUnclosedSingleAsteriskBlock') && \hasUnclosedSingleAsteriskBlock($prefix)) {
                continue;
            }
            $characters = mb_strlen($prefix, 'UTF-8');
            if ($characters > $maxChars) {
                if ($best === null && $characters >= $minCutChars) {
                    $best = $end;
                }
                break;
            }
            if ($characters >= $minCutChars) {
                $best = $end;
            }
        }
        if ($best === null || preg_match('/[\p{L}\p{N}]/u', substr($tailSource, $best)) !== 1) {
            return null;
        }
        return $best;
    }

    // Return byte offsets before and after the separator so UTF-8 punctuation and closing marks stay intact.
    // The ordinary pipeline protects inline directions until they close.
    public static function boundaries(string $text, bool $final, bool $legacy = false): \Generator
    {
        $offset = 0;
        $start = 0;
        while (preg_match(self::SENTENCE_BREAK, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$space, $end] = $match[0];
            $offset = $end + strlen($space);
            $sentence = trim(substr($text, $start, $end - $start));
            if ($space !== '' && self::continuesSentence($sentence, $text, $offset, $final)) continue;
            if (!preg_match('/[\p{L}\p{N}]/u', $sentence)) continue;
            if ($legacy && function_exists('hasUnclosedSingleAsteriskBlock') && \hasUnclosedSingleAsteriskBlock($sentence)) {
                continue;
            }
            yield [$end, $offset];
            $start = $offset;
        }
    }

    // The legacy caller slices after the returned byte. Uses 15 first-line min, 120 later-line min,
    // and falls back to a >=30-char clause cut when a sentence exceeds 200 chars (CHIM 4 parity).
    public static function streamPosition(string $text, int $minimum): int|false
    {
        $effectiveMin = $minimum === self::FIRST_LINE_MIN_CHARS
            ? self::FIRST_LINE_MIN_CHARS
            : ($minimum > 0 ? max($minimum, self::LATER_LINE_MIN_CHARS) : 0);
        foreach (self::boundaries($text, false, true) as [$end]) {
            $spoken = trim(substr($text, 0, $end));
            if ($effectiveMin > 0 && (mb_strlen($spoken, 'UTF-8') < $effectiveMin || !preg_match('/[\p{L}\p{N}]/u', $spoken))) {
                continue;
            }
            return $end - 1;
        }
        if (mb_strlen(trim($text), 'UTF-8') > self::MAX_SENTENCE_CHARS) {
            $cut = self::clauseCutPosition($text, $text, self::MAX_SENTENCE_CHARS, self::MIN_CUT_CHARS, true);
            if ($cut !== null && $cut > 0) {
                return $cut - 1;
            }
        }
        return false;
    }
}
