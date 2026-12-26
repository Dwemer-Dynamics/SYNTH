# SYNTH open-alpha acceptance

## Flat Item NPC panel

- [ ] Open the launcher aiming at an item beside an NPC. Check the aimed item comes first, then nearby named single items
  with distances, and no stacks, runtime-created items, talking objects or existing object NPCs.
- [ ] Create a public and a private Item NPC with a picked and a Random voice. Check the menu closes, the HUD result, the
  rename and glow, and that each answers when aimed at, held and carried.
- [ ] Press Create NPC with an empty name, after the item was taken, and twice quickly. Check the panel shows the reason
  and stays open. With no item near, check the panel says so and Create NPC is disabled.

## Flat offscreen schedules

Track the unloaded actor, marker, B50 aliases and active B51 across several game minutes. Verify
physical displacement and a single meeting arrival, including a blocked route with no receipt.
At a work destination check B52, activity, departure and loaded Wait handoff. Test a saved in-flight
call, replacement, menu, combat, quest alias, conversation and Follow takeover. Check all three
aliases clear and the previous package ends without changing another owner's orders.

## Flat speech mix and portrait startup

On 1.11.240 the game resolved Master, Voice and Music in fresh sessions. Verify audible slider
tracking, mute, music attenuation and restoration separately. F8 and wheel portraits persisted
for a specific NPC and a later F8 portrait showed new headwear. A paused upload produced no
capture. Repeat with same-name actors, equipment changes during rendering, and nondefault HUD
and FOV settings. Without a renderer the saved camera JPEG showed the NPC and HUD. Check framing,
frame cost and hidden-HUD behavior separately. Keep VR separate.

## Barter quantity offers

On each supported flat build, compare the server command with both lists after sorting and filtering,
including duplicate labels, price perks and changing quantities. Check rejection after cancel, vendor
switch, pending transfer, pause and reload. Confirm older clients and VR return no offer.

## VR companion orders

- [ ] Verify missing or stale scripts and missing mappings keep orders unavailable without losing dialogue.
- [ ] With CompanionOrders enabled, verify Follow Player, Follow Actor, pace, seat and Stop on the exact NPC.
- [ ] Check a native follower, a settler and another mod's follower retain their roles after Stop and reload.
- [ ] Interrupt pending calls with combat, cancellation and load. Check saved aliases clear and stale replies fail.

## Optional VR observations

- [ ] Test 1.2.72 with and without the observer, on new and existing saves. Confirm quest startup,
  registrations after reload, no stale callbacks, no grants from older peers and no unrelated world feeds.
- [ ] Read a nearby perk magazine twice, then a private note. Verify one addressed title and no body.
- [ ] Complete and interrupt sleep and wait separately. Cancel before starting and load mid-rest.
  Check each history row, ignored mod events, lost acknowledgements and bounded retries.

## Native dialogue captions

- [ ] On flat, replace a SYNTH caption with a game line using identical speaker and text.
      Check missing, delayed and present audio. Cancel or advance SYNTH while the line is
      visible. Verify native text survives, no extra voice or receipt appears, and the next
      caption works after native clear. Repeat with source contention and save reload.
      With a stale matching source and empty HUD, cancel the first line and verify the next appears.

## VR dashboard shortcuts

- [ ] Keep Headset controls open beyond ten seconds. Verify legibility, head tracking, each setting and its server acknowledgement. Test back, double tap, refusal, timeout, refresh and loss of focus during review. Require no stale submission, no configuration writes and no lingering overlay after reload. Check HUD and Web fallback without IVROverlay_018.
- [ ] Test left and right A and Grip with dedicated OpenVR bindings. Check controller tap for chat, hold for HUD, both HUD choices without a browser and all ten Web pages. Confirm no duplicate game action. Try unsupported buttons, absent runtime, role swaps, lost tracking, overlay, mixed keyboard input, chords and reload while held. Require neutral recovery and verify keyboard fallback. Check text clipping and HUD delays during speech.
- [ ] In Fallout 4 VR, verify a keyboard tap refreshes status and opens Home once. Hold for the HUD, check readability and wraparound, then open each desktop destination. Check browser refusal and server outage. Double tap, wait ten seconds, switch focus, open the Pip-Boy, halt and reload while holding. Verify no stale selection or delayed launch and require a fresh press after each interruption.

## Speech mix and music restoration

- [ ] On flat and VR separately, move Master and dialogue through mute and back during
      NPC, player and narrator speech. Check filler gain without music ducking.
- [ ] Check music before, during and after successive lines, mute, Stop, interruption,
      pause, load, title return and reconnect. Change the music slider and another mod's
      attenuation mid-line. Verify both survive and DuckMusic off never lowers music.
- [ ] Test Pip-Boy with pause on and off, resume position and no stale start after load.
      Walk behind a wall, submerge each actor, emerge and clear the wall. Verify Muffle
      off and nonspatial voices stay clear. Check VR headset movement and missing mappings.

## VR container observations

- [ ] On VR 1.2.72 exchange items both ways with one living NPC. Compare net HUD
      counts with both inventories. Check unchanged close, equip only, a different
      target, a partial inventory, combat, cancel, reload and missing mappings.
      Expect no stale notice, server gift attribution or automated movement.

## VR equipment

- [ ] On VR 1.2.72, verify single weapon and armor equip and removal, exact inventory
  receipts and unchanged counts. Check duplicate stacks, locked gear, wrong actors,
  combat, menu entry, interrupted loads, missing mappings and older server responses.
  Confirm no gifts, transfers, consumption or companion orders are offered.

## Room rentals

- [ ] Flat Tony, Clair and Yefim. Compare live rate, one caps removal, balance and bed assignment. Check stock
  expiry and death restore the NPC owner, including Yefim replacing the inn faction. Test a changed script binding, split or extra payment,
  stale status, insufficient caps and reload mid-dialogue. A new inquiry must never debit or replay a receipt.

- [ ] On flat and VR check the Talk hint, decline without payment, rent through the game and check caps, bed, reload, expiry and proprietor death.

## VR life transitions

- [ ] Verify VR 1.2.72 with and without the observed death grant. Check one nearby death,
      no killer or weapon, no first-seen corpse event and one subsequent return. Test menus,
      save changes, missing actors, replaced handles, reanimation and a busy delivery queue.

## Manual conversation groups

- [ ] Interrupt initialization before the status arrives. Verify the client stays running and group
      controls remain unavailable until a complete initialization grants them.

- [ ] In Scene, choose two same-name actors. Check the nearer bystander stays out. Verify six choices,
      removal, End group, a new joining after removal, and reset on loading a save.
- [ ] Aim, use Talk, and try a unique opening name with Name Addressing on. Verify one speaker and
      unchanged boxes. Return to Auto and verify only eligible members reply. Check text and voice.
- [ ] Delay Talk and Auto replies. Enter and Send must preserve the draft without submitting it.
      Confirm an older reply cannot unlock Send and a refusal retains the previous recipient.
- [ ] Aim at a nonmember with 18 actors nearby. Keep a distant member visible in the first 16 rows.
      Check Auto stays disabled until membership arrives and End group works with unavailable members.
- [ ] Choose Talk, close Scene and record without aiming. Check the same actor answers until Auto.
      Edit membership during context publication and recycle a runtime reference during prefetch.
      Verify neither stale roster nor replacement actor gets a continuation.
- [ ] Remove and rejoin a recorded listener before release. The old recording must fail. Test departure,
      Whisper, Close, Everyone, VR and an older peer. Verify hearing and history separately from replies.

## Chat reading position

- [ ] Scroll back and wait for more captions. Verify the draft stays intact and New context
      returns to the latest line. Open Advanced and check Tab and Shift+Tab reach the position
      controls. Close and reopen chat and verify the old notification is gone.

## Drunk NPC idle (flat)

- [ ] With both switches enabled, have a human NPC consume three beers within two game hours and reply.
  Observe the standing idle after speech, natural exit and continued normal AI. Confirm no damage or hostility.
- [ ] Check combat, furniture, menus, scenes, busy actors and distant speakers skip attempts. Check sober replies,
  expiry, death, unloading, save changes and rollback retire the timer. Verify each switch off and VR leave speech intact.

## Flat Interact comparison

- Check a matching and an absent base item, quantity bounds, alias, equipped and split stacks.
- Verify actual pause during choice, then resumed simulation before one comparison. Test delayed
  menu creation, Escape, focus loss, another menu, save, load, Stop, disconnect, frozen calendar,
  stale authorization and same-count stack replacement. Require no result after interruption.
- Verify inventory conservation, focus restoration, older peers and unchanged Exchange.
- Describe What You Do (V205): open Interact with no movable item and send with No Item; send with no item, a
  transfer row and a Misc row; check the NPC reacts to an action,
  history keeps `*text* (using item)`, Not sent in Auto Chat or Narrator mode, Escape closes the item list first,
  and an unsent description returns at the next opening.

## Compact chat drawer

- [ ] At 640 by 480, open Advanced with a long recipient name and an ordinary caption.
      Verify the caption is readable, scroll the drawer and reach both position buttons.
      Close the drawer with Escape and check that the draft survives.

## Background Life from the NPC wheel

- [ ] Open History for another NPC, then choose Wheel NPC profile. Verify the original
  wheel NPC opens and enrollment stays unchanged until explicitly toggled.
- [ ] Hold Enter while opening a locked Profile or one without a Background Life switch.
  Verify Back stays focused, no further reads occur and a fresh press returns to chat.

## Player portraits

- [ ] Open Player from the flat menu with and without dashboard permission. Check focus on return,
      blocked navigation during a pending edit and compatibility with older menu assets.

## Wheel profile picker

- [ ] Type a name to select a profile. Check matching and truncated names at enlarged scale. Confirm the ID stays visible for
      a disabled current choice. Check locked, empty and read-only states.
- [ ] Try switching with unsaved Roleplay edits. Confirm the draft survives and no assignment
      is sent. Test a failed change, reread and retry with the new revision.

## Overlapping replies

- [ ] Check an ambient exchange with two distinct speakers, an interrupted tail, a failed incoming start, pause, Stop and load. Verify child receipts, restored sound and serial fallback on older peers.
- [ ] On flat and VR separately, check action-result replies, late child actions, parent rejection and both voices draining before Stop. Confirm parent-first receipts and no early action.
- [ ] In VR, start vanilla speech during overlap. Check that only its actor yields, the other voice keeps its headset mix and no native sound is stopped.

## Flat Settings Status

- [ ] Check that the local session explanation is readable without hovering, even at enlarged menu scales.
- [ ] Open Settings and check that Status identifies the opening sample. Refresh
      once and verify the sample changes to Refresh on a compatible host.
- [ ] Verify Unknown replaces an earlier Ready sample when readiness is unavailable.
      A stale response or ordinary setting change must not claim a new sample.
- [ ] Verify Refresh never requests Initialize. Close and reopen after a load change
      and confirm the previous sample is gone.

## Flat Utilities

- [ ] Open Utilities from the launcher and from Status at enlarged scale. Verify the warning,
      counts and queued status. Confirm each action closes the menu and sends one command.
- [ ] Reopen during discovery and automatic sampling. Check counts, Stop, immediate Send All
      after Stop, and saved samples. Repeat after reconnect and load. Check keyboard focus and
      double-clicks at enlarged scales in the embedded view.

## Settings browser shortcuts

- [ ] Verify Narrators keeps the speaker, dirty edits block Web, duplicate names open distinct profiles and NPCs, expired selections fail and older hosts hide links.

## Flat Profiles overview

- [ ] Browse a second-page namesake. Refresh after reordering and changing the assignment.
      Check that the same ID stays selected and the banner reflects the new assignment.
      Remove that ID and refresh. Check the reset notice and current card. After a failed
      read or a new opening, verify that the previous selection is gone.

- [ ] Check slots 1–4 with a missing placement, a duplicate and a match on the next page.
      Browse a profile above slot 4. Confirm the target assignment stays unchanged and
      Refresh clears the old summary while loading. Check scrolling at enlarged menu scale.

## Flat model selection

- [ ] Check Global and two same-name profiles, including an unslotted profile. Try slot 1–4,
      clear it, and verify a different owner cannot be displaced. Check the separate chat slots.
- [ ] Change and discard voice, vision and mode choices. Confirm inheritance after clearing.
      Check fallback order without enabling the chain. Inspect the page for provider details.
- [ ] Change load, reopen, lose a save reply and try an old server. Require fresh readback,
      no automatic retry and a usable return to ordinary inspection.

## Flat Profiles edit fixture

- [ ] Check unmarked and older-server reads, fallback defaults, unslotted assignments and
      unsupported metadata. No edit control should be available. Verify VR stays unchanged.
- [ ] With an assigned profile different from the stored model slot, toggle Middle Term Memory.
      Check the shared-effect notice, dirty navigation guard, Discard and confirmed save on reopen.
- [ ] Lose a save reply after commit. Verify the disabled draft, no automatic retry and a fresh
      read on Discard. Reject wrong owners, stale tokens and mismatched readback.
- [ ] Force close and reopen or change loads during a save. Try Globals while Profiles is pending
      and the reverse. Require exclusion until completion and no late update to the new opening.

## Flat hotkey defaults

- [ ] Try Default when another local binding uses the key. Verify Cancel and Go to binding
      make no changes. Unbind explicitly and confirm the original key stays unchanged until retry.
- [ ] Check that ambiguous and framework-only conflicts offer no jump. Change the settings
      externally before Unbind and verify the stale request leaves the new values intact.

## Flat Globals

- [ ] After a save times out, try Escape and Close. Confirm Save stays disabled and the
      instruction to discard and reload remains visible. Choose Discard and verify the reread.

- [ ] Change four switches and filter one out. Try Close and Escape. Expand the review and
      check all four names at enlarged scale. Hold Enter on Keep editing and verify focus,
      filter and draft survive. Discard should leave Settings open without saving.

- [ ] Open Common with ordered, empty and web-only favorites. With an older server, check that
      Background Life still opens with all eight switches and Common stays hidden.
- [ ] Edit across both tabs and search. Save once and verify all eight values. Check that a late
      read cannot replace the draft and that reopening picks up dashboard changes.

- [ ] Remove and re-star a switch with an unsaved draft. Check dashboard order, save switches
      and confirm the stars remain editable. Omit star support. Keep switches and any advertised positions.
      Refuse a Common read with no uncertain change and check that switches can remain editable.
- [ ] Lose a star reply after commit. Reopen, replace the publication and try an older peer.
      Keep writes blocked through all three. Require fresh editable Globals negotiation and a
      successful Common read. Verify stored order without resending the change.

## Flat Voice & Audio

- [ ] At normal and enlarged menu scale, open Voice & Audio in flat Settings. Navigate to
      the final row with the keyboard and controller. Check focus visibility, label wrapping
      and that changing tabs preserves an unconfirmed volume adjustment.

## Flat NPC directory

- [ ] With a compatible server, choose an assigned profile whose first matching NPC
      was beyond page one. Check counts, paging, search, Retry and Back. Reassign the
      NPC externally and verify stale detail is refused. Check duplicate profile names,
      unassigned NPCs under All and unfiltered search with an older peer.

- [ ] Open a result on the second page and hold Enter. Check the read-only dialog stays
      open. Press Escape while loading and after confirmation. Verify each return requests
      a fresh page, focuses the previous position if present and leaves Settings open.

- [ ] From the wheel, open Settings and switch from Wheel group to Known NPCs. Search for
      duplicate names across pages. Select the second result and check its plugin and local
      form ID. Verify Back refreshes the list and no chat, targeting or edit occurs.
- [ ] Change saves during a lookup. Verify the old result clears. Check retry, controller
      navigation and the wheel group with an older server. Verify a host without Known
      support offers only the wheel group.

- [ ] Open Settings from a paired wheel with duplicate names and more than six eligible NPCs.
      Search, page and select by group position. Verify the target is first and selection changes
      no actor, profile or activation state. Check keyboard focus and scrolling at high UI scale.
- [ ] Change the scene or replace the context before entering Settings and while a card is selected.
      Check missing and changed identities never substitute another NPC. Confirm loss clears the list.
      Check startup, unpaired connections and VR cannot supply directory names.
- [ ] Switch quickly among Globals, Profiles and NPCs. Refresh, close and reopen during reads.
      Check stale results stay hidden, unsaved Globals block navigation and a failed local change
      survives a visit to NPCs. Verify a new load cannot restore the previous selection.

## Flat Global Settings

- [ ] At the full capability limit, compare both Globals cards with stored values and defaults.
      Check read-only fallback without an edit acknowledgement. Preserve a local draft during refresh.
- [ ] Change one switch, discard, then make and save a different change. Reopen and verify only the saved change persisted.
      After a conflicting edit or lost reply, choose Discard and check the reloaded values before retrying.
- [ ] Inspect an assigned NPC and one using the default. Browse with Up, Down, Home and End.
      Tab to details and Shift+Tab back. Refresh after reordering and check the selected ID and assignment. Verify a missing target leaves the list empty.
- [ ] Close, reopen or change loads during each request. Check that late replies cannot populate
      the new page. Check older servers and VR cannot enable unsupported operations.

## Flat Background Life

- [ ] Package the flat DLL with matching `life.js` and `menu.js`. Refresh a reordered roster and verify that an old
      selection cannot open the replacement actor's History. An older view without the roster identifier should
      report a failed History read. Verify current selections still work after closing and reopening the menu.
- [ ] Open the roster at 100%, 150% and 200% menu scale. Check scrolling, focus and Escape on a short display.
- [ ] Check both combat states and an unknown flag. Refresh and confirm previous labels disappear immediately.
      Verify enrollment still appears on servers that support only the enrollment header.
- [ ] With dashboard access, open Roster and History in turn. Verify the menu closes and the matching page opens once.
      Check that losing focus or access prevents the handoff and that History sends no NPC selection.
- [ ] Choose same-name actors by form ID, switch tabs, load more history and verify a letter containing only `0` remains visible.
      Change loads during a read and check that the stale page never appears.

## Dialogue gesture cues and mouth accents

Check all sixteen gesture pairs (including greeting, speaker-relative left, right and back, and toast) with 128 and 256 entries, Exchange enabled, and denied grants. Check valid pairs and mismatches, including an interrupted visible text fallback. Verify exact actor, one idle attempt, natural exit, cooldown, native speech priority and mouth release on cancellation, unload and load. Confirm disabled settings, hidden text, zero intensity and VR stay unaffected. Inspect actual audio and text receipts separately.

- [ ] Flat, save loaded: on Animations, review and import both presets. Each imported idle plays once on a standing human NPC.
- [ ] Upload a row with a missing plugin, a missing record, a non-IDLE record and a furniture or looping idle. Each is named and
      nothing is saved. Repeat at the main menu and with the game closed.
- [ ] Switch a stock cue off with an imported one on, then both off. The imported idle plays, then none.
- [ ] VR stays unaffected and Batch Upload reports that the running game cannot check animations.

## Speech polish

See [SPEECH-POLISH.md](SPEECH-POLISH.md).

- [ ] Automated: config and audio suites, build gates, both DLLs built; `SYNTHWait.pex` compiled with
  `CurrentLookAt`, `LookAtByFormIds` and `ClearLookAtByFormId` and the package audited.
- [ ] Flat, hold shortcuts across menus, Alt-Tab, blocked dialogue, rebind and load. Require a fresh
  press. Check clipboard fallback, manual activation and PipVision for delayed actions.
- [ ] Flat, interrupt recording with a skipped update, a one-second stall, cancellation, halt or
  focus loss. Confirm no submission. Hold and release Talk during Open Mic and check for one
  recording at the silence boundary. Change private narrator mid-take and confirm refusal.
- [ ] Flat in game, picker: choose a second microphone; Push-To-Talk and Open Mic record from it;
  unplug it and confirm nothing records from another device; Windows Default works again.
- [ ] Flat in game, barge-in: `BargeInConfirmMs=400`, `BargeInDuckPercent=35`; a cough during an NPC line
  dips and restores its voice; sustained speech interrupts it and the words are transcribed.
- [ ] Flat in game, calibration: quiet room then normal speech saves a Sensitivity; a silent run saves
  nothing and says why.
- [ ] Flat in game, head tracking: the NPC keeps looking at the player across a multi-line reply and
  looks away after the release time; NPC-to-NPC lines turn both; a load mid-exchange leaves no stuck look.
- [ ] Flat in game, vanilla voice hold: with a restore time, the speaker and listener do not bark between
  lines and talk normally after it; a save/load during the hold leaves nobody silent.
- [ ] VR in headset, separately: picker by INI ID, barge-in duck and calibration.

## Auto Chat

See [AUTO-CHAT.md](AUTO-CHAT.md#automated-checks).

- [ ] Automated: the listed native suites, build gates and the paired `autochat` loopback scenario
  on the exact client and server commits; both DLLs built and both packages audited.
- [ ] With queued Auto Chat, delay player audio and check that failed and text-only NPC captions
  wait for player playback or text fallback. Repeat with an older client and check synchronous synthesis.
- [ ] Flat in game: select Auto Chat, typed and push-to-talk turns show the generated player line
  then the NPC reply; `/talk` and external requests are refused; the target leaving cancels only
  that turn.
- [ ] VR in headset, separately: the same checks with HMD gaze and controller input.
- [ ] Physical microphone input and heard player voice, flat and VR independently.

## Name addressing

On by default on the client (`[Dialogue] NameAddressing=true`); off by default on the server
(`SPEECH_NAME_TARGETING`, voice only).

- [ ] Flat in game, typed: with nobody under the crosshair and Nick Valentine farther than Piper, "Nick, what do you
  think?" goes to Nick and shows "Speaking to Nick Valentine". Aimed at Piper, or with Piper picked in the chat, it
  stays with Piper. Everyone, Narrator and `/talk` are unchanged. Two nearby NPCs sharing the name keep the target.
- [ ] Flat in game, push-to-talk: the same lines spoken go to Nick through `speech_retarget` and a text re-send;
  the server log shows one speech-to-text call. Nick walking away before the re-send keeps Piper.
- [ ] VR: never lists `speech.name_targeting.v1`; voice targeting is unchanged.

## Everyone audience

See [CONTROL-MENU-PARITY.md](CONTROL-MENU-PARITY.md#everyone-audience). Off-game evidence only so far, on exact
commits of the pair combined with vanilla dialogue witnesses and the flat settings layout (client `ed4b155`, server
`d288852`), with source hashes unchanged after each run; nothing has run in game, with a microphone or in a headset.

- [x] Off-game pairing: on PostgreSQL 17, the compiled client driver and codec carried synthetic actors over real
  loopback HTTP (3 tests, 1239 assertions; the count varies with an unforced concurrency case). Results: one reply, a
  held duplicate refused as pending, delivered and undelivered native replies kept distinct, and bounded continuations.
  The server's full suite (1313 tests, 26641 assertions), quest probes and a private-history control also passed. No
  `PluginSession`, game, microphone or HMD was involved.
- [x] Native Windows: the 19 engine-free suites pass in the flat and VR lanes, both x64 DLLs were built fresh, and both
  packaged ZIPs passed the audit; 65 build guards and 22 packaging tests pass. The server release-tree audit (536 PHP,
  368 JSON files) and content SQL parity check pass.
- [x] Portable Linux: 18 suites, 57 direct build-gate tests and the protocol mirror (45 schemas, 418 fixture cases,
  406 files byte-identical with the server) pass. This used local Debian 12 tools as a workflow equivalent, not the
  hosted Ubuntu image.
- [ ] Hosted Actions: unavailable and not passed for this pair.
- [ ] Flat: select Everyone on the Audience row in Standard and Shout; push-to-talk and typed Send reach the nearest
  eligible NPC while the crosshair points elsewhere, and moving the crosshair mid-recording does not change it.
- [ ] Flat: zero eligible NPCs, Whisper/Close, an older server and an anchor walking out of range each show a refusal and
  send nothing; Whisper and back to Standard leaves Normal; load and new game start Normal.
- [ ] Flat and VR: Normal crosshair/gaze, nearby fallback, external requests, diary and ambient behavior are unchanged.
- [ ] VR in headset: select Everyone in the dashboard, press SYNTH Control, confirm the audience notification, then repeat
  the voice checks with room-scale movement (fresh HMD pose, body-range anchor).
- [ ] With the paired server: one reply only, captured hearers and their history; no witness replies.
- [x] Combined with vanilla dialogue witnesses: the off-game results above and the witness loopback check below were
  rerun on the combined pair. The in-game checks stay open.

## Vanilla dialogue witnesses

- [ ] Flat in game: the load-time ABI checks pass. An eligible NPC line is admitted exactly once,
  with only same-cell witnesses within 1000 units. Baseline, repeated, player and ineligible
  lines are not admitted. Load and main menu discard pending captures.
- [ ] Flat in game, manual: a voiced line whose audio starts after its subtitle is still captured,
  and fast multi-speaker scenes show how many lines the delivery cadence and 4-capture queue drop.
- [x] Disposable loopback prompt check (fake provider, synthetic state): the line reaches the
  granted witness's ordinary and `/talk` prompts once each, and never a non-witness, a same-name
  actor or a save loaded from before the observation. Rerun on the combined Everyone pair (3 tests,
  772 assertions). `first_observed` is dialogue-only, not physical-perception proof.
- [ ] Model answers: witnesses' ordinary and `/talk` answers reflect the line and non-witnesses'
  answers do not.
- [ ] VR: builds, but capture is unavailable; implement and verify separately.

- [ ] Before enabling a prepared pack, check the exact full load order and response.
  Confirm the offline check refuses both a loose voice and an archived override separately.
- [ ] Flat with a trusted single-response pack and AuthoredDubs enabled, hear one matching
  menu response once. Verify normal NPC volume, repeat after observed absence and no extra
  captions, mouth changes, witness deliveries or receipts. Verify immediate cutoff on skip,
  source change, menu exit, native takeover, pause, Stop, load and title return.
- [ ] Confirm no start on disabled consent, mismatched speaker, voice, text or load order,
  hidden source, mute hold, delayed or active native handle, busy mouth or unavailable device.
  Check loose and archived overrides independently. Leave undeclared lines and VR alone.

See [VANILLA-DIALOGUE-WITNESSES.md](VANILLA-DIALOGUE-WITNESSES.md). No gameplay or deployment proof.

## Player reading events

- [x] Off game: bounded text cleaning, repeat suppression, bounded delivery queue, codec against the mirrored
  golden fixtures, closed-schema rejection of unnegotiated, VR, oversized and malformed readings.
- [ ] Flat in game: activating a book or magazine in the world (with an NPC addressed) reports its title and text once; a paper note reports nothing; reading it again
  within ten minutes does not; load and main menu discard pending captures.
- [ ] Flat in game: a terminal text entry and a terminal-launched holotape report once each; an unknown
  selection reports nothing. Confirm the terminal menu's last-selection record names the chosen entry.
- [ ] Flat in game: a book or magazine opened from the Pip-Boy inventory reports once through the audited
  BookMenu open hook; a paper note from the Pip-Boy still reports nothing here. Holotapes played from the
  Pip-Boy are not captured (known gap).
- [ ] Model answers: a companion present but not addressed knows the title of what was read (`<recent_reads>`),
  not its text.
- [ ] Model answers: a nearby NPC can refer to what was read; a distant NPC cannot.
- [ ] VR: builds, but capture is unavailable.

See [READING-EVENTS.md](READING-EVENTS.md). No gameplay or deployment proof.

## NPC actions

- [ ] Automated: both DLLs built; `SYNTHWait.pex` rebuilt with the NPC action functions.
- [ ] Flat in game: Come Closer walks a calm NPC to the player; Surrender ends a raider's fight and it does not attack again;
  Return Home sets an NPC walking to its home; Sleep puts an NPC in a nearby bed; Make Follower recruits a companion and
  refuses a settler; Pick Up Item takes the named world item. Each sends one receipt with the observed detail.
- [ ] Model answers: Read Aloud reads the first passage of a text the NPC saw the player read; "keep reading" continues.
- [ ] VR: builds with the VR `SYNTHWait.pex` rebuilt; the seven VR actions are listed together and Sleep and Take Held
  Item are not. In headset, repeat the flat checks for those seven, plus a missing mapping and an old script.

See [NPC-ACTIONS.md](NPC-ACTIONS.md). No gameplay or deployment proof.

## NPC tasks, places and routines

- [ ] Flat in game: advance an unloaded trip through simulated time on site. Confirm no teleport or receipt.
  Load halfway through and after a projected stop. Verify actual walking, failure backoff and frame time with a full roster.
- [ ] Keep a verified work package for over 180 unpaused seconds. Check the same alias throughout,
  expiry without fresh samples and the original 90-second player Wait timeout.
- [ ] Flat in game: observe the work Wait alias, package and stationary position. Interrupt with combat,
  a player Wait, an overnight meeting, schedule edit and reload. Verify only the schedule lease drains,
  no broken interval counts and an existing player Wait survives.

- [ ] Flat meetings with both references unloaded. Check near, far, mismatched plugin, disabled marker and a
  loaded destination. Verify no teleport and one accepted arrival only for the correct day, revision and load.
- [ ] Flat work across midnight. Check the log once at the end. Repeat with a missed minute, combat, Wait,
  meeting override, departure and return, changed marker, cancellation during a walk and an older save.
  No interrupted stay should complete. Check the next full window independently.

- [ ] Automated: both DLLs built; the server lints; the migration bootstraps on a disposable database.
- [ ] Model answers: an NPC takes on a promised task, sees it in `<npc_tasks>`, closes it, and an overdue task expires.
- [ ] Flat in game: Remember Place then Go To Place walks the NPC back; a sleep routine puts it in a bed at night at its
  place; a work routine sends it to its place and back again when it wanders; a companion following the player ignores
  its routine.
- [ ] VR: builds; `action.go_to_place` and `npc.schedules` are not listed.

See [NPC-TASKS.md](NPC-TASKS.md). No gameplay or deployment proof.

## Private position fixture

- [ ] Confirm normal flat and VR omit `actors.positions.snapshot` and refuse direct calls. Check legacy flat
  player and NPC reads separately.
- [ ] In the isolated flat fixture, interrupt queued reads with a menu, load or reconnect. Reject stale replies,
  duplicate forms and wrong reference plugins. Check 1,024/1,025-byte requests and 16,384/16,385-byte replies.
  Confirm no new pins or place names appear.

## Background Life positions

- [ ] Compare a loaded vendor with a nonvendor. Check chest counts separately from carried gear and barter prices.
- [ ] Repeat during menu mode and after load. Verify unavailable samples are omitted and ordinary reads stay unchanged.

- [ ] Automated: both DLLs built; protocol fixtures and the wire goldens for `actors.positions` match.
- [ ] Flat in game: `actors.positions` answers for a loaded and an unloaded roster NPC within its deadline; a deleted or
  foreign actor is listed in `missing`; another playthrough id is `failed`.
- [ ] Flat in game: `actors.positions` answers for the player (`0x00000014`, `Fallout4.esm`) with its position (P32 map).
- [ ] VR: builds; `actors.positions` is not listed in `session.info`.

See [BACKGROUND-LIFE.md](BACKGROUND-LIFE.md). No gameplay or deployment proof.

## Background Life courier

- [ ] Automated: both DLLs built; protocol fixtures and the wire goldens for `bgl.letter.deliver` match.
- [ ] Flat in game: a delivered letter waits through combat and menus, then the courier's message box names the sender and
  title; Read shows every page of a long letter; `status` answers `delivered`, then `read`.
- [ ] Flat in game: Later offers it again after 10 minutes, three offers at most; a load forgets it (`unknown`).
- [ ] Flat in game, with a Courier Fee: Pay takes exactly the caps the box names, once; Don't send takes none and the letter is
  not sent; no answer within Courier Wait sends it free; loading an earlier save gives the caps back and asks again.
- [ ] VR: builds; `bgl.letter.deliver` and `bgl.letter.collect` are not listed in `session.info`.

See [BACKGROUND-LIFE.md](BACKGROUND-LIFE.md). No gameplay or deployment proof.

## World events

- [x] Off game: closed schema and fixtures, codec against the golden bytes, bounded delivery queue.
- [ ] VR 1.2.72 with each mapping missing and with an older server stays silent. With both grants check player
  entry, exit, NPC entry, named switches, DetailEvents off, workshop, repeated bases, retry, load and menu reset.
  Check one history row per admitted event and no quest, sleep or reading inference.
- [ ] Flat in game: a companion sitting down, the player picking up an item, and giving or taking items in a companion's
  inventory each report once; a second pickup of the same item within 30 seconds does not.
- [ ] Flat in game: the player or a companion entering bleedout reports `downed`; the bleedout slot log line says installed.
- [ ] Flat in game with `CrimeEvents=true`: stealing in sight of a guard reports `crime_witnessed` with that guard; an
  unseen theft reports nothing.
- [ ] Flat in game with `[Actions] CompanionOrders=true` and the rebuilt `SYNTH.esp` and `SYNTHWait.pex`
  ([COMPANION-ORDERS.md](COMPANION-ORDERS.md)): "follow me" makes the NPC follow, also through a load door and after
  combat; "take a seat" walks it to a free chair nearby and it sits; "stop following" releases it and a native companion
  keeps following; a save made mid-order loads with no order held.
- [ ] Model answers: a nearby NPC can refer to these events.
- [ ] VR builds without flat event hooks or world reaction prompts.

See [WORLD-EVENTS.md](WORLD-EVENTS.md). No gameplay or deployment proof.

## PipVision capture presentation

- [ ] Flat v2 with a compatible renderer and an acknowledged isolated portrait capability.
  Confirm the init grant on first load with both 128-entry and 256-entry limits.
  Repeat on a new session with the same save and verify distinct capture IDs.
  Use both the crosshair and wheel. Verify the selected NPC alone gets a 512×768 portrait,
  the HUD and FOV stay unchanged, and no world description or dialogue is generated.
- [ ] Verify the camera path with an older server or absent renderer. On render failure
  allow a delayed camera retry only on the original target. Change outfit, enter a menu,
  reload and disconnect while pending. Check for stale writes and leaked requests.
- [ ] Check automatic portraits, VR and ordinary scene captures still use their original paths.

- [ ] Flat in game with `[PipVision] HideHUD=true`: a capture's picture has no HUD, and the HUD comes back right after,
  also when a menu opens or a save loads in between.
- [ ] Flat in game with `[PipVision] PortraitFOV=40`: a portrait capture (double tap) is zoomed on the NPC, and the view
  goes back to normal right after.
- [ ] VR: builds, and neither setting changes anything.

Both settings are off by default and only act on Fallout 4 1.11.240. No gameplay or deployment proof.

## Automatic NPC portraits

- [ ] Flat 1.11.240 with fresh settings sends no automatic portrait requests. Turn on Automatic NPC
  Portraits without reconnecting. Aim at a nearby placed NPC with no picture in a crowd. Confirm
  a correct HUD-free crop after 15 seconds and at least 15 seconds between portraits.
- [ ] Confirm an existing selection and an older server both prevent automatic image upload.
  Test manual replacement during preparation and with the toggle off. Check background place looks.
- [ ] Change targets, open a menu, start combat, lose focus, disable or reload a save during capture.
  Check HUD and field of view restoration, cancellation and no wrong NPC or dialogue.
- [ ] Focus a secondary window in the same process during preparation. Confirm no upload.
      Start a manual double tap on the last preparation frame. Only the manual shot should run.
- [ ] VR and unsupported flat builds never take an automatic picture. Verify manual capture separately.

## Background place looks

- [ ] Flat in game with `[PipVision] BackgroundPlaces=true` and the server's `VISION_BACKGROUND_PLACES` on: a few seconds
  after arriving in a location without a look, the HUD blinks off for one picture and the place's look appears on the
  PipVision Looks page; nobody speaks about it.
- [ ] The same location is not sent again in that session, and a place that already has a look makes no vision call.
- [ ] No picture is taken in a menu, in combat, while recording or while an NPC talks.
- [ ] VR: builds, and never lists `vision.place_background.v1`.

Off on both sides by default. No gameplay or deployment proof.

## Background NPC looks

- [ ] Flat in game with the server's `VISION_BACKGROUND_NPCS` on: stand still for 10 seconds facing an NPC without a look
  nearby. The HUD blinks off for one picture and the NPC's look appears on the PipVision Looks page; nobody speaks about it.
- [ ] The picture shows that NPC, not a wall or a bystander, in first and third person.
- [ ] The same NPC is not sent again in that session, and two pictures are at least two minutes apart.
- [ ] No picture is taken in a menu, in combat, while recording or while an NPC talks. A PipVision key press wins.
- [ ] VR: builds, and never lists `vision.npc_background.v1`.

Off by default on the server. No gameplay or deployment proof.

## NPC view pictures

- [ ] Flat in game with the server's NPC View Picture on Shared View: talk to a follower, then stand beside them facing the
  same way within a minute. The HUD blinks off once and the picture appears in the PipVision gallery; nobody speaks about it.
- [ ] The follower's next reply can use the view ("How it looks from where you stand" in the prompt), and it is gone after
  Sight Stays Current For.
- [ ] No picture is taken face to face, through a wall, in a menu, in combat or while an NPC talks.
- [ ] VR: builds, and never lists `vision.npc_view.v1`.

Off by default on the server. No gameplay or deployment proof.

## Event comment speakers

- [x] Off game: `candidates` and `world_reaction` schema, fixtures and golden bytes; a line from an NPC that was not
  offered is dropped; VR never advertises `dialogue.event_comments`.
- [ ] Flat in game: with two companions nearby, a level-up or a companion going down gets at most one remark, sometimes
  from the companion that was not first in the offer.
- [ ] Flat in game: giving a companion an item, picking something up and a companion using a workbench each get a remark
  only when that event is ticked in the NPC's profile comment list, and never more than one per 30 seconds.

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

## Private narrator

- [ ] Flat: create/select/edit definitions, hear and cancel replies, reload an older save and inspect its revisions,
  selection and complete private transcript; verify the next NPC turn and diary contain no private lines.
- [ ] VR: repeat independently in headset, including push-to-talk, centered audio and readable transcript controls.
- [ ] Qualify configured live model, speech recognition and voice providers. Off-game synthetic audio is insufficient.
- [ ] Flat and VR: with Welcome on, loading a save that selected a narrator speaks one welcome in the first quiet
  moment; a second load inside the welcome cooldown and a new game (no selection) stay silent.
- [ ] Flat and VR: Bored and Random on: a quiet spell speaks at most one line per interval, never during speech, combat,
  menus or a live narrator reply; every switch off sends no line.
- [ ] VR with the optional observer, verify eight displayed indices, activity changes and explicit
  completion or failure in the last slot. Reorder targets, reload a four-row save and reconnect
  to an older peer. Missing rows and terminal-only samples must never witness a stage.
- [ ] Flat: a quest journal change with no nearby NPC gets one narrator quest comment naming the quest; an NPC reaction
  outranks it. Reading a note with Note comments on gets one comment on that note.
- [ ] Flat, Spawn Caps / Spawn Item / Teleport Actor switched on for the narrator: asking the selected private narrator
  for caps, an item or a trip shows one Allow/Cancel box after its reply; Allow applies it once, Cancel nothing. Fast travel
  refuses an undiscovered marker, combat and any NPC; VR offers nothing.
- [ ] Flat and VR: with a private narrator selected, inline narration uses its voice, and ambient bored exchanges never
  speak as the old Narrator.
- [ ] Flat and VR: edit a narrator the save uses, press Send to game on the Narration page: the game announces the
  update within seconds (or on the next narrator request without the wake channel); `/narrator accept` applies the new
  revision without changing the selection, `/narrator decline` and a ten-minute wait change nothing.
- [ ] Flat and VR: `/narrator retire <name>` removes the narrator from this save only; the next save keeps the smaller
  roster, an older save still has it, and the Narration page's Playthrough rosters show the change.

## Save rollback prompt (flat)

- [ ] Flat, paired server: talk to an NPC, save, talk more, then load the earlier save. Once out of combat and every
  menu for 3 seconds, a "Timeline Warning" box offers Decide Later, Delete History or Keep History with the number of
  later conversation events.
- [ ] Flat: loading during combat or with the Pip-Boy, a SYNTH window or any menu open holds the box until the player is free.
- [ ] Flat: Keep History leaves the later history hidden and the same events are not offered again. Delete History opens
  a second "Delete History?" box; its Delete removes them (the server log shows `[save_rollback] deleted`), and loading
  the newer save afterwards shows no deleted lines. Its Cancel deletes nothing and the history is offered again on a later load.
- [ ] Flat: a new game, a save without SYNTH data, or a load with no later history shows no box.
- [ ] Flat: Decide Later, Escape or closing either box keeps the history (never deletes); it is offered again on a later load.
- [ ] VR: nothing is advertised or asked until the message box address is verified in a headset.

## In-game chat panel (P48)

- [ ] Flat, paired server: open the chatbox on an NPC you talked to. The Message tab shows "<NPC> seems <mood>." once the
  NPC has replied in this load; the History tab lists the conversation, oldest first, with speakers.
- [ ] Flat: Delete then Confirm on a line said since the load removes it (server log `[history_delete]`); the list refreshes.
  Lines from before the load show no Delete.
- [ ] Flat: the Scene note tab saves a note (server log `[scene_note] saved`), the next NPC reply reflects it, Clear removes it,
  and it is gone after an hour.
- [ ] Flat: Continue closes the chatbox and the NPC says one more line; pressing it while a reply plays is refused with a
  notification. The Continue Speaking hotkey does the same for the crosshair NPC.
- [ ] Flat: with a game loaded, the upper-right status card shows the connection, speaker, pending replies and queued
  requests. The disconnected state shows “Not connected” in red. The Status HUD hotkey hides and shows the card.
- [ ] Flat: with enough room, the card sits below visible Recent Context without covering it. Hiding the card leaves
  Recent Context visible. Neither display takes focus or blocks game input.
- [ ] VR: the Continue Speaking hotkey asks the NPC under the controller ray or gaze; the Status HUD hotkey shows the status
  line as one HUD message. No chat window, history, Delete or scene note in VR.

## Readable paper notes (flat)

- [ ] Flat: world and carried note opens each admit exactly one read with the matching BOOK ID
  (needs the follow-up transport or a scratch build to observe); repeat and same-base reopen, close
  before display and load during open admit nothing stale.
- [ ] Flat: picking up or AddItem of a note/skill magazine without opening admits nothing; scripted,
  "can't take" and mod-opened books are verified or recorded as unsupported.
- [ ] Flat: both hooked callers run on the main thread and actual BookMenu rendering is unchanged.
- [ ] Flat, paired server: one opened note is accepted as a private read after the book closes; `/share-note`
  in chat with one addressed NPC reports "Note shared with <name>", and only that NPC can use it.
- [ ] Flat: `/share-note` with no listener, in Shout or narrator mode, or before any read is refused
  with a short notice and never reaches NPC speech or history; reload before the next save hides the read.
- [ ] Flat, paired server: read A, `/share-note`, then read B shares A only; B stays private. A note opened
  while SYNTH is still connecting is recorded before any share.
- [ ] VR: nothing is advertised or sent; `/share-note` only reports that sharing is unavailable.

See [the feature note](READABLE-NOTES.md). Static audit and off-game tests only.

## Optional companion combat comments

- [ ] Flat: verify participant selection, duplicate ends, dismissal, re-aggro by
  another participant, composing, menus, player input, load and delayed LLM/TTS.
- [ ] Flat: verify native searching, vanilla/modded waiting and dismissal semantics,
  plus the settings toggle and existing RPG/Control priorities.
- [ ] VR: implement and separately verify capture/admission before enabling it.

See [the feature note](COMPANION-COMBAT-COMMENTS.md). No gameplay or deployment proof.

## Stage 1 native typed turn

- [x] Build, package and audit both DLLs with the paired server candidate: met locally by the
  voice-state Stage B pair below, with server #10 at `3e637c6` (server #11 is documentation-only).
- [ ] Flat and VR, separately: `/talk <message>` to a registered placed NPC streams
  sentence lines with NPC voice; each completed line records one heard row.
- [ ] Interrupt mid-line, then load a save: interrupted/stale lines stay unheard
  and no late audio plays.
- [ ] Unmarked typed text (Wait, Follow, gifts, Jev) still uses its existing routes;
  `/talk` with no message or to an ineligible NPC shows a useful failure.
- [ ] Voice optional, flat and VR separately: with the speaking profile's TTS connector removed or unreachable,
  `/talk` still shows each line as a subtitle (flat) or HUD message (VR) for its reading window,
  records one `presented` row per fully shown line, and the NPC recalls it after a covering ACK. A
  line replaced by a new request or cancelled mid-window stays unheard. Voice that returns silent
  audio is shown as text and plays nothing. In-game behaviour is unverified.

## Session ownership composition

- [ ] Flat and VR, separately, on the composed-session build: typed and voice turns, Stop,
  combat interrupt, load, rechat, an action, a diary, PipVision and a control-menu mode change
  behave as on the previous build, with no late audio or duplicate receipts.
- [x] Voice-state Stage B candidate, local prerequisite only: x64 flat and VR builds, both
  package and manifest audits, and exact packaged-DLL matches, paired with server #10 at
  `3e637c6` (server #11 is documentation-only). This is not runtime acceptance.
- [ ] Flat, on the voice-state build: with open microphone listening passively, automatic
  activation still fires; detected speech or held push-to-talk suppresses it and no automatic
  reply starts mid-speech; mute, Stop and load cancel capture without leaving it suppressed.
  VR, separately: push-to-talk and open microphone behave as before.

## SYNTH-owned playthrough identity

Check flat and VR separately.

- [ ] A new game saved before the server connects reloads with the same identity (one
  "restored" log line), and with its saved checkpoint after a later ACK.
- [ ] Early autosave: the autosave right after a new game, before any ACK, already stores
  the identity; reloading it logs "restored" with no saved checkpoint.
- [ ] A pre-identity (legacy or unstamped) save logs one separation line and gets a fresh
  identity, a separate history, on every load until a normal save from it stores one;
  earlier server memory is untouched.
- [ ] Wrong lane: a save last written by the other lane logs one separation line and gets
  a fresh UUID with no saved checkpoint.
- [ ] Failed load and return to the main menu leave no identity: capture and SYNTH stay
  closed until the next successful load or new game.
- [ ] Engine event order: NewGame is published after the original NewGame_Internal returns
  (any Revert inside it logs nothing and the new identity still resolves), and PostLoadGame
  reports success as pointer value 1 with dataLen 1.
- [ ] Reloading during the first connection (init or context in flight) shows no "SYNTH
  connected" or context notice from the old world, and SYNTH reconnects in the new one.

## Rechat during playback

- [ ] Interrupt a playing parent and confirm no buffered reply starts. Check interrupted and skipped receipts separately. Open and close a menu between capture and release. Try a missing listener and a reused dynamic reference, then repeat with the player and an omitted listener. Verify fresh scene admission, no duplicate request and matching mouth movement on flat and VR.

## Speech receipt checkpoints

Flat and VR each need a fresh run on the C3 build; a pass in one lane does not count for the
other. The contract is in HANDOFF.md under "Speech receipt checkpoint contract". For every case,
record the heard history row IDs and the context snapshot rows named by each save's anchor
(session, generation, sequence and recorded history row). A reloaded line must be recalled
exactly when the loaded anchor's snapshot covers its heard row.

- [ ] Covered: a completed native `/talk` line, then an exact context ACK whose snapshot cutoff
  covers its heard row, then a save and reload. The NPC's next prompt recalls the line.
- [ ] Uncovered: a save whose anchor's cutoff is below the line's heard row (for example, taken
  after the receipt commits and before any covering ACK), then reloaded. The line is not
  recalled, and its server row still exists.
- [ ] Unknown receipt outcome: the server becomes unreachable after a line plays, then returns.
  SYNTH never resends the receipt. Any committed row stays out of saves until a later exact ACK,
  raised for another reason, has a cutoff that covers it. Nothing guarantees one before a save.
- [ ] Same-world Hard Halt before a checkpoint: a heard line, then Hard Halt before any covering
  ACK, then reconnection, whether or not the server acknowledged the halt. The new session does
  not recall the line, and its row remains. Repeat with a covering ACK before the halt: the line
  is recalled.
- [ ] Flat only (VR has no chatbox): chatbox Stop mid-conversation keeps the connection. A later
  heard line is recalled after a covering ACK, a save and a reload.
- [ ] An older save loaded after all of the above recalls exactly what it did before. Loading
  while a receipt is in flight leaves no late receipt effect in the new world.

## Generic gift inventory exchange

- [x] Install the reviewed coordinated gift-menu DLL/PEX/backend update; installed hashes and server health verified.
- [ ] Flat: "I have a gift for you" opens the exact addressed NPC's normal free
  inventory exchange; the NPC can decline the offer in character.
- [ ] Give a weapon and ammunition, close the menu, and verify both inventories,
  the paired receipt, and personality-based gift-batch evidence.
- [ ] Opening/closing without donating, cancellation/load, a busy NPC and wrong
  menu ownership produce no received-gift credit.
- [ ] Named offers including "I have a gift for you, X" continue to use the direct
  exact observed Player-to-NPC transfer without opening the generic gift screen.

## Flat Interact item evidence

- [ ] With a fixed recipient and stack, advance only capture serial and wall time.
  Reject confirmation for missing, unchanged or regressed game time. Advancing
  the calendar afterward must not revive the consumed choice.
- [ ] Reload the same save with an identical stack and recipient. Reject the old choice.
- [ ] Interrupt inventory inspection with a menu, a freeze or save identity loss.
  Reject the sample. Check a transient interruption between samples separately.
- [ ] Before exposing the chooser, verify pause acquisition and release, a later
  simulation step, cancellation and input restoration on supported flat Fallout.
  Confirm no transfer or dialogue is dispatched on interruption.

## Player-pack gifts

- [x] Install the coordinated client/backend candidate after reviewing the concrete plan; all installed hashes and server health verified.
- [ ] Flat: Jun takes the exact requested unequipped weapon from the player pack;
  paired inventory counts and receipt agree with physical gameplay.
- [ ] Compare different NPC reactions to gifts using their personalities/goals;
  confirm lasting relationship evidence follows the verified handoff.
- [ ] A failed/busy/quest-bound transfer produces no received gift; retrying the
  same receipt produces no second relationship reward.


## Confirmed NPC trade

Contract and boundaries: [CONFIRMED-TRADE.md](CONFIRMED-TRADE.md). Automated checks use a fake runtime and a fake
confirmation mailbox only; nothing below has been seen in the game.

- [ ] Flat with the Menu Framework: ask an NPC with plain stock (for example a vendor's apple) to sell something; the
  box shows the NPC, item, price and your caps, and Cancel has focus.
- [ ] Yes moves exactly one item and the price once; both inventories, the HUD line and the paired receipt agree, and the
  NPC reacts to the completed sale.
- [ ] Cancel, Escape and closing the window move nothing and the NPC takes the refusal without re-offering.
- [ ] Leaving the cell, loading a save, waiting out the box, or spending caps while it is open leaves nothing moved and
  the NPC is told the offer lapsed.
- [ ] The Menu Framework absent: no `action.barter` is advertised and no offer is ever made. VR: never offered.
- [ ] A stack the engine will not transfer (quest, enchanted, leveled-list stock) is refused without moving anything.

## Player-confirmed actions

Contract and boundaries: [PLAYER-CONFIRM.md](PLAYER-CONFIRM.md). Automated checks use a fake runtime and a fake
confirmation mailbox only; nothing below has been seen in the game.

- [ ] Flat with the Menu Framework: ask the narrator for caps; the box shows the server's summary and Cancel has focus.
- [ ] Yes adds exactly the amount once (caps and one ordinary item); the receipt is `applied` and the narrator's next
  turn reflects it.
- [ ] Yes on `kill_target` kills an ordinary NPC; an essential NPC is refused and stays alive.
- [ ] Yes on `teleport_actor` moves the player to a named location's marker.
- [ ] With Bring NPC switched on and a 256-capability server, "Bring Nick here" offers `bring_npc`; Yes moves Nick to
  the player (the NPC editor's Send back returns him), and a fighting or quest-held NPC is refused.
- [ ] Cancel, Escape, new speech, push-to-talk, Stop and a 60 s wait run nothing and send the matching receipt.
- [ ] Leaving the cell or loading a save while the box is open runs nothing.
- [ ] The Menu Framework absent, and VR: the capability is never advertised and no box appears.

## Give Caps confirmation (flat)

- [ ] Flat with the Menu Framework, paired server: agree to pay an NPC. A "Give Caps" box names the NPC, the amount and
  your caps, with Cancel focused. Give Caps moves exactly that amount once; the receipt is `succeeded`.
- [ ] Cancel, Escape and closing the box move nothing; the receipt is `cancelled`/`player_declined`. New speech,
  push-to-talk or Stop with the box open moves nothing; an unanswered box ends `timed_out`.
- [ ] Without the Menu Framework the payment is refused and no caps move.

## Startup and connection warnings (flat)

- [ ] Title screen against a server whose live check reports a protocol range without 2: the startup strip shows
  Incompatible and an "Incompatible Versions" box names which side to update, with Mod and Server versions. OK, the close
  control and Escape dismiss only the box; Check Again against a matching server clears the state.
- [ ] Load a save with the server stopped: once free of menus and combat, a "SYNTH Connection Warning" box shows the
  reason and the Server Address with OK. Start the server: the HUD reports it connected again.

## NPC perception

Contract and limits: [NPC-PERCEPTION.md](NPC-PERCEPTION.md). Automated checks use a fake reader only; nothing below has
been seen in the game.

- [ ] Flat, talking to an NPC facing the player: the server log shows an `actor.perception` call and the prompt's
  `<in_sight>` lists the player as `ahead`, with correct left/right and rough distances for nearby people and objects.
- [ ] Check fresh scans with the NPC facing away from the player camera. A wall hides a person and an object.
      Open the door and check the object returns. Turn only the NPC and verify bearing and visibility change.
- [ ] Verify partial actor text on unavailable physics and check crowded cells for self hits, glass, thin walls and
      oversized bounds. Confirm no camera movement, image upload or extra vision call during a scan.
- [ ] Locked doors and containers show `locked`; a seated or sleeping NPC shows `sitting` or `asleep`; a corpse `dead`.
- [ ] No visible frame hitch when a reply is requested in a busy cell (Diamond City market, a settlement).
- [ ] VR: `session.info` does not list `actor.perception` and the prompt has no `<in_sight>`.

## Equipped pistol transfer

- [x] Jun equips and unequips Heavy 10mm Pistol with successful live-state/count receipts.
- [x] With a weapon equipped, GiveItemTo transfers the exact weapon to the player:
  Jun's Submachine Gun had equipped=true before the successful transfer, with
  complete paired inventories showing donor zero and player one. Heavy 10mm Pistol
  return also passed in its separate unequipped-start case.
- [ ] Cancellation, busy/quest-bound actors and replaced/ambiguous instances
  retain truthful failure and inventory observations in flat gameplay.

## Manual diary shortcut and reader

- [ ] On flat, compare Diaries at 100% and 200% Menu Scale at 720p and 1080p. Check both
      authors when available, scroll a long entry and reach Older and Newer by keyboard.
      After a failed read, confirm Load latest entry is reachable and returns to the same author.
      Retry an unavailable older entry and check that it opens the requested entry.
      Confirm a timeout offers only Load latest entry. Change authors and verify
      the previous retry is gone.

- [x] Flat: user confirms F6 requests the crosshair NPC's diary; Sturges' entry
  completed on the first attempt in about 33 seconds, with valid published
  ownership/hashes and dashboard visibility (4 November 2026).
- [ ] VR: verify a controller-accessible diary request and saved entry in-headset.

## Location ancestry

See [LOCATION-ANCESTRY.md](LOCATION-ANCESTRY.md). Builds and fixtures only so far.

- [ ] Flat: in a named interior inside a settlement or district (for example a Diamond City
  shop), the next context's `world.location_ancestry` lists the interior first and its
  containing location next, with plugin-local IDs and `end` `root`; the server's prompt line
  names both.
- [ ] Flat: a location from a light (ESL-flagged) plugin and one from a full plugin both
  decode, and the same IDs appear after changing the load order.
- [ ] Flat: a modded location whose parent is in a plugin outside the manifest, or a
  runtime-created one, ends `unresolved` (or sends no ancestry); no parent is invented.
- [ ] Flat: an older server without the init acknowledgement still accepts contexts.
- [ ] VR: not offered. Location identity and ancestry need in-headset evidence first.


Status: **OPEN**. The optional flat radio startup and static A/B playback checks
have passed on the isolated test save. The broader baseline (client `f34da88`, server
`bcb0c06`) remains unaccepted. Builds, unit tests, protocol fixtures and package audits are prerequisites. They do
not count as in-game evidence. Record flat and VR results separately. A flat pass never implies a
VR pass.

## October 28 flat long-play feedback

The user completed the 60-minute flat session using DeepSeek V4.1 Flash 1017 and
Cartesia. Completion records the test duration; it does not accept the failures:
conversation movement freezes, distant rechat, camera-dependent hearing, missing
follower attack, late input subtitles, rejected actor batches and stale combat barks.
Earlier accepted quest/relationship/save evidence remains accepted. VR is deferred
for the current user test lane.

Candidate fixes require a focused flat return check before acceptance. Recheck a
walking native follower, a nearby speaker behind the player, separated settlement
NPCs, a death/equipment event batch, an explicit hostile-target attack, early input
subtitles and a short combat ending before the generated bark arrives. Ordinary
NPC automatic approach remains separate from preserving existing native movement.

## Record with every run

- Client commit, package SHA-256 and lane (`SYNTH-FO4.zip` or `SYNTH-FO4VR.zip`).
- The SYNTH server commit, endpoint, and the LLM/TTS/STT connectors used. Never record API keys.
- The game executable version, the F4SE/F4SEVR build, the Address Library build, the mod
  manager profile and the load order.
- VR only: the headset, its runtime and the controller profile.
- `SYNTH.log` excerpts and the matching server request logs for each failure.

## Prerequisites

- [ ] **Optional radio prototype, flat only:** separately authorize installation
      into a disposable profile and complete [RADIO-PROTOTYPE.md](RADIO-PROTOTYPE.md).
      Prove static native station playback, already played slot refresh with changed
      duration, tuning/menu/world-receiver behavior, actual sound cancellation and
      save-generation ownership. Generated DCR insertion remains unimplemented.
      The rebuilt testing candidate preserves the October 7 conversation
      diagnostics, speech admission and voice sample fixes; confirm ordinary
      conversation still works alongside the separate diagnostic station.
      Quest startup, station discovery and static A/B playback passed after
      correcting SCEN placement, alias startup and the frequency collision.
      Next establish A/B/A reuse of the same filename with changed content and
      duration; cache refresh and the wider radio matrix remain open.

- [ ] Fresh SYNTH server install reaches `health.php` on `127.0.0.1:8110`. Quickstart saves
      LLM/TTS/STT settings. See `server/docs/ALPHA-ACCEPTANCE.md`.
- [ ] The plugin loads only on the declared runtime and logs a clear refusal on other builds.
- [ ] **VR package:** the baseline `SYNTHVR.dll` imported `spdlog.dll` and `fmt.dll`. The VR
      build now uses the `x64-windows-static-md` triplet; a local rebuild has no such imports
      and its package passed the release audit (see `HANDOFF.md`). In-headset load is open.
- [ ] **Hosted source CI (OPEN):** policy chosen 2026-10-06: hosted CI builds and tests
      source only and does not package. The revised `windows-native` (flat and VR DLL builds
      with native suites) and `contracts` (portable C++ suites, protocol fixtures, build
      gates) workflows have not run yet. Previous head `5342870`: both DLLs built and passed
      their native suites, and VR packaging passed. Flat packaging and the contracts
      packaging tests failed only because `out/wait-papyrus/SYNTHWait.pex` is not
      provisioned on hosted runners. Server CI passed at `d171ec7`.
- [ ] **Local release packaging (mandatory):** on a host with the compiled
      `out/wait-papyrus/`, `tests/packaging/test_release_audit.py` passes, both packages are
      built from the exact DLLs under test, and both archives pass
      `tools/audit_release_tree.py`, including the root GPLv3 `LICENSE`. Record each package
      SHA-256 with the run.
- [ ] `SYNTH.ini` defaults apply. `SYNTH_custom.ini` overrides persist. No secrets appear in either file.

## Flat (Fallout 4 1.11.240, F4SE 0.7.9)

Current command and conversation return checks:

- [ ] Typed and spoken `wait here` emit a real Wait Here action and the exact NPC
      visibly stays put. A later player question must not release the hold.
- [ ] Spoken/typed Release Wait, Stop, 90 seconds of unpaused gameplay and save/load
      each release only SYNTH's owned hold. A verbal promise is not execution proof.
- [ ] Wait action admission remains pending until exact owned aliases, active SYNTH
      package and stable stopped position are verified; old queued-success cannot establish waiting.
- [ ] A walking follower can enter Wait after delayed script installation. The native
      anchor is captured once from the observed owned package; later displacement,
      Stop or reload cannot produce a false success or a late owned hold.
- [ ] Release success proves empty owned aliases and fresh absence of SYNTH Wait
      packages. Foreign restraint remains untouched and can still prevent normal movement.
- [ ] A long menu pause preserves the remaining 90-second hold, and Stop/load cleanup
      completes without a connected backend. A stale VM stack cannot reuse an alias.
- [ ] After reload, prior verified waiting can be recalled as history while fresh
      current state reports the owned hold released; the physical order is not replayed.
- [ ] Open microphone completes STT and response binding without an immutable-owner
      mismatch; short valid speech remains accepted and provider errors remain visible.
- [ ] With two eligible nearby NPCs, an idle NPC exchange starts and continues in
      order; player speech, typing, menus and Stop retain priority.

Conversation and media:

- [ ] First dialogue: typed chat to an aimed NPC returns a reply with audio and a subtitle.
- [ ] Nearby targeting: chat and voice reach an NPC beside or behind the player, an aimed
      NPC overrides nearby ones, crowd ties resolve sensibly, and range and mode limits hold.
- [ ] STT: push-to-talk and open microphone (mute/unmute) transcribe and reply.
- [ ] TTS: 3D playback, volume and distance falloff. Consecutive and rechat lines play in order.
- [ ] NPC speech ownership: a vanilla line cuts off before the same NPC's SYNTH
      clip, and a new bark during that clip is stopped on the next pump. Repeat
      with Codsworth; another NPC stays audible. Stop, natural completion,
      interruption and save/load leave subsequent normal dialogue available.
      See [NPC-SPEECH-OWNERSHIP.md](NPC-SPEECH-OWNERSHIP.md). Audible exclusion and
      recovery remain open; native stop receipts alone do not establish them.
- [ ] Lipsync: the log shows `SYNTH lipsync: native-applied`, the animation is visible and
      the mouth resets after the line. Repeat on actor unload and on reload of the same save.
- [ ] Subtitles: chunks stay in sync at the native position, vanilla dialogue takes priority,
      and no stale caption remains after menu, halt, reload or main menu.

Control and lifecycle:

- [x] Optional flat radio diagnostic quest: `EnableProbe` starts the quest,
      fills the exact owned transmitter alias, loads owned scene records and
      receives native enable success on the same test save.
- [x] Optional flat radio station: Pip-Boy shows SYNTH Radio Diagnostics;
      manual tuning to 106.9 and audible A/B previews that finish normally are
      confirmed on the tested save. Live rewrite/cache refresh and the wider
      radio matrix remain open.
- [ ] Actions: each enabled capability runs once, with ownership and truthful results.
      Pickup stays disabled.
- [ ] Halt (`StopTalking`) and interrupt stop speech and pending work without a late reply.
- [ ] Cancel Conversation (`CancelConversation`, unbound by default): bound in flat and VR, it stops the line being spoken, drops queued replies, and a later reply to that conversation never plays; the next thing said starts a new conversation and the session stays up. Not yet exercised in game.
- [x] Saved history after Stop: publish an addressed public NPC-pair result,
      Stop, make a later manual save, reload it and verify both directed readers
      retain the same accepted result. The observed flat failure reused an older
      loaded parent during the same-world restart; the prepared correction binds
      replacements to the latest acknowledged context. Then load an earlier save
      and confirm the later publication remains excluded from that branch.
      Passed on October 24 in flat gameplay: both exact affinity-3 revisions
      remained readable after the new save/reload, and the older save's ancestry
      excluded both. The original newer-save records remained unchanged.
- [ ] Menu pause/resume: chat and native menus pause and resume dialogue without unpausing
      other menus.
- [ ] Combat: combat barks follow the INI settings, and `CancelDialogueOnCombat` cancels
      dialogue.
- [ ] Current NPC combat targets: identify the actual response NPC's human or
      creature opponent, including a prepared responder different from the scene
      focus/player. Target changes/unavailable observations remain truthful and
      do not expand audience or history readership. See [COMBAT-TARGETS.md](COMBAT-TARGETS.md).
- [ ] Generation invalidation: load save, new game, return to main menu and quit each drop
      stale replies, audio and actions.
- [ ] F4SE Menu Framework pages (Hotkeys, NPC Activation, Hearing & Awareness, Behavior, Sound, Tools) save to
      `SYNTH_custom.ini`. Without the framework, the INI alone works.

Wait (flat only, `SYNTH.esp` enabled):

- [ ] Wait Here holds Preston while he is working. The log shows `movement restraint verified`.
- [ ] The hold survives a bump or a vanilla comment. An AI reply works while the NPC is held.
- [ ] Release Wait releases only restraint that SYNTH applied. The 90-second unpaused
      expiry releases the NPC.
- [ ] Save and load during a hold. Old saves from earlier SYNTH builds still load.

Stability:

- [ ] Sustained session (60 minutes or more) with repeated conversations, cell changes and
      saves/loads. No freeze, crash, growing queue or log loop.

## VR (Fallout 4 VR 1.2.72, F4SEVR 0.6.21, VR Address Library v1.14.0)

- [ ] The plugin loads and fails closed on other builds. No flat-only path runs.
- [ ] First dialogue, nearby targeting, STT (push-to-talk and open microphone) and TTS,
      tested with the HMD position and controller input.
- [ ] Presentation: replies are readable in the headset, and VR subtitle/notification
      behavior is acceptable.
- [ ] VR NPC return. Observe a registered dead NPC, revive that same reference, and keep it loaded for
  two more periodic samples. Verify one history entry and retired death facts. Repeat with a menu,
  unload, changed handle, reanimation, save load and old server. Each must suppress the return.
- [ ] VR action grants. Register a test action before init. Verify one callback and one result after
  acknowledgement, none after cancellation or an old server response. Confirm early delivery
  cannot enable unsupported combat actions.
- [ ] VR world and controls. Verify nested location parents only after acknowledgement. Check mode,
  model slot and audience after a successful SYNTH Control refresh and a failed refresh.
- [ ] Lipsync, if enabled in VR, is visible and resets after the line.
- [ ] Actions advertised by the VR capability manifest only. Halt, interrupt, menu pause,
      combat cancel and generation invalidation as in the flat lane.
- [ ] Same-world Halt restart retains the latest acknowledged save ancestry;
      an earlier disk save retains its own isolated history after load.
- [ ] `SYNTH_custom.ini` configuration and hotkeys/controller bindings work without Menu
      Framework.
- [ ] Sustained in-headset session with no freeze, crash or growing queue.

Wait/restraint is not implemented for VR.

## Conversation movement and hearing

The long-play session reproduced follower speech restraint and distant NPC rechat.
The candidate preserves native AI movement during speech and checks mutual NPC
proximity for every continuation. This requires new flat gameplay acceptance:

- [x] User observed followers keep moving while talking after the first combined update; this evidence does not accept ordinary-NPC approach.
- [ ] Repeat follower walking conversation after the continuous Follow/errand update without a SYNTH wait restraint.
- [ ] Ordinary eligible NPCs hear typed and voice input from behind the player within the configured radius.
- [ ] NPCs in another interior cell or worldspace do not hear Standard or Shout speech; in a crowd the nearest 16 hear it.
- [ ] Flat, `WallsBlockHearing=true`: in one interior cell, an NPC behind a wall between half and the full hearing distance does not hear Standard speech, the same NPC in the open does, and an NPC inside half the distance hears through the wall.
- [ ] A Handy/Protectron/Assaultron/Eyebot/Sentry Bot can open typed chat and hear voice behind the player without a crosshair pick; an explicit eligible pick still wins.
- [ ] Rechat stops when the next NPC is more than 784 units from the previous speaker.
- [ ] Explicit Wait Here retains ownership; speech, Stop and save/load do not release somebody else's hold.
- [x] Flat: Sturges physically approached the player during conversation; the user confirmed it and the log verifies the active owned package (4 November 2026).
- [ ] An ordinary player-engaged NPC can continue walking with the player during conversation.
- [ ] NPC rechat and combat barks never pull bystanders into player approach.
- [ ] Approach stops/restores native AI on completion, Stop, combat, death, load and timeout; existing Wait ownership remains isolated.
- [ ] Exterior walking crosses loaded cells in the same worldspace; entering a different interior releases the approach.
- [ ] An unreachable NPC times out without teleporting, recruiting, or changing factions.
- [x] Actual owned package activation is observed during Sturges approach; the current package matches the expected SYNTH approach package.

Sturges now physically approaches the player during conversation, with the expected
owned navigation package confirmed in the runtime log. The revised repeating
Follow procedure resolves the tested approach failure. Walking together, cleanup,
cell transitions and unreachable destinations remain separate unchecked cases above.

Saved follower errands additionally require:

- [ ] An explicit named recipient/topic is saved under the correct NPC and playthrough; ambiguous recipients are rejected.
- [ ] A ready follower navigates to the exact loaded NPC; dialogue starts only after fresh owned-package arrival and mutual hearing checks.
- [ ] A deferred return waits for departure and the exact saved location identity, then revalidates loaded actors before visiting.
- [ ] Save/load and branching cannot replay a finished errand or let an old execution release a newer visit.
- [ ] Stop, combat, unreachable target, scene change and a player action on the same performer cleanly release only the visit aliases and restore native follow AI.

- [ ] NPC-to-NPC reply and fresh saved relationship publication pass after the exact paired update is installed.

## Ordinary dialogue delivery receipts

The optional protocol v2 grant requires turn ownership. Ordinary NPC lines with pending
or ready speech can be enrolled. Check the stored exact line and confirm that only
an accepted heard receipt adds its history. Known text-only responses keep their
existing history. If enrolled audio fails later, the line stays unheard without an
explicit accepted presentation receipt. A caption timer supplies no receipt for an ordinary line;
only a native `/talk` line reports `text_presented` for a fully shown text-only caption.

Exercise cancellation both before and after receipt commit. An accepted heard row
survives cancellation. When cancellation revokes a pending line first, a late receipt
cannot promote it. Owned rechat waits for the exact enrolled parent to be accepted
as heard before reserving the child. For Whisper and Close, verify hearers against
the frozen origin capture.

## NPC editor In game actions (flat)

- [ ] Build the wait bundle (`SYNTHWait.pex` with `TravelByFormIds`). Loaded flat game, NPC editor Info, In game: Visit moves
  the player to an NPC in another cell; Bring here moves the NPC to the player; Send back returns it to where it stood;
  a second Bring here before Send back keeps the first place.
- [ ] Bring here and Send back answer blocked for a companion, an NPC in a scene, a quest-alias NPC, a waiting NPC and during
  combat or with a menu open; Visit still works for them. Seventeen Bring here NPCs answer full.
- [ ] Save after Bring here, load: Send back answers no_return and nothing moves. A move during a loading screen that does not
  answer in time shows the unknown-outcome message and is not repeated.
- [ ] Say a line: a loaded nearby NPC speaks the exact line with its voice and subtitles; the line appears once in the NPC's
  history; a far NPC answers not_sent; a second line within three seconds answers rate_limited.
- [ ] VR: session.info never lists npc.travel or npc.say, and the In game buttons answer unavailable.

## Automation orders and state (flat)

- [ ] An automation that sends an NPC to a discovered place: the NPC walks there and the step finishes on arrival, not before.
- [ ] Give 5 caps to the player from an automation: exactly 5 arrive once, also when the answer is slow.
- [ ] An NPC that waits for an automation waits longer than 90 seconds and is released when the automation ends or is stopped.
- [ ] An order to an NPC in a fight, hostile or far away is refused; the automation says why in its recent runs.
- [ ] Load an older save while an automation runs: no order of the old load is carried out.
- [ ] A script with "Let the narrator speak": the selected narrator says the line once, after current speech, and the script goes on
  when the line ends. Without a selected narrator the step fails with a reason.
- [ ] VR: session.info never lists npc.order, automation.state or narrator.cue.

## In-game Hypnosis (flat)

- [ ] With NPC Hypnosis off, `/hypnosis Be cheerful` answers that Hypnosis is off and makes no model call; the init carries no
  `npc_hypnosis` grant.
- [ ] With it on and a Dynamic Profile connector set, look at a registered NPC: `/hypnosis <instruction>` opens the Allow/Cancel
  box; Cancel changes nothing; Allow rewrites personality, speech style and goals (NPC editor history shows one change) and the
  NPC's next lines follow it. `/hypnosis undo` puts the old profile back; a second undo answers that nothing is left to undo.
- [ ] Looking at nothing answers "look at the NPC first"; a locked profile answers locked; the text never appears in history.
- [ ] VR: session capabilities never list `npc.hypnosis.v1`.

## Worn gear

- [ ] On flat and VR, remove two and ten worn armor pieces by text and audio. Verify both remain in inventory.
- [ ] Change the second piece, enter combat, cancel or load during removal. Check partial results and stale work.
- [ ] Check single weapons on older peers. In VR with a missing equipment mapping, verify neither single nor batch gear is offered.

## Player exchange

- [ ] On flat, confirm the exact placed target once and check focus restoration, the native inventory owner and close without changes.
- [ ] Cancel during authorization, save, reload, disconnect, move away, start combat or replace the target. No late opening or gift event.
- [ ] Verify older peers and VR hide Exchange. Check spoken gifts separately.

## Social toast

- [ ] Check reciprocal toasts with and without Nuka-World on flat. Verify standing, cooldown, interruption, save change, refusal, unchanged inventory and no VR gesture.
