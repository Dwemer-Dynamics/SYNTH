# MCP adapter: let a local AI agent read and edit SYNTH data

SYNTH can serve the Model Context Protocol (MCP) so an AI agent on **this machine** can read the loaded playthrough
and, if you allow it, make a few edits. It is off by default. The code and the full tool list are in
[managers/McpAdapter/README.md](../managers/McpAdapter/README.md).

## Switch it on

Run the command in the server installation directory, inside WSL, as root. It needs the PHP POSIX extension.

```sh
sudo php bin/mcp-access.php status       # off, read-only or read-write
sudo php bin/mcp-access.php read-only    # the agent can read, not change
sudo php bin/mcp-access.php read-write   # the agent can also use the edit tools
sudo php bin/mcp-access.php off          # switch it off again
```

The mode is stored in the database (`core_mcp_access_policy`) and applies at once. The dashboard, settings, presets
and imports cannot change it. If the database or its migration is missing, the endpoint stays off.

## Connect an agent

Give the agent the server URL as it is reached from this machine, with the transport called "HTTP" or
"Streamable HTTP":

```
http://127.0.0.1:8087/Synthserver/api/v1/mcp
```

Use your server's own port and path. In an agent that takes a JSON list of servers this is usually:

```json
{"mcpServers": {"synth": {"type": "http", "url": "http://127.0.0.1:8087/Synthserver/api/v1/mcp"}}}
```

No key or login is asked for. An agent that only speaks the older "SSE" transport, or only an MCP revision other
than `2025-06-18`, cannot connect. A quick check without an agent:

```sh
curl -s http://127.0.0.1:8087/Synthserver/api/v1/mcp -H 'Content-Type: application/json' \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

`404` means the endpoint is off. `403 forbidden` means the request did not come straight from this machine.

## What the agent can do

| Mode | Tools |
| --- | --- |
| `read-only` | `memory_list`, `memory_read`, `event_list`, `event_read`, `npc_list`, `npc_biography_read`, `knowledge_list`, `knowledge_read`, and the diagnostics `server_log_overview`, `server_log_read`, `server_log_trace` (redacted, as on the Server Logs page) |
| `read-write` | the above, plus `memory_update`, `npc_biography_update`, `knowledge_create`, `knowledge_update` |

There are no delete tools. Write tools say `WRITES.` at the start of their description, and are neither listed nor
callable in `read-only` mode.

## Security

- **Loopback only.** The caller must be `127.0.0.1` or `::1`, send no proxy forwarding header, and name this
  machine in the Host header. The LAN or WSL network address is refused, and a web-server login does not change
  that. Do not put a proxy in front of this route that strips forwarding headers: it would make remote callers look
  local.
- **Same rules as the edit API.** Every data tool becomes an edit API call (`/api/v1/edit`), with its column checks.
  Memory changes go through the Memories page's editor: revision-checked, recorded in the memory edit audit with the
  channel `mcp`, and undoable there. Every write is also logged (`McpAdapter write ...`) without its content.
- **No secrets.** Only four kinds of record are reachable: memories, recorded events, NPCs (biography columns only)
  and world knowledge you added. The server log tools read through the Server Logs page's reader, which redacts
  credentials. API keys, connectors, settings, profiles and the LLM request log cannot be named by
  any tool or argument.
- **No browser access.** A request from a web page of another site is refused, and the body must be JSON.
- **No extensions.** Server extensions never see the agent's calls or the data returned.
- **Treat answers as data.** Memories, events and biographies were written by the game, by language models and by
  players. The server tells the agent so, but the agent's own safeguards still matter.

## Limits

- No token and no MCP authorization flow: anything that runs on this machine as any user can call the endpoint while
  it is on. Switch it off when you do not use it.
- The data tools were checked with a scripted MCP client and PHPUnit on a disposable database only; the server log
  tools were not run. No real agent client has been connected yet.
