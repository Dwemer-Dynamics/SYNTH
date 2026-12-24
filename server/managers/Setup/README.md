# Setup

`Synth\Managers\Setup\Quickstart` serves Settings > Quickstart (`/ui/quickstart`, R13d; it replaced `ui/quickstart.php`,
`ui/local_llm_quickstart.php` and `ui/api/local_llm_setup.php`).

- `state()`: whether the OpenRouter and Deepgram keys are saved (never the keys), the TTS and STT choices, Player2 for
  every LLM, the other connectors in Global Settings and the local model setup without its key.
- `save()`: Save and Continue. It checks the keys and services first, then saves the keys (a blank field keeps the saved
  key), Player2, the TTS service (the default profiles, profiles without one and those on the old preferred connector
  move to it; `ProfileDao::applyQuickstartTts`) and the STT service, in the classic page's order and with its rules.
  With `use_openrouter` it also fills empty OpenRouter slots (below) and returns each slot's outcome.
- `probeMiniMe()`: parallel JSON POSTs to /memory-trigger and /embed at the fixed local MiniMe v2 address on 8092. The compatible field requires both valid answers.
- `plan()` and `applyPromptSize()`: the prompt size step (below).

The local model's Test and Apply call `drivers/llm/Native/local_llm_setup.php` unchanged. Routes: `GET`/`POST
/api/v1/setup/quickstart`, `POST /api/v1/setup/minime-probe` and `POST /api/v1/setup/local-llm/{test|save}`
(`api/v1/setup/quickstart.php`; the edit API write gate and the session token on every POST).

## Use OpenRouter for empty slots (A82-6)

On a fresh install the decision and two-step slots are 0, so NPC actions get no decision model. PipVision's schema
default is 0 too, but a fresh database seeds it with "Global ITT Connector" (OpenRouter, no key named), which counts as
filled and is kept. Quickstart step 2 offers "Use OpenRouter for empty Small Tasks Model, two-step and vision slots" when an OpenRouter key
is saved (a usable shared key, as `keys.openrouter` reports) or being entered, and at least one slot is empty. The box
is unticked by default: it adds model calls billed to that key. CHIM 4 reference: CHIM #598 (`7144f4cdd`).

- `state()` adds `openrouter_slots`: for each slot its `state` (`empty`, `kept` with the chosen connector's `label`, or
  `off` when no PipVision driver serves OpenRouter).
- `save()` takes `use_openrouter` (bool). With true and no usable key saved or entered in the same request it refuses
  (400, nothing written). Validation runs before any write, as for the other choices; the fill runs last.
- Each empty slot gets one connector bound to the shared OpenRouter key by reference (`api_key_id` = `shared:<uuid>`;
  the secret is never copied). A connector with the same Quickstart label, driver, model and key reference is reused,
  so saving again creates nothing new. A slot that already names a connector is never changed.
- The setting is written with `synthSetGeneralSetting`. OpenRouter setup preserves all feature switches and the dedicated decision assignment.
  Local setup pauses Sentiment Relationships (`SENTIMENTS_ENABLED` = `false`) unless Single Model Mode is on, and only fills an empty Small Tasks Model slot for a supported model with background tasks selected.
- The answer is `{openrouter: {small|two_step|vision: filled|kept|off}}`; the page shows which slots OpenRouter now
  handles, which were kept and which stay off, then Continue goes Home.
- Player2 for every LLM routes the profile slots only; these Global slots are not affected by it and the fill never
  touches the Player2 setting.

| Slot | Setting | Connector (label) | Driver, model, URL |
| --- | --- | --- | --- |
| Small Tasks Model | `CORE_CONNECTOR_SMALL` | Quickstart OpenRouter Small | openrouterjson, google/gemini-2.5-flash-lite, chat completions |
| Two-step | `CORE_CONNECTOR_TWO_STEP` | Quickstart OpenRouter Two-Step | `openrouterjson`, `google/gemini-2.5-flash-lite` (non-reasoning, seeded row's model), chat completions |
| PipVision | `GLOBAL_ITT_CONNECTOR_ID` | Quickstart OpenRouter Vision | ITT `openrouter`, `google/gemini-2.5-flash` (the ITT schema default), chat completions |

Model ids drift: they are the `Quickstart::OPENROUTER_*_MODEL` constants; update them there and in this table.

## Prompt size (A80-4)

Quickstart step 4 lets the player pick a prompt size, so small or local models answer faster. It changes Global
settings only, and only when the player presses Apply prompt size. Routes: `POST /api/v1/setup/prompt-size/plan`
`{csrf_token, size}` and `POST /api/v1/setup/prompt-size/apply` `{csrf_token, size, revision, keep}`.

- `plan(size)` writes nothing. It returns `current` (the size the Global values match: `recommended`, `reduced`,
  `simple` or `custom`), `recorded` (`QUICKSTART_PROMPT_SIZE`), `conflicts`, `changes` (the keys apply would write),
  `overrides` (`{profiles, npcs}`: how many profiles and NPCs override a managed key; never changed) and a `revision`
  of every managed Global row.
- A conflict is a Global value the user set: not the default and not any size's value. The page offers Keep my value
  or Use preset for each one. A kept value stays untouched and records the size as `custom`.
- `applyPromptSize(size, revision, keep)` refuses a changed revision with 409 before any write. All writes go through
  `WebSettings::patchMany` in one transaction; each names the row revision it replaces, so a concurrent edit is
  refused too and nothing is half applied.
- A default value removes the Global row (`CONTEXT_HISTORY`). The seeded (managed) settings keep a row at their
  default instead: a missing managed row reads as pending database updates.
- `PROMPT_CONTEXT_OPTIONS`: only the toggles below change. Other buckets, ids and their order are kept as stored, and
  Recommended puts the toggles back at their catalogue position.

| Setting | Recommended | Reduced | Simple |
| --- | --- | --- | --- |
| `CONTEXT_HISTORY` | 50 (no Global row) | 20 | 10 |
| `COMPACT_NPC_CONTEXT_HISTORY` | true | true | true |
| `SHORT_TERM_MEMORY_IN_COMPACT_CHAT` | true | true | false |
| `WORLDKNOWLEDGE_AMOUNT` | 1 | 1 | 1 |
| `WORLDKNOWLEDGE_RESULT_LIMIT` | 3 | 2 | 1 |
| `WORLD_EVENTS_IGNORED` | none (no Global row) | `furniture_used`, `items_harvested` | Reduced plus `item_picked_up`, `container_exchange`, `items_crafted`, `settlement_built` |
| `PLAYER_CONSUME_HISTORY` | true (no Global row) | false | false |
| `PROMPT_CONTEXT_OPTIONS` off | none | sections `group_descriptions`, `points_of_interest`; character `skills`, `rpg_skills`, `quest_topics`; appearance `target_equipment`, `inventory`; nearby actor `equipment_descriptions`, `custom_state` | Reduced plus sections `knowledge`, `nearby_items`; character `storyline_starring`; appearance `equipment`; general `active_quests`; nearby actor `appearance`, `equipment`, `basic_summary` |

Small events NPCs still remember: Recommended keeps every kind. Reduced keeps crimes, fast travel, item pickups,
container exchanges, downed, mod events, lock picks, terminal hacks, crafting, cleared locations and settlement
building. Simple keeps crimes, fast travel, downed, mod events, lock picks, terminal hacks and cleared locations. Both
smaller sizes stop companions noticing chems and food (`PLAYER_CONSUME_HISTORY`).

The applied size is recorded in `QUICKSTART_PROMPT_SIZE`. Local model: an 8K context window fits Simple only; 16K
fits Simple or Reduced.

Measured on one fixture scene (protocol `context.json`: Preston Garvey in Sanctuary, 40 earlier turns, a loopback
model; tokens estimated as characters / 4): Recommended about 4,520 tokens, Reduced about 3,770 (83%), Simple about
2,890 (64%). About 54% of the Recommended prompt is per-turn observation and format text that no Global setting
controls (combat target, observed equipment, nearby actor states, audience observation, the JSON reply format), so
the 65% and 35% targets are not reachable with these settings alone. A longer play history gives a larger cut.
