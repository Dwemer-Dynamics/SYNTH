<?php

/**
 * Where this install keeps temp and lock files that requests find again by a fixed name.
 *
 * Two installs behind one web server (the live /Synthserver and a test copy) would otherwise share those names in the
 * system temp directory: one install's preview lock would make the other answer busy. SYNTH_BACKGROUND_STATE_DIR, the
 * private directory an install already sets for its background processor, is used when set. Otherwise each install
 * gets its own subdirectory of sys_get_temp_dir(), named from its path and the running account, so a directory one
 * account creates never locks out another. If that directory cannot be used, the system temp directory is.
 */
declare(strict_types=1);

namespace Synth\Lib;

final class RuntimeTemp
{
    public static function path(string $name): string
    {
        $directory = rtrim(trim((string)getenv('SYNTH_BACKGROUND_STATE_DIR')), DIRECTORY_SEPARATOR);
        if ($directory === '') {
            $root = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
            $account = function_exists('posix_geteuid') ? '-' . posix_geteuid() : '';
            $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                . 'synth-' . substr(hash('sha256', $root), 0, 16) . $account;
        }
        if ((!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) || !is_writable($directory)) {
            $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        }

        return $directory . DIRECTORY_SEPARATOR . $name;
    }
}
