Scriptname SYNTHWait extends ScriptObject Hidden

; Native callbacks use copied scalars only, not borrowed game objects.
Bool Function Current(String ticket) Global Native
Function Finished(String ticket, Bool success) Global Native
Function Observed(String ticket, Int active, Int expected, Int evidenceFlags, Int sitState, Float distance) Global Native

; Native entry points accept only values. The engine resolves forms, not CommonLib's object packer.
; Keep the old typed functions below unchanged so saved stacks retain their signatures.
Function ApplyByFormIds(String ticket, Int slot, Int ownerId, Int subjectId, Int anchorId, Int cellId, Float x, Float y, Float z, Bool waiting) Global
    If Current(ticket)
        Quest owner = Game.GetForm(ownerId) as Quest
        Actor subject = Game.GetForm(subjectId) as Actor
        ObjectReference anchor = Game.GetForm(anchorId) as ObjectReference
        Cell startCell = Game.GetForm(cellId) as Cell
        Apply(ticket, slot, owner, subject, anchor, startCell, x, y, z, waiting)
    Else
        Finished(ticket, False)
    EndIf
EndFunction

Function ResetByFormId(String ticket, Int ownerId) Global
    If Current(ticket)
        Quest owner = Game.GetForm(ownerId) as Quest
        Reset(ticket, owner)
    Else
        Finished(ticket, False)
    EndIf
EndFunction

; Serialized by the native coordinator. Recheck the ticket after every latent operation.
Function Apply(String ticket, Int slot, Quest owner, Actor subject, ObjectReference anchor, Cell startCell, Float x, Float y, Float z, Bool waiting) Global
    Bool success = False
    If Current(ticket) && owner && slot >= 0 && slot < 256
        ReferenceAlias target = owner.GetAlias(slot) as ReferenceAlias
        ReferenceAlias legacyOwner = owner.GetAlias(256 + slot) as ReferenceAlias
        If target && legacyOwner && legacyOwner.GetReference() == None
            ObjectReference previous = target.GetReference()
            If waiting
                If subject && !subject.IsDead() && !subject.IsDisabled() && Current(ticket)
                    If subject.GetParentCell() == startCell && (!previous || previous == subject) && Current(ticket)
                        target.ForceRefTo(subject)
                        If Current(ticket) && target.GetReference() == subject
                            subject.EvaluatePackage(True)
                            success = Current(ticket) && target.GetReference() == subject
                        EndIf
                    EndIf
                EndIf
            ElseIf (!previous || (subject && previous == subject)) && Current(ticket)
                target.Clear()
                If Current(ticket)
                    If subject
                        subject.EvaluatePackage(True)
                    EndIf
                    success = target.GetReference() == None
                EndIf
            EndIf
        EndIf
    EndIf
    ObserveWaitState(ticket, owner, slot, subject)
    Finished(ticket, success)
EndFunction

; Release uses the original numeric identity even after the subject becomes unavailable.
Function ReleaseByFormIds(String ticket, Int slot, Int ownerId, Int subjectId) Global
    Bool success = False
    Quest owner = None
    Actor subject = None
    If Current(ticket) && slot >= 0 && slot < 256
        owner = Game.GetForm(ownerId) as Quest
        subject = Game.GetForm(subjectId) as Actor
        If owner && Current(ticket)
            ReferenceAlias target = owner.GetAlias(slot) as ReferenceAlias
            ReferenceAlias legacyOwner = owner.GetAlias(256 + slot) as ReferenceAlias
            If target && legacyOwner && legacyOwner.GetReference() == None
                ObjectReference previous = target.GetReference()
                If (!previous || previous.GetFormID() == subjectId) && Current(ticket)
                    target.Clear()
                    If Current(ticket)
                        If subject
                            subject.EvaluatePackage(True)
                        EndIf
                        success = target.GetReference() == None && legacyOwner.GetReference() == None
                    EndIf
                EndIf
            EndIf
        EndIf
    EndIf
    ObserveWaitState(ticket, owner, slot, subject)
    Finished(ticket, success)
EndFunction

; Copied exact alias evidence. The native game-thread pump independently checks package and position.
Function ObserveWaitState(String ticket, Quest owner, Int slot, Actor subject) Global
    If !Current(ticket) || !owner || slot < 0 || slot >= 256
        Return
    EndIf
    Int evidenceFlags = 1
    If owner.IsRunning()
        evidenceFlags += 2
    EndIf
    ReferenceAlias target = owner.GetAlias(slot) as ReferenceAlias
    ReferenceAlias restraintOwner = owner.GetAlias(256 + slot) as ReferenceAlias
    If !target || !restraintOwner
        Return
    EndIf
    ObjectReference currentTarget = target.GetReference()
    ObjectReference currentOwner = restraintOwner.GetReference()
    If currentTarget
        evidenceFlags += 256
        If subject && currentTarget == subject
            evidenceFlags += 4
        EndIf
    EndIf
    If currentOwner
        evidenceFlags += 512
        If subject && currentOwner == subject
            evidenceFlags += 128
        EndIf
    EndIf
    Int activeId = 0
    Int sitState = 0
    If subject
        Package active = subject.GetCurrentPackage()
        If active
            activeId = active.GetFormID()
        EndIf
        sitState = subject.GetSitState()
    EndIf
    If Current(ticket)
        Observed(ticket, activeId, 0, evidenceFlags, sitState, -1.0)
    EndIf
EndFunction

; Legacy signature retained so old saved functions remain resolvable.
Bool Function HoldActor(String ticket, Actor subject, ReferenceAlias restraintOwner) Global
    ; Retained only for saved function signatures. New waits never create generic restraint.
    Return False
EndFunction

; Migration/load recovery only: clear an exact receipt from the retired restraint implementation.
Bool Function ReleaseRestraint(String ticket, ReferenceAlias restraintOwner) Global
    If !Current(ticket) || !restraintOwner
        Return False
    EndIf
    Actor previous = restraintOwner.GetActorReference()
    If previous
        If !Current(ticket) || restraintOwner.GetReference() != previous
            Return False
        EndIf
        previous.SetRestrained(False)
        If Current(ticket) && restraintOwner.GetReference() == previous
            restraintOwner.Clear()
        Else
            Return False
        EndIf
    EndIf
    Return restraintOwner.GetReference() == None
EndFunction

; Check actual package ownership; comments/bump packages must not silently end the hold.
Function RefreshByFormIds(String ticket, Int ownerId, Int slot, Int subjectId) Global
    Bool success = False
    Quest owner = None
    Actor subject = None
    If Current(ticket) && slot >= 0 && slot < 256
        owner = Game.GetForm(ownerId) as Quest
        subject = Game.GetForm(subjectId) as Actor
        If owner && subject && !subject.IsDead() && !subject.IsDisabled() && Current(ticket)
            ReferenceAlias target = owner.GetAlias(slot) as ReferenceAlias
            ReferenceAlias legacyOwner = owner.GetAlias(256 + slot) as ReferenceAlias
            Package hold = Game.GetFormFromFile(0x900 + slot, "SYNTH.esp") as Package
            If target && legacyOwner && hold && target.GetReference() == subject && legacyOwner.GetReference() == None && Current(ticket)
                If subject.GetCurrentPackage() != hold && Current(ticket)
                    subject.EvaluatePackage(True)
                EndIf
                success = Current(ticket) && target.GetReference() == subject
            EndIf
        EndIf
    EndIf
    ObserveWaitState(ticket, owner, slot, subject)
    Finished(ticket, success)
EndFunction

; New-process/load cleanup completes before any new wait. No repeating Papyrus timer.
Function Reset(String ticket, Quest owner) Global
    Bool success = False
    If Current(ticket) && owner
        If !owner.IsRunning()
            owner.Start()
        EndIf
        If Current(ticket) && owner.IsRunning()
            Int slot = 0
            While slot < 256 && Current(ticket)
                ReferenceAlias target = owner.GetAlias(slot) as ReferenceAlias
                ReferenceAlias restraintOwner = owner.GetAlias(256 + slot) as ReferenceAlias
                If !target || !restraintOwner
                    Finished(ticket, False)
                    Return
                EndIf
                If !ReleaseRestraint(ticket, restraintOwner)
                    Finished(ticket, False)
                    Return
                EndIf
                If target && Current(ticket)
                    Actor previous = target.GetActorReference()
                    target.Clear()
                    If previous && Current(ticket)
                        previous.EvaluatePackage(True)
                    EndIf
                EndIf
                If !Current(ticket) || target.GetReference() != None || restraintOwner.GetReference() != None
                    Finished(ticket, False)
                    Return
                EndIf
                slot += 1
            EndWhile
            success = slot == 256 && Current(ticket)
        EndIf
    EndIf
    Finished(ticket, success)
EndFunction

; Bounded action wrapper, independent of wait aliases. Existing saved functions retain their signatures.
Bool Function CurrentAttack(String ticket) Global Native
Function FinishedAttack(String ticket, Bool success) Global Native

Function AttackByFormIds(String ticket, Int actorId, Int targetId) Global
    If !CurrentAttack(ticket)
        Return
    EndIf
    Actor subject = Game.GetForm(actorId) as Actor
    Actor target = Game.GetForm(targetId) as Actor
    If subject && target && subject != target && subject != Game.GetPlayer() && target != Game.GetPlayer()
        If !subject.IsDead() && !target.IsDead() && !subject.IsDisabled() && !target.IsDisabled()
            If subject.IsPlayerTeammate() && (target.IsHostileToActor(subject) || target.IsHostileToActor(Game.GetPlayer())) && subject.GetDistance(target) <= 2000.0 && CurrentAttack(ticket)
                subject.StartCombat(target, False)
                FinishedAttack(ticket, True)
                Return
            EndIf
        EndIf
    EndIf
    FinishedAttack(ticket, False)
EndFunction

; Conversation navigation has separate original quest/alias ownership from saved waits.
; Primitive callbacks carry no borrowed engine pointers. Native tickets expire/cancel on load.
Bool Function CurrentApproach(String ticket) Global Native
Function FinishedApproach(String ticket, Bool success) Global Native
Function ObservedApproach(String ticket, Int activePackageId, Bool aliasOwned, Bool listenerOwned) Global Native

Function ApproachByFormIds(String ticket, Int questId, Int slot, Int subjectId, Int listenerId, Bool acquire) Global
    Bool success = False
    If CurrentApproach(ticket) && slot >= 0 && slot < 8
        Quest owner = Game.GetForm(questId) as Quest
        Actor subject = Game.GetForm(subjectId) as Actor
        Actor listener = Game.GetForm(listenerId) as Actor
        If owner && listener == Game.GetPlayer() && (subject || !acquire) && subject != listener
            If !owner.IsRunning() && CurrentApproach(ticket)
                owner.Start()
            EndIf
            If owner.IsRunning() && CurrentApproach(ticket)
                ReferenceAlias performerAlias = owner.GetAlias(slot) as ReferenceAlias
                ReferenceAlias listenerAlias = owner.GetAlias(8 + slot) as ReferenceAlias
                If performerAlias && listenerAlias
                    ObjectReference previous = performerAlias.GetReference()
                    ObjectReference previousListener = listenerAlias.GetReference()
                    If acquire
                        If (!previous || previous == subject) && (!previousListener || previousListener == listener)
                            If !subject.IsDead() && !subject.IsDisabled() && !subject.IsInCombat() && !subject.IsPlayerTeammate()
                                If ApproachSameArea(subject, listener) && subject.GetDistance(listener) <= 2000.0 && CurrentApproach(ticket)
                                    Bool newOwner = previous != subject || previousListener != listener
                                    If newOwner
                                        listenerAlias.ForceRefTo(listener)
                                        If CurrentApproach(ticket) && listenerAlias.GetReference() == listener
                                            performerAlias.ForceRefTo(subject)
                                            If CurrentApproach(ticket) && performerAlias.GetReference() == subject
                                                subject.EvaluatePackage(True)
                                            EndIf
                                        EndIf
                                    EndIf
                                    ; An owned refresh observes continuous Follow; it must not reset its AI/path each second.
                                    success = CurrentApproach(ticket) && performerAlias.GetReference() == subject && listenerAlias.GetReference() == listener
                                EndIf
                            EndIf
                        EndIf
                    ElseIf (!previous || previous.GetFormID() == subjectId) && (!previousListener || previousListener == listener) && CurrentApproach(ticket)
                        ; Never clear another actor's alias or change its vanilla package stack directly.
                        performerAlias.Clear()
                        If CurrentApproach(ticket) && performerAlias.GetReference() == None
                            listenerAlias.Clear()
                            If CurrentApproach(ticket)
                                If subject
                                    subject.EvaluatePackage(True)
                                EndIf
                                success = performerAlias.GetReference() == None && listenerAlias.GetReference() == None
                            EndIf
                        EndIf
                    EndIf
                    If CurrentApproach(ticket)
                        Int activeId = 0
                        If subject
                            Package active = subject.GetCurrentPackage()
                            If active
                                activeId = active.GetFormID()
                            EndIf
                        EndIf
                        Bool aliasOwned = False
                        ObjectReference current = performerAlias.GetReference()
                        If current
                            aliasOwned = current.GetFormID() == subjectId
                        EndIf
                        ObservedApproach(ticket, activeId, aliasOwned, listenerAlias.GetReference() == listener)
                    EndIf
                EndIf
            EndIf
        EndIf
    EndIf
    FinishedApproach(ticket, success)
EndFunction

; Called before admitting a new lease after load/new game. Only our separate aliases are cleared.
Function ResetApproachByFormId(String ticket, Int questId) Global
    Bool success = False
    If CurrentApproach(ticket)
        Quest owner = Game.GetForm(questId) as Quest
        If owner
            If !owner.IsRunning() && CurrentApproach(ticket)
                owner.Start()
            EndIf
            If owner.IsRunning() && CurrentApproach(ticket)
                Int slot = 0
                While slot < 8 && CurrentApproach(ticket)
                    ReferenceAlias performerAlias = owner.GetAlias(slot) as ReferenceAlias
                    ReferenceAlias listenerAlias = owner.GetAlias(8 + slot) as ReferenceAlias
                    If !performerAlias || !listenerAlias
                        FinishedApproach(ticket, False)
                        Return
                    EndIf
                    Actor previous = performerAlias.GetActorReference()
                    If CurrentApproach(ticket)
                        performerAlias.Clear()
                    EndIf
                    If CurrentApproach(ticket) && performerAlias.GetReference() == None
                        listenerAlias.Clear()
                        If previous && CurrentApproach(ticket)
                            previous.EvaluatePackage(True)
                        EndIf
                    Else
                        FinishedApproach(ticket, False)
                        Return
                    EndIf
                    If performerAlias.GetReference() != None || listenerAlias.GetReference() != None
                        FinishedApproach(ticket, False)
                        Return
                    EndIf
                    slot += 1
                EndWhile
                success = slot == 8 && CurrentApproach(ticket)
            EndIf
        EndIf
    EndIf
    FinishedApproach(ticket, success)
EndFunction

Bool Function ApproachSameArea(Actor subject, Actor listener) Global
    If !subject || !listener
        Return False
    EndIf
    Cell source = subject.GetParentCell()
    Cell target = listener.GetParentCell()
    If !source || !target
        Return False
    EndIf
    If source == target
        Return True
    EndIf
    Return !source.IsInterior() && !target.IsInterior() && subject.GetWorldSpace() && subject.GetWorldSpace() == listener.GetWorldSpace()
EndFunction

; Explicit saved follower errands use a separate original quest and exact NPC listener aliases.
Bool Function CurrentVisit(String ticket) Global Native
Function FinishedVisit(String ticket, Bool success) Global Native
Function ObservedVisit(String ticket, Int activePackageId, Bool aliasOwned, Bool listenerOwned) Global Native

Function VisitByFormIds(String ticket, Int questId, Int slot, Int subjectId, Int listenerId, Bool acquire) Global
    Bool success = False
    If CurrentVisit(ticket) && slot >= 0 && slot < 8
        Quest owner = Game.GetForm(questId) as Quest
        Actor subject = Game.GetForm(subjectId) as Actor
        Actor listener = Game.GetForm(listenerId) as Actor
        If owner && (!acquire || (subject && listener && subject != listener && subject != Game.GetPlayer() && listener != Game.GetPlayer()))
            If !owner.IsRunning() && CurrentVisit(ticket)
                owner.Start()
            EndIf
            If owner.IsRunning() && CurrentVisit(ticket)
                ReferenceAlias performerAlias = owner.GetAlias(slot) as ReferenceAlias
                ReferenceAlias listenerAlias = owner.GetAlias(8 + slot) as ReferenceAlias
                If performerAlias && listenerAlias
                    ObjectReference previous = performerAlias.GetReference()
                    ObjectReference previousListener = listenerAlias.GetReference()
                    If acquire
                        If (!previous || previous == subject) && (!previousListener || previousListener == listener)
                            If !subject.IsDead() && !subject.IsDisabled() && !subject.IsInCombat() && subject.IsPlayerTeammate() && !listener.IsDead() && !listener.IsDisabled() && !listener.IsInCombat() && !subject.IsHostileToActor(listener) && !listener.IsHostileToActor(subject)
                                If ApproachSameArea(subject, listener) && subject.GetDistance(listener) <= 2000.0 && CurrentVisit(ticket)
                                    Bool newOwner = previous != subject || previousListener != listener
                                    If newOwner
                                        listenerAlias.ForceRefTo(listener)
                                        If CurrentVisit(ticket) && listenerAlias.GetReference() == listener
                                            performerAlias.ForceRefTo(subject)
                                            If CurrentVisit(ticket) && performerAlias.GetReference() == subject
                                                subject.EvaluatePackage(True)
                                            EndIf
                                        EndIf
                                    EndIf
                                    ; An owned refresh observes continuous Follow; it must not reset its AI/path each second.
                                    success = CurrentVisit(ticket) && performerAlias.GetReference() == subject && listenerAlias.GetReference() == listener
                                EndIf
                            EndIf
                        EndIf
                    ElseIf (!previous || previous.GetFormID() == subjectId) && (!previousListener || previousListener.GetFormID() == listenerId) && CurrentVisit(ticket)
                        ; Never clear another actor's alias or change its vanilla package stack directly.
                        performerAlias.Clear()
                        If CurrentVisit(ticket) && performerAlias.GetReference() == None
                            listenerAlias.Clear()
                            If CurrentVisit(ticket)
                                If subject
                                    subject.EvaluatePackage(True)
                                EndIf
                                success = performerAlias.GetReference() == None && listenerAlias.GetReference() == None
                            EndIf
                        EndIf
                    EndIf
                    If CurrentVisit(ticket)
                        Int activeId = 0
                        If subject
                            Package active = subject.GetCurrentPackage()
                            If active
                                activeId = active.GetFormID()
                            EndIf
                        EndIf
                        Bool aliasOwned = False
                        ObjectReference current = performerAlias.GetReference()
                        If current
                            aliasOwned = current.GetFormID() == subjectId
                        EndIf
                        Bool listenerOwned = False
                        ObjectReference currentListener = listenerAlias.GetReference()
                        If currentListener
                            listenerOwned = currentListener.GetFormID() == listenerId
                        EndIf
                        ObservedVisit(ticket, activeId, aliasOwned, listenerOwned)
                    EndIf
                EndIf
            EndIf
        EndIf
    EndIf
    FinishedVisit(ticket, success)
EndFunction

; Called before admitting a new lease after load/new game. Only our separate aliases are cleared.
Function ResetVisitByFormId(String ticket, Int questId) Global
    Bool success = False
    If CurrentVisit(ticket)
        Quest owner = Game.GetForm(questId) as Quest
        If owner
            If !owner.IsRunning() && CurrentVisit(ticket)
                owner.Start()
            EndIf
            If owner.IsRunning() && CurrentVisit(ticket)
                Int slot = 0
                While slot < 8 && CurrentVisit(ticket)
                    ReferenceAlias performerAlias = owner.GetAlias(slot) as ReferenceAlias
                    ReferenceAlias listenerAlias = owner.GetAlias(8 + slot) as ReferenceAlias
                    If !performerAlias || !listenerAlias
                        FinishedVisit(ticket, False)
                        Return
                    EndIf
                    Actor previous = performerAlias.GetActorReference()
                    If CurrentVisit(ticket)
                        performerAlias.Clear()
                    EndIf
                    If CurrentVisit(ticket) && performerAlias.GetReference() == None
                        listenerAlias.Clear()
                        If previous && CurrentVisit(ticket)
                            previous.EvaluatePackage(True)
                        EndIf
                    Else
                        FinishedVisit(ticket, False)
                        Return
                    EndIf
                    If performerAlias.GetReference() != None || listenerAlias.GetReference() != None
                        FinishedVisit(ticket, False)
                        Return
                    EndIf
                    slot += 1
                EndWhile
                success = slot == 8 && CurrentVisit(ticket)
            EndIf
        EndIf
    EndIf
    FinishedVisit(ticket, success)
EndFunction


; A general gift opens the engine's normal free inventory exchange. Admission is not a completed gift.
Bool Function CurrentGiftMenu(String ticket) Global Native
Function FinishedGiftMenu(String ticket, Bool admitted) Global Native

Function GiftMenuByFormIds(String ticket, Int subjectId, Int cellId) Global
    Bool admitted = False
    If CurrentGiftMenu(ticket)
        Actor subject = Game.GetForm(subjectId) as Actor
        Actor player = Game.GetPlayer()
        Cell startCell = Game.GetForm(cellId) as Cell
        If subject && player && startCell && subject != player && CurrentGiftMenu(ticket)
            If !subject.IsDead() && !subject.IsDisabled() && !subject.IsInCombat() && !player.IsInCombat()
                If subject.GetParentCell() == startCell && player.GetParentCell() == startCell
                    If !subject.IsHostileToActor(player) && !player.IsHostileToActor(subject) && subject.GetDistance(player) <= 512.0 && CurrentGiftMenu(ticket)
                        subject.OpenInventory(True)
                        admitted = True
                    EndIf
                EndIf
            EndIf
        EndIf
    EndIf
    FinishedGiftMenu(ticket, admitted)
EndFunction

; Exchange-long head tracking for SYNTH speech. The native guard names the newest token per actor, so a
; late call never turns a head SYNTH has released or undoes a newer look.
Bool Function CurrentLookAt(Int actorId, Int token) Global Native
Bool Function ClaimLookAt(Int actorId, Int token) Global Native
Function ClearedLookAt(Int actorId, Int token) Global Native

Function LookAtByFormIds(Int actorId, Int targetId, Int token) Global
    If !CurrentLookAt(actorId, token)
        Return
    EndIf
    Actor subject = Game.GetForm(actorId) as Actor
    ObjectReference target = Game.GetForm(targetId) as ObjectReference
    If subject && target && target != subject && subject != Game.GetPlayer() && !subject.IsDead() && !subject.IsDisabled()
        ; Form lookup and actor checks can yield to a newer command.
        If ClaimLookAt(actorId, token)
            subject.SetLookAt(target, False)
        EndIf
    EndIf
EndFunction

Function ClearLookAtByFormId(Int actorId, Int token) Global
    If !CurrentLookAt(actorId, token)
        Return
    EndIf
    Actor subject = Game.GetForm(actorId) as Actor
    If subject && subject != Game.GetPlayer()
        If CurrentLookAt(actorId, token)
            subject.ClearLookAt()
            ClearedLookAt(actorId, token)
        EndIf
    EndIf
EndFunction

; Owned NPC actions: Come Closer, Move To, Surrender, Return Home, Sleep, Make Follower, Pick Up Item. The native guard names one
; live ticket; the native side checks the game's own state before it reports success.
Bool Function CurrentNpcAction(String ticket) Global Native
Function FinishedNpcAction(String ticket, Bool success) Global Native

Actor Function NpcActionSubject(String ticket, Int actorId) Global
    Actor subject = Game.GetForm(actorId) as Actor
    If subject && subject != Game.GetPlayer() && !subject.IsDead() && !subject.IsDisabled() && CurrentNpcAction(ticket)
        Return subject
    EndIf
    Return None
EndFunction

Function ComeCloserByFormId(String ticket, Int actorId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    FinishedNpcAction(ticket, subject && !subject.IsInCombat() && subject.PathToReference(Game.GetPlayer(), 0.5))
EndFunction

; Move To: walk to one named nearby NPC, never the player (that is Come Closer).
Function MoveToActorByFormIds(String ticket, Int actorId, Int targetId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    Actor target = Game.GetForm(targetId) as Actor
    If target && (target == Game.GetPlayer() || target == subject || target.IsDead() || target.IsDisabled())
        target = None
    EndIf
    FinishedNpcAction(ticket, subject && target && !subject.IsInCombat() && subject.PathToReference(target, 0.5))
EndFunction

; Unaggressive: the NPC never starts a fight again but still defends itself.
Function SurrenderByFormId(String ticket, Int actorId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    If subject && subject.IsInCombat()
        subject.SetValue(Game.GetAggressionAV(), 0.0)
        subject.StopCombatAlarm()
        subject.StopCombat()
        FinishedNpcAction(ticket, True)
        Return
    EndIf
    FinishedNpcAction(ticket, False)
EndFunction

; Success is setting off; the walk continues after the receipt and the NPC's own AI takes over on arrival.
Function ReturnHomeByFormIds(String ticket, Int actorId, Int markerId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    ObjectReference home = Game.GetForm(markerId) as ObjectReference
    If subject && home && !subject.IsInCombat()
        FinishedNpcAction(ticket, True)
        subject.PathToReference(home, 0.5)
        subject.EvaluatePackage(False)
        Return
    EndIf
    FinishedNpcAction(ticket, False)
EndFunction

Function SleepByFormIds(String ticket, Int actorId, Int bedId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    ObjectReference bed = Game.GetForm(bedId) as ObjectReference
    FinishedNpcAction(ticket, subject && bed && !subject.IsInCombat() && !bed.IsFurnitureInUse(False) && bed.Activate(subject, False))
EndFunction

; The game's own recruitment (Followers quest SetCompanion), so only an actor with the companion script can join.
Function MakeFollowerByFormId(String ticket, Int actorId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    Quest followers = Game.GetFormFromFile(0x000289E4, "Fallout4.esm") as Quest
    If subject && followers && subject.CastAs("CompanionActorScript") && !subject.IsInCombat()
        subject.SetCompanion(True, True)
        FinishedNpcAction(ticket, True)
        Return
    EndIf
    FinishedNpcAction(ticket, False)
EndFunction

Function PickupByFormIds(String ticket, Int actorId, Int itemId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    ObjectReference item = Game.GetForm(itemId) as ObjectReference
    If subject && item && !item.IsDisabled() && !item.GetContainer() && !subject.IsInCombat()
        subject.PathToReference(item, 0.5)
        If CurrentNpcAction(ticket) && !item.GetContainer() && subject.GetDistance(item) <= 256.0
            item.Activate(subject, False)
            FinishedNpcAction(ticket, item.GetContainer() == subject)
            Return
        EndIf
    EndIf
    FinishedNpcAction(ticket, False)
EndFunction

; A meeting with the player (routine meet): moves the NPC to its place's marker once, only while neither the NPC nor
; the marker is loaded, so nobody sees it appear. A loaded NPC always walks there instead (ReturnHomeByFormIds).
Function MeetArriveByFormIds(String ticket, Int actorId, Int markerId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    ObjectReference spot = Game.GetForm(markerId) as ObjectReference
    If subject && spot && !subject.Is3DLoaded() && !spot.Is3DLoaded() && !subject.IsInCombat()
        subject.MoveTo(spot, 0.0, 0.0, 0.0, True)
        FinishedNpcAction(ticket, True)
        Return
    EndIf
    FinishedNpcAction(ticket, False)
EndFunction

; Send To Settlement: the vanilla workshop Move to one of the player's settlements (workbenchId is its workshop reference).
; A settler moves through WorkshopParent.AddActorToWorkshopPUBLIC, as the workshop menu's Move command does, and only while
; its own bAllowMove lets it. A permanent actor (a companion, keyword WorkshopAssignHomePermanentActor) moves through
; AddPermanentActorToWorkshopPUBLIC and, while following, the Followers quest's own DismissCompanion without its menu, as the
; dismiss-to-settlement dialogue does. Answer 0 moved, 1 blocked, 2 not a settler, 3 may not move, 4 not the player's
; settlement, 5 lives there already.
Function FinishedSettlementMove(String ticket, Int outcome) Global Native

Function SendToSettlementByFormIds(String ticket, Int actorId, Int workbenchId) Global
    Actor subject = NpcActionSubject(ticket, actorId)
    WorkshopParentScript workshopParent = Game.GetFormFromFile(0x0002058E, "Fallout4.esm") as WorkshopParentScript
    WorkshopScript workshop = Game.GetForm(workbenchId) as WorkshopScript
    WorkshopNPCScript settler = subject as WorkshopNPCScript
    If !subject || !workshopParent || subject.IsInCombat()
        FinishedSettlementMove(ticket, 1)
    ElseIf !workshop || !workshop.OwnedByPlayer
        FinishedSettlementMove(ticket, 4)
    ElseIf !settler
        FinishedSettlementMove(ticket, 2)
    ElseIf settler.GetWorkshopID() == workshop.GetWorkshopID() && subject.GetLinkedRef(workshopParent.WorkshopItemKeyword) == workshop
        FinishedSettlementMove(ticket, 5)
    ElseIf subject.HasKeyword(workshopParent.WorkshopAssignHomePermanentActor)
        workshopParent.AddPermanentActorToWorkshopPUBLIC(subject, workshop.GetWorkshopID(), True)
        FollowersScript followers = FollowersScript.GetScript()
        If followers && followers.IsCompanionAndFollowing(subject)
            followers.DismissCompanion(subject, False, True)
        EndIf
        FinishedSettlementMove(ticket, 0)
    ElseIf !settler.bAllowMove
        FinishedSettlementMove(ticket, 3)
    Else
        workshopParent.AddActorToWorkshopPUBLIC(settler, workshop, False)
        FinishedSettlementMove(ticket, 0)
    EndIf
EndFunction

; NPC editor moves (npc.travel): 0 player to NPC; 1 NPC to player, its place kept by a persistent XMarker (or the given
; one); 2 NPC back to that marker, which is deleted. Background Life (bgl.travel): 3 NPC to a place's own map marker, only
; while neither is loaded, so nobody sees it. Answer 0 done, 1 blocked, 2 marker gone.
Bool Function CurrentTravel(String ticket) Global Native
Function FinishedTravel(String ticket, Int outcome, Int markerId) Global Native

Function TravelByFormIds(String ticket, Int mode, Int actorId, Int markerId) Global
    Actor subject = Game.GetForm(actorId) as Actor
    Actor player = Game.GetPlayer()
    If !subject || subject == player || subject.IsDead() || subject.IsDisabled() || player.IsInCombat() || !CurrentTravel(ticket)
        FinishedTravel(ticket, 1, 0)
    ElseIf mode == 0
        player.MoveTo(subject, 0.0, 0.0, 0.0, True)
        FinishedTravel(ticket, 0, 0)
    ElseIf subject.IsInCombat()
        FinishedTravel(ticket, 1, 0)
    Else
        ObjectReference spot = Game.GetForm(markerId) as ObjectReference
        If markerId != 0 && !spot
            FinishedTravel(ticket, 2, 0)
        ElseIf mode == 3
            If spot && !subject.Is3DLoaded() && !spot.Is3DLoaded()
                subject.MoveTo(spot, 0.0, 0.0, 0.0, True)
                FinishedTravel(ticket, 0, 0)
            Else
                FinishedTravel(ticket, 1, 0)
            EndIf
        ElseIf mode == 4
            If spot
                FinishedTravel(ticket, 0, 0)
                subject.PathToReference(spot, 0.5)
                subject.EvaluatePackage(False)
            Else
                FinishedTravel(ticket, 1, 0)
            EndIf
        ElseIf mode == 1
            If !spot
                spot = subject.PlaceAtMe(Game.GetFormFromFile(0x0000003B, "Fallout4.esm"), 1, True, False, False)
            EndIf
            If spot
                subject.MoveTo(player, 0.0, 0.0, 0.0, True)
                FinishedTravel(ticket, 0, spot.GetFormID())
            Else
                FinishedTravel(ticket, 1, 0)
            EndIf
        ElseIf spot
            subject.MoveTo(spot, 0.0, 0.0, 0.0, True)
            spot.Delete()
            FinishedTravel(ticket, 0, 0)
        Else
            FinishedTravel(ticket, 2, 0)
        EndIf
    EndIf
EndFunction

; Create Character (character.spawn, flat): places one SYNTH.esp Create Character base at the validated start location
; marker (or next to the player when startMarkerId is 0). The native side names the actor, gives its items, awaits disposition,
; and then requests travel. Active combat blocks travel and leaves the placement partial.
Bool Function CurrentCreation(String ticket) Global Native
Function FinishedCreation(String ticket, Int actorId) Global Native
Bool Function CurrentCreationStep(String ticket) Global Native
Function FinishedCreationStep(String ticket, Bool ok) Global Native

Function CreateCharacterAtMarker(String ticket, Int baseId, Int startMarkerId) Global
    Actor player = Game.GetPlayer()
    ActorBase base = Game.GetForm(baseId) as ActorBase
    If !base || !player || player.IsInCombat()
        FinishedCreation(ticket, 0)
        Return
    EndIf
    ObjectReference anchor = player
    If startMarkerId != 0
        anchor = Game.GetForm(startMarkerId) as ObjectReference
        If !anchor || anchor.IsDisabled()
            FinishedCreation(ticket, 0)
            Return
        EndIf
    EndIf
    If player.IsInCombat() || !CurrentCreation(ticket)
        FinishedCreation(ticket, 0)
        Return
    EndIf
    Actor created = anchor.PlaceAtMe(base, 1, True, False, False) as Actor
    If !created
        FinishedCreation(ticket, 0)
        Return
    EndIf
    FinishedCreation(ticket, created.GetFormID())
EndFunction

; Dialogue travel acknowledges before walking. Creation must wait for the latent path result.
Function TravelCreatedCharacter(String ticket, Int actorId, Int markerId) Global
    Actor subject = Game.GetForm(actorId) as Actor
    ObjectReference spot = Game.GetForm(markerId) as ObjectReference
    Actor player = Game.GetPlayer()
    If !subject || !spot || spot.IsDisabled() || !player || player.IsInCombat() || subject.IsDead() || subject.IsDisabled() || subject.IsInCombat() || !CurrentTravel(ticket) || !CurrentCreationStep(ticket)
        FinishedTravel(ticket, 1, 0)
        Return
    EndIf
    Bool reached = subject.PathToReference(spot, 0.5)
    If !CurrentTravel(ticket) || !CurrentCreationStep(ticket)
        Return
    EndIf
    subject.EvaluatePackage(False)
    If reached
        FinishedTravel(ticket, 0, 0)
    Else
        FinishedTravel(ticket, 1, 0)
    EndIf
EndFunction

Function SetCharacterDispositionByFormIds(String ticket, Int actorId, Int disposition) Global
    Actor created = Game.GetForm(actorId) as Actor
    Actor player = Game.GetPlayer()
    If !created || !player || created.IsDead() || created.IsDisabled() || !CurrentCreationStep(ticket)
        FinishedCreationStep(ticket, False)
        Return
    EndIf
    If disposition == 1
        created.SetRelationshipRank(player, 1)
        FinishedCreationStep(ticket, created.GetRelationshipRank(player) == 1)
    ElseIf disposition == 2
        created.SetRelationshipRank(player, -4)
        If !CurrentCreationStep(ticket)
            Return
        EndIf
        created.SetValue(Game.GetAggressionAV(), 1)
        If !CurrentCreationStep(ticket)
            Return
        EndIf
        created.StartCombat(player, False)
        FinishedCreationStep(ticket, created.GetRelationshipRank(player) == -4 && created.IsInCombat())
    Else
        FinishedCreationStep(ticket, False)
    EndIf
EndFunction

; Gesture idles (speech.gesture.v1, flat): the native side already checked the speaker is loaded, alive, out of combat,
; standing and not in a scene. idleId is a Fallout4.esm IDLE local FormID. No answer is reported back.
Function GestureByFormIds(Int actorId, Int idleId) Global
    Actor subject = Game.GetForm(actorId) as Actor
    Idle gesture = Game.GetFormFromFile(idleId, "Fallout4.esm") as Idle
    If subject && gesture && !subject.IsDead() && !subject.IsInCombat()
        subject.PlayIdle(gesture)
    EndIf
EndFunction

; One private schedule slot. A reset touches only the schedule quest, including after a load.
Bool Function CurrentSchedule(String ticket) Global Native
Function FinishedSchedule(String ticket, Bool success) Global Native

Function ScheduleByFormIds(String ticket, Int questId, Int actorId, Int markerId, Bool work) Global
    Quest owner = Game.GetForm(questId) as Quest
    Bool success = False
    If owner && CurrentSchedule(ticket)
        If !owner.IsRunning()
            owner.Start()
        EndIf
        ReferenceAlias walker = owner.GetAlias(0) as ReferenceAlias
        ReferenceAlias place = owner.GetAlias(1) as ReferenceAlias
        ReferenceAlias worker = owner.GetAlias(2) as ReferenceAlias
        If owner.IsRunning() && walker && place && worker && CurrentSchedule(ticket)
            Actor moving = walker.GetReference() as Actor
            Actor staying = worker.GetReference() as Actor
            If actorId == 0
                If CurrentSchedule(ticket)
                    walker.Clear()
                EndIf
                If CurrentSchedule(ticket)
                    worker.Clear()
                EndIf
                If !walker.GetReference() && !worker.GetReference() && CurrentSchedule(ticket)
                    place.Clear()
                    If moving && CurrentSchedule(ticket)
                        moving.EvaluatePackage(False)
                    EndIf
                    If staying && staying != moving && CurrentSchedule(ticket)
                        staying.EvaluatePackage(False)
                    EndIf
                    success = !place.GetReference() && CurrentSchedule(ticket)
                EndIf
            ElseIf !walker.GetReference() && !worker.GetReference() && !place.GetReference()
                Actor subject = Game.GetForm(actorId) as Actor
                ObjectReference spot = Game.GetForm(markerId) as ObjectReference
                ReferenceAlias target = walker
                If work
                    target = worker
                EndIf
                If subject && spot && subject != Game.GetPlayer() && !subject.Is3DLoaded() && !spot.Is3DLoaded() && !spot.IsDisabled()
                    If !subject.IsDead() && !subject.IsDisabled() && !subject.IsPlayerTeammate() && !subject.IsInCombat() && CurrentSchedule(ticket)
                        place.ForceRefTo(spot)
                        If place.GetReference() == spot && !subject.Is3DLoaded() && !spot.Is3DLoaded() && !subject.IsPlayerTeammate() && !subject.IsInCombat() && CurrentSchedule(ticket)
                            target.ForceRefTo(subject)
                            If target.GetReference() == subject && CurrentSchedule(ticket)
                                subject.EvaluatePackage(False)
                                success = target.GetReference() == subject && place.GetReference() == spot && CurrentSchedule(ticket)
                            EndIf
                        EndIf
                    EndIf
                EndIf
            EndIf
        EndIf
    EndIf
    FinishedSchedule(ticket, success)
EndFunction

; Companion orders (SYNTH_OrderOwnership, SYNTH.esp 0xC00). Per slot: alias slot follows the player, alias 4 + slot sits
; on the seat in alias 8 + slot, aliases 12/16/20 + slot follow at walk/jog/run, and alias 24 + slot follows the actor in
; alias 28 + slot. Mode 0 follow, 1 sit, 2 release, 3 set pace (seatId carries the pace: 0 default, 1 walk, 2 jog, 3 run;
; only while this slot's Follow order holds the NPC), 4 follow an actor (seatId carries that actor; never the player, whom
; the server sends as Follow Player). Every other mode clears the pace and the followed actor. Only this quest's aliases
; change; a native follower role is never touched.
; The native side reads the game's state before it reports a result.
Bool Function CurrentOrder(String ticket) Global Native
Function FinishedOrder(String ticket, Bool success) Global Native
Function ObservedOrder(String ticket, Int activePackageId, Bool aliasOwned, Int sitState) Global Native

Function OrderByFormIds(String ticket, Int mode, Int slot, Int actorId, Int seatId) Global
    Bool success = False
    Quest owner = None
    Int stride = 4
    Int localSlot = slot
    If slot >= 0 && slot < 4
        owner = Game.GetFormFromFile(0x00000C00, "SYNTH.esp") as Quest
    ElseIf slot >= 4 && slot < 20
        owner = Game.GetFormFromFile(0x00000E00, "SYNTH.esp") as Quest
        stride = 16
        localSlot = slot - 4
    EndIf
    Actor subject = Game.GetForm(actorId) as Actor
    ObjectReference seat = Game.GetForm(seatId) as ObjectReference
    If CurrentOrder(ticket) && owner && mode >= 0 && mode <= 4 && (mode != 3 || (seatId >= 0 && seatId <= 3))
        If !owner.IsRunning()
            owner.Start()
        EndIf
        ReferenceAlias followAlias = owner.GetAlias(localSlot) as ReferenceAlias
        ReferenceAlias sitAlias = owner.GetAlias(stride + localSlot) as ReferenceAlias
        ReferenceAlias seatAlias = owner.GetAlias(2 * stride + localSlot) as ReferenceAlias
        ReferenceAlias walkAlias = owner.GetAlias(3 * stride + localSlot) as ReferenceAlias
        ReferenceAlias jogAlias = owner.GetAlias(4 * stride + localSlot) as ReferenceAlias
        ReferenceAlias runAlias = owner.GetAlias(5 * stride + localSlot) as ReferenceAlias
        ReferenceAlias actorAlias = owner.GetAlias(6 * stride + localSlot) as ReferenceAlias
        ReferenceAlias targetAlias = owner.GetAlias(7 * stride + localSlot) as ReferenceAlias
        If owner.IsRunning() && followAlias && sitAlias && seatAlias && walkAlias && jogAlias && runAlias && actorAlias && targetAlias && CurrentOrder(ticket)
            ; Check every package holder before touching any alias, including a partially filled slot.
            ObjectReference previous = None
            Bool ours = True
            Int kind = 0
            While ours && kind < 7
                If kind != 2
                    ReferenceAlias holder = owner.GetAlias(kind * stride + localSlot) as ReferenceAlias
                    ObjectReference occupant = holder.GetReference()
                    If occupant
                        ours = occupant.GetFormID() == actorId
                        previous = occupant
                    EndIf
                EndIf
                kind += 1
            EndWhile
            If ours && CurrentOrder(ticket)
                If mode == 2 || !subject || subject.IsDead() || subject.IsDisabled() || subject == Game.GetPlayer()
                    followAlias.Clear()
                    sitAlias.Clear()
                    seatAlias.Clear()
                    walkAlias.Clear()
                    jogAlias.Clear()
                    runAlias.Clear()
                    actorAlias.Clear()
                    targetAlias.Clear()
                    success = mode == 2
                ElseIf mode == 3
                    ; Set pace only while this slot's Follow order (at any pace) holds this NPC; never a sit order.
                    If previous && previous == subject && !sitAlias.GetReference() && !actorAlias.GetReference()
                        ReferenceAlias wanted = followAlias
                        If seatId == 1
                            wanted = walkAlias
                        ElseIf seatId == 2
                            wanted = jogAlias
                        ElseIf seatId == 3
                            wanted = runAlias
                        EndIf
                        If wanted.GetReference() != subject
                            followAlias.Clear()
                            walkAlias.Clear()
                            jogAlias.Clear()
                            runAlias.Clear()
                            wanted.ForceRefTo(subject)
                            If wanted.GetReference() != subject
                                followAlias.ForceRefTo(subject) ; Keep the Follow order at its default pace.
                            EndIf
                        EndIf
                        success = wanted.GetReference() == subject
                    EndIf
                ElseIf mode == 0
                    sitAlias.Clear()
                    seatAlias.Clear()
                    walkAlias.Clear()
                    jogAlias.Clear()
                    runAlias.Clear()
                    actorAlias.Clear()
                    targetAlias.Clear()
                    followAlias.ForceRefTo(subject)
                    success = followAlias.GetReference() == subject
                ElseIf mode == 4
                    ; Follow another live actor: never the NPC itself, the player, a dead or a disabled actor.
                    Actor leader = seat as Actor
                    If leader && leader != subject && leader != Game.GetPlayer() && !leader.IsDead() && !leader.IsDisabled()
                        followAlias.Clear()
                        sitAlias.Clear()
                        seatAlias.Clear()
                        walkAlias.Clear()
                        jogAlias.Clear()
                        runAlias.Clear()
                        targetAlias.ForceRefTo(leader)
                        actorAlias.ForceRefTo(subject)
                        success = actorAlias.GetReference() == subject && targetAlias.GetReference() == leader
                        If !success
                            actorAlias.Clear()
                            targetAlias.Clear()
                        EndIf
                    EndIf
                ElseIf seat && !seat.IsDisabled() && (seatAlias.GetReference() == seat || !seat.IsFurnitureInUse(False))
                    followAlias.Clear()
                    walkAlias.Clear()
                    jogAlias.Clear()
                    runAlias.Clear()
                    actorAlias.Clear()
                    targetAlias.Clear()
                    seatAlias.ForceRefTo(seat)
                    sitAlias.ForceRefTo(subject)
                    success = sitAlias.GetReference() == subject && seatAlias.GetReference() == seat
                    If !success
                        sitAlias.Clear()
                        seatAlias.Clear()
                    EndIf
                EndIf
                If subject && CurrentOrder(ticket) && (success || previous)
                    subject.EvaluatePackage(False)
                EndIf
                If success && mode == 2
                    success = followAlias.GetReference() == None && sitAlias.GetReference() == None && seatAlias.GetReference() == None && walkAlias.GetReference() == None && jogAlias.GetReference() == None && runAlias.GetReference() == None && actorAlias.GetReference() == None && targetAlias.GetReference() == None
                EndIf
            EndIf
            If subject && CurrentOrder(ticket)
                Int activeId = 0
                Package active = subject.GetCurrentPackage()
                If active
                    activeId = active.GetFormID()
                EndIf
                Bool held = followAlias.GetReference() == subject || sitAlias.GetReference() == subject || walkAlias.GetReference() == subject || jogAlias.GetReference() == subject || runAlias.GetReference() == subject || actorAlias.GetReference() == subject
                ObservedOrder(ticket, activeId, held, subject.GetSitState())
            EndIf
        EndIf
    EndIf
    FinishedOrder(ticket, success)
EndFunction

Bool Function ResetOrderQuest(String ticket, Quest owner, Int stride) Global
    If !owner || !CurrentOrder(ticket)
        Return False
    EndIf
    If !owner.IsRunning()
        owner.Start()
    EndIf
    Int total = 8 * stride
    Int alias = 0
    Bool ok = owner.IsRunning()
    While ok && alias < total && CurrentOrder(ticket)
        ReferenceAlias held = owner.GetAlias(alias) as ReferenceAlias
        Actor previous = None
        If held
            If (alias < 2 * stride || alias >= 3 * stride) && alias < 7 * stride
                previous = held.GetActorReference()
            EndIf
            If CurrentOrder(ticket)
                held.Clear()
            EndIf
        EndIf
        If previous && CurrentOrder(ticket)
            previous.EvaluatePackage(False)
        EndIf
        ok = held && held.GetReference() == None
        alias += 1
    EndWhile
    Return ok && alias == total && CurrentOrder(ticket)
EndFunction

; After a load or a new session: clear every order alias, so no saved order outlives its owner.
Function ResetOrdersByFormId(String ticket) Global
    Quest owner = Game.GetFormFromFile(0x00000C00, "SYNTH.esp") as Quest
    Bool success = ResetOrderQuest(ticket, owner, 4)
    Quest extra = Game.GetFormFromFile(0x00000E00, "SYNTH.esp") as Quest
    If success && extra
        success = ResetOrderQuest(ticket, extra, 16)
    EndIf
    FinishedOrder(ticket, success)
EndFunction
