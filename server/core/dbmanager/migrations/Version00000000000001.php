<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use Synth\Core\Doctrine\SchemaCheck;

// SYNTH 1.0.0 release baseline: the complete schema and stock seeds flattened from the 117 pre-1.0 migrations.
// On an empty database up() executes Version00000000000001.fresh.sql inside the migration owner's all-or-nothing
// transaction. On a non-empty database with no ledger record (for example after reverting the baseline record) up()
// changes no schema and no row, and postUp() verifies the complete baseline contract before Doctrine records the
// version, aborting cleanly on any partial or drifted database. Existing pre-1.0 databases already at the full
// 117-migration schema (Version20270309100000) are upgraded in place by SchemaMigrations::migrate() via verified
// transactional ledger re-stamping, preserving all user data. Later post-1.0 schema changes are added as new
// migrations after this baseline.
//
// Migrations in this directory use addSql() only and never read the Schema argument: building it would make DBAL
// introspect the whole database, and DBAL has no mapping for pgvector or tsvector columns.
final class Version00000000000001 extends AbstractMigration
{
    // Minimum version per core_catalog_version entry frozen at the 1.0.0 release baseline.
    private const FROZEN_VERSIONS = [
        'fallout4_content_pack' => 20261008003, 'conf_opts' => 20260626001, 'core_action' => 20261106001,
        'core_player' => 20260707001, 'general_settings' => 20260722001, 'global_settings_presets' => 20260828001,
        'import_rules' => 20260730001, 'core_stt_connector' => 20260502002, 'core_itt_connector' => 20260731001,
        'visual_context' => 20260731001, 'pipvision_general_settings' => 20260731001, 'core_profiles' => 20260717001,
        'core_tts_connector_metadata' => 20260626001, 'core_tts_connector_omnivoice' => 20260708001,
        'core_tts_connector_removed_drivers' => 20260712001, 'core_tts_pronunciation' => 20261008003,
        'tts_gender_fallback_defaults' => 20260715001, 'legacy_translation_tables_cleanup' => 20260628001,
        'legacy_currentmission_cleanup' => 20260713003, 'general_settings_seed_repair' => 20260713004,
        'legacy_quest_tables_cleanup' => 20260628001, 'memory_v' => 20260713001,
        'prompt_manager_defaults' => 20260713002, 'synthnpcs_view' => 20260713002, 'profile_defaults' => 20260713002,
        'playthrough_metadata_schema' => 20260730001, 'relationship_async_queues' => 20260713002,
        'fallout_bio_templates_seed' => 20260811002, 'fallout4_catalogue_sql' => 20261009002,
        'fallout_worldknowledge_seed' => 20260811002, 'worldknowledge_parity' => 20260813001,
        'worldknowledge_access' => 20260813001, 'worldknowledge_canonical_tags' => 20260813003,
        'worldknowledge_oghma_parity' => 20260814001, 'worldknowledge_herika_v1' => 20260814002,
        'worldknowledge_npc_common_cleanup' => 20260814004, 'worldknowledge_npc_class_cleanup' => 20260814005,
        'worldknowledge_catalog_integrity' => 20260814006, 'synth_protocol_schema' => 20261113002,
        'synth_relationship_prompt' => 20260811003, 'synth_fo4_prompt_examples' => 20260811004,
        'social_tasks_schema' => 20261102001, 'private_narrator_schema' => 20261113001,
    ];

    // The fresh-install statements: generated data, checked by SHA-256 over its LF bytes before any statement is used.
    private const FRESH_INSTALL_FILE = 'Version00000000000001.fresh.sql';
    private const FRESH_INSTALL_SHA256 = 'ae38a8145a33c1fd27021c9765039bfb8538c43d3a2b251e590f0ebdd50dad71';
    private const FRESH_INSTALL_STATEMENT_END = "\n-- end-statement\n";

    // Mandatory seeds frozen at the 1.0.0 release baseline.
    private const FROZEN_PROMPT_KEYS = ['synth_system_prompt', 'synth_response_rules', 'synth_world_prompt',
        'synth_scene_prompt', 'synth_memory_prompt'];
    private const FROZEN_GENERAL_SETTINGS = [
        'AUTO_LOCK_PROFILE', 'AUTOFILL_CUSTOM_PROFILES', 'AUTOFILL_CUSTOM_PROFILES_TRIGGER',
        'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY', 'FEATURES@MEMORY_EMBEDDING@ENABLED', 'FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC',
        'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL', 'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARYS',
        'PROMPT_HEAD', 'EMOTEMOODS', 'LOCATION_BLACKLIST', 'ITEM_BLACKLIST',
        'SHORTER_NEARBY_ITEM_LIST', 'EVENT_TYPE_FILTER', 'GROUND_ITEMS_DESCRIPTIONS_ONLY',
        'INVENTORY_ITEMS_DESCRIPTIONS_ONLY', 'HIDE_AMBIENT_COMBAT', 'PROMPT_TIMESTAMP',
        'COMPACT_NPC_CONTEXT_HISTORY', 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT', 'PROMPT_HEAD_MARKDOWN_ENABLED',
        'PROMPT_CONTEXT_OPTIONS', 'RECHAT_MODE', 'ENFORCE_STRICT_RECHAT_RESPONSE',
        'CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM',
        'CORE_CONNECTOR_SCENECLASSIFIER', 'JEV_ACTIONS_ENABLED', 'CORE_CONNECTOR_DECISION',
        'JEV_ACTION_TIMEOUT_MS', 'JEV_ACTION_MIN_CONFIDENCE', 'CORE_CONNECTOR_PROFILES',
        'CORE_CONNECTOR_DIRECTOR', 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM', 'SCENE_CLASSIFIER_ENABLED',
        'POWER_AWARENESS_ENABLED', 'WORLDKNOWLEDGE_CUSTOM', 'WORLDKNOWLEDGE_INFINIUM',
        'WORLDKNOWLEDGE_AMOUNT', 'WORLDKNOWLEDGE_RESULT_LIMIT', 'LOCATION_WORLDKNOWLEDGE',
        'RACE_WORLDKNOWLEDGE', 'FACTION_WORLDKNOWLEDGE', 'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK',
        'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS', 'GLOBAL_ITT_CONNECTOR_ID', 'VISUAL_CONTEXT_SCENE_TTL_MINUTES',
        'VISUAL_CONTEXT_PROMPT_MAX_CHARS', 'PIPVISION_IMAGE_QUALITY', 'PIPVISION_REQUEST_TIMEOUT_SECONDS',
        'player.spectator',
    ];

    // Exact trigger function bodies verified by SchemaMigrations::verifyHistoryStorage().
    public const RECENT_HISTORY_WRITER_GUARD = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.synth_recent_history_writer() RETURNS trigger
        LANGUAGE plpgsql AS $guard$
        BEGIN
            IF TG_OP <> 'INSERT' THEN
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:save:' || OLD.playthrough_id, 0));
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:session:' || OLD.session_id, 0));
            END IF;
            IF TG_OP = 'INSERT' OR (TG_OP = 'UPDATE' AND
                (NEW.playthrough_id, NEW.session_id) IS DISTINCT FROM (OLD.playthrough_id, OLD.session_id)) THEN
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:save:' || NEW.playthrough_id, 0));
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:session:' || NEW.session_id, 0));
            END IF;
            IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
            RETURN NEW;
        END;
        $guard$
        SQL;

    public const GAME_RESTORE_GUARD = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.synth_game_restore_guard() RETURNS trigger
        LANGUAGE plpgsql AS $guard$
        BEGIN
            IF OLD.channel = 'game' AND OLD.restored_at IS NULL AND NEW.restored_at IS NOT NULL THEN
                IF OLD.invalidated_at IS NOT NULL OR NEW.invalidated_at IS NOT NULL
                   OR NEW.game_archive IS DISTINCT FROM OLD.game_archive OR NOT (
                    SELECT count(DISTINCT h.id) = OLD.event_count AND count(DISTINCT e.rowid) = OLD.event_count
                    FROM jsonb_array_elements(OLD.game_archive) item
                    JOIN public.core_history_event h ON h.id = (item#>>'{history,id}')::bigint
                    JOIN public.core_context_event e ON e.rowid = h.eventlog_rowid
                    WHERE to_jsonb(h) = item->'history' AND to_jsonb(e) = h.event_payload
                      AND h.xmin = pg_current_xact_id()::xid AND e.xmin = pg_current_xact_id()::xid
                ) THEN
                    RAISE EXCEPTION 'Game undo requires exact paired restoration in this transaction';
                END IF;
            END IF;
            RETURN NEW;
        END
        $guard$
        SQL;

    public function getDescription(): string
    {
        return 'Install or recognize the verified SYNTH 1.0.0 release baseline schema';
    }

    // An empty database gets the frozen 1.0.0 baseline, one statement at a time (DBAL's pgsql driver reads only the
    // first result of a multi-statement query, so a later failing statement would go unnoticed). Anything else is
    // verified as it stands, and refused when it is not the complete 1.0.0 baseline.
    public function up(Schema $schema): void
    {
        if (!self::isEmptyDatabase($this->connection)) return;
        try {
            $statements = self::freshInstallStatements();
        } catch (\RuntimeException $error) {
            throw new AbortMigration($error->getMessage());
        }
        foreach ($statements as $statement) $this->addSql($statement);
    }

    // After up()'s statements and before Doctrine records the version, in the same transaction.
    public function postUp(Schema $schema): void
    {
        $problems = self::problems($this->connection);
        $this->abortIf($problems !== [], 'Baseline verification failed: '.implode('; ', $problems));
    }

    // Reverting removes this record and leaves every object and row in place, whether the baseline was recognized or
    // installed; the next run then finds a non-empty database and verifies it again.
    public function down(Schema $schema): void
    {
    }

    /**
     * True when the database holds nothing a SYNTH install or anything else created: no schema besides public and
     * synth_meta, and no relation, function or standalone type in either that is not an extension member, apart from
     * the Doctrine version table (the owner creates synth_meta and that table first, in the same transaction). Only
     * such a database is installed fresh; every other one is only verified, so nothing existing is replaced.
     */
    public static function isEmptyDatabase(Connection $connection): bool
    {
        $state = $connection->fetchAssociative(<<<'SQL'
            WITH ledger AS (SELECT to_regclass('synth_meta.doctrine_migration_versions') AS oid),
            member AS (SELECT classid, objid FROM pg_depend WHERE deptype = 'e')
            SELECT (SELECT count(*) FROM pg_namespace n
                     WHERE n.nspname NOT IN ('public', 'synth_meta', 'information_schema') AND n.nspname NOT LIKE 'pg\_%') AS schemas,
                   (SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace, ledger
                     WHERE n.nspname IN ('public', 'synth_meta') AND c.oid IS DISTINCT FROM ledger.oid
                       AND NOT EXISTS (SELECT 1 FROM pg_index i WHERE i.indexrelid = c.oid AND i.indrelid = ledger.oid)
                       AND NOT EXISTS (SELECT 1 FROM member m WHERE m.classid = 'pg_class'::regclass AND m.objid = c.oid)) AS relations,
                   (SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                     WHERE n.nspname IN ('public', 'synth_meta')
                       AND NOT EXISTS (SELECT 1 FROM member m WHERE m.classid = 'pg_proc'::regclass AND m.objid = p.oid)) AS functions,
                   (SELECT count(*) FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace
                     WHERE n.nspname IN ('public', 'synth_meta') AND t.typrelid = 0 AND t.typcategory <> 'A'
                       AND NOT EXISTS (SELECT 1 FROM member m WHERE m.classid = 'pg_type'::regclass AND m.objid = t.oid)) AS types
            SQL) ?: [];
        foreach (['schemas', 'relations', 'functions', 'types'] as $key) {
            if ((int) ($state[$key] ?? 1) !== 0) return false;
        }
        return true;
    }

    /**
     * The fresh-install statements, in order. Refused unless the file matches its recorded SHA-256 (after CRLF to LF,
     * which a checkout may apply; the generated file holds no CR) and ends with a statement end.
     *
     * @return list<string>
     */
    public static function freshInstallStatements(): array
    {
        $sql = @file_get_contents(__DIR__.'/'.self::FRESH_INSTALL_FILE);
        if ($sql === false) throw new \RuntimeException('The fresh-install baseline schema is unreadable');
        $sql = str_replace("\r\n", "\n", $sql);
        if (!hash_equals(self::FRESH_INSTALL_SHA256, hash('sha256', $sql))) {
            throw new \RuntimeException('The fresh-install baseline schema does not match its recorded checksum');
        }
        $statements = explode(self::FRESH_INSTALL_STATEMENT_END, $sql);
        if (array_pop($statements) !== '' || $statements === []) {
            throw new \RuntimeException('The fresh-install baseline schema does not end with a statement end');
        }
        return $statements;
    }

    /**
     * Every reason the database is not the frozen 1.0.0 release baseline; empty when it is. Only the frozen contract
     * in this file is checked, so a later post-1.0 migration's new runtime requirement cannot block the database it
     * is about to migrate.
     *
     * @return list<string>
     */
    public static function problems(Connection $connection): array
    {
        $problems = [];
        try {
            $encoding = strtoupper(trim(strval($connection->fetchOne('SHOW server_encoding'))));
            if ($encoding !== 'UTF8') $problems[] = "database encoding is {$encoding}, not UTF8";

            $extensions = array_map('strval', $connection->fetchFirstColumn(
                "SELECT extname FROM pg_extension WHERE extname IN ('vector', 'pg_trgm')"));
            foreach (['vector', 'pg_trgm'] as $extension) {
                if (!in_array($extension, $extensions, true)) $problems[] = "extension {$extension} is missing";
            }

            $differences = self::structureDifferences($connection);
            if ($differences !== []) {
                $problems[] = count($differences).' baseline structure entries are missing or changed: '
                    .implode('; ', array_slice($differences, 0, 5)).(count($differences) > 5 ? '; ...' : '');
            } else {
                // Only on the verified structure, so a missing table is reported above instead of aborting the
                // migration transaction here.
                $problems = [...$problems, ...self::versionShortfalls($connection), ...self::seedProblems($connection)];
            }
        } catch (\Throwable $error) {
            $problems[] = 'the schema could not be inspected: '.$error->getMessage();
        }
        return $problems;
    }

    /** @return list<string> */
    private static function versionShortfalls(Connection $connection): array
    {
        $rows = $connection->fetchAllKeyValue('SELECT catalog_key, max(version) FROM public.core_catalog_version
            WHERE catalog_key IN (?) GROUP BY catalog_key', [array_keys(self::FROZEN_VERSIONS)], [ArrayParameterType::STRING]);
        $shortfalls = [];
        foreach (self::FROZEN_VERSIONS as $name => $floor) {
            if (!isset($rows[$name]) || (int) $rows[$name] < $floor) $shortfalls[] = "legacy version {$name} is below {$floor}";
        }
        return $shortfalls;
    }

    /** @return list<string> */
    private static function seedProblems(Connection $connection): array
    {
        $state = $connection->fetchAssociative(<<<'SQL'
            SELECT (SELECT count(DISTINCT prompt_key) FROM public.core_prompt WHERE prompt_key IN (?)) AS prompts,
                   (SELECT count(*) FROM public.core_profiles WHERE default_npc = '1') AS npc_defaults,
                   (SELECT count(*) FROM public.core_profiles WHERE default_narrator = '1') AS narrator_defaults,
                   (SELECT count(DISTINCT config_key) FROM public.core_config_setting WHERE scope = 'general' AND config_key IN (?)) AS general_settings,
                   (SELECT count(DISTINCT p.proname) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                     WHERE n.nspname = 'synth_meta' AND p.proname IN ('clone_schema', 'drop_schema_safe', 'get_schema_size'))
                       AS playthrough_functions,
                   CASE WHEN to_regclass('synth.currentmission') IS NULL THEN 0 ELSE 1 END AS currentmission,
                   CASE WHEN to_regclass('public.core_relationship_config') IS NULL THEN 0 ELSE 1 END AS legacy_relationship_config,
                   CASE WHEN to_regclass('public.tmp_sentiment_decision_cache') IS NOT NULL THEN 1 ELSE 0 END AS sentiment_cache,
                   CASE WHEN to_regclass('public.synth_key_references') IS NOT NULL THEN 1 ELSE 0 END AS key_references_view
            SQL, [self::FROZEN_PROMPT_KEYS, self::FROZEN_GENERAL_SETTINGS],
            [ArrayParameterType::STRING, ArrayParameterType::STRING]) ?: [];
        $problems = [];
        foreach ([
            'prompts' => [count(self::FROZEN_PROMPT_KEYS), 'SYNTH prompt seeds'],
            'npc_defaults' => [1, 'default NPC profiles'],
            'narrator_defaults' => [1, 'default narrator profiles'],
            'general_settings' => [count(self::FROZEN_GENERAL_SETTINGS), 'managed general settings'],
            'playthrough_functions' => [3, 'playthrough functions'],
            'sentiment_cache' => [1, 'sentiment decision cache table'],
            'key_references_view' => [1, 'shared API key references view'],
        ] as $key => [$expected, $label]) {
            $found = (int) ($state[$key] ?? -1);
            if ($found !== $expected) $problems[] = "{$label}: {$found} of {$expected} present";
        }
        if ((int) ($state['currentmission'] ?? 1) !== 0) $problems[] = 'the retired synth.currentmission table is present';
        if ((int) ($state['legacy_relationship_config'] ?? 1) !== 0) $problems[] = 'the retired public.core_relationship_config table is present';
        return $problems;
    }

    /** @return list<string> baseline manifest entries absent from the database, sorted */
    private static function structureDifferences(Connection $connection): array
    {
        $manifest = file(__DIR__.'/Version00000000000001.structure.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($manifest === false) return ['the baseline structure manifest is unreadable'];
        // A CRLF checkout must not change the entries.
        $manifest = array_map(static fn (string $line): string => rtrim($line, "\r"), $manifest);
        $required = array_values(array_filter($manifest, static fn (string $line): bool => $line !== '' && $line[0] !== '#'));
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $connection->executeStatement('SET search_path TO synth, synth_meta, public');
        $connection->executeStatement('SET quote_all_identifiers = off');
        $present = array_flip(SchemaCheck::forTree()->liveStructure($connection));
        return array_values(array_filter($required, static fn (string $line): bool => !isset($present[$line])));
    }
}
