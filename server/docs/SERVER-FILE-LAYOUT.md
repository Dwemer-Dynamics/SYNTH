# SYNTH server file layout

The SYNTH server follows the layout of **chevo**, the CHIM 4 server (`abeiro/chevo`, branch `unstable`),
directory for directory. The owner ordered this rework on 2026-12-08, even where it means rewriting a
lot of code. This document describes the **target tree**, the SYNTH-specific parts that stay, and the
legacy paths that remain until an R-series package replaces them. The package order is in
[PLAN.md](../PLAN.md).

Reference baseline: chevo `aedac5d1` (`origin/unstable`, 2026-12-08). When chevo moves, read its tree
with `git ls-tree origin/unstable` after a fetch; a local chevo checkout is often behind.

## Layering

Calls go downward only. A layer may call the layers beneath it, never the layers above it.

```text
api/  bin/  ui/  (root game shims)     entry points: validate, dispatch, render
  └─ managers/<Name>/   workers/<Name>/     orchestration (workers are started from bin/)
       ├─ drivers/<kind>/                   providers: LLM, TTS, STT, ITT
       ├─ lib/                              shared classes with no domain of their own
       └─ core/entities/system              the only data types top-level code touches
            └─ core/dbmanager               the only code that touches PostgreSQL
                 └─ core/entities/base      mapped Abstract* classes
```

1. **Only `core/dbmanager` talks to the database.** Other code uses the system entity classes in
   `core/entities/system`. It never calls the DAOs in `core/dbmanager/dao` or the mapped `Abstract*`
   classes in `core/entities/base`. When a system class lacks a method, add it to the system class.
2. **Entry points orchestrate.** `api/`, `bin/`, `ui/` and the root game shims validate input, call a
   manager and shape the output. They hold no business rules and no SQL.
3. **Managers own a domain.** A manager calls entities, other managers through their public methods,
   drivers and `lib/`. It never calls an `api/` route, a `ui/` page or a `bin/` script.
4. **Drivers know providers, not the game.** A driver turns a provider-neutral request into one
   provider's HTTP call and back. The caller passes in everything it needs.
5. **Workers do bounded work.** One run does a bounded amount of work and exits; the supervisor in
   `bin/` repeats it.
6. **Code is classes.** New and moved code is namespaced classes loaded through Composer's PSR-4
   autoloader. No new global functions, no new `$GLOBALS` use, no `function_exists()` or
   `class_exists()` guards (see [CODING-STANDARDS.md](CODING-STANDARDS.md) and chevo
   `coding-standards.txt`).

## Target tree

| Directory | Holds | Namespace | chevo counterpart |
| --- | --- | --- | --- |
| `api/index.php`, `api/routes.php` | Front controller and route table for `/api/v1`. | `Synth\Api\*` | same |
| `api/v1/<area>/` | Real request handlers, one folder per area, each calling a manager. No `LegacyEntry` bridge. | `Synth\Api\V1\*` | `api/v1/<area>/` |
| `api/v2/` | The SYNTH wire router: classes that decode every v2 event type and hand it to a manager, behind the same entry the root shims call today. | `Synth\Api\V2\*` | none (SYNTH wire; see [Kept SYNTH specifics](#kept-synth-specifics)) |
| `managers/<Name>/` | One domain per PascalCase folder with a `README.md`. **Classes only; no loose `managers/*.php` files.** | `Synth\Managers\<Name>\*` | `managers/<Name>/` |
| `managers/Fallout4/` | Fallout 4 game specifics (stats, catalog helpers, game-only rules). | `Synth\Managers\Fallout4\*` | `managers/Skyrim/` |
| `drivers/<kind>/` | `llm`, `tts`, `stt`, `itt`: `<Kind>DriverInterface`, `<Kind>Wrapper`, request and response classes, and `Drivers/` (one class per provider). **No `Native/` subfolders.** | `Synth\Drivers\<Kind>\*` | `drivers/<kind>/` |
| `workers/<Name>/` | Background workers, one folder each, plus `WorkerInterface`, `WorkerRegistry`, `WorkerLimits` and `WorkerReport`. **No `Legacy/`.** | `Synth\Workers\<Name>\*` | `workers/<Name>/` |
| `core/entities/base`, `core/entities/system` | Mapped `Abstract*` classes and the system classes the rest of the code uses. | `Synth\Core\Entities\{Base,System}\*` | same |
| `core/dbmanager/` | Doctrine mapping, DAOs (`dao/`), migrations, schema checks. | `Synth\Core\DbManager\*`, `Synth\Migrations\*` | same |
| `core/contracts/` | Existing shared interfaces and value types. Not in chevo: add nothing new; the R07 package that owns each type decides where it lands. | `Synth\Core\Contracts\*` | none |
| `lib/` | Shared classes with no domain of their own (logging, request body, local access, key store access). **Classes only.** | `Synth\Lib\*` | `lib/` (`Chevo\Lib\`) |
| `bin/` | Thin CLI scripts: `worker.php`, `worker-supervisor.php`, `notify-server.php`, maintenance scripts and `synth-services.sh`. | none (scripts) | `bin/` (`chevo-services.sh`) |
| `config/` | Configuration template and loader. Never real credentials. | none | `config/config.inc.tmpl.php` |
| `extensions/<id>/` | One folder per server extension with `extension.json`, loaded by `managers/ExtensionManager`. | `Synth\Extensions\<Id>\*` | `extensions/` |
| `resources/` | Curated reference content that managers read and the server ships (descriptions, catalogs). New Fallout 4 reference sets go here. | none (data) | `resources/{factions,item-descriptions,oghma,spell-descriptions}` |
| `examples/services/` | Example service files an installer copies: cron entries, logrotate, sudoers and helper manifests. | none | `examples/services/` |
| `cache/` | Runtime cache root (generated audio, voices). Only placeholders are tracked; the deploy preserves its contents. | none | `cache/{audio,voices}/` |
| `ui/public/`, `ui/templates/`, `ui/assets/`, `ui/nav.php` | The management UI on Slim and Twig only: one SYNTH shell, chevo's routes, four menus (Playthrough, World, Settings, Control Panel) and a `SynthUi` JS library with one `SynthUi.page` module per page. | none (pages) | `ui/{public,templates,assets,nav.php}` |
| `tests/<Area>/` | The one PHPUnit suite, one folder per manager or area, with one `phpunit.xml` and one `composer.json` at the root. | `Synth\Tests\*` | `tests/<Area>/` |
| `tools/` | Developer and deployment helpers, not reachable from the web. | none | `tools/` |
| `docs/`, `PLAN.md` | Design notes and the project plan. | n/a | `PLAN.md` and component `README.md` files |

### Autoloading

`composer.json` maps every `Synth\` prefix to the directories above. A class path below its mapped root
equals its namespace below the prefix (`Synth\Managers\Context\ContextManager` is
`managers/Context/ContextManager.php`). The target map, mirroring chevo's `Chevo\` map:

| Prefix | Directory |
| --- | --- |
| `Synth\Api\`, `Synth\Api\V1\`, `Synth\Api\V2\` | `api/`, `api/v1/`, `api/v2/` |
| `Synth\Core\Contracts\` | `core/contracts/` |
| `Synth\Core\Entities\` (`Base\`, `System\`) | `core/entities/` (`base/`, `system/`) |
| `Synth\Core\DbManager\` (`Dao\`) | `core/dbmanager/` (`dao/`) |
| `Synth\Migrations\` | `core/dbmanager/migrations/` |
| `Synth\Lib\` | `lib/` |
| `Synth\Managers\` | `managers/` |
| `Synth\Drivers\Llm\`, `Tts\`, `Stt\`, `Itt\` | `drivers/llm/`, `drivers/tts/`, `drivers/stt/`, `drivers/itt/` |
| `Synth\Workers\` | `workers/` |
| `Synth\Tests\` (dev) | `tests/` |

No `class_alias` stubs: a moved class is referenced by its new name everywhere in the same PR.

### Names

Entities take chevo's names; UI labels stay Fallout. Under the schema-from-scratch rule there is no
upgrade migration for the rename.

| SYNTH today | chevo name | UI label |
| --- | --- | --- |
| `Worldknowledge*` | `Oghma*` | World Knowledge |
| `VisualContext` | `VisionDescription` | PipVision |
| `MessageQueueEntry` | `QueuedMessage` | unchanged |
| `WorkerJob` | `WorkerUnit` | unchanged |
| `PlaythroughProfile` | `Playthrough` | unchanged |

Manager folders take the chevo folder name when chevo has the same domain. Where chevo has no
counterpart (SYNTH-only social, diary and radio work), the SYNTH name stays.

## Kept SYNTH specifics

These differ from chevo on purpose and stay through the whole rework:

- **`protocol/`**: the versioned v2 wire contract (schemas, golden fixtures, `manifest.sha256`).
  It lives once at the repository root, beside `server/` and `client/`; a deploy copies it into the
  install's own `protocol/`. The client's `scripts/verify_protocol.py` checks it.
- **Root game URLs as permanent shims.** The F4SE plugin posts to fixed paths, so these stay where
  they are for as long as the plugin uses them: `main.php`, `itt.php`, `vsx.php`, `media.php`,
  `diary_status.php`, `tts_status.php` and `processor/npc_tts_play.php`. Each becomes a shim of
  **20 lines or fewer** that boots, calls one `api/v2` or `api/v1` class and returns.
  `processor/npc_tts_play.php` is the one file kept in `processor/` when that directory is deleted.
  `health.php` stays as the readiness probe.
- **The `.htaccess` allowlist.** Deny by default; every web-reachable path has a rule, and `router.php`
  reads the same rules for the development server. A new reachable path needs a rule and a line in
  [REQUEST-BOUNDARY.md](REQUEST-BOUNDARY.md).
- **The shared `api_keys` store.** Provider keys stay on the shared Dwemer `api_keys` store, not in a
  server-private table.
- **`synth_meta`**: the schema version ledger the migration runner reads.
- **Fallout 4 data**: catalogs, content packs, voices and biographies (`data/`, `managers/Fallout4/`,
  `resources/`).
- **SYNTH branding**: name, theme and wording in the UI and docs. Matching chevo's layout does not
  mean copying Skyrim behaviour or Skyrim names.

## Legacy paths and the package that removes them

These paths are still in the tree. They are **frozen for new features: bug fixes and thin hooks
only.** A thin hook is a few lines that build a class from the target tree and call one method. Each
path is deleted by the R package named here once that package has replaced it; the owner gave
blanket approval (2026-12-08) for deleting a legacy file that a merged R package has replaced.

| Legacy path | Replaced by | Package |
| --- | --- | --- |
| Global-function files in `lib/` and the thin-hook shims there | classes in `managers/` and `lib/` | R02, R03, R07 |
| Loose `managers/*.php` files | `managers/<Name>/` | R02 |
| `connector/`, `tts/`, `stt/`, `itt/` and `ext/relationship_system` shim roots | `drivers/<kind>/`, `managers/Relationships/Legacy` (removed) | R03 |
| `unittests/` (own `composer.json`, `phpunit.xml`, fixtures, loopback harness) | the core suite in `tests/<Area>/`; the rest deleted (removed) | R04 |
| `main_synth_pipeline.php`, `functions/`, `prompts/` and `prompt.includes.php` (removed: `PromptManager\TurnPrompts`; R14 moved the turn dialogue's global-scope runtime to `api/v2/pipeline.php` and `functions/` to `managers/{ActionsManager,MessageHandler}/Native/`) | `api/v2` classes and managers (R05 moved routing, the claim and the state-only families; the turn dialogue remains in `api/v2/pipeline.php`) | R05, R07, R14 |
| Logic in the root game files (`itt.php`, `vsx.php`, `media.php`, `diary_status.php`, `tts_status.php`, `processor/npc_tts_play.php`) and the unreachable `gamedata.php` and `stt.php` | `api/v1/GameEndpoints` classes and managers; the allowed roots are shims, `gamedata.php` and `stt.php` deleted (removed); `main.php` stays on `api/v2` | R06 |
| `api/v1/LegacyEntry.php` | real `api/v1/<area>/` handlers | R06, R12 |
| `Native/` and `Legacy/` folders under `managers/`, `drivers/` and `workers/` | classes in the same folder | R07 |
| The legacy global classes (moved to `core/dbmanager/{Connectors,Characters,Settings}` in R08g), `core/dbmanager/repositories/`, `lib/postgresql.class.php`, raw SQL outside `core/` | DAOs and system entities | R08 |
| `service/` and `processor/*worker*.php` | `workers/<Name>/`, `bin/worker.php`, `bin/synth-services.sh`, `examples/services/`; `service/start.sh` deleted in R14 (run `bin/synth-services.sh run`) | R09, R14 |
| `conf/`, `lib/settings.php`, settings in `$GLOBALS` | `config/` and `managers/ConfigManager` | R10 |
| Legacy `ui/*.php` pages: all ported and deleted with their shell (`ui/tmpl/nav_bridge.php`, `head.html`, `navbar.php`) in R13d; the connector test tools (`ui/tests`, `ui/core/tests`) remain, with `ui/tmpl/tool_head.php` ([UI-PAGE-SHELL.md](UI-PAGE-SHELL.md#classic-pages-after-the-cutover-r13-r13d)) | Slim and Twig pages in `ui/` | R11, R12, R13, R13d |
| `debug/` and the rest of `processor/` (removed) | `workers/Memory/Native/util_memory_subsystem.php`, `managers/{ListenerManager,CharacterManager,TtsStudio}/Native/`; the rollback SQL and the unused `processor/` scripts deleted | R14 |

Do not move or rename these in an ordinary feature PR. An R-series package is the dedicated PR that
moves them.

## Where new code goes

| New code | Goes in |
| --- | --- |
| Feature logic, policy, lifecycle | `managers/<Name>/` plus its `README.md` |
| Fallout 4 game rule or data helper | `managers/Fallout4/` |
| HTTP endpoint | `api/v1/<area>/`, calling a manager |
| New wire event type | an `api/v2` class, plus the shared root `protocol/` |
| Table, column, migration | `core/dbmanager/migrations/` (Doctrine) |
| Entity or query | `core/entities/system`, with its mapping in `core/entities/base` and its DAO in `core/dbmanager/dao` |
| Shared helper class with no domain | `lib/` (`Synth\Lib\`) |
| LLM, TTS, STT or ITT provider | `drivers/<kind>/Drivers/` |
| Background job | `workers/<Name>/`, started from `bin/` |
| CLI script | `bin/` |
| Service file example | `examples/services/` |
| Reference content | `resources/` |
| UI page | a Twig template in `ui/templates/` and a `SynthUi.page` module in `ui/assets/`, routed in `ui/public/` |
| Test | `tests/<Area>/` |

## Reserved and forbidden roots

- `src/`, `public/` and `database/` stay forbidden: their jobs belong to `managers/`, the web root
  itself and `core/dbmanager/`.
- `resources/`, `examples/` and `cache/` are allowed, as in chevo. `tools/audit-release-tree.ps1`
  still lists `resources/` as forbidden; the first package that adds `resources/` updates the audit in
  the same PR.
- Apart from the root `cache/`, do not name a source directory `cache`, `tmp`, `db`, `media`,
  `uploads`, `log` or `logs`: the WSL deploy excludes those names anywhere in the tree.

## Local deployment and persistent state

`tools/deploy-synth-wsl.ps1` copies the source layout directly to
`/var/www/html/synth` in the WSL distribution selected by `-Distro`; there is no nested `public/`
web root. The installed health endpoint is `http://127.0.0.1:8087/synth/health.php`.
`start-dev.ps1` runs the standalone development server on port 8085.

The deploy runs `composer install --no-dev` in a staging area and syncs the untracked `vendor/`
(including the generated autoloader); `vendor/` is never committed. The source rsync excludes and
preserves `conf/conf.php`, `log/`, `logs/`, `soundcache/`, `cache/`, `media/`, `db/`, `uploads/`,
`data/pictures/gallery/`, `data/plugin_packages/` and `data/voices/`. Runtime-created folders are not
evidence of layout drift; do not move or delete persistent state for layout reasons.

## Tests

One small core suite: `tests/<Area>/`, one root `phpunit.xml` and one `composer.json`. Shared helpers,
routers and pinned wire responses are in `tests/Fixtures/`. R04 (2026-12-09, owner decision) kept only:

- Live-database guard: `tests/bootstrap.php` and `tests/Fixtures/test_database_guard.php` refuse local
  port 5432 for the run and every child process.
- Schema and migration: `Core/SchemaMigrationOwnerTest`, `Core/SchemaCheckCoreTablesTest`,
  `Core/EntityMappingTest`.
- Wire contract: `Protocol/WireFixtureReplayTest` (pinned server replay), `Protocol/JsonSchemaCatalogTest`.
- Request safety: `Ui/RequestBoundaryTest`, `Api/ApiV1RoutesTest`.
- Keys and secrets: `Core/SharedApiKeysTest`, `Editor/ConnectorReadinessTest`, `Lib/SynthLoggerTest`,
  `Drivers/LlmRequestLogTest`.
- Fast area tests: `ActionsManager/ActionRegistryTest`, `DecisionManager/ChoiceQuestionTest`,
  `DecisionManager/TypedChoiceTest`, `ContextManager/EventCommentSpeakerTest`, `GameRpc/*`, `ListenerManager/ListenerRouterTest`,
  `Narrator/NarratorObjectRefusalTest`, `ReferenceResolver/PluginManifestTest`,
  `ServerLogs/ServerLogsTest`, `WorldManager/WorldManagerTest`.

Run PHPUnit only against a disposable PostgreSQL database (a test cluster such as 5434, never the
live 5432).
