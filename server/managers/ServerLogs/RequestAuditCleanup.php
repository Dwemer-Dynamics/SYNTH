<?php

/**
 * The clean-up buttons of Request Logs and Relationship Logs (R13d; formerly ui/request_logs.php and
 * ui/relationship_logs.php). Both act on the request audit (core_audit_request), which Home's request counts read; the model
 * request log and the relationship history the pages list are kept.
 */
declare(strict_types=1);

namespace Synth\Managers\ServerLogs;

use InvalidArgumentException;
use Synth\Core\Entities\System\AuditRequest;

final class RequestAuditCleanup
{
    /** The ages the relationship clean-up offers (the classic page's list). */
    public const AGES = ['1 hour', '6 hours', '1 day', '3 days', '1 week', '2 weeks', '1 month'];

    /** Deletes every request audit row. */
    public static function clearAll(): void
    {
        AuditRequest::deleteAll();
    }

    /**
     * Deletes the relationship evaluator's request rows: all of them ('') or those older than one of AGES.
     * @throws InvalidArgumentException for another age
     */
    public static function clearRelationship(string $olderThan): void
    {
        if ($olderThan !== '' && !in_array($olderThan, self::AGES, true)) {
            throw new InvalidArgumentException('Choose one of: ' . implode(', ', self::AGES) . '.');
        }
        AuditRequest::deleteRelationship($olderThan === '' ? null : $olderThan);
    }
}
