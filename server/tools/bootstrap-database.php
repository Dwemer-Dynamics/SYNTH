<?php

$root = dirname(__DIR__);

require_once $root . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "runtime_bootstrap.php";
require_once $root . DIRECTORY_SEPARATOR . "managers/ListenerManager/Native/synth_runtime.php";

try {
    // One bootstrap reads conf.php once and connects through the exception path: the legacy constructor's plaintext
    // exit would end this command with status 0 when PostgreSQL is unreachable. UTF8 is checked before migrations.
    synthRuntimeBootstrap($root, [
        'throw_db_connection_errors' => true,
        'load_general_settings' => false,
        'load_stt_connector' => false,
    ]);
    if (!synthRuntimeDatabaseEncodingIsSupported()) {
        throw new \RuntimeException(synthRuntimeDatabaseEncodingError());
    }
    // This CLI session owns the lock across the separate migration connection, settings and content.
    // The database releases it on process exit, including failed and interrupted installs.
    $installer = new \Synth\Core\DbManager\Dao\WorldknowledgeInstallDao(\Synth\Bootstrap::db());
    $installer->lockBootstrap();
    synthRuntimeApplyBootstrapOptions($root, [
        'run_db_updates' => true,
        'load_general_settings' => true,
        'load_stt_connector' => true,
        'load_tts_connector' => false,
        'load_player_name' => true,
        'load_narrator' => true,
    ]);
} catch (\Throwable $error) {
    // Message only: a default CLI trace can print call arguments.
    fwrite(STDERR, "SYNTH database bootstrap failed: " . $error->getMessage() . "\n");
    exit(1);
}

$db = \Synth\Bootstrap::db() ?? null;
if (!$db) {
    fwrite(STDERR, "SYNTH database bootstrap failed: no database connection was created.\n");
    exit(1);
}

if (!synthRuntimeDatabaseEncodingIsSupported()) {
    fwrite(STDERR, synthRuntimeDatabaseEncodingError() . "\n");
    exit(1);
}

if (synthRuntimeNeedsDbUpdates()) {
    fwrite(STDERR, "SYNTH database bootstrap failed: required schema objects or migration versions are still missing.\n");
    exit(1);
}

// The baseline migration and the first request seed core_action only once, so later built-in actions arrive here.
try {
    $actionSeed = \Synth\Managers\ActionsManager\ActionSeedSync::sync($db, $root);
} catch (\Throwable $error) {
    fwrite(STDERR, "SYNTH database bootstrap failed: built-in action sync failed: " . $error->getMessage() . "\n");
    exit(1);
}

$versionRows = $db->fetchAll("SELECT COUNT(*) AS count FROM public.core_catalog_version");
$seedRows = $db->fetchAll("
    SELECT 'core_action' AS seed_name, COUNT(*) AS row_count, COUNT(DISTINCT code_name) AS unique_count
      FROM public.core_action
    UNION ALL
    SELECT 'prompts', COUNT(*), COUNT(DISTINCT prompt_key)
      FROM public.core_prompt
    UNION ALL
    SELECT 'bio_templates', COUNT(*), COUNT(DISTINCT lower(npc_name))
      FROM public.core_npc_biography_template
    UNION ALL
    SELECT 'descriptions', COUNT(*), COUNT(DISTINCT lower(plugin || ':' || baseid))
      FROM public.core_item_description
    UNION ALL
    SELECT 'general_settings', COUNT(*), COUNT(DISTINCT config_key)
      FROM public.core_config_setting WHERE scope = 'general'
");

$seedMinimums = [
    'core_action' => 26,
    'prompts' => 47,
    // FO4 actor and item records arrive from the runtime; zero is a valid clean baseline.
    'bio_templates' => 0,
    'descriptions' => 0,
    'general_settings' => count(array_unique(synthGetManagedGeneralSettingIds())),
];
$seedCounts = [];
foreach ($seedRows as $seedRow) {
    $seedName = strval($seedRow['seed_name'] ?? '');
    $rowCount = intval($seedRow['row_count'] ?? 0);
    $uniqueCount = intval($seedRow['unique_count'] ?? 0);
    if ($seedName === '' || $rowCount !== $uniqueCount || $rowCount < intval($seedMinimums[$seedName] ?? 1)) {
        fwrite(STDERR, "SYNTH database bootstrap failed: seed verification failed for {$seedName}.\n");
        exit(1);
    }
    $seedCounts[$seedName] = $rowCount;
}

foreach ($seedMinimums as $seedName => $minimum) {
    if (!isset($seedCounts[$seedName])) {
        fwrite(STDERR, "SYNTH database bootstrap failed: seed verification did not return {$seedName}.\n");
        exit(1);
    }
}

$versionCount = intval($versionRows[0]["count"] ?? 0);

// The owner records the 1.0.0 release baseline before any later migration; a bootstrap without it is incomplete.
$migrationRows = $db->fetchAll("SELECT version FROM synth_meta.doctrine_migration_versions ORDER BY version");
$migrationVersions = array_map(static fn(array $row): string => strval($row['version'] ?? ''), is_array($migrationRows) ? $migrationRows : []);
if (!in_array('Synth\\Migrations\\Version00000000000001', $migrationVersions, true)) {
    fwrite(STDERR, "SYNTH database bootstrap failed: the 1.0.0 release schema baseline is not recorded.\n");
    exit(1);
}

// Install, update and restore all come here, so the shipped catalog packs are synchronized every time. Only changed
// packs import; custom rows and edited NPC profiles are never written (managers/CatalogSync).
try {
    $catalog = \Synth\Managers\CatalogSync\CatalogSync::sync($db, $root);
} catch (\Throwable $error) {
    fwrite(STDERR, "SYNTH database bootstrap failed: catalog content sync failed: " . $error->getMessage()
        . "\nThe schema is installed; run php bin/catalog-sync.php import to retry the content.\n");
    exit(1);
}
if (!$catalog['readiness']['ready']) {
    fwrite(STDERR, "SYNTH database bootstrap failed: catalog tables are empty after sync: "
        . implode(', ', $catalog['readiness']['empty']) . ".\n");
    exit(1);
}

// The frozen 1.0.0 baseline seeds ddistro pockettts with http://127.0.0.1:8024 (Python PocketTTS), while
// DwemerDistro runs audiocpp_server on http://127.0.0.1:8086. Re-point stale loopback :8024 rows when :8024 is
// closed and :8086/health responds HTTP 200 so fresh installs synthesize speech immediately.
$pocketTtsUpdated = [];
try {
    $ttsRows = $db->fetchAll("SELECT id, label, url FROM public.core_tts_connector WHERE lower(trim(driver)) = 'pockettts' ORDER BY id");
    $legacyRows = [];
    foreach (is_array($ttsRows) ? $ttsRows : [] as $ttsRow) {
        $rawUrl = trim(strval($ttsRow['url'] ?? ''));
        $parts = parse_url(rtrim($rawUrl, '/'));
        if (!is_array($parts)) {
            continue;
        }
        $scheme = strtolower(strval($parts['scheme'] ?? ''));
        $host = strtolower(strval($parts['host'] ?? ''));
        $port = intval($parts['port'] ?? 0);
        $path = rtrim(strval($parts['path'] ?? ''), '/');
        if ($scheme === 'http'
            && in_array($host, ['127.0.0.1', 'localhost'], true)
            && $port === 8024
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])
            && ($path === '' || $path === '/tts_to_audio')) {
            $legacyRows[] = [
                'id' => intval($ttsRow['id'] ?? 0),
                'label' => strval($ttsRow['label'] ?? ''),
                'url' => $rawUrl,
            ];
        }
    }

    if ($legacyRows !== []) {
        $legacyListening = false;
        $errno = 0;
        $errstr = '';
        $sock = @fsockopen('127.0.0.1', 8024, $errno, $errstr, 0.25);
        if (is_resource($sock)) {
            fclose($sock);
            $legacyListening = true;
        }

        $audioCppHealthy = false;
        if (!$legacyListening) {
            if (function_exists('curl_init')) {
                $ch = curl_init('http://127.0.0.1:8086/health');
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT_MS => 350,
                        CURLOPT_TIMEOUT_MS => 1000,
                    ]);
                    $body = curl_exec($ch);
                    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
                    $curlErr = curl_errno($ch);
                    curl_close($ch);
                    $audioCppHealthy = ($body !== false && $curlErr === 0 && $code === 200);
                }
            } else {
                $ctx = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);
                $body = @file_get_contents('http://127.0.0.1:8086/health', false, $ctx);
                $statusLine = isset($http_response_header) && is_array($http_response_header) ? strval($http_response_header[0] ?? '') : '';
                $audioCppHealthy = ($body !== false && preg_match('/\s200(?:\s|$)/', $statusLine) === 1);
            }
        }

        if (!$legacyListening && $audioCppHealthy) {
            foreach ($legacyRows as $legacyRow) {
                if ($legacyRow['id'] <= 0) {
                    continue;
                }
                if ($db->execQuery("UPDATE public.core_tts_connector SET url = \$1 WHERE id = \$2", ['http://127.0.0.1:8086', $legacyRow['id']]) !== false) {
                    $pocketTtsUpdated[] = $legacyRow;
                }
            }
        }
    }
} catch (\Throwable $error) {
    fwrite(STDERR, "Warning: PocketTTS :8024 -> :8086 check skipped: " . $error->getMessage() . "\n");
}

// Clean any legacy schema-seed TTS connector metadata rows (where metadata still holds schema definitions like
// {"type":"url",...} from the frozen 1.0.0 baseline) into clean scalar defaults so SavedConnectorProbe and runtime
// overrides work cleanly on fresh installs (D-P1-6).
$ttsSchemaRowsCleaned = 0;
try {
    $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
    foreach ($ttsConnector->readAll() as $ttsRow) {
        if (!is_array($ttsRow) || !$ttsConnector->isSchemaSeedRow($ttsRow)) {
            continue;
        }
        $ttsId = intval($ttsRow['id'] ?? 0);
        if ($ttsId <= 0) {
            continue;
        }
        $cleanMeta = $ttsConnector->applyForcedMetadataDefaults(strval($ttsRow['driver'] ?? ''), []);
        $encodedMeta = json_encode($cleanMeta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($encodedMeta)
            && $db->execQuery("UPDATE public.core_tts_connector SET metadata = \$1 WHERE id = \$2", [$encodedMeta, $ttsId]) !== false) {
            $ttsSchemaRowsCleaned++;
        }
    }
} catch (\Throwable $error) {
    fwrite(STDERR, "Warning: TTS connector schema-seed cleanup skipped: " . $error->getMessage() . "\n");
}

// Align fresh-user feature defaults with CHIM 4 parity without overwriting existing operator choices (D-P1-8).
$freshDefaultsSeeded = 0;
try {
    $chim4ParityDefaults = [
        'BGL_ENABLED' => 'true',
        'BGL_AUTO_ENROLL' => 'true',
        'BIOGRAPHY_AUTOFILL_ENABLED' => 'true',
        'MIDDLE_TERM_MEMORY_ENABLED' => 'true',
        'SPEECH_ECHO_GUARD' => 'true',
        'SPEECH_FILLER_FILTER' => 'true',
        'ITEM_AUTO_DESCRIPTIONS_ENABLED' => 'true',
    ];
    foreach ($chim4ParityDefaults as $settingKey => $settingValue) {
        $desc = synthGetSchemaDescription($settingKey);
        $inserted = $db->execQuery(
            "INSERT INTO public.core_config_setting (scope, config_key, config_value, description)
             VALUES ('general', \$1, \$2, \$3)
             ON CONFLICT (scope, config_key) DO NOTHING",
            [$settingKey, $settingValue, $desc]
        );
        if ($inserted !== false) {
            $freshDefaultsSeeded++;
        }
    }
} catch (\Throwable $error) {
    fwrite(STDERR, "Warning: fresh-user default alignment skipped: " . $error->getMessage() . "\n");
}

echo "SYNTH database bootstrap complete.\n";
echo "core_catalog_version rows: {$versionCount}\n";
echo "schema verification: complete\n";
echo "schema migrations recorded: " . count($migrationVersions) . " (latest " . end($migrationVersions) . ")\n";
echo "built-in actions: {$actionSeed['added']} added, {$actionSeed['updated']} updated, {$actionSeed['removed']} removed\n";
if ($ttsSchemaRowsCleaned > 0) {
    echo "tts connector schema rows cleaned: {$ttsSchemaRowsCleaned}\n";
}
if ($freshDefaultsSeeded > 0) {
    echo "fresh-user parity defaults ensured: {$freshDefaultsSeeded}\n";
}
foreach ($seedCounts as $seedName => $seedCount) {
    echo "{$seedName} rows: {$seedCount}\n";
}
foreach ($catalog['packs'] as $pack) {
    echo "catalog pack {$pack['pack_id']}: {$pack['result']} (version {$pack['version']})\n";
}
foreach ($pocketTtsUpdated as $updated) {
    echo "pockettts connector #{$updated['id']} ({$updated['label']}): updated url from {$updated['url']} to http://127.0.0.1:8086 (audiocpp_server healthy on :8086, :8024 not listening)\n";
}
