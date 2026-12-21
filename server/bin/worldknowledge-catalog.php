#!/usr/bin/env php
<?php

/**
 * Manages the World Knowledge catalog and authored additions from the command line.
 *
 *   php bin/worldknowledge-catalog.php status
 *   php bin/worldknowledge-catalog.php verify
 *   php bin/worldknowledge-catalog.php import --bundled [--dry-run]
 *   php bin/worldknowledge-catalog.php export-custom <file>
 *   php bin/worldknowledge-catalog.php import-custom <file>
 *   php bin/worldknowledge-catalog.php review-legacy <legacy.json> <additions-out.json> <review-out.json>
 *
 * Every command prints JSON lines and exits with 0 on success and 1 on failure.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\WorldKnowledgeCatalogState;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeImporter;

$root = dirname(__DIR__);
require_once $root . '/lib/autoload.php';

$command = $argv[1] ?? 'status';
$arguments = array_values(array_filter(array_slice($argv, 2), static fn (string $argument): bool => !str_starts_with($argument, '--')));
$options = array_values(array_filter(array_slice($argv, 2), static fn (string $argument): bool => str_starts_with($argument, '--')));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

$print = static function (array $line): void {
    echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
};

$requireNew = static function (string $path): void {
    if ($path === '' || file_exists($path)) {
        throw new InvalidArgumentException("Output file '{$path}' must be given and must not exist yet.");
    }
};

$writeNew = static function (string $path, array $document) use ($requireNew): void {
    $requireNew($path);
    $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $handle = @fopen($path, 'x');
    if ($handle === false) {
        throw new RuntimeException("Output file '{$path}' cannot be created.");
    }
    $written = fwrite($handle, $json . PHP_EOL);
    if (!fclose($handle) || $written !== strlen($json . PHP_EOL)) {
        throw new RuntimeException("Output file '{$path}' cannot be written.");
    }
};

$readInput = static function (string $path): string {
    $content = $path === '' || !is_file($path) ? false : file_get_contents($path);

    return $content === false ? throw new InvalidArgumentException("Input file '{$path}' must be given and readable.") : $content;
};

$bootDb = static function () use ($root): object {
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
    $db = \Synth\Bootstrap::db();
    if (!is_object($db)) {
        throw new RuntimeException('Unable to connect to the SYNTH database.');
    }
    Database::boot($db);

    return $db;
};

try {
    switch ($command) {
        case 'status':
            $db = $bootDb();
            $print(WorldKnowledgeCatalogState::status($db));
            break;

        case 'verify':
            $bundled = WorldKnowledgeImporter::loadBundled($root);
            $package = $bundled['primary'];
            $print([
                'result' => 'valid',
                'catalog_id' => $package['catalog_id'],
                'catalog_version' => $package['catalog_version'],
                'articles_sha256' => $package['articles_sha256'],
                'manifest_sha256' => $package['manifest_sha256'],
                'row_count' => $package['row_count'],
                'supplements' => array_map(static fn (array $supplement): array => [
                    'catalog_version' => $supplement['catalog_version'],
                    'articles_sha256' => $supplement['articles_sha256'],
                    'row_count' => $supplement['row_count'],
                    'csv_row_count' => $supplement['csv_row_count'] ?? count($supplement['subjects']),
                    'subjects' => count($supplement['subjects']),
                    'reader_tag_topics' => count($supplement['reader_tags']),
                ], $bundled['supplements']),
            ]);
            break;

        case 'import':
            if (!in_array('--bundled', $options, true)) {
                throw new InvalidArgumentException('Usage: php bin/worldknowledge-catalog.php import --bundled [--dry-run]');
            }
            $db = $bootDb();
            $dryRun = in_array('--dry-run', $options, true);
            $bundled = WorldKnowledgeImporter::loadBundled($root);
            $primaryResult = $dryRun
                ? ['dry_run' => true, ...WorldKnowledgeCatalogState::planImport($bundled['primary'], null, $db)]
                : ['dry_run' => false, ...WorldKnowledgeCatalogState::importCatalog($bundled['primary'], $now, null, $db)];
            $print($primaryResult);
            foreach ($bundled['supplements'] as $name => $supplement) {
                $supplementResult = $dryRun
                    ? ['dry_run' => true, ...WorldKnowledgeCatalogState::planImport($supplement, $name, $db)]
                    : ['dry_run' => false, ...WorldKnowledgeCatalogState::importCatalog($supplement, $now, $name, $db)];
                $print(['supplement' => $name, ...$supplementResult]);
            }
            break;

        case 'export-custom':
            $requireNew($arguments[0] ?? '');
            $db = $bootDb();
            $document = WorldKnowledgeImporter::exportCustom($now, $db);
            $writeNew($arguments[0] ?? '', $document);
            $print(['result' => 'exported', 'file' => $arguments[0], 'rows' => count($document['rows'])]);
            break;

        case 'import-custom':
            $json = $readInput($arguments[0] ?? '');
            $db = $bootDb();
            $print(['result' => 'imported', ...WorldKnowledgeImporter::importCustom($json, $now, false, $db)]);
            break;

        case 'review-legacy':
            if (count($arguments) !== 3) {
                throw new InvalidArgumentException('Usage: php bin/worldknowledge-catalog.php review-legacy <legacy.json> <additions-out.json> <review-out.json>');
            }
            $requireNew($arguments[1]);
            $requireNew($arguments[2]);
            $directory = realpath(dirname($arguments[1]));
            if ($directory !== false && $directory === realpath(dirname($arguments[2])) && basename($arguments[1]) === basename($arguments[2])) {
                throw new InvalidArgumentException('The additions and review files must be different files.');
            }
            $sorted = WorldKnowledgeImporter::reviewLegacy($readInput($arguments[0]), null, $now);
            $writeNew($arguments[1], $sorted['import']);
            try {
                $writeNew($arguments[2], $sorted['review']);
            } catch (Throwable $exception) {
                @unlink($arguments[1]);
                throw $exception;
            }
            $print(['result' => 'sorted', ...$sorted['summary']]);
            break;

        default:
            throw new InvalidArgumentException("Unknown command '{$command}'.");
    }
} catch (Throwable $exception) {
    $print(['error' => $exception->getMessage()]);
    exit(1);
}
