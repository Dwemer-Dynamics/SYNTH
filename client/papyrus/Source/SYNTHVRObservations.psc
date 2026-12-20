Scriptname SYNTHVRObservations extends Quest

; Only primitive values cross the VM boundary. Zero means the session cannot accept observations.
Int Function ObservationEpoch() Global Native
Function Observe(Int owner, Int signal, Int bookId) Global Native

Int Function JournalEpoch() Global Native
Int Function JournalTarget(Int ticket, Int slot) Global Native
Function VisibleQuest(Int ticket, Int id, Int stageId, Int itemId) Global Native

Quest[] journal
Int[] visible
Int journalOwner
Int cursor

Int owner
ObjectReference[] watched

Event OnInit()
    RegisterForRemoteEvent(Game.GetPlayer(), "OnPlayerLoadGame")
    Refresh()
EndEvent

; The add-on builder encodes XXremote_ declarations as VM remote handlers.
Event XXremote_Actor_OnPlayerLoadGame(Actor sender)
    CancelTimer(17)
    cursor = 0
    Refresh()
EndEvent

Function Refresh()
    ClearJournal()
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
    ScanJournal()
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

; Save changes and lost grants retire all remote listeners before rediscovery.
Function ClearJournal()
    journalOwner = 0
    Int i = 0
    While journal && i < journal.Length
        If journal[i]
            UnregisterForRemoteEvent(journal[i], "OnStageSet")
        EndIf
        i += 1
    EndWhile
    journal = None
    visible = None
EndFunction

Bool Function Shown(Quest q, Int index)
    Return index >= 0 && q.HasObjective(index) && q.IsObjectiveDisplayed(index) && !q.IsObjectiveCompleted(index) && !q.IsObjectiveFailed(index)
EndFunction

; Try the last visible index first, then a bounded rotating search. Absence proves nothing.
Function ScanJournal()
    Int ticket = JournalEpoch()
    If ticket != journalOwner
        ClearJournal()
    EndIf
    If !ticket
        Return
    EndIf
    ; Reconcile by identity, not slot. Reordering must not unregister a retained quest.
    Quest[] next = new Quest[16]
    Int[] indices = new Int[16]
    Int i = 0
    While i < 16
        Int formId = JournalTarget(ticket, i)
        If formId
            Quest target = Game.GetForm(formId) as Quest
            If target && next.Find(target) < 0
                next[i] = target
                indices[i] = -1
                If journal && journal.Find(target) >= 0
                    indices[i] = visible[journal.Find(target)]
                EndIf
            EndIf
        EndIf
        i += 1
    EndWhile
    If ticket != JournalEpoch()
        Return
    EndIf
    i = 0
    While i < 16
        If journal && journal[i] && next.Find(journal[i]) < 0
            UnregisterForRemoteEvent(journal[i], "OnStageSet")
        EndIf
        If next[i] && (!journal || journal.Find(next[i]) < 0)
            RegisterForRemoteEvent(next[i], "OnStageSet")
        EndIf
        i += 1
    EndWhile
    journal = next
    visible = indices
    journalOwner = ticket
    i = 0
    While i < 16 && ticket == journalOwner
        Quest q = next[i]
        If q && q.IsRunning()
            Int stageId = q.GetCurrentStageID()
            Int index = indices[i]
            If !Shown(q, index)
                index = -1
                Int j = 0
                While j < 4 && index < 0
                    Int probe = cursor + j
                    If Shown(q, probe)
                        index = probe
                    ElseIf Shown(q, (probe % 100) * 10)
                        index = (probe % 100) * 10
                    EndIf
                    j += 1
                EndWhile
            EndIf
            indices[i] = index
            If index >= 0 && stageId == q.GetCurrentStageID()
                VisibleQuest(ticket, q.GetFormID(), stageId, -1)
            EndIf
        EndIf
        i += 1
    EndWhile
    cursor = (cursor + 4) % 65536
EndFunction

; Forward only the exact callback scalars, never a difference between polls.
Event XXremote_Quest_OnStageSet(Quest sender, Int stageId, Int itemId)
    Int ticket = journalOwner
    If ticket && ticket == JournalEpoch() && sender && journal && itemId >= 0 && itemId <= 255
        Int slot = journal.Find(sender)
        If slot >= 0 && sender.IsRunning() && sender.GetCurrentStageID() == stageId
            ; A stage can replace the previous objective. Never assume an index is displayed.
            If Shown(sender, visible[slot]) || Shown(sender, stageId)
                VisibleQuest(ticket, sender.GetFormID(), stageId, itemId)
            EndIf
        EndIf
    EndIf
EndEvent
