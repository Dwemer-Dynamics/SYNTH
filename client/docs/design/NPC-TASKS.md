# NPC tasks, places and daily routines

An NPC can take on a task in conversation, remember places, walk back to one and keep a daily routine. The server owns
all of it (`server/managers/NpcTaskManager`); the flat game only walks the NPC somewhere or puts it to bed.

Source: `src/client/npc_action.hpp` (Go To Place checks), `src/client/npc_schedule.hpp` (routine book and executor),
`src/fallout/flat/flat_npc_action.hpp` (adapter, game clock), `src/client/context_publication.hpp` (capability and the
list from each accepted context).

## What the player sees

| In conversation | What happens |
| --- | --- |
| "Meet me at the Dugout Inn tonight." "I'll be there." | The NPC takes on a task (Create_Task). It sees its open tasks in every later prompt, with the game hours left. |
| "Did you find the part?" "Yes, here it is." | The NPC closes the task as done, failed or given up (Resolve_Task). A task past its deadline closes as ran out of time. |
| "Remember this place as home." | The NPC remembers the current game location under that name (Remember_Place). |
| "Go back home." | The NPC walks to that location's marker (Go_To_Place, flat). |
| "Sleep at home from 22 to 6." / "Work at the bar from 8 to 18." | The NPC keeps that routine every game day (Set_Schedule). |

Each server action leaves one receipt that the NPC sees in its next prompt. Nothing here changes the save: tasks, places
and routines are the playthrough's rows on the server, and stopping SYNTH stops the routines.

## Go To Place

`action.go_to_place` (flat only) carries exactly `location` (the NPC's name for the place), `location_form_id` (the
place's BGSLocation) and `location_origin_plugin`. The adapter refuses a form the named plugin does not define or a
location without a world marker. An NPC within 1024 units of the marker is already there; otherwise it walks there
through the same owned `SYNTHWait.ReturnHomeByFormIds` call as Return Home, and success is setting off. The calm, wait
and one-at-a-time rules of [NPC-ACTIONS.md](NPC-ACTIONS.md) apply.

## Daily routines

The flat client lists `npc.schedules`. Every `context_accepted` status then carries `npc_schedules`, the playthrough's
whole list (at most 32): per NPC one sleep and one work entry, a window of game minutes (it may cross midnight) and, for
work and optionally for sleep, a place. `NpcScheduleBook` keeps the newest list for the generation it arrived in; a load
drops it until the next context of the new generation.

On the game thread, at most once a second and never in a menu, the book reads the game clock (`GameHour` and whole
`GameDaysPassed`, the day of the server's game time) and acts on one running entry:

- **Work:** Go To Place to the entry's place, again every 90 seconds while the window runs, so an NPC that wandered off
  is sent back. An NPC already there can take a temporary work hold.
- **Sleep:** the nearest free bed (the Sleep action). With a place, sleep waits until the NPC is within 2048 units of it
  and sends it there first. Once the NPC is asleep the night is done.

Requests carry action ids starting `schedule:` and a 20 second deadline. A companion travelling with the player keeps no
routine. An NPC that is not loaded, in combat, in a scene or held in Wait is skipped and tried again later. Nothing is
reported to the server. At the end of a window the NPC's own AI takes over again.

## Meetings with the player

With the server setting `NPC_MEETINGS_ENABLED` on (off by default), "meet me at the Dugout Inn tomorrow at noon" becomes a
`meet` entry with a place and `once_day`. The book runs it like work, but only on that game day, and while it runs the
NPC's sleep and work entries are skipped (action ids start `schedule:meet:`):

- **NPC loaded:** Go To Place walks it there. A loaded NPC is never moved by `MoveTo`.
- **NPC unloaded:** the scheduler can read the reference at the remembered marker when both are unloaded.
  A private package can request movement. Setting off and elapsed time cannot prove arrival.
- **Arrival:** the first time the game finds the NPC within 1024 units of the marker in the window, the next accepted
  context carries `schedule_arrival` (`schedule_id`, `revision`, `day`) once. The server keeps it as evidence that the NPC
  came (`no_show` when the player did not talk to it there).

## Runtimes

Flat only. VR lists neither `action.go_to_place` nor `npc.schedules`; the VR adapter answers `unsupported_runtime` if
Go To Place arrives, and the server refuses a VR event that lists `npc.schedules`. Loaded Go To Place reuses Return Home's walk. The legacy meeting move script is no longer called by schedules.

## Offscreen routes and work

One flat schedule at a time can use the private schedule quest (local B50). Both references must
be unloaded in the same cell or exterior worldspace. The NPC must have a readable AI package,
no foreign quest alias, scene, companion order, conversation, Wait or combat. A Follow procedure
(B51) targets the exact location marker alias. The game chooses the path. A trip ends after 120 real
seconds at most. Only a physical sample inside the 1024-unit radius admits a separate work Sandbox
(B52), allowing nearby idle markers, sitting and wandering within 256 units of package start.
A meeting never requests Sandbox. Neither package supplies arrival evidence.

The game thread checks alias identity and active package after a five-second startup allowance.
An interrupted phase cannot reinstall itself in that occurrence. A menu, lost eligibility, loaded
return, schedule replacement or end cancels ownership. The controller drains the writer, clears
only its own aliases and reevaluates the former actor. An unanswered script blocks reuse.
Loaded walking and Wait must wait for release. Missing records leave unloaded samples read-only.

## Offscreen estimates and owned work holds

Flat work and meeting windows can start a local travel estimate when both references are unloaded
in the same cell or exterior worldspace. Budget one game minute per 1024 units beyond the arrival
radius, rounded up. This is a straight-line estimate, without navmesh or time-scale information.
Each game minute advances a local trip. After the final rounded step, the flat log counts simulated
minutes on site across the roster. Neither total proves arrival. Changed coordinates or marker restart
the trip. Lost eligibility, rewind, override, replacement or loading a save clears it.
When the actor loads away from a projected stop, the scheduler can shorten a successful walk's
90-second interval. The normal 15-second action delay, failure backoff and ownership checks still apply.
Only the actual position can trigger a work hold or meeting receipt. No reference is teleported.

Once per work occurrence, a loaded actor sampled at its marker can take a free SYNTH Wait slot.
The schedule owns a separate cancellation token. It cannot renew a player's Wait or issue Release Wait.
Only the matching lease with current alias, active package and stopped position counts as a verified hold.
The log distinguishes acquisition from a hold sampled through work end for at least one game minute.
A sample gap disqualifies that interval. Departure, unload, interruption, replacement or end revokes
the lease. The first verification must arrive within 20 seconds. Each subsequent matching physical
check refreshes the same slot's 90-second unpaused timeout. A lost or expired hold is never reinstalled
during that occurrence. Player Wait timeouts and cleanup are unchanged.

## Work stays and visit evidence

The game samples position once a second and at game-minute changes. The actor and location must resolve
under their recorded plugins on the current playthrough. The same cell or exterior worldspace and a
distance of at most 1024 units are required. The normal combat, scene, companion and Wait exclusions apply.
Samples record reference positions only. They establish neither a witnessed encounter nor continuous AI activity.

A work stay requires the same marker from the first minute through a check at the end boundary, including
overnight. A missed minute, failed check, meeting override, changed target, load or departure breaks the stay.
Walking can resume on re-entry. A partial stay earns no full-window credit. The flat log counts completed
stays once per occurrence. Only meeting arrivals use the server receipt. No simulated trip produces evidence.

## Not proven

- Nothing here has run in game or against a live server.
- A routine reaches the game with its next context publication, not at once.
- The walk is `PathToReference`; after arrival the NPC's own packages may move it again. Work brings it back every 90
  seconds when eligible. The bounded Wait holds position and supplies no sandbox activities.
- Sleeping in a bed relies on the same unverified bed marker bit as [NPC-ACTIONS.md](NPC-ACTIONS.md).
- Unloaded reference positions and clock sampling through menus and cell transitions still need game checks.
- A loaded NPC far from the place walks the whole way and may not arrive inside the window.
