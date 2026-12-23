# LLM request log

Every request the server sends to an LLM provider is stored in `public.core_llm_request_log`, so it can be inspected and sent again later. This is chevo's `core_llm_request_log`, designed for SYNTH's two driver shapes.

## What is logged

| Call | Logged by | Row |
| --- | --- | --- |
| Typed dialogue stream (`LlmWrapper::stream` through `OpenAiCompatibleDriver`) | `LlmWrapper` | `call_kind = stream`, `purpose = dialogue`. `request` holds the connector summary (id, driver, model, url, label; no key) and the messages. The reply is the concatenated text deltas. |
| Stateful provider drivers (`open`/`process`/`close`, `fast_request`) | `LoggedLegacyConnector`, returned by `LlmWrapper::legacyConnector()` (and so by `LLMConnector::getConnector()`) | A streamed request starts at `open()` and ends at `close()`; a request never closed ends as `failed`. `fast_request()` is one row, with its call name as `purpose`. `request` holds `call`, `messages` and `parameters`, exactly what the driver received. |

Each row also has the driver, model, connector id, turn or request id as `correlation_id`, `replay_of_id`, timing (`created_at`, `finished_at`, `duration_ms`), `status` (`running`, `completed`, `failed`, `cancelled`), the provider `url`, the exact provider JSON body (`request_body`), the HTTP status, the reply (`response_content`), `usage` and token counts, and `error_class` / `error_message`.

The provider URL, body and status come from the one place every provider call passes through, `drivers/llm/Native/provider_stream.php` (`LlmRequestScope`). Headers, which carry the key, are never captured. Calls outside a logged request, such as memory embeddings, are not captured.

Whole provider responses supply their own `usage` object. Typed streams keep the assembled reply separate from accounting.
A completed typed stream can supply prompt, completion and total token counts from a validated provider trailer.
Missing or conflicting counts stay unknown. Generated text cannot supply usage or cost.

The typed request summary marks this policy with `usage_source = provider_trailer_v1` even when no counts arrived.
Older typed rows can contain values from generated text. Do not use them to calibrate estimates.

## Safety

- **Redaction** (`LlmRequestSanitizer`): values under secret-looking keys (`api_key`, `authorization`, `token`, `password`, `player2_game_key`, and the like; counters such as `max_tokens` are kept), the exact keys of the connector in use, bearer tokens, provider key prefixes (`sk-`, `AIza`, `gsk_`, `xai-`) and `key=` query parameters.
- **Bounds:** each string is cut at 64 KiB, a payload over 1 MiB is replaced by a size marker, a reply is cut at 256 KiB, an error message at 2,000 bytes. A cut request has `request_truncated = true` and cannot be replayed.
- **Never breaks a request:** a storage error is logged (class only) and ignored. If the first write fails (for example a database that is not migrated yet), logging stops for that process.
- **Switch:** the `meta` setting `LLM_REQUEST_LOG_ENABLED` (default on).

## Retention

`LLM_REQUEST_LOG_RETENTION_DAYS` (default 14) and `LLM_REQUEST_LOG_MAX_ROWS` (default 5,000; at least 100), both `meta` settings. Pruning also ends rows still `running` after an hour (a worker killed mid-request) as `failed`/`abandoned`. It runs with the periodic log trim (`initializeLogTrimming`) and on demand: `php bin/llm-request-log.php prune --apply`.

## Replay

```
php bin/llm-request-log.php list [--limit=N] [--status=failed]
php bin/llm-request-log.php show ID
php bin/llm-request-log.php replay ID [--connector=ID] --send
```

`replay` without `--send` prints what it would send. With `--send` it loads the connector as stored now (the original, or another by id), calls the same driver through `LlmWrapper` with the stored messages and parameters, and logs the replay as a new row with `replay_of_id`. The report says whether the new provider body equals the original's (`body_matches`; null when either body is missing). A replay is a real provider call and costs what the original cost.

Refused, with nothing sent: a request with no recorded provider body or one cut for size, a row that is itself a replay, an original that already has 12 replays (`LlmRequestReplayer::MAX_REPLAYS`), and a prompt holding an assistant action call on a stateful driver (those drivers write it to the event log while sending).

Request Logs' **Compare** (dialogue rows) does the same from the dashboard: the player picks a connector (label, driver and model are shown before sending), one click sends one replay (`POST /api/v1/edit/llm-request-log/{id}/replay`), and the original and its replays are shown side by side (`GET .../comparison`). The answer is only a log row: it is never queued for the game, voiced, or written to history, events or memory.

## Speech, transcription and vision

`public.core_media_request_log` holds one row per finished media request. Request Logs shows it through the Log select (`log=tts`, `stt` or `vision`), from the read-only edit API (`GET /api/v1/edit/media-request-log`).

| Kind | Logged by | `input_text` | `output_text` | `details` |
| --- | --- | --- | --- | --- |
| `tts` | `TtsProviderRegistry::register` (every speech driver) | The spoken line | None | `voice`, `language`, `mood`, `cache_key`, `from_cache`, `audio_bytes` |
| `stt` | `SttWrapper::transcribe` | None | The transcript | `language`, `audio_bytes`, `stage` (where it failed) |
| `vision` | `IttWrapper::describe` | The instruction with its hints | The description | `image_bytes` |

Each row also has the driver, model, connector id, `correlation_id`, `created_at` (when it ended), `duration_ms`, `status` (`completed` or `failed`), `error_message`, and `http_status` and `error_class` in `details`.

- **Never stored:** audio, images, headers, URLs and keys. Text goes through `LlmRequestSanitizer` with the connector's own keys, and is cut at 16 KiB. Long encoded data in an error message is removed.
- **Never in the way of a voice line** (`MediaRequestRecorder`): the row is written after the provider answered, and the result or exception is passed on unchanged. A write waits at most 200 ms for a lock and 500 ms in all, never reconnects, and uses a savepoint inside an open transaction. After a storage error, that process does not log media requests for a minute.
- **Not logged:** a line cancelled while it was made, and an image refused because the model was busy.
- The switch and retention are the settings above; `prune` and the periodic log trim cover both tables. A backup made without request logs leaves out both.

## Files in `log/`

The per-request files (`context_sent_to_llm.log`, `context_sent_to_llm_fast.log`, `output_from_llm.log`, `output_from_llm_fast.log`, `debugStream.log`) are **kept**. The database log does not replace them: they hold the raw streamed lines and the Server Logs page and the log trim read them. The database log adds structure, redaction, replay and retention; the files stay the unredacted debugging trail.

## Schema

Migration `Version20261120100000` (with its structure file in `schema-manifest.json`). The entity is `AbstractLlmRequestLog` / `LlmRequestLog` and the DAO is `LlmRequestLogDao` (`start`, `finish`, `find`, `recent`, `prune`). The media log is migration `Version20270225100000`, entity `AbstractMediaRequestLog` and DAO `MediaRequestLogDao`.
