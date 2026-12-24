<?php

declare(strict_types=1);

namespace Synth\Core\Doctrine;

use Doctrine\DBAL\Connection;

/**
 * Read-only comparison of a live database with the frozen schema manifest (docs/SCHEMA-MIGRATIONS.md, "Drift check").
 *
 * The check never migrates, never takes the migration owner's advisory lock, never creates the version table and
 * never writes a row. The diagnostic inspect() runs in one READ ONLY transaction that is always rolled back, so even a
 * mistaken statement in this file could not change the database. It reports names and statuses only: no SQL, no
 * definitions, no row data and no driver message ever leave this class.
 *
 * The manifest is `migrations/schema-manifest.json`: one entry per migration with the SHA-256 of the migration class
 * and of its generated companion files (all under `files`). Offline validation (no database) refuses a stale manifest, so a new or edited
 * migration cannot be compared against an out-of-date contract. Entries with a `structure` file also contribute the
 * lines the live schema must contain; that file is the same one the baseline migration verifies in postUp().
 */
final class SchemaCheck
{
    public const MANIFEST_FILE = 'schema-manifest.json';
    private const MANIFEST_FORMAT = 1;
    private const LIVE_SCHEMAS = "'synth', 'synth_meta'";
    private const VERSION_TABLE = 'doctrine_migration_versions';
    private const MAX_REPORTED_CHANGES = 200;

    // A retained ledger can skip postUp. Lock before comparing the owned table and the shared event index.
    // Extra uniqueness could silently suppress aliases because the writer uses ON CONFLICT DO NOTHING.
    public static function verifyFactionStorage(Connection $db, bool $includeExport = false): void {
        $db->executeStatement('LOCK TABLE public.core_protocol_event, public.core_faction_observation IN SHARE MODE');
        $check = self::forTree();
        // Migration 52 also calls this check before the export table exists.
        $entries = $check->loadManifest()['migrations'];
        $owned = [$entries['Version20261229130000']];
        if ($includeExport) {
            $db->executeStatement('LOCK TABLE public.core_faction_export IN SHARE MODE');
            $owned[] = $entries['Version20261229140000'];
        }
        $expected = $check->expectedStructure(['migrations' => $owned]);
        $actual = array_filter($check->liveStructure($db), static fn (string $line): bool =>
            str_starts_with(explode('|', $line, 2)[1], 'public|core_faction_observation|')
            || ($includeExport && str_starts_with(explode('|', $line, 2)[1], 'public|core_faction_export|'))
            || str_starts_with($line, 'index|public|core_protocol_event|core_faction_latest_init|'));
        if (!$expected || count($actual) !== count($expected) || array_diff($expected, $actual)) {
            throw new \RuntimeException('Faction storage does not match its migrations.');
        }
    }

    // The same predicate protects live claims, retained ledgers and the migration's structure comparison.
    private const CHECKPOINT_GUARD = <<<'SQL'
        SELECT 1 FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_trigger t ON t.tgrelid = c.oid
        JOIN pg_catalog.pg_proc p ON p.oid = t.tgfoid
        WHERE c.oid = to_regclass('public.core_context_checkpoint') AND c.relkind = 'r' AND c.relpersistence = 'p'
          AND NOT c.relrowsecurity AND NOT c.relispartition AND current_setting('session_replication_role') <> 'replica'
          AND t.tgname = 'immutable_checkpoint' AND t.tgenabled = 'O' AND t.tgtype = 58 AND NOT t.tgisinternal
          AND t.tgnargs = 0 AND t.tgqual IS NULL AND t.tgattr = ''::int2vector
          AND p.oid = to_regprocedure('public.reject_checkpoint_change()')
          AND p.prolang = (SELECT oid FROM pg_catalog.pg_language WHERE lanname = 'plpgsql')
          AND p.prosrc = 'BEGIN RAISE EXCEPTION ''Server checkpoints are immutable''; END;'
          AND NOT p.prosecdef AND p.proconfig IS NULL AND NOT p.proisstrict AND p.provolatile = 'v'
          AND NOT EXISTS (SELECT FROM pg_catalog.pg_trigger WHERE tgrelid = c.oid AND oid <> t.oid)
          AND NOT EXISTS (SELECT FROM pg_catalog.pg_rewrite WHERE ev_class = c.oid)
          AND NOT EXISTS (SELECT FROM pg_catalog.pg_inherits WHERE inhrelid = c.oid OR inhparent = c.oid)
          AND NOT EXISTS (SELECT FROM pg_catalog.pg_constraint WHERE conrelid = c.oid AND contype = 'f')
          AND (SELECT jsonb_object_agg(a.attname, pg_catalog.format_type(a.atttypid, a.atttypmod))
               FROM pg_catalog.pg_attribute a WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped) =
              '{"checkpoint_id":"uuid","playthrough_id":"text","session_id":"text","generation":"bigint",
                "snapshot_sequence":"bigint","history_event_id":"bigint","runtime_variant":"text",
                "client_version":"text","runtime_version":"text","request_id":"text","event_sha256":"text",
                "receipt_digest":"bytea","player_identity_id":"bigint","target_identity_id":"bigint"}'::jsonb
          AND NOT EXISTS (SELECT FROM pg_catalog.pg_attrdef d JOIN pg_catalog.pg_attribute a
                           ON a.attrelid = d.adrelid AND a.attnum = d.adnum WHERE d.adrelid = c.oid
                           AND (a.attname <> 'checkpoint_id' OR pg_get_expr(d.adbin, d.adrelid) <> 'gen_random_uuid()'))
          AND NOT EXISTS (SELECT FROM pg_catalog.pg_attribute WHERE attrelid = c.oid AND attnum > 0 AND NOT attisdropped
                           AND (NOT attnotnull OR atthasdef <> (attname = 'checkpoint_id')
                                OR attcollation NOT IN (0, 'pg_catalog."default"'::regcollation)
                                OR attgenerated <> '' OR attidentity <> '' OR atthasmissing))
          AND NOT EXISTS (SELECT FROM pg_catalog.pg_index WHERE indrelid = c.oid
                           AND NOT (indisvalid AND indisready AND indislive AND indimmediate))
          AND EXISTS (SELECT FROM pg_catalog.pg_index WHERE indrelid = c.oid AND indisprimary AND indisunique)
          AND EXISTS (SELECT FROM pg_catalog.pg_constraint WHERE conrelid = c.oid AND contype = 'p'
                       AND pg_get_constraintdef(oid) = 'PRIMARY KEY (checkpoint_id)')
          AND (SELECT count(DISTINCT pg_get_constraintdef(oid)) FROM pg_catalog.pg_constraint
               WHERE conrelid = c.oid AND contype = 'u'
               AND pg_get_constraintdef(oid) IN ('UNIQUE (session_id, request_id)',
                                                 'UNIQUE (session_id, generation, snapshot_sequence)')) = 2
        SQL;

    /** Call after locking checkpoint storage in a fresh read committed transaction. */
    public static function checkpointGuardValid(Connection $db): bool
    {
        if (!$db->isTransactionActive() || $db->fetchOne('SHOW transaction_isolation') !== 'read committed'
            || !$db->fetchOne(self::CHECKPOINT_GUARD)) {
            return false;
        }

        // Match the frozen definitions and validation flags even when the migration is already recorded.
        $lines = self::forTree()->structureLines(__DIR__ . '/migrations/Version20261229123000.structure.txt');
        $expected = array_filter($lines, static fn (string $line): bool =>
            str_starts_with($line, 'constraint|public|core_context_checkpoint|'));
        $actual = $db->fetchFirstColumn(<<<'SQL'
            SELECT concat_ws('|', 'constraint', 'public', 'core_context_checkpoint', conname, contype,
                             CASE WHEN convalidated THEN 't' ELSE 'f' END, pg_get_constraintdef(oid))
              FROM pg_catalog.pg_constraint WHERE conrelid = 'public.core_context_checkpoint'::regclass
            SQL);
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);

        return $expected !== [] && $expected === $actual;
    }

    /** State exactly what a match proves. Printed with every report. */
    public const LIMITS = [
        'Compares only the structure manifest entries: tables and views by name and type, columns, vector column types, primary key, foreign key, check and unique constraints, and indexes, in the synth and synth_meta schemas and in public relations named core_*. Extra objects are generally allowed. Faction observation and export storage rejects extra columns, constraints and indexes.',
        'Checks the combined_descriptions view definition only. Except for the checkpoint and Background Life snapshot guards, does not compare other view or function bodies, triggers, sequence state, ownership, privileges, extensions, database encoding or locale, or any row.',
        'For public.core_native_globals_edit, public.core_director_audio_attempt, public.core_faction_observation and public.core_faction_export, user triggers and rewrite rules are rejected even when disabled.',
        'The migration ledger is compared by version name only: a known migration that is not recorded, or a record this tree does not contain, is drift.',
        'Entries are rendered by the server under search_path synth, synth_meta, public and compared as exact strings, so equivalent SQL that PostgreSQL deparses differently may report drift. The baseline structure was generated on PostgreSQL 15 and the check is validated on PostgreSQL 17; a different major is reported, never refused.',
        'A drift report needs an authored migration and a reviewed manifest update. This tool repairs and generates nothing.',
    ];

    public function __construct(private readonly string $migrationsDirectory)
    {
    }

    public static function forTree(): self
    {
        return new self(__DIR__ . '/migrations');
    }

    /**
     * SHA-256 over the LF bytes, so a CRLF checkout is not a change (the same rule the baseline applies to its SQL file).
     *
     * @throws SchemaCheckException when the file is unreadable
     */
    public static function fileHash(string $path): string
    {
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        if ($bytes === false) {
            throw new SchemaCheckException('A migration file named by the manifest is unreadable: ' . basename($path));
        }
        return hash('sha256', str_replace("\r\n", "\n", $bytes));
    }

    /**
     * Hashes for the manifest as it should be, computed from the tree: one entry per `Version*.php`, with every
     * `<Version>.<suffix>` file beside it (the class itself, its structure manifest, its fresh SQL). Used for review and to refresh the manifest after a new migration.
     *
     * @return array<string, array{class: string, files: array<string, string>}>
     */
    public function currentEntries(): array
    {
        $entries = [];
        $files = glob($this->migrationsDirectory . '/Version*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $version = basename($file, '.php');
            $companions = [];
            foreach (glob($this->migrationsDirectory . '/' . $version . '.*') ?: [] as $companion) {
                $companions[basename($companion)] = self::fileHash($companion);
            }
            ksort($companions, SORT_STRING);
            $entries[$version] = [
                'class' => 'Synth\\Migrations\\' . $version,
                'files' => $companions,
            ];
        }
        return $entries;
    }

    /**
     * The reviewed manifest, refused unless it matches the tree exactly: the same set of migrations, every hash and
     * every recorded structure entry count. Nothing about a database is read here.
     *
     * @return array<string, mixed>
     * @throws SchemaCheckException
     */
    public function loadManifest(): array
    {
        $path = $this->migrationsDirectory . '/' . self::MANIFEST_FILE;
        $json = is_file($path) ? @file_get_contents($path) : false;
        $manifest = $json === false ? null : json_decode($json, true);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::MANIFEST_FORMAT
            || !is_array($manifest['migrations'] ?? null) || $manifest['migrations'] === []) {
            throw new SchemaCheckException('The schema manifest is missing or not format ' . self::MANIFEST_FORMAT . '.');
        }
        $current = $this->currentEntries();
        $problems = [];
        foreach (array_diff(array_keys($current), array_keys($manifest['migrations'])) as $name) {
            $problems[] = $name . ' has no manifest entry';
        }
        foreach (array_diff(array_keys($manifest['migrations']), array_keys($current)) as $name) {
            $problems[] = $name . ' is in the manifest but not in the tree';
        }
        foreach ($manifest['migrations'] as $name => $entry) {
            if (!isset($current[$name]) || !is_array($entry)) {
                continue;
            }
            if (($entry['class'] ?? null) !== $current[$name]['class']) {
                $problems[] = $name . ' class name differs from its manifest entry';
            }
            if (($entry['files'] ?? null) !== $current[$name]['files']) {
                $problems[] = $name . ' migration or companion file differs from its manifest entry';
            }
            if (isset($entry['structure'])) {
                $problems = [...$problems, ...$this->structureProblems((string) $name, $entry)];
            }
        }
        if ($problems !== []) {
            throw new SchemaCheckException('The schema manifest is stale: ' . implode('; ', array_slice($problems, 0, 5))
                . (count($problems) > 5 ? '; ...' : '') . '. Review the change and refresh the manifest entry.');
        }
        return $manifest;
    }

    /**
     * Later migrations supersede earlier definitions of the same object; a leading `-` removes a dropped identity.
     *
     * @param array<string, mixed> $manifest from loadManifest()
     * @return list<string>
     */
    public function expectedStructure(array $manifest): array
    {
        $lines = [];
        foreach ($manifest['migrations'] as $name => $entry) {
            if (isset($entry['structure'])) {
                foreach ($this->structureLines($this->migrationsDirectory . '/' . $entry['structure']['file']) as $line) {
                    if ($line[0] === '-') {
                        unset($lines[self::identity(substr($line, 1))]);
                        continue;
                    }
                    $lines[self::identity($line)] = $line;
                }
            }
        }
        return array_values($lines);
    }

    // Bootstrap and migration rollback must agree on the exact grant, including unexpected objects.
    public function verifyNativeGrant(string $name, array $entries, array $live): void
    {
        $expected = $this->expectedStructure(['migrations' => $entries]);
        $prefix = 'public|core_native_'.strtolower($name).'_edit|';
        $actual = array_filter($live, static fn (string $line): bool =>
            str_starts_with(explode('|', $line, 2)[1], $prefix));
        if (!$expected || count($actual) !== count($expected) || array_diff($expected, $actual)) {
            throw new \RuntimeException("Native $name storage does not match its migration.");
        }
    }

    /** @return list<string> */
    private function structureProblems(string $name, array $entry): array
    {
        $file = $entry['structure']['file'] ?? null;
        if (!is_string($file) || !isset($entry['files'][$file])) {
            return [$name . ' names a structure file that is not one of its hashed files'];
        }
        $count = count($this->structureLines($this->migrationsDirectory . '/' . $file));
        return $count === ($entry['structure']['entries'] ?? null) ? [] : [$name . ' structure entry count differs'];
    }

    /** @return list<string> */
    private function structureLines(string $path): array
    {
        $text = is_file($path) ? @file_get_contents($path) : false;
        if ($text === false) {
            throw new SchemaCheckException('A structure file named by the manifest is unreadable.');
        }
        $lines = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            if ($line !== '' && $line[0] !== '#') {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * Inspect the live database inside one READ ONLY transaction and roll it back. Statements: BEGIN, SET LOCAL,
     * SHOW, SELECT, ROLLBACK. The caller supplies the connection and owns closing it.
     *
     * @return array{server_major: int, structure: list<string>, versions: ?list<string>}
     * @throws SchemaCheckException
     */
    public function inspect(Connection $connection): array
    {
        try {
            $connection->executeStatement('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
            try {
                $connection->executeStatement('SET LOCAL search_path TO synth, synth_meta, public');
                $connection->executeStatement('SET LOCAL quote_all_identifiers = off');
                $connection->executeStatement("SET LOCAL statement_timeout = '30s'");
                $connection->executeStatement("SET LOCAL lock_timeout = '2s'");
                $major = intdiv((int) $connection->fetchOne('SHOW server_version_num'), 10000);
                $versions = null;
                if ($connection->fetchOne("SELECT to_regclass('synth_meta." . self::VERSION_TABLE . "') IS NOT NULL")) {
                    $versions = array_map('strval', $connection->fetchFirstColumn(
                        'SELECT version FROM synth_meta.' . self::VERSION_TABLE . ' ORDER BY version'));
                }
                return ['server_major' => $major, 'structure' => $this->liveStructure($connection), 'versions' => $versions];
            } finally {
                $connection->executeStatement('ROLLBACK');
            }
        } catch (\Throwable) {
            // Driver messages can carry connection details or SQL.
            throw new SchemaCheckException('Schema inspection failed; check connectivity and that the role may read the synth and synth_meta schemas.', 2);
        }
    }

    /**
     * The same inventory the baseline migration verifies (Version20261117000000::structureDifferences), rendered the
     * same way, so a clean fresh install matches, plus the public relations named core_* that the redesign's entity
     * tables use (docs/SCHEMA-REDESIGN.md, section 8). It is repeated here because that method is private and the
     * baseline file is frozen.
     *
     * @return list<string>
     */
    public function liveStructure(Connection $connection): array
    {
        $checkpointGuard = self::CHECKPOINT_GUARD;
        return array_map('strval', $connection->fetchFirstColumn(<<<SQL
            SELECT concat_ws('|', 'table', table_schema, table_name,
                   CASE WHEN table_schema = 'public' AND table_name IN ('core_event_removal', 'core_history_event', 'core_runtime_context',
                        'core_item_description_custom', 'core_director_scene', 'core_director_audio_attempt', 'core_npc_editor_memory', 'core_dialogue_route',
                        'core_narrator_offer', 'core_narrator_lane_head', 'core_narrator_conversation',
                        'core_config_setting', 'core_runtime_session', 'core_request_execution')
                        AND NOT EXISTS (SELECT 1 FROM pg_class
                                         WHERE oid = to_regclass('public.' || table_name) AND relkind = 'r' AND relpersistence = 'p')
                        THEN 'NON-DURABLE'
                        WHEN table_schema = 'public' AND table_name = 'core_native_globals_edit'
                         AND NOT EXISTS (
                             SELECT FROM pg_class c
                              WHERE c.oid = to_regclass('public.core_native_globals_edit')
                                AND c.relkind = 'r' AND c.relpersistence = 'p' AND NOT c.relispartition
                                AND NOT c.relrowsecurity AND NOT c.relforcerowsecurity
                                AND NOT EXISTS (SELECT FROM pg_inherits WHERE inhrelid = c.oid OR inhparent = c.oid)
                                -- Only the two internal checks on the session foreign key belong here.
                                AND (SELECT count(*) = 2 AND bool_and(t.tgisinternal AND t.tgenabled = 'O'
                                         AND t.tgconstrrelid = to_regclass('public.core_runtime_session'))
                                       FROM pg_trigger t WHERE t.tgrelid = c.oid)
                                -- Session deletion and key changes must also enforce this grant's foreign key.
                                AND (SELECT count(*) = 2 AND bool_and(t.tgisinternal AND t.tgenabled = 'O')
                                       FROM pg_trigger t
                                      WHERE t.tgrelid = to_regclass('public.core_runtime_session')
                                        AND t.tgconstrrelid = c.oid)
                                AND NOT EXISTS (SELECT FROM pg_rewrite WHERE ev_class = c.oid)
                                AND NOT EXISTS (SELECT FROM pg_attribute WHERE attrelid = c.oid AND attnum > 0
                                                AND NOT attisdropped AND (atthasdef OR atthasmissing
                                                    OR atttypid <> CASE WHEN attname = 'session_id' THEN 'text'::regtype
                                                                        ELSE 'uuid'::regtype END
                                                    OR attcollation NOT IN (0, 'pg_catalog."default"'::regcollation)))
                                AND EXISTS (SELECT FROM pg_index WHERE indrelid = c.oid AND indisprimary
                                            AND indisvalid AND indisready AND indislive AND indimmediate)
                         ) THEN 'UNSAFE GLOBALS STORAGE'
                        WHEN table_schema = 'public' AND table_name IN ('core_faction_observation', 'core_faction_export')
                         AND NOT EXISTS (
                             SELECT 1 FROM pg_class c
                              WHERE c.oid = to_regclass('public.' || table_name)
                                AND c.relkind = 'r' AND c.relpersistence = 'p' AND NOT c.relrowsecurity
                                AND NOT c.relforcerowsecurity AND NOT c.relispartition
                                AND NOT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = c.oid OR inhparent = c.oid)
                                AND NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = c.oid)
                                AND NOT EXISTS (SELECT 1 FROM pg_rewrite WHERE ev_class = c.oid)
                                AND NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = c.oid AND attnum > 0
                                    AND NOT attisdropped AND (attgenerated <> ''
                                        OR attidentity::text <> CASE WHEN table_name = 'core_faction_export'
                                            AND attname = 'id' THEN 'a' ELSE '' END
                                        OR attcollation NOT IN (0, 'pg_catalog."default"'::regcollation)))
                                AND (SELECT count(*) FROM pg_attribute WHERE attrelid = c.oid
                                     AND attnum > 0 AND NOT attisdropped) = CASE table_name WHEN 'core_faction_export' THEN 6 ELSE 10 END
                                AND (SELECT count(*) FROM pg_constraint WHERE conrelid = c.oid AND contype <> 'n')
                                    = CASE table_name WHEN 'core_faction_export' THEN 7 ELSE 11 END
                                AND (SELECT count(*) FROM pg_index WHERE indrelid = c.oid)
                                    = CASE table_name WHEN 'core_faction_export' THEN 2 ELSE 1 END
                                AND NOT EXISTS (SELECT 1 FROM pg_index WHERE indrelid = c.oid
                                    AND NOT (indisunique AND indimmediate AND indisvalid AND indisready AND indislive))
                                AND EXISTS (SELECT 1 FROM pg_index WHERE indrelid = to_regclass('public.core_protocol_event')
                                    AND indexrelid = to_regclass('public.core_faction_latest_init')
                                    AND indisvalid AND indisready AND indislive)
                         ) THEN 'UNSAFE FACTION STORAGE'
                        WHEN table_schema = 'public' AND table_name = 'core_bgl_position_snapshot'
                         AND NOT EXISTS (
                             SELECT FROM pg_class c
                              WHERE c.oid = to_regclass('public.core_bgl_position_snapshot')
                                AND c.relkind = 'r' AND c.relpersistence = 'p' AND NOT c.relispartition
                                AND NOT EXISTS (SELECT FROM pg_inherits WHERE inhrelid = c.oid OR inhparent = c.oid)
                                AND NOT EXISTS (SELECT FROM pg_index WHERE indrelid = c.oid
                                                AND NOT (indisvalid AND indisready AND indislive AND indimmediate))
                         ) THEN 'UNSAFE SNAPSHOT STORAGE'
                        WHEN table_schema = 'public' AND table_name = 'core_context_checkpoint'
                         AND NOT EXISTS ({$checkpointGuard}) THEN 'UNSAFE CHECKPOINT STORAGE'
                        WHEN table_schema = 'public' AND table_name = 'core_director_audio_attempt'
                         AND NOT EXISTS (
                             SELECT 1 FROM pg_index i JOIN pg_class c ON c.oid = i.indrelid
                              WHERE i.indrelid = to_regclass('public.core_director_audio_attempt')
                                AND i.indisprimary AND i.indisunique AND i.indimmediate
                                AND i.indisvalid AND i.indisready AND i.indislive
                                AND NOT c.relrowsecurity AND NOT c.relispartition
                                AND NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = c.oid AND contype = 'f')
                                -- Disabled hooks can be re-enabled after replay. Reject their definitions too.
                                AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_trigger WHERE tgrelid = c.oid AND NOT tgisinternal)
                                AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_rewrite WHERE ev_class = c.oid)
                                AND NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = c.oid AND attnum > 0
                                                 AND NOT attisdropped AND attcollation <> 'pg_catalog."default"'::regcollation)
                                AND NOT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = c.oid OR inhparent = c.oid)
                         ) THEN 'UNSAFE ATTEMPT STORAGE' ELSE table_type END)
              FROM information_schema.tables WHERE (table_schema IN ('synth', 'synth_meta') OR (table_schema = 'public' AND table_name LIKE 'core\_%'))
            UNION ALL
            SELECT concat_ws('|', 'column', table_schema, table_name, column_name, data_type, udt_name, is_nullable,
                             CASE WHEN table_schema = 'public' AND (
                                      (table_name = 'core_event_removal' AND column_name IN ('game_archive', 'invalidated_at'))
                                      OR table_name = 'core_native_globals_edit'
                                      OR (table_name = 'core_item_description_custom' AND column_name = 'origin')
                                      OR (table_name = 'core_dialogue_route' AND column_name = 'spectator_at_issue')
                                      OR (table_name = 'core_dialogue_utterance' AND column_name IN ('prompt_call_id', 'prompt_plan_sha256'))
                                      OR (table_name = 'core_narrator_offer' AND column_name IN ('target_state_id', 'switch_selection'))
                                      OR (table_name = 'core_narrator_lane_head' AND column_name IN ('invitation', 'superseded'))
                                      OR table_name IN ('core_narrator_conversation', 'core_director_scene', 'core_director_audio_attempt')
                                      OR (table_name IN ('core_config_setting', 'core_runtime_session', 'core_request_execution')
                                          AND column_name LIKE 'spectator\_%')
                                  ) AND EXISTS (
                                      SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('public.' || table_name)
                                       AND attname = column_name AND (attgenerated <> '' OR attidentity <> ''
                                           OR (atthasmissing AND attmissingval::text IS DISTINCT FROM CASE
                                               WHEN column_name = 'origin' THEN '{manual}'
                                               WHEN column_name IN ('switch_selection', 'superseded') THEN '{f}'
                                               ELSE '' END))
                                  ) THEN 'NON-ORDINARY' ELSE coalesce(column_default, '') END, coalesce(character_maximum_length::text, ''))
              FROM information_schema.columns WHERE (table_schema IN ('synth', 'synth_meta') OR (table_schema = 'public' AND table_name LIKE 'core\_%'))
            UNION ALL
            SELECT concat_ws('|', 'constraint', n.nspname, t.relname, c.conname, c.contype,
                             CASE WHEN c.convalidated THEN 't' ELSE 'f' END, pg_get_constraintdef(c.oid))
              FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid JOIN pg_namespace n ON n.oid = t.relnamespace
             WHERE (n.nspname IN ('synth', 'synth_meta') OR (n.nspname = 'public' AND t.relname LIKE 'core\_%'))
            UNION ALL
            SELECT concat_ws('|', 'index', schemaname, tablename, indexname, indexdef)
              FROM pg_indexes WHERE (schemaname IN ('synth', 'synth_meta') OR (schemaname = 'public' AND tablename LIKE 'core\_%'))
            UNION ALL
            SELECT concat_ws('|', 'view', n.nspname, c.relname, 'definition',
                             encode(sha256(convert_to(pg_get_viewdef(c.oid, false), 'UTF8')), 'hex'))
              FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'synth' AND c.relname = 'combined_descriptions' AND c.relkind = 'v'
            UNION ALL
            -- Freeze event masks, UPDATE columns, row timing, target functions and enabled state.
            SELECT concat_ws('|', 'trigger', 'public', c.relname, t.tgname, t.tgenabled, t.tgtype,
                             pg_get_triggerdef(t.oid, false))
              FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
             WHERE c.relnamespace = 'public'::regnamespace AND c.relname IN ('core_actor_identity', 'core_bgl_enrollment')
               AND NOT t.tgisinternal AND t.tgfoid = to_regprocedure('public.' || quote_ident(t.tgname) || '()')
               AND t.tgname IN ('guard_bgl_identity_write', 'bind_bgl_snapshot_owner')
            UNION ALL
            -- Include signatures, execution attributes and exact bodies. Reject overloads and foreign owners.
            SELECT concat_ws('|', 'function', 'public', p.proname, 'definition',
                             count(*) OVER (PARTITION BY p.proname), p.proowner = c.relowner,
                             CASE WHEN p.prokind = 'f' THEN encode(sha256(convert_to(pg_get_functiondef(p.oid), 'UTF8')), 'hex') END)
              FROM pg_proc p JOIN pg_class c ON c.oid = to_regclass('public.core_bgl_position_snapshot')
             WHERE p.pronamespace = 'public'::regnamespace
               AND p.proname IN ('bgl_form_key', 'guard_bgl_identity_write', 'bgl_snapshot_owner', 'bind_bgl_snapshot_owner')
            UNION ALL
            -- Ordinary column inventory omits identity, generation and missing-value flags.
            SELECT concat_ws('|', 'guard', 'public', c.relname, 'snapshot', c.relowner = s.relowner,
                             c.relkind, c.relpersistence, c.relrowsecurity, c.relforcerowsecurity,
                             (SELECT count(*) FROM pg_trigger WHERE tgrelid = c.oid AND NOT tgisinternal),
                             (SELECT count(*) FROM pg_rewrite WHERE ev_class = c.oid),
                             (SELECT count(*) FROM pg_constraint WHERE conrelid = c.oid AND c.oid = s.oid),
                             (SELECT count(*) FROM pg_index WHERE indrelid = c.oid AND c.oid = s.oid),
                             count(*), bool_and(a.attgenerated = '' AND NOT a.atthasmissing
                                 AND a.attidentity::text = CASE WHEN c.oid = s.oid AND a.attname = 'id' THEN 'a' ELSE '' END
                                 AND a.attcollation IN (0, 'pg_catalog."default"'::regcollation)))
              FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid
              JOIN pg_class s ON s.oid = to_regclass('public.core_bgl_position_snapshot')
             WHERE c.relnamespace = 'public'::regnamespace AND a.attnum > 0 AND NOT a.attisdropped
               AND (c.oid = s.oid OR (c.relname = 'core_bgl_enrollment' AND a.attname = 'snapshot_actor_identity_id')
                    OR (c.relname = 'core_actor_identity' AND a.attname IN ('game', 'full_form_id', 'origin_plugin', 'playthrough_id')))
             GROUP BY c.oid, s.oid
            UNION ALL
            SELECT concat_ws('|', 'typmod', n.nspname, c.relname, a.attname, format_type(a.atttypid, a.atttypmod))
              FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE (n.nspname IN ('synth', 'synth_meta') OR (n.nspname = 'public' AND c.relname LIKE 'core\_%')) AND a.attnum > 0 AND NOT a.attisdropped
               AND a.atttypid = 'public.vector'::regtype
            SQL));
    }

    /** The identity of a structure line: its kind and object path, without the definition. */
    private static function identity(string $line): string
    {
        $parts = explode('|', $line, 5);
        return implode('|', array_slice($parts, 0, $parts[0] === 'table' ? 3 : 4));
    }

    /**
     * Manifest entries the live schema lacks (`missing`) or has with another definition (`changed`), as names only.
     *
     * @param list<string> $expected
     * @param list<string> $live
     * @return array{changes: list<array{kind: string, name: string, status: string}>, total: int, unmanifested_tables: int}
     */
    public static function compare(array $expected, array $live): array
    {
        $liveSet = array_flip($live);
        $liveIdentities = [];
        foreach ($live as $line) {
            $liveIdentities[self::identity($line)] = true;
        }
        $expectedIdentities = [];
        $changes = [];
        $total = 0;
        foreach ($expected as $line) {
            $identity = self::identity($line);
            $expectedIdentities[$identity] = true;
            if (isset($liveSet[$line])) {
                continue;
            }
            $total++;
            if (count($changes) < self::MAX_REPORTED_CHANGES) {
                $parts = explode('|', $identity);
                $changes[] = [
                    'kind' => $parts[0],
                    'name' => implode('.', array_slice($parts, 1)),
                    'status' => isset($liveIdentities[$identity]) ? 'changed' : 'missing',
                ];
            }
        }
        $unmanifested = 0;
        foreach ($liveIdentities as $identity => $_) {
            $parts = explode('|', (string) $identity);
            if ($parts[0] === 'table' && !isset($expectedIdentities[$identity]) && ($parts[2] ?? '') !== self::VERSION_TABLE) {
                $unmanifested++;
            }
        }
        return ['changes' => $changes, 'total' => $total, 'unmanifested_tables' => $unmanifested];
    }

    /**
     * @param array<string, mixed> $manifest from loadManifest()
     * @param ?list<string> $recorded versions in the live ledger, null when it does not exist
     * @return array{status: string, pending: list<string>, unknown: list<string>}
     */
    public static function compareLedger(array $manifest, ?array $recorded): array
    {
        $known = array_map(static fn (array $entry): string => (string) $entry['class'], array_values($manifest['migrations']));
        if ($recorded === null || $recorded === []) {
            return ['status' => 'missing', 'pending' => $known, 'unknown' => []];
        }
        $pending = array_values(array_diff($known, $recorded));
        $unknown = array_values(array_diff($recorded, $known));
        $status = $unknown !== [] ? 'unknown' : ($pending !== [] ? 'pending' : 'current');
        return ['status' => $status, 'pending' => $pending, 'unknown' => $unknown];
    }
}

final class SchemaCheckException extends \RuntimeException
{
    /** 2 = the inspection could not run; 3 = the manifest does not match the tree. */
    public function __construct(string $message, int $code = 3)
    {
        parent::__construct($message, $code);
    }
}
