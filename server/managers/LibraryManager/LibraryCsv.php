<?php

/**
 * The CSV tools of the three library pages (R13c; formerly ui/npc_upload.php, ui/description_upload.php and
 * ui/worldknowledge_upload.php): import a CSV of your entries, export them, download the example file and delete all of
 * yours. Stock entries are never touched. Each import reads the file the way its classic page did (column order, header
 * handling and normalisation), so a file the old page took still imports and an export uploads straight back.
 */
declare(strict_types=1);

namespace Synth\Managers\LibraryManager;

use Synth\Core\DbManager\Dao\ItemDescriptionCustomDao;
use Synth\Core\DbManager\Dao\NpcBiographyTemplateCustomDao;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;

require_once dirname(__DIR__) . '/WorldKnowledgeManager/Native/worldknowledge_topic.php';

final class LibraryCsv
{
    /** kind => the columns of its export and example file, in import order. */
    public const COLUMNS = [
        'npcbio' => ['npc_name', 'core', 'worldknowledge_tags', 'npc_static_bio', 'personality', 'appearance', 'relationships',
            'occupation', 'skills', 'speechstyle', 'goals', 'voiceid', 'gender', 'race', 'refid'],
        'items' => ['plugin', 'baseid', 'name', 'description'],
        'worldknowledge' => ['topic', 'aliases', 'topic_desc', 'knowledge_class', 'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category'],
    ];
    public const MAX_BYTES = 8388608;
    public const MAX_ROWS = 20000;
    private const MAX_ERRORS = 50;

    /** @param 'npcbio'|'items'|'worldknowledge' $kind */
    public function __construct(private readonly string $kind)
    {
        if (!isset(self::COLUMNS[$kind])) {
            throw new \InvalidArgumentException('Unknown library.');
        }
    }

    /**
     * Imports one uploaded CSV file of at most MAX_BYTES; a row with the same key replaces your entry.
     * @return array{imported: int, skipped: int, errors: list<string>, encoding: string}
     * @throws \InvalidArgumentException when the file is not a readable CSV
     */
    public function import(string $name, string $path): array
    {
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') {
            throw new \InvalidArgumentException('Only .csv files are taken.');
        }
        $size = @filesize($path);
        if ($size === false || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The file is larger than 8 MiB.');
        }
        $data = @file_get_contents($path);
        if (!is_string($data) || trim($data) === '') {
            throw new \InvalidArgumentException('The file is empty or could not be read.');
        }
        [$text, $encoding] = self::utf8($data);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $delimiter = $this->kind === 'npcbio' ? self::delimiter($text) : ',';
        $rows = [];
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            if (count($rows) >= self::MAX_ROWS + 1) {
                fclose($stream);
                throw new \InvalidArgumentException('The file has more than ' . self::MAX_ROWS . ' rows. Split it and import the parts.');
            }
            $rows[] = array_map(static fn($value): string => (string) $value, $row);
        }
        fclose($stream);
        $result = match ($this->kind) {
            'npcbio' => $this->importBiographies($rows),
            'items' => $this->importDescriptions($rows),
            'worldknowledge' => $this->importArticles($rows),
        };
        $result['errors'] = array_slice($result['errors'], 0, self::MAX_ERRORS);

        return $result + ['encoding' => $encoding];
    }

    /** Writes your entries as CSV to $out, in COLUMNS order. @param resource $out */
    public function export($out): void
    {
        $db = \Synth\Bootstrap::db();
        $rows = match ($this->kind) {
            'npcbio' => NpcBiographyTemplateCustomDao::current($db)->exportRows(),
            'items' => ItemDescriptionCustomDao::current($db)->exportRows(),
            'worldknowledge' => WorldknowledgeArticleDao::current($db)->exportCustom(),
        };
        fputcsv($out, self::COLUMNS[$this->kind], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(static fn(string $column): string => (string) ($row[$column] ?? ''), self::COLUMNS[$this->kind]), ',', '"', '');
        }
    }

    /** Writes the example file to $out: the shipped one for biographies and World Knowledge. @param resource $out */
    public function example($out, string $root): void
    {
        $file = ['npcbio' => 'example_bios_format.csv', 'worldknowledge' => 'worldknowledge_example.csv'][$this->kind] ?? null;
        if ($file !== null) {
            $path = $root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . $file;
            if (is_file($path)) {
                fwrite($out, (string) file_get_contents($path));
                return;
            }
            fputcsv($out, self::COLUMNS[$this->kind], ',', '"', '');
            return;
        }
        // Fallout 4 base-game example plus load-order-aware mod examples.
        foreach ([self::COLUMNS['items'],
            ['Fallout4.esm', '0000000F', 'Bottle Cap', 'A stamped metal bottle cap used as everyday wasteland currency.'],
            ['YourWeapons.esp', 'XX000001', 'Custom Rifle', 'Describe the weapon as it appears in Fallout 4.'],
            ['YourArmor.esl', 'FE000801', 'Custom Armor', 'Describe the armor and its visible materials.'],
            ['YourSettlement.esp', 'XX000002', 'Workshop Object', 'Describe the object and its likely Commonwealth use.']] as $line) {
            fputcsv($out, $line, ',', '"', '');
        }
    }

    /** Deletes every one of your entries in this library; stock entries stay. */
    public function deleteAll(): void
    {
        $db = \Synth\Bootstrap::db();
        match ($this->kind) {
            'npcbio' => NpcBiographyTemplateCustomDao::current($db)->truncate(),
            'items' => ItemDescriptionCustomDao::current($db)->truncate(),
            'worldknowledge' => WorldknowledgeArticleDao::current($db)->deleteAllCustom(),
        };
    }

    // The file as UTF-8 and the encoding it arrived in: UTF-16 with or without a byte order mark, UTF-8 (BOM stripped) or
    // Windows-1252.
    private static function utf8(string $data): array
    {
        $encoding = 'UTF-8';
        if (str_contains($data, "\0")) {
            $bom = substr($data, 0, 2);
            [$data, $encoding] = match ($bom) {
                "\xFF\xFE" => [mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16LE'), 'UTF-16LE'],
                "\xFE\xFF" => [mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16BE'), 'UTF-16BE'],
                default => [mb_convert_encoding($data, 'UTF-8', 'UTF-16'), 'UTF-16'],
            };
        }
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        }
        if (!mb_check_encoding($data, 'UTF-8')) {
            $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
            $encoding = 'Windows-1252';
        }
        if (str_contains($data, "\0")) {
            throw new \InvalidArgumentException('The file is not a text CSV.');
        }

        return [$data, $encoding];
    }

    // The most frequent of comma, semicolon and tab on the first non-empty line (the biography page's rule).
    private static function delimiter(string $text): string
    {
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (trim($line) !== '') {
                $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
                arsort($counts);

                return (string) array_key_first($counts);
            }
        }

        return ',';
    }

    // Biographies: columns by position, an optional npc_name header, name and core required, relationships a JSON object.
    private function importBiographies(array $rows): array
    {
        $dao = NpcBiographyTemplateCustomDao::current(\Synth\Bootstrap::db());
        $result = ['imported' => 0, 'skipped' => 0, 'errors' => []];
        foreach ($rows as $row) {
            if (count($row) < 2 || strtolower(trim($row[0])) === 'npc_name') {
                continue;
            }
            $value = static fn(int $index): ?string => isset($row[$index]) && trim($row[$index]) !== '' ? trim($row[$index]) : null;
            $name = substr(strtolower(trim($row[0])), 0, 128);
            $core = trim($row[1]);
            if ($name === '' || $core === '') {
                $result['skipped']++;
                continue;
            }
            $relationships = $value(6);
            if ($relationships !== null) {
                $decoded = str_starts_with($relationships, '{') ? json_decode($relationships, true) : null;
                if (!is_array($decoded)) {
                    $result['errors'][] = "NPC '$name': relationships must be a JSON object of per-target seeds.";
                    continue;
                }
                $relationships = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $fields = ['npc_name' => $name, 'core' => $core, 'worldknowledge_tags' => $value(2) ?? '', 'relationships' => $relationships];
            foreach ([3 => 'npc_static_bio', 4 => 'personality', 5 => 'appearance', 7 => 'occupation', 8 => 'skills', 9 => 'speechstyle',
                10 => 'goals', 11 => 'voiceid', 12 => 'gender', 13 => 'race', 14 => 'refid'] as $index => $column) {
                $fields[$column] = $value($index);
            }
            try {
                $dao->upsert($fields);
                $result['imported']++;
            } catch (\Throwable $error) {
                $result['errors'][] = "NPC '$name': it could not be saved (" . get_class($error) . ').';
            }
        }

        return $result;
    }

    // Descriptions: the plugin, baseid, name, description header is required; a form id is upper-cased.
    private function importDescriptions(array $rows): array
    {
        if ($rows === [] || strtolower(trim($rows[0][0] ?? '')) !== 'plugin') {
            throw new \InvalidArgumentException('Invalid CSV header. Expected: plugin, baseid, name, description.');
        }
        $dao = ItemDescriptionCustomDao::current(\Synth\Bootstrap::db());
        $result = ['imported' => 0, 'skipped' => 0, 'errors' => []];
        foreach (array_slice($rows, 1) as $row) {
            $baseid = trim($row[1] ?? '');
            if ($baseid === '') {
                $result['skipped']++;
                continue;
            }
            if (preg_match('/^(XX[0-9A-Fa-f]{6}|FEXXX[0-9A-Fa-f]{3}|[0-9A-Fa-f]{8})$/', $baseid) === 1) {
                $baseid = strtoupper($baseid);
            }
            $baseid = substr($baseid, 0, 128);
            try {
                $dao->upsert(trim($row[0] ?? ''), $baseid, $row[2] ?? '', $row[3] ?? '');
                $result['imported']++;
            } catch (\Throwable $error) {
                $result['errors'][] = "Base id '$baseid': it could not be saved (" . get_class($error) . ').';
            }
        }

        return $result;
    }

    // World Knowledge: named columns when a topic header is present, else the eight columns by position; topics,
    // aliases and access rules normalised as on the library page, and the search vector refreshed per article.
    private function importArticles(array $rows): array
    {
        $dao = WorldknowledgeArticleDao::current(\Synth\Bootstrap::db());
        $header = [];
        foreach ($rows[0] ?? [] as $index => $column) {
            $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($column))), '_');
            if ($key !== '' && !isset($header[$key])) {
                $header[$key] = $index;
            }
        }
        $cell = static fn(array $row, string $name, int $fallback): string => (string) ($row[$header[$name] ?? $fallback] ?? '');
        try {
            $aliasRows = $dao->effectiveAliasRows();
        } catch (\Throwable) {
            $aliasRows = [];
        }
        $result = ['imported' => 0, 'skipped' => 0, 'errors' => []];
        foreach (array_slice($rows, 1) as $row) {
            if (implode('', array_map('trim', $row)) === '') {
                continue;
            }
            $topic = synthWorldKnowledgeNormalizeCanonicalTopic($cell($row, 'topic', 0));
            $advanced = trim($cell($row, 'topic_desc', 2));
            $basic = trim($cell($row, 'topic_desc_basic', 4));
            $class = synthWorldKnowledgeNormalizeAccessRule($cell($row, 'knowledge_class', 3));
            $classBasic = synthWorldKnowledgeNormalizeAccessRule($cell($row, 'knowledge_class_basic', 5));
            $conflicts = synthWorldKnowledgeAccessTierConflicts($class, $classBasic);
            if ($conflicts['duplicates'] || $conflicts['contradictions']) {
                $result['errors'][] = "Topic '$topic': a knowledge class is used in both tiers ("
                    . implode(', ', array_merge($conflicts['duplicates'], $conflicts['contradictions'])) . ').';
                continue;
            }
            if ($topic === '' || ($advanced === '' && $basic === '')) {
                $result['skipped']++;
                continue;
            }
            $canonical = synthWorldKnowledgeCanonicalTopic($topic);
            try {
                $dao->upsertCustom(['topic' => $topic,
                    'aliases' => synthWorldKnowledgeFilterAliases($topic, $cell($row, 'aliases', 1), $aliasRows)['aliases'],
                    'topic_desc' => $advanced, 'knowledge_class' => $class, 'topic_desc_basic' => $basic,
                    'knowledge_class_basic' => $classBasic, 'tags' => trim($cell($row, 'tags', 6)),
                    'category' => trim($cell($row, 'category', 7)), 'canonical_topic' => $canonical]);
                $result['imported']++;
            } catch (\Throwable $error) {
                $result['errors'][] = "Topic '$topic': it could not be saved (" . get_class($error) . ').';
                continue;
            }
            try {
                $dao->refreshCustomVector($canonical);
            } catch (\Throwable) {
                // The article is saved; its search vector is rebuilt on the next save or catalog sync.
            }
        }

        return $result;
    }
}
