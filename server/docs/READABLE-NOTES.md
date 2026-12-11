# Readable paper notes (server)

Wire contract: [protocol/v2/README.md](../../protocol/v2/README.md) and `protocol/v2/schemas/note.schema.json`.
Source: `managers/ReadingManager/ReadableNotes.php` (policy), `core/dbmanager/dao/ReadableNoteDao.php`
(SQL), migration `Version20261210140000`. Thin hooks: `managers/ListenerManager/Native/synth_ingress.php` (types, closed
payloads, flat-only capability check), `managers/MessageHandler/Native/response.php` (`readable_notes` init grant),
`api/v2/WireRouter.php` and `api/v2/Dispatcher.php` (route `note`), `managers/ContextManager/TurnHistoryLoader.php` (ordinary prompt) and
`managers/ContextManager/ContextManager.php` (`/talk` prompt). The other Fallout 4 readables (terminal entries,
magazines, holotape titles) are in [READING-EVENTS.md](READING-EVENTS.md) and `managers/ReadingManager/README.md`.

## Flow

1. `note_read` (flat `1.11.240` only) is claimed like every owned v2 request, then re-proven on the locked handle:
   exact canonical bytes, active flat generation, bound snapshot and its player identity row. The stable key is
   derived from that generation's init plugin manifest. The body goes into `core_note_revision` (deduplicated by key
   and SHA-256), and one `core_note_read` row is granted to the bound player only. An NPC nearby gains nothing.
2. `note_share` needs the bound snapshot to be the lane's newest one, and the claimed mode must equal the saved
   `synth_mode`. Only `STANDARD`, `WHISPER` and `CLOSE` are allowed. It picks the player's newest read visible from
   that snapshot (highest marker) and grants exactly that read and revision to the snapshot's target identity. The
   revision is also kept as a `core_readable` row of kind `note` (source key `<note key>@<body sha256>`, so a later
   revision never rewrites it), and the share names that `readable_id`.
3. Prompts: the native `/talk` path (`ContextManager::noteKnowledge` -> `PromptManager::messages`) and the ordinary
   pipeline (`ContextManager\TurnHistoryLoader` after quest task injection -> `ReadableNotes::legacyPrompt`) read only
   `core_note_share` rows for the exact responder that are visible from the request's save ancestry. Narrator
   responses get nothing. Up to 4 notes, 4 KiB each and 12 KiB in total, rendered as escaped JSON inside
   `<shared_notes>`.
4. Reading aloud: `Readable::readBy()` unites the NPC's own reading rows with the notes shared with it
   (`ReadableNotes::readAloudCandidates`, same frontier and responder rules), so "read me the note" works for the
   recipient only. A private read is never a candidate.

## Visibility

Every accepted read or share publishes one data-free `note_read`/`note_share` marker (`core_context_event` row plus
`core_history_event` row, no people, no body, title or key) inside the claimed request's session lock and transaction.
Its typed grant row is keyed by that `history_event_id`, with foreign keys to the request, the bound snapshot and, for
a share, the exact source read, revision and readable. A trigger checks that the marker belongs to the same request,
lane and type, that a share hands over the sharer's own read, and that grants and revisions are never updated or
deleted.

Visibility is the existing saved insertion frontier (`synth_protocol_history_cte` -> `native_history_scopes`,
`h.id <= cutoff`, current lane included). A bound snapshot never sees a marker published after it was acknowledged, so
a read or share becomes visible only from the next published context. The share picks the player's newest read by
marker inside the frontier; the recipient sees the newest shared revision of each stable key, so an older save keeps
the revision it was given and a private re-read never changes what an NPC was handed. Older saves, sibling branches,
VR sessions and other recipients see nothing. A replayed claim confirms its first grant and publishes no second
marker.

## Deliberate limits

- Terminal entries are captured automatically for the addressed NPC; notes need an explicit share. A terminal is
  world text, a note a personal item.
- The prompt block and read-aloud candidates go only to the snapshot target that is responding. Rechat or action
  continuations whose responder is not the bound target get no notes.
- `ReadableNotes::shareModeRefusal` allows only `STANDARD`, `WHISPER` and `CLOSE`, so `SHOUT` is refused. It sees modes
  only: the Everyone audience and frozen or uncertain audiences never reach it. The client refuses any audience
  other than Normal. That function is the seam to extend.
- Notes read from the Pip-Boy are not captured (client gap). VR is refused. No model call is made for reads or shares.
