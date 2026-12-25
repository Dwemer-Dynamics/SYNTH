SYNTH 1.0.0 -- Fallout 4 VR Package

Install this package as a mod in Mod Organizer 2 or Vortex into Fallout 4 VR Data. Do not
merge a VR package into a Fallout 4 Flat install or mix SYNTHVR.dll with SYNTH.dll.

What this package contains:
- Data/F4SE/Plugins/SYNTHVR.dll (Fallout 4 VR plugin)
- Data/SYNTH.esp (original SYNTH companion-order and wait plugin; enable it for companion
  orders)
- Data/Scripts/SYNTHWait.pex (VR companion order, Wait, inventory and NPC action
  controller, with source and build provenance) and, when built,
  Data/Scripts/SYNTHNative.pex (native API bridge with source and build provenance)
- Data/MCM/Config/SYNTH/config.json and settings.ini (optional MCM VR pages)
- LICENSE (GNU GPL v3.0), THIRD_PARTY_NOTICES.md, LICENSES/* dependency notices,
  dependency-manifest.json and manifest.json

No Bethesda game assets, Creation Club content, F4SEVR binaries, or other mods' compiled
scripts are included. Shared PEX structure does not establish VR VM or headset
compatibility; those checks remain separate.

Required external installs (not included):
- Fallout 4 VR 1.2.72
- F4SEVR 0.6.21
- Fallout VR Address Library v1.14.0 (with v1.13.1, companion orders, the wrist menus,
  inventory exchange and world events stay off because that release lacks required
  addresses)
- A running SYNTH 1.0.0 server (see server/install.txt in the SYNTH repository)

Configuration and first-start SYNTH.ini

Starting in SYNTH 1.0.0, SYNTHVR.dll generates Data/F4SE/Plugins/SYNTH.ini automatically
on first start if it does not exist, using safe loopback-only defaults
(BaseUrl=http://127.0.0.1:8087/synth/, AllowRemote=false). An existing SYNTH.ini is never
overwritten on upgrade.

Configuration precedence is: SYNTH.ini, then MCM VR (Data/MCM/Settings/SYNTH.ini), then
Data/F4SE/Plugins/SYNTH_custom.ini. To connect to a SYNTH server on another machine, add
to SYNTH_custom.ini (non-loopback BaseUrl requires HTTPS):

  [Server]
  AllowRemote=true
  BaseUrl=https://<server-host>/synth/

Do not put API keys, tokens, or passwords in SYNTH.ini or SYNTH_custom.ini. Configure all
provider keys in the SYNTH server UI and keep SYNTH_custom.ini outside source control and
release archives.

Companion orders and trade approval

Enable SYNTH.esp for companion orders. CompanionOrders in [Actions] defaults to false;
enable it on Flat or VR for Follow, Seat, Pace, Wait Here, Release Wait, and Enter/Exit
Power Armor. For a supported inventory request, hold the
dashboard control to review the details, release it and hold again to approve. Tap to
decline. No approval means no exchange. The narrator's spawn, fast travel, kill and
director requests and an NPC's offer to sell you an item ask the same way; a sale's item
and caps then move without a second approval. Wait shares four slots with other orders and
expires after 90 seconds. Keep the VR script with this package.

In-game UI note

F4SE Menu Framework and PrismaUI for Fallout 4 do not support Fallout 4 VR, so this lane
ships no chatbox window, PrismaUI views or SYNTH Control menu. Every setting and hotkey
can be set in SYNTH_custom.ini. With MCM VR installed, the SYNTH entry in the Mod Config
menu also edits the controller, wrist, haptics, subtitle, gesture and FRIK settings (see
In-game settings below).

Hotkeys

All hotkey entries are DirectInput (DIK) scan codes in the [Hotkeys] section and default
to 0 (unbound). The VR client polls the desktop keyboard for them. For motion controllers,
see Controller buttons below. SYNTH does not check INI keys for duplicates or for
conflicts with the game or other mods.

  TalkToNPC       Sends 1-4096 characters of clipboard text
  ToggleVoice     Push-To-Talk; also needs [Input] PushToTalkEnabled=true
  StopTalking     Halt AI Actions
  SYNTHControl    Opens the server dashboard in the desktop browser and retries the
                  server settings check
  OpenMicMute     Open mic mute for this session only; [OpenMic] Muted is the saved value
  ManualActivate  Activate NPC for the targeted NPC
  PipVision       Tap, double-tap or hold gesture is dispatched; whether a VR capture is
                  accepted and usable is not yet verified
  WriteDiary      Requests a diary entry for the NPC your right controller points at,
                  or, if none, the NPC you are looking at; there is no nearest-NPC
                  fallback. Ignored while a menu or combat blocks dialogue; press again
                  afterwards

After loading a save or changing SYNTH_custom.ini, dialogue and diary requests wait until
the server confirms your saved chat mode and model slot. If the check fails or the server
is busy, a notification appears; press SYNTHControl to retry.

No controller, HMD or in-headset behavior of these keys has been verified.

Controller buttons

The [VRInput] section binds SYNTH actions to motion-controller buttons. Every action
defaults to unbound. Keyboard hotkeys keep working alongside them. Example:

  [VRInput]
  PushToTalk=Grip+RightB
  Cancel=Grip+LeftB
  Halt=None
  ContinueSpeaking=Grip+RightA
  Confirm=Grip+RightTrigger
  Decline=Grip+LeftTrigger

  PushToTalk        Hold to talk; release to send. Also needs [Input] PushToTalkEnabled=true.
                    If the game stops updating for a second, the VR runtime takes input focus or the
                    controller changes, the take is discarded, not sent. Release and press again.
  Cancel            Cancels the live conversation, like CancelConversation
  Halt              Halt AI Actions, like StopTalking
  ContinueSpeaking  Asks the NPC you point at to keep talking, like ContinueSpeaking
  Confirm           Inventory review: the first press shows the details, the second approves
  Decline           Inventory review: declines the request

A button is None, or LeftX or RightX where X is A, B, Grip, Trigger or Stick. Add Grip+ in
front (Grip+RightA) to require that hand's grip to be held too, so SYNTH does not fight the
game's own use of the button. A plain binding on a hand is ignored while that hand's grip is
held if any Grip+ binding uses the same hand. If two actions name the same button, only the
first one in the list above uses it. Do not reuse your VRDashboardButton button. SYNTH does
not consume the press, so the game still sees it.

Buttons are OpenVR legacy buttons and their names depend on the controller:

  Button   Index      Touch            Vive / WMR
  A        A          A or X           not available
  B        B          B or Y           Menu
  Grip     Grip       Grip             Grip
  Trigger  Trigger    Trigger          Trigger
  Stick    Stick or   Thumbstick click Trackpad or
           trackpad click              touchpad click

SYNTHVR.log names the controllers it found and each binding's button, and warns when a
controller does not report a bound button.

  VoiceTarget                 Automatic (default), Headset, Right or Left. Picks which pointer
                              chooses the NPC for voice and text lines. Automatic uses the right
                              controller ray, then your gaze. Headset uses gaze, then the right
                              and left rays. Right or Left uses that hand, then gaze, then the
                              other hand. With no pointed NPC the nearest listener still answers.
  ShowTarget                  true (default) shows "SYNTH: <name>" when a take starts
  PauseOpenMicWhenHeadsetOff  true (default). With [Input] OpenMicrophone=true, taking the
                              headset off discards open mic speech and pauses listening until the
                              headset's proximity sensor reads it worn again. Headsets without
                              that sensor are not paused.

Controller feedback, wrist panel and subtitles

These use the game's own VR runtime. None of it has been checked in a headset.

[VRHaptics]
  Enabled      true. Short controller pulses when Push-To-Talk starts, a line is sent,
               sending fails, you cancel or halt, open mic is muted or unmuted, an
               exchange asks for approval, and an exchange completes
  Strength     50. Pulse strength from 0 to 100; 0 turns pulses off
  Hand         Dominant, Left, Right or Both. Dominant is the right hand unless
               LeftHanded is true
  LeftHanded   false. Also moves the wrist panel's default hand to the right

[VRWrist]
  Mode         Off (default), Glance or Always. Glance shows the panel while you look
               at your turned wrist. It shows Recording, Transcribing, Waiting,
               Thinking, Speaking, Listening, Muted or Paused, the NPC you talk to,
               a microphone meter and whether the server is online. A reply wait
               ends after 45 seconds. Hidden in menus, the Pip-Boy, loading screens,
               the VR system dashboard and when the game is not the focused window
  Hand         NonDominant (default), Left or Right

[VRSubtitles]
  Directional    false. Marks HUD subtitles with < (left), > (right) or [Behind]
                 from where you look
  Names          true. With Directional, keeps the speaker's name
  Arrows         true. With Directional, shows the marker
  MaxCharacters  0. Cuts longer subtitle lines and adds "..."; 0 keeps the whole line

Gestures (experimental)

Both [VRGestures] keys default to false. They read headset and controller poses from the
game's own OpenVR runtime and send one silent line to the NPC you are looking at.

  HeadNodShake  Nod or shake your head within 20 seconds of an NPC's line to you to
                reply without speaking. 5 second cooldown.
  Wave          Raise a controller in front of you and wave it twice to greet the NPC
                you are looking at. 30 second cooldown.

No gesture is read while a menu, combat, a drawn weapon, Hold to Talk, NPC speech or a
FRIK wrist Pip-Boy is active.

FRIK (optional)

[VRFrik] Enabled defaults to true. When FRIK is installed, SYNTH reads its Pip-Boy and
hand state at runtime: a hand FRIK shows holding something cannot wave. SYNTH never
changes the FRIK body or its settings. Without FRIK, or with Enabled=false, only the
headset and controller poses are used. The SYNTHVR log records the FRIK version found.

World awareness

With a server that grants it, NPCs hear about your level-ups, the end of a fight and
companions joining or leaving, and may remark on them or on furniture and activators you
use. Saves are reported to the server. With SYNTHVRObservations.esp enabled, finishing or
interrupting sleep or a wait can queue an automatic diary. Post-combat companion remarks
stay off until [RpgEvents] CompanionCombatComments=true, as on flat. Paper notes and
overheard dialogue remain flat only. Detailed world events, terminal text, quest reactions,
location catalog/discovery, perception scans, drunk stumbles and hypnosis are available on
VR via the opt-in [VRContext] toggles below. None of this has been verified in a headset.

[VRContext] (all 9 toggles are off by default; the game addresses they need are checked at
load, but none has been tried in a headset)
  ReadingText      false. When you open a book, magazine or terminal in the world or play a
                   holotape, NPCs learn its title and text, as on flat. Needs VR Address
                   Library v1.14.0 or newer and a server that grants it. Paper notes stay
                   private. Books read from the Pip-Boy are not reported.
  SaveRollback     false. After you load a save that is older than your latest conversations,
                   SYNTH asks Keep, Delete or Later in the game's message box, as on flat.
  CombatAwareness  false. NPCs know which enemies they can see and who is attacking them, and
                   a follower can attack a hostile you name, as on flat. Reads the game's own
                   detection check, which has not run in a headset.
  DetailEvents     false. Reports lockpicking, terminal hacking, crafting, settlement
                   building, perks, survival illnesses, addictions and notable pickups,
                   as on flat.
  PerceptionScan   false. Enables the NPC perception scan (actor.perception RPC) from
                   verified VR addresses.
  LocationCatalog  false. Exports the BGSLocation catalog and reports location_discovered
                   and location_cleared transitions.
  DrunkStumble     false. Enables standing drunk stumble idles (npc.drunk_stumble.v1) when
                   also enabled on the server.
  QuestReactions   false. Enables VR quest_updated reactions backed by vr_journal.v2 stage
                   transitions.
  Hypnosis         false. Enables VR NPC hypnosis (npc.hypnosis.v1) confirmed through the
                   VR approval prompt.

In-game settings (optional, needs MCM VR)

The package includes Data/MCM/Config/SYNTH/config.json and settings.ini. MCM VR lists SYNTH
with three pages:

  VR Controls   the [VRInput] buttons (Grip+ chords included), Dashboard Button, Push-To-Talk,
                open mic, Pause Open Mic When Headset Is Off, Voice Target and Show Target
  VR Interface  [VRWrist], [VRHaptics], [VRSubtitles], [VRGestures] and [VRFrik]
  VR Status     where to see live status (MCM cannot show live values; see below)

MCM saves your changes in Data/MCM/Settings/SYNTH.ini. SYNTHVR reads it within a second and
reloads like a SYNTH_custom.ini edit. Order: SYNTH.ini, then the MCM file, then
SYNTH_custom.ini, so a key you set in SYNTH_custom.ini wins over the MCM page. Remove it from
SYNTH_custom.ini to control it from MCM. Without MCM VR nothing changes.

VR status

Hold the dashboard control (VRDashboardButton or SYNTHControl) to start the picker, tap until
"HUD: VR status" shows, then hold. The dashboard button starts at Chat status, one tap away.
HUD lines show the game and F4SEVR versions, whether the VR Address Library file
and OpenVR were found, the controllers SYNTH read, FRIK and its version, the wrist panel mode,
haptics (one test pulse is sent when they are on), whether the server is online and the
saved chat settings are confirmed, the last configuration or server settings error, and a
subtitle preview in your [VRSubtitles] style. The preview has no speaker in the world, so
it never shows a direction marker.

None of this has been verified in a headset.

Licence

SYNTH is licensed under the GNU General Public License, version 3. See LICENSE and
THIRD_PARTY_NOTICES.md in this package.
