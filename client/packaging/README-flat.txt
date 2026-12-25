SYNTH 1.0.0 -- Fallout 4 (Flat) Package

Install this package as a mod in Mod Organizer 2 or Vortex into Fallout 4 Data. Do not
merge a Flat package into a Fallout 4 VR install or mix SYNTH.dll with SYNTHVR.dll.

What this package contains:
- Data/F4SE/Plugins/SYNTH.dll (Fallout 4 Flat plugin)
- Data/SYNTH.esp (original SYNTH wait and companion-order plugin; enable it for Wait Here
  and Release Wait)
- Data/Scripts/SYNTHWait.pex (with source and build provenance) and, when built,
  Data/Scripts/SYNTHNative.pex (native API bridge with source and build provenance)
- Data/PrismaUI_F4/views/SYNTH/ (optional in-game PrismaUI overlay views)
- LICENSE (GNU GPL v3.0), THIRD_PARTY_NOTICES.md, LICENSES/* dependency notices,
  dependency-manifest.json and manifest.json

No Bethesda game assets, Creation Club content, F4SE binaries, or other mods' compiled
scripts are included.

Required external installs (not included):
- Fallout 4 runtime 1.11.240
- F4SE 0.7.9
- Address Library for F4SE Plugins matching Fallout 4 1.11.240
- A running SYNTH 1.0.0 server (see server/install.txt in the SYNTH repository)

Configuration and first-start SYNTH.ini

Starting in SYNTH 1.0.0, SYNTH.dll generates Data/F4SE/Plugins/SYNTH.ini automatically on
first start if it does not exist, using safe loopback-only defaults
(BaseUrl=http://127.0.0.1:8110/synth/, AllowRemote=false). An existing SYNTH.ini is never
overwritten on upgrade.

Keep personal overrides in Data/F4SE/Plugins/SYNTH_custom.ini, which takes precedence over
SYNTH.ini. To connect to a SYNTH server on another machine, add to SYNTH_custom.ini
(non-loopback BaseUrl requires HTTPS):

  [Server]
  AllowRemote=true
  BaseUrl=https://<server-host>/synth/

Do not put API keys, tokens, or passwords in SYNTH.ini or SYNTH_custom.ini. Configure all
provider keys in the SYNTH server UI and keep SYNTH_custom.ini outside source control and
release archives.

Optional in-game UI integrations

- PrismaUI for Fallout 4 (optional): hosts SYNTH's in-game overlay views under
  Data/PrismaUI_F4/views/SYNTH/ (the SYNTH menu and NPC wheel opened by SYNTHControl or
  TalkToNPC, plus the in-game Plugins window, server page, diaries, Background Life, recent
  dialogue and settings views). Without PrismaUI, SYNTHControl falls back to the legacy F4SE
  Menu Framework control menu and server pages open in your desktop web browser.
- F4SE Menu Framework (optional): when installed, SYNTH registers its own native Controls,
  Voice & Audio, Dialogue & HUD, NPCs & World, NPC Activation, and Status pages, plus the
  fallback chatbox and legacy SYNTH Control menu used when PrismaUI is not installed. SYNTH
  ships no MCM config on Flat and never appears under "MCM Mod Configs (Legacy)". Without
  either UI integration, every setting and hotkey remains available through SYNTH_custom.ini
  and the Chat key sends clipboard text instead of opening a window.

Hotkeys

All hotkey entries are DirectInput (DIK) scan codes in the [Hotkeys] section and default
to 0 (unbound). Change them on SYNTH's own Hotkeys page or in SYNTH_custom.ini. SYNTH
reads only its INI chain: editing a SYNTH entry on the framework's generic Hotkeys page
does not change the key SYNTH uses. The framework refuses a key on SYNTH's page only when
another framework hotkey already uses it; duplicate keys typed into the INI, and keys used
by the game or other mods, may not be detected.

  TalkToNPC       Chat: framework window, or clipboard text without the framework
  ToggleVoice     Push-To-Talk; also needs [Input] PushToTalkEnabled=true
  StopTalking     Halt AI Actions
  SYNTHControl    Open the SYNTH PrismaUI menu (falls back to F4SE Menu Framework if PrismaUI is not installed)
  OpenMicMute     Open mic mute for this session only; [OpenMic] Muted is the saved value
  ManualActivate  Activate NPC for the targeted NPC
  PipVision       Tap, double-tap or hold PipVision gesture
  WriteDiary      Request a diary entry for the NPC under the crosshair

Narrator and Injection Log chat modes address no NPC, so the chat, Push-To-Talk and
open mic do not select one in those modes.

Licence

SYNTH is licensed under the GNU General Public License, version 3. See LICENSE and
THIRD_PARTY_NOTICES.md in this package.
