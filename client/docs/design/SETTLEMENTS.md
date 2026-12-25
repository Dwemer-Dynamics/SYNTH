# Settlements: Send To Settlement and the settlement context

Source only. Nothing here was run in Fallout 4 or Fallout 4 VR.

## What the game provides (audit)

All forms are Fallout4.esm. The scripts are the vanilla PEX files in the pinned import set; their signatures were read
from the compiled scripts, and the property values from the `WorkshopParent` quest's script data in Fallout4.esm.

| What | Form or script | Used for |
| --- | --- | --- |
| `WorkshopParent` quest | `0002058E`, `WorkshopParentScript` | the vanilla Move |
| `AddActorToWorkshopPUBLIC(WorkshopNPCScript, WorkshopScript, Bool)` | `WorkshopParentScript` | moves a settler; it takes the edit lock and calls `AddActorToWorkshop`, which links the settler (`WorkshopItemKeyword`) and gives it a home marker. It does not assign a job. |
| `AddPermanentActorToWorkshopPUBLIC(Actor, Int workshopID, Bool bAutoAssign)` | `WorkshopParentScript` | moves a permanent actor (a companion) |
| `WorkshopAssignHomePermanentActor` | `WorkshopParentScript` property | marks a permanent actor |
| `DismissCompanion(Actor, Bool ShowLocationAssignmentListIfAvailable, Bool SuppressDismissMessage)` | `FollowersScript` (`Followers` quest `000289E4`) | dismisses a following companion without its settlement menu |
| `bAllowMove`, `GetWorkshopID()` | `WorkshopNPCScript` | the settler's own Move rule; where it lives |
| `OwnedByPlayer`, `GetWorkshopID()` | `WorkshopScript` (the workbench) | ownership |
| `LocTypeWorkshopSettlement` | keyword `00083C9A` | a settlement location |
| `WorkshopRefType` | location ref type `000234E9` | the location's workbench (a special reference) |
| `WorkshopItemKeyword` | keyword `00054BA6` | a settler's link to its workbench |
| `WorkshopPlayerOwnership` | actor value `0000033C` | ownership, on the workbench |
| ratings | `WorkshopRatingPopulation` `0012723E`, `WorkshopRatingHappiness` `00129157`, Food `00000331`, Water `00000332`, Safety `00000333`, Beds `00000334` | the `WorkshopRatings` array of `WorkshopParent`, on the workbench |

## Settlement context (`context.settlements.v1`, flat and VR)

- `SettlementScan` (`src/fallout/commonlib_settlements.hpp`) runs on the game thread inside the dialogue capture, at
  most every 20 seconds. It walks the loaded `BGSLocation` forms with the settlement keyword, takes each one's
  `WorkshopRefType` workbench and keeps those whose `WorkshopPlayerOwnership` is above 0, with their six ratings. It uses
  record data and virtual calls only (no address), so flat and VR share it.
- The context carries `settlements.owned` (up to 64, name and location) and, when the player's location or one of its
  parents is an owned settlement, `settlements.current` with population, happiness, food, water, defense (Safety) and
  beds. It is sent only after the init status granted `settlements`.
- An attack under way is not reported. No cheap flag exists: attacks are separate radiant quests started by the story
  manager, and the damage values say only that something is broken.

## Send To Settlement (`action.send_to_settlement`, flat only)

- The server names one owned settlement from the latest context; the action carries its `location`,
  `location_form_id` and `location_origin_plugin`, with no target.
- `FlatNpcAction` checks the location's plugin, its workbench and live ownership, and that the NPC does not live there
  already, then calls `SYNTHWait.SendToSettlementByFormIds(ticket, actor, workbench)`:
  - a permanent actor (a companion) moves by `AddPermanentActorToWorkshopPUBLIC` and, while following, is dismissed by
    `DismissCompanion(actor, False, True)`, as the dismiss-to-settlement dialogue does;
  - any other actor must be a `WorkshopNPCScript` settler with `bAllowMove`, and moves by `AddActorToWorkshopPUBLIC`,
    as the workshop menu's Move does. A unique NPC without the workshop script is refused.
- The script answers through `FinishedSettlementMove(ticket, outcome)`. Success is then confirmed from the game: the NPC's
  `WorkshopItemKeyword` link is the settlement's workbench. Refusals: `not_a_settlement`, `not_owned`, `already_there`,
  `not_a_settler`, `not_movable`, `blocked`.
- VR is not offered: the VR `SYNTHWait.pex` is a separate build of the order and NPC-action sections only, and
  `VrNpcAction` has no settlement branch. The function sits outside the copied NPC-action section on purpose.
- **`SYNTHWait.pex` must be rebuilt** for `SendToSettlementByFormIds`. An older PEX refuses the dispatch.

## Deferred

- Settler job assignment. `AddActorToWorkshopPUBLIC` leaves a moved settler unassigned, as the vanilla Move does.
  Assigning a job needs a chosen workshop object and `AssignActorToObjectPUBLIC`; choosing that object needs the
  workshop's resource lists, whose struct types (`WorkshopDataScript`) are not in the pinned import set and whose rules
  (crops per settler, one guard post each) live in the workshop scripts. It is not reliable without a game test.
