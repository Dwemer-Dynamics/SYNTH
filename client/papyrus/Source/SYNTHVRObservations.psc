Scriptname SYNTHVRObservations extends Quest

; Only primitive values cross the VM boundary. Zero means the session cannot accept observations.
Int Function ObservationEpoch() Global Native
Function Observe(Int owner, Int signal, Int bookId) Global Native

Int owner
ObjectReference[] watched

Event OnInit()
    RegisterForRemoteEvent(Game.GetPlayer(), "OnPlayerLoadGame")
    Refresh()
EndEvent

; The add-on builder encodes XXremote_ declarations as VM remote handlers.
Event XXremote_Actor_OnPlayerLoadGame(Actor sender)
    CancelTimer(17)
    Refresh()
EndEvent

Function Refresh()
    owner = 0
    Int i = 0
    While watched && i < watched.Length
        If watched[i]
            UnregisterForRemoteEvent(watched[i], "OnRead")
        EndIf
        i += 1
    EndWhile
    watched = None
    UnregisterForPlayerSleep()
    UnregisterForPlayerWait()
    RegisterForPlayerSleep()
    RegisterForPlayerWait()
    StartTimer(1.0, 17)
EndFunction

; Register only nearby perk magazines. Discovery alone never reports a reading.
Event OnTimer(Int timerId)
    If timerId != 17
        Return
    EndIf
    Int epoch = ObservationEpoch()
    If epoch < 0
        owner = -epoch
    Else
        owner = epoch
    EndIf
    Keyword magazine = Game.GetFormFromFile(0x001D4A70, "Fallout4.esm") as Keyword
    ObjectReference[] nearby
    If epoch > 0 && magazine
        nearby = Game.GetPlayer().FindAllReferencesWithKeyword(magazine, 1024.0)
    EndIf
    If nearby && nearby.Length > 16
        nearby = None
    EndIf
    Int i = 0
    While watched && i < watched.Length
        If watched[i] && (!nearby || nearby.Find(watched[i]) < 0)
            UnregisterForRemoteEvent(watched[i], "OnRead")
        EndIf
        i += 1
    EndWhile
    i = 0
    While nearby && i < nearby.Length
        If nearby[i] && (!watched || watched.Find(nearby[i]) < 0)
            RegisterForRemoteEvent(nearby[i], "OnRead")
        EndIf
        i += 1
    EndWhile
    watched = nearby
    StartTimer(3.0, 17)
EndEvent

Event XXremote_ObjectReference_OnRead(ObjectReference sender)
    Int ticket = owner
    If ticket && sender && watched && watched.Find(sender) >= 0
        Form item = sender.GetBaseObject()
        Keyword magazine = Game.GetFormFromFile(0x001D4A70, "Fallout4.esm") as Keyword
        If item && magazine && item.HasKeyword(magazine)
            Observe(ticket, 5, item.GetFormID())
        EndIf
    EndIf
EndEvent

Event OnPlayerSleepStart(Float startTime, Float desiredEndTime, ObjectReference bed)
    Observe(owner, 1, 0)
EndEvent

Event OnPlayerSleepStop(Bool interrupted, ObjectReference bed)
    If interrupted
        Observe(owner, -1, 0)
    Else
        Observe(owner, 2, 0)
    EndIf
EndEvent

Event OnPlayerWaitStart(Float startTime, Float desiredEndTime)
    Observe(owner, 3, 0)
EndEvent

Event OnPlayerWaitStop(Bool interrupted)
    If interrupted
        Observe(owner, -3, 0)
    Else
        Observe(owner, 4, 0)
    EndIf
EndEvent
