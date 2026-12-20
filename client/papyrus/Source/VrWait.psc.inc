; VR shares the order ticket and four-slot scheduler. Never clear another actor's alias.
Function VrWaitByFormIds(String ticket, Int mode, Int slot, Int actorId, Int cellId) Global
    Bool success = False
    Quest owner = Game.GetFormFromFile(0x801, "SYNTH.esp") as Quest
    Actor subject = Game.GetForm(actorId) as Actor
    If CurrentOrder(ticket) && owner && owner.IsRunning() && slot >= 0 && slot < 4
        ReferenceAlias held = owner.GetAlias(slot) as ReferenceAlias
        ReferenceAlias legacy = owner.GetAlias(256 + slot) as ReferenceAlias
        If held && legacy && legacy.GetReference() == None
            ObjectReference previous = held.GetReference()
            If mode == 5 && !previous && subject && !subject.IsDead() && !subject.IsDisabled() && !subject.IsInCombat()
                If subject.GetParentCell() == (Game.GetForm(cellId) as Cell) && CurrentOrder(ticket)
                    held.ForceRefTo(subject)
                    success = held.GetReference() == subject
                EndIf
            ElseIf mode == 6 && (!previous || previous.GetFormID() == actorId) && CurrentOrder(ticket)
                held.Clear()
                success = held.GetReference() == None
            EndIf
            If success && subject && CurrentOrder(ticket)
                subject.EvaluatePackage(True)
                ObservedOrder(ticket, 0, held.GetReference() == subject, subject.GetSitState())
            EndIf
        EndIf
    EndIf
    FinishedOrder(ticket, success)
EndFunction

; Called only by the VR build, before the single terminal reset callback.
Bool Function ResetVrWait(String ticket) Global
    Quest owner = Game.GetFormFromFile(0x801, "SYNTH.esp") as Quest
    If !owner || !CurrentOrder(ticket)
        Return False
    EndIf
    If !owner.IsRunning()
        owner.Start()
    EndIf
    Int slot = 0
    While slot < 4 && CurrentOrder(ticket) && owner.IsRunning()
        ReferenceAlias held = owner.GetAlias(slot) as ReferenceAlias
        ReferenceAlias legacy = owner.GetAlias(256 + slot) as ReferenceAlias
        If !held || !legacy || legacy.GetReference() != None
            Return False
        EndIf
        Actor previous = held.GetActorReference()
        If previous && CurrentOrder(ticket)
            held.Clear()
            If CurrentOrder(ticket)
                previous.EvaluatePackage(False)
            EndIf
        EndIf
        If held.GetReference() != None
            Return False
        EndIf
        slot += 1
    EndWhile
    Return slot == 4 && CurrentOrder(ticket)
EndFunction
