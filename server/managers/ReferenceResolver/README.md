# ReferenceResolver

Resolves the typed references a client sends, and keeps the load-order manifest of each playthrough. Design:
[`docs/RUNTIME-ACTORS.md`](../../docs/RUNTIME-ACTORS.md) (sections 3 and 4). A placed reference is keyed by **plugin plus
plugin-local form id**; the load-order prefix is decoded through the manifest on the way in and never stored, so inserting,
removing or reordering a plugin changes no stored key.

## Classes

- `PluginManifest`: the validated plugin list of one session (at most 255 full and 4096 light plugins, unique names and indexes,
  no light plugin for `vr`). `decode()` turns a runtime form id into a lower-cased plugin and a six-digit local id, `encode()`
  does the reverse, `sha256()` is the canonical hash the server recomputes, `diff()` reports added, removed and moved plugins.
- `ReferenceResolver`: `resolve()` answers `resolved`, `unresolved` or `rejected` with the reasons of section 4.1
  (`invalid_rid`, `manifest_missing`, `unknown_plugin_prefix`, `plugin_missing`, `unknown_reference`,
  `runtime_actor_unregistered`, `runtime_actor_stale`, `unsupported_reference_type`, `plugin_mismatch`, `invalid_identity`,
  `player_reference`). `resolvePlaced()` resolves a stored plugin-local reference. `acceptManifest()` validates a
  `session.plugin_manifest` message, refuses a hash the client got wrong, records a revision through
  `PluginManifestRevisionDao` and returns the diff against the previous revision. `currentManifest()` and `isStale()` serve the
  `manifest_stale` answer.
- `DeferredReferences`: pure functions over an event's context metadata (`unresolved_references`): bounded add (64 per event,
  then `unresolved_overflow`), and `resolve()` that removes the entries that now resolve. The caller reads and writes the event
  row inside the registering transaction.
- `Resolution`: the immutable result and its wire fields.

An unresolved reference never rejects the request that carried it, except where the request type needs a resolved actor.

## Wiring (capability `identity.runtime_actors`)

- The init's `plugins` list is recorded as a manifest revision (`recordInitManifest`, hash computed here) and carried to the
  playthrough the session binds (`carryManifest`). There is no separate `session.plugin_manifest` message.
- `PendingReferences` stores unresolved runtime-actor target and audience references in
  `core_context_event.context_metadata` (at most 64 per event, 4096 per playthrough) and re-resolves them when the actor
  registers or the manifest adds a plugin. Placed references are not deferred yet: placed identity stays on the legacy path.
- `CharacterManager` refuses a runtime-actor talk target with the resolver's reason; runtime actors are not admitted to turns.
- Pending references do not expire by the retention window yet; each pass rewrites at most the 256 newest events.
- The legacy `core_plugins` table and `ExtensionManager/Native/game_plugins.php` helpers still serve the current code; they are
  not replaced here.
- A form id that disagrees with a runtime actor's stored hint is not relinked by the resolver (it is a read path).
