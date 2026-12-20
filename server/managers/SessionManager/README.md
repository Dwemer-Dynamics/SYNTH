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

- `SessionManager`: admission of an explicit conversation-intent (`/talk`) turn and of speech receipts against the
  claimed snapshot of the active save, and the `save_created` signal (with `SaveState`).
- `SessionEvents`: the acknowledgement of the session state events `init`, `context`, `activate`, `cancel` and `halt`.
  Their state change commits inside the request claim (`synth_protocol_claim_request`); api/v2 `PipelineRouter` calls
  `acknowledge()` after it.
