# SYNTH server developer handoff

## Single Model Mode

[Single Model Mode](../managers/ConfigManager/README.md) shares PostgreSQL advisory locks between workers and web requests.
Apply it from Global Connectors or Save and Continue in Quickstart. It does not rewrite connector rows.

## Flat merchant dialogue

See [barter observation](../../protocol/v2/README.md#barter-quantity-observation).
The last four distinct quantity displays expire individually within 30 seconds. A stock question
can use an independent chest sample even without a display. Only verified sales report
`paid_caps_each`. Other terminal offers may report `offered_caps_each` when division is exact.

Single-item questions can also use a recent focused menu price. Past purchases require a
`barter_receipt` marker inside the loaded save history. The marker records admission only.
The reader checks both completed requests and verifies the transfer against its original
snapshot. Earlier receipts without markers are excluded.

## DwemerDistro Assistant

[Pairing and access](../managers/AssistantManager/README.md) require local Core registration. Only the separate Server Logs Assistant panel submits questions to Core. An unknown outcome ends the pairing. Check Launcher history before reconnecting.

## Merchant dialogue

Background Life separates off-screen shop rates, past lots and vendor chest base values. The seller's
Barter follow-up labels the original offer total and gives exact paid unit prices only on verified sales.
No native menu price is available. Keep menu quotes separate from these sources.

## Saved songs

The [operator menu](../managers/DialogueManager/README.md#operator-repertoire-menu) supports private audition and digest review. Optional lyric drafting and approved vocal direction require separate operator choices.

[Scheduled reprises](../managers/DialogueManager/README.md#scheduled-reprises) are off by default.
An eligible idle NPC may play one operator-pinned track without starting a model turn.

[Saved songs](../managers/DialogueManager/README.md#saved-songs) use an operator-supplied
repertoire and a single ready native speech line. Optional [local authoring](../managers/DialogueManager/README.md#local-song-authoring)
accepts typed requests through an optional performer slot. Operators can review the request digest or [preapprove one exact song](../managers/DialogueManager/README.md#compose-from-a-refrain) for up to five minutes. Playback needs separate approval of the recording. Playback needs no music provider or migration.

## Resurrection ownership

Flat and VR returns share one registration check. Keep the victim identity in the renewal key through both murder arrival orders.

## Committed extension events

The [extension event table](../managers/ExtensionManager/README.md) lists receipt, NPC, diary,
memory, plan and relationship notifications. Native writes register observers on the owning request
transaction. Keep replay returns before registration and publish only after the outer commit.
An external transaction with no observable commit skips notification. Delivery is best effort.

## Room rentals

See [room rental dialogue](../managers/ActionsManager/README.md). Standard requests at three base-game inns end before action selection.

## Errand scripts

[Errand scripts](../managers/NpcTaskManager/README.md#errand-scripts) attach to existing open
commitments. Only admitted contexts and confirmed management writes advance them.
Status stays read-only. Visit and exact lines require a single-use claim and a generation-bound game reply.
Admission passes terminal run IDs to the protocol commit owner. Management publishes after its own commit.
Version20270109140000 preserves definitions separately from task revisions.

## Profile connector choices

Profiles saves named chat choices and targeted PipVision (`PROFILE_ITT_ID`) in profile metadata.
The editor locks referenced modes and connectors on save. Clear overrides before deleting their
targets. Import copies the connectors and requires matching mode keys. Bind keys separately.
Exports with chat or PipVision overrides use 1.1 so older dashboards refuse them. Other files
remain 1.0. Both versions accept remapping, including early 1.0 files with overrides. For those
references the dashboard checks the profile schema for `profile_references` equal to `"1.1"`
and sends `_profile_references` with that value so a downgraded server rejects the write.
Describe appearance uses the selected NPC's profile, even for a picture of another subject.
Voice keeps the profile TTS field. Narrator and model slots retain their own routing.

## Saved playthrough pages

Home and Control share save-pages.js. Both retain confirmed rows when a read fails.
Control checks the active save separately and shows Unknown if that lookup fails.

## Inactive timeline archives

Apply Version20270109120000 after Version20270108150000. In Playthrough Manager select an inactive
runtime ID and name a server state copy. This saves discovered and cleared location flags and authored
Background Life drive, job and merchant rules only. Each set allows 10,000 rows, with 4 MiB combined.
To restore, select the original runtime ID and a state copy, name the undo copy, review both counts
and type RESTORE. The undo copy can itself be restored. This replaces both sets, including additions.
Review server branch also includes remembered NPC places and their names. This requires a completed
reload with the exact saved context, player, lane and versions. After another load, return to that
same saved context and halt before reviewing a restore. Each branch and undo owns all three sets.
This is a copy of server values at confirmation time. It cannot recover earlier values from a game
save, switch runtime IDs, restore history or start gameplay. Unavailable evidence blocks restoration.

Original rule IDs and update timestamps are not restored. Later game observations can update flags.

The server requires an intact player binding and completed latest context, halted or expired sessions,
and no pending or running workers or open request claims anywhere on the server. Retry when idle.
Missing location or NPC plugin identities, changed reviews or a failed write leave both sets unchanged.
This does not restore the game, quests, memories, dialogue, schedules, inventory or a playable branch.
Deleting runtime data can leave a retained copy without an eligible owner.

Playthrough Manager reviews a named transcript of ordinary delivered replies across loads, flat and VR.
It uses the original request versions and exact context and history ownership. Load numbers are local
to the archive, ordered by first included reply. A context marker is the event frontier recorded on
that context. Neither the marker nor the load number identifies a physical save or a playable branch.

A five-minute browser review binds the name, source, destination and ordered projection. Commit checks them again under the save lock.
Copies read one retained snapshot into a fresh archive, independent of runtime deletion. There is no
activation, automatic rollback, profile switching or legacy snapshot access. Archives persist separately
and have no cleanup action. No session, actor binding, instruction, approval or pending work is copied.

## Interact

The direct native exchange route also authorizes read-only inventory comparisons.
See [the protocol](PROTOCOL.md#read-only-interact-comparison) for the distinct request types.

## Event Log row actions

Delete beside an ID targets that line alone. Auto refresh remains read-only. Undoable deletes
keep accepted diary results and their recorded sources. People without a unique scene match
use a silhouette. Use Show all types then Save to clear hidden types.
An explicit type still overrides the saved list. Diary publication and undoable deletion lock
source lines in row order. Save rollback removes affected lines from pending web and CLI undos.

## Event Log recovery

The Event Log reads hidden types before loading rows. A failed preference read stops the list.
Retry repeats reads only. A confirmed delete remains undoable after a failed refresh.

## Event Log auto refresh

Auto refresh reads the newest 50 matching events five seconds after each completed refresh.
Larger bursts can skip events. Hidden tabs and failed reads pause updates. Resume is manual.
Stop restores the ordinary page. Monitoring does not change which events the server returns.

## Request instructions and budgets

Open Prompts Manager and choose a linked request. Fixed instructions and output tokens save independently.
Continue Speaking, continuation, interrupted replies, inventory and surroundings replies, combat decisions
and authored quest progression have instruction-only controls. Existing action-specific wording wins.
Shared wording entries lead to the same settings. Clear each override to restore the built-in behavior.
See [PromptManager](../managers/PromptManager/README.md#fixed-instructions-and-output-tokens) for limits and scope.

## Overlapping replies

Flat Rechat can overlap a short enrolled reply with an ungated parent. See the queued speech design. Receipt-owned parents still wait for accepted delivery.

## Prompt bookmarks and recovery

Prompts keeps the requested key across a failed list read. Try again repeats only the
list request. A missing key stays unselected until the user chooses another prompt.

## Player portraits

Player pins a saved PipVision picture for one loaded playthrough. The gallery requires the original
capture snapshot and ready media. Player checks the same session, generation and playthrough
on the summary and gallery. Reload Player after a load change. Reset clears the selection without deleting the capture.

## Missing NPC portraits

The flat profile route checks portrait availability against the current acknowledged scene.
Automatic PipVision requests reuse the portrait crop, media registry and completion transaction.
The locked NPC check preserves a selection made after preflight. Manual portrait replacement,
scene descriptions and background place looks retain their existing routes.

## Settings browser shortcuts

The guarded NPC editor also accepts actor=local- followed by six lowercase hex digits with plugin and playthrough from Known NPCs. Only a unique linked placement redirects to the numeric editor.

## Known NPCs in flat Settings

The NPC picker opens on Wheel group. A compatible flat wheel can also offer Known NPCs for the
current playthrough. The list includes linked placements with consistent identity evidence.
It can omit actors seen only in a snapshot and actors with conflicting registrations.
Returning to Wheel group keeps the original wheel list. Keep the paired client and server together.
A refused read requires a refresh or a new opening. It never selects a similarly named actor.
See [ConfigManager](../managers/ConfigManager/README.md#known-npcs) for the read path.

## Interrupted server package installs

If a package reports `recovery_required`, stop uploads and follow the
[package recovery steps](../managers/ExtensionManager/README.md#server-package-recovery).
Do not repeat migrations to repair an inventory record. Restart old chunk sessions only after
confirming the installed version and that no recovery is pending.

## Voice Library selection

Voice Library resolves the bookmarked sample ID against each successful list response.
Late audio results cannot replace playback for a newer selection.

## Event comment chances

[Event comments](../managers/ContextManager/README.md#event-comments) use separate companion combat and
quest update percentages. General settings supply the shared fallback. Profiles and NPCs can override each
specific percentage. Save those edits separately from other Profile and NPC changes. Inherit removes an override.
Zero turns that chance off. Neither setting enables an event the player disabled.

Refresh open dashboard tabs after an upgrade. If General settings flag a saved percentage, choose a whole
number from 0 to 100 or Inherit and save it explicitly. Older readers can interpret malformed text differently.
An unrelated save leaves that value alone.

## Extension lifecycle

[Extension hooks and management](../managers/ExtensionManager/README.md) describes committed context
observations, first playthrough captures and new runtime NPCs. The CLI can deregister a disabled
extension without removing its files or database data. Use `enable` to restore it.

## Slow extension handlers

Synchronous handlers that exceed 500 ms count toward the existing five consecutive failures.
A timely success resets the count. The manager checks elapsed time after return and keeps valid
output. It cannot interrupt a stalled callback. See the [extension guide](../managers/ExtensionManager/README.md).

## Name catalog

[Name search](../managers/ConfigManager/README.md#name-catalog) uses the editor read
guard. Keep deployment access controls in place. Host and origin checks do not authenticate users.

## Connector catalog

[Connector search](../managers/ConfigManager/README.md#connector-catalog) shares the editor's
first page. Keep setup, readiness and provider calls out of this read.

## Prompt catalog

[Prompt search metadata](../managers/PromptManager/README.md#prompt-catalog) is a separate read.
Keep full wording and custom edits on the existing Prompts routes.

## Common favorites

See [ConfigManager](../managers/ConfigManager/README.md#common-favorites). The dashboard
preference uses the existing metadata scope. Keep it outside general settings and presets.
Direct flat Globals reads with `X-SYNTH-Globals-Favorites: positions-v1` may return ordered
switch positions. Omit them for older clients, invalid preferences and save replies. The web
revision stays on the server during native reads. Switch grants and revisions remain separate.

The flat menu negotiates star changes separately from switch edits. Drain incompatible
workers before enabling the route. Check the exact installed migration ledger and receipt
storage. Withdrawing the route alone can leave receipts valid. Follow [receipt revocation](../managers/ConfigManager/README.md#receipt-revocation)
on rollback, after restore and before reopening the route.

## Home dialogue words

The independent `home/dialogue-words` read uses the loaded player's saved history and frozen visibility.
Count direct public input and delivered replies only. The older Home summary uses a separate sample and
cannot supply missing results. The cloud and count table use the same 100 most frequent English tokens.
A missing load or invalid sample returns 409. Storage failures return 503. No source lines are returned.

## Shared Fallout counters

Home summary includes `fallout_stats_stored`. For a separate read use
[Home stats](../managers/WorldKnowledgeManager/README.md#shared-fallout-counters).
Keep null distinct from zero and label these values as shared settings.

## Faction export storage

Migration 53 must be installed before catalogue reads. The [faction manager](../managers/FactionManager/README.md#native-catalogue-batches)
validates batches through the system FactionExport class. FactionExportDao appends aliases under
the session lock, then the shared load lock, with both held through commit. FactionDao still
combines eligible evidence for the editor and prompts. Export rows confer no membership or rank.

## Stream usage

See [request logging](LLM-REQUEST-LOG.md) for the policy marker and historical limits.
Only completed typed streams with valid provider evidence can report counts.

## Saved and draft biography estimates

Global Settings compares saved and draft biography choices for the last eligible speaker.
The browser estimates the selected fields locally. The [preview](../managers/PromptManager/README.md)
shows full input usage separately when a delivered reply links to a recent provider report for the
same primary plan. Older logs never qualify. Migration 55 adds the two nullable evidence fields.
Downgrade refuses populated evidence and retains empty columns for replay.

## Global Settings in the flat menu

The [paired settings routes](../managers/ConfigManager/README.md#flat-global-settings) require
a direct flat game request and a current completed context. Globals reads eight Background Life
switches and can save changed values after edit negotiation. Profiles inspects the published
target's assignment or default and slotted choices. It accepts no actor selection.
Assigned memory writes remain fixture-only. [Model selection](PROTOCOL.md#flat-model-selection)
uses separate request types, the same flat publication and migration 56. It edits saved
configuration independently of the targeted NPC.

Apply migration 54 before enabling Globals saves. Drain outstanding requests before switching versions
or restoring a database. Refresh existing drafts after upgrade. Downgrade revokes session edit grants and retains the empty table.

Migration 58 adds a nullable `favorite_nonce` to `core_native_globals_edit`. It leaves switch grants
intact and does not enable favorite editing in the flat menu. Drain requests and stop affected workers
before changing versions. Run bootstrap as the table owner and verify the full ledger through 59 and the receipt column.
Allow for table lock waits. Review [receipt recovery](SCHEMA-MIGRATIONS.md#native-globals-receipts)
before replay. A recorded bootstrap preserves receipts. Revoke them separately after a restore.

To return to 57, first follow the [Auto Chat rollback steps](#auto-chat-speech-upgrade) through 58.
Keep access closed and use the new runner to revert to `Version20261229180000` before restoring the previous
code. The previous runner rejects both the newer ledger and the extra column. This step drops only
the favorite receipt column. Verify its absence, the retained switch grants and a successful bootstrap
with the previous runner before restarting.

For the [Profiles fixture](PROTOCOL.md#flat-profiles-edit-fixture), drain writers before
cutover. Install and verify migration `Version20261229170000` and `core_native_profiles_edit`
before enabling the server handler, then the matching client marker. Reopen and reread.
For rollback, stop marked traffic, drain requests and restore the read-only handler before
revoking grants. Restore the paired client. Revoking grants leaves saved values intact.
While migration 56 is recorded, a running writer can negotiate new grants. After downgrade,
the retained table alone cannot authorize edits.

## Background Life in the flat menu

The [roster and activity reader](../managers/BglManager/README.md#flat-game-menu) uses the latest
completed game context. The optional enrollment and observation headers affect roster rows only.
A combat observation requires a unique actor match in that context and the same plugin in enrollment. Keep its direct local route separate from dashboard management.

## Background Life enrollment upgrade

Apply migration 57 (`Version20261229180000`) **before any new enrollment writer runs**, even with
[position snapshots](../managers/BglManager/README.md#position-snapshots-inactive) inactive.
Ordinary inserts and re-enrollments already write `snapshot_actor_identity_id`.

1. Drain requests and stop affected workers. Even a repeat bootstrap takes table locks that can wait on writers.
2. Run the new bootstrap as the existing table owner. Verify ledger 57 and the snapshot tables, functions and
   triggers against the schema manifest before starting new callers.
3. To roll back, drain requests and stop new writers first. Use the new migration runner to revert to
   `Version20261229170000` (56). Restore old code before resuming. The old runner rejects ledger 57.

Rollback changes only the ledger. It preserves schema guards, grants and samples and cannot revoke a running
writer. Reapply and verify 57 before switching forward again. Never backfill grants or samples.

## Background Life routine positions

[Vendor chest samples](../managers/BglManager/README.md#vendor-chest-samples) are confined to current NPC conversations.

See [Where the NPC is now](../managers/BglManager/README.md#where-the-npc-is-now) for actor matching and the
difference between a predicted routine place and an observed position.

## Automations

Settings → Tools → Automations shows the loaded playthrough and can drop one confirmed commitment on flat. See [NpcTaskManager](../managers/NpcTaskManager/README.md#automations).

On flat, Edit place lets you review a remembered destination before changing one work or sleep
routine. Check the plugin and form ID when names match. The game receives the saved destination
with its next updated schedule. Travel or sleep already underway can continue.

## NPC profile selection

Open saved shared profile follows the last confirmed assignment. View assigned NPCs filters by that
exact ID. Both links open a separate tab so drafts stay in the original editor.

The NPC filter, editor, history and bulk move use profile IDs to distinguish identical names.
Bulk actions review all matching NPCs across saves, including unscoped rows, regardless of list filters.
Switch shows both profiles and any locked skips. Changing profiles invalidates wait-diary consent.
Delete warns about dependent records and refuses the whole operation if a runtime actor refers to a match.
After an unknown outcome, check the affected saves before starting another review. The filtered page
alone cannot confirm what changed. Update the dashboard assets and API together.

## Background Life history

Dashboard links carry the selected playthrough and NPC form ID. Map and Roster refuse a targeted link
if the requested save is unavailable. History already rejects that request on the server.
Roster refreshes keep the first resolved save even when opened without an NPC filter.

See [BglManager](../managers/BglManager/README.md#history) for the history page, route and visibility rules.

## NPC perception candidate (P21)

When an NPC is asked for a reply, the server asks the game (game RPC `actor.perception`, flat only) what that NPC has in
front of its eyes and shows it as `<in_sight>`. The scan is checked and cleaned, stored as the NPC's newest
(`core_npc_perception`), and reused for 60 seconds in the same session when a live read fails. A picture of the NPC's view can
add one line (`NPC_VIEW_PICTURE_MODE`, off; `VisualContext/NpcView`). Not built: object notes, noticed sightings, the Soulgaze Looks list and a setting. Only the DB-free `tests/GameRpc` cases and
`php -l` ran; the migration has no structure file yet and never ran on a database. Not run with a game. See `managers/ContextManager/README.md` and [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#npc-perception).
Paired with the SYNTH client `features/vision`.

## Confirmed NPC trade candidate

The model's `Barter` action is now a validated one-unit sale offer (exact stack from the NPC's complete observed inventory,
a sane whole-caps price the player can pay). It rides the ordinary action-intent path as a `barter` action, the client confirms
with Buy/Cancel, and every outcome returns as the existing paired transfer receipt, verified against the original snapshot and
told to the NPC as a known outcome only. Flat only, behind the `action.trade_confirmation` acknowledgement; no storage added.
See [CONFIRMED-TRADE.md](CONFIRMED-TRADE.md) and [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#confirmed-npc-trade). Paired with
the SYNTH client `trade` module; game acceptance is open.

## Readable paper notes candidate (server)

Flat `1.11.240` clients can report a note the player actually opened (`note_read`). The read becomes an immutable,
private player grant. An explicit `note_share` hands the newest visible read to the bound snapshot's addressed target,
which then gets the bounded, quoted `<shared_notes>` block on both prompt routes and can read the note aloud (a
`core_readable` row of kind `note`), only from saves that contain the share. Ported to the `core_*` schema and
ReadingManager in P27b (2026-12-10); not run against a database or in game. See [READABLE-NOTES.md](READABLE-NOTES.md).

## Auto Chat speech upgrade

Migration 59 (`Version20261229200000`) binds new Auto Chat speech messages to their jobs.
Older processes can complete or replay these messages without checking ownership. Use an exclusive upgrade.

1. Stop admission and drain requests, workers, scheduled jobs and connection pools on every host.
   Prevent retired processes from reconnecting. Disabling a login leaves existing sessions active.
   Verify that retired sessions have closed and that only the replacement build can use the new access.
2. Apply the migration as the schema owner. Verify the ledger, schema manifest and queue bindings before
   starting fresh processes. If versions overlapped, reconcile suspect rows before reopening traffic.
   A shared cache key cannot establish which job owns a message.
3. For rollback, drain and isolate the replacement processes first. The downgrade refuses retained job
   markers or queue bindings. Keep compatible code in place until those records are reconciled.
   Verify migration 58 before restoring older access.

## Auto Chat candidate

Explicit `AUTOCHAT` rewrites typed or server-transcribed intent into one generated player line,
publishes it at once as player speech (player TTS when configured) and lets the selected NPC answer
on the ordinary route. `/talk` refuses the mode and Everyone cannot carry it. Supported rewrite
providers are default OpenRouter #2 and Quickstart `openaijson`; anything else fails closed. No
new settings, tables or capabilities; the existing control-mode enum gains `AUTOCHAT`.
See [AUTO-CHAT.md](AUTO-CHAT.md); open gates are in [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#auto-chat).

## Schema migration owner candidate

Doctrine Migrations now owns versioned schema changes through `core/dbmanager/SchemaMigrations.php`, on
its own transaction-capable connection; the shared-session read adapter is unchanged. The bootstrap and
the `debug/db_updates.php` compatibility entry both go through it under one session advisory lock. It
refuses unknown migration records and open legacy transactions first. It runs the frozen chain only for a
pre-ledger install below the frozen version floors, then records baseline `Version20261117000000` in the
same transaction that verifies it. Verification covers a frozen copy of the baseline's gate contract
(47 version floors and mandatory seeds, never the live runtime gate) and a generated structure
manifest of the baseline's tables, columns, constraints and indexes. View and function bodies are not
compared. New schema work is a migration, never a `db_updates.php` block. Existing rows,
defaults, protocol, save and identity behavior are unchanged; no new schema object except the version
table. See [SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md); checks are in
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#schema-migration-owner).

Legacy playthrough snapshots are paused (candidate): the Playthrough Manager only lists existing profiles,
and snapshot create, switch, delete and the Timeline Break autosnapshot change nothing. Existing snapshots
are kept and not marked compatible. Re-enabling needs versioned snapshots and a ledger-checked restore
first ([SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md#limits)).

Schema conventions and a read-only drift check (candidate, docs and tooling only): decisions D1-D6 are recorded
in [SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md#schema-conventions) (new work only; new tables named
`synth_meta.<domain>_<noun>`; one manifest entry per migration; ORM pilot frozen; no shared `api_keys` table; the
first future migration is snapshot version metadata). Three questions stay open for review: the meaning of "CHIM
4.0 planning format", the PostgreSQL major the manifest targets, and acceptance of the D2 naming.
`php tools/schema-check.php` compares a live database with `migrations/schema-manifest.json` and reports drift
without migrating, locking or writing ([drift check](SCHEMA-MIGRATIONS.md#drift-check)). No schema, migration,
installed database or runtime behavior changes.

## Setup readiness candidate

`health.php` is a read-only readiness check. It connects through `synthRuntimeConnectDatabase`, which throws
instead of the legacy plaintext exit, and adds `schema_migrations` (`current`, `missing`, `pending`, `unknown`
or `unavailable`) from the owner's lock-free `SchemaMigrations::status()`. It answers 200 only when the
database, UTF8 encoding, runtime gate and ledger are ready, otherwise 503 with one fixed, actionable error;
it never migrates or loads settings, writes no SYNTH log file, and the background processor stays advisory.
Granular read-only checks (`?check=live|db|api-keys|npcs|llm|all`), the Health tab's checks table and the client's
connection notice are described in [HEALTH-CHECKS.md](HEALTH-CHECKS.md).
Quickstart GET answers a 503 page linking to `health.php` unless the database, UTF8 encoding, runtime gate,
current ledger and vendor dependencies are ready; its saves answer a database or migration failure with a fixed
JSON 503 before any settings save. `tools/bootstrap-database.php` reads `conf.php` once, checks UTF8 before
migrating and exits nonzero when PostgreSQL is unreachable. The legacy `sql` class honors `SYNTH_DB_PORT` (environment, then
configuration, then libpq's `PGPORT` or 5432), and its explicit-settings path does not log the password. CI
creates an explicit PostgreSQL 17 (PGDG) cluster on 5432 and checks its major and role. See [SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md#readiness) and
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#install-and-upgrade).

## Doctrine settings read pilot

`SettingsRepository::value()` and `values()` read through Doctrine ORM on the legacy `sql`
session, with their original signatures and failure behavior. Writes, locks, schema and
migrations are unchanged. Production dependencies come from the root `composer.lock`
(PHP 8.2 floor), which the deploy script installs with the distro's Composer. Ownership, connection
choice and limits: [DOCTRINE-SETTINGS-PILOT.md](DOCTRINE-SETTINGS-PILOT.md). Checks:
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#doctrine-settings-read-pilot). On upstream base
`3181ed18` the full PHPUnit suite passed (1322 tests, 26848 assertions, no skips or failures).
Native loopback (server `b38d2c57`, client `59faa806`, fake provider) passed 4 tests and 1291
assertions, including Auto Chat. Clean and seeded upgrades (54/55 settings, byte-identical `synth`
schema dumps), rollback, PostgreSQL 15.20/17.11 parity and a 65536-key read were verified.
Hosted CI, deployment, game and live providers are untested; no flat or VR claim.

## Everyone audience candidate

Everyone is an explicit public audience for one Standard or Shout turn, negotiated as `dialogue.everyone`;
Normal input and older clients are unchanged. The client chooses one captured responder; at first claim the
server checks that it is an available non-player member of an observed captured audience and checks the
acknowledged reset epoch, then makes one reply and keeps continuations inside the original captured group.
Every global mode writer now shares one audience gate and resets incompatible audiences atomically. The
dashboard home page's Audience fieldset saves the preference for one explicitly chosen session. The additive
migration is `synth_protocol_schema` 20261113002. See [EVERYONE-AUDIENCE.md](EVERYONE-AUDIENCE.md) and
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#everyone-audience). These automated checks passed on exact
commit exports of the pair combined with vanilla dialogue witnesses (server `d288852`, client `ed4b155`):

- The full suite passed on disposable PostgreSQL 17: 1313 tests, 26641 assertions, none failed or skipped.
- A paired run drove a compiled-client driver over real HTTP, covering migration, held duplicates, receipt
  boundaries and bounded continuations. The repository loopback check also passed, including the vanilla
  witness case.
- Quest checks passed: an ordinary Everyone report is quest-readable only by the frozen exact responder.
- A private-history control found no leak: Whisper, Close and vanilla rows stay with their own hearers across
  ordinary and native Everyone turns, within the inherited 12-row native budget.
- The paired client's native Windows and portable Linux checks passed on the same pins.
- Independent exact-source and runtime-evidence reviews found no new privacy or integration blockers.

Still open:

- Native `/talk` records `(Talking to everyone)` in Shout too; ordinary input uses `(Shouting to everyone)`.
- Native-origin reports lack the required origin policy and are excluded as quest sources in Standard and
  Shout, with or without Everyone. This inherited producer gap is separate from Everyone and unchanged.
- Cancelled-source exclusion is proven only for the quest block, not the generic full prompt.
- The legacy `setconf`, requested-mode and Director call sites have not run; only their shared writer was
  tested.
- Primary dashboard visual acceptance is blocked; automated headless checks do not replace it.
- Hosted Actions are unavailable and have not passed for this pair; the local Debian 12 run is a workflow
  equivalent, not the hosted Ubuntu image. Gameplay and deployment are unverified. Publication state is
  tracked on the pull requests.
- Flat and VR client DLLs were built and their packages checked, but there is no native gameplay, microphone,
  headset, performance, deployment or publication evidence.

## Vanilla dialogue witnesses candidate

Admits flat `context.observed_dialogue` (policy `same_cell_speaker_radius_1000_v1`) into one
identity-bound history row. Ordinary and `/talk` reads use the bound hearers. On the earlier
witness-only slice, the full existing suite passed with one skip, and the skipped client-wiring
test passed separately against the paired client; the combined Everyone pair's full suite above
(1313 tests, 26641 assertions) had no skips. A loopback prompt check with a fake provider and synthetic state shows the line
reaches only the granted witness; it was rerun on the combined Everyone pair. The witness grant is
dialogue-only, not physical-perception proof. A source review found no wrong-grant defect. There is no
model-answer review, migration or game run. VR is unavailable. See
[VANILLA-DIALOGUE-WITNESSES.md](VANILLA-DIALOGUE-WITNESSES.md).

## Dynamic Knowledge dashboard

World Knowledge → Dynamic Knowledge opens Facts. Acquaintances and Rumors share the playthrough inspector.
Search and state, source and severity filters run before pagination. Settings links open the global editor.
Add rumor and Extend send the displayed playthrough and load key. Suppress and Restore also require
the reviewed fact revision. Suppressed facts stay in history and leave prompts, daily scans and judging.
Apply Version20270109130000 before serving the dashboard or starting workers.

## NPC World Knowledge tags

General shows inherited and custom tags together for one NPC. Removing inherited access saves
an exclusion on that profile. Re-entering the tag restores inheritance. See
[World Knowledge](WORLDKNOWLEDGE-PARITY-V1.md) for sources and limits.

## Native conversation World Knowledge candidate

Native `/talk` conversation turns previously sent no lore. The candidate adds deterministic,
request-owned selection through the existing catalogue, retriever, tier policy and renderer
(`managers/WorldKnowledgeManager/WorldKnowledgeManager.php`). It uses explicit configuration, profile and NPC settings,
the admitted actor and the bound snapshot. It adds no provider call, extractor fallback or forced
location/actor articles. Participant-only quest tiers use the native quest view below. The vocabulary
article can still appear on a turn with no matched topic. Disposable-database loopback checks and the
existing focused suites pass; no compiled client, game or VR check has run. No schema change,
deployment or game acceptance. See [WORLDKNOWLEDGE-PARITY-V1.md](WORLDKNOWLEDGE-PARITY-V1.md).

## AI Quest Manager

Diary bookmarks preserve the author, entry number and List view. After a successful edit or deletion, Retry reloads the failed read without repeating the change.

Quest writes keep the editor on the original playthrough until the result is checked. Retry refresh only reads saved quests. Review an uncertain new save before submitting again.
Move steps before saving to change their order. Each step keeps its ID, objective, trigger and reward. Saving does not activate the new revision.

The [quest editor](../managers/QuestManager/README.md) can stop every active authored quest in the loaded
playthrough. The web action requires typed confirmation and preserves revisions and progress. No migration,
game command or asset cleanup is involved. [Acceptance checks](ALPHA-ACCEPTANCE.md#ai-quest-manager) remain open.

## Native conversation quest knowledge candidate

Native `/talk` turns previously omitted the quest block that ordinary dialogue sends. The candidate reads
the existing locked quest reader once per turn with the explicit claimed owner (no legacy claimed flag)
and the admitted NPC as the exact recipient. The same rendered `<quest_knowledge>` block reaches the
prompt only when it has attributed reports or authored participant background; World Knowledge
participant tiers reuse that view. The narrator role, journal privacy and all reader checks are
unchanged. A report typed on a native turn (no origin policy) is admitted only from its exact canonical
conversation event and stored line. This reader declines explicit Everyone native reports; merging #36
alone does not enable them (needs coordinated #36 reader integration/validation under the existing hold).
In disposable fixtures, ordinary asks to Piper (Wright) fail before the provider at both 7950230 and
this candidate (`backend_request_failed`); native turns to that target work.
Disposable loopback and focused suites only; no client, game or VR check. See
[QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md).

## NPC biography and SPECIAL candidate

Authored expertise is preserved once in Background. Skills come only from the exact actor’s copied SPECIAL base/current observations after a negotiated init acknowledgement. New imports use the layout; the server provides an operator-only, provenance-guarded dry-run/apply repair. No database schema change, deployment or game acceptance is implied. See [NPC-BIOGRAPHY-REPAIR.md](NPC-BIOGRAPHY-REPAIR.md) and [protocol/v2/README.md](../../protocol/v2/README.md).

## Optional post-combat companion comments

The paired source candidate validates acknowledged encounter participants before
admitting a flat companion remark. Existing RPG controls remain authoritative.
See [the feature note](COMPANION-COMBAT-COMMENTS.md). No schema migration, deployment
or gameplay acceptance is claimed; VR remains unavailable.

## Plugin-local location ancestry

The Locations browser resolves Latest on each list read. Related details use that playthrough ID.
If a playthrough cannot be matched, the browser hides discovery and clearing flags.

Flat v2 contexts that negotiate `context.location_identity` and `context.location_ancestry`
may carry `world.location_ancestry`: the current location and its parent chain as bounded
plugin-local IDs with an explicit end. Ingress validates it strictly (`managers/ListenerManager/Native/synth_location.php`),
init acknowledges it, and it is stored only inside the existing context snapshot; there is no
database schema change. `ContextManager` projects its bounded current-location sentence into the
next native prompt. Ordinary dialogue already includes the immutable world object. See LOCATION-ANCESTRY.md.

## Maintainer biography extractor

The additive [biography audit and draft workflow](FALLOUT-BIOGRAPHY-EXTRACTOR.md)
exports official actor metadata, reconciles catalog identities and prepares
evidence-backed drafts outside the checkout. It never installs profiles.
Structural exports do not certify named-cast completeness; source access,
identity review and original field evidence remain explicit gates.

## Private narrator candidate

Each private narrator revision stores `narrator_actions_enabled` (migration 20270108140800).
Older revisions follow the Action Catalog. Edits without the field inherit the previous choice.
Apply the new revision in game to change that save. Off skips the action decision and prevents
intent publication. On still requires a supported action, capability and player confirmation.
After the decision, the server drops the offer if the chosen action lost eligibility or its effective
catalog revision changed. A change to another action leaves the choice intact.
Bring NPC moves an existing registered actor. It cannot create a character.

The optional private narrator contract adds separate immutable definition revisions and save-branched private
transcripts. Existing context snapshots capture opaque private-state IDs; SCTX and ordinary NPC receipts remain
unchanged. Private data is excluded from NPC history and journal sources. See [PRIVATE-NARRATOR.md](PRIVATE-NARRATOR.md).
The additive migration is `private_narrator_schema` 20261113001. No deployment or gameplay acceptance is included.
Talking objects extend it with object-bound definitions; the contract is accepted and refused until storage lands. See [TALKING-OBJECTS.md](TALKING-OBJECTS.md).

## Installed gift screen and shared wording

The user approved general gifts opening the normal inventory exchange, while
named items transfer directly. The shared Marcy wording helper is installed for
all NPCs. The coordinated installed update adds owned, observed OpenInventory,
post-menu paired receipts and model-valued gift batches. Automated checks pass;
the reviewed DLL/PEX/backend are installed and hash verified. Next verify
the correct NPC's free exchange opens and actual donations become gift facts.
No fixed NPC bonus is used. See PROTOCOL.md. Menu gameplay remains unverified.


## Player-pack follow-up wording correction

Marcy's direct “grab the submachine gun” command hid TakeItemFromPlayer because
the guard demanded a repeated possessive/source phrase. It selected EquipItem
instead, which failed against her inventory. The one-file player-gift wording correction is installed and passes 128
backend tests. A Marcy gameplay retest remains pending. Jun's pistol transfer is gameplay/receipt confirmed
and recorded as a verified gift; its cancelled continuation saved no personal
valuation. That separate appraisal issue remains open.


## Installed player-pack gifts

Startup requires action catalog version 20261106001. The migration adds the
TakeItemFromPlayer builtin when missing and preserves existing action settings,
including a previously registered or disabled named-gift action. Use the normal
server bootstrap for clean installs and upgrades.

The release candidate binds each direct gift to the observed item and quantity
in the player's own offer. A trailing address to the captured NPC still opens
the exchange menu. The NPC editor opens the native diary archive scoped to the
selected actor and retains the legacy diary book for profiles without a binding.

The user explicitly requested player-to-NPC ordinary item transfers and personal
gift valuation. The coordinated candidate adds TakeItemFromPlayer with its own
flat v2 acknowledgement, exact Player donor/NPC recipient evidence and explicit
direct-input authorization. Accepted gifts feed the existing relationship model
with the recipient's saved biography/personality/goals; there are no fixed NPC
scores. Failed handoffs and receipt retries cannot multiply gift appreciation.
The coordinated flat client/backend update is installed and hash verified. Gameplay acceptance remains open. See PROTOCOL.md.


## Current handoff priorities

**Stage 1 native typed turn (source candidate).** `Synth\Managers\DialogueManager`
(`managers/`) owns admission, context, provider stream, durable utterance records,
explicit-input TTS jobs and player history for explicit `/talk` conversation-intent turns
(`payload.intent: "conversation"`); unmarked typed text keeps the legacy action route.
Dependencies: `SessionManager` (negotiation, mode, claimed snapshot via `Synth\Managers\SaveState`),
`CharacterManager` (placed key vs runtime binding, registry, profile via `CharacterRepository`;
the admitted event's save-visible dynamic profile revision for the exact identity, read through
`synth_profile_visible` without request globals, replaces only the five dynamic fields of the turn's
NPC copy; the repository opts in to the strict read, so a failed read ends the request as a backend
failure, never as the base profile, while legacy callers keep their `fetchOne` behaviour),
`ContextManager` (situation, 12 heard history rows), pure `PromptManager`, `SpeechManager`
over `Synth\Drivers\Tts\ProfileSpeechDriver`, `Synth\Drivers\Llm\OpenAiCompatibleDriver`,
`UtteranceRepository` and a `TurnOutput` port. Contracts are in `core/contracts/`, entities in
`core/entities/` and SQL only in `core/dbmanager/repositories/`; `bootstrap.php` is the composition
root. Legacy `lib/` and the existing schema update chain are unchanged by this layout.
Eligibility, identity and receipt rules are in `protocol/v2/README.md`. Limits: plain
`openaijson` connectors only; TTS uses the NPC profile's own TTS connector and resolved voice,
with no server-wide fallback. Voice is optional: a missing or non-portable profile TTS, a speech
queue failure, failed or timed-out synthesis, or silent (all-zero PCM) synthesized audio all deliver
the line as text only (no `speech` block, or a `failed` speech status); the turn still completes and
a later `text_presented` receipt records the line as heard. Schema `synth_protocol_schema` 20261109001 adds `synth_meta.dialogue_utterances`
and `synth_meta.json_object_has_unique_keys(text)`, which replaces the PostgreSQL 16-only
`IS JSON OBJECT WITH UNIQUE KEYS` predicate in the wait-proof checks. Before this,
every native history read failed on PostgreSQL 15. A scratch HTTP-plus-PostgreSQL 15
probe ran the full turn through real `main.php` against a loopback fake
OpenAI-compatible stream (before increment 2): TTS enqueue for the profile, receipt write,
receipt-time history in the next prompt, and the receipt negatives. It also checked the output
caps and malformed streams. No real provider or game check has run.

Provider cancellation and status (source `32d741e`).
`OpenAiCompatibleDriver` passes its durable owner check to `SynthProviderStream`, which runs it
before connecting and at its bounded waits as well as the global request guard. The stream records
the final HTTP status after interim and followed redirect responses; the native turn rejects a
non-2xx status, a missing status or a transport failure with the generic `provider_failed` before
any SSE line reaches the text callback. Other stream consumers, the connector subset, protocol and
storage are unchanged. Evidence on that commit: a fake provider saw owner cancels return in about
250 ms instead of about 2 s, no call for a cancel before connect, and no text from 401, 429 or 500
bodies that are valid SSE. A real-main, disposable-PostgreSQL recording-provider matrix covered
supported and declined connectors for one NPC, a 60-second provider timeout before output, a truncated
stream after one delivered line, a simulated receipt in the next provider request, exact-request
replay and HTTP failures with no dialogue, jobs or error-body history. The compiled-client loopback
check still passes with no client change. Limits: the fix honours the owner's cancellation only; a
client disconnect or the client's 30-second default deadline does not become a server cancel before
the 60-second provider timeout. Playback de-duplication is unproven: a naive replay simulation can
count one line twice, and no real automatic identical-request retry route was established. No real
provider, TTS synthesis, audio playback, game or deployment check has run.

**Stage A increment 2 (source candidate).** `main.php` decodes and validates the body once and
dispatches `/talk` and `speech_receipt` to `api/v2/dispatch.php` before
`api/v2/pipeline.php` loads; the transitional `lib/synth_dialogue_turn.php`,
`lib/synth_dialogue_provider.php` and `lib/synth_dialogue_receipts.php` are removed.
`api/v2/ProtocolOutput.php` is the request-local `TurnOutput`: it applies the legacy streaming
output setup, writes lines through the shared encoders and route recorder, and commits the first
terminal outcome under the session advisory lock before sending it. The shared canonical claim
returns `SYNTHClaimedRequest`, the one explicit owner, for the exact event it inserted (canonical
bytes, hash, turn and generation) only after its COMMIT is attested, with no second lock or
liveness check. The dispatcher binds it to the output before checking liveness, so a cancellation or supersession in between is
recorded as that claim's cancelled outcome. The legacy writer keeps its order (route preparation,
replay buffer, echo, dispatch diagnostics, flush); `withNativeRequestLock` and the other legacy
APIs are unchanged. Beyond PHPUnit doubles, controlled probes run real `main.php` under a
loopback PHP CLI server (four workers) with a disposable PostgreSQL 15 database, a fake loopback
OpenAI-compatible stream and controlled jobs and receipts. The startup, race and receipt probes ran
the startup candidate `d41e1fc` plus the `main.php` change later committed as `3e637c6`; the
identity/cache/save probe ran `d41e1fc` with a no-op TTS worker; the legacy suite comparison ran
`768d87c`. Those evidence revisions are already recorded runs; this documentation-only pass did
not rerun those tests. An include trace shows `/talk`, receipts and their
replays reaching `api/v2/dispatch.php` without loading `api/v2/pipeline.php`; `init`,
`context`, cancel and unmarked typed text stay on the pipeline. A mid-stream cancel from a second
connection closes the turn cancelled after one provider call, cancels its TTS job and refuses
replay. At the terminal commit, a cancel queued first on the session lock wins; a completion that
wins is stored byte-equal to the wire and replays without a second provider call until a later
cancel revokes it, after which replay is refused. Cancel/supersede contending with the initial
canonical claim is not isolated by these probes. Two placed NPCs that share a display name keep
separate models, queued TTS inputs, cache seeds and heard history through older/newer saved-anchor
reloads. Each turn's audience was only the addressed NPC, so a shared same-name audience is
unexercised. Unmarked typed text matches the pre-cutover baseline by route and coarse output only,
and nine legacy action/rechat unit suites match it (118 tests). Neither is every-event or full
semantic parity, and no full PHPUnit run has completed green. Fake provider output, queued TTS
inputs and hand-posted receipts prove no synthesis or playback. Production Apache streaming,
real supervisor/worker pickup, compaction, real providers and game runs remain unverified.
A receipt's first write, under the receipt's claimed lock, also requires the line's own origin turn
unrevoked (not cancelled, superseded in flight or a completed input revoked by a later cancel) and
its exact emitted `response_routes` row; otherwise `receipt_owner_mismatch`. Exact repeats and
conflicts are unchanged, and an earlier unrevoked turn's emitted line stays receiptable after a later
turn. `sql` built with explicit configuration (the v2 bootstrap) throws on connection failure, so v2
answers the generic HTTP 500 `backend_request_failed`; the runtime-global constructor still exits.

Rangroo's handoff scope is bios, world knowledge, diaries, actions, and basic
rechat/profile setup. Preserve accepted work: flat NPC rechat and movement release
were already gameplay confirmed with Codsworth and Jun, and completed rechat is
also recorded in the current backend. All 11 stored actor sheets have valid
profile/connector assignments and populated biography/personality fields.

The 4 November read-only audit confirms all 204 reviewed biography templates are
populated, all 207 expected actor mappings match, and all 125 lore articles are
active with matching reviewed text and content hashes. Existing successful
requests show biography and lore text reaching the provider. This completes the
reviewed content pack, not an exhaustive Fallout cast/world census.

One bounded deployment gap remains: Pearl, Maxwell, Bert Riggs, Gilda Broscoe,
Keith McKinney and Santiago Avida retain the old exclusive prewar access tag in the
installed pack/database. The reviewed candidate removes it for these live postwar
Vault 118 actors. Their biographies are present; the obsolete tag restricts lore
access. The installed JSON pack also predates other biography revisions already
in the database. No runtime change was made by the audit.

Manual NPC diary generation, the F6 shortcut and dashboard publication are
gameplay verified. Continue only outstanding supported-action cases and specific
reproduced failures; do not restart accepted biography, lore or basic rechat work.
The directed follower-to-NPC errand failed, with no accepted social-task request
found, and remains deferred separately from basic nearby rechat.

## Diary button and written-entry viewer

Use NPCs → Info → Automatic diaries for the two saved NPC choices. Resolve other edits
first. Inherit removes the override. Save diary settings verifies the result with a fresh
read. If the result is uncertain, reload and compare the remaining draft before retrying.
Destination approval is separate and applies immediately.

Legacy NPC updates and profile refreshes preserve existing automatic diary overrides, including
missing keys. This leaves profile inheritance and destination approval unchanged.

The paired candidate adds a selected-NPC Write Diary row to the flat game control
menu, using the existing owned background request. The dashboard Diaries section
reads accepted published reflections from their actual storage, filters by author
and playthrough, searches text and displays full original entries safely as text.
Home now includes those results in its diary count/latest preview and links to the
viewer. The main menu and Roleplay Diaries tab reach the same section. Legacy log
bookmarks remain available. This is an administrative archive; opening an entry
does not change NPC recall, saved history or diary generation policy.
The menu, reader and paired F6 shortcut are installed. Background calls now use
the connector's existing 30/90-second model allowance and preserve larger configured
values, correcting the old 15-second worker timeout. Flat gameplay on 4 November
confirms the shortcut: Sturges' new 1,429-character entry completed on the first
attempt in about 33 seconds. Published input/result hashes and ownership are valid,
and the entry appears in the dashboard. Older failed requests remain preserved.
VR shortcut gameplay remains unproven.

Native `/talk` turns now include the addressed NPC's own latest save-visible diary entry when
the profile enables latest-diary context (see `NATIVE-DIARY-MIGRATION.md`). This is loopback
evidence only. Native memory and relationship context, the ordinary-route diary omission and
physical witness capture are not part of it.

## Supported NPC action return checks

The 3 November action audit reproduced the profile connector warning when a
context negotiated no native actions: the base registry was read after an empty
population loop. The prepared one-line initialization preserves existing entries
and is covered by an isolated actionless-context regression. This backend change
is installed. Supported action/catalog, inventory, combat and social-task
checks passed 145 tests / 2423 assertions after the transfer fix; the paired native action and adapter
suites passed 3804 checks. Automated checks do not accept physical gameplay.

The Sturges Army Helmet transfer failed before native dispatch: the model selected
Give_Item_To with the correct recipient/item but amount was the JSON string "1".
The request log prepared GiveItemTo then returned zero commands; the durable response
contained dialogue only and no transfer intent existed. The candidate now normalizes
canonical positive decimal quantity strings at the shared speech boundary only,
with an exact empty optional GiveItemTo quantity treated as omitted. Native command
and intent validation remain integer-only; fractions, padded/signed/exponent strings,
extra arguments, ownership and paired receipt checks retain their strict rejection.
An actual OpenRouter processActions regression reproduced the zero-command failure
and passes with the fix. This shares the single managers/ActionsManager/Native/functions.php replacement
with the profile-warning correction. The Army Helmet transfer and both 10-cap
directions are now gameplay and receipt verified.

The flat client negotiates inspection, inventory query, quest reading, end
conversation, sheathing, Wait/Release, hostile-target attack, equipment,
consumption, and paired item/caps transfers. Conversation approach and saved NPC
visits use their separate ownership controllers. Catalog activation alone does
not add a native executor: sitting, barter, generic movement/recruitment and
pickup remain unadvertised. Keep those separate from fixes to supported paths.

Accepted flat checks include inventory query, user-observed helmet equip/unequip,
verified item/caps transfer, water consumption and owned conversation approach.
A follower attack on its current visible hostile and broader movement cleanup
remain separate checks. The directed NPC visit is failed/deferred.

## Saved follower conversation tasks candidate

Explicit typed or transcribed instructions such as "Go talk to Jun about the
water pump" and "When we return to Sanctuary, talk to Jun about repairs" can
admit a canonical, actor-owned task without an additional model call. The
performer's journal context includes a deterministic task note. Executable
progress uses separate append-only, save-scoped records; diary prose cannot
create a task. Unknown or ambiguous people and places are rejected.

The paired flat client navigates to the exact loaded recipient, proves arrival,
starts a topic-only opening line and awaits the recipient's delivered reply.
Completed progress needs an exact response route and a post-acknowledgment save
checkpoint. The migration, paired installation and new gameplay acceptance are
separate from the focused automated tests. VR remains deferred by the user.

The same candidate repairs the observed quest-context query timeout with an
equivalent, quest-only visibility projection, and closes failed response streams
without exposing exception text. Existing quest/relationship acceptance remains
valid; synthetic query timings do not establish gameplay turnaround.

## Optional Jev action candidate

The companion-command candidate reuses the existing Wait/Release executor and
physical receipts. Jev now receives compact selected-actor facts and emits
privacy-bounded decision metadata. Clear STANDARD-mode requests to a calm live
teammate can complete an action-only response before dialogue generation; the
existing verified-result continuation supplies the acknowledgement. Latest
capture/age checks are repeated under the native intent lock. Ordinary NPCs and
uncertain requests retain their existing dialogue/refusal path. No new planner,
client protocol, model route or provider attempt is introduced. Installation and
actual gameplay remain separate gates; see [JEV-ACTIONS.md](JEV-ACTIONS.md).

Optional Jev intent selection narrows existing NPC actions before dialogue
generation. It is disabled by default, uses a dedicated connector, has a 350 ms
default budget (750 ms ceiling) without retries, and falls back to ordinary
selection on uncertain, invalid, unavailable or late answers. Existing native
ownership, capability, argument and action-result validation remain authoritative.
This is a server-only candidate; live provider timing/accuracy, installation and
flat/VR gameplay acceptance remain open. See [JEV-ACTIONS.md](JEV-ACTIONS.md).

Updated: 2026-10-16. This is the current entry point for SYNTH server development. Older
migration and parity documents under `docs/` are kept as feature evidence.

## Flat alpha update candidate

The local Codex bridge latency candidate reuses its app-server connection while
creating a fresh ephemeral thread for every reply. It caches executable isolation
hashing behind a checked runtime signature, bounds process reuse, detects provider
EOF and retires generation when its HTTP caller disconnects. Replies remain fully
validated before delivery. Synthetic timing and current-executable two-context
isolation checks are distinct from installation and gameplay latency acceptance.
See [CODEX-LOCAL-PROVIDER.md](CODEX-LOCAL-PROVIDER.md).

That bridge candidate now recovers from settings-only Codex changes by retiring
the old connection and rechecking two isolated synthetic scopes locally before
the next real inference. Verified recovery is cached in memory without private
file edits. Executable/code/proof changes and failed isolation remain guarded.
Focused tests and a current-executable synthetic primary recovery fixture pass;
the combined bridge install and game return check remain pending. The prior
latency-only install proposal is superseded by the combined recovery proposal.

The October 24 flat gameplay run completed an addressed Codsworth/Jun exchange,
released both temporary holds, retained both exact directed relationship records
through a new manual save/reload, and excluded those later records from an older
save's ancestry. Earlier NPC-owned quest-plan teaching, natural title-free update,
later recall, save/load and uninformed-NPC/save isolation evidence remains accepted.
Separate VR gameplay is unverified and is not included in this flat alpha update.

The prepared ChatGPT startup repair discovers the updated desktop executable,
rechecks isolation, requires a real primary reply and refuses alternate LLM
fallback. The Windows launcher waits for this check before exposing game launch.
Startup gameplay acceptance remains open until the reviewed runtime files are
installed and the normal launcher is tested. See [CODEX-LOCAL-PROVIDER.md](CODEX-LOCAL-PROVIDER.md).

## Historical feature baseline

| Item | Value |
|---|---|
| Server source | `RANGROO/Synthserver` `codex/chim-queue-parity` at `bcb0c06` (includes `daf4885` and two later live-input/rechat fixes) |
| Paired client | `RANGROO/SYNTH` `codex/chim-conversation-targeting` at `f34da88` |
| Server version | `.version_number.txt` (unchanged by this cleanup) |
| Protocol | Versions 1 and 2 under the repository root `protocol/`, shared with the client. The client sends version 2. |
| Latest migration | `synth_protocol_schema` `20260909001` (`debug/db_updates.php`) |

The public repository is `Dwemer-Dynamics/SYNTH`: this server in `server/`, the client in
`client/` and the shared `protocol/` at the root. `Dwemer-Dynamics/SynthServer` keeps the server's
history up to its merge (unstable `62e5844`).
`synth` is the default and main/release branch; every topic PR targets `unstable`. Promotions are
only same-repository `unstable` to `dev` and `dev` to `synth`; `alpha` is a legacy branch. See
[CONTRIBUTING.md](../CONTRIBUTING.md).
Older branch names and hashes below identify historical private development checkpoints.

Temporary flat conversation holds and active-dialogue wait pumping are prepared in the testing candidate.
See [CONVERSATION-HOLDS.md](CONVERSATION-HOLDS.md). Gameplay and installation remain open.

## Current cleanup source

The flat enemy-awareness candidate adds a separately acknowledged, speaker-owned
visible-hostile list and a bounded 30-second recent-observation cache. It covers
visible threats before they attack and enemies attacking a native teammate,
without expanding audience/history readership or attributing kills. Exact
current/recent identification uses fresh canonical frame evidence; normal and
prepared replies receive separate current/recent prompt sections. The previous
combat-target and incoming-contact contracts remain intact. See
[COMBAT-TARGETS.md](COMBAT-TARGETS.md) for capture limits and open gameplay checks.

The testing candidate repairs audio request binding by passing a completed STT
transcript separately from the immutable canonical wire event. Owned readers,
cancellation and worker leases retain their checks. A successful LocalWhisper HTTP
response with a valid but empty text field ends as speech not recognized, without
dialogue, actions or TTS. Transport, HTTP and invalid-response failures remain errors;
an empty result does not establish that the player was silent. Explicit player
text/audio Wait Here and Release Wait
are capability gated and reuse the flat client's existing controller; a spoken
promise alone is not an action. Current combat facts are repeated after historical
context so older species guesses cannot establish an unidentified current enemy.
The return checks in [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md) remain open until
the reviewed candidate is installed and tested in the game.

The same candidate adds acknowledged public idle NPC exchanges and removes
candidate-less random continuation choices. The existing configured round limits,
private-mode boundaries and exact completed-parent proof remain authoritative.
See [NATIVE-RECHAT-OWNERSHIP.md](NATIVE-RECHAT-OWNERSHIP.md) for current scope and
capture limits; historical checkpoint sections do not establish game acceptance.

The public server source comes from the completed private cleanup at `c12fb1b`, including
the inspector retirement, runtime-helper cleanup and blended scrolling banner.
The paired client source comes from `618e924`. Current work belongs on public `unstable`.
The baseline table above records the earlier feature snapshot; it is not the public source head.
This follow-up retires the management-only native inspector APIs and their exclusive helpers.
It does not change the client, protocol, database schema, providers or active workers.

## Runtime topology

The character catalog contains 204 templates, 125 world articles and 83 object
descriptions. The listed backlog is researched; 76 newly researched actors and
four Deacon cover templates have safe bindings. Four authored drafts remain
withheld for impersonator, activator, radio or dynamic-robot identity handling.
The additive content migration is `20261008003`, including transactional
reference-only mappings and bounded aliases. Curie uses one continuing biography
and two optional observed-form voice slots. Current native speech limits preserve
Takahashi's Japanese phrase and prevent fluent dialogue for selected nonverbal
actors. Existing custom content and learned state retain precedence.
See [CHARACTER-COMPLETION.md](CHARACTER-COMPLETION.md) and
[FALLOUT-CONTENT.md](FALLOUT-CONTENT.md) for flags and open game checks.

The lore accuracy pass adds 20 everyday food/currency/chem/culture topics and
corrects the farming article. Eligible World Knowledge dialogue gets one bounded
basic vocabulary article from the effective catalogue, preserving custom precedence
and prewar restrictions. Definition questions can retrieve short terms such as
tato and Jet. The pronunciation dictionary splits radroach/radroaches in spoken
text only; written subtitles/history and captured queued settings remain intact.
See [LORE-ACCURACY.md](LORE-ACCURACY.md) for scope and audible return checks.

Dashboard content views use the canonical application schema. Home separates
encountered sheets from character/lore library counts; World Knowledge lists
effective custom/factory articles and supports topic, alias and tag searches.
These management views do not create NPC histories or overwrite authored sheets.

The 204-row named biography CSV uses the dashboard's fifteen-column upload order.
Its five optional override fields are blank. It is a custom-template import, not a
factory identity bundle; see [FALLOUT-CONTENT.md](FALLOUT-CONTENT.md).

- Windows hosts Fallout 4 and the SYNTH client. A WSL Linux distribution runs Apache with PHP
  (cli and Apache module; `curl`, `mbstring`, `pgsql` and `xml` extensions) and PostgreSQL 17
  with `pgvector` and `pg_trgm`.
- Apache serves `/var/www/html/synth` on **`127.0.0.1:8087`** with
  `Require local` (`tools/apache/synth.conf`). This matches the client default
  `BaseUrl=http://127.0.0.1:8087/synth/`.
- The database is `synth` on loopback PostgreSQL. The local role defaults to
  `dwemer`/`dwemer` (`conf/conf.sample.php`, `lib/db_connection_settings.php`). These are
  loopback-only development defaults. Never expose PostgreSQL or Apache beyond loopback.
- The background processor (`bin/synth-services.sh`) runs the worker supervisor (`bin/worker-supervisor.php`: a general lane with the
  memory, relationship, middleterm, dynamicprofile and player2health workers, and a speech lane with the TTS dispatcher);
  `workers/Legacy/manager.php` is the one-release fallback behind `SYNTH_LEGACY_MANAGER=1`. `health.php` reports the database, schema, migration ledger and
  (advisory) processor state.
  It can be supervised or started directly with `bin/synth-services.sh`. The SYNTH UI and legacy game
  traffic through `main.php` also start it on demand. Explicit v2 dialogue (`/talk` and speech
  receipts) is dispatched before that step and never loads or probes the processor helper; its
  queued speech keeps the per-line TTS job launch. A controlled HTTP probe with a stand-in start
  script confirms the split. Real supervisor pickup, compaction and production Apache are unverified.
- `start-dev.ps1` is an **optional** standalone PHP development server. It defaults to port
  **8085**, so a client that uses it needs a matching `BaseUrl`. It serves the repository root and
  answers below `/synth/` (and `/server/`).

## Fresh install

The Fallout catalogue now ships as reviewed SQL at `fallout4_catalogue_sql`
version `20261009002`: 204 character templates, 207 actor bindings, 201 equipment
descriptions and 125 lore articles. The migration adds missing factory records,
preserves custom edits, and does not create encountered NPC profiles. See
[FALLOUT-CATALOGUE-SQL.md](FALLOUT-CATALOGUE-SQL.md) for ownership, era-tag repair
and transaction rules. Eighteen guarded stock appearance refinements and 118
rare descriptions accompany 43 named-variant review records. Special properties,
find locations and unverified instance effects remain review-only; recognition
controls are held as separate development work. The JSON/CSV authoring files and attribution remain in
`data/`; `python3 tools/build-fallout-content-sql.py --check` verifies SQL parity.

The [README](../README.md#install) has the steps. Safeguards:

- `tools/create-synth-db-wsl.ps1` creates the database only if it is missing. It requires
  UTF-8, enables the extensions, then runs the bootstrap. On an empty database the baseline
  migration installs the schema and stock data in one transaction, without the legacy chain or a
  SQL import ([SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md#fresh-install)). Without
  the production `vendor/` it fails before touching the database. It drops data
  **only** when the explicit `-Reset` switch is passed. The default never resets.
- `tools/deploy-synth-wsl.ps1` refuses any target other than
  `/var/www/html/synth`, then stops before any change unless the read-only
  `tools/check-php-runtime-security.sh` passes in the chosen distro (patched PHP CLI and Apache
  PHP runtime; floors in the [README](../README.md#install)). It installs the locked production
  dependencies in a private staging directory and syncs `vendor/` before the source; a stale lock,
  failed install or unmet platform requirement stops it before any change. Its `rsync --delete` excludes `/vendor/`, configuration, voices, caches,
  uploads, logs and runtime state. It creates `conf/conf.php` from the sample only when
  `conf.php` is missing, protects it with mode `0640`, runs the database bootstrap, and installs
  the Apache site only after `apache2ctl configtest` passes.
- `tools/migrate-synth-db-utf8-wsl.sh` creates a safety dump and a rollback database, then
  compares row counts before it switches the database.
- The helper scripts assume the default local role password. If you change it, update
  `conf/conf.php` and run `tools/bootstrap-database.php` directly.

## Tests

The local Cartesia prosody candidate adds modern Sonic 3 request controls and an
explicit, default-off English emotion option. See [CARTESIA-PROSODY.md](CARTESIA-PROSODY.md)
for compatibility, isolated tests and pending provider/game acceptance. It changes no
protocol or database schema.

- `tools/audit-release-tree.ps1` lints every tracked PHP file, validates JSON, checks the
  World Knowledge checksums and the TTS/STT/ITT drivers, and rejects runtime files and
  unverified assets. It is a source safety audit, not packaging.
- CI policy (2026-10-06): hosted `server.yml` runs the source-tree audit, the protocol
  manifest check and PHPUnit on disposable PostgreSQL. It builds no release package. The
  last hosted run before this note passed at `d171ec7`.
- PHPUnit (`tests/<Area>/`, run `composer install` in the root first) needs a **disposable** PostgreSQL with
  pgvector and the `dwemer` role, as in `.github/workflows/server.yml`. Never run it against a
  database that holds real data.
- R04 (2026-12-09, owner decision) cut the suite to a small core: the live-database guard,
  schema and migration, wire replay and protocol schemas, request boundary, API key safety and
  the fast root tests. The list is in [SERVER-FILE-LAYOUT.md](SERVER-FILE-LAYOUT.md#tests). The
  other suites, including the opt-in compiled-client loopback check, were deleted; feature notes
  that name them describe the coverage at the time.
- `ui/tests/stt-test.php` needs a locally supplied WAV (`debug/data/test.wav` or a CLI path).
  No sample or expected transcript ships. Without a sample it reports that the test is
  unavailable and makes no provider call.

## Quest-aware knowledge

Native protocol v2 NPC prompts use the responder's saved, directly addressed
player reports instead of exposing the player's journal. Reports remain attributed
statements; they do not prove completion. Eight reviewed quest rules add 16 exact
participant bindings and 25 personal background facts. Protected quest articles
use reviewed premises or participant facts, including when custom text or `knowall`
would otherwise expose a hidden outcome. See [QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md).

The quest report reader now materializes its actor-owned native history once per
query, preventing repeated ownership joins inside the bounded report projection.
Other readers keep their existing query mode. Disposable result-equivalence checks
preserve all fields, exclusions, ordering and evidence bounds; request and query
timeouts remain unchanged. Paired gameplay remains a separate acceptance check.

Conservative English follow-ups can reuse a plan or settlers reference from an
earlier eligible direct player report that named exactly one observed quest.
The original report must contain the referenced noun, and all eligible matches
must identify the same quest. Ambiguous, quoted, disavowed or unrelated-topic
references remain ordinary conversation. This does not introduce first-time
aliases from private journal objectives, NPC replies or generated summaries.
The same source, actor, saved ancestry and query bounds apply; general natural
quest recognition and paired game acceptance remain separate work.

The direct exact-title plan binding permits one generic `quest` or `mission`
category after the observed title. The category must terminate at the same
predicate or sentence boundary as the title; it cannot absorb another name,
possessive suffix or coordinated topic. This covers ordinary category wording
while retaining the exact quest identity and all original reader/source fences.

The flat teaching check exposed two bounded follow-up problems: an asserted
`my plan for <exact observed quest title>` qualifier was rejected, and older
unnamed plan references permanently blocked a later explicit assignment. A direct
noun-to-title assertion now permits only that exact qualification and clears only
its unnamed noun barrier. It retains distinct named-quest ambiguity, unrelated
qualifiers, quotations, disavowal and every source/reader/save fence. Ordinary
first-time natural aliases remain open; paired follow-up gameplay is pending.

The 2026-10-13 cancellation repair retains the completion receipt of an already
finished player text/audio input while clearing its replay body and cancelling
delivery and unfinished workers. The explicit cancellation error blocks late work
under the existing native request lock. Interrupted inputs and nonplayer context,
trigger and action-result requests remain cancelled. This preserves future quest
learning across a later turn cancellation; it does not restore receipts erased by
the previous implementation. A newly completed teaching conversation is required
for the paired game return check.

The integration preserves captured equipment ownership, prewar knowledge limits,
ordinary vocabulary injection, request-state cleanup and the existing narrator-only
native journal action gate. No database migration, catalogue import, history rewrite
or wire-schema change is required. The current flat radio-testing client supplies
the identities, fresh journal snapshots and saved anchors this reader uses.
Native actor-witness evidence, natural quest aliases, public overhearing and outcome
unlocking remain open, as do flat gameplay and separate VR acceptance.

## Native relationship dispatch

Automatic player and NPC-pair relationship evaluation now skips terminal,
narrator and unprepared rechat markers when selecting a completed origin in the
current turn. A prepared NPC continuation must retain its reserved state and
matching chain, generation, turn, context and runtime lane. The downstream
responder, private source, cancellation, lease and saved-publication checks remain
in force. Both evaluation lanes keep their independent cooldowns.

Disposable fixtures cover unchanged-result publication, addressed NPC-pair
directions and deduplication, distinct-responder private-input refusal, lease
replacement, retry limits and earlier-save visibility. A successful evaluation
may leave the score unchanged. A flat appreciation exchange produced one accepted
evaluation and positive publication, but the next conversation lost visibility
because cancellation cleared its replay body. Historical accepted text/audio
response receipts now survive that cache clearing only inside the saved cutoff
and with the existing immutable provenance checks. Delivery replay and late
capture remain blocked. Saved-reader gameplay after this repair, broader flat
relationship behavior and VR acceptance remain open. See
[NATIVE-RELATIONSHIP-MIGRATION.md](NATIVE-RELATIONSHIP-MIGRATION.md).

Historical NPC-pair evidence has a dedicated reader for already accepted paired
results. A ready hashed result binds its canonical owner, prepared public NPC
reservation, immutable response receipt and exact frozen context. Direct-parent
rechat can use its explicitly acknowledged later scene snapshot, including the
original claim window and physical scene identity. Normal cancellation can clear
delivery replay after publication while both saved relationship directions remain
eligible within their saved frontier. A later chain closure does not invalidate
that earlier accepted result. Shared history scopes and replay guards retain
their privacy and ownership boundaries. Live relationship capture, admission and
paired publication independently prove the prepared responder.
Small materialized provenance stages bound join planning while retaining the same
evidence checks. Existing query and lock timeouts remain in force.

The additional path covers flat direct-parent public NPC rechat with a proven
parent response receipt and an independently prepared responder. Relationship
capture, paired evaluation and saved publication use that responder's identity
while preserving the original request and effective context. The parent speaker
and captured target may differ from the responding NPC. Scene membership, public
policy, private reader scopes and immutable provenance remain required. Existing
misattributed receipts are not rewritten; a fresh exchange is needed for gameplay
acceptance after installation. Action-result ancestry, inventory overlays
and parents without that optional receipt retain the existing complete
original-context behavior.
Historical proof relies on the immutable reservation made after the original wire
line was verified. Cleared replay bytes cannot independently re-prove a later
well-formed substitution of that route's line hash. Synthetic regressions cover
scene and no-scene publications, both cancellation paths,
loaded ancestors, malformed or changed evidence and earlier-save exclusion.
Flat public NPC-pair gameplay and separate VR acceptance remain open.

## MiniMe v2

[Native recall](../managers/MemoryManager/README.md) uses the existing memory service settings.
MiniMe v2 listens on 8092. The notification publish port defaults to 18095 so the two never collide.
Voice recall uses text only, including retargets, ambiguous older name-targeting clients and voice-rooted rechat. The optional classifier only affects the initial memory search. Service failure preserves text recall.

## Native memory recovery

Automatic memory dispatch skips terminal and non-NPC rechat continuations when
choosing a completed request. A `no_candidate` marker can no longer hide settled
NPC dialogue from the same active turn. Prepared NPC continuations retain their
selected responder, and all origin, save, visibility and publication fences remain
in force. See [NATIVE-MEMORY-RECOVERY.md](NATIVE-MEMORY-RECOVERY.md) for validation
and the separate game acceptance gate.

Native memory workers checkpoint validated summary text in the existing job payload
before optional embedding and publication. An eligible retry reuses that accepted
text while retaining actor, request, lease, source and save-visibility checks. The
change requires no migration or client update and preserves the existing attempt
and deadline budgets. Diary checkpoints remain separate. See
[NATIVE-MEMORY-RECOVERY.md](NATIVE-MEMORY-RECOVERY.md) for the recovery boundary and
open gameplay/soak checks.

Native history now reads game age from the immutable event-bound source/scene
context, preserving raw UTC dialogue timestamps. Missing or invalid game clocks
cannot settle; the existing one-hour cutoff and five-event grouping remain in
force. Frozen batch clocks must agree with the source projection before capture
coverage, checkpoint recovery or prior-summary reuse. This backend-only repair
preserves completed-input cancellation retention and requires no migration or
client/protocol change. One flat game return check confirmed automatic publication
after settlement and correct natural recall. The same NPC retained the memory
through a manual save/reload, with recorded memory content in the new session's
prompt and reported correct recall. Two uninvolved NPCs did not receive the
stored plan in their own recorded prompts and did not claim to know it.
Earlier-save isolation, formal whisper mode, sustained worker stability and VR
remain open. See
[NATIVE-MEMORY-RECOVERY.md](NATIVE-MEMORY-RECOVERY.md).

## Deferred work

- Prepared current NPC combat-target identification uses one native target handle
  per bounded observed actor and an explicitly acknowledged v2 capability. Only
  the actual response speaker receives its target; opponents gain no audience or
  history readership. Older/unavailable states cannot imply an opponent.
  The current owned observation is repeated after history/cues; absent target
  identity explicitly requires uncertainty rather than an earlier species label.
  See [COMBAT-TARGETS.md](COMBAT-TARGETS.md). Installation and flat/VR gameplay remain
  separate open gates.

- **Windows launcher.** A local `SYNTH.exe` candidate resumes existing owned
  WSL/Docker database, backend and Whisper services, checks full readiness, opens
  the dashboard once, and offers a separate explicit F4SE button. It preserves
  installed source and data without bootstrap or migrations. Deterministic checks
  cover startup/failure boundaries; manual Windows interaction and stopped-service
  startup remain open. The optional Codex bridge keeps its separate startup path.
  See [WINDOWS-LAUNCHER.md](WINDOWS-LAUNCHER.md) and
  [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md).
- **Native embedding-space subsystem.** Not alpha-ready. It is preserved on
  `codex/dialectic-parity-core` at `3808838` (`lib/synth_embedding_*`,
  `service/embedding_dispatch.php`, the native embedding processor, rollback SQL). Its own
  documentation records it as not deployed and not at semantic-memory parity. Its six
  migrations, `20260908001` to `20260908006`, sort **below** the baseline's `20260909001` and
  must be re-evaluated and renumbered before any merge. The other commits on that branch have
  reworked equivalents in the baseline. No exhaustive per-hunk deletion reconciliation was
  performed.
- Scope amendment of 2026-09-08: companion affinity is excluded. TTS scope is XTTS,
  Chatterbox, PocketTTS, Cartesia and Inworld.
- Vision connectors are disabled.
- Client-side gaps (pickup disabled, VR-only gaps, in-game acceptance) are listed in the
  SYNTH client's `docs/design/HANDOFF.md`.

## Retired ledgers

The 2026-10-06 cleanup removed `docs/DIALECTIC-PARITY-GOAL.md` (the chronological parity goal
ledger) and two near-duplicate dead-code audits of an old snapshot
(`docs/synth-parity-dead-code-audit.md` and `docs/provenance/stale-snapshot-dead-code-audit.md`).
They remain in Git history at `bcb0c06` and in a private archive. The ledger held
workstation-specific deployment receipts, hashes and backup paths. It was not a current
specification. Documents that cite it for evidence or remaining gates now point here. Current
open requirements are listed above and in [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md).

## Dialogue gesture cues and mouth accents

GestureCatalog checks reciprocal toasts, exact greetings and speaker-relative directions before mood selection. The existing flat gesture capability and global switch still gate delivery. No schema or voice changes.

## Ordinary dialogue delivery receipts

The optional protocol v2 grant requires turn ownership. Ordinary NPC lines with pending
or ready speech can be enrolled. Check the stored exact line and confirm that only
an accepted heard receipt adds its history. Known text-only responses keep their
existing history. If enrolled audio fails later, the line stays unheard without an
explicit accepted presentation receipt. A caption timer supplies no receipt.

Exercise cancellation both before and after receipt commit. An accepted heard row
survives cancellation. When cancellation revokes a pending line first, a late receipt
cannot promote it. Owned rechat waits for the exact enrolled parent to be accepted
as heard before reserving the child. For Whisper and Close, verify hearers against
the frozen origin capture.

For deferred relationship directives, the active origin and worker window still apply.
Every enrolled line required by the saved response must be heard inside its evidence
cutoff. An interrupted later line can keep the full response out of a relationship
job even when an earlier line was heard. Verified physical gift facts have their
own evidence.

## Historical receipts and placeholders

Feature docs keep dated deployment and validation receipts as historical evidence. Their dates,
commit hashes, file hashes, migration IDs and the fixed install path `/var/www/html/synth`
are original. Workstation-specific locations were replaced with these placeholders:

| Placeholder | Meaning |
|---|---|
| `<wsl-distro>` | The WSL distribution that hosted the SYNTH server |
| `<MO2-mods>` | The Mod Organizer 2 `mods` folder of the test modlist |
| `<Fallout4-install>` | The Fallout 4 game folder |
| `<scratch>` | Ad-hoc probe scripts and scratch output (Windows or WSL view), retained outside the repository |
| `<private-backup>`, `<server-backup>` | Pre-deployment backups (Windows and WSL), retained privately |

The probe scripts and backups named in those receipts are external evidence. They are not part
of the repository and are not needed to install or test the SYNTH server.

## Baseline evidence

These checks ran on the baseline commit, not on the cleanup head:

- The release audit passed: 428 PHP files, 206 JSON files and 3 World Knowledge checksums.
- Full PHPUnit stopped at about test 300 of 472 with a pre-existing fatal error: a repeated
  `_relGetConversationListener()` declaration when a test includes
  `managers/Relationships/Legacy/postrequest.php` a second time. The cleanup guards that file's
  helpers with `function_exists`, following the file's existing pattern. The hook still runs
  its per-request side effects.

## Cleanup working-tree evidence (2026-10-06)

These ran on the uncommitted cleanup working tree, before the final documentation-only pass:

- Full PHPUnit in an isolated, disposable PostgreSQL 15 cluster: 472 tests, 6605 assertions,
  all passing.

No in-game or live-provider evidence is implied.

## Memories selection

Memories stores the inspected row ID in the URL. Restore it only on a unique match on the requested page. Retry reads that page again.

## PipVision Gallery descriptions

The Descriptions view lists places across saves and people in the current playthrough. Keep `view=looks` for
Descriptions and `show=looks` for locked captures. Both bookmarks and the `/roleplay/looks`,
`/edit/looks/{id}` and `place-look` API names stay unchanged.

## Roleplay page cleanup

Roleplay follows CHIM's standard Events, AI Responses, Adventure Log, Memories and Diaries
navigation, with PipVision and Active Quests retained for Fallout. The separate Native Memories,
Narratives, Relationships, Diaries and Visual Corrections inspectors have been retired, along
with their exclusive JavaScript and styles. Their old URLs redirect to the standard memory,
diary, relationship-log or gallery pages. The nine management-only `ui/api/native*.php`
endpoints and six exclusive inspector/control libraries are retired. The remaining dormant
inspector functions have also been removed. Active relationship locks
and write checks live in `synth_relationship_control.php`; regeneration scope validation lives
in `synth_middleterm_scope.php`. Snapshot data, processors and migrations remain intact;
this cleanup does not migrate
save-owned records into the standard memory tables. Historical feature docs describe the retired
management UI; they do not imply those APIs are available in the current tree.

## Optional local Codex provider

An optional text-only managed Codex bridge uses the existing `openaijson`
connector. See [CODEX-LOCAL-PROVIDER.md](CODEX-LOCAL-PROVIDER.md) for isolated
request ownership, schema conversion, fallback and validation boundaries.
Local synthetic provider/driver evidence is separate from gameplay acceptance.
No installed game client is changed by this adapter.

## Settings scope and inheritance

The [profile edit API](../api/v1/README.md) requires `?expected_revision=<revision>` on every profile PATCH.
For JSON edits, keep the public content and order of lists containing masked values unchanged.
The editor rejects ambiguous matches. A blank or omitted secret key retains its value within a matched
entry. Explicit null clears it. Removing an enclosing property still removes that property.
Update older clients before rollout. Keep a draft tied to the row it started from. A default move changes
both profiles. Refresh the former default before editing it, even if only its flag appears to have changed.
Clone and import create profiles with POST and omit the source revision.

Settings resolve Global → Profile → NPC. The override editor shows what each override replaces and
the value Clear would inherit; for NPCs that includes NPC metadata and the Emote Moods and Prompt
Head fields, which the runtime applies before `extended_data`. Explicit Off and 0 apply; `null` and
`''` (and `[]` for NPCs) are skipped. Global-only settings are marked on the global page and cannot
be overridden. The unmarked ordinary dialogue pipeline applies profile and NPC overrides from its
next request. Native marked `/talk` uses the profile's primary LLM and TTS connector; it ignores
metadata overrides and the other model slots, except the backup dialogue connectors the profile opted in to
(`LLM_FALLBACK_ENABLED`), which it tries in order only while no line of the turn has been sent. This is now visible: Home shows a "Native /talk Model" row
(Standard, fixed), the unused `processor/runtime_status.php` (deleted in R14) added `native_talk_model_slot` (1) and
`native_talk_ignores_model_slot` (true), and the server logs one `[talk]` info line when the slot a `/talk`
request carries changes to a non-Standard value (last seen slot kept in `conf_opts.synth_talk_slot_seen`; no
per-turn line, no schema change). Routing is unchanged and the client receives no new notice.
The existing fallback to the default NPC profile is unchanged. Evidence is HTTP with a fake provider in a disposable database; there is no deployment,
game, flat or VR claim.

## Observed equipment and save identity

Present-tense equipment now has a compact projection from each dialogue request's
owned snapshot, with exact plugin-bound catalog descriptions. The character list
labels the latest captured save and other save-owned entries without merging their
histories. See [OBSERVED-EQUIPMENT.md](OBSERVED-EQUIPMENT.md) for bounds and return
checks. The content test reported correct populated sheets, Lucy's family history
and Quincy expertise. Equipment switching and client speech completion still need
paired retesting; an accurate capture alone does not prove a correct model answer.
The equipment retest confirmed correct observations reached the provider while
answers still repeated old claims. A later request-local observation and native
tool-scope clarification now address history/action anchoring. Authored profiles,
saved action definitions and histories are preserved. Paired acceptance remains
open until the corrected path is tested in game.

## Licensing and publication

The SYNTH server's own additions are licensed under the GNU GPL v3.0 (root `LICENSE`, the
unmodified GPLv3 text, chosen 2026-10-06). The root `MIT-LICENSE` is the unmodified inherited
HerikaServer/DialecticServer notice ("Augusto Beiro and others"). It names no SYNTH copyright
holder, and the GPLv3 does not narrow those MIT terms. Keep `MIT-LICENSE` and the bundled
CC BY-SA 4.0 and OFL notices. History and publication decisions remain open. See
[THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) and the
[publication gates](ALPHA-ACCEPTANCE.md#publication-gates).

## Dashboard request safety candidate

Pronunciations disables Delete for the rule being edited. If a list refresh loses that rule, the
editor keeps the draft available to copy and blocks saving it.

`lib/management_request_guard.php` refuses cross-origin browser requests to web scripts under `ui/` before
configuration or database work. It is the first include of `lib/runtime_bootstrap.php` and
`ui/profile_loader.php`. Quickstart, the API key test, URL check, package API, log/cache/diary/stats views and
pages that act before bootstrap require it directly. Browser evidence (`Sec-Fetch-Site`, `Origin`, else
`Referer`) must show the same scheme, Host and port, or a typed URL. `same-site` (another local port),
`Origin: null` and unknown values are refused. A request with none of these headers is a native or operator
client and passes, except an unsafe request with a browser User-Agent; the Quickstart MiniMe POST probe counts as
unsafe and HEAD answers 405. This is CSRF defence, not authentication; loopback `Require local` stays the only access control.
A Host-header allowlist blocks DNS rebinding, where a hostile name resolves to loopback and so matches its own Origin.
Every `ui/` request (GET included, before the origin checks) must carry a Host that is `localhost`, `*.localhost`, an
IPv4 or bracketed IPv6 literal, this machine's own host name, or a name listed in `SYNTH_ALLOWED_HOSTS`; anything else
gets a generic `403` and one `management_host_refused` line in the PHP error log (Host, method and path only). IP
literals are allowed because a browser sends one only when the page was opened by that address, so a rebound name can
never present as one; this keeps the WSL IP, PC IP and LAN IP working without configuration. A LAN or DNS name for the
dashboard must be listed: set the environment variable `SYNTH_ALLOWED_HOSTS` (the process environment of PHP, so for
Apache/FPM set it in the service environment), else `$SYNTH_ALLOWED_HOSTS="synth.lan other.lan";` in `conf/conf.php`,
as comma, semicolon or space separated plain host names (ports ignored, no wildcards, invalid entries dropped). The
environment wins over `conf.php`. Native game and plugin endpoints (`main.php`, `health.php`, `api/` and the other
scripts outside `ui/`) are outside this guard and unaffected. Bad Host names do not change the Apache `Require local`
rule, which still limits the client address. Web
requests to `debug/` and `tools/` scripts are refused. The root `.htaccess` and the pmstt and diary-audio
endpoints no longer send `Access-Control-Allow-Origin: *`.

Converted GET actions are confirmed POSTs carrying one session token (`synthManagementActionGate`,
`synthManagementPost`). They cover the index event, memory and log deletes; Events/Memories delete-last,
delete-all, memory delete and hidden event types; AI Response and Request Log clear; vector memory delete-all and
compact (compact calls the AI connector); profile create, clone, delete and default reassignment; LLM and TTS
connector create, clone and delete; NPC delete; and API key delete (transport only). Old links answer 400 and
token failures answer 403, both before bootstrap. Array values for action keys answer 400. `bin/install-db.php` has no web route.

Home's Mods count and detail list include every shared plugin record. Older records can remain
after a load change. Each page returns a fresh total, so the order may change between reads.
Use the list for inspection only. It cannot establish the active load order for a save.

Home's Locations button reads the shared legacy export behind the count in pages of 50.
Each page and its total come from one query. A new export can reorder records between pages.
The list has no save ownership or visit history. Opening it never initiates travel.

The bare `/ui/` is the Slim Home page (R13); the retired `ui/index.php` table browser and the iframe hubs answer 302
from `ui/public/legacy-redirects.php`. The classic Home (`ui/home.php`) shows the setup page first when PHP's PostgreSQL
extension is missing.
`conf/conf.php` is an optional override of the tracked sample and environment, so the index and Events/Memories
no longer bounce to Quickstart without it. The direct-require standalone pages load the sample first. Home and
profile-loader page views pass `rotate_logs => false` and `seed_narrator => false` on GET/HEAD, and
`synthRuntimeBootstrap` now defaults both to false for any web GET/HEAD (explicit caller options still win; CLI,
POST and `main.php`'s own game-path rotation are unchanged). A dashboard page view therefore neither renames
logs nor inserts missing optional narrator rows (they are read as defaults), and a malformed NPC `extended_data`
or `metadata` value is recovered in memory without being written back; POST saves and the CLI still persist
the repair. Not covered: an append to an already oversized log still rotates it, and the first view of the
TTS and STT connector pages can still write a default connector row. Home no longer
starts the background processor (`main.php` does). STT, ITT and TTS connector views no longer apply schema
migrations; Quickstart's explicit save still does. Snapshot restore stays paused. Provider key fields, their
rendering and key-test provider resolution are described under
[write-only credential forms](#write-only-credential-forms-candidate). Open checks are in
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#dashboard-request-safety).

## Write-only credential forms candidate

The Slim API Keys page (`/ui/configuration?tab=keys`, `ui/assets/keys.js`, P36) keeps the same rules over the edit API
entity `api-badge`: a key field is always empty, a blank field keeps the saved key, Clear (SYNTH-only keys only) is
confirmed, and global changes carry the row's revision. Retry loading keys starts at the first page.
The page replaces drafts only after validating the complete list and checking for duplicate references.
The editor reports a failed local query or a failed query on a ready shared store as a read error.
If the shared store is unavailable at the outset, local rows remain accessible with the store warning.
It never repeats a write or runs Test. A successful read cannot confirm a previously unacknowledged change.
The connector workbench names a key by reference only (`PUT /api/v1/edit/<kind>-connector/<id>/key`).

The API Keys page (`ui/core/api_badge.php`) and Quickstart never render a saved key into an input value or a
browser script; they show only whether a key is saved. A blank field keeps the saved key. Only an explicit,
confirmed Clear, carrying the page's session token, empties one key. The API Keys page trims submitted keys and
refuses one longer than 4096 bytes, not UTF-8 or carrying control characters. The key test
(`ui/core/tests/apikey_test.php`) is a token-checked POST to the two server-known OpenRouter and OpenAI endpoints. Without a typed key it reads the
saved key server-side by badge id, and it never echoes a provider response body. SQL caller traces in
`lib/postgresql.class.php` record frames only, never arguments.

`core_api_badge.label` is unique only in exact case, so `OpenRouter` and `openrouter` can both exist. A provider
card, Quickstart and `getByLabel()` all use the lowest-id case-insensitive match. Other case-variant rows stay
listed under the provider with their actual label and id, and their Save, Test and Clear act on that row. Bulk
Save Keys refuses a form whose displayed provider row has changed (`err=stale`) before writing anything. A missing
preset row is created only by Save Keys, never by viewing the page. No rows are deleted, relabelled or migrated.

Known limits: a custom key created through the create action gets `max(100, highest id + 1)` computed in PHP,
not a database-assigned id, so two concurrent creates can collide. Custom-key Delete accepts only an exact positive
row id of an existing custom row; a malformed, missing or preset id answers `err=not_found` and deletes nothing,
and a failed delete (for example a row a connector still references) answers `err=save_failed`. Open checks are in
[ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#write-only-credential-forms).

## Adventure Log navigation

Adventure Log month navigation skips months without entries. Browsing months leaves the chapter unchanged until a day is selected. The index and chapter have separate retries.

## Settings page search

The Settings menu searches the pages present in the rendered navigation. Only the Settings editor
adds editable rows. Page selection reuses existing links and preserves the unsaved changes prompt.

## Worn gear

Flat v2 supports negotiated multi-piece UnequipItem. Older peers retain single-item behavior.
Native acceptance remains open.

## Player-controlled inventory exchange

The flat wheel now offers Exchange for the exact acknowledged placed NPC.
The direct local check runs before display and again after explicit confirmation.
Fallout owns item selection. No stack picker, automatic transfer or VR control.
Check cancellation and focus restoration on the supported flat runtime.

## Social toast

Direct flat replies can return a player toast through the existing optional speech gesture. See [speech gestures](../../client/docs/design/SPEECH-POLISH.md#gesture-idles-on-the-first-line-a81-3).
