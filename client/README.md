# SYNTH

SYNTH is the Fallout 4 and Fallout 4 VR client for AI-driven NPC conversation. It consists of
two native 64-bit plugins, F4SE `SYNTH.dll` and F4SEVR `SYNTHVR.dll`, built from one
engine-free shared core. Both talk to [the SYNTH server](../server/).

The flat master menu’s Player shortcut opens the dashboard in your browser. Character, voice,
dialogue and diary share the existing Player form. You can pin a saved PipVision picture
for the loaded playthrough or reset the portrait without saving the form.

## Development branches

**Start all work from `unstable` and open every topic pull request as a draft targeting
`unstable`**, whether from this repository or a fork. `synth` is the default and main/release
branch, `dev` is the tested-development lane and `alpha` is a legacy lane. Maintainers promote
only `unstable` -> `dev` and `dev` -> `synth` from this repository; branch names do not imply
gameplay acceptance. See [BRANCHES.md](BRANCHES.md).

```powershell
git clone --branch unstable https://github.com/Dwemer-Dynamics/SYNTH.git
cd SYNTH
git switch -c feature/my-change
```

Read [CONTRIBUTING.md](CONTRIBUTING.md) and [docs/design/HANDOFF.md](docs/design/HANDOFF.md).
GitHub may preselect the default `synth` branch for a new PR: change its base to `unstable`.
The repository's PR branch-policy check rejects any other topic base and every reverse,
skipped or fork promotion.

## Status

Open-alpha preparation. Source builds, native unit suites, protocol fixtures and local package
audits pass for both lanes. **Flat in-game and VR in-headset acceptance have not been performed.**
See [docs/design/ALPHA-ACCEPTANCE.md](docs/design/ALPHA-ACCEPTANCE.md) and [docs/design/HANDOFF.md](docs/design/HANDOFF.md).

## Supported runtimes

The plugin refuses to run on any other build.

| Lane | Package | Game | Script extender | Also install |
|---|---|---|---|---|
| Flat | `SYNTH-FO4.zip` | Fallout 4 `1.11.240` | F4SE `0.7.9` | Address Library for F4SE Plugins (1.11.240) |
| VR | `SYNTH-FO4VR.zip` | Fallout 4 VR `1.2.72` | F4SEVR `0.6.21` | VR Address Library `v1.13.1` |

Optional on the flat lane: **F4SE Menu Framework** adds native SYNTH pages (Hotkeys, Auto
Activate, Behavior, Sound, Tools). SYNTH ships no MCM config. Without the framework, and always
in VR, everything is configured through the INI.

## Package contents

- Both lanes: the DLL, `Data/F4SE/Plugins/SYNTH.ini`, the project `LICENSE`, license notices,
  `THIRD_PARTY_NOTICES.md`, a README, and the dependency and file manifests.
- Both lanes include `Data/SYNTH.esp` and the matching `SYNTHWait` script and source.
  VR uses the companion order controller only. Wait Here and Release Wait remain flat-only.
- When built, both lanes also include the original `SYNTHNative` Papyrus bridge with its source.

No Bethesda, Creation Club, F4SE or other third-party plugin, script, archive or binary is
shipped.

## Configuration

`SYNTH.ini` holds the shipped defaults. Put your changes in `SYNTH_custom.ini` in the same
folder. Git ignores it, and the in-game pages write to it.

- `[Server] BaseUrl=http://127.0.0.1:8087/synth/` is the default. `AllowRemote=false`
  keeps the client on loopback. `ConnectionNotice=true` shows one notice when the server stops
  answering and one when it returns ([docs/design/CONNECTION-NOTICE.md](docs/design/CONNECTION-NOTICE.md)).
- `[Hotkeys]` takes DirectInput scan codes. All hotkeys are unbound by default.
- `[Input]`, `[OpenMic]`, `[Audio]`, `[Behavior]`, `[AutoActivate]` and `[Distance]` control
  speech input, playback, pause, combat and NPC selection.
- `[Actions] CompanionOrders=false` (flat and VR, unverified in game) lets an NPC follow you, stop
  following or take a seat when it agrees in conversation
  ([docs/design/COMPANION-ORDERS.md](docs/design/COMPANION-ORDERS.md)).
- **Automatic NPC Portraits** in flat Settings → Dialogue & HUD is off by default.
  Turn it on to upload a HUD-free game view to your SYNTH server when aiming at a nearby NPC
  without a portrait. The server crops the center without calling a vision model. Wait at least
  15 seconds after an NPC appears and between portraits. Manual refresh works either way.

- `[Actions] UsePipVision=false` (flat only, not checked in game yet) lets an NPC you ask what it sees take
  one PipVision picture and answer about it. Each look is one extra vision model call; the server also needs
  `ACTION_USE_PIPVISION` on.

Never put API keys or other secrets in either INI file. Provider keys belong in the SYNTH server.

## Server

The SYNTH server normally runs under Apache in WSL on `127.0.0.1:8087`, which matches the client
default. Its standalone PHP development launcher defaults to port `8085`. If you use the
launcher, set `BaseUrl` to match. Setup is described in [server/README.md](../server/README.md).

## Build and test

Windows x64 with Visual Studio 2022 (C++23), Python 3, xmake (flat) and CMake with vcpkg (VR).
See [docs/design/FALLOUT4-TOOLCHAIN.md](docs/design/FALLOUT4-TOOLCHAIN.md).

Compile `SYNTHWait` before packaging. Flat uses `out/wait-papyrus/` and VR uses `out/vr-orders/`.
The packaging tests require both builds. Each produces `SYNTHWait.pex` and `wait-build-manifest.json`.
The native build scripts only check the source. To compile the scripts you need

- hash-pinned [Caprica v0.1.5](https://github.com/Orvid/Caprica/releases/tag/v0.1.5)
  (SHA-256 `75d1f8acb87f5b5dc0b4694ef2cdea7fe0e0beeadd858a2fe8e059889201bfe9`, checked by
  the script), and
- a folder with the compiled flat Fallout 4 base scripts (`.pex`) that `SYNTHWait` imports,
  taken from your own game install. This repository does not include them.

```powershell
python plugin/build_wait_script.py --compiler <path-to>/Caprica.exe --imports <path-to-pex-imports>
python plugin/build_wait_script.py --vr --compiler <path-to>/Caprica.exe --imports <path-to-pex-imports>
python scripts/build_papyrus.py --compiler <path-to>/Caprica.exe --imports <path-to-pex-imports>  # optional SYNTHNative bridge
./scripts/build-flat.ps1 -Mode releasedbg                       # fetches pinned CommonLibF4, runs native suites
./scripts/build-vr.ps1 -Configuration RelWithDebInfo            # needs VCPKG_ROOT; pinned CommonLibF4VR
./scripts/package-flat.ps1 -Dll build/windows/x64/releasedbg/SYNTH.dll
./scripts/package-vr.ps1 -Dll <path-to>/SYNTHVR.dll
python tools/audit_release_tree.py --lane flat --path out/packages/SYNTH-FO4.zip
python tools/audit_release_tree.py --lane vr --path out/packages/SYNTH-FO4VR.zip
```

The VR script builds its vcpkg dependencies with the `x64-windows-static-md` triplet, so spdlog
and fmt are linked into `SYNTHVR.dll`. Neither package ships third-party DLLs, and the release
audit rejects any extra DLL. Each package carries the license notices for what its DLL links
(see [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md)).

These checks run without Fallout or game files:

```bash
cmake -S . -B out/ci-core -DSYNTH_BUILD_CORE_TESTS=ON -DSYNTH_BUILD_VR=OFF
cmake --build out/ci-core && ctest --test-dir out/ci-core --output-on-failure
python3 scripts/verify_protocol.py            # checks the shared ../protocol tree
python3 tests/build/test_build_gates.py
```

`python3 tests/packaging/test_release_audit.py` also runs without the game, but it builds a real
flat package, so it needs the compiled `out/wait-papyrus/` from the step above. On a clean host
without that output it fails; that is expected, not a portable check.

Hosted CI builds and tests source only: the portable job runs the checks above, and the
Windows jobs build each DLL and run its native suites. Hosted CI does not package. Release
packaging is a mandatory local step: run the packaging tests, build both packages and audit
them on a host with the compiled `out/wait-papyrus/` (see
[docs/design/ALPHA-ACCEPTANCE.md](docs/design/ALPHA-ACCEPTANCE.md)).

## Documents

- [Documentation index](docs/design/README.md): components, notes, source entry points and tests
- [Developer handoff](docs/design/HANDOFF.md) and [alpha acceptance](docs/design/ALPHA-ACCEPTANCE.md)
- [Native architecture](docs/design/ARCHITECTURE.md) and [client/server protocol](docs/design/PROTOCOL.md)
- [Fallout 4/F4SE toolchain](docs/design/FALLOUT4-TOOLCHAIN.md) and [gameplay records](docs/design/ESP-DEFERRED-SETUP.md)
- [Feature parity matrix](docs/design/FEATURE-PARITY-MATRIX.md)
- Historical: [program plan](docs/design/PROGRAM-PLAN.md), [VR plan](docs/design/FALLOUT4-VR-PLAN.md),
  [reference stack](docs/design/REFERENCE-STACK-DATAFLOW.md)

## Contributing and license

See [CONTRIBUTING.md](CONTRIBUTING.md).

Project code is licensed under the [GNU GPL v3.0](LICENSE).
Third-party components retain their original licenses and notices.
Bethesda game content is not covered by this license and is not distributed here.

Reused Dialectic material keeps its MIT notice in `LICENSES/DIALECTIC-MIT.txt`. The flat
`SYNTH.dll` compiles in GPL-3.0-or-later CommonLibF4 code. Both release packages ship the root
`LICENSE` with every lane notice. See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) and
[docs/design/PUBLICATION-CHECKLIST.md](docs/design/PUBLICATION-CHECKLIST.md).
