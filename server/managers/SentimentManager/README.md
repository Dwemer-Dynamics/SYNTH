# SentimentManager: Sentiments (NPC → Player & Seeded NPC → NPC)

SYNTH's 17-dimension directional sentiments system, on by default. Phase 1 learns
**NPC → Player** feelings. Between NPCs, only the starting feelings from the NPCs' bio seeds are stored
(see [Bio seeds](#bio-seeds-npc--npc-start)); learning between NPCs (Phase 2) is not built yet.

Each directed pair maintains a 0..100 vector across 17 independent feelings:
`Love`, `Affection`, `Desire`, `Trust`, `Respect`, `Gratitude`, `Loyalty`, `Protectiveness`, `Admiration`,
`Submission`, `Rivalry`, `Fear`, `Distrust`, `Resentment`, `Hate`, `Contempt`, and `Jealousy`.
A decision model scores how dialogue chains, private diaries, background thoughts, and combat starts move each
feeling; `SentimentClassifier` derives sentiment labels such as *Close Ally*, *Competitive Rival*, or
*Transactional* from the vector plus explicit evidence records.

## Configuration Keys

Read via `ConfigManager` (`core_config_setting`, scope `general`) with NPC (`extended_data` / `metadata`) and
profile (`metadata`) overrides and safe built-in defaults:

| Key | Scope | Default | Meaning |
| --- | --- | --- | --- |
| `SENTIMENTS_ENABLED` | Global, profile, NPC | `true` | Enables sentiment learning and prompt injection for the NPC's feelings toward the player. |
| `SENTIMENTS_CONNECTOR_ID` | Global | empty | Dedicated decision connector ID; empty falls back to `CORE_CONNECTOR_DECISION`; `0` disables. |
| `SENTIMENTS_REACTION_STRENGTH` | Global, profile, NPC | `4.0` | Initial interaction multiplier; later interactions scale by `reaction_strength / sqrt(n + 1)`. |
| `SENTIMENTS_MIN_REACTION` | Global, profile, NPC | `0.9` | Floor for the shrinking interaction multiplier. |
| `SENTIMENTS_FADE_DAYS` | Global, profile, NPC | `90.0` | In-game days (`10,000,000` gamets/day) to fade linearly to zero without contact (`0` never fades). |
| `SENTIMENTS_PROMPT_MIN_FEELING` | Global, profile, NPC | `15` | Feelings below this threshold are omitted from the prompt. |
| `SENTIMENTS_PROMPT_FEELINGS` | Global, profile, NPC | `5` | Maximum strongest feelings named in the prompt (`0` names labels only). |
| `SENTIMENTS_EVALUATIONS_PER_PASS` | Global | `20` | Maximum uncached model requests per NPC per worker pass. |
| `SENTIMENTS_REQUESTS_PER_HOUR` | Global | `200` | Global hourly model request cap across `decision.worker.sentiments` (`0` = unlimited). |
| `SENTIMENTS_BACKFILL` | Global | `all` | Starting point for new pairs: `all`, `days`, or `now`. |
| `SENTIMENTS_BACKFILL_DAYS` | Global | `30.0` | Lookback window in Fallout game days when `SENTIMENTS_BACKFILL=days`. |

## Bio Seeds: NPC → NPC Start

An NPC's bio seed (`core_npc.sentiments`, a `synth-sentiment-seed-1` document checked by
`SentimentSeed::validate()`) holds its authored starting feelings toward other named NPCs. It never names
the player, so NPC → player feelings still start empty and are only learned.

`SentimentSeeds` turns each seed target into an NPC → NPC row (`target_kind = 'npc'`) of `core_npc_sentiment_snapshot`:

- **Used:** the 17-feeling vector, unchanged, as the engine anchor; the `Context` or `History` evidence records,
  unchanged and without a game time (so they never fade); the labels the classifier gives them with the NPC's
  thresholds; the relation text, the target's name, and a digest of the target (in `state.seed`). Interactions start at `0`.
- **Not used:** the `note`, `best`, and `worst` texts (they stay in the seed), and every target whose name does not match
  the `npc_name` of exactly one other NPC (compared without case): unknown, ambiguous, and self names start nothing.

`SentimentSeeds::seedAround()` runs when an NPC is registered (`ActorProfileRegistration` / `RuntimeActorService`),
in the active playthrough, for the NPC's own seed and for every seed that names it, while `SENTIMENTS_ENABLED` is on
for the seed's NPC. A seed-only row (`state.seed` present and `interactions === 0`) is replaced when its target changes
in the seed and removed when the target leaves it; existing learned rows are never overwritten. Rows sit on the
playthrough's oldest event (`ContextEventDao::findEarliestEvent()`), so loading an older save keeps them and a save
with no event yet gets them at the next registration. Nothing learns between NPCs yet, so seeded feelings do not fade
or change, and they are not injected into the dialogue prompt.

The NPC → player worker, prompt, report, and recalculation read and write only `target_kind = 'player'` rows, so they
never see these.

## Storage

- `public.core_npc_sentiment_snapshot` (release baseline `Version00000000000001`): Append-only snapshots (newest 50 retained per pair).
  Foreign keys on `cursor_event_id` (`core_context_event.rowid`) and `cursor_diary_id` (`core_diary_result.history_event_id`)
  cascade on delete so save rewinds automatically drop invalidated snapshots. `target_kind = 'npc'` and `target_npc_id`
  hold the seeded NPC → NPC start rows.
- `public.tmp_sentiment_decision_cache` (release baseline `Version00000000000001`): SHA-256 keyed cache of validated decision replies.
  Cache hits make zero network calls and write zero `core_llm_request_log` entries.
- `public.core_npc_sentiment_recalculation` (release baseline `Version00000000000001`): At most one background recalculation job per pair.
  Cursor FKs use `ON DELETE SET NULL` so a save rewind restarts the recalculation cleanly from `state.start`.

## Architecture

- `SentimentClassifier`: Pure 17-dimension vector + evidence classifier.
- `SentimentRules`: Pure arithmetic (shrinking multiplier, score deltas, combat + recovery, linear silence decay).
- `SentimentQuestions`: Fallout 4 state builders, score/evidence/combat question specs, and strict parsers.
- `SentimentEvaluator`: Decision model client fronted by `SentimentDecisionCacheDao` and `LlmRequestLogDao`.
- `SentimentSources`: Chronological event & diary source adapter (120s chain settle delay, Caps `0000000F` transfers, per-save player naming).
- `SentimentEngine`: Item-by-item state machine.
- `SentimentParameters`: NPC → profile → global → default parameter resolver.
- `SentimentManager`: Prompt block builder (`TurnPromptBuilder`), backfill cursor, and settings helpers.
- `SentimentSeed`: `synth-sentiment-seed-1` bio seed validator and canonical encoder.
- `SentimentSeeds`: Writes NPC → NPC start rows in `core_npc_sentiment_snapshot` from bio seeds (`core_npc.sentiments`).
- `SentimentRecalculation`: Estimate, queue, status, and cancel helpers for background replays.
- `SentimentReport`: Step-by-step replay, fading-since-last-interaction (`fade()`, `duration()`), and script-free escaped HTML report renderer.
- `workers/Sentiments/SentimentWorker`: Round-robin turn-taking background worker (`sentiments`). Recalculation jobs for switched-off NPCs wait without spending requests, hourly budget is re-read before each NPC, and cancelled/re-queued jobs finishing atomically leave snapshots untouched.
- `api/v1/editing/sentiments.php` & `ui/assets/npc-sentiments.js`: Editor API (`/edit/playthrough/{pt}/sentiments/{source}/player*`, returning `fade` and `toward_npcs` without evidence text) and DOM-safe UI panel with pale pre-fade bars, Zero Feelings dropdown, fade summary line, and **Feelings Toward Others (Seeded)**.
- `tools/sentiments-recalculate.php`: Shell CLI for backfill, recalculation, dry-run, and HTML reports.
