<?php

declare(strict_types=1);

// Manage SYNTH server extensions:  php bin/extensions.php list | validate | enable <id> | disable <id> | migrate <id> | uninstall <id> [--delete-settings]
// check-migrations compares installed files with the current database only.
// Changing enablement writes conf/extensions.json (the enabled list). enable and migrate also apply the extension's own SQL migrations
// (extensions/<id>/migrations/*.sql, checked first) to its ext_<id>_* tables, which needs the database.

require_once dirname(__DIR__).'/lib/autoload.php';

use Synth\Managers\AutomationManager\PluginAutomations;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\ExtensionSettings;

$manager = new ExtensionManager(dirname(__DIR__));
// The command-line database session, for what needs the extension's own tables.
$bootDatabase = static function (): void {
    require_once dirname(__DIR__).'/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap(dirname(__DIR__).DIRECTORY_SEPARATOR, ['run_db_updates' => false, 'throw_db_connection_errors' => true]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
};
$command = $argv[1] ?? 'list';
$id = $argv[2] ?? '';

try {
    switch ($command) {
        case 'list':
        case 'validate':
            $found = $manager->discover();
            if ($found === []) echo "No extensions installed.\n";
            $bad = 0;
            foreach ($found as $name => $info) {
                $status = $info['errors'] !== [] ? 'INVALID' : ($info['enabled'] ? 'enabled' : 'disabled');
                echo sprintf("%-24s %-8s %s\n", $name, $status, $info['manifest']['version'] ?? '');
                foreach ($info['errors'] as $error) { echo "    - {$error}\n"; $bad++; }
                if ($command === 'validate' && is_array($info['manifest'])) {
                    foreach (ExtensionSettings::labelWarnings($info['manifest']['settings'] ?? []) as $warning) {
                        echo "    warning: {$warning}\n";
                    }
                }
            }
            foreach ($manager->failures() as $name => $reason) echo "LOAD FAILED {$name}: {$reason}\n";
            exit($command === 'validate' && $bad > 0 ? 1 : 0);
        case 'check-migrations':
            if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
            // Open only the configured session. Runtime bootstrap can rotate logs and load settings.
            try {
                // Send PHP diagnostics to CLI stderr even if php.ini names a log file.
                if (ini_set('error_log', '') === false) throw new \RuntimeException();
                \Synth\Lib\Logger::suspendFileWrites();
                $root = dirname(__DIR__);
                \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::boot($root)->db);
                $report = (new \Synth\Managers\ExtensionManager\ExtensionMigrator($root))->compatibilityReport();
                echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_FORCE_OBJECT)."\n";
                foreach ($report as $files) {
                    if (array_diff($files, ['matching', 'no_sql']) !== []) exit(1);
                }
                exit(0);
            } catch (\Throwable) {
                fwrite(STDERR, "Cannot inspect installed extensions and the current migration ledger.\n");
                exit(1);
            }
        case 'migrate':
            $done = (new \Synth\Managers\ExtensionManager\ExtensionMigrator(dirname(__DIR__)))->migrate($id, $bootDatabase);
            echo $done === [] ? "Nothing to apply for {$id}.
" : 'Applied: '.implode(', ', $done)."
";
            break;
        case 'enable':
            $manager->enable($id, $bootDatabase);
            PluginAutomations::switched($manager, $id, $bootDatabase);
            echo "Enabled {$id}.\n";
            break;
        case 'uninstall':
            if (PHP_SAPI !== 'cli' || ($argc !== 3 && !($argc === 4 && $argv[3] === '--delete-settings'))) exit(2);
            $manager->uninstall($id, $argc === 4, $bootDatabase);
            PluginAutomations::switched($manager, $id, $bootDatabase, $argc === 4);
            echo "Uninstalled {$id}. Package files and database data retained".($argc === 4 ? ', except its settings and automations' : '').".\n";
            break;
        case 'disable':
            $manager->disable($id, $bootDatabase);
            PluginAutomations::switched($manager, $id, $bootDatabase);
            echo "Disabled {$id}.\n";
            break;
        default:
            fwrite(STDERR, "Usage: php bin/extensions.php list | validate | check-migrations | enable <id> | disable <id> | migrate <id> | uninstall <id> [--delete-settings]\n");
            exit(2);
    }
} catch (\Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
