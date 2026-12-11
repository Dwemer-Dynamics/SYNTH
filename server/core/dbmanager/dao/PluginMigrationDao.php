<?php

// Runs an extension package's SQL migrations (managers/ExtensionManager/Native/plugin_package_manager.php) on a connection of
// its own, in one transaction, recording each in plugins.plugin_migrations. Same statements, order and failure messages as
// before; the caller supplies the connection string and the exception type its callers expect.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Applies plugin migrations once each. */
final class PluginMigrationDao
{
    /**
     * Applies the not yet recorded migrations, in the given order, all or nothing.
     *
     * @param list<string> $migrationPaths
     * @param callable(string): \Throwable $error builds the exception thrown for each failure
     */
    public static function run(string $connectionString, string $pluginName, array $migrationPaths, callable $error): void
    {
        $connection = @pg_connect($connectionString);
        if (!$connection) throw $error('Could not connect to PostgreSQL for plugin migrations.');
        try {
            if (!pg_query($connection, 'BEGIN')) throw $error('Could not start plugin migration transaction.');
            $setup = 'CREATE SCHEMA IF NOT EXISTS plugins; CREATE TABLE IF NOT EXISTS plugins.plugin_migrations (plugin_name VARCHAR(255), migration_name VARCHAR(255), executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (plugin_name, migration_name));';
            if (!pg_query($connection, $setup)) throw $error('Could not initialize plugin migration tracking.');
            foreach ($migrationPaths as $migrationPath) {
                $migrationName = basename($migrationPath);
                $existing = pg_query_params($connection, 'SELECT 1 FROM plugins.plugin_migrations WHERE plugin_name = $1 AND migration_name = $2', [$pluginName, $migrationName]);
                if ($existing && pg_num_rows($existing) > 0) continue;
                $sql = file_get_contents($migrationPath);
                if ($sql === false || !pg_query($connection, $sql)) {
                    throw $error("Migration '{$migrationName}' failed: " . pg_last_error($connection));
                }
                if (!pg_query_params($connection, 'INSERT INTO plugins.plugin_migrations (plugin_name, migration_name) VALUES ($1, $2)', [$pluginName, $migrationName])) {
                    throw $error("Could not record migration '{$migrationName}'.");
                }
            }
            if (!pg_query($connection, 'COMMIT')) throw $error('Could not commit plugin migrations.');
        } catch (\Throwable $failure) {
            @pg_query($connection, 'ROLLBACK');
            throw $failure;
        } finally {
            pg_close($connection);
        }
    }
}
