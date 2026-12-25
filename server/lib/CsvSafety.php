<?php

/**
 * Guards CSV export cells against spreadsheet formula execution and restores guarded cells on import.
 *
 * Spreadsheets evaluate cells starting with =, +, -, @, tab, CR or LF (including after leading whitespace or BOM).
 * Prefixing one leading apostrophe (also before an existing leading apostrophe, but never before a plain number) makes
 * exports safe and lossless: stripping one leading apostrophe on import restores the exact original value.
 */
declare(strict_types=1);

namespace Synth\Lib;

final class CsvSafety
{
    private const FORMULA_PATTERN = "/\A(?:'|[\t\r\n]|[\s\x{FEFF}]*[=+@-])/u";
    private const NUMBER_PATTERN = '/\A-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\z/';

    /** Prefixes a single leading apostrophe when a cell could be evaluated as a formula or already starts with one. */
    public static function guard(string $cell): string
    {
        if (preg_match(self::NUMBER_PATTERN, $cell) === 1) {
            return $cell;
        }

        return preg_match(self::FORMULA_PATTERN, $cell) === 1 ? "'" . $cell : $cell;
    }

    /** Strips one leading apostrophe added by guard(), leaving other cells unchanged. */
    public static function unguard(string $cell): string
    {
        return str_starts_with($cell, "'") ? substr($cell, 1) : $cell;
    }
}
