<?php

// Sentence boundaries shared by native conversation and ordinary streamed dialogue.
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

final class ReplySentences
{
    public const FIRST_LINE_MIN_CHARS = 15;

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

    // Return byte offsets before and after the separator so UTF-8 punctuation and closing marks stay intact.
    // The ordinary pipeline protects inline directions and relationship commands until they close.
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
            if ($legacy && (\hasUnclosedSingleAsteriskBlock($sentence) || \synth_relationship_has_open_command($sentence))) {
                continue;
            }
            yield [$end, $offset];
            $start = $offset;
        }
    }

    // The legacy caller slices after the returned byte. Keep its later-line and narration budgets unchanged.
    public static function streamPosition(string $text, int $minimum): int|false
    {
        foreach (self::boundaries($text, false, true) as [$end]) {
            if ($minimum === self::FIRST_LINE_MIN_CHARS) {
                $spoken = trim(\synth_relationship_strip_commands(substr($text, 0, $end)));
                if (mb_strlen($spoken) < $minimum || !preg_match('/[\p{L}\p{N}]/u', $spoken)) continue;
            } elseif ($minimum > 0 && $end - 1 <= $minimum) {
                continue;
            }
            return $end - 1;
        }
        return false;
    }
}
