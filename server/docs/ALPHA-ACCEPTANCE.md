# SYNTH server open-alpha acceptance

## Single Model Mode

- [ ] With a local model shared by dialogue and PipVision, verify combat and player priority, cancellation on load,
  background retries and unrelated models running independently. Confirm no duplicate diary dispatch and no change to
  Decisions assignments after switching the mode off.

## DwemerDistro Assistant

- [ ] Verify unpaired refusal, explicit pairing, both read-only callbacks, cancellation, revocation and expiry across a save change. Verify failed answers display as plain text, unknown outcomes block another Ask until pairing again, and cancellation distinguishes requested, not requested and unknown. Check that Diagnose pins stay private and both flat and VR game sessions remain unaffected.

## Saved songs

- [ ] Check the terminal menu with an approved performer, stale recording and missing voice approval. Confirm one consented lyric call, separate music consent and no generation during playback.

- [ ] Check flat and VR idle playback with two eligible NPCs, menu pause, cancellation, changed bindings,
  opt-out, cooldown, shared daily limit and no model or music submission on playback or continuation.

- [ ] Compose from a refrain. Check a matching one-shot worker, expiry, mismatch, cancellation and duplicate content after a timeout. Confirm a separate audio review before playback.

- [ ] Request a song on flat and VR. Check pending input, decline, stale consent, concurrent fulfillment and timeout replay. Verify one submission per approved request and browse the repertoire before and after audio approval.

- [ ] With operator approval, generate a local draft, audition it, approve its exact digest and play it on flat and VR. Check that drafts and revoked tracks cannot be selected, and a curated namesake always wins.

- [ ] On flat and VR separately, select two saved tracks, verify exact speaker and mix, pause and resume via menus, then interrupt, load another save and check for stale audio or music attenuation.
- [ ] Verify missing media, combat, another profile and a same-name NPC fail closed. Check text fallback, interrupted delivery and natural completion against stored receipts.

## Resurrection ownership

- [ ] Revive one of two same-name NPCs on flat and VR. Check only its death and folded murder expire. An unlinked twin leaves only the raw batch.

## Committed extension events

- [ ] With inline and queued observers, verify one public receipt per action and separate NPC edits,
  diary, memory and relationship writes. Retry, cancel, roll back and disable between deliveries.
  Check shared NPC scope, two saves, private narration and absence of private content in queued files.

## Errand scripts

- [ ] Check one event per completed cycle, interruption or cancellation. Retry a final answer
  and roll back admission. Neither should emit another event.

- [ ] Flat, anchored save with meetings enabled. Start a two-place errand, observe each arrival,
  delay and answer a question. Check cancellation, conflicting meetings, cooldown, reload,
  missed travel and an unloaded actor. Verify no duplicate movement or invented stay.
- [ ] Arm morning, evening and peaceful observation triggers. Verify wait for peace in combat.
  Confirm Visit and a fixed line separately. Check player position and audible speech independently.
  Reload during dispatch, lose a reply and cancel. Verify no replay and no credit for a late response.
- [ ] Check unsupported clients, disabled meetings and VR receive no errand entry.

## Room rentals

- [ ] Ask each proprietor by text and voice. Verify no transfer, model action or lease receipt. Check a namesake and a cancelled turn.

## Timeline archive review

- [ ] On disposable flat and VR loads, branch after a confirmed reload and halt. Change a remembered
  place. Reject a different saved context. Reload the original, halt, restore and undo. Check all
  three sets, unchanged history, independent rollback consent and unaffected tasks.
- [ ] Copy location flags and Background Life rules on a disposable inactive ID. Change both,
      review and restore, then restore the undo copy. Verify the original player on flat and VR,
      a second ID untouched, new rule IDs and no game save changes.
- [ ] Refuse a transcript, replaced player, stale generation, active session or unfinished worker.
      Force a replacement failure and check both original sets and the archive count.

- [ ] Review a mixed flat and VR inactive timeline. Verify load grouping, versions and reply counts.
      Confirm private, interrupted, pending, foreign and unmatched lines are absent.
- [ ] Cancel or change the selection. Expire a review, reactivate the source or change one line.
      Confirm each stale save fails without a partial archive. Retry a successful commit only once.
- [ ] Copy a snapshot and compare both transcripts after removing the disposable runtime source.
      Verify separate archive IDs and unchanged session ownership, approvals, queues and game files.

## Saved playthrough pages

- [ ] With more than 200 saves, browse to the end on Home and Control. Fail a page read and
  verify Retry restores that page. Check Active with the active save on another page.

## Event Log row actions

- [ ] Race publication against a source delete in both orders. Confirm only one succeeds.
      Race Undo against save rollback and verify only unrelated archived lines can return.

- [ ] Select one event, cancel Delete on another, then confirm it and undo. Check that only
      the named line changes and diary-linked lines stay. Check saved and missing portraits,
      namesakes across saves and the absence of row actions during Auto refresh.

## Event Log recovery

- [ ] Delete one selected event and fail the next list read. Verify the acknowledgement and Undo
  remain visible. Retry and confirm only the list is read. Undo and verify the event returns.

## Interact comparison

Reject stale, partial, changed and ambiguous published stacks and active dialogue turns.
Confirm an authorized comparison changes neither inventory nor dialogue history.

## Event Log auto refresh

- [ ] Start Auto refresh from a filtered page. Check Pause, Resume and Stop. Hide the tab and
      confirm updates stay paused on return. Stop and verify the original page and Undo offer return.

## Request instruction and budget checks

- On a disposable profile, save a memory frame containing `{{wording}}` once. Confirm the existing wording and evidence stay intact.
- Reject missing or repeated placeholders, fractions, leading zeros and out-of-range tokens in the editor and CSV.
- Save and clear Continue Speaking on flat and VR. Verify other directions and captured reactions remain unchanged.
- Check the interruption cue only after a visible cut-off chat on an eligible player turn. Verify no extra reply or unheard text.
- Check inventory and surroundings with default, custom and disabled action replies. Confirm the fixed question rule on defaults.
- Import decision wording at the displayed limit and reject one extra character. Verify the same options, abstention and consent gates.
- Set output tokens through one Background Life style, reopen through another and verify the shared value.
- Export, clear and import the settings. Confirm defaults return on clear and automatic NPC diary grants remain unchanged.

## Prompt bookmarks and recovery

- [ ] Choose a prompt and reload its address. Fail the list read, then use Try again.
  Confirm the same prompt opens and no edits are submitted. Cancel switching away
  from an unsaved draft and verify both the draft and address stay unchanged.

## Player portraits

- [ ] Open Player before loading a save, switch loads during gallery refresh and lose a pin reply.
      Check both portraits clear, stale buttons cannot write and unsaved text survives.
- [ ] Pin a picture with an unsaved biography. Verify the Player and diary images change together.
      Switch saves before another write and check rejection. Reset and verify the picture survives.

## Overlapping replies

- [ ] Check an ambient exchange with two distinct speakers, an interrupted tail, a failed incoming start, pause, Stop and load. Verify child receipts, restored sound and serial fallback on older peers and VR.

## Missing NPC portraits

- [ ] Check missing and existing picture paths and media selections on a bound flat scene.
  Reject stale or unrelated actors. Confirm a manual upload during automatic processing wins
  and the automatic request returns 409. Check the stored 512 × 768 crop and no provider calls.
- [ ] Verify older clients still replace portraits manually and VR refuses the missing-only flag.

## Known NPCs in flat Settings

- [ ] Open Settings from the wheel. Confirm Wheel group opens first and works on an older host.
- [ ] Search Known NPCs for two characters with the same name. Page forward, select the
  second character and confirm its plugin and local ID. Verify no edit or scene starts.
- [ ] Change the loaded save during a read. Check that the old result disappears and cannot
  carry into a new opening. Verify retry, Back, keyboard and controller focus in game.

## Server package recovery

- [ ] Pause activation and check that status still reports progress. Stop the installer before publication.
  Confirm the abandoned job requires inspection and a second upload cannot repeat migrations.
- [ ] Interrupt inventory publication after migrations. Restore access and retry the recorded job once.
  Verify one migration run, the expected inventory and a completed job. Reject a replaced directory,
  a different spelling, a stale upload or changed files. Preserve the backup on a failed rollback.

## Voice Library selection

- [ ] Bookmark a sample and reload. Replace it under the same ID and verify the new details.
  Remove it and verify Play is unavailable. Retry a failed read without repeating an upload.

## Event comment chances

- [ ] Check companion combat and quest updates separately with inherited, zero and 100 percent chances.
  Confirm disabled events stay silent and a missed roll neither selects another speaker nor claims a cooldown.
- [ ] Repair an invalid General value to zero. Check Inherit, stale edits, lost replies and draft retention
  across unrelated saves in both editors. Check copied profiles retain their explicit zero overrides.

## Extension lifecycle

- [ ] On an isolated database, race first captures from two sessions and retry a runtime registration.
  Check one start, one new NPC, one event per stored observation and none after rollback or claim replay.
- [ ] Compare inline and queued delivery, including the 50 ms log and 500 ms inline failure threshold.
- [ ] Verify enabled uninstall refusal, default retention, explicit settings removal, stale settings rejection
  and re-enable with two installed packages. Confirm other settings, tables and migration history survive.

## Slow extension handlers

- [ ] Verify that a filter over 500 ms retains its valid result and counts once. Check a timely reset,
  the fifth consecutive failure, subsequent skipped handlers and manual enablement.
- [ ] Compare inline and queued events. Verify unrelated settings, empty objects and fractional numbers
  survive failure tracking, reset and automatic disable.

## Name catalog

- [ ] Check profile rows 500 and 501, exact NPC IDs, equal labels, literal wildcards,
  denied origins and independent failure of each name search.

## Connector catalog

- [ ] Compare all four catalogs with the first 500 editor rows by ID. Check blank labels,
      truncation at 501, cross-origin refusal and absence of provider settings.

## Prompt catalog

- [ ] Compare catalog keys and descriptions with the editor before and after a custom edit.
      Verify no prompt wording appears and a cross-origin request is refused.

## Common favorites

- [ ] Upgrade a populated 57. Verify 58 preserves the switch draft and grants no favorite edits.
- [ ] Seed a receipt. Check recorded bootstrap preserves it and a missing final record or lost ledger
      clears it. Verify receipt revocation separately after restoring a backup.
- [ ] Exercise inherited tables, partitions, triggers, rules and a changed switch default. Confirm
      bootstrap, replay and downgrade refuse drift without changing rows, child columns or ledger.
- [ ] Revert to 57 with the new runner. Verify the previous runner starts, the draft still saves
      and reapplying 58 leaves no receipts.

- [ ] Check default order, remove all stars and reopen. Check a stale second editor gets 409.
- [ ] Verify stars leave pending settings, presets and native switch values unchanged.
- [ ] Change stars on the dashboard with a flat switch draft open. Confirm the draft still saves,
      the save reply omits favorites and the next opted-in read reflects the new order.
- [ ] Check plain reads retain the legacy shape and selecting positions alone grants no edits.

- [ ] Check direct native POST, 1024-byte limit and dispatch before extensions. Reject browser,
      proxy and legacy switch-only requests. Remove the handler and expect 404 with no offer.
- [ ] Change a hidden key after issuing a receipt and reject the stale change. Check both
      capacity limits, removal when full and replay after a successful change.
- [ ] In isolation, confirm withdrawal alone can leave an old change usable when readiness
      returns. Drain and revoke, verify zero after commit, then reject the old receipt and
      require a fresh read. Repeat after restore. Check switch grants and preferences survive.

## Home dialogue words

- [ ] Compare the cloud and table after a save change. Verify that public input and delivered replies
      count and that restricted, unrelated and later unsaved lines stay out. Check empty results,
      unavailable saves, refresh failure and keyboard recovery without refreshing other Home cards.

## Shared Fallout counters

- [ ] Compare Home summary with the standalone stats read on unchanged settings. Check empty,
      stored zero, missing and invalid values, then update one key and verify the others persist.

## Home mods

- [ ] Compare the total with the Home count using more than 250 records, including light plugins and empty prefixes.
- [ ] Switch saves and confirm the list still describes shared records. Check an empty page after an export shrinks.
- [ ] Open Mods, close it during a read and open Locations. Verify the late Mods reply leaves Locations unchanged.

## Home locations

- [ ] Open Locations with no save and after switching saves. Verify the same shared records and total.
- [ ] Page through more than 50 rows. Replace the export with a shorter list and verify recovery on the first page.
- [ ] Close during a read, reopen and check that late results are ignored. Verify refusal clears all rows.

## Flat model selection

- [ ] Use two management sessions to race an empty slot and a connector update. Reject stale
      grants, including a changed-back value. Roll back on nonce or readback failure.
- [ ] Deny remote, forwarded, missing-marker, stale-init and stale-context requests. Verify
      no change to diary consent, assignment, unrelated metadata or feature switches.
- [ ] Check old inspection envelopes and missing migration 56. Deny model writes after downgrade.

## Flat Profiles edit fixture

- [ ] Verify old and new peers in both directions. Check plain reads preserve the original
      envelope and pending grant. Deny saves without direct management permission.
- [ ] Verify missing migration and downgrade protection. Require readable snapshots without
      grants and no writes or fresh grants while disabled, including with a retained table.
- [ ] Change the assignment, profile, completed init or publication between read and save.
      Reject stale and replayed saves. Force nonce rotation failure and check atomic rollback.
- [ ] Save on and off. Check another NPC sharing the profile and one with an explicit override.
      Verify unrelated metadata, assignment, model selection and overrides remain unchanged.

## Flat Settings recovery

- [ ] Delay a save until after a fresh editable read. Verify the earlier save is refused, even after reopening.
- [ ] Hold a save open. Verify recovery waits or reports contention, then shows committed values after refresh.
- [ ] Verify a display-only read leaves the current edit revision valid.

## Faction export storage

- [ ] On fresh and upgraded databases, check that Doctrine reads distinct aliases for one
      plugin and local FormID, including empty labels. Replay the batch and expect zero inserts.
- [ ] Verify that a secret alias restricts nearby text without replacing the member's own label.
      Check that stale edits fail and an unnamed export can be edited without creating membership.
- [ ] Advance the load. Reject old batches and exclude prior export evidence while retaining its rows.

## Stream usage

- [ ] Replay a synthetic typed stream with different counts in generated text and the provider trailer.
      Check that only the trailer counts appear. Repeat without a trailer and verify that counts stay unknown.

## Saved and draft biography estimates

- [ ] Load the last speaker in Global Settings. Toggle a biography section and verify only the draft estimate changes.
      Check that saving or leaving the page clears the comparison. Verify older replies show no measurement.
- [ ] Deliver a reply with a verified provider count. Check the full input count stays separate from both
      estimates. Repeat with a different attempt in the same turn and verify only the delivered call qualifies.

## Automations

- [ ] On flat, edit the place of an overnight work routine. Review the old and new places, including
      their plugins. Cancel and verify no change. Save and verify one revision increase, unchanged
      hours and an unchanged sleep routine. Check the next accepted context for the new destination.
- [ ] Reassign the same remembered name before saving. Verify refusal and a fresh review. Repeat
      after changing loads. Lose a save reply and verify the page reads again without repeating the save.
- [ ] Check a sleep routine without a fixed place, an NPC without alternatives, an entry beyond the
      first 32 and a VR session. Only eligible flat routines should offer a destination change.

- [ ] Flat: drop one commitment and verify the other plugin’s task survives. Refuse stale confirmations after reload or disconnect. Check VR has no Drop button.

- [ ] Flat: check overnight schedules, more than 32 entries, same form across plugins, deadlines, expired visit claims and reloading an older checkpoint. Confirm private visits stay hidden.
- [ ] VR: confirm stored work stays inspectable without flat scheduling or visit execution claims. Check a load switch while hidden, keyboard details, retry and the old Control bookmark.

## Auto Chat

See [AUTO-CHAT.md](AUTO-CHAT.md#automated-checks).

- [ ] Verify a fresh install, upgrade from 58, missing ledger recovery, schema drift refusal and guarded
  downgrade. Confirm older processes cannot reconnect before accepting new speech.
- [ ] Stop a worker after it records ready audio. Confirm numeric fetch recovers the same result without
  another generation and replay stops at acknowledgement. Check cancellation before dispatch, expiry
  during a queue lock wait, mismatched payloads and ordinary NPC delivery.

- [ ] Automated: the listed database-free PHPUnit cases, the disposable-PostgreSQL history case and
  the paired `testCompiledClientAutoChat` loopback, on the exact client and server commits.
- [ ] Fake provider: exactly one rewrite call per Auto Chat root; ordinary routes keep their counts.
- [ ] Older-save load after an Auto Chat turn: the generated row follows the saved-ancestry cutoffs.
- [ ] Flat in game and VR in headset, separately: selection, typed and voice turns, the generated
  player line and the NPC reply.
- [ ] Physical microphone input and heard player voice, flat and VR independently.

## NPC perception

See `managers/ContextManager/README.md` ("NpcPerception").

- [ ] Automated: `tests/GameRpc` and the schema suites on PostgreSQL 17; the upgrade and fresh installs end in the same
  `core_npc_perception` structure.
- [ ] Flat in game: a reply's prompt carries `<in_sight>` for the answering NPC, with the player and nearby objects on the
  right side and at rough distances; a stored scan is reused only in the same session and for 60 seconds.
- [ ] VR: no `actor.perception` call and no section.

## Global Settings in the flat menu

- [ ] Compare all eight switches with storage and defaults. An unmarked read returns no edit
      revision. Reject an unmarked save and any client-selected key.
- [ ] Verify a confirmed save changes only requested switches. Reject stale revisions, replaced
      loads and replay after a successful change. Confirm rollback leaves no partial update.
- [ ] Check assigned and default profiles against the placed target. Refuse missing or ambiguous
      targets and actor overrides. Verify no credentials, connector details or edit revision appear.
- [ ] Refuse stale contexts, active turns, browser or proxy requests and VR on both routes.

## NPC profile selection

- [ ] Change the NPC profile without saving. Open the saved profile and return through View assigned NPCs.
      Check both drafts survive. Confirm a rejected save leaves the link unchanged and a successful save updates it.
- [ ] Try a missing profile and repeated profile filters. Verify no other profile opens and Clear restores browsing.

- [ ] Use two profiles with the same name. Check IDs in the filter, editor and history.
- [ ] Preview Switch across saves with a filtered list. Check names, IDs, locked skips and both profiles.
      Change Include locked and confirm a new preview is required. Cancel without a write.
- [ ] Use disposable data for Unlock and Delete. Check that a runtime reference blocks the entire
      deletion. Change a matched row after preview and verify Apply refuses the stale review.
- [ ] Lose the Apply response and fail the list refresh. Verify Reload NPC list only repeats the read.
- [ ] Open an NPC whose profile is missing from the choices. Verify the ID stays visible without a pending change.

## Background Life history

- [ ] After a roster edit, return another save on refresh. Check the warning and confirm subsequent actions still target the original save.
- [ ] Follow a same-name NPC from History to Roster and Map. Check the save and form ID at each step.
- [ ] Leave a letter draft open. Open Map in a new tab and locate the NPC on another map. Verify the draft survives.
- [ ] Try an unavailable save and an unplaced actor. Check for a refusal or details without a false map point.

- [ ] On flat, select two enrolled NPCs with the same name by form ID. Append older entries for each and refresh to see the latest.
- [ ] Request observations with and without enrollment. Only both exact headers should return snapshots.
      Check that duplicate actors and mismatched plugins yield a null snapshot without changing history.
- [ ] Compare legacy roster rows with enrollment enabled. Unknown reasons must remain unspecified.
- [ ] Change saves during a read and verify that a late response cannot populate the new opening.
      Check Escape and retry with an empty roster and confirm VR has no new shortcut.

- [ ] Open History from the map and roster. Check that an unsent letter stays intact.
- [ ] Switch playthroughs and load a different save. Check NPC, activity and text filters against eligible records.

## Background Life roster and tracking

See `managers/BglManager/README.md`.

- [ ] Automated: the migration bootstraps on a disposable database and `SchemaMigrationOwnerTest` passes with
  `Version20261214100000`; `schema-check.php` finds no drift.
- [ ] Off by default: with `BGL_ENABLED` off, `bgl-track` is idle and no game call is made.
- [ ] Automatic enrolment: a companion joins on the next run; an NPC joins after `BGL_AUTO_ENROLL_MIN_LINES` replies; a
  removed NPC stays removed; the roster stops at `BGL_ROSTER_MAX`.
- [ ] Flat in game: `actors.positions` stores a sample for a loaded and an unloaded roster NPC every `BGL_TRACK_MINUTES`;
  an NPC that is gone is held back; a paused game is not asked.
- [ ] Page: enrol and remove by hand; an unloaded NPC with a running P17 routine shows its routine place.
- [ ] With the same form ID in a different origin plugin, the other NPC's routine supplies no roster place or map
  marker. A case-only difference still matches. An off-roster routine alone never enrols the NPC or adds a pin.
- [ ] VR: `actors.positions` is not listed and `bgl-track` makes no call.

## Background Life inner life

See `managers/BglManager/README.md`, "Inner life".

- [ ] Automated: `SchemaMigrationOwnerTest` passes with `Version20261215100000`; `schema-check.php` finds no drift.
- [ ] Off by default: with `BGL_LIFE_ENABLED` off, `bgl-life` is idle and makes no model call.
- [ ] With a connector and a running game: an enrolled NPC away from the player gets one thought per
  `BGL_LIFE_PERIOD_HOURS` game hours and one diary entry per game day; a paused game and an NPC near the player wait.
- [ ] Caps: one run thinks for at most `BGL_LIFE_NPCS_PER_RUN` NPCs; past `BGL_LIFE_CALLS_PER_HOUR` runs in an hour the
  worker is idle.
- [ ] Letters: with `BGL_LIFE_LETTERS` on, only a companion writes, at most one every three game days; it is stored only.
- [ ] Conversation: the NPC's prompt has `<background_life>` with its recent thoughts, diary entry and unsent letter.
- [ ] Save rollback: after loading a save made before an entry, the entry is gone from the prompt and the page, and stays
  gone after playing past its game time.
- [ ] Memory: `memory-sources` copies each diary entry once into `core_memory`; it shows in the Roleplay diary book.

## Background Life letters

See `managers/BglManager/README.md`, "Letters".

- [ ] Automated: `SchemaMigrationOwnerTest` passes with `Version20261216100000`; `schema-check.php` finds no drift.
- [ ] Off by default: with `BGL_LIFE_LETTERS` off, `bgl-letters` is idle and makes no game call.
- [ ] Flat in game: a companion's letter reaches the player `BGL_LETTER_TRAVEL_HOURS` game hours after it was written,
  out of combat and menus; Read shows every page; the page shows it delivered, then read.
- [ ] Later offers the letter again after 10 minutes, at most three times; a load before delivery delivers it again.
- [ ] The player's letter from the page reaches the NPC after the travel time; its next inner-life run reads it and may
  answer; a second letter waits until the first is read.
- [ ] Conversation: `<background_life>` says whether the courier brought the NPC's letter and the player read it, and
  quotes the player's letter once the NPC read it.
- [ ] Courier fee: with `BGL_COURIER_FEE` 0 a letter leaves at once and no box asks. With a fee, Pay takes exactly the caps
  the box names, once; Don't send marks the letter not sent; no answer in `BGL_COURIER_WAIT_SECONDS` sends it free; loading a
  save from before the payment gives the caps back and asks again.
- [ ] VR: `bgl.letter.deliver` and `bgl.letter.collect` are not listed; `bgl-letters` makes no call and a letter with a fee goes free.

## Background Life encounters and conversations

- [ ] Compare a current meeting with a rolled-back one and an old client. Only the current, matched vendor gets
  chest stacks. Compare shop categories with the economy on and off. Check a rounded lot, a declined
  player offer and a verified sale. Only the verified sale should report caps paid by the player.
  Verify base values stay separate from recorded whole-cap unit prices and no trade runs.

See `managers/BglManager/README.md`, "Encounters" and "Conversations between NPCs".

- [ ] Automated: `SchemaMigrationOwnerTest` passes with `Version20261217100000`; `schema-check.php` finds no drift.
- [ ] Off by default: with `BGL_ENCOUNTERS` off no meeting is stored; with `BGL_CONVERSATIONS` off no conversation call.
- [ ] Flat in game: two roster NPCs in one settlement or interior are stored as a meeting once per 12 game hours, and both
  know each other in `<gameplay_knowledge>`; a roster NPC walking up to the player is a meeting with the player, a following
  companion is not.
- [ ] Conversations: at most `BGL_CONVERSATIONS_PER_DAY` per game day, counted in `BGL_LIFE_CALLS_PER_HOUR`; both NPCs
  mention it in `<background_life>`; the page shows the lines.
- [ ] Save rollback: a meeting stored after the loaded save is gone from the prompt and the page.

## Background Life drive mode and caps economy

See `managers/BglManager/README.md`, "Drive mode" and "Caps economy and merchants".

- [ ] Automated: `SchemaMigrationOwnerTest` passes with `Version20261218100000`; `schema-check.php` finds no drift.
- [ ] Off by default: with `BGL_DRIVE` off no run is offered an action; with `BGL_ECONOMY` off no shift or deal is offered.
- [ ] Page: Days saves an NPC's drive, job and shop; a removed NPC has none.
- [ ] A driven NPC's run stores one activity with the run; a model action outside the lists is `refused` with its code.
- [ ] Economy: prices, the daily limit, `BGL_TRADE_MAX_CAPS` and `BGL_CAPS_MAX` hold; a deal with a merchant moves its caps the
  other way; the player's caps and every real inventory are unchanged in game.
- [ ] Rolling budget: deals of one purse over 24 game hours stop at `BGL_TRADE_BUDGET_CAPS`, also across midnight; a net
  change past `BGL_SUSPEND_NET_CAPS` is refused once as `caps_anomaly` (or `merchant_anomaly`) and suspends that purse for 24
  game hours; later suspended attempts do not extend it.
- [ ] Moving added NPCs (flat, new client and `SYNTHWait.pex`): off by default. On, an automatically added NPC with enough
  replies takes a trip to a discovered place while the player is elsewhere, and stands at its map marker on arrival. A companion,
  an essential or quest NPC, an animal, a loaded NPC and one with its own rule `none` never move. A reload before the call
  moves nobody. An older client and VR get no call.
- [ ] A visit or a merchant deal stores a meeting, and with conversations on the two hold a trade talk.
- [ ] Flat merchant dialogue. Compare stock and previous unit prices after closing barter. Test both
  directions, identical labels, a single unit, cancellation, vendor change, reload and expiry. Check
  that a chest value or declined offer never becomes a paid price.
- [ ] Dialogue: `<background_life>` lists the NPC's activity and purse; a merchant may offer Barter and the player's box decides.
- [ ] Save rollback: activity stored after the loaded save is gone from the purse, the prompt and the page.

## Background Life position snapshots (inactive)

- [ ] Rehearse the [drained upgrade and rollback](HANDOFF.md#background-life-enrollment-upgrade) on a copy.
  Check ordinary enrollment after upgrade, old writers after rollback and preserved data after replay.
- [ ] Verify legacy rows stay unbound until removal and verified re-enrollment. Reject changed ownership or
  context during a read. Confirm ordinary tracking still works and no snapshot appears in history or on the map.

## Background Life map

See `managers/BglManager/README.md`, "Map".

- [x] `php -l` on the changed PHP files; `node --check ui/assets/bgl-map.js`.
- [ ] Page: the switcher offers the Commonwealth, Far Harbor and Nuka-World, each matched to its catalog map; places draw,
  discovered ones named; zoom, pan and Fit work at desktop and narrow widths.
- [ ] Markers: an outdoor roster NPC sits at its sample's coordinates, an indoor one or one at its routine place on its
  location's point; a trip is a diamond joined to its NPC; choosing an NPC fills the side panel.
- [ ] Flat in game: the player's triangle follows the player within 30 seconds; VR and an older client show the last
  known place instead.
- [ ] A user picture in `data/bgl-maps/` with its corners lines up with the markers; without one nothing is requested.

## Schema migration owner

See [SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md).

- [x] `php -l` on the changed PHP files; `git diff --check`.
- [x] Database-free wiring probe against Doctrine Migrations 3.9.8 and DBAL 4.5.0: configuration,
      `synth_meta` version table, all-or-nothing, and discovery of the transactional baseline class.
- [x] `composer.lock` adds only `doctrine/migrations` 3.9.8 and `symfony/stopwatch` v7.4.8; every other
      locked package and reference is unchanged.
- [ ] `composer validate`, `install --no-dev` and `check-platform-reqs --no-dev` under the PHP 8.2.35
      platform pin (hosted CI).
- [x] `SchemaMigrationOwnerTest` (18 tests) on disposable PostgreSQL 15.19 with pgvector 0.7.0 and PHP
      8.4.27. It covers populated legacy recognition with unchanged schema and rows, rerun, and
      fresh-install convergence. Ten structural drift cases are refused without legacy repair, and extra
      objects are allowed. Damage after the recorded baseline is refused and left unrepaired. A partial
      schema is refused, then recognized once repaired. It also covers baseline revert, unknown-record
      refusal before legacy work on both entries, the direct `db_updates.php` lock wait and its
      open-transaction refusal, lock wait and bounded wait, two concurrent fresh bootstraps, and a killed
      fresh bootstrap followed by a rerun. `NamedGiftUpgradeTest`, `FalloutDlcContentPackTest`,
      `SettingsRepositoryTest`, `FalloutPronunciationDatabaseTest` and `RequestStreamingTest` pass in the
      same run.
- [x] Primary: `SchemaMigrationOwnerTest` (19 tests, 560 assertions) and `NamedGiftUpgradeTest` on disposable
      PostgreSQL 17.11 with pgvector 0.8.7 and PHP 8.4.27, then the full `tests` directory in the same run
      (run `final-pg17-r3`: 1368 tests, 27765 assertions, 0 failures, 0 risky, 5 deprecations;
      `NamedGiftUpgradeTest` 1 test, 17 assertions; source unchanged since) with the paired client source mounted
      read-only. The PostgreSQL 15 runs above remain compatibility evidence. The added case shows a later
      transactional migration runs after the baseline while the runtime gate it satisfies is still unmet,
      and that its failure rolls back its DDL and leaves no version record.
- [x] Release-tree audit of the tracked files passes; the six new untracked files were scanned separately.
- [x] `composer validate` and `check-platform-reqs --no-dev` pass against the locked vendor (PHP 8.4.27).
- [ ] The same under PHP 8.2 and hosted CI with the new lock.
- [ ] Upgrade of a real installed database copy (not the fixture) through the deploy script.
- [ ] Deploy and in-game play: none claimed.
- [x] Legacy playthrough snapshots gated (automated check only): the manager page is read-only and refuses
      every non-GET/HEAD request before loading anything; the clone/drop/recreate helpers and the Timeline
      Break autosnapshot refuse without touching the database; readiness only reads. Legacy rollback pruning
      therefore proceeds without an automatic snapshot. On disposable PostgreSQL 17.11 with pgvector 0.8.7
      and PHP 8.4.27: `SchemaCloneIdentityTest` (3 tests, 42 assertions, no risky), `SchemaMigrationOwnerTest`
      (20 tests, 637 assertions), a disposable HTTP check (1 test, 291 assertions) that GET on an empty and a
      populated install and forged create/switch/delete/unknown requests leave schemas, profiles, data, both
      ledgers and `vector` columns unchanged, then the full `tests` directory (1371 tests, 27883 assertions,
      0 failures, 0 risky, 5 deprecations). The server runs used a snapshot identical at runtime to the final
      source, which adds only one tooltip CSS declaration and these docs. The HTTP check was then rerun on the
      final source, and its captured pages were rendered at 1440x1000 and 390x844 with 0 failures (keyboard
      focus and Escape, no horizontal overflow, injected names rendered as text). Those were captured pages
      with fixture stats and external assets blocked, not the deployed UI. Real install, deploy, gameplay and
      hosted CI (Actions disabled) are not verified.
- [ ] Before snapshots are re-enabled: snapshots record the latest migration version and restore refuses a
      mismatch with the `synth_meta` ledger. Recovery of an install already switched by the old UI uses a
      verified backup or reviewed repair, approved separately; deleting the ledger or `revertTo` is not
      recovery.
- [x] Schema drift check (`php tools/schema-check.php`, read-only) on disposable PostgreSQL 17.11 with pgvector
      0.8.7 and PHP 8.4.27, in a private network namespace: a fresh Doctrine-baseline install matches (0
      differences, ledger current); an extra table and column are allowed and counted; an unknown ledger record
      is drift; a hand-made drift (changed column default, renamed column, dropped index, dropped table) is
      reported by object name and status only (exit 1); a wrong password, an unreachable server, a stale
      manifest, a missing manifest and bad usage exit 2 or 3 with fixed messages and no secret. Each tool run
      sent 11 statements (BEGIN READ ONLY, SET LOCAL, SHOW, SELECT, ROLLBACK), none a write or an advisory lock,
      and a `pg_dump` digest of `synth` and `synth_meta` was identical before and after both the clean and the
      drifted run. The full `tests` directory passes on the same source (1380 tests, 32388 assertions, 0
      failures, 0 risky, 5 deprecations). Not tested: an installed database, a PostgreSQL 15 server, hosted CI.
- [ ] Open for review: the meaning of "CHIM 4.0 planning format", the PostgreSQL major the manifest targets, and
      acceptance of the D2 table naming ([SCHEMA-MIGRATIONS.md](SCHEMA-MIGRATIONS.md#open-questions-for-review)).

## Doctrine settings read pilot

- [x] Measured on Debian PHP 8.2.35 (`pgsql`, `pdo_pgsql`, `ctype`, `mbstring`), Debian
      Composer 2.5.5 and PostgreSQL 17.11.
- [x] Lock checked with that PHP and Composer: `validate` passes (exit 2 on a stale lock) and
      `check-platform-reqs --lock --no-dev` passes.
- [x] Actual install as `nobody` from the lock: 23 packages, zero dev packages.
- [x] Parity with the legacy reads: quoted, empty, nonexistent and SQL `NULL` values; direct
      writes visible within a transaction and gone after rollback.
- [x] A backend terminated mid-request ends in the same `SQL: bad connection.` stop as a plain
      legacy `execQuery()`. This is existing `re_connect()` behavior, not a regression.
- [x] Full PHPUnit suite on disposable PostgreSQL, on upstream base `3181ed18`: 1322 tests,
      26848 assertions, zero skips or failures, including `SettingsRepositoryTest`.
- [x] Native loopback, server snapshot `b38d2c57` with client `59faa806`: 4 tests, 1291
      assertions, including Auto Chat. Real native server `main.php`, the compiled client driver
      and a fake provider.
- [x] Migration: a clean bootstrap gives 54 settings and a legacy seeded upgrade gives 55, with
      byte-identical `synth` schema dumps; a rollback to the legacy build reads the sentinel
      setting.
- [x] PostgreSQL 15.20 and 17.11 parity, and a cold 65536-key `values()` read that succeeds.
- [ ] Hosted CI with the new root `composer install` step.
- [ ] Deploy and upgrade of the WSL install from an earlier tree (vendor staging, Apache serving
      `/talk` and the speech language read).
- [ ] In-game play and live providers.

## Everyone audience

See [EVERYONE-AUDIENCE.md](EVERYONE-AUDIENCE.md#evidence-boundary). These are off-game results on exact
commit archives of the combined pair with vanilla dialogue witnesses (server `d288852`, client `ed4b155`),
run on Linux with disposable PostgreSQL and the source hash unchanged after each run. Synthetic actors over
real HTTP are not `PluginSession`, game, microphone, headset, performance or deployment proof.

- [x] Full PHPUnit on PostgreSQL 17: 1313 tests, 26641 assertions, 0 failures, 0 errors, 0 skipped.
- [x] Migration: a fresh install, an upgrade from a pre-Everyone install that keeps seeded UTF-8 rows
      byte-identical, and an idempotent re-run of `synth_protocol_schema` 20261113002.
- [x] Paired run (3 tests, 1239 assertions; the count varies with an unforced concurrency case): synthetic
      actors went through the compiled client driver and codec over real loopback HTTP. A duplicate while the
      provider is held returns `request_pending` and writes nothing. Delivered and undelivered native replies
      stay distinct in heard history and in the witnesses' next prompts. Ordinary emitted history is visible
      without a receipt. Continuations stay bounded.
- [x] Quest knowledge on PostgreSQL 15 with pgvector (original 6 tests, 198 assertions; Everyone probe 2 tests,
      346 assertions): an ordinary Everyone report reaches only the frozen exact responder on both consumers;
      bystander Nick gets no quest block; older anchors cut the full prompt off; native-origin reports stay
      excluded as an inherited producer gap outside this change. Cancelled-source exclusion is proven for the
      quest block only, not the generic full prompt.
- [x] Private-history control (1 test, 757 assertions, hand-posted v2 events): Whisper reaches only its
      listener; a Close continuation selects Nick from the original group and not the newcomer Deacon. Across
      ordinary and native Everyone Standard and Shout turns, Piper keeps her own private and witness rows, Nick
      keeps only his Close rows, and Deacon gets none of the private or vanilla markers. Early, mid and late
      saved anchors hold. Native readers keep the inherited 12-row budget and heard-only rows, so this does not
      show every private row persisting beyond that budget; unreceipted ordinary replies reach only the
      ordinary reader.
- [x] The shared global mode writer resets active sessions to Normal and advances the epoch. Standard and an
      invalid mode leave sessions unchanged, and a held gate times out without writing.
- [ ] The legacy `setconf`, requested-mode and Director reset call sites run at runtime. So far they are
      confirmed only by reading the source.
- [ ] Dashboard Audience fieldset, primary visual check: Apply saves Normal or Everyone, a restarted
      generation is refused, and a timed-out save reports unknown. This is blocked by browser URL policy, and
      the 14 automated headless checks (GET only) do not replace it.
- [ ] Flat in game, then VR in headset, separately.
- [x] Combined with vanilla dialogue witnesses: the results above and the witness loopback check below were
      rerun on the combined pair. Independent exact-source and runtime-evidence reviews found no new privacy
      blocker.
- [ ] Hosted Actions: unavailable and not passed for this pair. The local Debian 12 workflow equivalent is not
      the hosted Ubuntu image.

## Vanilla dialogue witnesses

- [x] Disposable loopback prompt check (fake provider, synthetic state): the line reaches the
  granted witness's ordinary and `/talk` prompts once each, and never a non-witness, a same-name
  actor or a save loaded from before the observation. A retry keeps one history row. Rerun on the
  combined Everyone pair (3 tests, 772 assertions). `first_observed` is dialogue-only, not
  physical-perception proof.
- [x] Earlier witness-only slice, full existing suite on a private disposable database: 1310 tests,
  0 failures, 1 skip; the skipped client-wiring test passed separately against the paired client.
  The combined Everyone pair's full suite (1313 tests, 26641 assertions) had 0 skips; see above.
- [ ] Model answers: ordinary and `/talk` answers from witnesses reflect the observed line, and
  answers from non-witnesses do not.
- [ ] Flat in game with the paired client; VR is not offered.

See [VANILLA-DIALOGUE-WITNESSES.md](VANILLA-DIALOGUE-WITNESSES.md). Disposable checks only.

## Dynamic Knowledge dashboard

- [ ] Search across pages, combine rumor filters, and open a gameplay setting from the dashboard.
- [ ] Check earlier saves hide future facts. Confirm a witness-only verdict never displays reached regions.
- [ ] Suppress a rumor in Facts and restore it in Rumors. Check witnesses, delayed spread, judge,
      prewar exclusions and original expiry. Repeat on flat and VR. Reject edits after reloading a save.
- [ ] Switch playthroughs before Add rumor or Extend and verify refusal. Confirm expired rows have no Extend.
- [ ] In game verify only the appropriate audience hears a hand-written rumor and authored articles stay intact.

## NPC World Knowledge tags

- [ ] Remove a template tag also granted by a faction, save and reopen. Check article and rumor
  access for this actor and a second actor. Re-enter the tag and verify inheritance returns.
- [ ] Check narrow keyboard editing, duplicate aliases, an invalid paste, template fill, failed saves
  and edits during Save. Verify a captured prewar actor stays restricted.

## Native conversation World Knowledge

See [WORLDKNOWLEDGE-PARITY-V1.md](WORLDKNOWLEDGE-PARITY-V1.md). Disposable loopback and suite checks only.

- [x] Disposable loopback: for the same selected topic, an eligible advanced-tier NPC receives its advanced
  text and not its basic text, and a basic-tier NPC the reverse. The separate vocabulary article stays basic.
  Each turn makes exactly one provider call.
- [x] Controls: a test-authored prewar tag and profile `WORLDKNOWLEDGE_INFINIUM=false` give neither tier;
  the disabled turn records a `disabled` audit row without catalogue data. Unmatched input selects no
  topic article and makes no extra call; the vocabulary article may remain.
- [x] Existing World Knowledge, quest-access, everyday-lore and native dialogue suites pass unchanged.
- [ ] Flat in game, then VR independently: a lore question to an eligible NPC reflects the article.

## AI Quest Manager

- [ ] Reopen a diary List bookmark. Fail the author or book read after deleting an entry. Check that the stale entry is gone and Retry reads without sending another delete.
- [ ] Delay a save, fail its refresh and retry. Verify one write, the original playthrough and the saved revision. Check rejected writes, pending actions and Stop all with a draft.
- [ ] Move a quest step by keyboard. Check its objective, trigger and reward after saving. Remove a middle step and add another. Verify unique IDs and the one-to-eight step limit.

- [ ] Leave an unchanged game idle past ten seconds. Verify the editor makes no game calls on load and Stop all
  still works. Disconnect, connect a second game, omit the reply generation or reload the same playthrough
  before either verification and confirm no activations are removed.
- [ ] Cancel, mistype or omit confirmation, switch loads, or change the active set before submitting. Verify no
  unintended stops. Repeat a successful stop with no active quests and verify a zero count.
- [ ] Confirm Stop all with two playthroughs. Only the loaded one's activations end. Unsaved edits, definitions,
  revision history, completed steps, receipts and game references stay intact. No completion or reward is issued.
- [ ] Stop during a pending decision and reactivate the same revision. The old decision cannot advance it.
  Verify progress and reward reminders follow the existing game-time and receipt rules after loading an older save.

## Native conversation quest knowledge

See [QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md). Disposable loopback and suite checks only.

- [x] Disposable loopback: after a named When Freedom Calls report to Piper, ordinary and native prompts
  carry the same attributed block; Nick receives no report, and no route sends the objective, editor ID or stage.
- [x] Preston receives the same authored background on both routes; a same-name actor receives none.
  Each turn makes one provider call.
- [x] The explicit-owner reader keeps recipient, earlier-save, runtime-lane and completed-input checks.
- [x] Disposable loopback: a report typed on a native turn in each of the four modes reaches Piper on both
  routes without an origin-policy row; Nick and a same-name actor receive none.
- [x] Disposable loopback: completed, cancelled-while-claimed and completed-then-cancelled native sources,
  earlier/later saved anchors, a VR session and a private Whisper with captured unaddressed actors.
- [ ] Everyone native source: declined by this reader; merging #36 alone does not enable it. Support
  needs coordinated #36 reader integration/validation under the existing hold, then runtime evidence
  for the addressed responder only.
- [ ] Disposable fixture target Piper (Wright): ordinary asks return `backend_request_failed` with no
  provider call at both 7950230 and this candidate; native turns succeed.
- [ ] Flat in game, then VR independently: an informed NPC recalls the report on a native turn; another does not.

## Actor condition

See [PROTOCOL.md](PROTOCOL.md#actor-condition-radiation-addictions-effects-limbs). Off-game evidence only.

- [ ] Flat in game: with radiation, a chem, an addiction and a crippled limb on the player, compare the
  captured values with the Pip-Boy and the next provider request's condition line; confirm the radiation
  ratio, limb rule and addiction recognition; then confirm an NPC in power armor or at low health.
- [ ] VR in headset, separately: the capability is negotiated, the active-effect list is not read yet and
  the line must not claim there are none.

## NPC biography and actor stats

- [ ] Flat in game: compare all seven SPECIAL base/current values with the next provider request, including an older-save load.
- [ ] VR in headset: independently verify the same capture and prompt behavior.
- [ ] Existing installation: review the biography repair dry run and back up the database before an explicitly authorized apply.
- [ ] Automatic first biography (P13): with `BIOGRAPHY_AUTOFILL_ENABLED` on and a live Dynamic Profile connector, a blank
      settler gets one biography after the set number of lines; a locked or templated NPC is never written. Untested live.
- [ ] Save different chat and PipVision choices on two profiles. Check named modes, Rotate,
      rechat, targeted descriptions and inherited defaults after clearing. Check voice, narrator,
      model slots and diary consent. Export and import with fresh connector IDs. Confirm referenced
      modes and connectors cannot be deleted until released.
- [ ] Import a 1.0 profile and a 1.1 profile sharing one primary and chat connector. Verify both
      references use the new ID. Check an older dashboard refuses 1.1 and an older server receives
      no extended import. Delete a draft mode or connector in another tab and save. Verify refreshed
      choices, preserved drafts and a successful retry after clearing the missing choice.
- [ ] Backup dialogue connectors on native `/talk` (P13): with a failing primary connector and `LLM_FALLBACK_ENABLED`, the
      reply comes from the backup with no repeated or lost line, flat and VR independently. Only fake-driver tests so far.
- [ ] Profile Update now (P13b): with the wake-up channel running and a dynamic-profile NPC near the player, **Update now**
      in the NPC editor makes the game send one `requested` profile refresh at once and only that NPC is updated; an NPC
      that is not near keeps its request until its next refresh or ten minutes. Flat and VR independently. Untested live.
- [ ] NPC Hypnosis: with `NPC_HYPNOSIS_ENABLED` on and a live Dynamic Profile connector, Hypnosis in the NPC editor rewrites
      only personality, speech style and goals and adds one change to History; Undo restores the profile from before and a
      second Undo is refused; while the setting is off the route answers 409 with no model call. Untested live.
- [ ] Profile Revert (P13b): an NPC editor save, AI Generate and a game write each add one change to History > Profile
      changes; Revert puts back the text from before a change, is refused while the NPC is locked or after another
      change, and is itself listed. Untested against a live database.

## Readable paper notes

See [READABLE-NOTES.md](READABLE-NOTES.md). The 2026-11-13 draft ran disposable-PostgreSQL and loopback probes; the
P27b port to the `core_*` schema and ReadingManager (2026-12-10) is checked by `php -l`, `schema-check --offline` and
the mirrored protocol verifier only.

- [ ] Migration `Version20261210140000` on a fresh database; its structure file matches the live rendering.
- [ ] Flat in game: open a note, `/share-note` to Piper, then ask her about it on both routes and ask her to read it
  aloud. Nick and saves before the share see nothing. VR stays unsupported.

## Private narrator

- [ ] Apply two private narrator revisions with opposite action switches. Check typed and voice turns,
      reload the earlier save and edit with an older editor. Off must produce no action decision or intent.
      Disable the catalog entry or change its description during a choice and verify no offer.
      Edit only another action and verify the original offer survives. With both switches on, decline once,
      then accept a separate request and verify a single receipt for the intended target.

- [ ] Reviewed installation upgrade and paired client negotiation (no deployment is part of this change).
- [ ] Flat and VR game acceptance independently: saved revisions/selection/transcript, cancellation and next-NPC privacy.
- [ ] Live configured model, speech recognition and voice-provider acceptance. Disposable tone fixtures prove no voice quality.
- [ ] Automatic lines (`narrator.triggers.v1`) and roster retire (`narrator.roster.v1`) against a migrated database:
  `core_narrator_trigger` cooldown rows, skipped cues record nothing, and the Narration page's Playthrough rosters.
- [ ] Talking objects ([design](TALKING-OBJECTS.md)): terminal, radio and held-item binding, `0xFF` reference persistence, inventory-item identity probe and flat/VR targeting, after storage lands. Blocked on the schema redesign narrator step.

## Optional companion combat comments

- [ ] Verify the paired flat client's participant, cancellation and delayed-output
  cases in game; check that ordinary history contains no invented player line.
- [ ] Verify existing RPG enable/chance and Control mode priorities.
- [ ] VR: keep the capability unavailable until its separate capture/admission work
  and headset acceptance pass.

See [the feature note](COMPANION-COMBAT-COMMENTS.md). No deployment or gameplay proof.

## Maintainer biography extractor

- [ ] Review named-cast classification, source policies and original draft field
  evidence from the [external extractor workflow](FALLOUT-BIOGRAPHY-EXTRACTOR.md)
  before importing any candidates. Structural exports and synthetic CLI probes
  do not establish full cast coverage or gameplay acceptance.

## Stage 1 native typed turn

- [x] Apply schema 20261109001 on a disposable PostgreSQL 15 database (reapply is idempotent).
- [ ] Apply schema 20261109001 on the reviewed install.
- [x] HTTP + disposable database: registered placed NPC `/talk` turn streams lines, enqueues
  profile speech and stores generated utterances; receipts move only completed audio
  to spoken history at the receipt-time frontier (fake loopback provider).
- [x] HTTP + disposable database: duplicate receipts replay; conflicting, stale-generation,
  unknown-line and wrong-character receipts are rejected; >12 lines, >1000-character
  lines, truncated and malformed streams end the turn with an error and no fallback.
- [x] Provider cancellation and status (candidate `32d741e`): owner cancels stop a fake provider
  stream in about 250 ms or before connecting; non-2xx bodies that are valid SSE give
  `provider_failed` with no text, dialogue, jobs or error-body history. Recording-provider and compiled-client
  loopback checks pass. See HANDOFF.md.
- [ ] Agree and verify client/server deadline and disconnect behaviour: defaults are 30 seconds
  for the client and 60 seconds for the provider; only durable owner cancellation is honoured.
- [ ] Playback de-duplication of a replayed line through a real automatic identical-request retry.
- [ ] HTTP + disposable database: a `/talk` prompt uses the save-visible dynamic profile revision
  for the exact identity. The compiled-client loopback check covers this with revisions that the
  production profile worker publishes. The first `/talk` and the older load see the revision
  accepted before the older anchor. The newer load sees the revision accepted between the
  anchors. No prompt sees the revision accepted after the newer anchor. A same-name sibling
  identity reads none. The native strict read, the ordinary route's projection and the prompt
  agree. Each test-sent refresh is admitted by real `main.php`, which queues exactly one
  `actor:<id>` batch; the production worker drains it. A private-clone run passed; the
  exact-commit run is pending. Still open: a cancelled worker result and a sibling save branch
  that has its own acknowledged revision.
- [ ] HTTP + disposable database: a failed saved-profile read ends the native `/talk` with the
  `backend_request_failed` terminal. It writes no input, history or utterance and makes no
  provider call. A disposable probe passed over real `main.php`. Unit coverage is in
  `NativeDialogueTurnTest`. The probe is not tracked.
- [ ] Flat and VR in game, separately: a typed native `/talk` after the player and the responder
  are injured reflects each one's condition, and a later turn after healing reflects recovery.
  Unit coverage (snapshot only, fake provider) is in `NativeDialogueTurnTest`.
- [x] Stage A increment 1: the same HTTP + PostgreSQL 15 probe passes unchanged against the
  namespaced `DialogueManager` services behind the transitional edge.
- [x] Stage A increment 2: `/talk` and receipts dispatched to `api/v2/` before
  `api/v2/pipeline.php`; transitional edge removed; owner bound to the output before liveness;
  top-level architecture layout (see HANDOFF.md). Exact-head source review; the dispatch is also
  traced over HTTP below.
- [x] Stage A increment 2 over HTTP + disposable database (loopback PHP CLI server, four workers,
  fake provider): a mid-stream cancel from a second connection closes the turn and refuses replay.
  At the terminal commit a cancel queued first on the lock wins; a completion that wins is stored
  byte-exact and replays without a second provider call until a later cancel revokes it, after
  which replay is refused (5 tests / 384 assertions; startup candidate `d41e1fc` plus the
  `main.php` change later committed as `3e637c6`). Production Apache streaming is not covered.
- [ ] Stage A increment 2 over HTTP + disposable database: cancel/supersede contending with the
  initial canonical claim. The terminal-commit concurrency probe does not isolate it.
- [x] Stage A increment 2 over HTTP + disposable database: a receipt's first write requires an
  unrevoked origin turn and the line's emitted route. Cancelled, in-flight-superseded and
  completed-then-cancelled origins and generated-but-unemitted lines are rejected
  (`receipt_owner_mismatch`). An emitted line of an earlier unrevoked turn stays receiptable at
  the receipt-time frontier with its original provenance. A v2 database boot failure answers the
  sanitized HTTP 500 `backend_request_failed`; the legacy pipeline keeps its constructor exit
  (5 tests / 237 assertions; same startup candidate).
- [x] Stage A increment 2 over HTTP + disposable database: v2 route inclusion. An include trace
  shows only `/talk`, receipts and their replays reach `api/v2/dispatch.php`; `init`, `context`,
  cancel and unmarked typed text load `api/v2/pipeline.php`.
- [ ] Legacy parity of every other event, including unmarked typed text. So far only coarse HTTP
  route/output for unmarked text and nine legacy action/rechat unit suites (118 tests / 1706
  assertions at `768d87c`, equal to the pre-cutover baseline); no every-event or full semantic comparison.
- [ ] Full PHPUnit suite green on the Stage A head (two broad grouped reruns were stopped after
  more than 10 minutes and are not counted).
- [x] Stage A over HTTP + disposable database: two placed NPCs sharing a display name keep separate
  models, queued TTS inputs, cache seeds and heard history across older/newer saved-anchor
  reloads (1 test / 688 assertions with pinned voice samples, 1 / 641 with the shared fallback;
  at `d41e1fc`, with a no-op TTS worker).
  Each audience was only the addressed NPC; a shared same-name audience is not covered.
- [x] Startup boundary over HTTP + disposable database with a stand-in start script: explicit
  `/talk` and receipts, including a v2 database boot failure, never load or probe the background
  processor helper; legacy `init`, `context` and unmarked typed text reach the helper's on-demand
  check. With the processor missing, `init` and, separately isolated, unmarked typed text each
  recorded a launch; `context` reached the check with no launch independently isolated. A healthy
  processor is probed without a relaunch (3 tests / 91 assertions; same startup candidate).
- [ ] Real background supervisor and TTS worker pickup, compaction, and `/talk` streaming through
  production Apache.
- [ ] Real configured provider and TTS synthesis with audible playback, flat in-game and VR
  in-headset `/talk` evidence. Fake loopback provider output, queued TTS inputs and hand-posted
  receipts do not count.

## Generic gift inventory exchange

- [ ] Flat rebuilt package: verify that “I have a gift for you, Jun” opens
  the exchange, a named offer transfers only the requested item and quantity,
  and View Diary opens the selected NPC's native entries.
- [x] Install the reviewed coordinated gift-menu DLL/PEX/backend update; installed hashes and server health verified.
- [ ] Flat: "I have a gift for you" opens the exact addressed NPC's normal free
  inventory exchange; the NPC can decline the offer in character.
- [ ] Give a weapon and ammunition, close the menu, and verify both inventories,
  the paired receipt, and personality-based gift-batch evidence.
- [ ] Opening/closing without donating, cancellation/load, a busy NPC and wrong
  menu ownership produce no received-gift credit.
- [ ] Named offers including "I have a gift for you, X" continue to use the direct
  exact observed Player-to-NPC transfer without opening the generic gift screen.


## Confirmed NPC trade

- [ ] On both flat builds, compare focused single-item prices in both directions after sorting,
  filtering and changing perks. Check rapid focus changes, duplicate names, pending carts,
  vendor switches, expiry and older peers. Verify a paid purchase with the same seller after
  reload. A pre-sale save, different seller, declined offer or cancelled request must omit it.

Contract and boundaries: [CONFIRMED-TRADE.md](CONFIRMED-TRADE.md). Server checks use a disposable PostgreSQL and synthetic
receipts only; nothing below has been seen in the game or with a live model.

- [ ] A paired flat client/server: a model-chosen `Barter` for an item the NPC really carries produces one box with the NPC,
  item, price and the player's caps; an item the NPC does not carry, a price above the ceiling or one the player cannot
  pay produces no box and no claim of a sale in the NPC's line.
- [ ] Yes moves one item and the price once and the NPC's follow-up acknowledges a completed sale; both inventories and the
  stored paired receipt agree.
- [ ] Cancel, a stale answer (cell change, load, spent caps) and an expired box move nothing; the NPC accepts the refusal
  or lapse without re-offering and never claims the sale happened.
- [ ] A late Yes after Cancel or after the deadline is refused and does not change the stored result.
- [ ] VR and a client without `action.trade_confirmation` never receive the `Barter` tool.

## Player-pack follow-up wording

- [x] Install the reviewed one-file backend wording correction; installed hash and server health verified.
- [ ] Marcy's “grab the submachine gun” selects TakeItemFromPlayer and physically
  transfers the exact player stack with a successful paired receipt.
- [ ] Complete and save personal gift valuation despite the separately observed
  cancelled post-transfer continuation.


## Player-pack gifts

- [x] Disposable PostgreSQL: clean database bootstrap and populated upgrade from
  the October 24 flat alpha RC3 register the same named-gift action. Existing
  profiles, NPC profile links, memories, summaries and action preferences are
  preserved. A failed insert leaves the migration pending and retry succeeds.
- [x] Install the coordinated client/backend candidate after reviewing the concrete plan; all installed hashes and server health verified.
- [ ] Flat: Jun takes the exact requested unequipped weapon from the player pack;
  paired inventory counts and receipt agree with physical gameplay.
- [ ] Compare different NPC reactions to gifts using their personalities/goals;
  confirm lasting relationship evidence follows the verified handoff.
- [ ] A failed/busy/quest-bound transfer produces no received gift; retrying the
  same receipt produces no second relationship reward.


## NPC automatic diary settings

- [ ] On Info, compare Inherit, On and Off with the saved profile. Check both switches
      with and without an assignment. Verify that a locked NPC cannot save.
- [ ] Change the profile in a second editor. Confirm the old draft survives a rejected
      save and Reload compares it with the latest values. Simulate a lost reply and
      check that no write repeats. Verify both destination approvals remain unchanged.

## Memories selection

- [ ] Reopen a filtered page with a selected memory. Check missing and duplicate IDs, failed reads and keyboard Retry. Verify no edit repeats.

## Manual diary shortcut and reader

- [ ] Change one automatic diary override and clear the other while a relationship update waits.
      Confirm both choices survive the update and a profile refresh with empty data.

- [x] Flat: user confirms F6 requests the crosshair NPC's diary; Sturges' entry
  completed on the first attempt in about 33 seconds, with valid published
  ownership/hashes and dashboard visibility (4 November 2026).
- [ ] VR: verify a controller-accessible diary request and saved entry in-headset.
- [ ] Native `/talk` latest-diary context: loopback evidence only (fake provider, synthetic
  dialogue source). Flat in-game and VR use are not verified. The ordinary-route omission remains open.

## Adventure Log navigation

- [ ] Browse across a gap between recorded months. Check day zero, missing bookmarks, failed index and chapter reads and late replies after changing days.

## Location ancestry

- [ ] Change the latest save while Locations is open. Check Details and related places against the
      displayed save. Refresh and verify the new save appears without losing filter edits.

See [LOCATION-ANCESTRY.md](LOCATION-ANCESTRY.md). Ingress tests and fixtures only so far.

- [ ] Flat, with the paired client: init returns `location_ancestry: true`, and a context
  from a named interior stores `world.location_ancestry` in its snapshot unchanged.
- [ ] In game, the next eligible prompt names the interior and its
  containing location, and says nothing about parents past an unresolved end.
- [ ] An older client (no capability) and a client without the acknowledgement keep
  working with `location_ref` only.


## Jev companion command candidate

- [ ] Compare typed and voiced Wait Here / Stop Waiting on the exact calm follower:
  one typed intent, verified physical receipt, owned consequence and later recall.
- [ ] Confirm the action completes before its result-based acknowledgement; record
  classifier, input-to-dispatch and intent-to-receipt timings separately.
- [ ] Confirm ordinary NPCs, unknown/stale state, quoted/negated/multiple requests,
  cancelled turns and provider abstention retain the documented normal path.
- [ ] Test Stop and both newer/older saves; selected JEV choice and dispatched
  intent alone cannot establish successful execution or enduring waiting.

This candidate extends existing routing and diagnostics. It adds no new native
executor, collector, background planner or provider route.

## Flat return feedback and saved follower tasks candidate

The user reports that followers now keep moving and rechat no longer freezes
distant NPCs across a settlement. Ordinary NPC approach still failed in the
tested installation. Attack remained unconfirmed; diagnostic evidence found no
Attack intent and an empty captured enemy-awareness list in those attempts.
The observed rechat failure was a quest-context SQL timeout before generation.

- [ ] Verify the repaired repeating approach package and robot hearing in game;
  a human NPC's reported eligibility rejection is not yet reproduced.
- [ ] Prove a player Attack order using an exact client terminal result and
  observed behavior, separately from enemies initiating combat.
- [ ] Recheck input captions and full reply latency after the quest query fix.
- [ ] Verify a follower physically visits the named NPC, delivers the requested
  topic and receives a reply before normal follow resumes.
- [ ] Verify an instruction given away from the destination waits for return;
  ambiguous or unknown actors/locations cannot start movement.
- [ ] Check actor-owned task notes and post-acknowledgment save checkpoints:
  older saves exclude later tasks; a save before completion restores pending
  work; a new save after completion retains completion.
- [ ] Exercise Stop, combat, unload, failed speech and interrupted requests;
  release only the task's temporary navigation and do not claim undelivered work.

Focused native/PHP tests and protocol fixtures remain automated evidence. The
candidate migration and paired installation have not established these gameplay
checks, and this work does not add VR acceptance.

## Flat gameplay evidence — 24 October 2026

- Codsworth and Jun completed a public NPC exchange; both movement holds released.
- Both directional affinity-3 updates were readable before saving and after
  reloading the new manual save. Loading an older save excluded the later updates;
  the newer records remained intact. Jun was absent from that older scene, so his
  exclusion was checked through saved ancestry rather than a live Jun reader.
- Earlier quest-plan testing covered teaching Codsworth, a follow-up without the
  quest title, revised recall after save/load, an uninformed Jun and an older save.
  Formal whisper, cloned actors and overhearing still need separate coverage.
- The normal launcher opened after the startup repair and Codsworth replied.
  Server records confirmed the ChatGPT route and `gpt-6.1-sol` for that reply.
  Other configured models and the existing server profile fallback remain available.

This is flat alpha evidence. VR compiles but has no headset acceptance from this
session. Broader scene/action transitions and sustained sessions remain open.
Earlier unchecked scenarios below remain separate unless explicitly covered here.


Status: **OPEN**. Unchecked items remain open. The historical feature baseline was `bcb0c06`
with client `f34da88`; see [HANDOFF.md](HANDOFF.md#current-cleanup-source) for current cleanup
branches. HTTP tests, PHPUnit and the release audit are prerequisites. They are not game
evidence. In-game flat and VR checks are listed in the SYNTH client's `docs/design/ALPHA-ACCEPTANCE.md`.

## Dialogue gesture cues and mouth accents

Check Hello, On my left, To my right and Behind me with and without punctuation. Questions and longer lines should keep their mood. Check sardonic, mocking and smirking replies for shrug, firm for pointing, grateful and gratitude for nod, amusement for laugh, disappointed and offended for head shake. Verify the first eligible line only, with no gesture on actions, VR or disabled sessions.

## Current dialogue return fixes

- [ ] Optional Jev actions: separately configure and compare off/on behaviour
      for existing typed/spoken actions, Talk/refusal, ambiguous requests and
      missing arguments. Check actual action results, Stop/load cancellation,
      provider fallback and first-speech/decision timing. Record real provider,
      flat gameplay and VR headset evidence separately. This optional candidate
      does not supersede accepted quest/relationship checks. See [JEV-ACTIONS.md](JEV-ACTIONS.md).

- [ ] Install the reviewed combined candidate and complete a new text/audio return
      check. Automated tests and a sealed archive do not establish game acceptance.
- [ ] A spoken command completes STT, keeps its canonical admitted event unchanged
      and reaches dialogue/action processing. A valid recognized-empty LocalWhisper
      success ends without dialogue/actions and shows speech not recognized; HTTP,
      transport and invalid responses remain failures. Check both quiet listening
      and actual speech without treating an empty result as proof of silence.
- [ ] Typed and spoken Wait Here dispatch a canonical zero-argument action to the
      selected NPC; Release Wait releases that hold. Catalog disable settings and
      flat/VR capability boundaries remain authoritative.
- [ ] Current captured combat identification overrides older species guesses.
      When the replying NPC has no identified opponent, it admits uncertainty.
- [ ] Flat enemy awareness: visible hostiles before an attack and enemies attacking
      a companion use the replying NPC's own visual observations. Recent witnessed
      identities expire within 30 seconds and on Stop/load, remain separate from
      current attackers, and never attribute a kill or victory. Enemy identities
      do not expand audience or private history readership.
- [ ] Public idle exchanges use two currently eligible NPCs and a real root reply;
      later rechat requires that reply's completed parent proof. Private input and
      interrupted or changed scenes cannot authorize continued speech.

## Managed ChatGPT dialogue route

- [ ] Bridge settings recovery: after the reviewed combined bridge update, make a
  harmless Codex settings edit between game turns. The next primary request must
  recheck isolation and recover without using profile fallback, while preserving
  the user's setting and private proof/config files. Verify failed isolation and
  executable/source replacement remain explicit failures. Source fixtures and a
  synthetic current-executable recovery do not establish this gameplay result.

- [ ] Bridge latency return check: after the reviewed bridge update, compare cold
  and warm response timing with the same configured model and real gameplay.
  Confirm fresh NPC/save contexts, rapid Stop/load cancellation, bounded idle
  retirement and correct speech/actions. Synthetic transport timings do not prove
  a game latency improvement; memory retrieval remains a separate cost.

- [x] Startup regression checks: desktop executable discovery, zero-tool isolation,
  primary reply validation, preserved configuration on failure and explicit errors
  without another LLM. Windows wrapper refuses unverified/old/wrong-model health.
- [x] Flat startup return check through the normal launcher after installing the
  reviewed startup update. Synthetic readiness is separate from game acceptance.

- [x] Focused adapter tests cover text-only boundaries, JSON validation, optional
  action amounts, provider fallback, contention and fresh request ownership.
- [x] Current-binary stub proves tool/context isolation; synthetic live checks
  exercise Codex, forced OpenRouter fallback and SYNTH driver parsing.
- [x] Native `/talk` ignores the selected model slot (primary connector only); Home, runtime status and one
  `[talk]` log line per slot change now say so. Routing is unchanged; disposable-stack evidence only.
- [ ] Comparative in-game model-slot, latency, character quality, cancellation,
  fallback and sustained-load evidence. Backend/provider proof does not satisfy
  this gate. See [CODEX-LOCAL-PROVIDER.md](CODEX-LOCAL-PROVIDER.md).

## Quest-aware knowledge

- [x] Backend integration validation: owned direct reports, saved ancestry,
      actual action/rechat responder, narrator journal role, malformed evidence,
      exact participant bindings, protected article replacements, and preserved
      prewar/vocabulary/equipment behavior. See [QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md).
- [x] Quest query performance validation: ordinary and materialized ownership
      projections return identical evidence fields, exclusions, order and bounds.
      Only the quest reader opts in; lock and statement timeouts remain unchanged.
- [x] Focused natural follow-up validation: limited English plan/settlers
      references use a unique earlier direct player report, preserving source,
      actor, save, cancellation, audio and responder boundaries. Ambiguity,
      disavowal, quotation and unrelated topics cannot infer quest identity.
- [x] Direct exact-title noun assignment repair: explicit qualified
      seeds and recovery from unnamed noun barriers while retaining named-quest
      ambiguity and all source/save/private-reader exclusions.
- [x] Direct title/category validation: one generic quest/mission category can
      end the asserted exact-title binding; unknown suffixes, coordinated topics,
      named ambiguity and private reader/save/lane boundaries remain fenced.
- [ ] Flat natural follow-up return check: teach one displayed quest once, then
      discuss its plan without repeating the title; uninformed NPCs and earlier
      saves must not acquire the association. General first-time aliases remain open.
- [x] Cancellation repair validation: preserve already-completed player text/audio
      learning while rejecting replay and late work; cancelled interrupted inputs,
      context anchors, nonplayer descendants and actor/save isolation remain fenced.
- [ ] Flat return checks: teach one NPC by naming a freshly observed quest;
      another NPC and a same-name clone must not acquire the report. Load an
      earlier save and confirm the later report is absent. Review Preston's
      authored background without private objectives or confirmed outcomes.
- [ ] Complete a new quest-teaching conversation, then begin a later turn that
      cancels the previous context. Confirm that only the taught NPC retains the
      attributed report. Earlier erased receipts are not restored by the repair.
- [ ] VR journal/report ownership and headset acceptance. Flat evidence is separate.

## Native relationship dispatch

- [x] Focused automatic-dispatch validation: terminal and non-NPC rechat markers
      cannot mask completed dialogue in either evaluation lane. Provider stubs
      cover unchanged results, addressed NPC-pair directions and deduplication,
      distinct-responder private-source refusal, cancellation, lease replacement,
      retry limits and saved-publication boundaries. See
      [NATIVE-RELATIONSHIP-MIGRATION.md](NATIVE-RELATIONSHIP-MIGRATION.md).
- [x] Flat appreciation publication: a completed Codsworth exchange produced one
      accepted positive evaluation and one directed player relationship revision.
- [x] Historical response repair validation: a completed text/audio receipt must
      remain saved-visible after normal replay-cache clearing, while unfinished
      or unrelated failed requests, malformed receipts and earlier saves decline.
- [ ] Flat friendship visibility: compare a saved-visible baseline with the next
      completed evaluation after a natural appreciation conversation. A score
      change is optional. The initial publication check exposed lost visibility
      on the following turn; disposable repair validation is complete and
      saved-reader gameplay remains open. Broader gameplay and separate VR
      acceptance remain open.
- Historical NPC-pair regression coverage binds an accepted ready result to its
      flat prepared public direct-parent rechat with independent parent and responder proof,
      immutable response and exact effective scene. Both directed saved readers
      must retain published evidence after
      normal cancellation or a later chain closure, including loaded ancestors.
      Earlier saves, malformed or changed receipts, private/unprepared sources and
      actor/save/runtime-lane mismatches must decline. Shared history and live
      replay guards retain their existing behavior.
- [x] Prepared-responder regression validation: public A-to-B speech followed by
      prepared B-to-A speech must capture B's receipt, preserve the canonical
      request/context, publish both directed revisions once and retain them after
      Stop and a later reload, including a prepared rechat parent and a distinct
      later scene target. An earlier save must exclude them; private captured
      target inputs and malformed or unprepared responder evidence must decline.
- [x] Flat public NPC-pair return check: observe an addressed public NPC exchange,
      then close its conversation and reload a later save. Check both directed
      relationship readers against the same accepted publication. Scene movement,
      action-result ancestry and inventory overlays need separate evidence.
      The October 24 flat run retained both exact directed affinity-3 revisions
      across Stop, a new manual save and actual reload. An older save's ancestry
      excluded both later revisions while the original records remained intact.
      Codsworth's older-save reader was available; Jun was outside that scene.
- [ ] Separate VR public NPC-pair gameplay and saved-relationship acceptance.

## Install and upgrade

- [x] Selected content-source checks: official plugin/local identity separation,
      populated upgrade preservation, atomic bundle failure rollback and regional
      lore isolation. See [FALLOUT-CONTENT.md](FALLOUT-CONTENT.md). The roster remains
      incomplete; backend checks do not establish paired game behavior.
- [x] Listed character backlog researched and authored; suitable exact bindings
      prepared, shared Curie/Virgil physical-form aliases and Deacon cover profiles
      covered by disposable tests. Four special identity drafts stay withheld.
      This is source acceptance, not a claim of full cast or game acceptance.
- [x] Everyday Fallout vocabulary and 125-article catalog validated: tatos, caps,
      common chems and prewar public culture; ordinary dialogue receives bounded
      basic vocabulary with era and custom-article access respected. Speech-only
      radroach/radroaches hints preserve subtitle text and existing dictionary rows.
      See [LORE-ACCURACY.md](LORE-ACCURACY.md).
- [ ] Lore and pronunciation return checks: ordinary conversation uses tatos and
      caps naturally; characters distinguish familiar chems without acquiring
      specialist knowledge; selected TTS voices pronounce radroaches correctly.
      Subtitles, custom knowledge and prewar character limits remain intact.
- [ ] Character form return checks: Curie remembers her robotic life after the
      synth transfer, uses her selected robot/synth voice and retains the same
      companion history; Deacon's recurring costumes retain memory; mutant and
      human Virgil acknowledge their own past. Confirm effective Curie race/voice
      capture, preserved custom voices, and no accidental cross-reference history merge.
- [ ] Canon speech return checks: English prompts and direct acknowledgements
      leave Takahashi speaking only his Japanese phrase. Tony, Sparks, Ahab, Grun
      and the Vault 88 ferals retain nonverbal game behavior.
- [ ] Provider voice coverage audit: distinguish captured native voice labels,
      available XTTS samples, cached Cartesia clones/IDs and assigned ElevenLabs
      IDs. New templates do not create or validate hosted voices. Audible
      acceptance and absent-voice fallback remain open.
- [ ] Selected DLC return checks: actual newly encountered NPC receives its own
      template, local knowledge and assigned voice; no hidden identity or future
      quest outcome is revealed through static content. Commonwealth strangers
      retain regional limits, and existing authored sheets and memories persist.

- [x] Windows launcher source: offline build and deterministic ownership,
      saved-data mount/network/port, ordered start, readiness, cancellation and
      configuration checks. See [WINDOWS-LAUNCHER.md](WINDOWS-LAUNCHER.md).
- [ ] Windows `SYNTH.exe` user acceptance: starts the configured backend and required
      services, checks readiness, opens the web dashboard automatically, and
      provides a **Launch Fallout 4** button through F4SE. Existing configuration
      and runtime data survive normal startup; failures show an actionable message.
- [ ] Clean machine: following the README on a fresh WSL install gives `health.php` with
      a healthy database, schema and background processor on `127.0.0.1:8087`.
- [x] `health.php` from the exact source on a disposable PostgreSQL 17.11 (pgvector 0.8.7, PHP 8.4.27)
      on port 55432 set through configuration, with a synthetic custom config loaded once (marker): 200
      when current, including while both advisory locks are held (~0.27 s); 503 with the matching
      `schema_migrations` for an empty database and a true pre-ledger install (`missing`), an unknown
      record (`unknown`), a missing `vendor/`, an unreachable server and `SQL_ASCII`; `pending` only
      as an owner-run synthetic fixture. Fresh install and an idempotent rerun pass; no health
      request writes the log or database. `tools/bootstrap-database.php` exits 1 when unreachable.
- [x] Quickstart refusal: an HTTP fixture gives GET 503 and a refused POST with no writes. In a
      browser, the healthy screen showed, then with an injected unknown ledger record a real Save
      and Continue displayed the refusal. The GET recovery page was checked visually at 1280 and
      390 px with no narrow overflow. A browser check with the database unreachable was not run.
- [x] Focused PHP tests: 35 tests, 5,001 assertions, no failures, errors or skips; the release
      audit covers 548 PHP files.
- [ ] Hosted CI on the PostgreSQL 17 PGDG cluster (Actions are disabled).
- [ ] Re-running the database and deploy scripts is idempotent. Configuration, voices,
      uploads and the database stay intact without `-Reset`.
- [ ] Upgrading from an earlier SYNTH install applies only the pending migrations. Existing
      profiles and memories remain.
- [ ] The optional `start-dev.ps1` launcher serves the UI on its port, and a client with a
      matching `BaseUrl` connects.

## PipVision Gallery descriptions

- [ ] On desktop and narrow screens, reload PipVision Gallery with `view=looks` and a search.
      Check Descriptions, open a place or person by keyboard, cancel Delete and close. Focus returns
      to the card. Reload with `show=looks` and check that Captures shows only locked captures.

## Configuration and UI

- [ ] Edit a pronunciation and clear each list filter independently. Verify focus returns to the
      corresponding search and the draft survives. Cancel the edit to enable Delete for that rule.

- [ ] Move the NPC default and then the Narrator default. After each move, edit the former default
      without reloading the page and check that unrelated metadata survives. Fail the refresh and
      verify that retry only reads. Check Save All and Metadata JSON in two tabs. A stale draft must
      remain available after a 409 until explicitly discarded. Verify clone and import still create profiles.

- [x] Disposable rendered-page checks: installed biography/DLC lore visibility in
      the canonical schema, distinct library/encountered-profile home counters,
      effective custom overrides, alias/tag search and lossless article editing.
      Paired gameplay and visual layout acceptance remain separate.
- [ ] Dashboard content-pack import: separate reusable character/lore files,
      stable identity metadata, versioned validation, conflict preview and atomic
      installation. The named biography CSV now matches the existing fifteen-column
      custom-biography importer; that path does not transfer factory identity mappings.
- [x] Manual character review: the user approved the 204-template reading copy on
      9 October 2026, requesting supported appearance expansion. Eighteen stock
      descriptions were refined; uncertain or dynamic traits remain conservative.
- [x] Manual lore review: the user approved the 125 articles on 9 October 2026;
      the article CSV remains byte-for-byte unchanged.
- [ ] Manual lore review of the 193 NPC person articles (catalogue `content-v5-2026-12-11`):
      the per-topic `uncertainties` in `data/fallout_worldknowledge_sources.jsonl` list the open points.
- [ ] In game, check the 367 subject-bound person articles (catalogue `content-v8-2026-12-24`): a named NPC
      never receives its own article (`own_subject` in the World Knowledge trace) and reads its home and
      faction articles through its reader tags (`data/fallout_worldknowledge_subjects.csv`).
- [ ] Equipment additions: review 201 importable physical descriptions and 43
      named-variant reference entries. Check physical descriptions and exact item
      identity matches with the paired game. Source and disposable tests do not
      establish gameplay or per-instance mod evidence. Recognition controls remain
      separate development work.
- [ ] Paired gameplay: newly encountered actors receive the correct stable template;
      custom/locked profiles retain their edits. Check tatos, caps, common chems and
      radroach pronunciation with the selected voice provider.

- [x] Quickstart saves the LLM connector, TTS and STT. Missing optional keys fail cleanly,
      without PHP warnings. Disposable PostgreSQL 17.11 and PHP 8.4 with `error_reporting=-1`, mock
      provider only, a keyless LLM connector and no TTS, STT or ITT connector: every dashboard and
      connector page, a legacy game turn, `/talk`, the Quickstart saves (blank API keys, TTS `none`
      and a keyless TTS and STT choice) and the service manager tasks. The run logged 6 warnings
      and deprecations from web requests and 25 from the CLI before the fix, and 0 and 0 after.
      Before the voice-optional change `/talk` without a usable TTS connector ended with
      `native_turn_ineligible` / `tts_profile_unsupported`; it now completes as text (see the
      voice-optional item below). Not covered: live providers and a real recall service.
- [x] Voice optional on `/talk`: a profile with no TTS connector, a TTS provider that fails, and a
      provider that returns silent audio each deliver every line as text with a correct
      `text_presented` receipt, history and no PHP warnings; working TTS is unchanged. Disposable
      PostgreSQL 17, mock providers only. In game: unverified (see the client acceptance list).
- [ ] The STT diagnostic shows a clear message when no local sample is present and
      transcribes a locally supplied WAV.
- [ ] Theme: headings and monospace text render with the system fallback fonts.
      Desktop and narrow layouts, keyboard focus and contrast are unchanged.

## Paired runtime (with the client)

- [ ] Sourced named profiles and world/object descriptions behave in the paired game:
      identity, family history, expertise, current equipment and pre-war access.
      See [FALLOUT-CONTENT.md](FALLOUT-CONTENT.md) for installed scope and return checks.

- [ ] Equipment switches: pistol, shotgun and laser musket answers follow each
      request's current capture; stowed gear and Vault 111 clothing are described
      accurately. See [OBSERVED-EQUIPMENT.md](OBSERVED-EQUIPMENT.md). Populated
      sheets, Lucy's family and Quincy expertise passed the reported return test;
      equipment answers require retesting after the request-local observation
      and runtime tool-scope corrections. The first compact-prompt retest reached
      the provider correctly but still produced stale gear answers/refusals.
- [ ] Save labels distinguish separate save-owned copies of a named NPC; latest
      follows accepted context, and profiles and histories remain separate.

- [ ] Dialogue, rechat ordering, actions, STT and the five in-scope TTS providers work with
      real providers. Record provider names, never keys.
- [ ] Cartesia prosody candidate: Sonic 3 requests return usable audio; the assigned voice
      persists, speed choices work and English emotion guidance is natural with the
      connector option enabled. Repeat with guidance disabled, queued settings changes
      and cancellation. See [CARTESIA-PROSODY.md](CARTESIA-PROSODY.md).
- [ ] Relationship, memory and diary workers process the queue without log loops.
- [ ] Current NPC combat targets: the actual response speaker identifies its own
      captured opponent when it differs from the scene focus/player. Target
      changes and unresolved observations remain truthful; enemy observations
      never expand audience/readership. See [COMBAT-TARGETS.md](COMBAT-TARGETS.md).
- [x] Native memory accepted-text recovery: disposable interruption, lease,
      checkpoint integrity, source/save visibility and immutable publication checks.
      See [NATIVE-MEMORY-RECOVERY.md](NATIVE-MEMORY-RECOVERY.md). Game production and
      sustained worker recovery remain separate open gates.
- [x] Native history game-clock projection: disposable UTC/game-clock settlement,
      owned five-event batching, frozen clock consistency and actor/save isolation.
      Completed-input retention remains covered. See [NATIVE-MEMORY-RECOVERY.md](NATIVE-MEMORY-RECOVERY.md).
- [x] Paired flat game return check: automatic capture and immutable publication
      after game-clock settlement, followed by reported correct natural recall.
- [x] Memory survives a new manual save/reload with the same NPC; the recorded
      prompt contains stored-memory content and the player reports correct recall.
- [x] Stored-memory NPC isolation: two uninvolved NPCs receive their own saved
      histories; the private plan summary is absent from both recorded prompts,
      and the player reports that neither NPC knew the plan. STANDARD mode only.
- [ ] Earlier-save memory isolation, formal whisper mode, long-session worker
      stability and VR remain separate open checks.
      The observed session has no suitable pre-conversation save for the earlier-save check.
- [x] Automatic memory dispatch validation: terminal and non-NPC continuations
      cannot mask completed NPC dialogue in the same owned turn; publication,
      replay prevention and prepared NPC responder checks use disposable fixtures.
- [ ] **Optional voice enhancement (user-added):** opt-in emotional delivery for
      Cartesia and ElevenLabs, preserving assigned voices and captured queued
      settings. Reuse supported per-line controls; optionally derive bounded mood
      from current observed events, disposition, relationships and the NPC's own
      accepted diary. Existing Cartesia line-mood guidance and ElevenLabs audio-tag
      configuration are groundwork, not context-derived emotional acceptance.
      Verify enabled/disabled behavior, neutral fallback, control-tag separation
      from displayed dialogue, audible tone, latency, cancellation and save/load.
      Keep disabled by default. ElevenLabs is an optional addition to the previous
      five-provider scope, not a required provider change.
- [ ] Stale-generation and cancelled requests leave no late speech or actions.
- [ ] Sustained session: stable queue depth and no runaway worker processes.

## Publication gates

The human already authorized mechanical content hygiene (workstation paths, scratch locations and
private backup destinations in tracked docs), and that pass is done. The project license is
chosen. The remaining history and publication decisions below need human direction.

- [x] **License:** the human chose the GNU GPL v3.0 (2026-10-06). The root `LICENSE` is the
      unmodified GPLv3 text. `MIT-LICENSE` and the CC BY-SA 4.0 and OFL notices are kept.
- [ ] **History:** history inherits HerikaServer/DialecticServer commits and the removed
      binaries, and it exposes author email addresses. Choose between publishing the reviewed
      history and a fresh snapshot. That choice needs human direction.
- [ ] **Assets without recorded provenance:** the provider logos in `ui/images/core/icons/`;
      `ui/images/paper.jpg`; the GIFs in `ui/css/`; and the screenshots in
      `ui/addons/pmstt/`. The unused `ui/images/DwemerDynamics.png` has been removed.
      The favicon and navbar
      now use resized copies of the human-supplied SYNTH icon `ui/images/synth.png`
      (`synth-navbar.png`, `favicon.ico`), recorded in
      `THIRD_PARTY_NOTICES.md`. The inherited portraits, book icon, navbar strip and unused
      wordmarks were removed (see `THIRD_PARTY_NOTICES.md`).
- [ ] **UI review:** desktop and narrow-width keyboard review of the plain navbar, the SVG
      default portraits, the World Knowledge icon and the STT "sample unavailable" state.
- [ ] **Seed data:** confirm the sources of the item-description and biography SQL seeds
      in `data/`.
- [x] **Docs:** workstation paths, scratch probe paths and private backup destinations in
      `FEATURE-PARITY-MATRIX`, `INWORLD-VOICE-REPAIR`, `SERVER-FILE-LAYOUT` and the `NATIVE-*`
      docs are replaced with placeholders. Dated receipts are kept as historical evidence
      (see [HANDOFF.md](HANDOFF.md#historical-receipts-and-placeholders)). Git history still
      contains the original paths.
- [ ] **CDN requests:** the UI loads fonts and scripts from third-party CDNs. Disclose this or
      vendor them with their notices.
- [ ] **Secrets:** a baseline Gitleaks 8.30.1 all-ref scan found only reviewed
      non-credential matches. A scanner only covers its own rules. Re-run on the final head.

## Temporary conversation movement

- [ ] Flat addressed participants remain still while a reply or NPC exchange is pending; bystanders continue normal AI.
- [ ] Temporary holds release at completion, cancellation, Stop, combat and before an action; explicit waits and save/load remain correct.
- [ ] NPC-to-NPC reply and fresh saved relationship publication pass after the exact paired update is installed.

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

## Settings browser shortcuts

- [ ] Check full and light plugin placements, duplicate bindings, missing links, invalid selectors and repeated parameters. Only a unique match may redirect.

## Dashboard request safety

See [HANDOFF.md](HANDOFF.md#dashboard-request-safety-candidate).

- [x] `php -l` on every changed PHP file; `git diff --check`.
- [x] `DashboardContentCatalogTest` (7 tests: guard decisions, index and Events/Memories stale links and
      token-less POSTs refused with rows unchanged, Events/Memories rendered without `conf/conf.php`) on a
      disposable PostgreSQL 17.11 with pgvector 0.8.7 in a private WSL network namespace, run as `nobody`
      against a snapshot of the candidate tree. Hosted CI not run.
- [x] HTTP probe through real Apache 2.4.69 with mod_php 8.4 and the shipped `Require local` /
      `AllowOverride FileInfo` policy, in the same namespace, on a fresh `synth` database from
      `tools/bootstrap-database.php`, with no `conf/conf.php`. Results:
      - Bare index GET and HEAD: `302` to Home. Configuration, logs, schema and the session store are unchanged.
      - Home GET and HEAD, and profile-loader pages: no log rotation (oversized sentinel logs kept), no
        worker start, and a deleted optional narrator row stays absent.
      - The remaining bootstrapping pages (Config Hub, Control Panel, profiles, API badge, LLM/TTS/STT/ITT
        connectors, Narrator, NPC master and report, Player, Global Settings, AI Response, Request and
        Relationship logs, Response Queue, Server Plugins, Function Editor, Diaries, PipVision, World
        Knowledge audit; GET and HEAD): with three oversized known logs, the four optional narrator rows
        deleted and a malformed NPC JSON row present, a `pg_dump` digest of `synth` and `synth_meta`, the
        table write counters and the log inodes are unchanged, except the first view of the TTS and STT
        connector pages, which writes one default connector row. A POST save still seeds the narrator rows
        and rotates the logs, and the NPC repair still persists on POST and in the CLI.
      - Without PHP's PostgreSQL extension (CLI `php -n`), Home renders the setup guidance.
      - Events/Memories, the index tables, the diary book, the adventure log and the event API: these render
        without the override.
      - Stale action links: 21 GET and HEAD pairs answer `400` and the vector pages answer `405`.
      - Refused before session or data: cross-origin, `null`, same-site-port, scheme-mismatch, cross-site
        fetch metadata, foreign-Referer and evidence-free browser POSTs, and cross-origin Quickstart and
        package POSTs.
      - Same-origin event deletes, hidden-type changes, memory delete and LLM connector create/delete
        succeed with the token. A wrong or missing token answers `403` with no change.
      - Check Quickstart with both local MiniMe v2 endpoints, either endpoint invalid and the service down.
      Check that retargeted speech and audio-rooted rechat never contact either endpoint, even after a reply.
      Verify typed recall with the origin grant and text-only fallback for older name-targeting clients.
      Confirm flat and VR questions and unpunctuated lines retain recall, completed negative statements
      skip only the initial search, and actions remain available. Verify cancellation and text fallback.
      - Array action values (`delete[]`, `rowid[]`, `value[]`) answer `400` with no change.
      - Headerless native package `probe` and `packages` calls pass.
      - Connector views leave the schema unchanged.
      - Malicious audit dates fall back to today. Regular dates and ISO weeks are kept.
- [ ] Browser clicks of the converted controls (desktop and narrow, keyboard, confirm and cancel). The
      evidence above is HTTP only.
- [ ] Coverage is the scripts that include `lib/runtime_bootstrap.php`, `ui/profile_loader.php` or the guard.
      Not reached: redirects (`immersion.php`, `native-*.php`), `system_health.php`,
      `tools/server_version.php`, `synth_setup.php`, the disabled `cmd/action_ai_update_appearance.php`, and
      included helpers. The private narrator page keeps its own token.
- [ ] GET writes were converted only on the pages named in the handoff. Other `ui/` scripts were not audited
      for GET writes. Existing POST forms without a token rely on the origin check.
- [ ] Not covered: the `ui/tests/*` pages, and an append to an already oversized `synth.log` still rotates it.
      The first view of the TTS and STT connector pages still writes a default connector row.
- [ ] Fresh empty database: the index now lands on Home rather than Quickstart. Not checked against an
      uninitialised database.
- [ ] DNS rebinding: `ui/` refuses a Host that is not loopback, an IP literal, this machine's name or listed in
      `SYNTH_ALLOWED_HOSTS` (HANDOFF, Dashboard request safety). Disposable HTTP evidence only; native endpoints
      are not covered and no real LAN or rebinding browser check has run.
- [ ] Deploy, installed Apache/PHP-FPM, and in-game plugin package flows: none claimed.

## Write-only credential forms

- [ ] Round-trip a masked token inside a profile metadata list with an unrelated edit. Verify persistence
      with synthetic values, explicit null clearing and refusal of reordered or indistinguishable entries.

See [HANDOFF.md](HANDOFF.md#write-only-credential-forms-candidate).

- [x] `php -l` on the changed PHP files; `git diff --check`.
- [x] HTTP probe on a disposable PostgreSQL 17.11 with pgvector in a private network namespace, a fresh Doctrine
      install and a loopback mock provider, with synthetic keys only: 84 credential checks (no saved key in page
      HTML, scripts or redirects; blank keeps, Clear empties only its row; token, method and malformed-key
      refusals; saved-key Test resolved server-side) and 77 case-variant and stale-form checks (lowest-id card,
      distinct variant rows, stale bulk forms refused before writing, first save of a missing preset). No
      synthetic key appeared in application, PHP or request logs.
- [x] The 159 dashboard request-safety HTTP checks through real Apache and `DashboardContentCatalogTest`
      (7 tests, 328 assertions) on the merged tree.
- [x] Release-tree audit: 549 PHP files linted, 374 JSON files validated.
- [x] Disposable browser inspection at desktop width and 390 px: saved-key inputs empty; a saved case-variant
      Test returned HTTP 200 from the mock provider.
- [ ] Simulate a failed API Keys read after an unconfirmed change. Retry with the keyboard.
      Verify the warning stays visible, unchanged drafts survive and only list reads are sent.
      Return an incomplete second page and verify Retry stays available. A complete empty list should clear the rows.
- [ ] Simulate a failed local list query, then a failed shared query after readiness. Check that
      both preserve drafts and offer Retry. Verify local rows remain usable without a shared store.
- [ ] A 5 px horizontal overflow remains on the API Keys page at 390 px.
- [ ] Browser keyboard, Save, Clear and confirm/cancel workflows. The evidence above is HTTP plus page inspection.
- [x] Custom-key Delete id: on disposable PostgreSQL 17.11 in the same namespace setup, a valid custom id deletes
      only that row; 15 malformed forms, a missing id and canonical or case-variant preset ids answer
      `err=not_found` with the table unchanged; a foreign-key-referenced row answers `err=save_failed` and is
      kept; token, array and GET refusals are unchanged; no PHP warnings. The same probe on the previous source
      deleted another row for 8 malformed forms. Browser click-through of Delete is not checked.
- [ ] Custom-key create computes its id in PHP (`max(100, highest id + 1)`); concurrent creates are unchecked.
- [ ] Real provider keys, the installed runtime, hosted CI (Actions disabled), deploy and in-game use: none claimed.

## Settings page search

- [ ] Open search on Profiles and Settings with Ctrl+K or Command+K. Check arrows, Enter, Escape,
      focus return and narrow screens. Cancel navigation with an unsaved draft and verify it survives.

## Worn gear

- [ ] On flat, remove two worn armor pieces by text and audio. Verify both remain in inventory.
- [ ] Change the second piece, enter combat, cancel or load during removal. Check partial results and stale work.
- [ ] Check single weapons on older peers and absence of batch offers on VR.

## Player exchange

- [ ] On flat, confirm the exact placed target once and check focus restoration, the native inventory owner and close without changes.
- [ ] Cancel during authorization, save, reload, disconnect, move away, start combat or replace the target. No late opening or gift event.
- [ ] Verify older peers and VR hide Exchange. Check spoken gifts separately.

## Social toast

- [ ] Check reciprocal toasts with and without Nuka-World on flat. Verify standing, cooldown, interruption, save change, refusal, unchanged inventory and no VR gesture.
