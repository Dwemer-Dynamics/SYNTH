<?php

declare(strict_types=1);

namespace Synth\Drivers\Llm\Logging;

use Synth\Managers\PrivateThoughts\PrivateThoughts;

/**
 * Keeps an NPC's private thought out of the server's file logs (managers/PrivateThoughts).
 *
 * File logs (context_sent_to_llm.log, output_from_llm.log, debugStream.log and their fast variants) are plain text anyone
 * with the log folder can read and share, so they never hold a thought. The database request log (core_llm_request_log,
 * LoggedLegacyConnector) keeps the reply as the provider sent it, for replay and for the owner's own review.
 *
 * - forFile() replaces the value of every internal_thought field, complete or cut off, and everything between the prompt
 *   block markers, with a fixed placeholder. It is applied to every reply and prompt a JSON driver writes to a file log,
 *   whatever the setting, since a provider may write the field unasked.
 * - streamChunk() withholds raw provider chunks while the request asked for the field: a chunk can hold a fragment of a
 *   thought that no pattern recognises on its own.
 */
final class PrivateReplyAudit
{
    public const WITHHELD = '[private thought withheld]';

    // "internal_thought" (any case, - or _) as a JSON key, then its string value: complete, or cut off at the end of the text.
    private const FIELD_PATTERN = '/"internal[_-]?thought"\s*:\s*"(?:[^"\\\\]|\\\\.)*(?:"|$)/i';
    // The same key inside a JSON string (a request body quoted in another JSON document): \"internal_thought\":\"...\".
    private const ESCAPED_FIELD_PATTERN = '/\\\\"internal[_-]?thought\\\\"\s*:\s*\\\\"(?:[^"\\\\]|\\\\[^"])*(?:\\\\"|$)/i';

    /** Text that may be written to a file log. */
    public static function forFile(string $text): string
    {
        if (stripos($text, 'thought') === false && !str_contains($text, PrivateThoughts::BLOCK_START)) {
            return $text;
        }
        $text = (string) preg_replace(self::FIELD_PATTERN, '"' . PrivateThoughts::FIELD . '": "' . self::WITHHELD . '"', $text);
        $text = (string) preg_replace(self::ESCAPED_FIELD_PATTERN, '\\\\"' . PrivateThoughts::FIELD . '\\\\": \\\\"' . self::WITHHELD . '\\\\"', $text);
        $start = preg_quote(PrivateThoughts::BLOCK_START, '/');
        $end = preg_quote(PrivateThoughts::BLOCK_END, '/');

        return (string) preg_replace("/{$start}.*?(?:{$end}|\$)/s", PrivateThoughts::BLOCK_START . ' ' . self::WITHHELD . ' ' . PrivateThoughts::BLOCK_END, $text);
    }

    /** A raw provider chunk that may be written to debugStream.log: '' while the request asked for the private field. */
    public static function streamChunk(string $line): string
    {
        return PrivateThoughts::active() ? '' : self::forFile($line);
    }
}
