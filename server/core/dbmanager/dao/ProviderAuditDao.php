<?php

// The core_audit_request rows the LLM drivers write for each provider call (drivers/llm/Drivers). Each goes through the legacy
// session's insert(), as before, so its logging and failure result (false) are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Writes provider request audit rows on one legacy session. */
final class ProviderAuditDao
{
    public function __construct(private readonly object $db) {}

    /** Records one provider request (request, result, connector, url and optional usage) in core_audit_request. */
    public function record(array $row): mixed
    {
        return $this->db->insert('core_audit_request', $row);
    }
}
