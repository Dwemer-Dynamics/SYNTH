Scriptname SYNTHNative Extends ScriptObject Hidden

; Queue availability is not a promise that a particular request can execute.
Bool Function IsAvailable() Global Native

; Pass the intended live actor's GetFormID(). Never persist the ID across saves.
; Result: 0 queued, 1 invalid, 2 unavailable, 3 stale epoch, 4 busy queue.
Int Function SpeakExact(Int aiActorFormID, String asText) Global Native
Int Function Comment(Int aiActorFormID) Global Native
Int Function React(Int aiActorFormID, String asDirection) Global Native
Int Function Ask(Int aiActorFormID, String asQuestion) Global Native
Int Function OpenPrompt(Int aiActorFormID) Global Native

; Records one line other mods' NPCs may see in their prompts. asSource is your mod id and asName your event,
; each a lowercase letter then up to 31 lowercase letters, digits or underscores; asText is 1 to 400 bytes.
; Result: 0 queued, 1 invalid, 2 unavailable (no game, VR or an older server), 4 busy queue.
Int Function SendContextEvent(String asSource, String asName, String asText) Global Native

; Marks an NPC's mouth busy while your animation uses it (a kiss, an eating scene); clear it when done. While marked,
; SYNTH holds that NPC's line (and all SYNTH speech queued behind it) until the mark clears; once the mark is
; [Audio] MouthBusyWaitSeconds old, that NPC's lines are skipped. A mark ends at the next load.
; Returns true when accepted; false for 0, the player, no session yet or 256 NPCs already marked.
Bool Function SetMouthBusy(Int aiActorFormID, Bool abBusy) Global Native
; True while the NPC is marked in the current load.
Bool Function IsMouthBusy(Int aiActorFormID) Global Native

; While abBusy is true, SYNTH sends this NPC no talking gestures, action idles or drunk stumbles.
; Stays until cleared or the next load. Returns true when accepted; false for 0, the player, no session yet or 256 marked.
Bool Function SetAnimationBusy(Int aiActorFormID, Bool abBusy) Global Native
; True while the NPC is marked animation-busy in the current load.
Bool Function IsAnimationBusy(Int aiActorFormID) Global Native

; While abLocked is true, SYNTH skips new AI lines for this NPC (a line already playing finishes).
; Stays until cleared or the next load. Returns true when accepted; false for 0, the player, no session yet or 256 locked.
Bool Function SetLocked(Int aiActorFormID, Bool abLocked) Global Native
; True while the NPC is locked from talking in the current load.
Bool Function IsLocked(Int aiActorFormID) Global Native

; Returns the cached version string of an installed server plugin, or "" when unknown.
String Function GetPluginVersion(String asPluginId) Global Native

; True when the server plugin is enabled and its version is at least asMinVersion ("" accepts any version).
Bool Function IsPluginEnabled(String asPluginId, String asMinVersion) Global Native

; Returns the cached value of a non-secret plugin setting as text, or "" when unknown.
; Secrets never reach the game and always read as "".
String Function GetPluginSetting(String asPluginId, String asKey) Global Native

; Typed readers for cached non-secret plugin settings; return the default when unknown or of another type.
; Int accepts whole numbers, Float any finite number, Bool only true or false. Secrets always return the default.
Int Function GetPluginSettingInt(String asPluginId, String asKey, Int aiDefault) Global Native
Float Function GetPluginSettingFloat(String asPluginId, String asKey, Float afDefault) Global Native
Bool Function GetPluginSettingBool(String asPluginId, String asKey, Bool abDefault) Global Native

; When an enabled plugin's non-secret settings change (saved in game or on the web UI), SYNTH caches the new
; values first and dispatches SYNTH_Plugin_<snake>_SettingsChanged (the plugin id with '-' replaced by '_') on
; the game thread (changed keys comma-joined within 4 KiB, plus count). External plugins cannot spoof this name.
