# ActionsManager

Model-named actions that the game applies. It holds `CompanionOrders` and the optional `TwoStepActions` resolver.

## CompanionOrders

`FollowPlayer`, `StopFollowing` and `TakeASeat` become typed `follow_player`, `stop_following` and
`take_a_seat` actions. The server names the order and binds it to the NPC's own first reply line; the game
applies it. See `docs/COMPANION-ORDERS.md` for the contract.

Legacy hooks (thin call-throughs): `functions/functions.php`, `managers/MessageHandler/Native/response.php`,
`managers/ActionsManager/Native/synth_command_payload.php`, `managers/MessageHandler/Native/synth_protocol_state.php`.

## TwoStepActions

`Synth\Managers\ActionsManager\TwoStepActions` is the optional (off by default) second call that picks one
negotiated action for an action-free reply. Contract, settings and limits: `docs/TWO-STEP-ACTIONS.md`.

Legacy hooks (thin call-throughs): `main_synth_pipeline.php` (`prepare`) and `lib/data_functions.php`
(`filterActions`).

## Confirmed trading

`Synth\Managers\ActionsManager\TradeOffer` validates a model `Barter` line into a one-unit sale offer, rechecks
it when the intent is recorded, verifies the paired receipt against the original turn snapshot, and builds the
outcome text the NPC is given. It is pure: it reads a copied turn context and the receipt and touches no database.
The legacy emission, intent, result and follow-up paths call it through thin hooks. The contract, limits and
what is not proven are in [docs/CONFIRMED-TRADE.md](../../docs/CONFIRMED-TRADE.md).

## Action registry and resolver

Every built-in action is declared once, in `ActionDefinitions` (36 `ActionDeclaration`s in eight families: movement,
companion orders, observation, gear, transfers, combat, conversation, and narrator/cheat). A declaration holds the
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

### Player-confirmed actions

DirectorCommand, SpawnCaps, SpawnItem, TeleportActor and KillTarget need the player's Yes. The server sends one only to
a flat v2 game that negotiated `action.player_confirm` (and `dialogue.turn_ownership`), as a confirm action carrying
`confirmation: {mode: "player_confirm", summary}`; its actor is the captured player. The game answers with
`synth.action.confirm-result.v2`, whose receipt is required; only `succeeded` with `applied` / `command_run` counts as
run. DirectorCommand runs on the server, and only after that first confirming receipt. On v1, on VR and without the
capability the actions are never sent. Contract: `protocol/v2/README.md`, "Player-confirmed actions and action receipts".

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

### Not here yet

- `core_action_metadata` (chevo's shape) exists but nothing reads or writes it: action policy is code-owned.
- There are no unfulfilled-intent rows: an action the model only promised in text gets no receipt.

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
