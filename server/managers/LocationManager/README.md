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
- `LocationVicinity`: the prompt's place note (appended to the ancestry line) and the `nearby` line of discovered places,
  both limited to the current map worldspace; setting `location.vicinity` (`LOCATION_VICINITY`, on by default).

## Hooks elsewhere

`api/v2/Dispatcher.php` (the event), `managers/MessageHandler/Native/response.php` (`location_sync` in the init
acknowledgement), `managers/ContextManager/ContextManager.php` (the situation lines), `managers/Notification/NotifyHint.php`
(the hint topic).
