# Papyrus dialogue bridge: verified build and packaging

The separate flat-only persistent wait controller is documented in
[WAIT-ALIAS-CHAT.md](WAIT-ALIAS-CHAT.md). It uses original executable `SYNTHWait.psc`/PEX,
not additions to the seven-function native-only bridge described here. Build it explicitly
with `plugin/build_wait_script.py` before flat packaging; game imports are never distributed.

This is not yet script-runtime-ready. The DLL bindings and original
`papyrus/Source/SYNTHNative.psc` now have a reproducibly compiled and structurally
verified `SYNTHNative.pex` in ignored build output. The original bridge is packaged
and locally installed for flat; the parity ledger records the exact hashes.
Compilation and installation do not prove VM registration or in-game calls.

## Reproducible native-only build

`scripts/build_papyrus.py` pins the official [Caprica v0.1.5 compiler](https://github.com/Orvid/Caprica/releases/tag/v0.1.5)
by SHA256. It accepts a local directory of real Fallout 4 binary imports; it does
not download, alter, synthesize or distribute game scripts. The original source
explicitly extends ScriptObject, avoiding compiler-specific implicit-parent behavior.
The tracked minimal SYNTHNative.flg declares only the script's Hidden flag.

```powershell
python scripts/build_papyrus.py --compiler C:\path\to\Caprica.exe --imports C:\path\to\binary-imports
python scripts/verify_papyrus_pex.py out/papyrus/SYNTHNative.pex
```

The importer directory must contain only bounded, flat Fallout 4 PEX 3.9 files.
The verified local set contains 29 F4SE 0.7.9 scripts plus 32 missing vanilla types
from the user's installed Fallout4 - Misc.ba2. These imports stay outside Git and
are never packaged. The output manifest records every import hash, compiler hash,
source/flags hashes and PEX hash, without machine-local paths.

Two isolated compiles must produce identical canonical output. The inspector checks
the entire native-only binary: Fallout 4 3.9/game ID 2, exact script/parent, Hidden
flag, seven matching Global Native signatures, one empty state, no properties,
variables, structs, executable instructions or trailing bytes. Only compilation
time, source path and compiler user/machine metadata are normalized; object data
is not rewritten. Fatal compiler text or missing/malformed output fails even when
the compiler incorrectly returns exit code zero. Language/speculative extensions
and debug output are disabled. This is not a general-purpose PEX validator.

The normal DLL builds still run only the source/native contract audit. This separate
build must be invoked explicitly with its locally owned dependency inputs.

## Packaging and local deployment

The normal package commands automatically include a present `out/papyrus` build.
An incomplete, stale or malformed build fails packaging; it is not silently omitted.
Without that directory, DLL-only packaging remains supported. Python packaging also
accepts an explicit `--papyrus-build` directory. The release audit validates the full
binary and its source/flags/compiler provenance independently of the ZIP manifest.

Only these four files are permitted as the native script bundle:

- `Data/Scripts/SYNTHNative.pex`
- `Data/Scripts/Source/User/SYNTHNative.psc`
- `Papyrus/SYNTHNative.flg`
- `Papyrus/build-manifest.json`

The local SYNTH deployment helper re-audits the extracted package, verifies the
installed PEX hash and refuses to remove an existing bridge when a build is missing.
It installs the Data files only; the build receipt/flags stay in the audited archive.
Additional original gameplay content is allowed with corresponding build and release auditing.
The flat release now includes the independently audited `SYNTH.esp` wait package. Imported
game scripts and unreviewed artifacts are not included.
Flat and VR archives pass the same structural checks; VR VM/headset compatibility
does not follow from that shared file format. No game or Creation Kit launch is needed
for these build/package/deploy steps.

The bridge itself defines no ESP forms, quests, aliases, polling loops or file
transport. It exposes nine global functions. The first six use the existing native queue;
`SendContextEvent` uses the mod event queue of [MOD-API.md](MOD-API.md), and `SetMouthBusy` and
`IsMouthBusy` its mouth busy marks:

| Function | Arguments | Result |
| --- | --- | --- |
| `IsAvailable` | None | Bool: queue is open, not a guarantee of execution. |
| `SpeakExact` | Int actor FormID, String text | Int admission status. |
| `Comment` | Int actor FormID | Int admission status. |
| `React` | Int actor FormID, String direction | Int admission status. |
| `Ask` | Int actor FormID, String question | Int admission status. |
| `OpenPrompt` | Int actor FormID | Int admission status; flat presenter only, VR execution rejected. |
| `SendContextEvent` | String source, String name, String text | Int admission status: 0 queued, 1 invalid, 2 unavailable, 4 busy. Flat world events only. |
| `SetMouthBusy` | Int actor FormID, Bool busy | Bool: true when accepted. Holds that NPC's lines, and SYNTH speech queued behind them, while marked; see [MOD-API.md](MOD-API.md). |
| `IsMouthBusy` | Int actor FormID | Bool: true while marked in the current load. |
| `SetAnimationBusy` | Int actor FormID, Bool busy | Bool: true when accepted. Suppresses talking gestures, action idles and drunk stumbles while marked. |
| `IsAnimationBusy` | Int actor FormID | Bool: true while marked animation-busy in the current load. |
| `SetLocked` | Int actor FormID, Bool locked | Bool: true when accepted. Skips new AI lines for the NPC while locked. |
| `IsLocked` | Int actor FormID | Bool: true while locked in the current load. |
| `GetPluginVersion` | String pluginId | String: cached version of an installed server plugin, or `""` when unknown. |
| `IsPluginEnabled` | String pluginId, String minVersion | Bool: true when enabled and version `>= minVersion` (`""` accepts any version). |
| `GetPluginSetting` | String pluginId, String key | String: cached non-secret plugin setting as text, or `""` when unknown/secret. |
| `GetPluginSettingInt` | String pluginId, String key, Int default | Int: cached whole-number setting, or `default` when unknown, another type, or secret. |
| `GetPluginSettingFloat` | String pluginId, String key, Float default | Float: cached numeric setting, or `default` when unknown, another type, or secret. |
| `GetPluginSettingBool` | String pluginId, String key, Bool default | Bool: cached boolean setting, or `default` when unknown, another type, or secret. |

When an enabled plugin's non-secret settings change (saved from the in-game Plugins window or the web UI),
SYNTH refreshes its cache first and dispatches `SYNTH_Plugin_<snake>_SettingsChanged` on the game thread
(comma-joined changed keys within 4 KiB and changed count). External mods cannot spoof `SettingsChanged`
through `SendContextEvent`.

Statuses match the native API: 0 queued, 1 invalid, 2 unavailable, 3 stale epoch,
4 busy queue. Queued does not mean executed, heard or persisted. Do not retry an
accepted request automatically. All exact-target, age, lifecycle, scene, combat,
cooldown, one-shot and same-owner Ask gates in `docs/design/NATIVE-EVENT-API.md` apply.

For `SendContextEvent`, 0 means the local queue took the event. The server can still
reject the entire batch after extension filtering. No callback confirms storage.

## Value-only boundary

Callers obtain the intended live actor's current `GetFormID()` through Papyrus and
pass that Int. Signed high-bit values preserve their full 32-bit FormID pattern.
Never save/reuse a raw FormID across load boundaries. The callback takes no actor
pointer, reference handle, arbitrary URL, action name or script to execute.

The pinned CommonLib marshaller supplies primitive values/string views. The
callback bounds text to 1000 bytes, rejects embedded NUL, captures the queue's
current epoch and copies into the shared nonblocking queue before returning.
The borrowed string is not retained. VM/tasklet callbacks do no game-object
lookup, networking, filesystem work, model work or audio work. The ordinary safe
game pump resolves the exact actor later. The script does not encode a 64-bit
epoch in Papyrus Int; an epoch transition during submission can still reject it.

Native bindings register through each runtime's pinned F4SE Papyrus interface.
Registration failure is optional and does not disable existing native dialogue.
The callback logs whether all seven methods bound; a DLL build does not prove that
this callback actually ran in Fallout.

## Completion gate

1. COMPLETED FOR BUILD: pinned Caprica v0.1.5 plus exact local binary imports.
   Bethesda's compiler remains unavailable in the checked install/PATH locations.
2. COMPLETED FOR BUILD: compile the original declarations twice, validate and
   anonymize the full native-only binary, and record exact input/output hashes.
   Do not ship imported game/F4SE scripts or treat compiler success as gameplay proof.
3. COMPLETED FOR PACKAGING: only the verified owned PEX and its source/provenance
   bundle are permitted. The ledger records installed hashes separately; do not
   infer VR acceptance from flat deployment.
4. Manually confirm registration and all five request paths using the exact actor.
   Include same-owner interruption, cross-owner rejection, busy one-shot rejection,
   high-bit/dynamic references, save/load, menus and halt. Correlate native logs.

Both build scripts run `scripts/verify_papyrus.py` to compare the original source
declarations with the actual C++ callback signatures and registration names.
That audit deliberately reports its source-only scope. OpenPrompt
has a native flat UI bridge and packaged script declaration; actual VM invocation
and gameplay remain unverified. Its VR presenter is unfinished. Follower APIs remain separate
work. Additional gameplay records and scripts follow the ordinary ownership/build audit.
