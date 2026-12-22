# SYNTH Control menu - local implementation

Source: `codex/response-flow-parity`, preserving the response-flow, subtitle and voice changes already present in this worktree. No publishing or version bump.

## VR dashboard shortcuts

Keep Fallout in the foreground and close game menus. Choose either or both inputs.

- **Keyboard** — Bind `SYNTHControl` to a dedicated key. Sharing a Windows virtual key with another SYNTH binding disables that shortcut, including Enter and keypad Enter. Tap to refresh status and open Home in the desktop browser. Hold for Settings.
- **Motion controller** — In the existing `[Input]` section of `SYNTH_custom.ini`, set `VRDashboardButton` to 1 for left A, 2 for right A, 3 for left Grip or 4 for right Grip. Omit it or use 0 to disable polling. These are OpenVR logical buttons. Reserve an unused button in your controller profile first. SYNTH cannot detect game or other mod conflicts and does not consume the press. Tap to show chat status. Hold to start at Chat status.

Release after holding for 600 ms. Tap to cycle and wait for each HUD label (300 ms double-tap window). Hold again to select. **HUD** shows chat status, shows the VR status rows (with a haptic test pulse and a subtitle preview) or refreshes server settings in the headset. **Web** refreshes status and opens the selected desktop page. Double tap to cancel or wait ten seconds. The picker does not pause gameplay. Switching inputs mid-gesture cancels the selection.

With the motion button, tap three times with a pause between taps from Chat status (past VR status and Refresh) to reach **Headset controls**. Hold to open a persistent panel. It requires IVROverlay_018. If unavailable, use the existing HUD and Web rows.

Tap to cycle Audience, Chat mode, Model slot and Refresh. Hold to start editing a confirmed setting. Tap to change the draft, hold to review, then hold again to submit or tap to go back. Double tap closes without sending a draft. A menu, lost focus, tracking interruption or reload closes the panel. A changed server revision discards the draft. Closing cannot recall a submitted request. Check the server response before using the new value. Refresh after a failure. The panel does not write INI files.

Controller input requires the game's loaded OpenVR runtime, IVRSystem_019, the selected hand, a reported supported button and a valid tracked pose. Missing support leaves the keyboard available. With controller polling enabled, reported overlay focus or runtime pause suspends both inputs. Release before retrying after a menu, focus change, tracking loss or reload. Remove the optional key before reverting to an older client with a strict INI parser.

## In-game surface

In the flat lane the `Hotkeys.SYNTHControl` scan-code binding opens SYNTH's own F4SE Menu Framework window. Like every SYNTH hotkey it ships as 0 (unbound) in `Data/F4SE/Plugins/SYNTH.ini`. It no longer launches a browser. An explicit Open Server Dashboard row remains available.

The menu exposes Chat Mode, Model Slot (server-configured Standard/Fast/Powerful/Experimental slots), Audience (see below), Dynamic Profiles, Wait Here, Release Wait, Write NPC Diary, Configure NPC, Open Server Dashboard and Close. The Hotkeys, NPC Activation, Hearing & Awareness, Behavior, Sound and Tools settings pages remain separate. The renderer owns framework registration/rendering; it passes bounded, generation-tagged requests to the game thread. Save/load or retirement invalidates drafts and queued actions.

**Configure NPC** opens that NPC's editor in the server dashboard. It uses the NPC pointed at when the menu opened, else the last NPC addressed individually by text or voice in this playthrough; it never falls back to the nearest NPC. The client sends only the copied game identity (form ID with plugin, or the runtime actor UUID for 0xFF forms). The dashboard resolves that to one registered editor row and otherwise reports that no unique NPC matches. Each settings row has a **Default** button that restores its value from the shipped `SYNTH.ini` into `SYNTH_custom.ini`; choosing Windows Default for the microphone now saves correctly.

Mode/model selectors wait for a validated server acknowledgement. Profile refresh waits until the menu closes. Wait Here and Release Wait close the menu automatically and execute on the next menu-free game pump, revalidating the originally displayed NPC. They cannot switch to a new target if that actor disappears.

## Wheel profile picker

Current profile keeps names first for keyboard search. Each choice includes its ID, and the hint
repeats the current ID when the name is too long to fit.
The server can display a default when the NPC has no explicit assignment. An unavailable current
choice stays visible. Changing the selection affects only the selected NPC.

## Flat NPC wheel actions and Other sub-wheel

On the flat PrismaUI NPC wheel, **Write Diary** routes through `MenuBridge`/`MenuBridgeCodec` to the
existing deferred `ControlAction::diary_target` → `PluginSession::request_npc_diary()` path, keeping
the wheel's opening serial, token, generation, and game-thread actor revalidation intact.

### NPC activation state and persistent deactivation

- **Active state semantics**:
  - A manually deactivated NPC (`manual_off`) is always `active = false` until the player manually reactivates them.
  - When `[AutoActivate] Enabled=false`, a living NPC that has not received a confirmed activation ACK in the current generation is `active = false`.
  - When `[AutoActivate] Enabled=true`, any living NPC that is not manually deactivated is treated as `active = true`.
- **Wheel presentation**: For a living inactive NPC, **Activate** replaces **Talk** at the top of the main wheel and is selected on open. AI-dependent slots (**Scene**, **Write Diary**, **Other**, **Background Life**, **Profile**) remain visible but disabled (`aria-disabled="true"`) with help text `Activate <Name> first.`, while **Activate**, **Menu**, and **Settings** stay active. Selecting **Activate** closes the wheel and dispatches directional `ManualAction::enable` (`source: "manual"`).
- **Other → Deactivate**: For an active living NPC on a server that granted `agents.deactivate.v1`, **Other** exposes **Deactivate**. Selecting it closes the wheel immediately (no confirmation dialog) and dispatches directional `ManualAction::disable` (`source: "manual_off"`), persisting `manual_off` for registered NPCs in `core_npc.metadata` and session-scoped `'inactive'` in `core_actor_activation`.
- **Hotkey toggle (flat + VR)**: `Hotkeys.ManualActivate` dispatches `ManualAction::toggle` against the directly aimed actor (flat crosshair or VR right-controller ray / HMD gaze), enabling inactive/deactivated NPCs and deactivating active ones when supported.
- **Exclusion and reload sync**: Deactivated actors are excluded from automatic activation, ambient exchanges (`bored`), Rechat continuation/selection, combat barks, companion combat comments, observation reactors, read-aloud continuation, and nearest/bystander/audience selection, while direct crosshair / VR ray / HMD gaze remains reachable for wheel open and `ManualActivate`. On load or reconnect against a server with `agents.deactivate.v1`, automatic activation and ambient exchanges stay suppressed until the first `context_accepted` syncs `deactivated_actors`.

**Other** switches the wheel ring in place without closing, reopening, or losing the captured NPC or
opening serial. `Escape` or **Back** returns to the main wheel. The sub-wheel exposes:

- **Update NPC** — routes to the existing `ControlAction::profile_target` → `refresh_dynamic_profiles("target", actor)` path.
- **Wait Here** — routes to the existing deferred `ControlAction::wait_here` wait-package path.
- **Follow Me** — routes to `FlatOrderAction::follow_player` through `ControlAction::follow_player`, strictly gated on `[Actions] CompanionOrders=true` (which stays `false` by default) and ready order records. When disabled, the slot stays visibly marked unavailable (`aria-disabled="true"`), explains the setting in the wheel caption, and is refused by both the page and `MenuBridgeCodec`.
- **Deactivate** — visible only when `npc.active` is true and `agents.deactivate.v1` is negotiated; closes the wheel and dispatches directional `ManualAction::disable`.
- **Back** — returns in place to the main wheel with **Other** selected.

## Chatbox

New context appears when more captions arrive while the player is reading older lines.
Use it or scroll to the bottom to resume following. Replaced or expired lines can disappear.

On short, narrow screens the stacked Advanced drawer keeps space for a caption.
Its controls scroll independently of the transcript.

**Recent Context** shows up to 12 lines from this load, newest first. It uses NPC captions while SYNTH subtitles are
enabled and vanilla NPC lines admitted by the existing observer. Private narration, typed input, notes and saved
history stay out. A confirmed history deletion clears the preview because captions have no server event IDs.
**Show on HUD** displays up to three lines while chat is closed. **Show vanilla dialogue** includes observed lines
in both views. Both options start off each launch and only affect display. Neither changes capture or AI context.

**Shortcuts** lists chat commands and the configured gameplay keys. NPC registration reports successful activation
for the selected identity at draft opening. A missing acknowledgement, including for a reusable runtime ID, leaves
registration unconfirmed. Opening the panel never activates an NPC.

## Layout and first use

On flat, Menu Scale enlarges diary text, author choices and paging controls together.
The reader offers Retry this entry after a queue refusal or a temporary service
failure on an older or newer entry. Timeouts retain Load latest entry only.
The menu limits enlargement to fit the available screen. On small screens the reader
can stay at its default size. Scroll within the book to reach longer entries.

Open **SYNTH > Hotkeys** and bind **Chat** or **Push-To-Talk**, plus **SYNTH Control**. All nine keys remain unbound by default. Push-To-Talk also needs its toggle enabled on Sound. Without the flat Menu Framework, configure keys in `SYNTH_custom.ini`; VR keeps the limits below.

Chat Mode groups the same nine choices under Conversation, Narration, Direction and Context Injection. These headings do not create independent switches: exactly one mode remains selected, with unchanged wire values and acknowledgement behavior. Model Slot selects a server-configured slot; provider/model setup stays in the server dashboard and availability depends on the NPC profile. Dynamic Profiles rebuilds profile details after Control closes.

NPC Activation holds the activation distances and hostile/creature policy. Hearing & Awareness holds the three existing hearing ranges. Behavior holds response timeout, interruption, combat dialogue, barks and companion combat comments. Sound keeps voice playback and input together, with advanced tuning in its own section. INI keys, defaults, ranges and persistence remain unchanged. Reporting the active microphone device name is deferred.

## Bindings and lanes

All nine `[Hotkeys]` scan codes (`TalkToNPC`, `ToggleVoice`, `StopTalking`, `SYNTHControl`, `OpenMicMute`, `ManualActivate`, `PipVision`, `WriteDiary`, `CancelConversation`) ship as 0, meaning unbound. SYNTH's INI chain is authoritative and the game thread polls it in both lanes.

| Surface | Flat with Menu Framework | Flat without framework | VR |
|---|---|---|---|
| Rebinding | SYNTH Hotkeys page or `SYNTH_custom.ini` | `SYNTH_custom.ini` | `SYNTH_custom.ini` only |
| Conflict check | Framework registry only, on SYNTH's page | None | None |
| `TalkToNPC` | Native chatbox with To: NPC picker | Clipboard text | Clipboard text |
| `SYNTHControl` | This control menu | Unavailable | Tap for dashboard and status retry, hold for desktop destinations |
| `WriteDiary` | Dispatched | Dispatched | Dispatched for the NPC under the right-controller ray, else HMD gaze |
| `PipVision` | Dispatched | Dispatched | Dispatched; VR capture acceptance unverified |

SYNTH registers its hotkeys in the framework registry for conflict awareness only; their callbacks are inert and the registry is never read back into SYNTH's configuration (its binding lookup is read only to validate an explicit key selection). Editing a SYNTH entry on the framework's generic Hotkeys page therefore does not change the key SYNTH uses, and the SYNTH Hotkeys page says so. Duplicate keys typed into the INI and game or other-mod key conflicts are not universally detected. VR has no framework. Its in-game settings surface is the optional MCM VR pages (`Data/MCM/Config/SYNTH`), read as a layer below `SYNTH_custom.ini`; see `packaging/README-vr.txt`. The dashboard alone can also use an opt-in motion button. After a VR session is created or recreated, dialogue and `WriteDiary` stay blocked until the server confirms the saved chat mode and model slot; a failed or busy status reply is reported once and needs a `SYNTHControl` press to retry. VR `WriteDiary` targets the right-controller ray, then HMD gaze, with no nearest-NPC fallback. The `WriteDiary` key held when a session is adopted needs a fresh press, and a `WriteDiary` press made while a menu, combat policy or unconfirmed status blocks dialogue is consumed rather than queued. No controller or headset behavior has been verified.

## Flat Settings Status

A visible note explains that Ready cannot confirm a server connection or successful initialization.
Status shows local session readiness at opening or the last accepted Refresh.
Refresh reads local settings and samples readiness for the same opening and
generation. It sends no connection probe. Initialize remains a separate action.

## Settings and response ownership

When one local binding uses the requested default, **Go to binding** focuses it without changing any keys.
Choose **Unbind** to clear it, then try **Default** again. Cancel leaves both bindings unchanged.
If the owner is ambiguous or only the framework reports a conflict, check Controls or the hotkey manager.
Refresh on the local settings page rescans microphones without changing the saved device.

The coordinator loads local configuration without accessing game objects. Valid settings remain visible without an AI connection. Hotkey-only edits use a game-thread snapshot without retiring the session. Other settings wait for an idle, menu-free reconnect. Input captured by the menu must not submit a microphone recording.

`control.menu` adds a closed v2 control RPC with no dialogue context sequence. Mode/model preferences reuse `conf_opts`. Text/audio requests carry their copied selection. Old or malformed control requests are rejected by the initialized-session/generation checks. Existing dialogue cancellation and response envelopes remain authoritative.

The flat settings view also uses two direct server requests independent of the local draft and
control RPC. Both require the paired menu grant and the latest acknowledged context. Each page
numbers its own requests within an opening. Only the current request can publish a result.

- When the Global Settings draft is editable and idle, Close or Escape lists changed switches
  across filters. Keep editing has initial focus. Discard leaves Settings open. Pending saves
  and recovery still use the existing confirmation and refresh checks.
- Globals shows eight Background Life switches. The native host keeps the edit revision and
  accepts a save only against its preceding snapshot. A confirmed save must echo all eight
  requested values. Choose Discard to reload after an uncertain result. The server may have committed.
- Profiles shows the published target's assignment or default, model availability and profile
  options. Browsing the roster is read-only. Neither page is available in VR.

Common opens with the dashboard order of the eight supported switches. Press the star to the
left of a switch to save that membership immediately. Re-adding a switch puts it last. The
acknowledged switch draft survives a star change and still needs Save. Refresh after a
conflict or an unconfirmed change. With a positions-only server, manage stars on the dashboard.
There is no additional init grant, VR path or proxy fallback.

The read-only overview lists profile slots 1–4 across the full list.
Use Up, Down, Home or End to select a card and Tab to reach its details. A single match shows
the profile ID and name. **Duplicate** gives the number of matches. **Unreported** means
the snapshot provided no match. Profiles above slot 4 remain in the list. These placement
numbers are independent of the model slots shown in the selected profile.

Refresh keeps a uniquely matched profile ID within the same opening. Profile Core,
Recollections and Model slots use the new snapshot. A missing or ambiguous ID falls back
to the target assignment or display default. Failed reads, panel changes and unconfirmed
save recovery clear the selection.

### Model selection

Profiles → Models & quick slots uses a separate management read, including when there is
no placed target. Global choices cover named chat modes, Background Life, speech recognition,
player voice and default PipVision. Profile choices cover named overrides, four chat connectors,
three backups, NPC voice, targeted vision and the profile quick slot. The quick slot is independent
of the four chat connectors. Clear its current owner before using an occupied slot elsewhere.

The menu shows the stored selection and proposed replacement before Save. Discard after an
unconfirmed save starts a new read. Back to profiles returns to ordinary inspection, including
on older servers. The [wire format](../../../protocol/v2/README.md#flat-model-selection) keeps
the session and edit receipt outside the page.

### Assigned memory fixture

In the flat Profiles fixture, only the current, explicitly assigned slotted profile can
offer **Middle Term Memory**. This is the shared value before NPC overrides. Saving changes
it for every NPC using that profile unless an override applies. Browsing another card cannot
change the assignment, model slot, connectors or NPC overrides. A fallback default, an
unslotted assignment or a reply without edit permission stays read-only.

Save waits for a matching reply with the same profile, requested value and fresh edit token.
If confirmation fails, keep the draft locked and choose **Discard** to reread. Closing drops
the draft but cannot cancel a committed change. Reopen and check before trying again.

### Voice & Audio spacing

The flat Settings page uses compact spacing between Voice & Audio rows. The controls keep
their usual sizes and keyboard order. Scroll to reach the lower groups on shorter screens.

### Flat NPC directory

NPCs opens on **Wheel group**, with the target first and up to 15 other eligible placed actors.
The client checks both reference and base identities, including their plugins, at Settings entry.
Only names enter the page. Search and six-card pages run locally. Select a card to see its position
in this list. Matching names can represent different actors.

Refresh checks the original publication. A busy check can be retried. After ownership changes,
open a new wheel.

On a compatible flat host, **Known NPCs** searches linked placements recorded in the current
playthrough. The server checks the load and returns up to six names per page. Select a card
to confirm its plugin and local form ID in a read-only dialog. Escape returns to a fresh
page of results. Focus follows the previous position when available, even if a different
NPC now occupies it. No selection carries over. If the page has changed, refresh and select again.
The menu drops the selection when the read expires or the opening loses its original context.
The optional assigned profile list covers all eligible pages. A missing or oversized
selection requires an explicit return to All. Check IDs when names repeat.
Unlinked or ambiguous actors may be absent. A recorded placement does not establish that an
NPC is nearby. Both lists remain read-only in game. Startup and VR do not open this page.

### Web shortcuts

Choose **Narrators** from the flat menu to open Narration without changing who speaks.
In Settings, **Web** opens Models, Profiles, Narrators, Prompts, Settings or NPCs on the configured
server. Save or discard pending edits first. **Edit on the web** opens the displayed profile,
selected group member or verified Known NPC. If a selection expires, refresh and select it again.
Older hosts omit these shortcuts.

## Everyone audience

The flat root menu has an Audience row: Normal is the existing automatic and targeted behavior; Everyone addresses eligible NPCs within Standard or Shout hearing range, and one NPC replies. In VR, use Headset controls or choose the audience in the server dashboard, then press `SYNTHControl`; each completed refresh reports the acknowledged audience, and the `Server settings confirmed` status that opens VR dialogue is unchanged.

- The client offers Everyone only after the init acknowledgement carries `control_audience` (`dialogue.everyone`). An older server, or Whisper, Close or an untargeted mode, is refused on the status line; nothing falls back to Normal silently.
- Typed and voice input read one acknowledged `ServerControl` state. Push-to-talk keydown, open-microphone speech start and typed Send freeze the intent, reset epoch and anchor; later crosshair moves and menu changes do not alter that turn.
- The anchor is the nearest eligible NPC by body distance, then form identity, using the existing nearby rules (availability, playthrough, conversation area, cooldown, race, hostility, combat, range); crosshair, ray and gaze are ignored. VR needs a fresh HMD pose and the anchor must also hear from the body pose. Zero hearers, an unconfirmed change or an anchor that leaves range is a visible refusal with no request.
- Only Everyone adds top-level `audience_intent`/`audience_reset_epoch` beside the closed `control` object; Normal requests are byte-identical to before. The audience starts Normal with each session (load, new game, retirement). An incompatible-mode reset returns it to Normal; returning to Standard never restores Everyone. A missing, incoherent or timed-out acknowledgement does not fall back to Normal: the unconfirmed Everyone intent is kept and input is visibly refused until a valid acknowledgement (including a reset to Normal) arrives or Normal is chosen explicitly. Normal traffic that never touched the audience is unchanged.
- External requests, diary/profile targets, ambient modes, rechat and native `/talk` routing are unchanged. Speech, history and witness behavior belong to the paired server.

## Limits requiring manual verification

- Wait Here uses the original `SYNTH.esp` aliases and matching HoldPosition package for 90 seconds of unpaused gameplay. Terminal success requires the active owned package and stable stopped-position proof; Release Wait requires empty owned aliases and fresh package absence. Existing foreign restraint is preserved. See `WAIT-ALIAS-CHAT.md`; `WAIT-HERE.md` records historical implementations.
- Native Director sends an instruction through the selected NPC's structured response/action pipeline. It does not yet provide Dialectic's full multi-NPC scene orchestration or legacy global role-command queue.
- Whisper reaches only the selected listener within 200 game units. Close allows nearby NPCs within 200 game units to overhear. Shout expands the normal hearing radius. Provider-specific vocal whisper/shout effects are not added.
- Model Slot 1/2/3/4 maps to the profile's primary/secondary/tertiary/quaternary connector. The control stores the selection server-side; a request may also carry its own copied `model_slot`. With the profile randomizer disabled and no forced connector override, ordinary unmarked dialogue (`api/v2/pipeline.php`) uses the request's copied slot, else the stored selection. A stored selection that is empty for the NPC's profile falls back to the first configured connector in that order.
- On that ordinary unmarked path, a copied slot that is empty for the addressed NPC's profile is rejected with `model_slot_unconfigured`, without a fallback dialogue-provider call. The control accepts a slot when any profile has it, so its acknowledgement does not confirm the addressed NPC's profile has it. In-flight requests keep their copied slot; automatic follow-up inheritance is unaudited.
- Marked native `/talk` currently uses the profile's primary connector and ignores the selected slot.
- Native menu visual behavior, all nine provider-backed modes, NPC waiting and save/load acceptance require manual Fallout 4 testing. No game was launched for this implementation. VR wait-package support is not enabled by the flat deployment.

## Manual acceptance

1. Start Fallout 4 manually, load a save, and press your configured SYNTH Control hotkey. Confirm an in-game menu opens rather than a browser.
2. Rebind SYNTH Control on SYNTH's Hotkeys page while settings are open; confirm the pages remain populated and the AI connection is not restarted. Close, release the key, and reopen.
3. Select a chat mode/model. Wait for confirmation, close the menu, and send a new message.
4. Exercise Target/Nearby/Narrator refresh separately. Select Wait Here with Preston and a non-companion; the menu closes automatically. Verify each stops, then use Release Wait to resume. Also test a hostile/combat NPC and the expiry described in `WAIT-ALIAS-CHAT.md`.
5. Reload a save with a menu open or an action pending. Confirm no stale action executes. Recheck voice identity, player TTS, real subtitles and dialogue interruption.
