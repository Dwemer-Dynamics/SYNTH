<?php

/**
 * The clean-up button of Request Logs (R13d; formerly ui/request_logs.php).
 * Acts on the request audit (core_audit_request), which Home's request counts read; the model request log is kept.
 */
declare(strict_types=1);

namespace Synth\Managers\ServerLogs;

use Synth\Core\Entities\System\AuditRequest;

final class RequestAuditCleanup
{
    /** Deletes every request audit row. */
    public static function clearAll(): void
    {
        AuditRequest::deleteAll();
    }
}
