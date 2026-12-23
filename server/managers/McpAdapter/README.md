# McpAdapter: an MCP endpoint for an AI agent on this machine

`POST /api/v1/mcp` lets an AI agent that runs on the player's own machine read the playthrough the server has
loaded (memories, recorded events, NPC biographies, world knowledge added on this server) and, when the local
administrator allows it, make a small set of edits. It speaks the Model Context Protocol and only translates tool
calls into the generic [edit API](../../api/v1/editing/index.php) and the memory edit of
[`edit/memory-edits`](../../api/v1/editing/memory-edits.php). If the edit API refuses something, the tool refuses it
with the same status and message. Ported from chevo's `managers/McpAdapter`.

Setup and the security model for users: [docs/MCP-ADAPTER.md](../../docs/MCP-ADAPTER.md).

## Access

- Off by default. `sudo php bin/mcp-access.php {status|off|read-only|read-write}` is the only writer of the mode
  (`core_mcp_access_policy`, one row; no row is off). Settings, presets and imports cannot change it. An off or
  unreadable policy answers `404` as if the route did not exist.
- Only a direct loopback caller: `127.0.0.0/8` or `::1`, no forwarding header, and a Host header naming this
  machine (`LocalAccess::isDirectLoopbackClient()` and `hostAllowed()`). The machine's LAN or WSL address is
  refused with `403 forbidden`. Unlike edit API writes, a web-server login does not open it.
- A page of another site is refused with `403 invalid_origin` (`SameOriginRequest`, judged as a write). The body must
  be `application/json`, at most 64 KiB, so no cross-site form can send one.
- `api/index.php` answers this route before the extension hooks, so no extension reads an agent's calls or answers.
- In `read-only` mode the write tools are not listed and a direct call to one is refused.

## Tools

Page size 1 to 50 (20 by default), offset at most 1000000, search text at most 128 characters. Unknown arguments,
wrong types and over-long text are refused before any route runs. There are no delete tools.

| Tool | Route it becomes | Answer |
| --- | --- | --- |
| `memory_list` | `GET edit/memory` (`filter[status]`, default `active`; `filter[source_type]`; newest first) | `rowid`, `summary`, `tags`, `companions`, `source_type`, `status`, `revision`, `topic`, `location`, `gamets` |
| `memory_read` | `GET edit/memory/{memory_id}` | the full row |
| `event_list` | `GET edit/context-event` (`filter[type]`, newest first) | the rows |
| `event_read` | `GET edit/context-event/{event_id}` | the row |
| `npc_list` | `GET edit/npc?order=npc_name` | `id`, `npc_name`, `occupation` |
| `npc_biography_read` | `GET edit/npc/{npc_id}` | `id`, `npc_name`, `npc_static_bio`, `personality`, `appearance`, `occupation` |
| `knowledge_list` | `GET edit/worldknowledge-article?filter[source_kind]=custom` | `entry_id`, `topic`, `aliases`, `category`, `tags`, `is_active` |
| `knowledge_read` | `GET edit/worldknowledge-article/{entry_id}`; 404 unless `source_kind` is `custom` | the article text and classes |
| `server_log_overview` | `ServerLogTools` `overview` (managers/ServerLogs) | `{summary, text}`: last-hour error and warning counts, newest errors |
| `server_log_read` | `ServerLogTools` `read_log`: `source`, `levels`, `query`, `minutes` (1-10080), `limit` (1-60) | `{summary, text}`, compact log lines |
| `server_log_trace` | `ServerLogTools` `trace_request`: `id` | `{summary, text}`, one request's entries |

The server log tools read through the Server Logs page's bounded reader, so credentials are already redacted. The
LLM request-log tools of `ServerLogTools` are not offered, as in chevo.

Write tools, in `read-write` mode only:

| Tool | Route it becomes |
| --- | --- |
| `memory_update` | the memory read (for its revision), then `MemoryEditor::edit()` on the `mcp` channel: `summary` (4000) and/or `tags` (500). The change is in `core_memory_edit_audit` and can be undone on the Memories page. |
| `npc_biography_update` | `PATCH edit/npc/{npc_id}` with any of `npc_static_bio`, `personality`, `appearance` (4000 each), `occupation` (255) |
| `knowledge_create` | `POST edit/worldknowledge-article` with `topic`, its canonical topic (the first comma-separated part, as the World Knowledge page sets it) and any of `aliases`, `category`, `tags`, `topic_desc`, `topic_desc_basic` |
| `knowledge_update` | the article read (refused unless `custom`), then `PATCH edit/worldknowledge-article/{entry_id}` with any of those five fields; `null` clears one |

After a world knowledge write the article's search vector is refreshed, as the World Knowledge page does. Every
write is logged as `McpAdapter write <METHOD> <route>`, never with its content. A tool answer is one text block
holding JSON; a refusal is marked `isError` and holds `{"error": "...", "status": 404}` (status only when a route
refused). An answer over 256 KiB is refused whole with `result_too_large`.

SYNTH keeps the loaded playthrough in its core tables (a load swaps them), so the tools need no playthrough id and
chevo's `no_playthrough` refusal does not exist here.

## What it never reaches

`EditRoutes::ENTITIES` is `memory`, `context-event`, `npc` and `worldknowledge-article`. API keys (`api-badge`), the
connectors, `config`, profiles, the LLM request log and every other entity answer `404` from the route runner; no tool
names them, and arguments cannot name an entity or a path. NPC answers keep only the identity and biography columns.

## Not ported from chevo

- `journal_list` (Background Life journal): SYNTH has no Background Life journal yet. Add it here when that owner
  exists.
- `event_read` needs no playthrough check, for the reason above.

## Protocol

Revision `2025-06-18`, Streamable HTTP transport, without sessions: one JSON-RPC message per `POST`, one
`application/json` answer. Served methods: `initialize`, `ping`, `tools/list`, `tools/call`; notifications and
responses are accepted with `202`; `GET` and `DELETE` answer `405`; a batch is refused. After `initialize`, an
`MCP-Protocol-Version` header naming another revision answers `400`.

## Code

| File | Holds |
| --- | --- |
| [`api/v1/mcp.php`](../../api/v1/mcp.php) | The entry point: policy, access, body size, answer. |
| [`bin/mcp-access.php`](../../bin/mcp-access.php) | The administrator command (root only). |
| `McpPolicy.php` | The access mode, read and saved through `core/entities/system/McpAccessPolicy`. |
| `McpAccess.php` | Whether a request may reach the endpoint. |
| `McpServer.php` | The JSON-RPC messages. |
| `McpTools.php` | The tool list, the argument checks and the route (or `ServerLogTools` tool) each tool becomes. To add a tool, add it to `TOOLS` and to `call()`. |
| `EditRoutes.php` | Runs a route in this process with the calls the edit routes make (`EntityEditor`, `MemoryEditor`); four entities, never a delete. |
| `ToolRefusal.php` | A refused tool call. |

Tests: `tests/McpAdapter/McpAdapterTest.php` (access, modes, unreachable entities, route mapping; no database).
