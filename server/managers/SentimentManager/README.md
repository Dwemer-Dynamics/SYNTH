# SentimentManager: Sentiment Relationships (NPC → Player)

SYNTH's 17-dimension directional sentiment relationship system, on by default. Phase 1 tracks
**NPC → Player** feelings; relationships between NPCs (Phase 2) are not built yet.

Each directed pair maintains a 0..100 vector across 17 independent feelings:
`Love`, `Affection`, `Desire`, `Trust`, `Respect`, `Gratitude`, `Loyalty`, `Protectiveness`, `Admiration`,
`Submission`, `Rivalry`, `Fear`, `Distrust`, `Resentment`, `Hate`, `Contempt`, and `Jealousy`.
A decision model scores how dialogue chains, private diaries, background thoughts, and combat starts move each
feeling; `SentimentClassifier` derives relationship labels such as *Close Ally*, *Competitive Rival*, or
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

## Storage

- `public.core_npc_sentiment_snapshot` (release baseline `Version00000000000001`): Append-only snapshots (newest 50 retained per pair).
  Foreign keys on `cursor_event_id` (`core_context_event.rowid`) and `cursor_diary_id` (`core_diary_result.history_event_id`)
  cascade on delete so save rewinds automatically drop invalidated snapshots.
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
- `SentimentRecalculation`: Estimate, queue, status, and cancel helpers for background replays.
- `SentimentReport`: Step-by-step replay, fading-since-last-interaction (`fade()`, `duration()`), and script-free escaped HTML report renderer.
- `workers/Sentiments/SentimentWorker`: Round-robin turn-taking background worker (`sentiments`). Recalculation jobs for switched-off NPCs wait without spending requests, hourly budget is re-read before each NPC, and cancelled/re-queued jobs finishing atomically leave snapshots untouched.
- `api/v1/editing/sentiments.php` & `ui/assets/npc-sentiments.js`: Editor API (including `fade` payload without evidence text) and DOM-safe UI panel with pale pre-fade bars, Zero Feelings dropdown, and fade summary line.
- `tools/sentiments-recalculate.php`: Shell CLI for backfill, recalculation, dry-run, and HTML reports.
