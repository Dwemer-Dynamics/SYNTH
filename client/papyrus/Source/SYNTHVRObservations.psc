Scriptname SYNTHVRObservations extends Quest

; Only primitive values cross the VM boundary. Zero means the session cannot accept observations.
Int Function ObservationEpoch() Global Native
Function Observe(Int owner, Int signal, Int bookId) Global Native

Int Function JournalEpoch() Global Native
Int Function JournalTarget(Int ticket, Int slot) Global Native
Function VisibleQuest(Int ticket, Int id, Int stageId, Int itemId) Global Native

; Each nonnegative sample is state * 65536 + index (0 shown, 1 completed, 2 failed).
Function JournalSample(Int ticket, Int id, Int stageId, Bool active, Int a, Int b, Int c, Int d) Global Native

Quest[] journal
Int[] visible ; Retired save variable from the single-index observer.
Int[] known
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
    known = None
EndFunction

Bool Function Shown(Quest q, Int index)
    Return index >= 0 && q.HasObjective(index) && q.IsObjectiveDisplayed(index) && !q.IsObjectiveCompleted(index) && !q.IsObjectiveFailed(index)
EndFunction

; Only follow outcomes of indices previously seen displayed by this observer.
Int Function SampleObjective(Quest q, Int index)
    If index < 0 || !q.HasObjective(index)
        Return -1
    EndIf
    Bool completed = q.IsObjectiveCompleted(index)
    Bool failed = q.IsObjectiveFailed(index)
    If completed && failed
        Return -1
    ElseIf completed
        Return 65536 + index
    ElseIf failed
        Return 131072 + index
    ElseIf q.IsObjectiveDisplayed(index)
        Return index
    EndIf
    Return -1
EndFunction

; Recheck four independent rows, then rotate through both consecutive and common round indices.
Function SampleJournal(Quest q, Int ticket, Int slot, Int[] rows, Int start)
    Int id = q.GetFormID()
    Int stageId = q.GetCurrentStageID()
    Int[] samples = new Int[4]
    Int offset = slot * 4
    Int j = 0
    Int count = 0
    While j < 4
        Int sample = SampleObjective(q, rows[offset + j])
        If sample >= 0
            samples[count] = sample
            count += 1
        EndIf
        j += 1
    EndWhile
    j = 0
    While j < 9 && count < 4
        Int probe = stageId
        If j > 0
            probe = start + (j - 1) / 2
            If j % 2 == 0
                probe = (probe % 100) * 10
            EndIf
        EndIf
        If Shown(q, probe)
            Bool duplicate = false
            Int k = 0
            While k < count
                If samples[k] % 65536 == probe
                    duplicate = true
                EndIf
                k += 1
            EndWhile
            If !duplicate
                samples[count] = probe
                count += 1
            EndIf
        EndIf
        j += 1
    EndWhile
    Bool active = q.IsActive()
    If ticket != journalOwner || ticket != JournalEpoch() || !q.IsRunning() || stageId != q.GetCurrentStageID()
        Return
    EndIf
    j = 0
    While j < 4
        rows[offset + j] = -1
        If j >= count
            samples[j] = -1
        ElseIf samples[j] < 65536
            rows[offset + j] = samples[j]
        EndIf
        j += 1
    EndWhile
    JournalSample(ticket, id, stageId, active, samples[0], samples[1], samples[2], samples[3])
EndFunction

Function ScanJournal()
    Int ticket = JournalEpoch()
    If ticket != journalOwner || !known
        ClearJournal()
    EndIf
    If !ticket
        Return
    EndIf
    ; Reconcile by identity, not slot. Reordering must not unregister a retained quest.
    Quest[] next = new Quest[16]
    Int[] rows = new Int[64]
    Int i = 0
    While i < 16
        Int formId = JournalTarget(ticket, i)
        If formId
            Quest target = Game.GetForm(formId) as Quest
            If target && next.Find(target) < 0
                next[i] = target
                Int old = -1
                If journal && known
                    old = journal.Find(target)
                EndIf
                Int k = 0
                While k < 4
                    rows[i * 4 + k] = -1
                    If old >= 0
                        rows[i * 4 + k] = known[old * 4 + k]
                    EndIf
                    k += 1
                EndWhile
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
    known = rows
    If ticket != JournalEpoch()
        ClearJournal()
        Return
    EndIf
    journalOwner = ticket
    i = 0
    While i < 16 && ticket == journalOwner
        Quest q = next[i]
        If q && q.IsRunning()
            SampleJournal(q, ticket, i, rows, cursor)
        ElseIf q
            JournalSample(ticket, q.GetFormID(), q.GetCurrentStageID(), false, -1, -1, -1, -1)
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
            Int[] rows = known
            Bool witnessed = Shown(sender, stageId)
            Int i = 0
            While !witnessed && rows && i < 4
                witnessed = Shown(sender, rows[slot * 4 + i])
                i += 1
            EndWhile
            If witnessed && ticket == journalOwner && sender.IsRunning() && sender.GetCurrentStageID() == stageId
                VisibleQuest(ticket, sender.GetFormID(), stageId, itemId)
            EndIf
        EndIf
    EndIf
EndEvent
