# Location catalog export (client)

**Status: implemented and tested without the game. The flat reader, trigger, automatic export and advertisement are built
for the flat lane; VR builds without them. Nothing here has run in either game lane yet: no in-game test has been done.**

The design, the Fallout 4 data mapping and the server storage are in the paired server change
(`docs/LOCATION-CATALOG.md` there). This note says what the client owns.

## Pieces

- **Wire contract**: the `location_catalog` v2 event, `world.location_catalog` capability and `location_catalog` init flag, the
  init `location_sync` verdict and the `location_catalog.sync_requested` wake hint, mirrored byte-for-byte in `protocol/v2`
  (`scripts/verify_protocol.py` checks that `location_sync` appears only beside `location_catalog`). The catalog event is
  unbound (`context_sequence` 0).
- **Model**: `src/core/location_catalog.hpp`, engine-free, with the schema's bounds (50 locations per batch, 32 markers, 64
  keywords, 255-byte names, finite coordinates within +/-10,000,000, plugin-local forms, interior markers without a worldspace and
  exterior ones with). `valid()` is checked before a record is sent, so one bad record never fails a batch at the server.
- **Codec** (`src/protocol/v1_codec.hpp`): `encode_location_catalog` refuses an unnegotiated session, a context binding,
  an over-large batch and an invalid record. `Status::location_catalog` carries the init grant, and `Status::location_sync`
  the verdict: a closed object whose `reason` (`empty`, `never_exported`, `load_order_changed`) is present exactly when
  `needs_sync` is true, and which is malformed without the grant.
- **Wake hint** (`src/net/notify_wake.hpp`): a `wake` frame with topic `location_catalog.sync_requested` is parsed as
  `WakeTopic::location_catalog_sync`. It bumps `WakeSignal::location_sync_requests()` and does not wake speech waits; speech
  wakes are unchanged.
- **Negotiation**: `SynthClient::location_catalog_ready()` is true only for a flat v2 session that listed the capability and
  whose server granted it. `take_location_sync_request()` hands the session the last init verdict once.
  `send_location_catalog()` is the one network call; it takes its own lock and is never retried.
- **Export state**: `src/client/location_export.hpp` (`LocationExport`). It builds the next batch only after the previous answer
  (so the server paces the export), drops unreadable or out-of-bounds records into the refused count, marks the last batch
  `final`, stops after the batch on its way, and de-duplicates the first-entry upsert per session. `location_catalog_answer()`
  reads `received`, `valid`, `refused` and `stored`; the storing server's extra `inserted`, `updated` and `unchanged` keys are
  accepted and not needed.
- **Sync owner**: `src/client/location_catalog_sync.hpp` (`LocationCatalogSync`), owned by `PluginSession`. On the game thread it
  takes the triggers, starts runs, reads records through `IFalloutRuntime` and hands answers to the export. Requests go to the
  session's own one-worker `locations` lane, never the dialogue lanes, so a slow batch never stalls dialogue.
- **Flat reader**: `src/fallout/flat/flat_location_catalog.hpp`, installed on `FlatFalloutRuntime` by the flat entry. VR never
  includes it, and `IFalloutRuntime`'s defaults report the export unavailable.

## Triggers

- **Manual**: the SYNTH Control menu's **Send Locations** row starts an export; while one runs, the row reads **Stop Sending
  Locations** and stops it after the batch on its way. A progress line under the row shows sent, stored and refused counts, and
  a notification reports the end. A manual start is never held back by the automatic cooldown. The flat Utilities window's
  **Send Locations** card starts and stops the same export (Start and Stop are separate there), and **Initialize SYNTH** runs
  it as its first step, before the missing voice samples.
- **Automatic**: an init acknowledgement with `location_sync.needs_sync: true`, or the `location_catalog.sync_requested` hint,
  starts an export when the catalog is ready and no run is in progress. At most one run is in flight, and automatic runs start at
  most once per five minutes in a session; a request inside the cooldown waits for it, and a burst of hints asks for one export.
  The client never polls for either.
- **First entry**: when the snapshot about to be published names a location the session has not sent yet, its record is upserted
  on the `locations` lane, queued before that snapshot's context is published. The two use separate lanes, so the order is the
  queue order, not a guarantee.

## What the flat reader reads

From the pinned CommonLibF4 headers, on the game thread, with no offsets of its own:

- **Listed**: every `BGSLocation` in `TESDataHandler`'s form array that has a name, is not deleted and is not runtime-created
  (`FF`). The identity is plugin-local through the loaded-plugin manifest, as `location_ancestry` does.
- **Per location**: name, editor ID (when the runtime keeps one), the nearest named parent through `parentLoc` (16 links at most;
  a named but runtime-created parent ends the walk with no parent), keyword editor IDs that pass the catalog's editor-ID check
  (first 64), `cleared`, and `discovered`: true when one of its `MapMarkerRefType` or `worldLocMarker` references can be
  travelled to (the map marker flag the fast travel action reads), false when none can, absent when none carries map marker data.
- **Markers**: `specialRefs` entries whose `BGSLocationRefType` editor ID is `LocationCenterMarker` (location_center),
  `MapMarkerRefType` (map_marker), `WorkshopRefType` (workshop) or `BossContainer` (boss_treasure), and `worldLocMarker`
  (world_marker). Each needs a reference that is loaded, plugin-local and in a cell. Cell, interior flag, worldspace (with its
  parent and whether it uses the parent's map), position and disabled flag come from that reference.

Not read, so never sent:

- **Entrance markers**: no location reference type in the headers names them.
- **The horse marker** (`horseLocMarker`): it has no catalog marker type.
- **References not in memory**: a special ref that is not loaded resolves to nothing and is skipped. How many markers an export
  carries outside the loaded area is still unmeasured.
- **Persistent-reference lists**: these are not read beyond the special refs above.

## Checks that ran

The engine-free targets only:

- `tests/protocol_native` covers `location_sync` against the shared fixtures, including every malformed shape, and the
  stored-answer counts.
- `tests/transport` covers the hint topic.
- `tests/fake_server` covers automatic export on `needs_sync`, export started by the hint, the cooldown, manual start and stop,
  first-entry upserts, and the absence of the capability on VR.

The flat and VR game libraries were compiled. Nothing has been run in game.

## Behavior notes

- **Not-stored answers.** An accepted answer with `stored: false` counts nothing as accepted, ends the run with "Server not
  storing locations yet" (`Progress::server_not_storing`), and the export can be started again.
- **Request lock.** `send_location_catalog` takes its own mutex, not the dialogue request mutex, so a 15 s export batch cannot
  stall dialogue.
