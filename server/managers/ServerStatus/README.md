# ServerStatus (health checks)

Read-only health checks behind `health.php?check=live|db|api-keys|npcs|catalog|llm|all`
(`Synth\Managers\ServerStatus\HealthCheckManager`). Each check returns `[httpStatus, body]`, never throws, and never
writes, migrates, locks or sends a provider request. Routes, status rules and evidence are in
[docs/HEALTH-CHECKS.md](../../docs/HEALTH-CHECKS.md).

- `live` needs no configuration or database.
- `api-keys` asks the existing `ApiBadge` facade; `npcs` asks `CharacterDao::availableCount()`.
- `catalog` asks `CatalogSync::readiness()` (`managers/CatalogSync`): an empty biography, World Knowledge or item
  description table is an error.
- `llm` reads only connector url and model, and opens a bare TCP connection to at most five distinct local endpoints (IP literals and localhost), in parallel, within two seconds, one request at a time. Hosted host names are never resolved.

Entry point: `health.php` (a thin dispatcher).

## Status endpoints

Every endpoint that reports server or request state, and what it answers. All are read-only.

| Endpoint | Caller | Reports |
| --- | --- | --- |
| `GET health.php` (`/api/v1/health`) | launcher, dashboard | Full readiness: database, UTF8 encoding, runtime schema, migration ledger; the shared API key store and the background processor as advisory fields. 200 ready, 503 with one `error`. |
| `GET health.php?check=live` (`/api/v1/health/live`) | game client, every 5 to 60 s | The web server and PHP answer. Touches no configuration or database. |
| `GET health.php?check=db` (`/api/v1/health/db`) | dashboard | The database answers a query and uses a supported encoding. |
| `GET health.php?check=api-keys` (`/api/v1/health/api-keys-configured`) | dashboard | How many stored API keys are non-empty (a count, never a key). |
| `GET health.php?check=npcs` (`/api/v1/health/npcs-available`) | dashboard | How many NPC profiles exist. |
| `GET health.php?check=catalog` | dashboard | Row counts of the shipped catalog tables; 503 when one is empty. |
| `GET health.php?check=llm` (`/api/v1/health/llm`) | dashboard | Configured LLM connectors and how many local endpoints accept a TCP connection. |
| `GET health.php?check=all` | Control Panel Health tab, every 10 s | `db`, `api-keys`, `npcs`, `catalog` and `llm` in one answer. |
| `POST diary_status.php` | game client | The state of a diary request the plugin already owns (`MemoryManager`, `synth_diary_request_status()`). |
| `GET tts_status.php?cache_key=` (`/api/v1/messages/<cache key>`) | game client | The delivery state of one NPC line's speech, `synth.tts_status.v1` (`TtsStudio\TtsStatusRead`). |
| `GET /api/v1/messages/<id>` | game client | One queued result: 200 once with the payload, then 409 `delivered`; 409 `pending` while it is produced; 404 when cancelled, expired or unknown. |

The status rules for the `health.php` family are in [docs/HEALTH-CHECKS.md](../../docs/HEALTH-CHECKS.md).

## TurnMainLock

`TurnMainLock::acquire()` makes every legacy turn except the fast commands (`all_fast_commands`) wait for the logical
`MAIN` semaphore, which is released when the response is emitted. When the wait fails, the request ends. Player info and
new game requests then wait a second for their data. Moved unchanged from `main_synth_pipeline.php` (R07b).
