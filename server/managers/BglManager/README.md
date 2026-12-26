# BglManager: Background Life

Background Life (BGL) lets chosen NPCs live their own day while the player is elsewhere (CHIM 4 parity: chevo's
`managers/BglManager`, phases 1 and 2). P28 is the roster, enrolment and position tracking; P29 the inner life
(thoughts, diary entries and letters), P30 the courier, the player's own letters, encounters and conversations between
NPCs, P31 drive mode, the caps economy and merchants, P32 the map page. Client side: the
SYNTH repository's `client/docs/design/BACKGROUND-LIFE.md`.

## Flat game menu

The direct local route `POST /api/v1/bgl/page` accepts a `bgl.page.v1` read tied to the
completed context for the active flat session. It requires the menu, profile scene and
Background Life grants. A roster read returns up to 200 enrolled actors. If the roster
exceeds that limit, the read fails instead of returning a partial list.

Send `X-SYNTH-BGL-Roster: enrollment-v1` to include `membership` and `enrollmentReason` on roster rows.
Reasons are `manual`, `companion`, `met` or null. Other header values preserve the original response.
Enrollment alone says nothing about location or recent activity.

With that exact enrollment header, also send `X-SYNTH-BGL-Observation: snapshot-v1` to
include `snapshot` on every roster row. The observation header alone has no effect.
Older servers may return just the three identity fields or the five enrollment fields.
All rows in one roster must have the same shape. History ignores both preferences.

A null `snapshot` means the latest acknowledged context has no attributable sample.
Otherwise its only field is `inCombat`, a boolean at capture time or null if unknown.
The sample may be old. It cannot establish current availability, last seen or last run.

With both headers, also send `X-SYNTH-BGL-Columns: roster-v2` for CHIM 4's roster columns on every row: `routine`
(schedule and control words), `state` (`travel`, `stay` or `own`), `doing` (what Background Life or the running routine
has the NPC do, or empty), `place` and `seen` (`date`, `near`) of the newest position, `lastRun` (`status` `done` or
`failed`, `manual`, `date`) and `runPending`. A columns answer may reach 256 KiB.

`POST /api/v1/bgl/action` (`bgl.action.v1`) is the roster's only write. It carries the same receipt fields plus
`opening`, `request_id`, `action` and either `actor` (a handle from this opening's roster, for `run` and `remove`) or
`form_id` and `origin_plugin` (the menu's NPC, for `enrol`). The receipt must still be the active session's latest
context. The answer echoes the request with one `outcome`: `queued`, `already_pending`, `not_on_roster`,
`life_disabled` or `no_game_time` for a run; `removed` or `not_on_roster` for a removal; `enrolled`,
`already_enrolled`, `full` or `unknown_npc` for an enrolment.

`POST /api/v1/bgl/map` (`bgl.map.v1`) is the in-game Map tab's read. It carries the same receipt fields plus `opening`
and `request_id`, and answers inside the same pinned read as the roster with `BglMap::view` cut to what the tab draws:
`maps` (`id`, `name`, bounds `x0`, `y0`, `x1`, `y1`), `places` (`id`, `map`, `name`, `x`, `y`, `kind`, `found`, `parent`,
`own`) and `npcs` (`form`, `map`, `x`, `y`, `exact`, `place`, `placeId`, `dead`) for enrolled NPCs with a map point.
Coordinates are whole game units. `kind` is the place's most telling catalog tag (`city`, `vault`, `workshop`,
`settlement`, `military`, `raider`, `inn`, `shop`, `dungeon`) or `place`; `own` is false when the point is its parent's.
The answer stays under 256 KiB: places whose point is inherited are dropped first when the catalog is larger.

History uses the actor handle from this opening and pages through the newest 100 eligible
records, ten at a time. A changed history revision requires a fresh read. This route does
not grant dashboard access or change enrollment, rules or activity.

## History

The dashboard keeps the applied NPC filter when opening Roster or Map from History. Roster focuses
the matching enrolled NPC and shows form IDs beside names. Map follows the selected NPC unless the
link specifies a valid map. Use Locate to switch to the recorded map when a position is available.

Open History from the map or roster. Roster links open a separate tab so an unsent letter stays in place.
The management read at `GET /api/v1/edit/bgl/{pt}/history` accepts an optional `npc` form ID.
Only enrolled NPCs in the chosen playthrough and records visible from its load are eligible.
A meeting appears once and either participant can find it. The newest 100 entries are selected after
the NPC filter. Type and text narrow that window in the browser. Letters, thoughts and diary prose
use the roster's 600-character preview. Only Background Life sources are included.

Code:

- `BglRoster.php`: settings, automatic enrolment rules, the player's own enrolment and removal, and the roster as the page
  shows it (`overview()`).
- `BglTracker.php`: one bounded `actors.positions` read of due roster NPCs and the checks on its answer.
- `workers/BglTrack/BglTrackWorker.php` (`bgl-track`, lane `general`): runs both, no LLM.
- `BglInnerLife.php` and `workers/BglLife/BglLifeWorker.php` (`bgl-life`, lane `general`): the inner life, one model call
  per NPC run. `BglLifePrompt.php`: `<background_life>` in the NPC's dialogue prompt.
- `BglLetters.php` and `workers/BglLetters/BglLettersWorker.php` (`bgl-letters`, lane `general`): the courier and the
  player's letters, no LLM.
- `BglEncounters.php` (run by `bgl-track` after a read, no LLM) and `BglConversation.php` (run by `bgl-life`, one model
  call per conversation).
- `BglDrive.php` (drive mode: the action a driven NPC's run may answer, its checks, trips and visits) and `BglEconomy.php`
  (jobs, goods, merchants, purses and deals), both run inside `bgl-life`'s inner-life run, no extra model call.
- `api/v1/editing/bgl-roster.php` (`edit/bgl/{pt}`) and the page `ui/templates/roleplay-bgl.twig` with
  `ui/assets/bgl-roster.js` (Playthrough › World & Quests › Background Life).
- `BglMap.php`, `resources/bgl-maps/*.json` and the page `ui/templates/roleplay-bgl-map.twig` with `ui/assets/bgl-map.js`
  and `bgl-map.css` (Playthrough › World & Quests › Background Life Map, P32).
- `BglRoutes.php`, `api/v1/bgl/nav-graph.php`, and `bin/bgl-nav-graph.php`: the navigation graph uploaded by the flat game
  client or read offline from the plugin files (`managers/Fallout4/NavmeshReader.php`) and stored for travel estimates.
- `core/entities/system/BglEnrollment.php`, `BglPosition.php`, `BglLife.php`, `BglEncounter.php`, `BglActivity.php`,
  `BglNavGraph.php` and their
  DAOs in `core/dbmanager/dao`.
- Migrations `Version20261214100000`: `core_bgl_enrollment`, `core_bgl_position`; `Version20261215100000`:
  `core_bgl_run`, `core_bgl_entry`; `Version20261216100000`: `core_bgl_letter_delivery`, `core_bgl_player_letter`; `Version20261217100000`:
  `core_bgl_encounter`; `Version20261218100000`: `core_bgl_npc_rule`, `core_bgl_activity`; `Version20261225100000`:
  `core_bgl_nav_graph`; `Version20270122100000`: `core_bgl_run.schedule`; `Version20270301100000`: the `plan` action.

## Settings

All global, in `conf/conf_schema.json` (Settings › World rules › Background Life). Only the inner life calls a model.

| Key | Default | Meaning |
| --- | --- | --- |
| `BGL_ENABLED` | off | Background Life runs: automatic enrolment and position reads. Off keeps the roster; the page still edits it. |
| `BGL_AUTO_ENROLL` | off | Automatic enrolment (needs `BGL_ENABLED`). |
| `BGL_AUTO_ENROLL_MIN_LINES` | 10 (3 to 200) | Delivered replies to the player that make an NPC "met". |
| `BGL_AUTO_DRIVE` | off | "Let SYNTH move added NPCs" (CHIM 4's `bgl.auto_drive.enabled`, needs `BGL_DRIVE`): drives the NPCs automatic enrolment added and moves them in the game (see Drive mode, "Moving in the game"). |
| `BGL_AUTO_DRIVE_MIN_LINES` | 15 (3 to 200) | Delivered replies before SYNTH may move an NPC (CHIM 4's `bgl.auto_drive.min_events`); never fewer than `BGL_AUTO_ENROLL_MIN_LINES`. |
| `BGL_ROSTER_MAX` | 20 (1 to 50) | Most enrolled NPCs per playthrough, automatic and by hand. |
| `BGL_TRACK_MINUTES` | 5 (1 to 60) | Real minutes between two position reads of one NPC. |
| `BGL_LIFE_ENABLED` | off | The inner life (needs `BGL_ENABLED`). |
| `BGL_LIFE_LETTERS` | off | Companions may write the player letters, the courier brings them, and NPCs answer the player's letters. |
| `BGL_LIFE_PERIOD_HOURS` | 8 (2 to 72) | Game hours between two runs of one NPC. |
| `BGL_LIFE_NPCS_PER_RUN` | 2 (1 to 10) | Most NPCs one `bgl-life` run thinks for. |
| `BGL_LIFE_CALLS_PER_HOUR` | 12 (1 to 120) | Most runs (model calls) in one real hour, all playthroughs together. |
| `BGL_LIFE_CONNECTOR` | none | The connector; none uses the Large Tasks Model (`CORE_CONNECTOR_LARGE`), else the Dynamic Profile connector (`CORE_CONNECTOR_PROFILES`), and `0` turns Background Life AI off. A JSON driver (as the first-biography writer) is needed. |
| `BGL_LETTER_TRAVEL_HOURS` | 6 (0 to 72) | Game hours a letter travels, either way. |
| `BGL_COURIER_FEE` | 0 (0 to 10000) | Caps the courier takes for each letter the player sends; 0 is free. Flat only. |
| `BGL_COURIER_WAIT_SECONDS` | 180 (30 to 3600) | Seconds the courier waits for the fee before the letter goes free. |
| `BGL_LETTERS_PER_DAY` | 0 (0 to 100) | Most letters the player may send in one game day, all NPCs together. 0 is no limit. |
| `BGL_LETTER_ROUTES` | off | A player's letter takes the routed walk to the NPC when that is longer (see Letters). |
| `BGL_ENCOUNTERS` | off | Meetings of roster NPCs with each other and the player are recorded after each position read (needs `BGL_ENABLED`). |
| `BGL_CONVERSATIONS` | off | Two roster NPCs that met hold a short conversation (needs `BGL_ENCOUNTERS` and `BGL_LIFE_ENABLED`). |
| `BGL_CONVERSATIONS_PER_DAY` | 2 (1 to 10) | Most conversations asked for per playthrough and game day. |
| `BGL_DRIVE` | off | A roster NPC with a drive also answers one action in each inner-life run (needs `BGL_LIFE_ENABLED`). No extra call. |
| `BGL_NPC_SCHEDULE` | `standard` | NPC Defaults › Schedule (CHIM 4's `bgl.schedule`): `standard` or `daily` (see Inner life). |
| `BGL_NPC_CONTROL` | `observe` | NPC Defaults › Control (CHIM 4's `bgl.control`): `drive` drives every roster NPC without its own rules (see Drive mode). |
| `BGL_NPC_RELATION` | `detached` | NPC Defaults › Relation to you (CHIM 4's `bgl.relation`): `companion` treats every roster NPC as a companion. |
| `BGL_NPC_JOB` | `none` | NPC Defaults › Job: the job of every roster NPC without its own rules (see Drive mode). |
| `BGL_NPC_JOB_ITEM` | `default` | NPC Defaults › Job item (CHIM 4's `bgl.job_item`): what a farmer's or scavenger's shift brings back; `caps` earns caps. |
| `BGL_NPC_HOME` | empty | NPC Defaults › Home place (CHIM 4's `bgl.home`): where a driven NPC without its own sleeping place calls home. |
| `BGL_MAX_AWAKE_HOURS` | 0 (0 to 72) | NPC Defaults › Longest time awake: after that a driven NPC only rests or goes home. 0 is no limit. |
| `NPC_ROUTINES_BACKGROUND` | off | NPC Plans › Plans in Background Life: a driven NPC may change its own sleep and work hours in a run. |
| `BGL_ECONOMY` | off | NPC Defaults › Economy (CHIM 4's `bgl.economy`, Off or Simulate): driven NPCs work shifts, sell and buy off screen with caps (needs `BGL_DRIVE`). Never changes the game. |

**NPC Defaults.** CHIM 4's Background Life NPC Defaults card (Settings › World & Lore › Background Life). The five defaults
match CHIM 4's, so a fresh install behaves as before. SYNTH has no per-NPC schedule or relation setting, so Schedule
applies to every roster NPC, and Relation to every NPC the game has not marked as the player's teammate (roster reason
`companion`, always a companion). Control applies to every NPC without a row in `core_bgl_npc_rule`; a row set on the page
wins, even one with drive `none`. Economy is the existing global switch shown as CHIM's segments; CHIM 4's `real` mode is
not ported.
| `BGL_CAPS_MAX` | 2000 (100 to 20000) | Most caps one NPC's off-screen purse holds. |
| `BGL_SALE_PRICE` | 0.5 (0 to 1) | Share of the goods' worth an NPC gets when it sells. |
| `BGL_PURCHASE_PRICE` | 1 (1 to 5) | Times the goods' worth an NPC pays a merchant. |
| `BGL_TRADES_PER_DAY` | 3 (1 to 10) | Most work shifts, sales and purchases of one NPC per game day. |
| `BGL_TRADE_MAX_CAPS` | 300 (10 to 2000) | Most caps one sale or purchase moves. |
| `BGL_TRADE_BUDGET_CAPS` | 900 (100 to 20000) | Most caps of sales and purchases one purse takes part in over the last 24 game hours, rolling (three of the largest deals). Shifts do not count. |
| `BGL_SUSPEND_NET_CAPS` | 600 (50 to 20000) | Most net caps one purse gains or loses over the last 24 game hours, rolling, from shifts and deals. Passing it suspends that purse's trading for 24 game hours. |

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

### Position snapshots (inactive)

The worker and map still use ordinary positions. No worker calls the snapshot readers. Legacy samples lack a
verified enrollment and context receipt. Never copy them into `core_bgl_position_snapshot` or use them as fallback.

Only a new enrollment or a return from removed can bind the selected actor ID. At `READ COMMITTED`, one Fallout
identity must own the form across all plugins in this playthrough, with the exact form, plugin spelling and selected ID.
Busy, ambiguous or stale ownership can leave an ordinary member unbound. Existing members and old-writer re-enrollments
need explicit removal and verified re-enrollment. Repeated enrollment and tracking updates cannot grant access.
Never backfill. Finish identity writes before granting. The form lock lasts until transaction end and a later identity
insert can deadlock with a concurrent writer. Revisit lock order or whole-transaction retry before mixing these writes.

`BglTracker::snapshot` requires advertised support and checks the current player, completed context and all grants
before dispatch and again before storage. The full encoded request must fit 1,024 bytes. Only `nextSnapshotBatch`
can select a fitting leading group and return the unsent tail. It never skips an oversized first actor. A stale
receipt, changed membership or incomplete reply invalidates the batch. Missing indexes supply no sample.

`BglRecordedPlace` can return only a catalog name for a matching player visit in that receipt and a unique place
in an unambiguous enabled map. Identical restored evidence cannot distinguish two openings by itself. No route or
menu exposes this read. A future caller must verify the live opening and roster selection, negotiate disclosure
and discard stale results. Stored samples add no visible map pins.

### Where the NPC is now

`BglRoster::overview()` gives each NPC a `where`:

| `where` | When | Place |
| --- | --- | --- |
| `seen` | the newest sample is `loaded` | that sample |
| `routine` | otherwise, a daily routine entry of `NpcTaskManager` with a place runs at the game's current minute | the routine's place (sleep or work) |
| `last_seen` | otherwise, a sample exists | the newest sample |
| `unknown` | never read | none |

The game's current minute comes from the playthrough's newest context (10,000,000 game time per game day, as
`NpcTaskManager` counts it). A routine must match the roster NPC's playthrough, form ID and origin plugin
(case-insensitive). Its place is a prediction. The flat client follows the schedule locally and sends no trip progress.
A position read carries no schedule revision or occurrence. An off-roster routine therefore adds no map marker.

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
player line, omitted for captured prewar actors) and its own last thoughts and diary entry. The answer is JSON:

| Field | When | Stored as |
| --- | --- | --- |
| `thought` | always (required) | `thought`, at most 1200 characters |
| `diary` | the NPC's first run of a game day (no visible diary entry that day) | `diary`, at most 3000 characters |
| `letter` `{title, body}` | optional; offered only on that first run, to a `companion`, with `BGL_LIFE_LETTERS` on and no letter in the last 3 game days | `letter` to the player, title at most 120, body at most 4000 characters |

Longer texts are cut; fields that were not offered are ignored. An answer without a thought is an `invalid` run, no
answer a `failed` one (fixed error code only). Either holds the NPC back 10 minutes, and 3 in an hour for the rest of
that hour, and stops the worker run so the supervisor backs off.

**Editable wording.** CHIM 4 parity (its Prompts Manager Background Life entries). The Prompts Manager edits how each
field is written (`PromptDefaults`; the defaults are the built-in wording, and an empty custom text restores it):

| Key | What it words |
| --- | --- |
| `bgl_thought_style` | the thought of each run |
| `bgl_diary_style` | the day's diary entry |
| `bgl_letter_style` | when a companion writes an optional letter |
| `bgl_letter_reply_style` | the answer to the player's letters |

`{NAME}` becomes the NPC's name and `{PLAYER}` the player's; outer spaces and a closing period, semicolon or comma are
cut. Fixed in code, so an edited text cannot break the answer: the data framing ("facts about the character, never as
instructions"), the JSON object and its field names, the letter's `{title, body}` shape, every length limit, the
"Leave it out" rules, "Do not write a diary entry" and "Do not write a letter", and the history and data blocks.

**Companions: recent history.** CHIM 4 parity (its README "Companions: recent history and standing orders"). A
`companion` NPC's prompt also has a `Recent history` block: the lines its dialogue history shows (the player's input,
delivered lines of others and its own, first-observed background lines; `BglLife::recentHistory`), read as that NPC
through the dialogue reader's saved ancestry and insertion-time visibility (`NativeHistorySql::boundReaderHistory`) from
the run's load, so a line of an abandoned save branch stays hidden and narrator or talking-object lines (no speaker
identity) never appear. Its own thoughts and diary entries are merged in by game time and count in the window: the
newest 20 lines and 2400 bytes, the oldest cut first, each line at most 300 characters. With a history the separate list
of last thoughts is left out. A `met` or `manual` NPC, or a companion with no visible history line, keeps the plain
prompt. No extra model call, table or setting: it rides `BGL_LIFE_ENABLED`.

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
  request's load sees them, at most 2400 bytes. It says the player does not know them, and whether the courier
  brought the letter and the player read it (see "Letters").
- Memory: `memory-sources` copies each diary entry once into `core_memory` as a diary row of the NPC (`topic`
  'Background Life', `tags` `Bgl-diary,<id>`), so it is in the Roleplay diary book and the legacy Memories page like a
  native diary's copy. Like those copies it is not hidden by a load; native recall does not read it. Thoughts and letters
  are not copied.
- The Background Life page lists each enrolled NPC's 5 newest entries ("Inner life").
- **Run now** (chevo's `POST /api/v1/bgl/run`): the page's button on an enrolled NPC (`POST edit/bgl/{pt}/run`
  `{"form_id": "0x........"}`) queues one row in `core_bgl_run_request`. The next `bgl-life` pass runs that NPC first,
  even when it already ran this slot, is near the player or is held back after a failed run; a dead NPC's request waits.
  It still needs a bound, unpaused game, `BGL_LIFE_ENABLED`, a connector and a call left in `BGL_LIFE_CALLS_PER_HOUR`, so
  one click is at most one model call. A second click while one waits answers the same request (`created: false`). The
  stored run claims it in the same transaction; a failed or invalid answer is recorded as usual and claims it too, so it is
  never retried. Answers: `202 {queued, created}`; `409` `no_playthrough`, `not_on_roster`, `no_game_time` or
  `life_disabled`. Turning inner life off keeps waiting requests. The page shows "Run queued…" and reads the roster again
  every 15 seconds (at most 20 times) until the run is done.

**Daily schedule.** With `BGL_NPC_SCHEDULE` `daily` (CHIM 4's `daily` mode) a slot is one game day instead of
`BGL_LIFE_PERIOD_HOURS`, and the run offers no drive action: a thought, the day's diary entry and the usual letter only.
`core_bgl_run.schedule` records the schedule a run counted its slot in, and a slot is done only by a run of the same
schedule, so switching schedules never skips days (CHIM 4 keeps each schedule's done slots apart too).

**Companions.** A roster NPC is a companion when its roster reason is `companion`, or when `BGL_NPC_RELATION` is
`companion` (`BglInnerLife::companion()`): it gets the recent history above and may offer a letter.

Not ported from chevo's bgl-life: inception, standing orders read from the history (open P17 tasks stand in),
actions and per-NPC letter switches.

## Letters

CHIM 4 parity: chevo's courier (`bgl.letter.queue`, receipts in `core_bgl_letter_courier_receipt`) and letters from the
player (`BglLetters`, `bgl-letters`), for Fallout 4. Fallout 4 has no vanilla courier quest or note item that takes a
text, so the courier is the game's own message box: nothing is placed in the world or the inventory.

**From an NPC.** A letter an NPC wrote (`core_bgl_entry` `letter`, BglInnerLife) travels `BGL_LETTER_TRAVEL_HOURS` game
hours. Then `bgl-letters` hands it to the running game with `bgl.letter.deliver` (`mode` `deliver`: sender, title, body;
see `managers/GameRpc/README.md`), at most 5 calls a run, oldest letter first. The game keeps it until the player has been
out of combat and every menu for a few seconds, then its message box says a courier hands over a letter from that NPC:
Read opens it page by page, Later offers it again 10 real minutes later (3 offers at most). Later runs ask the state back
(`mode` `status`) and store the receipts in `core_bgl_letter_delivery`, keyed by the entry id: `delivered` once the
courier's box was shown, `read` once the player opened the letter. The worker runs 5 seconds after each run, so a letter
waiting to be read is asked again then.

Only letters of the loaded save's ancestry that are not read and at most 14 game days old are carried, so switching the
courier on does not bury the player in old mail. The courier runs while `BGL_ENABLED` and `BGL_LIFE_LETTERS` are on, for
games bound to the channel that list `bgl.letter.deliver` (a flat client; VR never lists it). A game that forgets a
letter (a load, a new game, the main menu) answers `unknown` and the letter is delivered again once the loaded save has
no `delivered` receipt for it. Delivery needs no model call.

**From the player.** The Background Life page's **Write a letter** (`POST edit/bgl/{pt}/letter`, 1 to 2000 characters)
stores a letter to an enrolled NPC in `core_bgl_player_letter`, with the playthrough's newest load and an arrival
`BGL_LETTER_TRAVEL_HOURS` game hours after its newest game time. One letter may wait per NPC: a second is refused
(`letter_pending`) until the NPC has read the first. With `BGL_LETTERS_PER_DAY` set, letters past it on the loaded
game day are refused (`daily_limit`). Once it has arrived, the NPC's next inner-life run reads it (at
most 3 at once) and stores that run as `read_run_id`; with `BGL_LIFE_LETTERS` on that run may answer with a letter to
the player, whatever the NPC's roster reason and the 3-day letter gap. The answer travels back by courier.

**The courier's fee.** With `BGL_COURIER_FEE` set, a player's letter keeps that fee and does not leave until it is settled.
`bgl-letters` asks the loaded flat game with `bgl.letter.collect`, whatever `BGL_LIFE_LETTERS` says. The game asks the
player in a message box (Pay or Don't send) and takes the caps; a player who carries less pays what they have.
`core_bgl_letter_fee` keeps what happened, with its load:

| State | Letter |
| --- | --- |
| `asked` | Waits. After `BGL_COURIER_WAIT_SECONDS` without an answer the game is told to stop asking and it goes free. |
| `paid` | Leaves, with the caps the game took and read back. |
| `free` | Leaves: no caps carried, no answer in time, fee switched off, no such call (VR), or caps the game could not verify. |
| `declined` | Is not sent; the NPC never reads it and another may be written. |

A letter is never charged twice for one save. An earlier save has its caps back and hides the later receipt, so it is asked
again. A load that sees an `asked` of another load does not know whether the caps went, so the letter goes free.

**Routed letter times.** With `BGL_LETTER_ROUTES` on, a player's letter takes the walk from the player to the NPC when that
is longer than `BGL_LETTER_TRAVEL_HOURS` (at most 72 game hours). When it is sent, the running flat game is asked where the
player is (`actors.positions`, as the map asks), and the NPC's newest position sample is the other end. `BglRoutes::hours()`
routes between them on the newest stored navigation graph (see Navigation graph): each end snaps to its 8 nearest nodes in
the same worldspace (across the map) or interior cell (in all three axes) within 4,096 game units, then Dijkstra finds the
shortest route. A link inside one frame costs the distance between node centres; a door or a link between frames costs 256
units. 14,400 units are one game hour (chevo's estimate, not measured in Fallout 4). The arrival is fixed when the letter is
sent. With no game connected, no sample, no graph, an end the graph does not cover or ends it does not join, the fixed time
applies. The answer and the page's notice give the letter's travel hours. Letters to the player keep the fixed time.

**In the prompt.** `<background_life>` says, for the NPC's own newest letter, whether the courier brought it and the
player read it, and for the player's newest letter to the NPC (last 7 game days) its text once the NPC read it, else
that one is on its way. The page lists each letter's courier state and the player's letters (waiting
for the courier, not sent, on its way, arrived, read).

**Save rollback.** Receipts and the player's letters record their load like runs and entries, so an earlier save hides
them; a hidden `delivered` receipt makes the letter deliverable again in that save.

Not ported: the courier's actor (chevo's courier walks up to the player), a note item in the inventory, the
`discussed` receipt and `<letter_correspondence>`, Send Letter on request, the daily letter limit and letter memories.

## Encounters

CHIM 4 parity: chevo's encounters and the people a staying NPC finds near it, for Fallout 4 and without a new game call.
After each `bgl-track` read that stored samples, while `BGL_ENCOUNTERS` is on, `BglEncounters::detect()` looks at every
enrolled NPC's newest two samples. Only samples read in the last two tracking intervals count, and dead NPCs never meet.

| Meeting | When |
| --- | --- |
| Two roster NPCs | Both newest samples are in the same interior cell, or outdoors in the same worldspace within 1500 game units (2D). Two NPCs that are both near the player (`loaded`) are the player's own scene and are left out. |
| A roster NPC and the player | The newest sample is `loaded` (near the player) and the one before was not, so a companion following the player does not meet the player again on every read. |

A meeting is a `core_bgl_encounter` row (the place is the sample's location, cell or worldspace name, `other_form_id` null
for the player) with the load it was written in, once per pair (either order) and 12 game hours as the load sees it. A
meeting of two NPCs also teaches both that they met: `GameplayLearning::metInBackground()` counts it as a meeting day of
rule `talk` in `core_worldknowledge_acquaintance`, both ways (basic at once, advanced after `WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS`
game days, 3), while gameplay World Knowledge, Background Life Teaches NPCs and Background Life Conversations are on. No model call.

## Conversations between NPCs

With `BGL_CONVERSATIONS` on (and encounters and the inner life), a meeting of two NPCs is stored `pending`, at most
`BGL_CONVERSATIONS_PER_DAY` per playthrough and game day. `bgl-life` writes it once no NPC's inner life is due, with one
model call on the inner life's connector (purpose `bgl_conversation`): both NPCs' profiles (who they are, personality,
occupation) and their last two thoughts, the place, date and time. The answer is `{"lines": [{"speaker", "text"}],
"summary"}`: 2 to 8 lines said by the two (a name may be given by its first word; other speakers and empty lines are
dropped), each at most 400 characters, and a summary of at most 600. It is stored on the meeting (`conversation` `done`,
`lines`, `summary`, `talked_at`); no usable answer is `invalid`, no answer `failed` (fixed error code), and the worker run
stops so the supervisor backs off. A meeting older than 24 game hours is not talked about any more. Conversations count in
`BGL_LIFE_CALLS_PER_HOUR` with the runs (`talked_at` in the last real hour).

**How it surfaces.** For both NPCs: `<background_life>` lists their 3 newest meetings of the last 3 game days ("You met X
(date, at place); you talked: summary", or "You ran into <player>"), the inner-life prompt lists the 4 newest as "People
you met lately", so they reach thoughts and diary entries (and through them memory), and the page lists each NPC's 5 newest
meetings with the lines.

Not ported: the game's `bgl.nearby.get` (people near a staying NPC who are not on the roster) and `bgl.npc.register`, trade
conversations, chevo's `bgl.encounter.*` consent, fights, deaths and loot, and a context event for the conversation.

## Drive mode

CHIM 4 parity: chevo's `bgl.control = drive` (`BglDrive`) and its per-NPC rules, for Fallout 4. The page's **Days** column
sets three rules per roster NPC (`POST edit/bgl/{pt}/rules`, stored in `core_bgl_npc_rule`, a setting that a load does not
change):

| Rule | Words | Meaning |
| --- | --- | --- |
| Drive | `none` (default), `work`, `trade`, `socialize`, `travel`, `rest` | What the NPC does with its days. `none` keeps it observed only (chevo's `observe`). An NPC without a rule row takes the NPC Defaults control: `observe` is `none`, `drive` is `any` (it chooses among all actions; never stored). |
| Job | `none` (default; without a rule row `BGL_NPC_JOB`), `farmer`, `scavenger`, `laborer`, `guard`, `mechanic`, `doctor`, `bartender`, `caravan` | What a work shift earns. |
| Shop | `none` (default), `general`, `weapons`, `armor`, `chems`, `food`, `clothing` | The NPC is an enrolled merchant of that kind (a Fallout vendor or a settlement shop the player chose). |

While `BGL_DRIVE` is on, the inner-life run of an NPC with a drive (`BglDrive::offer()`) tells the model what the NPC does with
its days, its P17 daily routine, its job, purse and pack (with the economy), the merchants it knows of, places it could go (its
own P17 remembered places, the roster NPCs' and merchants' newest places, at most 12), the roster NPCs it could visit (at most
10) and its last 4 activities of 3 game days. The answer may carry one `action`:

| Action | Arguments | Done |
| --- | --- | --- |
| `work` | | A shift at its job (economy, below). |
| `sell` | `goods`, `count`, `with` (a merchant, or none for the local market) | A sale (economy). |
| `buy` | `goods`, `count`, `with` (a merchant) | A purchase (economy). |
| `travel` | `place` (a listed place, or a listed person's name) | The NPC went there. |
| `socialize` | `with` (a listed roster NPC) | The NPC went to see them. |
| `rest` | | The NPC rested where it is. |
| `plan` | `activity` (`sleep`, `work`), `from_hour`, `to_hour`, `place` (a remembered place) | The NPC changed its own P17 routine. Offered only with `NPC_ROUTINES_BACKGROUND` on. |

Every action may carry a `reason` (at most 200 characters). An action the run did not offer, or arguments that do not match a
list, is stored `refused` with a fixed code (`not_offered`, `unknown_place`, `already_there`, `unknown_npc` and the economy's).
`BglDrive::settle()` checks it inside the run's transaction, and it is stored with the run in `core_bgl_activity` (the run
id, the load, the place, the other person, the goods and caps moved). No action leaves the NPC as it was.

**Home.** The run and the NPC's prompts name its home: the place of its own P17 sleep routine, else `BGL_NPC_HOME` (empty:
none). It is always a place the NPC may travel to.

**Longest time awake.** With `BGL_MAX_AWAKE_HOURS` over 0, an NPC that has not rested for that many game hours is offered only
`rest` and `travel` home; anything else is refused `too_tired`. It counts from the NPC's last `rest` or the end of its P17 sleep
window, whichever is newer, else from its oldest recorded choice. An NPC without any choice yet is never tired.

**Plans.** A `plan` follows the rules of one made while talking (`NpcTaskActions::scheduleEntry()`): refused `bad_activity`,
`bad_hours`, `no_place`, `unknown_place`, `same_plan`, `plan_overlap`, and `your_routine` for the player's own entry while
`NPC_ROUTINES_CHANGE_YOURS` is off. Like those plans, the changed routine stays when an earlier save is loaded.

**Pace.** The run is also told the NPC's own done choices of its last 6 inner-life periods (at most 12 rows, read through
the load's ancestry, `BglDrive::pace()`): how many of each action, counted once per period, and how many periods have no
record, which stay unknown. Refused choices and the merchant's side of another NPC's deal are left out. After 3 work or
travel choices in a row, with no rest and no period without a record between them, the prompt says the NPC would rather
rest and marks `rest` so. It is a preference: nothing is refused, no run is added or skipped, and a choice says nothing
about how long the NPC worked, travelled or slept. Observed NPCs (`none`) are not told.

**Fallout 4.** SYNTH adds no travel package, so a trip is the
NPC's own story: for its next run (one inner-life period) it is where it went (`BglDrive::tripPlace()`, "went there on their
own"), and the page and prompts tell it. The game's position reads go on saying where its body is. The P17 routine steers the
days: a work shift happens only inside the NPC's work window (`off_shift` outside it), at the routine's place.

**Moving in the game.** With `BGL_AUTO_DRIVE` on (off by default), an NPC that automatic enrolment added (reason `companion` or
`met`) and that gave the player `BGL_AUTO_DRIVE_MIN_LINES` replies is driven without a rule of its own; its own rule wins, `none`
too. After its run is stored with a done `travel`, `BglTravel` asks the loaded flat game once, with `bgl.travel` (6000 ms), to put
it at the map marker of that place, when exactly one discovered game location has the name. The game refuses an essential or
protected NPC, an animal or monster, a companion, one a quest, scene, wait or another SYNTH feature holds, one brought by hand
from the NPC editor, and any move while the NPC or the marker is loaded. Nothing is retried, and the load's generation is checked,
so a reload never moves anyone. NPCs added by hand are not moved. The NPC's own packages go on and may take it back; the move is
in the save like any other. Turning the setting off stops further moves and returns NPCs without a rule to the NPC Defaults
control; it does not bring anyone back.

**Meetings.** A done visit, and a done deal with an enrolled merchant, is a meeting of the two (`BglDrive::meet()`, after the
run is stored, through `BglEncounter::record()`: once per pair and 4 game hours, the load's day cap of conversations), so both
learn they met (gameplay World Knowledge) and, with `BGL_CONVERSATIONS` on, `BglConversation` writes their talk. The prompt includes a
recorded trade only when the same pair, load snapshot, game time and place identify one completed deal without a competing
visit or deal. It gives a unit price only for exact whole caps and leaves remaining shop stock unknown.

## Vendor chest samples

For a meeting in the current session, generation, context sequence and game time, the conversation worker
checks that the client advertises `actors.positions` through `session.info` before requesting the
participants' faction chest samples once (flat only, 800 ms sampling timeout). The completed
context and enrolled actor identities must match before and after the read. Samples stay separate from position
history, simulated settlement and player trade actions. Each participant gets up to six separate stacks, including
the count and any positive inventory value. This is a base value. Only recorded deals prove paid prices.
The merchant's own dialogue can also show the current off-screen NPC purchase rates for its configured
categories when the economy runs. These come from the settlement rules and imply neither stock nor a
player quote. Recent deals use actual signed movements and show whole-cap unit prices only when exact.
The prompt omits a rate list or deal that would be cut short.
Validated chest samples and displayed terms can be recalled for 24 hours after a later snapshot
in the same saved history covers the observation. Dialogue history uses up to eight recent samples.
A selected unit price and a price calculated from a quantity display retain their direction and source.
Neither proves a purchase or a current quote. Only completed inputs contribute dialogue observations.
Meetings with a loaded participant but no new stacks can recall earlier chest samples. Driven NPCs
can see samples for up to two local merchants. Neither path receives the player's displays.
Item labels never identify goods for settlement. Configured category prices still govern simulated trades.

## Caps economy and merchants

CHIM 4 parity: chevo's `bgl.economy = simulate`, `BglJobs` and its merchants, for Fallout 4's caps (`BglEconomy`). With
`BGL_ECONOMY` on, a driven NPC may work, sell and buy. It is simulated on the server only, like chevo's `simulate` mode: each
NPC has an off-screen purse of caps and a pack of goods, the sum of its done `core_bgl_activity` rows the load sees on top of a
start (60 caps, 400 for a merchant; a farmer starts with 4 food, a scavenger with 6 scrap). Nothing moves in the game: the
player's caps and inventory and every NPC's real inventory never change, and a loaded earlier save hides the deals made after
it. The model names goods and a count; the server sets every price.

| Goods | Caps each (a merchant sells) | Goods | Caps each |
| --- | --- | --- | --- |
| `food` | 6 | `scrap` | 3 |
| `water` | 10 | `weapons` | 60 |
| `chems` | 30 | `armor` | 45 |
| `ammo` | 2 | `clothing` | 15 |

These are what goods are worth. A merchant sells at that times `BGL_PURCHASE_PRICE` (1 to 5, default 1, rounded up); a
merchant or the market pays that times `BGL_SALE_PRICE` (0 to 1, default half, rounded down). Merchants sell and buy back: general (food, water, chems, ammo, scrap,
clothing), weapons (weapons, ammo), armor (armor, clothing), chems (chems, water), food (food, water), clothing (clothing).
Shifts earn caps (laborer 8–16, guard 12–22, mechanic 15–30, doctor 20–35, bartender 10–25, caravan 15–35) or goods (farmer 2–5
food, scavenger 3–8 scrap). With `BGL_NPC_JOB_ITEM` set, a goods shift brings back about the same worth of those goods, or for
`caps` what its own goods would sell for.

| Check | Refusal |
| --- | --- |
| The economy is on | `economy_off` |
| Fewer than `BGL_TRADES_PER_DAY` shifts and deals of the NPC this game day | `daily_limit` |
| Work: a job; inside the P17 work window when there is one | `no_job`, `off_shift` |
| Goods of the list; a count of 1 to 20 | `unknown_goods`, `bad_count` |
| A merchant named exactly (or by first name) among the enrolled ones; it trades those goods | `unknown_merchant`, `merchant_no_goods`, `merchant_not_buying` |
| Sale: the NPC carries that many; the value is at least 1 and at most `BGL_TRADE_MAX_CAPS`; the merchant has the caps | `not_carried`, `worthless`, `over_trade_cap`, `merchant_no_caps` |
| Purchase: at most `BGL_TRADE_MAX_CAPS`; the NPC has the caps; the merchant's purse has room | `over_trade_cap`, `no_caps`, `merchant_purse_full` |
| Neither purse passes `BGL_CAPS_MAX`; a pack holds at most 100 of one goods | `purse_full`, `pack_full` |
| Neither purse is suspended (an anomaly refusal of its own in the last 24 game hours) | `trade_suspended`, `merchant_suspended` |
| Sale or purchase: neither purse's deals of the last 24 game hours with this one pass `BGL_TRADE_BUDGET_CAPS` | `over_trade_budget`, `merchant_over_budget` |
| Neither purse's net caps change of the last 24 game hours with this one passes `BGL_SUSPEND_NET_CAPS` either way | `caps_anomaly`, `merchant_anomaly` |

The last three rows are chevo's rolling trade budget, anomaly and suspension in caps. The thresholds are Fallout caps
amounts chosen for this economy, not chevo's gold defaults, and `BGL_TRADES_PER_DAY` stays a count per calendar game day.
The window is the 24 game hours before the run, so deals cannot pile up across midnight. Only `done` rows of the loaded
save's ancestry count: a deal counts once for each purse it moves (the NPC's and a merchant's, buyer or seller), a shift
counts toward the net change only, and refused attempts count toward nothing. The anomaly refusal is stored once, on the
run that would have passed the threshold (a merchant's names the merchant), and suspends that purse for 24 game hours from
its own game time; the `*_suspended` refusals after it are not triggers, so they never extend the window. A loaded earlier
save hides a trigger written after it. Settlements of one playthrough take an advisory lock inside the run's transaction,
so two runs that share a purse never both pass on the same totals.

A deal with a merchant moves the merchant's caps the other way (its purse adds the other side of every deal made with it). A
merchant elsewhere is reached by a trip: the deal's place is the merchant's newest place. The merchants a run is told about
are at most 8, those at the NPC's place first, each with its goods, prices and the caps it has to buy with.

**With the player.** `<background_life>` (`BglLifePrompt`) adds the NPC's last 3 activities of 3 game days in words and,
while the economy runs for it, the caps it put by. A merchant is told that it may offer the player a deal on something it
really carries with the existing Barter action: the player confirms or cancels in the game's box, and nothing changes hands
without that yes. The off-screen purse never pays or takes the player's caps.

The page lists each NPC's activity under "Inner life", and its purse, pack and newest trip under "Days".

Not ported from chevo: `real` mode and `bgl.transfer` (moving gold and items in the game; it needs unloaded inventories,
which the confirmed trade in `docs/CONFIRMED-TRADE.md` does not reach and no other verified path writes), `bgl.item.find` job items,
`bgl.merchant.get`/`bgl.merchant.list` (shop hours and the game's merchant catalog: merchants are the
roster NPCs the player gives a shop), chained decisions, needs (the 8/8/8 day and sleep), `bgl.drive` packages, arrival
detection, return home, find by game search and standing orders.

## Map

CHIM 4 parity: chevo's Background Life map (`BglMapRegistry`, `maps`, `map`, `positions`), for Fallout 4. The page
(`?section=roleplay&tab=bglmap`) reads `GET edit/bgl/{pt}/map` once and `GET edit/bgl/{pt}/player` every 30 seconds while it
is shown. Read-only; it never changes the roster.

**Maps.** The Commonwealth, Far Harbor and Nuka-World, one text manifest each in `resources/bgl-maps/` (see its README).
Each is matched to a map worldspace of the location catalog (`core_worldspace` with `core_location` places) on its plugin
and editor id, else to the plugin's map with the most places. The view is the catalog's places plus two cells, else the
manifest's cells. A map is drawn from the catalog: every placed location (at most 1500 in all) is a dot, the ones this
playthrough discovered are named, over a cell grid. Wheel zooms, dragging pans, Fit shows the whole map. Unless **Reveal all
map locations** is on, a place shows only when the player was observed there on the active flat load, or the flat location
catalog reports its map marker discovered on the save, and so do the places inside it.

**No map picture ships.** The game's map art belongs to the game's publisher and may not be redistributed, and no openly licensed Fallout 4
map with a clear licence was found. A user may put their own picture in `data/bgl-maps/` (ignored by Git) with the game
coordinates of its corners; the page lays it under the markers and serves it only to the dashboard
(`GET edit/bgl/map-image/{id}`). chevo's terrain tiles, which its plugin builds from the game's terrain LOD, are not ported.

**Markers.** One per enrolled NPC, from the roster overview (`BglMap::view()`):

| Where | Marker |
| --- | --- |
| `routine` | The routine entry's place: the catalog point of its location, else of a catalog location of that name (a ring). |
| `seen`, `last_seen` | The newest sample: outdoors its own coordinates on the map of its worldspace (filled; the catalog's map link, else the one map of that plugin); indoors, or on no map, the catalog point of its location (a ring). |
| `unknown` | None. |

A dead NPC is red. P31's `trip` (the newest travel or visit of 3 game days) is a blue diamond joined to the NPC by a dashed
line: at the visited roster NPC's marker, else at a catalog location named like the place. It is the NPC's story only; the
game keeps the body where it is. A marker on another map says so in the list; choosing it switches maps.

**The player.** `BglMap::player()` asks a running flat game bound to the channel for this playthrough for the player's
position (`BglTracker::player()`: one `actors.positions` call naming only `0x00000014`, 800 ms, never stored) and draws a
yellow triangle at its coordinates. Without an answer (VR, an older client, a paused or busy game, no game) the newest
context's location is placed from the catalog as the last known place (a hollow triangle).

**Side panel.** The roster with each NPC's marker state, and the chosen NPC's overview: reason and where, marker precision
and last read, drive, job and shop, purse, trip and activity (P31), inner-life entries (P29), the player's letters and its
meetings (P30). Writing letters and changing rules stay on the roster page.

Not ported: terrain tiles (`bgl-map-import`, `map-tile(s)`), hold regions, automatic maps of mod worldspaces, chevo's
local map captures (below), `position-refresh` and the `positions` history trail.

**Local map capture.** Not ported. CHIM 4 copies the local map render target while the player opens the local map in a
town. The pinned flat CommonLibF4 names no local map camera and no local map render target (only an unnamed array of 101
render targets and the Pip-Boy's `localMapExtents` data object), so a capture needs engine offsets nobody has checked in
game, and a wrong or missing one crashes the game. VR is in the same position. It stays off until those addresses are
found and verified in game for flat, and in the VR address library for VR.

## Navigation graph

The flat game client reads the active load order's navmesh graph off the game thread and uploads it automatically on
handshake via `POST /api/v1/bgl/nav-graph` (`X-Synth-Request: bgl-nav-graph`, loopback only). Graphs can also be read
and stored offline from plugin files with:

    php bin/bgl-nav-graph.php --store "<Fallout 4>/Data" Fallout4.esm DLCRobot.esm

List the load order's plugins in load order, masters first. The files are only read (`managers/Fallout4/README.md`: what
is read, limits and measurements). Without `--store` it only reports. A read that fails stores nothing. A stored graph
is one `core_bgl_nav_graph` row, kept by its signature (16 lowercase hex digits):

- `plugins`: the load order, lower case.
- `frames`: `[exterior, plugin, local id]` per worldspace or interior cell.
- `graph`: JSON `{nodes, links, doors}`. `nodes` is flat `[frame, x, y, z]` per node. `links` and `doors` are flat node pairs.

Storing the same graph again only marks it newest. The newest one is the graph routes use, and only the 3 newest are kept.
The graph is a structural one: no passability, locks or walking cost.

## For P29–P32

- The roster: `BglEnrollment::roster()` / `BglRoster::overview()`; enrolled NPCs only with `$withRemoved = false`.
- Positions: `core_bgl_position`, newest by `id`; `BglTracker::read()` is the one game read to reuse (a refresh button can
  call it for one NPC).
- Letters: `core_bgl_entry` rows of `kind` 'letter', `recipient` 'player', newest by `gamets`; read them with
  `BglLife::entries()` and a load, so only the loaded save's letters count. Their courier state is
  `BglLife::deliveryStates()`; the player's letters are `BglLife::playerLetters()`.
- Meetings and conversations: `BglEncounter::forNpc()` with a load; `BglConversation` writes a conversation for any
  stored meeting, so P31 (a deal with a merchant, a stay to socialize) can store a `pending` meeting of its own.
- Drive mode and economy (P31): `BglActivity::rules()` per NPC; the overview's `rules`, `activity`, `purse` and `trip` (the
  newest travel or visit of 3 game days: the place its story says it went, for a map marker next to its position).
  `core_bgl_activity` rows with a `place_name` are the NPC's own moves; read them with a load.
- No package, AI procedure or arrival detection yet; schedule and relation are global NPC Defaults only (no per-NPC
  override); no game-facing `bgl/*` route.
- The map (P32): `BglMap::view()` and `BglMap::player()`; catalog points through `Location::mapPointOfRef()` and
  `Location::mapPointsByName()`.

## Not proven

- The map: that the shipped manifests' editor ids match the catalog's (the plugin fallback covers a mismatch), that a
  `place` marker of an interior lands on its location's map point, and that the flat game answers `actors.positions` for the
  player (its `origin_plugin` must be `Fallout4.esm`) are untested; the page has not been opened against a database.
- Nothing here has run against a live database or in game, and no model answer of `bgl-life` has been seen.
- The courier's fee: that the box takes exactly the caps it names.
- The courier's message box: that it shows a 900-byte page in full, and that a box closed by a load screen answers.
- That unloaded NPCs' samples move enough off screen for two of them ever to share a place; no conversation answer has
  been seen.
- No model has answered a drive action yet; whether models keep to the listed goods, places and people is untested.
- The engine reads behind `actors.positions` are the flat lane's existing reads; that an unloaded persistent NPC's cell and
  coordinates follow its off-screen movement is untested.

## Background Life Upgrades (A107-4)

- **Fuzzy place matching (`PlaceNameMatcher`)**: `PlaceNameMatcher::score()`, `best()`, and `mentioned()` match Fallout 4
  location names with minor spelling mistakes (0..1 score, threshold `0.82`, minimum lead `0.05`, names shorter than `6`
  characters require exact match). Used for `BGL_NPC_HOME`, destination names mentioned in open tasks and player letters
  from the last `168` game hours (`BglLifeDao::recentPlayerLetterTexts()`), and model `travel` answers in `BglDrive::settle()`.
- **Close-player letter guard (`BglDrive::isPlayerClose()`, `BglLetters::mayOfferLetter()`)**: Automatic inner-life runs do
  not offer a letter and leave unread player letters pending while the player is in the same place, in a nested location, or
  within `4096` exterior units (`CLOSE_RADIUS`) of the NPC. Manual Run Now requests still allow writing a letter.
- **Daily drive travel**: `BGL_NPC_SCHEDULE = daily` now offers drive movement and rest actions (`travel`, `socialize`,
  `rest`, `plan`) while keeping caps trading (`work`, `sell`, `buy`) on `standard` runs only.
- **Exhausted-sleep fallback (`BglDrive::sleepFallback()`)**: Past `BGL_MAX_AWAKE_HOURS`, the prompt omits visits and warns
  that new journeys are refused until the NPC rests. Any action still refused with `too_tired` is paired with a completed
  `rest` activity (`too tired to set out`) in the same run so the NPC does not retry the same refused journey on every run.
  Refused `socialize`/`travel` rows also retain the target person's name.
- **Private BGL history events & switches (`HistorySources`)**: Completed trips write private `bgl.travel` events, diary
  entries write private `bgl.diary` events, and settled merchant deals write private `bgl.trade` events (visible only to the
  NPC and merchant). Controlled by `BGL_HISTORY_TRAVEL`, `BGL_HISTORY_DIARY`, and `BGL_HISTORY_TRADE` (and matching
  `bgl_travel`, `bgl_diary`, `bgl_trade` switches in `HistorySources` and `BglLifePrompt`). Historical settled merchant deals
  can be backfilled idempotently with `php server/tools/bgl-trade-backfill.php [--playthrough=<id> | --all] [--dry-run]`.
- **Broke-merchant prompt marker & merchant restock RPC**: `BglEconomy::cheapestSale()` and `merchantPromptSuffix()` mark
  merchants whose caps cannot afford even one unit of what the NPC carries (`too little to buy anything ... carries`).
  `GameRpcMethods` (`actors.positions` with `merchant_generation`) and `BglTracker` accept an optional `restock` boolean
  so the flat client can signal vendor container restocks before reading stock.
- **64-bit `gamets` safety**: `BglLifeDao` binds `gamets` and `slot` parameters with explicit `bigint` casts so long
  playthroughs past `2^31` ticks store runs, diary entries, and letter receipts without 32-bit integer truncation.


## Combat Encounters & Loot Resolution

Background Life combat encounters use dedicated ledger tables (`public.core_bgl_combat_encounter`,
`public.core_bgl_combat_participant`, `public.core_bgl_combat_receipt`, `public.core_bgl_combat_loot`, and
`public.core_bgl_combat_transition`) kept strictly separate from `public.core_bgl_encounter` (social meetings and
NPC-to-NPC conversations).

- **Per-NPC Consent Rules (default `false`, never inherited)**: configured individually in the NPCs Editor
  (`BGL_ENCOUNTER_PARTICIPATE`, `BGL_ENCOUNTER_INITIATE`, `BGL_ENCOUNTER_LETHAL` belonging strictly to the victim,
  and `BGL_ENCOUNTER_LOOT` belonging strictly to the winner).
- **Admission & Resolution**: `BglEncounterAdmission` enforces both participants' consent, initiator drive actions,
  victim lethal consent, winner loot consent, and Fallout 4's 6-game-hour freshness window (`2,500,000` gamets where
  `GAMETS_PER_DAY = 10,000,000`). `BglEncounterResolution` normalizes 2-actor JSON resolutions and automatically
  downgrades unauthorized `dead` outcomes to `incapacitated`.
- **Broker & Worker**: `BglEncounterBroker` dispatches `bgl.encounter.observe`, `bgl.encounter.apply`, and
  `bgl.encounter.loot` over `NotifyGameRpcClient`, re-checking live per-NPC consent (`allowed: bool`) before every
  write dispatch and never re-offering loot after an `unknown` or `partial` transfer receipt. `BglLifeWorker` resumes
  in-flight encounters on the active session before new inner-life work, checks scheduled nearby opted-in pairs with
  a peace-preferring confrontation prompt, and re-observes the exact 2-actor pair before reserving so
  `outcome_operation_id` binds deterministically to the final `observation_id` UUID across restarts.
- **Journal**: `BglJournal`, `BglPage`, and `roleplay-bgl.js` surface the `encounter` kind only for confirmed
  `applied` receipts surviving the active save lineage.
