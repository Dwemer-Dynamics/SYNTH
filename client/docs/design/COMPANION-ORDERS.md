# Companion orders: Follow, Stop Following and Take a Seat

Source and off-game tests only. Nothing here was run in the game. The flat adapter exists but is off by
default: the capabilities are advertised only with `[Actions] CompanionOrders=true` and the updated
`SYNTH.esp` and `SYNTHWait.pex`.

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
  `action.order_verified`, flat only, and only when `IFalloutRuntime::orders_ready()` is true (default false).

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
- **Gating**: `FlatFalloutRuntime::orders_ready()` is true only when `SYNTH.esp` has the quest and every slot's
  packages and the natives are bound; the session adds `[Actions] CompanionOrders` (default `false`). VR keeps
  `unsupported_runtime` and never advertises the orders.

## Not done

1. In-game acceptance: Follow through load doors and combat, Stop, a Sit and a stood-up Sit, save/load mid-order,
   workshop settlers, and foreign followers.
2. VR: no adapter, no capability.

## Tests

`tests/actions` (`order_action_cases.hpp`): capability gating, reply binding, preparation refusals, receipts,
seat cooldown and the ground and wait fallback. `scripts/verify_protocol.py` covers the new schema and fixtures.
