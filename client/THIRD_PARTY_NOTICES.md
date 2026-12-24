# Third-party notices: SYNTH game plugins

This file lists third-party code, SDK headers, build tools and runtime interfaces used to build or run the SYNTH
Fallout 4 (Flat) and Fallout 4 VR game plugins (`SYNTH.dll`, `SYNTHVR.dll`, `SYNTH.esp`, `SYNTHWait.pex`, optional
`SYNTHNative.pex`, Flat `Data/PrismaUI_F4/views/SYNTH/` views, and VR `Data/MCM/Config/SYNTH/` pages). It is copied
into both release packages. The server has its own list in
[server/THIRD_PARTY_NOTICES.md](../server/THIRD_PARTY_NOTICES.md).

**Project licence:** SYNTH's own code is licensed under the GNU General Public License, version 3 (root
[LICENSE](../LICENSE) and `LICENSE` at the root of both release packages). Third-party components retain their original
licences and notices. `LICENSES/DIALECTIC-MIT.txt` is the retained MIT notice of the Dialectic material that SYNTH
reuses; that material keeps its MIT notice, and the file is not a separate grant by the SYNTH authors. The Flat
`SYNTH.dll` compiles in GPL-3.0-or-later code (CommonLibF4, see below), so any binary distribution of that DLL must
also meet those terms. See [docs/design/PUBLICATION-CHECKLIST.md](docs/design/PUBLICATION-CHECKLIST.md).

## Shipped in release packages

The notice files under `packaging/licenses/` (copied to `LICENSES/` in each release archive) are verbatim licence texts
from the pinned dependency checkouts, the vcpkg install tree (`share/<port>/copyright`), and, for Flat `spdlog`, the
official upstream v1.16.0 `LICENSE`. Only trailing whitespace was removed; every word, copyright line and clause is
unchanged. The release audit (`tools/audit_release_tree.py`) rejects any package that lacks them or whose root
`LICENSE` is not the unmodified GPL-3.0 text.

| Component | Lane / Use | Licence | Pin / Version | Notice file in package |
| --- | --- | --- | --- | --- |
| [Dialectic](https://github.com/Dwemer-Dynamics/Dialectic) (Dwemer Dynamics) | Both lanes: engine-independent client baseline; provenance in `provenance/REFERENCES.md` | MIT, Copyright (c) 2024 Dwemer Dynamics | `de9c172e3b12743d20c82527f0fc7810e691798a` | `LICENSES/DIALECTIC-MIT.txt` (Flat + VR) |
| [libxse/CommonLibF4](https://github.com/libxse/CommonLibF4) (with `lib/commonlib-shared` submodule) | Flat `SYNTH.dll`: engine bindings, compiled in | GPL-3.0-or-later WITH the Modding Exception and the GPL-3.0 Linking Exception (with Corresponding Source), relicensed upstream in `0d96d54`; originally based on MIT code | `6266ecc9014b473fc6b6efd04abac324477c63cd` | `LICENSES/CommonLibF4-GPL-3.0-or-later.txt`, `LICENSES/CommonLibF4-EXCEPTIONS.txt`, `LICENSES/CommonLibF4-MIT.txt` (Flat) |
| [spdlog](https://github.com/gabime/spdlog) (Flat) | Flat `SYNTH.dll`: logging, static library from xmake built with `std_format` (no `{fmt}`) | MIT, Copyright (c) 2016 Gabi Melman | v1.16.0 | `LICENSES/spdlog-1.16.0-MIT.txt` (Flat) |
| [ArthurHub/CommonLibF4VR](https://github.com/ArthurHub/CommonLibF4VR) | VR `SYNTHVR.dll`: engine bindings, compiled in | MIT, Copyright (c) 2019 ryan-rsm-mckenzie | `1c7b4fc860261eabad9f044e336965c26abe8ee6` | `LICENSES/CommonLibF4VR-MIT.txt` (VR) |
| [Fallout VR Address Library](https://github.com/alandtse/fallout_vr_address_library) | VR `SYNTHVR.dll`: VR address IDs (runtime database installed separately by user) | MIT, Copyright (c) 2021 Contributors | v1.14.0 (`124e4b18590dfa39efaa204864af961f5b87233e`) | `LICENSES/VRAddressLibrary-MIT.txt` (VR) |
| [spdlog](https://github.com/gabime/spdlog) (VR) | VR `SYNTHVR.dll`: logging, statically linked via vcpkg `x64-windows-static-md` | MIT, Copyright (c) 2016 - present, Gabi Melman and spdlog contributors | 1.17.0 (vcpkg) | `LICENSES/spdlog-MIT.txt` (VR) |
| [{fmt}](https://github.com/fmtlib/fmt) | VR `SYNTHVR.dll`: spdlog formatting, statically linked via vcpkg `x64-windows-static-md` | MIT, Copyright (c) 2012 - present, Victor Zverovich and {fmt} contributors | 12.2.0 (vcpkg) | `LICENSES/fmt-MIT.txt` (VR) |
| [rapidcsv](https://github.com/d99kris/rapidcsv) | VR `SYNTHVR.dll`: header-only CSV reader compiled into CommonLibF4VR `REL/IDDB.cpp` | BSD-3-Clause, Copyright (c) 2017 Kristofer Berggren | 8.99 (vcpkg) | `LICENSES/rapidcsv-BSD-3-Clause.txt` (VR) |
| [rsm-mmio](https://github.com/Ryan-rsm-McKenzie/mmio) | VR `SYNTHVR.dll`: memory-mapped I/O for CommonLibF4VR, static `mmio.lib` | MIT, Copyright (c) 2021 Ryan McKenzie | 2.0.0 (vcpkg) | `LICENSES/rsm-mmio-MIT.txt` (VR) |

**VR linking:** `scripts/build-vr.ps1` builds the vcpkg manifest (`vcpkg.json`, `builtin-baseline`
`8e88484407a1be45235a333c8de49fdd8f46d3a3`) with the `x64-windows-static-md` triplet (static libraries, dynamic MSVC
runtime matching `/MD`). `spdlog`, `{fmt}`, `rsm-mmio` and `rapidcsv` are compiled into `SYNTHVR.dll`, so it imports no
`spdlog.dll` or `fmt.dll` and the VR package ships no third-party DLLs.

**Networking, JSON and audio:** Both `SYNTH.dll` and `SYNTHVR.dll` use the Windows system APIs (`winhttp.lib` for HTTP
and WebSocket wake-ups, `xaudio2` and `winmm` for audio) and SYNTH's own hand-written JSON parser
(`src/protocol/json.hpp`). No third-party JSON, WebSocket or Opus libraries are linked.

## Optional API headers and build tools (not redistributed)

These headers declare how to talk to an optional mod installed separately by the user, or are build-time tools only.
None of the target mods or tools are shipped in SYNTH release archives.

| Component | Use | Licence / Status | Pin / Hash |
| --- | --- | --- | --- |
| `PrismaUI_F4_Modern_API.h` (PrismaUI for Fallout 4) | Optional Flat build input (`--prismaui_f4_dir` in `xmake.lua`); resolves `PrismaUI_F4.dll` at runtime via `GetModuleHandleW` | Consumer SDK header supplied at build time; not redistributed. User installs PrismaUI for Fallout 4 separately. | SHA-256 `4538e68c69ee3b273dc93037c150aa7e2fd50384fa7841eda40095431bc1d81b` |
| [DCCStudios/F4SEMenuFramework](https://github.com/DCCStudios/F4SEMenuFramework) consumer headers (`F4SEMenuFramework.h`, `DIK.h`) | Optional Flat in-game settings pages, resolved at runtime via `GetProcAddress` | **None published** (`"license": null` at the pinned revision). Fetched into the ignored `out/dependencies/` only and **not redistributed**. See `provenance/F4SEMENUFRAMEWORK.md`. | `b031040dcb9b89d5b0accf8a4e4c99733f4dd63a` |
| [Caprica](https://github.com/Orvid/Caprica) | Build-time Papyrus compiler for original `SYNTHWait.psc` and `SYNTHNative.psc` | Upstream licence; build tool only, not shipped. | v0.1.5 (hash-pinned) |

## Required user installs (not shipped)

Fallout 4 (`1.11.240`) / Fallout 4 VR (`1.2.72`), F4SE (`0.7.9`) / F4SEVR (`0.6.21`), Address Library for F4SE Plugins,
Fallout VR Address Library (`v1.14.0`), and optional mods (F4SE Menu Framework, PrismaUI for Fallout 4, MCM VR, FRIK)
are installed separately by the user. SYNTH packages contain no Bethesda, Creation Club, F4SE or other third-party
binaries, plugins, scripts or archives.

## Valve OpenVR

The VR dashboard, wrist overlay, haptics and controller input (`src/fallout/vr/VrOpenVr.h`) use a minimal subset of the
OpenVR `IVRSystem_019` and `IVROverlay_018` C interfaces. The game supplies `openvr_api.dll` at runtime; no OpenVR
binary is bundled.

```
Copyright (c) 2015, Valve Corporation
All rights reserved.

Redistribution and use in source and binary forms, with or without modification,
are permitted provided that the following conditions are met:

1. Redistributions of source code must retain the above copyright notice, this
list of conditions and the following disclaimer.

2. Redistributions in binary form must reproduce the above copyright notice,
this list of conditions and the following disclaimer in the documentation and/or
other materials provided with the distribution.

3. Neither the name of the copyright holder nor the names of its contributors
may be used to endorse or promote products derived from this software without
specific prior written permission.

THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE
DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE FOR
ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES
(INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES;
LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON
ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT
(INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS
SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
```

## SYNTH-authored game content and UI views

- `Data/SYNTH.esp` (original wait and restraint records generated by `scripts/build_gameplay.py`) lists `Fallout4.esm`
  as a master and refers only to its public records; it does not copy Bethesda assets.
- `Data/Scripts/SYNTHWait.pex` and (when built) `Data/Scripts/SYNTHNative.pex` are compiled from SYNTH's tracked
  Papyrus sources and verified against their build provenance manifests.
- Flat `Data/PrismaUI_F4/views/SYNTH/` (source: `Data/PrismaUI/views/SYNTH/`) contains original SYNTH HTML, CSS and
  JavaScript views with no third-party libraries or bundled fonts.
- VR `Data/MCM/Config/SYNTH/config.json` and `settings.ini` are original SYNTH configuration definitions for MCM VR;
  MCM VR itself is not shipped.

Fallout and related names and imagery are trademarks of their respective owners (Bethesda Softworks / ZeniMax Media).
SYNTH is not endorsed by Bethesda Softworks.
