# Queued speech results (optional)

The server can keep a speech result in a durable queue and hand it to the client exactly once, instead of the client
polling a repeatable status. It is on by default and the legacy path stays: with the setting off, a server that does not queue,
or a line the server did not queue, the client polls `GET /api/v1/messages/<cache key>` as before.

- **Setting.** `[Server] MessageQueue=true` by default. Set it to `false` in `SYNTH_custom.ini` to opt out. The client then
  lists the v2 capability `message.queue` in every event. The server names a message id only for a session that did, and
  only while its own queue is on (`SYNTH_MESSAGE_QUEUE`).
- **The id.** A voiced dialogue line's `speech` block carries `message_id`. `SpeechDelivery::await_queued_speech` fetches
  `GET /api/v1/messages/<id>` (`SynthClient::fetch_message`, schema `protocol/v2/schemas/message-result.schema.json`).
- **Exactly once.** Without `message.outbox`, the first fetch of a completed message answers 200 and the server never
  returns it again, so the client keeps what it gets: later fetches answer 409 `delivered`, and a client that lost the first answer shows the line
  as text only. 409 `pending` means keep waiting; 404 (`cancelled`, `expired`, `unknown`) ends the wait with text only.
- **Fetch on wake-up.** A `message_available` hint on the wake-up channel ends the wait at once, and the client fetches. The
  epoch is read before each fetch, so a hint that lands during it is never lost.
- **Poll fallback.** With the channel down (or never configured) the loop polls every 100 ms. While the channel is up it
  keeps a slow safety poll (1 s) beside the push, so a lost hint costs at most a second.
- **Stale results.** A delivered result carries its `session_id` and `generation`. A result whose session is not this
  runtime session, whose generation is not the line's, or whose cache key is not the line's is dropped
  (`protocol_native::judge_queued_speech`) and the line shows as text only; it is never played.
- **Dialogue turn replies (`message.outbox`).** The same setting lists `message.outbox`. When the init grants it (`message_outbox:
  true`), the server also stores the reply lines of the session's dialogue and narrator turns (`input_text`, `input_audio`, `activate`, `trigger`, `action_result` and `narrator_turn`) in the queue and repeats queued lines and speech results
  until they are acknowledged. If a reply's stream breaks before its terminal line, `SynthClient::send_event` reads the rest
  from `GET /api/v1/messages/?session_id=&request_id=` (`fetch_replay`, `protocol_native::decode_message_replay`), skips lines
  it already took by line id and feeds the others through the same line handling, so ordering, callbacks and receipts match
  an unbroken stream. It keeps reading while the request is `claimed` or `streaming`, a `message_available` hint ends each
  wait early, and the request's deadline, `unknown` or `cancelled` end it. Finished replies (by request id) and taken speech
  results (by message id) are acknowledged in one `POST /api/v1/messages/ack` at most every five seconds
  (`flush_acknowledgements`, `encode_message_ack`). A load starts a new generation, so nothing from before it is replayed.
  Schemas: `protocol/v2/schemas/message-replay.schema.json` and `message-ack.schema.json`.
- **Tests.** `tests/protocol_native` (message decode and the stale judgement), `tests/transport` (the hint and the poll
  intervals), `tests/fake_server` (`fetch_message` outcomes, exactly-once and refusals) and `tests/config`.

## Rechat during playback

A final playing voice without a receipt gate can overlap the next response's preparation.
The speech worker can prepare one verified WAV and its mouth shapes. The child normally waits
until that exact voice finishes, the response completes and a fresh scene admits its actors. The first line reuses both together. A failed voice may still show its
own fallback caption, but that caption cannot release the speculative response.

A pause before release retains the buffer within its original deadline and requires a new
scene check even if the menu closed before the worker ran. Each explicit listener must
still match the original player or an available actor with the same identity, including
the saved runtime ID for dynamic actors. An omitted listener needs no extra target.
No second trigger is sent. Unprepared receipt-owned and native turn
parents wait for accepted delivery. Explicit playback interruption reports a started NPC
line as interrupted and a queued one as skipped, even before token cancellation. Neither
outcome grants delivery.

Flat and VR clients offering `speech.rechat_timing.v1` with a `rechat_timing_enabled` init grant
can play one prepared, receipt-enrolled Rechat reply over an ungated voice. The completed
response must contain one spoken line and no actions. The game thread checks the exact
parent, turn, different actors, mouth holds and scene before lending the second source the
same XAudio2 mixer. The last 400 ms are eligible after 200 ms of playback. A late reply
plays in order. Both voices keep their own pose, lease and clock. While both are audible,
master gain halves and the new speaker takes the subtitle and mouth animation. A server
interrupt can cut only that parent after successful incoming playback. The original
emission-time history of an unmarked line is unchanged. The child reports its own outcome.
With `speech.rechat_prepare.v1`, an enrolled parent can admit a short overlapping
reply. Its own receipt goes first even if both voices finish between pumps.
`speech.rechat_actions.v1` also allows preparation with actions enabled and
after an action result. A child containing any action waits for accepted parent
delivery and fresh actors. The wait consumes the action start window. Older
peers retain their negotiated behavior.
