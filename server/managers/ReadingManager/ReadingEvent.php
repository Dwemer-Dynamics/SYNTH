<?php

/**
 * One thing the player read, as the client sends it in context.reading_event: a terminal entry,
 * magazine, holotape title or mod book with its bounded text.
 *
 * The text is copied game content. Nothing here executes or interprets it; it is only checked against
 * the closed contract and quoted for the prompt.
 */
declare(strict_types=1);

namespace Synth\Managers\ReadingManager;

use DomainException;

final class ReadingEvent
{
    // The kinds of reading the contract allows. Paper notes are private and have no kind here.
    public const KINDS = ['book', 'magazine', 'holotape', 'terminal'];
    // Longest title and text kept, in characters; the client bounds them the same way.
    public const TITLE_LIMIT = 128;
    public const TEXT_LIMIT = 4000;
    // Largest integer a wire ID may carry.
    private const MAX_WIRE_INTEGER = 9007199254740991;
    // A VR 1.2.72 client that listed it may send book and magazine text read from the form (status vr_reading_text).
    public const VR_TEXT_CAPABILITY = 'context.vr_reading_text.v1';

    /**
     * Checks a reading against the closed contract and returns it unchanged.
     *
     * @param mixed $value The decoded payload.reading_event.
     * @return array<string, mixed> The same reading.
     * @throws DomainException When the shape, a bound or a character class is wrong.
     */
    public static function validate(mixed $value): array
    {
        $required = ['event_id', 'kind', 'title', 'source', 'text_truncated', 'age_ms'];
        if (!is_array($value) || array_is_list($value)
            || array_diff(array_keys($value), [...$required, 'text']) !== []
            || array_diff($required, array_keys($value)) !== []
            || !self::validId($value['event_id'])
            || !in_array($value['kind'], self::KINDS, true)
            || !self::validTitle($value['title'])
            || !self::validSource($value['source'])
            || !is_bool($value['text_truncated'])
            || !is_int($value['age_ms']) || $value['age_ms'] < 0 || $value['age_ms'] > self::MAX_WIRE_INTEGER) {
            throw new DomainException('invalid_reading_event');
        }
        if (array_key_exists('text', $value)) {
            if (!self::validText($value['text'])) {
                throw new DomainException('invalid_reading_event');
            }
        } elseif ($value['text_truncated']) {
            // A truncation flag with nothing kept is a contradiction.
            throw new DomainException('invalid_reading_event');
        }
        return $value;
    }

    /**
     * Tells whether an init event asks for reading events on a lane that may have them.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isOffered(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::isAllowedOn($event);
    }

    /**
     * Tells whether an event may use readings: negotiated v2, with a restricted VR subset.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isAllowedOn(array $event): bool
    {
        $caps = $event['capabilities'] ?? [];
        if (($event['protocol_version'] ?? 1) !== 2) {
            return false;
        }
        if (($event['runtime_variant'] ?? '') === 'flat') {
            return in_array('context.reading_events', $caps, true);
        }
        $text = in_array(self::VR_TEXT_CAPABILITY, $caps, true);
        if (($event['runtime_variant'] ?? '') !== 'vr' || ($event['runtime_version'] ?? '') !== '1.2.72'
            || (!$text && !in_array('context.vr_observations.v1', $caps, true))) {
            return false;
        }
        if (($event['type'] ?? '') === 'init') {
            return true;
        }
        $reading = $event['payload']['reading_event'] ?? [];
        // A book, magazine, terminal or terminal holotape the headset client read from verified forms/menus. Private notes never reach this contract.
        if ($text) {
            return in_array($reading['kind'] ?? '', self::KINDS, true);
        }
        // A remote magazine read proves identity only. Private notes and body text stay local.
        return ($reading['kind'] ?? '') === 'magazine' && !array_key_exists('text', $reading)
            && ($reading['text_truncated'] ?? null) === false;
    }

    /**
     * Tells whether a VR init gets the vr_reading_text grant: readings are offered and it listed the VR text token.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isVrTextOffered(array $event): bool
    {
        return self::isOffered($event) && ($event['runtime_variant'] ?? '') === 'vr'
            && in_array(self::VR_TEXT_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Writes the sentence the prompt history shows, quoting the game text as content. A holotape is played, not read: its
     * text is the transcript its forms hold, and one with none (a sound-only tape or a Pip-Boy game) is its title alone.
     *
     * @param array<string, mixed> $reading A validated reading.
     * @param string $playerName The player's display name, already stripped of the people separator.
     */
    public static function describe(array $reading, string $playerName): string
    {
        if ($reading['kind'] === 'holotape') {
            $text = $playerName . ' played the holotape "' . self::quote($reading['title']) . '".';
            if (!array_key_exists('text', $reading)) {
                return $text;
            }
            return $text . ' Its recording says: "' . self::quote($reading['text']) . '"'
                . ($reading['text_truncated'] ? ' [text truncated]' : '');
        }
        $text = $playerName . ' read the ' . $reading['kind'] . ' "' . self::quote($reading['title']) . '".';
        if (array_key_exists('text', $reading)) {
            return $text . ' It reads: "' . self::quote($reading['text']) . '"'
                . ($reading['text_truncated'] ? ' [text truncated]' : '');
        }
        return $text . ' Only its title is known; no text was captured.';
    }

    // Makes untrusted game text safe to sit inside the quoted framing: straight quotes become typographic
    // ones, line breaks become a visible separator (so a line cannot pose as another speaker's line), and
    // Unicode line separators, bidi and zero-width controls are removed.
    private static function quote(string $text): string
    {
        $text = preg_replace('/[\x{0085}\x{2028}\x{2029}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text) ?? '';
        $text = preg_replace('/\s*[\r\n]+\s*/', ' / ', $text) ?? '';
        return str_replace(['"', "\u{201C}"], "\u{201D}", $text);
    }

    // Checks the reading:<n> event ID and its wire-safe range.
    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^reading:([1-9][0-9]{0,15})$/D', $id, $match) === 1
            && (int) $match[1] <= self::MAX_WIRE_INTEGER;
    }

    // Checks the title: UTF-8, non-blank, bounded, no control characters.
    private static function validTitle(mixed $title): bool
    {
        return is_string($title) && mb_check_encoding($title, 'UTF-8') && trim($title) !== ''
            && mb_strlen($title, 'UTF-8') <= self::TITLE_LIMIT && preg_match('/[\x00-\x1F\x7F]/', $title) !== 1;
    }

    // Checks the text: UTF-8, non-empty, bounded, newline allowed, no other control characters.
    private static function validText(mixed $text): bool
    {
        return is_string($text) && $text !== '' && mb_check_encoding($text, 'UTF-8')
            && mb_strlen($text, 'UTF-8') <= self::TEXT_LIMIT && preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text) !== 1;
    }

    // Checks the source: a real form ID and a plain plugin file name, nothing else.
    private static function validSource(mixed $source): bool
    {
        return is_array($source) && !array_is_list($source) && count($source) === 2
            && is_string($source['form_id'] ?? null) && preg_match('/^0x[0-9A-Fa-f]{8}$/D', $source['form_id']) === 1
            && preg_match('/^0x(?:00000000|[Ff]{8})$/D', $source['form_id']) !== 1
            && is_string($source['origin_plugin'] ?? null) && strlen($source['origin_plugin']) <= 255
            && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#D', $source['origin_plugin']) === 1;
    }
}
