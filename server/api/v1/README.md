# SYNTH API v1 (`/api/v1/<route>`)

Entry shape of chevo: `api/index.php` -> `api/routes.php` -> `api/v1/<area>/`. Every handler is a thin
adapter. It checks that the request belongs to its route (the wire `type`), then includes the legacy root
entry point that already implements it, so the new surface and the old one answer the same way and share
every validation, size limit and rate limit. The plugin still posts to the root scripts; `protocol/` is
unchanged and the client does not call these routes yet.

| Route | Method | Delegates to | Accepted `type` |
| --- | --- | --- | --- |
| `health`, `health/{live,db,api-keys-configured,npcs-available,llm}` | GET | `health.php` (`?check=`) | n/a |
| settings/favorites | GET, POST | FavoriteSettings | Dashboard stars. POST requires management access, edit-api and JSON with expected, key and favorite. 512 bytes. Stale revisions return 409. |
| `settings/globals` | POST | `ConfigManager\NativeGlobals` (flat menu) | `settings.globals.v1` and negotiated `settings.globals.save.v1` with edit-api marker and management checks, direct local game request with a current context receipt, 1 KiB limit |
| `settings/star` | POST | `ConfigManager\NativeGlobals` (flat menu) | Read Common favorites with `settings.star.v1` or change one with `settings.star.save.v1`. Requires direct local management access, the edit-api marker, a current context receipt and the expected revision. 1 KiB limit. |
| `settings/profiles` | POST | `ConfigManager\NativeProfiles`, `NativeProfileEditor` and `NativeNpcEditor` (flat menu, [edit fixture](../../docs/PROTOCOL.md#flat-profiles-edit-fixture)) | `settings.profiles.v1`, [marked model selection](../../docs/PROTOCOL.md#flat-model-selection), the [marked profile editor](../../docs/PROTOCOL.md#flat-profile-editor) or the [marked NPC editor](../../docs/PROTOCOL.md#flat-npc-editor), direct local game request with a current context receipt; 1 KiB, profile editor saves 8 KiB, NPC editor saves 32 KiB |
| `settings/known` | POST | `ConfigManager\NativeKnown` (direct local game read) | `settings.known.page.v1` or `settings.known.detail.v1` and their v2 forms with an explicit profile selector, current context receipt, 1 KiB request, 32 KiB canonical JSON reply. Detail confirms a placement from the same page and pick. It grants no edits and does not establish current presence. |
| `bgl/page` | POST | `BglManager\BglPage` (read-only flat roster and history) | `bgl.page.v1`, direct local game request with a current context receipt, 1 KiB limit |
| `bgl/action` | POST | `BglManager\BglPageAction` (flat roster Run now, Remove and Enrol) | `bgl.action.v1`, direct local game request with a current context receipt, 1 KiB limit |
| `bgl/map` | POST | `BglManager\BglPageMap` (read-only flat Map tab) | `bgl.map.v1`, direct local game request with a current context receipt, 1 KiB limit, reply under 256 KiB |
| `narrator/native` | POST | `Narrator\NativeNarratorEditor` (flat chat [Narrator tab](../../docs/PROTOCOL.md#flat-chat-narrator-tab)) | `narrator.library.v1` read or `narrator.library.save.v1` save through `PrivateNarratorLibrary`, direct local game request with a current context receipt; a save also needs `X-Synth-Request: edit-api`; 48 KiB limit, reply under 256 KiB |
| `context/event` | POST | `main.php` | `context` |
| `context/history` | POST | `SaveState\HistoryRead` (read-only) | `history.read`; each line has its `id`, `speaker` and `deletable`, and the answer the target's `mood`; body limit 1 KiB; 409 when the session is not the active load |
| `context/history-delete` | POST | `SaveState\HistoryDelete` | `history.delete` with 1 to 50 `event_ids`; only lines of the active load no other row references; body limit 1 KiB; 409 when the session is not the active load |
| `diary/page` | POST | DiaryPage | Direct local JSON up to 1 KiB. Reads in the latest acknowledged save context. `diary.page`: one Player or Narrator entry, cursor zero opens the newest. `diary.diarists`: NPCs with visible journals, entry counts and latest dates. `diary.book`: ten Player, Narrator or NPC entries from an offset, newest first. `diary.portrait`: a diarist's saved NPC portrait thumbnail. Schema `protocol/v2/schemas/diary-page.schema.json`. No grant or write. |
| `dialogue/suggestions` | POST | Conversation / AutoChatSuggestions | Direct local chat.suggestions.v1, 4 KiB. One explicit player model call for two drafts on the latest idle flat Auto Chat target. Echoes the context, actor, opening and request. No turn or history write. |
| `dialogue/scene-note` | POST | `ContextManager\SceneNote` | `scene.note.read`, `scene.note.save` (`text`, 1 to 500 characters) or `scene.note.clear` with direct local JSON up to 4 KiB including generation and context_request_id. Requires the latest acknowledged context in the active load. |
| `spectator/sync` | POST | `ContextManager\Spectator` (`SpectatorPolicy`) | `synth.spectator.sync.v1` up to 1 KiB with the init's binding in `X-SYNTH-Binding`; answers `synth.spectator.state.v1`; 409 when the binding, generation or epoch no longer holds (protocol/v2/README.md "Spectator policy sync") |
| `dialogue/request` | POST | `main.php` | `activate`, `trigger`, `diary_request`, `action_result`, `social_task_request`, `social_task_progress`, `halt` |
| `dialogue/spoken` | POST | `main.php` | `speech_receipt` |
| `dialogue/cancel` | POST | `main.php` | `cancel` |
| `dialogue/observe` | POST | `main.php` | `context` with `payload.observed_dialogue` (first-observed vanilla lines) |
| `user/input` | POST | `main.php` | `input_text`, `input_audio` |
| `save/loaded` | POST | `main.php` | `init` |
| `save/created` | POST | `main.php` | `save_created` |
| `narrator/checkpoint` | POST | `main.php` | `narrator_command`, `narrator_receipt` |
| `narrator/transcribe` | POST | `GameEndpoints\Transcription` | multipart like `speech/transcribe`, same recording limit, `Cache-Control: no-store` |
| `locations/save` | POST | `main.php` | `location_catalog` |
| `readables/read` | POST | `main.php` | `context` with `payload.reading_event` |
| `npc/add` | POST | `GameEndpoints\GameData` (the former `gamedata.php`) | `actor_profile` |
| `npc/view` | POST | `CharacterManager\NpcViewRead` (read-only, over the NPC DAOs) | `npc.view.read`; body limit 1 KiB |
| `npc/silent-line` | POST | `api/v1/npc/silent-line.php` (`Conversation\SilentLineVoice`) | none; the active session and generation (409 otherwise). `synth.npc_voice.silent_line.v1` answers 200 `audio/wav`, or `disabled`, `skipped` or `failed` (`synth.npc_voice.silent_line.result.v1`). On needs SILENT_LINES_VOICE; body limit 4 KiB |
| `plugins/manifest` | POST | `GameEndpoints\GameData` | `loaded_plugins` |
| `speech/transcribe` | POST | `GameEndpoints\Transcription` (the former `stt.php`) | multipart, validated by the endpoint |
| `vision/describe` | POST | `GameEndpoints\VisualCapture` (the `itt.php` endpoint) | JSON, validated by the endpoint |
| `messages/<id>` | GET | `tts_status.php` (`cache_key`) | n/a |
| `tts/studio` | POST | `ui/api/player_tts_preview.php` | none; management guard and dashboard token |
| `tts/voice-preview` | POST | `voice/preview.php` | none; management guard and dashboard token |
| `tts/voice-samples` | POST | `voice/samples.php` | none; management guard and dashboard token |
| `tts/voice-sample` | POST | `voice/samples.php` with `voice_id` or `npc_id` required | none; management guard and dashboard token |
| `edit/memory-edits` | GET, HEAD, POST | `api/v1/editing/memory-edits.php` (`MemoryEditor`, `MemorySync`) | none; loopback peer, management guard, POST needs `X-Synth-Request: memory-admin` |
| `edit/npc/{id}/settings` | GET | `api/v1/editing/npc-settings.php` | Read `settings.diary_overrides` for the two NPC choices and their saved revisions. A null snapshot disables this edit. |
| `edit/npc/{id}` | PATCH | `api/v1/editing/index.php` | For diary edits send only `expected_revision`, `expected_profile_id`, `expected_profile_revision` and `diary_overrides`. Use null for both profile witnesses when unassigned. Supply one or both of `auto_diary_enabled` and `auto_diary_wait_enabled` as `inherit`, `on` or `off`. Requires the edit guard. A successful reply includes `changed` and `diary_overrides`. Reload after a conflict. |
| `edit/npc-schedules/{pt}/{npc}`, `/{sleep\|work\|meet}`, `/{sleep\|work\|meet\|all}`, `/places` | GET, HEAD; PUT; DELETE; POST | `api/v1/editing/npc-schedules.php` (`NpcTaskManager\ScheduleEditor`) | management guard; writes also need local access and `X-Synth-Request: edit-api`; PUT `{from_hour, to_hour, place?, day?}` and POST `{name, location_id}` at most 4 KiB; 409 carries the refusal `code` (`overlap` adds `conflict_activity`); no-store |
| `edit/npc-tasks/{pt}/{npc}`, `/{id}`, `/{id}/done` | GET, HEAD, POST; PATCH, DELETE; POST | `api/v1/editing/npc-tasks.php` (`NpcTaskManager`, authored tasks) | management guard; writes also need local access and `X-Synth-Request: edit-api`; POST `{kind, text, due_hours?}`, PATCH adds `expected_revision`, DELETE and done take `{expected_revision}`, at most 4 KiB; 409 `full`, `no_clock` or `stale_revision`; no-store |
| `diary/wait-consent`, `/grant`, `/revoke` | POST | `api/v1/diary/wait-consent.php` (`Synth\Managers\Diary\DiaryConsent`) | none; loopback peer, management guard, `X-Synth-Request: wait-consent`; a grant needs `consent: true` and the reviewed `consent_fingerprint` |
| `edit/context-event/{rowid}/private-thought?playthrough_id=` | GET | `api/v1/editing/private-thought.php` (`Synth\Managers\PrivateThoughts\PrivateThoughts`) | none; loopback peer and management guard (403 first), then 404 unknown row, 405 other methods, 400 unless exactly one `playthrough_id`; no-store |
| `locations/catalog?q=&worldspace=&region=&tag=&state=&playthrough=&limit=&offset=`, `locations/catalog/{location_id}?playthrough=` | GET, HEAD | `api/v1/locations/catalog.php` (`LocationManager\LocationBrowser`) | none; management guard, read-only, no-store; unknown query names answer 400 |
| `edit/action-catalog`, `edit/action-catalog/actor?name=&scope=npc\|follower\|narrator` | GET, HEAD | `api/v1/editing/action-catalog.php` (`Synth\Managers\ActionsManager\ActionCatalog`) | none; management guard, read-only, no-store; unknown query names answer 400 |
| `edit/interact-compositions`, `/{id}`, `/{id}/reset`, `/batch` | GET, HEAD; GET, HEAD, PUT; POST; POST | `api/v1/editing/interact-compositions.php` (`InteractManager\InteractCompositionEditor`) | management guard; writes also need local access and `X-Synth-Request: edit-api`; PUT `{expected_revision, set, clear}`, reset `{expected_revision}`, batch `{changes}` (all or none), at most 64 KiB; a 409 carries the recipe as it stands; no-store |
| `control/request-log-purposes`, `control/cost-breakdown?period=day\|week&date=`, `control/response-queue?limit=`, `control/worldknowledge-audit?status=&matched=&limit=&offset=`, `control/cache` | GET, HEAD | `api/v1/control/reads.php` (`LlmRequestLog`, `ResponseLog`, `WorldknowledgeAudit`; the cache folders) | none; management guard, read-only, no-store; unknown query names answer 400 |
| `control/server-logs?view=sources`, `control/server-logs?sources=&levels=&q=&request=&since=&limit=&cursor=\|after=`, `control/server-logs/assist` | GET, HEAD; assist also POST | `api/v1/control/server-logs.php` (`managers/ServerLogs`) | none; management guard, no-store, redacted log text; the assist POST (Diagnose, the only model call) also needs a local client, `X-Synth-Request: diagnose` and a JSON body of at most 64 KiB |
| `home/mods` | GET, HEAD | `api/v1/home/locations.php` (`Plugins`) | Management access. All shared plugin records, including older entries. Optional `limit` (1–50, default 50) and `offset` (default 0). |
| `home/locations` | GET, HEAD | `api/v1/home/locations.php` (`LocationLegacy`) | Management access. Shared legacy records only. Optional `limit` (1–50, default 50) and `offset` (default 0). IDs are decimal strings when present. |
| `home/dialogue-words` | GET, HEAD | `api/v1/home/dialogue-words.php` | Management access. Top 100 words from up to 10,000 recent public player dialogue lines in the loaded save. No query options. |
| `home/stats` | GET, HEAD | `api/v1/home/summary.php` (`StoredStats`) | Management access. Shared counters only. Missing entries are null, stored zeroes are numeric. No query options. |
| `home/summary`, `player/summary` | GET, HEAD | `api/v1/home/summary.php` (`ContextEvent`, `Quest`, `LocationLegacy`, `Plugins`, `AuditRequest`, `DiaryResult`, `ConfigManager` player scope) | none; management guard, read-only, no-store; any query option answers 400 |
| `player/menu-voice` | POST | `api/v1/player/menu-voice.php` (`ConfigManager`, `TtsStudio/Native/player_tts.php`) | none; the active session and generation (409 otherwise). `synth.player_voice.menu_line.v1`: a probe answers `enabled` (with `skip_goodbye`) or `disabled`; a line answers 200 `audio/wav`, or `disabled`, `skipped` or `failed` (`synth.player_voice.menu_line.result.v1`). On needs PLAYER_TTS, PLAYER_MENU_VOICE and a player Voice Service. |
| `player/background` | PATCH | `api/v1/player/background.php` (`ConfigManager::savePlayerBackground`) | Local access, management guard and `X-Synth-Request: edit-api`. Send changed fields plus `expected_revisions` with exactly their tokens from the `revisions` map in `player/summary`. Supports appearance, bio and speech_style (up to 20000 characters each), bio_known_by_all, diary_enabled, auto_diary_enabled and auto_diary_wait_enabled (booleans), and editable `tts_*` voice strings. A stale field rejects the entire edit with 409. Success returns `saved` keys, stored `values` and fresh `revisions`. |
| `prompts`, `prompts/{prompt_key}` | GET, HEAD; PATCH | `api/v1/prompts/texts.php` (`PromptManager\PromptTexts`) | list: management guard, read-only, no-store; PATCH `{"custom_prompt": text \| null}` (null or blank clears it, 65536 characters at most): local access, management guard, `X-Synth-Request: edit-api`; 404 unknown prompt; any query option answers 400 |
| `mcp` | POST | `api/v1/mcp.php` (`Synth\Managers\McpAdapter`), answered before the extension hooks | JSON-RPC 2.0, one message, at most 64 KiB; 404 unless `bin/mcp-access.php` switched it on; direct loopback caller only, cross-site pages refused ([docs/MCP-ADAPTER.md](../../docs/MCP-ADAPTER.md)) |
| `edit`, `edit/...` | GET, HEAD, PATCH | `api/v1/editing/index.php` | For config settings. See the separate profile routes below. Management guard applies. |
| `edit/profile`, `edit/profile/{id}` | GET | `EntityEditor` | Each list item and individual record includes a read-only `revision`. Keep it with that snapshot. |
| `edit/profile/{id}?expected_revision=<revision>` | PATCH | `EntityEditor` | Required for every change, including a label alone or whole metadata. Send changed columns in the JSON body. Use local access, the management guard and `X-Synth-Request: edit-api`. Missing or malformed revision returns 400. A stale revision returns 409 `stale_revision` without saving. Reconcile with a fresh read before retrying. Success returns the updated item with its new revision. |
| `edit/{llm,tts,stt,itt}-connector/{id}/key` | PUT | `ConnectorKeyBinding` | `{"key": "shared:<uuid>" \| "local:<id>" \| null}`; local access, management guard, `X-Synth-Request: edit-api`; a global key is share-locked while the reference is written |
| `edit/profile/{id}/default` | PUT | `ProfileDefaults` | `{"role": "npc" \| "narrator"}` moves that default flag in one locked step and returns the selected profile. Refresh the former default too because its revision changes. Requires local access, the management guard and `X-Synth-Request: edit-api`. Deleting either default profile answers 409 `default_profile`. JSON columns return secret-named keys as `""` and keep the stored value when a write leaves them out or sends `""` |
| `edit/worldknowledge-library`, `edit/worldknowledge-library/{entry_id}/remove`, `/recover` | POST | `api/v1/editing/worldknowledge-library.php` (`WorldKnowledgeManager\WorldKnowledgeLibrary`) | save `{origin?, topic, aliases, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category}`, `{}` for remove/recover; local access, management guard, `X-Synth-Request: edit-api`, 256 KiB body; stock articles never change |
| `control/worldknowledge-play` | GET, HEAD | `api/v1/control/reads.php` | Current load only. Search with `q`, page with `limit` and `offset`. Views are world, people, facts and rumors. Facts and rumors accept state, severity and origin filters. |
| `edit/worldknowledge/rumor`, `edit/worldknowledge/rumor/{fact_id}/extend` | POST | `api/v1/editing/worldknowledge-rumor.php` (`WorldKnowledgeManager\GameplayLearning`) | plant `{where, text, lifetime_days?, playthrough?}` (a place or `everywhere`, at most 300 characters, 1 to 365 game days, default 7), extend `{days, playthrough?}` (1 to 365, once per fact and game day, supplied playthrough must match); the sole active load; local access, management guard, `X-Synth-Request: edit-api`, 16 KiB body |
| `roleplay/event-types`, `roleplay/adventure[?day=N]`, `roleplay/diaries[?npc=]`, `roleplay/pipvision` | GET, HEAD | `api/v1/roleplay/reads.php` (`ContextEvent`, `ContextManager\AdventureJournal`, `MemoryManager\DiaryBook`, `VisualContext\PipVisionGallery`) | none; management guard, read-only, no-store; unknown query names answer 400 |
| `edit/event-edits` | GET, HEAD, POST | `api/v1/editing/event-edits.php` (`ContextManager\EventLogEdits`) | GET: the deletes of the last 30 days. Undoable deletes report diary-linked rows kept in `protected`. The Event Log requests `portraits=1` on the context-event list for scene-matched local picture references; POST `{"action": "delete", "ids": [...]}` (1 to 200), `{"action": "delete", "latest": 5\|10\|20\|50\|100}` or `{"action": "undo", "removal_id": n}`; loopback peer, management guard, POST needs `X-Synth-Request: edit-api`; 404 unknown delete, 409 already undone or older than 30 days |
| `roleplay/responses?limit=&offset=&q=&rated=`, `roleplay/responses/summary`, `roleplay/responses/{rowid}` | GET, HEAD | `api/v1/roleplay/responses.php` (`DialogueManager\ReplyReview`) | none; management guard, read-only, no-store; unknown query names answer 400 |
| `roleplay/responses/{rowid}/explain` | POST | same | `{"question"?}` (1000 characters at most); the only provider call (Summaries connector), one at a time; local client, management guard, `X-Synth-Request: explain`; 409 `no_connector` or `busy` |
| `edit/reply-ratings/{rowid}` | PUT, DELETE | same | PUT `{"score": 1-5, "note"?}` (2000 characters at most); loopback peer, management guard, `X-Synth-Request: edit-api`; 404 unknown reply or no rating to delete |
| `edit/gesture-variants/enabled` | PATCH | `api/v1/editing/gesture-variants.php` (`GestureCatalog::setEnabled`) | `{"key", "enabled"}`; the Animations page's switches: `{ok, key, enabled, chosen}`, where `chosen` is false once the value is stock again; management guard, `X-Synth-Request: edit-api`; `custom:<id>` switches an imported one; 404 for an unknown gesture |
| `edit/gesture-variants/packs` | POST | `api/v1/editing/gesture-variants.php` (`GesturePack::transfer`) | `{"action", "value"}`; imported gestures: `preview` and `import` take CSV text (64 KiB), `preset` a shipped file, `export` and `remove` a plugin name; same guard; 503 when no running flat game can check the rows; an import writes all rows or none |
| `edit/llm-request-log/{id}/replay` | POST | `api/v1/editing/llm-request-replay.php` (`LlmRequestReplayer`) | `{"csrf_token", "connector_id"}`; Request Logs' Compare: one provider call to that connector, logged only as a new row with `replay_of_id` (never queued, voiced or written to history); local access, management guard, `X-Synth-Request: edit-api`, session token; 409 `not_replayable` (no or cut provider body, a replay, 12 replays already, an action call on a stateful driver) or `connector_unusable`; 429 `busy` |
| `edit/llm-request-log/{id}/comparison` | GET, HEAD | same | none; the original and its replays, oldest first (a replay's id answers for its original); management guard, read-only, no-store |
| `edit/pipvision/{id}` | PATCH, DELETE | `api/v1/editing/pipvision.php` (`VisualContext\PipVisionGallery`) | PATCH `{"description"?, "locked"?, "active"?}` (a native capture's description answers 400); loopback peer, management guard, `X-Synth-Request: edit-api`; 404 unknown capture |
| `extensions` | GET, HEAD | `ExtensionManager` | `?fields=summary` returns `{ok, plugins, extensions}`; `?fields=sync` returns `{ok, plugins, status, settings}` (non-secret effective settings); default returns `{ok, extensions}` |
| `extensions/scan` | POST | `ExtensionManager` | `SameOriginRequest::checkMarker` (`X-Synth-Request: plugins`, JSON, same-origin Host+Origin/Referer) |
| `extensions/{id}/enable`, `extensions/{id}/disable` | POST | `ExtensionManager` | id must be in the registry; `SameOriginRequest::checkMarker` (`plugins` or `edit-api`); publishes best-effort `extensions.settings_changed` wake hint |
| `extensions/{id}/settings?for=web\|game` | GET, HEAD, PATCH | `ExtensionManager`, `ExtensionSettings` | bypasses extension hooks in `api/index.php`; GET returns `{ok, plugin, sections, connectors}`; PATCH (`X-Synth-Request: plugins`, 64 KiB JSON object, `null` resets/clears) saves atomically (400 `{ok, error, fields}` on error, 200 form + `changed`) and emits `plugin.settings.changed` + `extensions.settings_changed` wake hint |

A known route with another method answers 405 with `Allow`; an unknown route answers 404; a request of another
route's type answers 422 `route_type_mismatch`. Errors use the legacy `synth.error.response.v1` envelope with
generic text.

## Game endpoints (`api/v1/GameEndpoints/`)

The game plugin calls fixed root URLs, so those stay as permanent shims of a few lines (R06). Each shim loads the
autoloader and calls one `Synth\Api\V1\GameEndpoints` class, which holds the endpoint's request checks, status codes,
headers and bodies exactly as the root script had them; the domain work sits in a manager.

| Root URL | Class | Manager |
| --- | --- | --- |
| `diary_status.php` | `DiaryStatus` | MemoryManager (`synth_diary_request_status()`) |
| `tts_status.php` (and the cache-key form of `messages/<id>`) | `TtsStatus` | `TtsStudio\TtsStatusRead` |
| `media.php/media/<sha256>` | `Media` | `MessageHandler\MediaObjects` |
| `POST media.php/filler/v1` | `Media` | `CharacterManager\FillerMedia` |
| `processor/npc_tts_play.php` | `NpcTtsPlay` | MessageHandler and TtsStudio (`synth_protocol_bind_trigger_context()`, `synth_tts_generate_for_response()`) |
| `vsx.php` | `VoiceSample` | `TtsStudio\VoiceSampleImport` |
| `itt.php` (and `vision/describe`) | `VisualCapture` | `VisualContext\CaptureProcessor` |
| none: `speech/transcribe` and `narrator/transcribe` only (`stt.php` was deleted) | `Transcription` | `SpeechManager\Transcription` |
| none: `npc/add` and `plugins/manifest` only (`gamedata.php` was deleted) | `GameData` | `ListenerManager\GameDataRecords` (handlers in `Native/game_data_records.php`) |

Classes ported from a root script without `declare(strict_types=1)` keep coercive typing, so every call behaves as it did.

Serving: the `.htaccess` rewrite sends `/api/v1/*` that is not a real script (for example
`api/v1/voice/*.php`) to `api/index.php`; `router.php` does the same for the development server; without
rewriting, `/api/index.php/v1/<route>` works.

Tests: `tests/Api/ApiV1RoutesTest.php` sends the same probe to the legacy script and the new route and
requires the same answer.

See [api/v2/README.md](../v2/README.md) for the internal native-dispatch layer behind `main.php`.

TODO (separate PRs): the generic edit API (`edit`), and moving each
handler's logic behind a manager as its domain moves (see `docs/CHEVO-PARITY.md`).

### Player portrait

GET player/summary includes portrait_scope, an opaque token for one session, generation and
playthrough, or null without a stable load. Player requires a matching portrait.scope on
every gallery reply. Missing tokens leave the background editor available.

GET player/portrait returns the sole active load's selection and up to 100 completed
PipVision pictures with matching stored context, pinned first. Without a unique loaded
player the portrait is null. PATCH uses the edit gate and requires the returned
revision plus selected (a gallery row ID as a decimal string, or null for reset).
A load change, stale choice or unavailable row returns 409. Removal clears the pin.
The selection is display-only. It never changes appearance text, NPC sight or gallery flags.
