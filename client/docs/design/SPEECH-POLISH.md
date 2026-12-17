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
| Named gesture idles while speaking | — | skipped | skipped |

VR has no settings pages (the F4SE Menu Framework is flat-only), so VR uses `SYNTH_custom.ini`. Head
tracking and the vanilla voice hold need flat engine paths that VR does not have audited, so VR keeps
its one-shot facing and text fallback for NPC audio ([NPC-SPEECH-OWNERSHIP.md](NPC-SPEECH-OWNERSHIP.md)).

## Desktop input

Flat polls bound keys once per update while the game process has focus. Menus and framework
input capture suppress shortcuts and recording. Release a held key before pressing it again
after a focus change, settings reload or blocked action. Hold to Talk can finish only its own
take. Open Mic keeps its speech and silence boundaries when it already owns the device.

A skipped input pass or a gap of at least one second discards the take on the next update.
The device can keep recording during a freeze. A focus change entirely between polls can go
unnoticed. Only completed recordings use the existing submission path.

## Microphone picker

- The setting holds a Windows endpoint ID (the same ID CHIM_4 stores). Empty means the Windows default.
- One device serves both Hold to Talk and Open Mic. CHIM_4 lets open mic use a different device; SYNTH
  has one microphone owner, so it keeps one setting.
- The picker lists connected recording devices, Windows default first, read when the list is opened,
  not every frame. A saved device that is not connected shows as *Saved microphone (not connected)*.
- A chosen device that is unplugged is never replaced by another device. Hold to Talk reports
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

## Skipped: gesture idles while speaking

CHIM_4 plays a gesture only when the server sends `result.resolved_gesture` (idle record, event name,
plugin and form ID) for a line. Porting it needs a new protocol field, which P49 does not change, and
Fallout 4 idle records and conditions that have not been verified here. Left for a protocol package.

## Not verified

- Nothing was run in game: picker, duck, calibration, head tracking and the hold need flat passes with a
  microphone and speakers; the picker, duck and calibration also need a VR pass.
- `SYNTHWait.pex` with the new functions has not been compiled (needs the pinned Papyrus compiler and local base
  script imports at packaging time). `Actor.SetLookAt` / `ClearLookAt` behaviour on Fallout 4 NPCs, and
  ordering of queued static calls, are unobserved.
- The duck on spatial lines and the barge-in timing are unit-tested only.
