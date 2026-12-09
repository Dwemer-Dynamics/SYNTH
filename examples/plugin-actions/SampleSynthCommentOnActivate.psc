Scriptname SampleSynthCommentOnActivate Extends ObjectReference
{Sample only. Asks one placed actor for a SYNTH comment or reaction when this object is activated.}

Actor Property Speaker Auto Const
{The loaded NPC who should speak. Never the player.}

String Property Direction = "" Auto Const
{Optional scene direction. Empty asks for a plain comment.}

Event OnActivate(ObjectReference akActionRef)
    If akActionRef != Game.GetPlayer() || Speaker == None || !Speaker.Is3DLoaded()
        Return
    EndIf
    If !SYNTHNative.IsAvailable()
        Debug.Trace("SampleSynthCommentOnActivate: SYNTH is not accepting requests right now")
        Return
    EndIf

    ; Pass the live FormID each time. Do not store it in the save.
    Int result
    If Direction == ""
        result = SYNTHNative.Comment(Speaker.GetFormID())
    Else
        result = SYNTHNative.React(Speaker.GetFormID(), Direction)
    EndIf

    ; 0 queued, 1 invalid, 2 unavailable, 3 stale, 4 busy. Queued does not mean spoken,
    ; and an accepted request must not be retried.
    If result != 0
        Debug.Trace("SampleSynthCommentOnActivate: SYNTH refused the request, status " + result)
    EndIf
EndEvent
