; Included only in the VR SYNTHWait controller. The DLL owns consent and final inventory evidence.
Function VrInventoryReceiptReady(String ticket) Global Native
Int Function ClaimVrInventory(String ticket) Global Native
Function FinishedVrInventory(String ticket, Int owner, Bool accepted) Global Native

; Resolve the exact forms again on the VM stack. Claim is single use and immediately precedes the write.
Function VrInventoryByFormIds(String ticket, Int sourceId, Int destinationId, Int cellId, Int itemId, Int quantity, Int effectId, Int expected) Global
    Actor sourceActor = Game.GetForm(sourceId) as Actor
    Actor other = Game.GetForm(destinationId) as Actor
    Actor player = Game.GetPlayer()
    Cell area = Game.GetForm(cellId) as Cell
    Int owner = 0
    Bool accepted = False
    If sourceActor && other && player && area && sourceActor != other
        Bool valid = !sourceActor.IsDead() && !other.IsDead() && !sourceActor.IsDisabled() && !other.IsDisabled()
        valid = valid && !sourceActor.IsInCombat() && !other.IsInCombat() && !player.IsInCombat()
        valid = valid && sourceActor.GetParentCell() == area && other.GetParentCell() == area && player.GetParentCell() == area
        valid = valid && sourceActor.GetDistance(player) <= 512.0 && other.GetDistance(player) <= 512.0
        valid = valid && !sourceActor.IsHostileToActor(other) && !other.IsHostileToActor(sourceActor)
        If valid && itemId == 0 && other == player
            owner = ClaimVrInventory(ticket)
            If owner != 0
                sourceActor.OpenInventory(True)
                accepted = True
            EndIf
        ElseIf valid && itemId != 0 && quantity > 0 && expected >= quantity
            Form selected = Game.GetForm(itemId)
            ; Currency must resolve to the engine's current caps object in either direction.
            Bool currencyMatches = (itemId == 15) == (selected == Game.GetCaps())
            If selected && currencyMatches && sourceActor.GetItemCount(selected) == expected && !sourceActor.IsEquipped(selected)
                If effectId != 0
                    MagicEffect effect = Game.GetForm(effectId) as MagicEffect
                    If effect && other == player && quantity == 1 && !sourceActor.HasMagicEffect(effect)
                        owner = ClaimVrInventory(ticket)
                    EndIf
                    If owner != 0
                        sourceActor.EquipItem(selected, False, True)
                        ; Some effects start after the equip call returns. Never repeat the use.
                        Int attempts = 0
                        While attempts < 5 && !sourceActor.HasMagicEffect(effect)
                            Utility.Wait(0.1)
                            attempts += 1
                        EndWhile
                        accepted = sourceActor.HasMagicEffect(effect)
                    EndIf
                Else
                    owner = ClaimVrInventory(ticket)
                    If owner != 0
                        sourceActor.RemoveItem(selected, quantity, True, other)
                        accepted = True
                    EndIf
                EndIf
            EndIf
        EndIf
    EndIf
    If owner != 0
        FinishedVrInventory(ticket, owner, accepted)
    EndIf
EndFunction
