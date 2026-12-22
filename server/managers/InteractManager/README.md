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

Public methods:

- `issue($event)`: the ingress issue for an invalid field, or null.
- `historyText($event, $text)`: the line history keeps, `*<text>* (using <item>)`, with ` x<count>` above one.
- `promptText($event, $text)`: prefixes the final user message so the model reacts to an action, not speech.

The NPC answers through the normal dialogue turn, and the player's voice never speaks an action line. Any game
action the turn leads to (including an ordinary player gift request in the text) still passes its own checks and the
normal action allowlist; this class never moves an item or runs an effect. chevo's planner, composition and
effect registry (`plan`, `runs`, `receipt`) are not ported.
