# Private narrator

Create named definitions with **New Narrator** on the server's Narrators page. A definition has a name,
personality, background, speaking style, voice and optional profile. Saving an edit creates an immutable revision.
The profile supplies the model and voice provider; a blank profile uses the server's default narrator profile.

Open SYNTH chat and type `/narrator` for help:

- `/narrator list` lists available definitions.
- `/narrator select <number or name>` applies the library's current revision and selects it.
- `/narrator retire <number or name>` removes a narrator from this save's roster.
- `/narrator accept` / `/narrator decline` answers an update sent from the Narration page.
- `/narrator talk` directs typed chat and push-to-talk to the selected private narrator.
- `/narrator talk <number or name>` talks privately to another narrator in this save's roster; see below.
- `/narrator chorus` talks to the whole chorus: the selected narrator and its invited guests; see below.
- `/narrator npcs` returns to ordinary NPC input.
- `/narrator scene` requests private commentary on the captured scene.
- `/narrator transcript` opens the latest transcript page in chat; `/narrator older` opens the previous page.
- `/narrator cancel` stops the current private reply.
- `/narrator wait <what happens>` (flat) holds a Smart Wait description for your next wait; see below.
- `/narrator read`, `/narrator read next` and `/narrator read stop` (flat) read what you just opened aloud; see below.

An acknowledged context checkpoint captures the applied revisions, selection and transcript branch. The next
game save stores that existing checkpoint. A save made before the latest acknowledgment keeps its older state.
Loading restores the saved state; newer library edits remain available to apply explicitly. A save without private
narrator state starts empty. A save can apply up to 16 definitions; only `/narrator retire` removes one.

Player input is recorded before the model request. A narrator reply enters the transcript only after the client
reports completed audio for the exact session, turn, definition revision and parent state. Cancellation, editing,
selection changes and session replacement invalidate pending output. Text-only presentation is not proof of audio.
Provider settings and profile contents are read live. Voice input uses the definition, private history and authored
player background; typed turns may add copied scene facts. Private content stays outside NPC history and journals.

## One narrator's own settings

The narrator's editor can set these for one narrator. A setting left on **Shared setting** follows
**When It Speaks** on the built-in narrator's **Behaviour** tab, so a narrator that sets nothing behaves as before.

- **Automatic comments**: each switch, chance and cooldown of the automatic lines below. The lead voice's values decide
  whether a line happens.
- **Automatic comment prompts**: a short text that leads the request when this narrator speaks that line. The built-in
  rules still follow.
- **Reading**: lines in one passage (1 to 8) and the remark after a passage.
- **Reads all narrators** (off): it also reads recent shared lines of the other narrators in this save. Lines from
  `/narrator talk <name>` and talking objects stay private.
- **World Knowledge** (off): its replies to you get the articles that match the place and your line. Knowledge tags limit
  which articles it knows; no tags means all of them. This is a database search, not a model call.
- **Author direction** and **Goals**: added to every turn of this narrator.

They are saved with the revision, so a save uses the ones it applied. Send the new revision to the game to use an edit.

## Import and export

**Export** saves narrators to a JSON file: text, voice, profile name and own settings, with no keys and no dialogue.
**Import** adds every narrator in such a file, or none when one is invalid or the library has no room. A profile is
matched by its exact name; without a match the narrator uses the default narrator profile. A file is at most 1 MiB.

## Automatic lines

The selected private narrator can also speak on its own. **When It Speaks** on the built-in narrator's **Behaviour** tab
switches each kind on; all are off by default:

| Kind | When the game offers it | Server check |
| --- | --- | --- |
| Welcome | The first quiet moment within two minutes of loading a save | Once per loaded game, welcome cooldown |
| Quest | A quest journal change that no nearby NPC reacted to | Quest comment chance and cooldown; names come from the playthrough's quest memory |
| Note | The first quiet moment within a minute of reading a note (flat) | Note comment cooldown; the note's text is quoted data |
| Bored, random | A quiet spell of `bored_event_seconds` (60 s by default) with no speech, request or combat; the two alternate when both are on | Bored chance (60 s floor) or random chance and cooldown |
| Smart Wait | After a wait you described with `/narrator wait` reaches its chosen end (flat) | Switch only; one reply per wait. See below |

A line goes only to the narrator the save selected, never while a narrator reply is playing or the player is talking
to an object. A refused cue records nothing and shows nothing. An admitted cue records a short label such as
"(The game was loaded.)" as the player's side of the transcript, like scene commentary.

## Talking to another roster narrator

With two or more narrators in the save's roster, `/narrator talk <number or name>` speaks privately to one that is
not selected. The game says "Speaking privately to <name>". Typed chat, push-to-talk and `/narrator scene` then go
to that narrator, in its own voice and profile and with its own history. The selected narrator stays selected and
keeps its automatic lines, reading and Smart Wait. `/narrator transcript` shows the addressed narrator's own lines.

- `/narrator talk` with no name returns to the selected narrator; `/narrator npcs` returns to NPCs.
- Selecting a narrator, retiring the addressed one or loading a save ends the address. It lasts for this game
  session only, like talking to an object.
- Nothing runs until the player talks. Each turn is one model and voice request. No guests join and no game action
  is offered. It works on flat and VR with a server that has the private narrator and its roster.

## Talking to the chorus

The chorus is the selected narrator, the **lead voice**, and every narrator ticked **In the chorus** on the
Narrators page that is in the save's roster. With two or more members, `/narrator chorus` sends typed chat and push-to-talk to the
whole chorus for this game session. The selection never changes.

- A line that opens with a member's name, or one capitalised word of it, followed by a comma, a colon or the end of
  the line ("Ivo, what do you make of this?") is answered by that member. A word two members share names nobody.
- Any other line goes to the lead voice. With **NARRATOR_CHORUS_DECISIONS** on, the decision connector
  (`CORE_CONNECTOR_DECISION`) picks the member instead; a line for everyone, an unsure answer, a tie or a failure
  still goes to the lead voice.
- After each line the **chance to join** roll decides whether another member reacts. With the switch on and a usable
  decision connector, a passed roll asks the decision model who would speak next, or nobody. Otherwise a member is
  drawn at random, as for guests. In the chorus any other member may react, the lead voice too.
- **Extra replies** (1 to 3) caps the reactions after one player line. A new line, a change of place or a load cuts the
  chain, as for any narrator reply.
- Only the lead voice may offer a typed narrator action. `/narrator transcript` shows the chorus's shared lines, each
  with its speaker.
- `/narrator talk`, `/narrator talk <name>`, `/narrator npcs` or talking to an object leaves the chorus.

**Automatic comments** in the **Chorus** card (a narrator's **Behaviour** tab) decides who makes the chorus's welcome, random, bored, quest and
note comments. **Lead voice only** (the default) keeps them with the lead voice, as before. With **Decision model
picks** and two or more members, the lead voice's switches, chances and cooldowns still decide whether a comment
happens. Then the decision model picks the member who fits the moment, and that member speaks with its own prompt,
persona, profile, voice and history. No choice, an unsure answer, a timeout, or no usable decision connector
(**NARRATOR_CHORUS_DECISIONS** off) leaves the line with the lead voice. No chat model is asked, no game action is
offered, and the selection never changes. Smart Wait and `/narrator read` stay with the lead voice.

Name routing costs nothing. **NARRATOR_CHORUS_DECISIONS** is off by default because each pick is one extra decision
call (about five seconds at most, run outside every database transaction, with no line or reply logged). The chorus
rides on the conversation grant (`narrator.conversation.v1`) and needs no new client capability.

## Smart Wait (flat)

Describe what happens while you wait, then wait, and the selected narrator tells only you what happened. Switch
**Smart Wait** on under **When It Speaks** first; it is off by default and costs one model call per described
wait.

1. Type `/narrator wait <what happens>` in SYNTH chat: one line of up to 500 bytes.
2. Within five minutes, sit down and wait in the game's Wait menu.
3. When the wait reaches the hours you chose, the narrator tells it in two to four past-tense sentences.

A sleep, a wait that was cut short, a load, or no wait within five minutes drops the description, and the game says so.
The description is never sent to NPCs or their history; it appears only in the narrator's private transcript.

## Reading aloud (flat)

The selected narrator can read what you just opened aloud, in its own voice, word for word. It makes no model call.

1. Open a terminal entry or a mod book, or share a note with a companion.
2. Type `/narrator read`. The narrator reads the first passage, starting with the title.
3. Type `/narrator read next` for the next passage, or `/narrator read stop` to stop.

The chat line shows where you are, for example "part 2 of 5". A passage holds up to 600 characters. The text comes
from what the server stored when you read it, never from the command. Magazines and holotapes are not read. Private
notes are read only after you share them. While a companion is reading aloud, the narrator waits. Each passage adds one
line such as "(reads Field Report, part 2 of 5)" to the private transcript.

`NARRATOR_READING_COMMENTS` (off by default) adds one short remark after each passage. Each remark is one model call.

## Actions (flat)

On the narrator's **Behaviour** tab, switch **Narrator actions** off to turn off all action
offers for that narrator. Save the edit, then apply the new revision to the playthrough with **Send rev … to game**
or `/narrator select <number or name>`. Switching to a revision already in the save keeps that revision's setting.
Older revisions follow the Action Catalog. Editing with an older dashboard preserves the previous choice.

With the switch on, enable individual actions for the narrator in the **Action Catalog**. They default to off.
After answering your typed or spoken request, the selected narrator can offer at most one action. A separate
model choice picks the action. The server looks up the requested item, place or person.

- Give up to 1,000 caps or up to 10 of an item.
- Fast travel to a discovered map marker outside combat. Only the player moves.
- **Bring NPC** moves an existing registered character to your side. Use a name that identifies one person in
  this playthrough. It cannot create a character.

After the reply finishes playing, the game asks **Yes / Cancel** and checks the action again. Every action
requires your confirmation. A confirmed action records a receipt without an extra line. Talking objects and VR
never offer these actions.

## Inline narration

When inline narration speaks in the narrator voice and the save has a private narrator selected, the stage
directions use that narrator's voice and profile instead of the old Narrator's. With a private narrator selected,
ambient bored exchanges no longer route to the old Narrator; the private narrator's own bored lines replace them.

## Roster

The narrators a save applied are its roster. `/narrator retire <number or name>` removes one from this save: the
selection clears when it was the selected one, its transcript stays, and the library and older saves keep it. The
next save stores the smaller roster.

On the Narrators page, choose the save beside the letters. **Make active** selects a narrator at the revision already
in the save. **Send rev …** updates a revision while keeping the selection. Answer either offer in game with
`/narrator accept` or `/narrator decline` within ten minutes. An offer follows its exact narrator checkpoint.
If the conversation moved on, refresh the page and send a new offer.

The chorus starts empty. Tick **In the chorus** on a narrator's card to let it join as a guest. The **Chorus** card on a
narrator's **Behaviour** tab sets the chance and a limit of one to three extra replies. Each change saves at once. The guests also make up the chorus (`/narrator chorus`). These preferences apply across the playthrough. Only invited narrators
present in the loaded roster can join. The selected narrator and guests share recent private conversation on
this save branch. Each guest uses its own model and voice after the previous line finishes playing. Guests
cannot offer game actions. Use **Clear the chorus** to stop sharing.

This capability is separate from the legacy **Narrator** chat mode. Older servers keep that mode and refuse the
private controls. Flat gameplay, VR headset presentation and actual microphone/provider quality require separate
acceptance; builds and disposable HTTP tests do not establish those results.

**Talking objects.** Choose **Scope: Talking Object** on Create, and optionally add an **Object hint** (what the
thing is, up to 200 characters). The scope cannot change later. Talking objects are listed under their own heading and
are never selectable or offered. In game, look at a terminal, radio or other object, run `/narrator object bind <number
or name>`, then `/narrator object talk`. The object answers in its own voice, with its own private transcript in the
save. Each turn is one model and voice request; nothing runs until the player binds an object and talks to it. See
[TALKING-OBJECTS.md](TALKING-OBJECTS.md).
