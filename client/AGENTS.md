# SYNTH engineering instructions

## Scope

`client/` of the one SYNTH repository owns the Fallout 4 client: the F4SE plugin, client
configuration, optional interface assets, packaging scripts and unit tests. `../server/` owns PHP,
Apache, PostgreSQL, prompts, connectors, memory, TTS/STT services and the management UI (see
`../server/AGENTS.md`). The root `../protocol/` is the shared wire contract. A change that needs
both halves lands in one PR.

## Hard boundaries

- Add original gameplay records, packages and scripts when needed for the requested feature.
  Keep their source/build reproducible, audit masters and record ownership, and preserve saves
  and unrelated mods. Gameplay records do not require a separate authorization phase.
- Do not copy runtime offsets from a different Fallout build or from flat Fallout into VR. Declare
  supported runtimes and fail closed on every other build.
- Keep all `RE::*`, `REL::*`, F4SE/F4SEVR, hook, address, HMD/controller/node, and game-object
  access behind the selected `IFalloutRuntime` adapter and execute it on the game thread. Workers
  receive immutable copied snapshots only.
- Every asynchronous request, response, speech item, and action carries a runtime generation.
  Loading a save, starting a new game, returning to the main menu, or shutting down invalidates
  stale work.
- Never block the game thread on HTTP, audio decoding, filesystem scans, or model work.
- The protocol is versioned JSON. Reject unknown schemas, oversized payloads, stale generations,
  unknown actions, malformed form IDs, and server responses for a different request.
- Secrets never enter this repository, logs, diagnostics, fixtures, or command-line arguments.
- Do not push, publish, create releases, deploy to a game install, or make external production
  calls unless the assignment explicitly authorizes it.

## Build direction

- Native targets: Windows x64 C++23 flat `SYNTH.dll` with pinned `libxse/CommonLibF4`, and VR
  `SYNTHVR.dll` with pinned `ArthurHub/CommonLibF4VR`, F4SEVR, and VR Address Library.
- Follow the CHIM_4 layout in `docs/design/ARCHITECTURE.md` (owner's order, 2026-12-08): `src/PCH.h`,
  a shared `plugin.cpp` of `install()` calls, `core/`, `protocol/`, `net/`, `audio/`, `ui/`,
  `fallout/{,flat,vr}` and `features/<name>/`. Only `fallout/` includes engine headers; features reach
  the engine through `IFalloutRuntime`. Flat and VR code must not leak conditional ABI code into the
  shared folders.
- VR is first-class. Use HMD-effective position/view, semantic controller actions, handedness, and
  a VR-safe game-thread presentation path. Do not assume Windows virtual keys, flat camera/player
  transforms, flat UI hooks, or FRIK availability.
- FRIK, Fallout4 VR Tools, Buffout, Idle Hands, OpenComposite, and Wabbajack stacks are optional
  compatibility surfaces, not source to copy or hard dependencies. Review licenses before copying
  API headers or linking a framework.
- Keep dependency pins reproducible. Do not track generated Visual Studio or build output.
- Native unit and protocol tests must run without Fallout. Windows CI must compile both DLLs
  separately; each lane is packaged and audited locally. Only the corresponding Windows flat/VR game can satisfy its in-game evidence.
- Preserve the Dialectic invariants: bounded workers, game-thread dispatcher, cancellation,
  generation invalidation, strict response envelopes, exact action ownership, and observable
  queue health.

## Workflow

- Start from `docs/design/HANDOFF.md`. It records the current baseline, runtimes, deferred work and the
  retired ledgers. Track open in-game items in `docs/design/ALPHA-ACCEPTANCE.md`. Find component notes
  and source entry points in `docs/design/README.md`; code and comment conventions are in
  `CONTRIBUTING.md`.
- Start all work from `origin/unstable` and target every draft topic PR at `unstable`.
  Promotions are only same-repository `unstable` -> `dev` and `dev` -> `synth`; `alpha` is a
  legacy lane and never a PR source or target. Follow `BRANCHES.md` and `CONTRIBUTING.md`.
- Do not rebuild a chronological progress ledger. Update the relevant feature doc, the handoff
  and the acceptance checklist. Keep workstation paths, deployment receipts and private backup
  locations out of tracked files.
- The project license is GNU GPL v3.0 (root `LICENSE`). Preserve `LICENSES/DIALECTIC-MIT.txt`
  and every third-party notice. See `docs/design/PUBLICATION-CHECKLIST.md`.
- Hosted CI builds and tests source only. Release packaging and its audit are mandatory local
  steps; do not add hosted packaging that needs game script imports.

## Validation

For every change, run the narrowest relevant tests plus formatting/static checks. Before a
checkpoint, require the full native unit suite, protocol fixtures, release-tree audit, x64 build,
package manifest verification for both artifacts, and a diff/scope review. Report flat and VR
game-dependent requirements independently until each actual Windows matrix passes.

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
