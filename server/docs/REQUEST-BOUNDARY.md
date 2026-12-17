# Request boundary

SYNTH answers the web by **deny by default**, as chevo does. `.htaccess` is the single list: a request that
matches no allowed rule goes to `index.php`, which answers 404 (the bare root redirects to `ui/`). `router.php`
(the `php -S` development server, `start-dev.ps1`) reads the same rules from `.htaccess`, so the two cannot
disagree. Both send `/` to `<base>/ui/`, the page the game client opens.

Unreachable from the web, and kept that way: `debug/` (deleted in R14; the prefix stays denied for older installs),
`bin/` (including `install-db.php`, moved here from `ui/cmd/`), `tools/`, `conf/`, `log/`, `workers/`,
`lib/`, `core/`, `managers/`, every other root script, every other `processor/` script, `data/` except the
media listed below, and the dashboard's include-only folders (`ui/tmpl`, `ui/lib` except the two Bootstrap files below, `ui/tmp`, `ui/data`).

Apache's `Require local` (`tools/apache/synth.conf`) still limits the client address, and
`lib/management_request_guard.php` still limits the Host and origin of every `ui/` script. The guard now
delegates to `Synth\Lib\LocalAccess` (loopback, forwarding headers, Host allowlist) and
`Synth\Lib\SameOriginRequest` (Origin, Referer and Sec-Fetch-Site evidence); `Synth\Lib\RequestBody` bounds a
body. The development router answers the dashboard to a direct loopback client only.

## Allowlist

| Path | Why |
| --- | --- |
| `index.php` | the front controller (root redirect, 404) |
| `main.php` | the game client's event endpoint (`/main.php`) |
| `itt.php` | the client's visual-context capture (`/itt.php`) |
| `diary_status.php` | the client's diary status poll |
| `tts_status.php` | the client's external TTS status poll (`?cache_key=`) |
| `vsx.php` | the client's voice sample upload |
| `media.php/media/<64 hex>` | GET, HEAD and PUT for media objects identified by lowercase SHA-256 |
| `POST media.php/filler/v1` | Single-use cached speech lookup. Other methods and extra path segments return 404. |
| `processor/npc_tts_play.php` | the client's external TTS play request |
| `health.php` | readiness probe used by the dashboard (system health, quickstart) and the launcher |
| `api/v1/**` -> `api/index.php` | the version one API, including the dashboard's `voice/preview.php` and `voice/samples.php` |
| `api/index.php/v1/**` | the same routes where mod_rewrite is off |
| `ui/` and `ui/<page>.php` | dashboard pages, except the include-only `ui/profile_loader.php` and `ui/nav.php` |
| `ui/core/<page>.php` | dashboard core pages (profiles, connectors, NPC master, API badges) |
| `ui/cmd/<script>.php` | dashboard actions (delete row, gallery tools, AI profile actions), except the include-only `ai_profile_generation_*` and the retired `install-db.php` |
| `ui/api/<script>.php` | dashboard JSON endpoints |
| `ui/addons/pmstt/index.html`, `pmstt_speech.php` | the push-to-talk add-on |
| `ui/tools/check_url.php`, `server_version.php` | URL check and version display used by the dashboard |
| `ui/tests/{itt-test,stt-test,tts-test}.php` | connector test frames opened from the ITT, STT and TTS connector pages |
| `ui/tests/vector-compact-chromadb.php`, `vector-delete-memory_summary.php` | the Memories page's confirmed POST actions |
| `ui/core/tests/{apikey_test,llmtest}.php` | the API key and LLM connector test buttons |
| `ui/{css,js,images,addons/pmstt}/**` static files | dashboard styles, scripts, images and fonts |
| `ui/lib/ui/bootstrap/bootstrap.min.css`, `bootstrap.bundle.min.js` | the bundled Bootstrap the connector test tools load (`ui/tmpl/tool_head.php`); nothing else in `ui/lib` |
| `soundcache/**.{wav,mp3,ogg}` | cached speech the dashboard plays (control panel, cache browser, previews) |
| `data/pictures/**` images | image gallery, Pip-Boy vision gallery and NPC portraits |
| `data/fonts/*.{ttf,otf,woff,woff2}` | the diary font |
| `ui/<page>` (extension-less) and `ui/assets/**` -> `ui/public/index.php` | the Slim/Twig dashboard (the rule just before the final one): only its routes answer, everything else is its 404 |

## Closed on purpose

- `gamedata.php` and `stt.php` were deleted (R06); the game client never called them. `/api/v1/npc/add` and
  `plugins/manifest` call `api/v1/GameEndpoints/GameData.php`; `speech/transcribe` and `narrator/transcribe` call
  `api/v1/GameEndpoints/Transcription.php`.
- `data/voices/` is no longer browsable. Voice samples are private; the "View Cache Directory" link is gone.
- `ui/cmd/install-db.php` moved to `bin/install-db.php` (command line only, as before). An installer outside
  this repository that still calls the old path must use the new one.
- `debug/` is gone (R14): `db_updates.php` was retired with the baseline migration, and the memory utility the
  middle-term worker runs on the command line is `workers/Memory/Native/util_memory_subsystem.php`.
- The `ui/tests` and `ui/core/tests` pages the dashboard opens stay, each by name. Any other file there is closed.

## Request bodies

`POST media.php/filler/v1` requires `PATH_INFO=/filler/v1` and exactly 64 lowercase hexadecimal bytes
as `application/octet-stream`. The key is the SHA-256 of the exact admitted request bytes. Only an eligible
protocol v2 turn with `dialogue.filler.v1` can issue a single-use ticket. A hit returns a binary SF01 packet.
Invalid bodies and misses return an empty 204. Flat and VR clients keep filler disabled.


`api/index.php` settles the declared `Content-Length` before a handler runs: missing answers 411, above the
limit 413, then reads are bounded through `Synth\Lib\RequestBody`.

| Route | Limit |
| --- | --- |
| `POST speech/transcribe` | 16 MiB recording plus 64 KiB multipart framing |
| `POST vision/describe` | 1 MiB (the event; the image goes to `media.php`) |
| `POST voice/preview.php`, `voice/samples.php`, `tts/voice-preview`, `tts/voice-sample`, `tts/voice-samples` | 4096 bytes |
| `POST tts/studio` | not limited here: it accepts an empty body and reads at most 1 KiB itself |

`vsx.php` (the voice sample upload, not routed through the API) applies the same check: 8 MiB plus 64 KiB.

## Slim/Twig dashboard

`ui/public/index.php` answers the bare `ui/`, the extension-less `ui/` paths and every retired classic `ui/*.php` URL
(302 from `ui/public/legacy-redirects.php`); only the connector test tools stay classic PHP. Its base
path is whatever precedes `/ui` in the request, so it also answers below the `/synth` alias. It requires
`lib/management_request_guard.php` first, and `Synth\Lib\Ui\ManagementGuardMiddleware` applies the same browser
rules to every Slim request again, because behind the development router `SCRIPT_FILENAME` can name the router
instead. Unsafe methods need the shared session form token (`csrf_token` field or `X-CSRF-Token` header). The
guard runs before routing, so an unknown path or method is refused before Slim says whether a route exists.
`/ui/assets/<path>` serves only files under `ui/assets` whose segments and extension match an allowlist and whose
`realpath` stays inside that folder. Unknown routes and wrong methods answer a plain 404 or 405 without a log
entry; other errors are logged and never displayed.

## Errors

No script turns `display_errors` on for a web request. Errors go to the log. `workers/Memory/Native/util_memory_subsystem.php`
is command line only and keeps its own setting.
