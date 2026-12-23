# DialogueManager

## Saved songs

Address one registered NPC in Standard mode and type `/talk /song blue-road`.
This explicitly selects a recording. Ordinary requests
and generated text cannot start playback. No music service, filler or speech synthesis runs.

To opt in, install a recording you may share with game clients in
`/var/lib/synth/songs/<playthrough_id>/<profile_id>/<identity_id>/blue-road.wav`.
Use the exact identifiers from the server. This query lists registry bindings before live checks.

```sql
SELECT a.playthrough_id, n.profile_id, a.id AS identity_id, a.origin_plugin, a.full_form_id
FROM core_actor_identity a JOIN core_npc n ON n.actor_identity_id = a.id
WHERE a.game = 'fo4';
```

Keep the tree operator-owned and readable by the server. Use regular files without links,
a name of 1 to 48 lowercase ASCII letters, digits, underscores or hyphens starting with a letter
or digit, and mono 24 kHz signed 16-bit PCM WAV with a standard 44-byte header, up to three minutes.
The filename without the extension selects the track. Remove it to stop future selection.
This library is shared across saves within the same playthrough and profile binding.
Playback copies the recording to the normal content-addressed media cache. Removing the
source does not revoke a cached copy or interrupt a running line. Use only nonprivate media.

The claimed snapshot must identify both living actors outside combat. The performer must
be nonhostile, standing and unarmed or holstered. An owned conversation hold is allowed.
Missing evidence or invalid media rejects the command. The existing NPC speech queue owns
menu pause, interruption, spatial mix and cancellation. A caption identifies the request.
Only an audio completion receipt records spoken delivery. Text fallback records presentation.

## Scheduled reprises

Off by default. Use the existing idle NPC schedule. It needs a quiet client, automatic
activation, Standard mode, an eligible nearby pair and audio support. A song replaces
one ambient exchange when the scheduled speaker matches. There is no separate timer.
Ordinary ambient dialogue, including its usual model costs, remains enabled when no
reprise qualifies. Playback uses no model, generation, speech synthesis or follow-up reply.

1. Once per installation, create a regular file at `/var/lib/synth/songs/.ambient-plays`
   containing exactly `plays-v1` and a line feed. Give the server group read/write access
   (0660). Keep this ledger across restarts. Never overwrite it to enable another performer.
2. In the exact performer directory, create an operator-owned, server-readable regular
   file named `.ambient-song`. Write one track name, one space and its reviewed lowercase
   SHA-256 from `php bin/songs.php list` with the performer arguments. Use no extension.
   Only curated or approved recordings qualify. A different digest requires fresh consent.
3. Remove `.ambient-song` to opt out. Coordinate edits while idle. Previously started
   playback and explicit commands are independent.

One performer can start at most once every five minutes across profile changes. All
performers together get five starts per UTC day. The ledger counts reservations even
on failure or cancellation. A busy, missing or malformed ledger prevents a reprise.
These limits apply only to scheduled playback. Generation still needs separate consent.

## Request a new song

Use Standard mode with the intended performer. Type `/talk /song list 1` to browse four
recording names per page. The list excludes drafts. Playback validates the audio again.
Type `/talk /song request westbound 30 acoustic swing | Down the blue road` to suggest
a name, seconds, style and original lyrics. Use one line. The first pipe separates
style and lyrics. This sends text to the game server and may appear in event history.
A saved request persists across interruption and reload like the performer's repertoire.
No game command authorizes generation.

To opt in, the operator creates an empty regular `request.txt` in that exact performer
directory, owned by the operator with server group and mode 0660. Keep all directories
and recordings read-only for the server. Only one request can wait per performer.
Using the identifiers below, review the actual input and compute cost before proceeding.

```sh
set -- PLAYTHROUGH PROFILE_ID IDENTITY_ID
php bin/songs.php pending "$@"
php bin/songs.php fulfill "$@" REQUEST_SHA256 --accept-generation-cost
```

Use `decline "$@" REQUEST_SHA256` instead of fulfill to free the slot without generation.
Fulfill consumes the request before submitting once to local ACE-Step. Keep the hidden
`.claimed-*` receipts in generated even after removal. If execution stops, inspect the
local job queue and drafts before considering a fresh request. Decline any still pending
claimed request. If a write was interrupted and pending cannot parse the file, inspect
and empty it offline. Listen and approve the separate audio digest as below. Request
playback in a new turn with `/talk /song westbound`.

## Compose from a refrain

Type `/talk /song compose dusk 30 Bring the lantern home` to suggest an acoustic folk
song. Supply an original refrain of 1 to 120 characters without brackets or pipes.
Include a letter or number. Try an imperative like `Carry the water` for a
question and answer, `Moonlight over Quincy` for a returning image, or
`Fog lifts; bells ring; we sail` for a round. Longer durations let the singer
return through the phrases. Other lines use echoes, including a repeated hook
or spelling chant for one word. Try `We crossed the river` to turn a memory into a promise. This is local wordplay with a small English verb vocabulary.
Use `/song request` for exact lyrics. The slot stores the expanded words.
Review older pending songs as saved, even if a new composition would differ.

Preview either command from standard input with `php bin/songs.php preview "$@" < dusk.txt`.
This only prints the name, seconds, style and lyrics. Check them before commissioning.
For exact approval of an existing request use its `pending` digest.

An operator can also prepare a draft without a game session. Save the command
without `/talk` in a private text file and use the identifiers above. Choose **one**
of these modes.

```sh
printf '%s\n' '/song compose dusk 30 Bring the lantern home' > dusk.txt
php bin/songs.php compose "$@" dusk --accept-generation-cost < dusk.txt
```

To preapprove one matching in-game request instead, run this one-shot worker.
It accepts an existing or incoming request for up to 60 seconds in this example.

```sh
php bin/songs.php await "$@" 60 --accept-generation-cost < dusk.txt &
```

The window is 1 to 300 seconds. Either `/song compose` or `/song request` input
works with `await`. The name, duration, style and expanded lyrics must all match.
A mismatch stops the worker without submitting. If the performer is busy, the worker
retries within the original consent window. Inspect the slot
with `pending`. Stop the worker before submission to withdraw consent. Closing the
game does not cancel a saved request or a separate operator job. The deadline limits
submission, not the time a local job may run. Listen and approve the digest separately.

Keep `.submission-*` alongside `.claimed-*` in generated. All generation modes
reserve the exact style, lyrics and duration once per performer, even across renames,
timeouts, discards and removals. A failure after reservation can block that input
even if the service received nothing. Inspect the local queue and files before
commissioning different material. Earlier jobs have no retroactive content receipt.

## Search a performer’s recordings

Run `printf '%s' lantern | php bin/songs.php search "$@"` to match part of a name,
style or lyric. This operator command includes drafts and prints matching request
text. Keep the output private. New jobs retain the submitted words and settings
in an operator-only `generated/.synth-song-NAME.json` file until discard or removal. Keep
these files private in backups. Missing or mismatched notes and curated recordings
allow name lookup only. A leftover notes file blocks reuse of its name. Inspect it
and move it aside privately before reuse. Search never generates, approves or plays a recording.

## Operator repertoire menu

From the server directory, set the three registry identifiers as below and run
`php bin/songs.php manage "$@"`
in a trusted terminal. Enter a number to see the digest and any matching notes.
Search by typing / followed by words from the name, lyrics or style. A lone / clears
the filter. Use listen for local playback through /usr/bin/ffplay. Review the whole
recording before approving a draft. Type the action and name again when prompted.
Discard deletes a draft and remove deletes an approved generated recording. Curated
tracks are read-only. The menu never requests generation or changes the idle schedule.

## Optional lyric draft and performer voice

Use a private directory for the output. Check the saved dialogue connector ID, endpoint,
model, account balance and spending limits first. The following example authorizes
one potentially billable call to saved connector 7 for a 30-second song. Only plain
streaming openaijson routes supported by Standard dialogue qualify. The topic goes
to that connector and the usual request log may retain the exchange. Use public,
original material only. No actor record, audio, pending request or game context is sent.

~~~sh
set -- PLAYTHROUGH PROFILE_ID IDENTITY_ID
umask 0077
printf '%s' 'Lanterns in a flooded station' | php bin/songs.php lyrics "$@" 7 30 --accept-lyrics-cost > verse.json
~~~

Supply one line up to 320 bytes. The model shares the worker queue when Single Model
Mode is on. The command allows 60 seconds from launch and at most 256 output tokens,
subject to the saved limit. Keep the performer's .lyrics-* receipts. A busy scheduler
before the first send allows a manual retry. Other errors after reservation block
the same topic and duration for that performer. Stopping the command cannot recall a
dispatched request. There is no automatic retry or fallback. Local compose remains
available without a connector.

Check the four lines for originality and suitability. Edit the JSON before requesting
audio separately. Never pipe the model directly into generation. To match a performer's
approved vocal style, place one line such as alto-clear with a final LF in the exact
performer directory's .singing-voice file. Use the directory owner and mode 0600.
Choose bass, baritone, tenor, alto, mezzo or soprano followed by a hyphen and warm,
clear, raspy or airy. Use only ranges and tones approved for that performer.
The named match must agree exactly with the file. Removing the file disables future
matches. This supplies vocal direction to local synthesis. It cannot guarantee a
specific speaker's sound. No voice samples, cloning or voice service are involved.

~~~sh
umask 0027
php bin/songs.php generate "$@" station --accept-generation-cost --match-voice=alto-clear < verse.json
~~~

The vocal direction counts toward the style limit and changes the submitted content.
Omit the match flag to keep the original style. Matching is available only for direct
generation. Review the resulting recording separately before approval.

## Local song authoring

Run from the server directory on Linux with Composer dependencies, PHP curl, FFmpeg at
`/usr/bin/ffmpeg` and a trusted local ACE-Step instance at `http://127.0.0.1:8026`.
Only generation needs the music service. Provision the exact actor directory above first.
Use a single operator account and a setgid directory with the server's read group, mode
2750 and umask 0027. Only the optional request file and shared playback ledger need server writes. Do not edit files concurrently.

1. Substitute the registry identifiers below. List curated, draft and generated files with
   durations and SHA-256 digests. Review any invalid file manually.
2. Supply a JSON file on standard input with only `style`, `lyrics` and integer `seconds`
   (10 to 180). For example, `{"style":"acoustic swing","lyrics":"[verse]\nDown the blue road","seconds":30}`.
   The file limit is 16 KiB, with 512 bytes for style and 6000 for lyrics.
   Use only authorized material. The flag consents to one submission and its compute costs.
   Generated audio must last 3 to 180 seconds. No cloud key is sent. An interrupted or timed-out job may still run locally. Check the
   service before submitting again. No automatic submission retry occurs.
3. Listen to the printed draft path. Approve only the reviewed digest to enable
   `/talk /song westbound`. Use `discard` instead to delete a draft. Use `remove` for
   an approved generated track. Neither command deletes curated recordings.

```sh
set -- PLAYTHROUGH PROFILE_ID IDENTITY_ID
php bin/songs.php list "$@"
php bin/songs.php generate "$@" westbound --accept-generation-cost < song.json
php bin/songs.php approve "$@" westbound SHA256
php bin/songs.php list "$@"
php bin/songs.php remove "$@" westbound SHA256
```

Generated tracks live under the actor's `generated/` directory. Drafts end in
`.draft.wav` and cannot be selected. A curated file with the same name takes priority,
even if invalid. Removing that curated file makes a previously approved namesake available again.

## Spectator admission

After wire validation, the game entry checks typed and recorded player input before dispatch or a request claim.
The global general setting `player.spectator` defaults to false. When enabled, ordinary speech, Auto Chat and
explicit conversation return HTTP 409 with code `spectator`. Narrator and direction modes stay on their own
paths. Only validated controls or the legacy stored mode select an exception. Text prefixes never do.
The shim passes the admission decision separately from the wire event. An exempt turn keeps that mode
through transcription and execution, ignoring later configuration changes and embedded mode fields.

## Native conversation turn

`DialogueManager::converse()` runs one explicit conversation turn (`input_text` with `payload.intent = conversation`):
admission, context, prompt, provider stream, utterance records, speech and completion. Once admitted there is no
legacy fallback; failures are terminal. It is reached through `api/v2` (`Bootstrap`), never from the legacy pipeline.

## First line and stage timing

Both `/talk` and the ordinary pipeline can stream an opening at a whole sentence boundary once it contains
at least 15 characters and a word.
The next word confirms the boundary, so a pause such as “It's nothing… just tired” stays together even across
provider updates. Titles and initials stay with the name. A short reply flushes when the stream finishes.
On `/talk`, later sentences still get their own lines and the 1,000-character cap takes precedence over joining
a short opening. The ordinary stream keeps its later-line budget, listener selection and protection for open
narration and relationship commands.

One `DialogueTiming` info record contains only the wire request ID, outcome and stage times. The native manager
writes it on return or exception. The ordinary pipeline registers it after claiming a turn and writes it at
shutdown, including early exits. Replays and pending duplicates create no record. `stages_ms` measures elapsed
milliseconds from HTTP start to the first occurrence of each stage across connector attempts.

Player and narrator publication are timed separately. `line1_published` marks the first NPC line sent.
For ordinary replies the speech status reflects the state at publication. On `/talk`, `line1_tts_queued`
means the speech job was submitted. The outcome describes response handling. Playback and heard history
still depend on receipts.

## Legacy dialogue turn (R07a, R07b)

Every other v2 turn (`input_text` without conversation intent, `input_audio`, `trigger`, `profile_refresh`,
`action_result`) is admitted by `ListenerManager\TurnAdmission` and still runs its dialogue in
`api/v2/pipeline.php`. R07a moves that dialogue into managers one section at a time, without changing what the game
receives.

`TurnContext` is the turn's explicit state, built once after admission and passed to each moved section instead of the
pipeline's globals: the database handle, `$gameRequest`, the wire event, the transcript, the Auto Chat selection, the
inventory prompt text and the turn's start time. `$gameRequest` and the inventory prompt text are references to the
pipeline's own variables, so the legacy code that still runs at global scope and the moved classes always see the
same values.

`TurnRequestSetup` (R10) is the request setup that used to open the pipeline: `defaults()` sets the SYNTH runtime defaults
before the configuration loads (so stored settings still win), and `begin()` sets the per-turn values and starts a
`TurnState`. `TurnState` holds what `call_llm()`, the LLM drivers and the speech output (`returnLines()`) used to read
from the pipeline's globals by name: the context messages, the call overrides, the spoken lines, the sent actions and the
error flag. The pipeline's `$contextData`, `$overrideParameters`, `$talkedSoFar`, `$alreadysent` and `$ERROR_TRIGGERED`
are references to its properties. Settings and other runtime values are read from the ConfigManager projection
(`RuntimeConfig`, through `Bootstrap::config()`), not from `$GLOBALS`.

Each moved section returns what the rest of the pipeline still reads (`TurnProfile`, `TurnHistory`,
`TurnSystemPrompt`), and the pipeline copies those values back into the same globals until the code that reads them
moves too.

The moved sections keep their legacy calls (settings through `Bootstrap::config()`, the legacy `sql` helper, the
global helper functions) and the legacy log lines. They carry no `declare(strict_types=1)` so the moved calls coerce
their arguments as before; later R07 packages type them.

| Section | Class |
| --- | --- |
| Input preparation and the `**` player rewrite | `ListenerManager\TurnInput` |
| Profile binding before the profile loads | `CharacterManager\TurnProfileBinding` |
| Profile loading, model-slot refusal, active profile | `CharacterManager\TurnProfileLoader` (returns `TurnProfile`) |
| Request field clean-up, diary cooldown, event-only rows, bored redirect, combat bark cooldown (R07b) | `ListenerManager\TurnEventGates` |
| Which requests may offer actions (R07b) | `ActionsManager\TurnActionScope` |
| Party cache and `IS_NPC` (R07b) | `ContextManager\TurnPartyContext` |
| Rechat pre-management (R07b) | `Conversation\TurnRechatPreparation` (returns the history filter) |
| Game events that need no model call, formerly `processor/comm.php` (R07b) | `ListenerManager\TurnEvents` (returns `MUST_END`) |
| Narrator re-sync for Narrator-scoped turns (R07b) | `CharacterManager\TurnNarratorScope` |
| Trainer NPC training action (R07b) | `ActionsManager\TurnTrainingAction` |
| Model request, formerly `processor/request.php`, combat bark limits, safe stop (R07b) | `PromptManager\TurnRequestBuilder` (returns the request) |
| People, location and party caches, audience scope, event log row (R07b) | `ContextManager\TurnPeopleScope` |
| Rechat action catalog, action enforcement, Rolemaster state (R07b) | `ActionsManager\TurnActionCatalogFilter` |
| Offered memory row, short-term memory, compact history, owned rechat chain (R07b) | `ContextManager\TurnHistoryCompaction` (returns `TurnCompactHistory`) |
| Model call messages, formerly `processor/funcret.php` for follow-ups (R07b) | `DialogueManager\TurnCallBuilder` (returns `$contextData`) |
| `AVOID_LLM_CALL`, diary request, model call and retry (R07b) | `DialogueManager\TurnModelCall` |
| Topic, post-reply memory search, scene classifier, formerly `processor/postrequest.php` (R07b) | `MemoryManager\TurnPostRequest` |
| Fast commands and the MAIN lock (R07b) | `ServerStatus\TurnMainLock` |
| `delete_event`, formerly in `processor/misc.php` (R07b) | `ListenerManager\TurnEventGates::deleteEvent()` |
| Narrator profile and voice defaults, formerly `processor/narrator_init.php` (R07b) | `Narrator\TurnNarratorInit` |
| Default profile, funcret actor, Narrator welcome and quest comment, early end (R07b) | `CharacterManager\TurnRuntimePreparation` |
| History window, world context, offered memory, mode notes | `ContextManager\TurnHistoryLoader` (returns `TurnHistory`) |
| Execution mode and its request rewrite (R14a) | `ContextManager\TurnExecutionMode` |
| Prompt texts, prompt table, command prompts and action definitions (R14a) | `PromptManager\TurnPrompts` |
| Player reaction, random narration, bored and Narrator welcome cues (R14a) | `PromptManager\TurnCueInjections` |
| World Knowledge gate and articles (R14a) | `WorldKnowledgeManager\TurnWorldKnowledge` |
| Relationship context in `SYNTH_PERS` and `#REL:` instructions, formerly `Relationships/Legacy/context_pre.php` (R07c) | `Relationships\TurnRelationshipContext` |
| System prompt | `PromptManager\TurnPromptBuilder` (returns `TurnSystemPrompt`) |
| Relationship evaluation queue or inline `#REL:` changes, formerly `Relationships/Legacy/postrequest.php` (R07c) | `Relationships\TurnRelationshipEvaluation` |
| Outcome bookkeeping and the response emit after the model call | `DialogueManager\TurnResponse` |

### Still in the pipeline

These sections stay in `api/v2/pipeline.php` because they include legacy files at global scope that read and
write the pipeline's local variables directly, or sit between such includes: the gift, wait, combat identification,
reading and RPG comment shortcuts. They move once those included files become classes.

## Model call (R07b)

- `TurnCallBuilder::build()` returns the model call's messages (`$contextData`): the system prompt, context and request,
  or for a funcret follow-up the action's tool call and result (formerly `processor/funcret.php`), then the combat, wait
  and equipment observations and the prompt composition log. The pipeline stores the result in `$contextData`, which
  `call_llm()` reads.
- `TurnModelCall::run()` stops on `AVOID_LLM_CALL`, writes a diary request without a reply, then runs `call_llm()` and
  its retry.

(`processor/misc.php`, `narrator_init.php`, `funcret.php`,
`postrequest.php`) that read and write the pipeline's local variables directly,
or sit between such includes: the request setup, the fast commands and MAIN lock, the gift, wait, combat identification and reading shortcuts, the rechat
action filter and Rolemaster state, compact history and chain history, the call building, the diary
call, the model call itself and `processor/postrequest.php`. They move once those included files become classes.

## ReplyReview

The Roleplay page's AI Responses (P37b). Reads recorded replies (`core_log`) with their rating, and rates them 1 to 5
stars with a note (`core_reply_rating`, removed with its reply). `explain()` is the page's only provider call: one
completion through the Summaries connector Diagnose uses, with the recorded prompt (its last 24,000 characters) and reply
sent as untrusted data, request purpose `reply_explain`. Nothing goes to the game. Routes: `roleplay/responses*` and
`edit/reply-ratings/{rowid}` (`api/v1/README.md`).

Comparing a reply on another connector is not here: `core_log` keeps no request to resend. Request Logs' Compare
(`ui/assets/request-logs.js`, `api/v1/editing/llm-request-replay.php`) sends one recorded dialogue request again to a
connector the player picks through `LlmRequestReplayer` (one provider call per click, at most 12 per original) and shows
the original and its replays side by side. A replay is only a `core_llm_request_log` row with `replay_of_id`: never
queued, voiced, or written to history, events, memory or NPC state.

## Animation switches

The Animations page (`/ui/configuration?tab=animations`) has one switch per gesture. `GestureCatalog::setEnabled()`
stores a row in `core_gesture_variant_choice` only when the choice differs from stock; going back to stock deletes it.
`forLine()` reads the choices for each line: a gesture that is off is never sent, and a switched-off toast, greeting
or direction falls back to the line's mood. If the choices cannot be read, no gesture is sent.
Route: `PATCH edit/gesture-variants/enabled`.

`GesturePack` imports more gestures from a CSV, one mod per file (`core_gesture_clip`, at most 128 clips and 16 variants per
cue with the stock one). The header is CHIM's `id,name,category,mod,animation,gender,enabled`:

- `category` is one of the 13 cues, `mod` the plugin file name and `animation` the IDLE record's FormID with `00` first.
- An import is all or nothing. The running flat game must first answer `gesture.check` with `ok` for every row, so a missing
  plugin, a wrong record or an idle NPCs cannot play is refused by name.
- Stock gestures are refused as rows. An existing ID keeps its switch and cannot move to another mod.
- One variant that is on is picked at random. A `male` or `female` clip needs an NPC with that stored gender.
- Only a request that lists `speech.gesture.custom.v1` can get an imported gesture; older clients keep the stock ones.

The shipped examples are in `resources/gestures/`. Route: `POST edit/gesture-variants/packs`.

`DIALOGUE_GESTURES` and the game's `[Speech] Gestures` must still be on.

## Social toast

With direct flat speech gestures enabled, type or say “Cheers!”, “A toast!”, “Let's make a toast”
or “Let's raise a glass”. The eligible NPC line must itself be “Cheers!” or “A toast!”.
Only the gesture changes. No inventory action, payment or completion receipt follows.
