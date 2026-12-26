# Companion orders: Follow, Stop Following, Take a Seat and Set Pace

Source and off-game tests only. Nothing here was run in the game. Both runtime adapters default to
enabled (`[Actions] CompanionOrders=true`); the capabilities are advertised only when `[Actions] CompanionOrders=true`
and the updated `SYNTH.esp` and `SYNTHWait.pex` are present.

## Audit against Wait (before this change)

| Action | Server | Client | Protocol |
| --- | --- | --- | --- |
| `wait_here`, `release_wait` | typed intent, owner check, JEV hand-off, physical-receipt memory | `wait_action.hpp`, `flat_wait_package.hpp` (owned quest, aliases 0-255, 90 s lease, Release verified) | `wait-action.schema.json`, fixtures |
| `follow` (targeted) | legacy catalogue row, resolves a captured target | no capability, never executed | closed v1 enum only |
| `follow_player`, `stop_following`, `take_a_seat` | catalogue rows (`FollowPlayer`, `StopFollowing`, `TakeASeat`) with free-text parameters and no validation | none: not advertised, not executed | closed v1 enum only |
| conversation approach | n/a | original Follow template and 8 approach aliases, used only to walk an NPC to the player | n/a |

The names existed in the catalogue and schema enum, but no client could apply them, so they were never
negotiated. The approach quest is conversation-owned (bounded, listener alias), so it is not reused as an order.

## What this change adds

- **Applied by the game.** The server names the order and nothing else. `prepare_order_action` accepts no
  target and no arguments; the runtime adapter (`RuntimeActionName::follow_player`, `stop_following`,
  `take_a_seat`) owns every package, alias and seat.
- **Bound to the exact reply line.** The action carries `reply_line_id`. `OrderReplyBinding`
  (`src/client/order_action.hpp`) records each accepted NPC dialogue line and claims it once, only for the same
  speaker, request, turn and a live cancellation token. A missing, replayed, cancelled or mismatched reply drops
  the order. The replay guard that protects Wait also covers orders.
- **Verified receipt.** `RuntimeOrderObservation` must show an owned game package (Follow, Sit with a seat) or no
  owned package (Stop). `verified_order_result` emits `synth.action.order.result.v1`, at most 1024 bytes.
- **Release.** `stop_following` releases only SYNTH's own order and does not dismiss a native follower.
- **Unreachable seat cooldown.** `SeatOrderWatch` (`src/fallout/seat_order.hpp`) ports the CHIM 4 Sit supervision:
  no-progress, walk-timeout and arrived-but-not-seated retry the next seat; after three seats the NPC sits on the
  ground, then waits. A seat that could not be reached is skipped for ten minutes; an occupied seat is retried
  later. It takes copied observations and an injected clock.
- **Capabilities.** `action.follow_player`, `action.stop_following`, `action.take_a_seat` and
  `action.set_pace` and `action.order_verified` require a ready adapter.

Paired server change: `server/docs/COMPANION-ORDERS.md`.

## Flat adapter

- **Records** (`plugin/build_gameplay.py`, new range, earlier records unchanged): quest `SYNTH_OrderOwnership`
  (`0xC00`) with 4 slots. Per slot: alias `OrderFollow<n>` (package `SYNTH_OrderFollow<n>`, `0xC10+n`), alias
  `OrderSit<n>` (package `SYNTH_OrderSit<n>`, `0xC20+n`) and alias `OrderSeat<n>` (the seat). Separate follow and
  sit aliases replace a mode global, so no package needs a condition.
  - Follow uses SYNTH's own Follow template (`0xB20`) with the player as a specific reference
    (`PTDA 0, 0x14`, as vanilla follow packages target the player), and no end condition.
  - Sit uses the Fallout4.esm `Sit` template (`0x00003896`). Its public inputs were read from the master:
    0 Sit Target, 1 ActualSeconds, 2 StopMovement, 4 Eat?, 6 Food Object, 8 Create Fake Food?. The package
    copies the vanilla instance `DN024_RaiderSit01` (`0x000D39FB`) byte for byte except its name, owner quest,
    target alias and schedule month (0 means Any in record version 131).
- **Papyrus** (`SYNTHWait.psc`): `OrderByFormIds(ticket, mode, slot, actorId, seatId)` (0 follow, 1 sit,
  2 release) fills or clears one slot's aliases, never another actor's slot, and reports through
  `CurrentOrder`, `FinishedOrder` and `ObservedOrder`. `ResetOrdersByFormId` clears every order alias.
  **`SYNTHWait.pex` must be rebuilt** (`plugin/build_wait_script.py`); the source bound is now 48 KiB.
- **Native** (`src/fallout/flat/flat_order_action.hpp`): one script call in flight, 4 slots, one per NPC.
  - Follow succeeds once the slot's own Follow package is the NPC's running package.
  - Take a Seat picks the nearest furniture in the NPC's cell within 1500 units that carries a Fallout4.esm sit
    keyword (`AnimFurnChairSitAnims`, `AnimFurnBarStool`, `AnimFurnCouch`) and not `IsSleepFurniture`, and that
    `SeatOrderWatch` has not skipped. The script refuses a seat in use. It succeeds once the slot's Sit package
    runs and the NPC is sitting. `SeatOrderWatch` retries the next seat and ends the order after its duration,
    when the player leaves the area, or when no seat is left. The ground and wait fallbacks are not authored, so
    the order ends instead.
  - Stop Following clears only SYNTH's aliases and succeeds once no SYNTH order package runs. It never calls
    `SetCompanion` and never touches the vanilla Followers quest.
  - A new session or a load forgets every order and clears all order aliases first, so a save made mid-order
    does not keep the order. This reset runs even with the setting off.
- **Set Pace** (A82-5, CHIM 4 `SetPaceAction` / `FollowPace`). `set_pace` carries exactly `{"pace"}`: `walk`,
  `jog`, `run` or `default`.
  - Records: per slot three more Follow packages, `SYNTH_OrderFollowWalk<n>` (`0xC30+n`), `SYNTH_OrderFollowJog<n>`
    (`0xC34+n`) and `SYNTH_OrderFollowRun<n>` (`0xC38+n`), each a copy of `SYNTH_OrderFollow<n>` with only the
    preferred speed set. Aliases 12-23 (`OrderFollowWalk<n>`, `OrderFollowJog<n>`, `OrderFollowRun<n>`) hold them.
  - PKDT byte 6 is the preferred speed (CommonLibF4 `PACKAGE_DATA::maxSpeed`). Fallout4.esm uses 0 walk, 1 jog and
    2 run (for example `RECampLC01JulesPostSandboxWalk` 0, `REObjectKMK02TravelAndGuardObjectJog` 1,
    `RECampLC01JulesPostSandboxRun` 2). The general flag `0x2000` (Preferred Speed) makes the engine use it, as in
    those records; without it 2310 master packages carry 2 and still move at their own speed.
  - Papyrus mode 3 (`seatId` carries the pace: 0 default, 1 walk, 2 jog, 3 run) moves the NPC from the slot's
    follow alias to that pace's alias, only while this slot's Follow order holds the NPC, and never touches another
    slot. If the pace alias refuses the NPC, the plain follow alias takes it back. Follow, Sit and release clear
    every pace alias, so a pace never outlives its order. `ResetOrdersByFormId` clears all 24 aliases.
  - Native: only a confirmed Follow order in the NPC's own slot takes a pace. Detail prefixes: `no_follow_order`
    (no confirmed Follow), `unchanged` (already at that pace), `records_missing` (old `SYNTH.esp`). Success
    (`pace_set`) is the slot's pace package running; the receipt adds `pace`. A refused, expired or cancelled pace
    change puts the Follow order back at the default pace rather than ending it.
- **Follow an actor** ("Follow Nick", CHIM 4 `FollowActorAction`). `follow` carries one captured `target` and empty
  arguments; the server sends a player target as `follow_player`.
  - Records: per slot one more Follow package, `SYNTH_OrderFollowActor<n>` (`0xC40+n`), a copy of
    `SYNTH_OrderFollow<n>` whose target is the slot's `OrderFollowTarget<n>` alias (`PTDA 4, 28+n`) instead of the
    player. Aliases 24-27 (`OrderFollowActor<n>`, the package) and 28-31 (`OrderFollowTarget<n>`, any reference) hold
    the NPC and the actor it follows. Earlier records and aliases 0-23 are byte-identical.
  - Papyrus mode 4 (`seatId` carries the actor) refuses a dead or disabled actor, the NPC itself and the player, clears
    the slot's other aliases and fills both. Every other mode clears both; `ResetOrdersByFormId` clears all 32 aliases.
  - Native: `prepare_order_action` needs the target captured, alive, enabled, not hostile and within 1024 units of the
    NPC. The adapter checks it again live (same cell or worldspace, loaded). Refusals start with
    `target_unavailable` or `records_missing` (an older `SYNTH.esp`; the other orders keep working). Success is the
    slot's follow-actor package running; the receipt adds `follows_actor` and `target`. The order is released when the
    actor dies, is disabled or is deleted. Set Pace refuses it (`no_follow_order`).
  - `action.follow` is listed last in the manifest, so a full manifest drops it first.
- **Gating**: `FlatFalloutRuntime::orders_ready()` is true only when `SYNTH.esp` has the quest and every slot's
  packages (including the pace packages) and the natives are bound; the session adds `[Actions] CompanionOrders` (default `true`). VR also requires `dialogue.native_turn`, the owned turn acknowledgement and exact listed action.
- **VR 1.2.72** uses the same four slots. It checks the VR mappings and typed records, binds the three order
  callbacks and requires a successful reset with all 32 aliases independently observed empty. If this takes
  longer than two seconds, dialogue starts without orders for that session. A late script cannot grant orders.
  Settings reload revokes the old ticket immediately. A stack past its last ownership check may finish
  writing before its terminal callback. Reset waits for that callback even across repeated reloads.
  Without it, orders stay unavailable. Failed releases back off per slot while other slots take turns.
  Before success the game checks the exact slot aliases and active package. Stop checks both run-once and
  regular packages and leaves other roles alone. Seat selection inspects up to 512 cell references.
- **Build** the VR controller with `python plugin/build_wait_script.py --vr --compiler <Caprica.exe> --imports <imports>`.
  It compiles the order section alone into `out/vr-orders`. Build the flat controller separately without
  `--vr`. The packager verifies the matching source and provenance. Wait Here and Release Wait remain flat-only.

## Enter and Exit Power Armor

`enter_power_armor` and `exit_power_armor` send the player's companion into a nearby power armor frame, or out
of its power armor. They carry no target and no arguments, ride the exact reply line like every order, and are never group
orders. `src/fallout/power_armor_order.hpp` applies them on flat and VR.

- **The call.** The game's own Papyrus native `Actor.SwitchToPowerArmor(ObjectReference)` (present in the Fallout 4
  `Actor` script), dispatched on the NPC's script object with `DispatchMethodCall`. Exit passes `None`. No SYNTH.esp
  record or SYNTHWait function is added, so `SYNTHWait.pex` needs no rebuild for this order. CommonLibF4 has no native
  enter or exit function (only `PowerArmor::ActorInPowerArmor`).
- **The frame.** Enter takes, in order: the frame under the player's crosshair (flat only, `FlatPickedReference`), within
  3000 units in the NPC's area; else the nearest frame in the NPC's cell within 1500 units. A frame is furniture with the
  Fallout4.esm keyword `FurnitureTypePowerArmor` (`0x03430B`; 52 Fallout4.esm furniture records carry it), enabled,
  not deleted, not picked by another running power armor order, and unowned. A frame the player owns (owner base
  `0x00000007`) counts only when the player looks at it; a frame owned by any other NPC or faction is never taken. VR
  inspects up to 512 cell references, like Take a Seat.
- **Eligibility.** `prepare_order_action` needs the captured NPC to be the player's teammate and in the opposite state
  (`in_power_armor` false for Enter, true for Exit). The adapter checks again live: loaded, alive, not in combat or a scene.
- **Receipt.** Success is the game's `ActorInPowerArmor` matching the order, polled until the order's deadline. The
  receipt adds `in_power_armor` and `frame` (`0x00000000` on exit); `owned_package` and `seat` stay `0x00000000`.
- **Refusals** (detail prefixes the server turns into the NPC's message): `not_companion`, `already_in_power_armor`,
  `not_in_power_armor`, `npc_busy`, `no_frame`, `frame_unreached` (timed out walking or entering), `still_in_power_armor`.
- **Capabilities.** `action.enter_power_armor` and `action.exit_power_armor`, listed after the extended orders, with the
  same `orders_ready` gate (`[Actions] CompanionOrders=true`). VR also needs `vr_order_ready` as every VR order does,
  plus a runtime check that VR Address Library IDs 1176757 (`ActorInPowerArmor`) and 1323437 (`TESObjectREFR::GetOwner`)
  are mapped; otherwise each order answers `unsupported_runtime`.
- **Not done.** No in-game run on flat or VR. Naming a frame is not offered: every frame shares one display name.
  Whether the game marks a parked frame as player-owned is unverified. `Actor.SwitchToPowerArmor(None)` exiting is from
  the Creation Kit contract, not observed.

## Group orders

The server's `GROUP_ORDER_COMMANDS` (default off) sends one order per member (2 to 5) on the addressed NPC's
first reply line. Each action carries `"group": true` (Follow, Stop Following and Take a Seat only; the decoder
refuses it elsewhere).

- **Binding.** `OrderReplyBinding::claim` accepts an actor other than the line's speaker only for a group order on
  the same request, turn and live token. Each member is claimed once per line, at most 5, and a line never carries
  both a single order and group orders.
- **Live check.** Every member is checked again before dispatch: `prepare_order_action` needs it captured, alive,
  enabled, out of combat and not hostile, and the runtime adapter checks it is loaded and live on the game thread.
- **Late members.** Each order has its own receipt. A member that misses its deadline or finds every order slot in
  use (4 slots) is reported as timed out or unavailable, never as success.
- **Defaults.** `[Actions] CompanionOrders=true` enables the order capabilities when the updated plugin records are loaded; set `false` to disable them.

## Not done

1. In-game acceptance: Follow through load doors and combat, Stop, a Sit and a stood-up Sit, save/load mid-order,
   workshop settlers, and foreign followers; Set Pace walk, jog, run and default on a held Follow order.
2. `SYNTHWait.pex` must be rebuilt for modes 3 and 4 and the 32-alias reset (it already needs a rebuild after #516
   and #518). `SYNTH.esp` must be regenerated for the pace and follow-actor packages.
3. In-game: Follow an actor through a load door, the actor dying or leaving, and a Stop.
4. VR headset acceptance including script registration, alias reset and foreign follower preservation.

## Tests

`tests/actions` (`order_action_cases.hpp`): capability gating, reply binding, preparation refusals, receipts,
seat cooldown and the ground and wait fallback. The flat capability list now includes `action.set_pace`. `scripts/verify_protocol.py` covers the new schema and fixtures.
