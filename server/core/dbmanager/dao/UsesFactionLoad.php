<?php

// Keep catalogue reads and export writes on the same admitted load.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

trait UsesFactionLoad {
    // Pick the latest init before checking completion. Never fall back to an older active session.
    private const CURRENT_INIT = <<<'SQL'
        SELECT i.canonical_event#>'{payload,plugins}' AS plugins,i.event_sha256
        FROM (SELECT * FROM public.core_protocol_event WHERE event_type='init' ORDER BY id DESC LIMIT 1) i
        JOIN public.core_request_execution e USING (session_id,request_id,generation,turn_id,event_type)
        JOIN public.core_runtime_session s ON s.session_id=i.session_id AND s.active_generation=i.generation
        WHERE jsonb_typeof(i.canonical_event#>'{payload,plugins}')='array' AND e.state='complete' AND e.request_sha256=i.event_sha256
          AND s.state='active' AND s.game='fo4' AND s.runtime_variant=i.canonical_event->>'runtime_variant'
          AND i.canonical_event->>'protocol_version'='2' AND s.capabilities @> '["context.loaded_plugins"]'::jsonb
        SQL;

    // Order all init event IDs and commits against faction reads. Use the two-key namespace,
    // separate from session locks. The following statement gets a fresh READ COMMITTED snapshot.
    public function lockFactionLoad(bool $init): void {
        $this->connection()->fetchOne($init
            ? 'SELECT pg_advisory_xact_lock(1178682196, 1)'
            : 'SELECT pg_advisory_xact_lock_shared(1178682196, 1)');
    }
}
