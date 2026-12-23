# ConfigManager

## Single Model Mode

Single Model Mode is a global switch, off by default. Settings → Global Connectors and Quickstart share it.
Each named endpoint and model has one generation slot. Combat, player input and ongoing conversations get priority
over queued tools, ambient captures and repeatable work. A busy slot never selects a backup. Waits use the caller's
existing timeout. A dispatched diary with an unknown outcome stops until reviewed. Relationships retain their retry cap.

Unassigned summaries, recollections, profile generation and Director tasks can use Standard. This can incur provider
charges. Check saved assignments before enabling it. Decision Model and Small Tasks Model retain their own routing
and feature switches. PipVision still requires a vision connector. Unnamed vision endpoints have no shared model identity.

`CONVERSATIONS_REPLIES_AT_ONCE` (Settings → Conversations, 2 by default) at 1 gives dialogue replies one shared slot over
every model, with the same priorities and waits. Workers and page tools are outside it. Single Model Mode replaces it.

## Runtime lane

`GET /api/v1/edit/config` also returns `runtime_lane` (`flat`, `vr` or null), the lane of the most recently updated
active game session, and `vr_unavailable` (`RuntimeLaneSettings::VR_UNAVAILABLE`). While VR is connected the Settings
page shows those settings greyed out and marked Flat Only. Their saved values are kept for flat play. When a VR lane
opens one of those features, remove its keys from the list.

## Known NPCs

The flat menu sends literal searches to `POST /api/v1/settings/known` with the current
context receipt. Each page contains up to six placements from the loaded playthrough.
A dialogue-linked profile can qualify without a placement registration. Conflicting
bindings, runtime actors, the player and the Narrator are excluded.

The optional profile filter lists distinct assignments across eligible placements before
search or paging. An unassigned NPC appears under All even if a default profile exists.
The v2 detail check binds the selected filter and each returned assignment to the page.

`NativeKnown` checks the load and ordered page twice using independent read-only snapshots.
Detail repeats the lookup and checks the selected placement against that page. Refresh
after a change. A selection confirms recorded identity only. It confers no edit rights
and gives no evidence that the NPC is nearby.

**Edit on the web** uses the separately guarded NPC dashboard. The browser receives the
playthrough, plugin and six-digit local placement ID. The dashboard resolves a unique linked
row before redirecting. No session, selection handle or page witness goes in the link.

## In-game NPC editor

Settings > NPCs opens CHIM 4's NPC editor for a Known NPC or a wheel group member. Its Roleplay
and Details tabs edit ten text columns through `NativeNpcEditor` on the profiles route (see
`docs/PROTOCOL.md#flat-npc-editor`). The placement is resolved by `Npc::editorIdForActor`, as the
web handoff does. A save is the web NPC editor's PATCH (`CommittedEvents::editNpc` around
`EntityEditor::update`), with a revision check inside that locked transaction because the in-game
editor keeps its read open. Gender, race, base and reference IDs, goals, the profile assignment and
every other column stay on the web NPC editor.

## In-game NPC editor tabs

`NativeNpcTabs` adds the Relationships and Schedules tabs (`docs/PROTOCOL.md#flat-npc-editor-tabs`). The
picker lists the playthrough's non-player characters, eight a page. A pair save is the web editor's PUT:
the same validation, compare-and-set revision and private notes left as stored. Schedules are read-only;
edits stay on the web. Actions run in the game after Settings closes, as the web editor's moves do.

## In-game NPC editor History

The History tab pages the NPC's events (`NpcRecentHistory`) and adds editor notes through `NpcEditorEvent`, owner only.
The type filter only filters the loaded page, as in CHIM 4. Deleting a note stays on the web.

## Follower profile

`FOLLOWER_PROFILE_ID` (general scope, global only, default 0 = None) names one profile. While an NPC is in the
current traveling party (`synthIsActorInCurrentTravelingParty`, read from the latest `CurrentParty` conf row),
`TurnProfileLoader::ordinaryProfile()` uses that profile for the turn instead of the NPC's own. The NPC's own
metadata and fields are applied afterwards, so they still win, including for locked NPCs. Nothing is written to
the NPC. The Narrator and narrator lanes never use it. Saving refuses an id with no `core_profiles` row. Each use
logs `[follower_profile] applied <npc> profile <id>`.

Known limits: these readers still use the NPC's assigned `profile_id` directly and ignore the follower profile:
`core/dbmanager/dao/DirectorSceneDao.php` (director scene cast), `core/dbmanager/dao/CharacterDao.php`
(registered NPC model preview) and `managers/CharacterManager/FillerVoices.php` (filler voice tickets). Party
membership is only as fresh as the last party update the game sent.

## Name catalog

GET /api/v1/names/catalog?kind=profile&q=Jo or use kind=npc. Send one literal kind and
one form-encoded q in either order, without other fields or a body. Use 2–64 Unicode
code points after trimming whitespace, at most 256 decoded bytes before trimming and
800 bytes on the wire for the query string. Controls and malformed UTF-8 are invalid.

Each guarded read returns only {"items":[{"id":7,"label":"Jo"}]} with up to six literal
case-insensitive substring matches ordered by lowercased label then ID. Profiles use
the first 500 rows by ID before filtering. NPCs use the editor primary key across pages.
Keep the request kind with the results. Display labels as text and distinguish equal
names by ID. Never select a target by label. HEAD has no body.

## Connector catalog

GET /api/v1/connectors/catalog?kind=llm-connector accepts exactly one of llm-connector,
tts-connector, stt-connector or itt-connector. The management guard applies. The response
contains items (positive integer id and string label) and truncated. Null labels become
empty strings. Sort for display only after reading the first 500 by ascending ID.

## Common favorites

The dashboard reads and changes one star at a time through settings/favorites. The ordered
meta row ui.favorite_settings contains IDs only. Missing uses CHIM 4's default stars. Empty stays
empty. Unknown stored IDs keep their places and count against the 60-entry and 3840-byte limits.
Reload on conflict. Save All and presets do not write this preference.
FavoriteSettings::PAGE_ROWS names the starred rows that save elsewhere: the Narrator's stage-direction fields and the
default profile's NPC Voice. settings.js starKey() makes the same IDs. The PLAYER_ rows are edited on the Player page, so
Common links to them.

FavoriteSettings::flat projects the eight switch positions. Its revision includes hidden entries.
Only call setFlat after verifying native edit authority and locking the session and switches in
the same transaction. The preference revision alone confers no authority.

### Flat Common edits

Drain incompatible workers first. Require the exact installed migration list, including
`Version20261229190000`, and valid grant storage. Both star operations pin the migration
inside the transaction. The 1024-byte direct native POST runs before extension hooks.
Offer a receipt prefixed with `independent-v1:` only on an opted-in editable Globals read with positions, the registered
POST route, handler file and ready storage. A Common read requires the offer bound to the switch edit.
A read or successful change rotates the favorite nonce. A change
requires that receipt, the current switch edit and the full preference revision, including hidden
keys. Read again before another change. A lost reply can hide a commit.

### Receipt revocation

Withdrawal can refuse a change with 409 yet allow the same packet when readiness returns.
Removing the route or bootstrapping an already recorded 58 also leaves receipts intact.

1. Close admission everywhere. Stop retries, drain queued and active reads and writes, then
   retire cached handlers. A delayed read can issue another receipt. For route rollback remove
   the route and retain the current schema, including the receipt column from 58.
   Never fall back to an enabled older handler.
2. While closed, use the table owner to revoke only favorite receipts. The lock can briefly
   block editable Globals requests.

   ```sql
   BEGIN;
   SET LOCAL lock_timeout = '5s';
   LOCK TABLE public.core_native_globals_edit IN EXCLUSIVE MODE;
   UPDATE public.core_native_globals_edit SET favorite_nonce = NULL WHERE favorite_nonce IS NOT NULL;
   COMMIT;
   ```

3. From a separate connection after commit, require zero from
   `SELECT count(*) FROM public.core_native_globals_edit WHERE favorite_nonce IS NOT NULL`.
   Check stored preferences separately. Stay closed on timeout, uncertainty or a nonzero count.
4. Repeat after restore and before readmitting a compatible workers. Require fresh issuance.
   For schema rollback follow [Native Globals receipts](../../docs/SCHEMA-MIGRATIONS.md#native-globals-receipts).
   Clean upgrades and downgrades do not establish safety for arbitrary schema drift.

## Flat Global Settings

Native settings routes accept direct local POST requests from the flat v2 menu. They require
`control.menu`, `menu.profile_scene.v1`, an idle session and the latest completed player context.
The server checks ownership before and after reading. These routes reject arbitrary keys.

- `settings/globals` reads eight Background Life switches and the fixed Chat and Context settings in
  `NativeGlobals::SETTINGS` (web Settings page keys and ranges). The display revision covers their values.
  Globals negotiates edits with `X-Synth-Request: edit-api`, management and same-origin
  checks, editable definitions and the latest completed init. The separate edit revision binds
  the opening, publication and stored state. A save compares it under lock and writes changed
  values together through `ConfigManager::setEditable`. On success the server returns the resulting values and a new edit revision.
  Each successful editable read or save replaces the session nonce in `core_native_globals_edit`.
  This invalidates older edits, including requests still in transit. A display-only read leaves the
  nonce unchanged. After an uncertain save, obtain a new editable snapshot before editing again.
- `settings/profiles` accepts [model selections](../../docs/PROTOCOL.md#flat-model-selection) only
  on the marked management path. `NativeModels` projects labels and validates choices.
  The default profile inspection remains read-only outside the memory fixture. It resolves the unique placed target from the context and
  lists up to 256 slotted profiles plus the current assignment or default if unslotted.
  It exposes connector presence and a backup count without returning connector records.

The [Profiles fixture](../../docs/PROTOCOL.md#flat-profiles-edit-fixture) locks the current
assignment and its slotted profile. Eligibility requires object metadata with the flag absent,
a boolean, numeric 0 or 1, or string "0" or "1". A changed value writes string "1" for on
or removes the key for off. Other metadata, model selection, assignment and NPC overrides
stay untouched. All NPCs sharing the profile inherit the change unless overridden.

## Storage

The one door to stored settings (`public.core_config_setting`), built on `ConfigSettingDao` (`core/dbmanager/dao`). Design:
[docs/CONFIG-SCOPES.md](../../docs/CONFIG-SCOPES.md).

| Class | Role |
|---|---|
| `ConfigManager` | Reads and writes the five storage scopes (`general`, `conf`, `player`, `narrator`, `meta`); validates writes to declared general settings; explains where an effective value comes from. |
| `RuntimeConfig` | The runtime projection: effective settings and per-request values under their legacy names, behind the `Synth\Bootstrap` accessors (`config`, `set`, `ref`, ...). `Bootstrap::runtime()` loads it and writes no `$GLOBALS`; a plain variable that a legacy file creates at global scope stays the live value of its name while it exists. |
| `ConfigFile` | Reads the optional `config/config.inc.php` (template `config/config.inc.tmpl.php`) and names its values as the legacy `SYNTH_DB_*` variables. |

```php
$config = ConfigManager::shared();                 // booted DAO, else the legacy `Bootstrap::db()` session
$config->get('conf', 'synth_mode', 'STANDARD');    // raw text of any scope
$config->set('player', 'tts_connector_id', 3);     // any scope; booleans and arrays are stored as text
$config->setEditable('CONTEXT_HISTORY', '40');     // declared general setting only; throws InvalidArgumentException
$config->explain('CONTEXT_HISTORY', $profile, $npc); // value + source: npc | profile | global | default
```

- `definitions()` come from `conf/conf_schema.json` (secrets, `SYNTH_DB_*` and `DBDRIVER` excluded). A setting is global-only
  when it is in `synthGetGlobalOnlySettingIds()` or its schema says `scope: global`.
- An override counts by presence (`false`, `0` and `''` are real values); `null` means inherit.
- `lib/settings.php` (`synthGetGeneralSetting*`, `synthSetGeneralSetting`) are thin hooks over this class; new code calls the
  manager.
- `/api/v1/edit/config` is the HTTP face: see `api/v1/editing/index.php`.

Not built yet (from the design): the dotted-key registry, `getForCharacter()`, `$expected` stale-write tokens. The design's
`applyToGlobals()` is `RuntimeConfig`: the loaders in `lib/settings.php` and the connector/profile classes write into it.
