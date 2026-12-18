# Narrator

Private narrator domain (`Synth\Managers\Narrator\*`).

| Class | Role |
| --- | --- |
| `PrivateNarratorManager` | One private narrator request: command, typed, push-to-talk or scene turn, or the receipt of a reply. Storage goes through `PrivateNarratorDao`; provider and speech calls run outside every transaction. |
| `PrivateNarratorProtocol` | The capability gate, the trust-boundary shape of the three narrator events and the lane-state capture on a context claim. `lib/synth_private_narrator.php` keeps the legacy function names as thin hooks over it. |
| `NarratorSettings` | The Narrator page's settings (scope `narrator` of `core_config_setting`): the classic page's defaults, ranges and checks, all checked before any write, with the narration switches mirrored into the general scope (`GET`/`PATCH /api/v1/narrator/settings`). |
| `PrivateNarratorLibrary` | The Narrator page's private narrator library (R13c): list, save (a new immutable revision, or a new narrator up to 16) and retire, each retiring the replies still waiting on the older revision (`GET`/`POST /api/v1/narrator/private`, `POST .../{id}/retire`). |
| `PrivateNarratorActions` | Typed actions after a reply to the player's own line (`narrator.actions.v1`): the offered cheat actions (switched on for the narrator, flat with player confirm), the closed model choice, server-resolved item, place and bounded amount, and the player-confirmed wire action. |
| `PrivateNarratorLane` | The private narrator the current v2 session selected, for the ordinary pipeline: inline narration's voice, and keeping the old Narrator out of ambient bored routing. |
| `PrivateNarratorTriggers` | Automatic private narrator lines (`narrator.triggers.v1`): which kinds the Narration page switches on, the admission check (switch, chance, cooldown claimed in `core_narrator_trigger`) and the label, request and quoted facts of an admitted cue. Smart Wait (`narrator.smart_wait.v1`) tells the player's own description of a finished wait back once, privately; it has only its switch (off by default). |
| `NarratorObjectIdentity` | Validates talking-object identities and the `narrator.object.v1` grant; see [docs/TALKING-OBJECTS.md](../../docs/TALKING-OBJECTS.md). |

The contract (`NarratorOutput`, `NarratorRejected`) stays in `core/contracts/narrator.php`; contracts do not move into a
manager.

## Private conversation

Revision offers and selection switches are separate operations on the displayed immutable state. Only a player
answer changes that state. Guest preferences use a separate revision per playthrough and start empty. Each
invitation belongs to the live session and turn, becomes usable after completed audio, and is consumed under
the lane lock. A guest reply links to the previous speaker in the transcript and its own previous entry in its
persona history. See [Private narrator](../../docs/PRIVATE-NARRATOR.md) for the controls.

## TurnNarratorInit

`TurnNarratorInit::init()` readies the Narrator for a legacy turn, formerly `processor/narrator_init.php`. A Narrator
without a profile gets the default Narrator profile (or profile 1); one without a voice gets `TheNarrator`. It returns
the Narrator, or null when it could not be created. Moved unchanged (R07b).
