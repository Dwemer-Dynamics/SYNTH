# Location catalog

**Status: implemented (P03), not verified in game.** The server stores the catalog (`managers/LocationManager/LocationStore.php`),
answers an init with a sync verdict, wakes the game to re-export, and adds a place note and a `nearby` line to native turns.
The paired SYNTH change adds the flat game reader, the Utilities trigger, the first-entry upsert and the automatic export, and
advertises the capability on the flat lane only. The Locations page (`/ui/configuration?tab=locations`, P41) browses the catalog
read-only through `GET /api/v1/locations/catalog` (section 8). No export from a real game has been checked yet, so the **(confirm)** items of
section 2 (keyword list, marker sources, discovered state) are still the design's reading.

Today the server knows only the player's own place: [LOCATION-ANCESTRY.md](LOCATION-ANCESTRY.md) carries the current
`BGSLocation` and its parent chain inside a context. It knows nothing about any other place, so an NPC asked "where is
Sanctuary?" or "is Concord far from here?" has no catalog to answer from, and a destination typed by the player is matched by
name only. This design adds a **catalog of Commonwealth locations**, built from the game by the client and stored per
playthrough state, and a bounded, place-aware prompt line beyond the ancestry line.

References, read-only: chevo `managers/LocationManager/{README.md,PLAN.md}` (server) and CHIM_4
`src/features/locations/LocationExport.*`, `docs/design/location-export.md` (client). The ideas are ported; no file is copied.
Persistence follows [SCHEMA-REDESIGN.md](SCHEMA-REDESIGN.md) (PR #63): ORM entities, DAOs, `public.core_*` names, one baseline.

## 1. What is kept from chevo and what changes

| chevo | SYNTH | Why |
|---|---|---|
| Records keyed by plugin + local FormID, decoded from a runtime rid with a plugin manifest sent first | The **client decodes** and sends `(origin_plugin, local_form_id)` | The SYNTH client already decodes every form through the loaded-plugin manifest (`location_ref`, `location_ancestry`). The server never sees a load-order FormID in the catalog, so a manifest cannot be stale or missing. |
| Two HTTP endpoints, `batch` and `upsert` | One v2 event, `location_catalog`, with `mode` `batch` or `upsert` | SYNTH has one entry point (`main.php`), one envelope and one capability negotiation. A new endpoint would need its own authentication of session and lane. |
| `hold_location_id`, walled-city worldspaces sharing Tamriel's map | `region_location_id` (nearest `LocTypeCity`/settlement-class ancestor, below) and worldspace-level `uses_parent_map` | Fallout 4 has no holds. It has one large map (the Commonwealth) and separate DLC worldspaces with their own maps. |
| Curated and player-created rows (`kind` `curated`/`player`) | Player-named places in their own tables, `core_location_place` (one playthrough) and `core_location_place_shared` (every playthrough) (section 9) | `core_location` keeps the game's own locations only (`kind = 'game'`, plugin and base id required and unique). A named place is a centre on a map and a radius, owned by one playthrough, which is chevo's player kind, or shared, which is its curated kind. |
| Position computed on the server, never `(0, 0)` | Same | Rules can be corrected without asking the player to export again. |
| `cleared` per playthrough in a state table | Same, plus `discovered` | The map marker's discovered/visible state is the other save-dependent fact the game exposes. |

## 2. Fallout 4 data mapping

All reads happen in the client's runtime adapter on the game thread, behind `IFalloutRuntime`; workers get copied snapshots.
Items marked **(confirm)** are my reading of the game's record model and must be checked against the pinned CommonLibF4 headers
and the game before the client export is called working.

### 2.1 BGSLocation (record `LCTN`)

| Game data | Wire field | Notes |
|---|---|---|
| The `BGSLocation` form | `ref` | Plugin-local identity `(origin_plugin, local_form_id)`, 24 low bits for a full slot, 12 for an `FE` light slot, as `location_ancestry` already does. A form created at runtime (`FF` prefix) has no plugin identity and is skipped by the client. |
| Full name | `name` | Required, at most 255 UTF-8 bytes, never empty. An unnamed location is not sent; a child of one is re-parented to the nearest **named** ancestor so the hierarchy skips it (depth bounded at 16). |
| Editor ID | `editor_id` | Only when the game keeps it (it often does not at runtime). Optional, never an identity. |
| `parentLoc` | `parent_ref` | Plugin-local, or null at a root. A parent may arrive after its child in a later batch; the server links by reference, not by arrival order. |
| Keywords (`LocType*` and others) | `keywords` | Keyword editor IDs, at most 64. The server derives tags from them; the client sends no derived value. |
| `IsCleared()` | `cleared` | Save-dependent: stored per playthrough, not in the catalog row. Omitted when the game cannot answer. |
| Map marker "visible / can travel" state **(confirm)** | `discovered` | Save-dependent, same storage. Optional: absent means unknown, never "no". |
| Special references (`BGSLocationRefType`) and the location's marker references | `markers` | Below. At most 32, each with its own `ref`. |

### 2.2 Markers

A marker is a reference the game associates with the location. The client sends what the game reports, never computed
coordinates.

| `type` | Source in the game | Used by the server for |
|---|---|---|
| `map_marker` | The location's `MapMarker` reference (the pip-boy world map pin) **(confirm: reached through the special-ref list or the persistent-reference list)** | The preferred map position. |
| `location_center` | The location-center special ref | A position when no map marker exists, and the cell of an interior. |
| `outside_entrance` / `inside_entrance` | The entrance special refs | Links an interior to its exterior door; fallback position outdoors. |
| `boss_treasure` | The boss/treasure special ref | Recorded only; not used for position or prompts. |
| `world_marker` | The location's world-location marker when the game has one | Fallback map position. |
| `workshop` | The settlement's workshop workbench reference (workshop settlements) **(confirm)** | Recognises a settlement and anchors "your settlement" statements. |

Each marker carries `ref`, optionally `cell_ref`, `interior`, `position {x,y,z}` and `disabled`. An **interior** marker has no
worldspace and its position is local to the cell; an **exterior** marker always has a `worldspace`. The protocol refuses a
marker that breaks that rule. A marker whose reference is not in memory is sent by `ref` only and then cannot have a position,
so the client omits it (a marker without a position is useless to the server).

### 2.3 Worldspaces and the map

`worldspace` is embedded in each exterior marker: `ref`, `editor_id`, `name`, `parent_ref`, `uses_parent_map`.

- **Commonwealth** is the main worldspace, and `Fallout4.esm`'s `Commonwealth` worldspace is the map almost every location
  uses (editor ID `Commonwealth`; the local FormID in the fixtures is a placeholder to **confirm**).
- **Far Harbor** (`DLCCoast.esm`) and **Nuka-World** (`DLCNukaWorld.esm`) have their own worldspaces and their own world
  maps. Their coordinates are **not comparable** with the Commonwealth's. The server compares positions only inside one map
  worldspace and never reports a distance across two.
- Interiors that belong to a worldspace map position (a vault, a building) have none of their own: they inherit through the
  parent chain (section 4.3).
- Mods may add worldspaces and locations; nothing is hard-coded to the vanilla list. `uses_parent_map` is the client's
  statement that a worldspace shows its parent's map (the equivalent of chevo's walled-city case), so a modded sub-worldspace
  works without a server table. Vanilla Fallout 4 does not need it for the Commonwealth.

### 2.4 Settlements

Workshop settlements are locations whose keywords include the settlement class and that have a `workshop` marker **(confirm
exact keyword editor IDs from a real export; the first export is the source of truth, not this list)**. Settlements are the
places where the player's own state changes the world (population, ownership), but this catalog stores only the static
identity and the player's `cleared`/`discovered` state. Settlement population and happiness are not catalog data and are not
exported here.

Keyword editor IDs expected on vanilla locations, to be **confirmed** from the first real export and then fixed in the tag
table: `LocTypeSettlement`, `LocTypeWorkshopSettlement`, `LocTypeCity`, `LocTypeDungeon`, `LocTypeVault`, `LocTypeInhabited`,
`LocTypeMilitaryBase`, `LocTypeRaiderOutpost`. Unknown keywords are stored and ignored.

### 2.5 What is not exported

Quests, factions, items, NPC residence, settlement population, fast-travel graph, region (`REGN`) data, and the cell grid are
out of scope. A location's relationship to the player's current cell stays in the existing ancestry line.

## 3. Protocol

Contract files (mirrored byte-for-byte in the SYNTH client): `protocol/v2/schemas/location-catalog.schema.json`, the
`location_catalog` event in `event.schema.json`, the `location_catalog` init flag in `status.schema.json`, and the fixtures
`location-catalog-{batch,upsert}.json` (valid) and twelve `location-catalog-*.json` invalid cases.

- **Event** `location_catalog`, protocol v2 only, **unbound** (`context_sequence` is 0) because it describes the game, not a
  scene. It carries the normal envelope (session, request, turn, generation, runtime variant, capabilities).
- **Capability** `world.location_catalog`. The init acknowledgement carries `location_catalog: true` only when the init listed
  it **and the server stores the catalog** (`LocationCatalog::STORES`, now true); an older server never receives the event, and an
  older client never sees the flag. Flat and VR use the same fields. The client advertises it only for a runtime lane whose
  adapter can read the data (flat only).
- **Sync verdict** `location_sync: {"needs_sync": bool, "reason": "empty"|"never_exported"|"load_order_changed"|null}` rides on
  the same init acknowledgement, only beside `location_catalog: true` (section 3.3).
- **Payload** `mode`, `playthrough_id`, `locations`, and for a batch `export_id`, `sequence`, `final`.
  - `batch`: 1 to 50 locations; `export_id`, `sequence` and `final` required. The client sends the next batch after the
    answer, so a slow server paces the export; `final` marks the last one. Fifty keeps the worst case (50 locations x 32
    markers) far below the 1 MiB request limit.
  - `upsert`: exactly one location and none of the batch fields. Sent the first time the player enters a named location in a
    game session, before the context that names it, so locations added by a mod after the last export still appear.
- **Location** `ref`, `name`, `keywords`, `markers` required; `editor_id`, `parent_ref`, `cleared`, `discovered` optional.
- **Closed objects, bounds and identity** follow the rest of the protocol: every object is closed, forms are plugin-local with
  six uppercase hex digits and never zero, coordinates are finite and bounded to +/-10,000,000, keyword and editor-ID
  characters are restricted, nothing carries a runtime form ID or a Base64 body.

### 3.1 Answers

A shape violation refuses the whole request (`422`, `invalid_payload`, the same issue list as every other event). Otherwise the
server answers `200` with a `status` line, code `location_catalog_accepted`, whose `detail` is a JSON string:

```json
{"received":5,"valid":2,"markers":3,"refused":[{"index":2,"reason":"duplicate_ref"}],"stored":true,"inserted":1,"updated":0,"unchanged":1}
```

`refused` lists at most 16 records, each with its index in the request and a reason that does not stop the others:
`duplicate_ref` (the location appears earlier in the request), `self_parent`, `duplicate_marker` (the same marker type and
reference twice), `unknown_plugin` (the plugin is not in the loaded-plugin manifest of this session's init) and
`invalid_light_form` (a light plugin's form past 12 local bits). `markers` counts the stored markers; a marker whose reference,
cell or worldspace names an unknown plugin is skipped. `inserted`, `updated` and `unchanged` count the valid records. A request
from a session that is not the active generation of an initialized session writes nothing and ends with the terminal status
`location_catalog_session_inactive`. The client treats any `200` acknowledgement as "send the next batch" and any other result
as a failed batch.

### 3.2 Idempotency and ordering

The operation is a set of keyed upserts with a content hash (same record, same hash, no write), so a replayed batch reports
every record `unchanged` and changes nothing. It therefore takes no request claim; instead the store checks that the event's
session is active at the event's generation. Batches of one export are independent: a missing earlier batch never makes a later
one invalid, because parents are linked by reference and recomputed over the whole catalog.

### 3.3 Keeping the catalog in sync

`core_location_catalog_state` (one row) records the last export that reached its `final` batch: its id, the number of game
locations then, and a fingerprint of the session's loaded plugins (SHA-256 of the sorted, lower-cased, unique plugin names, one
per line; order does not matter because rows are plugin-local). An init that is granted the catalog also gets `location_sync`,
judged against that init's own `payload.plugins`:

- `empty`: no game location is stored;
- `never_exported`: locations exist (from first-entry upserts) but no export reached its final batch;
- `load_order_changed`: the plugin set differs from the last complete export;
- `null` with `needs_sync: false` otherwise.

The client exports automatically when told `needs_sync`, and never polls. During a session the server can also ask: after a
first-entry upsert, when the verdict still says `needs_sync`, it publishes the notify wake hint
`{"type":"wake","topic":"location_catalog.sync_requested"}` (`notify-hint.schema.json`), at most once every ten minutes across
all sessions (`sync_requested_at`). The hint is best effort; a client without the wake channel still gets the verdict at its next
init.

## 4. Storage addendum for PR #63

Implemented in P03 on the tables the baseline already created, plus `core_location_catalog_state` (migration
`Version20261208150000`). It adds no legacy table and no legacy `$db->` SQL; the store's one transaction uses the shared
session's `BEGIN`/`COMMIT`, because the DBAL shared-session driver refuses `transactional()`. The existing flat `synth.locations` table (name, formid, worldspace) is
what the step already replaces; this design says what it becomes.

Conventions from SCHEMA-REDESIGN: `public.core_*`, one `Abstract*` mapping, one system class and one DAO per table family,
integer ids for config-like rows, `bigint` for large sets, `jsonb` columns with `options: ['jsonb' => true]`, enumerations
with `CHECK`, foreign keys on durable rows, DAO-only specialized columns.

### 4.1 Tables and entities

`core_location` (`Location`, `LocationDAO`, system class `Location`). One row per game location, unique by plugin-local identity.

| Column | Type | Notes |
|---|---|---|
| `location_id` | `bigint` identity PK | |
| `kind` | text, `CHECK IN ('game')` | Only `game` now; widened by the authored-location feature. |
| `plugin` | text, FK `core_plugins.canonical_name` | Same plugin identity as `core_npc_actor`. The export's `origin_plugin` is resolved to it; an unknown plugin refuses the record (`unknown_plugin`, new reason, below). |
| `baseid` | `integer` | The local FormID (24 bits). Unique `(plugin, baseid)`. |
| `name` | text not null | Last export wins. |
| `editor_id` | text null | |
| `parent_plugin`, `parent_baseid` | text, integer null | The parent as received, so a link can be made when the parent arrives later. |
| `parent_location_id` | `bigint` FK self, null | Computed after every batch over the whole catalog. |
| `region_location_id` | `bigint` FK self, null | Computed (4.3). |
| `keywords` | jsonb | List of keyword editor IDs as received. |
| `tags` | jsonb | Derived by the server from `keywords` (4.3). |
| `map_worldspace_id` | `integer` FK `core_worldspace`, null | Computed. |
| `map_x`, `map_y` | double precision, null | Computed. Never `(0, 0)`. |
| `position_source` | text, `CHECK IN ('map_marker','world_marker','center_marker','parent','none')` | |
| `last_catalog_sha256` | char(64) | Hash of the normalized record, so an unchanged record is `unchanged` and no write is made. |
| `created_at`, `updated_at` | `PreciseDateTime` | |

`core_location_marker` (`LocationMarker`, owned by the `Location` family DAO): `location_id` FK cascade, `marker_type` (`CHECK`
over the seven types), `plugin` + `baseid` of the reference, `cell_plugin` + `cell_baseid` null, `interior` boolean,
`worldspace_id` FK null, `x`, `y`, `z` double precision, `disabled` boolean. Unique `(location_id, marker_type, plugin, baseid)`.
A record replaces its markers (delete and insert inside the DAO's one DBAL transaction; no external call inside it).

`core_worldspace` (`Worldspace`, `WorldspaceDAO`): `worldspace_id` serial, unique `(plugin, baseid)`, `editor_id`, `name`,
`parent_worldspace_id` self FK null, `map_worldspace_id` FK self (the worldspace whose coordinates it uses: itself unless
`uses_parent_map`). Filled from the markers' `worldspace` objects; no seed list.

`core_location_state` (`LocationState`, `LocationStateDAO`): PK `(playthrough_id, location_id)`, `cleared` boolean null,
`discovered` boolean null, `updated_at`. `playthrough_id` is the same column type the runtime tables use (open question 4 in
SCHEMA-REDESIGN). Last observation wins; a null never overwrites a known value.

These are catalog rows: they are never archived with a save snapshot (state rows are, by `playthrough_id`) and never written by
a model or a prompt.

### 4.2 DAO surface (what the protocol handler and prompt need)

- `LocationDAO::upsertBatch(array $records, string $playthroughId): UpsertResult` returns `inserted`, `updated`, `unchanged`,
  `refused[]` (index and reason) and `recomputed`. It writes the catalog and, for the records' `cleared`/`discovered`, calls
  `LocationStateDAO::observe()`. It recomputes parents, region and position over **the whole catalog** after the batch (as chevo
  does), so arrival order never matters.
- `LocationDAO::findByRef(plugin, baseid)`, `ancestry(location_id, limit)`, `describe(location_id, playthroughId)`.
- `LocationDAO::nearest(map_worldspace_id, x, y, limit, tagFilter)` for "near X" (4.4); it never crosses map worldspaces.
- `LocationStateDAO::observe(playthroughId, location_id, ?cleared, ?discovered)`.

Reasons added to the shared list when storage lands: `unknown_plugin` (the plugin is not in `core_plugins` for this
playthrough's loaded-plugin manifest) and `runtime_form` is not needed because the protocol already excludes it.

### 4.3 Computed fields

- **Parent**: from `parent_plugin` + `parent_baseid`; null if absent.
- **Region** (`region_location_id`): the nearest ancestor, the location itself included, whose tags include `city` or
  `settlement`; else the nearest ancestor whose parent is a root; else null. This replaces chevo's hold. Walk bounded at 16.
- **Position** (`LocationPositionResolver`-style): an enabled `map_marker` in a worldspace with a map; else `world_marker`;
  else `location_center` or `outside_entrance` outdoors; else the nearest ancestor's position (`parent`, up to 16 links);
  else `none`. Never `(0, 0)`. The position's map is `core_worldspace.map_worldspace_id`.
- **Tags**: from `keywords` through one table in code (`LocationTags`): `city`, `settlement`, `dungeon`, `vault`, `inhabited`,
  `military`, `raider`, `inn`/`shop` where the keyword says so. Unknown keywords produce no tag.

### 4.4 What the addendum does not decide

Edit API and UI for the catalog, curated/authored locations, the generic "where is X" resolver, and moving the current
`data_functions.php` destination lookup (`FROM locations ORDER BY sim`) onto `LocationDAO` are later steps; they need the
catalog first.

## 5. Prompt use

Implemented: items 1, 2, 4 and 5 below (`LocationVicinity`), behind the setting `location.vicinity` (stored as
`LOCATION_VICINITY` until the dotted settings registry of CONFIG-SCOPES.md exists; on by default). The place note is appended to
the ancestry line and never said without it; the nearby line is the situation's `nearby` value, up to three discovered places
within about 1.2 km. Without a player position in the context, the anchor is the current location's catalog position, or
outdoors the nearest observed actor (within 2000 units). Item 3 (destinations named in dialogue) is not implemented. Places
the player named (section 9) join the nearby line, and outdoors the situation's `named_place` value says which one the anchor
stands in. The player's game location overrides (section 10) rename or hide locations in all of these lines and add
`location_about`.

All additions are **turn-scoped, bounded and read-only**, like the ancestry line.
`ContextManager::situation()` today adds `location` from `synth_location_prompt_line()`. The catalog extends that, never
replaces it, and falls back to it when the catalog has nothing.

1. **Place line.** When the current location resolves in the catalog (by `location_ref`, never by name), the line gains the
   region and kind: `Current location: Dugout Inn, within Diamond City (interior: CellarA). Diamond City is a city.` Interior
   and exterior wording follows the existing helper. State is the playthrough's, not the catalog's.
2. **"Near X" outside any location.** When the player is in an exterior cell with no location and has a position, one line:
   `The player is in the Commonwealth, near Concord (about 180 m).` The nearest named location by map position, same map
   worldspace only, with a distance cap and one place only. Nothing is said across worldspaces (Far Harbor, Nuka-World).
3. **Destinations in dialogue.** When a typed turn names a place the catalog can resolve **unambiguously by name within the
   player's discovered locations**, one line carries what the catalog says (name, region, relative direction and rough
   distance). Names are only a lookup into the catalog, never an identity; two matches mean no line.
4. **What NPCs may know.** Only `discovered` locations and the NPC's current region are offered to the prompt. The catalog does
   not give an NPC knowledge of a place the player has not found, and an NPC's own knowledge stays governed by its profile and
   world knowledge, not this table.
5. **Safety.** Catalog names, keywords and tags are untrusted game text: inserted as quoted data in a fixed template, length
   bounded, never as instructions, never written to NPC memory, profiles or the world-knowledge store, and never used to add an
   audience or witnesses (the same rule as the ancestry line). The whole addition is capped at a few hundred bytes.

Ordinary turns can carry the same lines inside `<world>`: `place`, `nearby_places`, `named_place` and `location_about`, plus
`interior`. They are picked in Prompt Sections > World Details and are off by default. `LOCATION_BESIDE_METRES` names a place that close
as "right here", and the places in `LOCATION_BLACKLIST` are left out of the nearby line.

## 6. Phases

1. **This document** (DRAFT SynthServer PR).
2. **Client protocol and export logic, server validation without storage** (paired DRAFT SYNTH PR, same protocol bytes).
3. **P03: storage, sync verdict and hint, prompt lines, game reader and triggers** (paired DRAFT PRs). Next: check a real export
   against section 2's **(confirm)** items and fix the tag table and marker sources from it.

## 7. Risks and open questions

- **First real export decides the keyword list, the marker sources and the Commonwealth worldspace ID.** The doc marks each
  assumption **(confirm)**; none is tested.
- **Untrusted write endpoint, no per-session cap (open).** The event is now an untrusted write path. It is bounded per request
  (50 locations x 32 markers, the 1 MiB request limit), limited to plugins the session's init loaded, and bound to the active
  session generation, but there is **no per-session request cap and no ceiling on catalog size**. A client could keep sending
  distinct local FormIDs of loaded plugins. Deciding the cap is an owner question; none was added quietly.
- **Cleared/discovered after load.** Save-dependent values can be stale after a load until the next visit or export; last write
  wins and nothing treats them as live.
- **Playthrough identity.** `playthrough_id` is required on every request so a state row cannot attach to the wrong save; the
  catalog rows themselves are playthrough-independent.
- **VR.** The fields are identical, but the VR adapter's ability to read these records is unproven; the capability is simply not
  advertised there until it is.
- **Automatic re-export** is decided (plan P03): a plugin-set fingerprint at init, plus the throttled wake hint.

## 8. Locations page (P41)

World > Places & Lore > Locations (`/ui/configuration?tab=locations`) is chevo's Locations page over this catalog. It lists the
game locations by name, 50 a page, with search (name or editor ID), map worldspace (Commonwealth, Far Harbor, Nuka-World or a
mod's), region, type (the derived tags) and a discovered/cleared filter. Cleared and discovered are judged for one playthrough:
the one picked on the page, or by default the one whose state changed last. A sync line shows the location count, the last full
export, the last resync request and the verdict an init would get now (against the latest init's plugins). A row's dialog
shows the reference, editor ID, parent and region (as links), map position and its source, tags, keywords, the markers and up
to 50 places inside.

Reads go through `managers/LocationManager/LocationBrowser` and `GET /api/v1/locations/catalog` (one page with the filter
choices and sync state) and `GET /api/v1/locations/catalog/{location_id}` (one location). Both sit behind the dashboard's
management guard, answer `no-store` and refuse unknown query names.

The catalog rows are **read-only**: the edit API's `location*` entities are read-only, and a new export is the only change to a
game location's own row. The record dialog's **Edit** button sets the game location's overrides (section 10); the page's
**Custom (Shared)** and **Custom (This Save)** sources (`?source=shared`, `?source=playthrough`) write named places (section 9). chevo's per-location type override is not ported.

## 9. Named places (A85-1)

The player names the spot they stand on ("Red Rocket Camp", "Home") with Add Custom Location on the Locations page, and
NPC prompts then say the player is at, or near, that place. chevo's player and curated custom locations, in SYNTH's shape.

- **Storage.** `public.core_location_place` (migration `Version20270103100000`): `playthrough_id`, `name` (1 to 80 characters,
  unique per playthrough ignoring case), `description` (at most 1000 characters), `tags` (a JSON array, at most 12, unused so
  far), `map_worldspace_id` (the map worldspace, removed with it), `map_x`, `map_y` (never both 0) and `radius` (256 to 20000
  game units, default 2048). At most 64 places per playthrough (`LocationPlaceDao`). A place belongs to the playthrough, not to
  a save: loading an earlier save keeps it.
- **Shared places (Custom (Shared)).** `public.core_location_place_shared` (migration `Version20270126100100`) has the same
  columns without `playthrough_id`: at most 64 places, name unique ignoring case. Every playthrough sees them, in the list and
  in prompts. They are a table of their own because a timeline bookmark saves and restores `core_location_place` for its
  playthrough and must not change them. `place_id` comes from one sequence for both tables. A new place may not take the name
  of a shared place or of another in its playthrough. When another playthrough already has a place of the same name, that
  playthrough's own place wins there and the shared one is left out of its prompts. "Share With All Saves" moves a place to
  the shared table under a new id; there is no way back. Named places never touch `core_location`: they are prompt text only,
  so they do not rename or replace a synced game location and nothing travels to them.
- **Naming.** `POST /api/v1/edit/locations/places/{pt}/here` asks the running flat game bound to that playthrough where the
  player is (one `actors.positions` call for the player, `BglTracker::player`, two-second timeout, never stored). It refuses with
  409 `no_game` (no game bound), `no_position` (no answer, or a worldspace the catalog does not know), `interior`, `name_taken`
  `limit` or `shared_limit`. `"shared": true` makes the new place shared. VR does not list `actors.positions`, so it answers `no_position`.
- **In-game command (A86-2).** In the SYNTH chat, `/place Red Rocket Camp` or `/place Red Rocket Camp | a short description`
  does the same through the wire event `place_name` (`LocationPlaceWire`, `place-name.schema.json`) with the default radius and
  the session's own game. `/place` alone shows the help. The command rides `rpc.game` and is sent only after an init status
  that carried `place_names` (granted with the RPC token); otherwise the game says "Your server cannot name places". The answer
  is one status, `place_named` (detail: the stored name; the game shows "Named this place: <name>") or `place_refused`
  (detail: `unavailable`, `bad_body`, `no_game`, `no_position`, `interior`, `name_taken` or `limit`), shown as a chat notice.
  The game client reads nothing from the engine for it, so VR sends it too; VR has no game RPC yet and is refused.
- **Custom Location card (V219).** The flat Utilities window's Custom Location card (CHIM 4 screen 106; also opened alone from
  the menu's Custom Location launcher) sends `place_name` with an `action`: `look` when it opens, `create` (name, size 512 /
  1024 / 2048 / 4096, types, description), `update` (the place shown, with no revision; an empty description clears it) and
  `remove` (pressed twice). It is offered only after an init status that carried `place_editor` (granted with `place_names`).
  The answer is `place_result` with `place_state` (the place at the spot afterwards, and this playthrough's count of 64) or
  `place_refused` (also `not_found`). Types are home, camp, settlement, city, bar, shop, farm and landmark
  (`LocationPlaces::CUSTOM_TAGS`, the `tags` column); the named-place line lists them ("Red Rocket Camp is a place the player
  named (home, camp)."). The card and `/place` show, count and change this playthrough's places only: the card cannot say a
  place is shared, so it never edits or removes one for every playthrough by surprise.
- **Changes.** `GET .../places/{pt}` lists the playthrough's and the shared ones (`shared`); `PATCH .../places/{pt}/{id}` changes the name, radius or description with the
  `expected_updated_at` it read (409 `stale` otherwise), and `"shared": true` shares it (`false` is 409 `one_way`); `DELETE .../places/{pt}/{id}` removes one. All behind the edit API
  gates (management guard, `LocalAccess`, `X-Synth-Request: edit-api`, JSON bodies of at most 4 KiB, `no-store`).
- **Prompt.** `LocationVicinity` reads the playthrough's and the shared named places on the current map within 1.2 km of the same anchor as
  the nearby line. Outdoors, when the anchor lies inside a place's radius, the situation gains `named_place`: "<name> is a place
  the player named." plus its description, at most 200 bytes. Other named places within 1.2 km join the `nearby` line with the
  discovered locations (three at most, nearest first). Both are JSON values of the situation, never instructions. The setting
  `location.vicinity` (`LOCATION_VICINITY`) turns them off with the other catalog lines; there is no separate setting.
- **Limit of the in-place test.** The context carries no exact player position, so outdoors the anchor is the nearest observed
  actor within 2000 units. With no actor that close, only a place anchored by the current catalog location is found, and the
  test can be off by up to that distance.

## 10. Game location overrides (A86-3)

On the Locations page the player opens a game location (for example Diamond City) and, with **Edit**, sets a shown name, a
description and Hidden, or clears all three with **Use game values**. chevo's game location overrides (CHIM 4
`LocationManager/README.md`, "Game location overrides"), without the type override and without a per-playthrough row.

- **Storage.** `public.core_location_override` (migration `Version20270104110000`): `location_id` (primary key, removed with
  its `core_location` row), `shown_name` (at most 80 characters, no control characters), `description` (at most 1000),
  `hidden`, `revision` and `updated_at`. One global row per location, like the catalog (chevo's playthrough-null case). No
  export touches it, and a re-sync keeps `location_id` (the catalog upserts on plugin and local id), so an override survives
  every re-export. A shown name equal to the game's is stored as none. The page never deletes the row ("Use game values" writes
  it empty), so its revision only grows.
- **Routes.** `GET /api/v1/edit/locations/overrides/{location_id}` returns the game name and the override (revision 0 when
  none); `PATCH` takes exactly `expected_revision`, `shown_name` (null for the game's), `description` (null for none) and
  `hidden`, and answers 409 `stale` when the revision moved, 404 `not_found` for an unknown location and 400 `bad_body`. Edit
  API gates as for named places (management guard, `LocalAccess`, `X-Synth-Request: edit-api`, JSON of at most 4 KiB,
  `no-store`). `LocationOverrideDao` writes through `UsesEntityManager::inTransaction()`, locking the catalog row.
- **Where they are read** (all behind `location.vicinity`, like the other catalog lines; no rows means no change):
  - the current-location line (`synth_location_prompt_line()`) uses shown names for the ancestry entries and leaves out a
    hidden one (a hidden current location also drops the interior cell name);
  - the place note uses the shown names of the place and its region, says nothing when the place is hidden, and leaves out a
    hidden region;
  - the `nearby` line uses shown names and never lists a hidden location (filtered in `LocationDao::nearestDiscovered()`);
  - the situation's `location_about` value carries "<shown name>: <description>" for the current game location (at most 200
    bytes, a JSON value only; never for a hidden one);
  - the world location string (the situation's `world.location`, and `data_location.php`/`WorldManager` for the older
    prompt builders) becomes the shown name, or is dropped when hidden (WorldManager then falls back to the worldspace), but
    only when the payload's `location_ref` resolves to an overridden catalog row and the string is that row's game name.
- **Not yet.** Background Life (`BglManager`), Go_To_Place destinations and the Locations list still show the game's names.
  No model is called.
