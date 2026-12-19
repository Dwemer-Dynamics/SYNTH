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
