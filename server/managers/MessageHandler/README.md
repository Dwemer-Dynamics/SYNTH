# MessageHandler

Outbound delivery of completed NPC lines to the game, through a durable queue.

## Auto Chat speech recovery

New ordered Auto Chat messages retain the worker job ID and the job records the message ID.
If the worker exits after committing its result, a status check or numeric fetch can settle the pending
message from the retained job. Recovery checks the current turn, player, request, utterance and result.
A ready result also requires the recorded media. A cache match alone cannot authorize delivery.
Unacknowledged reads recheck ownership and expiry. Cancellation cannot recall a provider call already
in progress. Follow the [exclusive upgrade procedure](../../docs/HANDOFF.md#auto-chat-speech-upgrade).

## The queue

`core_message_queue` (migration `Version20261120110000`, entity `MessageQueueEntry`, `MessageQueueDao`) holds one row per
result the client fetches by id. The lifecycle is chevo's:

```
pending -> completed -> delivered        completed or pending -> cancelled | expired
```

- `MessageHandler::admit()` creates the row `pending` when a speech job is admitted. A row is owned by a session, a request
  and a generation and keyed by the utterance, so admitting the same utterance again returns the same id. A new generation
  first cancels the session's work from older generations, so a stale result is never returned.
- `MessageHandler::complete()` stores the payload (the `synth.tts_status.v1` document: ready with media, or failed) and
  only then announces the id (persist, then notify). A failed announcement is recorded, never loses the message, and is
  retried by `bin/message-maintenance.php` up to five times; the client polls meanwhile.
- `MessageHandler::deliver()` is one `UPDATE ... WHERE status = 'completed' ... RETURNING`: of any number of concurrent
  fetches exactly one gets the row. `GET /api/v1/messages/<id>` answers it with 200; every later fetch gets 409
  `{"status":"delivered"}`, a message still being produced gets 409 `{"status":"pending"}`, and a cancelled, expired or
  unknown id gets 404 with that status. `HEAD` reports the same code without consuming the message. The 20-parallel-fetch
  proof was `MessageQueueTest::testTwentyParallelFetchesDeliverTheMessageExactlyOnce` (deleted in R04).
- `cancelRequest()`, `cancelOlderGenerations()` and `cancelCancelledWork()` (a cancelled turn or halt revokes the messages of
  the speech jobs it cancelled), `expire()` and `purge()` retire work. A message past `expires_at` (600 seconds after
  admission) is never completed or delivered, even before the maintenance run records it.

`SpeechMessages` is the speech edge: `admit()` runs in `ProfileSpeechDriver::queue()` before the worker launches, and
`settle()` runs in `workers/Speech/tts_worker.php` once the job is final (ready completes the message with the status document,
failed completes it as failed, cancelled cancels the request's messages).

## Dialogue turn replies (`message.outbox`)

`ResponseOutbox` puts the reply of every dialogue or narrator turn (`input_text`, `input_audio`, `activate`, `trigger`, `action_result` and `narrator_turn` events; owner's decision: context, status
and other replies stay stream-only) through the same queue, for a v2 session that listed `message.outbox`
while the server's queue is on (the init status then carries `message_outbox: true`). When a request's terminal outcome
commits (`synth_protocol_commit_outcome()` and `synth_protocol_complete_request()`), each NDJSON line of its stored reply body
(start, dialogue lines, actions, status, social tasks, narrator lines, end) becomes one `completed` message in sending order:
`message_type` is the line type, `dedup_key` is `line:<line_id>`, so recording the same reply twice changes nothing. Older
generations of the session are cancelled first. Only the last line is announced (`notify_clients`), after the commit. A
queueing failure is logged and never changes the reply, which still streams as before.

Migration `Version20261210150000` adds the delivery acknowledgement:

- `ack_required`: set on every queued reply line and on the speech results of such a session. `deliver()` and the replay return the
  row again until it is acknowledged (at-least-once); other rows keep the exactly-once fetch.
- `acknowledged_at`: `POST /api/v1/messages/ack` (`api/v1/messages/ack.php`, `synth.message.ack.v1`) acknowledges the reply
  lines of up to 64 requests and up to 64 message ids of one session. An acknowledged row stays `delivered` and is never
  returned again; no status was added.
- `notify_clients`: whether `retryNotifications()` may announce the row.

`GET /api/v1/messages/?session_id=&request_id=` (`api/v1/messages/replay.php`, `synth.message.replay.v1`) returns the request's
unacknowledged reply lines, oldest first, with the request's state from `core_request_execution` (`unknown` when the session
has no such request). The game reads it only when its stream broke before the terminal line. A load starts a new
generation, which cancels the older generations' work, so nothing from before a load is replayed.

CHIM 4 parity: chevo returns every DLL-facing result through `core_message_queue` and marks it delivered on fetch. SYNTH keeps
its streamed replies and adds the acknowledgement that chevo's plan leaves as a later change ("delivery acknowledgement
must be separated from retrieval"), so a reply lost in transport is fetched again.

## The switch and the legacy path

The queue is used only when both sides agree: the server's `SYNTH_MESSAGE_QUEUE` is on (`MessageHandler::DEFAULT_ENABLED`
when unset) **and** the session listed the `message.queue` capability. Then the dialogue line's `speech` block carries
`message_id`, and the client fetches `GET /api/v1/messages/<id>`. Anything else keeps the legacy response path unchanged:
the plugin polls `GET /api/v1/messages/<cache key>` (`tts_status.php`, repeatable, `MessageStatusReader`). Both id kinds
share the route: a positive integer is a queue id, 32 hex digits is a cache key.

## Not here

Request contexts and scopes (SYNTH scopes by session and generation), and a 202 acknowledgement for dialogue (dialogue is a
streamed reply; its lines join the queue when the request's outcome commits). Retention: `bin/message-maintenance.php --apply` deletes
delivered, cancelled and expired rows older than `--days` (default 7); active work is never deleted.

## Media objects

`MediaObjects` stores and serves the media the game exchanges with the server (captured images, published speech) for
`media.php` (`api/v1/GameEndpoints/Media.php`): `publish()` stores uploaded bytes under their content-hash id and registers
them, `ready()` returns a stored object the registry marks ready. The endpoint validates the id, type, size and hash first.
