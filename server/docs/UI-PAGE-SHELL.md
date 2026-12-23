# UI page shell and navigation

Every SYNTH Configuration, Roleplay, Diaries and Control Panel page shares one
shell: the SYNTH top bar, the row of the page's own menu, 10% frame gutters and
one compact header bar. Home is the only exception: it keeps its own dashboard
hero inside the gutters.

## Saved playthrough pages

Browse 25 saves at a time. Home sorts by creation date and Control by last game time.
Refresh reads the current page. Retry repeats the failed page request.

## Event Log recovery

Refresh clears stale selections. Retry preserves filters and reads the last valid page when
removals leave the requested page empty.

## Event Log auto refresh

Auto refresh uses the existing Event Log filters and hidden types. It starts only on request.
Selection, edits and Undo stay unavailable during monitoring, including while paused.

## Prompt bookmarks and recovery

Choosing a prompt updates the prompt query parameter without adding a history entry.
Opening the first row automatically leaves the address unchanged.

## Navigation: `ui/nav.php`

`ui/nav.php` holds every tab list (`settings`, `hub`, `control`, `roleplay`,
`diaries`) and the top menus in chevo's shape (`menus`): Playthrough, Diaries
(a top-level menu by owner decision), World (Characters; Places & Lore),
Settings (Settings; AI & Voice) and Control Panel (Diagnostics; Monitoring;
Data & Tools). The menus only regroup the lists' items by key (`$pick`); the
lists stay the legacy hubs' own tab rows. It is include-only. The Slim/Twig
dashboard reads it through `ui/public/navigation.php` as the Twig global `nav`
(`ui/templates/components/top-nav.twig` and `synth-nav.twig`). R13d deleted the
classic shell (`ui/tmpl/head.html`, `navbar.php`, `nav_bridge.php`) that drew the
same bar in PHP.

Each tab's `href` is its current URL below `/ui`. `page` names the script the
tab shows, so a page opened on its own still marks its menu and tab; `default`
is the tab a section opens without `?tab=`; a menu's `also` lists pages without
a tab of their own; `route` marks a tab ported to the Slim/Twig dashboard (its
`href` is the Slim URL). A tab without `route` links its classic page directly.
No filename list lives anywhere else. Add a tab here once.

## Slim/Twig pages (R11 foundation)

The SYNTH counterpart of chevo's `ui/public/index.php`, `ui/assets/lib` and
`ui/assets/css`:

- **Routes and page tables** (`ui/public/index.php`): `/configuration?tab=`
  (`$configurationPages`), `/?section=home|roleplay|control&tab=`
  (`$sectionPages`), `/tts-studio` (`$studioPage`) and `/entity/{entity}` (a
  read-only record browser for any generic edit API entity). An entry names its
  template, the menu and tab it marks, `no_store` and an optional named
  `loader` (`$dataLoaders`). A tab with no page answers 302 to its classic
  page, and an unknown tab to the section's default page. The bare `/ui/` is
  Home (R13). `/database-manager` (the old Database Manager link) opens the
  Database page (P44).
- **Legacy redirects** (`ui/public/legacy-redirects.php`): one table of old
  URLs that now open a Slim page, read as `$legacyRedirect` through
  `synth_legacy_redirect()` (`ui/public/navigation.php`). The scripts R13 and
  R13d retired are sent to the Slim app by `.htaccess`, which answers them from
  the table (404 when no rule matches). Each port adds its rows.
- **Templates**: a page extends `layouts/page.twig` and sets `page.key`, which
  becomes `data-page` on the root next to `data-ui-base`, `data-api-base`
  (`/api/v1/edit`) and `data-api-root` (`/api/v1`).
- **Script**: one `SynthUi.page(key, ctx => …)` module per page
  (`ui/assets/lib/README.md`); the module fetches its data from `/api/v1`.
  Writes to the edit API carry `X-Synth-Request: edit-api`
  (`{purpose: SynthUi.api.EDIT}`).
- **Styles**: `ui/assets/css/tokens.css` (all `--synth-*` tokens, including the
  space, radius and font steps; `synth-theme.css` imports it), then
  `ui/assets/app.css` (36px controls, buttons, tables, dialogs, callouts, pills
  and the toast; Slim pages only), the page's own CSS, then `page-shell.css`.
- **Check**: `node tools/ui-browser-check.mjs --base <dev server> <routes…>`
  loads each route at 1920px and 390px and fails on console errors, failed
  loads, sideways scroll, unfolded menus at 1000px and below, or menus that move
  between routes.

The first page on this pattern is System Health
(`/ui/?section=control&tab=health`); `ui/system_health.php` and
`control_panel.php?tab=health` answer 302 there. P33a added the read-only
Control Panel views on the same pattern: Request Logs, Response Queue, Cost
Breakdown, Audio & Image Cache, Relationship Logs and World Knowledge Audit
(`?section=control&tab=requests|responses|audit|cache|rellogs|worldknowledgeaudit`,
styles in `ui/assets/control.css`, data from `/api/v1/control/*` and the edit
API). R13 retired the read-only classic scripts; R13d moved Clear audit log (Request
Logs) and Clean up requests (Relationship Logs) into the page headers
(`managers/ServerLogs/RequestAuditCleanup`, `POST /api/v1/control/request-audit/*`)
and deleted `ui/request_logs.php` and `ui/relationship_logs.php`.

P34 added Server Logs (`?section=control&tab=srvlogs`, `control-server-logs.twig`, `assets/server-logs.js`, data
from `/api/v1/control/server-logs`), with the Diagnose assistant beside the timeline. It is the Control Panel's
default tab; `control_panel.php?tab=srvlogs` answers 302 there, as does the retired `ui/server_logs.php`.

Settings > Quickstart (R13d) is `/ui/quickstart` (`quickstart.twig`, `assets/quickstart.js`, `managers/Setup/README.md`):
the OpenRouter and Deepgram keys (write-only; a blank field keeps the saved key), the TTS and STT services, Player2 for every
LLM and the local model's Test and Apply, over `/api/v1/setup/*` (edit API write gate and session token). Only Test, Apply and
the MiniMe check reach another service. `/ui/setup` (`setup.twig`) is the static guidance that classic pages open when PHP has
no PostgreSQL extension. They replaced `ui/quickstart.php`, `ui/local_llm_quickstart.php`, `ui/synth_setup.php` and
`ui/api/local_llm_setup.php` (302 to the new pages).

Control Panel > Data & Tools > Image Gallery (R13d) is `/ui/?section=control&tab=gallery` (`control-gallery.twig`,
`assets/gallery.js`, `managers/ImageGallery/README.md`): the gallery's pictures and videos, Upload (JPEG or PNG, checked by
content, at most 20 MB), Delete and the Reimagine tools (GPT, Replicate, OpenRouter; one paid provider call per press). It
replaced `ui/image_gallery.php` and the `ui/cmd/gallery_*` scripts. R13e brought back Animate (`POST /api/v1/gallery/animate`):
a short MP4 of the picture through OpenRouter and Replicate, only on a confirmed press.

Control Panel > Data & Tools > Database (P44) is `/ui/?section=control&tab=database` (`control-database.twig`,
`assets/database.js`, `assets/database.css` on top of `control.css`), over `/api/v1/edit/database`
(`managers/DatabaseBackups/README.md`): backups (make, list, download, delete), restore, a size report with VACUUM
(ANALYZE), and the game-data reset. Delete, restore and reset ask for a typed confirmation; restore and reset are refused
while a game session is live and make a safety backup first. It replaces the Database Manager tab (the DwemerDistro
dashboard's page): `/database-manager` and `control_panel.php?tab=dbmgr` answer 302 there. Playthrough copies stay with the paused legacy snapshots.

Settings > AI & Voice followed (P36): `/ui/configuration?tab=llm|ttscfg|sttcfg|pipvision` is one connector
workbench (`connectors.twig`, `assets/connectors.js`) and `/ui/configuration?tab=keys` the API Keys page
(`keys.twig`, `assets/keys.js`). Their Configuration hub tabs (`core/config_hub.php?tab=…`) answer 302 there; the
classic connector and key pages were retired in R13b: Test opens the kind's test tool (`ui/core/tests/llmtest.php`,
`ui/tests/tts-test.php`, `stt-test.php`, `itt-test.php`) in a dialog, Clone starts a draft from a saved connector, Models
lists an OpenRouter or Groq endpoint's models as suggestions, STT keeps Google Free STT (`ui/addons/pmstt`), and API Keys
tests an OpenRouter or OpenAI key through `ui/core/tests/apikey_test.php` (the `apiKeyTestToken` loader gives the page
that tool's session token). Every one of them reaches a provider only when pressed. The test dialogs share
`.synth-test-modal` (`app.css`).

Home and Player followed (P40). Home is `/ui/?section=home` (`home.twig`, `assets/home.js`), the section page with
no tab; the top bar's brand and Home item open it, and the classic `ui/home.php` answers 302 to it since R13d. R13e brought back its word cloud of
recent dialogue and its Fallout stats (both in `GET /api/v1/home/summary`); audience control stays retired. It loads saved data and cheap checks only; Test LLM runs the Profiles page's connector test of the
default NPC profile's Standard LLM, and only when pressed. Player is `/ui/configuration?tab=player` (`player.twig`,
`assets/player.js`, both pages styled by `assets/home.css`); its hub tab answers 302 there.
R13c added the player voice (TTS connector, voice ID, ElevenLabs overrides, saved with the background; Preview over
`POST /api/v1/tts/studio`), AI Generate of the speech style (`POST /api/v1/player/speech-style`, the edit API write gate and the
session token; `ui/cmd/action_player_generate_speech_style.php` is no longer web-reachable on its own) and Stats & Inventory
(stats, survival, equipment, skills, inventory as the game last reported them), and deleted `ui/core/player_management.php`. Data: `GET /api/v1/home/summary`,
`GET /api/v1/player/summary`, `PATCH /api/v1/player/background` and the read-only edit API.

The library pages followed (P38): `/ui/configuration?tab=npcbio|items|worldknowledge` (NPC Biographies, Descriptions,
World Knowledge) share `layouts/library.twig`, `assets/library.css` and `SynthUi.library` (`assets/lib/library.js`,
loaded by that layout only): one list of stock and your rows with a Source column, letter and source filters, search,
a pager and an edit dialog. Biographies and Descriptions read and write the edit API entities directly (stock rows are
the read-only `npc-biography-template` and `item-description`); World Knowledge reads `worldknowledge-article` and writes
through `/api/v1/edit/worldknowledge-library`. Their Configuration hub tabs answer 302 there. R13c moved the CSV tools onto
each page's Batch card (`managers/LibraryManager/LibraryCsv`, `/api/v1/library/{kind}/…`): Import CSV, Example CSV, Export
yours, Delete all of yours (typed words) and, for World Knowledge, Sync stock catalog; the classic `npc_upload.php`,
`description_upload.php`, `worldknowledge_upload.php` and `worldknowledge_reset.php` were deleted and answer 302 to their page. Biographies and Descriptions
also import and export JSON, and `?view=deleted` lists Recently Deleted, whose only row action is Restore (WP20).

World > Places & Lore > Locations (P41) is `/ui/configuration?tab=locations` (`locations.twig`, `assets/locations.js`,
`assets/locations.css` on top of `control.css`), reading `/api/v1/locations/catalog`. It has no legacy page; its
Configuration hub tab answers 302 there. It is read-only (see [LOCATION-CATALOG.md](LOCATION-CATALOG.md)).
Details follows the playthrough shown in the list. Refresh rereads the current page with its applied filters.
It keeps unsent filter edits and does not request a new export from the game.

World > Places & Lore > Action Catalog (P42) is `/ui/configuration?tab=actioncatalog` (`action-catalog.twig`,
`assets/action-catalog.js`, data from `GET /api/v1/edit/action-catalog[/actor]`). Since R13c it is also the Action Editor
(see R13b below).

World > Characters > SYNTH NPCs (P39) is `/ui/configuration?tab=npc` (`npcs.twig`, `assets/npcs.js`, `assets/npcs.css`):
chevo's NPC list and editor. The list pages the edit API's `npc` entity 48 at a time by name, with search, the Profile,
Favorites and Locked filters and the name letters (`prefix[npc_name]`, a list parameter added to the edit API for it),
and First, Previous, a ten-number window, Next and Last.
Profile choices show the name followed by its ID for keyboard search. Blank and unavailable labels show the ID alone.
The NPC editor opens the saved shared profile in a new tab and marks unsaved selections separately.
View assigned NPCs opens the list filtered by explicit assignment. Inherited defaults do not count.
The profile filter reads the profiles in pages of 50 by ID when it is opened; a selection on another page stays listed.
Recollections and Auto Greeting list the NPCs whose own setting is on (`npc_own[]`); Created Here lists the NPCs made with
Create Character and those added or imported here with no game actor (`npc_created=1`).
The two profile lists each load 500 rows in different orders. An ID outside the shared editor list stays unavailable.
An unlisted current profile stays visible as a disabled option. The view and the open NPC (`&npc=<id>` or `&npc=new`) live in
the address. The editor dialog has chevo's tabs: General (record fields plus the Private thoughts, Recollections, Auto Greeting and Dynamic profile
overrides, stored in `extended_data.PRIVATE_THOUGHTS_ENABLED`, `.middle_term_enabled` and `.salutation_after_a_while`, the
`dynamic_profile` column and
`metadata.DYNAMIC_PROFILE_FIELDS`), Roleplay, Relationships (the legacy text, and the authored relationships of
[AUTHORED-RELATIONSHIPS.md](AUTHORED-RELATIONSHIPS.md) for the NPC's actor identity), Background Life (a placeholder
until the Background Life work), History (the newest save snapshots, read only) and Info.
`GET /api/v1/edit/npc/{id}/settings` (`api/v1/editing/npc-settings.php`, read only, the edit API's read guard) says what
Inherit means for each override and which playthrough the NPC's relationships belong to. The hub tab answers 302 there. R13c added Import NPC (a classic export file), Bulk actions (Unlock all, Delete every unlocked NPC, Switch profile;
`POST /api/v1/npcs/bulk/{action}/preview` to review all matches across saves, then
`POST /api/v1/npcs/bulk/{action}` with the review digest and typed word), and in the editor Export, Import into this NPC, Picture (a gallery
picture, `GET /api/v1/npcs/pictures`, `POST /api/v1/npcs/{id}/picture`) and Restore on a History snapshot
(`managers/CharacterManager/NpcAdmin`; import, export and restore go through the edit API). Context Selections are not ported: SYNTH has no
per-NPC prompt section store yet.
R13d moved the classic page's last tools into the editor and deleted `ui/core/npc_master.php` and `npc_report.php` (302 to
this page): From template (`GET /api/v1/npcs/{id}/template`; fills the form, Save keeps it), AI Generate (an event preview,
then one model call that rewrites the profile: `POST /api/v1/npcs/{id}/ai-profile/preview` and `/ai-profile`), Evolution
report on History (`POST /api/v1/npcs/{id}/evolution-report`, the Memory summary connector) and the Diary consent block on
Info (`/api/v1/diary/wait-consent`). Info also shows saved, inherited and effective automatic diary
settings. The dedicated save checks the NPC and assigned profile revisions and never changes destination approval.
The model calls run only when pressed, behind the edit API write gate and the session token.

Settings, Profiles and the Prompts Manager followed (P35), styled by `assets/settings.css`:

- `/ui/configuration?tab=settings&settings_tab=prompt-rechat|global-connectors|ai-memory|context-knowledge|world` (`settings.twig`,
  `assets/settings.js`): the global settings in chevo's five categories (Dialogue, Models, Memory, Context, World rules), read
  from `/api/v1/edit/config` and its `_schema`. Categories switch in place; Save All sends one `PATCH /api/v1/edit/config/{key}`
  per changed setting, and leaving with drafts asks first. Labels come from the `settingLabels` loader (`lib/settings.php`).
- `/ui/configuration?tab=profiles` (`profiles.twig`, `assets/profiles.js`): the profile list beside one profile's editor over
  `/api/v1/edit/profile`, including the backup dialogue connectors and setting overrides. The default NPC profile is shown as
  the protected NPC defaults. Neither it nor the default Narrator profile can be deleted (the server refuses it too);
  Make NPC default and Make Narrator default move them with `PUT /api/v1/edit/profile/{id}/default`.
  Editing stays locked until the previous default is read again. Retry refresh repeats only the read.
  Save All and Metadata JSON send the revision from the draft's original row as `expected_revision`
  in the PATCH query. On conflict, copy any edits you need before choosing Discard draft and reload.
- `/ui/configuration?tab=prompts` (`prompts.twig`, `assets/prompts.js`): `GET /api/v1/prompts` and
  `PATCH /api/v1/prompts/{prompt_key}` (custom wording; null clears it).

Settings > AI & Voice > TTS Studio followed (P43): `/ui/tts-studio?tab=samples|xtts|chatterbox|pockettts|higgs|omnivoice|cartesia|inworld|fallbacks`
(`tts-studio.twig`, `assets/tts-studio.js`, `assets/tts-studio.css`), with its own tab row (`ui/nav.php` `studio`; the
`studioTab` loader picks the tab). Voice Samples lists `data/voices` (`POST /api/v1/voice/samples.php`), plays a stored sample
(`POST /api/v1/tts/voice-sample-audio`), auditions a voice through a chosen connector, previews an NPC's saved voice
(`POST /api/v1/voice/preview.php`) and uploads `.wav` samples or a `.zip` of them (`POST /api/v1/tts/voice-samples/upload`,
replacing a sample only when asked). A provider tab lists that driver's saved connectors and auditions through them, and
(P43b) clones voices with one of them: `GET /api/v1/tts/cloning/<tab>` lists the local samples against the cached clones
without calling the provider, and `POST /api/v1/tts/cloning/<tab>/check|speakers|sync|resync|delete|forget` act on one
voice per request (edit API write gate and the session token). The batch of missing voices runs one request per voice,
Cartesia and Inworld with a pause, and stops at a rate limit. Only those buttons reach a provider. Higgs TTS 3 has no
SYNTH driver, so its tab only says so. Fallback Voices edits each TTS connector's
`fallback_male` and `fallback_female` metadata through the edit API, and the optional race voices `fallback_child_male`,
`fallback_child_female`, `fallback_ghoul_male`, `fallback_ghoul_female`, `fallback_supermutant`, `fallback_synth` and
`fallback_robot`, which win over the gender voices when set. `core/config_hub.php?tab=xtts` and
every `xtts_clone.php?tab=` URL answers 302 to its Studio tab (the classic page is only a redirect since P43b). Pronunciations is `/ui/tts-studio/pronunciations` (`pronunciations.twig`,
`assets/pronunciations.js`): the rules over `/api/v1/tts/pronunciations` (edit API write gate), with ▶ buttons that speak a
spelling through the Audition route; `xtts_clone.php?tab=pronunciations` answers 302 there.
Clear filter resets only its own list and returns focus to its search. Cancel an edit before deleting that rule.

Their Configuration hub tabs (`globals`, `profiles`, `prompts`) answer 302 there. R13b moved the classic pages' rest here
and retired `ui/global_settings.php`, `ui/core/core_profiles.php` and `ui/prompts_manager.php` (302 to these pages):

- Settings: presets (`ui/api/global_settings_presets.php`, which now also takes the edit API's host, origin and
  `X-Synth-Request` checks), Test Global Connectors and a Browse picker beside each filter list
  (`ui/api/filter_candidates.php`).
- Profiles: Test and Clone in the editor, and Import, Export, Metadata JSON and Rules (the `npc-profile-rule` entity) in
  the header. Export writes the classic JSON file without keys; Import creates the connectors and then the profile through
  the edit API and removes the connectors it made if a later step is refused. Key bindings are not imported.
- Prompts: Import CSV and Export CSV (the classic `prompt_key,custom_prompt` file).

Test Global Connectors and the profile Test share `ui/assets/lib/connector-tests.js` (`SynthUi.connectorTests`), loaded by
those two pages only, over `ui/api/profile_connector_tests.php`.

The Roleplay pages followed (P37), styled by `assets/roleplay.css` (and `assets/control.css` for the list pages), with
the Event Log's two views (`components/roleplay-views.twig`) under the header:

- `?section=roleplay&tab=questgen` keeps quest edits locked during a write and its refresh. Retry refresh cannot repeat an action.
- Quest steps retain their field values when reordered. The editor requires one to eight steps and flags duplicate IDs before submission.
- `?section=roleplay&tab=eventlog` (`roleplay-events.twig`, `assets/roleplay-events.js`): `core_context_event` from the
  read-only edit API (`/api/v1/edit/context-event`, newest first) with the type list from `/api/v1/roleplay/event-types`.
  Delete chosen lines or the newest 5 to 100 through `/api/v1/edit/event-edits`; a bar offers Undo after each delete, and
  Recently deleted lists the deletes of the last 30 days. Delete all events (R13b) takes the typed words DELETE ALL EVENTS,
  which the server checks again, and cannot be undone. Hidden types are saved on the server (the classic page's
  `synth_eventlog_hidden_types` key) and left out of the list (`exclude[type][]`, an edit API list parameter) unless the
  type filter names one.
- `?section=roleplay&tab=eventlog&view=adventure` (`roleplay-adventure.twig`, `assets/roleplay-adventure.js`): one chapter per game day
  from `/api/v1/roleplay/adventure`, picked from a calendar of the Fallout dates that hold story events.

  Browse recorded months without changing the chapter. Retry the selected day independently of the calendar.
- `?section=roleplay&tab=responselog` (`roleplay-responses.twig`, `assets/roleplay-responses.js`): recorded replies
  (`core_log`) from `/api/v1/roleplay/responses`. Review shows one reply with its prompt; a 1 to 5 star rating and a note
  are saved through `/api/v1/edit/reply-ratings/{rowid}` (`core_reply_rating`); Explain asks the Summaries connector about
  the reply, only when pressed. Ratings shows the counts per score and the average per service. Delete all (R13d) takes the
  typed words DELETE ALL REPLIES, checked again by the server with the session token, and removes every reply and rating.
- `?section=roleplay&tab=memory` (`roleplay-memories.twig`, `assets/roleplay-memories.js`): `core_memory` from the
  read-only edit API with Edit, Forget, Restore, Undo, Change history, Sync now and Rebuild digest over P10's
  `/api/v1/edit/memory-edits`. Delete all memory summaries (R13b) takes the typed words DELETE ALL MEMORY SUMMARIES,
  checked again by the server, and cannot be undone.
  The optional `memory` query value selects a unique row on this page. Retry repeats the list read.
- `?section=roleplay&tab=diaries[&npc=Name]` (`roleplay-diaries.twig`, `assets/roleplay-diaries.js`): a shelf of every NPC
  with diary entries and one book per NPC, read entry by entry (`/api/v1/roleplay/diaries`); it marks the Diaries menu.
  List bookmarks include `view=list` and a one-based entry number. Retry reads the authors or the selected book without repeating a write.
  R13d moved the older diary log's tools here and deleted `ui/diarylog.php`: Edit and Delete of the open entry
  (`PATCH`/`DELETE /api/v1/roleplay/diaries/{rowid}`), Delete all (typed words DELETE ALL DIARIES) and Export
  (`GET /api/v1/roleplay/diaries.csv[?npc=]`).
- `?section=roleplay&tab=diarycalendar[&month=YYYY-MM&date=YYYY-MM-DD]` (`roleplay-diary-calendar.twig`,
  `assets/roleplay-diary-calendar.js`, R13e): the classic diary log's calendar view in Fallout dates, the Diaries menu's third
  tab. One month with the days that have entries marked; a marked day lists its entries (`/api/v1/roleplay/diary-calendar`).
  The old `diarylog.php?fallout=true` link opens it.
- `?section=roleplay&tab=diaryarchive` (`roleplay-diary-archive.twig`, `assets/roleplay-diary-archive.js`, R13d): the Diaries
  menu's archive of written diaries with the author, role, playthrough and text filters (`/api/v1/roleplay/diary-archive`).
  It replaced `ui/diaries.php`; the per-NPC diary consent is on the NPC editor's Info tab.
- `?section=roleplay&tab=pipvision` (`roleplay-pipvision.twig`, `assets/roleplay-pipvision.js`): the PipVision captures
  (`/api/v1/roleplay/pipvision`), filtered by lock or prompt use; a capture's flags and legacy
  description change, or it is deleted, through `/api/v1/edit/pipvision/{id}`.
  The Descriptions view (`view=looks`) lists places and people. Lock as place description saves the capture text across saves.

`events-memories.php` (any tab), `adventurelog.php`, `ai-response.php`, `diary_book.php` and `pipvision_gallery.php` answer
302 there. R13c deleted `adventurelog.php` and `ai-response.php`; their `?export=` URLs answer 302 to the CSV downloads
`GET /api/v1/roleplay/adventure.csv[?day=N]` and `/api/v1/roleplay/responses.csv` (`api/v1/roleplay/exports.php`), the
Export buttons of both headers.
Active Quests (`events-memories.php?tab=quests`) open the Player page's quest card.

## Classic pages after the cutover (R13, R13d)

R13 retired the iframe hubs (`ui/core/config_hub.php`, `ui/control_panel.php`, `ui/events-memories.php`), their
`?embed=1` mode and every classic page a port fully replaced; R13d ported the rest (the NPC master tools, the diary
archive and log, the image gallery, Quickstart and setup, Home and the two log pages) and deleted the classic shell
(`ui/tmpl/head.html`, `navbar.php`, `nav_bridge.php`). Every retired URL answers 302 from
`ui/public/legacy-redirects.php`. Only the connector test tools (`ui/tests/*-test.php`, `ui/core/tests/llmtest.php`,
`apikey_test.php`) remain classic PHP; the Slim pages open them in a dialog, with `ui/tmpl/tool_head.php` as their head.

R13b also ported the last small World and Control Panel pages and retired their classic scripts (302 to the new URLs):

- `/ui/configuration?tab=serverplugins` (`server-plugins.twig`, `assets/server-plugins.js`) reads installation
  records from `GET ui/api/plugin_packages.php?action=inventory`. The read-only list flags incomplete
  results and missing details. Installation records cannot tell you which extensions are running.
- `/ui/configuration?tab=extensions` (`extensions.twig`, `assets/extensions.js`) lists extensions from
  `GET /api/v1/extensions`. Enable and Disable use the edit API write gate. The Talk Awareness
  **Settings** panel reads `GET /api/v1/extensions/talk-awareness/settings`. **Reset to default**
  stages a change. **Save settings** posts it to the same endpoint without switching the extension.
- `?section=control&tab=relationships` (`control-relationships.twig`, `assets/relationships.js`): the authored relationships
  editor. Its pickers come from the new `GET /api/v1/edit/playthrough/{pt}/relationships` (playthroughs, the chosen one's
  NPCs, the evaluation connector and the types; `current` picks the loaded or newest playthrough). Build preview reaches
  the relationship connector only when pressed.
- `?section=control&tab=playthrough` (`control-playthroughs.twig`, `assets/playthroughs.js`): the saved playthroughs from the
  read-only `playthrough-profile` entity, their copies (save, restore, delete, recover) and the timelines an older load left
  behind, both through `/api/v1/control/timeline`. Save points open in the read-only `save-point` entity.

R13b's fourth part added Narration and the Action Editor's owner-scoped edits:

- `/ui/configuration?tab=narration` (`narrator.twig`, `assets/narrator.js`, `assets/narrator-editor.js`): every narrator setting the classic page had,
  over `GET`/`PATCH /api/v1/narrator/settings` (`managers/Narrator/NarratorSettings`, edit API write gate), links to the
  narration prompts in the Prompts Manager, and the narrator actions' switches. R13c added the private narrator library
  (named narrators only the player hears; each save is a new immutable revision, Retire keeps the revisions saves use) over
  `GET`/`POST /api/v1/narrator/private` and `POST /api/v1/narrator/private/{id}/retire` (`managers/Narrator/PrivateNarratorLibrary`,
  edit API write gate and the session token) and deleted `ui/core/narrator_management.php`, which answers 302 to Narration.
  WP23 gave the page CHIM's layout: one grid of cards (the built-in narrator, private narrators, then talking objects) with
  letter, profile and state filters, a save picker, bulk actions, Import and Export, and one tabbed editor window
  (`?narrator_definition=<id>`, `builtin` or `new`; `?playthrough=` picks the save). Chorus ticks and the Chorus card save at
  once per save; everything else in the window waits for Save.
- Action Catalog: Details edits an action's prompt name, description, return message and activation
  (`PATCH /api/v1/edit/action-catalog/{code}`, `managers/ActionsManager/ActionOverrides`). By the owner's decision the Action
  Editor is text and activation only: R13c deleted `function_editor.php` (parameters, configuration, custom actions), and its
  URL and the old `actions` tab answer 302 to the Action Catalog.

## Page shell: `ui/assets/page-shell.css`

`layouts/shell.twig` loads it last, as does `ui/tmpl/tool_head.php` for the
connector test tools.

- **The frame owns the gutters.** `main.synth-page-frame` in the Twig shell carries 10% side gutters on
  desktop (`--synth-page-gutter`), 4% below 1200px and 10px at 760px and below,
  plus 10px top spacing below the bar. A page root adds no horizontal padding,
  side margin, centring or `max-width`, and no top padding. Inner pieces may
  still limit their own width.
- **No menu.** A connector test tool (`body.synth-embedded`, `ui/tmpl/tool_head.php`)
  draws no menu and keeps only a 10px edge. The iframe hubs and `?embed=1` are gone (R13).
- **One header bar.** Every page opens with one header: `components/ui.twig`
  `page_head(title, note, opts)`. It writes `.page-header.chim-page-head.synth-page-head`
  with the title (`.chim-page-head-title.synth-page-head-title`), a one-line
  purpose and optional actions at the right end.
- The active menu and tab are marked by colour and an inset underline only, so
  marking one never moves the layout.

Check a new or changed page at 1920px and 390px wide (`tools/ui-browser-check.mjs`):
the header sits 10% from each side on desktop, and nothing scrolls sideways on a
phone.

## Navbar art (2026-12-22)

The top bar's background is `ui/assets/navbar-panorama.jpg`, set in `ui/assets/top-nav.css`. It joins ten oil-painted
Fallout 4 scenes into one looping strip, 128 px tall and drawn at 64 px, that pans at about 19 px a second. Its scenes
and reference sources are listed in `ui/assets/navbar-panorama.md`.

- The navbar background shows no people. Its art may show landscapes, buildings, airships and creatures such as
  deathclaws, brahmin and mirelurks, but no humans, ghouls, super mutants, synths, humanoid robots, power armour,
  statues or other humanoid figures, however small.
- Navbar art is drawn from real reference pictures of the game (screenshots, official concept art, game assets),
  never invented from a text prompt alone. A creature must look like Fallout 4's version. List the reference sources
  next to the art file.

## Voice Library selection

Selecting a sample updates the voice fragment. Refresh restores a unique match and
clears unavailable details. Retry reads the library again.

## Settings page search

The Settings menu owns a search dialog shared by its pages. The compact menu supplies page labels,
groups and destinations. Skip disabled and hidden links. The Settings editor supplies its own row
catalog and reveals matches locally. Other pages link to the editor through the first available
Settings section with the search-settings fragment. Opening search makes no additional requests.
