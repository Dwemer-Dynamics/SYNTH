# SYNTH server engineering rules

These instructions apply to `server/` of the one SYNTH repository. The client is `../client/`
(see `../client/AGENTS.md`) and the shared wire contract is the root `../protocol/`. A change that
needs both halves lands in one PR.

## Scope and lineage

- Implement the Fallout 4 SYNTH server plan in `server/` only.
- The inherited runtime lineage is HerikaServer via DialecticServer, recorded in
  `docs/provenance/DIALECTICSERVER-BASELINE.md` (earlier research: `docs/MIGRATION-SOURCE-AUDIT.md`).
- Preserve MIT attribution (`MIT-LICENSE`) for reused HerikaServer/DialecticServer code. Do not copy
  proprietary game assets, saves, credentials, database contents, or unreviewed third-party code.
- Use Fallout 4 product semantics deliberately (SYNTH, Commonwealth, Sole Survivor). Do not leave
  permanent aliases to source-product or source-game names.

## Runtime and data safety

- Bind the development service to loopback by default. Never expose Apache or PostgreSQL publicly
  as a convenience.
- Configuration samples are tracked; real credentials and provider keys are ignored. Redact
  secrets from logs, errors, exports, diagnostics, and the UI.
- Validate request schemas, IDs, sizes, encodings, enum allowlists, URLs, and media references at
  the trust boundary. Treat all client and model text as untrusted data.
- Use prepared queries and versioned, transactional migrations. The database is PostgreSQL; do not
  silently fall back to a different persistence model.
- Keep writable runtime state outside the Git checkout and grant Apache/workers only the paths they
  need. Backups and restore operations require explicit targets and verification.
- Model-generated actions are structured data and must pass the client/server action allowlists.
  Never add arbitrary shell, PHP evaluation, SQL, filesystem, console-command, or script proxies.
- Treat `runtime_variant=flat|vr` and the client's capability manifest as authoritative session
  inputs. Never assume VR can execute a flat-only action or presentation path.
- Store runtime lane and exact client/runtime versions with playthrough/evidence records. Do not
  split shared Fallout 4 memory unnecessarily, but never merge incompatible save/profile identity.

## Protocol and quality

- `docs/PROTOCOL.md` is the human-readable contract. Implement schemas and golden fixtures in a
  versioned `protocol/` tree at the repository root, shared with the client (`../protocol/`).
- Breaking contract changes require a new protocol version and coordinated support on both sides.
- Add a focused PHPUnit test only where a migrated feature or trust boundary has no other reliable check,
  following the testing budget below.
- CI must lint PHP, validate schemas, bootstrap/migrate PostgreSQL with pgvector, run tests, execute
  a fake-client E2E, and audit the release tree for secrets, runtime files, and legacy game names.
- Do not claim game integration from an HTTP test. Record Windows/WSL, flat in-game, and VR
  in-headset evidence independently using the exact artifacts and versions in the matrices.

## Workflow

- For structure work, start from [PLAN.md](PLAN.md): the R-series order for the CHIM 4 layout
  rework. For feature work, start from `docs/HANDOFF.md` (baseline, topology, deferred work,
  retired ledgers). Track open checks and publication gates in `docs/ALPHA-ACCEPTANCE.md`. Find
  component notes and source entry points in `docs/README.md`; code and comment conventions are in
  `CONTRIBUTING.md`.
- Start all topic work from `origin/unstable` and target every draft topic PR at `unstable`.
  Promotions are only same-repository `unstable` to `dev` and `dev` to `synth`; `alpha` is a
  legacy branch and never a PR base or promotion source. Follow `CONTRIBUTING.md`.
- Do not rebuild a chronological progress ledger. Update the relevant feature doc, the handoff
  and the acceptance checklist. Keep workstation paths, deployment receipts and private backup
  locations out of tracked files.
- Run PHPUnit only against a disposable PostgreSQL database. New code is licensed under the
  GNU GPL v3.0 (root `LICENSE`). Keep `MIT-LICENSE` and every third-party notice.
- CI audits the tracked source tree and runs tests. It builds no release package.

## Layering and placement

The layout follows chevo (the CHIM 4 server) directory for directory, by the owner's order of
2026-12-08. The full map, the kept SYNTH specifics and the legacy paths are in
[docs/SERVER-FILE-LAYOUT.md](docs/SERVER-FILE-LAYOUT.md); the R-series package order is in
[PLAN.md](PLAN.md); status per area is [docs/CHEVO-PARITY.md](docs/CHEVO-PARITY.md); style is
[docs/CODING-STANDARDS.md](docs/CODING-STANDARDS.md).

- Calls go downward only: `api/` `bin/` `ui/` -> `managers/` and `workers/` -> `drivers/` and
  `core/entities/system` -> `core/dbmanager`.
- Only `core/dbmanager` touches PostgreSQL. New code uses `core/entities/system` classes, never the
  DAOs in `core/dbmanager/dao` or the `Abstract*` classes in `core/entities/base`. Add the missing
  method to the system class instead of reaching past it.
- **Legacy paths are frozen for new features: thin call-through hooks only.** That covers the
  global-function files in `lib/`, `conf/`, every `Native/` and `Legacy/` folder, and the logic
  in `main.php`, `api/v2/pipeline.php` and the other root game files. Bug fixes and a few-line hook
  that calls new code are allowed; new logic, classes, SQL, providers and workers are not.
- Do not move or rename existing files in an ordinary PR. The R-series packages in [PLAN.md](PLAN.md)
  are the dedicated PRs that move them. Once a merged R package has replaced a legacy file, that file
  is deleted (owner's blanket approval, 2026-12-08).
- The root game URLs (`main.php`, `itt.php`, `vsx.php`, `media.php`, `diary_status.php`,
  `tts_status.php`, `processor/npc_tts_play.php`) stay as permanent shims of 20 lines or fewer, and
  every web-reachable path stays on the `.htaccess` allowlist.
- New PHP uses `declare(strict_types=1)`, the `Synth\` namespaces and PSR-4 paths (see the layout doc).

| New code | Goes in | Namespace |
| --- | --- | --- |
| Feature logic, policy, lifecycle | `managers/<Name>/` plus its `README.md` (no loose `managers/*.php` files) | `Synth\Managers\<Name>\*` |
| Fallout 4 game specifics | `managers/Fallout4/` | `Synth\Managers\Fallout4\*` |
| Shared helper class with no domain | `lib/` (classes only) | `Synth\Lib\*` |
| Reference content the server ships | `resources/` | none |
| Service file example (cron, logrotate, sudoers) | `examples/services/` | none |
| HTTP endpoint | `api/v<N>/<area>/`, calling a manager | `Synth\Api\*` |
| Table, column, migration | `core/dbmanager/migrations/` (Doctrine; 1.0.0 baseline `Version00000000000001`, add new migrations after it) | `Synth\Migrations\*` |
| Entity or query | `core/entities/system` (system class), mapping in `core/entities/base`, DAO in `core/dbmanager/dao` | `Synth\Core\Entities\*`, `Synth\Core\DbManager\*` |
| Interface or value type shared across layers | `core/contracts/` | `Synth\Core\Contracts\*` |
| LLM, TTS, STT or ITT provider | `drivers/<kind>/Drivers/` behind the kind's Interface and Wrapper | `Synth\Drivers\<Kind>\*` |
| Background job | `workers/<Name>/`, started from `bin/` | `Synth\Workers\<Name>\*` |
| CLI or long-running process | `bin/` (thin script) | none |
| Configuration sample | `config/` | none |
| Extension | `extensions/<id>/` (see `managers/ExtensionManager/README.md`) | `Synth\Extensions\<Id>\*` |
| New automated test | `tests/<Area>/` (shared helpers in `tests/Fixtures/`) | `Synth\Tests\*` |

## Navbar art: no people, real references

The web UI navbar background never shows people or humanoid figures, and its art is based on real reference
pictures of Fallout 4, not made up. See "Navbar art" in `docs/UI-PAGE-SHELL.md`.

## Working method

- Keep changes small enough to review and make migrations reversible where feasible.
- Update the implementation and parity matrices as features move from planned to proven.
- Do not deploy, publish, create a release, alter production systems, or import real user data
  without separate authorization.

## Testing budget and shared test resources

These rules keep one change from blocking every other change on the same machine.

- **Targeted checks while working.** Lint the changed files and run only the tests for the
  code you touched, plus the quick smoke checks. Do not run the full test suite for each
  change on a development machine; the full suite runs in CI on the pull request.
- **Time budget.** No test or build command runs longer than 10 minutes. Wrap long runs in
  `timeout` (for example `timeout 10m <command>`), run them in the background, and stop and
  report if they run over. Never wait on an overrun because someone said to let it finish.
- **No full base-versus-branch comparisons.** If a test fails, rerun only the failing tests
  on the base branch to see whether the failure is new.
- **Own test database.** Use a test database only your run uses, created for the run and
  dropped afterwards. Never test against the live database or the live PostgreSQL port.
- **Shared locks have a lease.** When a shared test lock cannot be avoided, take it only for
  the command that needs it, cap that command with `timeout` (at most 15 minutes), and never
  hold it while idle, reviewing or waiting for something else.
- **Clean up before handing off.** Stop every server, worker or watcher you started, drop
  your test databases, release locks, and say so in the report.
- **Keep the suite small.** Add a test only for a real regression or high-risk behaviour that
  cannot be checked another way. Prefer removing duplicate or implementation-detail tests to
  adding more. Mark slow tests and leave them out of the default run.
