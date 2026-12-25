# Speech polish (P49)

Status: built 2026-12-09. Compiled and unit-tested; not run in game. Ported from CHIM_4 `abeiro/unstable`
`77d0513` (`docs/design/open-mic.md`, `docs/design/speech.md`, `src/features/speech/`). Every new setting
defaults to SYNTH's earlier behaviour, so nothing changes until a player turns it on.

## What landed

| CHIM_4 behaviour | SYNTH | Flat | VR |
| --- | --- | --- | --- |
| Microphone picker | `[OpenMic] MicrophoneDevice` | in-game picker | INI only |
| Duck NPC voices while speech over them is confirmed | `[OpenMic] BargeInConfirmMs`, `BargeInDuckPercent` | yes | yes |
| Microphone calibration | `[OpenMic] Calibrate` button | yes | INI only (`Calibrate=true`) |
| Head tracking held for the exchange | `[Audio] HeadTracking`, `HeadTrackingReleaseSeconds` | yes (Papyrus `SetLookAt`) | no |
| Vanilla voice mute: listener and restore delay | `[Audio] MuteListenerVoice`, `VanillaVoiceRestoreSeconds` | yes (audited stop) | no |
| Gesture idle on the first line of a reply (A81-3) | `[Speech] Gestures` plus server `DIALOGUE_GESTURES` | yes (game-thread `PlayIdle`) | no |

VR has no settings pages (the F4SE Menu Framework is flat-only), so VR uses `SYNTH_custom.ini`. Head
tracking and the vanilla voice hold need flat engine paths that VR does not have audited, so VR keeps
its one-shot facing and text fallback for NPC audio ([NPC-SPEECH-OWNERSHIP.md](NPC-SPEECH-OWNERSHIP.md)).

## Desktop input

Flat polls bound keys once per update while the game process has focus. Menus and framework
input capture suppress shortcuts and recording. Release a held key before pressing it again
after a focus change, settings reload or blocked action. Push-To-Talk can finish only its own
take. Open Mic keeps its speech and silence boundaries when it already owns the device.

A skipped input pass or a gap of at least one second discards the take on the next update.
The device can keep recording during a freeze. A focus change entirely between polls can go
unnoticed. Only completed recordings use the existing submission path.

## Microphone picker

- The setting holds a Windows endpoint ID (the same ID CHIM_4 stores). Empty means the Windows default.
- One device serves both Push-To-Talk and Open Mic. CHIM_4 lets open mic use a different device; SYNTH
  has one microphone owner, so it keeps one setting.
- The picker lists connected recording devices, Windows default first, read when the list is opened,
  not every frame. A saved device that is not connected shows as *Saved microphone (not connected)*.
- A chosen device that is unplugged is never replaced by another device. Push-To-Talk reports
  *microphone is unavailable*; open mic retries every 5 seconds instead of every frame.
- Both lanes log the devices once at load (`SYNTH microphone device: name=... id=...`) so the ID can be
  copied into the INI on VR.
- Capture still uses `waveIn`; the endpoint ID is matched through the driver's
  `DRV_QUERYFUNCTIONINSTANCEID`. Names are the driver product names, which Windows cuts at 31 characters.

Source: `src/fallout/native_microphone.hpp`, `src/ui/menu_framework_ui.hpp` (`draw_microphone`).

## Barge-in ducking

CHIM_4 lowers every voice line to 35% while it decides whether speech over an NPC is a real
interruption, and stops the NPC only once it is. SYNTH's open mic used to interrupt at the first loud
sample. With `BargeInConfirmMs` above 0:

- While a SYNTH line is playing or queued, a loud sample starts a *candidate* and NPC voices play at
  `BargeInDuckPercent`. No turn starts yet, so a cough cannot cancel the NPC.
- Speech lasting `BargeInConfirmMs` starts the turn, which interrupts the NPC as before.
- 300 ms of quiet drops the candidate and the volume comes back.
- Without an NPC line, speech starts the turn at once.

The microphone keeps recording during the candidate, so the first words are kept. Plain lines change
volume at once; spatial lines on their next mix update (every frame). Frames that skip the open mic
pump clear the duck. Source: `src/features/speech/BargeInGate.*`, `src/audio/native_playback.hpp`.

## Calibration

Press **Calibrate Microphone** on the Sound page (or set `[OpenMic] Calibrate=true`). The control
re-arms itself; after the settings reload, with Open Mic on and unmuted:

1. *Stay quiet for 3 seconds.* The room is the median peak, first 0.5 s ignored.
2. *Now speak normally for 4 seconds.* The voice is the mean of the loudest 40% of peaks.
3. With the voice at least twice the room (6 dB), `Sensitivity` becomes the geometric middle of the two,
   rounded to 100 and clamped to 100–10000, and is written to `SYNTH_custom.ini`. Otherwise nothing is
   saved and a notice says why.

Nothing counts as speech during calibration. Menus, muting or turning open mic off stop it. Hold to
Talk cannot start during those 7 seconds. SYNTH measures peaks (its open mic threshold is a peak),
where CHIM_4 measures dBFS with a voice-activity detector; no new library was added.
Source: `src/features/speech/MicCalibration.*`, `src/client/player_dialogue.hpp`.

## Head tracking for the exchange (flat)

With `HeadTracking=true`, when a SYNTH line starts the speaker looks at its listener and an NPC
listener looks back, through `Actor.SetLookAt` in `SYNTHWait.LookAtByFormIds`. The look is renewed only
when the target changes, so the head stays still across one reply. Each actor is released with
`Actor.ClearLookAt` `HeadTrackingReleaseSeconds` after its last line (0 = at once), unless a new line
names it first. The player is never turned. Each call carries a token checked by the native
`SYNTHWait.CurrentLookAt`, so a call that runs late cannot undo a newer one. Load and new game forget
every actor without touching it; Halt releases them. The existing one-shot body facing is unchanged.

At most 16 actors are tracked. A look-at that cannot be queued (actor gone, different area, menu) is
not retried until the target changes. Source: `src/features/speech/HeadTracking.*`,
`src/fallout/flat/FlatLookAt.*`, `papyrus/Source/SYNTHWait.psc`.

### Player attention (A86-4, flat)

With `HeadTracking=true`, a typed or spoken player line sent to exactly one NPC makes that NPC look at
the player at once, before the reply exists. Everyone, the narrator modes and object NPCs are skipped.
The client keeps one slot (`src/client/player_attention.hpp`): the NPC, the player and the turn. While
no SYNTH line plays, the flat pump hands HeadTracking an exchange with the NPC as speaker and the
player as listener; HeadTracking never turns the player, so only the NPC looks. The slot ends when
the turn's first reply line starts (its facing pair keeps the same look, so the head does not move
again), when the turn is cancelled or replaced, when the request fails, on Halt or load, or 20 s after
Send with no reply. The NPC is then released `HeadTrackingReleaseSeconds` later. The same
`FlatLookAt` checks apply. VR is unchanged. No new INI key. Not yet checked in game.

## Vanilla voice hold (flat)

The audited flat stop ([NPC-SPEECH-OWNERSHIP.md](NPC-SPEECH-OWNERSHIP.md)) silenced only the speaker
during its clip. Now:

- `MuteListenerVoice=true` also stops the addressed NPC's vanilla line during the clip.
- `VanillaVoiceRestoreSeconds` above 0 keeps stopping the speaker (and listener) for that long after the
  line, so they do not bark between lines of one exchange.

Same index-0 handle, IsValid and Stop functions; no new address. The hold is frame-bounded like the
existing stop: a vanilla line can start and is stopped on the next frame. Nothing is stored on the
actor, so nothing needs restoring. Load and new game clear the list; a cancelled line (Halt, an
interruption) adds no hold. At most 8 actors are held.
Source: `src/features/speech/VoiceMuteHold.*`, `src/fallout/flat/flat_speech_exclusion.hpp`.

## Gesture idles on the first line (A81-3)

Built 2026-12-18; flat and VR plugins compile, not run in game. Both switches are off by default: `[Speech] Gestures=true` makes the flat
client list `speech.gesture.v1`, and the server grants it (init status `speech_gesture`) only while the global
`DIALOGUE_GESTURES` is on. VR never lists it.

When a full flat manifest would omit the enabled offer, it replaces the descriptive `context.points_of_interest`
label. If the size negotiation offer also fell out, it replaces `context.nearby_items`. Neither label gates a
server grant. Exchange stays available. A larger manifest still requires a server acknowledgement and a later
session. Older clients skip unknown idle pairs and continue speech.

The server picks the gesture from the reply's mood (`GestureCatalog`), so there is no model call. A direct reply to typed
or spoken input gets at most one `payload.gesture` (`cue`, `plugin`, `form_id`); never a reply that carries an action,
Rechat, the narrator, Director lines, bored lines or companion remarks.

The gesture rides the first NPC line sent once the reply's mood and action are known. A buffered reply is sent whole, so
that is its first line. A streamed line can leave before the model names them:

- The default prompt format names the mood and action before the message, so the first line carries the gesture.
- The structured-output schema and `JSON_DIALOGUE_FORMAT_REORDER` put the message first. Earlier sentences leave without
  a gesture, and it rides a later line. The last sentence always waits for the end of the stream, so a reply with a
  mapped mood and no action still gets its gesture, and speech is never held back for it.

A whole greeting (Hello, Hello there, Hi, Hey there) selects `greet` IdleDeaconGreet `0x1BA665`.
Whole directions from the speaker's perspective select `point_left` PointLeft `0x1793E4` (to or on my left),
`point_right` PointRight `0x1793E5` (to or on my right) or `point_back` PointBack `0x1793E6` (behind me or
right behind me). Case, periods and exclamation marks do not matter. Other than these lines and reciprocal
toasts, a mood with no reviewed idle gives no gesture. The client decodes a malformed gesture as absent and still plays the line.

Each cue is one standalone Fallout4.esm IDLE read from the game master (no parent idle and no conditions, human behaviour
graph): `positive_response` HeadShakeYes `0x038C7B`, `negative_response` HeadShakeNo `0x038C7A`, `shrug` Shrug
`0x038C7C`, `laugh` ActionCustomLaughingStandingA `0x118013` (no own conditions, under the standing laugh branch),
`hand_on_chin` IdleThinking `0x1E81AC`, `point_far` PointForward `0x1793E3`, `salute` Salute `0x1793E7`, `applause`
IdleClapping `0x141F3C`, `triumph` IdleFightWinner `0x10F9C0`, `admire` IdleBeautifulView `0x189201`, `explain`
NewscasterPoseA `0x218566`. The last three are unproven in game. Far Harbor, Automatron and Fallout4.esm variants
ship as Animations page presets (`server/resources/gestures/`).

An explicit player toast and a reciprocal NPC toast take priority over mood. The only accepted `toast` pair
names IdleCheeringStanding `0x10BA3A`. On flat with Nuka-World the client prefers the fixed local
DLC04NPCBeerChug idle (`DLCNukaWorld.esm` local `0x04B661`). The same live checks apply to either
animation. An attempt holds further toasts for that actor for 60 real seconds within this generation.
No drink changes hands. Dispatch does not establish playback or completion.

The flat game thread checks the exact cue and record pair, save, reference, base and scene before attempting
`CanUseIdle` and `AIProcess::PlayIdle`. Only nearby, loaded, stationary standing humans outside combat and scenes
qualify. Existing idles and furniture win. One attempt per caption, at most one submission per speaker every 10 s.
A submission can be refused. An accepted idle finishes under engine control.

With both gesture switches on, experimental `[Speech] GestureExpressions=true` adds a small wide, pressed or rounded
mouth accent. Visible text fallback for these lines uses the caption reading clock and existing text mouth shapes.
Lip intensity zero disables accents. Native dialogue, busy mouths and unavailable playback checks suppress effects.
No emotion channel is written. There is no voice replacement for game subtitles or change to delivery receipts.

Imported gestures (Animations page, Batch Upload) are flat only and need `speech.gesture.custom.v1`. The server asks the
running game through `gesture.check` before it saves a row, and the client runs the same record check again before it plays
one: an IDLE of the named plugin on the human behaviour graph, started by a reviewed one-shot event, with no parent idle,
no conditions and a third-person human clip. The same live checks and limits as the built-in cues apply after that.
Source: `server/managers/DialogueManager/GestureCatalog.php`, `src/fallout/flat/flat_gesture.hpp`.

## Not verified

- Nothing was run in game: picker, duck, calibration, head tracking and the hold need flat passes with a
  microphone and speakers; the picker, duck and calibration also need a VR pass.
- `SYNTHWait.pex` with the new functions has not been compiled (needs the pinned Papyrus compiler and local base
  script imports at packaging time). `Actor.SetLookAt` / `ClearLookAt` behaviour on Fallout 4 NPCs, and
  ordering of queued static calls, are unobserved.
- The duck on spatial lines and the barge-in timing are unit-tested only.
- Gesture idles and mouth accents need flat checks. Whether each idle plays from `PlayIdle`
  outside a scene, and how it blends with lip sync and head tracking, is unobserved. With a message-first reply format
  the gesture plays on a later line, not as the NPC starts speaking.
