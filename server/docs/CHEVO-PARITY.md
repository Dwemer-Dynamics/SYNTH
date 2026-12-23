# Chevo parity status

Where Synthserver stands against **chevo** (the CHIM 4 server). This revision records the CHIM 4 parity review of
2026-12-08.

- Baselines: Synthserver `unstable` `1a7878a` (#231 merged); chevo `abeiro/chevo` `unstable` `ceb8d16d`. The previous
  revision measured Synthserver `2bbe8c8` against chevo `e1f32e4`; chevo has merged 577 pull requests since then.
- **Live tracker:** the SYNTH Full Parity Plan (https://claude.ai/artifact/VdZkSSrR4gzo7kQtzqGNif) holds decisions D1–D6
  and work packages P01–P51 with their status and PRs. This file is the repository record of the review; update the
  matching row here in the same PR that closes a package.
- Layout and layering are in [SERVER-FILE-LAYOUT.md](SERVER-FILE-LAYOUT.md). Code rules are in [CODING-STANDARDS.md](CODING-STANDARDS.md).
- chevo is a reference for structure and design, not a source of code. SYNTH keeps its own protocol (`protocol/`, byte-identical with the SYNTH client), defaults and Fallout-specific features.
- This file records source state only. It makes no claim about an installed server, live providers or the game; open
  runtime checks are in [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md). The feature-by-feature CHIM 4 comparison, and the
  older Dialectic ledger, are in [FEATURE-PARITY-MATRIX.md](FEATURE-PARITY-MATRIX.md).

**Status values**

| Value | Meaning |
| --- | --- |
| `parity` | SYNTH has an equivalent in the chevo-shaped location. |
| `partial` | The shape is in place, but some logic is still procedural or legacy. The row says what is left. |
| `not started` / `missing` | chevo has it and SYNTH has no equivalent yet. |
| `skipped` | Skyrim-only, or deferred by an owner decision; the row says which. |
| `kept` | A deliberate difference from chevo, recorded under [Decisions](#decisions-2026-12-08). |
| `SYNTH-specific` | No chevo counterpart. It stays product-specific. |

Rows that name a package (`P05`, `P28–P32`) are planned work in the live tracker; `not started` means no package
has begun.

## Summary

- **Structure is mostly at parity.** The entity, DAO, globals and `require_once` passes landed (#158–#231). Every
  `core_*` table has an entity or a table DAO. Raw SQL outside `core/dbmanager` is a small, classified set: about 90
  statements still to convert, plus transaction and lock control and a few intentional adapters. Four schema steps are
  left. See [Remaining work](#remaining-work).
- **Features and UI are not.** chevo grew a decision service, an action registry, Interact, quest engine and authoring,
  NPC tasks and schedules, private thoughts, split memory workers, Background Life, a generic edit API and a
  Slim/Twig UI with about 35 pages. About 8 of chevo's 40 feature areas and about 12 of its 35 pages are at parity.
  See [Feature parity](#feature-parity) and [UI parity](#ui-parity).

### Counts

Counts cover tracked non-test PHP. They exclude `vendor/`, `unittests/` (including `unittests/vendor/`) and `tests/`.
Each figure counts occurrences of the token, not lines or behaviours; see [How the counts are measured](#how-the-counts-are-measured).
The `2bc3752` column is a re-measurement of the 2026-11-20 handoff commit with the same commands.

| Measure | `2bc3752` (2026-11-20) | `2bbe8c8` (2026-11-22) | `1a7878a` (2026-12-08) | chevo `ceb8d16d` | Note |
| --- | --- | --- | --- | --- | --- |
| Non-test PHP files | 889 | 1,226 | 1,226 | — | |
| Base entities (`core/entities/base/*.php`) | 20 | 117 | 117 | 94 | chevo was 57 at `e1f32e4`. |
| System entities (`core/entities/system/*.php`) | 22 | 119 | 119 | 101 | chevo was 66. |
| DAO files (`core/dbmanager/dao/*.php`) | 22 | 124 | 124 | 99 | chevo was 52. Synthserver: 119 `*Dao` classes plus five helpers. 118 DAOs are listed in `Database::DAOS`; `ApiBadgeDao` is not. |
| `/api/v1` route files (`*.php`) | — | — | 29 | 112 | Synthserver excludes `LegacyEntry.php`. See [API](#api-apiindexphp---apiroutesphp---apiv1). |
| `$db->` uses | 1,333 | 305 | 302 | — | At `1a7878a` by directory: managers 148, workers 78, lib 22, processor 20, core 13, root 8, drivers 6, tools 4, ui 3. #231 converted the two original-context reads. |
| `pg_*(` tokens | 870 | 330 | 330 | — | Includes 29 PostgreSQL function names inside SQL text. PHP extension calls: 301. |
| Global uses (`global $x`, `$GLOBALS[`) | 3,360 | 66 | 66 | — | |
| `require_once` | 1,838 | 1,684 | 1,686 | — | |
| `lib/**/*.php` | 189 | 190 | 190 | small final classes | 170 four-line hooks, `autoload.php`, 19 real files. See [lib/](#lib). |

## Decisions (2026-12-08)

The owner accepted decisions D1–D6 of the parity plan on 2026-12-08. The 2026-11-20 deferral of the Slim/Twig UI and
Background Life is **lifted**: both are now in scope.

| ID | Decision | Effect here |
| --- | --- | --- |
| D1 | Keep SYNTH's v2 protocol; turn the notify socket and GameRpc on by default | The client does not move to chevo's REST-plus-socket transport. `bin/notify-server.php` and the client's `WakeChannel`/`GameRpc` are still opt-in at `1a7878a`; P02 changes the defaults. |
| D2 | Port the Slim/Twig UI page by page, keeping SYNTH branding (`--synth-*` tokens, Pip-Boy accent) | The legacy `ui/*.php` pages stay until each page's port lands. P07, P08, then P33–P44. |
| D3 | chevo-style declarative action registry and closed-choice resolver; the Action Editor becomes an override layer | P05, P06, P42. |
| D4 | SYNTH ESP authorized, flat first; VR stays disabled for those capabilities | Unblocks follow, travel and pace packages: P15–P17. |
| D5 | Limit Distro Assistant to opt-in help and runtime checks | P47. |
| D6 | Promote `unstable` to `dev` before Wave 0 | Draft promotion PR #232. |

Kept on purpose, unchanged by the review:

| chevo area | Why SYNTH keeps its own shape |
| --- | --- |
| `playthrough_id` as a guid | It is a free-form protocol field shared byte-for-byte with the client, so it stays `text`. A switch needs a protocol and client change. New tables use uuid only for ids the server mints. |
| Server-private API keys | SYNTH keeps the shared Dwemer `api_keys` store (#62). |

## Not started

chevo has these and SYNTH has no equivalent. Feature-level gaps are in [Feature parity](#feature-parity).

| chevo area | What SYNTH has today | Package |
| --- | --- | --- |
| Generic EntityEditor (create, read, update and delete over DB entities via `/api/v1/editing`) | `api/v1/editing` covers the `config` entity only: list, read and PATCH, with no create or delete. chevo now has 26 `editing/*` routes. | P09 |
| Dialogue websocket listener (`bin/dialogue-websocket-listener.php`) | `bin/notify-server.php` sends wake-up hints and carries the GameRpc channel. `bin/synth-services.sh` and the WSL deploy start and health-check it. Dialogue stays HTTP (D1). | P02 |
| `managers/RumorManager` | chevo has an interface and class; rumors are part of Dynamic Oghma (chevo #719). SYNTH reads rumors in `WorldKnowledgeManager/GameplayKnowledge` (no separate manager). | P25 |

## Core and persistence

| chevo area | SYNTH today | Status |
| --- | --- | --- |
| `core/dbmanager` (Doctrine ORM, DAOs, migrations, as the only DB boundary) | Doctrine with the hash-pinned migration manifest and `SchemaCheck` (`schema-check --offline`). The DAOs follow `ConfigSettingDao` (see `core/dbmanager/dao/README.md`). Outside it there are still 289 `$db->` uses at `1a7878a` (13 more are inside) and 164 `pg_*` extension calls; [Raw SQL](#raw-sql) says which are statements still to convert. | partial |
| `core/entities/base`, `core/entities/system` | 117 base and 119 system entities. Every `public.core_*` table the migrations create (120) is mapped by an entity except `core_api_badge`, `core_extension_store` and `core_extension_migration`, which have table DAOs (`ApiBadgeDao`, `ExtensionDataDao`). The handoff's missing families (actions and world, `worker_job`, the eleven key-less tables) landed in #172 (actions, world, `worker_job`) and #174 (the key-less tables). | parity (mapping); callers partial |
| `core_*` table naming and fresh-install migration | The schema was rebuilt from scratch in chevo style, with no upgrade migrations from the old tables. Every table has a `core_*` name (for example `core_npc`, `core_action_issued`, `core_log`). | parity |
| API keys | The shared Dwemer `api_keys` store (#62). It is kept on purpose, rather than a server-private table. | SYNTH-specific |
| `core/contracts` | `ApiKeyRef` (PSR-4, `Synth\Core\Contracts`), plus `dialogue.php` and `narrator.php`, which are not PSR-4 yet. | partial |

## API (`api/index.php` -> `api/routes.php` -> `api/v1/*`)

Of the 30 routes chevo had at `e1f32e4`, all but `bgl/*` and `config/*` have a SYNTH adapter in `api/v1/`. Most adapters are thin and call into the existing root entry points (`main.php`, `gamedata.php`, `stt.php`, `itt.php`, `tts_status.php`). `api/v2/` is the internal native-dispatch layer behind `main.php`, not a public version.

chevo has since grown from about 30 to 112 route files. Under D1 SYNTH keeps its v2 protocol for the client, so these
are added only where a package needs a server endpoint (for the web UI or a new client message), not as a full mirror.

| chevo route group at `ceb8d16d` | Synthserver `1a7878a` | Package |
| --- | --- | --- |
| `bgl/*` (18) | `edit/bgl/{pt}` (roster read with each NPC's newest thoughts, diary entries and letters, the player's letters and its drive activity and purse, enrol, remove, write a letter, set drive, job and shop) for the Background Life page, with filtered roster history at `edit/bgl/{pt}/history`; `edit/bgl/{pt}/map`, `/player` and `edit/bgl/map-image/{id}` for the map page (P32); no game-facing `bgl/*` route (the game is asked over game RPC) | partial (P28–P32) |
| `editing/*` (26: action policy and offers, cost breakdown, database backups, event and memory edits, gallery, interact compositions, locations, narrators, NPC history, schedules and tasks, Oghma audit and updates, playthrough copies, private thought, quest authoring, reply review, server logs and assist, timelines, vision looks) | `editing/index.php` (config entity) | P09 and the owning feature package |
| `interact/*` (5) | — | P19 |
| `quests/*` (5: active, ai-stop, progress, vanilla-decide, watch) | `quests/active`. No progress, watch or vanilla-decide route: the client already sends quest events and journals on the v2 context, and the shadow decision runs on the server after a reply (P22). Authored quest progress is server-side, so ai-stop and progress are the AI Quest Manager's `edit/quests/{pt}` routes (P23) | P22, P23 |
| `dialogue/` action-receipt, combat-bark, director, director-note, director-scene, director-scene-line, npc-greeting | request, spoken, cancel, observe | P06, P14, P18 |
| `diary/*`, `context/pickup-policy` | — | P10, P15 |
| `context/history-delete`, `dialogue/scene-note` | `context/history-delete` and `dialogue/scene-note` (the in-game chat panel). SYNTH keeps one player scene note per playthrough for one hour in `core_player_scene_note` | P48 |
| `locations/place`, `locations/sync-status` | `locations/save`; `locations/catalog` (the Locations page's reads, P41) | P03 |
| `vision/` background, equipment, policy, status | `vision/describe`. Background frames, the policy and status routes and the equipment report are not ported (P26: background frames would call the vision provider without a click) | P26 |
| `npc/hypnosis`, `save/rollback-decision`, `narrator/web` | `npcs/{id}/hypnosis` (NPC editor, off by default; Undo is the profile-revisions Revert); in game `/hypnosis <instruction>` and `/hypnosis undo` (flat, v2 `npc_hypnosis`) | P18, P50, P24 |
| `speech/` open-mic, target, test; `tts/` connector-test, narrator-preview; `connectors/test` | `speech/transcribe`, `tts/*` (four) | P49, P36 |
| `config/*`, `player-summary`, `npc-info`, `player-voice/menu`, `gallery/file` | Served by `ui/*.php` pages | P35, P40, P37 |
| `mcp` | `mcp` (`api/v1/mcp.php`, answered before the extension hooks) | parity (P46) |
| `skyrim/stats` | Fallout stats in the client protocol | Skipped (Skyrim only) |
| — | `voice/preview`, `voice/samples` | SYNTH-specific |

| chevo area | SYNTH today | Status |
| --- | --- | --- |
| Router, versioned routes and request boundary | `.htaccess` allowlist read by `router.php`. `Synth\Lib\{LocalAccess,SameOriginRequest,RequestBody}` sit behind `lib/management_request_guard.php`. Requests without a length get 411 and oversized bodies get 413. See [REQUEST-BOUNDARY.md](REQUEST-BOUNDARY.md). | parity |
| `context/event`, `context/history`, `dialogue/{request,spoken,cancel,observe}`, `locations/save`, `messages`, `narrator/{checkpoint,transcribe}`, `npc/{add,view}`, `plugins/manifest`, `readables/read`, `save/{created,loaded}`, `speech/transcribe`, `tts/{studio,voice-preview,voice-sample,voice-samples,voice-sample-audio,pronunciations}`, `user/input`, `vision/describe`, `health`, `extensions` | Adapters in `api/v1/`. `context/history` and `npc/view` are SYNTH-shaped reads, through `SaveState/HistoryRead` and `CharacterManager/NpcViewRead`. `messages/<id>` serves both the durable queue (integer id) and the legacy cache key. | parity |
| `ext/<id>/...` | `api/v1/ext.php` answers routes declared by enabled extensions (#182). | parity |
| `config` (`index`, `player-tts`) | The Settings page (`/ui/configuration?tab=settings`) over the edit API `config` route and `ConfigManager`. | partial |
| `editing` (generic edit API) | The `config` entity only. | partial (P09) |
| `bgl/*` | `api/v1/editing/bgl-roster.php` (`edit/bgl/{pt}`): the roster page's read and the player's enrolment; the map page's read, the player's position and the user's map picture (P32). | partial (P28–P32) |

## Managers (`managers/<Name>/`, PSR-4 `Synth\Managers\<Name>\*`)

Code moved from `lib/` lives under `managers/<Name>/Native/`. It was moved, not rewritten: most of it is still procedural and uses the request-scoped `$db`, now mostly through DAO calls. The old path keeps a thin hook.

| chevo manager | SYNTH today | Status |
| --- | --- | --- |
| ActionsManager | Folder with `TwoStepActions`, `TradeOffer`, `CompanionOrders` and `Native/` action code (combat, gifts, social, wait, script proxy). `synth_social_tasks.php` still holds the largest block of raw SQL. | partial (procedural) |
| BookManager | `ReadingManager`: `ReadingEvent`, `ReadingHistory`, `CompanionReading`; `core_readable` (`Readable`, `ReadableDao`). Fallout 4 readables (notes, terminals, magazines) rather than books. Reading remarks (`READING_COMMENTS`, `NARRATOR_READING_COMMENTS`, off by default) and receipt-driven continuation (`READING_AUTO_CONTINUE`). | partial (magazines and holotapes not read aloud; no inventory check) |
| CharacterManager | `CharacterManager`, `NpcViewRead`, `DrunkState` (drunk NPC prompt, voice and optional flat standing idle), and `Native/` identity, biography and voice code. | parity (class); Native procedural |
| ConfigManager | `ConfigManager` over `ConfigSettingDao` (five scopes, `setEditable()`, `explain()`) and `ConfigFile`. | parity |
| Common favorites | [Dashboard stars](../managers/ConfigManager/README.md#common-favorites) and ordered flat positions. Independent native changes are confined to a private CLI fixture. | partial |
| ContextManager | `ContextManager`, `ConditionProjector`, `ActorConditionValidator`, and `Native/` context builders (history, nearby, location, world state, reactions). SQL moved to DAOs in #211; `data_history.php` keeps one history query. `NearbyPublicProfiles` (A86-1): authored public summary and appearance of nearby saved NPCs in the answering NPC's prompt (`core_npc.public_summary`, `public_appearance`); no per-playthrough player exclusion. | partial (procedural) |
| ExtensionManager | API 1.2 supports 19 hooks, timing, auto-disable, deferred events, routes, workers, a key/value store and checked table migrations. CLI uninstall retains database data. Distribution remains open. | partial |
| GameRpc | `rpc.game` over the notify-server socket (#178), on by default: bridge, loopback, seven methods and closed error codes. Callers check `session.info` `methods`: `GameStateGuard` (workers), `DialogueNearbyItems` (dialogue fallback) and `ActiveQuests` (`GET /api/v1/quests/active`). Untested in game. | partial |
| ListenerManager | `ListenerRouter` plus `Native/` ingress, request and runtime code. | partial |
| LocationManager | `LocationCatalog` over `LocationDao` / `LocationStateDao`. | partial |
| MemoryManager | `Native/` memory recall, ranking, vectors, diary, and middle-term, reading and writing through `MemoryDao` and the memory batch, summary, diary and middle-term DAOs (#207, #208, #210, #215). | partial (procedural) |
| MessageHandler | `core_message_queue` with `MessageQueueDao` (#175): admit, complete, exactly-once deliver (`UPDATE ... RETURNING`, later fetches get 409), cancel, expire, purge and announcement retry, used only when the server's `SYNTH_MESSAGE_QUEUE` is on (on when unset, `MessageHandler::DEFAULT_ENABLED = true`; `0` disables it) and the session listed the `message.queue` capability (the client source lists it by default; `[Server] MessageQueue=false` disables it). Speech messages only; no 202 acknowledgement for dialogue (a streamed reply). `MessageStatusReader` keeps the legacy cache-key path. | partial |
| Narrator | `PrivateNarratorManager`, `PrivateNarratorProtocol`, `NarratorObjectIdentity`. | parity |
| Notification | `NotifyServer`, `NotifyPublisher`, `NotifyConfig`, `NotifyHint` (opt-in). | parity |
| NpcRegistration | `NpcRegistration`, `RegistrationResult` and `ActorProfileRegistration` (#164). `gamedata.php` hands the `actor_profile` record to `ActorProfileRegistration`. The placed and runtime registration API is called only by tests: there is no `runtime_actor.register`, `.retire` or `.sync` wire message yet, and placed actors are not registered without a plugin manifest. | partial |
| PromptManager | `PromptManager` plus `Native/` prompt composition and injections. `core_prompt` goes through `PromptDao` (#177). | parity (class); Native procedural |
| ReferenceResolver | `PluginManifest`, `ReferenceResolver`, `Resolution` and `DeferredReferences` (#167). No endpoint calls it, and pending references are not persisted (`core_context_event` has no `context_metadata` column). | partial |
| SaveState | `SaveState`, `HistoryRead`, and `Native/` playthrough snapshot and rollback. `playthrough_schema.php` and `save_rollback.php` still use raw SQL. | partial (no save storage) |
| ServerStatus | `HealthCheckManager` plus `Native/` backup, log trim, auditing. | parity |
| TtsStudio | `VoiceSampleStore`, `VoicePreviewManager`, and `Native/` TTS jobs, pronunciation, voice catalog and cloning. | parity (class); Native procedural |
| Relationships | `AuthoredRelationships`, `Native/` evaluator, `Legacy/` relationship system. Statements moved to DAO methods in #206; the visible-history readers still query the caller's connection. | partial (procedural) |
| WorldManager | `WorldManager` (#171) over the `world_context` payload: Fallout date, time, location, worldspace and weather. `ContextManager/Native/data_location.php` delegates to it. No hold or region concept and no derived weekday or season; the canonical region lookup is still legacy code. | partial |
| RumorManager | `WorldKnowledgeManager/GameplayKnowledge`: learned facts and rumors in `<gameplay_knowledge>`, including group deaths at a place (`core_worldknowledge_death_tally`, CHIM 4's groupDeaths) | partial (P25: no deaths, Background Life, books or followers) |
| BglManager | `BglManager`: roster (`core_bgl_enrollment`) with automatic enrolment of companions and NPCs the player met, the player's own enrolment and removal, position samples (`core_bgl_position`) from the flat game's `actors.positions`, and where each NPC is now (seen, by its P17 routine, or last seen). Inner life (P29): a thought per game-time slot, the day's diary entry and companion letters to the player (`core_bgl_run`, `core_bgl_entry`), read through the loaded save's ancestry, in the NPC's `<background_life>` prompt section; diary entries copied into `core_memory`. Letters (P30): the courier hands NPC letters to the flat game (`bgl.letter.deliver`, receipts in `core_bgl_letter_delivery`), the player writes letters on the page (`core_bgl_player_letter`) that the NPC reads and answers. Encounters of roster NPCs with each other and the player from position samples (`core_bgl_encounter`, feeding gameplay acquaintances) and their off-screen conversations. Drive mode (P31): per-NPC drive, job and shop (`core_bgl_npc_rule`); a driven NPC's run answers one action (work, sell, buy, travel, socialize, rest, and with a setting a change of its own routine) stored in `core_bgl_activity`; a simulated caps economy with jobs, goods and enrolled merchants (chevo's `simulate`; never moves game caps or items); visits and merchant deals become meetings and trade talks. The courier's fee is asked in the game's message box (flat). No courier actor, nearby-people scan, encounter consent, `real` economy or game transfer, drive packages, needs or terrain tiles. Map (P32, `BglMap`): Commonwealth, Far Harbor and Nuka-World from shipped text manifests, the catalog's places, NPC, story-trip and player markers; no shipped picture (a user picture may be laid under it) and no local map capture. | partial (P28–P32) |
| DecisionManager | Two-step actions and Jev make their own bounded calls. | not started (P05) |
| InteractManager | `PlayerAction`: the flat wheel's described action (`input_text` `player_action`, V205) worded as an action turn; compare and give stay in `ActionsManager/PlayerExchange`. `InteractCompositions`, `InteractCompositionEditor` and `InteractEffects`: two stock recipes with saved changes, run through the `InteractRecipe` action (flat, off by default). No planner or runs. | partial (P19) |
| NpcTaskManager, ScheduleManager | `NpcTaskManager`: Create_Task, Resolve_Task, Remember_Place, Go_To_Place and Set_Schedule; `core_npc_task`, `core_npc_place`, `core_npc_schedule`; `<npc_tasks>`; daily routines applied by the flat game on its own clock. Social visit tasks stay in `ActionsManager/Native/synth_social_tasks.php`. Editor API `/edit/npc-schedules/{pt}/{npc}` (`ScheduleEditor`) and the NPC editor's Schedule tab set sleep, work and a one-time meeting and remember a discovered place; `/edit/npc-tasks/{pt}/{npc}` and the Tasks tab add, edit, cancel and complete authored tasks. No server tick (the game runs the routine). | partial (P17) |
| PrivateThoughts | — | not started (P11) |
| Diary | Diary code inside `MemoryManager/Native`; WaitDiary from the flat game's `diary.automatic.wait` with per-NPC consent (`core_wait_diary_consent`, `WaitDiaryConsentDao`). | partial (P10) |
| QuestEngine, QuestAuthoring | `QuestManager` (access, knowledge, reactions, quest memory `QuestMilestones`, `QuestShadowDecision`, authored quests `AuthoredQuests`, `QuestDefinition`, `AuthoredQuestProgression`, `QuestDraftGenerator`). | partial (P22: no Dynamic Oghma watch rules, P25. P23: authoring, activation, server-side progress and NPC-paid rewards; A85-3: model drafts without rewards, off by default; no game-placed assets or Pip-Boy entry) |
| VisionManager | `VisualContext`: PipVision capture, looks (`VisionLooks`, `core_vision_look`), gallery actions. Background place looks (A92-4, `VISION_BACKGROUND_PLACES`, off by default): the flat game sends one HUD-free `place_describe` capture when the player settles in a new location, described once only while the place has no look. Background NPC looks (`VISION_BACKGROUND_NPCS`, off by default, flat): one HUD-free `npc_describe` capture of an NPC in view. No background equipment captures | partial (P26) |
| ReplyReview | Response viewer and replay CLI. | partial (P37) |
| DatabaseBackups, PlaythroughCopies | Automatic backup in `ServerStatus/Native`; reviewed transcripts and same-player location and NPC rule copies with undo in `SessionManager`. Legacy switching stays paused. | partial (P44) |
| McpAdapter | `managers/McpAdapter`: loopback-only MCP endpoint over the edit API; 11 read (three server-log tools over `ServerLogTools`) and 4 write tools. No `journal_list` tool. | partial (P46) |
| Song library | Typed requests, repertoire pages, exact performer playback and operator CLI for local generation, review and removal. No autonomous requests or cloud generation. | partial |
| DialogueManager (`ResolvedGesture`) | Flat `DialogueManager.php`; `GestureCatalog` maps a line's mood to a reviewed Fallout4.esm idle, once per ordinary reply on its first line whose mood is known (A81-3, off by default). Native `/talk` lines carry no mood, so no gesture. | partial (P49) |
| Skyrim | Skyrim stats. | skipped |
| OghmaManager | Skyrim knowledge. SYNTH has `WorldKnowledgeManager` (with `Fallout/` content packs); gameplay layer (who knows whom, facts, rumors) in `GameplayKnowledge` and `GameplayLearning` (P25). | SYNTH-specific |
| (no chevo equivalent) | `Conversation` (rechat, autochat), `QuestManager`, `VisualContext`, and the flat `SpeechManager`, `SessionManager`, `ReceiptManager`, `DialogueManager`. | SYNTH-specific |

## Drivers

| chevo area | SYNTH today | Status |
| --- | --- | --- |
| `drivers/llm` | `LlmDriverInterface`, `LlmWrapper`, and one driver per provider in `Drivers/` (OpenAI, OpenRouter, Google OpenAI, Groq, KoboldCpp, Player2). `LlmWrapper::PROVIDER_DRIVERS` maps each saved legacy `driver` name to its class (the `connector/` hooks were removed in R03). `resources/llm-templates/` holds prompt templates. `Logging/` records requests to `core_llm_request_log` (#165). | parity |
| `drivers/tts` | `TtsDriverInterface`, `TtsWrapper`, and one driver per provider registered via `TtsProviderRegistry`, plus `SpeechAudio` and `SpeechStorage`. | parity (shape) |
| `drivers/stt`, `drivers/itt` | Wrapper plus one driver per provider. `Native/stt-*.php` and `Native/itt-*.php` are the legacy entry files picked by driver name. | parity |

## Workers and bin

| chevo item | SYNTH today | Status |
| --- | --- | --- |
| `WorkerInterface`, `WorkerRegistry`, `WorkerLimits`, `WorkerReport`, Supervisor, `bin/worker.php`, `bin/worker-supervisor.php` | `workers/Supervisor`. `bin/synth-services.sh` starts the supervisor with a `speech` lane and a `general` lane. The legacy manager runs only with `SYNTH_LEGACY_MANAGER=1`. Enabled extensions' declared workers join the `general` lane. | parity |
| Memory workers (chevo: IndividualMemory, MemoryContext, MemoryEmbedding, MemorySources, MiddleTerm), Relationships, ExtensionEvents | `workers/{Memory,Relationships,ExtensionEvents}`. The logic was moved, not split into chevo's memory workers. | partial (P10) |
| WaitDiary worker | — | not started (P10) |
| BiographyAutofill, DynamicBiography workers | `workers/BiographyAutofill` writes a first biography (`CharacterManager/BiographyGenerator`, off by default); `workers/Profiles` keeps the dynamic profile updates the game asks for with `profile_refresh`. "Update now" in the NPC editor wakes the game (`profile.refresh_requested`) for a `requested` refresh of that NPC (P13b); "Revert" works on the authored profile text through `core_npc_profile_revision`, not on the save-bound dynamic revisions. | partial (P13, P13b) |
| BglEnroll, BglLetters, BglLife, BglTrack workers | `workers/BglTrack` (`bgl-track`): chevo's bgl-enroll and bgl-track in one, no LLM, off unless `BGL_ENABLED`. `workers/BglLife` (`bgl-life`, P29): thoughts, diary entries and companion letters, off unless `BGL_LIFE_ENABLED`, capped per run and per hour, with the roster page's Run now; no standing orders or actions. `workers/BglLetters` (`bgl-letters`, P30): the courier, no LLM, off unless `BGL_LIFE_LETTERS`. | partial (P28–P30) |
| TTS, profile and Player2 workers | `workers/{Speech,Profiles,Player2}`. | SYNTH-specific |
| `bin/notify-server.php` | Wake-up hints and the GameRpc channel, on by default (D1, P02); `--check` is its health check. | parity |
| `bin/npc-schedule-tick.php`, `bin/npc-task-destination.php` | — (the flat game applies routines and Go_To_Place itself) | not needed (P17) |
| `bin/db-backup.php`, `bin/chevo-dbadmin` | Automatic backup only. | partial (P44) |
| `bin/log-maintenance.php`, `bin/chevo-diagnostics.php` | Log trim in `ServerStatus`; the Diagnose assistant is on the Server Logs page (`managers/ServerLogs`, P34); no CLI diagnostics bundle. | partial (P34) |
| `bin/mcp-access.php` | Root-only `status|off|read-only|read-write` over `core_mcp_access_policy`. | parity |
| `bin/bgl-map-import.php` | — | not ported (P32: SYNTH builds no terrain tiles; a user picture goes in `data/bgl-maps/`) |
| `bin/message-maintenance.php` | Retention for the response log and the durable message queue: expiry, cancellation of cancelled speech work, announcement retry, and deletion of old terminal messages. History events are counted, never pruned. | parity |
| LLM request log tools | `bin/llm-request-log.php`: `list`, `show`, `replay` (dry run unless `--send`) and `prune` with retention settings. | parity |

## Config, extensions, tests, startup

| chevo item | SYNTH today | Status |
| --- | --- | --- |
| `config/config.inc.tmpl.php` | Read by `ConfigManager/ConfigFile`. `conf/conf.sample.php` stays as a compatibility shim. | parity |
| `extensions/` | `extensions/talk-awareness` is the reference extension, with its page in Config Hub. The `ext/relationship_system` hooks were removed in R03; the relationship extension code is in `managers/Relationships/Legacy`. | parity |
| `tests/` and root `phpunit.xml` | `tests/<Area>/` under one root `phpunit.xml` and one `composer.json`, run in CI. | parity |
| `lib/Logger` | `Synth\Lib\Logger` (classifier, level, caller, redaction, file sinks, a single error handler). | parity |
| Startup (one composition root, PSR-4) | `lib/autoload.php` is the single autoloader entry and `Synth\Bootstrap` is the composition root. Config, DB and engine-path access go through `Bootstrap` accessors (#150–#187); the legacy function files load through Composer `files` (#198). | partial (`require_once` remains) |

### lib/

`lib/` has 19 real files and `autoload.php`. The other 170 are four-line hooks kept at their old paths for legacy callers. [LIB-INVENTORY.md](LIB-INVENTORY.md) records where each moved file went.

| File | Planned home |
| --- | --- |
| `LocalAccess`, `SameOriginRequest`, `RequestBody`, `PlayerName`, `PronunciationDictionary`, `classes/Logger` | Stay in `lib/` (small final classes, as in chevo). |
| `postgresql.class.php` | The legacy `$db` wrapper. It goes away when the raw SQL is gone. |
| `settings.php`, `core/settings_presets.php`, `db_connection_settings.php` | `ConfigManager`. |
| `runtime_bootstrap.php` | `Synth\Bootstrap`. |
| `management_request_guard.php` | Stays as the request-boundary entry. |
| `legacy_core_functions.php` | The guarded functions from the old connector, narrator and NPC classes, loaded by Composer `files` (#198). Owning managers. |
| `chat_helper_functions.php`, `data_functions.php`, `misc_ui_functions.php`, `utils.php`, `logger.php`, `synth_private_narrator.php` | Owning managers or `ui/`. `logger.php` and `synth_private_narrator.php` are already near-hooks. |

## Remaining work

The long tail. Each item can be done in small slices, one draft PR each, with a full sandbox run on the exact head.

### Entities and DAOs (schema)

The schema needs a single writer, because the migration manifest is hash-pinned and the baseline statement count is fixed in a test. The generator and the hash tool are in [tools/schema/](../tools/schema/README.md); the design record is [SCHEMA-REDESIGN.md](SCHEMA-REDESIGN.md) (§13 records the owner decisions) and [SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md).

Done since the handoff: entities and DAOs for every family (#158–#172), primary keys for the eleven key-less tables
(#174), `core_llm_request_log` (#165), `core_message_queue` (#175), and SchemaMigrations step 10b, which deleted
`lib/core/database_schema/*.sql` (#183).

Schema steps still to do:

All four were re-checked at `1a7878a` and are still open.

- Rename `core_npc.id` to `character_id` (the baseline still creates `core_npc.id`), then the remaining column renames.
- Replace the remaining views. The fresh baseline still creates six `synth.*` views (`combined_bio_templates`,
  `combined_core_action`, `combined_descriptions`, `memory_v`, `synthnpcs`, `worldknowledge_effective`).
  `public.synth_key_references` is the shared-key interface and is meant to stay.
- Add `context_metadata` to `core_context_event` so `ReferenceResolver` can persist pending references (P04).
- Decide whether `core_api_badge` and the extension tables get entities, and register `ApiBadgeDao` in `Database::DAOS`
  or record why it stays outside.

### Raw SQL

Classified at `2bbe8c8` and re-checked at `1a7878a` with the method below. Inside `core/dbmanager` raw DBAL and
`pg_*` are allowed: the DAO README keeps locks, leases, claims and append-only checkpoint writes as parameterized
DBAL inside the DAO, and `lib/postgresql.class.php` (84 `pg_*` calls) is the legacy `$db` wrapper itself.

**`$db->` uses (302 at `1a7878a`):** #231 converted the two original-context reads in `synth_protocol_state.php` and
their `escapeLiteral`, so the adapter row drops from 24 to 22 and escaping from 32 to 31. The rows below sum to 298;
four uses are not in any row, the same gap as in the `2bbe8c8` split. Reclassify them with the next conversion.

| Kind | Uses | Disposition |
| --- | --- | --- |
| Lock and transaction wrappers (`withNativeRequestLock` 88, `isTransactionIdle` 36, `withManagementTransaction` 7, `withClaimedRequestLock` 3, `assertTransactionCurrent` 1) | 135 | Not SQL statements. They hold the request connection's lock or transaction around DAO calls. Stay until the wrapper moves into `core/dbmanager`. |
| Escaping (`escapeLiteral` 25, `escape` 6) | 31 | Builds SQL text next to the statements below; goes with them. |
| Statements inside `core/dbmanager` (`SharedApiKeyStore`, `SharedSessionDriver`, `UtteranceRepository`) | 11 | Inside the boundary. |
| Transaction control outside it (`BEGIN`, `COMMIT`, `ROLLBACK`, `SET LOCAL`, `LOCK TABLE`) | 53 | Intentional: the caller owns the transaction its DAO calls share. |
| Liveness and encoding probes (`SELECT 1`, `SHOW server_encoding`) | 4 | Intentional. |
| Session advisory locks (`workers/Player2/Native/player2_health.php`, `workers/Profiles/Native/dynamic_update_util.php`) | 4 | Intentional single-runner guards; move into a DAO with their workers. |
| Intentional data and DDL adapters | 22 | Fallout catalogue release apply on its own connection under table locks (`fallout_catalogue_sql.php`, 10, plus the catalogue connection accessor in `synth_protocol_state.php`, 1); startup and bootstrap checks (`lib/runtime_bootstrap.php` 3, `tools/bootstrap-database.php` 3); the legacy index drop in `worldknowledge_catalog.php` (1); table-parametric rollback in `save_rollback.php` (3); the `current_worldknowledge_topic` read in `WorldKnowledgeManager/TurnWorldKnowledge.php` (1, see below). |
| Statements still to convert | 42 | Listed below. |

Statements still to convert (42 at `1a7878a`, unchanged since `2bbe8c8`), by file:

- `core_context_event` writes through the legacy `$db->insert()`: `managers/ListenerManager/TurnEvents.php` 8, `gamedata.php` 5, `api/v2/pipeline.php` 2, `lib/chat_helper_functions.php` 1, `managers/CharacterManager/Native/import_files.php` 1, `synth_protocol_state.php` 1.
- `managers/ListenerManager/TurnEvents.php` save-rewind cleanup (8): two reads (`core_context_event`, `core_memory`) with one `fetchArray` over the second, four deletes and one update across `core_context_event`, `core_speech`, `core_memory`, `core_memory_log` and `core_response_log`, with the cutoff interpolated into the SQL text.
- `lib/settings.php` (4): general-scope `core_config_setting` reads and upserts. Planned home: `ConfigManager`.
- `managers/ActionsManager/Native/synth_social_tasks.php` (5), `workers/Profiles/Native/synth_profile_state.php` (2), `managers/ContextManager/Native/data_history.php` (1), `managers/ListenerManager/Native/synth_runtime.php` (1, the default-profile repair), `workers/Profiles/Native/dynamic_update_util.php` (1, a history CTE read), `managers/Conversation/Rechat/synth_autochat.php` (1, `insertNativeHistoryOnce`).

**`pg_*` extension calls outside `core/dbmanager` and `lib/postgresql.class.php` (164):** 86 statement calls
(`pg_query`, `pg_query_params`, `pg_send_query_params`); the other 78 read results, report errors or check connection
state for those statements.

| Kind | Statements | Disposition |
| --- | --- | --- |
| Savepoint control in `managers/Conversation/Rechat/` (five files) | 21 | Intentional: nested rollback inside the caller's transaction. |
| Extension migration runner (`ExtensionManager/Native/plugin_package_manager.php`) | 7 | Intentional adapter: checked extension migrations in their own transaction. |
| Installer, repair tool and catalogue connection (`bin/install-db.php` 3, `tools/repair-npc-biography.php` 2, `fallout_catalogue_sql.php` 3) | 8 | Intentional adapters. |
| Lock control on the caller's connection (`synth_profile_state.php`, a `LOCK TABLE`) | 1 | Intentional, as for the `$db->` transaction control above. |
| Playthrough snapshot schemas (`SaveState/Native/playthrough_schema.php`) | 9 | To convert. |
| Data statements on the caller's locked connection | 40 | To convert, keeping the locks and the connection scope inside the DAO: `synth_social_tasks.php` 13, relationship readers in `managers/Relationships/Native` and `workers/Relationships/Native` 14, `TtsStudio/Native/synth_tts_jobs.php` 5, `QuestManager/Native/quest_knowledge.php` 3, `WorldKnowledgeManager/TurnWorldKnowledge.php` 2, and one each in `synth_history_speech.php`, `synth_audience_control.php` and `synth_action_inventory.php`. |

Constraints recorded for the residue:

1. **Original-context reads:** done. #231 reads the v2 snapshot and v1 latest context in
   `synth_protocol_original_context()` through the runtime context DAO.
2. **`WorldKnowledgeManager/TurnWorldKnowledge.php`:** one read of `current_worldknowledge_topic` stays as SQL, because `WorldKnowledgeVocabularyTest`'s fake `$db` scripts that query. To convert it, first change the test to stub `ConfigManager`, which needs a reset or inject hook on the singleton. The `synth_mode` readers also keep SQL (locked or on their own connection).
3. **Failure semantics:** the #217–#225 slices were intended to keep each converted read's prior failed-query and
   no-row behaviour. Known error-path differences are tracked separately. One change is intentional: since #225 a
   failed bulk event-log delete propagates the database error instead of reporting the selected rows as deleted.
   Conversions of the residue should state any such change the same way.

### Globals and require_once

The method and the converter are in [GLOBALS-PASS.md](GLOBALS-PASS.md). Its per-slice tables use the older `71d3eb8` baseline.

- **Remaining global uses (66):** `bootstrap.php` 49 (the `Bootstrap` store itself), literal `{$GLOBALS["SYNTH_NAME"]}`
  and `PLAYER_NAME` prompt placeholders 11 (text to substitute, not accesses), `lib/Logger.php` 2,
  `tools/globals-*.php` comments 2, and `global $wkArticleDao` twice in `ui/worldknowledge_upload.php` (from #196).
  GLOBALS-PASS.md records 64 at `e2e85c3`, but the same method gives 66 there and at `2bbe8c8`; its exception list does
  not name the `ui/worldknowledge_upload.php` uses.
- **Accessor pattern:**
  - Reads go through `\Synth\Bootstrap::db()`, `enginePath()`, `engineRoot()`, `requestEvent()`, `claimedRequest()`, `gameRequest()`, or `config('NAME', $default)` for anything else.
  - Don't convert writes, by-reference uses or `new $GLOBALS[...]`.
  - Never run the converter on `bootstrap.php`, because it recurses.
  - To retire a name: add a setter on `Bootstrap` (or a request-context object), move the writers to it, then switch the accessor to read the object.
- **`require_once` (1,684):** by directory ui 398, managers 396, lib 235, drivers 138, root 129, workers 64, processor 59,
  service 42, api 41, core 37, tts 34, stt 26, tools 25, functions 20, bin 14, debug 9, ext 8, connector 5, prompts 4.
  The most-required targets are `runtime_bootstrap.php` (109), `autoload.php` (96), `logger.php` (76),
  `synth_protocol_state.php` (43) and `chat_helper_functions.php` (40). GLOBALS-PASS.md (status section) records why the
  remaining explicit requires are entry loaders, files with load-time side effects or module hubs. Next steps:
  1. Turn the remaining function groups into autoloaded classes, keeping the old function names as thin wrappers until their callers move, or add them to the Composer `files` section where they are always needed.
  2. Work one directory per PR.

### Behaviour gaps against chevo

Infrastructure behaviours from the 2026-11 comparison. The full feature comparison is in [Feature parity](#feature-parity).

| chevo behaviour | SYNTH today |
| --- | --- |
| Durable message queue (`core_message_queue`): a 202 reply, then a WebSocket `message_available` push, then a fetch that succeeds exactly once (a second fetch gets 409) | Built for speech (#175): exactly-once fetch with 409 afterwards, announcement over the notify channel, polling fallback. On by default on both sides (server unset = on; client source lists `message.queue` by default) and used only when both agree; `SYNTH_MESSAGE_QUEUE=0` or `[Server] MessageQueue=false` falls back to the legacy cache-key poll. Still missing: a 202 acknowledgement for dialogue and message types other than `speech`. |
| LLM request log with replay (`core_llm_request_log`) | Built (#165): recorder, sanitizer, replay through the same or another connector, retention. Speech, transcription and vision requests are logged in `core_media_request_log` (WP25). |
| Extension hooks, routes, workers and tables | `game.event.recorded` covers committed v2 observations, `npc.registered` covers new runtime characters and `playthrough.started` covers first context capture. Slow handlers are logged. Uninstall can remove settings explicitly. |
| GameRpc channel (`rpc.request` / `rpc.response` over the socket) | Server channel built (#178), opt-in. No server code calls `GameRpc::forSession()` and nothing reaches a prompt. The SYNTH client answers only `ping` and `session.info`; CHIM_4 registers about 30 game calls. P02. |
| Typed runtime-actor registration and deferred load-order references | Server classes exist (#164, #167). The wire messages and persisted pending references are not built. P04. |
| A decision service (closed-choice typed picks with fallback) | Two-step actions (#68) make one bounded call through the `CORE_CONNECTOR_TWO_STEP` connector setting; Jev makes its own. P05. |
| Extension distribution (phase 6) | Not built (also pending in chevo). |

### Risks

- **Shared API keys:** DwemerDistro doesn't register SYNTH as a key consumer yet, so CHIM could delete a key SYNTH uses (#62). The server publishes `public.synth_key_references` for that bridge; the consumer side is outside this repository and was not checked here.
- **Not checked in a real install:** nothing in the parity pass has been checked with real Apache, a browser or in-game. The highest-risk changes are #112 (front-controller allowlist) and #110 (supervisor as the default runtime). The DAO conversions (#168–#225) change how almost every request reads and writes the database; their coverage is disposable-database and fake-connection suites, not an installed server.

## Feature parity

chevo `ceb8d16d` against Synthserver `1a7878a`, from reading code. "Missing" for Background Life, Hypnosis, private
thoughts, WaitDiary, Interact, quest authoring, NPC tasks and MCP means no manager, worker, route or keyword was
found. Synthserver leads on audiences, the caps economy, combat awareness and Fallout content; it trails on actions,
memory administration, quests, narrator triggers and all of Background Life. Client-side gaps are in the SYNTH
repository's `docs/design/FEATURE-PARITY-MATRIX.md`.

| chevo area | Synthserver today | Status | Package |
| --- | --- | --- | --- |
| Dialogue pipeline, Rechat, group conversation | `api/v1/dialogue/*`, `ContextManager`, `PromptManager`, `Conversation/Rechat` | parity or ahead | — |
| Extensions, supervisor, notifications, LLM request log, cost breakdown | Present | parity | — |
| Action system (one declaration, resolver, receipts, outcomes, policy, Cheat Mode confirm) | `ActionsManager` (two-step, trade, companion orders) and the Action Editor | partial | P06 |
| Action set | Caps, items, follow, wait, seat, move, equip, consume, barter, attack | partial | P15, P16 |
| Decision service | One-off two-step call and Jev | partial | P05 |
| Chat modes: Hypnosis, Smart Wait; Director scenes | Hypnosis in the NPC editor (`NpcHypnosis`, off by default); Smart Wait private narrator scene (`narrator_smart_wait`, off by default); Director scene classes (`DialogueManager/DirectorScene*`, admission, cast) not yet registered to a route; legacy Director | partial | P18 |
| Event comments, combat barks, bored lines, kill detail | `EventCommentCatalog` and `EventCommentSpeaker` admission for v2 level-up and post-combat comments; client-chosen speaker; combat barks and bored lines from the client; kill detail: flat deaths carry the killing blow's weapon, worded in the hard-kill comment and death facts (no spell, follower-credit or foe-strength detail); small world events (`WorldEvent::KINDS`): lock picked, terminal hacked, items crafted, location cleared, settlement built, items harvested, addiction, activators, perk, illness, magazine, speech challenge | partial | P14 |
| Gestures | `GestureCatalog`: mood to cue once per direct reply, `speech.gesture.v1`, flat only, off by default (`DIALOGUE_GESTURES`); 9 reviewed base cues including reciprocal toasts, no model-offered categories | partial | P49 |
| Private thoughts | `managers/PrivateThoughts`: an optional unspoken thought kept with an NPC's own native reply, read back only in that NPC's next prompt and in the Event Log (`edit/context-event/{rowid}/private-thought`); per-NPC `private_thoughts_enabled`, off by default | partial | P11 |
| Memory workers and memory administration | `workers/Memory`; delete only | partial | P10 |
| Diaries (requested, player, wait, book) | Requested, player, narrator, book and wait (`diary.automatic.wait`, per-NPC consent) | partial | P10 |
| Biographies and dynamic profile | 204 Fallout templates, profile workers, automatic first biography, per-profile backup dialogue connectors on native `/talk`; NPC defaults are the default NPC profile. "Update now" asks the game for an immediate `requested` refresh of one NPC (P13b); "Revert" restores the authored profile text from `core_npc_profile_revision` (P13b), while dynamic revisions stay save-bound and made only for a game `profile_refresh` | partial | P13, P13b |
| Relationships | Authored storage editor (`edit/playthrough/{pt}/relationships`, Relationships page), build preview (stores nothing) and the after-turn evaluation hook (`TurnRelationshipEvaluation`, legacy turns) | partial | P12 |
| Oghma, Dynamic Oghma, rumors | `WorldKnowledgeManager` and quest-aware knowledge; person articles open to the person and their acquaintances; gameplay layer (`core_worldknowledge_acquaintance`, `core_worldknowledge_fact`) from introductions, overheard names, quest starts, witnessed crimes, downed NPCs, registered NPC deaths and happenings (cleared locations, notable kills, group deaths at a place via `core_worldknowledge_death_tally`). No shipped NPC article pack, no admin view | partial | P25 |
| LocationManager | Stored catalog from the `location_catalog` v2 event; prompt use (`LocationVicinity`: place note, nearby and named places, location description); Locations page with overrides (`core_location_override`); `/place` named places; known places skip background looks | partial | P03, P41 |
| Books | Readables: reading events (terminals, magazines, holotape titles, mod books), `core_readable` and companion reading aloud by passage (terminals and mod books; not magazines or holotapes); reading remarks (off by default) and receipt-driven continuation; no inventory check | partial | P27 |
| Quest engine | Quest access, knowledge and reactions; quest memory (`core_quest_milestone`) shown to the narrator only; journal-based shadow decide (logged, never applied, off by default); server-chosen quest comment speakers. Watch rules wait for Dynamic Oghma (P25), AI progression for AI-authored quests (P23) | partial | P22 |
| Quest authoring | AI Quest Manager: revisions, activation, conversation progress, NPC-paid rewards and model drafts (one call per click, no rewards, off by default). No game-placed assets or Pip-Boy entry | partial | P23, A85-3 |
| Background Life (roster, tracking, inner life, letters, drive, economy, map) | Roster with automatic and manual enrolment, position tracking over game RPC (flat), a roster page; inner life (thoughts, diary entries, companion letters); letters by courier both ways (flat); encounters and NPC conversations; drive mode with per-NPC drive, job and shop, and a simulated caps economy with enrolled merchants (no game moves); off by default. No drive packages or real economy; a map page without terrain tiles or local map capture | partial | P28–P32 |
| NPC tasks and schedules | Tasks from conversation with deadlines and receipts, remembered places with Go_To_Place, daily sleep and work routines applied by the flat game, `<npc_tasks>`, a schedule editor and a Tasks tab (authored tasks) on the NPC page; no arrival credit | partial | P17 |
| Interact | Wheel Interact chooser (flat): describe what you do with an optional item, or compare and give an item; the NPC reacts in an ordinary turn and may accept a recipe that restores Health or crippled limbs. No planned effects or magic | partial | P19 |
| NPC perception scan | `ContextManager/NpcPerception` and `<in_sight>` from the game's `actor.perception` read (flat), with object notes (`ObjectNotes`: Fallout fixtures and stored item descriptions) and What NPCs See on the PipVision page (`GET roleplay/perception`); a view picture of what the NPC sees (`VisualContext/NpcView`, shared view only, off by default; not chevo's camera jump); no noticed sightings | partial | P21 |
| Vision looks and policy | Place and NPC looks in `core_vision_look`: a Describe capture keeps its place's look, Describe appearance keeps an NPC's, authored text and lock win; prompts show the place's and the speaker's look with the equipment seen. Background place looks (`VISION_BACKGROUND_PLACES`, off by default; known places skipped); background NPC looks (`VISION_BACKGROUND_NPCS`, off by default); no background equipment captures | partial | P26 |
| Narrator triggers and pairing | Private narrator: automatic welcome, random, bored, quest and note lines, per-save roster and retire; talking objects | partial (no web pairing) | P24 |
| GameRpc, NpcRegistration, ReferenceResolver | Built; only tests call them | partial | P02, P04 |
| Save timelines, playthrough copies, rollback prompt | Manage Saves: copies with restore, delete and Recovery; Other Timelines switches a save to a kept line through its history bookmark; save points. History is deleted only through the in-game prompt | partial | P44, P50 |
| Database backups, restore, reset | Automatic backup only | partial | P44 |
| Message queue | Speech messages only | partial | P45 |
| Reply review, ratings, explain | Viewer, ratings, Explain (one Summaries call on request) and Request Logs' Compare; replay CLI | partial | P37 |
| Log assistant, request-log explain | Diagnose on Server Logs (P34): bounded read-only tool loop through the Summaries connector, run only on Ask; no request-log explain | partial | P34 |
| MCP adapter | 15 tools over the edit API and the server log reader, loopback only, off by default; no journal tool | partial | P46 |
| DwemerDistro Assistant | [Server Logs pairing](../managers/AssistantManager/README.md) | partial, requires local provisioning (D5) | P47 |

Thirteen open CHIM 4 pull requests also count toward parity (chevo #717, #719, #724, #725, #727–#732; CHIM_4 #55, #58;
the Dwemer-Dynamics CHIM_4 sync #212). Each is ported only after it merges upstream; the tracker maps them to packages.

SYNTH-only behaviour that every port must keep: the v1/v2 protocol, capability negotiation, flat and VR gating, the
closed game-call list and wake hints; WorldKnowledge packs, the Fallout catalogue, stats, SPECIAL observations and
biography templates; caps transfers with paired receipts, barter and trade confirmation; Whisper, Close, Shout and
Everyone audiences, conversation holds and the Auto Chat rewrite; combat targets, enemy awareness and companion combat
comments; private narrator definitions and talking objects; Player2, the Codex local provider, the curated voice
catalog and the five-provider TTS policy; and the shared Dwemer `api_keys` store. Skyrim-only features (bounty,
training, shouts, brawl, carriages, Civil War, Skyrim stats, Skyrim animation records) are skipped or mapped to a
Fallout 4 equivalent in the tracker.

## UI parity

chevo serves one Slim/Twig shell (`ui/public/index.php`, `ui/nav.php`, `ui/templates/*.twig`) with four menus
(Playthrough, World, Settings, Control Panel). Synthserver hubs load legacy `ui/*.php` pages in an iframe under a
navbar. Under D2 each page is ported to a Twig shell with SYNTH branding once P07 (Slim/Twig foundation) and P08
(shell, navigation, `page_head`) land. "Parity (port)" means the features match and only the shell port is left.

| chevo page | Synthserver page | Status | Package |
| --- | --- | --- | --- |
| Profiles, Prompts Manager | `/ui/configuration?tab=profiles` (P35): profile list and editor (name, slot, prompt, switches, response, voice and backup connectors, setting overrides), New, Delete and Make NPC/Narrator default (P35b; the default NPC and Narrator profiles cannot be deleted). `/ui/configuration?tab=prompts` (P35): searchable list, read-only default, custom wording with Save and Clear. R13b added Test, Clone, Import, Export, Rules and Metadata JSON (the RPG comment and dynamic-field keys are edited there), and Prompts CSV import and export; the classic pages are retired | ported | P35, R13b |
| NPC Biographies, Descriptions | `/ui/configuration?tab=npcbio\|items` (P38): stock and your rows in one list with a Source column, Edit copy of a stock row, Undo after a delete. CSV import, example, export and delete-all on each page's Batch card (R13c; the classic pages are retired). JSON import and export, Recently Deleted with Restore, and a recorded Manual source (WP20) | ported | P38, R13c, WP20 |
| Server Plugins | `/ui/configuration?tab=serverplugins` and `?tab=extensions` (R13b; the classic pages are retired) | parity (port); SYNTH has more | P33, R13b |
| Oghma audit, Relationship logs, Cost breakdown, Response queue, Cache | Slim/Twig read-only views (`?section=control&tab=worldknowledgeaudit\|rellogs\|audit\|responses\|cache`); R13 retired the read-only classic scripts; `request_logs.php` (Clear log) and `relationship_logs.php` (clean-up) stay, linked from their page headers | ported, read-only (P33a) | P33 |
| API Keys | `/ui/configuration?tab=keys` (shared store and SYNTH-only keys, write-only) | parity | P36 |
| Home | `?section=home` (P40): playthrough hero with Browse saves and Event Log, service status row, alerts, Test LLM (button only), Recent Dialogue, Active Quests, At a Glance. Fallout stats, the audience control and the word cloud stay on the classic `ui/home.php`, linked from Home | partial | P40 |
| Player | `/configuration?tab=player` (P40): background and diary switches (saved through `PATCH /api/v1/player/background`), player diary, Active Quests, Notes, terminals & magazines. R13c: player voice with Preview, AI Generate of the speech style, and Stats & Inventory (stats, survival, equipment, skills, inventory); the classic page is retired | ported | P40, R13c |
| Event Log and Adventure journal | `?section=roleplay&tab=eventlog\|adventure` (P37): type and text filters, scene-matched headshots, delete one line independently of checked rows, delete chosen lines or the newest 5 to 100, Undo and Recently deleted (30 days, `core_event_removal`), Delete all events (typed words, R13b), saved hidden types (R13b); the Adventure journal has one chapter per game day and a calendar of Fallout dates. No preview of dependent memories (nothing is cascaded), no playthrough scope (SYNTH's event log has none), CSV export at `/api/v1/roleplay/adventure.csv` (R13c) | partial | P37 |
| AI Responses | `?section=roleplay&tab=responselog` (P37b): recorded replies with search and rated filter, Review (reply and prompt), 1 to 5 star ratings with a note, a summary by service, and Explain through the Summaries connector on click. Replay and side-by-side connector compare live on Request Logs instead (Compare on dialogue rows, A80-6): SYNTH's `core_log` keeps no request to resend and no `core_log` row maps one-to-one to a request-log row; CSV export at `/api/v1/roleplay/responses.csv` (R13c); Delete all replies with the typed words (R13d) | partial | P37 |
| Memories | `?section=roleplay&tab=memory` (P37b): status and text filters, Edit, Forget and Restore (one or the selection), Undo and Change history, Sync now and Rebuild digest (legacy store), Delete all memory summaries (typed words, R13b). Native summaries and the native digest plan stay API-only (`edit/memory-edits`) | partial | P10, P37 |
| Diaries | `?section=roleplay&tab=diaries` (P37c): one book per NPC, entry by entry, Fallout dates, print. Edit, Delete, Delete all and CSV export of entries (R13d); the Diary Archive tab with its filters (R13d); the diary consent on the NPC editor; no in-page diary request | partial | P10, P37 |
| PipVision Gallery and Descriptions | `?section=roleplay&tab=pipvision` (P37c): captures with lock, use-in-prompts and text filters, description and flag edits, delete. P26 adds the Descriptions view (`view=looks`) with authored text, lock, forget and delete and the capture actions Use as portrait, Describe appearance (one vision call per click) and Lock as place description; the Image Gallery page (`?section=control&tab=gallery`, R13d) has upload, delete and three Reimagine tools | partial | P26, P37 |
| NPC list and editor | `/ui/configuration?tab=npc` (P39, R13c, R13d): list, editor, overrides, import and export, bulk actions, picture, history restore, From template, AI Generate, evolution report, diary consent. No context selections | partial | P39 |
| Narrators | Narration page (`/ui/configuration?tab=narrator`): settings and the private narrator library (retire, no pairing) | partial | P24 |
| Oghma Infinium | `/ui/configuration?tab=worldknowledge` (P38): Source column (Stock, Custom, Removed), Edit copy of a stock article, recoverable remove and recover. CSV, export and catalog sync stay on the legacy page; dynamic (quest-driven) rules need P25's backend | partial | P38, P25 |
| Action Catalog | `/ui/configuration?tab=actioncatalog`: the registry's actions with Action Editor overrides, custom actions, an NPC check (state per scope, game-time cooldowns, newest receipts). Read-only: no policy or cooldown editing (owner decision: the Action Editor changes text and activation only), no per-turn offer capture | partial | P42 (D3) |
| Settings (five categories) | `/ui/configuration?tab=settings` (P35): Dialogue, Models, Memory, Context and World rules, switched in place, with Save All and an unsaved-changes guard. Presets, Test Global Connectors and the filter value pickers (R13b; `ui/global_settings.php` retired) | ported | P35, R13b |
| LLM, TTS, STT, ITT connectors | `/ui/configuration?tab=llm\|ttscfg\|sttcfg\|pipvision`: readiness, service presets, CSV import and export, key picker, Clone, Test (the classic test tool in a dialog) and an OpenRouter/Groq model list (R13b; the classic pages are retired). The classic LLM page's PC/WSL IP fill buttons are not ported | ported | P36, R13b |
| TTS Studio and pronunciations | `/ui/tts-studio?tab=` (`tts-studio.twig`, `assets/tts-studio.js`): Voice Library, Play sample, Audition, NPC preview, provider connectors, Fallback Voices (per connector), sample upload, provider voice cloning (send, re-send, delete, forget, speaker list, batch) and `/ui/tts-studio/pronunciations`; `ui/xtts_clone.php` only redirects. No Higgs TTS 3 driver | partial | P43, P43b |
| Server Logs | `?section=control&tab=srvlogs` (P34): every text log under `log/` merged into one redacted timeline, level, search, time and request-ID filters, Load older, live updates, pins and Diagnose; SYNTH writes text logs, not chevo's JSON journal, so there is no per-component journal view or export bundle. `ui/server_logs.php` was retired in R13 (its URL redirects) | ported (P34) | P34 |
| Request Logs | `?section=control&tab=requests` (P33a): the language-model, speech, transcription and vision logs (WP25), with purpose, status, text and request filters and a record dialog; Compare on dialogue rows sends the recorded request to another connector on click and shows the answers side by side (A80-6); no model-written explanation (a provider call, not read-only) | partial | P33 |
| Playthrough management and timelines | `?section=control&tab=playthrough`: saved profiles, inactive runtime counts, and delete of an inactive playthrough's AI data after a typed confirmation and a verified `pre-delete` backup (A81-5, `PlaythroughDeleteDao`). Copies, restore, Recovery, Other Timelines and save points are on the same page | partial | P44 |
| Database | Distro Dashboard iframe | partial | P44 |
| AI Quest Manager | `?section=roleplay&tab=questgen` supports revisions, activation, step progress and confirmed Stop all for the loaded playthrough. No asset placement or cleanup. | partial | P23, P77 |
| Background Life | `?section=roleplay&tab=bgl` (roster, inner life, letters, days) and `?section=roleplay&tab=bglmap` (P32: map switch, catalog places, NPC, trip and player markers, NPC side panel); no terrain tiles or local map captures | partial | P28–P32 |
| Locations | `/ui/configuration?tab=locations` (P41): search, map, region, type and per-playthrough discovered/cleared filters, sync state and a record dialog (markers, parent, places inside), and Edit for a game location's overrides (A86-3: shown name, description, Hidden, Use game values; NPC prompts use the shown name, never name a hidden location and add `location_about`); Custom (Shared) and Custom (This Save) (`&source=shared`, `&source=playthrough`, A85-1): name the spot the player stands on (asked of the running flat game), rename, radius, description, share with all saves and delete, for one playthrough or all, and NPC prompts name the place the player is at or near. No type override or per-playthrough override; Background Life still uses the game's names | partial | P41, A85-1, A86-3 |
| Dynamic Oghma view | — | missing | P25 |
| Animations | `/ui/configuration?tab=animations`: the reviewed Fallout4.esm gestures with a switch each (`core_gesture_variant_choice`), and CSV import, export and removal of one mod's idles (`GesturePack`, `core_gesture_clip`), each checked by the running flat game. No Skyrim animation patch download | partial | P49 |

SYNTH-only pages stay through the port: Quickstart, Local LLM Quickstart, SYNTH Setup, System Health, NPC report, raw
data viewer, PipVision gallery, diary book and diary log, and the Active Quests tab.

## How the counts are measured

Run from a SynthServer checkout. `REF` is the commit being counted; `git grep` reads the commit's tree, so no checkout
or working-tree state is involved. Each pipeline counts token occurrences.

```bash
REF=1a7878a  # the 2026-12-08 baseline
x=(-- '*.php' ':!vendor/' ':!unittests/' ':!tests/')
git ls-tree -r --name-only "$REF" | grep '\.php$' | grep -Ev '^(vendor|unittests|tests)/' | wc -l   # files
git grep -o -F '$db->' "$REF" "${x[@]}" | wc -l                                  # $db-> uses
git grep -o -E '\bpg_[a-z_]+\(' "$REF" "${x[@]}" | wc -l                         # pg_* tokens
git grep -o -E '(\bglobal \$|\$GLOBALS\[)' "$REF" "${x[@]}" | wc -l              # global uses
git grep -o -E '\brequire_once\b' "$REF" "${x[@]}" | wc -l                       # require_once
git ls-tree --name-only "$REF" core/entities/base/ | grep -c '\.php$'           # and system/, core/dbmanager/dao/
git grep -h -o -E '\$db->[A-Za-z_]+' "$REF" "${x[@]}" | sort | uniq -c          # $db-> by method
```

For the [Raw SQL](#raw-sql) split, list the statement methods (`execQuery`, `fetchOne`, `fetchAll`, `insert`, `query`,
`delete`, `update`, `fetchArray`, `executeQuery`, `executeStatement`, `fetchAssociative`, `getCatalogueSqlConnection`,
`insertReceiptHistory`, `insertNativeHistoryOnce`, `GetLastError`) with `git grep -n` and classify each call site by its
SQL text. The `pg_*` token count includes PostgreSQL function names written inside SQL strings; subtract them to get PHP
extension calls. A count is a text occurrence, not a behaviour: one statement can span several tokens, and a converted
caller can still hold a lock wrapper.

For chevo (`ceb8d16d`), use `git ls-tree -r --name-only <ref> core/entities/base` (and the same for `system`, `core/dbmanager/dao` and `api/v1`). Read chevo only through git; don't copy code from it.

Update the matching row in the same PR that changes an area. Keep this file to status; design belongs in the manager's `README.md` or `PLAN.md`.
