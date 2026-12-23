# SaveState

`Synth\Managers\SaveState\SaveState` is the save policy. A turn reads only its claimed snapshot of the active
save, and history is that snapshot's saved ancestry: an older save sees earlier ancestry without deleting newer
history. Only lines receipted as delivered (`spoken`, `presented`) count as heard; `interrupted` lines may appear in
a prompt but are never heard.

- `boundContext()` and `conversationRows()` read through `SaveDao`; no SQL here.
- `created()` validates the `save_created` signal, logs it and records a save point: the game time of the load's newest
  context. A load without a context records none, and a failed write is logged without failing the signal.
- `SaveRollback` handles the optional history cleanup described below.
- `HistoryRead` serves `POST /api/v1/context/history`; each line carries its history event `id`, `speaker` and `deletable`,
  and the answer the target's latest `mood` (`CharacterManager\NpcMood`). `HistoryDelete` serves
  `POST /api/v1/context/history-delete` for the in-game chat panel (P48): only lines the target can see, recorded in the
  active load and referenced by no other row are deleted, with their event log row, in one transaction
  (`core/entities/system/ChatPanel`). Earlier loads' history stays with the save rollback.

## One-use rollback offer

With `session.save_rollback` and `context.saved_anchor`, a check uses the first
snapshot of the active load to find its saved context. It selects history for
the same playthrough and runtime variant above both the saved event ID and the
playthrough's Keep watermark. It excludes the active session and generation
pair. Loading an older save already limits visibility without deleting history.

The server stores one `save_rollback_offer` per session. It binds the generation,
playthrough, variant, anchor and effective lower bound to the count, highest ID
(`through`) and digest of the ordered event IDs. A repeated check can replay the
same range for one hour from issuance. It cannot extend the expiry or include
later IDs.

Echo the offered `through` with Keep or Delete. Keep raises the watermark.
Delete removes the selected events and their dependent rows, subject to a
200,000-row limit including dependencies. Each successful decision spends the
offer in the same transaction. A changed selection, expired offer or replay
after success returns `save_rollback_stale`. A spent generation cannot obtain
another offer. See [Save rollback](../../../protocol/v2/README.md).

## Saved timelines

`SAVED_TIMELINES_KEPT` (default 0, keep all) limits the unanswered lines of play kept per playthrough and runtime variant.
The `timeline-prune` worker deletes the oldest ones past it with the same deletion as the offer, one line per transaction.
A line the player answered Keep for, even in part, or that has a history bookmark (also one in Recovery) is neither counted nor
deleted. Nothing is deleted while the playthrough has an offer waiting for an answer.

## Server context checkpoints

`ContextCheckpointDao` has no runtime caller. Only an explicit completed v2 context with a frozen history
frontier, player and placed target qualifies. The server retains the exact receipt identity and versions.
A second claim on the same anchor or request cannot change the first. There is no backfill or pruning.
The save notification supplies no context anchor. It records a save point, logs and publishes its existing hook.

The fingerprint covers every retained point for one playthrough across both lanes. Recheck it in a new
read committed transaction. The comparison holds a shared table lock until transaction end and rejects
missing or changed evidence. It says nothing about physical saves, inactivity, NPC runtime or history
ownership beyond those two identities. No copy, restore or deletion uses it.

Keep schema administration separate from checkpoint operations. The table lock blocks trigger changes,
but an administrator can replace the trigger function while a comparison is running. The guard verifies
its definition at inspection time and cannot establish integrity during earlier periods of schema drift.
