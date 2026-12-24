# GameRpc

Bounded calls from the server to the running game (chevo: `GameRpcClient` over the notify-server). Wire text:
`protocol/v2/README.md` ("Game RPC over the wake-up channel"), schema `protocol/v2/schemas/rpc-frame.schema.json`.

## Contract

- `GameRpcClient::call($method, $params, $timeoutMs)` returns the game's result array or throws `GameNotConnectedException`,
  `GameTimeoutException`, `GameCallFailedException` (`errorCode`) or `GameRpcException`.
- `GameRpcMethods`: the closed method list (`ping`, `session.info`, `inventory.player`, `world.nearby_items`, `game.state`,
  `quests.active`, `actor.inventory`, `actor.perception`, `actors.positions`, `bgl.letter.deliver`, `actors.positions.snapshot`,
  `npc.travel`, `npc.say`, `gesture.check`, `character.spawn`, `npc.order`, `automation.state`, `bgl.travel`,
  `narrator.cue`, `bgl.letter.collect`, `bgl.encounter.observe`, `bgl.encounter.apply`, `bgl.encounter.loot`), parameter bounds and the closed error codes. Unknown parameter keys are refused. A method on
  the list is only a request the game may answer; the client answers `method_unavailable` for a feature it does not have.
- `AdvertisedMethods`: the methods the connected game lists in `session.info` `methods`. Every server caller checks it first; a
  client that does not list methods is treated as answering `ping` and `session.info` only.
- `GameRpc::forSession($sessionId)`: the default client. It is `NotifyGameRpcClient` only while that session's game is connected on
  the channel, otherwise `UnwiredGameRpcClient` (every call throws `GameNotConnectedException`).

## How a call travels

1. The client lists `notify.wake` and `rpc.game` in a v2 `init` (INI `WakeChannel` and `GameRpc`, on by default). The init status carries
   `rpc_game: {"token"}` only when the notification channel runs: `RpcLoopback::mintSessionToken()` makes a random 256-bit token and
   registers it with the channel over the loopback listener (`POST /rpc/session`).
2. The client's wake-up WebSocket sends `hello` with its session id and the token. `RpcBridge` binds the connection to the session
   (one per session, the newest wins). A wrong token closes the connection; a client that never sends `hello` stays a plain
   wake-up listener.
3. `NotifyGameRpcClient::call()` posts `/rpc/call` to the loopback listener. `RpcBridge` sends a `request` frame and keeps the
   caller's socket open until the game's `response`, the deadline (`timeout`), or the connection ends (`not_connected`).

## Bounds

At most 8 calls wait at once (`busy` beyond that), 16 registered sessions, tokens expire after 24 hours, frames are at most 16 KiB,
timeouts are 100 to 10000 ms, parameters are checked against the method before anything is sent, and a response is accepted only
for a request this bridge sent on that same connection. A malformed response closes the connection.

## Server callers

- `GameStateGuard`: asks every bound session's `game.state` (500 ms). Background workers that should not spend requests while the
  player is in a menu or the game is paused call `shouldWait()`; a timeout counts as paused. With no channel, no bound game or a
  game that does not list `game.state` it does not hold workers back. `RelationshipWorker` is the first user.
- `DialogueNearbyItems`: during a dialogue request with no stored nearby-items context, asks `world.nearby_items` (limit 12) with a
  timeout bound to the request's remaining budget (at most 800 ms). Any failure is null, and the prompt goes on without it.
- `ActiveQuests` and `GET /api/v1/quests/active` (loopback only): a local read of `quests.active` that sends a `request_id` and
  refuses a result whose session, request id or playthrough does not echo the request.
- `ContextManager\NpcPerception`: when an NPC is asked for a reply, asks `actor.perception` for that NPC with a timeout bound to
  the same request budget (at most 600 ms). The client handles game reads serially. After nearby items, an admitted v2
  NPC turn sends the scan before memory recall and collects it at prompt assembly. Owned rechat waits for history
  verification first. The two-second request deadline also caps connection, method discovery and reply waits.
  See `managers/ContextManager/README.md`.
- `BglManager\BglTracker` (worker `bgl-track`): asks `actors.positions` (2000 ms) for at most 20 Background Life roster NPCs
  of a connected, running game, and refuses the whole answer when one sample breaks the contract. See
  `managers/BglManager/README.md`.
- `BglManager\BglLetters` (worker `bgl-letters`): hands a roster NPC's letter to the player with `bgl.letter.deliver`
  (1500 ms) and asks its state back; refuses an answer that does not echo the playthrough and letter. See
  `managers/BglManager/README.md`, "Letters".
  It also asks for the courier's caps with `bgl.letter.collect` (1500 ms) while `BGL_COURIER_FEE` is set. Flat only.
- `BglManager\BglEncounterBroker` (worker `bgl-life`): observes opted-in nearby NPCs (`bgl.encounter.observe`), applies reserved combat outcomes (`bgl.encounter.apply`), and transfers plain loot stacks (`bgl.encounter.loot`) with deterministic UUIDv5 operation IDs, live per-NPC consent re-checks (`allowed: bool`), and 6-hour Fallout 4 clock bounds (`2,500,000` gamets). Flat only (`method_unavailable` on VR).
- `BglManager\BglTravel` (worker `bgl-life`): moves an automatically added roster NPC to a discovered place after a done trip with
  `bgl.travel` (6000 ms), for the run's exact load only, never retried; off unless `BGL_AUTO_DRIVE`. See
  `managers/BglManager/README.md`, "Moving in the game". Flat only.
- `ContextManager\NpcTravel` (edit API `POST /edit/npc/{id}/travel` and `/say`, the NPC editor's In game section): Visit,
  Bring here and Send back with `npc.travel` (6000 ms) and Say a line with `npc.say` (2000 ms) for the loaded session only, when
  the channel holds exactly that session and `GameStateGuard` does not see it paused. The answer must echo the playthrough,
  session, request id and NPC; nothing is retried, and an unanswered call is reported as an unknown outcome. Flat only.
- `GestureCheck` (the Animations page's Batch Upload, `DialogueManager\GesturePack`): asks `gesture.check` (4000 ms, at most
  32 records per call) whether an NPC can play each IDLE of one plugin. The first bound session whose game offers it
  answers, and the reply must echo the session, request and plugin and list every record in order. Flat only.
- `RpcLoopback::boundSessions()` (`POST /rpc/sessions`) lists bound sessions for callers, such as workers, that have no session id.

## Not done
- The token and the channel are plain `ws://` and `http://`: the token proves the connection belongs to the session that was given
  it, it is not a secret against someone who can read the session's HTTP traffic. A remote installation should keep the channel
  port on its private network.
- In-game behaviour is untested.
