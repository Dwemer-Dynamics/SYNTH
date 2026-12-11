<?php

// The Database page's view of the install's own database (managers/DatabaseBackups): statistics, live game sessions,
// maintenance and the game-data reset. No mapped row: every call reads or changes the database as a whole.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\DatabaseAdminDao;

/** Facts about and maintenance of the current database. */
final class DatabaseAdmin
{
    /** Diagnostic and queue tables a reset clears only when asked. */
    public const LOG_TABLES = DatabaseAdminDao::LOG_TABLES;

    /** The database this install is connected to. */
    public static function currentDatabase(): string
    {
        return DatabaseAdminDao::current()->currentDatabase();
    }

    /** The schemas of this database that are not PostgreSQL's own. @return list<string> */
    public static function schemaNames(): array
    {
        return DatabaseAdminDao::current()->schemaNames();
    }

    /** @return array{schema_version: string, migration_count: int, server_version: int} */
    public static function schemaFacts(): array
    {
        return DatabaseAdminDao::current()->schemaFacts();
    }

    /** @param list<string> $tables @return array<string, int> */
    public static function rowCounts(array $tables): array
    {
        return DatabaseAdminDao::current()->rowCounts($tables);
    }

    /** Active game sessions heard from within $minutes. @return list<array<string, string>> */
    public static function liveSessions(int $minutes): array
    {
        return DatabaseAdminDao::current()->liveSessions($minutes);
    }

    /** @return array<string, mixed> */
    public static function sizeReport(): array
    {
        return DatabaseAdminDao::current()->sizeReport();
    }

    /** VACUUM (ANALYZE); null while another maintenance action runs. @return array<string, int>|null */
    public static function vacuumAnalyze(): ?array
    {
        return DatabaseAdminDao::current()->vacuumAnalyze();
    }

    /** @return array{tables: array<string, int>, total: int} */
    public static function resetPreview(bool $includeLogs): array
    {
        return DatabaseAdminDao::current()->resetPreview($includeLogs);
    }

    /** Clears the game data in one transaction; null while another maintenance action runs. @return array{tables: array<string, int>, total: int}|null */
    public static function reset(bool $includeLogs): ?array
    {
        return DatabaseAdminDao::current()->reset($includeLogs);
    }
}
