# ActionsManager

Model-named actions that the game applies. It holds `CompanionOrders` and the optional `TwoStepActions` resolver.

## VR equipment

For VR 1.2.72, `ActionEligibility::vrEquipmentAvailable` checks the full v2 capability
set before acknowledging single-actor inventory receipts. Gear still requires native
verification. This does not enable orders, transfers, consumption or gifts.

## CompanionOrders

`FollowPlayer`, `StopFollowing`, `TakeASeat` and `SetPace` become typed `follow_player`, `stop_following`,
`take_a_seat` and `set_pace` actions. The server names the order (Set Pace also one closed pace, offered only while
the NPC holds a SYNTH Follow order) and binds it to the NPC's own first reply line; the game applies it. See `docs/COMPANION-ORDERS.md` for the contract.
With `GROUP_ORDER_COMMANDS` (off by default), "You two, take a seat" gives one order per eligible NPC (2 to 5), each riding the addressed NPC's first reply line with `"group": true`.

## FollowActorOrder

`Follow` ("Follow Nick") becomes a typed `follow` order with one captured `target`: the addressed NPC follows that
actor. The target resolves like Move To (one unambiguous captured actor); a player target is sent as `follow_player`.
It rides the same reply-line claim as the other orders. See `docs/COMPANION-ORDERS.md`.

Legacy hooks (thin call-throughs): `Native/functions.php` (the action definitions, formerly `functions/functions.php`), `managers/MessageHandler/Native/response.php`,
`managers/ActionsManager/Native/synth_command_payload.php`, `managers/MessageHandler/Native/synth_protocol_state.php`.

## TwoStepActions

`Synth\Managers\ActionsManager\TwoStepActions` is the optional (off by default) second call that picks one
negotiated action for an action-free reply. Contract, settings and limits: `docs/TWO-STEP-ACTIONS.md`.

Callers: `TurnFollowerCommand` (`prepare`) and the legacy hook `lib/data_functions.php`
(`filterActions`).

## Confirmed trading

`Synth\Managers\ActionsManager\TradeOffer` validates a model `Barter` line into a one-unit sale offer, rechecks
it when the intent is recorded, verifies the paired receipt against the original turn snapshot, and builds the
outcome text the NPC is given. It is pure: it reads a copied turn context and the receipt and touches no database.
The legacy emission, intent, result and follow-up paths call it through thin hooks. The contract, limits and
what is not proven are in [docs/CONFIRMED-TRADE.md](../../docs/CONFIRMED-TRADE.md).

## One prompt line per action group

`ACTIONS_FAMILY_LINES` (off by default) makes `ActionFamilyLines` list each family of `ActionDefinitions::FAMILIES` on one
`AVAILABLE ACTION` line of the reply prompt. Names, descriptions and argument notes stay. Plugin actions keep their own line.

## Action registry and resolver

Every built-in action is declared once, in `ActionDefinitions` (45 `ActionDeclaration`s in nine families: movement,
companion orders, observation, gear, transfers, combat, conversation, tasks and routine, and narrator/cheat). A declaration holds the
code, the wire name and capability, the scopes it is offered in, its activation default, its parameter schema, its
receipt shape, whether the player must confirm it, its game-time cooldown and its dispatch. `ActionDefinitions::assertValid()`
checks all of them; `tests/ActionsManager/ActionRegistryTest.php` runs it and keeps names, offers, activation,
cooldowns, follow-ups and dispatch equal to the shipped catalog (`data/core_action_seed.sql`) family by family.

- `ActionRegistry` reads the declarations. `synthCanonicalActionCodes()`, the prompt's function list (`FUNCTIONS`,
  `F_NAMES`, `F_DESCRIPTIONS`, `F_RETURNMESSAGES`) and `synthActionCapabilityForCode()` are thin reads of it, and
  `synthGetActionCatalogRowsByCode()` builds every built-in row from it. Custom (non-built-in) actions are still read
  from `synth.combined_core_action` as before.
- An Action Editor row (`core_action_custom`) is merged over its declaration and may change only the text (prompt
  name, description, return message, parameter descriptions) and the activation (`is_activated` and the npc, follower
  and narrator offers), plus its own follow-up settings (`metadata.custom_config`). Wire name, capability, parameter
  names, types and required list, receipt shape, confirmation and cooldown always come from the declaration (owner
  decision, 2026-12-08). Text the editor merely copied from the stored base row when saving a toggle is not an edit.
- `ActionResolver` is the one resolution path: registry rows, then a typed choice (Jev and two-step build their option
  list with `options()` and drop what `offerable()` refuses), then `admit()` where the action is about to be sent
  (`synth_protocol_action_from_legacy_line`, and the narrator's v1 path), then the existing encoders.
- `ActionEligibility` holds the two checks: the game-time cooldown (game timestamp of this request against the actor's
  last issue of the action; an unreadable clock never blocks), and whether the game can ask the player.
- `ActionReceipt` is one terminal `{outcome, reason}` per action, with chevo's closed codes. It is stored once in
  `core_action_receipt` from the bound action result, or written by the server when it refuses an action
  (`cooldown`, `confirm_unavailable`). `ContextManager/NpcActionOutcomes` shows an actor's recent receipts of the
  request's session (10 minutes, at most 4, oldest first) as `<action_outcomes>` in its next prompt.

### NPC actions the flat game applies

ComeCloser, MoveTo, Surrender, ReturnHome, Sleep, MakeFollower and PickupItem reach a flat v2 game that lists their
capability (`action.come_closer`, `action.move_to`, `action.surrender`, `action.return_home`, `action.sleep`,
`action.make_follower`, `action.pickup_item`); VR lists none of them. ComeCloser, Surrender, ReturnHome, Sleep and
MakeFollower carry no target and no argument (the model's blank target is dropped); PickupItem carries only its exact
`RefID:ItemName`; MoveTo carries only its target, one captured NPC named unambiguously, never the player or the NPC
itself (the game also requires it within 1024 units). The game reports one ordinary action result. Behaviour
and limits: the SYNTH client's `docs/design/NPC-ACTIONS.md`.

ReadBook (Read_Aloud) is a `server_action`: it is offered to a v2 game that reports reads or note shares, and when the
model chooses it the NPC reads the first passage of that title aloud in the same response
(`ReadingManager\ReadBookAction`, reusing `CompanionReading`). Nothing is sent to the game.

### Use PipVision

UsePipVision (`action.use_pipvision`, `UsePipVision`) lets the answering NPC look through PipVision when the player
asks what it sees or makes of something. It is offered only on owned flat player text or audio (no Rechat, Director,
ambient or VR turn), only while `ACTION_USE_PIPVISION` is on (default off: each look is one extra vision model call)
and a PipVision connector is set (the NPC profile's choice, otherwise `GLOBAL_ITT_CONNECTOR_ID`), and only to a game that
lists the capability and `visual_context.describe`. It carries no target and no argument. Its 300 in-game second hold
per NPC is the declaration's cooldown, so the catalog stops listing it. The game takes one picture and posts it as an
`action_describe` capture naming the action id; the server claims that issued action once (pending to dispatched in
`core_action_intent`), before the provider call, and refuses a second capture, another NPC's action, another load's
action or one past its deadline. The NPC then answers in an `external_reaction` bound to that capture. No new table.
Ported from CHIM 4 `use_soulgaze`. Not checked with a live model or in game.

### Take Held Item

TakeHeldItem (`action.take_held_item`, `Take_Held_Item`) lets the answering NPC take the object the player holds with
the grab key ("Nick, take this."). It is **off by default** (declared `activated: false`; switch it on in the Action
Editor) because it moves a world item into the NPC's inventory. It is offered only on owned flat player text or audio,
only to a game that lists the capability (VR never does) and only while the turn's captured `nearby_items` hold exactly
one item with `held: true` (`TakeHeldItem::offered`). It carries no target and no argument: the game takes the item it
captured for that turn. The game waits up to 8 s for the player to let go, refuses an owned item or one that lies more
than 512 units from the player, and reports `succeeded` (detail `item_transferred: ...`) or `rejected` (detail
`not_released: ...`, `too_far: ...` or `rejected: ...`). The server never moves an item. Ported from CHIM 4
`TakeHeldItemAction`. Not checked with a live model or in game.

### Interact Recipe

InteractRecipe (`action.interact_recipe`, `Interact_Recipe`) lets the NPC accept a treatment the player describes on the
wheel ("I bandage your arm"). It is **off by default** (declared `activated: false`; switch it on in the Action Editor)
because it changes the NPC's Health and limbs. It is offered only on a described wheel action
(`InteractManager\PlayerAction`), only to a flat game that lists the capability, and only while a recipe is switched on
(`InteractRecipe::offered`). The prompt lists each recipe's name and effects. The model names a recipe and never an
amount; the server fills in the steps from `InteractManager\InteractCompositions`. The answering NPC is the only target.
The game answers one outcome per step, and `boundResultDetail` turns those into the recipe's narration. A recipe edited
since then gives one plain line. No extra model call is made. Adapted from CHIM 4 Interact compositions. Not checked with
a live model or in game.

### Tasks, places and routine

CreateTask, ResolveTask, RememberPlace and SetSchedule are `server_action`s of `NpcTaskManager\NpcTaskActions`:
offered on a v2 turn of a placed NPC (CreateTask while it carries fewer than 5 open tasks, ResolveTask while it has
one, RememberPlace when the scene has a game location, SetSchedule to a flat game listing `npc.schedules`), carried out
by the server and never sent to the game. Each leaves one receipt (`applied`, or `refused` / `command_refused`).
GoToPlace (`action.go_to_place`, flat only) is offered while the NPC remembers a place; the server replaces the model's
place name with that place's `location`, `location_form_id` and `location_origin_plugin`, and drops the action when the
NPC has no place by that name. Behaviour and limits: [NpcTaskManager](../NpcTaskManager/README.md).
SendToSettlement (`action.send_to_settlement`, flat only) is offered while the turn's context lists a settlement the
player owns (`context.settlements.v1`); the description names them, the server replaces the model's name with that
settlement's location and drops the action when no owned settlement has that name. The game moves the NPC the vanilla
way and refuses a non-settler. Details: [WorldManager](../WorldManager/README.md) and `client/docs/design/SETTLEMENTS.md`.

### Player-confirmed actions

DirectorCommand, SpawnCaps, SpawnItem, TeleportActor, KillTarget and BringNpc need the player's Yes. The server sends one only to
a flat v2 game that negotiated `action.player_confirm` (and `dialogue.turn_ownership`), as a confirm action carrying
`confirmation: {mode: "player_confirm", summary}`; its actor is the captured player. The game answers with
`synth.action.confirm-result.v2`, whose receipt is required; only `succeeded` with `applied` / `command_run` counts as
run. DirectorCommand runs on the server, and only after that first confirming receipt. On v1, on VR and without the
capability the actions are never sent. Contract: `protocol/v2/README.md`, "Player-confirmed actions and action receipts".

BringNpc (`action.bring_npc`, A87-3, CHIM 4 `narrator_teleport_npc`) is the private narrator's only: it brings one
registered NPC the player named to the player through the NPC editor's flat Bring here move. It ships off
(`activated: false`); the old Narrator mode never sends it. Options, cooldown and cap: `managers/Narrator/README.md`.

### Action Catalog

`ActionCatalog` feeds the Action Catalog page (`/ui/configuration?tab=actioncatalog`, routes
`GET /api/v1/edit/action-catalog` and `.../actor?name=&scope=`). `ActionOverrides` (R13b) is the page's one writer,
`PATCH /api/v1/edit/action-catalog/{code}`: an action's text (prompt name, description, return message, stored with the
`#PLAYER_NAME#`/`#SYNTH_NAME#` tokens) and activation, through the Native catalog upserts; the Narrator page uses it with
`?scope=narrator`. Parameters and configuration are no longer editable (R13c deleted the classic Action Editor). `build()` lists every declaration with its Action Editor
row merged over it (`ActionRegistry::rows`, the same "copied text is not an edit" rule as the runtime) and names the
fields the row changed; custom (non-built-in) editor rows are listed apart. `actorView()` gives one NPC's state per
action in a scope: `off`, `not_offered`, `cooldown` (game seconds left), `confirm` (needs the player's Yes) or `offered`.
It is rebuilt from stored records only: the clock is the newest `core_context_event` game time, and an action's last
issue is the newer of its v1 `core_action_issued` row and its newest receipt that is not a server refusal. A live turn
still decides through `ActionResolver` and `ActionEligibility` with the request's own clock, history and capabilities.
Both functions are pure; `read()` and `forActor()` do the reads through the system entities.

For **All on** or **All off**, the page confirms the filtered count before sending
`POST /api/v1/edit/action-catalog/batch` with `X-Synth-Request: edit-api`. The JSON body contains the exact
`family` key, a boolean `activated` and a `changes` array. Include the `code` and `expected_revision` of every
shown built-in in the family, even those already in the requested state. The limit is 128 unique actions and
64 KiB. The optional `?scope=narrator` restricts eligibility. Activation affects all scopes that offer the action.

The server checks the entire set in one transaction. A stale revision returns 409 without changing any action.
A successful response includes `family`, `activated` and the complete `actions` rows in request order.
If confirmation fails, reload the catalog and review the filtered group before retrying.

The page read (`page()`, the GET route) also says what still holds an action back. Each built-in carries `needs`
(`needs()`): the settings outside this page it waits on, each read with the predicate the offer path uses
(`UsePipVision::enabled()`/`connectorReady()`, `NpcTaskActions::goToDiscoveredEnabled()`,
`NpcSchedules::meetingsEnabled()`, `CompanionOrders::groupEnabled()`, `synth_wait_group_commands_enabled()`), plus the
game's own `SYNTH.ini [Actions]` switches as `ready: null`. `part` names the part a setting holds back (group orders,
discovered places, meetings); an empty `part` holds back the whole action, and a switched-on action shows
**Not offered yet** with an **Also needs** line linked to the setting. `choosing()` sets the banner: an error when no
action is switched on and offered anywhere (`switched_off`), or a warning (`no_connector`) when Decision Actions or
Two-Step Actions is on without a usable connector and is skipped. The dialogue model still names actions in its own
reply then. It reads stored settings and connector rows only; no connector is called and nothing is written.

### Not here yet

- `core_action_metadata` (chevo's shape) exists but nothing reads or writes it: action policy is code-owned.
- There are no unfulfilled-intent rows: an action the model only promised in text gets no receipt.

## Built-in action rows

`data/core_action_seed.sql` is the shipped list of built-in `core_action` rows. The baseline migration and the first
request (`synthEnsureActionCatalogBaseRowsSeeded`, empty table only) seed it once. `ActionSeedSync` runs it again on every
`tools/bootstrap-database.php` run (install, deploy, restore), in one transaction, and the bootstrap prints the base
rows added, updated and removed.

- A missing built-in is inserted with its shipped activation and offers.
- An existing built-in gets the shipped text, parameters, metadata and dispatch columns. Its `is_activated` and
  `available_to_*` columns are never changed.
- A built-in with an Action Editor row (`core_action_custom`) is not updated at all, because the editor tells an edit
  from copied text by comparing with the base row. The editor row itself is never written.
- A retired built-in (`metadata.builtin`, not in the list) is deleted with its editor row, as before. Custom actions
  are never touched.

## Social task events

`SocialTaskEvents::handle()` answers the v2 `social_task_request` and `social_task_progress` events (capability
`social.tasks.v1`) over the task functions in `Native/synth_social_tasks.php`: a task acknowledgement, the arrival
exchange, or `social_task_rejected` with a `social_*` code. api/v2 `PipelineRouter` calls it.

## Turn action scope

`TurnActionScope::enable()` decides whether a legacy dialogue turn may offer actions (`FUNCTIONS_ARE_ENABLED`) from its
request type and strips the speaker prefix from instructions and suggestions. It takes the turn's
`DialogueManager\TurnContext` and was moved unchanged from `main_synth_pipeline.php` (R07b).

## Turn training action

`TurnTrainingAction::offer()` adds a trainer NPC's `Train<Skill>` action, with its tier, when the Training action is
enabled. Moved unchanged from `main_synth_pipeline.php` (R07b).

## Turn action catalog filter

`TurnActionCatalogFilter::apply()` runs after a legacy turn's history has loaded. A rechat or narration that allows
actions keeps only the canonical rechat actions. It clears the action enforcement prompts and marks a
Rolemaster-controlled NPC. Moved unchanged from `main_synth_pipeline.php` (R07b).

## Turn shortcuts

A legacy dialogue turn runs these in order, after the people scope and before the history loads. Each ends the turn
with no model call when it applies. Moved unchanged from `main_synth_pipeline.php` (R07d).

- `TurnRoomRental::reply()` routes an exact request such as “Can I rent a room?” to the
  game's Talk option. Standard v2 text and voice only. The frozen Fallout4.esm references
  are Tony Savoldi (0005FD2F), Yefim Bobrov (00002EFF) and Clair Hutchins (000226DD).
  Fallout checks availability and owns the fee, bed, game timer and death cleanup.
  If interrupted, check the room in game before asking again. The reply proves no payment.
- `TurnGiftMenuHandoff::run()`: a general gift offer opens the inventory exchange menu (`Native/synth_gift_menu.php`).
  Skipped in Auto Chat.
- `TurnFollowerCommand::run()`: classifies the player's line once against the action catalog
  (`Native/synth_jev_actions.php`, `TwoStepActions::prepare()`), then a clear wait command completes as an action-only
  response (`Native/synth_wait_actions.php`).
  - Group orders (`WAIT_GROUP_COMMANDS`, off by default; flat v2 with `action.wait_verified` and `context.wait_state`):
    "Both of you" / "You two" / "All of you" / "Everyone" / "Everybody" followed by wait here, stay here or hold
    position sends one `wait_here` per member; stop waiting, resume following or follow me sends one `release_wait`.
    No model call. Members are the addressed NPC first, then each captured `actor_states` teammate that passes the
    single shortcut's checks (alive, not disabled, not in combat, not hostile, line of sight not blocked, a known
    `wait_held`), at most 5. A member already in the requested state is skipped. With fewer than 2 eligible members
    the single path runs. Each action has its own `action_id`, idempotency key, persisted intent, receipt and result
    message, so an unverified member is reported as unconfirmed. Only one member answers: the addressed NPC when it
    was ordered, otherwise the member with the lowest `action_id`; the others get no follow-up line. A member's wait
    consequence is recorded but, as before, history shows only the addressed NPC's.
  - Combat orders first (`CombatDecideFirst`, `COMBAT_DECIDE_FIRST`, off by default; owned v2 player text/audio turn,
    flat or VR, streamed reply, needs a dedicated decision model or Small Tasks Model): while the captured player or addressed NPC is in
    combat, one decision call (purpose `action.combat_first`, at most 2500 ms, confidence floor 0.55) picks from
    the turn's negotiated catalogue only: Attack on each distinct-named captured visible hostile (at most 6, closest
    first; repeated names are dropped), Surrender while the NPC fights the player, Consume of a stimpak the NPC carries,
    Equip Item of an unequipped weapon it carries, or none. A choice goes out through the ordinary legacy builder as a
    `synth.action.v1` line ahead of every reply line; the reply gets a one-sentence `<combat_decision>` note so its
    words match, the Jev single-emission latch refuses any second action and two-step skips the turn. When the turn
    listed `action.before_reply.v1` (granted at init as `action_before_reply`), the action line carries
    `"delivery": "before_reply"`: the client starts it as soon as it arrives, while the reply is still generated or
    spoken, posts its action result only after the response completed, and the note says the NPC is doing it now.
    Without the capability the client holds the action until the response completes and runs it once speech is idle.
    Failure, timeout, low confidence or a refused action means no action and the ordinary reply path. Port of CHIM 4
    `CombatDecision`.
- `TurnCombatIdentification::reply()`: an exact combat identification question gets a direct NPC reply
  (`Native/synth_combat_target.php`).
- `ReadingManager\TurnCompanionReading::reply()` runs next (see `managers/ReadingManager/README.md`).
- `TurnRpgCommentWindow::admit()`: an RPG or event comment outside its window ends the turn. One 60-second window per
  native save/player owner (30 seconds for a companion combat remark, global for legacy requests); a v2 reaction with
  offered speakers goes to `ContextManager\EventCommentSpeaker` instead. Formerly `Native/rpg_comment.php`.

## Plugin actions

`PluginActions` handles actions other Fallout 4 mods registered with the game client through its public mod API
(capability `action.plugin`; contract in `protocol/v2/README.md`, "Plugin actions"). The client lists them in its init
(`payload.plugin_actions`); `ListenerManager/Native/synth_ingress.php` checks that list with `validate()` and refuses it
without the capability, and `MessageHandler/Native/response.php` grants `plugin_actions: true`. Each turn
`Native/functions.php` reads the session's declarations from its current generation's init
(`ProtocolEventDao::initPluginActions`) and appends one function `<mod>__<action>` per declaration after every built-in
filter. `synth_protocol_plugin_action_from_legacy_line()` turns the model's choice into the `plugin_action` wire action
(speaking NPC, declared id, optional argument from the legacy target slot) and records its intent like any action. The
result is an ordinary `synth.action.result.v1`; plugin actions have no declaration, receipt, cooldown or catalog row.

## Worn gear

WornGear extends an enabled UnequipItem on direct flat and VR text and audio turns outside combat.
VR 1.2.72 requires action.vr_worn_gear.v1 and the full VR equipment contract.
Only the inventory acknowledgement with worn_gear enables batches. Older peers retain single-item requests.
The model may copy two to ten offered IDs into item as worn:0x00000001+0x00000002.
Only the first ten qualifying worn bases are offered. Repeated bases and partial captures are excluded.
Receipt validation compares the frozen capture with the final inventory before accepting success.
