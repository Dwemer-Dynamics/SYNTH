# SaveState

`Synth\Managers\SaveState\SaveState` is the save policy. A turn reads only its claimed snapshot of the active
save, and history is that snapshot's saved ancestry: an older save sees earlier ancestry without deleting newer
history. Only lines receipted as delivered (`spoken`, `presented`) count as heard; `interrupted` lines may appear in
a prompt but are never heard.

- `boundContext()` and `conversationRows()` read through `SaveDao`; no SQL here.
- `created()` validates the `save_created` signal and logs it; nothing is stored until the save schema lands.
- `SaveRollback` answers `save_rollback` (capability `session.save_rollback`): after a load it offers the history recorded
  after the save's anchor in other generations; Keep raises a per-playthrough watermark so those events are not offered
  again, and Delete removes them with every referencing row (through `core/entities/system/HistoryRollback`). The wire
  contract is in `protocol/v2/README.md`, "Save rollback".
- `HistoryRead` serves `POST /api/v1/context/history`; each line carries its history event `id`, `speaker` and `deletable`,
  and the answer the target's latest `mood` (`CharacterManager\NpcMood`). `HistoryDelete` serves
  `POST /api/v1/context/history-delete` for the in-game chat panel (P48): only lines the target can see, recorded in the
  active load and referenced by no other row are deleted, with their event log row, in one transaction
  (`core/entities/system/ChatPanel`). Earlier loads' history stays with the save rollback.
