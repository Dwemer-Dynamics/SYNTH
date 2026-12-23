# ListenerManager

Decides who a reply line is addressed to.

`ListenerRouter::parse()` turns the model's `listener` field ("Piper, Nick and Preston") into a list of names with the
same rules as legacy `parseDialogueListenerNames()` in `lib/chat_helper_functions.php`; `ListenerRouter::pick()` selects
the listener of line N (rotation clamped to the last name, as `SCRIPTLINE_LISTENER_CYCLE` does).

It is pure and not yet called: the legacy functions stay the live path (they also read `PLAYER_NAME` and narrator
globals) and become thin hooks over this class when the reply pipeline moves. Per-sentence segmentation and player
aliases are not implemented because SYNTH has no such behaviour today.

## Name addressing

`ListenerRouter::addressed()` finds an exact opening address: the line starts with a full name, or its first word of at
least three letters, ASCII case-insensitive, followed by `,` `:` `!` `?` or the end of the line. Non-ASCII names never
match. It is the server half of the client's `[Dialogue] NameAddressing` and matches the client's typed check.

For voice, a flat client granted `speech.name_targeting.v1` (init status `name_targeting`, only while
`SPEECH_NAME_TARGETING` is on, off by default) sends `name_candidates` with an `input_audio` whose target came from the
nearest-NPC fallback. After speech-to-text, `TurnAdmission` matches the transcript against those candidates only. If
exactly one candidate other than the bound target matches, it answers the terminal status `speech_retarget` with that
candidate and the transcript and the dialogue does not run. No match, two or more matches (two NPCs named Nick) or a
match on the bound target continue the turn unchanged. There is no model call. The client re-sends the transcript as a
text turn, so speech-to-text never runs twice. The crosshair, a chosen recipient, Everyone and untargeted modes never
send candidates.

With `SPEECH_TARGET_AI` on (off by default), a line that names none of the candidates goes to `SpeechTarget`, which asks
the voice targeting model who was meant. Only a clear answer retargets the line; anything else keeps the bound target.

## Turn admission

`TurnAdmission::admit()` admits the v2 turn family (`input_text` without conversation intent, `input_audio`, `trigger`,
`profile_refresh`, `action_result`) after the request claim: speech-to-text for `input_audio`, the claimed-context
binding that fills the legacy `$gameRequest`, the social task directive shortcut, and the suppressed-trigger and
refusal answers. An admitted turn returns to `api/v2/pipeline.php` for the dialogue itself. api/v2 `PipelineRouter`
calls it.

## Game data records

`GameDataRecords::apply()` applies one game data record (actor profile, equipment, inventory, skills, stats, survival,
activity, market stock, plugins, world locations and factions, dialogue delivery, world context, nearby actors and items,
points of interest, active quests, trade summary) and returns the extra answer fields, or null for an unknown type. The
per-type handlers moved unchanged from the former root `gamedata.php` into `Native/game_data_records.php`; they become
classes with R07. The HTTP boundary is `api/v1/GameEndpoints/GameData.php` (`/api/v1/npc/add`, `plugins/manifest`).

## Turn input

`TurnInput::prepare()` readies an admitted turn's player input before the MAIN lock: it captures the original dialogue
policy, runs the Auto Chat rewrite, applies the structured input and PipVision adapters, echoes the transcript,
converts the speaking-mode tags and writes the `user_input` mark. `TurnInput::rewritePlayerSpeech()` runs the optional
`PLAYER_RESPEECH` rewrite of a `**` line. Both take the turn's `DialogueManager\TurnContext` and were moved unchanged
from `main_synth_pipeline.php` (R07a); the `user_input` mark still writes through the legacy `sql` helper until R08.

## Turn event gates

`TurnEventGates::apply()` runs after the turn's profile has loaded: it cleans the request fields, applies the per-NPC
diary cooldown, writes the event-only log rows (which end the request), redirects a server-side bored event to the
Rolemaster and applies the combat bark cooldown. It takes the turn's `DialogueManager\TurnContext` and was moved
unchanged from `main_synth_pipeline.php` (R07b). `TurnEventGates::deleteEvent()` handles `delete_event` (formerly in
`processor/misc.php`): it removes the recent chat row with the given text and ends the request.

## Turn events (formerly processor/comm.php)

`TurnEvents::handle()` handles the game events of a legacy turn that need no model call (game load, wipe, the queued
response poll, speech receipts, quest, setconf, saves, profile refreshes, waits, manual diaries, ...) and returns
`MUST_END`: the request ends without a model call. A flagged Narrator welcome or quest comment turns the request into
a `narrator_welcome` or `narrator_quest_comment` turn instead. Each event's code moved unchanged into its own method
(R07b); `processor/comm.php` is deleted. The player-menu speech helpers that `comm.php`
defined behind `function_exists()` guards were never used, because `TtsStudio/Native/player_tts_helpers.php` defines
them first; they were dropped.
