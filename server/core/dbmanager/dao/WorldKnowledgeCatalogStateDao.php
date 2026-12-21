<?php

// Reads and writes the singleton World Knowledge catalog import state (public.core_worldknowledge_catalog_state)
// and holds the World Knowledge write lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DateTimeImmutable;
use RuntimeException;
use Synth\Core\Entities\Base\AbstractWorldknowledgeCatalogState;

final class WorldKnowledgeCatalogStateDao
{
    use UsesEntityManager;

    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';
    private const STATE_ID = 1;

    /**
     * Runs $work inside a database transaction holding the World Knowledge state row lock (FOR UPDATE).
     * Reuses an active transaction if the caller already opened one.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withLock(callable $work): mixed
    {
        $driver = $this->connection()->getDriver();
        $alreadyInTx = $driver instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? ($driver->session()->isTransactionIdle() === false)
            : $this->connection()->isTransactionActive();

        $run = function () use ($work): mixed {
            $found = $this->connection()->fetchOne(
                'SELECT id FROM public.core_worldknowledge_catalog_state WHERE id = :id FOR UPDATE',
                ['id' => self::STATE_ID]
            );
            if ($found === false) {
                throw new RuntimeException('The World Knowledge catalog state row is missing; run the database migrations.');
            }

            return $work();
        };

        if ($alreadyInTx) {
            return $run();
        }

        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'withManagementTransaction')) {
                return $session->withManagementTransaction(static fn (): mixed => $run());
            }
            $tx = new SessionTransactionDao($session);
            if ($tx->begin() === false) {
                throw new RuntimeException('Unable to begin World Knowledge transaction.');
            }
            try {
                $result = $run();
                if ($tx->commit() === false) {
                    throw new RuntimeException('Unable to commit World Knowledge transaction.');
                }

                return $result;
            } catch (\Throwable $error) {
                $tx->rollback();
                throw $error;
            }
        }

        return $this->inTransaction($run);
    }

    public function find(): ?AbstractWorldknowledgeCatalogState
    {
        return $this->fresh()->find(AbstractWorldknowledgeCatalogState::class, self::STATE_ID);
    }

    /** Reads catalog_version directly via DBAL without requiring ORM custom type registration. */
    public function currentCatalogVersion(): ?string
    {
        $version = $this->connection()->fetchOne(
            'SELECT catalog_version FROM public.core_worldknowledge_catalog_state WHERE id = :id',
            ['id' => self::STATE_ID]
        );

        return is_string($version) && $version !== '' ? $version : null;
    }

    /** @return list<AbstractWorldknowledgeCatalogState> */
    public function findAll(int $limit = 10): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeCatalogState::class)->findBy([], ['id' => 'ASC'], max(1, $limit))
        );
    }

    public function writeMarker(
        string $catalogId,
        string $catalogVersion,
        string $articlesSha256,
        string $manifestSha256,
        int $rowCount,
        DateTimeImmutable $now
    ): void {
        $this->connection()->executeStatement(
            'UPDATE public.core_worldknowledge_catalog_state '
            . 'SET catalog_id = :catalogId, catalog_version = :version, articles_sha256 = :articles, '
            . 'manifest_sha256 = :manifest, row_count = :rowCount, imported_at = :now WHERE id = :id',
            [
                'catalogId' => $catalogId,
                'version' => $catalogVersion,
                'articles' => $articlesSha256,
                'manifest' => $manifestSha256,
                'rowCount' => $rowCount,
                'now' => $now->format(self::TIME_FORMAT),
                'id' => self::STATE_ID,
            ]
        );
    }

    /**
     * Records an imported supplement under its name in supplements jsonb.
     *
     * @param array<string, mixed> $extra
     */
    public function writeSupplementMarker(
        string $name,
        string $catalogVersion,
        string $articlesSha256,
        string $manifestSha256,
        int $rowCount,
        DateTimeImmutable $now,
        array $extra = []
    ): void {
        $entry = array_merge([
            'catalog_version' => $catalogVersion,
            'articles_sha256' => $articlesSha256,
            'manifest_sha256' => $manifestSha256,
            'row_count' => $rowCount,
            'imported_at' => $now->format(DATE_ATOM),
        ], $extra);

        $this->connection()->executeStatement(
            'UPDATE public.core_worldknowledge_catalog_state '
            . 'SET supplements = jsonb_set(supplements, ARRAY[CAST(:name AS TEXT)], CAST(:entry AS JSONB), true) '
            . 'WHERE id = :id',
            [
                'name' => $name,
                'entry' => json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'id' => self::STATE_ID,
            ]
        );
    }
}
