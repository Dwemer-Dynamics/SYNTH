<?php

/**
 * Deterministic converter: turns legacy NPC biography relationships JSON into synth-sentiment-seed-1 documents.
 *
 *   php tools/sentiment-seeds/convert.php <old file (.csv|.json)> <new file (.csv|.json)>
 *
 * Legacy relationships JSON ({name: {aff -100..100, type, relation, note, best?, worst?}}) becomes a "sentiments"
 * column/field holding a SentimentSeed::FORMAT (`synth-sentiment-seed-1`) document. Every other cell/field is kept.
 * Output always uses LF line endings. No LLM is called; the same input always produces the same output.
 *
 * Rules:
 * - Vector: each relationship type has a weight per dimension for positive affinity and one for negative affinity
 *   (RULES). A dimension is min(100, round(weight * |aff|)), so affinity 0 gives an all-zero vector.
 * - Evidence: only labels a seed may claim (Context or History source), from the type alone, with the legacy relation
 *   text as evidence (falling back to note, then type). Labels with descriptors get max(0, aff) (Familial, Professional)
 *   or |aff| (Indebted) as strength.
 * - Player targets: skipped (never valid in synth-sentiment-seed-1) and counted in skipped_player with a warning.
 * - Kind: "npc" when the name matches a catalog NPC or PERSON_NAMES. Otherwise the head of the name (before " of ")
 *   decides: "group" when its last word is a plural (ends in "s" but not "ss", "us", "is", or "as", and has no hyphen)
 *   or is in GROUP_WORDS, when its first word is in GROUP_PREFIXES, or when the name is in GROUP_NAMES; otherwise "npc".
 * - relation, note, best and worst are copied when they are non-blank text.
 * Every emitted seed is validated with SentimentSeed::validate(); any invalid entry or unknown type stops the run.
 */
declare(strict_types=1);

namespace Synth\Tools\SentimentSeeds;

use InvalidArgumentException;
use RuntimeException;
use Synth\Managers\SentimentManager\SentimentClassifier;
use Synth\Managers\SentimentManager\SentimentSeed;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../lib/autoload.php';

// type => [positive weights, negative weights, evidence label or null]
const RULES = [
    'familial' => [['Love' => .9, 'Affection' => .9, 'Loyalty' => .85, 'Trust' => .8, 'Protectiveness' => .6],
        ['Resentment' => .8, 'Distrust' => .6, 'Contempt' => .4], 'Familial'],
    'kinship' => [['Affection' => .8, 'Loyalty' => .8, 'Trust' => .7, 'Love' => .5],
        ['Resentment' => .7, 'Distrust' => .6], 'Family-like'],
    'romantic' => [['Love' => .95, 'Affection' => .9, 'Desire' => .85, 'Trust' => .6, 'Loyalty' => .6],
        ['Resentment' => .7, 'Jealousy' => .5, 'Distrust' => .4], null],
    'crush' => [['Desire' => .8, 'Admiration' => .7, 'Affection' => .5, 'Love' => .4],
        ['Resentment' => .5, 'Jealousy' => .5], null],
    'ex' => [['Affection' => .5, 'Desire' => .3, 'Respect' => .3],
        ['Resentment' => .8, 'Distrust' => .6, 'Contempt' => .4], 'Ex-Lover'],
    'platonic' => [['Affection' => .8, 'Trust' => .75, 'Loyalty' => .5, 'Respect' => .4],
        ['Distrust' => .5, 'Resentment' => .4], null],
    'companion' => [['Affection' => .8, 'Trust' => .8, 'Loyalty' => .7, 'Protectiveness' => .5],
        ['Distrust' => .5, 'Resentment' => .4], null],
    'protective' => [['Protectiveness' => .95, 'Affection' => .7, 'Loyalty' => .5, 'Love' => .3],
        ['Protectiveness' => .5, 'Distrust' => .5], null],
    'professional' => [['Respect' => .8, 'Trust' => .6, 'Loyalty' => .3],
        ['Distrust' => .7, 'Resentment' => .5, 'Contempt' => .3], 'Professional'],
    'transactional' => [['Trust' => .4, 'Respect' => .3],
        ['Distrust' => .7, 'Resentment' => .4], 'Transactional'],
    'mentor' => [['Respect' => .85, 'Admiration' => .7, 'Trust' => .7, 'Gratitude' => .5, 'Loyalty' => .5],
        ['Resentment' => .6, 'Distrust' => .5], 'Mentor'],
    'student' => [['Protectiveness' => .5, 'Affection' => .5, 'Respect' => .4, 'Trust' => .4],
        ['Contempt' => .5, 'Distrust' => .4], 'Student'],
    'servant' => [['Loyalty' => .8, 'Submission' => .6, 'Respect' => .5],
        ['Submission' => .7, 'Fear' => .6, 'Resentment' => .6], 'Servant'],
    'client' => [['Trust' => .5, 'Respect' => .4, 'Affection' => .3],
        ['Distrust' => .6, 'Resentment' => .4], 'Client'],
    'patron' => [['Gratitude' => .6, 'Respect' => .6, 'Loyalty' => .5, 'Trust' => .4],
        ['Resentment' => .6, 'Distrust' => .5], 'Patron'],
    'indebted' => [['Gratitude' => .85, 'Loyalty' => .5, 'Trust' => .3],
        ['Resentment' => .6, 'Fear' => .4, 'Submission' => .4], 'Indebted'],
    'grateful' => [['Gratitude' => .95, 'Affection' => .5, 'Loyalty' => .5, 'Trust' => .5],
        ['Resentment' => .5], null],
    'fanatical' => [['Admiration' => .95, 'Loyalty' => .95, 'Submission' => .8, 'Respect' => .7, 'Love' => .4],
        ['Fear' => .6, 'Submission' => .6], null],
    'admirer' => [['Admiration' => .9, 'Respect' => .7, 'Affection' => .4],
        ['Jealousy' => .5, 'Resentment' => .4], null],
    'awed' => [['Admiration' => .9, 'Respect' => .8, 'Submission' => .4, 'Fear' => .2],
        ['Fear' => .7, 'Submission' => .4], null],
    'respect' => [['Respect' => .9, 'Admiration' => .6, 'Trust' => .4],
        ['Rivalry' => .5, 'Distrust' => .4], null],
    'curious' => [['Admiration' => .5, 'Trust' => .2],
        ['Distrust' => .4], null],
    'neutral' => [['Respect' => .3, 'Trust' => .3],
        ['Distrust' => .4, 'Contempt' => .3], null],
    'pitying' => [['Affection' => .5, 'Protectiveness' => .5],
        ['Contempt' => .6], null],
    'obsessed' => [['Desire' => .9, 'Admiration' => .8, 'Love' => .5, 'Jealousy' => .5],
        ['Jealousy' => .7, 'Desire' => .5, 'Hate' => .5], null],
    'jealous' => [['Jealousy' => .7, 'Admiration' => .4],
        ['Jealousy' => .9, 'Resentment' => .6], null],
    'rival' => [['Rivalry' => .9, 'Respect' => .6],
        ['Rivalry' => .9, 'Resentment' => .6, 'Distrust' => .4], null],
    'suspicious' => [['Distrust' => .4, 'Trust' => .2, 'Respect' => .2],
        ['Distrust' => .95, 'Fear' => .3, 'Resentment' => .3], null],
    'dismissive' => [['Contempt' => .3, 'Respect' => .2],
        ['Contempt' => .9, 'Distrust' => .3], null],
    'contempt' => [['Contempt' => .4],
        ['Contempt' => .95, 'Resentment' => .5, 'Hate' => .4], null],
    'estranged' => [['Affection' => .5, 'Love' => .3, 'Resentment' => .3],
        ['Resentment' => .85, 'Distrust' => .7, 'Hate' => .3], 'Estranged'],
    'betrayed' => [['Resentment' => .4, 'Distrust' => .4, 'Affection' => .3],
        ['Resentment' => .95, 'Distrust' => .9, 'Hate' => .6], 'Betrayed'],
    'fearful' => [['Fear' => .5, 'Respect' => .5, 'Submission' => .4],
        ['Fear' => .95, 'Distrust' => .6, 'Submission' => .4], null],
    'avoidant' => [['Distrust' => .3],
        ['Distrust' => .7, 'Fear' => .5], null],
    'enemy' => [['Rivalry' => .5, 'Distrust' => .5],
        ['Hate' => .8, 'Resentment' => .8, 'Distrust' => .9, 'Contempt' => .5], null],
    'nemesis' => [['Rivalry' => .8, 'Distrust' => .6],
        ['Hate' => .95, 'Resentment' => .9, 'Distrust' => .95, 'Contempt' => .6, 'Rivalry' => .5], null],
    'predatory' => [['Desire' => .6, 'Contempt' => .4],
        ['Contempt' => .8, 'Desire' => .5, 'Hate' => .3], null],
];

const HISTORY_LABELS = ['Ex-Lover', 'Estranged', 'Betrayed'];
const STRENGTH_LABELS = ['Familial' => 'positive', 'Professional' => 'positive', 'Indebted' => 'magnitude'];

// Fallout 4 and generic group nouns.
const GROUP_WORDS = [
    'family', 'clan', 'guild', 'company', 'order', 'council', 'house', 'brotherhood', 'pack', 'tribe', 'cult',
    'circle', 'community', 'population', 'band', 'gang', 'crew', 'staff', 'folk', 'townsfolk', 'people', 'children',
    'village', 'hierarchy', 'leadership', 'authority', 'guard', 'forces', 'watch', 'men', 'townspeople', 'garrison',
    'faculty', 'underground', 'settlement', 'network', 'team', 'herd', 'wildlife', 'cattle', 'faithful', 'force',
    'camp', 'line', 'faction', 'organization', 'militia', 'security', 'caravan', 'syndicate', 'corps', 'division',
    'railroad', 'minutemen', 'institute', 'gunners', 'raiders', 'triggermen', 'settlers', 'doctors', 'traders',
    'scavengers', 'enclave', 'acadia', 'harbormen', 'disciples', 'operators', 'atom', 'vault', 'synths', 'ghouls',
    'mutants', 'mercenaries', 'merchants', 'citizens', 'residents',
];
const GROUP_PREFIXES = [
    'brotherhood', 'children', 'railroad', 'minutemen', 'institute', 'gunners', 'raiders', 'triggermen',
    'order', 'cult', 'tribe', 'clan', 'house', 'citizens', 'residents', 'settlers', 'doctors', 'traders', 'vault',
];
const GROUP_NAMES = [
    'the brotherhood', 'brotherhood of steel', 'the railroad', 'the minutemen', 'commonwealth minutemen',
    'the institute', 'the enclave', 'the pack', 'the disciples', 'the operators', 'children of atom',
    'church of the children of atom', 'the forged', 'the atom cats', 'diamond city security', 'bunker hill',
    'goodneighbor', 'acadia', 'far harbor',
];
const PERSON_NAMES = [
    'sturges', 'travis', 'travis miles', 'marcus', 'silas', 'desdemona', 'paladin danse', 'danse',
    'elder maxson', 'arthur maxson', 'proctor ingram', 'proctor teagan', 'proctor quinlan', 'scribe haylen',
    'knight rhys', 'rhys', 'preston garvey', 'nick valentine', 'piper', 'piper wright', 'john hancock', 'hancock',
    'robert maccready', 'maccready', 'deacon', 'cait', 'curie', 'strong', 'codsworth', 'dogmeat', 'x6-88', 'ada',
    'old longfellow', 'porter gage', 'mama murphy', 'marcy long', 'jun long', 'ronnie shaw', 'tinker tom',
    'doctor carrington', 'glory', 'father', 'shaun', 'kellogg', 'conrad kellogg', 'virgil', 'brian virgil',
    'kent connolly', 'magnolia', 'fahrenheit', 'bobbi no-nose', 'daisy', 'kl-e-0', 'arturo rodriguez',
    'myrna', 'percy', 'mayor mcdonough', 'ellie perkins', 'vadim bobrov', 'yefim bobrov', 'sheffield',
    'solomon', 'doctor sun', 'doctor crocker', 'moe cronin', 'polly', 'becky fallon', 'abbott', 'geneva',
    'danny sullivan', 'trashcan carla', 'cricket', 'lucas miller', 'doc weathers', 'kessler', 'deb',
    'old man stockton', 'joe savoldi', 'edward deegan', 'jack cabot', 'lorenzo cabot', 'emogene cabot',
    'wilhelmina cabot', 'pickman', 'honest dan', 'amelia stockton', 'dr. chambers', 'penny fitzgerald',
    'dima', 'kasumi nakano', 'kenji nakano', 'rei nakano', 'captain avery', 'allen lee', 'high confessor tectus',
    'grand zealot richter', 'colter', 'mason', 'nisha', 'mags black', 'william black', 'sierra petrovita',
];

/** @param array<string, true> $catalogNames */
function targetKind(string $name, array $catalogNames = []): string
{
    $lower = mb_strtolower(trim($name), 'UTF-8');
    $codename = preg_replace('/\s+/', '_', $lower) ?? $lower;
    if (isset($catalogNames[$codename]) || isset($catalogNames['fo4_' . $codename]) || in_array($lower, PERSON_NAMES, true)) {
        return 'npc';
    }
    if (in_array($lower, GROUP_NAMES, true)) {
        return 'group';
    }
    $head = explode(' of ', $lower)[0];
    $words = preg_split('/\s+/', trim($head)) ?: [''];
    $last = (string) end($words);
    if (in_array($last, GROUP_WORDS, true) || in_array($words[0], GROUP_PREFIXES, true)
        || (str_ends_with($last, 's') && !str_contains($last, '-') && !preg_match('/(ss|us|is|as)$/', $last))) {
        return 'group';
    }

    return 'npc';
}

/**
 * @param array<string, mixed> $legacy
 * @param array<string, true> $catalogNames
 * @param array<string, int> $counts
 * @param array<string, int> $types
 */
function convertLegacyRelationships(
    string $ownerName,
    array $legacy,
    array $catalogNames,
    array &$counts,
    array &$types,
    ?callable $onSkipPlayer = null
): string {
    $targets = [];
    foreach ($legacy as $name => $entry) {
        $name = (string) $name;
        if (strcasecmp(trim($name), 'player') === 0) {
            $counts['skipped_player'] = ($counts['skipped_player'] ?? 0) + 1;
            if ($onSkipPlayer !== null) {
                $onSkipPlayer($ownerName, $name);
            }
            continue;
        }
        if (!is_array($entry) || !isset($entry['type']) || !is_string($entry['type'])
            || !isset($entry['aff']) || (!is_int($entry['aff']) && !is_float($entry['aff']))) {
            throw new RuntimeException("Invalid legacy relationship entry ({$ownerName} -> {$name}).");
        }
        $type = strtolower(trim($entry['type']));
        $aff = (int) round((float) $entry['aff']);
        [$positive, $negative, $label] = RULES[$type]
            ?? throw new RuntimeException("No rule for type '{$type}' ({$ownerName} -> {$name}).");
        $vector = SentimentClassifier::zeroVector();
        foreach ($aff < 0 ? $negative : $positive as $dimension => $weight) {
            $vector[$dimension] = min(100, (int) round($weight * abs($aff)));
        }
        $texts = array_filter(
            array_intersect_key($entry, array_flip(['relation', 'note', 'best', 'worst'])),
            static fn ($text): bool => is_string($text) && trim($text) !== ''
        );
        $evidence = [];
        if ($label !== null) {
            $record = [
                'type' => $label,
                'source' => in_array($label, HISTORY_LABELS, true) ? 'History' : 'Context',
                'evidence' => $texts['relation'] ?? $texts['note'] ?? $type,
            ];
            if (isset(STRENGTH_LABELS[$label])) {
                $record['strength'] = STRENGTH_LABELS[$label] === 'positive' ? max(0, $aff) : abs($aff);
            }
            $evidence[] = $record;
        }
        $kind = targetKind($name, $catalogNames);
        $targets[$name] = ['kind' => $kind, 'vector' => $vector, 'evidence' => $evidence] + $texts;
        $types[$type] = ($types[$type] ?? 0) + 1;
        $counts['entries'] = ($counts['entries'] ?? 0) + 1;
        $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        $counts['evidence'] = ($counts['evidence'] ?? 0) + count($evidence);
    }

    $seed = ['format' => SentimentSeed::FORMAT, 'targets' => (object) $targets];
    $json = json_encode($seed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    SentimentSeed::validate($json);

    return $json;
}

/** @return array<string, true> */
function loadCatalogNames(string $serverRoot): array
{
    $names = [];
    $csvPath = $serverRoot . '/data/fallout4_named_bios.csv';
    if (is_file($csvPath)) {
        $handle = fopen($csvPath, 'rb');
        if ($handle !== false) {
            $header = fgetcsv($handle, 0, ',', '"', '');
            $idx = is_array($header) ? array_search('npc_name', $header, true) : false;
            if ($idx !== false) {
                while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    $npc = strtolower(trim((string) ($row[$idx] ?? '')));
                    if ($npc !== '') {
                        $names[$npc] = true;
                        if (str_starts_with($npc, 'fo4_')) {
                            $names[substr($npc, 4)] = true;
                        }
                    }
                }
            }
            fclose($handle);
        }
    }

    return $names;
}

/** @return array{counts: array<string, int>, types: array<string, int>, sha256: string} */
function convertCsvFile(string $source, string $target, array $catalogNames = []): array
{
    $content = is_file($source) ? file_get_contents($source) : false;
    if ($content === false) {
        throw new RuntimeException("Cannot read {$source}.");
    }
    $in = fopen('php://temp', 'r+b');
    fwrite($in, str_replace("\r\n", "\n", $content));
    rewind($in);

    $header = fgetcsv($in, 0, ',', '"', '');
    if (!is_array($header)) {
        fclose($in);
        throw new RuntimeException("CSV file {$source} has no header.");
    }
    $relIndex = array_search('relationships', $header, true);
    if ($relIndex === false) {
        $relIndex = array_search('sentiments', $header, true);
    }
    if ($relIndex === false) {
        fclose($in);
        throw new RuntimeException("CSV file {$source} has no relationships or sentiments column.");
    }
    $nameIndex = array_search('npc_name', $header, true);
    $header[$relIndex] = 'sentiments';

    $outRows = [$header];
    $counts = ['rows' => 0, 'entries' => 0, 'npc' => 0, 'group' => 0, 'evidence' => 0, 'skipped_player' => 0, 'invalid' => 0];
    $types = [];
    while (($row = fgetcsv($in, 0, ',', '"', '')) !== false) {
        if ($row === [null] || $row === []) {
            continue;
        }
        $ownerName = $nameIndex !== false ? (string) ($row[$nameIndex] ?? '') : 'row';
        $raw = trim((string) ($row[$relIndex] ?? ''));
        if ($raw !== '') {
            try {
                $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($decoded)) {
                    throw new InvalidArgumentException('relationships must be a JSON object.');
                }
                $row[$relIndex] = (($decoded['format'] ?? null) === SentimentSeed::FORMAT)
                    ? SentimentSeed::encode($raw)
                    : convertLegacyRelationships(
                        $ownerName,
                        $decoded,
                        $catalogNames,
                        $counts,
                        $types,
                        static function (string $owner, string $skipped): void {
                            fwrite(STDERR, "Warning: skipped forbidden '{$skipped}' target on {$owner}.\n");
                        }
                    );
            } catch (\Throwable $error) {
                $counts['invalid']++;
                fwrite(STDERR, "{$ownerName}: {$error->getMessage()}\n");
                continue;
            }
        } else {
            $row[$relIndex] = '';
        }
        $outRows[] = $row;
        $counts['rows']++;
    }
    fclose($in);

    if ($counts['invalid'] > 0) {
        throw new RuntimeException("Nothing written: {$counts['invalid']} rows are invalid.");
    }

    $out = fopen('php://temp', 'r+b');
    foreach ($outRows as $row) {
        fputcsv($out, $row, ',', '"', '', "\n");
    }
    rewind($out);
    $output = str_replace("\r\n", "\n", (string) stream_get_contents($out));
    fclose($out);
    file_put_contents($target, $output);

    arsort($types);

    return ['counts' => $counts, 'types' => $types, 'sha256' => hash('sha256', $output)];
}

/** @return array{counts: array<string, int>, types: array<string, int>, sha256: string} */
function convertJsonFile(string $source, string $target, array $catalogNames = []): array
{
    $content = is_file($source) ? file_get_contents($source) : false;
    if ($content === false) {
        throw new RuntimeException("Cannot read {$source}.");
    }
    $rows = json_decode(str_replace("\r\n", "\n", $content), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($rows)) {
        throw new RuntimeException("JSON file {$source} must decode to an array of rows.");
    }
    foreach ($rows as $row) {
        if (is_array($row) && isset($row['npc_name']) && is_string($row['npc_name'])) {
            $catalogNames[strtolower(trim($row['npc_name']))] = true;
        }
    }
    $counts = ['rows' => 0, 'entries' => 0, 'npc' => 0, 'group' => 0, 'evidence' => 0, 'skipped_player' => 0, 'invalid' => 0];
    $types = [];
    $outRows = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            $outRows[] = $row;
            continue;
        }
        $ownerName = (string) ($row['npc_name'] ?? 'row');
        if (array_key_exists('relationships', $row)) {
            $raw = $row['relationships'];
            unset($row['relationships']);
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $row['sentiments'] = null;
            } else {
                try {
                    $decoded = is_string($raw) ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : $raw;
                    if (!is_array($decoded)) {
                        throw new InvalidArgumentException('relationships must be a JSON object.');
                    }
                    $row['sentiments'] = convertLegacyRelationships(
                        $ownerName,
                        $decoded,
                        $catalogNames,
                        $counts,
                        $types,
                        static function (string $owner, string $skipped): void {
                            fwrite(STDERR, "Warning: skipped forbidden '{$skipped}' target on {$owner}.\n");
                        }
                    );
                } catch (\Throwable $error) {
                    $counts['invalid']++;
                    fwrite(STDERR, "{$ownerName}: {$error->getMessage()}\n");
                    continue;
                }
            }
        }
        $outRows[] = $row;
        $counts['rows']++;
    }
    if ($counts['invalid'] > 0) {
        throw new RuntimeException("Nothing written: {$counts['invalid']} rows are invalid.");
    }
    $output = json_encode($outRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    file_put_contents($target, $output);
    arsort($types);

    return ['counts' => $counts, 'types' => $types, 'sha256' => hash('sha256', $output)];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    [, $source, $target] = $argv + [null, null, null];
    if (!is_string($source) || !is_string($target)) {
        fwrite(STDERR, "Usage: php tools/sentiment-seeds/convert.php <old file (.csv|.json)> <new file (.csv|.json)>\n");
        exit(1);
    }
    $catalogNames = loadCatalogNames(dirname(__DIR__, 2));
    $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
    try {
        $result = $ext === 'json'
            ? convertJsonFile($source, $target, $catalogNames)
            : convertCsvFile($source, $target, $catalogNames);
    } catch (\Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
    echo json_encode(['counts' => $result['counts'], 'types' => $result['types']], JSON_PRETTY_PRINT), "\n";
    echo 'sha256 ', $result['sha256'], "\n";
}
