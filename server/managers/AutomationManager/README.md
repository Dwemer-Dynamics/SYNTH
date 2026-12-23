# AutomationManager

Runs the player's automations. An automation is a **trigger** (when), a **saved script** (what) and the values that go into it
(who and where). The page is Settings → Automations.

## Parts

| Class | Job |
|---|---|
| `ScriptValidator`, `ScriptNames` | Check a script, find the NPCs and places it names, and turn it into the stored program |
| `ScriptInterpreter`, `ScriptSteps` | Run a script a little further each pass; order the NPCs and wait for the game |
| `AutomationGame` | One reading of the game per pass (`automation.state`) and NPC orders (`npc.order`, `npc.say`) and narrator lines (`narrator.cue`) |
| `ScriptModels` | Answers `decide`, `ask` and improvised lines in the `automation-models` worker |
| `ScriptLibrary` | Saved scripts with typed parameters |
| `ScriptTriggers`, `TriggerFilter` | Notice events and start scripts |
| `ScriptStarters` | The ready-made automations in `automation-starters.json` |
| `PluginAutomations` | Scripts and triggers that extensions ship, kept in step with the enabled extensions |
| `PublicFacts` | Short facts a script left on people, given to the dialogue prompt |
| `Scripts` | Entry points: run, stop, report, and `happened()` for the rest of the server |

Storage is `core_automation_*`, reached through the entities `AutomationLibrary`, `AutomationRun` and `AutomationFeed`.
Runs, triggers and facts belong to a playthrough. Saved scripts are shared by all of them.

The game half needs the methods `automation.state` and `npc.order`. A client without them (VR today) gets a plain reason on the
page, and nothing starts.

## Script language

A script is a JSON list of steps. It is data: nothing in it is evaluated, and there is no step for PHP, Papyrus, a console
command, a shell, SQL, a file or a network address.

### Steps

| Step | Fields |
|---|---|
| `travel` | `actor`, `place` |
| `stay` | `actor`, `place`, `minutes` |
| `wait` | `seconds` (real time) or `minutes` (game time) |
| `say` | `actor`, `text`, `mode`: `line` (word for word) or `improvise` (a model writes the line from `text`) |
| `approach` | `actor`, `target` |
| `give` | `actor`, `target`, `item`, `count` |
| `follow_player`, `sit`, `go_home`, `go_to_bed` | `actor` |
| `stand` | `actor`: lets the NPC go |
| `set` | `var` with `value` or `add` |
| `log` | `text` |
| `if` | `cond`, `then`, `else` |
| `repeat` | `times` or `until`, and `body` |
| `wait_until` | `cond`, `timeout_s`, `poll_ms` |
| `parallel` | `branches`, `join`: `all` or `any` |
| `decide` | `question`, `options`, `about`, `into` |
| `ask` | `prompt`, `max_words`, `into` |
| `remember` | `npc`, `text`: a private note |
| `event` | `event_type`, `fields`, `text`, `actors` |
| `state` | `npc`, `key`, `value`, `minutes`: a short public fact |
| `narrate` | `text`, `mode` (`line` or `improvise`): the selected private narrator speaks |

`on_fail` is `abort`, `skip` or `retry`. NPC steps also take `retries` and `timeout_minutes`.

### Values and conditions

- `{"var": "name"}` reads a variable; `{{name}}` puts it into text.
- `{"param": "name"}` is replaced by a value when the saved script runs.
- `{"actor": "Piper Wright"}`, `{"ref": "player"}` and `{"role": "follower"}` or `{"role": "nearest"}` name people.
- A condition is `{"left": …, "op": "==", "right": …}`, or `all`, `any` and `not` around others.
- `{"read": "game.hour"}` reads a live fact: `player.in_combat`, `player.interior`, `player.location`, `game.hour`, `game.day`.
  With `npc`: `npc.loaded`, `npc.alive`, `npc.in_combat`, `npc.hostile`, `npc.follower`, `npc.distance`, `npc.sees_player`,
  `npc.location`.

```json
[
  {"type": "travel", "actor": "Piper Wright", "place": "Dugout Inn"},
  {"type": "if", "cond": {"left": {"read": "game.hour"}, "op": ">=", "right": 18},
   "then": [{"type": "say", "actor": "Piper Wright", "mode": "line", "text": "Finally, a drink."}]},
  {"type": "stay", "actor": "Piper Wright", "place": "Dugout Inn", "minutes": 90}
]
```

## Triggers

| Event | Filter |
|---|---|
| `enter` | `place` or `place_type` |
| `time` | `hour`, `minute` |
| `combat_start`, `combat_end` | none |
| `sees` | `npc` |
| `dialogue` | `text` |
| `event` | `type`, `where`, `actor` |
| `memory` | `npc` |
| `diary` | `npc`, `source` |
| `relationship` | `npc`, `direction` |
| `script_finished` | `script`, `status` |

A new trigger, and every trigger after a load, first only remembers how things are. It fires on the next change.
Values can use what happened, such as `{{place}}`, `{{text}}` or `{{npc}}`.

## Limits

| What | Limit |
|---|---|
| Script size | 200 steps, blocks 6 deep, 2 to 6 parallel branches, 8 NPCs, 50 variables, 10 parameters |
| Loops | `times` 100, `until` 500 rounds |
| One run | 5,000 steps and 2 hours of real time, then it fails |
| One pass | 64 steps or 2.5 seconds, then other runs get their turn |
| Conditions | 3 deep, 8 live reads |
| Waits | `wait` and `wait_until` 1 to 3,600 seconds, checked every 250 to 60,000 ms; NPC steps 1 to 2,880 game minutes; at most 2 minutes for a narrator line to be heard |
| Retries | 3 per step |
| Values | 2,000 characters of text, 300 per spoken line, 500 per narrator line, 1,000 per prompt, 128 list items, 4,000 per variable |
| Per run | 4 model calls, 8 memories, 8 events, 20 public facts, 20 narrator lines as written, 30 log lines, 20 checkpoints |
| `give` | 100 of one item |
| Running at once | 5 scripts in a playthrough; one script per name |
| Triggers | 100 in a playthrough, cooldown 0 to 10,080 game minutes |
| Starts | 20 an hour for one trigger, 60 an hour for a playthrough, runs started by extensions included |
| Chains | A script started by a script can start another, 3 deep. A script cannot wait for itself to finish |

There is no recursion: a script has no step that starts a script. Only `script_finished` and `event` triggers chain, and the
depth, start and cooldown limits above end every chain.

## From extensions

An extension with the `automations` permission can ship scripts and triggers, and manage its own from PHP. The contract is in
[ExtensionManager](../ExtensionManager/README.md#automations-api-13).

- Its scripts are named `<extension id>.<name>`. They pass the same checks and limits as the player's.
- The player can switch its triggers on and off and run its scripts, but not edit or delete them. "Make my own copy" gives an
  editable script.
- Disabling the extension hides its scripts and stops its triggers. A script that is already running finishes unless the player
  stops it.
- The `automations` worker checks for changes at least once a minute, so a switch or a new file also reaches a running server.

## Saves

- A run keeps checkpoints. When an older save is loaded it goes back to the last one before that moment, or ends as `rewound`.
- What a step sends to the game or writes to the save is stored first. If the answer is lost, the run says so in its log and moves
  on. It is never sent twice.
- While a menu holds the game, nothing is ordered.
- While a script uses an NPC, that NPC's daily routine waits.
- When a run ends, its NPCs are let go. `follow_player` is the exception: that NPC keeps following. A walk that has started is
  not called back.
