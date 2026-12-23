# Workers

Background jobs that need no player interaction (memory, relationships, profile completion, TTS
queues). One folder per worker: `workers/<Name>/`, namespace `Synth\Workers\<Name>\*`.

## Rules every worker follows

1. **One run, bounded work.** A run handles a limited number of units or seconds, then exits. It never
   loops or sleeps; repeating is the supervisor's job (`bin/`).
2. **Progress comes from the data.** No private cursor: compare the sources with what already exists
   and do only what is missing, so a repeated or interrupted run is harmless.
3. **Results are written once**, in one short statement or transaction, under a condition that rejects
   duplicates. Discard an answer that a save load or switch made stale.
4. **No work, no cost.** Nothing pending means no LLM or TTS call.
5. **Failures wait.** Retry later with a growing delay instead of looping.
6. **Layering.** Workers call managers and `core/entities/system` classes, and drivers through
   managers. They never call `api/`, never contain SQL, and hold no transaction across an LLM, TTS or
   HTTP call.

## Framework

| Piece | Role |
| --- | --- |
| `WorkerInterface` | `name()`, `description()`, `pendingUnits()`, `run(WorkerLimits): WorkerReport`. |
| `WorkerLimits` | Unit and second budget of one run. A started unit always finishes. |
| `WorkerReport` | Outcome of a run: `done` (exit 0), `more_pending` (3), `idle` (4), `failed` (1), as one JSON line. |
| `WorkerRegistry` | Name to class map. A new worker is added to its `WORKERS` constant and nowhere else. |
| `Supervisor/WorkerScheduler` | Pure scheduling: repeat pending work soon, back off when idle, wake later workers after progress. |
| `Supervisor/WorkerSupervisor` | Launches `bin/worker.php <name>` per due worker as a child process; heartbeat `log/worker-supervisor.json`, lock `log/worker-supervisor.lock`. |

The framework is **storage-agnostic**: no class here opens a database connection or names a table. A
worker decides where its progress lives (job leases today; whatever the schema redesign chooses
later), so the contracts survive that change unchanged.

## Registered workers

| Name | Class | Wraps (legacy, unchanged) |
| --- | --- | --- |
| `wait-diary` | `WaitDiary/WaitDiaryWorker` | native: `synth_diary_dispatch_jobs()` (queued manual, sleep and wait diaries; formerly the end of the `dynamicprofile` task) |
| `memory-context` | `MemoryContext/MemoryContextWorker` | native: `synth_memory_dispatch()` (summaries published without an embedding) |
| `memory-sources` | `MemorySources/MemorySourcesWorker` | native: copies published diaries and Background Life diary entries into `core_memory` as `source_type='diary'`, no LLM call |
| `memory-embedding` | `MemoryEmbedding/MemoryEmbeddingWorker` | native: MiniMe vectors for summaries and diaries published without one |
| `middleterm` | `Memory/MiddleTermWorker` | native: `synth_middleterm_dispatch()`, then `workers/Legacy/task_dispatch.php middleterm-legacy` once |
| `relationship` | `Relationships/RelationshipWorker` | `workers/Relationships/relationship_dispatch.php` (thin hook over `Relationships/RelationshipRunner`) |
| `dynamicprofile` | `Profiles/DynamicProfileWorker` | manager task `dynamicprofile`, via `workers/Legacy/task_dispatch.php` |
| `biography-autofill` | `BiographyAutofill/BiographyAutofillWorker` | native: a first biography for blank, unlocked NPCs that answered `BIOGRAPHY_AUTOFILL_MIN_LINES` lines (`CharacterManager/BiographyGenerator`, one LLM call per NPC); off unless `BIOGRAPHY_AUTOFILL_ENABLED` |
| `bgl-track` | `BglTrack/BglTrackWorker` | native: Background Life automatic enrolment and `actors.positions` reads of roster NPCs, then the encounters they show (`managers/BglManager`, `BGL_ENCOUNTERS`), no LLM; off unless `BGL_ENABLED` |
| `bgl-life` | `BglLife/BglLifeWorker` | native: Background Life inner life, a thought, diary entry or companion letter per roster NPC and game-time slot (`managers/BglManager/BglInnerLife`, one LLM call per NPC), conversations between NPCs that met (`BglConversation`, `BGL_CONVERSATIONS`), and the one action of a driven NPC's run (`BglDrive`, `BglEconomy`: work, trade, trip, visit; `BGL_DRIVE`, `BGL_ECONOMY`, no extra call; with `BGL_AUTO_DRIVE`, `BglTravel` moves the NPC in the game after a trip); off unless `BGL_LIFE_ENABLED`, capped by `BGL_LIFE_NPCS_PER_RUN` and `BGL_LIFE_CALLS_PER_HOUR` |
| `bgl-letters` | `BglLetters/BglLettersWorker` | native: Background Life courier, hands roster NPCs' letters to the player with `bgl.letter.deliver` and stores the `delivered`/`read` receipts (`managers/BglManager/BglLetters`), no LLM; off unless `BGL_ENABLED` and `BGL_LIFE_LETTERS`, at most 5 calls a run; collects `BGL_COURIER_FEE` for the player's letters with `bgl.letter.collect` |
| `rumor-scan` | `RumorScan/RumorScanWorker` | native: the daily rumor scan, reads each finished game day once and writes its rumors as World Knowledge `rumor` facts (`managers/WorldKnowledgeManager/README.md`); one LLM call per day with talk, none for a quiet day; off unless `WORLDKNOWLEDGE_RUMOR_SCANNER` |
| `rumor-judge` | `RumorJudge/RumorJudgeWorker` | native: the optional rumor judge, asks the Two-Step connector (`CORE_CONNECTOR_TWO_STEP`) whether up to 8 undecided World Knowledge rumors would spread (`spread` or `none`) and writes the verdicts unless the load changed; one LLM call per 8 rumors; off unless `WORLDKNOWLEDGE_RUMOR_JUDGE`. Also retires rumors with no model call: deletes up to 200 facts per unit that expired more than `WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS` game days ago (0, the default, never) |
| `item-descriptions` | `ItemDescriptions/ItemDescriptionsWorker` | native: an automatic description for an item the game reported without one (`managers/LibraryManager/AutoItemDescriptions`, one LLM call per item on the Small Tasks Model), stored with origin `auto` only into a gap; off unless `ITEM_AUTO_DESCRIPTIONS_ENABLED`, capped by `ITEM_AUTO_DESCRIPTIONS_PER_HOUR` |
| `character-generate` | `CharacterGenerate/CharacterGenerateWorker` | native: the in-game Create Character menu's AI drafts (`managers/CharacterManager/CharacterCreator`, one LLM call per draft on the profile connector), first in the general lane and woken by `WorkerWake`; a draft waits behind a run already in progress, and a busy model puts it back |
| `automations` | `Automations/AutomationsWorker` | native: checks the armed triggers and moves the running scripts of the loaded save (`managers/AutomationManager`), no LLM; one pass a second while a game answers and something is armed or running, otherwise it ends at once |
| `automation-models` | `Automations/AutomationModelsWorker` | native: answers what a script asks a model (`decide`, `ask`, improvised lines; `managers/AutomationManager/ScriptModels`, one LLM call per question), woken by `WorkerWake` |
| `timeline-prune` | `TimelinePrune/TimelinePruneWorker` | native: deletes the oldest unanswered timelines past `SAVED_TIMELINES_KEPT` per playthrough through the save rollback's deletion, no LLM; every 10 minutes, off at 0 (the default) |
| `player2health` | `Player2/Player2HealthWorker` | manager task `player2health`, via `workers/Legacy/task_dispatch.php` |
| `extension-events` | `ExtensionEvents/ExtensionEventsWorker` | native: drains `ExtensionManager`'s `FileEventQueue` (no database) |
| `tts` | `Speech/SpeechWorker` | `workers/Speech/tts_dispatch.php --loop --max-seconds=N` (one dispatch window per run) |
| `profile` | `Profiles/ProfileAutofillWorker` | `workers/Profiles/profile_autofill_worker.php`, on demand only |
| `memory` | `Memory/MemoryWorker` | the former name of `memory-context`, in no lane |

**Native workers** extend `RuntimeWorker`: the run boots the runtime once in the `bin/worker.php` process (already a
fresh process per supervisor run) and calls the wrapped Native function once per unit. The function keeps its own
`core_worker_job` lease, fencing token and save-visibility checks; a unit it discards as stale
(`SYNTHProtocolCancelled`) is counted as skipped, and a failed unit is reported by its exception class only.
`pendingUnits()` counts from the data where a read can (`memory-sources`, `memory-embedding`, `wait-diary`) and
returns 1 where discovery itself reserves work (`memory-context`, `middleterm`), or 0 when the feature is off.

The remaining workers extend `Legacy/LegacyDispatchWorker` (the task workers through `Legacy/LegacyTaskWorker`), a
thin adapter: each pass launches the dispatch script in a fresh CLI process (it opens its own connection), counts a
pass as one unit when the script prints its completion line, and treats a non-zero exit as a failed unit without
relaying any output. The legacy dispatch scripts still reserve and lease their own jobs, so running them through the
supervisor and through `workers/Legacy/manager.php` at once is safe but redundant. `pendingUnits()` returns 1, because a
dispatch script cannot count without reserving work; `--check` therefore only says "a pass is worth trying". A
native worker class replaces its adapter when the logic moves out of the script.

`workers/Speech/tts_worker.php <job-id>` (one speech job), `workers/Memory/memory_worker.php` and `workers/Relationships/relationship_worker.php` (the latter is a hook into `Relationships/RelationshipRunner`)
are the per-job runners that the dispatchers launch; they are the work itself. `Speech/npc_tts_worker.php`,
`Speech/player_tts_worker.php` and `Profiles/profile_autofill_worker.php` are the per-job runners the request path
launches (deferred NPC speech, player menu speech, profile autofill).

### Wake signals

`Supervisor/WorkerWake` lets a web request ask for a worker to run now: it touches an empty file named after the
worker under `log/worker-wake/` (names match `[a-z][a-z0-9-]*`, so no path is built from caller text). Between
runs the supervisor consumes the signals of its lane's workers and makes them due at once
(`WorkerScheduler::wake()`, which also restarts the idle back-off). A lost or extra signal only changes when a
worker runs, never what it does.

## Lanes and cadence

The supervisor runs one **lane** per process (`WorkerRegistry::LANES`), so slow work in one lane never delays another:

| Lane | Workers | Cadence (`WorkerRegistry::FIXED_SECONDS`) |
| --- | --- | --- |
| `general` | `wait-diary`, `memory-context`, `memory-sources`, `memory-embedding`, `middleterm`, `relationship`, `dynamicprofile`, `biography-autofill`, `bgl-track`, `bgl-life`, `bgl-letters`, `player2health`, `extension-events`, `rumor-scan`, `rumor-judge` | 5 seconds after each run, what the manager's tick was; `memory-sources`, `memory-embedding`, `biography-autofill`, `bgl-track`, `bgl-life`, `rumor-scan` and `rumor-judge` have no fixed cadence (idle back-off, woken by earlier workers' progress or a wake signal) |
| `automations` | `automations` | 5 seconds after each run (one run lasts up to 60 seconds while there is work) |
| `automationmodels` | `automation-models` | idle back-off, woken by a script's question |
| `speech` | `tts` | 1 second after each run (10-second dispatch window, the dispatcher polls every 0.5 s inside it) |

`profile` is in no lane: `synthSpawnProfileAutofillWorker` starts `php bin/worker.php profile --job=<file>` detached for each
request, as it started the script before. A worker without a fixed cadence uses the scheduler's idle back-off.
Each lane has its own lock and heartbeat: `log/worker-supervisor.{lock,json}` (general) and
`log/worker-supervisor-<lane>.{lock,json}` (the others).

## Commands

```text
php bin/worker.php list
php bin/worker.php <name> --check
php bin/worker.php <name> [--max-units=N] [--max-seconds=S] [--loop [--sleep=S]]
php bin/worker-supervisor.php [--workers=a,b] [--idle-seconds=30] [--max-idle-seconds=300] [--max-seconds=120]
```

## Runtime

`bin/synth-services.sh` is the one launcher (the launcher and `workers/Supervisor/Native/background_processor.php` start it and probe
the heartbeat port 12348 that it keeps bound, unchanged). It starts the `speech` and `general` supervisors, each
restarted if it exits. `bin/synth-services.sh run` is that supervisor in the foreground; `start`, `stop`,
`restart` and `status` control it from a shell with the same environment (`SYNTH_BACKGROUND_PORT`,
`SYNTH_BACKGROUND_STATE_DIR`, `TMPDIR`, `SYNTH_NOTIFY_*`).
`examples/services/` has an example start wrapper, cron entry and logrotate file. `SYNTH_LEGACY_MANAGER=1` (or `bin/synth-services.sh run --legacy-manager`) starts the previous runtime instead,
the shell speech loop plus `workers/Legacy/manager.php`; it stays for one release and is also used when
`vendor/autoload.php` is missing. Do not run both at once: the legacy manager's `native_memory` (memory-context,
memory-sources, memory-embedding), `native_diary` (wait-diary) and `native_relationship` tasks are hooks over the
same registry workers.

## Legacy

The process scripts here (`Legacy/manager.php`, `Legacy/task_dispatch.php`, `Legacy/processors/`, and the
`*_worker.php` and `*_dispatch.php` scripts in `Speech/`, `Memory/`, `Relationships/` and `Profiles/`) moved from
`service/` and `processor/` in R09 and are frozen for new features. A new worker is a class here, started from
`bin/`; the legacy supervisor gets at most a thin hook that launches it.
See [docs/SERVER-FILE-LAYOUT.md](../docs/SERVER-FILE-LAYOUT.md).
