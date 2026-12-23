# Narrator

Private narrator domain (`Synth\Managers\Narrator\*`).

| Class | Role |
| --- | --- |
| `PrivateNarratorManager` | One private narrator request: command, typed, push-to-talk or scene turn, or the receipt of a reply. Storage goes through `PrivateNarratorDao`; provider and speech calls run outside every transaction. Also `/narrator read` (see below). |
| `PrivateNarratorProtocol` | The capability gate, the trust-boundary shape of the three narrator events and the lane-state capture on a context claim. `lib/synth_private_narrator.php` keeps the legacy function names as thin hooks over it. |
| `NarratorSettings` | The Narrator page's settings (scope `narrator` of `core_config_setting`): the classic page's defaults, ranges and checks, all checked before any write, with the narration switches mirrored into the general scope (`GET`/`PATCH /api/v1/narrator/settings`). |
| `PrivateNarratorLibrary` | The Narrator page's private narrator library (R13c): list, save (a new immutable revision, or a new narrator up to 16) and retire, each retiring the replies still waiting on the older revision, and the all-or-nothing import of a narrator export (`GET`/`POST /api/v1/narrator/private`, `POST .../import`, `POST .../{id}/retire`). |
| `NarratorBehaviour` | One narrator's own settings, stored with each revision: the checked fields, the overlay on the shared settings (the lead voice's decides admission) and the own prompt that leads a cue's request. |
| `PrivateNarratorActions` | Typed actions after a reply to the player's own line (`narrator.actions.v1`): the offered cheat actions (switched on for the narrator, flat with player confirm), the closed model choice bound to the selected catalog revision, server-resolved item, place and bounded amount, and the player-confirmed wire action. Bring NPC (`action.bring_npc`, off by default) offers the registered NPCs of the playthrough that the player's line names by full or given name (at most 8; two NPCs of one name are both left out), not one brought in the last 10 minutes, and nothing after 20 applied moves in the playthrough; the target is the chosen NPC and the game runs the NPC editor's Bring here after Yes. |
| `PrivateNarratorLane` | The private narrator the current v2 session selected, for the ordinary pipeline: inline narration's voice, and keeping the old Narrator out of ambient bored routing. |
| `PrivateNarratorTriggers` | Automatic private narrator lines (`narrator.triggers.v1`): which kinds the Narration page switches on, the admission check (switch, chance, cooldown claimed in `core_narrator_trigger`) and the label, request and quoted facts of an admitted cue. Smart Wait (`narrator.smart_wait.v1`) narrates the player's own description of a finished wait once in two to four past-tense sentences in the third person (light, weather, small moments). Its `<wait>` facts carry the duration, the description, `people_nearby` (derived from `peopleNearbyEntries()`: up to 12 unique non-player, non-legacy-Narrator actors from the claimed snapshot's target and audience, then "N more") and, when available, `before_wait` (up to 8 visible public history lines the player witnessed in the game hour prior to estimated wait start, bounded to 800 tokens / 3,200 characters, excluding private narrator transcripts, whispers, pending/hidden/unheard rows, idle noise and events at or after the wait). Smart Wait omits private narrator history, player background, current scene and second-person private-addressing framing. When generated, `PrivateNarratorDao::recordGenerated()` atomically records the narrator's account (never the player's typed wait description) as one emitted `infoaction` history event (`party.source = "smart_wait"`, scoped by `synth_dialogue_hearer_ids`) for those up to 12 nearby NPCs (zero nearby NPCs writes nothing; one `(session_id, generation, request_id)` writes at most once), visible to those nearby NPCs in both `ContextHistoryDao::dialogueRows()` and `SaveDao::conversationRows()`, hidden from absent NPCs, and discarded on rollback to a save before the wait. The request is the editable Prompts Manager entry `narrator_smart_wait` (custom, else default, else the built-in wording; `PromptManager\PromptDefaults`); the first Smart Wait or Prompts Manager listing adds or refreshes that default without touching a saved custom override; the third-person, privacy and faithfulness rules sit in the fixed `<wait>` system block, so an edit cannot remove them. It has only its switch (off by default) and makes no extra model call. The welcome, random, bored, quest and readable requests are editable the same way (`private_narrator_*` entries); labels and quoted facts stay fixed. Trigger kind `automation` does not pass here: `PrivateNarratorManager::scriptTurn()` takes the stored line of a running script (`core_automation_job`, kind `narrate`) once and settles it on the receipt. |
| `NarratorObjectIdentity` | Validates talking-object identities and the `narrator.object.v1` grant; see [docs/TALKING-OBJECTS.md](../../docs/TALKING-OBJECTS.md) and the section below. |

The contract (`NarratorOutput`, `NarratorRejected`) stays in `core/contracts/narrator.php`; contracts do not move into a
manager.

## Private conversation

Revision offers and selection switches are separate operations on the displayed immutable state. Only a player
answer changes that state. Guest preferences use a separate revision per playthrough and start empty. Each
invitation belongs to the live session and turn, becomes usable after completed audio, and is consumed under
the lane lock. A guest reply links to the previous speaker in the transcript and its own previous entry in its
persona history. See [Private narrator](../../docs/PRIVATE-NARRATOR.md) for the controls.

## Reading aloud (`/narrator read`)

`narrator_command` action `read` (flat; no capability of its own, since the manifest is full: the event lists
`context.reading_events` or `note.share.v1`) with `op` `start`, `next` or `stop`. The selected
narrator reads, word for word in its own voice and with no model call, the readable the player opened last on this load
(session and generation): the newest reading capture or note share. Only a terminal entry, a mod book or a note the
player already shared has stored text in `core_readable`; a magazine or holotape is refused (`reading_kind_unsupported`),
and private note reads never qualify. The text never comes from the request.

The player does not need to address anyone. While the private narrator is granted, a terminal entry or mod book the
player reads alone (no context target) is still stored, with an empty people token that no NPC or player-side reader
matches, so `/narrator read` finds it and no companion recalls it (ReadingManager README, "Who can recall it").

- Passages are `CompanionReading::lines()` and `passage()` (600 characters, 8 lines); the first opens with the title.
- `core_narrator_reading` (migration `Version20261230110000`) keeps one position per playthrough and session: the load,
  narrator, readable, text SHA-256, next line and `reading`, `finished` or `stopped`. A changed text restarts it.
- Each passage read adds one narrator transcript line, "(reads Title, part n of m)", and a new state. The passage is
  voiced before the position moves, so a failed voice reads the same passage again. No receipt follows.
- The answer's `narrator_state` carries `reading` (title, status, passage, passages) and a `narrator_reply` with the
  passage. `reading_busy` while a companion reads aloud on this load (`core_companion_reading`); `reading_none` for
  `next` or `stop` with nothing being read.
- `NARRATOR_READING_COMMENTS` (default off: one model call per passage) adds one short remark through the narrator's
  connector, outside every transaction, when it fits the 1000-character reply.

## Talking objects (`narrator.object.v1`)

A talking object is a definition with `scope = object` (`core_narrator_definition.scope`, fixed at creation, plus
`object_hint`; migration `Version20261231100000`). The library lists objects apart from narrators; `select`, offers
and guests refuse them.

- `bind_object` writes a child state with cause `bind`: the definition's current revision is applied (counted against
  the 16 per save) and `core_narrator_state.objects[definition_id]` records `{ref_plugin, ref_id, base_plugin,
  base_id}`. One object per definition and one definition per object, checked against the parent under the claimed
  request lock in the same transaction; a binding is never replaced. Refusals: `narrator_object_bound`,
  `narrator_object_invalid` (not object-scoped), `narrator_object_unavailable` (no grant).
- An object turn (`typed` or `voice` with `object`) ignores the selection. The object must equal the stored binding
  exactly (`narrator_object_unbound`, `narrator_object_mismatch`). Its history is the object's own chain
  (`persona_heads[definition_id]`); the shared transcript head and the selection do not move. The input is recorded
  before the provider call, and the reply joins the chain only on its completed-audio receipt. Provider and speech run
  outside every transaction; no NPC history, memory, diary or action offer is touched.
- `transcript` with `definition_id` pages that object's chain with the state-bound cursor.
- `narrator_state` adds `object_definitions` and `objects` for a client with the grant. Init grants `narrator_object`
  with `private_narrator` when the client lists `narrator.object.v1`; the storage check covers the object columns.

## Addressed roster narrator (`/narrator talk`, on `narrator.roster.v1`)

`/narrator talk <name>`: a `typed`, `voice` or `scene` turn with `addressed: true` goes to an applied,
unselected roster narrator (`addressedTurn()`). It copies the object turn: the definition must be in the state at
narrator scope and not selected (`narrator_address_invalid`; not applied is `narrator_definition_unknown`), it uses
its own profile, voice and `persona_heads[definition_id]` chain, the input is recorded first and the reply joins the
chain only on its completed-audio receipt. The selection and the shared transcript head stay; no guests, conversation
settings or action offer. The receipt tells it apart from a selected turn because its input is not the shared head.
`transcript` with that `definition_id` pages its chain, and the answering `narrator_state` carries `addressed_id`.
It has no capability or init grant of its own, because the flat v2 manifest is full: it rides on the private narrator
grant and `narrator.roster.v1`. A turn from a client without the roster is refused with `narrator_address_unavailable`.

## Chorus (`/narrator chorus`, on `narrator.conversation.v1`)

A `typed` or `voice` turn with `group: true` names the selected narrator (the lead voice) and needs the conversation
grant and a conversation with at least one included narrator (`narrator_chorus_unavailable` otherwise). After
transcription, `route()` picks the answering member before anything is recorded: the one member whose name, or one
capitalised word of three or more letters of it, opens the line followed by `,`, `:` or the end (`named`; a form two
members share names nobody); else, with `NARRATOR_CHORUS_DECISIONS` and a usable Jev `CORE_CONNECTOR_DECISION`, one
`narrator.chorus_route` decision among numbered members with an `everyone` option (`decided`); else the lead (`lead`).
The input joins the shared transcript under that member (`recordInput(..., group: true)`), the selection stays, and
the turn's `narrator_state` alone adds `chorus` (lead first), `routed_id` and `via`, so older clients never meet them.
Only the lead voice may offer an action.

Automatic comments: a `trigger` turn with `speaker_choice: true` (also on the conversation grant) reads the
conversation only after `PrivateNarratorTriggers::admit()` passed, so a refused cue never asks anything. With the
conversation's `automatic` set to `decide` (default `lead`, saved by POST `narrator/private/conversation`), two or
more members and a `welcome`, `random`, `bored`, `quest` or `readable` cue, `automaticSpeaker()` asks one
`narrator.automatic_speaker` decision among the numbered members (no `everyone` option; context: the event, the
scene's location and weather, a note's title). No choice, an unsure answer, a timeout, no usable decision connector
(`NARRATOR_CHORUS_DECISIONS` off) or a member whose provider or voice is unusable leaves the lead voice (`lead`). A
decided member speaks with its own revision, profile, voice and persona history; its input joins the shared transcript
under that member (`recordInput(..., group: true)`) and the selection stays. The state adds `chorus`, `routed_id` and
`via`. No action is offered and no guests follow. `smart_wait` and `/narrator read` stay with the lead voice.

Guests: without the switch the chance roll draws them at random up front, as before (`guestCandidates()`: in a chorus
chain any other member, the lead voice too). With the switch, every line rolls the chance on its own and a passed roll
asks one `narrator.next_speaker` decision (who of the others speaks next, or nobody), up to the conversation's limit
(1 to 3). The invitation carries `group` (so `claimGuest()` admits the lead) and, with the switch, `spoken`. Decisions
run outside every transaction, are bounded at 5 s, never fall back to a chat model and log no lines.

## TurnNarratorInit

`TurnNarratorInit::init()` readies the Narrator for a legacy turn, formerly `processor/narrator_init.php`. A Narrator
without a profile gets the default Narrator profile (or profile 1); one without a voice gets `TheNarrator`. It returns
the Narrator, or null when it could not be created. Moved unchanged (R07b).
