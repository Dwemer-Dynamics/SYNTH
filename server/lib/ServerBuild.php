<?php

declare(strict_types=1);

namespace Synth\Lib;

/**
 * Product version, release date, and build metadata for SYNTH Server.
 *
 * Keeps the release version and date in one place for health.php, ui/tools/server_version.php,
 * and the Home dashboard version line.
 */
final class ServerBuild
{
    public const PRODUCT_VERSION = '1.0.0';
    // Release date of PRODUCT_VERSION, local date YYYY-MM-DD. Shown beside the version on Home.
    public const RELEASE_DATE = '2026-12-24';
    public const BUILD = '2026122401';

    /** Reads .version_number.txt under $root, falling back to PRODUCT_VERSION. */
    public static function version(string $root): string
    {
        $file = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . '.version_number.txt';
        if (is_file($file)) {
            $raw = trim((string) @file_get_contents($file));
            if ($raw !== '') {
                return $raw;
            }
        }

        return self::PRODUCT_VERSION;
    }

    /** Reads .version.txt under $root, falling back to BUILD. */
    public static function build(string $root): string
    {
        $file = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . '.version.txt';
        if (is_file($file)) {
            $raw = trim((string) @file_get_contents($file));
            if ($raw !== '') {
                return $raw;
            }
        }

        return self::BUILD;
    }

    /** Normalizes a reported F4SE/F4SEVR plugin version for display (drops a trailing .0 fourth part). */
    public static function formatPluginVersion(?string $stored): string
    {
        if (!is_string($stored)) {
            return 'N/A';
        }
        $trimmed = trim($stored);
        if ($trimmed === '') {
            return 'N/A';
        }

        return preg_replace('/^(\d+\.\d+\.\d+)\.0$/D', '$1', $trimmed) ?? $trimmed;
    }
}
