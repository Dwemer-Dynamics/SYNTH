SYNTH Fallout 4 VR package

Install this package with a mod manager into Fallout 4 VR Data. It contains the
SYNTHVR.dll client, a safe loopback-only sample configuration, the GNU GPL v3.0 project
LICENSE, dependency license notices,
SYNTH.esp, the VR order, Wait, inventory and NPC action controller SYNTHWait.pex with source and build provenance,
and a deterministic file manifest. Enable SYNTH.esp for companion orders.
CompanionOrders in [Actions] defaults to false. Enable it for Wait Here and Release Wait.
For a supported inventory request, hold the dashboard control to review the details,
release it and hold again to approve. Tap to decline. No approval means no exchange.
The narrator's spawn, fast travel, kill and director requests and an NPC's offer to sell
you an item ask the same way; a sale's item and caps then move without a second approval.
Wait shares four slots with other orders and expires after 90 seconds. Keep the VR
script with this package. When built, it also includes the original
SYNTHNative.pex native API bridge, its source, minimal flags and build provenance.
No game scripts or other mods' compiled scripts are included. Shared PEX structure
does not establish VR VM or headset compatibility; those checks remain separate.

Required external installs are not included: Fallout 4 VR 1.2.72, F4SEVR 0.6.21, and VR
Address Library v1.13.1. Runtime compatibility has not been proven until the corresponding
Windows and in-headset acceptance matrix succeeds.

F4SE Menu Framework does not support Fallout 4 VR, so this lane ships no in-game settings
menu, chatbox window or SYNTH Control menu, and no MCM config. Every setting
and hotkey is set only in SYNTH_custom.ini.

Hotkeys

All eight keys are DirectInput (DIK) scan codes in the [Hotkeys] section and ship as 0,
which means unbound. The VR client polls the desktop keyboard for them. There is no
controller or headset rebinding surface, and SYNTH does not check INI keys for duplicates
or for conflicts with the game or other mods.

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
stay off until [RpgEvents] CompanionCombatComments=true, as on flat. Book and note text,
tracked quests, quest reactions, overheard dialogue, combat contacts and the detailed world
events (locks, terminals, perks, illness, speech checks) remain flat only.
None of this has been verified in a headset.

Do not put secrets in SYNTH.ini. Use a local SYNTH_custom.ini user override and keep it
outside source control and release archives.
