<?php

/**
 * Installs and updates the shipped catalog packs (character biographies, item descriptions, World Knowledge) on every
 * install, update and restore, and answers whether the core catalog tables are ready. A pack is a manifest in
 * data/catalog-packs/ naming its kind and data files; see README.md.
 */
declare(strict_types=1);

namespace Synth\Managers\CatalogSync;

use LogicException;
use RuntimeException;
use Synth\Core\DbManager\Dao\CatalogVersionDao;
use Synth\Core\DbManager\Dao\SessionTransactionDao;
use Synth\Core\DbManager\Dao\WorldknowledgeInstallDao;
use Throwable;

final class CatalogSync
{
    public const MANIFEST_SCHEMA = 'synth.catalog-pack.v1';

    /** Pack kinds and the importer each one uses. Only one World Knowledge pack is allowed: its installer owns every factory article. */
    public const KINDS = ['fallout4_content', 'worldknowledge'];

    // core_catalog_version keys of packs carry this prefix, apart from the older catalogue keys in the same table.
    private const KEY_PREFIX = 'pack:';

    public const NOT_READY_MESSAGE = 'Shipped catalog content is missing. Run php bin/catalog-sync.php import in the server root.';

    /**
     * Every registered pack, validated and in import order (order, then pack_id), with its checksum. A pack's
     * content_sha256 also covers every pack before it, so a changed earlier pack re-imports the later ones too
     * (World Knowledge projects knowledge tags onto character templates). Reads no database.
     *
     * @return list<array{pack_id:string,kind:string,version:int,order:int,description:string,files:list<string>,content_sha256:string}>
     */
    public static function packs(string $root): array
    {
        $data = rtrim($root, '/\\') . '/data';
        $packs = [];
        foreach (glob($data . '/catalog-packs/*.json') ?: [] as $path) {
            $bytes = file_get_contents($path);
            $manifest = is_string($bytes) && strlen($bytes) <= 65536 ? json_decode($bytes, true, 16) : null;
            $id = basename($path, '.json');
            $files = $manifest['files'] ?? null;
            if (!is_array($manifest) || ($manifest['schema'] ?? null) !== self::MANIFEST_SCHEMA
                || ($manifest['pack_id'] ?? null) !== $id || !preg_match('/^[a-z0-9][a-z0-9-]{2,60}$/D', $id)
                || !in_array($manifest['kind'] ?? null, self::KINDS, true)
                || !is_int($manifest['version'] ?? null) || $manifest['version'] <= 0
                || !is_int($manifest['order'] ?? null) || !is_string($manifest['description'] ?? '')
                || !is_array($files) || !array_is_list($files) || $files === [] || count($files) > 32
                || count(array_unique($files)) !== count($files)) {
                throw new RuntimeException("Catalog pack manifest {$id}.json is invalid");
            }
            $hashes = [hash('sha256', $bytes)];
            foreach ($files as $file) {
                if (!is_string($file) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/D', $file) || !is_file($data . '/' . $file)) {
                    throw new RuntimeException("Catalog pack {$id} names a missing or invalid data file");
                }
                $hashes[] = hash_file('sha256', $data . '/' . $file);
            }
            $packs[] = ['pack_id' => $id, 'kind' => $manifest['kind'], 'version' => $manifest['version'],
                'order' => $manifest['order'], 'description' => strval($manifest['description'] ?? ''), 'files' => $files,
                'content_sha256' => hash('sha256', implode("\n", $hashes))];
        }
        if ($packs === []) {
            throw new RuntimeException('No catalog packs are registered in data/catalog-packs');
        }
        if (count(array_keys(array_column($packs, 'kind'), 'worldknowledge')) > 1) {
            throw new RuntimeException('Only one worldknowledge catalog pack can be registered');
        }
        usort($packs, static fn (array $a, array $b): int => [$a['order'], $a['pack_id']] <=> [$b['order'], $b['pack_id']]);
        $previous = '';
        foreach ($packs as &$pack) {
            $pack['content_sha256'] = $previous = hash('sha256', $previous . $pack['content_sha256']);
        }
        unset($pack);

        return $packs;
    }

    /**
     * Validates every pack's data with its importer's own loader, without the database.
     *
     * @return list<array<string, mixed>> one summary per pack
     */
    public static function verify(string $root): array
    {
        // The importers load their runtime helpers; readiness() is also called by health.php and must stay light.
        require_once dirname(__DIR__) . '/WorldKnowledgeManager/Fallout/fallout_content_pack.php';
        require_once dirname(__DIR__) . '/WorldKnowledgeManager/Native/worldknowledge_catalog.php';
        $summaries = [];
        foreach (self::packs($root) as $pack) {
            $summary = ['pack_id' => $pack['pack_id'], 'kind' => $pack['kind'], 'version' => $pack['version'],
                'content_sha256' => $pack['content_sha256']];
            if ($pack['kind'] === 'fallout4_content') {
                $summary += ['npc_templates' => 0, 'item_descriptions' => 0];
                foreach ($pack['files'] as $file) {
                    $content = synthLoadFalloutContentPack($root, $file);
                    $summary['npc_templates'] += count($content['npcs']);
                    $summary['item_descriptions'] += count($content['items']);
                }
            } else {
                $bundled = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeImporter::loadBundled($root);
                $summary['world_articles'] = $bundled['primary']['row_count'];
                $summary['npc_access_tags'] = count(synthWorldKnowledgeLoadNpcAccessTags($root));
                $subjects = $bundled['supplements']['subjects'] ?? null;
                if (is_array($subjects)) {
                    $summary['subject_bindings'] = count($subjects['subjects'] ?? []);
                    $summary['reader_tag_topics'] = count($subjects['reader_tags'] ?? []);
                }
            }
            $summaries[] = $summary;
        }

        return $summaries;
    }

    /**
     * Imports every pack whose checksum differs from the one recorded at its last import, each in its own transaction
     * with its new checksum, then checks readiness. $force imports every pack. $fillEmptyProfiles also imports every
     * content pack and fills empty or placeholder fields of unlocked NPC profiles from its templates. $dryRun only
     * reports what would import. When the tables are still not ready, every pack is imported once more. Factory rows
     * are inserted or replaced; custom rows and edited profile fields are never written. Running it again changes nothing.
     *
     * @return array{packs:list<array<string, mixed>>,readiness:array{ready:bool,counts:array<string,int>,empty:list<string>}}
     */
    public static function sync(object $db, string $root, bool $force = false, bool $fillEmptyProfiles = false, bool $dryRun = false): array
    {
        $installed = self::installed($db);
        $results = [];
        foreach (self::packs($root) as $pack) {
            $result = ['pack_id' => $pack['pack_id'], 'version' => $pack['version'], 'content_sha256' => $pack['content_sha256']];
            $due = $force || ($installed[$pack['pack_id']]['content_sha256'] ?? null) !== $pack['content_sha256']
                || ($fillEmptyProfiles && $pack['kind'] === 'fallout4_content');
            if (!$due) {
                if ($pack['kind'] === 'worldknowledge' && self::subjectsMissing($db, $root)) {
                    if ($dryRun) {
                        $results[] = $result + ['result' => 'would_import', 'subjects_missing' => true];
                    } else {
                        $results[] = $result + ['result' => 'imported', 'report' => self::syncSubjectsOnly($db, $root)];
                    }
                    continue;
                }
                $results[] = $result + ['result' => 'current'];
                continue;
            }
            if ($dryRun) {
                $results[] = $result + ['result' => 'would_import'];
                continue;
            }
            $results[] = $result + ['result' => 'imported', 'report' => self::import($db, $root, $pack, $fillEmptyProfiles)];
        }
        $readiness = self::readiness($db);
        // Recorded checksums with emptied tables (a hand-cleared table, a partial restore): import everything once.
        if (!$readiness['ready'] && !$force && !$dryRun) {
            return self::sync($db, $root, true, $fillEmptyProfiles);
        }

        return ['packs' => $results, 'readiness' => $readiness];
    }

    /**
     * Shipped and installed state of every pack, and readiness.
     *
     * @return array{packs:list<array<string, mixed>>,readiness:array{ready:bool,counts:array<string,int>,empty:list<string>}}
     */
    public static function status(object $db, string $root): array
    {
        $installed = self::installed($db);
        $packs = [];
        foreach (self::packs($root) as $pack) {
            $row = $installed[$pack['pack_id']] ?? null;
            $packs[] = ['pack_id' => $pack['pack_id'], 'kind' => $pack['kind'], 'shipped_version' => $pack['version'],
                'installed_version' => $row === null ? null : intval($row['version']), 'synced_at' => $row['synced_at'] ?? null,
                'state' => $row === null ? 'not_installed' : (($row['content_sha256'] ?? null) === $pack['content_sha256'] ? 'current' : 'outdated')];
        }

        return ['packs' => $packs, 'readiness' => self::readiness($db)];
    }

    /**
     * Ready only when the character biography, World Knowledge and item description tables all hold rows.
     *
     * @return array{ready:bool,counts:array<string,int>,empty:list<string>}
     */
    public static function readiness(object $db): array
    {
        $counts = CatalogVersionDao::current($db)->catalogCounts();
        $empty = array_keys(array_filter($counts, static fn (int $count): bool => $count === 0));

        return ['ready' => $counts !== [] && $empty === [], 'counts' => $counts, 'empty' => $empty];
    }

    /** Recorded pack rows keyed by pack_id. @return array<string, array<string, mixed>> */
    private static function installed(object $db): array
    {
        $rows = [];
        foreach (CatalogVersionDao::current($db)->findAll() as $row) {
            $row = $row->toArray();
            if (str_starts_with($row['catalog_key'], self::KEY_PREFIX)) {
                $rows[substr($row['catalog_key'], strlen(self::KEY_PREFIX))] = $row;
            }
        }

        return $rows;
    }

    /** Tells whether the WK subject/reader-tag tables exist yet are empty while the shipped subjects CSV is readable. */
    private static function subjectsMissing(object $db, string $root): bool
    {
        $subjectsCsv = rtrim($root, '/\\') . '/data/fallout_worldknowledge_subjects.csv';
        if (!is_readable($subjectsCsv)) {
            return false;
        }
        $counts = CatalogVersionDao::current($db)->catalogCounts();

        return (array_key_exists('worldknowledge_subjects', $counts) && $counts['worldknowledge_subjects'] === 0)
            || (array_key_exists('worldknowledge_reader_tags', $counts) && $counts['worldknowledge_reader_tags'] === 0);
    }

    /** Seeds core_worldknowledge_subject & core_worldknowledge_reader_tags on an upgraded DB under the catalog lock. */
    private static function syncSubjectsOnly(object $db, string $root): array
    {
        $stateDao = \Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao::current($db);

        return $stateDao->withLock(static function () use ($db, $root, $stateDao): array {
            $catalogVersion = $stateDao->currentCatalogVersion()
                ?? (\Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao::current($db)->active()['catalog_version'] ?? null)
                ?? 'bundled';
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $report = \Synth\Managers\WorldKnowledgeManager\PersonSubjects::syncFromCsv($db, $root, (string) $catalogVersion);
            $stateDao->writeSupplementMarker(
                'subjects',
                $report['catalog_version'],
                $report['sha256'],
                $report['sha256'],
                0,
                $now,
                [
                    'csv_row_count' => $report['csv_rows'],
                    'subject_count' => $report['subject_bindings'],
                    'reader_tag_topics' => $report['reader_tag_topics'],
                ]
            );

            return [
                'subjects_installed' => $report['subject_bindings'],
                'reader_tag_topics_installed' => $report['reader_tag_topics'],
                'synchronized' => true,
            ];
        });
    }

    /** Imports one pack and records its checksum in one transaction; any failure rolls both back. */
    private static function import(object $db, string $root, array $pack, bool $fillEmptyProfiles): array
    {
        require_once dirname(__DIR__) . '/WorldKnowledgeManager/Fallout/fallout_content_pack.php';
        require_once dirname(__DIR__) . '/WorldKnowledgeManager/Native/worldknowledge_catalog.php';
        if (!method_exists($db, 'isTransactionIdle') || $db->isTransactionIdle() !== true) {
            throw new LogicException('Catalog sync requires an idle PostgreSQL transaction');
        }
        $transaction = new SessionTransactionDao($db);
        if ($transaction->begin() === false) {
            throw new RuntimeException("Unable to begin catalog pack {$pack['pack_id']}");
        }
        try {
            $installer = new WorldknowledgeInstallDao($db);
            $installer->lockBundle();
            if ($pack['kind'] === 'worldknowledge') {
                $report = synthWorldKnowledgeInstallFactoryCatalog($db, $root, false);
            } else {
                $report = ['npc_templates' => 0, 'item_descriptions' => 0, 'profiles_filled' => 0];
                foreach ($pack['files'] as $file) {
                    $fileReport = synthInstallFalloutContentPack($db, $root, $fillEmptyProfiles, false, $file);
                    foreach ($report as $key => $count) {
                        $report[$key] = $count + $fileReport[$key];
                    }
                }
            }
            if ($installer->lockCatalogVersions() === false
                || !CatalogVersionDao::current($db)->recordPack(self::KEY_PREFIX . $pack['pack_id'], $pack['version'], $pack['content_sha256'])) {
                throw new RuntimeException("Unable to record catalog pack {$pack['pack_id']}");
            }
            if ($transaction->commit() === false) {
                throw new RuntimeException("Unable to commit catalog pack {$pack['pack_id']}");
            }
        } catch (Throwable $error) {
            $transaction->rollback();
            throw $error;
        }

        return $report;
    }
}
