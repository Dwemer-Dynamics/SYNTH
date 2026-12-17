# SpeechManager

## Profile speech

`SpeechManager::speak()` queues the NPC's voice through the profile driver.
The speech text filter leaves the displayed line intact. Missing settings or
a queue error leave text only. Cancellation propagates to the caller.

`ProfileSpeechDriver` admits the portable speech plan under the claimed request,
then asks `SpeechMessages` for a queue message before launching the worker.
The pending response identifies the utterance and cache key and includes a
message ID when available. Pending speech does not establish playback.

## Streamed lines

`StreamedSpeech::dispatch()` receives a line already sent to the client. If
admission fails, the caption remains and dispatch does not synthesize again
inline. Cancellation during admission attempts to withdraw the line's pending
reservation and propagates. Once admitted, the durable job remains available
to the dispatcher if immediate worker launch fails.

`SpeechStorage` checks ownership under the cache lock. A line can withdraw only
its own pending reservation before a job owns it. A waiting worker can inherit
only the reservation ID captured at dispatch. A failed admission cannot mark
another line's reservation or an admitted job failed.

The separate inline path tries the cache lock without waiting. If the lock or
reservation is unavailable, the caller follows shared status. Cleanup releases
the lock and withdraws any outstanding reservation the line still owns.
