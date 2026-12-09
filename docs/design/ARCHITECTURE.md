# SYNTH native architecture

SYNTH is the F4SE plugin for Fallout 4 (`SYNTH.dll`) and Fallout 4 VR (`SYNTHVR.dll`). On 2026-12-08
the owner ordered the client to be reworked to the layout of **CHIM_4**, the CHIM 4 Skyrim client
(`abeiro/CHIM_4`, branch `unstable`), even where that means moving or rewriting a lot of code. This
document describes that **target layout**, the coding conventions that come with it, and the SYNTH
parts that stay. It replaces the earlier rule that SYNTH must not copy CHIM_4's folders.

The work runs as the R-series packages R20 to R27, listed in the server's `PLAN.md` and in the
"Structure and UI rework" section of the SYNTH Full Parity Plan. Reference baseline: CHIM_4 `4f35a38`
(`abeiro/unstable`, 2026-12-08). Read CHIM_4's `coding_standards.txt` and `src/` on `abeiro/unstable`
after a fetch; a local CHIM_4 checkout is often behind.

For the installation topology and the full game -> client -> server -> providers -> client -> game
data flow, read [REFERENCE-STACK-DATAFLOW.md](REFERENCE-STACK-DATAFLOW.md).

## Target layout

```text
src/
├── PCH.h               Precompiled header, switched by lane (CommonLibF4 for flat, CommonLibF4VR for VR)
├── plugin.cpp          Shared DLL entry point for both lanes: starts the modules in order with install() calls
├── core/               Code shared by the whole plugin, with no game pointers: Config, Log, AgentRegistry,
│                       BuildInfo, text and id helpers
├── protocol/           The SYNTH v2 codec, and the SYNTH JSON library unchanged
├── net/                Server communication: ApiClient (WinHTTP) and ServerSocket (the NotifyChannel)
├── audio/              Voice playback and capture: AudioManager, WavData, microphone and segmenting
├── ui/                 In-game views on the F4SE Menu Framework: ChatView, MasterMenuView, SettingsView,
│                       ConfigManagerView, HistoryView, ConfirmationView, UtilitiesView, ViewSupport
├── fallout/            Fallout 4 engine integration (CHIM_4's skyrim/): GameTask, the single GameEvents
│   │                   hub, Papyrus, SaveSerialization, reusable readers of game data
│   ├── flat/           Flat-only engine code (CommonLibF4, F4SE)
│   └── vr/             VR-only engine code (CommonLibF4VR, F4SEVR, HMD and controllers)
└── features/<name>/    One folder per mod functionality
```

`features/` uses CHIM_4's folder names wherever CHIM_4 has the same feature: `actions`, `books`,
`connection`, `context`, `dialogue`, `locations`, `narrator`, `npcs`, `orders`, `quests`,
`references`, `relationships`, `rpc`, `saves`, `speech`, `trading`, `vision`, `voices` and the others
CHIM_4 adds. SYNTH-only features keep their own folders: `social`, `diary` and `radio`.

Outside `src/` (R20 moves these): `Data/F4SE/Plugins/SYNTH.ini`, `papyrus/Source`, `plugin/` (the ESP
generators), `examples/` and `docs/design/` (this folder). `provenance/` and `packaging/` stay where they
are.

### Folder rules

These follow CHIM_4's `coding_standards.txt`, "Folder Structure":

1. **`core/` depends on nothing else in `src/`.** It holds plain data only and never touches engine
   objects, so any thread may use it.
2. **`protocol/`, `net/`, `audio/` and `ui/` depend only on `core/`** (and `protocol/` for `net/`). Each
   is one piece of shared infrastructure that features build on.
3. **`fallout/` is the only place that includes CommonLibF4, CommonLibF4VR, F4SE, F4SEVR, HMD or game
   headers.** Reusable readers of game data live here so any feature can use them; they know nothing
   about the server. Flat-only and VR-only code goes in `fallout/flat/` and `fallout/vr/`; code that
   works on both lanes stays in `fallout/`.
4. **`fallout/GameEvents` is the one place that subscribes to game events** and hands them to the
   features, so it is the expected link from `fallout/` to `features/`.
5. **Features never include `RE::` or F4SE headers.** A feature reaches the engine only through
   `IFalloutRuntime` and the `fallout/` readers' engine-free interfaces. This is the one place SYNTH
   is stricter than CHIM_4: it keeps one feature tree for two runtime lanes and lets tests run features
   against a fake runtime.
6. **A feature does not branch on lane.** It reads the runtime capability manifest and degrades or
   refuses where VR lacks a path.
7. **Server calls enter through `features/rpc/RpcDispatcher`.** Each game method gets its own handler
   file in `features/rpc/` that converts JSON to and from the `fallout/` reader it uses.
8. **Third-party SDK headers stay next to the code that uses them.** The Menu Framework header is
   fetched at build time (see [Kept SYNTH specifics](#kept-synth-specifics)), not vendored into `src/ui/`.
9. **No circular dependencies** between folders.

### Composition: `get()` singletons and `install()`

The owner chose CHIM_4-style composition (2026-12-08):

- A genuinely global manager or service is a singleton reached through a static `get()`
  (`synth::SpeakerManager::get()`). Initialization and access are thread-safe where the object is
  shared across threads.
- A module that must hook, register or subscribe while the plugin loads exposes a static `install()`
  (or `start()` for one that owns a thread). `plugin.cpp` calls them in order and does nothing else;
  each module owns its own work.
- On a save load, each feature resets its own state. There is no central session object that owns the
  features: `PluginSession` and its injected feature objects are dissolved into these calls by R25.
- Tests still run features against `IFalloutRuntime` fakes, so singletons must allow a test to reset
  them (a `resetForTest()` or equivalent), never by reaching into engine state.

### Naming and files

From CHIM_4's C++ standards:

- `.h` and `.cpp` pairs. Declarations in the header, implementations in the source file. New code does
  not add header-only implementation files; R22 to R27 split the existing `.hpp` files.
- PascalCase file names that match the main class (`SpeakerManager.h`, `SpeakerManager.cpp`).
- PascalCase classes and types, camelCase methods and variables, UPPER_SNAKE_CASE constants, enum
  values and macros.
- Parameters take the `arg` prefix (`install(const F4SE::LoadInterface* argF4se)`,
  `setReadyHandler(std::function<void()> argHandler)`).
- Four spaces, no tabs; opening braces on the same line for classes, methods and control structures.
- Every source file opens with a comment on its purpose. Every method has at least one comment line
  saying intent; complex methods have at least two. Comments explain why, in plain English.
- The namespace stays `synth::`.
- RAII, smart pointers, const-correctness and clear ownership. Avoid holding locks longer than needed.

## Kept SYNTH specifics

These differ from CHIM_4 on purpose and stay through the rework:

- **Two build systems:** xmake for the flat lane (CommonLibF4 needs xmake 3) and CMake for the VR lane.
- **`IFalloutRuntime`**, so features never include `RE::` directly and two lanes share one feature tree.
- **The `SYNT` co-save** (`0x53594E54`), byte for byte: the same unique ID, record types, record versions
  and record layout. Old saves must load.
- **The v2 wire bytes.** `protocol/` is mirrored byte for byte with Synthserver's `protocol/`, and every
  move is checked by `scripts/verify_protocol.py` (with `--peer` when `protocol/` changes) and the R01
  golden-byte tests of every C++ v2 encoder.
- **The SYNTH JSON library** (today `src/json/json.hpp`), moved unchanged into `src/protocol/`.
- **The DLL names** `SYNTH.dll` and `SYNTHVR.dll`.
- **The F4SE Menu Framework header is fetched at build time** at the revision pinned in
  `cmake/DependencyPins.cmake` and `scripts/build-flat.ps1`, until its licence is answered
  ([provenance](../../provenance/F4SEMENUFRAMEWORK.md)).
- C++23, as today.

## From today's tree to the target

The tree today is header-first and builds each DLL from one translation unit
(`src/flat/plugin_entry.cpp` and `src/vr/plugin_entry.cpp`). Until an R package moves a group, its code
stays where it is and is **frozen for new features: bug fixes and thin hooks only**. Once a merged R
package has replaced a file, the old file is deleted (owner's blanket approval, 2026-12-08).

| Today | Target | Package |
| --- | --- | --- |
| No `PCH.h`; header-only `synth_core` | `src/PCH.h` (both lanes) and `synth_core` as a static library of `src/{core,features,net,protocol}/**.cpp`; done in R21 | R21 |
| `src/flat/plugin_entry.cpp`, `src/vr/plugin_entry.cpp` | a shared `src/plugin.cpp` | R25 |
| `src/core/`, `src/config/`, `src/diagnostics/`, `src/tasks/` | `src/core/` | R22 |
| `src/json/`, `src/protocol_native/` | `src/protocol/` | R22 |
| `src/transport/`, `src/client/winhttp_*.hpp`, `src/client/http.hpp` | `src/net/` (ApiClient, ServerSocket) | R22 |
| `src/runtime/`, `src/adapters/` (`flat_*`, `vr_*`, `commonlib_*`), `src/lifecycle/`, `src/input/` | `src/fallout/`, `src/fallout/flat/`, `src/fallout/vr/` | R23 |
| `src/client/*`, `src/actions/`, `src/context/`, `src/targeting/`, `src/trade/`, `src/voice/`, `src/media_*/`, `src/radio/`, `src/integration/` | `src/features/<name>/`, one feature per PR | R24 |
| `PluginSession` and its injected feature objects | `install()` calls in `plugin.cpp` and per-feature reset on save load | R25 |
| `src/ui/`, `src/presentation/` | `src/ui/*View` on the Menu Framework, with VR fallbacks | R26 |
| `src/audio/` | `src/audio/` | R22 to R24 |
| Remaining snake_case names and empty old folders | CHIM_4 naming; old folders removed | R27 |

Do not move or rename files in an ordinary feature PR. A new feature written before R24 lands goes
straight into `src/features/<name>/` with `.h`/`.cpp` files and the rules above.

## Threading invariants

The C++ standards' thread rules apply, plus these SYNTH invariants:

1. The game thread never waits for HTTP, disk scans, STT/TTS, audio decode or model work.
2. Worker threads never dereference a form, handle, menu, VM, actor, cell, inventory or UI object.
   Engine work is posted to the game thread through `fallout/GameTask` (today
   `GameThreadDispatcher`).
3. Every worker callback checks the runtime generation before enqueueing, and every game-thread task
   checks again immediately before it changes game state.
4. Queues are finite. Low-priority context work coalesces; player input and hard halt have reserved
   capacity. Saturation is visible and never silently drops accepted gameplay work.
5. HMD and controller transforms are freshness-bounded snapshots. Stale poses disable targeting and
   audio updates rather than falling back to an unrelated player-root position.
6. Shutdown stops acceptance, cancels pending I/O, drains or cancels completions, joins workers, then
   releases interfaces.

## Protocol and identity

Every envelope includes:

- schema and protocol version;
- request or turn ID and runtime generation;
- game ID `fo4`, runtime variant `flat` or `vr`, and client, server and runtime versions;
- player, speaker, listener and audience identities;
- stable full form IDs plus plugin provenance when available;
- event type, payload and response status;
- an explicit capability list for actions, presentation and context domains;
- optional VR capability data and a sanitized compatibility-profile fingerprint.

Never use an actor's display name as authority. Never execute a server-provided console string,
Papyrus source, file path, URL, form ID outside the current scene or capability, or unknown action.

## No-ESP capability boundary

Expected without an ESP:

- lifecycle, configuration, logging, hotkeys, crosshair and nearby scans;
- HTTP and the strict protocol;
- text, push-to-talk, STT, TTS, native audio, basic subtitles and notifications;
- read-only world, actor, item, quest and plugin context;
- the manual and automatic in-memory agent registry;
- actions expressible safely with existing game objects and native calls.

Needs an ESP:

- persistent quests and aliases, custom package forms, factions, keywords, globals and messages;
- custom dialogue topics, scenes, and holotape or controller items;
- robust follower conversion or custom AI packages;
- a Papyrus event bridge that needs an attached script instance;
- form-backed MCM or controller integrations. The in-game settings surface is instead registered
  natively with the optional F4SE Menu Framework.

The server receives the runtime capability manifest and must never offer an unavailable action.

## Fallout 4 VR boundary

VR uses the same no-ESP product but proves on its own HMD-gaze and controller targeting, semantic
push-to-talk, HMD-relative spatial audio, VR-readable subtitles, VR-safe visemes, lifecycle, native
actions, performance and compatibility profiles. FRIK and Fallout4 VR Tools are optional interfaces;
a minimal F4SEVR plus VR Address Library profile must keep working without them. See
[FALLOUT4-VR-PLAN.md](FALLOUT4-VR-PLAN.md) for dependency pins, packaging, compatibility, performance
budgets and the in-headset acceptance matrix.

## Tests

- Unit tests: parsing, IDs, config, task queues, generation, geometry, actions.
- Fake runtimes: flat and VR `IFalloutRuntime` fakes with thread, transform freshness, handedness and
  capability assertions.
- Fake server and loopback dialogue: HTTP and NDJSON fixtures shared with Synthserver.
- R01 golden-byte tests: every C++ v2 encoder against the `protocol/` fixtures.
- Fuzz and negative cases: malformed, truncated or oversized JSON, duplicate IDs, stale generations,
  hostile strings, paths and URLs, stream interruption.
- Windows build and package: exact flat and VR x64 outputs and separate manifests.
- Windows in-game: separate flat and in-headset VR evidence; never mocked or inherited.

Tests mirror the source layout (`tests/features/<name>/` for a feature).

Gates for every R package: `ctest`, `scripts/build-flat.ps1`, `scripts/build-vr.ps1`,
`scripts/verify_protocol.py` (with `--peer` when `protocol/` changes) and the R01 golden-byte tests.
R23, R25 and R26 also need in-game evidence on flat Fallout 4 and on VR before merge.
