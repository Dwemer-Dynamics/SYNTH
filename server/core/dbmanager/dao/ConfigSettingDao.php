<?php

// The one read point for core_config_setting. Reads are array or scalar hydrated, never the identity map, so each call sees
// the row as the shared session sees it now: a direct legacy write, even one still uncommitted in the caller's transaction,
// is visible to the next read. No read locks. The entity is mapped read-only, so the writes (upsert, delete) are
// parameterized DBAL statements on the same session. Legacy narrator assignments share these guarded writes.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\ResultSetMapping;
use RuntimeException;
use Synth\Core\Entities\Base\AbstractConfigSetting;


/** Reads stored settings by scope and key. */
final class ConfigSettingDao
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    private function fresh(): EntityManagerInterface
    {
        $this->entityManager->clear();

        return $this->entityManager;
    }

    /** Called once by Database::boot(): makes this DAO's static reads use the shared EntityManager. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /** Forgets the shared DAO instance on Database::reset(); tests only. */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /** A DAO over one EntityManager, for code (and tests) that owns its own legacy session. */
    public static function using(EntityManagerInterface $entityManager): self
    {
        return new self($entityManager);
    }

    /** The configured process-wide DAO. */
    public static function shared(): self
    {
        return self::$instance ?? throw new \LogicException('Database::boot() must be called before settings are read.');
    }

    /** The mapped row of one setting, or null when it has no row. Prefer value() for plain reads. */
    public function find(string $scope, string $key): ?AbstractConfigSetting
    {
        return $this->fresh()->find(AbstractConfigSetting::class, ['scope' => $scope, 'key' => $key]);
    }

    /** Raw stored value ('' for a NULL value), or null when the setting has no row or the table is unreadable. */
    public function value(string $scope, string $key): ?string
    {
        try {
            $rows = $this->entityManager->createQuery('SELECT s.key, s.value FROM '.AbstractConfigSetting::class
                .' s WHERE s.scope = :scope AND s.key = :key')
                ->setParameter('scope', $scope)->setParameter('key', $key)->setMaxResults(1)->getArrayResult();
        } catch (DbalException|DriverException $error) {
            // As the legacy read did: execQuery() has logged the failure, and an unreadable setting reads as absent.
            return null;
        }

        return $rows === [] ? null : strval($rows[0]['value'] ?? '');
    }

    /**
     * Raw stored values for the named keys of one scope that have a row, in one read; throws when unreadable.
     *
     * @param list<string|int> $keys
     * @return array<string|int, string>
     */
    public function values(string $scope, array $keys): array
    {
        // One statement with one text[] parameter: DQL IN (:keys) would bind a parameter per key and fail past
        // PostgreSQL's 65535-parameter limit. An empty list still runs, so an unreadable table still throws.
        $literal = '{'.implode(',', array_map(static fn($key) => '"'.addcslashes(strval($key), '"\\').'"', $keys)).'}';
        $mapping = (new ResultSetMapping())->addScalarResult('config_key', 'key')->addScalarResult('config_value', 'value');
        try {
            $rows = $this->entityManager->createNativeQuery(
                'SELECT config_key, config_value FROM public.core_config_setting WHERE scope = ? AND config_key = ANY(CAST(? AS text[]))',
                $mapping
            )->setParameter(1, $scope)->setParameter(2, $literal)->getScalarResult();
        } catch (DbalException|DriverException $error) {
            throw new RuntimeException('Unable to read '.$scope.' settings', 0, $error);
        }
        $values = [];
        foreach ($rows as $row) {
            $values[strval($row['key'])] = strval($row['value'] ?? '');
        }

        return $values;
    }

    /**
     * Rows of one scope (only the named keys when given), ordered by key, read FOR SHARE: the rows stay unchangeable until the
     * caller's open transaction ends, and the read joins that transaction because it runs on the same session. Returns [] when
     * the read fails, as the legacy read did.
     *
     * @param list<string>|null $keys
     * @return array<string, string> key => value ('' for NULL)
     */
    public function valuesForShare(string $scope, ?array $keys = null): array
    {
        $sql = 'SELECT config_key, config_value FROM public.core_config_setting WHERE scope = ?';
        $parameters = [$scope];
        if ($keys !== null) {
            if ($keys === []) {
                return [];
            }
            $sql .= ' AND config_key IN ('.implode(', ', array_fill(0, count($keys), '?')).')';
            array_push($parameters, ...array_map('strval', $keys));
        }
        try {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative($sql.' ORDER BY config_key FOR SHARE', $parameters);
        } catch (DbalException|DriverException $error) {
            return [];
        }
        $values = [];
        foreach ($rows as $row) {
            $values[strval($row['config_key'])] = strval($row['config_value'] ?? '');
        }

        return $values;
    }

    /**
     * Every stored row of one scope, ordered by key, as id, value ('' for NULL), description and updated_at; throws when
     * unreadable.
     *
     * @return list<array{id: string, value: string, description: string, updated_at: ?string}>
     */
    public function all(string $scope): array
    {
        $mapping = (new ResultSetMapping())->addScalarResult('config_key', 'id')->addScalarResult('config_value', 'value')
            ->addScalarResult('description', 'description')->addScalarResult('updated_at', 'updated_at');
        try {
            $rows = $this->entityManager->createNativeQuery(
                'SELECT config_key, config_value, description, updated_at FROM public.core_config_setting WHERE scope = ? ORDER BY config_key ASC',
                $mapping
            )->setParameter(1, $scope)->getScalarResult();
        } catch (DbalException|DriverException $error) {
            throw new RuntimeException('Unable to read '.$scope.' settings', 0, $error);
        }

        return array_map(static fn(array $row): array => [
            'id' => strval($row['id']),
            'value' => strval($row['value'] ?? ''),
            'description' => strval($row['description'] ?? ''),
            'updated_at' => isset($row['updated_at']) ? strval($row['updated_at']) : null,
        ], $rows);
    }

    // Filter the whole INSERT on the same connection, even in autocommit or a caller-owned transaction.
    // An explicit narrator profile must survive until the setting (including a batch) commits.
    private static function assignmentRows(string $scope, array $values, string $rows, array &$parameters): string
    {
        if ($scope !== 'narrator' || !array_key_exists('profile_id', $values)) {
            return 'VALUES '.$rows;
        }

        // Rechat joins the canonical decimal text. Reject alternate PostgreSQL integer syntaxes
        // and out-of-range input without aborting a caller-owned transaction.
        $id = (string) $values['profile_id'];
        $parameters[] = (string) (int) $id === $id && (int) $id > 0 && (int) $id <= 2147483647 ? $id : null;

        return 'SELECT * FROM (VALUES '.$rows.') AS settings WHERE EXISTS '
            .'(SELECT 1 FROM public.core_profiles WHERE id = ? FOR KEY SHARE)';
    }

    /**
     * Stores one setting, replacing any previous value. A null description keeps the stored one (or '' for a new row).
     * Returns false when the statement fails, as the legacy writer did.
     */
    public function upsert(string $scope, string $key, string $value, ?string $description = null): bool
    {
        if (self::reserved($scope, [$key])) {
            return false;
        }

        $parameters = [$scope, $key, $value, $description ?? ''];
        $rows = self::assignmentRows($scope, [$key => $value], '(?, ?, ?, ?, CURRENT_TIMESTAMP)', $parameters);
        $parameters[] = $description !== null ? 'true' : 'false';
        try {
            return $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO public.core_config_setting (scope, config_key, config_value, description, updated_at) '.$rows.' '
                .'ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, '
                .'description = CASE WHEN CAST(? AS boolean) THEN EXCLUDED.description ELSE public.core_config_setting.description END, updated_at = CURRENT_TIMESTAMP',
                $parameters
            ) === 1;
        } catch (DbalException|DriverException $error) {
            return false;
        }
    }

    /**
     * Stores one setting only when it has no row, in one statement: a stored value (even '', '0' or NULL) and a concurrent
     * writer's value are kept. True when the statement ran, whether or not it inserted; false when it failed.
     */
    public function insertIfAbsent(string $scope, string $key, string $value): bool
    {
        if (self::reserved($scope, [$key])) {
            return false;
        }

        $parameters = [$scope, $key, $value];
        $rows = self::assignmentRows($scope, [$key => $value], '(?, ?, ?)', $parameters);
        try {
            $connection = $this->entityManager->getConnection();
            $inserted = $connection->executeStatement(
                'INSERT INTO public.core_config_setting (scope, config_key, config_value) '.$rows.' '
                .'ON CONFLICT (scope, config_key) DO NOTHING',
                $parameters
            );
            if (!$inserted && $scope === 'narrator' && $key === 'profile_id') {
                // A concurrent seed is success; a missing target with no saved setting is not.
                return $connection->fetchOne('SELECT 1 FROM public.core_config_setting WHERE scope=? AND config_key=?', [$scope, $key]) !== false;
            }
        } catch (DbalException|DriverException $error) {
            return false;
        }

        return true;
    }

    /**
     * Stores several settings of one scope in one statement (all or none), replacing previous values. Descriptions are kept.
     * Returns false when the statement fails, as the legacy writer did.
     *
     * @param array<string, string> $values config_key => config_value
     */
    public function upsertMany(string $scope, array $values): bool
    {
        if (self::reserved($scope, array_keys($values))) {
            return false;
        }

        if ($values === []) {
            return true;
        }
        $rows = [];
        $parameters = [];
        foreach ($values as $key => $value) {
            $rows[] = '(?, ?, ?)';
            array_push($parameters, $scope, (string) $key, (string) $value);
        }
        $source = self::assignmentRows($scope, $values, implode(',', $rows), $parameters);
        try {
            return $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO public.core_config_setting (scope, config_key, config_value) '.$source
                .' ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value',
                $parameters
            ) === count($values);
        } catch (DbalException|DriverException $error) {
            return false;
        }
    }

    /** Removes one setting (back to its default); true when the statement ran, whether or not a row existed. */
    public function delete(string $scope, string $key): bool
    {
        if (self::reserved($scope, [$key])) {
            return false;
        }

        try {
            $this->entityManager->getConnection()->executeStatement(
                'DELETE FROM public.core_config_setting WHERE scope = ? AND config_key = ?',
                [$scope, $key]
            );
        } catch (DbalException|DriverException $error) {
            return false;
        }

        return true;
    }

    /**
     * Rows of one scope whose key starts with the prefix (the prefix is literal: LIKE wildcards in it do not match),
     * ordered by key (the first $limit when given), as id and value ('' for NULL). Returns [] when the table is unreadable, as the legacy read did.
     *
     * @return list<array{id: string, value: string}>
     */
    public function withPrefix(string $scope, string $prefix, ?int $limit = null): array
    {
        $mapping = (new ResultSetMapping())->addScalarResult('config_key', 'id')->addScalarResult('config_value', 'value');
        try {
            $rows = $this->entityManager->createNativeQuery(
                "SELECT config_key, config_value FROM public.core_config_setting WHERE scope = ? AND config_key LIKE ? ESCAPE '!' ORDER BY config_key ASC"
                .($limit !== null ? ' LIMIT '.max(0, $limit) : ''),
                $mapping
            )->setParameter(1, $scope)->setParameter(2, self::likePrefix($prefix))->getScalarResult();
        } catch (DbalException|DriverException $error) {
            return [];
        }

        return array_map(static fn(array $row): array => ['id' => strval($row['id']), 'value' => strval($row['value'] ?? '')], $rows);
    }

    /** Renames one setting's key within its scope; true when the statement ran, whether or not a row matched. */
    public function rename(string $scope, string $key, string $newKey): bool
    {
        // Renaming arbitrary text cannot establish a profile assignment.
        if (($scope === 'narrator' && $newKey === 'profile_id') || self::reserved($scope, [$key, $newKey])) {
            return false;
        }

        try {
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE public.core_config_setting SET config_key = ? WHERE scope = ? AND config_key = ?',
                [$newKey, $scope, $key]
            );
        } catch (DbalException|DriverException $error) {
            return false;
        }

        return true;
    }

    /**
     * Removes every row of one scope whose key starts with any of the prefixes, in one statement. True when the statement
     * ran, whether or not a row matched; an empty list does nothing. An empty or non-string prefix would match the whole
     * scope, so the call refuses (false) without deleting anything.
     *
     * @param list<string> $prefixes
     */
    public function deleteByPrefixes(string $scope, array $prefixes): bool
    {
        if (str_contains($scope, "\0")) {
            return false;
        }
        if ($prefixes === []) {
            return true;
        }
        $parameters = [$scope];
        $conditions = [];
        foreach ($prefixes as $prefix) {
            if (!is_string($prefix) || $prefix === '' || ($scope === 'general' && str_starts_with('player.spectator', $prefix))
                || ($scope === 'meta' && str_starts_with('ui.favorite_settings', $prefix))
                || str_contains($prefix, "\0")) {
                return false;
            }
            $conditions[] = "config_key LIKE ? ESCAPE '!'";
            $parameters[] = self::likePrefix($prefix);
        }
        try {
            $this->entityManager->getConnection()->executeStatement(
                'DELETE FROM public.core_config_setting WHERE scope = ? AND ('.implode(' OR ', $conditions).')',
                $parameters
            );
        } catch (DbalException|DriverException $error) {
            return false;
        }

        return true;
    }

    private static function reserved(string $scope, array $keys): bool {
        if (str_contains($scope, "\0")) {
            return true;
        }

        foreach ($keys as $key) {
            if (trim((string) $key) === 'player.spectator'
                || ($scope === 'meta' && trim((string) $key) === 'ui.favorite_settings')
                || str_contains((string) $key, "\0")) {
                return true;
            }
        }

        return false;
    }

    private static function likePrefix(string $prefix): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix).'%';
    }

    /**
     * Claims a cooldown window in one statement: stores the current time under the key unless the stored time is within
     * $windowSeconds. True when this call took the claim. A failed statement throws.
     */
    public function claimCooldown(string $scope, string $key, int $windowSeconds): bool
    {
        if (($scope === 'narrator' && $key === 'profile_id') || self::reserved($scope, [$key])) {
            return false;
        }

        $rows = $this->entityManager->getConnection()->fetchFirstColumn(
            "INSERT INTO public.core_config_setting AS cooldown (scope, config_key, config_value)
             VALUES (?, ?, floor(extract(epoch FROM clock_timestamp()))::bigint::text)
             ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value
             WHERE CASE WHEN cooldown.config_value ~ '^[0-9]{1,12}$'
                 THEN cooldown.config_value::bigint <= EXCLUDED.config_value::bigint - CAST(? AS bigint)
                 ELSE true END
             RETURNING config_key",
            [$scope, $key, $windowSeconds]
        );

        return count($rows) === 1;
    }
}
