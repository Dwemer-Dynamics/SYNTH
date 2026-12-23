# Background Life (game side)

Background Life lets chosen NPCs live their own day while the player is elsewhere (CHIM 4 parity: CHIM_4's
`docs/design/background-life.md`, phase 1). The server keeps the roster and decides who is on it
(`server/managers/BglManager/README.md`). The game answers where those NPCs are (P28) and shows the letters they write
to the player (P30). There is no package watcher or co-save roster.

## Flat menu

Open Background Life to see enrolled NPCs. Choose a name and form ID to read the latest activity.
Use the Roster and History tabs to switch views. Load more appends up to ten older entries at a time. Escape returns to the roster, then the launcher.
When the latest acknowledged game snapshot includes a matching NPC and a combat flag, the roster shows
whether the NPC was in combat at capture time. This may be an older observation. Missing observations
leave the state blank. Refresh clears the previous observations while it reads the current view again. The roster cannot start an activity.

When you open Background Life from an NPC wheel, choose **Wheel NPC profile** to manage
the original wheel NPC. Selecting another NPC in History does not change this target.
When available, the Profile opens on the Background Life switch. Change it deliberately,
then reopen Background Life to refresh the roster.

With dashboard access, choose **Open on server** from Roster or **Open history on server**
from History. The menu closes and your browser opens the corresponding dashboard page.
History opens without an NPC filter.

The flat client retains the actor handle and history revision for this opening. The browser selects
a displayed slot. Closing the menu or changing the loaded context retires outstanding reads.
The VR client does not offer this page.

## Private position fixture

Only a flat test build with `SYNTH_WITH_F4SE`, no `SYNTH_WITH_F4SEVR` and `SYNTH_FLAT_POSITION_FIXTURE=1`
registers `actors.positions.snapshot`. Normal flat and VR builds recognize the wire spelling but omit it from
`session.info` and return `method_unavailable`. The fixture still needs the granted game RPC channel.
Listing the method does not open reads. The active session admits them only on stable world frames outside
menus, chat and control. Withdrawal invalidates queued work even if the same session resumes.

The game thread checks the session, generation, playthrough and latest acknowledged context request and sequence.
A transition or newer pending context invalidates the read. Ask for 1–20 distinct placed NPC references.
Exclude zero, the player and dynamic FF forms. Match the reference file's plugin exactly (up to 255 UTF-8 bytes).
Legacy reads can fall back to the base plugin and accept the player. Neither behavior applies here.
Each target must yield one sample or one missing index. Never truncate. The complete request must fit 1,024 bytes
and the reply 16,384 bytes. No sample clock, visible pin or permission to disclose a place follows from this read.

## Vendor chest samples

For a current Background Life conversation the server may request the two participants' vendor stacks.
Flat resolves each loaded, living actor and checks its active vendor faction against effective membership.
Only that faction's existing merchant container is sampled under the bounded inventory read. Its contents
may be shared or filtered by barter. Never use carried inventory, initialize a chest or infer a selling price.
A missing stack says nothing about availability. Ordinary position reads do no inventory work.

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
- **The player** (`0x00000014`, `Fallout4.esm`) is answered like an NPC: the server's Background Life map (P32) asks for it
  alone to draw where the player is. It is never stored.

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

## Game call `bgl.letter.deliver`: the courier (flat only)

The server's `bgl-letters` worker hands over one letter per call (CHIM_4's `bgl.letter.queue` and `bgl.letter.status` in one
method; `protocol/v2/README.md`, "Game RPC").

- **Params:** `playthrough_id`, `letter_id` (positive) and `mode`. `deliver` also takes `from_name` (1 to 128 characters),
  `title` (1 to 120) and `body` (1 to 4000 characters, 8000 bytes); `status` takes none of them.
- **Answer:** `{"playthrough_id", "letter_id", "state"}`: `queued` until the courier's box was shown, `delivered` after
  it, `read` once the player opened the letter, and `unknown` (status only) for a letter this load does not hold. A
  letter already held is never kept or shown twice. No save loaded or another playthrough is `failed`; 16 unread letters
  held is `busy`.

Fallout 4 has no vanilla courier quest and no note item whose text can be set, so nothing is placed: the game's own message
box (`fallout/commonlib_message_box.hpp`, flat only) is the courier.

1. The letter waits in `BglLetterInbox` until the player has been out of combat and every menu (SYNTH's windows included)
   for 5 seconds, and never in the frame the save-rollback question opens.
2. The box says "A courier hands you a letter from <sender>." with the title: **Read** or **Later**. Showing it makes the
   letter `delivered`. Later offers it again after 10 real minutes, three offers at most.
3. Read opens the letter in pages of at most 900 bytes (cut at a space or line break, never inside a UTF-8 character):
   **Next** and **Close**. The first page makes it `read`.
4. A load, new game or main menu forgets every letter; the server delivers again what the loaded save did not see
   delivered.

Code: `src/features/bgl/BglLetterInbox.{h,cpp}` (engine-free: the letters, the settle timer, the pages and the answers),
`src/net/game_rpc_reads.hpp` (the method, answered on the channel thread without the game thread), and
`src/flat/plugin_entry.cpp` (binds the playthrough and generation every frame and shows the boxes).

## Game call `bgl.letter.collect`: the courier's fee (flat only)

The server's `bgl-letters` worker asks for the caps of a letter the player wrote, only while its `BGL_COURIER_FEE` is set.

- **Params:** `playthrough_id`, `errand_generation`, `letter_id`, `mode` (`ask` or `release`), `to_name`, `fee` (1 to 10000).
- **Answer:** the three ids, `state` (`waiting`, `paid`, `free`, `declined`, `unknown`) and `charged` (0 unless `paid`).
- `features/bgl/BglCourierFees` keeps the question until the player has been out of combat and every menu for 5 seconds. The
  box then names the caps: **Pay** or **Don't send**. A player who carries less is asked for what they have; one who carries
  none sends it free.
- The next clear frame takes the caps (`fallout/flat/FlatCourierFee`): only the live currency object the confirmed caps
  transfer accepts, from the player's largest stack, never more than the box named. The inventory is read before and after. A
  difference it cannot verify answers `unknown` and stops all caps deals for that game run.
- A letter is charged at most once per load. A load forgets every fee, together with the caps it took. `release` ends an
  unanswered question as `free`; a charge that is running keeps its outcome.

## Drive mode and the caps economy (server only)

P31's drive mode, jobs, merchants and off-screen caps run on the server alone (`server/managers/BglManager/README.md`, "Drive
mode"). The game is asked nothing new: no package moves an unloaded NPC, and no caps or items move in the game. A merchant's
deal with the player goes through the existing Barter action and its confirmation box.

## The map page (server only)

P32's map (`server/managers/BglManager/README.md`, "Map") draws the server's position samples and the player's position
from `actors.positions`. Nothing else is asked of the game.

**Local map capture: not ported.** CHIM_4 saves the game's local map of a town while the player looks at it, copying the
local map render target. The pinned flat CommonLibF4 names neither the local map camera nor which of the renderer's
render targets is the local map, so a capture needs engine offsets that have not been checked in game; a wrong or missing
one crashes the game. It stays out, flat and VR, until those addresses are found and verified in game (and in the VR
address library for VR).

## VR

VR never registers or lists `actors.positions`, `bgl.letter.deliver` or `bgl.letter.collect`. The reads involved have not been checked against the VR address library,
and a missing address crashes the game, so the method stays off there until that is confirmed. The courier needs the
message box, which is flat only until its VR address is verified in a headset.

## Not proven

Built only. Nothing has run in game: that `actors.positions` answers in time for 20 NPCs, that an unloaded NPC's cell and
coordinates follow its off-screen movement, and that the courier's message box shows a 900-byte page in full are untested.
