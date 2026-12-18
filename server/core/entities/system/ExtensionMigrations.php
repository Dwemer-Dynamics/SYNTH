<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ExtensionDataDao;

// Keep the operation lock, ledger and individual file commits on the same database session.
final class ExtensionMigrations
{
    private ExtensionDataDao $dao;

    public function __construct(?ExtensionDataDao $dao = null)
    {
        $this->dao = $dao ?? ExtensionDataDao::current();
    }

    public function withLock(string $id, callable $operation): mixed
    {
        return $this->dao->withMigrationLock($id, $operation);
    }

    /** @return array<string, array<string, string>> */
    public function ledger(): array {
        return $this->dao->migrationLedger();
    }

    public function applied(string $id): array
    {
        return $this->dao->appliedMigrations($id);
    }

    public function apply(string $id, string $name, string $sha256, array $statements): void
    {
        $this->dao->applyMigration($id, $name, $sha256, $statements);
    }
}
