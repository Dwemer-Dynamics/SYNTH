# api/v2: the v2 wire router (internal)

**Status: stays. It is not a second public HTTP version and `api/v1` does not replace it.**

`api/v2/` is the internal router behind the root `main.php` shim. `MainEntry::serve()` decodes and validates the wire event
once and asks `WireRouter` where it goes:

- **Native routes** (`WireRouter::route()`, also `synth_api_v2_route()` in `routes.php`) are dispatched by `Dispatcher`
  (`synth_api_v2_dispatch()` in `dispatch.php`, output through `ProtocolOutput`) before the legacy runtime loads.
- **Every other v2 event type** has a family (`WireRouter::family()`). `main.php` runs the legacy runtime
  (`pipeline.php` here) at global scope; once its request setup is done, `PipelineRouter::admit()` claims the
  request and sends the event to its family's manager. Only the `turn` family continues into the legacy dialogue pipeline.

| Native route | Wire events | Handled by |
| --- | --- | --- |
| `conversation` | `input_text` with `payload.intent = conversation` | `DialogueManager` through `Bootstrap` |
| `speech_receipt` | `speech_receipt` | `ReceiptManager` |
| `save_created` | `save_created` | `SessionManager`, `SaveState` |
| `location_catalog` | `location_catalog` | `LocationManager\LocationCatalog` |
| `narrator` | `narrator_command`, `narrator_turn`, `narrator_receipt` | `Narrator\PrivateNarratorManager` |
| `runtime_actor` | `runtime_actor_register`, `runtime_actor_retire`, `runtime_actor_sync` | `NpcRegistration\RuntimeActorService` |

| Family | Wire events | Handled by |
| --- | --- | --- |
| `session` | `init`, `context`, `activate`, `cancel`, `halt` | the claim, then `SessionManager\SessionEvents` |
| `control` | `control` | the claim, then `ContextManager\ControlEvent` |
| `social_task` | `social_task_request`, `social_task_progress` | `ActionsManager\SocialTaskEvents` |
| `diary` | `diary_request` | `Diary\DiaryRequestEvent` |
| `turn` | `input_text` (not `conversation`), `input_audio`, `trigger`, `profile_refresh`, `action_result` | `ListenerManager\TurnAdmission`, then the legacy dialogue pipeline |

## Relationship to `api/v1`

- `api/v1/<area>/` routes are thin adapters that include the root entry point (`main.php`) or call an
  `api/v1/GameEndpoints` class (`GameData`, `Transcription`, `VisualCapture`, `TtsStatus`). For the event routes (`dialogue/*`, `user/input`, `save/*`,
  `narrator/checkpoint`, `locations/save`) the work still reaches `api/v2/dispatch.php` through `main.php`, so v1
  *calls* v2; it does not duplicate it.
- The F4SE client posts to the root `main.php` (client `tests/fake_server` asserts `/main.php`) and does not call
  `/api/v1` yet. Removing or moving `api/v2` today would break live client traffic.
- `api/v2/*` files are not reachable over HTTP: `/api/v2/dispatch.php` answers 404 through the request boundary
  (`RequestBoundaryTest`).

## What still runs in the legacy pipeline (R05 status)

The router owns every v2 event type, and the claim and every state-only family run in managers. The `turn` family's
dialogue (profile choice, prompt assembly, the model call, actions, rechat, speech and TTS) is still
`pipeline.php` with `managers/ActionsManager/Native/functions.php`. It runs on request globals
throughout, so it moves to managers in later packages (R07 and after), one area at a time, behind
`TurnAdmission`. R07a moved the self-contained sections (input preparation, profile binding and loading, context
history, the system prompt, the outcome and the response emit) into manager classes that take a
`DialogueManager\TurnContext`; see [managers/DialogueManager/README.md](../../managers/DialogueManager/README.md). The
sections around the legacy files the pipeline includes at global scope stay in the pipeline. The request setup at
the top of the pipeline (settings, profile and narrator loading, the response buffer) stays there until then, which
is why `PipelineRouter` is called from the pipeline rather than from `MainEntry`.

## When it can go

`api/v2/dispatch.php` can be folded into managers behind `api/v1` handlers once (a) the client posts to the `api/v1`
routes, (b) each route's logic sits behind its manager (`ConversationManager`, `MessageHandler`, ...), and (c) the
dialogue pipeline above has moved. `main.php` is already a shim. Until then `WireRouter` is the single place that
decides native versus pipeline, and the `Synth\Api\V2\` PSR-4 mapping in `composer.json` stays.
