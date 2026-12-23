<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_topic.php';

const SYNTH_WORLDKNOWLEDGE_CATALOG_FIELDS = [
    'topic',
    'aliases',
    'topic_desc',
    'knowledge_class',
    'topic_desc_basic',
    'knowledge_class_basic',
    'tags',
    'category',
];

const SYNTH_WORLDKNOWLEDGE_CATEGORIES = [
    'artifact', 'armor', 'concept', 'creature', 'culture', 'event', 'faction',
    'flora', 'food_drink', 'history', 'item', 'location', 'medicine', 'organization',
    'person', 'robot', 'technology', 'vault', 'weapon',
];

/** Load and checksum-validate the shipped factory catalog without touching the database. */
function synthWorldKnowledgeLoadFactoryCatalog(string $rootPath): array
{
    $dataPath = rtrim($rootPath, '/\\') . DIRECTORY_SEPARATOR . 'data';
    $manifestPath = $dataPath . DIRECTORY_SEPARATOR . 'fallout_worldknowledge_manifest.json';
    if (!is_readable($manifestPath)) {
        throw new RuntimeException("World Knowledge manifest is not readable: {$manifestPath}");
    }
    $manifest = json_decode(strval(file_get_contents($manifestPath)), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || array_is_list($manifest)) {
        throw new RuntimeException('World Knowledge manifest must be a JSON object');
    }
    foreach (['catalog_id', 'catalog_version', 'display_name', 'csv_file', 'checksum_sha256', 'row_count'] as $field) {
        if (!array_key_exists($field, $manifest) || trim(strval($manifest[$field])) === '') {
            throw new RuntimeException("World Knowledge manifest is missing {$field}");
        }
    }
    if (strval($manifest['schema'] ?? '') !== 'synth.worldknowledge-catalog.v1'
        || strval($manifest['editorial_review']['status'] ?? '') !== 'approved') {
        throw new RuntimeException('World Knowledge manifest is not an approved parity-v1 catalog');
    }
    $catalogId = trim(strval($manifest['catalog_id']));
    $catalogVersion = trim(strval($manifest['catalog_version']));
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,100}$/', $catalogId)
        || !preg_match('/^[a-z0-9][a-z0-9._-]{0,100}$/', $catalogVersion)) {
        throw new RuntimeException('World Knowledge catalog identity contains unsupported characters');
    }
    $csvFile = basename(strval($manifest['csv_file']));
    $csvPath = $dataPath . DIRECTORY_SEPARATOR . $csvFile;
    if (!is_readable($csvPath)) {
        throw new RuntimeException("World Knowledge catalog is not readable: {$csvPath}");
    }
    $actualChecksum = hash_file('sha256', $csvPath);
    if (!is_string($actualChecksum) || !hash_equals(strtolower(strval($manifest['checksum_sha256'])), $actualChecksum)) {
        throw new RuntimeException('World Knowledge catalog checksum does not match its manifest');
    }
    $vocabularyFile = basename(strval($manifest['knowledge_vocabulary']['file'] ?? ''));
    $vocabularyChecksum = strtolower(strval($manifest['knowledge_vocabulary']['checksum_sha256'] ?? ''));
    $vocabularyPath = $dataPath . DIRECTORY_SEPARATOR . $vocabularyFile;
    if ($vocabularyFile === '' || !is_readable($vocabularyPath)) {
        throw new RuntimeException('World Knowledge canonical vocabulary is not readable');
    }
    $actualVocabularyChecksum = hash_file('sha256', $vocabularyPath);
    $vocabulary = json_decode(strval(file_get_contents($vocabularyPath)), true, 512, JSON_THROW_ON_ERROR);
    if (!is_string($actualVocabularyChecksum)
        || !hash_equals($vocabularyChecksum, $actualVocabularyChecksum)
        || strval($vocabulary['canonical_style'] ?? '') !== 'lowercase_snake_case') {
        throw new RuntimeException('World Knowledge canonical vocabulary does not match its manifest');
    }

    $handle = fopen($csvPath, 'rb');
    if ($handle === false) {
        throw new RuntimeException("Unable to open World Knowledge catalog: {$csvPath}");
    }
    $rows = [];
    $seenTopics = [];
    try {
        $header = fgetcsv($handle, 0, ',', '"', '\\');
        if ($header !== SYNTH_WORLDKNOWLEDGE_CATALOG_FIELDS) {
            throw new RuntimeException('World Knowledge catalog header does not match parity-v1');
        }
        while (($values = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (count($values) !== count(SYNTH_WORLDKNOWLEDGE_CATALOG_FIELDS)) {
                throw new RuntimeException('World Knowledge catalog contains a malformed row');
            }
            $row = array_combine(SYNTH_WORLDKNOWLEDGE_CATALOG_FIELDS, $values);
            if (!is_array($row)) {
                throw new RuntimeException('Unable to map a World Knowledge catalog row');
            }
            $row = array_map(static fn(mixed $value): string => trim(strval($value)), $row);
            synthWorldKnowledgeValidateFactoryRow($row, $seenTopics);
            $row['canonical_topic'] = $row['topic'];
            $row['content_hash'] = synthWorldKnowledgeContentHash($row);
            $seenTopics[$row['canonical_topic']] = true;
            $rows[] = $row;
        }
    } finally {
        fclose($handle);
    }
    if (count($rows) !== intval($manifest['row_count'])) {
        throw new RuntimeException('World Knowledge catalog row count does not match its manifest');
    }
    synthWorldKnowledgeValidateAliasOwnership($rows);

    return [
        'manifest' => $manifest,
        'rows' => $rows,
        'csv_path' => $csvPath,
        'checksum_sha256' => $actualChecksum,
    ];
}

function synthWorldKnowledgeValidateFactoryRow(array $row, array $seenTopics = []): void
{
    $canonical = synthWorldKnowledgeNormalizeCanonicalTopic($row['topic'] ?? '');
    if ($canonical === '' || $canonical !== strval($row['topic'] ?? '') || !preg_match('/^[a-z0-9_]+$/', $canonical)) {
        throw new RuntimeException('World Knowledge catalog contains an invalid canonical topic');
    }
    if (isset($seenTopics[$canonical])) {
        throw new RuntimeException("World Knowledge catalog contains duplicate topic {$canonical}");
    }
    $basicText = trim(strval($row['topic_desc_basic'] ?? ''));
    $advancedWordCount = count(preg_split(
        '/\s+/u',
        trim(strval($row['topic_desc'] ?? '')),
        -1,
        PREG_SPLIT_NO_EMPTY
    ));
    $basicWordCount = count(preg_split(
        '/\s+/u',
        $basicText,
        -1,
        PREG_SPLIT_NO_EMPTY
    ));
    // The attributed Fallout 4 starter catalog intentionally uses concise articles.
    if ($advancedWordCount < 40 || $advancedWordCount > 280
        || ($basicText !== '' && ($basicWordCount < 20 || $basicWordCount > 220))) {
        throw new RuntimeException("World Knowledge article lengths are outside reviewed bounds for {$canonical}");
    }
    if (trim(strval($row['topic_desc'] ?? '')) === '') {
        throw new RuntimeException("World Knowledge catalog is missing advanced text for {$canonical}");
    }
    foreach (['category'] as $required) {
        if (trim(strval($row[$required] ?? '')) === '') {
            throw new RuntimeException("World Knowledge catalog is missing {$required} for {$canonical}");
        }
    }
    if (trim(strval($row['tags'] ?? '')) === '') {
        throw new RuntimeException("World Knowledge catalog is missing reviewed tags for {$canonical}");
    }
    if (!in_array(strtolower(strval($row['category'] ?? '')), SYNTH_WORLDKNOWLEDGE_CATEGORIES, true)) {
        throw new RuntimeException("World Knowledge catalog contains an unsupported category for {$canonical}");
    }
    $tags = array_values(array_unique(array_filter(array_map(
        static fn(string $value): string => strtolower(trim($value)),
        explode(',', strval($row['tags'] ?? ''))
    ))));
    if (count($tags) < 4 || count($tags) > 8) {
        throw new RuntimeException("World Knowledge catalog requires four to eight tags for {$canonical}");
    }
    foreach ($tags as $tag) {
        $words = preg_split('/\s+/u', $tag) ?: [];
        if (count($words) < 2 || count($words) > 5 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .\'-]*$/u', $tag)) {
            throw new RuntimeException("World Knowledge catalog contains an invalid tag for {$canonical}");
        }
    }
    foreach (['knowledge_class', 'knowledge_class_basic'] as $field) {
        if (str_contains(strval($row[$field] ?? ''), '&') || str_contains(strval($row[$field] ?? ''), '|')) {
            throw new RuntimeException("World Knowledge catalog contains a compound access rule for {$canonical}");
        }
        $rawClasses = preg_split('/[,;]+/', strval($row[$field] ?? '')) ?: [];
        $seenClasses = [];
        foreach ($rawClasses as $class) {
            $class = trim($class);
            if ($class === '') {
                continue;
            }
            if (!preg_match('/^!?[a-z0-9][a-z0-9_]{0,100}$/', $class)
                || synthWorldKnowledgeNormalizeAccessTag($class) !== $class) {
                throw new RuntimeException("World Knowledge catalog contains unsupported access tag {$class} for {$canonical}");
            }
            if (isset($seenClasses[$class])) {
                throw new RuntimeException("World Knowledge catalog repeats access tag {$class} for {$canonical}");
            }
            $seenClasses[$class] = true;
        }
    }
    $tierConflicts = synthWorldKnowledgeAccessTierConflicts(
        $row['knowledge_class'] ?? '',
        $row['knowledge_class_basic'] ?? ''
    );
    if ($tierConflicts['duplicates'] !== []) {
        throw new RuntimeException(
            "World Knowledge catalog repeats access tags across tiers for {$canonical}: "
            . implode(', ', $tierConflicts['duplicates'])
        );
    }
    if ($tierConflicts['contradictions'] !== []) {
        throw new RuntimeException(
            "World Knowledge catalog contradicts access tags across tiers for {$canonical}: "
            . implode(', ', $tierConflicts['contradictions'])
        );
    }
}

/** Reject aliases that duplicate a canonical topic or belong to more than one article. */
function synthWorldKnowledgeValidateAliasOwnership(array $rows): void
{
    $owners = [];
    foreach ($rows as $row) {
        $topic = strval($row['topic'] ?? '');
        $key = synthWorldKnowledgeComparableTopic($topic);
        if ($key !== '') {
            $owners[$key] = $topic;
        }
    }
    foreach ($rows as $row) {
        $topic = strval($row['topic'] ?? '');
        foreach (synthWorldKnowledgeSplitAliases($row['aliases'] ?? '') as $alias) {
            $key = synthWorldKnowledgeComparableTopic($alias);
            if ($key === '' || $key === synthWorldKnowledgeComparableTopic($topic)) {
                throw new RuntimeException("World Knowledge catalog contains a duplicate alias for {$topic}");
            }
            if (isset($owners[$key]) && $owners[$key] !== $topic) {
                throw new RuntimeException("World Knowledge alias {$alias} conflicts with {$owners[$key]}");
            }
            $owners[$key] = $topic;
        }
    }
}

function synthWorldKnowledgeContentHash(array $row): string
{
    $payload = [];
    foreach (SYNTH_WORLDKNOWLEDGE_CATALOG_FIELDS as $field) {
        $payload[$field] = trim(strval($row[$field] ?? ''));
    }
    return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** Validate NPC access tags before the bundle starts writing any database rows. */
function synthWorldKnowledgeLoadNpcAccessTags(string $rootPath): array
{
    $path = rtrim($rootPath, '/\\') . DIRECTORY_SEPARATOR . 'data'
        . DIRECTORY_SEPARATOR . 'fallout_worldknowledge_npc_tags.csv';
    if (!is_readable($path)) {
        throw new RuntimeException("Fallout NPC World Knowledge tags are not readable: {$path}");
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to open Fallout NPC World Knowledge tags');
    }
    $rows = [];
    try {
        if (fgetcsv($handle, 0, ',', '"', '\\') !== ['npc_name', 'worldknowledge_tags', 'prior_seed_sha256']) {
            throw new RuntimeException('Fallout NPC World Knowledge tag header is invalid');
        }
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (count($row) !== 3) {
                throw new RuntimeException('Fallout NPC World Knowledge tag row is malformed');
            }
            $npcName = trim(strval($row[0]));
            $tags = array_values(array_unique(array_filter(array_map(
                'synthWorldKnowledgeNormalizeAccessTag',
                explode(',', strval($row[1]))
            ))));
            if ($npcName === '') {
                throw new RuntimeException('Fallout NPC World Knowledge tag row has no NPC name');
            }
            $rawTags = array_values(array_filter(
                array_map('trim', explode(',', strval($row[1]))),
                static fn(string $tag): bool => $tag !== ''
            ));
            foreach ($rawTags as $index => $tag) {
                if (!preg_match('/^[a-z0-9][a-z0-9_]{0,100}$/', $tag)
                    || ($tags[$index] ?? '') !== $tag) {
                    throw new RuntimeException("Fallout NPC template {$npcName} contains unsupported access tag {$tag}");
                }
            }
            $priorSeedHash = strtolower(trim(strval($row[2])));
            if ($priorSeedHash !== '' && !preg_match('/^[a-f0-9]{64}$/', $priorSeedHash)) {
                throw new RuntimeException("Fallout NPC template {$npcName} contains an invalid prior seed hash");
            }
            $rows[] = ['npc_name' => $npcName, 'tags' => implode(',', $tags),
                'prior_seed_sha256' => $priorSeedHash];
        }
    } finally {
        fclose($handle);
    }
    return $rows;
}

/** Seed controlled factory NPC knowledge tags without replacing user-authored template values. */
function synthWorldKnowledgeInstallNpcAccessTags(object $db, string $rootPath): int
{
    $seedRows = synthWorldKnowledgeLoadNpcAccessTags($rootPath);
    if ($seedRows === []) {
        return 0;
    }
    $existingRows = \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->worldknowledgeTagsForSeed($seedRows);
    if (!is_array($existingRows)) {
        throw new RuntimeException('Unable to inspect existing Fallout NPC World Knowledge tags');
    }
    $updates = [];
    foreach ($existingRows as $existingRow) {
        $currentRaw = trim(strval($existingRow['worldknowledge_tags'] ?? ''));
        $seedTags = array_values(array_filter(explode(',', strval($existingRow['seed_tags'] ?? ''))));
        $currentTags = array_values(array_unique(array_filter(array_map(
            'synthWorldKnowledgeNormalizeAccessTag',
            explode(',', $currentRaw)
        ))));
        sort($currentTags);
        sort($seedTags);
        $identityTag = synthWorldKnowledgeNormalizeAccessTag(strval($existingRow['npc_name'] ?? ''));
        $recognizedSeedVariants = [$seedTags];
        foreach ([
            ['common'],
            [$identityTag],
            ['knowall'],
            ['common', $identityTag],
            ['knowall', $identityTag],
            ['common', 'knowall'],
            ['common', 'knowall', $identityTag],
        ] as $legacyExtras) {
            $legacySeedTags = array_values(array_unique(array_filter(array_merge($seedTags, $legacyExtras))));
            sort($legacySeedTags);
            $recognizedSeedVariants[] = $legacySeedTags;
        }
        $legacyCurrentTags = $currentTags;
        $legacyCurrentTags[] = 'common';
        $legacyCurrentTags = array_values(array_unique($legacyCurrentTags));
        sort($legacyCurrentTags);
        $priorSeedHash = trim(strval($existingRow['prior_seed_sha256'] ?? ''));
        $matchesPriorSeed = $priorSeedHash !== '' && (
            hash_equals($priorSeedHash, hash('sha256', $currentRaw))
            || hash_equals($priorSeedHash, hash('sha256', implode(',', $currentTags)))
            || hash_equals($priorSeedHash, hash('sha256', implode(',', $legacyCurrentTags)))
        );
        $matchesRecognizedSeed = in_array($currentTags, $recognizedSeedVariants, true);
        if ($currentRaw !== '' && !$matchesPriorSeed && !$matchesRecognizedSeed) {
            continue;
        }
        $updates[] = [strval($existingRow['npc_name'] ?? ''), implode(',', $seedTags)];
    }
    if ($updates === []) {
        return 0;
    }
    $updated = \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->updateWorldknowledgeTags($updates);
    if ($updated === null) {
        throw new RuntimeException('Unable to install Fallout NPC World Knowledge tags');
    }
    return $updated;
}

/** Prevent an incomplete factory catalog from becoming the runtime projection. */
function synthWorldKnowledgeAssertCatalogComplete(object $db, string $catalogId, string $catalogVersion): int
{
    $catalog = \Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao::current($db)->completeness($catalogId, $catalogVersion);
    if (!is_array($catalog) || $catalog === []) {
        throw new RuntimeException("World Knowledge catalog {$catalogId}/{$catalogVersion} is not installed");
    }
    $expectedRows = intval($catalog['expected_rows'] ?? -1);
    $installedRows = intval($catalog['installed_rows'] ?? -1);
    if ($expectedRows < 0 || $installedRows !== $expectedRows) {
        throw new RuntimeException(
            "World Knowledge catalog {$catalogId}/{$catalogVersion} is incomplete: "
            . "expected {$expectedRows} factory articles, found {$installedRows}"
        );
    }
    return $installedRows;
}

/** Validate and synchronize the checked-in factory dataset in one transaction. */
function synthWorldKnowledgeInstallFactoryCatalog(object $db, string $rootPath, bool $manageTransaction = true): array
{
    if (!method_exists($db, 'execQuery') || !method_exists($db, 'fetchOne')
        || !method_exists($db, 'fetchAll') || !method_exists($db, 'escapeLiteral')) {
        throw new InvalidArgumentException('World Knowledge catalog installation requires the PostgreSQL database adapter');
    }
    $catalog = synthWorldKnowledgeLoadFactoryCatalog($rootPath);
    $manifest = $catalog['manifest'];
    $catalogId = trim(strval($manifest['catalog_id']));
    $catalogVersion = trim(strval($manifest['catalog_version']));
    $displayName = trim(strval($manifest['display_name']));
    $checksum = strval($catalog['checksum_sha256']);
    $manifestJson = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (!$manageTransaction && (!method_exists($db, 'isTransactionIdle') || $db->isTransactionIdle() !== false)) {
        throw new LogicException('World Knowledge catalog installation requires an active caller-owned transaction');
    }
    if ($manageTransaction && method_exists($db, 'isTransactionIdle') && $db->isTransactionIdle() !== true) {
        throw new LogicException('World Knowledge catalog installation cannot own an existing transaction');
    }

    $transactionOpen = false;
    try {
        if ($manageTransaction && !(new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->begin()) {
            throw new RuntimeException('Unable to begin World Knowledge catalog installation');
        }
        $transactionOpen = $manageTransaction;
        $phase2Tables = $db->fetchOne(
            "SELECT to_regclass('public.core_worldknowledge_catalog_state') AS state_tbl, "
            . "to_regclass('public.core_worldknowledge_custom') AS custom_tbl"
        );
        $hasCatalogStateTable = is_array($phase2Tables) && trim(strval($phase2Tables['state_tbl'] ?? '')) !== '';
        $hasCustomTable = is_array($phase2Tables) && trim(strval($phase2Tables['custom_tbl'] ?? '')) !== '';
        if ($hasCatalogStateTable) {
            $locked = $db->fetchOne('SELECT id FROM public.core_worldknowledge_catalog_state WHERE id = 1 FOR UPDATE');
            if (!is_array($locked) || intval($locked['id'] ?? 0) !== 1) {
                throw new RuntimeException('The World Knowledge catalog state row is missing; run the database migrations.');
            }
        }
        if ($hasCustomTable) {
            $factoryTopics = array_values(array_map(
                static fn (array $r): string => (string) $r['canonical_topic'],
                $catalog['rows']
            ));
            $collisions = \Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao::current($db)->customOnlyTopicsIn($factoryTopics);
            if ($collisions !== []) {
                throw new DomainException(
                    \Synth\Core\Entities\System\WorldKnowledgeCatalogState::COLLISION . ': ' . count($collisions)
                    . ' factory catalog topic(s) collide with authored custom-only topics: '
                    . implode(', ', array_slice($collisions, 0, 50))
                    . '. Export, review and resolve them before syncing; nothing was imported.'
                );
            }
        }

        foreach (['worldknowledge_topic_unique_idx', 'worldknowledge_canonical_topic_unique_idx'] as $legacyIndex) {
            if (!(new \Synth\Core\DbManager\Dao\WorldknowledgeInstallDao($db))->dropLegacyIndex($legacyIndex)) {
                throw new RuntimeException("Unable to remove obsolete World Knowledge index {$legacyIndex}");
            }
        }
        // Legacy seeds and user imports can be identical. Only factory ownership permits replacement.
        $articles = \Synth\Core\DbManager\Dao\WorldknowledgeArticleDao::current($db);
        $catalogs = \Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao::current($db);
        if (!$articles->deleteFactoryRows()) {
            throw new RuntimeException('Unable to replace World Knowledge factory rows');
        }
        if (!$articles->detachCustomRowsFromCatalog()) {
            throw new RuntimeException('Unable to detach custom World Knowledge rows from factory metadata');
        }
        if (!$catalogs->deleteAll()) {
            throw new RuntimeException('Unable to replace World Knowledge catalog metadata');
        }
        if (!$catalogs->insertActive($catalogId, $catalogVersion, $displayName, $checksum, count($catalog['rows']), $manifestJson)) {
            throw new RuntimeException('Unable to record World Knowledge catalog manifest');
        }
        foreach ($catalog['rows'] as $row) {
            if (!$articles->insertFactoryRow($row, $catalogId, $catalogVersion)) {
                throw new RuntimeException("Unable to install World Knowledge article {$row['canonical_topic']}");
            }
        }

        $npcTemplateTagsInstalled = synthWorldKnowledgeInstallNpcAccessTags($db, $rootPath);
        synthWorldKnowledgeAssertCatalogComplete($db, $catalogId, $catalogVersion);

        $subjectsReport = ['csv_rows' => 0, 'subject_bindings' => 0, 'reader_tag_topics' => 0];
        $hasCatalogState = $db->fetchOne("SELECT to_regclass('public.core_worldknowledge_catalog_state') AS tbl");
        if (is_array($hasCatalogState) && trim(strval($hasCatalogState['tbl'] ?? '')) !== '') {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $manifestPath = rtrim($rootPath, '/\\') . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'fallout_worldknowledge_manifest.json';
            $manifestSha = is_readable($manifestPath) ? strval(hash_file('sha256', $manifestPath)) : hash('sha256', $manifestJson);
            $stateDao = \Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao::current($db);
            $stateDao->writeMarker($catalogId, $catalogVersion, $checksum, $manifestSha, count($catalog['rows']), $now);
            $subjectsCsv = rtrim($rootPath, '/\\') . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'fallout_worldknowledge_subjects.csv';
            if (is_readable($subjectsCsv)) {
                $subjectsReport = \Synth\Managers\WorldKnowledgeManager\PersonSubjects::syncFromCsv($db, $rootPath, $catalogVersion);
                $stateDao->writeSupplementMarker(
                    'subjects',
                    $subjectsReport['catalog_version'],
                    $subjectsReport['sha256'],
                    $subjectsReport['sha256'],
                    0,
                    $now,
                    [
                        'csv_row_count' => $subjectsReport['csv_rows'],
                        'subject_count' => $subjectsReport['subject_bindings'],
                        'reader_tag_topics' => $subjectsReport['reader_tag_topics'],
                    ]
                );
            }
        }

        if ($manageTransaction && !(new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->commit()) {
            throw new RuntimeException('Unable to commit World Knowledge catalog installation');
        }
        $transactionOpen = false;
    } catch (Throwable $exception) {
        if ($transactionOpen) {
            (new \Synth\Core\DbManager\Dao\SessionTransactionDao($db))->rollback();
        }
        throw $exception;
    }

    return [
        'catalog_id' => $catalogId,
        'catalog_version' => $catalogVersion,
        'checksum_sha256' => $checksum,
        'row_count' => count($catalog['rows']),
        'synchronized' => true,
        'legacy_seed_rows_removed' => 0,
        'npc_template_tags_installed' => $npcTemplateTagsInstalled ?? 0,
        'subjects_installed' => $subjectsReport['subject_bindings'],
        'reader_tag_topics_installed' => $subjectsReport['reader_tag_topics'],
    ];
}
