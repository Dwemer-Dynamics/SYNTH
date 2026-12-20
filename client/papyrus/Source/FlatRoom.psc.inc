
; Stock Talk is the only confirmation and settlement path. Never call RentRoom or ClearRoom here.
Bool Function RoomWatch(String ticket, Int amount) Global Native

Bool Function RoomOwner(ObjectReference bed, ActorBase expected) Global
    Return expected && bed.GetActorOwner() == expected && !bed.GetFactionOwner() && !bed.GetActorRefOwner()
EndFunction

; Dugout Inn starts faction-owned. Stock ClearRoom instead assigns Yefim's actor base.
Bool Function RoomVacantOwner(ObjectReference bed, ActorBase original) Global
    If RoomOwner(bed, original)
        Return True
    EndIf
    If bed != (Game.GetForm(0x1395C6) as ObjectReference)
        Return False
    EndIf
    Faction inn = Game.GetForm(0x60C16) as Faction
    Return inn && bed.GetFactionOwner() == inn && !bed.GetActorOwner() && !bed.GetActorRefOwner()
EndFunction

; Check the live script properties, not a name or an assumed room associated with this actor.
Bool Function RoomBinding(RentRoomScript host, ActorBase original, ObjectReference bed, GlobalVariable price, GlobalVariable hours, ActorValue rented) Global
    Return host && original && bed && price && hours && rented && host.GetActorBase() == original && host.Bed == bed && host.RentRoomCost == price && host.RentRoomHours == hours && host.RentRoomAV == rented
EndFunction

Function ObserveRoom(String ticket, Int hostId) Global
    If !RoomWatch(ticket, 0)
        Return
    EndIf
    Int ownerId = 0x5FD2E
    Int bedId = 0xEAF98
    If hostId == 0x226DD
        ownerId = 0x226DC
        bedId = 0x10C651
    ElseIf hostId == 0x2EFF
        ownerId = 0x2EFE
        bedId = 0x1395C6
    ElseIf hostId != 0x5FD2F
        Return
    EndIf
    RentRoomScript host = Game.GetForm(hostId) as RentRoomScript
    ActorBase original = Game.GetForm(ownerId) as ActorBase
    ObjectReference bed = Game.GetForm(bedId) as ObjectReference
    GlobalVariable price = Game.GetForm(0x26A98) as GlobalVariable
    GlobalVariable hours = Game.GetForm(0x10C92B) as GlobalVariable
    ActorValue rented = Game.GetForm(0x10C92E) as ActorValue
    Actor player = Game.GetPlayer()
    If !player || !RoomBinding(host, original, bed, price, hours, rented)
        Return
    EndIf
    If host.IsDisabled() || host.IsDead() || bed.IsDisabled() || host.GetDistance(player) > 400 || player.GetParentCell() != host.GetParentCell()
        Return
    EndIf
    ActorBase guest = player.GetActorBase()
    If host.GetValue(rented) == 1 && RoomOwner(bed, guest) && RoomWatch(ticket, 100001)
        ; After reload the original start time and debit are unknown. Only watch for a real return.
        Debug.Notification("Room already assigned to you. Prior payment unknown.")
        ObserveRoomReturn(ticket, host, original, guest, bed, price, hours, rented, 168.0)
        Return
    EndIf
    If host.GetValue(rented) != 0 || !RoomVacantOwner(bed, original)
        If RoomWatch(ticket, 0)
            Debug.Notification("Room state unclear. Check the bed and your caps before renting.")
        EndIf
        Return
    EndIf
    Int fee = price.GetValueInt()
    Float duration = hours.GetValue()
    If fee <= 0 || fee > 100000 || price.GetValue() != fee || duration <= 0 || duration > 168
        Return
    EndIf
    If bed.IsFurnitureInUse(False) || !RoomWatch(ticket, 0)
        Return
    EndIf
    If player.GetItemCount(Game.GetCaps()) < fee
        Debug.Notification("Room costs " + fee + " caps. You do not have enough.")
        Return
    EndIf
    Debug.Notification("Room rate: " + fee + " caps for " + duration + " hours. Confirm in Talk if offered.")
    While RoomWatch(ticket, 0) && !host.IsInDialogueWithPlayer()
        Utility.WaitMenuMode(0.25)
    EndWhile
    Int before = player.GetItemCount(Game.GetCaps())
    If !RoomWatch(ticket, 0) || !host.IsInDialogueWithPlayer() || before < fee || host.IsDead() || host.IsDisabled() || bed.IsDisabled() || bed.IsFurnitureInUse(False)
        Return
    EndIf
    If !RoomBinding(host, original, bed, price, hours, rented) || price.GetValue() != fee || hours.GetValue() != duration || host.GetValue(rented) != 0 || !RoomVacantOwner(bed, original) || !RoomWatch(ticket, fee)
        Return
    EndIf
    ; Allow OnEnd to finish after dialogue closes. Never retry a late or interrupted charge.
    Int grace = 16
    While RoomWatch(ticket, 0) && host.GetValue(rented) == 0 && grace > 0
        If !host.IsInDialogueWithPlayer()
            grace -= 1
        EndIf
        Utility.WaitMenuMode(0.25)
    EndWhile
    If !RoomWatch(ticket, 0)
        Return
    EndIf
    ; Allow queued caps events and stock ownership writes to settle before sampling.
    Utility.WaitMenuMode(0.5)
    If !RoomWatch(ticket, 0)
        Return
    EndIf
    Bool assigned = host.GetValue(rented) == 1 && RoomOwner(bed, guest)
    Bool unchanged = RoomBinding(host, original, bed, price, hours, rented) && price.GetValue() == fee && hours.GetValue() == duration
    Int paid = before - player.GetItemCount(Game.GetCaps())
    If !RoomWatch(ticket, 0)
        Return
    EndIf
    Bool accessible = assigned && unchanged && !host.IsDead() && !host.IsDisabled() && !bed.IsDisabled() && !bed.IsFurnitureInUse(False)
    Bool debit = False
    Bool balanced = False
    If paid == fee
        debit = RoomWatch(ticket, -fee)
    ElseIf paid == 0
        balanced = RoomWatch(ticket, -100001)
    Else
        RoomWatch(ticket, 100002) ; Stop watching caps without claiming a result.
    EndIf
    If !RoomWatch(ticket, 0)
        Return
    EndIf
    If balanced
        Debug.Notification(fee + " caps removed and added back. Cause unknown.")
    EndIf
    If debit && accessible
        Debug.Notification("Bed assigned to you. " + fee + " caps removed.")
    ElseIf !(balanced && accessible) && (paid != 0 || host.GetValue(rented) != 0 || !RoomVacantOwner(bed, original))
        Debug.Notification("Room payment or access unclear. Check your caps and bed before trying again.")
    EndIf
    If accessible
        ObserveRoomReturn(ticket, host, original, guest, bed, price, hours, rented, duration)
    EndIf
EndFunction

; Read-only expiry and death observation, also used after an interrupted stay.
Function ObserveRoomReturn(String ticket, RentRoomScript host, ActorBase original, ActorBase guest, ObjectReference bed, GlobalVariable price, GlobalVariable hours, ActorValue rented, Float duration) Global
    ; Observe only. A missed deadline, new inquiry or save change cannot clear another rental.
    Float until = Utility.GetCurrentGameTime() + (duration + 2.0) / 24.0
    While RoomWatch(ticket, 0) && Utility.GetCurrentGameTime() < until
        Utility.WaitGameTime(1.0)
        If !RoomWatch(ticket, 0) || !RoomBinding(host, original, bed, price, hours, rented)
            Return
        EndIf
        If host.GetValue(rented) == 0 && RoomVacantOwner(bed, original) && RoomWatch(ticket, 0)
            If bed == (Game.GetForm(0x1395C6) as ObjectReference) && RoomOwner(bed, original)
                Debug.Notification("Room cleared. Yefim owns the bed instead of the inn faction.")
            Else
                Debug.Notification("Room returned to its original owner.")
            EndIf
            Return
        ElseIf host.GetValue(rented) != 1 || !RoomOwner(bed, guest)
            If RoomWatch(ticket, 0)
                Debug.Notification("Room ownership changed unexpectedly. Check the bed.")
            EndIf
            Return
        EndIf
    EndWhile
EndFunction
