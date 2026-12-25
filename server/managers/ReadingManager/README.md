# ReadingManager

Owns what the player reads in Fallout 4 (protocol v2 `context.reading_events`): the bounded title and text of
a terminal entry, magazine, holotape title or mod book (paper notes are private and arrive only through an explicit share; see SynthServer #41),
the stored readables, and companion reading aloud. Client side: the SYNTH repository's
`docs/design/READING-EVENTS.md`. Schema: `protocol/v2/schemas/reading-event.schema.json`.

## Public methods

- `ReadingEvent::validate()` checks a `payload.reading_event` against the closed contract.
- `ReadingEvent::isOffered()` and `isAllowedOn()` say whether an init or an event may use it (v2 with the capability listed,
  plus `context.vr_observations.v1` on VR 1.2.72 for magazine titles only).
- `ReadingEvent::describe()` writes the prompt sentence, quoting the text as game content. A holotape is "played",
  with its transcript when the client found one, or its title alone.
- `ReadingHistory::persist()` stores the text once in `core_readable` and writes one `reading_event` row in the
  existing observation timeline, naming the `readable_id`.
- `RecentReads::knowledge()` and `legacyPrompt()` render the `<recent_reads>` block for a companion that was present
  but not addressed: kind and title of the newest 3 reads, never the text, at most 1 KiB.
- `CompanionReading::reply()` turns a player line into the passage the addressed NPC reads aloud, or null.
- `CompanionReading::forTitle()` starts the same reading for a title the model chose (the ReadBook action);
  `ReadBookAction::consume()` speaks that passage in the response instead of sending the action to the game.

## What it refuses

VR body text or non-magazines, v1 or un-negotiated readings; unknown keys or kinds; titles over 128 or text over 4000 characters;
control characters other than newline in text; invalid UTF-8; a truncation flag without text; the same
event ID with different content (conflict).

## Who can recall it

The row's people token is the capture's target alone, so only the addressed NPC can recall the reading.
No other NPC in the audience, and no player-side reader, sees it.

A reading with no target (the player read alone, nobody addressed) is stored only while the session holds the
private narrator grant (`narrator.private.v1` with its prerequisites, `PrivateNarratorProtocol::supported()`), so the
selected narrator can read it aloud with `/narrator read`. Its people token is empty: an empty field matches no actor
name in history visibility, so no NPC and no player-side reader recalls it, in prompts or in diary inputs, and no
companion reads it aloud. It teaches no World Knowledge (`readTogether` is skipped: nobody else read it). Without
the grant, a reading with no target is still refused (`reading_event_target_required`).

The companions present (`actor_states` teammates) do learn, through World Knowledge, the registered NPCs the title
or text names (`GameplayLearning::readTogether`, `heard_of`, at most
`WORLDKNOWLEDGE_GAMEPLAY_BOOKS_TOPICS_PER_BOOK` (3) names, only while `WORLDKNOWLEDGE_GAMEPLAY` is on). They learn who is named, not the text itself. Paper notes never arrive as readings, so they teach nothing.

Those companions (at most 4, never the player or the target) are also listed as `companions` in the row's party
document. Their dialogue prompts, native `/talk` and legacy, then carry a short `<recent_reads>` block: the kind and
title of the newest 3 reads they were present for, among the newest 5,000 history rows, as escaped JSON, never the text. The block is prompt-only and is
never written to history, memory or diaries; it follows the row, so loading an earlier save drops later reads from it.
This mirrors CHIM 4, where followers present count for a `book.read` event that carries the title only.

Terminal entries are captured automatically for that target. This is a deliberate difference from paper notes,
which stay private until the player explicitly shares one: a terminal is world text anyone at the screen can
read, a note is a personal item.

## Kinds

| Kind | Stored in `core_readable` | Read aloud |
| --- | --- | --- |
| `terminal` | yes | yes |
| `note` | only through an explicit note share (readable-notes design) | yes, by the share's recipient |
| `magazine` | yes | no: next to no text, so the NPC comments instead |
| `holotape` | no: history mention only (title, plus the transcript its forms hold), it already speaks | no |
| `book` | yes (mod content; vanilla Fallout 4 has almost none) | yes |

## Storage

- `core_readable` (migration `Version20261209190000`, `Readable`, `ReadableDao`) keeps each text once, shared by every
  playthrough. `source` is `game` and `source_key` is `<plugin>:<local id>` (lower case, the plugin-local
  form id of six hex digits), plus `#<title>` for a terminal entry, because one terminal holds several
  entries. A load order change finds the same row. A changed text (a mod update) replaces the stored one.
  `metadata.text_truncated` records a capture cut at 4000 characters. A title-only reading, a holotape and a
  form created at runtime (`0xFF`) are not stored: they stay history rows only.
- Open: the terminal key `#<title>` can collide when one terminal has two entries with the same title, and a
  title resolved at runtime can differ between loads. A key from the menu-item index would be steadier, but needs
  a Creation Kit check that the index is stable.
- Each read stays a `reading_event` history row; its party document carries `readable_id`. Loading an earlier
  save removes later reads like any event; readables stay.
- `ReadingHistory` also holds the lookup of an earlier row with the same event ID.

## Companion reading aloud

The NPC the player addresses reads a stored text aloud, one passage per turn, as that NPC's ordinary
speech: history, subtitles and voice go through `returnLines()` with no model call. Turn hook:
`TurnCompanionReading::reply()`, after combat identification. Only v2 typed or spoken lines in Standard,
Whisper, Close or Shout, with a Normal audience, outside Auto Chat.

- **Which texts.** Only terminal entries, notes and mod books that NPC saw the player read: the
  `reading_event` rows whose people token is that NPC (`Readable::readBy()`, `READ_ALOUD_KINDS`, newest 32).
  No inventory check is made.
- **Start.** A line with "read" that asks for it ("read me ...", "can you read ...", "... aloud",
  "... to me"). The longest stored title in the line wins (a leading "the" is ignored). With no title,
  "read it to me", "read the terminal" and the like read the newest text, of the named kind when one
  is named (book, note or letter, terminal, entry or log). Naming a magazine reads nothing, so the model
  comments on it; holotapes are not parsed. A title the NPC never saw reads
  nothing, and the model answers. The first passage opens with the title.
- **Continue.** "keep reading", "go on", "continue", "read on", "next", "more" and the like read the
  next passage of the current reading.
- **Stop.** "stop reading" or "that's enough" ends the reading; the model then answers the line.
- **Pause.** Any other line leaves the reading where it is and the model answers as usual.
- **Passages.** The text is split into paragraphs, then sentences, then words for a sentence over 240
  characters; the same text always gives the same lines. A passage holds whole lines up to 600
  characters (at least one) and 8 lines. Asterisks and angle brackets are dropped, so copied game text
  cannot become narration or markup.
- **Progress.** `core_companion_reading` keeps one reading per playthrough: the reader, the readable, a
  SHA-256 of its text, the next line, the passages read since the reader's last remark and the passages read in a
  row by automatic continuation. A passage counts as read once its lines were emitted; a turn
  cancelled before that reads the same passage again. A reading belongs to the load (session and
  generation) that started it, so a load ends it. A text changed since the start is read again from the
  beginning. The last passage ends the reading.
- The answer ends with status `companion_reading_passage` (status codes are open). On flat its `detail` is
  `continue` while text is left, `READING_AUTO_CONTINUE` is on and fewer than 20 automatic passages were read in a row.
- **Automatic continuation** (`READING_AUTO_CONTINUE`, default on, flat only). Once the last line of a `continue`
  passage was delivered (audio completed, or the caption shown in full), the client sends one `reading_continue`
  trigger for the reader. `synth_protocol_bind_trigger_context()` admits it only for this load's reader
  (`CompanionReading::canContinue()`, else `reading_continue_suppressed`), and it runs as that NPC's
  `external_comment` turn: the next passage is read with no model call, and the history row says the NPC keeps
  reading. With nothing left it ends with status `companion_reading_stopped`, never a model call. Any player line
  or a cut-off passage cancels it on the client. After 20 automatic passages in a row the reader waits for "go on".
  VR is refused: its receipts are not wired for reading.
- **Remarks** (`READING_COMMENTS`, default off: each remark is one model call; `READING_COMMENT_EVERY`, 1-10,
  default 3, CHIM 4's cadence). When that many passages were read since the last remark, the next continuation
  ("keep reading" or the automatic trigger) is one short model remark about the part just read instead of a passage
  (`TurnCompanionReading::remark()`, before the model request is built; the cue quotes up to 600 characters of the
  last lines read; its instruction is the Prompts Manager entry `companion_reading_remark`, the name, title, rules
  and quote stay in code). The reading then waits for the player's "keep reading". With remarks off nothing is looked up
  and no model call is made.

Not done (chevo has them): an inventory check through the game and `/talk` native turns. Unlike chevo, the reading
does not continue on its own after a remark. Holotapes played from the Pip-Boy arrive like terminal-launched ones;
books read from the Pip-Boy depend on the flat BookMenu hook (see `client/docs/design/READING-EVENTS.md`).

## Notes

Paper notes are private until the player shares one (`ReadableNotes`, [docs/READABLE-NOTES.md](../../docs/READABLE-NOTES.md)).
A share keeps its exact revision as a `core_readable` row of kind `note`; `Readable::readBy()` unites those shared
notes with the NPC's reading rows, so only the recipient can have a note read aloud.

Legacy hooks (thin, no logic): `managers/ListenerManager/Native/synth_ingress.php`, `managers/MessageHandler/Native/synth_protocol_state.php`, `managers/MessageHandler/Native/response.php`.
