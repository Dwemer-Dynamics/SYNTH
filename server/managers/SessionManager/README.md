# SessionManager

Session admission for the v2 wire and inactive transcript reviews.

- `TimelineArchive` handles browser review expiry and single-use confirmation for detached transcript copies.

- `SessionManager`: admission of an explicit conversation-intent (`/talk`) turn and of speech receipts against the
  claimed snapshot of the active save, and the `save_created` signal (with `SaveState`).
- `SessionEvents`: the acknowledgement of the session state events `init`, `context`, `activate`, `cancel` and `halt`.
  Their state change commits inside the request claim (`synth_protocol_claim_request`); api/v2 `PipelineRouter` calls
  `acknowledge()` after it.
