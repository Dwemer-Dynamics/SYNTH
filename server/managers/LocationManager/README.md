# LocationManager

The location catalog: Commonwealth locations the SYNTH client exports from the game (hierarchy, keywords, markers, worldspace
and map position, cleared/discovered state per playthrough). Design: [`docs/LOCATION-CATALOG.md`](../../docs/LOCATION-CATALOG.md).

## Classes

- `LocationCatalog` validates the `location_catalog` v2 event (batch and first-entry upsert) at ingress (`validatePayload()`,
  `isSupported()`), reviews each record (`duplicate_ref`, `self_parent`, `duplicate_marker`), formats the acknowledgement and
  logs counts only. `STORES` is true, so an init that lists `world.location_catalog` is granted it.
- `LocationStore` writes one request in one transaction through `LocationDao`, `WorldspaceDao`, `LocationStateDao` and
  `LocationCatalogStateDao`: records from a plugin the session's init manifest did not load are refused (`unknown_plugin`),
  as are light-plugin forms past 12 bits (`invalid_light_form`); markers on unknown plugins are skipped. Each record is a keyed
  upsert with a content hash, so a replay is `unchanged`. After a batch that changed something, parents, regions and positions
  are recomputed over the whole catalog. The final batch records the export (`core_location_catalog_state`).
  `syncStatus()` answers `needs_sync` with `empty`, `never_exported` or `load_order_changed`; `requestSyncIfNeeded()` sends the
  notify hint `location_catalog.sync_requested` at most every ten minutes.
- `LocationPositionResolver` (pure): map worldspaces, parent links, region (nearest city or settlement), and position from
  `map_marker`, `world_marker`, `center_marker` (centre, then outside entrance, outdoors) or `parent`.
- `LocationTags` (pure): the Fallout 4 tag table (`city`, `settlement`, `workshop`, `vault`, `dungeon`, `inhabited`,
  `military`, `raider`, `inn`, `shop`), from keyword editor IDs plus a workshop marker.
- `LocationBrowser`: the Locations page's reads (`api/v1/locations/catalog`): one filtered page with the filter choices
  and the sync state (`sync()`, using `LocationStore::syncStatusNow()` against the latest init's plugins), and one location
  with its markers and children. Read only.
- `LocationVicinity`: the prompt's place note (appended to the ancestry line), the `nearby` line of discovered and named
  places and, outdoors, the `named_place` line for the named place the anchor stands in, all limited to the current map
  worldspace, and the `location_about` line (the current game location's description); setting `location.vicinity`
  (`LOCATION_VICINITY`, on by default). The player's game location overrides apply to all of them, to the current-location
  line (`names`) and to the world location string (`worldLocation()`, used by `data_location.php`).
- Game location overrides (`core_location_override`, design section 10; `LocationOverride` and `LocationOverrideDao`): the
  shown name, description and Hidden the player sets for a game location from the record dialog's Edit button. One global
  row per location that no export touches; `PATCH` needs the `revision` it read (409 `stale`), a name equal to the game's is
  stored as none, and "Use game values" writes the row empty, so the revision only grows. Routes:
  `api/v1/editing/location-overrides.php`. Background Life still uses the game's names for now.
- `LocationPlaces`: places the player named for one playthrough (`core_location_place`) or for every one
  (`core_location_place_shared`) (design section 9). Checks the name (1 to 80 characters,
  no control characters), radius (256 to 20000 game units, default 2048) and description (at most 1000 characters). `here()`
  asks the running flat game bound to the playthrough where the player is (`BglTracker::player`, one call, never stored) and
  refuses `no_game`, `no_position`, `interior`, `name_taken`, `limit` (64 per playthrough) or
  `shared_limit` (64); `update()` needs the
  `updated_at` it read and shares a place with `shared: true`, one way. An unshared place belongs to the
  playthrough, not to a save. Routes: `api/v1/editing/location-places.php`.
- `LocationPlaceWire`: the in-game chat's `/place <name> | <description>` (wire event `place_name`). It rides `rpc.game` (the
  v2 capability list is full) and is granted as `place_names` in the init status together with the RPC token. It checks the
  session is active at the event's generation, calls `LocationPlaces::here()` for the session's playthrough with that
  session's game, and answers one status: `place_named` with the stored name, or `place_refused` with `unavailable`,
  `bad_body`, `no_game`, `no_position`, `interior`, `name_taken` or `limit`. No request claim; a repeat is `name_taken`.
  The Utilities Custom Location card (V219, CHIM 4 screen 106) sends the same event with an `action`: `look` (`at()`, the
  place whose radius holds the player's spot), `create` (`here()` with a size and types), `update` (`update()` from the game,
  with no revision) or `remove`. It is granted as `place_editor` beside `place_names`. The answer is `place_result` (detail:
  the outcome) with `place_state` {outcome, here, count, limit}, or `place_refused` (also `not_found`). Types are
  `LocationPlaces::CUSTOM_TAGS` (home, camp, settlement, city, bar, shop, farm, landmark), stored in `core_location_place.tags`
  and named in the prompt's named-place line. The game shows, counts and changes the playthrough's own places only.

Limit: the context carries no exact player position, so the "player is at" test uses the nearby line's anchor: the current
place's catalog position, or outdoors the nearest observed actor within 2000 units. With no actor that close outdoors, the
named line is left out.

## Hooks elsewhere

`api/v2/Dispatcher.php` (the catalog and `place_name` events), `api/v2/WireRouter.php`,
`managers/ListenerManager/Native/synth_ingress.php` (the `place_name` payload), `managers/MessageHandler/Native/response.php`
(`location_sync` and `place_names` in the init acknowledgement), `managers/ContextManager/ContextManager.php` (the situation lines), `managers/Notification/NotifyHint.php`
(the hint topic), `api/routes.php` (the named-place and override routes), `managers/ListenerManager/Native/synth_location.php`
(shown names in the current-location line), `managers/ContextManager/Native/data_location.php` (the world location string)
and the Locations page (`ui/assets/locations.js`, Custom places and the record dialog's Edit).
