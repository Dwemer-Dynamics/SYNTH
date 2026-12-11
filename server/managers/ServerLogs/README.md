# ServerLogs (Server Logs page and Diagnose)

Read-only access to the server's text logs under `log/` for Control Panel > Diagnostics > Server Logs
(`/ui/?section=control&tab=srvlogs`) and its Diagnose assistant. Routes: `api/v1/control/server-logs.php`
(`GET control/server-logs`, `GET|POST control/server-logs/assist`).

- `ServerLogReader`: the fixed sources (`SOURCES`, file names only; the client names an id, never a path), the current
  file and Logger's three rotated generations. Reads newest first in 64 KiB windows within a byte budget, turns timed
  lines into entries (SYNTH Logger, PHP `error_log`, Apache and ISO-time markers) and untimed lines into their detail,
  and redacts every entry (`Synth\Lib\Logger::redact` plus URL user info, JWTs and code-host access tokens) before it is filtered
  or returned. `timeline()` merges sources into one page with an opaque cursor; `tail()` answers what was appended
  since its token. A cursor or token that no longer matches the files throws `ServerLogRefresh` (409).
- `ServerLogTools`: the assistant's read-only tools (overview, read_log, trace_request, recent_llm_requests,
  llm_request), each bounded and redacted.
- `ServerLogAssistant`: the bounded tool loop (at most six tools, 48k characters of context, one question at a time).
  It runs only on the player's POST, through the Summaries connector (`CORE_CONNECTOR_SUMMARY`); its model calls are
  logged under the purpose `server_logs_diagnose`. Log text is passed to the model as untrusted data.

Ported from chevo's Server Logs (`lib/ServerLogReader.php`, `ServerLogTools.php`, `ServerLogAssistant.php`). SYNTH
writes plain text logs, not chevo's JSON-lines journal, so the reader parses text and the trace follows Logger's
`rid=` request id. Tests: `tests/ServerLogs/`.

`RequestAuditCleanup` (R13d) serves Request Logs' Clear audit log and Relationship Logs' Clean up requests: it deletes
rows of the request audit (`core_audit_request`), all of them or the relationship evaluator's (optionally only those older
than an age from `AGES`). Routes: `POST /api/v1/control/request-audit/clear` and
`POST /api/v1/control/request-audit/clear-relationship` (`api/v1/control/request-audit.php`; the edit API write gate and
the session token).
