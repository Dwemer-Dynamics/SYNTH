# Sample external requests

Source only. No SYNTH build compiles this folder: xmake, CMake and the Papyrus builds ignore it,
and `SYNTH.esp` has no quest or alias for these scripts. Nothing here is packaged.

Both samples ask SYNTH to make one loaded NPC speak. They use the two public entry points that
SYNTH already exports; neither adds a new action, URL, payload or engine command.

## Papyrus

`SampleSynthCommentOnActivate.psc` calls the `SYNTHNative` global functions from
[papyrus/Source/SYNTHNative.psc](../../papyrus/Source/SYNTHNative.psc). Attach it to an
activator in the mod that owns it and set the `Speaker` property to a placed actor. Activating
the object asks that actor for one comment, or for a reaction when `Direction` is set.
Compile it with `papyrus/Source/SYNTHNative.psc` and the F4SE sources on the import path.
The Papyrus bridge ships with the flat lane only.

## Native C++

`sample_external_request.cpp` gets `SYNTH_GetExternalAPI` from the already-loaded `SYNTH.dll`
or `SYNTHVR.dll` and queues a Comment or a SpeakExact request. Copy it into your own F4SE
plugin and include [src/integration/synth_external_api.h](../../src/integration/synth_external_api.h).
It links nothing from SYNTH and shares no game pointers.

## What a result means

Every call returns an admission status: 0 queued, 1 invalid, 2 unavailable, 3 stale epoch,
4 busy. Queued is not the same as spoken. SYNTH can still drop the request when the actor
leaves, a menu opens, the save changes or another conversation owns the pipeline, and there is
no completion callback. Do not retry an accepted request automatically, or the line may be
spoken twice.

Version 2 of the native table adds context events and plugin actions; see
[docs/design/MOD-API.md](../../docs/design/MOD-API.md).

The full calling contract, including the epoch rule, the 1000-byte text limit and the
actor gates, is in [docs/design/NATIVE-EVENT-API.md](../../docs/design/NATIVE-EVENT-API.md) and
[docs/design/PAPYRUS-API.md](../../docs/design/PAPYRUS-API.md).
