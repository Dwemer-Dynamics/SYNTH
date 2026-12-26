# ExtensionManager

`Synth\Managers\ExtensionManager`: the host for SYNTH server extensions (`extensions/<id>/`), modelled on
chevo's ExtensionManager but much smaller. An extension adds behaviour through hooks; core code never includes
extension files.

## Contract

- **Discovery**: `extensions/*/extension.json`, validated by `ManifestValidator` (required `id`, `name`, `version`,
  `api`, `entry`, `autoload`; optional `$schema`, `description`, `authors`, `license`, `homepage`, `hooks`, `settings`,
  `provides`, `permissions`, `content`, `ingame_page`, `image`, `page`; see `extension.schema.json`).
  Unknown fields are refused and all problems are reported together. `id` equals the folder name; the autoload
  namespace is inside `Synth\Extensions\`.
- **State**: `conf/extensions.json` (git-ignored): `{"enabled": [ids], "settings": {id: {name: value}}}`. No
  table is used. A missing file means nothing is enabled; running hooks never writes it. Per-extension data
  goes through `ExtensionContext::store()` into `core_extension_store` (see below).
- **Manage**: `php bin/extensions.php list | validate | enable <id> | disable <id>`. Only a valid manifest can be
  enabled. Installing a folder changes nothing until it is enabled.
- **Trust**: an enabled extension runs inside the server's PHP process.

## Settings (API 1.4)

`ExtensionSettings` and `SettingsInvalidException` are the single place that checks, reads, saves, migrates and lays
out every extension's settings, shared by the Web UI **Server Plugins** page (`window.SynthPluginSettings`) and the
in-game **Plugins** window. Declare settings once in `extension.json` — do not embed a duplicate settings form inside a
`web/` page.

Each key in `settings` is lowercase `snake_case` (at most 64 characters) and declares:

| Field | Rules |
| --- | --- |
| `type` | `string`, `text`, `integer`, `number`, `boolean`, `enum`, `llm_connector`, `decision_connector`, `tts_connector`, `stt_connector`, `vision_connector` or `secret`. |
| `default` | Required, matching `type`. Connector settings use `0` for Global Default. `secret` must default to `""`. |
| `label` | Optional, 1–60 characters in Title Case (defaults to the key in Title Case). |
| `description` | Optional, 1–300 characters. |
| `group` | Optional form section title, 1–40 characters in Title Case (default `General`). Sections follow first-declared order. |
| `min`, `max`, `step` | For `integer` and `number` only; `min <= max`, `step > 0`. `step` guides form controls and is not enforced on save. |
| `max_length` | For `string` (default 500), `text` (default 8000) and `secret` (default 4096): integer `1..8000`. |
| `options`, `option_labels` | For `enum` only: 1–200 unique strings (at most 40 characters); optional labels (at most 60 characters) keyed by option value. |
| `visible_if` | `{"setting": "<name>", "equals": <value>}` or `{"setting": "<name>", "in": [<values>]}` referencing another `boolean` or `enum` setting with no `visible_if` of its own. An in-game setting cannot depend on an `ingame: false` setting. |
| `ingame` | Boolean, default `true`. `false` omits the setting from `?for=game` forms only. |
| `renamed_from` | List of 1–8 undeclared old `snake_case` names (no collisions across settings). Old saved values migrate once when they fit; undeclared saved keys are dropped on migration. |

### Secrets, resets, validation and `SettingsChanged`

- **Reading in PHP**: Call `$context->setting('<name>')` (`ExtensionContext`) to read the effective stored value (after
  `renamed_from` migration, falling back to the manifest `default`). Undeclared names return `null`.
- **Write-only secrets**: `secret` settings are never returned in `ExtensionSettings::form()` (`value: null`, `is_set: bool`),
  are omitted from `?fields=sync` (`syncSnapshot()`), and have their values stripped from `old` and `new` in
  `plugin.settings.changed` (the secret's key name still appears in `changed`). Sending a non-empty string replaces the
  stored secret, sending `null` clears it, and omitting the key keeps the existing stored secret untouched.
- **Reset to default & per-field errors**: `PATCH /api/v1/extensions/{id}/settings?for=web|game` accepts a partial JSON
  object (`null` resets a setting to its declared default or clears a secret). Invalid patches throw
  `SettingsInvalidException`, write nothing, and return HTTP `400` with per-field messages in `fields`.
- **Title Case guidance**: Keep `label` and `group` strings in Title Case. `php bin/extensions.php validate` prints
  non-fatal Title Case warnings from `ExtensionSettings::labelWarnings()` and exits `0` when only warnings are present.
- **Change notifications (`SettingsChanged`)**: `ExtensionManager::saveSettings()` persists the patch, fires the
  owner-only inline `plugin.settings.changed` hook (`changed`, non-secret `old`/`new`), and publishes a best-effort
  `extensions.settings_changed` wake hint (`NotifyHint`) so in-game `ingame_page` views and the game client refresh
  settings live. On two-machine LAN setups, settings writes require `X-Synth-Request: plugins` and pass the same-origin
  browser guard while allowing game-host calls.

Optional top-level manifest fields in API 1.4:

- `ingame_page`: relative path to an `.html`/`.htm` file confined inside `ingame/`.
- `image`: relative path to a `.png`, `.jpg`, `.jpeg`, `.webp` or `.gif` file confined inside `assets/` (at most 1 MiB).
- `page`: object `{title, url?, icon?, frame?}` confined inside `web/`.

## Hooks (API 1.4)

API 1.1 added the hooks marked 1.1, API 1.2 the committed-change events, API 1.3 [automations](#automations-api-13),
and API 1.4 the unified settings form, `ingame_page`/`image`/`page`, and the owner-only `plugin.settings.changed`
event. Existing `^1.0`..`^1.3` manifests continue to load unchanged. Filters get
a payload array and return one. Every result is checked by `HookResults`: a result that breaks its hook's rule is discarded,
counted as an extension failure, and the value continues unchanged. Events only observe.

| Hook | Kind | Fires | Payload and what a filter may change |
| --- | --- | --- | --- |
| `app.boot` (1.1) | event, inline | `api/index.php` before routing, and `bin/worker.php` | `entry_point` (`api`, `worker`). |
| `api.request` (1.1) | filter | `api/index.php`, before any route | `method`, `route`, `respond`. May set `respond` to `{status: 100-599, body: object}` to answer instead of routing; nothing else changes. The request body is not exposed (use `game.event.received`). |
| `api.response` (1.1) | filter | after a JSON route answered; buffered only when an extension listens; not for `dialogue/request`, `user/input`, `npc/add`, `ext/*` or non-JSON answers | `method`, `route`, `status`, `body`. May change `status` (200-599) and `body` (object, 1 MB). |
| `game.event.received` (1.1) | filter | `synth_decode_wire_event()`, before the closed-contract validation | `event`. The result goes through the same validation as a client event (an invalid change answers 422). `request_id`, `session_id`, `turn_id`, `type`, `schema`, `protocol_version` and `generation` cannot change, and an event cannot be dropped. |
| `dialogue.request.received` (1.1) | filter | `DialogueManager::admit`, after admission | `request_id`, `character_key`, `npc_name`, `player_name`, `text`. May change `text` (1 to 2,000 characters). |
| `dialogue.listener.resolved` (1.1) | filter | `parseDialogueListenerNames()`, the legacy pipeline's split of the model's `listener` field | `listener`, `listeners`. May change `listeners` (up to 12 names of up to 100 characters). |
| `dialogue.context.sections` | filter | `TurnCallBuilder::build` and `DialogueManager::run` | context (`character_key`, `npc_name`, `player_name`, `world`) + `sections`. Each name maps to `['after' => core key, 'lines' => list<string>]`. See `PromptSections::ANCHORS`. Core names are reserved. |
| `dialogue.prompt.messages` | filter | after message assembly | context + `messages` (checked chat, tool call and tool result messages). |
| `dialogue.response.schema` (1.1) | filter | `synthApplyJsonTemplateHooks()`, the legacy JSON answer format | `fields` (name => description). May add up to 8 snake_case fields; existing ones cannot change. |
| `dialogue.reply.parsed` (1.1) | filter | `DialogueManager::run`, once per parsed line, before it is recorded, voiced and sent | `request_id`, `character_key`, `npc_name`, `line_index`, `text`. May change `text` (up to 1,000 characters); empty drops the line. |
| `tts.text` (1.1) | filter | `SpeechManager::speak`, before a line is queued for synthesis | `character_key`, `line_id`, `text`. Changes what is voiced, not the line shown (non-empty, up to 1,000 characters). |
| `save.created` (1.1) | event, inline | `SaveState::created` | `playthrough_id`, `session_id`, `generation`. |
| `save.loaded` (1.1) | event, inline | after the `init` event is committed (the game announced a loaded save) | `session_id`, `generation`. |
| `plugin.settings.changed` (1.4) | event, inline, owner-only | `ExtensionManager::saveSettings()`, only to the owning enabled extension after its new values are persisted | `changed` (list of changed keys in manifest order, including secret names), `old` and `new` (maps of non-secret changed values only). |
| `game.context.received` | event, deferrable | `synth_protocol_claim_request` after a `context` event is committed | `session_id`, `snapshot_sequence`, `world`. |
| `dialogue.reply.completed` | event, deferrable | `TurnResponse::emit` and `DialogueManager::run`, once after a successful model reply with delivered lines from the addressed NPC. Replay, cancellation and partial failure do not publish. | `request_id`, `character_key`, `npc_name`, `player_name`, `lines`, `world`. |
| `playthrough.started` | event, deferrable | first committed context for a playthrough across sessions and generations | `playthrough_id`, `gamets` (zero if unavailable) |
| `game.event.recorded` | event, deferrable | each stored v2 observation in the admitted context, in history order | `event_id` (context event row), `playthrough_id`, `event_type`, `gamets`, `characters_present` (names), `payload` (`data`, `location`) |
| `npc.registered` | event, deferrable | a runtime actor registration commits a new character | `playthrough_id`, `runtime_actor_id`, `actor_ref` |
| `core.action.completed` | event, deferrable | first bound public game receipt or owned server task receipt on player text or audio input | `playthrough_id`, `action_id`, `action`, `outcome` |
| `npc.saved` | event, deferrable | dashboard NPC patch or diary settings edit changed the stored row | `playthrough_id` (null for shared), `npc_id` |
| `diary.published` | event, deferrable | new native diary result | `playthrough_id`, `id` (history event) |
| `memory.recorded` | event, deferrable | each stored conversation summary or narrative | `playthrough_id`, `kind` (`summary` or `narrative`), `id` (summary row or narrative history event) |
| `npc.plan.finished` | event, deferrable | one errand run ends, including a recurring cycle | `playthrough_id`, `plan_id` (opaque run ID), `status` (finished, interrupted or cancelled) |

Each start, arm or rearm stores a fresh plan ID. A recurring completion reports the previous ID.
Observers never advance an errand. Deduplicate retries by playthrough and plan ID.

A completed receipt can report refusal, cancellation, failure or expiry. Check `outcome` for `applied`.
Private narrator actions, unissued proposals and preflight refusals are excluded. The five change
events carry no dialogue, arguments, names, diary text or edited values.
Treat IDs as scoped references. Recheck visibility in the intended save before using an ID.
A shared NPC edit belongs to no particular save. Restoring or copying rows emits no change events.

Only `Hooks::DEFERRABLE` events use the optional queue. Stored changes are announced after commit.
Replays skip dispatch. The recorded hook covers the context observation types used to finish the history
frontier, including observed dialogue. It excludes later turn writes and private metadata. An existing
binding or re-adoption never announces a new NPC. Delivery is best effort, with no historical backfill.

An extension lists every hook it uses in `hooks`; registering an unlisted hook stops it from loading.

Ordinary dialogue places escaped XML sections by key, including when the core uses Markdown.
Standard history groups the character and other sections into user messages before history.
Compact history puts inventory and character notes before history and live sections after it.
Without history the compact system message stays whole. Empty anchors retain their positions.
The existing list of strings used by `talk-awareness` goes last. Replacing a contribution moves
it to the end and an empty list removes it. A malformed entry or an anchor used as a name
rejects the handler. Other reserved names are skipped individually, including `history_timestamps`
while History Time Labels is enabled. Short dialogue puts contributions in registration order
in a separate background message before the final turn.

Message filters can edit chat text. Existing function calls and their results must pass through
unchanged and adjacent. Filters cannot add their own calls, receipts or provider fields.

## Isolation

- The dialogue builders skip prompt filters without enabled listeners and log hook failures.
- A handler that throws, or a filter returning an invalid value, is logged and skipped; the value continues
  unchanged and other extensions still run. A load failure disables only that extension (`failures()`).
- Successful handlers over 50 ms log their duration, including queued handlers.
- Each filter or inline event handler that takes more than 500 ms counts as one failure.
  The check runs after the callback returns. A valid result still applies, even on the fifth failure.
  A slow handler that throws or returns invalid data counts only once. Queued delivery is exempt.
  Move blocking work to a worker or use a deferrable event with queueing enabled.
- **Auto-disable**: every failure (throwing handler, invalid filter result, load failure) is counted per extension
  in `conf/extensions.json` (`failures`). A timely success resets the count. At `FAILURE_LIMIT` (5) consecutive
  failures the extension is removed from `enabled` and recorded in `auto_disabled`; an explicit `enable` clears
  both. The state file is only written when a count changes.
- To uninstall, run `php bin/extensions.php disable <id>` and then `php bin/extensions.php uninstall <id>`.
  This hides the package from discovery and clears its failure history. Settings stay unless you append
  `--delete-settings` to uninstall, which also deletes the extension's scripts and triggers. The host keeps package files, queued files, store, tables, migration
  history and backups. No uninstall code runs. Explicit `enable <id>` restores discovery after validation.
  Drain old queued events while disabled before enabling again if they should be discarded.

## Management

- **Dashboard** — Open `/ui/configuration?tab=serverplugins` to enable, disable, scan, and configure installed
  extensions. Every extension with settings mounts `window.SynthPluginSettings` lazily in its card.
- **Extension state & sync** — `GET /api/v1/extensions` lists extensions (`?fields=summary` returns rich plugin
  summaries; `?fields=sync` returns summaries, status map, and non-secret effective settings for the game).
  `POST /api/v1/extensions/scan`, `POST /api/v1/extensions/{id}/enable`, and `POST /api/v1/extensions/{id}/disable`
  use `SameOriginRequest::checkMarker($_SERVER, 'plugins')` (also accepting `edit-api` on enable/disable) so remote
  LAN game PCs can manage extensions while blocking cross-site browser pages. State changes publish a best-effort
  `extensions.settings_changed` wake hint (`NotifyHint`).
- **Unified settings form** — `GET /api/v1/extensions/{id}/settings?for=web|game` returns `{ok, plugin, sections, connectors}`.
  `PATCH /api/v1/extensions/{id}/settings?for=web|game` (64 KiB JSON object, `X-Synth-Request: plugins`) applies a partial
  patch atomically (`null` resets a setting to default or clears a secret), answers `400` with per-field `fields` on
  validation failure without writing, or `200` with the updated form plus `changed`. Settings routes bypass `app.boot`
  and extension hooks in `api/index.php`.
- **Command line** — Run `php bin/extensions.php` from the server root.

## Deferred events and the ExtensionEvents worker

`emit()` runs event handlers inline unless a `DeferredEventSink` is installed, in which case it calls
`defer($extensionId, $hook, $payload)` once per extension. `ExtensionManager::instance()` installs the
file-backed `FileEventQueue` (`data/extensions/events/`, capped at 500 events of 64 KB, a full queue drops the
new event) only when `conf/extensions.json` sets `"deferred_events": true`, because nothing delivers events
unless the worker runs: `php bin/worker.php extension-events` (or the supervisor). The worker claims events,
calls `ExtensionManager::deliver()`, and drops events whose extension was disabled meanwhile. Events are
best-effort and consumed once; the default stays inline delivery.

## Routes, workers, store and tables

An extension declares what it adds in its manifest: `permissions` (`http.routes`, `storage.tables`, `automations`) and `provides`
(`routes`: `["GET notes/{name}"]`, `workers`: `["sync"]`). Registering something undeclared stops the extension from loading.

- **Routes**: `$registrar->route('GET', 'notes/{name}', $handler)` answers `/api/v1/ext/<id>/notes/<name>`
  (`api/v1/ext.php`). The id must be an enabled extension in `conf/extensions.json` (nothing else is ever loaded), ids and
  segments are plain names, the browser-origin and Host guards of the dashboard routes apply, a body is a JSON object up to
  64 KiB (`api/index.php` limit), and the handler gets an `ExtensionRoute` and returns an array body or `{status, body}`.
  A throwing handler or invalid result answers a generic 500 and counts as a failure (five switch the extension off).
  The route is under the existing `api/v1/**` rule of the request boundary, so no new web path opens.
- **Workers**: `$registrar->worker($worker)` (a `Synth\Workers\WorkerInterface`) runs as `php bin/worker.php <id>:<name>` and
  in the supervisor's general lane (`WorkerRegistry::names()` and `lane('general')` include enabled extensions' declared
  workers, read from manifests without loading them). `GuardedWorker` turns an exception into a failed report and an
  extension failure.
- **Store**: `$context->store()` (`get`, `set`, `delete`, `keys($prefix)`) is `core_extension_store` per extension id (values up to
  1 MB, 1,000 keys). The first use after upgrading imports the old `data/extensions/<id>.json` and renames it `.imported`.
  Without a database session the file store is used.
- **Tables**: `$context->database()` (needs `storage.tables`): `table('notes')` is `ext_<id>_notes`; `fetchAll`, `fetchOne`
  and `execute` take one checked statement with named parameters.
- **Migrations**: `extensions/<id>/migrations/NNNN_name.sql`. `MigrationChecker` allows only table, index and sequence
  statements and row changes, one statement at a time, and every relation must start with `ext_<id>_`; functions, triggers,
  views, schemas, COPY, GRANT, DO, subselects, comma joins, quoted identifiers and other schemas are refused. A refused file
  makes the manifest invalid. Both web enable and `php bin/extensions.php enable <id>` apply pending
  migrations. Use `php bin/extensions.php migrate <id>` to apply them separately. Each file commits
  with its SHA-256 in `core_extension_migration`. If a later file fails, earlier commits remain.
  Changing an applied file causes migration to fail. File-only switches need no database connection.
  Before upgrading existing data, take a [database backup](../DatabaseBackups/README.md).
  Restoring it affects the entire database.

After successful core setup, pause extension work and package changes. Run
`php bin/extensions.php check-migrations` from the server root to compare installed forward SQL
(including disabled extensions) with the current database ledger. JSON keys are extension IDs,
then migration names. An empty name describes the whole extension. Exit zero means only
`matching` or `no_sql` results, including an empty report (`{}`). On any other result or inspection
failure the command exits nonzero. Stay paused and reconcile manually. It runs no extension code
or migrations and cannot verify backups, table ownership or runtime readiness.

## Automations (API 1.3)

An extension with the `automations` permission can add scripts and triggers to Settings → Automations. The script language, the
events and all limits are in [AutomationManager](../AutomationManager/README.md).

### Shipped in files

```json
{"api": "^1.3", "permissions": ["automations"],
 "content": {"scripts": "automations/scripts.json", "triggers": "automations/triggers.json"}}
```

```json
{"scripts": [{"name": "greet", "description": "A greeting.", "params": [{"name": "who", "type": "actor", "default": "Piper Wright"}],
  "program": [{"type": "say", "actor": {"param": "who"}, "mode": "line", "text": "Hello there."}]}]}
```

```json
{"triggers": [{"script": "greet", "event": "sees", "filter": {"npc": "Piper Wright"}, "args": {"who": "Piper Wright"},
  "cooldown_minutes": 60, "once": false}]}
```

- Both files are optional, at most 1 MB, and must lie inside the extension's folder. One problem makes the manifest invalid;
  `php bin/extensions.php validate` lists them all.
- `greet` is stored as `<id>.greet`. A trigger, and a `script_finished` filter, name the extension's own scripts without the id.
- Every playthrough gets each trigger once. If the player switches it off, it stays off. A trigger for an NPC or place this
  playthrough does not know yet is tried again later.
- Changing a trigger in the file replaces it. Removing a script or trigger from the file removes it here too.
- Disabling the extension hides what it added. Enabling it brings the same rows back.

### From PHP

`$context->automations()` returns `ExtensionAutomations`:

| Method | Does |
| --- | --- |
| `saveScript($name, $description, $params, $program)` | Saves or replaces a script it made. It cannot replace a shipped one. |
| `deleteScript($name)` | Deletes a script it made, with its triggers. |
| `addTrigger($event, $filter, $script, $args, $once, $cooldownMinutes)` | Adds a trigger to the loaded playthrough. |
| `editTrigger($triggerId, $args, $once, $cooldownMinutes, $filter)` | Changes a trigger it added; null keeps a value. |
| `removeTrigger($triggerId)` | Removes a trigger it added, or switches off a shipped one. |
| `triggers()` | Lists its triggers; `runtime` marks the added ones. |
| `recordEvent($name, $fields, $actors)` | Records `plugin.<id>.<name>` for `event` triggers. |
| `run($script, $args)`, `stop($scriptId)`, `runs($limit)` | Starts, stops and lists its own runs. |

A refusal throws `InvalidArgumentException` with a plain message. Triggers, events and runs need a loaded save. `run()` asks the
game and can wait for it, so call it from a worker, a route or a queued event. Its runs count toward the 60 starts an hour that
one playthrough allows, and at 60 it refuses.

## Writing an extension

See `extensions/talk-awareness/`: a manifest, an entry class implementing `ExtensionInterface` in namespace
`Synth\Extensions\<Id>\`, and `register()` that attaches handlers with `$registrar->filter()` / `->on()`.

## Server package recovery

Keep the job ID and exact package name. A completed job with a cleanup warning has already installed
the package. Check temporary files separately. Do not upload again to clear the warning.

For `recovery_required`, stop concurrent changes and check the installer has exited. Inspect the job,
reservation, archive, backup and active directory. If migrations finished and the job records the intended
inventory, restore filesystem access and call `$manager->retryInventory($jobId)` on
the manager instance with the original roots and server account. This local method has no dashboard
action. It verifies the reservation, archive, directory identity and files before publishing inventory
or completing an already published job. Verify completion, the version probe and active files.

An abandoned activation, an incomplete rollback, a leftover reservation or a refused retry needs manual
inspection. Keep the evidence intact. Do not remove the reservation or rerun migrations to force progress.
The lock coordinates installers sharing the same state directory. Keep external writers stopped during repair.

## Installed package catalog

The guarded GET `ui/api/plugin_packages.php?action=catalog` returns
`{"ok":true,"items":[{"name":"Demo"}],"truncated":false}`. These are installed packages,
separate from extension discovery. Compare names by ASCII lowercase. Every member of a duplicate
group is omitted. Invalid records are skipped. A missing inventory is empty. An unreadable inventory
or record returns 503 with `{"ok":false,"error":"Package catalog unavailable."}`. Other methods
return 405. The existing management guard runs first.

The first 500 unique names in case-insensitive order are returned. More results set `truncated`.
Scanning stops at 1,024 directory entries, 1 MiB per record or 8 MiB total (plus overflow probes).
An incomplete scan returns **no items** with `truncated: true` because unseen records could collide.

## Future LLM service timeout contract

`ExtensionContext` does not expose an `llm()` service yet. When a non-streaming extension LLM helper
(for example `llm()->chat()`) is added, its per-read socket timeout must match its total request
timeout (`readTimeout === totalTimeout === 120` seconds). Non-streaming completions emit no response
bytes until the full reply is complete, so inheriting a shorter read timeout (such as 30 or 60
seconds) cuts off long replies on slower local or reasoning models prematurely.
