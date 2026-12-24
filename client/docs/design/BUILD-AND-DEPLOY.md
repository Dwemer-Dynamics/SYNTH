# Build and deploy quickstart

How to get from a clean checkout to a SYNTH package that installs as a Fallout 4 mod. Details and the
toolchain pins are in [FALLOUT4-TOOLCHAIN.md](FALLOUT4-TOOLCHAIN.md); the packaging rules are in
[PUBLICATION-CHECKLIST.md](PUBLICATION-CHECKLIST.md). A build, a unit test or a package audit is never
gameplay evidence: flat and VR acceptance are recorded separately in
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md).

## Tools

- Windows x64, Visual Studio 2022 with the C++ workload (C++23), Git.
- Python 3.
- xmake for the flat lane; CMake with vcpkg (`VCPKG_ROOT`) for the VR lane.
- For packages only: [Caprica v0.1.5](https://github.com/Orvid/Caprica/releases/tag/v0.1.5) and a folder of
  your own compiled base game `.pex` scripts including `RentRoomScript.pex` for flat room observation (not shipped).

Keep build output outside the source tree (`out/` is ignored) and use a separate worktree per branch.

## 1. Check without the game

```bash
cmake -S . -B out/ci-core -DSYNTH_BUILD_CORE_TESTS=ON -DSYNTH_BUILD_VR=OFF
cmake --build out/ci-core && ctest --test-dir out/ci-core --output-on-failure
python3 scripts/verify_protocol.py          # checks the shared ../protocol tree
python3 tests/build/test_build_gates.py
```

## 2. Compile the Papyrus controllers

Use the first command for flat and the second for VR. Run both for packaging tests.

```powershell
python plugin/build_wait_script.py --compiler <path-to>/Caprica.exe --imports <path-to-pex-imports>
python plugin/build_wait_script.py --vr --compiler <path-to>/Caprica.exe --imports <path-to-pex-imports>
```

## 3. Build the DLL

```powershell
./scripts/build-flat.ps1 -Mode releasedbg                     # SYNTH.dll, runs the native suites
./scripts/build-vr.ps1 -Configuration RelWithDebInfo          # SYNTHVR.dll
```

## 4. Package

```powershell
./scripts/package-flat.ps1 -Dll build/windows/x64/releasedbg/SYNTH.dll
./scripts/package-vr.ps1 -Dll <path-to>/SYNTHVR.dll
python tools/audit_release_tree.py --lane flat --path out/packages/SYNTH-FO4.zip
python tools/audit_release_tree.py --lane vr --path out/packages/SYNTH-FO4VR.zip
```

Packages are `SYNTH-FO4.zip` (flat) and `SYNTH-FO4VR.zip` (VR), each with the DLL,
`Data/SYNTH.esp`, licenses and manifests. Neither archive ships `Data/F4SE/Plugins/SYNTH.ini`:
the DLL embeds the repository's `Data/F4SE/Plugins/SYNTH.ini` at build time and writes it on the
first start so mod-manager reinstalls never overwrite player settings. Package from the DLL you
just built, never from a stale build directory.

## Settings file

`Data/F4SE/Plugins/SYNTH.ini` in the repository is the single copy of the default settings. Both
CMake (`cmake/DefaultIni.cmake`) and xmake (`xmake.lua`) embed it into `synth_core`
(`src/core/DefaultIni.h` / `src/core/DefaultIni.cpp`), and release archives omit it.

When the game starts, before configuration is read:

- Missing `Data/F4SE/Plugins/SYNTH.ini`: SYNTH writes the complete commented default file (CRLF).
- Existing `Data/F4SE/Plugins/SYNTH.ini`: SYNTH appends only newly introduced settings (with their
  comments) at the end of their sections and never modifies any existing value.
- Unreadable path: nothing is written; SYNTH falls back to the embedded defaults in memory.
- Precedence is unchanged: `SYNTH.ini` defaults, then `Data/MCM/Settings/SYNTH.ini` (VR only),
  then `Data/F4SE/Plugins/SYNTH_custom.ini` overrides.

Where the generated file lives:

- MO2: a newly created `SYNTH.ini` lands in MO2's **Overwrite** folder, outside the SYNTH mod
  folder. Move it into its own settings mod (keeping `F4SE/Plugins/SYNTH.ini`) if you prefer to
  keep Overwrite empty.
- Vortex or manual installs: `Data/F4SE/Plugins/SYNTH.ini` in the game folder.

`tools/default_ini_accept.cpp` (target `synth-default-ini-accept`) verifies creation, non-overwrite,
missing-key updates, and override precedence offline.

## Build layout

- `src/PCH.h` is the precompiled header of both DLLs (`set_pcxxheader` in `xmake.lua`,
  `target_precompile_headers` in `CMakeLists.txt`). It picks CommonLibF4 or CommonLibF4VR from the lane
  macro (`SYNTH_WITH_F4SE` or `SYNTH_WITH_F4SEVR`). `synth_core` and the tests do not use it and never see
  game headers.
- `synth_core` is a static library of every `.cpp` under `src/core`, `src/features`, `src/net` and
  `src/protocol`. The tests and both DLLs link it. Code there must stay engine-free.
- The flat DLL (`xmake.lua`) compiles every other `src/**.cpp` except `src/vr` and `src/fallout/vr`, so new
  files need no build-file edit. The VR DLL lists its own sources in `CMakeLists.txt`.
- Both build systems write the same generated header, `synth_build_info.h`, with the git commit and its
  date. `src/core/build_info.hpp` reads it.

## Development deploy (VR lane, CMake)

```powershell
cmake -S . -B <build> ... -DSYNTH_BUILD_VR=ON -DSYNTH_DEPLOY_DIR=<MO2>/mods/SYNTH-VR `
  -DSYNTH_PAPYRUS_COMPILER=<path-to>/Caprica.exe -DSYNTH_PAPYRUS_IMPORTS=<path-to-pex-imports>
cmake --build <build> --config RelWithDebInfo --target deploy
```

`deploy` copies `SYNTHVR.dll`, its PDB and any Papyrus scripts the `papyrus` target compiled
into the mod folder (`cmake/Deploy.cmake`). It is off until `SYNTH_DEPLOY_DIR` is set, never deletes
anything and never writes `SYNTH.ini` or `SYNTH_custom.ini` (the plugin generates `SYNTH.ini` on
first start). `SYNTH_DEPLOY_ON_BUILD=ON` runs it on every build. For the
flat lane, run `cmake/Deploy.cmake` directly with `cmake -P`; its header lists the variables. A deploy
is not a release package: use step 4 for that.

## 5. Install (local test)

1. Install the package as a mod (for example a Mod Organizer 2 mod, or extract into `Data/`).
2. Required: F4SE `0.7.9` and Address Library for 1.11.240 (flat), or F4SEVR `0.6.21` and VR Address
   Library `v1.14.0` (VR). The plugin refuses other builds.
3. On first start, SYNTH writes `Data/F4SE/Plugins/SYNTH.ini` automatically (in MO2 it appears in
   **Overwrite**). Put your overrides in `SYNTH_custom.ini` next to `SYNTH.ini`; never put API keys
   in either file.
4. Start the SYNTH server (default `http://127.0.0.1:8087/synth/`, see `server/README.md`). Match
   `[Server] BaseUrl` if you use the standalone launcher on port `8085`.

## What this does not prove

Hosted CI builds and tests source only and does not package. Say what you did not run (in-game flat,
in-headset VR) in every PR description.
