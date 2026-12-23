# InteractManager

Owns the server half of the Interact chooser (chevo's InteractManager, adapted to Fallout). The flat wheel's
Interact dialog lets the player describe what they do, with an optional item from their inventory, or compare and
give an item. Compare and give stay in `ActionsManager/PlayerExchange` (`interact.*.v1` reads).

## PlayerAction

A described action arrives as an ordinary `input_text` turn with `payload.player_action`:

- `{}` when no item is chosen, or `{"item": "<display name>", "count": <1-1000000>}`.
- Flat protocol v2 only, on a bound context (`context_sequence` 1 or more), from a session that listed
  `menu.profile_scene.v1` and `action.inventory_observation`. There is no capability of its own: the v2 manifest
  is full.
- Refused with `intent`, `selected_reply` or `audience_intent`, and in any control mode other than STANDARD,
  WHISPER, CLOSE or SHOUT.

Settings (Global Settings > World & Lore > Interact, CHIM's Interact settings with CHIM's defaults):

- `INTERACT_ENABLED` (on): off refuses described actions (`interact_disabled`, 409) and the wheel's
  `interact.offer.v1`, `interact.compare.v1` and `interact.give.v1` reads (409). An `interact.receipt.v1` for a give
  already made is still recorded. The game still shows the option; only the server turns it down.
- `INTERACT_FREETEXT` (on): off refuses described actions only; Compare and Give keep working.
- `INTERACT_RATE_PER_MINUTE` (6, 1-30): most described actions admitted per game session in any 60 seconds
  (`rate_limited`, 429). A repeated request id is not counted twice.

CHIM's `interact.max_range`, `interact.max_steps` and `interact.npc_reaction` have no SYNTH counterpart: there is no
object targeting, effect planner or Narrator step here, so the NPC always answers the action itself.

Public methods:

- `issue($event)`: the ingress issue for an invalid field, or null.
- `refusal($event)`: `interact_disabled` or `rate_limited` when the settings above turn the action down, or null.
- `historyText($event, $text)`: the line history keeps, `*<text>* (using <item>)`, with ` x<count>` above one.
- `promptText($event, $text)`: prefixes the final user message so the model reacts to an action, not speech.

The NPC answers through the normal dialogue turn, and the player's voice never speaks an action line. Any game
action the turn leads to (including an ordinary player gift request in the text) still passes its own checks and the
normal action allowlist; this class never moves an item or runs an effect.

## Interact recipes

A recipe is a named list of 1 to 5 steps an NPC may accept through the Interact Recipe action
(`ActionsManager/InteractRecipe`, off by default). The Actions page edits them.

- `InteractCompositions`: the two stock recipes (`synth:mend`, `synth:splint`) with their saved changes, and the ones
  that may be offered now. A row in `core_interact_composition` holds only what the owner changed.
- `InteractCompositionEditor`: the reads and writes behind `/api/v1/edit/interact-compositions`. Every write names the
  revision it was made from; an older one is refused with the current recipe.
- `InteractEffects`: the two effects the game runs, `heal` (Health) and `restore_limbs` (crippled limbs), 1 to 100 each.

CHIM's stock "Revive focus" recipe is not ported: Fallout 4 has no Magicka, and Action Points do nothing visible for an
NPC. chevo's planner and its `plan`, `runs` and `receipt` reads are not ported.
