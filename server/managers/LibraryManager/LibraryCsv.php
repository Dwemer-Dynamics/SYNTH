<?php

/**
 * The file tools of the three library pages (R13c; formerly ui/npc_upload.php, ui/description_upload.php and
 * ui/worldknowledge_upload.php): import a CSV of your entries, export them, download the example file and delete all of
 * yours. Biographies and descriptions also travel as JSON, are checked in full before import, and move to Recently
 * Deleted instead of being erased. Stock entries are never touched.
 */
declare(strict_types=1);

namespace Synth\Managers\LibraryManager;

use Synth\Core\Entities\System\AuthoredLibrary;
use Synth\Core\Entities\System\ItemDescriptionCustom;
use Synth\Core\Entities\System\LibraryRemoved;
use Synth\Core\DbManager\Dao\NpcBiographyTemplateCustomDao;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Lib\CsvSafety;
use Synth\Managers\SentimentManager\SentimentSeed;

require_once dirname(__DIR__) . '/WorldKnowledgeManager/Native/worldknowledge_topic.php';

final class LibraryCsv
{
    /** kind => the columns of its export and example file, in import order. */
    public const COLUMNS = [
        'npcbio' => ['npc_name', 'core', 'worldknowledge_tags', 'npc_static_bio', 'personality', 'appearance', 'sentiments',
            'occupation', 'skills', 'speechstyle', 'goals', 'voiceid', 'gender', 'race', 'refid'],
        'items' => ['plugin', 'baseid', 'name', 'description'],
        'worldknowledge' => ['topic', 'aliases', 'topic_desc', 'knowledge_class', 'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category'],
    ];
    public const MAX_BYTES = 8388608;
    public const MAX_ROWS = 20000;
    private const MAX_ERRORS = 50;

    /** kind => its JSON transfer: the format name, the list's member, the most entries and what they are called. */
    private const TRANSFERS = [
        'npcbio' => ['format' => 'synth-npc-biography-templates-1', 'list' => 'items', 'max' => 2000, 'noun' => 'biographies'],
        'items' => ['format' => 'synth-item-descriptions-1', 'list' => 'rows', 'max' => 10000, 'noun' => 'item rows'],
    ];
    public const JSON_MAX_BYTES = 4194304;

    /** @param 'npcbio'|'items'|'worldknowledge' $kind */
    public function __construct(private readonly string $kind)
    {
        if (!isset(self::COLUMNS[$kind])) {
            throw new \InvalidArgumentException('Unknown library.');
        }
    }

    /** A null result means the supplied review no longer describes this exact transfer. */
    public function review(string $name, string $path, string $secret, ?string $expected): ?array
    {
        $json = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'json';
        $parsed = $json ? $this->parseTransfer($name, $path) : $this->parse($name, $path);
        $unit = $json ? 'entry' : 'CSV record';
        $items = $this->kind === 'items';

        return AuthoredLibrary::transaction(
            $items,
            $expected !== null,
            function (AuthoredLibrary $store) use ($parsed, $items, $unit, $secret, $expected): ?array {
                $digest = hash_init('sha256', HASH_HMAC, $secret);
                hash_update($digest, serialize([$this->kind, $parsed['sha256'], $parsed['columns'], $parsed['delimiter']]));
                $report = $parsed['invalid'];
                $rows = $parsed['rows'];
                $summary = ['action' => 'preview', 'encoding' => $parsed['encoding'], 'review_token' => null,
                    'total' => count($rows) + count($report), 'creates' => 0, 'collisions' => 0,
                    'origin_changes' => 0, 'duplicates' => 0, 'invalid' => count($report)];
                $seen = [];
                foreach ($store->inspect($rows) as $number => $target) {
                    $row = $rows[$number];
                    $origin = $target['origin'] ?? null;
                    if ($items) {
                        $key = ['plugin' => $row['plugin'], 'baseid' => $row['baseid']];
                    } else {
                        $row['npc_name'] = $target['npc_name'] ?? $target['stock_name'] ?? $target['normalized'];
                        $key = ['npc_name' => $row['npc_name']];
                    }
                    $row['origin'] = 'import';
                    $identity = $items ? serialize($key) : $target['normalized'];
                    $error = null;
                    if (isset($seen[$identity])) {
                        $status = 'duplicate';
                        ++$summary['duplicates'];
                        $error = "Same key as $unit {$seen[$identity]}.";
                    } elseif ((int) ($target['matches'] ?? 0) > 1) {
                        $status = 'invalid';
                        ++$summary['invalid'];
                        $error = 'Multiple stored biographies match this name.';
                    } elseif ((int) ($target['stock_matches'] ?? 0) > 1) {
                        $status = 'invalid';
                        ++$summary['invalid'];
                        $error = 'Multiple stock biographies match this name.';
                    } elseif (!$items && (!self::validName($row['npc_name'])
                        || ($target['stock_name'] !== null && !self::validName($target['stock_name'])))) {
                        // Undo can target stock spelling even when Apply replaces a custom alias.
                        $status = 'invalid';
                        ++$summary['invalid'];
                        $key = null;
                        $error = 'The stored biography name cannot be used as an editor key.';
                    } elseif ($target['version'] !== null) {
                        $status = 'replace';
                        ++$summary['collisions'];
                        if ($origin !== 'import') {
                            ++$summary['origin_changes'];
                        }
                    } else {
                        $status = 'create';
                        ++$summary['creates'];
                    }
                    $seen[$identity] ??= $number;
                    $rows[$number] = $row;
                    hash_update($digest, serialize([$number, $row, $target]));
                    if ($expected === null) {
                        $report[$number] = ['record' => $number, 'key' => $key, 'status' => $status,
                            'origin' => $origin, 'new_origin' => $row['origin'], 'error' => $error];
                    }
                }
                if (!$summary['invalid'] && !$summary['duplicates']) {
                    $summary['review_token'] = hash_final($digest);
                }
                if ($expected === null) {
                    ksort($report);
                    return $summary + ['rows' => array_values($report)];
                }
                if ($summary['review_token'] === null || !hash_equals($summary['review_token'], $expected)) {
                    return null;
                }
                unset($seen);
                $store->replace($rows);

                return ['action' => 'apply', 'review_token' => $expected, 'imported' => count($rows),
                    'skipped' => 0, 'errors' => [], 'encoding' => $parsed['encoding']];
            }
        );
    }

    /** World Knowledge retains its independent article import. */
    public function import(string $name, string $path): array
    {
        if ($this->kind !== 'worldknowledge') {
            throw new \InvalidArgumentException('Preview the CSV before applying it.');
        }

        [$text, $encoding] = self::readFile($name, $path);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
            if (count($rows) >= self::MAX_ROWS + 1) {
                fclose($stream);
                throw new \InvalidArgumentException('The file has more than ' . self::MAX_ROWS . ' rows. Split it and import the parts.');
            }
            $rows[] = array_map(static fn($value): string => (string) $value, $row);
        }
        fclose($stream);
        $result = $this->importArticles($rows);
        $result['errors'] = array_slice($result['errors'], 0, self::MAX_ERRORS);

        return $result + ['encoding' => $encoding];
    }

    /** Writes your entries as CSV to $out, in COLUMNS order. @param resource $out */
    public function export($out): void
    {
        fputcsv($out, self::COLUMNS[$this->kind], ',', '"', '');
        foreach ($this->exportRows() as $row) {
            fputcsv($out, array_map(
                static fn(string $column): string => CsvSafety::guard((string) ($row[$column] ?? '')),
                self::COLUMNS[$this->kind]
            ), ',', '"', '');
        }
    }

    /** Your biographies or descriptions as a JSON transfer file, which the import takes back. */
    public function exportTransfer(): string
    {
        $transfer = self::TRANSFERS[$this->kind] ?? throw new \InvalidArgumentException('This library has no JSON export.');
        $rows = $this->exportRows();
        if ($rows === []) {
            throw new \InvalidArgumentException('There is nothing of yours to export.');
        }
        if (count($rows) > $transfer['max']) {
            throw new \InvalidArgumentException("A JSON file holds at most {$transfer['max']} {$transfer['noun']} and you have "
                . count($rows) . '. Use the CSV export instead.');
        }
        $json = json_encode(['format' => $transfer['format'], $transfer['list'] => $rows],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::JSON_MAX_BYTES) {
            throw new \InvalidArgumentException('The JSON file would exceed 4 MiB. Use the CSV export instead.');
        }

        return $json;
    }

    /** Your entries, in COLUMNS order. @return list<array<string, mixed>> */
    private function exportRows(): array
    {
        $db = \Synth\Bootstrap::db();
        $rows = match ($this->kind) {
            'npcbio' => NpcBiographyTemplateCustomDao::current($db)->exportRows(),
            'items' => ItemDescriptionCustom::exportAuthored($db),
            'worldknowledge' => WorldknowledgeArticleDao::current($db)->exportCustom(),
        };
        return $rows;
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

    /** Removes every one of your entries: biographies and descriptions move to Recently Deleted, articles are erased. */
    public function deleteAll(): void
    {
        $db = \Synth\Bootstrap::db();
        match ($this->kind) {
            'npcbio', 'items' => LibraryRemoved::moveAll($db, $this->kind),
            'worldknowledge' => WorldknowledgeArticleDao::current($db)->deleteAllCustom(),
        };
    }

    private static function readFile(string $name, string $path): array
    {
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') {
            throw new \InvalidArgumentException('Only .csv files are taken.');
        }
        $data = self::contents($path, self::MAX_BYTES, 'The file is larger than 8 MiB.');

        return [...self::utf8($data), hash('sha256', $data)];
    }

    private static function contents(string $path, int $limit, string $tooLarge): string
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false || $size > $limit) {
            throw new \InvalidArgumentException($tooLarge);
        }
        $data = @file_get_contents($path, false, null, 0, $limit + 1);
        if (!is_string($data) || strlen($data) !== $size || trim($data) === '') {
            throw new \InvalidArgumentException('The file is empty or could not be read.');
        }

        return $data;
    }

    // The file as UTF-8 and the encoding it arrived in: UTF-16 with or without a byte order mark, UTF-8 (BOM stripped) or
    // Windows-1252.
    private static function utf8(string $data): array
    {
        $encoding = 'UTF-8';
        $bom = substr($data, 0, 2);
        if ($bom === "\xFF\xFE" || $bom === "\xFE\xFF" || str_contains($data, "\0")) {
            if ($bom === "\xFF\xFE" || $bom === "\xFE\xFF") {
                $encoding = $bom === "\xFF\xFE" ? 'UTF-16LE' : 'UTF-16BE';
                $data = substr($data, 2);
            } else {
                // A BOM-less file still has a two-byte comma, semicolon or tab.
                $length = strlen($data);
                for ($i = 0; $i + 1 < $length; $i += 2) {
                    if ($data[$i + 1] === "\0" && str_contains(",;\t", $data[$i])) {
                        $encoding = 'UTF-16LE';
                        break;
                    }
                    if ($data[$i] === "\0" && str_contains(",;\t", $data[$i + 1])) {
                        $encoding = 'UTF-16BE';
                        break;
                    }
                }
                if ($encoding === 'UTF-8') {
                    throw new \InvalidArgumentException('Check the CSV encoding or include a UTF-16 byte order mark.');
                }
            }
            if (!mb_check_encoding($data, $encoding)) {
                throw new \InvalidArgumentException('Invalid UTF-16 file.');
            }
            $data = mb_convert_encoding($data, 'UTF-8', $encoding);
        }
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
            if (!mb_check_encoding($data, 'UTF-8')) {
                throw new \InvalidArgumentException('Invalid UTF-8 file.');
            }
        }
        if (!mb_check_encoding($data, 'UTF-8')) {
            if (!mb_check_encoding($data, 'Windows-1252')) {
                throw new \InvalidArgumentException('Invalid CSV encoding.');
            }
            $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
            $encoding = 'Windows-1252';
        }
        if (str_contains($data, "\0")) {
            throw new \InvalidArgumentException('The file is not a text CSV.');
        }

        return [$data, $encoding];
    }

    /** Keep logical record numbers for the review, even across malformed rows. */
    private function parse(string $name, string $path): array
    {
        if ($this->kind === 'worldknowledge') {
            throw new \InvalidArgumentException('Only biographies and descriptions support authored transfers.');
        }
        [$text, $encoding, $sha256] = self::readFile($name, $path);
        $columns = self::COLUMNS[$this->kind];
        $delimiter = $this->kind === 'items' ? ',' : self::biographyDelimiter($text);
        $rows = $invalid = [];
        $header = null;
        $headerlessRecords = null;
        foreach (self::records($text, $delimiter, count($columns)) as $number => $cells) {
            if ($header === null && $headerlessRecords === null) {
                $names = array_map(static fn(string $cell): string => strtolower(trim($cell)), $cells);
                // Reserve recognizable header rows so misspelled columns cannot become positional data.
                if ($this->kind === 'items' || in_array('npc_name', $names, true)
                    || in_array($names[0], $columns, true) || count(array_intersect($names, $columns)) >= 2
                    || ($names[0] === 'name' && in_array('core', $names, true))) {
                    $required = $this->kind === 'items' ? $columns : ['npc_name', 'core'];
                    $allowed = $this->kind === 'npcbio' ? [...$columns, 'relationships'] : $columns;
                    if (array_diff($required, $names) || array_diff($names, $allowed) || count(array_unique($names)) !== count($names)) {
                        throw new \InvalidArgumentException('Missing, unknown or repeated CSV column. Check the example header.');
                    }
                    $header = $names;
                    continue;
                }
                // Headerless biographies: collect rows so col 7 can be detected across the file after unguarding.
                $headerlessRecords = [];
            }
            $cells = array_map(CsvSafety::unguard(...), $cells);
            if ($headerlessRecords !== null) {
                if (count($headerlessRecords) >= self::MAX_ROWS) {
                    throw new \InvalidArgumentException('The file has more than ' . self::MAX_ROWS . ' rows. Split it and import the parts.');
                }
                $headerlessRecords[$number] = $cells;
                continue;
            }
            if (count($rows) + count($invalid) >= self::MAX_ROWS) {
                throw new \InvalidArgumentException('The file has more than ' . self::MAX_ROWS . ' rows. Split it and import the parts.');
            }
            try {
                $rows[$number] = $this->authoredRow($header, $cells, "CSV record $number");
            } catch (\InvalidArgumentException $error) {
                $invalid[$number] = ['record' => $number, 'key' => null, 'status' => 'invalid',
                    'origin' => null, 'new_origin' => null, 'error' => $error->getMessage()];
            }
        }
        if ($headerlessRecords !== null) {
            $positional = $columns;
            $hasSentimentsJson = false;
            foreach ($headerlessRecords as $recordCells) {
                if (isset($recordCells[6]) && str_starts_with(ltrim($recordCells[6]), '{')) {
                    $hasSentimentsJson = true;
                    break;
                }
            }
            if (!$hasSentimentsJson) {
                // Without a header, column 7 is sentiment seed JSON when any row starts it with '{', else donor relationships text.
                $positional[6] = 'relationships';
            }
            $firstCells = reset($headerlessRecords);
            $header = array_slice($positional, 0, is_array($firstCells) ? count($firstCells) : 0);
            foreach ($headerlessRecords as $number => $recordCells) {
                try {
                    $rows[$number] = $this->authoredRow($header, $recordCells, "CSV record $number");
                } catch (\InvalidArgumentException $error) {
                    $invalid[$number] = ['record' => $number, 'key' => null, 'status' => 'invalid',
                        'origin' => null, 'new_origin' => null, 'error' => $error->getMessage()];
                }
            }
        }
        if (!$rows && !$invalid) {
            throw new \InvalidArgumentException('The CSV contains no entries.');
        }

        return ['encoding' => $encoding, 'delimiter' => $delimiter, 'columns' => $header,
            'sha256' => $sha256, 'rows' => $rows, 'invalid' => $invalid];
    }

    /** Read a JSON transfer into the same reviewable rows as a CSV, numbered from 1. */
    private function parseTransfer(string $name, string $path): array
    {
        $transfer = self::TRANSFERS[$this->kind] ?? throw new \InvalidArgumentException('Only .csv files are taken.');
        $data = self::contents($path, self::JSON_MAX_BYTES, 'Choose a JSON file no larger than 4 MiB.');
        $text = str_starts_with($data, "\xEF\xBB\xBF") ? substr($data, 3) : $data;
        $rawFile = json_decode($text, false, 16);
        $file = json_decode($text, true, 16);
        $list = is_array($file) ? $file[$transfer['list']] ?? null : null;
        $rawList = is_object($rawFile) && is_array($rawFile->{$transfer['list']} ?? null) ? $rawFile->{$transfer['list']} : null;
        if (!is_array($list) || !array_is_list($list) || count($file) !== 2 || ($file['format'] ?? null) !== $transfer['format']) {
            throw new \InvalidArgumentException("Choose a {$transfer['format']} JSON export.");
        }
        if ($list === [] || count($list) > $transfer['max']) {
            throw new \InvalidArgumentException("A JSON file needs 1 to {$transfer['max']} {$transfer['noun']}.");
        }
        $columns = self::COLUMNS[$this->kind];
        $required = $this->kind === 'items' ? $columns : ['npc_name', 'core'];
        $rows = $invalid = [];
        foreach ($list as $index => $entry) {
            $number = $index + 1;
            try {
                if (!is_array($entry) || array_diff(array_keys($entry), $columns) || array_diff($required, array_keys($entry))) {
                    throw new \InvalidArgumentException("Entry $number has a missing or unknown field.");
                }
                $keys = array_keys($entry);
                $values = [];
                foreach ($entry as $field => $value) {
                    if ($this->kind === 'npcbio' && $field === 'sentiments' && $value !== null && !is_string($value)) {
                        $rawEntry = is_array($rawList) ? ($rawList[$index] ?? null) : null;
                        $rawSentiments = is_object($rawEntry) && property_exists($rawEntry, 'sentiments') ? $rawEntry->sentiments : $value;
                        $values[] = SentimentSeed::encode($rawSentiments);
                        continue;
                    }
                    if ($value !== null && (!is_string($value) || str_contains($value, "\0"))) {
                        throw new \InvalidArgumentException("Entry $number has a field that is not text.");
                    }
                    $values[] = (string) ($value ?? '');
                }
                $rows[$number] = $this->authoredRow($keys, $values, "Entry $number");
            } catch (\InvalidArgumentException $error) {
                $invalid[$number] = ['record' => $number, 'key' => null, 'status' => 'invalid',
                    'origin' => null, 'new_origin' => null, 'error' => $error->getMessage()];
            }
        }

        return ['encoding' => 'UTF-8', 'delimiter' => 'json', 'columns' => $columns,
            'sha256' => hash('sha256', $data), 'rows' => $rows, 'invalid' => $invalid];
    }

    // The editor rejects control characters and the biography key column holds 128 characters.
    private static function validName(string $name): bool
    {
        return $name !== '' && mb_strlen($name, 'UTF-8') <= 128 && preg_match('/[\x00-\x1F\x7F]/', $name) === 0;
    }

    private function authoredRow(array $header, array $cells, string $entry): array
    {
        $columns = self::COLUMNS[$this->kind];
        if (count($cells) !== count($header) || count($cells) < 2) {
            throw new \InvalidArgumentException("$entry has the wrong number of columns.");
        }
        $row = array_combine($header, $cells);
        if ($this->kind === 'npcbio') {
            $padding = AuthoredLibrary::NAME_PADDING;
            $row['npc_name'] = preg_replace("/\A[$padding]++|(?<![$padding])[$padding]++\z/u", '', $row['npc_name']) ?? '';
        }
        if (strtolower($row['npc_name'] ?? '') === 'npc_name'
            || (strtolower(trim($row['plugin'] ?? '')) === 'plugin' && strtolower(trim($row['baseid'])) === 'baseid')) {
            throw new \InvalidArgumentException("$entry repeats the header.");
        }
        if ($this->kind === 'items') {
            $row['plugin'] = trim($row['plugin']);
            $id = trim($row['baseid']);
            if ($id === '' || mb_strlen($id, 'UTF-8') > 128) {
                throw new \InvalidArgumentException("$entry needs a base ID of 1 to 128 characters.");
            }
            $row['baseid'] = preg_match('/^(XX[0-9A-Fa-f]{6}|FEXXX[0-9A-Fa-f]{3}|[0-9A-Fa-f]{8})$/', $id) ? strtoupper($id) : $id;
        } else {
            if (!self::validName($row['npc_name']) || trim($row['core']) === '') {
                throw new \InvalidArgumentException("$entry needs a name of 1 to 128 characters without controls and a core description.");
            }
            // Classic relationships CSV columns are accepted and ignored.
            unset($row['relationships']);
            foreach ($columns as $column) {
                if (($row[$column] ?? '') === '') {
                    $row[$column] = $column === 'worldknowledge_tags' ? '' : null;
                }
            }
            if ($row['sentiments'] !== null) {
                try {
                    $row['sentiments'] = SentimentSeed::toObject($row['sentiments']);
                } catch (\InvalidArgumentException $error) {
                    throw new \InvalidArgumentException("$entry has invalid sentiments: " . $error->getMessage(), 0, $error);
                }
            }
        }
        return $row;
    }

    // Test the first logical record, ignoring punctuation inside quoted fields.
    private static function biographyDelimiter(string $text): string
    {
        $matches = [];
        foreach ([',', ';', "\t"] as $delimiter) {
            try {
                $first = self::records($text, $delimiter, count(self::COLUMNS['npcbio']))->current();
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (count($first ?? []) >= 2) {
                $matches[] = $delimiter;
            }
        }
        if (count($matches) !== 1) {
            throw new \InvalidArgumentException('Check biography quoting and delimiter. Use a header for ambiguous data.');
        }

        return $matches[0];
    }

    // fgetcsv tolerates unfinished quotes and allocates every column before checking the width.
    // Read doubled quotes as written by export. Backslashes are ordinary text.
    private static function records(string $text, string $delimiter, int $width): \Generator
    {
        $length = strlen($text);
        $offset = $number = 0;
        while ($offset < $length) {
            $offset += strspn($text, "\r\n", $offset);
            if ($offset === $length) {
                break;
            }
            ++$number;
            $cells = [];
            do {
                if (count($cells) >= $width) {
                    throw new \InvalidArgumentException("CSV record $number has too many columns.");
                }
                if (($text[$offset] ?? '') === '"') {
                    $start = ++$offset;
                    while (true) {
                        $end = strpos($text, '"', $offset);
                        if ($end === false) {
                            throw new \InvalidArgumentException("CSV record $number has an unfinished quoted field.");
                        }
                        $offset = $end + 1;
                        if (($text[$offset] ?? '') !== '"') {
                            break;
                        }
                        ++$offset;
                    }
                    $cells[] = str_replace('""', '"', substr($text, $start, $end - $start));
                } else {
                    $size = strcspn($text, $delimiter . "\"\r\n", $offset);
                    $cells[] = substr($text, $offset, $size);
                    $offset += $size;
                }
                $separator = $text[$offset++] ?? '';
                if (!in_array($separator, [$delimiter, "\r", "\n", ''], true)) {
                    throw new \InvalidArgumentException("CSV record $number has invalid quoting.");
                }
            } while ($separator === $delimiter);
            yield $number => $cells;
        }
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
        $cell = static fn(array $row, string $name, int $fallback): string => CsvSafety::unguard((string) ($row[$header[$name] ?? $fallback] ?? ''));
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
