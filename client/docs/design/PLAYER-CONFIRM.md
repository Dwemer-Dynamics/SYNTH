# Player-confirmed actions (client)

The narrator's cheat actions (`director_command`, `spawn_caps`, `spawn_item`, `teleport_actor`, `kill_target`,
`bring_npc`) never run when they arrive. The game shows the server's one-line summary in an Allow/Cancel box and runs the action only on
Yes. Every way the box can end sends exactly one `synth.action.confirm-result.v2` with a receipt. The wire contract is
in [protocol/v2/README.md](../../../protocol/v2/README.md) ("Player-confirmed actions and action receipts"); the server
half is `server/managers/ActionsManager`. Not yet exercised in the game: see
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#player-confirmed-actions).

Code: `src/actions/player_confirm.hpp` (binding, staleness, the one-box mailbox and the run sequence),
`src/ui/confirm_prompt.hpp` (the Menu Framework window), the confirm branch of `src/client/action_execution.hpp`, and
the four native actions in `src/fallout/commonlib_actions.hpp`. Tests: `tests/actions/confirm_cases.hpp` (run by the
actions suite) and the R01 wire golden gate.

## Advertising and negotiation

- Flat only. The client lists `action.player_confirm` and the five action capabilities only when the Menu Framework
  is installed, because that window is the only presenter.
- `SynthClient::player_confirm_ready()` is true only when the init acknowledgement carries `player_confirm: true`.
- VR never lists the capability, so the server never sends these actions to VR; it keeps a `refused` /
  `confirm_unavailable` receipt instead. The VR adapter also reports the four native actions as unsupported.

## The box

- The action is bound to the scene captured when its line arrived: the player actor, the named target, the amount and
  the item or destination form. A binding the client cannot carry out is `refused` / `command_refused` and no box.
- Before the box and again before running, a fresh capture must still match. A different generation is
  `superseded`; a changed scene or actor is `binding_mismatch`. Neither shows a box.
- One box at a time. A newer confirm action closes the older box as `replaced`.
- New player speech or text closes it as `new_line`, push-to-talk as `push_to_talk`, and Stop, combat or any other
  turn replacement as `interrupted`. A confirm action still queued when its turn ends is answered the same way.
- 60 seconds without an answer is `expired`. Loading a save, a new game or shutdown withdraws the box and sends
  nothing, because the session that owed the answer is gone.

## Running it

- `spawn_caps` and `spawn_item` add to the actor's inventory and report `applied` only when the inventory count rose
  by exactly the amount.
- `kill_target` reports `applied` only when the target is dead afterwards; an essential or protected actor is refused.
- `teleport_actor` issues the game's own move to the destination reference or the location's map marker; the move
  completes on a later frame.
- `bring_npc` runs the NPC editor's flat Bring here (`npc.travel` teleport, `SYNTHWait.TravelByFormIds`) for the named
  NPC. The NPC is usually elsewhere, so it is not looked for in the captured scene; the game refuses a dead, disabled,
  fighting, hostile, follower, waiting, scene or quest-alias NPC, and keeps the usual Send back marker. It reports
  `applied` once the script says the NPC was moved; a script that does not answer in 10 seconds is `unknown`. It is
  listed last in the manifest (`action.bring_npc`), so it is offered only once the server took 256 capabilities.
- `director_command` runs nothing in the game. Yes sends `applied` / `command_run` and the server runs the director.
- A HUD line reports success, a failure that could not be observed, or a scene that no longer matches.

Ordinary `synth.action.result.v2` and `synth.action.transfer-result.v2` results also carry a receipt derived from
their status, so the narrator sees the same closed codes for every action.
