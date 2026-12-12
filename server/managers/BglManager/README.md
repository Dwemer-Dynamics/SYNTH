# BglManager: Background Life

Background Life (BGL) lets chosen NPCs live their own day while the player is elsewhere (CHIM 4 parity: chevo's
`managers/BglManager`, phase 1). This is the first slice, P28: the roster, enrolment and position tracking. Inner life
(P29), letters and encounters (P30), drive mode and economy (P31) and the map page (P32) build on it. Client side: the
SYNTH repository's `client/docs/design/BACKGROUND-LIFE.md`.

Code:

- `BglRoster.php`: settings, automatic enrolment rules, the player's own enrolment and removal, and the roster as the page
  shows it (`overview()`).
- `BglTracker.php`: one bounded `actors.positions` read of due roster NPCs and the checks on its answer.
- `workers/BglTrack/BglTrackWorker.php` (`bgl-track`, lane `general`): runs both, no LLM.
- `api/v1/editing/bgl-roster.php` (`edit/bgl/{pt}`) and the page `ui/templates/roleplay-bgl.twig` with
  `ui/assets/bgl-roster.js` (Playthrough › World & Quests › Background Life).
- `core/entities/system/BglEnrollment.php`, `BglPosition.php` and their DAOs in `core/dbmanager/dao`.
- Migration `Version20261214100000`: `core_bgl_enrollment`, `core_bgl_position`.

## Settings

All global, in `conf/conf_schema.json` (Settings › World rules › Background Life). Nothing calls a model.

| Key | Default | Meaning |
| --- | --- | --- |
| `BGL_ENABLED` | off | Background Life runs: automatic enrolment and position reads. Off keeps the roster; the page still edits it. |
| `BGL_AUTO_ENROLL` | off | Automatic enrolment (needs `BGL_ENABLED`). |
| `BGL_AUTO_ENROLL_MIN_LINES` | 10 (3 to 200) | Delivered replies to the player that make an NPC "met". |
| `BGL_ROSTER_MAX` | 20 (1 to 50) | Most enrolled NPCs per playthrough, automatic and by hand. |
| `BGL_TRACK_MINUTES` | 5 (1 to 60) | Real minutes between two position reads of one NPC. |

## Roster

One row per NPC and playthrough in `core_bgl_enrollment`, keyed like the NPC task tables: the runtime form id (`0x` and
eight uppercase hex digits) and plugin of a placed NPC, with its display name. The player and runtime-created (`0xFF`)
actors are never enrolled. `state` is `enrolled` or `removed`; `reason` is `companion`, `met` or `manual`.

Automatic enrolment runs once per connected playthrough in each `bgl-track` run, while `BGL_AUTO_ENROLL` is on and the
roster has room. It adds at most 5 NPCs a pass, in this order:

1. **Companions**: NPCs the game marked as the player's teammates (`actor_states[].teammate`, alive) in the session's 10
   newest accepted contexts.
2. **NPCs the player met**: NPCs that were the addressed NPC of at least `BGL_AUTO_ENROLL_MIN_LINES` delivered replies
   (history `chat` rows, as the first-biography worker counts them) in the playthrough, most replies first.

An NPC with any row, `removed` included, is never added automatically, so a removal by the player sticks. The page's
**Add to roster** (any placed, named NPC of the playthrough) and **Add again** bring an NPC back by hand. The cap is
checked under a per-playthrough lock in the same transaction as the write.

## Positions

`bgl-track` asks every game bound to the RPC channel that lists `actors.positions` (a flat client; VR never lists it) and is
not paused (`game.state`). An enrolled NPC is due when it has no sample or its newest one is older than
`BGL_TRACK_MINUTES`; one call names at most 20 due NPCs, oldest read first, with a 2-second deadline. The answer must echo
the playthrough and request id, and every sample must be an NPC that was asked for with every field in its bounds
(protocol v2 `rpc-frame` `$defs/position_sample`); otherwise nothing of it is stored and the run stops (the supervisor
backs off). Each sample is stored in `core_bgl_position` with the game time of the session's newest context; only the
newest 48 per NPC are kept. An NPC the game lists as `missing` waits 10 minutes before it is asked again, doubling to at
most a day; a later sample clears the wait.

A sample is raw: `loaded` (near the player), `interior`, `dead`, the coordinates, and the cell, worldspace (exteriors only)
and location the game names. An unloaded persistent NPC keeps the cell and coordinates the game last gave it.

### Where the NPC is now

`BglRoster::overview()` gives each NPC a `where`:

| `where` | When | Place |
| --- | --- | --- |
| `seen` | the newest sample is `loaded` | that sample |
| `routine` | otherwise, a daily routine entry of `NpcTaskManager` with a place runs at the game's current minute | the routine's place (sleep or work) |
| `last_seen` | otherwise, a sample exists | the newest sample |
| `unknown` | never read | none |

The game's current minute comes from the playthrough's newest context (10,000,000 game time per game day, as
`NpcTaskManager` counts it).

## For P29–P32

- The roster: `BglEnrollment::roster()` / `BglRoster::overview()`; enrolled NPCs only with `$withRemoved = false`.
- Positions: `core_bgl_position`, newest by `id`; `BglTracker::read()` is the one game read to reuse (a refresh button can
  call it for one NPC).
- No package, AI procedure or arrival detection yet; no map projection (`core_location` `map_x`/`map_y` can resolve the
  sample's location later); no per-NPC schedule, control or relation modes; no game-facing `bgl/*` route.

## Not proven

- Nothing here has run against a live database or in game.
- The engine reads behind `actors.positions` are the flat lane's existing reads; that an unloaded persistent NPC's cell and
  coordinates follow its off-screen movement is untested.
