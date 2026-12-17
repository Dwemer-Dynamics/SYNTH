# PromptManager

Global Settings reads `GET /api/v1/context/preview` on request. `PromptPreview` returns plain personality,
occupation, goals and appearance for the last delivered input reply in the loaded game. Both estimates apply
global section choices to that same profile. They exclude runtime overrides and live content. A separate full prompt count requires a delivered
line linked to a completed typed dialogue call, verified provider usage and the same registered primary plan.
Connector overrides, backup plans, missing evidence and stale calls show no count. The count never adjusts either estimate. Neither the prompt nor a draft passes through this route.

`Synth\Managers\PromptManager\PromptManager::messages()` is pure prompt assembly: the NPC profile fields, the
bounded context blocks the caller already rendered (World Knowledge, quest knowledge, latest diary, skills), the
situation JSON, the heard history and the player's text. It reads no database and calls no provider.

`lib/synth_prompt_manager.php` (a second, unused prompt builder with its own database reads) was removed; nothing
called it. The `synth_*_prompt` settings that name it in their descriptions are owned by the schema/config work.

`PromptTexts` is the Prompts Manager's door to `core_prompt` (P35): `list()` returns every prompt with its default and custom
wording, and `setCustom()` stores or clears the custom wording of an existing prompt (blank text clears it; at most 65536
characters). Defaults and descriptions are seeded by the server and never written here. `api/v1/prompts/texts.php` is its
HTTP face; the reads go through the `Prompt` system class.

## Prompt catalog

Settings search uses `GET /api/v1/prompt-catalog` with the same browser management guard as the editor.
The response is `{"items":[{"prompt_key":"example","description":null}],"total":1}`.
Every stored key appears in editor order with its description (string or null). An empty table returns
`{"items":[],"total":0}`. The query never selects default or custom wording, timestamps or override status.
`HEAD` checks the same read without a response body. Responses use `Cache-Control: no-store`.
Query options and request bodies return 400, refused origins or hosts 403, unsupported methods 405
and failed reads 503. The editor continues to use `GET /api/v1/prompts` and `PATCH /api/v1/prompts/{prompt_key}`.

## Dialogue prompt order

On `/talk`, the single leading system message contains instructions and the profile, then quest knowledge,
the speaker's latest diary and shared notes, then live SPECIAL, World Knowledge and the situation. Extensions
may append sections to that message. Heard history follows unchanged, then the player's text alone. A provider
can reuse the prefix through history when the whole system message is unchanged. Changing live context breaks
the prefix earlier. The same messages serve local templates and fallback connectors, so keep private context
in the leading system message and preserve the existing roles.

Legacy dialogue places the character before the world clock, PipVision and World Knowledge. On dialogue events,
`BiographyLayout` places saved fields before live SPECIAL and appearance context. Letters, thoughts and profile
previews keep their original order. Biography hooks still run after assembly. Compact history closes the system
message.

## TurnPromptBuilder

`TurnPromptBuilder::build()` builds the system prompt of a legacy dialogue turn: the dynamic biography and
middle-term memory, world and PipVision context, the JSON response state, nearby actors, audience, equipment, combat,
actor and world state, the action list, paralinguistic tags, prompt injections, the latest diary, World Knowledge and
private thoughts, then the formatted system message with the compact history. It takes the turn's
`DialogueManager\TurnContext` and the compact history block and returns a `TurnSystemPrompt` (the `$head` messages,
the logged prompt sections and the captured actor and equipment observations the call building appends). Moved
unchanged from `main_synth_pipeline.php` (R07a).

## TurnRequestBuilder

`TurnRequestBuilder::build()` builds a legacy turn's model request, formerly `processor/request.php`: the cue for the
request type (funcret follow-up, memory, diary, Narrator welcome, quest comment, or the type's own cue and player
request), the dialogue target note, then the combat bark limits and the safe stop. It returns the request text.
`$PROMPTS`, the prompt table `TurnPrompts` builds, is bound by reference. Moved unchanged (R07b);
`processor/request.php` is deleted.

`TurnPromptBuilder` also holds the prompt XML section helpers and the prompt context options filter that
`processor/misc.php` defined as global functions (R07b); it was their only caller.

## TurnPrompts

`TurnPrompts::build()` builds a legacy turn's prompt texts, formerly `prompt.includes.php` and `prompts/`
(`dialogue_prompt.php`, `prompts.php`, `command_prompt.php`): the dialogue template (`TEMPLATE_DIALOG`,
`MAXIMUM_WORDS`, `MEMORY_STATEMENT`), the cue and player request table per request type (`PROMPTS`, `BORED_EVENT`),
`PROMPT_HEAD`, the MoveTo and Inspect targets, the command prompt texts and dialogue target note, then the action
definitions (`managers/ActionsManager/Native/functions.php`) and the request type's extra settings (`FORCE_MOOD`, `FORCE_MAX_TOKENS`,
`TRANSFORMER_FUNCTION`). It takes the turn's `DialogueManager\TurnContext` and the NPC row. Every value goes to the
runtime configuration under its legacy name; none is a plain global any more. Same text, order and random rolls (R14a).

- `loadOnce()` replaces the `require_once` of `prompt.includes.php` in pages and tools outside a turn (empty request,
  no NPC row); `commandPromptsOnce()` replaces the `require_once` of `prompts/command_prompt.php` in workers,
  `player_rewrite.php` and tools.
- The template helpers `prompts/` defined (`synthLoadManagedPromptTemplate()`, the rechat cue and listener prompts,
  `shouldTriggerRPGComment()` and the rest) are in `Native/dialogue_prompt_functions.php`. It is loaded when the
  prompts are built, so the `function_exists()` checks elsewhere see them at the same point as before.
- The untracked local override files keep working: `prompts/command_prompt_custom.php` sees the command prompt
  names, and `prompts/prompts_custom.php` (loaded by `ActionsManager/Native/functions.php`) sees `$PROMPTS`, both by reference.

## TurnCueInjections

`TurnCueInjections::apply()` puts the turn's late cues into `PROMPTS` after `TurnPrompts` built it: the native player
reaction facts, the world reaction fact (`ContextManager\WorldEventComment`), the random narration, the ambient NPC
exchange or Narrator bored comment, and the Narrator welcome.
Moved unchanged from `main_synth_pipeline.php` (R14a). New cues go here or through `Bootstrap::setPath('PROMPTS', ...)`,
never as `$PROMPTS[...] =` in the pipeline: a plain global of that name would hide the whole table.
