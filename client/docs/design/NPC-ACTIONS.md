# NPC actions: Come Closer, Move To, Surrender, Return Home, Sleep, Make Follower, Pick Up Item

The server names one of these actions on an NPC's reply (managers/ActionsManager); the flat game applies it through
one owned `SYNTHWait` Papyrus call and reports what it saw. Read Aloud (`ReadBook`) is the server's own action and never
reaches the game (`server/managers/ReadingManager`).

Source: `src/client/npc_action.hpp` (engine-free checks), `src/fallout/flat/flat_npc_action.hpp` (adapter),
`papyrus/Source/SYNTHWait.psc` (`CurrentNpcAction`, `FinishedNpcAction` and one function per action).

## What each action does

| Action | Wire name | In game | Counted as done when |
| --- | --- | --- | --- |
| Come Closer | `come_closer` | The calm NPC walks up to the player (`PathToReference`). | The walk ended and the NPC is within 400 units. Already within 200: done at once. |
| Move To | `move_to` | The calm NPC walks up to one named NPC within 1024 units in the same cell or worldspace (`PathToReference`). Never the player (that is Come Closer). | The walk ended and the NPC is within 400 units of the target. Already within 200: done at once. Gone, dead or hostile target: `target_unavailable`; too far: `out_of_reach`. |
| Surrender | `surrender` | The fighting NPC stops combat and its Aggression becomes Unaggressive (0): it never starts a fight again but still defends itself. Off by default (Action Editor turns it on), because the change is permanent. | The NPC is out of combat. |
| Return Home | `return_home` | The calm NPC walks to its editor location's marker, then its own AI takes over. | It set off. Arrival is not observed. No marker: refused. |
| Sleep | `sleep` | The calm NPC uses the nearest free bed within 2048 units in its cell. | The NPC is lying down or sleeping. No bed: refused. |
| Make Follower | `make_follower` | The game's own recruitment (`Followers` quest `SetCompanion`). Only NPCs with the companion script can join. | The NPC is the player's teammate. |
| Pick Up Item | `pickup_item` | The NPC walks to the exact observed world item (`RefID:Name`) and takes it. | The item left the world for the NPC's inventory. |
| Go To Place | `go_to_place` | The calm NPC walks to a place it remembers (see [NPC-TASKS.md](NPC-TASKS.md)). | It set off, or it is already within 1024 units. |

Common rules: the NPC is the addressed, live, non-player actor of the captured scene; an action carries no target and no
argument (Pick Up Item only its `item`; Move To only its target, a captured live NPC that is not hostile); a calm action refuses an NPC in combat or hostile, Surrender refuses one that is
not fighting; a NPC that SYNTH holds in Wait is refused until the wait is released (not Surrender or Pick Up). One NPC
action runs at a time. The receipt is the ordinary action result with the observed sentence as its detail.

## Interact Recipe

`interact_recipe` (`FlatInteractRecipe`) answers a described wheel action. It restores the NPC's Health or crippled limbs
(`heal`, `restore_limbs`, via `ActorValueOwner::RestoreActorValue`) or lowers Rads (`cure_rads`, via `ModActorValue`
on `kDamage`) and needs no Papyrus call. It reads each value before and after, and its detail lists one outcome per step
(protocol/v2/README.md, "Interact Recipe"). An NPC in combat may be treated; a hostile, dead or unloaded one is refused.
Not run in game yet.

## Runtimes

Flat runs all of them. VR 1.2.72 runs Come Closer, Move To, Surrender, Return Home, Make Follower, Pick Up Item and
Go To Place through `VrNpcAction` (client/src/fallout/vr/VrNpcAction.h): the same SYNTHWait calls, compiled into the VR
controller script, and only native reads whose pinned VR address IDs are checked at load (303410, 996227,
422985, 691815, 1573164, 1148686, 967277, 1376557, 548587). VR lists the seven together once that check and the
natives pass. Sleep (no VR bed scan) and Take Held Item (no VR held item) stay flat-only: VR never lists them, its
adapter answers `unsupported_runtime`, and the server refuses a VR `action.sleep`. Interact Recipe is flat-only too. No new `SYNTH.esp` record is needed:
every call uses vanilla scripts by name. Implemented, headset proof pending.

## Not proven

- Nothing here has run in game. `SYNTHWait.pex` must be rebuilt with these functions (Move To adds
  `MoveToActorByFormIds`) before the actions can work.
- A bed is a furniture whose marker allows lying down (animation bit `0x2`); this bit is unverified in the Creation Kit.
- `Game.GetAggressionAV`, `StopCombatAlarm` and calling `SetCompanion` by name on quest `0x000289E4` are not compiled yet.
- Pick Up Item uses the engine's own activation, so ownership and theft follow the game. It does not yet send the full
  before/after inventory receipt that [PICKUP-ACTION.md](PICKUP-ACTION.md) designs.
