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
     * Recorded LLM request outcome counts over the last 24 hours, 72 hours, 7 days and lifetime.
     * Excludes in-flight (`running`) requests from failure calculations.
     *
     * @return array<string, array{success: int, completed: int, failed: int, cancelled: int, running: int, unknown: int, total: int}>
     */
    public static function outcomeCounts(): array
    {
        $dao = AuditRequestDao::current();
        $counts = [];
        foreach (['24h', '72h', '7d', 'lifetime'] as $period) {
            $counts[$period] = self::normalizeOutcomeRow($dao->dashboardOutcomeCounts($period) ?? []);
        }

        return $counts;
    }

    /**
     * Normalizes an outcome row into consistent integer buckets.
     *
     * @param array<string, mixed> $row
     * @return array{success: int, completed: int, failed: int, cancelled: int, running: int, unknown: int, total: int}
     */
    public static function normalizeOutcomeRow(array $row): array
    {
        $completed = max(0, (int) ($row['completed'] ?? $row['success'] ?? 0));
        $running = max(0, (int) ($row['running'] ?? 0));
        $cancelled = max(0, (int) ($row['cancelled'] ?? 0));
        $failed = max(0, (int) ($row['failed'] ?? 0));
        $unknown = max(0, (int) ($row['unknown'] ?? 0));
        $total = max(0, (int) ($row['total'] ?? ($completed + $running + $cancelled + $failed + $unknown)));

        return [
            'success' => $completed,
            'completed' => $completed,
            'failed' => $failed,
            'cancelled' => $cancelled,
            'running' => $running,
            'unknown' => $unknown,
            'total' => $total,
        ];
    }

    /**
     * Share of requests that finished unsuccessfully (excluding still-running requests).
     *
     * @param array{completed?: int, success?: int, running?: int, total?: int} $counts
     */
    public static function failureRatio(array $counts): float
    {
        $total = max(0, (int) ($counts['total'] ?? 0));
        if ($total === 0) {
            return 0.0;
        }
        $completed = max(0, (int) ($counts['completed'] ?? $counts['success'] ?? 0));
        $running = max(0, (int) ($counts['running'] ?? 0));
        $unfinished = max(0, $total - $completed - $running);

        return $unfinished / $total;
    }

    /** Deletes every request audit row (Request Logs' Clear audit log, R13d). */
    public static function deleteAll(): void
    {
        \Synth\Core\DbManager\Dao\AuditRequestDao::current()->deleteAll();
    }

}
