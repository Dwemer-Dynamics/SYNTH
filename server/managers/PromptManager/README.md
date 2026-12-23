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

## Fixed instructions and output tokens

Each request in `PromptControls` links its wording to one `__fixed` row and one `__tokens` row where supported.
The usual save, clear and two-column CSV flow applies. Keep each listed placeholder exactly once.
`{{wording}}` inserts the current wording without interpreting its contents again. Source evidence, reply
formats, consent checks and action decisions stay outside the editable frames.

Budgets use decimal integers from 1 to 32000, narrowed to 16–2048 for Auto Chat and private narrator
replies and 64–4096 for vision. Clearing a budget restores the original request or connector limit.
Legacy and native workers share the summary and middle-term controls. Clearing the frame restores each
worker's original wording. Global compaction and individual summaries use separate request budgets.
Invalid stored overrides are ignored. Frozen jobs keep their captured inputs. Automatic NPC diaries
retain their approved dispatch limits and instructions. Only manual NPC diaries use the NPC diary controls.
Diary frames must leave room for wording within 16,384 UTF-8 bytes. If the expanded instructions exceed
that limit, capture uses the original wording without the frame.

### Dialogue and action instructions

These rows use the same editor and CSV without separate output budgets. Continue Speaking matches the
built-in flat and VR direction exactly. Other external directions and bound captures keep their own text.
Non-strict continuation requires `{name}` once and always adds the dialogue template. Strict replies use
the existing rechat controls. A blank interrupted reply adds nothing. Custom wording guides an existing
player turn only when the latest visible chat was cut off and conversation receipts are enabled.
The marker stays in history. No unheard words are supplied and no extra turn is scheduled.

Check Inventory and Inspect Surroundings use these controls for enabled, stock follow-ups only.
Action Editor overrides take precedence. The no-question rule stays fixed. Dialogue and follow-up
wording accepts up to 1,024 characters. Combat decisions and authored quest progression reserve space
for mandatory rules within the 2,000-character choice limit. The editor shows the remaining allowance.
Clearing restores the original wording without changing options, evidence, consent or confidence checks.

## Code-owned editable entries

`PromptDefaults` holds the Prompts Manager entries whose built-in wording lives in code. `effective(key)` returns the
custom text, else the stored default, else the built-in wording (also on any database error); blank text counts as unset.
A missing row is added on first use, and `PromptTexts::catalog()`/`list()` add every missing one first, so the entries
appear before they are used (default and description only; `ON CONFLICT` never touches a custom text). No migration:
the frozen baseline cannot gain rows at bootstrap. Defaults are the wording used before the entries existed.

Only the instruction wording is editable. Labels, quoted data blocks, untrusted-data rules, faithfulness rules and
answer formats stay in the calling code:

| Key | Used for | Stays fixed in code |
|---|---|---|
| `narrator_smart_wait` | Private narrator Smart Wait request | `<wait>` facts (`duration`, `player_description`, `people_nearby`, optional `before_wait`) and third-person, privacy and faithfulness rules |
| `private_narrator_welcome` | Private narrator welcome after a load | Label, scene facts |
| `private_narrator_random` | Private narrator random line | Label, scene facts |
| `private_narrator_bored` | Private narrator bored line | Label, scene facts |
| `private_narrator_quest` | Private narrator quest comment with quest steps | Label, quoted `quest_progress` facts |
| `private_narrator_quest_unnamed` | Private narrator quest comment without quest steps | Label |
| `private_narrator_readable` | Private narrator note comment | Label, `<read_note>` block and its quoted-text rule |
| `npc_ambient_exchange` | Leading instruction of an ambient NPC-to-NPC exchange | Speaker/listener identities, quoted as data, never instructions; dialogue format |
| `npc_overheard_comment` | Overheard-conversation remark (`OverheardComment`) | `Output spoken dialogue only.` and `TEMPLATE_DIALOG` |
| `npc_world_event_comment` | World-event remark (`WorldEventComment`) | `Output spoken dialogue only.` and `TEMPLATE_DIALOG` |
| `npc_arrival_comment` | `location_changed` arrival remark (`TurnPrompts`) | `(<companion name> ` before it, `TEMPLATE_DIALOG` |
| `npc_quest_comment` | `quest_updated` quest remark (`TurnPrompts`) | `(<companion name> ` before it, "Do not invent objectives ...", `TEMPLATE_DIALOG` |
| `npc_party_change_comment` | Party joined/left remark (`Native/player_reaction.php`) | "Do not invent why they joined or left.", no-follow-up rule, `Output spoken dialogue only.`, `TEMPLATE_DIALOG` |
| `npc_combat_over_comment` | Companion post-combat remark (`Native/player_reaction.php`) | "Do not assume victory ...", "Do not describe specific moments of the fight.", no-follow-up rule, `Output spoken dialogue only.`, `TEMPLATE_DIALOG` |
| `npc_observation_comment` | Level-up or non-companion combat-end remark (`Native/player_reaction.php`) | "Do not invent a perk ..." or "Do not assume victory ...", witnessing rules, no-follow-up rule, `Output spoken dialogue only.`, `TEMPLATE_DIALOG` |
| `companion_reading_remark` | Companion reading remark (`ReadingManager/CompanionReading`) | `<name> pauses the reading of "<title>" ` before it, "Do not read any more ...", the quoted part just read |
| `bgl_thought_style` | Background Life thought of a run (`BglInnerLife`) | Data framing, JSON object and field names, length limit |
| `bgl_diary_style` | Background Life diary entry of the day | Data framing, JSON object and field names, length limit, "Do not write a diary entry" |
| `bgl_letter_style` | When a companion writes an optional letter | `{title, body}` shape, length limits, "Leave it out otherwise.", "Do not write a letter." |
| `bgl_letter_reply_style` | Answer to the player's letters | `{title, body}` shape, length limits, "Leave it out only when ... would not answer." |

In the `npc_overheard_comment`, `npc_world_event_comment`, `npc_party_change_comment`, `npc_combat_over_comment` and
`npc_observation_comment` entries `{comment}` marks where the quoted line goes; when an edit removes it, the line is added
after the text. In the `bgl_*` entries `{NAME}` is the NPC and `{PLAYER}` the player (see `BglManager/README.md`); in
`companion_reading_remark` `{PLAYER}` is the player's name, or "the player". The private narrator keys are separate from the legacy narrator keys (`narrator_welcome_prompt`,
`narrator_bored_prompt`, `random_narration_prompt`), which still serve only the legacy narrator path.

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
