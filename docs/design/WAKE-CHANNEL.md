# Wake-up channel (optional)

The server can push a content-free hint that stored speech state changed, so the client's wait for ready speech ends
early instead of running out its poll interval. It is on by default but never required: polling is the fallback, and with
the channel off, absent or broken the client behaves exactly as it did before.

- **Setting.** `[Server] WakeChannel=true` by default (decision D1, 2026-12-08). Set it to `false` in `SYNTH_custom.ini` to
  turn it off. The client then lists the v2 capability `notify.wake` in its init.
- **Negotiation.** The server acknowledges with init status `notify_wake: {"port": N}` only while its notification
  channel runs. No acknowledgement (old server, channel stopped, or an old client that never asked) means no connection
  is ever attempted. Wire text: `protocol/v2/README.md`; schema `protocol/v2/schemas/notify-hint.schema.json`.
- **Connection.** One background thread (`NotifyChannel`) connects a WebSocket to the host of `BaseUrl` on `N` with a
  bounded connect timeout, reads hint frames and signals a shared `WakeSignal`. It sends nothing. It never touches game
  state and never blocks the game thread or a protocol request; it uses its own synchronous WinHTTP session
  (`src/client/winhttp_notify_transport.hpp`). Frames are hints only: an unknown, malformed or oversized frame is ignored,
  and a `wake` before the `welcome` is ignored.
- **What it changes.** The speech readiness poll (`SpeechDelivery::prepare_speech_media`, shared by flat and VR through
  `PluginSession`) waits on the signal instead of sleeping. While the channel is up its interval is 250 ms instead of
  100 ms and a hint ends the wait at once; the moment the channel drops the interval returns to 100 ms. The epoch is read
  before each status request, so a hint that lands during it is never lost. Everything still arrives over HTTP.
- **Reconnect.** Delay starts at 1 s, doubles per failed or welcome-less attempt up to 60 s, and restarts from 1 s only
  after a connection proved itself with a welcome frame. There is always a wait between attempts, so there is no busy
  loop. One on-screen line reports an unavailable channel and one reports a lost one; retries are silent. A connection
  that is lost wakes the poll once on reconnect, so anything missed while it was down is found.
- **Queued speech.** A `message_available` hint names the queued message that just completed; it ends the wait of the line
  that is fetching that message ([QUEUED-SPEECH.md](QUEUED-SPEECH.md)).
- **Not changed.** The protocol, response lines, generation and ownership rules, and every other request path.
- **Remote hosting.** The plugin connects to the host of `BaseUrl` on the acknowledged port with plain `ws://`; frames
  carry nothing sensitive. A remote installation must forward that port as for the HTTP port, or leave the setting off.

## Game RPC (`[Server] GameRpc=true` by default, needs `WakeChannel=true`)

The server may ask the running game a small closed set of questions over the same WebSocket (protocol capability `rpc.game`,
`protocol/v2/README.md`, schema `rpc-frame.schema.json`). It is on by default (D1) and never required: the HTTP context pushes
stay the main data path, and game calls are on-demand reads.

- **Negotiation.** The client lists `rpc.game` beside `notify.wake` while both INI options are on. The init status then
  carries `rpc_game: {"token"}` only while the server's channel runs. No token means the client sends nothing.
- **Binding.** After each welcome the channel thread sends `hello` with the session id and the token, and ignores every request
  until the server's `hello_ack` arrives. A wrong or expired token makes the server close the connection; the usual reconnect
  backoff applies.
- **Methods.** Requests are parsed strictly (closed method list, bounded id, deadline and parameter count; each method's
  parameters are closed, so an unknown key is `invalid_params`). Flat and VR register the same read-only set
  (`src/transport/game_rpc_reads.hpp`): `ping`, `session.info` (client version, runtime variant, runtime version and the sorted
  `methods` list, so the server never calls what this client lacks), `game.state`, `inventory.player`, `world.nearby_items`,
  `quests.active` and `actor.inventory`. Anything else is not parsed as a request. Errors are closed codes, never text.
- **Threading.** Requests are answered on the channel thread, one at a time, between receives. Every game read is queued on the
  game thread through `GameThreadDispatcher` (the same queue actions use) and the channel thread waits for it at most the
  request's `deadline_ms`, less a small margin; a read that did not run in time answers `busy`, a full queue answers `busy` at
  once, and a stale generation or a stopping session answers `failed`. So a wake hint waits at most one deadline.
  `game.state` never waits: the game thread publishes menu mode, the session's own pause and the time of its last frame once
  per frame (`PluginSession::observe_game_frame`), and the channel thread reads that. A menu, SYNTH's own menu pause or a game
  thread that has not run a frame for 2 seconds is `paused`.
- **Sizes.** Each result is cut to fit one 16 KiB frame and then carries `truncated: true`; a cut complete observation is
  reported `partial`. Flat inventories hold up to 512 items before that cut; VR keeps its 32-item limit. Nearby items come from
  the dialogue capture (at most 32), quests from the same capture (at most 16).
- **Flat and VR captures.** `inventory.player` uses the flat isolated player-inventory capture, and the ordinary capture on VR.
  `world.nearby_items` and `quests.active` use the dialogue capture. `actor.inventory` enriches the dialogue capture for one loaded
  actor; an actor that is not loaded, or whose plugin or playthrough differs, is `failed`. Flat does not read inventories while
  a game menu is open: the result is then `inventory_observation: unavailable`, never an empty list.

Tests: `tests/transport` (hello after welcome, no answer before `hello_ack`, strict parsing, fail-closed methods, no sends without
a binding, each game read's shape and parameters, frame truncation, the VR 32-item limit, the dispatcher deadline, `game.state`
without the game thread, and wake hints after a slow read), `tests/protocol_native` (the `rpc_game` status) and `tests/config`.
Not run in game.

Tests: `tests/transport` (hint parsing, signal, absent channel, backoff, drop and reconnect, stop), `tests/protocol_native`
(status acknowledgement) and `tests/config`. Not run in game: the WinHTTP transport was exercised against the server's
channel on loopback only.
