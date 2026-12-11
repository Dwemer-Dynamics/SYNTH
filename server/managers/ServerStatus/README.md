# ServerStatus (health checks)

Read-only health checks behind `health.php?check=live|db|api-keys|npcs|llm|all`
(`Synth\Managers\ServerStatus\HealthCheckManager`). Each check returns `[httpStatus, body]`, never throws, and never
writes, migrates, locks or sends a provider request. Routes, status rules and evidence are in
[docs/HEALTH-CHECKS.md](../../docs/HEALTH-CHECKS.md).

- `live` needs no configuration or database.
- `api-keys` asks the existing `ApiBadge` facade; `npcs` asks `CharacterDao::availableCount()`.
- `llm` reads only connector url and model, and opens a bare TCP connection to at most five distinct local endpoints (IP literals and localhost), in parallel, within two seconds, one request at a time. Hosted host names are never resolved.

Entry point: `health.php` (a thin dispatcher).

## TurnMainLock

`TurnMainLock::acquire()` makes every legacy turn except the fast commands (`all_fast_commands`) wait for the logical
`MAIN` semaphore, which is released when the response is emitted. When the wait fails, the request ends. Player info and
new game requests then wait a second for their data. Moved unchanged from `main_synth_pipeline.php` (R07b).
