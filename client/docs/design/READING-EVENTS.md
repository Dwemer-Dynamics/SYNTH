# Player reading events

On flat, negotiated `context.reading_events`: when the player reads a terminal entry or a magazine, a
terminal or the Pip-Boy plays a holotape, or (with mods) the player reads a book, the client copies its title and text (bounded) and publishes
it as one `payload.reading_event` on its own context. The server records it so **only the addressed
(target) NPC** can recall it. It is copied game text and the fact that the player opened it. It never
claims that anyone else read, heard or understood it.

**Paper notes are private and are never captured by this feature.** They stay under the readable-notes
design ([READABLE-NOTES.md](READABLE-NOTES.md): shared only by an explicit `/share-note` to the one addressed NPC).
The adapter skips any book record that carries the vanilla note keyword, and the `note` kind does not exist in
this schema. Terminal entries stay automatic, target-only captures: a terminal is world text, a note a personal
item.

On the server these are Fallout 4 "readables" (`core_readable`, `server/managers/ReadingManager`). Only
terminal entries, shared notes and mod books are read aloud by the addressed NPC; a magazine is stored but only
commented on, and a holotape (it already speaks) is a history mention with no stored text. The wire `kind`
values below are unchanged.

Source: `src/fallout/flat/flat_reading_events.hpp`, `src/fallout/holotape_reading.hpp`, `src/core/reading_event.hpp`,
`src/client/reading_event_delivery.hpp`; schema `protocol/v2/schemas/reading-event.schema.json`
(its own names; it shares no schema, fixture or status flag with the readable-notes work).

## Contract

- The capability is advertised by the flat client and used only after the server's init
  acknowledgement carries `status.reading_events: true`. Older servers never acknowledge it, so no
  `reading_event` key ever reaches their closed context schema.
- One reading per context: `event_id` `reading:<n>`, `kind` (`book`, `magazine`, `holotape`,
  `terminal`), `title` (at most 128 code points), `source` (form ID and origin plugin of the book,
  terminal or holotape), `text` (optional, at most 4000 code points), `text_truncated`, `age_ms`.
  Sound-only and program (game) holotapes and anything whose text could not be read carry the title only.
- The context carries the addressed actor as its `target` (the same default target an ordinary context
  would address). With nobody addressed, the reading is sent without a `target` only while the private
  narrator is granted (`status.private_narrator`), so `/narrator read` can read it aloud; the server stores
  it with an empty people token that no NPC or player-side reader recalls. Without that grant it is dropped
  on the client and never sent.
- The client strips Scaleform markup and alias placeholders, turns `[pagebreak]` into a blank line,
  drops control characters and malformed UTF-8, and cuts at a code-point boundary. The server
  re-checks every bound and neutralizes quotes and line/bidi controls before the prompt. Text beyond
  4000 code points is cut and flagged, never summarized.
- The same item (kind, form, title) read again within 10 minutes is not a new reading, but only a reading
  that was accepted for delivery starts that window; a dropped one stays readable. Four captures queue
  per session; overflow drops and is logged as a loss count, never waits on the game thread. A retry
  reuses the original capture, `event_id` and scene, so a lost response never duplicates a row.
- The server stores one `reading_event` row in the existing observation timeline (no table of its
  own), visible to the target only (a player-only reading: to nobody). See the server's `docs/READING-EVENTS.md`.

## Capture limits (not checked in game)

- Books and magazines are found by pairing the player's activation of a book reference with the book
  menu opening within three seconds. The candidate is dropped when nothing claims it, when the player
  activates anything else first, and when the Pip-Boy is open at that moment (another item).
- A book or magazine opened from the Pip-Boy inventory comes from the verified flat 1.11.240 BookMenu open
  hook of the readable-notes design ([READABLE-NOTES.md](../READABLE-NOTES.md)): when that hook admits a fresh,
  visible read while the Pip-Boy is open, the same BOOK form and displayed body are also offered here, unless
  the record carries the note keyword. The note path is unchanged. An offer not polled within three seconds is
  dropped. When the hook is not installed or not owned, inventory reads are missed, as before.
- A holotape the player plays from the Pip-Boy (`fallout/holotape_reading.hpp`) is found by the player's current
  holotape (`PlayerCharacter::currHolotape`) changing, and on flat also by the Pip-Boy's holotape load
  (`PipboyManager::holotapeToLoad`); both are plain member reads of the pinned layouts, no hook or audio call. One
  start reports once. A tape already current when a save loads, or a paused tape resumed, is not a new start, and
  while a terminal is open the terminal entry owns the tape. The title comes from the note; the text, bounded like
  any reading, is the terminal screen of a terminal tape or the subtitles of a scene tape's dialogue actions in
  phase order, only from topics with exactly one response record (a conditional variant is left out, not guessed).
  Sound-only voice tapes and program tapes (the Pip-Boy games) carry the title alone. Terminal-launched holotapes
  use the same text. On VR this rides the reading text switch and its checked IDs; the Pip-Boy load signal is
  flat only. Not confirmed on a running game.
- A terminal entry is reported only when the terminal menu's own last-selection record names a
  text or holotape entry of the current list. The server keys a stored entry by its terminal and title
  (`#<title>`); an index-based key would survive duplicate titles but needs a Creation Kit check first. Anything else reports nothing rather than guessing. That
  record's meaning is read from the CommonLibF4 layout and has not been confirmed on a running game.
- Magazine and note exclusion rely on the vanilla `ObjectTypeMagazine` / `ObjectTypeNote` keywords. If a
  note record lacks that keyword it would be treated as a book; this needs an in-game check.
- The adapter registers an ordinary activation event sink, not an address-audited hook. It fails
  closed (no registration, no capability) when the event source is unavailable.

No gameplay evidence exists. Everything above the adapter is covered by native unit tests and
the golden fixtures; the adapter compiles in the flat lane only.

## Optional VR observations

From the client directory, run
`python plugin/build_vr_observations.py --compiler <Caprica.exe> --imports <local-pex-directory>`
with the pinned 0.1.5 compiler and original game script imports. The independent add-on in
`out/vr-observations/Data` contains SYNTHVRObservations.esp and Scripts/SYNTHVRObservations.pex.
The builder checks the source and both output hashes and reads back each file. A source change
requires reviewing and updating the canonical hashes together.
Keep both together. Its start-enabled quest registers for player sleep and wait and watches up
to 16 nearby perk magazine references every three seconds. Runtime qualification is pending.

On VR 1.2.72 the loaded plugin and both VM bindings permit offering `context.vr_observations.v1`
for title and rest history only. Each feed waits for its own accepted v2 init grant.
OnRead from a watched reference sends only the resolved magazine title and base identity.
Discovery can miss fast reads. No Pip-Boy, notes, terminals, body text or automatic narration.
The usual ten-minute repeat suppression and addressed actor or private narrator scope apply.

A matching stop reports sleep or wait as completed or interrupted through a fixed `synthvr`
mod_event. A start alone, a menu cancellation before start and a clock change report nothing.
The history audience is the captured scene after closing the menu. Ignoring mod_event suppresses
these rows too. There is no Smart Wait, diary trigger or public mod event submission on VR.
