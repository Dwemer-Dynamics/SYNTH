<?php

/**
 * Reads or sets the installation's MCP access (managers/McpAdapter) from a local administrator shell.
 *
 *   sudo php bin/mcp-access.php {status|off|read-only|read-write}
 *
 * Prints the mode in force. Exit code: 0 done, 1 failed (not root, no POSIX extension, database or migration
 * missing), 2 usage error. Only this command writes the mode; the web server cannot change it.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Managers\McpAdapter\McpPolicy;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!extension_loaded('posix')) {
    fwrite(STDERR, "The MCP administrator command requires the PHP POSIX extension.\n");
    exit(1);
}
// The web server runs as an unprivileged user, so asking for root keeps a web-reachable process from switching it on.
if (posix_geteuid() !== 0) {
    fwrite(STDERR, "Run this command as a local administrator (sudo).\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/lib/autoload.php';
require_once $root . '/lib/runtime_bootstrap.php';

$command = $argv[1] ?? '';
$mode = McpPolicy::tryFrom($command);
if ($argc !== 2 || ($command !== 'status' && $mode === null)) {
    fwrite(STDERR, "Usage: sudo php bin/mcp-access.php {status|off|read-only|read-write}\n");
    exit(2);
}

try {
    synthRuntimeBootstrap($root . DIRECTORY_SEPARATOR, ['run_db_updates' => false]);
    Database::boot(\Synth\Bootstrap::db());
    $mode?->save();
    fwrite(STDOUT, ($mode ?? McpPolicy::read())->value . PHP_EOL);
} catch (Throwable) {
    fwrite(STDERR, "Could not access the MCP policy. Check the server database and migrations.\n");
    exit(1);
}
