# SessionManager

Session admission for the v2 wire and inactive timeline reviews.

- `TimelineArchive` handles browser review expiry and single-use confirmation for detached transcripts and server state.
  State copies belong to one runtime ID and player. Restoring saves the current location flags and
  Background Life rules under a new undo ID before replacing those two sets in one transaction.
  A separate branch review also replaces remembered NPC places and checks their actor identities.
  It requires the first context of the latest load to reference the same completed saved context
  in the same lane and build. Copies reflect current server data, regardless of the history choice.
  The branch digest separates these archives from two-set restores, including on older servers.
  Transcript IDs never select state. The API returns counts and labels without state payloads.
  Deleting copies takes a review, then moves the rows to Recovery (`deleted_at`). `recover` puts one back. A copy that
  its save will load, or whose world is live, cannot be deleted. Nothing purges Recovery.
- Other Timelines (`TimelineBranchDao`) lists history that the newest load of a playthrough cannot see, one row for each
  line of play an older load left behind. It only reads. A history bookmark in that line can switch the save back to it.
  Deleting that history stays with the in-game rollback offer, which is bound to the live load, and with
  `SAVED_TIMELINES_KEPT` (see `SaveState`).

- A history bookmark pairs a frozen dialogue parent with a mutable copy of the three branch sets plus named map places.
  The first context transaction parks outgoing edits, restores and checks the destination, and records
  its world ID. A later context carries the same ID. Descendants inherit the acknowledged world unless
  explicitly redirected. The original rows are parked while a bookmark is live. An undo selects the
  previous world, including edits since its creation. A busy or incompatible swap aborts admission.
  Halt competing sessions and let jobs finish before retrying. Existing bookmarks lack independent rows.
  History deletion and private narrator state still use the actual save anchor.

- `SessionManager`: admission of an explicit conversation-intent (`/talk`) turn and of speech receipts against the
  claimed snapshot of the active save, and the `save_created` signal (with `SaveState`).
- `SessionEvents`: the acknowledgement of the session state events `init`, `context`, `activate`, `cancel` and `halt`.
  Their state change commits inside the request claim (`synth_protocol_claim_request`); api/v2 `PipelineRouter` calls
  `acknowledge()` after it.
