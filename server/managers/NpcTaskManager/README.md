# NpcTaskManager: NPC tasks, places and daily routines

What an NPC takes on in conversation and keeps doing afterwards, in one playthrough (CHIM 4 parity: chevo's
`create_task` / `resolve_task` and its NPC schedules, Fallout 4 flavour). Client side: the SYNTH repository's
`client/docs/design/NPC-TASKS.md`.

Code:

- `NpcTaskActions.php`: the server actions Create_Task, Resolve_Task, Remember_Place and Set_Schedule (offer, carry out,
  receipt) and Go_To_Place's wire arguments.
- `NpcRoutinePrompt.php`: `<npc_tasks>` for the responding NPC's prompt.
- `NpcSchedules.php`: the `npc_schedules` list a flat game gets with every accepted context.
- `ScheduleEditor.php`: the NPC editor's Schedule tab behind `api/v1/editing/npc-schedules.php`.
- `api/v1/editing/npc-tasks.php`: the NPC editor's Tasks tab (authored tasks).
- `core/entities/system/NpcTask.php`, `NpcPlace.php`, `NpcSchedule.php` and their DAOs in `core/dbmanager/dao`.
- Migration `Version20261213170000`: `core_npc_task`, `core_npc_place`, `core_npc_schedule`; `Version20261230100000`
  adds one-time meetings to `core_npc_schedule`; `Version20270105100000` adds `core_npc_task.source` (`conversation` or
  `author`).

## Owner

Every row belongs to one playthrough and one placed NPC: the runtime form id (`0x` and eight uppercase hex digits) and
plugin of the speaking NPC as the captured scene of a v2 request names it, with its display name for the prompt. The
player, the narrator and runtime-created (`0xFF`) actors own nothing. Names in the model's arguments never choose
another NPC.

## Actions

| Action | Prompt name | Dispatch | Arguments | Effect |
| --- | --- | --- | --- | --- |
| CreateTask | `Create_Task` | server | `target` (3 to 200 characters), `kind` (`go`, `meet`, `fetch`, `deliver`, `wait`, `other`), `hours` (1 to 168, optional) | An open task, due that many game hours later. At most 5 open per NPC; the same text again adds nothing. |
| ResolveTask | `Resolve_Task` | server | `target` (the number in `<npc_tasks>`, or the exact text), `outcome` (`done`, `failed`, `dropped`) | Closes that open task. |
| RememberPlace | `Remember_Place` | server | `target` (1 to 60 characters) | Remembers the scene's game location (`world.location_ref`) under that name; the same name again moves it. At most 8 per NPC. |
| GoToPlace | `Go_To_Place` | game (flat) | `target` (a remembered place, or a listed discovered place while `NPC_GO_TO_DISCOVERED` is on) | The flat game walks the NPC to that location's marker. |
| SetSchedule | `Set_Schedule` | server | `activity` (`sleep`, `work`, `meet`, `clear`), `target` (a remembered place; work and meet need one), `from_hour`, `to_hour` (0 to 23, different), `day` (meet only: `today`, `tomorrow`) | Sets the NPC's sleep, work or meet entry (one each), or clears all. Sleep and work may not overlap; a meeting may overlap either and takes precedence on its day. Meet is offered only while `NPC_MEETINGS_ENABLED` is on. With `NPC_ROUTINES_CHANGE_YOURS` off, an entry the player set is neither changed nor cleared. |

A server action leaves one receipt in `core_action_receipt`: `applied`, or `refused` / `command_refused` with the reason
in the log only. They are shown in the NPC's next `<action_outcomes>` like any other receipt. Nothing is written into
history, memories or NPC metadata.

Offers: CreateTask while the NPC has fewer than 5 open tasks, ResolveTask while it has one, RememberPlace when the scene
has a game location, GoToPlace while it remembers a place (or is offered a discovered place) and the game lists
`action.go_to_place`, SetSchedule when a flat game lists `npc.schedules` and
`NPC_ROUTINES_IN_CONVERSATION` is on (default on); `NPC_ROUTINES_BACKGROUND` (default off) lets a Background Life run do the
same (`managers/BglManager/README.md`, Plans). Every offer needs a v2 request of a placed NPC.

## Travel to discovered places

CHIM 4 parity (chevo `travel_to`, a Background Life action there), adapted to Go_To_Place. Off unless the global setting
`NPC_GO_TO_DISCOVERED` is on (default off: sending an NPC across the map is a lasting world change). Server only; the
client contract is unchanged.

- **Offer:** once per request, `NpcTaskActions::destinations()` freezes at most 25 game locations this playthrough has
  discovered on the scene's map (`LocationDao::discoveredDestinations`), nearest first from the current place's map point,
  or outdoors with no placed location from the captured NPC's own position. Never the current location, never another
  map, never an undiscovered place; one per name (the nearest). Each carries its catalog plugin and its local id encoded
  as a runtime form id under the playthrough's plugin manifest; a place whose plugin is not loaded is left out.
  Go_To_Place is then offered even when the NPC remembers no place, and its description lists the names only (a
  remembered place of the same name is left out: it is in `<npc_tasks>`).
- **Choice:** `wireArguments()` takes a remembered place first, else an exact case-insensitive match against the list
  this request froze. Any other name gives no action, so the model can never send an NPC to a place the line did not offer.
- **Teammates:** an active teammate (`teammate` in its captured actor state) is refused a discovered place unless the
  same response told it to Stop Following first; otherwise its follow package fights the walk. An NPC held in SYNTH Wait
  (`wait_held`) is refused too, because the client rejects Go_To_Place until the wait is released. Remembered places are
  not gated (as before).
- **Limits:** a long walk across unloaded cells is unproven. Only an actual position sample can establish arrival.
  Arrival is not reported for an NPC whose area is not loaded.

## Deadlines

A deadline is game time (`gamets`, 10,000,000 a game day) from the request that created it. Reading `<npc_tasks>`
first closes the NPC's open tasks whose deadline has passed as `expired`. Loading an earlier save does not reopen a
closed task or remove a new one: tasks are the playthrough's, not the save's.

## Prompt

`<npc_tasks>` (legacy v2 `TurnPromptBuilder`) holds the open tasks, numbered oldest first with their kind and the game
hours left, the tasks closed in the last game day (at most 3), the daily routine and the remembered places. It says
that talking about a task does not finish it. Only the request's captured target, when it is the responding NPC, gets
it; never the narrator.

## Routines in the game

A routine belongs to the placed actor's playthrough, form ID and origin plugin (case-insensitive). The database
has one slot per playthrough, form ID and activity. A different plugin cannot replace an occupied slot. Each actor
can edit and clear its own entries even if the other activity belongs to a different plugin. Only the actor's own
windows count for overlap, prompts, predicted places and work shifts. Clearing removes entries and cannot resume them.

`NpcSchedules::forStatus()` adds `npc_schedules` to every `context_accepted` status of a flat v2 game that lists
`npc.schedules`: the playthrough's entries (at most 32), each with `schedule_id`, `revision`, the NPC's identity,
`activity`, `start_minute`, `end_minute` and, with a place, `location_form_id` and `location_origin_plugin`. The game
replaces its list with each one and applies it on its own clock (protocol v2 README, "NPC daily routines"). A changed
entry gets a new revision, so the game applies it again the same day. A VR or v1 event that lists the capability is
refused at ingress.

## Schedule editor

CHIM 4 parity (chevo ScheduleManager, "Editor API"), Fallout flavour. The NPC editor's Schedule tab sets an NPC's sleep,
work and one-time meeting without a conversation. `{pt}` is the percent-encoded playthrough id and `{npc}` the editor's
NPC id; the NPC must have its actor identity in that playthrough (`Npc::liveActor`), never a name lookup. The player and
runtime-created (`0xFF`) actors answer 404.

| Route | Effect |
| --- | --- |
| GET `edit/npc-schedules/{pt}/{npc}` | `{ok, npc, entries, places, meetings_enabled}`: entries with `schedule_id`, `revision`, `activity`, `from_hour`, `to_hour`, `place`, `once_day`, `meeting_outcome`; the NPC's remembered places. |
| PUT `edit/npc-schedules/{pt}/{npc}/{sleep\|work\|meet}` | Body `{from_hour, to_hour, place?, day?}`. Same checks as Set_Schedule (`NpcTaskActions::scheduleEntry`), the same overlap rule under `NpcSchedule::set`'s lock. A meeting's day counts from the playthrough's newest saved game time. The entry is marked `authored` (the player's own) until the NPC changes it. |
| DELETE `edit/npc-schedules/{pt}/{npc}/{sleep\|work\|meet\|all}` | Removes that entry or all of them: `{ok, removed}`. |
| POST `edit/npc-schedules/{pt}/{npc}/places` | Body `{name, location_id}`: remembers a catalog location this playthrough discovered, stored as Go_To_Place's discovered places are (runtime form id under the playthrough's plugin manifest, catalog plugin). |

Errors: 409 `overlap` (with `conflict_activity`), `no_place`, `unknown_place`, `meetings_disabled`, `no_clock`,
`meeting_passed`, `slot_taken`, `not_discovered`, `not_loaded`, `places_full`; 404 `not_found`, `unknown_location`; 400 for
bad hours, day, name or body.

Gates: the management guard on every request; then path, then method; a write also needs `LocalAccess`, strict
same-origin evidence and `X-Synth-Request: edit-api`; PUT and POST take a JSON object of at most 4 KiB. Answers are
`no-store`. No model call. The flat game applies an edited routine with its next context, on its own clock, while the
NPC is loaded; travel through unloaded cells remains unproven.

## Authored tasks

CHIM 4 parity (chevo authored NPC tasks, `/edit/npc-tasks`), Fallout flavour. The NPC editor's Tasks tab lists one NPC's
tasks in the relationships playthrough (every open one and the 10 newest closed ones) and lets an author add, edit, cancel
(`dropped`) or mark done (`done`) a task without a conversation. An added task has `source` `author`; an open one is in
the NPC's `<npc_tasks>` like its own (marked "given to you"), so the NPC talks about it and can close it with
Resolve_Task. Edit, cancel and done work on any open task, given or its own. The NPC is resolved as the Schedule tab
resolves it (`ScheduleEditor::owner`).

| Route | Effect |
| --- | --- |
| GET `edit/npc-tasks/{pt}/{npc}` | `{ok, npc, tasks, kinds, max_open, clock}`: tasks with `id`, `kind`, `text`, `state`, `source`, `revision`, `due_in_hours`. |
| POST `edit/npc-tasks/{pt}/{npc}` | Body `{kind, text, due_hours?}`: an open authored task. |
| PATCH `edit/npc-tasks/{pt}/{npc}/{id}` | Body `{kind, text, due_hours?, expected_revision}`: replaces the open task's kind, text and deadline (none when `due_hours` is absent or null). |
| DELETE `edit/npc-tasks/{pt}/{npc}/{id}` | Body `{expected_revision}`: cancels the open task (`dropped`). |
| POST `edit/npc-tasks/{pt}/{npc}/{id}/done` | Body `{expected_revision}`: marks the open task `done`. |

Writes answer the GET's shape. The checks are Create_Task's: `kind` one of its kinds, one line of 3 to 200 characters,
`due_hours` 1 to 168 game hours from the playthrough's newest saved game time. The revision is the row's PostgreSQL
version (`xmin`), the one Resolve_Task already checks, so any change by the NPC, an expiry or another editor makes it
stale. Errors: 409 `full` (the NPC already carries 5 open tasks; Create_Task and an assignment count them under the same
per-NPC lock), `no_clock` (a deadline before any saved game time), `stale_revision`; 400 `bad_kind`, `bad_text`,
`bad_due`, `bad_body`; 404 `not_found`. Gates as for the Schedule editor; every write takes a JSON object of at most
4 KiB. No model call.

Loading an earlier save keeps authored tasks: they are stored with `created_gamets` 0, because `<npc_tasks>` hides a task
created after the loaded game time and the editor's clock is the newest save, not the loaded one. A deadline and a close
by the editor still use the newest saved game time.

## Plan changes in the HUD

With `NPC_ROUTINES_NOTICES` on (default off), a flat game that lists `npc.schedules` and `context.quest_events` gets the
two newest sleep, work or meet entries NPCs changed themselves in the last ten real minutes, in the same
`authored_quest_notices` list as the AI quest news (`PlanNotices`, at most 4 in all). The game shows each once.

## Meetings with the player

CHIM 4 parity (chevo ScheduleManager, "Meetings with the player"), Fallout flavour. Off unless the global setting
`NPC_MEETINGS_ENABLED` is on; off means no `meet` offer, no meet entry sent to the game and so no move, and no meeting
lines in the prompt. Meetups between NPCs are not part of it.

- **Agreeing:** Set_Schedule `activity=meet`, a remembered place, `from_hour`, `to_hour` and `day`. The day becomes
  `once_day`, the game day of the request's game time (`gamets / 10,000,000`) plus one for tomorrow. A window that has
  already ended is refused. A new meeting replaces the NPC's old one and starts undecided.
- **In the game:** `NpcSchedules::forStatus()` sends an undecided meeting whose day has not passed with `once_day`. The
  flat game sends the NPC there in the window (client `docs/design/NPC-TASKS.md`). When the NPC is seen at the place
  the next context carries `schedule_arrival`; context admission stores it (`meeting_arrived_gamets`) for that row,
  revision and day only.
- **Outcome:** on each `forStatus()` and `<npc_tasks>` read, a meeting whose window ended is decided once in one
  transaction, guarded by its revision: `met` when the player spoke to the NPC (a player line whose context target is
  that NPC, by form id and plugin) inside the window in the reader's load ancestry, else `no_show` when the game reported
  arrival, else `npc_missed`. `meeting_outcome_gamets` is the window's end.
- **Prompt:** `<npc_tasks>` shows the agreed meeting until its window ends, then for one game day one first-person
  line: "I met {Player} at {place} as agreed", "I waited for {Player} at {place} but they never came" or "I could not
  get to {place} in time". Prompt only: no memory row, rumor or gossip.
- **Loads:** the first context of a load clears outcomes and arrivals after the loaded game time
  (`NpcSchedules::rewind`, beside `GameplayLearning::rewind`), so the meeting is sent and decided again.
- **Off-screen arrival** requires the flat client to resolve the NPC at the meeting marker. The server never
  converts elapsed travel into a receipt. Work stay counts remain local to the game.

## Automations

Settings → Tools → Automations reads GET /api/v1/edit/automations every four seconds while visible.
The latest unambiguous active load and its saved player identity are required. A different load at
the final check discards the result. Routines and open commitments retain the stored NPC form and
origin plugin regardless of roster membership. They are playthrough records, not checkpoint receipts.
The schedule list includes entries beyond the flat transport limit. Reading never expires a task.

Social visits use the player's saved ancestry and completed request evidence. The page excludes
private input and omits topics, dialogue and event payloads. A claim requires the current generation
and an unexpired execution lease. Stored progress alone cannot prove live movement or delivery.

On flat, Drop commitment confirms one open reminder. POST to the same route requires management
write access, the edit marker, the displayed ID, load digest, revision and explicit DROP confirmation.
The live quest read verifies the session and generation before locking. Under lock the server checks
the load, saved player, game clock and row revision including actor form and origin plugin. A drop
closes the reminder permanently. It cannot interrupt movement. Visits stay read-only.

Cancel routine uses the same confirmation route with CANCEL_ROUTINE and a separate revision digest.
It requires a saved flat v2 context with npc.schedules and a matching persisted actor identity.
The server rechecks the live load, then locks and verifies one activity, including its origin,
window, destination and row version. Removal is permanent. The game replaces its list on receiving
an updated schedule status. Travel or sleep already started can continue. A later entry beyond
the 32-entry limit can now enter the list. There is no execution or interruption receipt.

Edit place uses the same management route and loaded flat game as Edit hours. For an eligible
routine in the first 32 entries, send the string ID and load digest with `LIST_ROUTINE_PLACES`.
Choose from this NPC's remembered places. Send the returned `choice` with `REVIEW_ROUTINE_PLACE`.
Check the actor, current and proposed destinations, daily window and warning. Only an explicit
Save sends `EDIT_ROUTINE_PLACE` with that choice and the review's `expected` digest.

Changing a remembered destination requires a fresh choice and review. A successful edit advances
one revision and leaves the activity, hours and other routine intact. A changed revision can cause
another attempt on the same game day. After a lost reply, reload and check the saved routine before
editing again. Saving does not establish arrival or bed use.

## Errand scripts

On flat, enable NPC meetings, load an anchored save and open Settings → Tools → Automations.
Use an open commitment for an identified NPC with remembered places. Choose 2–12 steps,
including at least one travel leg. Add a second place to send the NPC back. Delay counts
game time only. Ask pauses until you choose Continue or Cancel in Automations.

Save stores one reusable sequence per commitment and player. Start once runs it from the
beginning. Arm waits for a later observation of the selected condition. Choose targeting the exact NPC,
observing that NPC alive, enabled, non-hostile and out of combat, or the morning (06–12) or
evening (18–24) game clock window. No missed window is backfilled. The script rearms after completion
with a full game day of cooldown. A matching snapshot can trigger it even if the target did
not change. Cancel stops the sequence and its trigger. Delete removes a stopped definition.
Closing the commitment removes the script from active use. Finishing a sequence never resolves
the commitment. An NPC may separately resolve the task through normal dialogue.

Wait for peace requires a later matching actor observation. It does not end combat.
On flat clients with game RPC, add a fixed line or Visit. Each occurrence waits for a separate
confirmation in Automations, including on recurring runs. **Visit moves the player to the NPC.**
Only the game's matching `done` for Visit or `sent` for a queued line advances that step.
Queue acceptance does not establish playback. These actions never stand in for schedule arrival.
A refusal leaves the step available for another explicit attempt. If the reply is uncertain or
the server stops after claiming a step, inspect the game and cancel before restarting. The server
never retries it. Cancellation cannot undo an action already sent. Older clients may refuse the
generation field. No unscoped fallback is sent.

Each travel leg uses a unique one-day meeting entry for up to three game hours. It can preempt
work and sleep. A pending meeting or another active errand for this actor blocks a start.
Every active script reserves room against the 32-entry budget. Ordinary schedules take priority.
Only a subsequent admitted context carrying that exact schedule number, revision and day in
the same load advances the leg. A clock reading older than a previous observation of this run gives no
arrival or continuation credit, even if that observation did not advance the step.
An expired commitment releases its slot and interrupts the run on context admission or in the
same transaction as a replacement start or arm. A rejected start leaves ownership unchanged.
No route estimate proves arrival.
The game receives changes on the next schedule list. Movement already underway can continue.

Polling preserves unsaved steps while the load, commitment, script and choices stay unchanged.
Saved progress survives page refreshes and server restarts within the same load. A changed session,
generation, player, commitment revision or remembered destination cannot resume old travel.
Review the current script and explicitly restart it. Remove any unavailable steps first.

## Not proven

- Nothing here has run against a live database or in game. Meetings and discovered-place travel were checked only on a
  disposable database.
- A routine reaches the game with its next context publication, not at once.
