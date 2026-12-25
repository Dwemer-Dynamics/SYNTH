# Player reading events

Flat-only `context.reading_events` (protocol v2). When the player reads a terminal entry or magazine,
plays a holotape or reads a mod book, the client sends the bounded title and text as `payload.reading_event` on its own
context. The server admits it, writes one history row and lets nearby NPCs refer to it. The client
side is described in the SYNTH repository's `docs/design/READING-EVENTS.md`; the schema is
`protocol/v2/schemas/reading-event.schema.json` (mirrored byte for byte).

Source: `managers/ReadingManager/` (`ReadingEvent`, `ReadingHistory`, `CompanionReading`); thin hooks in `managers/ListenerManager/Native/synth_ingress.php` (closed payload key, validation,
capability gate), `managers/MessageHandler/Native/synth_protocol_state.php` (persist inside context admission, history types)
and `managers/MessageHandler/Native/response.php` (`status.reading_events` grant).

## Behavior

- **Target only.** The row is recorded so only the context's `target` (the addressed NPC) can recall it:
  its people token is the target's name alone. A non-target NPC in the audience, the player-side reader and
  every other NPC's diary inputs never see it. A reading without a target is refused (nothing stored),
  except while the private narrator is granted: then it is stored with an empty people token that nobody
  recalls, only for `/narrator read`.
- **Companions present see the title.** A targeted reading also lists the companions present (`actor_states`
  teammates other than the player and the target, at most 4) as `companions` in its history party document. Each
  of them gets a short `<recent_reads>` block in its dialogue prompt with the kind and title of the newest 3 such
  reads, never the text (`ReadingManager\RecentReads`, at most 1 KiB). The row itself stays target-only.
- **Paper notes are not captured.** The `note` kind does not exist in the schema or the allowlist; notes stay
  private under the readable-notes design (shared only on explicit request). Terminal entries, magazines,
  holotape titles and mod books only. Terminal entries are recorded automatically for the target, a
  deliberate difference from notes: a terminal is world text, a note a personal item.
- The grant: an init that is v2, flat and lists `context.reading_events` receives
  `status.reading_events: true`. VR and older clients never do, and a `reading_event` from either is
  rejected before it touches storage (HTTP 422).
- Validation is closed and strict: `event_id` `reading:<n>`, kind from the allowlist, title at most
  128 characters, optional text at most 4000 characters, no control characters except newline,
  valid UTF-8, a plain plugin file name. `text_truncated` without text is rejected.
- Storage reuses the observation timeline: one `synth.eventlog` row of type `reading_event` plus its
  `history_events` row, written inside context admission's session lock with the same frontier rules
  as quest and player events. The context snapshot does not keep the text. A reading with text from a
  plugin form (not a holotape) is also kept once in `core_readable`, keyed by plugin and plugin-local form id,
  and its history row names the `readable_id` (see `managers/ReadingManager/README.md`).
- Idempotency: the same `event_id` in the same session, generation and playthrough with the same
  content is a no-op; different content is a conflict (HTTP 409) that rolls the admission back. The lookup
  reaches back 256 contexts only, so its cost does not grow with history; a retry always reuses its capture
  well inside that window. A unique key belongs to the persistence redesign (#63).
- Prompt: the row reads `<Player> read the <kind> "<title>". It reads: "<text>"` (or says that only the
  title is known). A holotape reads `<Player> played the holotape "<title>". Its recording says: "<text>"`, or the
  first sentence alone when it has no text (a sound-only tape, or a Pip-Boy game such as Grognak or Red Menace). The text is untrusted game content: quotes become typographic quotes, line breaks become
  ` / `, and Unicode line separators, bidi and zero-width controls are removed, so it cannot break the
  quoted framing or pose as another speaker's line. It is never executed or treated as an instruction.

## Not stored

No full text beyond 4000 characters, no title-only text, no holotape and no text of a runtime-created (`0xFF`)
form. Companion reading aloud reads terminal entries, shared notes and mod books from `core_readable`, never a
magazine or a holotape; see `managers/ReadingManager/README.md`.
