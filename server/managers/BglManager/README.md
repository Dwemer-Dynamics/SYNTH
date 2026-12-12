# BglManager: Background Life

Background Life (BGL) lets chosen NPCs live their own day while the player is elsewhere (CHIM 4 parity: chevo's
`managers/BglManager`, phases 1 and 2). P28 is the roster, enrolment and position tracking; P29 the inner life
(thoughts, diary entries and letters). Letter delivery and encounters (P30), drive mode and economy (P31) and the map
page (P32) build on it. Client side: the
SYNTH repository's `client/docs/design/BACKGROUND-LIFE.md`.

Code:

- `BglRoster.php`: settings, automatic enrolment rules, the player's own enrolment and removal, and the roster as the page
  shows it (`overview()`).
- `BglTracker.php`: one bounded `actors.positions` read of due roster NPCs and the checks on its answer.
- `workers/BglTrack/BglTrackWorker.php` (`bgl-track`, lane `general`): runs both, no LLM.
- `BglInnerLife.php` and `workers/BglLife/BglLifeWorker.php` (`bgl-life`, lane `general`): the inner life, one model call
  per NPC run. `BglLifePrompt.php`: `<background_life>` in the NPC's dialogue prompt.
- `api/v1/editing/bgl-roster.php` (`edit/bgl/{pt}`) and the page `ui/templates/roleplay-bgl.twig` with
  `ui/assets/bgl-roster.js` (Playthrough › World & Quests › Background Life).
- `core/entities/system/BglEnrollment.php`, `BglPosition.php`, `BglLife.php` and their DAOs in `core/dbmanager/dao`.
- Migrations `Version20261214100000`: `core_bgl_enrollment`, `core_bgl_position`; `Version20261215100000`:
  `core_bgl_run`, `core_bgl_entry`.

## Settings

All global, in `conf/conf_schema.json` (Settings › World rules › Background Life). Only the inner life calls a model.

| Key | Default | Meaning |
| --- | --- | --- |
| `BGL_ENABLED` | off | Background Life runs: automatic enrolment and position reads. Off keeps the roster; the page still edits it. |
| `BGL_AUTO_ENROLL` | off | Automatic enrolment (needs `BGL_ENABLED`). |
| `BGL_AUTO_ENROLL_MIN_LINES` | 10 (3 to 200) | Delivered replies to the player that make an NPC "met". |
| `BGL_ROSTER_MAX` | 20 (1 to 50) | Most enrolled NPCs per playthrough, automatic and by hand. |
| `BGL_TRACK_MINUTES` | 5 (1 to 60) | Real minutes between two position reads of one NPC. |
| `BGL_LIFE_ENABLED` | off | The inner life (needs `BGL_ENABLED`). |
| `BGL_LIFE_LETTERS` | off | Companions may write the player letters. |
| `BGL_LIFE_PERIOD_HOURS` | 8 (2 to 72) | Game hours between two runs of one NPC. |
| `BGL_LIFE_NPCS_PER_RUN` | 2 (1 to 10) | Most NPCs one `bgl-life` run thinks for. |
| `BGL_LIFE_CALLS_PER_HOUR` | 12 (1 to 120) | Most runs (model calls) in one real hour, all playthroughs together. |
| `BGL_LIFE_CONNECTOR` | none | The connector; none uses the Dynamic Profile connector (`CORE_CONNECTOR_PROFILES`). A JSON driver (as the first-biography writer) is needed. |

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

## Inner life

`bgl-life` runs while `BGL_ENABLED` and `BGL_LIFE_ENABLED` are on, a connector is set and the hour's budget is not used
up. It serves only games bound to the RPC channel that are not paused (`game.state`), and in them only enrolled NPCs
whose newest position is not `loaded` (near the player) and not `dead`. An NPC never read can run (its place is then
unknown, or its running routine's place).

**When.** One run per NPC and slot: the slot is the game time of the session's newest context divided by
`BGL_LIFE_PERIOD_HOURS` game hours. Game time must pass for a new slot, so a paused or idle game costs nothing. NPCs
whose last run is oldest go first. One worker run serves at most `BGL_LIFE_NPCS_PER_RUN` NPCs, and no call is made once
`BGL_LIFE_CALLS_PER_HOUR` runs (failed ones included) started in the last real hour (`core_bgl_run.created_at`).

**What.** One model call per run (`BglInnerLife::run()`, no transaction open meanwhile). The prompt has the NPC's profile
(`core_npc`: who they are, background, personality, occupation, goals; 600 characters each), its relation to the player
(roster `reason`), the Fallout date and time, where it is (its running P17 routine place, else its newest position's
location or cell), its open P17 tasks, the people and news it learned (P25 `GameplayKnowledge::section`, no
player line) and its own last thoughts and diary entry. The answer is JSON:

| Field | When | Stored as |
| --- | --- | --- |
| `thought` | always (required) | `thought`, at most 1200 characters |
| `diary` | the NPC's first run of a game day (no visible diary entry that day) | `diary`, at most 3000 characters |
| `letter` `{title, body}` | optional; offered only on that first run, to a `companion`, with `BGL_LIFE_LETTERS` on and no letter in the last 3 game days | `letter` to the player, title at most 120, body at most 4000 characters |

Longer texts are cut; fields that were not offered are ignored. An answer without a thought is an `invalid` run, no
answer a `failed` one (fixed error code only). Either holds the NPC back 10 minutes, and 3 in an hour for the rest of
that hour, and stops the worker run so the supervisor backs off.

**Where it is stored.** `core_bgl_run` (one row per call: slot, game time, status, error code) and `core_bgl_entry` (one
row per thought, diary entry or letter, with the NPC's place name and game time). Both record the load they were written
in: the session, its active generation and its newest context sequence then (a foreign key to `core_runtime_context`).
The run and its entries are written in one transaction under a per-NPC lock, and only when no `done` run of that slot is
visible from that load.

**Save rollback.** Readers see only what the loaded save's ancestry wrote (`BglLifeDao`): the chain of `loaded_context`
anchors from the reader's context, as saved history is read (`NativeHistorySql`), in the same runtime lane. An entry of an
abandoned branch stays hidden even after the game time passes it again, and its slot runs again. P50's Keep or Delete
acts on history events only; inner-life rows are not offered or deleted there, they stay hidden.

**How it surfaces.**

- Dialogue: `<background_life>` (`BglLifePrompt`, legacy v2 `TurnPromptBuilder`) for the responding, placed NPC while
  `BGL_ENABLED` is on: its newest 3 thoughts and diary entry of the last 3 game days and its letter of the last 7, as the
  request's load sees them, at most 2400 bytes. It says the player does not know them and has not read the letter.
- Memory: `memory-sources` copies each diary entry once into `core_memory` as a diary row of the NPC (`topic`
  'Background Life', `tags` `Bgl-diary,<id>`), so it is in the Roleplay diary book and the legacy Memories page like a
  native diary's copy. Like those copies it is not hidden by a load; native recall does not read it. Thoughts and letters
  are not copied.
- The Background Life page lists each enrolled NPC's 5 newest entries ("Inner life").

Not ported from chevo's bgl-life: Run now and inception, standing orders, actions, the companion's recent-history
prompt, the `daily` schedule mode and per-NPC letter switches.

## For P29–P32

- The roster: `BglEnrollment::roster()` / `BglRoster::overview()`; enrolled NPCs only with `$withRemoved = false`.
- Positions: `core_bgl_position`, newest by `id`; `BglTracker::read()` is the one game read to reuse (a refresh button can
  call it for one NPC).
- Letters (P30): `core_bgl_entry` rows of `kind` 'letter', `recipient` 'player', newest by `gamets`; read them with
  `BglLife::entries()` and a load, so only the loaded save's letters count. They have no delivery state: P30 adds its own
  table keyed by the entry `id` (as chevo's courier receipt) and changes the `<background_life>` wording once one is
  delivered.
- No package, AI procedure or arrival detection yet; no map projection (`core_location` `map_x`/`map_y` can resolve the
  sample's location later); no per-NPC schedule, control or relation modes; no game-facing `bgl/*` route.

## Not proven

- Nothing here has run against a live database or in game, and no model answer of `bgl-life` has been seen.
- The engine reads behind `actors.positions` are the flat lane's existing reads; that an unloaded persistent NPC's cell and
  coordinates follow its off-screen movement is untested.
