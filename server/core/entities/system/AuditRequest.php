<?php

// One row of core_audit_request as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\AuditRequestDao;
use Synth\Core\Entities\Base\AbstractAuditRequest;

/** One row of core_audit_request. */
final class AuditRequest extends AbstractAuditRequest
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractAuditRequest $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * Recorded LLM requests that answered Ok, and all of them, over the last 24 hours, 72 hours, 7 days and lifetime.
     *
     * @return array<string, array{success: int, total: int}>
     */
    public static function outcomeCounts(): array
    {
        $dao = AuditRequestDao::current();
        $counts = [];
        foreach (['24h', '72h', '7d', 'lifetime'] as $period) {
            $row = $dao->dashboardOutcomeCounts($period) ?? [];
            $counts[$period] = ['success' => (int) ($row['success'] ?? 0), 'total' => (int) ($row['total'] ?? 0)];
        }

        return $counts;
    }

    /** Deletes every request audit row (Request Logs' Clear audit log, R13d). */
    public static function deleteAll(): void
    {
        \Synth\Core\DbManager\Dao\AuditRequestDao::current()->deleteAll();
    }

    /** Deletes the relationship evaluator's request rows, or only those older than an interval ("1 week"; R13d). */
    public static function deleteRelationship(?string $olderThanInterval = null): void
    {
        \Synth\Core\DbManager\Dao\AuditRequestDao::current()->deleteRelationship($olderThanInterval);
    }
}
