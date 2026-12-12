# Background Life (game side)

Background Life lets chosen NPCs live their own day while the player is elsewhere (CHIM 4 parity: CHIM_4's
`docs/design/background-life.md`, phase 1). The server keeps the roster and decides who is on it
(`server/managers/BglManager/README.md`). The game only answers where those NPCs are. This first slice (P28) has no
package watcher, no co-save roster and no in-game page.

## Game call `actors.positions` (flat only)

The server's `bgl-track` worker asks for at most 20 roster NPCs at a time over the game RPC channel
(`protocol/v2/README.md`, "Game RPC").

- **Params:** `{"playthrough_id", "actors": [{"form_id", "origin_plugin"}, ...], "request_id"?}`, 1 to 20 actors. An
  unknown key, a malformed form id or plugin, or too many actors answers `invalid_params`.
- **Answer:** `{"playthrough_id", "request_id"?, "positions": [...], "missing": [index, ...], "truncated"}`. `missing` lists
  the request indexes of actors this game does not have: no form, not an actor, deleted, defined by another plugin, or with
  coordinates out of bounds. A `playthrough_id` that is not the running playthrough is `failed`.
- **A position:** `form_id`, `origin_plugin`, `loaded` (3D in the world and enabled), `interior`, `dead`, `x`, `y`, `z`,
  and the `cell_*`, `worldspace_*` (exteriors only) and `location_*` form id, plugin and name when the game names them.

## Code

- `src/features/bgl/BglPositions.{h,cpp}`: the plain data and bounds (engine-free).
- `src/fallout/flat/FlatActorPositions.{h,cpp}`: the flat reader, on the game thread. It uses only reads the flat lane
  already relies on for the player's world state (`GetFormByID`, the parent cell and its worldspace, `GetCurrentLocation`,
  the reference position, `Get3D`, `IsDead`) and reads no offset of its own. An unloaded persistent NPC keeps the cell and
  coordinates the engine last gave it.
- `src/fallout/fallout_runtime.hpp` (`read_actor_positions`): every other adapter answers nothing.
- `src/net/game_rpc_reads.hpp` (`actors.positions`, `dispatched_positions_reader`): the read is queued on the game thread
  through the dispatcher and waited for at most the request's deadline, like the other game reads.
- `src/client/plugin_session.hpp`: registers the method on the flat lane only.

## VR

VR never registers or lists `actors.positions`. The reads involved have not been checked against the VR address library,
and a missing address crashes the game, so the method stays off there until that is confirmed.

## Not proven

Built only. Nothing has run in game: that the method answers in time for 20 NPCs, and that an unloaded NPC's cell and
coordinates follow its off-screen movement, are untested.
