# SYNTH protocol v2

## Dialogue facial expressions and action feedback (additive)

Two optional, backwards-compatible fields may appear on `synth.response.line.v2` `dialogue` lines for both flat and
VR runtimes. Older servers that omit them remain completely compatible.

- **`payload.expression`**: Optional server-resolved facial expression object with required `emotion` (`happy`,
  `sad`, `angry`, `fearful`, `surprised`, `puzzled`, `disgusted`, `neutral`), `strength` (`0..1`), and
  `clear_on_end` (`boolean`), plus optional `name` (game expression label) and `intensity` (`0..1`). When
  `clear_on_end` is true, the flat client holds the resolved expression for `[Audio] ExpressionHoldSeconds`
  (default 5 seconds; 0 releases immediately) after the line finishes, then fully closes the mouth.
- **`payload.action_feedback` & `payload.action_feedback_item`**: Optional fixed HUD notice code (`unclear`,
  `unavailable`, or `item_missing`) shown when the closing dialogue line finishes (`spoken` or `text_complete`).
  `action_feedback_item` is allowed only when `action_feedback` is `"item_missing"` and is bounded to at most 40
  bytes of plain item-name characters (re-validated client-side so untrusted model text is never displayed).

## Musician performance

`music.performance.v1` is an additive v2 capability for both flat and VR clients. Protocol v1 and older v2 clients
that omit it remain unchanged.

- **Advertisement and optional mirror.** Both flat and VR clients list `music.performance.v1` in `capabilities` on
  `init` and bound dialogue turns. The server may mirror `music_performance: true` in `response_start` or an accepted
  `init` status payload.
- **Live performer role.** When `music.performance.v1` is present on a bound v2 `input_text`, `input_audio`, or
  `bored` / `rechat` `trigger` event (`context_sequence >= 1`), `payload.performer_role` may be `"musician"` or
  `"other"`. Events without `music.performance.v1` or unsupported trigger kinds must omit `performer_role`.
- **Song response lines.** On bound v2 `dialogue` response lines, the server may mark spoken introductions with
  `payload.music_song_intro: true` and the sung performance line with `payload.music_song: true` alongside required
  `payload.speech` audio media. Song lines play full WAV duration without silence trimming, engage background music
  ducking, disable speculative Rechat overlap cuts, and discard rather than downgrade to silent text if audio fails.

## Player dialogue-menu voice (2026-12-22)

Voice My Dialogue Choices, flat only. `POST /api/v1/player/menu-voice` takes `synth.player_voice.menu_line.v1`
(`schemas/player-menu-voice.schema.json`, `fixtures/notify/valid/player-menu-voice-*.json`). No capability is
negotiated; the session and generation must be the active ones (409 otherwise).

- `kind: probe`, sent when the dialogue menu opens, at most every 30 seconds: the JSON answer
  `synth.player_voice.menu_line.result.v1` (`schemas/player-menu-voice-result.schema.json`) is `enabled` with
  `skip_goodbye`, or `disabled`. On needs Speak My Lines (`PLAYER_TTS`), Voice My Dialogue Choices (`PLAYER_MENU_VOICE`)
  and a player Voice Service. Until a probe answers `enabled` the client mutes and plays nothing.
- `kind: line`, with `info_form_id` (the player's INFO as 8 upper-case hex digits), `text` (the words on screen, 1 to
  1000 bytes, no control characters) and `goodbye`: the client mutes Fallout's stock voice of that line while it is on
  screen and the server speaks the same words with the player's voice. The answer is 200 `audio/wav`, or the JSON result
  with `disabled`, `skipped` (a goodbye line while `PLAYER_MENU_VOICE_SKIP_GOODBYE` is on) or `failed`. The client
  drops a voice that arrives after an NPC line started or after 12 seconds.

Fallout keeps its own dialogue timing: the NPC is not held, so it may answer over a long voiced line.

## Settlements (2026-12-24)

`context.settlements.v1` is an additive v2 capability for flat and VR clients; `action.send_to_settlement` is flat only.
Both are listed only to a server that advertised `capabilities_max` 256.

- **Grant.** An accepted init that lists `context.settlements.v1` receives `settlements: true` in its status.
- **Context.** A granted client may add `payload.settlements` to a context: `owned` (up to 64 `{name, location_ref}`, the
  settlements whose workbench has `WorkshopPlayerOwnership`) and, while the player's location or a parent of it is one of
  them, `current` with `population`, `happiness` (0 to 100), `food`, `water`, `defense` and `beds`. A context without the
  capability must not carry it.
- **Send To Settlement.** A bound flat v2 action line `send_to_settlement` with capability `action.send_to_settlement`, no
  target and exactly `location`, `location_form_id` and `location_origin_plugin` of one owned settlement. The game moves the
  NPC the vanilla way (WorkshopParent) and reports `synth.action.result.v1`; refusals begin with `not_a_settlement`,
  `not_owned`, `already_there`, `not_a_settler`, `not_movable` or `blocked`.

## Persistent manual NPC deactivation

`agents.deactivate.v1` is an additive v2 capability for both flat and VR clients. Protocol v1 and older v2 clients
that omit it remain unchanged.

- **Grant.** An accepted v2 init that lists `agents.deactivate.v1` receives `agents_deactivate: true` in its status.
- **Deactivate.** A granted client sends a bound v2 `activate` event (`context_sequence >= 1`) with
  `payload.source` set to `"manual_off"`. The server marks `core_actor_activation.state = 'inactive'` for the
  session and generation and, for registered NPCs, stores `metadata['activation'] = {"active": false, "reason": "manual_off"}`
  on `public.core_npc` under row lock. Unregistered actors stay deactivated for the current session and generation.
- **Refusal and reactivation.** Automatic activation (`source: "automatic"`), ambient exchanges (`bored`), and
  Rechat selection refuse any manually deactivated actor. Only a manual activation (`source: "manual"`) clears
  `manual_off` and restores `'active'`.
- **Playthrough sync.** After `context` binds `playthrough_id`, every `context_accepted` status for a session that
  listed `agents.deactivate.v1` carries `deactivated_actors`: up to 256 canonical actor identities currently
  manually deactivated for that playthrough or session. Until the first `context_accepted` sync completes after a
  load or reconnect, the client suppresses automatic activation and ambient exchanges.

## Barter quantity observation

For one vendor, scoped `actors.positions` may include `barter: "quantity"` alongside
`merchant_generation`, `session_id`, `request_id` and `playthrough_id`. Success requires a single
loaded living vendor and top-level `barter_quote` with `side` (vendor sells or player sells),
zero-based list `index`, display `name`, selected `count` and displayed `total_caps`.
The flat client reads the open quantity dialog only. No stock, persistent item identity, guaranteed
future price or completed transaction is implied. Failures and unsupported clients yield no quote.

For direct trade questions, the same scope accepts `barter: "recent"` on flat. The last verified
quantity display includes an integer `age_ms` from 0 to 29999. Reject a quote if its age plus
lookup time reaches 30 seconds, or if the vendor or load changes. Treat the result as a past
display only. Older clients may reject this mode and dialogue continues without a quote.

For a focused unit price, `barter: "selection"` uses the recent quote shape with `count` equal to
one. The price comes from the flat barter menu for its selected list index and direction while
the quantity dialog is closed. The same age and owner checks apply. A missing selection can
still leave an independent popup observation available within the request deadline.

For stock and previous prices, `barter: "history"` returns `barter_history` in the same scope.
It holds zero to four distinct recent displays, newest first, each with its own required `age_ms`.
The one living vendor row may also include the usual `merchant_stacks` sample. Missing stacks
mean unknown stock. Never join by label, infer a paid price or use a popup as a transfer identity.
Only an explicit `invalid_params` may trigger a fresh `recent` request within the original deadline.

## Paired chat menu routes

A flat v2 client may list `menu.profile_scene.v1`. Only an accepted init with that listing returns
`paired_menu_routes: true` in its status. This advertises both POST contracts under `/api/v1/dialogue/`
(`profile` and `scene-note`). Older servers ignore the listing. Missing or false means unavailable.
The grant belongs to that session and generation and expires on cancellation, halt or replacement.
It conveys no permission to edit and says nothing about transport routing. Check direct transport
eligibility and current context independently before using either route.

Flat Global Settings requires the paired grant, `control.menu` and the latest completed player context.
Only a successful matching reply acknowledges this explicit read. No capability or init field is added.
A missing route, stale owner or malformed reply leaves the panel unavailable. Never retry via a proxy.
Direct POST `/api/v1/settings/globals` reads a fixed snapshot. Send only `type=settings.globals.v1`,
`session_id`, `playthrough_id`, `generation`, `context_request_id`, `context_sequence`, `opening`
and `request_id`. A success echoes those fields with `ok=true`, `values` and `revision` (SHA-256
of the ordered JSON values). `values` holds the eight boolean Background Life switches, then these
global Chat and Context settings in this order, with the web Settings page keys and ranges:
RECHAT_MODE (tight, conversational, group or random), ENFORCE_STRICT_RECHAT_RESPONSE,
COMPACT_NPC_CONTEXT_HISTORY, SHORT_TERM_MEMORY_IN_COMPACT_CHAT, PROMPT_HEAD_MARKDOWN_ENABLED,
RPG_COMMENTS_PARTY_CHANCE (0-100), GROUND_ITEMS_DESCRIPTIONS_ONLY, INVENTORY_ITEMS_DESCRIPTIONS_ONLY,
ITEM_AUTO_DESCRIPTIONS_ENABLED, ITEM_AUTO_DESCRIPTIONS_PER_HOUR (1-120), HIDE_AMBIENT_COMBAT,
POWER_AWARENESS_ENABLED, CONDITION_CONTEXT_ENABLED, NPC_PERCEPTION_ENABLED, PROMPT_TIMESTAMP,
NPC_DRUNK_ENABLED, NPC_DRUNK_DRINKS (1-20), NPC_DRUNK_WINDOW_HOURS (1-24),
NPC_DRUNK_DURATION_HOURS (1-24), NPC_DRUNK_VOICE, NPC_DRUNK_STUMBLE and SHORTER_NEARBY_ITEM_LIST.
Unranged settings are
booleans. An unset boolean is false, a stored number outside its range is clamped and an unknown
choice reads as the default. The revision identifies the displayed values only. Plain reads grant no edits.

The direct flat host may send `X-SYNTH-Globals-Favorites: positions-v1` on this route.
Only a successful `settings.globals.v1` read with that exact preference may add `favorites`.
It is a string of zero to eight distinct ASCII digits 1 through 8 in dashboard preference
order. Positions use the one-based switch order below. An empty string means no visible
favorites. Omission means unavailable, including older peers. Reject malformed positions.
No extra grant, retry, request member, preference revision or write authority is involved.
Switch saves ignore the header and never include this field. Keep the projection scoped
to the accepted read and discard it when its owner retires.

The direct flat host requests edit negotiation with X-Synth-Request: edit-api on this route and on direct Common operations.
The server requires the native direct-local gate, management access, same-origin checks, all eight
editable definitions and the latest completed flat init. A matching response can then add "edit",
a 64-character lowercase hex comparison revision bound to that load, publication, opening, stored
row versions, presence and values. Neither this revision nor the marker authenticates the caller.
Keep it in the host. Missing acknowledgement leaves the switches read-only.

Save once against that receipt with the same POST, marker and owner fields, a fresh request_id,
type=settings.globals.save.v1, expected (the acknowledged edit revision) and switches, the complete
draft code: eight ASCII digits, 0 off or 1 on, in this BGL_ order: ENABLED, AUTO_ENROLL, ENCOUNTERS,
LIFE_ENABLED, LIFE_LETTERS, CONVERSATIONS, DRIVE, ECONOMY; then, for each Chat and Context setting
in the order above, ":" and one token: 0 or 1 for a boolean, the whole number for a range, or the
zero-based option index for RECHAT_MODE. Tokens are 0 or 1 to 3 digits without a leading zero and
must be in range. No other fields. Limits are 1024 request and 4096 response bytes.
Under lock recheck the owner and revision and store changed values only, through the same
validation as the web Settings page. Success echoes the eight
owner fields including the save type plus ok, values, revision and a fresh edit revision. Accept
only exact desired values. On failure or lost acknowledgement discard and refresh before retrying.
No new init grants, VR access, profile data, client-selected keys or credentials.

Portrait reads also require the flat client to list `menu.portrait.v1` and receive `menu_portraits: true`.

The opt-in flat client posts `profile.portrait.missing` to `dialogue/profile` with the same
correlation and placed-actor fields as `profile.portrait.read`. Only a matching successful echo
with `data.missing` equal to boolean true permits automatic upload. Missing support, a null
thumbnail or a failed read grants nothing. A v2 `npc_portrait` capture may include
`only_if_missing: true` on flat only. The server checks both portrait fields under the NPC row
lock and reports HTTP 409 `portrait_exists` if another selection won. Manual captures omit the
field and keep replacement behavior.
Both handlers verify the stored session listing under the current context lock.

A flat v2 client can offer `synth.isolated_render.v1` alongside `media.image.upload`,
`visual_context.capture` and `visual_context.portrait`. Only an accepted init with
`isolated_render: true` permits a manual `npc_portrait` with `perspective: "isolated"`.
The client supplies one 512 by 768 JPEG up to 2 MiB, the exact snapshot target, and no
nearby actors or custom visual key. World fields still match the snapshot for correlation.
This path updates the portrait without scene interpretation, a reaction or an automatic
write. Without a grant the client keeps its existing camera path.

The client rechecks the actor and appearance on the game thread after JPEG encoding.
The media PUT sends `X-SYNTH-Portrait-Session`, `X-SYNTH-Portrait-Generation` and
`X-SYNTH-Portrait-Capture` together. These identifiers bind the uploaded hash to one
pending capture for that session for two minutes. A new capture supersedes the old one.
An identical PUT does not extend the deadline. Claiming the capture consumes the
receipt atomically. An exact retry returns the stored result. Reusing the image for
another isolated capture needs a new upload even when storage deduplicates the bytes.

### Flat Common stars

Direct POST `/api/v1/settings/star` uses the Globals owner, paired flat session, publication,
direct native and management checks, same-origin checks and `X-Synth-Request: edit-api`.
Require JSON with Content-Length, no query, at most 1024 request bytes and 2048 response bytes.
No new capability, init field, VR access or proxy fallback.

On the direct editable Globals read only, alongside the positions preference, opt in with
`X-Synth-Globals-Stars: independent-v1`. A registered handler and verified receipt storage allow
the server to add `stars` to an editable response with positions. Its exact value is
`independent-v1:` followed by a 64-character lowercase hexadecimal offer bound to the current
switch edit and session nonce. Keep the offer in the host. Absent acknowledgement preserves ordinary switch edits and positions.
Reject unexpected values, extra fields and acknowledgements on saves. Forget support on refresh,
owner loss, save or failed star read. Retain acknowledged switch drafts independently. A declined
star read can leave switches editable only without an uncertain write. After an uncertain star save,
require both fresh negotiation and a successful star read, even across a downgrade.

Send exactly type, opening, request_id, generation, context_sequence, session_id, playthrough_id,
context_request_id and expected. Use fresh increasing request IDs. The four numeric fields are
integers 1 through 9007199254740991. Each name matches `[A-Za-z0-9][A-Za-z0-9._:-]{0,127}`.
Read with `settings.star.v1` and expected equal to the offer without its prefix. Save once with
`settings.star.save.v1`, expected equal to the last star receipt and two additional fields,
position (integer 1 through 8 in switch order) and favorite (boolean). Reject unchanged membership.
Append on add and remove in place on delete. Preserve hidden keys and their relative order.
The full list allows 60 entries and 3840 bytes. HTTP 422 indicates capacity and 409 a stale
or unavailable owner. Refresh before trying another change. Never replay a write automatically.

Accept only timely HTTP 200 for the pending request and current owner. Require exactly the eight
echoed owner fields including type, ok=true and positions (same grammar as favorites, including
empty). Read alone also requires star, 64 lowercase hex characters distinct from edit. Reject
duplicate keys, extra fields, coercion and mismatched echoes. Save must return exactly the predicted
order. Consume the receipt on submission. Read again before another change. After an uncertain
save, fence writes and reconcile with a fresh editable Globals read and star read before proceeding.

Each committed star read or change rotates only the session favorite nonce under the Globals lock. Bind star
to that nonce, the current switch edit and the full preference revision, including hidden changes.
Switch edit replacement or a changed revision invalidates outstanding saves. Star operations preserve
the switch draft and edit. Removing the route alone cannot revoke receipts. Close admission, drain
reads and writes, retire old handlers and clear favorite nonces before reactivation or after restore.

Neither favorites nor edit proves star support. Older or
unknown peers keep ordinary Globals and any read-only favorites. A missing route grants nothing.
Never infer receipt rotation from the reply shape. Keep edit, star, offers, backend identifiers and preference revisions
out of the view. Local Common tickets and display IDs correlate one read and change. A sequenced
draft acknowledgement confirms host retention only. No local message grants server write access.

## Capability list limit (2026-12-19)

A v2 event may list up to 256 capabilities (`event.schema.json` `maxItems`). v1 keeps 128.
Older servers refuse a v2 list longer than 128, so a client must not send one until the server says it can.

- **Ask.** The client lists `protocol.capabilities_max.v1` (flat and VR). It sits before the optional
  tail (Auto Chat order, filler, Smart Wait, Hypnosis and the other size-guarded entries), so at 128 it
  takes the slot of the last optional entry that would otherwise fit. The first session of a game launch,
  and every session against an older server, loses that one entry (for example `dialogue.autochat_ordered.v1`
  or `dialogue.filler.v1`) until the limit is 256. It never displaces an unconditional entry: when those
  alone fill 128, the client drops the opt-in instead and the limit stays 128.
- **Advertise.** An accepted v2 init that listed it gets `capabilities_max: 256` in its status. The key is
  only on an `init_*_accepted` status. Older clients never list the capability, so they never receive the
  key they would refuse.
- **Use.** The client keeps the advertised limit for that server URL for the rest of the game launch. The
  next session's init (the next save load) may then list up to 256. Until then, and against any server that
  did not advertise it, the client lists at most 128.
- **Fall back.** An accepted init without the key, or a failed init that listed more than 128, resets the
  limit to 128 for the next session.

The limit adds no grant on its own. Each capability is still granted by its own status key.

## Spectator policy sync (2026-12-16)

`dialogue.spectator.v1` is listed by every v2 client, flat and VR. It lets the game take back replies it already holds
when the global Spectator policy (`general / player.spectator`) changes. Nothing changes on the wire while the policy has
never been enabled (revision 0): the server grants nothing and adds no field, and the client sends no sync request.

- **Grant.** Once the policy has left revision 0, an accepted init that listed the capability carries
  `spectator: {epoch, revision, enabled, binding}` in its status. `revision` is a canonical decimal string; odd means
  on. `binding` is 64 lowercase hex characters, fresh for this session and generation. The server keeps only its
  hash, and the stored init reply drops the whole `spectator` object, so a replayed init grants nothing.
- **Marked lines.** In a bound session, an NPC dialogue line addressed to the player carries `player_directed: true`
  and `spectator_revision`, the revision its request was admitted under. The marker comes from the same listener
  route the server persists: an explicit player listener, a `/talk` or native-turn reply, or player input with no
  addressed NPC listener. NPC pairs, narrator and player lines are never marked.
- **Sync.** `POST /api/v1/spectator/sync` (`schemas/spectator-sync.schema.json`, `synth.spectator.sync.v1`) with
  `session_id`, `generation`, `epoch` and optional `applied_revision`. The binding goes in the `X-SYNTH-Binding`
  header, never in the body. The answer is `synth.spectator.state.v1` (`schemas/spectator-state.schema.json`): the
  current `epoch`, `revision`, `enabled`, and the last `applied_revision` accepted for this runtime (or null). Only an
  acknowledgement of the exact current revision is accepted; a stale or repeated one changes nothing. A wrong
  binding, retired generation, rotated epoch or future revision answers 409 `spectator_rebind_required`.
- **Client.** The client reads every few seconds. At its next game-thread frame it applies a newer revision. It then
  withdraws every held reply that has a player-directed line admitted under an older revision, including captions,
  queued and playing clips, prepared media, continuations and actions. Then it acknowledges. Unrelated replies keep
  playing. Words already heard and effects that already started are not undone. A failed sync keeps the last applied
  revision and never assumes the policy is off.

## In-game chat panel (2026-12-11)

Three small HTTP routes beside the event stream, used by the flat client's chat panel (P48). Bodies are JSON objects named
by `type`; `schemas/chat-panel.schema.json` covers requests and answers, and `fixtures/chat/` holds examples. Every route
needs the active load of the named playthrough (`409 session_not_active` otherwise); `400 invalid_request` for a bad body.

- `POST /api/v1/context/history`, `history.read` (`limit` 1 to 100): the lines the session's current target may read,
  oldest first. Each line has `id` (its history event), `role`, `speaker` (display name or null), `text` (up to 500
  characters) and `deletable`; the answer carries the target's latest `mood` in this load, or null.
- `POST /api/v1/context/history-delete`, `history.delete` with 1 to 50 distinct `event_ids`: deletes the lines that the
  target can see, that were recorded in the active load and that no other row references, with their event log rows, in
  one transaction. The rest are `kept` with a reason (`not_visible`, `earlier_load`, `referenced`) or `absent`. History
  of an earlier load belongs to that save and only `save_rollback` deletes it.
- `POST /api/v1/dialogue/scene-note`, `scene.note.read`, `scene.note.save` (`text`, 1 to 500 characters) or
  `scene.note.clear` require a direct local JSON request with the caller's `generation` and the `context_request_id`
  of an acknowledged context in that load. The player note appears in `<scene_notes>` for that playthrough for one hour
  or until cleared. Global director notes are independent.
  The answer is `{"type":"scene.note","text","expires_in"}`.

Continue Speaking adds nothing to the wire: the client sends the existing `external_reaction` trigger to the addressed NPC.

## In-game Diaries reads (2026-12-22)

`POST /api/v1/diary/page` answers the flat client's Diaries book. Bodies are JSON objects named by `type`;
`schemas/diary-page.schema.json` covers requests and answers, and `fixtures/diary/` holds examples. Each body names the
acknowledged flat context (`session_id`, `playthrough_id`, `context_request_id`, `generation`, `context_sequence`) and a
`request_id`; every answer echoes the request. A context that is not the load's newest completed one returns 409.

- `diary.diarists`: up to 100 NPCs with journals visible on this load, newest writer first, each with `actor` (its native
  identity), `name` (from its latest journal), `entries` and `latest` (Fallout date). Needs `diary.manual.npc`.
- `diary.book` (`role` player, narrator or npc; `actor` the diarist for npc, else 0; `offset` 0 to 100000): up to ten
  entries newest first with `date`, `time`, `reason`, `topic` and `content`, and `more` while older entries remain. A page
  stops early past 128 KiB of text.
- `diary.portrait` (`actor`): the diarist's saved NPC portrait as a JPEG thumbnail of at most 128 by 192, or null.
- `diary.page` (`role` player or narrator, `cursor`): one entry and its neighbours, for the SYNTH Control menu.

## NPC daily routines and Go To Place (2026-12-11)

`npc.schedules` is a flat v2 capability; the server refuses a VR or v1 event that lists it. To such a game every
`context_accepted` status carries `npc_schedules`: the playthrough's whole routine list (`$defs/npc_schedule` in
`schemas/status.schema.json`, at most 32), each entry `schedule_id` (`npc-schedule-<n>`), `revision` (a changed entry
gets a new one), the NPC's `actor` identity, `activity` (`sleep` or `work`), `start_minute` and `end_minute` of the game
day (different; the window may cross midnight) and, always for work and optionally for sleep, `location_form_id` with
`location_origin_plugin`: the BGSLocation of a place the NPC remembers. The client replaces its list with each one and
applies it on its own game clock; nothing is reported back. A server that predates the capability never sends the key.

A one-time meeting with the player (server setting `NPC_MEETINGS_ENABLED`, off by default) is an entry with `activity`
`meet`, a place, and `once_day`: the game day it runs on (whole game days passed, `game_time_ticks / 10000000`). The
client applies it only on that day, like work. Once the NPC is at the place (seen there, or moved there while it and the
place were both unloaded), the next context carries `schedule_arrival` (`schedule_id`, `revision`, `day`) once; the
server keeps it as evidence that the NPC came. The server decides the meeting after its window and stops sending it.

`go_to_place` (`action.go_to_place`, flat and VR) is an ordinary v1 action whose `arguments` are exactly `location` (the NPC's
name for the place), `location_form_id` and `location_origin_plugin`, filled by the server from the NPC's remembered
place. The result is the ordinary action result. VR 1.2.72 lists `action.come_closer`, `action.move_to`,
`action.surrender`, `action.return_home`, `action.make_follower`, `action.pickup_item` and `action.go_to_place` together
once its adapter is ready, and adds `action.sleep` in the `capabilities_max >= 256` tail (using a cell bed scan and VR
`SYNTHWait.pex` `SleepByFormIds`). Design: `client/docs/design/NPC-TASKS.md`; server:
`server/managers/NpcTaskManager/README.md`.

## Readable paper notes (2026-12-10)

`note.read.v1` and optional `note.share.v1` are flat-only. Both need
`context.saved_anchor` and `context.loaded_plugins`; `note.share.v1` also needs
`note.read.v1`. A VR or partial declaration is rejected at ingress. Only an init
from flat runtime `1.11.240` with a `plugins` manifest, on a migrated server, is
acknowledged with status `readable_notes: true`. The client sends note events only
after that acknowledgement.

`note_read` reports one BookMenu open the player actually saw, never a pickup or
AddItem. It is bound to a fresh context the client publishes after the open was
admitted, not to a snapshot of the open itself. `payload.book.form_id` is the
runtime BOOK form ID (`0x` + 8 hex). Dynamic `0xFF` forms and a zero plugin-local
ID are rejected. `body` is the displayed text (1 to 16 KiB UTF-8). `title` is an
optional single-line label (up to 255 bytes); it is not identity. The client
cannot authenticate an origin plugin or placed reference, so neither is accepted.
The server derives the stable key from the generation's own init manifest (full
plugins by high byte, light plugins by `FE` plus the 12-bit index). An unlisted
prefix is refused with `note_identity_unresolved`. The read is private to the bound
player identity and that save's ancestry. Acknowledgement: status
`note_read_accepted`, detail `player_private`. A changed body under the same key
is a new revision; earlier revisions are kept.

`note_share` has only `payload.mode`: `STANDARD`, `WHISPER` or `CLOSE`, and it must
equal the server's saved mode. It hands the player's newest read visible from the
bound snapshot to that snapshot's addressed target. The bound snapshot must still
be the lane's newest one. The server picks the recipient; the payload never names
one. Close bystanders receive nothing. `SHOUT` and every other mode are refused. The
server does not see an audience: the client shares only from the Normal audience, and
Everyone is not merged. Acknowledgement: `note_share_accepted`, detail `shared_with_target`.
Refusals are terminal statuses: `note_unavailable`, `note_capability_required`,
`note_context_unavailable`, `note_identity_unresolved`, `note_share_context_stale`,
`note_share_mode_unsupported`, `note_share_mode_mismatch`,
`note_share_target_missing`, `note_share_target_unplaced` and
`note_share_no_visible_read`. Exact repeats replay the stored response. Neither event calls
a model. A shared note reaches only that recipient's later prompts, as quoted
document text, from a save that contains the share.
On the server a shared revision is also kept as a `note` readable, so its recipient
can read it aloud on request like a terminal entry; that adds nothing to the wire.
## Use PipVision (2026-12-18)

`action.use_pipvision` is an optional capability on flat and VR `1.2.72` (VR lists it in the `capabilities_max >= 256`
tail), listed only while the player sets `[Actions] UsePipVision`
(beside the always-listed `visual_context.describe`). The server offers it only on owned player text or audio, while `ACTION_USE_PIPVISION` is on and
a PipVision connector is set; the action is `use_pipvision` with empty arguments and no target. The game then freezes
one frame and posts a v2 visual capture with `interaction_mode` `action_describe` (perspective `hmd` on VR), the action's actor as `subject` and
`action_id` naming the action. The server claims that issued action once, before the provider call; a second capture,
another actor or another load is refused. After the capture is described the game sends the action result
(`succeeded`, detail `applied`), then one `external_reaction` bound to the capture, so the NPC answers about the
picture without replacing the player's turn. Busy, missing or changed actors are `rejected` with detail
`refused: ...`.

## Background place looks (2026-12-19)

`vision.place_background.v1` is an optional flat-only capability, listed only while the player sets `[PipVision]
BackgroundPlaces`, in the guarded tail after `context.world_events.perk.v1` and only once the server advertised
`capabilities_max` 256. An accepted flat v2 init carries `place_vision: true` only while the server's
`VISION_BACKGROUND_PLACES` is on. The game then posts a v2 visual capture with `interaction_mode` `place_describe`, no
`subject` and no `action_id`, once per location per session, a few seconds after the player settled there. The server
answers `ok: true` with `code` `place_known` (the place already has a look) or `place_unnamed` (no location) without a
provider call; otherwise it describes the place once and keeps the text as the place's look. No reaction follows. A
capture without the negotiated capability is refused with `capability_not_negotiated`, and one after the setting was
turned off with `place_vision_disabled`. VR never advertises the capability.

Beside `place_vision` the status may carry `place_vision_known`: the lowercase `worldspace|location` keys of places
that already have a look (described, authored or locked), newest first, at most 512 keys of at most 300 bytes. The game
compares its trimmed, lowercased location key with the list and captures none of them; a status without the list
leaves every place due as before. A place described after the init still captures once and is answered `place_known`.

## Background NPC looks (2026-12-23)

`vision.npc_background.v1` is an optional flat-only capability, listed only while the player leaves `[PipVision]
BackgroundNpcs` on, last in the guarded tail and only once the server advertised `capabilities_max` 256. An accepted flat
v2 init carries `npc_vision: true` only while the server's `VISION_BACKGROUND_NPCS` is on. The game then posts a v2
visual capture with `interaction_mode` `npc_describe` and the NPC as `subject`, at most once per NPC per session (once
more after its first reply, when it has a stored character) and once every two minutes, while the player stands still
with that NPC in view. The server answers `ok: true` with `code`
`npc_unknown`, `npc_known` or `npc_limit` without a provider call; otherwise it describes the NPC and keeps the text as
its look, or answers `npc_unseen` when the picture does not show it. No reaction follows. Refusals are
`capability_not_negotiated` and `npc_vision_disabled`. VR never advertises the capability.

Beside `npc_vision` the status may carry `npc_vision_known`: the lowercase `playthrough_id|origin_plugin|form_id`
keys of the NPCs that already have a look, newest first, at most 512 keys of at most 300 bytes. The game captures none
of them.

## NPC view pictures (2026-12-23)

`vision.npc_view.v1` is an optional flat-only capability, listed only while the player leaves `[PipVision] NpcViews` on,
under the same guard as `vision.npc_background.v1` and after it. An accepted flat v2 init carries `npc_view: true` only while
the server's `NPC_VIEW_PICTURE_MODE` is `shared` and NPC Perception is on. After an `actor.perception` read of an NPC, the
game may post one v2 visual capture with `interaction_mode` `npc_view` and that NPC as `subject`: the picture is the player's
camera, taken only while it stands near the NPC's eyes and looks the same way, so it shows about what the NPC sees. The
server answers `ok: true` with `code` `npc_unknown`, `view_no_scan`, `view_fresh` or `view_limit` without a provider call;
otherwise it describes the view and keeps the text beside the NPC's scan, or answers `view_unseen`. No reaction follows.
Refusals are `capability_not_negotiated` and `npc_view_disabled`. VR never advertises the capability.

## Take Held Item (2026-12-19)

`action.take_held_item` is an optional flat-only capability. The client lists it in the guarded tail after
`context.world_events.detail.v2`, so only a server that advertised `capabilities_max` 256 sees it; VR never lists it.
The server action is off by default. When it is switched on, the server offers it only on owned player text or audio
whose captured `nearby_items` hold exactly one item with `held: true`. The action is `take_held_item` with empty
arguments and no target; the game takes the held reference it captured for that turn. It waits up to 8 s for the player
to let go (it never forces a release), then requires the item to be unowned and within 512 units of the player, and
runs the existing flat pickup. One action result follows: `succeeded` with detail `item_transferred: ...`, or
`rejected` with detail `not_released: ...`, `too_far: ...` or `rejected: ...`.

## Interact Recipe (2027-01-27)

`action.interact_recipe` is an optional flat-only capability. The client lists it in the guarded tail after
`action.worn_gear.v1`; VR never lists it. The server action is off by default. When it is switched on, the server offers
it only on a described wheel action (`input_text` with `player_action`) while at least one recipe is on. The action is
`interact_recipe` with no target: it acts on the action's own actor. Its arguments are exactly:

- `recipe`: the recipe id, such as `synth:mend`; `revision`: the version the server read it at (0 to 2147483647).
- `steps`: 1 to 5 steps, run in order. `effect` is `heal` (Health points), `restore_limbs` (condition points for every
  crippled limb), or `cure_rads` (Rads removed), `value` is 1 to 100, and `requires` lists earlier step numbers (from 0)
  that must have applied.

The game reads each value before and after it changes it. One action result follows. When the steps ran, its `detail` is
`recipe:` and one outcome per step, joined by commas:

- `applied`: Health or a crippled limb rose, or Rads dropped. `failed`: the treatment ran and the value did not change.
- `refused`: there was nothing to treat. `skipped`: a required step did not apply.

The status is `succeeded` when any step applied, else `failed` when any step failed, else `rejected`. A hostile, dead or
absent NPC gets an ordinary refusal with a plain `detail`, and nothing runs.

## Combat orders started before the reply (2026-12-19)

`action.before_reply.v1` is an optional capability for flat and VR. The client lists it in the guarded tail (after
`context.world_events.perk.v1`), so only a server that advertised `capabilities_max` 256 sees it. An accepted v2 init
that listed it gets `action_before_reply: true` in its status. After that grant the server may put
`"delivery": "before_reply"` on an action line, at the top level next to `line_id`. Today it does so only for the
action that `COMBAT_DECIDE_FIRST` (off by default) chose, on a turn that listed the capability. The field is refused on
every other line type and with any other value. A client that sees it without the grant refuses the response.

The client starts such an action as soon as the line arrives, while the reply is still being generated or spoken. It
keeps every other check (turn, generation, social ownership, replay guard). Its action result is posted only after its
own response completed, so it never contends with the reply for the turn. A cancel, a stale line or a new turn before
the action starts drops it. Once started, a later reply failure does not undo it. Lines without the field keep the
old behaviour: actions wait for the complete terminal line and for speech to go idle.

## In-game Hypnosis (2026-12-18, VR 1.2.72 2026-12-23)

`npc.hypnosis.v1` is supported on flat v2 and VR 1.2.72 v2 (`[VRContext] Hypnosis`, in the `capabilities_max >= 256`
tail); v1, older VR runtimes or undeclared uses are rejected at ingress. The client lists it only when it has a
confirmation presenter (message box on flat, `VrApproval` on VR). Only an init whose status carries `npc_hypnosis: true`
grants it, and the server grants it only while `NPC_HYPNOSIS_ENABLED` is on. The client sends `npc_hypnosis` only after
that grant and after the player's Yes.

`npc_hypnosis` (`npc-hypnosis.schema.json`) is bound to a context the client publishes before the box opens. `actor` is
the NPC an ordinary typed turn would address. `action: "apply"` carries `instruction`: 1 to 500 characters, no control
characters, not blank. `action: "undo"` carries `undo`, the token an apply returned (`revision_id` equals
`expected_revision`). The server resolves the actor to the NPC the game registered for the session's playthrough; a
runtime `0xFF` actor or an unregistered one is `not_found`. Apply makes one model call on the Dynamic Profile connector
after the claim is committed, so an exact repeat is answered `request_pending` while it runs and replayed afterwards.

Acknowledgements: status `npc_hypnosis_applied` or `npc_hypnosis_undone` with a JSON `detail` (`$defs/result`):
`changed`, `fields`, `shadowed` (fields a save's dynamic profile revision hides, or null) and `undo` (null after an undo
or when nothing changed). Refusals are terminal statuses (`$defs/refusal`): `disabled`, `no_connector`, `not_found`,
`profile_locked`, `changed_meanwhile`, `stale_revision` (the profile changed after that Hypnosis, or it was already
undone) and `not_generated` (the model answer was unusable). Nothing is stored on a refusal.

## Voice name addressing (2026-12-18)

`speech.name_targeting.v1` is flat v2 only; a VR or v1 declaration is rejected at ingress. Only an init whose status
carries `name_targeting: true` grants it, and the server grants it only while `SPEECH_NAME_TARGETING` is on. A granted
client may add `payload.name_candidates` to a bound `input_audio` (`event.schema.json#/$defs/name_candidates`): two to
eight distinct v1 identities with `display_name`, the bound target among them. It sends them only when the push-to-talk
target came from the nearest-NPC fallback, never for the crosshair, a chosen recipient, Everyone or untargeted modes.

After speech-to-text the server checks only those candidates for an exact opening address: the transcript starts with a
full name, or its first word of at least three letters, ASCII case-insensitive, followed by `,` `:` `!` `?` or the end.
Non-ASCII names never match. When exactly one candidate other than the bound target matches, the reply is a terminal
status `speech_retarget` with `retarget` (`status.schema.json#/$defs/retarget`): that candidate's `target` identity and
the `transcript`. The dialogue does not run and nothing is stored. No match, or two or more matching candidates (for
example two NPCs named Nick), continues the turn unchanged. There is no model call. The client rechecks the candidate on
the game thread and re-sends the transcript as an ordinary `input_text` to it, or to the original listener when the
candidate can no longer hear; speech-to-text never runs twice.

Flat clients offering `menu.profile_scene.v1` and `dialogue.suggestions.v1` show Auto Chat suggestions only
after init grants `chat_suggestions: true`. Selecting a native-held reply sends one bound `input_text` with
`control.mode` set to `AUTOCHAT` and `selected_reply: true`. This direct text uses the configured player voice
and normal Auto Chat history without another rewrite. Omit the flag for typed instructions and older peers.

VR 1.2.72 clients offer `dialogue.vr_suggestions.v1` with `control.menu` on supported direct local
connections. After the same init acknowledgment, the headset sends `runtime_variant` set to `vr` in
`chat.suggestions.v1` and checks the echoed variant. Each request or refresh requires a separate
hold after the cost notice. Only an unchanged choice for the same placed target uses `selected_reply`.
Clipboard replacements follow ordinary Auto Chat rewriting. This grant gives no desktop profile access.

The flat wheel's Interact dialog sends a described action as one bound `input_text` with `payload.player_action`:
`{}` with no item, or `{"item": "<display name>", "count": <1-1000000>}`. It needs `menu.profile_scene.v1` and
`action.inventory_observation` (no capability of its own: the manifest is full), a spoken `control.mode` (STANDARD,
WHISPER, CLOSE or SHOUT) and no `intent`, `selected_reply` or `audience_intent`. The server keeps the line as
`*<text>* (using <item>)` (with ` x<count>` above one), skips player speech and asks the NPC to react to an action.
The field itself moves no item. `item` is at most 255 UTF-8 bytes with no control characters.

Flat v2 clients listing `speech.name_targeting.v1` may also list `speech.text_origin.v1`. Only after an
init status grants `text_origin: true` do they include `payload.text_origin` on every `input_text`.
Use `voice` for a resent transcript (including fallback) and `typed` for ordinary text. The grant is independent
of the name targeting setting. Older servers receive the original payload. Without a marker, a name-targeting
client's text could be speech, so MiniMe stays off for that line, its reply and its continuations.

## Nearby equipment (2026-12-18)

`context.nearby_equipment.v1` is flat v2 only. Only an init whose status carries `nearby_equipment: true` grants it, and
the server grants it only while the `nearby_equipment` prompt subsection is on (off by default). A granted client adds an
equipped-only sample to up to four nearby NPCs' `actor_states` rows on a dialogue context: at most six equipped weapons
and worn items each, with `inventory_observation: "partial"` because carried items are omitted. The player and the
addressed target keep their ordinary inventory. An NPC whose sample could not be read keeps `unavailable`. Inventory
actions still require `complete`, so these samples never authorize a gift, trade or equip. See
`fixtures/valid/context-nearby-equipment.json`.

## Fitted mod effects (2026-12-20)

`context.item_effects.v1` is flat v2 only and is listed in the guarded capability tail. Only an init whose status carries
`item_effects: true` grants it. A granted client may add `mod_form_ids` to an equipped weapon (form type 43) or armor
(29) row of `actor_states` inventory: one to 32 distinct runtime FormIDs of the mods fitted to that exact instance, read
from its own instance data. Absence means unknown, never "no mods". The server renders only catalogue text for the
first mod it describes (the legendary effects are keyed by their OMOD form) beside the item in the equipment block, and
keeps raw IDs out of the prompt. Other inventory rows, action results and older peers are unchanged. VR never lists it.

## Drunk NPC idle

Flat v2 clients with Stumbles enabled and VR 1.2.72 v2 clients with `[VRContext] DrunkStumble` enabled (in the
`capabilities_max >= 256` tail) offer `npc.drunk_stumble.v1` when the capability list has space.
Only requests carrying that capability can receive `payload.drunk_until_ticks` on NPC dialogue when Drunk Stumble
is enabled. This is the answering speaker's absolute expiry in world game ticks (10,000,000 per day), at most
one game day from the request. Absent or invalid expiry clears that speaker on presentation. There is no action,
animation name, form override or receipt. Older clients receive ordinary dialogue.

## Gesture idles (2026-12-18)

`speech.gesture.v1` is flat v2 only; a VR or v1 declaration is rejected at ingress. Only an init whose status carries
`speech_gesture: true` grants it, and the server grants it only while `DIALOGUE_GESTURES` is on. Then one NPC dialogue
line of a direct reply to `input_text` or `input_audio` may carry `payload.gesture`
(`response-line.schema.json#/$defs/gesture`): `cue` (`^[a-z][a-z0-9_]{0,47}$`), `plugin` (a plugin file name,
no path) and `form_id` (the IDLE record's local FormID, `0x` and six uppercase hex digits, not zero). The cue comes from the reply's mood; there is
no model call. It rides the first NPC line sent once the reply's mood and action are known: the first line when the
model names them before its message, otherwise a later line (the last sentence waits for the end of the stream). A reply with an action, Rechat, narrator and trigger lines never carry one. The client refuses a malformed
gesture on its own and still delivers the line.

Imported gestures (2027-01-27): `speech.gesture.custom.v1` is flat v2 only and listed beside `speech.gesture.v1`; there is no
extra grant. Only a request that lists it may get a gesture other than the 13 reviewed `Fallout4.esm` records, so an older
client keeps getting reviewed gestures. The server stores an imported record only after `gesture.check` answered `ok`, and
the client repeats that check before it plays one.

## Object NPCs (2027-01-02)

`npc.object.v1` is a flat and VR v2 capability; v1 or undeclared use is rejected at ingress. Only an init whose status carries
`object_npcs: true` grants it, and the server grants it on a schema with the object NPC binding. On VR, placed world objects
and physically grabbed items participate in targeting, 3D spatial audio, Rechat, and `ONPC` co-save persistence without
flat-only rename/glow/inventory hooks. Nothing is sent until the
player runs `/npc make [--private] [--voice <voice_id>] <name> | <bio>`, apart from one listing per session.

`npc_add` (`npc-add.schema.json`) is not bound to a turn (`context_sequence` 0), like the runtime actor messages: the
session must be active in `playthrough_id` at the event's generation. `kind` is always `"object"`.

- `action: "register"` makes one exact item a public or private NPC. `actor` is the item's game identity (its full form ID and
  plugin) with the chosen name as `display_name` (1 to 64 characters). `binding` is the talking-object binding
  (`narrator.schema.json#/$defs/object_identity`) of the same reference; a runtime-created (`0xFF`) reference is refused.
  `bio` is optional, up to 1000 characters. `private` is an optional boolean (default `false`); when `true`, the object
  NPC is heard by the player only (`core_npc.metadata.private`), bystander witness visibility is stripped from player
  and reply history, Rechat admission is forced private (`budget = 0`), and no shared conversation group is attached,
  while the object NPC's own prompt still sees nearby actors. `voice_id` is an optional Fallout 4 generic vanilla voice
  or playable local voice sample (1 to 128 characters matching `^[A-Za-z0-9_.-]+$`); when omitted, the server draws one
  random voice. The answer is one status `object_npc_registered` with a JSON `detail` (`$defs/registered`, including
  `private: true` when private and optional `talk_while_carried: false` when carried speech is disabled; absent
  `talk_while_carried` means `true`). The name is locked: the client always sends the stored name as the NPC's `display_name`.
- `action: "list"` answers one status `object_npc_listed` per object NPC of the playthrough (`$defs/listed`, at most 32
  lines; none when there are none, including `private: true` for private object NPCs and optional
  `talk_while_carried: false` when carried speech is disabled; absent `talk_while_carried` means `true`), so the game
  can route lines after a load and refresh live item settings.
- When an object NPC's `private` or `talk_while_carried` setting changes in the NPC editor, the server publishes the
  content-free wake topic `{"type":"wake","topic":"object_npc.settings_changed"}` (`notify-hint.schema.json`). On it
  the game re-runs `npc_add` `action: "list"` over HTTP so the updated settings take effect immediately; a missed wake
  catches up on the next load.

Refusals are terminal statuses (`$defs/refusal`): `object_npc_unavailable` (session not active there, or no grant),
`object_npc_invalid`, `object_npc_exists` (the item is already an NPC; a repeated registration also gets it),
`object_npc_talking_object` (the item is a talking object of this playthrough), `object_npc_runtime_reference` and
`object_npc_limit` (32 per playthrough). Nothing is stored on a refusal. The talking-object side refuses `bind_object` on
an object NPC with `narrator_object_bound`.

A line to an object NPC is an ordinary typed or push-to-talk turn whose context `target` is the object's identity. The
server never offers it actions, and its prompt says it is an object that cannot move.

## Event comments (2026-12-09)

Capability `dialogue.event_comments`, flat and v2 only. Only an init whose status carries `event_comments: true` grants
it; VR and older servers never do, so the client never sends `candidates` or `world_reaction` without that grant.

- `candidates` (`trigger.schema.json`): 1 to 8 distinct NPC identities of the trigger's playthrough, the asked `actor`
  among them. Allowed on `player_reaction`, `world_reaction` and `quest_updated` (2026-12-11) only. The client offers the idle NPCs near the player;
  the server picks the one who speaks (or none) and the dialogue line's `speaker` names it. The client presents a line
  only from an offered NPC.
- `world_reaction`: a comment on one acknowledged world event. `event_id` is the `world:<n>` of an event the client
  sent in `context.world_events` (capability `context.world_events` too); `candidates` is required. The server comments
  on `downed`, `item_picked_up`, `container_exchange` and `furniture_used` only, within 60 seconds of the event, once
  per event; anything else is answered `world_reaction_suppressed`.
- `overheard_reaction` (2026-12-18): one follower remark on two NPC lines the party just overheard. `event_id` is the
  `dialogue:<n>` observation ID of the later line, sent in `context.observed_dialogue` with its `topic_kind`;
  `candidates` (idle followers who witnessed both lines and spoke neither) is required. Capability
  `dialogue.overheard_reactions`, flat only; the init status grants it as `overheard_reactions: true` only while the
  server's overheard chance is above 0 (default 0). The server pairs the line with the newest earlier stored line
  within 20 seconds by another speaker (both `scene` lines of the same witness cell, or both `misc`), both at most
  45 seconds old, once per line; anything else is answered `overheard_reaction_suppressed`.

The server keeps its unprompted-line pacing (a 30-second gap, at most 3 lines per 10 minutes, the event's cooldown and
a 90-second per-NPC cooldown). Design: `managers/ContextManager/README.md` in Synthserver.

Capability `dialogue.party_reactions` (2026-12-18), flat and v2 only, with `dialogue.event_comments`,
`dialogue.player_reactions` and `context.player_events`. Only an init that lists it may get status
`party_reactions: true`, and only while the server's party chance is above 0; a client without it never sees the key.
A granted client may send a `party_changed` `player_reaction` with `candidates`.

## Companion read-aloud continuation (2026-12-18)

Flat and v2 only; no capability. A companion read-aloud passage ends with status `companion_reading_passage`. Its
`detail` is `continue` only when the server allows the client to ask for the next passage on its own: flat, text left,
the reader's automatic continuation on and fewer than 20 automatic passages in a row. Once the passage's last NPC line
was delivered (its audio completed, or its caption shown in full), the client sends one `trigger` of kind
`reading_continue` for that reader, with `actor` only (no `game_time_ticks`, `instruction` or `text`). Any player input
in between cancels it. The server answers with the next passage (no model call), a remark when the reader's remarks are
on and due, status `companion_reading_stopped` when nothing is left, or `reading_continue_suppressed` (detail
`ineligible`) when the actor is not reading on this load. VR and other runtimes are refused. Design:
`managers/ReadingManager/README.md` in the server.

## World events (2026-12-09)

Capability `context.world_events` requires v2 and an accepted init with `world_events: true`.
VR 1.2.72 also requires `context.world_events.vr.v1`, `context.world_events.activation.v1` and `activation_events: true`.
This VR pair admits only `object_activated` and `furniture_used` with the exact player as actor. Objects must be static base forms.
Separately, `context.vr_observations.v1` allows one exact synthvr sleep or wait outcome with
the world grant, or a magazine title without text with the reading grant. The two offers may
coexist. Never mix a rest outcome and the typed events in one batch.
Other world subtypes are flat only. A context may
carry `world_events` (`world-events.schema.json`): 1 to 8 events, each with `event_id` `world:<n>` (unique in the list,
wire-safe), a `kind` from a closed list and `age_ms`. Forms are `{form_id, origin_plugin, display_name}` (never `0x00000000`
or `0xFFFFFFFF`, a plain plugin file name, a name of 1 to 128 characters without control characters). Per kind, exactly:

- `crime_witnessed`: `crime` (`murder`, `assault`, `theft`, `pickpocket`) and 1 to 4 `witnesses`.
- `fast_travel`: `game_hours` (above 0, at most 8760) and optional `destination` (1 to 128 characters).
- `furniture_used`: `actor` (the player or a teammate) and `object` (the furniture's base form).
- `item_picked_up`: `object` (the item's base form), `count` (1 to 65535) and optional `actor` (the teammate who picked
  up the world item; omitted for player pickups for backwards compatibility).
- `container_exchange`: `actor` (the partner), `given` and `taken` (0 to 8 stacks of a form plus `count`, at least one
  stack in all) and `truncated`.
- `downed`: `actor`.
- `mod_event` (2026-12-11): a line another mod reported through SYNTH's public mod API. `source` (the reporting mod) and
  `name` (its event) are each a lowercase letter then up to 31 lowercase letters, digits or underscores; `text` is 1 to 400
  characters without control characters and not only spaces. The prompt shows `text` as reported. Only these three
  fields may carry it, and no other kind may carry them.
- Small deeds (2026-12-18), only with capability `context.world_events.detail.v1` (listed in the guarded tail, so a full
  128-entry manifest drops it) and an init status carrying `detail_events: true`; older servers refuse an unknown kind for
  the whole list, so a client sends them only after that grant. The player is the one acting, so none carries `actor`.
  - `lock_picked`: optional `object` (the locked thing; the flat client has no pinned source for it and omits it).
  - `terminal_hacked`: optional `object` (the terminal's base form).
  - `items_crafted`: `items` (1 to 8 stacks made in one station visit), `truncated`, optional `object` (the station).
  - `location_cleared`: `object` (the location).
- Settlement work and gathering (2026-12-19), only with capability `context.world_events.detail.v2` (listed in the guarded
  tail after `context.nearby_equipment.v1`, so only a server that advertised 256 capabilities sees it) and an init status
  carrying `detail_events_v2: true`. The player is the one acting, so neither carries `actor`.
  - `settlement_built`: `items` (1 to 8 stacks placed in one workshop menu visit), `truncated`, optional `object` (the
    settlement's location). Scrapping is not reported.
  - `items_harvested`: `items` (1 to 8 stacks the player harvested within 30 s), `truncated`; no `object`.
- The player getting addicted (2026-12-19), only with capability `context.world_events.detail.v3` (listed in the guarded
  tail after `action.take_held_item`, so only a server that advertised 256 capabilities sees it) and an init
  status carrying `detail_events_v3: true`.
  - `player_addicted`: `object` (the addiction spell, named by the chem's addiction name, for example `Jet`); no `actor`,
    `items` or `count`. At most once per addiction per 10 game minutes. Survival illnesses are `player_illness` below.
- Activator use (2026-12-19), only with capability `context.world_events.activation.v1` (listed in the guarded tail after
  `context.world_events.detail.v2`, so only a server that advertised 256 capabilities sees it) and an init status carrying
  `activation_events: true`.
  - `object_activated`: `object` (the activator's base form: a switch, button or lever the player used); no `actor`. The
    flat client sends one per object at most every 30 s and skips terminals, doors, containers, furniture and workshop
    objects while the workshop menu is open.
- Perks taken (2026-12-19), only with capability `context.world_events.perk.v1` (listed in the guarded tail after
  `context.world_events.activation.v1`, so only a server that advertised 256 capabilities sees it) and an init status
  carrying `perk_events: true`.
  - `player_perk_gained`: `object` (the perk's form: the highest rank the player holds in its rank chain) and `rank` (1 to
    255, the ranks now held in that chain); no `actor`. `rank` is refused on every other kind. The flat client checks
    when the level-up menu closes, so one perk taken is one event.
- Survival illnesses (2026-12-19), only with capability `context.world_events.illness.v1` (listed in the guarded tail after
  `action.before_reply.v1`, so only a server that advertised 256 capabilities sees it) and an init status carrying
  `illness_events: true`.
  - `player_illness`: `object` (the illness item survival mode equips on the player, for example `Infection`); no `actor`,
    `items`, `count` or `rank`. The flat client sends one per illness at most once per game hour; a load that re-applies
    current illnesses and a cure are not reported.
- Perk magazines read (2026-12-19), only with capability `context.world_events.magazine.v1` (listed in the guarded tail
  after `context.world_events.illness.v1`, so only a server that advertised 256 capabilities sees it) and an init status
  carrying `magazine_events: true`.
  - `player_magazine_read`: `object` (the magazine's BOOK form); no `actor`, `count` or `rank`. The flat client sends one
    when a perk a BOOK adds rises for the player, so a copy already read sends nothing; the read replaces that BOOK's
    `item_picked_up` from the same pickup.
- Speech challenge results (2026-12-19), only with capability `context.world_events.speech.v1` (listed in the guarded tail
  after `vision.place_background.v1`, only for a server that advertised 256 capabilities) and an init status carrying
  `speech_events: true`.
  - `player_speech_challenge`: `actor` (the NPC the player tried to persuade) and `outcome` (`succeeded` or `failed`); no
    `object`, `count` or `rank`. The flat client reads the outcome from the NPC's reply line: an INFO conditioned on
    `GetSpeechChallengeSuccessLevel` (1 succeeded, 0 failed). A failure reply with no such condition sends nothing. One
    event per reply line per game hour.
- Discovered places (2026-12-23), only with capability `context.world_events.discovery.v1` (listed last, only for a server
  that advertised 256 capabilities) and an init status carrying `discovery_events: true`.
  - `location_discovered`: `object` (the BGSLocation whose map marker the player can now travel to); no `actor`, `count` or
    `rank`. The flat client compares map markers every few seconds, so one place is one event; places already found when a
    save loads are not reported.
- Radstorms (2026-12-24), flat only, with capability `context.world_events.radstorm.v1` (listed after discovery.v1, only
  for a server that advertised 256 capabilities) and an init status carrying `radstorm_events: true`.
  - `weather_radstorm_started` and `weather_radstorm_ended`: no fields beside `event_id`, `kind` and `age_ms`. One storm
    is one start and one end; a save loaded mid-storm reports no start.
  - `world.radstorm`: `true`, present only while the player stands outdoors (`interior: false`) under a listed radstorm
    weather. Omitted otherwise.
- Pickup minimum (2026-12-23), only with capability `context.pickup_minimum.v1` (listed last, only for a server that
  advertised 256 capabilities). An accepted init (`init_*_accepted`) then carries `pickup_min_caps` (0 to 100000), read
  once per init. The flat client leaves out an `item_picked_up` whose base value times count is lower; keys, notes and
  items without a price are always sent. Its own `[RpgEvents] PickupMinValue` still applies: the higher one wins.

Any other field on a kind is refused. The server stores each event once in the observation timeline (a retry of the same
`event_id` with the same content is a no-op; different content conflicts) and the prompt history shows one sentence per
event. Design: `docs/WORLD-EVENTS.md` in Synthserver and `docs/design/WORLD-EVENTS.md` in SYNTH.

## Runtime actors (2026-12-08)

Capability `identity.runtime_actors`, granted with `dialogue.turn_ownership` on a flat or VR v2 session; the init answer
then carries `runtime_actors: true`. Runtime (`0xFF`) actors are named by a client-minted UUID v4 `runtime_actor_id`, kept in
the save's co-save; the form id is only a hint. Three events, each `context_sequence` 0 and carrying the client's own
`playthrough_id`:

- `runtime_actor_register`: one `actor` or a batch `actors` of 1 to 32 (`runtime-actor-register.schema.json`). An actor has
  its id, an `0xFF` form id, a name, optional race/base/template as plugin plus 6-hex local id (the template chain resolved
  by the client), an optional SHA-256 `fingerprint`, a `claim_hint` (`last_form_id`) and `spawn.kind`.
- `runtime_actor_retire`: one id and a reason (`deleted`, `id_reused`).
- `runtime_actor_sync`: after a load, every id the co-save re-bound with its current form id (0 to 2048). Known actors
  not listed become `not_in_save`; nothing is deleted.

The server answers each with one status line per result, code `runtime_actor_result`, whose `detail` is a JSON object
matching `runtime-actor-result.schema.json` (operation, status, reason; `actor_ref` `chr:<id>` when accepted), then the
end of the stream. Register answers `registered`, `existing` or `re_adopted` (one unlinked actor with the same fingerprint
whose last form id equals the claim hint), or `rejected` with `invalid_identity`, `registry_full`, `rebind_required` (a
retired or replaced id: mint a new one), `playthrough_mismatch` or `session_inactive`. The session must be active in that
playthrough at the event's generation and must have negotiated the capability.

With the capability, a context `target` or `audience` member may be typed (`actor-ref.schema.json`): `reference_kind`
`placed` (no id) or `runtime_actor` (an `0xFF` form id and its `runtime_actor_id`; `origin_plugin` stays on the wire for
compatibility and is ignored). A runtime reference the server cannot resolve yet never rejects the snapshot: it is kept as
a pending reference on the context event and resolved when the actor registers. A runtime-actor talk target is not admitted
to a native turn yet; it is refused with the resolver's reason (`runtime_actor_unregistered`, `runtime_actor_stale`) or
`target_not_placed_reference` once registered. The init's `plugins` list is recorded as the playthrough's load-order
manifest (hash computed by the server). Without the capability every event and refusal is unchanged.

## Save rollback (2026-12-11)

`save_rollback` is a v2 event, `context_sequence` 0, with capability `session.save_rollback` together with
`context.saved_anchor`. Only the flat client lists it for now. Payload: `playthrough_id`, `decision` (`check`, `keep` or
`delete`) and, for `keep` and `delete` only, `through`.

After a load, the client sends one `check` once the generation's first context carrying `loaded_context` is acknowledged.
The server reads that anchor itself; the payload never names it. History counts as "after the save" when it belongs to the
same playthrough and runtime lane, is newer than the anchor's history frontier (or an earlier Keep of this playthrough),
and is not in the current generation. Answers are statuses:

- `save_rollback_offered`: `detail` is JSON `{"events": n, "through": id}` (`save-rollback.schema.json#/$defs/offer`).
- `save_rollback_none`: no saved anchor, or no later history.
- `save_rollback_kept`: the playthrough's Keep watermark is raised to `through`; those events are not offered again.
- `save_rollback_deleted`: the offered history, its event log rows and every row referencing them are deleted in one
  transaction; `detail` is JSON `{"events": n}`.
- `save_rollback_stale`: `through` is already covered by a Keep. `save_rollback_too_large`: Delete refused, nothing changed.

The client asks Keep, Delete or Later only when out of combat and every menu. Later, a dismissed box or a lost decision keeps the
history: it stays hidden from the loaded save by saved ancestry and is offered again on a later load.

## Save created (2026-11-18)

`save_created` is a v2 event, `context_sequence` 0, granted by the capability `session.save_created`, which a client lists in
`init` and in every event of that session. F4SE reports the finished write of a save (`kPostSaveGame`); the client then posts
`{"playthrough_id": ...}` (its own playthrough identity, as in `location_catalog`). It carries no turn and no content. The server
validates it, records it through SessionManager and SaveState, and answers with status `save_created_accepted`. A server that
predates the capability refuses the event and the client drops the signal without retrying: a missed signal costs nothing.

## Optional wake-up channel (2026-11-18)

`notify.wake` is an optional v2 capability. It only shortens waiting: the client still fetches everything over the
ordinary HTTP protocol, and polling stays the fallback and the default. A client lists the capability in `init` only
when its INI opt-in is on. A server that runs the notification channel answers with status `notify_wake: {"port": N}`
(`N` 1024 to 65535); a server that does not run it, or that predates the capability, sends no `notify_wake`, so the
client never connects. An older client never lists the capability and so never receives the key.

The client connects a WebSocket to the host of its configured server URL on `N` and treats every frame as a hint
(`schema/notify-hint.schema.json`). A frame is `{"schema":"synth.notify.hint.v1","type":"welcome"}` once after the
handshake, or `{"type":"wake","topic":"speech"}` when stored speech state changed and the client's wait for ready
speech should look again at once, or `{"type":"wake","topic":"location_catalog.sync_requested"}` when the server's location
catalog needs a fresh export (see "Location catalog export"), or `{"type":"wake","topic":"object_npc.settings_changed"}` when an object NPC's `private` or `talk_while_carried` setting changed (see "Object NPCs"), or `{"type":"wake","topic":"extensions.settings_changed"}` when an extension was enabled, disabled, or had its settings saved. Hints carry no message content, identifiers or secrets and grant nothing; an
unknown, malformed or oversized frame is ignored. The channel is one-way (server to client); a client sends nothing.
The client reconnects with a growing delay and never depends on the channel: a missed hint costs at most the normal
poll interval.

## NPC profile "Update now" (2026-12-11)

The NPC editor's **Update now** stores a request on the server and sends the wake topic
`{"type":"wake","topic":"profile.refresh_requested"}` (`notify-hint.schema.json`). The hint names no NPC. On it the
client sends one ordinary `profile_refresh` at once, without waiting for its next timed refresh, with the audible
nearby actors it would send for a manual nearby refresh, `include_narrator: false` and the extra v2 payload member
`"requested": true` (a JSON boolean; absent means false; v1 never carries it). The server keeps only the actors with a
waiting request from the last ten minutes, marks those requests sent and generates their dynamic profiles as for any
other refresh. When none of the actors has a waiting request, the answer is the usual
`profile_refresh_no_linked_profiles` acknowledgement and nothing is generated. An NPC that is not near the player
keeps its request until it expires; any later refresh that includes the NPC also answers it. A client without the
wake-up channel never sends `requested`, and an older client ignores the unknown topic.

## Game RPC over the wake-up channel (2026-11-20)

`rpc.game` is an optional v2 capability that lets the server make a bounded, allowlisted call to the running game over the
wake-up channel's WebSocket. It requires `notify.wake`; a client lists both unless its INI turns them off (`Server.WakeChannel`,
`Server.GameRpc`, both on by default since 2026-12-08). A
server that runs the channel and its RPC bridge answers the init status with `rpc_game: {"token": "<64 hex>"}` beside
`notify_wake`; otherwise no key is sent and the client never sends an RPC frame. Frames are `schema/rpc-frame.schema.json`
(`synth.rpc.v1`), one JSON object per text frame, at most 16384 bytes:

- `hello` (client to server, the first frame after the welcome hint): `session_id` and the `token`. The server accepts it only
  when the token was minted for that session; it then answers `hello_ack`. Any other first frame, or a wrong token, closes the
  connection. One RPC connection is bound per session; a newer one replaces the older.
- `request` (server to client): `id`, `method`, `params`, `deadline_ms` (100 to 10000). The method is one of the closed list
  `ping`, `session.info`, `inventory.player`, `world.nearby_items`, `game.state`, `quests.active`, `actor.inventory`,
  `actor.perception`, `actors.positions`, `bgl.letter.deliver`, `actors.positions.snapshot`, `npc.travel`, `npc.say`,
  `gesture.check`, `character.spawn`, `npc.order`, `automation.state`, `bgl.travel`, `narrator.cue`,
  `bgl.letter.collect`. A client
  answers a method it does not implement, or whose game feature is unavailable, with `method_unavailable` (fail closed).
  `params` are closed per method (`$defs/params`; an unknown key is refused, never dropped): `world.nearby_items` takes optional
  `radius` (1 to 5000) and `limit` (1 to 50); `quests.active` takes optional `playthrough_id` and `request_id`; `actor.inventory`
  takes `form_id` (`0x` and eight uppercase hex digits), `origin_plugin` and `playthrough_id`, and optional `request_id`;
  `actor.perception` takes the same keys as `actor.inventory`; `actors.positions` takes `actors` (1 to 20 objects of `form_id`
  and `origin_plugin`), `playthrough_id` and optional `request_id`; `bgl.letter.deliver` takes `playthrough_id`, `letter_id`
  (a positive integer) and `mode`: `deliver` also takes `from_name` (1 to 128 characters), `title` (1 to 120) and `body` (1 to
  4000), `status` none of them. `npc.travel` and `npc.say` take exactly `playthrough_id`, `session_id`, `request_id`,
  `form_id` and `origin_plugin`, then `action` (`visit`, `teleport` or `return`) or `text` (1 to 500 characters). The
  two NPC methods also accept an optional positive safe integer `errand_generation`. Errands require it and its
  exact echo. The dispatcher uses that generation or rejects the call. Older clients reject the extra key.
  `bgl.travel` takes exactly `playthrough_id`, `session_id`, `request_id`, `errand_generation` (required), `form_id`,
  `origin_plugin`, and the place as `location_form_id` and `location_origin_plugin`.
  `bgl.letter.collect` takes exactly `playthrough_id`, `errand_generation` (required), `letter_id` (a positive integer),
  `mode` (`ask` or `release`), `to_name` (1 to 128 characters) and `fee` (1 to 10000 caps).
  `gesture.check` takes exactly `session_id`, `request_id`, `plugin` (as in a line's `gesture`) and `form_ids` (1 to 32
  local FormIDs, `0x` and six uppercase hex digits), so a request stays within the client's 1024-byte receive limit.
  The snapshot parameters are defined below. `character.spawn`, `npc.order`,
  `automation.state` and `narrator.cue` are defined below. The others take none.
- `response` (client to server): the request `id`, then `ok: true` with a `result` object, or `ok: false` with a closed `error`
  code (`method_unavailable`, `invalid_params`, `busy`, `failed`). No free-text error crosses the wire.

Results (`$defs/result`, each a closed object):

- `ping`: `{"pong": true}`.
- `session.info`: `client_version`, `runtime_variant`, `runtime_version` and `methods`, the sorted list of methods this client
  registered for the session. A server calls a method only when it is on that list; a client that omits `methods` answers
  `ping` and `session.info` only.
- `game.state`: `state` (`running` or `paused`), `menu_open` and `frame_age_ms`, the time since the game thread last ran the
  client's frame hook. It never waits for the game thread, so it answers while the game is paused: a game menu, a SYNTH menu
  with menu pause on, or a game thread that has not run for 2 seconds is `paused`.
- `inventory.player` and `actor.inventory`: `items` (the same item object as the check_inventory action result),
  `inventory_observation`, `truncated` and `caps` when the bottle-cap stack was observed. `actor.inventory` also carries the
  `actor` identity and echoes `request_id`; an actor that is not loaded, or whose identity or playthrough differs, is `failed`.
- `world.nearby_items`: `items` (reference and base form, plugin, name, distance, count, value, weight, stealing, looking at,
  held), `nearby_items_observation` and `truncated`. At most 50 items; the client's own capture holds at most 32.
- The optional `quests.active` request field `dialogue: "choices.v1"` requires both scoped IDs. This read returns
  `session_id`, `playthrough_id`, `request_id`, `generation`, empty `quests` and `dialogue` instead of journal data.
  A null dialogue means unavailable. Otherwise the snapshot carries a serial, speaker, scene, quest, stage,
  one to four options (slot, player INFO, same-slot NPC INFO, words), selected player INFO or zero and a reply flag.
  In v1 these eight fields and four option fields are exhaustive. Known disabled options are omitted,
  retaining slot numbers. An empty list becomes null. The flag records a subsequent matching NPC subtitle
  in the same phase and stage, without proving a dialogue link. Polling cannot extend a serial beyond 45 seconds.
  Request `dialogue: "choices.v2"` with the same IDs for optional option `button` (boolean, absent when unknown)
  and optional dialogue `previous` (positive integer `serial`, `scene`, `info`, `reply` for the immediately preceding
  observed player and NPC pair at a declared scene transition). Disabled options remain visible in v2.
  Neither version activates a line. Only an initial game `invalid_params` permits a fresh v1 request within
  the original deadline. Pin that format for subsequent checks. Both views share a single suggestion claim.
  All form IDs in this snapshot are numeric and restricted to this runtime generation. Older clients can refuse the read.
- `quests.active`: `session_id`, `playthrough_id`, `quests` (`quest-state.schema.json`), `active_quests_observation`,
  `truncated`, and `request_id` when the request carried one. A `playthrough_id` that is not the running playthrough is `failed`.
  The client includes `generation` from the same game-thread snapshot as the player. Older replies without this field
  remain readable for display but cannot verify a load for Stop all AI quests.

- `actor.perception` (flat and VR 1.2.72 with `[VRContext] PerceptionScan`): what one loaded NPC has in front of its eyes. `actor` (as in
  `actor.inventory`), `tags`, `perception_observation` (`complete`, or `partial` when the scan hit a bound), `fov_degrees`,
  `range` (game units), `truncated`, and `request_id` when the request carried one. A tag is `kind` (`person`, `creature`,
  `item`, `container`, `door`, `furniture`, `terminal`, `activator`), `display_name` (1 to 80 characters), `bearing` (`ahead`,
  `ahead_left`, `ahead_right`, `left`, `right`, relative to the NPC's heading), `distance` (game units), `height` (`level`,
  `above`, `below`), `flags` (`player`, `dead`, `hostile`, `in_combat`, `sitting`, `sleeping`, `weapon_drawn`, `teammate`,
  `locked`, `in_reach`) and, for a person or creature only, its `form_id` and `origin_plugin`. A person or creature is kept
  only when the NPC's own detection reports a line of sight to it. Current flat clients also check the line from the NPC's eyes
  to an object's bound center inside the cone and range. Older clients only checked the cone and range.
  Inconclusive object checks can make the observation partial. At most 24 tags, nearest first.
  The scan inspects at most 64 actors and 512 references of the NPC's cell. An actor that is not loaded, or whose identity or playthrough differs, is `failed`.
- `actors.positions` (flat only; VR never lists it; Background Life, 2026-12-11): where the asked-for NPCs are, loaded or
  not. `playthrough_id`, `request_id` when the request carried one, `positions`, `missing` (the indexes of the asked-for
  actors this game does not have: gone, not an actor, or defined by another plugin) and `truncated`. A position is
  `form_id`, `origin_plugin`, `loaded` (its 3D is in the world, near the player), `interior`, `dead`, `x`, `y`, `z` (game
  units, within one million) and, when the game names them, the `cell_*`, `worldspace_*` (exteriors only) and `location_*`
  form id, plugin and name (1 to 80 characters). An unloaded persistent NPC keeps the cell and coordinates the game last
  gave it. A runtime-created cell, worldspace or location is left out. A `playthrough_id` that is not the running
  playthrough is `failed`. The player (`0x00000014`, `Fallout4.esm`) is answered like an NPC (Background Life map,
  2026-12-11); an older client lists it as missing.
- `bgl.letter.deliver` (flat only; VR never lists it; Background Life courier, 2026-12-11): `playthrough_id`, `letter_id` and
  `state`. `deliver` keeps a letter an NPC wrote to the player until the player has been out of combat and every menu for a
  few seconds; the game's message box then says a courier brings it, and Read opens it. A letter the game already holds is
  never kept or shown twice: `deliver` and `status` answer its `state`, `queued` until the courier's box was shown,
  `delivered` after it, `read` once the player opened it. `status` answers `unknown` for a letter the game does not hold. A
  load, new game or main menu forgets every letter. No save loaded or another playthrough is `failed`; 16 unread letters
  held is `busy`.
- `bgl.letter.collect` (flat only; VR never lists it; Background Life courier fee, 2026-12-23): `playthrough_id`,
  `errand_generation` and `letter_id` echoed, `state` and `charged`. `ask` keeps the fee of a letter the player wrote until
  the player has been out of combat and every menu for a few seconds; the game's message box then asks for the caps, or for
  what the player carries when that is less. `state` is `waiting` until the player answered and the caps were taken, `paid`
  with the caps taken in `charged`, `free` (released, or the player carries none), `declined`, or `unknown` when the game
  could not verify what was taken. `charged` is 0 for every state but `paid`. `release` ends a question
  whose caps are not taken yet as `free`; a settled one keeps its state. A letter is asked for and charged at most once per load. A load, new game or main
  menu forgets every fee. No save loaded, another playthrough or another generation is `failed`; no room is `busy`.
- `npc.travel` (flat only; VR never lists it; NPC editor, 2026-12-18): the five ids and `action` echoed, `outcome` and
  `can_return` (a marker is kept for the NPC now). `visit` moves the player to the NPC; `teleport` (Bring here) places a
  persistent marker where the NPC stands, unless one is kept already, and moves the NPC to the player; `return` (Send back)
  moves the NPC to its marker and deletes it. The moves run through the game's own Papyrus `MoveTo` in one SYNTHWait call.
  `outcome` is `done`, `blocked` (a menu is open, the player or NPC is fighting, the NPC is hostile, in a scene, held by a
  quest alias, a companion or waiting for the player; Visit checks only the player and that the NPC is placed), `no_return`
  (no marker is kept, or it is gone) or `full` (16 NPCs already have one). A load or new game forgets every marker. Another
  session, the player, an `0xFF` form, an unknown NPC or another playthrough is `invalid_params` or `failed`; a move whose
  script did not answer before the deadline is `failed` and may still happen, so a server never retries it.
- `bgl.travel` (flat only; VR never lists it; Background Life, 2026-12-23): the request's keys echoed and `outcome`. Moves the
  NPC to the map marker of a Location with the game's own Papyrus `MoveTo`, only while neither the NPC nor the marker is
  loaded, so the player never sees it. `outcome` is `done` or `blocked`: a menu is open, or the player is fighting; the NPC
  is essential or protected, an animal or monster, dead, a companion, held by a quest alias, scene, wait or another SYNTH
  feature, or was brought by hand from the NPC editor; the marker is missing, disabled or not discovered. No marker is kept
  and the NPC's own packages go on. Another session, generation, NPC or playthrough is `invalid_params` or `failed`; an
  unanswered move is `failed` and may still happen, so a server never retries it.
- `npc.say` (flat only; VR never lists it; NPC editor, 2026-12-18): the five ids echoed and `state`: `sent` when the
  exact-speech queue (the one `SYNTHNative.SpeakExact` fills) took the line for the named NPC, loaded and alive in this
  playthrough; `not_sent` otherwise. Voice, subtitles and lip movement then follow the `external_tts` trigger route.
- `gesture.check` (flat only; VR never lists it; imported gestures, 2027-01-27): `session_id`, `request_id` and `plugin`
  echoed, and `states`, one `form_id` and `state` per asked-for record in order. `ok` means an NPC can play it: an IDLE of
  that plugin on the human behaviour graph, started by one of the reviewed one-shot events, with no parent idle, no
  conditions and a third-person human clip. Otherwise `plugin_missing`, `record_missing`, `not_idle` or `not_playable`.
  It reads records only and plays nothing. Another session is `invalid_params`.
- `character.spawn` (Create Character, 2026-12-21; flat only, VR never lists it): exactly `playthrough_id`, `session_id`,
  `request_id` (the UUID ticket the open in-game menu minted), `creation_key` (UUID, one per created character),
  `name` (1 to 240 characters), `allow_new`, `character` (`face`: a Fallout4.esm face donor's six hex digits, `race`
  `human` or `ghoul`, `sex`, `protection` `normal`, `protected` or `essential`, `disposition` `neutral`, `friendly` or
  `hostile`) and `items` (at most 64 distinct Fallout4.esm item ids with `count` and `equip`). Optional `location` and
  `destination` are null or exact Fallout4.esm locations (`plugin`, eight-digit `baseid`). Omit both for legacy
  near-player placement without travel. The client places the
  character once per `creation_key`: a retry answers with the same actor, and `allow_new: false` never places another.
  The result echoes the four ids and adds `rid` (the placed reference, `0x` and eight hex digits), `complete` (every
  placement step verified) and `repeated` (an earlier placement answered). Current clients also return the registered
  `runtime_actor_id` UUID. Legacy receipts lacking it cannot prove which actor owns a reusable FF reference. The server
  confirms only the matching active runtime actor and profile in the requesting load. Only a spawn the open in-game menu forwarded
  may place anyone: `request_id` must be its unused ticket, else `invalid_params`, which also means nothing was placed.
- `npc.order` (automations, 2026-12-23; flat only, VR never lists it): exactly `playthrough_id`, `session_id`, `request_id`,
  `form_id`, `origin_plugin` and `action`, plus `arguments` for the actions that need them. `move_to` takes `target_form_id`
  and `target_origin_plugin` (an NPC, never the player); `give_item` takes those with `item` (1 to 255 characters) and `amount`
  (1 to 1000000); `give_caps` takes the target and `amount`; `go_to_place` takes `location`, `location_form_id` and
  `location_origin_plugin`. `wait_here`, `release_wait`, `follow_player`, `stop_following`, `take_a_seat`, `come_closer`,
  `return_home` and `sleep` take none (or an empty object). The performer is never the player or an `0xFF` form. The order goes
  through the same checks and the same handlers as that action of a dialogue reply. The result echoes the six keys with
  `state`, `detail` (at most 200 bytes, why an order was refused) and `at_place` (`go_to_place` only: the NPC is there).
  `pending` means the game has not confirmed it yet: ask again with the same `request_id`. An order is given once per
  `request_id`, so asking again never repeats a gift; the same `request_id` with another order is `invalid_params`. The client
  keeps the last 32 orders and gives up on one after 30 seconds. A load, new game or main menu forgets them all.
- `automation.state` (automations, 2026-12-23; flat only, VR never lists it): exactly `playthrough_id`, `session_id`,
  `request_id` and `actors` (0 to 8 distinct `form_id` and `origin_plugin`, never the player). One game-thread read answers
  the ids, `game_time_ticks`, `menu`, `player` (`in_combat`, `interior`, `cell`, `worldspace`, `location`), `actors` (`loaded`,
  `alive`, `in_combat`, `hostile`, `teammate`, `distance` in game units or null outside the player's area, `sees_player` or null
  when the NPC is dead, unloaded or out of sight range, `location`) and `missing` (indexes of NPCs this game does not have). A
  place is null or `form_id`, `origin_plugin` and `name` (possibly empty). It changes nothing in the game.
- `narrator.cue` (automations, 2026-12-23; flat only, VR never lists it): exactly `playthrough_id`, `session_id` and
  `request_id` (a lowercase UUID, the script line's id). The result echoes them with `state`: `queued`, or `refused` when the
  save has no selected private narrator or eight lines already wait. The line's words are not on this call. When the narrator is
  free the client sends one `narrator_turn` with trigger kind `automation` and that id. It drops a line after 90 seconds, and at
  a load, new game or main menu. The same id again never queues a second line.
- For an optional vendor chest sample, `actors.positions` additionally requires `session_id`, `merchant_generation`
  (active positive generation), `request_id` and at most two distinct stable NPCs. Echo all identifiers.
  A loaded living NPC may have `merchant_stacks` with one to six rows of `name` (up to 96 UTF-8 bytes),
  positive `count` and optional positive `base_value` in caps per item. These are observed stacks, never
  a barter quote or proof of availability. Omit unavailable data. Older clients reject the extra keys
  and the server continues without samples. Ordinary requests and replies are unchanged.
- `actors.positions.snapshot` is reserved for flat. Require explicit support in the bound session's `session.info`.
  Never substitute `actors.positions`. Send exactly `actors`, `request_id`, `session_id`, `generation`, `playthrough_id`,
  `context_request_id` and `context_sequence`. IDs use the recent history ID syntax. Both counters are positive safe
  integers. Use 1 to 20 unique placed non-player reference IDs with their origin plugins. Reject zero, player, FF,
  duplicate forms even under different plugins, and plugin names exceeding 255 UTF-8 bytes.
  At game-thread capture require the current session, generation, playthrough and latest acknowledged context request
  and sequence to match. Fail on a transition. Return those observed values and the exact call request_id with only
  `positions`, `missing` and `truncated: false`. Use the existing position fields and the actual reference file's plugin
  (no base fallback or copied input). Require exact plugin spelling. Reject a mismatched reference. Report unavailable references as missing.
  Require each requested form exactly once, either as one matching sample or as its zero-based missing index.
  Reject any foreign, duplicate, overlapping or omitted entry and any identity mismatch before using any sample.
  No sample clock is supplied. Check the complete encoded request before dispatch against the current 1024-byte
  WinHTTP receive limit. Refuse larger requests. Return `failed` for replies over 16384 bytes. Never trim.

Every result fits one 16384-byte frame. For truncatable lists the client drops list entries from the end until it fits and then sets `truncated`.
The VR client keeps its native 32-item inventory limit. Reads of game state run on the game thread and wait at most the
request's `deadline_ms`; a read the game thread did not run in time (for example while the game is paused) is answered `busy`
at the deadline, which normally arrives after the server's own timeout. The channel thread never waits longer than the
deadline, so wake-up hints keep flowing. No v2 version change: a recognized but unregistered method returns `method_unavailable`.
An older parser may ignore an unknown method entirely.

The server keeps at most 8 requests open, drops a request at its deadline, ignores a response whose id it did not send, and
rejects an oversized or malformed frame by closing the connection. The client answers only requests that arrive after
`hello_ack`, and never reads or writes game state outside the method it was asked for. Everything is still fetched and
delivered over the ordinary HTTP protocol; the channel carries no dialogue or speech.

## Dialogue turn replies through the queue (2026-12-10)

`message.outbox` is an optional v2 capability, listed with `message.queue` (`[Server] MessageQueue`). Only an init whose
status carries `message_outbox: true` grants it; an older server never sends the key, so the client behaves as before.
With the grant, the reply to every dialogue or narrator turn of this session (`input_text`, `input_audio`, `activate`, `trigger`, `action_result` and `narrator_turn` events: response start,
dialogue lines, actions, status, narrator lines, response end) is also stored, line by line in sending order, as a queue message with its own id, typed by its
line type and keyed by its line id. The reply still streams as before; the queue is how the client gets it again:

- **Replay.** When a stream breaks before its terminal line, the client reads `GET /api/v1/messages/?session_id=&request_id=`
  (`schemas/message-replay.schema.json`, `synth.message.replay.v1`): the request's unacknowledged lines, oldest first, each
  `{message_id, message_type, payload}` with the response line as `payload`, and `request_state` (`claimed`, `streaming`,
  `complete`, `failed`, `cancelled`, `unknown`). Lines are stored when the request's outcome commits, so the client keeps
  reading while the request is `claimed` or `streaming`, a `message_available` hint naming the reply's last line ends each
  wait early, and `unknown` or `cancelled` ends it. Lines it already took are skipped by `line_id`; the rest are handled
  exactly as streamed lines, so ordering and receipts are unchanged.
  The path keeps its trailing slash: `/api/v1/messages` is a directory on the server, so the web server answers the bare form
  with a 301 redirect, which the client does not follow.
- **At least once.** A queued line or speech result is returned again, by replay or by `GET /api/v1/messages/<id>` (200
  `delivered` again), until it is acknowledged.
- **Acknowledgement.** `POST /api/v1/messages/ack` (`schemas/message-ack.schema.json`, `synth.message.ack.v1`) with the
  session and `request_ids` (every queued reply line of those requests) and/or `message_ids` (speech results), at most 64 of each;
  204. The client batches them: after a reply ends and after a queued speech result is taken. An acknowledged message is
  never returned again; an unacknowledged one expires with the queue (600 seconds).
- **Load and reconnect.** A new generation cancels the session's queued work from older generations, so nothing from
  before a load is replayed. Within a generation, a reconnect replays only the request the client is still reading.

## Ordered Auto Chat speech

The optional v2 capability `dialogue.autochat_ordered.v1` promises that NPC playback and captions,
including failed and text-only replies, wait for the same turn's player line. With `MessageQueue`
enabled, the client lists it alongside `message.queue` and `message.outbox` if the 128-entry manifest
has room. The initialized set must match each request. Only streaming owned turns with all three
capabilities and an enabled server queue can send pending player speech. Otherwise the server
synthesizes configured player speech synchronously. The existing speech message ID identifies a
queued result. No new response field is required.

## Queued speech results (2026-11-20)

`message.queue` is an optional v2 capability (`[Server] MessageQueue` in the client INI). When the server's durable queue is
on and the session listed it, a dialogue line's `speech` block carries `message_id`. The client fetches
`GET /api/v1/messages/<message_id>` (`schemas/message-result.schema.json`, `synth.message.v1`): the first fetch of a completed
message answers 200 `status: delivered` with the owner (`session_id`, `request_id`, `generation`) and the
`synth.tts_status.v1` `payload`; every later fetch answers 409 `delivered`, a message still being made answers 409 `pending`,
and `cancelled`, `expired` or `unknown` answer 404. The `message_available` hint (`{"type":"message_available","message_id":N}`)
tells a connected client to fetch at once; it names the id and carries nothing else. Without the channel the client polls,
and it drops a result whose session or generation is no longer current. A server or client without the capability keeps
polling `GET /api/v1/messages/<cache key>` exactly as before.

## Location catalog export (2026-11-16)

`location_catalog` is a v2 event, `context_sequence` 0, granted by the capability `world.location_catalog`; the init status
carries `location_catalog: true` only when the init listed it and the server stores the catalog. Payload `mode` is `batch` (1 to 50 locations with `export_id`,
`sequence`, `final`) or `upsert` (exactly one location, first entry in a game session). A location is `ref`, `name`,
`keywords`, `markers` and optionally `editor_id`, `parent_ref`, `cleared`, `discovered`; every form is plugin-local
(`origin_plugin`, `local_form_id` as six uppercase hex digits, never a runtime form). An exterior marker carries its
`worldspace`; an interior marker has none. The server answers with status `location_catalog_accepted` and a JSON `detail`
of counts and per-record refusals, or refuses the whole request on a shape violation. The server stores the catalog
(`stored: true`, with `inserted`, `updated` and `unchanged`); a replayed batch is all `unchanged`. The init status that grants
the catalog also carries `location_sync: {"needs_sync", "reason"}` (`empty`, `never_exported`, `load_order_changed`, or `null`
when no sync is needed); the client exports when told to and never polls. Design: `docs/LOCATION-CATALOG.md` in Synthserver and `docs/design/LOCATION-CATALOG.md` in SYNTH.

## Explicit Everyone audience (2026-11-13)

`dialogue.everyone` is v2-only and is granted only with `control.menu`. Only an
init whose status carries `control_audience` grants it. Without that
acknowledgement the client does not offer Everyone, shows it as unavailable and
never falls back to a directed turn. A client that does not list the capability
receives no new field.

Status `control_audience` is exactly `{intent, reset_epoch}`: `intent` is
`normal` or `everyone`, `reset_epoch` a non-negative integer. Init returns
`normal` with the session's epoch; every init of an existing session advances it,
and a new session starts at 0. A negotiated `control_state` carries the current
value beside its unchanged `MODE|SLOT` detail. A missing value means unavailable,
and the client then disables Everyone.

`control` with `setting: "audience"` and `value` `normal` or `everyone` also
requires `dialogue.everyone`. It edits the session preference only and never
advances the epoch. Choosing `everyone` requires Standard or Shout mode. Everyone
is not a mode; Normal keeps the existing automatic and directed behavior.

An Everyone `input_text` or `input_audio` carries `audience_intent: "everyone"`
together with the acknowledged `audience_reset_epoch`; neither appears alone, and
there is no other intent value. Both require explicit `payload.control` with mode
`STANDARD` or `SHOUT` and a bound context sequence whose target is a member of
that context's captured audience. Normal input, triggers, action results and
tools never carry these fields, and they are independent of `intent:
"conversation"`. The target is the single responder the client chose
deterministically; the server makes one initial reply and no per-hearer dispatch.

Changing to any mode other than Standard or Shout resets every active session to
Normal and advances its epoch in the same transaction. The server's first
canonical claim refuses an Everyone input whose epoch is stale
(`audience_epoch_stale`) or whose mode no longer allows it
(`audience_mode_incompatible`). A replay of an admitted request returns its stored
outcome unchanged. A pending dashboard change to Normal does not revoke an
acknowledged Everyone before the game refreshes its control state.

## Addressed actor SPECIAL values (2026-11-13)

`context.actor_stats` is optional for flat and VR. A v2 init that lists it is
acknowledged with status `actor_stats: true`; a client sends
`actor_states[].actor_stats` only after that acknowledgement, so an older server
never receives the key. The client captures it on the game thread for the exact
selected actor (form, origin plugin, base and playthrough re-resolved), never by
name. `observation: "base_current"` carries seven SPECIAL entries, each as
`base` (engine base value) and `current` (with active modifiers), finite numbers
bounded between -1,000,000 and 1,000,000. Zero and fractions are preserved. An unreadable entry is
null (unknown); other readable entries survive. `observation: "unavailable"`
with no `special` also represents a wholly unavailable observation. The engine's
permanent value is never reported as base. The server keeps it only in the
bound session context snapshot and renders it as the actor's skills; it is never
written to the NPC profile.

## Actor condition (`context.actor_condition`)

`context.actor_condition` is optional for flat and VR and v2-only. A v2 init that lists it
is acknowledged with status `actor_condition: true`; a client sends
`actor_states[].actor_condition` only after that acknowledgement, so an older server never
receives the key and an older client simply never sends it. It is captured on the game
thread for exactly the deep-captured actors (the player and the selected NPC), never by name.

`observation: "unavailable"` carries nothing else. `observation: "observed"` carries all of:
`radiation_percent` (0..100 or null when unreadable; the radiation actor value as a ratio of
the permanent health value, not verified against the HUD), `addictions` (at most 8) and
`effects` (at most 8, `kind` `chem` or `effect`), each entry an exact form id, origin plugin
and a display name of 1..64 characters, `crippled_limbs` (unique, from `head`, `torso`,
`left_arm`, `right_arm`, `left_leg`, `right_leg`) and `truncated`, true when a cap, an
unreadable entry or a lost record means the lists may be incomplete. Empty lists with
`truncated: false` mean the read found none. Low health and power armor reuse the existing
`health_percent` and `in_power_armor` fields; they are not repeated. The server keeps the
value only in the bound session context snapshot and projects one bounded condition line.
It is never written to an NPC profile or history.

**Survival needs (`context.actor_condition.survival.v1`, 2026-12-24).** Flat, and VR only while
the VR Address Library maps `PlayerCharacter::GetDifficultyLevel`. The client lists it after every
other entry, only once the server took 256 capabilities and only together with
`context.actor_condition`. A server that also granted `actor_condition` acknowledges it with status
`survival_needs: true`; only then may an observed `actor_condition` carry `survival`, and only on
the player's row. `{"active": false}` means the game is not in Survival mode and carries nothing
else. `{"active": true, "hunger", "thirst", "sleep"}` carries each tier as an integer or null when
unreadable: hunger and thirst 0..5, sleep 0..6. Survival mode is difficulty 6; the tiers are the
Fallout4.esm actor values `HC_HungerEffect` (`0x00000855`, 0 Fed .. 5 Starving),
`HC_ThirstEffect` (`0x00000868`, 0 Hydrated .. 5 Severely Dehydrated) and `HC_SleepEffect`
(`0x00000828`, 0 Well Rested .. 6 Incapacitated) that the survival manager script sets to the tier
index. An absent `survival` means it was not read. The server renders it only in the same
condition line, and only while the snapshot says Survival mode is active.

## Confirmed NPC trade (2026-11-16)

An NPC may offer to sell the player one stack of one item it carries for caps. The offer is a
`barter` action (`action.barter`); the player answers in a Yes/Cancel box; only Yes moves anything.
On flat, `action.trade_confirmation` requires `action.barter`, `action.player_caps_inventory`
(and so the caps/paired-transfer contracts), `action.give_item_to`, `action.transfer_inventory`,
`action.inventory_observation` and `dialogue.turn_ownership`. On VR `1.2.72` it requires `action.barter` and
`action.vr_exchange.v1` (with its whole exchange contract): the player approves the sale once in the VR approval flow,
and its paired steps are VR exchange steps. Only an init whose status carries `trade_confirmation: true` grants it;
older acknowledgements never do.

**Offer.** An `action` line whose `payload.action` is `barter-action.schema.json`. It carries `reply_line_id`, the NPC's
own first dialogue line of the same response, and at most one offer is issued per response; the client shows no box unless it accepted
that line from the same turn, and a line carries one offer. The NPC is
`actor`, the captured Sole Survivor (`0x00000014`) is `target`, `arguments` are `item` (display name),
`item_form_id`, `item_origin_plugin`, `count` (1..99; the server offers 1) and `price` (whole caps,
1..100000), `deadline_ms` is 60000. The client's box stays up 45 s, and the server accepts a receipt for 5 minutes past the deadline
(a grace for speech queuing and transport), so a sale the client completed inside its window is never refused. The server issues it only for a typed or spoken turn (never rechat,
narrator or action-result continuations), only when the NPC's complete observed inventory holds exactly
one unequipped stack of that name (never caps), the price is at most ten times the stack's base value
(never below 25 caps) and the player's observed caps cover it. The offer is an ordinary action intent;
no new storage exists.

**Client.** The client never moves anything on receipt of the offer. It shows a confirmation box, and
discards the offer without a box if the generation, scene or actors no longer match. On Yes it
re-reads both inventories and caps and only proceeds when they still equal what the box described;
otherwise it reports a stale result. Cancel, a closed box and a timeout move nothing.

**Receipt.** Every outcome is one `synth.action.transfer-result.v2` (`inventory` = NPC, `recipient_inventory`
= player, both after the answer). `status` and `detail` are exactly one of: `succeeded` / `trade_completed`;
`cancelled` / `player_declined`; `cancelled` / `stale_cell_changed`, `stale_inventory_changed`,
`stale_caps_changed` or `stale_actor_unavailable`; `timed_out` / `expired`. The server accepts
`succeeded` only before the offer's deadline and, from the admitted context, verifies the item
and caps each moved exactly once (NPC item `-count`, caps `+price`; player item `+count`, caps `-price`).
An unverifiable success is reported to the NPC as unverified, never as a sale. The NPC is told the
outcome in a follow-up; client text is never copied into it.

## Native typed turn and speech receipts (2026-11-09, Stage 1)

`dialogue.native_turn` requires v2 and `dialogue.turn_ownership`. Only the init
whose status carries `native_turn: true` grants it; flat and VR both advertise it.
Entry point: the player types `/talk <message>` in the existing text entry. The
client strips the prefix, rejects an empty message or an unnegotiated session
locally with a notification, and sends the remaining text as `input_text` with
`payload.intent: "conversation"`. Intent is per turn and separate from session
capability; it requires `dialogue.native_turn`, `dialogue.turn_ownership` and a
bound context sequence, and any other value is rejected. Unmarked typed text,
including action requests (Wait, Follow, gifts, Jev), keeps its existing route
unchanged; capability alone never selects the native route.

A conversation-intent turn never falls back to legacy. Before admission the server
answers an ineligible request with terminal status `native_turn_ineligible` and a
reason detail: `conversation_mode_unsupported` (narrator or other non-addressed
modes), `target_missing`, `target_not_placed_reference` (dynamic `0xFF`),
`npc_not_registered` (no `actor_identity`-bound profile),
`llm_connector_unsupported` (non-`openaijson`, reasoning or quickstart-managed),
`load_order_identity_ambiguous` (a second identity row for the same plugin-local
reference). Voice is optional: a profile whose own TTS connector is absent or not portable is
still admitted, and a line whose speech cannot be queued is still delivered (see "Voice is
optional" below). There is no server-wide or other-provider fallback. Once
admitted, failure, empty, oversized (more than 12 lines, a line over 1000
characters, or 16 KiB total) or incomplete provider output ends the turn with a
terminal error; nothing is truncated. The route emits no actions; audio/STT,
rechat, diary and social paths are unchanged.

The character key is playthrough + lower-cased origin plugin + plugin-local
placed reference ID (6 hex digits, or 3 for `0xFE` light plugins), hashed as
`chr:<40 hex>`. It never uses a base NPC ID or name. Wire identities stay exact
(`0x` + 8 hex digits). Existing storage remains keyed by runtime full form ID; this
key does not repair continuity after a load-order change.

`speech_receipt` reports one terminal outcome for one emitted line:
`dialogue_request_id`, `line_id` (`<request>:dialogue:<n>`), the exact speaker
`character` and `outcome` (`audio_completed`, `text_presented`, `interrupted`,
`failed`). It is bound to the line's turn, generation and context sequence. The
server reads text and speaker from its own utterance record. Exact repeats replay
the stored state; a different outcome conflicts. Wrong request, line, character,
turn, generation, context or a retired session is rejected. Only spoken and
presented lines enter conversation history; generated, interrupted and failed
lines are never heard. The client sends `audio_completed` only after native audio
finishes. Receipts are not retried.

### Voice is optional

A `/talk` turn does not need a working voice. When the speaking profile has no portable TTS
connector, or one line's speech cannot be queued, the server emits that line's `dialogue`
without a `speech` block (the schema has always allowed this: text only) and the turn
completes normally. The same fallback applies to a line whose speech is queued but later
reports `failed`, never becomes ready before its deadline, or decodes to digital silence
(every PCM sample at zero level; the server refuses to publish such audio and the client
refuses to play it). No new field, capability or status code is involved. Cancellation still
ends the turn as before.

The client shows the caption of a text-only line for its reading window (about 1.5 s plus
55 ms per character, 3 to 30 s) and, once that window completes uncancelled, sends
`text_presented`. A caption that was replaced, cancelled, discarded or never reached its
reading window sends nothing, so the line stays unheard. The server stores `text_presented`
as `presented`, which inserts the same heard history row as `audio_completed` stores as
`spoken`. The reading window is the client's evidence that the line was shown, not an
acknowledgement from the renderer.

## Ordinary NPC delivery receipts

`dialogue.delivery_receipts` is optional, requires v2 and `dialogue.turn_ownership`
and is independent of `dialogue.native_turn`. Only the init whose status carries
`delivery_receipts: true` grants it; flat and VR may both ask. It never selects the
`/talk` route: unmarked typed text, server-transcribed voice, action results and
owned rechat keep their existing pipelines.

For such an origin that carries the capability, the server may mark one emitted
NPC `dialogue` line with `payload.receipt_required: true`. The marker is present
only when the final routed line (its exact bytes and hash, speaker, listener and
text) and a generated utterance for it were stored in one transaction. The line's
speech `utterance_id` may differ from its `line_id`. Ordinary enrollment requires
speech that is pending or ready when routed. Known text-only or failed speech
keeps emission-time history. If enrolled speech fails later, the line remains
unheard unless a valid presentation receipt commits. Narrator lines, generated player speech (`speech_role` player, including
Auto Chat, whose accepted input stays `received`), the captured player, `/talk`
lines, unregistered identities and dynamic `0xFF` references are never marked and
keep the existing emission-time history. A marked line has no history until an
accepted receipt: the client reports it with the existing `speech_receipt`, using
either receipt contract's capability, and only `spoken` or `presented` adds one
heard history row. Its text, speaker label, listener, mode, scene and hearers come
from the stored line and its origin, never from the receipt or the live scene.
Owned rechat may reserve a continuation of an enrolled parent only after that
exact line has an accepted heard receipt. The client also waits for that receipt.
An accepted receipt survives cancellation. Cancellation can revoke a pending
line before its first receipt commits. The marker is rejected without a bound identified speaker or
together with `native_turn`. Older clients and servers see no change.

## Conversation continuity and line lifecycle (`dialogue.conversation`)

`dialogue.conversation` is optional, requires v2 and `dialogue.turn_ownership`, and is independent of `dialogue.native_turn` and `dialogue.delivery_receipts`. Only the init whose status carries `conversation: true` grants it. Without that acknowledgement the client sends none of the fields below, and a server that does not know the capability ignores it.

`conversation_id` is a lowercase UUID (version 1-8, variant 8-b) that the client creates when a conversation starts. The server never creates or changes it. It is an optional payload field of `input_text`, `input_audio` and every `trigger` kind (rechat, ambient, NPC-NPC and the reaction kinds; the shipped client leaves it off `external_tts`, which its own endpoint voices), and it is stored with the admitted event bytes. Every response to such a request echoes it unchanged on its `response_start` payload, on both dialogue lanes, and only then; the client refuses a response whose echo differs from what it sent. Receipts, contexts, cancels and every other event never carry it. A conversation groups several rechat chains; it does not replace them. The server prefers same-conversation history rows when history fills its row limit (the prompt order stays chronological) and scopes cancellation by it. The client keeps it in memory only. A new generation (load or reconnect), a player cell change, an explicit cancel, a halt or a long idle gap end the conversation, and the next player request starts a new one.

Every delivered NPC line ends as spoken (`audio_completed` or `text_presented`), interrupted, skipped or failed. `skipped` is a new `speech_receipt` outcome for a line the player never heard because it was discarded before it started; it requires the capability, is stored unheard (like `failed`) and the stored receipt keeps the distinct outcome. `interrupted` keeps its meaning for a line cut off after it started; with the capability the line stays in context marked ` [cut off]`, and it is still never heard: it releases no rechat child and feeds no memory or relationship learning. Without the capability an `interrupted` line is never heard, as before. A client sends `interrupted` instead of `skipped` to a server that did not acknowledge the capability.

For new interrupted receipts, the context entry keeps the speaker and listener labels when available and uses `[cut off]` in place of the generated words. The receipt does not establish which words played. Existing history stays unchanged.

The `cancel` event has an extended form, accepted only with the capability. `{"scope":"conversation","reason":R,"conversation_id":ID}` revokes every in-flight or completed-undelivered request of that conversation in the session generation, exactly like a single-request cancel (completed player input stays as historical learning, its delivery is revoked); `{"scope":"request","reason":R,"cancel_request_id":ID}` is the single-request form with a reason. `R` is `player_cancel`, `dialogue_closed`, `conversation_reset` or `superseded`, and is recorded in the stored cancel event. Nothing a revoked request produces afterwards is delivered, enrolled or remembered. A receipt for a line of a revoked request is refused (`receipt_owner_mismatch`, HTTP 409) and the client never retries a receipt, so a line cut off by an explicit conversation cancel is deliberately not kept in context; only a line interrupted without a cancel is kept, marked ` [cut off]`. The bare `{"cancel_request_id":ID}` form and `halt` are unchanged.

## Player caps payment contract foundation (2026-09-08)

The flat client advertises this contract and requires its own acknowledgement
before native dispatch or paired receipt forwarding. The maintained and local-
compatible server branches support it. See the parity ledger for exact installed
artifacts and validation. Native tests and synthetic HTTP checks do not prove game
payment. VR never advertises or executes the payment action.

`action.player_caps_inventory` requires flat v2, `action.take_caps_from_player`
and all six caps/paired-transfer capabilities below. Only the complete, exactly
correlated `init_player_caps_inventory_accepted` acknowledgement grants this
contract. Older caps/transfer acknowledgements cannot authorize player debits.
v1 and VR reject the player-payment marker. Existing clients keep their old ACKs.

`take_caps_from_player` retains the receiving NPC as `action.actor` and requires
`action.target` to be the captured player, Fallout4.esm/Form0x00000014 in the same
playthrough. Arguments contain only required integer `amount` in 1..1000000.
The same strict amount/currency rules as GiveCapsTo apply, but inventory proof
must come from the player. Available NPC funds never substitute for player funds.
The model instruction requires player agreement, and the flat client asks again
before any caps move: a Give Caps/Cancel box names the NPC, the amount and the
player's caps. Cancel, Escape, closing the box or a turn that ends first sends
`cancelled` (`player_declined` for Cancel), an unanswered box `timed_out`, and a
client with no box `rejected`; only Give Caps runs the transfer. The server gives
the action a 60 s `deadline_ms`, like a confirmed sale, so the box can wait.

The paired receipt's `inventory` is the player donor; `recipient_inventory` is
the NPC receiver. Stored intent performer/target remain NPC/player. Receipt and
ancestry validation map those roles explicitly, preserving per-side availability,
original snapshots, dialogue speaker and recorded amount through follow-up.
Read-only rechat cannot issue payment. Cancelled/retired owners cannot publish
follow-up actions; exact duplicate receipts replay, while changed pairs conflict.
The client clears readiness before every new-generation init and on retirement.
Missing dependencies, an older ACK or a malformed response cannot grant payment;
the fully negotiated payment ACK also grants its lower caps/transfer dependencies.
Manual flat-game acceptance remains required before claiming working game payment.

## Caps transfer contract foundation (2026-09-08)

The flat client advertises caps and requires the exact acknowledgement before
dispatch or paired receipts. Matched client/server builds, cancellation/replay
probes and local installation are verified; manual gameplay acceptance is still
required. VR never advertises or executes caps. See the parity evidence ledger.

`action.caps_inventory` requires flat protocol v2, `action.give_caps_to` and all
four paired-transfer capabilities below. Caps require `init_caps_inventory_accepted`
or the fully negotiated player-payment ACK above; an older server's
transfer/equipment/Consume ACK is insufficient.
The caps marker is invalid in v1 or VR. Existing clients keep their original ACKs.

`give_caps_to` has the exact captured NPC donor and distinct NPC/player target.
Its wire arguments contain only a required JSON integer `amount` in 1..1000000.
The server checks one observed unequipped Fallout4.esm MISC(35) record0x0000000F,
with sufficient count, before intent writes. Labels and legacy NPC metadata cannot
identify currency. Partial inventory may prove this explicitly observed record;
unavailable or ambiguous inventory cannot. Accepted action ancestry, not the
original stale snapshot, supplies subsequent inventory decisions.

The raw model amount must be an actual integer: strings, fractions, booleans,
null, missing amounts, excess quantity and extra arguments are rejected.
The shared speech envelope's exact empty `item` placeholder is removed before
action encoding; nonempty item fallback is forbidden. Internal canonical decimal
command text becomes integer wire data. Native action catalog definitions override
legacy parameter shapes at runtime without rewriting stored v1 definitions.

Caps use `synth.action.transfer-result.v2`, with both owners and capabilities
bound to the recorded GiveCapsTo intent. Duplicate terminal replay must match
both observations. Single-actor receipts cannot substitute for a transfer;
missing legacy observations invalidate both earlier views. Recorded amount and
recipient survive tool/result follow-ups, including a failed or mixed-quality
receipt. Read-only rechat cannot issue caps mutations; an owned action-result
follow-up may do so after a fresh inventory check. This is server/fixture proof,
not proof that Fallout executed or conserved caps.

## Paired transfer receipt foundation (2026-09-08)

The flat client advertises paired transfers and requires the separate acknowledgement
before dispatch. VR never advertises or executes transfers. See the parity evidence
ledger for matched local installation and outstanding manual gameplay acceptance.

The distinct `synth.action.transfer-result.v2` receipt requires both `inventory`
(the donor) and `recipient_inventory`, each with an exact actor, whole item list
and independent complete/partial/unavailable quality. Both actors must be distinct
loaded FormIDs in one playthrough; names or different plugin labels cannot make a
self-transfer distinct. Existing single-actor receipt schemas remain unchanged.

`action.transfer_inventory` requires flat protocol v2, `action.give_item_to`,
`action.inventory_observation` and `dialogue.turn_ownership`. Each inventory is
limited to 32 rows, or 512 with `context.inventory_512`. The total encoded request
still has the ingress 1 MiB byte budget; encoding never silently drops rows.
The native encoder and PHP ingress validate both observations independently.

Persistence binds both identities to the recorded donor and target of GiveItemTo,
with the same session, turn, generation, context and capability ownership as its
parent request. Terminal replay must match both inventories. A single-actor v2
receipt cannot stand in for a transfer. A legacy receipt with no inventory evidence
invalidates both actors' previous inventory views instead of reviving the snapshot.
An unavailable observation for one actor does not erase valid evidence for the other.
Accepted ancestry updates the newest inventory per actor without rewriting captured
snapshots. These are wire/database guarantees, not proof of actual game transfer.

`init_transfer_inventory_accepted` acknowledges the four required capabilities
and individually requested lower inventory/event features, including Consume only
when its own markers were requested. Equipment or Consume ACKs never authorize
transfers. A complete, exactly correlated init is required; reinit and hard halt
invalidate readiness. Unready paired receipts are rejected before network traffic.

The server resolves recipients only from the owned captured context. Transfer
emission requires a distinct captured NPC donor and NPC/player recipient, one
playthrough, an item of at most 255 UTF-8 bytes, and an integer amount in 1..1000000.
Omitted legacy quantity means one; canonical decimal command text becomes a JSON
integer. Fractional, excessive, conflicting and extra action arguments fail before
intent writes. The native client further requires the exact observed usable stack
and sufficient count, then repeats live actor/stack/deadline checks on dispatch.

The client prepares the same byte-bounded paired inventory rows for its immutable
continuation snapshot and the wire receipt, preserving independent observation
quality. No mutation is authorized by preparation or acknowledgement alone.
Actual-main mixed transfer/rechat, cancellation, replay, conflicting receipts and
generation retirement pass on maintained and installed-compatible schemas. An
impossible client pair terminates only its owned turn; it never invents a receipt.
Matched local deployment and manual game proof are tracked separately in the ledger.

## Acknowledged consumption inventory (2026-09-08)

Consumption additionally requires `action.consume_inventory` and `action.consume`
alongside `action.inventory_observation` and `dialogue.turn_ownership` on a flat
v2 session. The marker is invalid without these prerequisites, in v1 or in VR.
`init_consume_inventory_accepted` acknowledges this full contract and individually
requested lower inventory/event features. An equipment-only or older ACK never
authorizes consumption. Failed, incomplete, cross-owner, halted or reset sessions
cannot retain consumption readiness.

Consume executes one exactly bound observed ALCH item through the flat native
adapter, then sends the same typed inventory receipt used by equipment. The server
requires Consume's recorded intent and both parent/receipt capability sets.
Terminal replay must be identical; conflicts and wrong actors/timelines fail closed.
Mixed action/rechat ancestry uses the newest whole-inventory observation for that
actor. Complete empty means known empty; unavailable or a missing legacy mutation
observation clears earlier inventory instead of restoring the original snapshot.
Follow-up tool text names the recorded item, never the actor's display name.

The source client dispatch and server contract are connected but Consume remains
unadvertised pending matched integration/cancellation tests and deployment gates.
This contract is not proof of native consumption, magic effects or game stability.

## Acknowledged post-action inventory (2026-09-08)

VR 1.2.72 v2 may request `action.equip_item` and `action.unequip_item` together with
`action.inventory_observation` and `dialogue.turn_ownership`. Only that complete set
and `init_action_inventory_accepted` enable VR single-actor equipment receipts (32 rows, or
512 when the init also listed `context.inventory_512`).
The VR acknowledgement grants no event, transfer or consumption features.

For v2 flat init requesting both `action.inventory_observation` and
`dialogue.turn_ownership`, `init_action_inventory_accepted` acknowledges the
accepted receipt and mixed action/rechat inventory consumer contract. Like the
existing hierarchical init markers, it also acknowledges individually requested
extended inventory, actor, player and quest features. It never enables a feature
absent from that init's capabilities.

The client requires a complete, exactly correlated three-line start/status/end
reply before allowing a typed inventory receipt. Requested capabilities alone,
older ACKs, v1, failed/truncated/cross-owner responses do not grant readiness.
A new initialization resets readiness; hard halt disables it. Explicit attempts
to send typed inventory before readiness fail locally, without network traffic.
Flat PluginSession advertises the equipment inventory capability; Consume has its
separate, still-disabled advertisement gate. Wire readiness is not gameplay proof.

## Canonical dialogue listener transport (2026-09-07)

An initialized session advertising both `dialogue.listener_identity` and
`dialogue.turn_ownership` may receive an optional `payload.listener` identity on
dialogue lines. It is resolved from the exact request-owned context using the same
route as rechat/history, before the final emitted line hash is stored. Speaker and
listener must be distinct identities in the same playthrough. Narrator, unknown,
ambiguous, self-addressed and uncaptured routes omit the field; omission never
means player or current crosshair. No names or latest actor registry grant authority.

V1 and clients without the capability retain byte-identical response framing.
Clients reject unnegotiated listeners, malformed identities and wrong request,
turn, generation or context owners before response callbacks. This transport alone
does not enable actor rotation; live actor eligibility and exact scene membership
must be checked by the native presentation consumer before any game mutation.

## Negotiated extended inventory transport (2026-09-06)

Optional v2 flat capability `context.inventory_512` permits up to 512 observed
inventory rows per actor. A complete, correlated init start/status/end response
with `init_inventory_512_accepted` acknowledges this extension and the existing
actor/player/quest features individually requested by that same init. It does not
enable unrequested features. VR 1.2.72 may list it with its VR equipment manifest;
there `init_action_inventory_accepted` or `init_vr_exchange_inventory_accepted`
acknowledges it, and it implies no flat feature. Other VR runtimes, v1,
missing-capability, malformed/failed init and older acknowledgements retain the
32-row wire limit. Every new generation resets
negotiation. Server ingress also requires the initialized session's exact capability
manifest; a context cannot add the extension after initialization.

V1 actor-state schema is unchanged. The v2 actor-state schema differs only in its
inventory limit and schema/reference identity. All identity, item, observation and
other actor-state validation remains intact. The core may own up to 512 rows;
transport support does not attest that the native adapter captured that many.

The worker copies actor states before applying the negotiated row limit. Any
truncation is explicitly `partial`. The JSON writer retains its 1 MiB byte bound;
a typed byte-limit failure permits halving the largest remaining inventory and
retrying encoding. Escaped string bytes and the final newline count toward the
HTTP ingress budget. Other JSON errors propagate. If even a context with no inventory
cannot fit, publication fails without sending it. Captured immutable snapshots
are never edited or joined to newer inventory observations.

This is transport preparation, not full inventory parity: native capture remains
32 rows with its existing structural bounds; ordinary prompt selection remains
12 principal / 4 equipped bystander rows. Bounded larger native capture, relevant
inventory retrieval, inventories beyond safety bounds, generated names, and manual
flat/VR acceptance remain separate unfinished requirements.

## Actor-event negotiation and bounded delivery (2026-09-06)

An opted-in v2 flat init receives a complete correlated start/status/end response
with `init_actor_events_accepted`. That marker acknowledges actor source history
and any requested existing player/quest features. It never enables an unrequested
capability. Old, malformed, truncated, wrong-owner or wrong-sequence responses
cannot enable actor delivery; every new generation resets support.

Actor contexts require an explicit `context_accepted` status before queue progress.
The client retains at most four immutable source captures. A worker splits only
between records to retain every subject and resolved secondary within the existing
16-state limit, including the player. Each fragment has its own stable serial;
retries retain its exact scene, records and serial while delivery age advances.
Complete acknowledgement or terminal validation/4xx rejection advances that
fragment; timeout, ambiguous response, 408 and 429 retain it. Stale completions
cannot consume another fragment. Halting the session stops admission and draining.

PluginSession owns this queue, exact retained-scene actor selection and bounded
background scheduling. Ordinary dialogue selection is unchanged. The constructor's
actor-availability gate defaults false; the flat host passes true only when its
exact-runtime native observers remain installed. It arms after negotiation and a
fresh owned scene, drains on the game pump and invalidates immediately on load or
retirement. Event-only captures bypass dialogue caches and nearby discovery; exact
loaded actor states use one nonblocking form-table lease and shallow copying.
Manual flat acceptance is still required; host wiring is not gameplay proof.
VR samples life transitions independently on its periodic world capture.

## Native actor-event source contract (2026-09-06)

Optional v2 capability `context.actor_events` permits `payload.actor_events`.
VR 1.2.72 requires `context.actor_events.resurrected.v1` and the `actor_resurrections` grant on
`init_accepted` or the negotiated VR equipment reply `init_action_inventory_accepted`.
Only peers also negotiating `context.actor_events.observed_death.v1` and
`observed_deaths: true` may report a death. Consecutive living and dead samples must agree on
cell, reference, handle, base and plugins. First-seen corpses can start a return watch only. No killer,
weapon, equipment change or player knowledge is inferred. Events between samples may be missed.
Encoding, admission and persistence now have the negotiated delivery path above.
Flat host capture is wired behind exact native availability and negotiation.
Actor-event reactions remain unimplemented; raw source is not NPC knowledge.

A batch has `batch_id=actor:<positive wire-safe serial>`, nonnegative integer
`age_ms` and 1-32 ordered events. Age measures delivery delay since the bound
scene; each event's immutable `capture_delay_ms` measures original callback to
scene capture (0-2000 ms). Retrying never replaces the scene or refreshes source
time. Batch IDs are scoped to session, generation and playthrough.

Each event carries kind (death/equipped/unequipped), canonical actor identity,
original secondary FormID, optional resolved secondary identity, optional base
item metadata, original reference, uint16 unique ID, capture delay and explicit
player knowledge. An unresolved nonzero killer ID stays nonzero with null identity.
Death carries no reference or unique ID. Its item is null, or the weapon of the
killer's last hit (form_type 43, WEAP) when the flat client remembered that hit
from the killer within 10 s; a hit with no weapon source, another attacker's
last hit or an unresolved form gives null. The item rides
`context.actor_events` (the v2 capability list is full), so client and server ship
together: an older server refuses a death item, and the flat client then resends that
batch once without death items and sends none for the rest of the session. Equipment carries no secondary actor;
base item labels do not establish stack counts, consumption or instance identity.

Kind `resurrected` needs `context.actor_events.resurrected.v1`, listed in the guarded capability tail.
The client sends it only after an init whose status carries `actor_resurrections: true`. On flat it reports an NPC whose
death this load reported and that is loaded and alive again on two polls 2 s apart (console resurrect, a script or a
mod), at most 32 watched per load. The client cannot see the server's registry: a deleted reference frees its slot,
and when full a runtime actor SYNTH never named gives way before any other. The server keeps only registered NPCs.
It carries no secondary actor, item, reference or unique ID and stays
`unavailable` knowledge. The server records "<name> has returned from the dead." once and stops telling that NPC's
death fact and its rumor.

VR retains up to 32 living and 32 return candidates among loaded, enabled, non-runtime NPCs in the current area.
One dead sample followed by two consecutive alive samples must agree on the save, generation,
reference, base and opaque handle. The handle stays local. A menu, missing sample, delay over
five seconds, clock rollback or jump of an hour clears continuity. VR requires the matching
actor state to agree with the reported transition and rejects player, dynamic and equipment records.

Admission resolves every named identity against exactly one enabled actor state
in the owned context. Only the player's own equip/unequip can claim
`player_equipment`; all other source records remain `unavailable`. Nearby
presence or later line-of-sight is not evidence of witnessing the earlier event.
Actor states remain bounded to 16 and require player/audience membership; future
delivery must retain all event identities without inventing witness eligibility.

Schema migration 20260906004 adds `synth_meta.actor_event_batches` for raw source.
Source insertion and the player-only `actor_equipment` history projection share
the context transaction. NPC events never enter that projection or eventlog.
Raw actor batches are removed from the shared prompt snapshot, not from stored
evidence. History is player-only, has no inferred location or NPC witnesses, and
obeys the existing context/save frontier. Duplicate batches retain their original
context and age; changed bodies/player identities conflict and roll back. Inactive
or wrong-generation owners cannot persist or reuse a prior batch receipt.

Optional flat dialogue.quest_reactions plus context.quest_tracking enables the closed
quest_updated trigger with positive previous_context_sequence less than context_sequence.
Only the exact latest earlier fresh journal of the same active player owner is eligible.
No instruction/text/capture_id is accepted. The server independently verifies tracked
objective change, active visible speaker and earliest admission per current journal.
Explicit init_quest_reactions_accepted also acknowledges requested quest events/tracking;
older ACKs never enable reactions. Existing RPG policy/chance/cooldown remain authoritative.
See `docs/QUEST-REACTIONS.md` in Synthserver and `docs/design/QUEST-REACTIONS.md` in SYNTH for eligibility and acceptance boundaries.

The event and streamed-response envelopes use v2. Context has a dedicated v2 payload
schema for the optional saved observation anchor. Other payloads, identities, actions,
speech and opaque media retain their v1 schemas in ../v1/schemas/.

Every v2 event requires context_sequence. It is a positive, previously acknowledged
snapshot_sequence for input_text, input_audio, activate, trigger, profile_refresh and
action_result; init, context, cancel and halt require zero. Context publication has its
own positive payload.snapshot_sequence. Sequences are publication order, not frame IDs.
They advance within one session/generation, whose first context fixes the playthrough.

A bound request selects exactly (session_id, generation, context_sequence), scoped to
the active playthrough. Missing, stale or mismatched bindings fail; there is no latest
snapshot fallback. The stored payload supplies immutable identities and display names.
Rechat must retain its originating binding. Action results must match the binding of
the request that emitted the action. Every response line echoes protocol_version and
context_sequence, including start/end/status lines; clients reject mismatched echoes.

Init pins the protocol version for that generation. Changing versions requires a new
init generation; v1 sessions keep their existing contract and latest-context behavior.
Visual capture and media transfer keep their independent v1 contracts; a describe
trigger still needs a v2 context binding. The base v2 binding uses the existing
immutable context_snapshots and canonical protocol_events keys.

An ambiguous display-name response is rejected rather than selecting a different
same-name actor from historical registry state. Canonical actor-profile isolation is
a separate remaining parity milestone.

Optional capability dialogue.turn_ownership pins a logical response chain to the
same turn_id and context_sequence through text/audio, rechat and action results.
Manual activation and non-rechat triggers may start a root too. A new root must use
a higher acknowledged context sequence; publishing context alone does not interrupt
the existing owner. An obsolete continuation fails with superseded_turn (HTTP 409).
Init resets ownership, and capabilities remain fixed within the generation. Clients
without this capability retain their prior behavior; there is no new envelope field.

Server migration synth_protocol_schema 20260904001 adds runtime owner fields and a
nullable session_id to worker_jobs. Cancellation is session/request/generation scoped;
late completion cannot replace cancellation. Halt and reload invalidate only their
session's work. Legacy jobs without session ownership are not guessed or cancelled
by another session's Halt. Guards check durable ownership at response, provider,
action-intent and deferred-speech boundaries. They do not yet abort an in-flight
provider connection or make all legacy memory/cache writes transactional.

Optional v2 capability dialogue.turn_cancel (alongside dialogue.turn_ownership) makes
cancel_request_id naming an acknowledged context publication cancel that logical
turn. Its exact session/generation/turn_id/context_sequence identifies the response
chain; ordinary request IDs and clients without the capability keep request-scoped
cancellation. The context execution becomes a durable cancelled anchor, so a delayed
root or continuation cannot start after the cancel wins the claim lock. Cancelling an
older anchor cannot invalidate a newer sequence, even with reused turn text. Worker
rows require matching payload.protocol_event.context_sequence for chain cancellation;
unattributable jobs are not guessed. No payload field or database column is added.

Optional v2 capability runtime.retirement permits Halt to create a halted session
record before its init claim has arrived. The normal session advisory lock and
monotonic generation rule then reject that delayed same-generation init. An explicit
higher-generation init may resume the session. This covers an init acknowledgement
lost during client retirement; clients without the capability retain the old unknown-
session rejection. No schema column or payload field changes. Retirement is bounded
best-effort signalling, not a guarantee when the server is unreachable or the process
is forcibly terminated.

Optional context.saved_anchor allows context payload.loaded_context containing
playthrough_id, session_id, generation and context_sequence. It identifies the last
acknowledged observation carried by the loaded F4SE co-save, not the current session
or the latest server row. All IDs/numbers are strictly bounded; the playthrough must
match the new context. The first context fixes this optional value for the generation;
later publications cannot add, remove or change it. v1 rejects the new field.

For reviewed history, a client may append `:save:<lowercase UUIDv4>` to its
otherwise fresh runtime session ID. The optional STMP version 1 record contains
16 random UUID bytes generated separately on each co-save write. Only a restored
identity with a valid anchor and one valid stamp can advertise it. The suffix
distinguishes saves of one observation. Copied co-saves share it. It is a
correlation ID visible to peers, never an authentication credential.

Playthrough Manager can bookmark a halted load through its last frozen context.
RESTORE selects a retained history parent for future matching loads and records
the previous selection for undo. The first accepted context freezes that choice.
Native history readers follow the selected parent under their usual visibility
rules. The published anchor remains unchanged for rollback and game state.
Missing or changed retained evidence disables the override. Older clients
continue with their original ancestry. History selection never replays actions.

Absence means no usable saved anchor (including legacy/missing/invalid/unsupported
records), not permission to infer one from game time. The server preserves this
metadata in the immutable context payload. Its explicit resolver requires the exact
session/generation/sequence, same playthrough and runtime lane; old retired sessions
may supply an observation, but missing or incompatible records return unavailable.
The resolver is groundwork for scoped history and is not yet used to select narrative
or memory history. No fallback, history deletion or legacy data reassignment is added.

This is not a unique save ID, complete dialogue frontier, delivery acknowledgement or
timeline lineage. Multiple saves may share one observation. Unfinished AI work and
later background writes are not proven saved by this pointer. Separate durable history
watermarks, branch ancestry and scoped reader/writer migration remain required.

Diary completion: POST the exact originally admitted diary_request event
to /diary_status.php, not /main.php. This is a read of that canonical owner, not a
new claim, replay, provider dispatch or save acknowledgement. Only v2 with the
original role/reason capabilities is accepted. Unknown/changed/retired owners
return HTTP409 diary_owner_unavailable; temporary read failures return HTTP503.
The response is exactly response_start, one status and response_end, retaining the
original request_id, turn_id, generation, runtime lane and context_sequence.
Status codes: diary_queued, diary_running, diary_ready, diary_failed,
diary_cancelled or diary_disabled. Ready requires every admitted job's validated
published result and source provenance, not just a ready worker flag. It does not
mean saved. A later acknowledged fresh context must include the completed result
before the client may advertise next-save inclusion. Earlier saved frontiers
remain unchanged. Polls never overwrite the original queued/disabled admission.

Batch status waits while any admitted job is running or queued, even if another job
has failed or been cancelled. Once every admitted job is terminal, an owner whose
initialized capabilities include diary.batch.status receives diary_partial when at
least one validated published result coexists with a failed/cancelled job. All-success
remains diary_ready; no-success remains diary_failed/diary_cancelled. Disabled roles
are not failed jobs. Owners without this capability retain the old terminal codes.
The capability is immutable session state, not an option added only when polling.
Native clients require it before sending a multi-role/actor batch and reject partial
status for a single selected role or an admission response. Partial success requires
the same fresh acknowledged context checkpoint as ready, but the completion notice
must say only successful entries are included in the next save. A status read itself
never advances the saved frontier or retries failed generation.

VR 1.2.72 offers action.vr_exchange.v1 with all six exchange operations, equipment,
inventory observation and turn ownership. Only init_vr_exchange_inventory_accepted
enables exchange. An equipment acknowledgement alone never authorizes it.
Every operation still requires local review and a second hold to approve.

VR 1.2.72 clients with the optional observer offer context.vr_quest_stage.v1.
Only a correlated v2 init status granting vr_quest_stage enables that feed.
Each quest_events batch carries one OnStageSet stage and item with visibility_sequence
zero. The same partial journal must contain the exact quest, plugin and current
stage with at least one displayed objective, partial visibility, no flat tracking
flag and no objective text. Without the journal extension the count stays at one.
No quest start, stop, failure, inferred change, historical witness, companion
learning or automatic reaction is authorized.
The ordinary batch retry and save ownership rules below apply.

With both context.vr_quest_stage.v1 and context.vr_journal.v1 offered and both
vr_quest_stage and vr_journal granted, a partial context quest can also carry
vr_journal. Its active boolean records Quest.IsActive() separately from running.
The additional context.vr_journal.v2 offer and vr_journal_v2 grant raise the
limit from four to eight rows. Both original grants are still required. A v1
peer receives at most four rows, prioritizing displayed witnesses.
Rows contain distinct 16-bit objective indices and their sampled
state (displayed, completed or failed). Only previously displayed indices can
report an outcome. active_objectives counts displayed rows only, a lower bound.
Terminal rows alone cannot witness a stage. A missing row proves nothing.
Reload, menu and grant loss clear local evidence. A new observation starts
from displayed rows. No historical objective is replayed into the new session.

VR 1.2.72 clients may offer context.player_events with context.vr_player_events.v1
(and dialogue.player_reactions, dialogue.party_reactions and the opt-in
dialogue.companion_combat_comments). Only an init_accepted status carrying
vr_player_events: true enables the feed; no flat status code implies it. Player
events, player_reaction and companion_combat_comment triggers then follow the flat
rules. A VR world_reaction trigger or offered candidates need dialogue.event_comments
with context.world_events.vr.v1 and the event_comments grant. Overheard and quest
reactions stay flat only. VR also lists session.save_created and, with the observer
quest, diary.automatic.sleep and diary.automatic.wait.

VR 1.2.72 clients may also offer context.vr_reading_text.v1 ([VRContext] ReadingText).
An init_accepted status carrying both reading_events and vr_reading_text: true lets a
VR reading_event be a book, magazine, terminal or terminal holotape with its text, read
from verified VR forms and TerminalMenu; without the token VR readings stay title-only
magazines. Paper notes stay flat only. A VR client lists session.save_rollback only for
[VRContext] SaveRollback; save_rollback then follows the flat rules unchanged.

VR 1.2.72 clients may also offer context.world_events.vr_detail.v1 ([VRContext] DetailEvents,
in the capabilities_max >= 256 tail) beside context.world_events, context.world_events.vr.v1
and context.world_events.activation.v1, plus context.pickup_minimum.v1. An init_accepted status
carrying both world_events and vr_detail_events: true lets VR send lock_picked, terminal_hacked,
items_crafted, settlement_built, player_perk_gained, player_illness, player_addicted, player
item_picked_up (respecting pickup_min_caps) and location_cleared world events. VR 1.2.72 clients
may also offer world.location_catalog and context.world_events.discovery.v1 ([VRContext]
LocationCatalog, in the capabilities_max >= 256 tail) for non-ESL location catalog exports and
location_discovered / location_cleared baseline diffing, dialogue.quest_reactions ([VRContext]
QuestReactions, status grant vr_quest_reactions: true beside vr_journal_v2) for quest_updated
reactions on vr_journal.v2 stage transitions, npc.drunk_stumble.v1 ([VRContext] DrunkStumble),
npc.hypnosis.v1 ([VRContext] Hypnosis), and runtime.frik when FRIK API v2 is enabled and loaded.

Native quest batches (optional v2 flat capability context.quest_events): a context may
carry quest_events with one batch_id and 1-32 ordered scalar transitions. Repeated
identical records are meaningful and are not collapsed. Stage retains its original
16-bit stage and 8-bit item; started/stopped carry only the native failed flag.
Stopped is not evidence of success. This transport is not an AI-reaction trigger.

visibility_sequence=0 binds visibility to this context. A positive sequence must
precede snapshot_sequence and resolve an immutable context in the exact same
session, generation, playthrough and player identity. Only a fresh complete/partial
quest journal with observed displayed objectives witnesses visibility. Cached,
unavailable, absent or unseen quests are rejected, not invented. Historical witnesses
can support stop events after disappearance; they do not replace transition stages.
No automatic fallback to another session, loaded ancestor or latest context exists.

History stores one quest_events row per batch in capture order, separately from
sampled quest_observation history. The current context's save frontier includes it.
An identical batch retry in the same owner is a no-op before witness resolution;
a changed batch or player under the same ID conflicts and rolls back admission.
The ID namespace resets with session/generation/playthrough. New-generation retries
must not replay old captures. Visibility failure or persistence failure rolls back
the entire context. Native delivery, witness retention and capability activation
remain client milestones; publishing this contract does not enable game hooks.

Quest-support handshake: an admitted v2 flat init advertising context.quest_events
receives exactly start/status/end with status code init_quest_events_accepted and
the init's unchanged correlation/sequence-zero owner. An init without negotiated features retains
init_accepted. A native client must receive this complete, correctly correlated
three-line acknowledgement before arming quest capture or publishing batches.
Ordinary dialogue remains available when an older server omits the support marker.
Malformed/failed/stale initialization never enables capture. Every new generation
clears the negotiated state; a previous session's marker grants no later authority.

Fresh-scene continuation contract (staged, not runtime-activated):
dialogue.rechat.scene requires dialogue.rechat.ownership and dialogue.turn_ownership.
A rechat using that capability must include payload.scene_context_sequence; without
the capability this field is forbidden. It is a positive safe integer strictly
greater than the immutable chain context_sequence. Parent request/line, turn,
generation and context_sequence remain unchanged. JSON schemas cover shape and
capability requirements; native/PHP validation additionally checks the cross-field
sequence ordering. Existing parent-only clients retain their existing contract.

Activation requires an explicit correlated server acknowledgement, a fresh
game-thread capture at dispatch, and an acknowledged immutable scene publication.
The server must resolve that exact scene in the same live session, generation,
playthrough and player identity, after the preceding scene and within a bounded
admission age. It must validate scene identity and the previous speaker before
profile selection or any provider work. Fresh audience/state must feed selection,
prompt context, listener routing, actions and witnessed history consistently;
history ancestry and one-child reservation still use the immutable parent chain.
No latest-context lookup, same-name substitution or silent stale-scene fallback.

The codec and ingress shape checks are published ahead of runtime activation.
Client defaults do not advertise dialogue.rechat.scene. Server preparation rejects
scene-bearing requests with rechat_scene_not_activated until the owned scene reader,
history projection and negotiated client handoff are implemented and tested together.

Physical scene capture uses optional payload.world.scene under dialogue.rechat.scene.
It contains exactly cell and worldspace. Each reference contains a nonzero form_id
and origin_plugin; interior worldspace is null, exterior worldspace is required.
The enclosing context supplies session, generation and playthrough ownership.
Display labels remain prompt context only. Missing file/reference metadata means
scene identity is unavailable, not an inferred cell or worldspace. Unnegotiated
peers receive the original world fields without scene. This data contract does not
remove the staged continuation activation gate above.

Fresh-scene initialization uses an optional boolean rechat_scene on the existing
v2 status payload. Only true on a completed, exactly correlated init acknowledgement
grants support. This supplements the existing init code so flat inventory/quest
acknowledgements retain their meaning; flat and VR scene readiness are independent.
A client offering dialogue.rechat.scene must refuse initialization without that
acknowledgement, not change its initialized capability manifest or silently use an
older scene. A new generation clears readiness. The v1 status payload is unchanged.

The client capture handoff is staged behind that readiness: the runtime host copies
the retained actor's scene outside PluginSession, then verifies session/generation
ownership before submitting it. Null, cancelled, replaced, changed-scene and older
than two-second captures are discarded. Publication remains on the network worker,
and only scene_context_sequence advances; the original turn and parent stay bound.
The server does not emit this acknowledgement and client defaults do not request it
until combined activation checks pass.

## Current combat target observations

The optional capability `context.combat_targets` adds actor-state `combat_target`
with closed fields `observation`, `actor` and `race`. Identified observations carry
the exact current opponent identity, displayed name and optional captured race
label. They require a live, enabled actor in combat and a distinct nonzero target
in the same playthrough. `none` and `unavailable` carry null actor and empty race;
neither proves combat ended or a kill. The target does not become an audience
member, witness or history reader.

A complete, correctly correlated init stream must explicitly acknowledge
`combat_targets: true` before a client sends this optional field. Unsupported
servers receive an ordinary context without it. v1 payloads are unchanged.
The v2 status schema also preserves the existing optional `rechat_scene` boolean.

Only the actual response speaker's current observation enters its dedicated
prompt, including a prepared NPC different from the scene focus. Generic prompt
states and structured internal/history copies omit all combat-target fields.
Immutable context evidence and request-local raw state stay intact. Empty,
ambiguous or old observations explicitly remain unavailable; they cannot infer
an opponent from nearby hostility, other actors' targets or older dialogue.

## Explicit NPC waiting

`action.wait_here` and `action.release_wait` are optional capabilities for owned player text/audio input. `wait_here` and `release_wait` address only the captured NPC, have an empty arguments object and no target. Narration and autonomous turns cannot issue them. VR requires CompanionOrders, both verbs, dialogue.turn_ownership, dialogue.native_turn, action.order_verified, action.vr_wait_verified.v1 and context.vr_wait_state.v1. The init response must grant native_turn and vr_wait before the client sends state or accepts Wait. Each VR command names its speaker's reply_line_id and has a 30000 ms deadline. VR uses four shared order slots and Wait packages 0x900 through 0x903. Group Wait stays flat-only. Waiting is temporary (at most 90 seconds); release removes SYNTH waiting without recruiting a follower. Existing clients omit both capabilities and retain their earlier action set.

## Companion orders

`action.follow_player`, `action.stop_following` and `action.take_a_seat` are optional on flat and VR. All five orders apply only to owned player text or audio input. Each requires `dialogue.turn_ownership`, `action.order_verified` and the individual order capability. VR 1.2.72 also requires `dialogue.native_turn` and an accepted initialization with `native_turn: true`.

The first three orders address only the captured NPC and have an empty arguments object and no target. The server names the order and nothing else: the game applies it through owned packages and the client reports a bounded physical receipt (`synth.action.order.result.v1`). Each order carries `reply_line_id`, the `line_id` of the same NPC's dialogue line it rides on. The client applies it once, only while that reply's turn is live; a cancelled, replaced or unmatched reply drops it. `stop_following` releases only SYNTH's own order and does not dismiss a native follower.

`action.set_pace` is the fourth order: its arguments are exactly `{"pace"}`, one of `walk`, `jog`, `run` or `default`, and the server offers it only while the captured NPC holds a SYNTH Follow order. The game moves only that order slot's own Follow package to the pace and puts it back to `default` when the order ends; its receipt adds `pace`. A refusal's detail starts with `no_follow_order`, `unchanged` or `records_missing`.

`action.follow` is the fifth order ("Follow Nick"): it carries one `target`, another captured actor the addressed NPC follows (never the player; the server sends `follow_player` for that), and an empty arguments object. The game checks the actor is alive, loaded, not hostile and within 1024 units in the NPC's cell or worldspace, and its receipt adds `follows_actor: true` and `target`. A refusal's detail starts with `target_unavailable` or `records_missing`. Clients that omit the order capabilities retain their earlier action set.

## Bounded ambient NPC exchanges

`dialogue.ambient_npc` opts an existing `bored` trigger into a public NPC-to-NPC origin. It requires `dialogue.turn_ownership`, `dialogue.rechat.ownership`, `dialogue.rechat.scene` and `dialogue.listener_identity`, plus explicit init acknowledgements `ambient_npc: true` and `rechat_scene: true`. It adds no trigger payload fields and does not fabricate a continuation parent. Older bored triggers retain their earlier behavior.

`dialogue.conversation_tuning.v1` (flat and VR) asks for the server's Settings > Conversations timing. An accepted init (`init_*_accepted`) answers with `conversation_tuning`: exactly `delay_seconds` (0 to 900, Next Conversation Delay) and `volume_percent` (1 to 60, Nearby Talk Volume). The client then waits that long after the last activity before a `bored` trigger (at least 5 seconds) instead of `[BoredEvents] TimerSeconds`, and plays an ambient exchange at that volume while the open microphone hears the player. Values are read once per init. Without the capability the field is never sent and older clients keep their INI timer.

`dialogue.speech_timing.v1` (flat and VR) asks for the server's spoken line timing. An accepted init (`init_*_accepted`) answers with `speech_timing`: `gap_ms` (0 to 3000, least time between two lines becoming audible), `variation_percent` (0 to 50, random change to that gap either way and to an overlap downwards), `overlap_chance` (0 to 100, how often a reply offered as `overlap` may start before its parent ends), `overlap_ms` (0 to 400, the most it may start early) and `voices` (1 or 2, NPC voices at once). `cancel_on_combat` is present only when the server setting replaces the game's own `[Behavior] CancelDialogueOnCombat`. The player's own lines never wait for the gap, and a reply that cuts its parent off ignores the gap, the chance and `overlap_ms`. A reply that may not overlap plays after its parent. Values are read once per init. Without the capability the field is never sent; without the field the client uses no gap, chance 100, 400 ms and two voices.

`audio.open_mic_settings.v1` (flat and VR) asks for the server's open mic settings. An accepted init answers with `open_mic`: `ignore_while_npc_speaks` (speech over an NPC line never starts a turn), `pause_in_combat` (the microphone closes while the player is in combat), `min_speech_ms` (0 to 2000, how long speech must last before it starts a turn) and `per_minute` (0 to 60 lines, 0 for no limit). `enabled`, `end_delay_ms` (300 to 3000) and `sensitivity` (100 to 10000, the game's own peak scale) are present only when the server setting replaces the game's own `[OpenMic]` `Enabled`, `EndDelaySeconds` and `Sensitivity`. A sentence already being heard finishes before the microphone closes. The game's mute key and push-to-talk are not affected. Values are read once per init. Without the capability the field is never sent; without the field the game's own settings apply.

`dialogue.silent_lines.v1` (flat only) offers to voice game lines that have no voice file. While Voice Silent Game Lines is on, an accepted init answers with `silent_lines`: `scenes` (scene lines too, not only dialogue menu replies), `wait_ms` (0 to 5000, how long a line waits for its voice before it stays silent) and `hold_choice` (new dialogue menu presses wait for a voiced reply). For each such line the client posts `synth.npc_voice.silent_line.v1` (`schemas/npc-silent-line.schema.json`, `fixtures/notify/valid/npc-silent-line*.json`) to `POST /api/v1/npc/silent-line`. The answer is `audio/wav` in the NPC's own voice, or `synth.npc_voice.silent_line.result.v1` with `disabled`, `skipped` or `failed`. A voice that arrives after `wait_ms` is not played but stays in the server's speech cache. Values are read once per init. Without the capability, or while the setting is off, the field is never sent and the client looks for no silent lines.

The client admits at most one idle origin after its configured activity interval, with current nearby eligible NPCs, no active player input, action, response or speech, and ordinary Stop/pause/cancellation controls. The server independently requires an exact claimed owner and context received within ten seconds of its claim, current profiles for both distinct captured NPCs, calm living participants and a calm player, public Standard mode and a sixty-second same-session origin cooldown. Unknown visibility requires proximity within 784 world units; observed blocked sight is excluded. Participants must also be within 784 units of one another. These are proximity checks, not proof that all walls or vanilla speech are observable.

The server owns the origin's exact speaker and listener. Model listener labels cannot redirect the emitted line to Player or another NPC, and frozen relationship routing uses that emitted line's actual hash and route. Only its real completed NPC line can authorize the existing finite profile-controlled continuation chain. Missing profiles suppress an origin; no provider profile generation or global-history fallback is used. Random continuation mode chooses among modes with an eligible captured reply, while explicit tight mode retains its addressee restriction. Private modes, probability, round limits and action policies remain in force.


`context.combat_contacts` is a flat-only v2 extension requiring `context.combat_targets` and `dialogue.turn_ownership`, with explicit boolean `combat_contacts` init acknowledgement. Without the acknowledgement clients omit the optional actor-state array. Up to eight current visual incoming-attacker observations belong only to the containing NPC; they never add conversation audience or historical readers. Contacts identify exact loaded actors targeting that NPC or the captured player, with native hostility, combat, range and selected-observer visual detection proof. An empty list does not prove absence of attackers. Other NPCs, player-selected targets, old encounters and general creature lore cannot substitute for this observation. VR does not offer this capability.

## NPC enemy awareness

`context.enemy_awareness` is a flat-only v2 capability requiring `context.combat_targets` and `dialogue.turn_ownership`, with explicit boolean `enemy_awareness` init acknowledgement. The optional actor-state `enemy_awareness` object contains at most eight current visible hostiles and eight disjoint recent observations. Current observations require the containing NPC’s positive visual detection, native hostility, loaded same-area actors and distance at most 2000 game units. They do not require combat or a target on the player. Recent observations expire after 30000 monotonic milliseconds and belong only to the exact NPC and current session/generation/playthrough. `seen_dead` means an earlier observed hostile was subsequently visually observed dead; it establishes no killer, victory or continued visibility. Stop, load and retirement clear the local cache. None of these identities becomes audience, witness membership or a generic historical payload. Unsupported/VR clients omit the field. Empty arrays do not prove safety or absence of enemies.

## Plugin-local location ancestry

`context.location_ancestry` is a flat and VR 1.2.72 v2 capability requiring `context.location_identity`, with explicit boolean `location_ancestry` init acknowledgement. Without the acknowledgement clients omit the field, so an older server never receives it. The optional `payload.world.location_ancestry` object requires `world.location_ref` and contains `end` and `chain`. `chain` holds one to eight objects with exactly `origin_plugin`, `local_form_id` and `display_name`: the player's current `BGSLocation` first, then each `parentLoc`, nearest first. `local_form_id` is `0x` and six uppercase hex digits, decoded by the client only through the loaded plugin that defines the form (the low 24 bits for a full plugin slot, the low 12 bits for a light `FE` slot). A form whose prefix is not its plugin's slot, whose plugin is not in the manifest, or that was created at runtime is never decoded. The first entry must be the same form as `location_ref`, and no `(origin_plugin, local_form_id)` pair may repeat, compared case-insensitively by plugin. Identity is that pair; equal display names from different plugins are different locations, and an empty display name is allowed.

`end` says why the parent walk stopped. Only `root` means the last entry has no parent. `unresolved` means its parent exists but could not be decoded, `cycle` means its parent repeats an earlier entry, and `depth_limit` (exactly eight entries) means the bound was reached. A reader must not infer parentage beyond the last entry. Ancestry describes where the captured scene is when the context was taken; it is not knowledge granted to any NPC, and it adds no audience or historical reader. It is stored only as part of the immutable context snapshot, so replaying the same context adds nothing new.

## Private narrator capability

`narrator.private.v1` is negotiated only with `context.saved_anchor` and `dialogue.turn_ownership`.
The init ACK must contain `private_narrator: true`. Without it, private commands fail locally and the legacy
`NARRATOR` mode remains unchanged. `narrator.schema.json` owns the closed payloads for `narrator_command`,
`narrator_turn`, `narrator_receipt`, `narrator_state` and `narrator_reply`.

Definitions have stable IDs and immutable revisions. A lane applies explicit revisions; context publications
capture its applied state by opaque ID beside the existing saved anchor. Loading restores that exact state,
including selection and transcript. `definitions` describes saved applied revisions; `available` is the live
authoring library. Selecting a definition explicitly applies its latest revision. The co-save format is unchanged.

Private input is committed before provider work. A reply carries its definition/revision and parent state;
only a matching completed-audio receipt of a current emitted turn advances the transcript. Interruptions,
failed output, editing, selection changes and replacement cannot publish a heard reply. Receipt replay is
idempotent; conflicting outcomes are refused. NPC `speech_receipt` identities and semantics are unchanged.

Private transcript content never enters NPC eventlog/history or derived journal sources. State replies contain
at most 24 transcript entries. `narrator_command` action `transcript` accepts a server-issued `cursor` for an older
page of that exact immutable state; a stale cursor is refused. Each page walks at most 24 parent links. Persona
prompt history follows a separate parent link, so another persona cannot displace it. A save applies at most 16
definitions; exceeding that bound is refused before changing its state.

`narrator.triggers.v1` adds `narrator_turn` kind `trigger` with `trigger.kind` `welcome`, `random`, `bored`, `quest`
or `readable` (only a readable carries the note's `text` and optional `title`, as quoted data). With the grant every
`narrator_state` lists the `triggers` the server's settings switch on. The server applies its switch, chance and
cooldown before recording anything; a refused cue ends with status `narrator_trigger_skipped` (detail `disabled`,
`chance` or `cooldown`) and no reply. An admitted cue is a normal turn: a recorded label, a reply and its receipt.
`narrator.smart_wait.v1` (flat, with exact rest observation) adds trigger kind `smart_wait`: the player's own
one-line description of a wait (`text`, at most 500 UTF-8 bytes, no control characters) and the game `hours` of
the finished, uninterrupted wait (above 0, at most 24). The client holds the description from `/narrator wait
<text>` and sends it once, after a wait (never a sleep) that reached its chosen end, in the same runtime generation.
Only a client with the grant is told `smart_wait` in `triggers`. The server's switch is the Narration page's Smart
Wait (off by default); it has no chance or cooldown, and the request ID claim keeps one reply per wait. The
description reaches only that narrator turn's quoted facts and the private transcript label, never NPC history.
Trigger kind `automation` (flat) answers a `narrator.cue` call and carries only its `cue_id`. It is never listed in `triggers`.
The server speaks the stored script line that id names, once, while its script runs in this session; otherwise it answers
`narrator_trigger_skipped` (detail `cue_unavailable`, or `disabled` when the narrator is switched off). It has no chance or
cooldown, and the lead voice speaks it.
Automatic comments have no capability of their own, because the flat v2 manifest is already full: with
`narrator.conversation.v1` a `trigger` turn may add `speaker_choice: true` (never with `object`, `addressed` or
`group`). `definition_id` still names the selected narrator (the lead voice). When the playthrough's conversation sets
Automatic comments to "Decision model picks" (`automatic: decide`), the chorus has two or more members and the cue is
`welcome`, `random`, `bored`, `quest` or `readable`, the server first admits the cue as above, then may let another
chorus member speak it with its own revision, profile, voice and persona chain. The answering `narrator_state` then
carries `chorus` (lead first), `routed_id` and `via` (`decided`, or `lead` when the lead voice keeps it), and the
client accepts a `narrator_reply` for `routed_id` only on a turn that sent `speaker_choice`. `smart_wait` and
`narrator_command` action `read` stay with the lead voice and report no chorus.
`narrator.roster.v1` adds `narrator_command` action `retire` with a `definition_id` the state applies: a new state
without it, unselected when it was selected (`narrator_not_applied` otherwise).
`/narrator talk <name>` has no capability of its own, because the flat v2 manifest is already full: it rides on
`narrator.roster.v1`. That adds `addressed: true` to `narrator_turn` kinds `typed`,
`voice` and `scene`, never with `object`: `definition_id` names an applied, unselected roster narrator, who answers
privately with its own profile, voice and persona chain while the selection and the shared transcript stay. The input
is recorded first; the reply joins only that narrator's chain on its completed-audio receipt. No guests or actions
follow. The answering `narrator_state` carries `addressed_id`. `narrator_command` action `transcript` with that
`definition_id` pages the narrator's own chain. Refusals: `narrator_address_unavailable` (no `narrator.roster.v1`),
`narrator_address_invalid` (selected or not a narrator) and `narrator_definition_unknown` (not applied).
`narrator_command` action `read` (flat; text and speech only) has no capability of its own, because the flat v2
manifest is already full: the event must list `context.reading_events` or `note.share.v1`. It takes `op` `start`,
`next` or `stop`. `start` reads the readable the player opened last in this session and generation: the newest
reading capture or note share whose text the server stored (a terminal entry, a shared note or a mod book). The text
never comes from the request; a magazine or holotape is refused with `reading_kind_unsupported`, nothing stored with
`reading_unavailable`. Passages use the companion reading split (600 characters, 8 lines). A `start` or `next`
answer carries a `narrator_state` with `reading` (`title` up to 120 characters, `status` `reading` or `finished`,
`passage`, `passages`) and a `narrator_reply` with the passage word for word in the selected narrator's voice; no
receipt follows. `stop` answers `reading` with `status` `stopped`. `next` and `stop` with nothing being read answer
`reading_none`; a companion reading aloud on this load answers `reading_busy`.

`narrator.actions.v1` (with `action.player_confirm`) lets a `narrator_turn` response to a typed or voice
turn carry one player-confirmed `action` line after its `narrator_reply`: `spawn_caps`, `spawn_item`,
`teleport_actor` or `bring_npc`, exactly as in "Player-confirmed actions" below. The client queues it for the confirm box once the
reply has played; its `action_result` binds to that narrator turn's `turn_id` and `context_sequence`, records the
receipt and gets no follow-up line. `teleport_actor` is the player's fast travel to a discovered map marker outside combat.
`bring_npc` (capability `action.bring_npc`, flat and VR `1.2.72` in the `capabilities_max >= 256` tail) brings one registered NPC the
player named to the player: `target` is that NPC (never the Sole Survivor), `arguments` holds only `target_name`, and
the game runs the NPC move (`TravelByFormIds`) after Yes. The NPC need not be in the captured scene.

`narrator.offers.v1` is the light web pairing. With the grant, `narrator_state` carries `offer` (`offer_id` and the
offered `definition_id`, `revision_id`, `display_name`) while the Narration page's update for this playthrough waits
(ten minutes at most), and `narrator_command` actions `accept_offer` / `decline_offer` take that `offer_id`. Accepting
applies the revision to the narrator this save already has, keeping the selection; `narrator_offer_unavailable` answers
an expired, answered or foreign offer. The notify wake topic `narrator.offer` asks the game to read its narrator state.

## Player-confirmed actions and action receipts (2026-12-08)

The narrator's cheat actions run only after the player says Yes: `director_command`, `spawn_caps`, `spawn_item`,
`teleport_actor`, `kill_target` and `bring_npc` (server codes DirectorCommand, SpawnCaps, SpawnItem, TeleportActor,
KillTarget, BringNpc).
The server's action registry (`managers/ActionsManager`) declares which actions need this; the client never decides.

**Capability.** `action.player_confirm` is flat, or VR `1.2.72` (asked in the VR approval flow), and requires
`dialogue.turn_ownership`. Only an init whose status carries `player_confirm: true` grants it; older acknowledgements
never do. VR `1.2.72` also offers `action.bring_npc` in its `capabilities_max >= 256` tail once its travel script bindings are ready. Each action still needs its own
capability (`action.spawn_caps` and so on). A game without the grant is never sent one of these actions: the server
refuses it before sending and keeps a `refused` / `confirm_unavailable` receipt for the narrator's next turn. On v1
the six actions are never sent.

**Action.** An `action` line whose `payload.action` is `confirm-action.schema.json`. `actor` is the captured Sole
Survivor (`0x00000014`): the game carries the action out for the player. `target` is a captured actor when the action
names one. `arguments` may hold `amount` (1..1000000), `item`, `item_form_id`, `location`, `location_form_id`,
`instruction` (DirectorCommand), `message` and `target_name`. `confirmation` is `{mode: "player_confirm", summary}`;
`summary` (1..200 characters) is the one line the game shows the player, written by the server from the action's own
return message, never from model or Action Editor text. `deadline_ms` is 60000.

**Client.** The client never runs the action on receipt. It shows `summary` in a Yes/Cancel box and discards the
action without a box if the generation, scene or actors no longer match. On Yes it runs the action (DirectorCommand
has nothing to run in the game: the server runs it on the receipt). Cancel, a closed box, new player speech and a
timeout run nothing.

**Result.** Every outcome is one `synth.action.confirm-result.v2` (`action-confirm-result.schema.json`) with a required
`receipt`. `status: "succeeded"` must carry `{outcome: "applied", reason: "command_run"}` and `applied` only goes with
`succeeded`. Any other answer uses the outcome and reason below. The server refuses a confirm result for any other
action and any other result for a confirm action (`action_confirm_mismatch`). For DirectorCommand the server hands
the instruction to the director only after a first `applied` / `command_run` receipt.

**Receipt.** `action-receipt.schema.json`, `{outcome, reason?}`, closed codes shared with chevo:

| outcome | reasons |
| --- | --- |
| `applied` | `command_run` |
| `cancelled` | `player_cancel`, `new_line`, `push_to_talk`, `interrupted`, `expired`, `replaced` |
| `refused` | `binding_mismatch`, `superseded`, `command_refused`, `confirm_unavailable`, `cooldown` |
| `expired` | `expired` |
| `failed` | none |
| `unknown` | none |

`synth.action.result.v2` and `synth.action.transfer-result.v2` may carry the same optional `receipt`; a receipt that
contradicts `status` is ignored and the status decides. The server stores one receipt per action
(`core_action_receipt`) and shows the actor's recent ones in its next prompt as `<action_outcomes>`. The client's
`detail` text is never stored or shown.

## Plugin actions (2026-12-11)

Capability `action.plugin`, v2 on flat and VR. Other F4SE plugins register actions with the game client through its
public mod API (`client/docs/design/MOD-API.md`). A client lists the capability only when at least one action was
registered before its session started, and sends the declarations in its init as `payload.plugin_actions`
(`plugin-actions.schema.json`): 1 to 16 of `{id, description, argument?}`. `id` is `<mod>.<action>` (a mod id of 1 to 24
and an action of 1 to 32 characters, each a lowercase letter then lowercase letters, digits or underscores), unique in the
list; `description` is 1 to 300 characters and `argument`, when present, 1 to 200 characters describing the action's one
optional text argument. Neither may hold control characters or be only spaces. An init carrying `plugin_actions` without
the capability is refused. Only an init status with `plugin_actions: true` grants it; an older server never sends the key.

The server offers each declaration to the model as the function `<mod>__<action>`, beside the built-in actions and after
every catalog filter, so no Action Editor row renames or widens it. The model's choice is one `action` line whose action is
`plugin-action.schema.json`: name `plugin_action`, capability `action.plugin`, the speaking NPC as `actor`, no `target`,
`arguments` exactly `plugin_action` (the declared id) and optional `argument` (1 to 255 characters, only when the action
declares one), `deadline_ms` 30000. A rechat or narrator turn never sends one. The client refuses a plugin action whose id
no loaded plugin registered, hands the rest to the registering plugin and reports its answer as an ordinary
`synth.action.result.v1`; no answer before the deadline is `timed_out`. Plugin actions have no receipt, cooldown or
catalog row.

### Flat Known NPC reads

Direct POST `/api/v1/settings/known` reads placements in the loaded playthrough. It grants no
edits and says nothing about presence. Group keeps its frozen wheel names. See the
[closed schema](schemas/settings-known.schema.json) and [paired examples](fixtures/known/valid).
Remove the single fixture line ending before sending. Use compact UTF-8 JSON in the exact
order shown, without duplicate keys or extra fields. Requests allow 1024 bytes and successful
replies allow 32768 bytes. The codecs also enforce byte limits and cross-message checks.

Both requests start with `type`, `session_id`, `playthrough_id`, `generation`, `context_request_id`,
`context_sequence`, `opening`, `request_id`, `query`, `offset`, `page_request_id`. Success echoes
these fields exactly. Query allows 0–64 bytes without control characters. Offset is 0–100000.

- `settings.known.page.v1` sets `page_request_id` equal to `request_id`. Success appends
  `total` and `items` with exactly `min(6, max(0, total - offset))` rows and distinct picks.
- `settings.known.detail.v1` keeps the page owner, query, offset and page request ID, advances
  `request_id` and appends the selected `pick`. Success appends only `item` to the common fields.
  Its nested pick must match the selection. Discard stale replies and refresh an expired page.

Each row contains `pick` (64 lowercase hex digits bound to the page and placement), `name`
(1–128 bytes), `plugin` (5–255 bytes) and `local` (six lowercase hex digits, nonzero).
Name and plugin exclude control characters and leading or trailing ASCII spaces.
Equal names can identify different placements. Select by pick only.

#### Assigned profile filter

Use the filtered format only with a flat paired menu grant that acknowledged
`menu.known_profiles.v2` with `menu_known_profiles` true. Otherwise keep the v1
request and reply shapes. The filter is read-only.

- `settings.known.page.v2` and `settings.known.detail.v2` append `profile` immediately
  after `page_request_id`, before any pick. Echo it in the same position. Null means
  All, including unassigned placements. An integer from 1 through 2147483647 matches
  only that stored profile assignment. Filter before counting and paging.
- Page success adds `choices` and `overflow` after `items`. Choices list distinct
  resolved assignments across eligible placements in this playthrough, independent
  of search text and page. Each has an ascending numeric `id` and nullable `label`
  of up to 128 Unicode characters. Identify a profile by ID even if labels repeat.
- More than 64 choices or more than 16384 bytes of compact UTF-8 JSON for the array
  returns an empty list of choices with `overflow` true for All. Reject a selected
  filter on overflow or disappearance. Never silently broaden the request.
- Detail keeps the original selector. The page digest also covers the assignments,
  choices and overflow state. Reject stale picks and require a fresh page on return.

#### NPC cards

Use the card format only with a flat paired menu grant that acknowledged both
`menu.known_profiles.v2` and `menu.known_cards.v3` with `menu_known_profiles` and
`menu_known_cards` true. Otherwise keep the v2 or v1 shapes.

- `settings.known.page.v3` and `settings.known.detail.v3` use the v2 request fields,
  including `profile`, and the v2 `choices` and `overflow` rules.
- A page returns exactly `min(16, max(0, total - offset))` rows. Each row adds, after
  `local`: `role` (the stored occupation, 0–128 bytes, no control characters or edge
  spaces), `profile` (the assigned profile ID or null for Global Settings), `favourite`
  and `locked` (booleans) and `portrait` (null or the base64 of a JPEG thumbnail of at
  most 24576 bytes, from the NPC's saved portrait). Look up the profile label in
  `choices`; show the ID when it is absent.
- The page digest covers the card fields and the saved portrait reference, not the
  rendered thumbnail. Detail returns the v1 `item` shape.
- A page reply is at most 655360 bytes.

### Flat model selection

POST `settings/profiles` with `X-Synth-Models: selection-v1` and `X-Synth-Request: edit-api`.
The [schema](schemas/settings-models.schema.json) reuses the eight flat publication fields.
Read with `settings.models.v1`. Save one selection with `settings.models.save.v1`, the next
request number, `expected` from the previous edit, `profile` (zero for Global), `field` and
`choice`. Zero clears an optional selection. A quick slot accepts 1–4 or zero, never an
occupied slot. The primary connector cannot be cleared. Requests are limited to 1 KiB.

A successful reply echoes the owner and includes `ok`, `edit` and `values`. Catalog entries
are ID and display label pairs (200 per kind). Up to eight modes add a Standard flag.
The first group is Global. Up to 256 profile groups follow. Each group's mode fields use
`mode` followed by the saved mode ID. The profile's `enabled` describes its fallback chain.
The server compares the publication, load, opening, nonce and row versions, then rotates
the nonce on each read or successful save. Limit replies to 512 KiB. A refusal or lost reply
never confirms a save. Older peers keep ordinary inspection and reject unknown messages.

### Flat profile editor

POST `settings/profiles` with `X-Synth-Profile-Editor: editor-v1` and `X-Synth-Request: edit-api`.
The [schema](schemas/settings-profile-editor.schema.json) reuses the eight flat publication fields.
`settings.profile.v1` reads `profile` (zero for the NPC default). `settings.profile.save.v1` sends
`profile`, `expected` (that profile's last read revision) and at least one change: `label`
(1–128 characters), `slot` (0–4, zero for none), `prompt` (up to 2000 characters), `set` (override
key to a boolean, number or option) and `clear` (override keys). `settings.profile.create.v1` sends
`label`. `settings.profile.delete.v1` sends `profile` and `expected`. Saves are limited to 8 KiB.

The server writes through the web Profiles page's entity and revision. Success echoes the owner
and includes `ok`, `outcome` (read, saved, created, deleted, conflict or refused), `message` for a
conflict or refusal, and `values`: up to 256 profile rows (id, label, slot, NPC and Narrator default)
and one profile. That profile has its revision, a label and prompt (null when too long to edit in
game), slot, defaults and the overridable settings. Each setting has key, label, type (boolean,
integer, number or select), `present`, the stored `value`, the `global` value, options for a select
and an optional range. The host keeps the revision and fills `expected`; the view never sends it.
A lost reply never confirms a write. Limit replies to 512 KiB.

### Flat NPC editor

POST `settings/profiles` with `X-Synth-Npc-Editor: editor-v1` and `X-Synth-Request: edit-api`.
The [schema](schemas/settings-npc-editor.schema.json) reuses the eight flat publication fields.
Both types send the placement the host resolved from the listed NPC: `actor` (`local-` plus six
hex digits, or a full form ID that is not a runtime actor) and `plugin`. `settings.npc.v1` reads.
`settings.npc.save.v1` also sends `npc` (the id the last read showed), `expected` (its revision)
and `columns`: at least one of core, npc_static_bio, appearance, personality, occupation,
speechstyle, voiceid, tags, worldknowledge_tags and emote_moods. Each is text of at most 8000
bytes; the voice type is one line of at most 256 characters. Saves are limited to 32 KiB.

The server resolves the placement as the web NPC handoff does and saves through the web NPC
editor's recorded edit. Success echoes the owner and includes `ok`, `outcome` (read, saved,
conflict or refused), `message` for a conflict or refusal, and `values.npc`: id, revision, name,
gender, race, base, refid, the assigned profile label (or null), goals and the ten editable
`texts`. Goals and texts are null when too long to edit in game. The host keeps the id and
revision and fills `npc` and `expected`; the view never sends them. A lost reply never confirms
a write.

### Flat NPC editor tabs

The same marked route and placement carry the Schedules and History tabs
([schema](schemas/settings-npc-tabs.schema.json)). `settings.npc.schedules.v1`
answers `available`, up to 32 `entries` (activity sleep, work or meet, `from` and `to` hours, `place` or
null, `once`) and `meetings`. Go To NPC, Bring Here and Send Back never reach the server: the host closes
Settings and runs the flat NPC move itself.

### Flat NPC editor History

The same marked route and schema carry the History tab. `settings.npc.history.v1` sends `offset` (a multiple of 25).
`settings.npc.history.add.v1` sends `text` (a note of 1 to 4000 characters) and answers saved or refused with a message.
Both answer `available`, `total`, `offset` and up to 25 `events`, newest first: `id`, `type` (dialogue, player.action,
npc.action, time.skip, editor.event or other), `time` (the Fallout date and time, or null), `text` and `recipients` (an
editor note's recipient count, else null). An added note is private to the NPC, which remembers it on later turns.

### Flat chat narrator library

POST `narrator/native`. The [schema](schemas/narrator-library.schema.json) reuses the eight flat publication
fields plus `definition_id`. `narrator.library.v1` reads the private narrator library and the full text of
`definition_id` (null for none). `narrator.library.save.v1` names the narrator it edits in `definition_id` and adds
`expected_revision` (both null for a new narrator), `name` (1–64 characters),
`personality` and `background` (up to 4000), `style` (up to 2000), `voice` (up to 128) and `profile_id`
(null for the server default). Only a save carries `X-Synth-Request: edit-api`. Bodies are limited to 48 KiB.

Success echoes the owner and includes `ok`, `outcome` (read, saved, created, conflict or refused), `message`
for a conflict or refusal, `definition_id` for a save, `narrators` (each live narrator's id, revision and
name), `shown` (the saved or asked narrator's id, revision, fields and profile, or null), `profiles` (id and
label) and `max`. Only one narrator's text travels, so a library of long narrators still fits. The host keeps each revision and fills `expected_revision`; the
view never sends one. A lost reply never confirms a save. Limit replies to 256 KiB.

### Flat profile inspection and assigned memory flag

Direct POST /api/v1/settings/profiles uses the Globals owner, direct transport, 1024-byte request,
flat session, grants and publication checks with type settings.profiles.v1. No actor or profile input.
Require a unique placed scene target. Success echoes the eight fields plus ok=true, revision (SHA-256
of projected values) and values. Limit 524288 bytes. No new init flag. Failed reads leave the panel empty.

Edit negotiation and save are fixture-only. Keep both the direct client's Profiles marker and
the server's management dispatch disabled outside fixtures. The eight fields are type, session_id,
playthrough_id, generation, context_request_id, context_sequence, opening and request_id.
Only a direct management request with X-Synth-Request: edit-api and the Globals checks may receive edit (64 lowercase
hex characters). It binds the current completed init, publication, opening, NPC assignment and slotted
profile row version. No edit means read only. The host keeps edit private and sends editable to the view.
Type settings.profiles.save.v1 adds expected (the last edit) and memory (boolean) to the eight owner
fields. Never accept a profile id or arbitrary metadata. Save updates only MIDDLE_TERM_MEMORY_ENABLED
("1" or absent) on the shared assigned profile before NPC overrides. Never change assignment.
A fallback default or unslotted profile cannot negotiate. Success echoes only the eight owner
fields plus ok, revision, values and fresh edit. Confirm the same assignment and requested flag.
On failure or timeout retain the disabled draft until Discard rereads. A lost reply may follow commit.
Each committed editable read or save replaces the session’s previous profile edit, even across openings.
Display-only reads leave it unchanged. Globals uses a separate edit.

Values contain assigned (boolean), stored slot (1–4), mode (slots, named or rotate), profiles (1–257).
Each profile contains positive id, label (128 characters), slot (zero for unslotted), current, default,
rotation and memory booleans, models (four connector presence booleans) and backups (0–3 configured
distinct alternatives to primary). One current row, the assignment or display default. Up to 256
slotted choices plus the current row. Page locally within one revision. No dialogue is executed.

## Worn gear

A flat v2 init listing action.worn_gear.v1, action.unequip_item, action.inventory_observation
and dialogue.turn_ownership can receive worn_gear=true in its inventory acknowledgement.
VR 1.2.72 v2 instead lists action.vr_worn_gear.v1 alongside the full VR equipment set.
It requires both init_action_inventory_accepted and worn_gear=true. The row limit is 32, or 512 with context.inventory_512.
The runtime-specific markers are mutually exclusive. Older servers ignore the VR marker.
Only then may unequip_item use arguments.worn, an ordered array of 2 to 10 distinct exact
0xXXXXXXXX:Name selectors with no target or other arguments. Single item strings remain unchanged.
One synth.action.result.v2 covers the batch. Failure can include verified earlier transitions
and an unavailable observation. Only complete evidence of every piece off and retained permits success.

## Automatic item descriptions

A flat or VR client may post `synth.item.describe.v1` (`item-describe.schema.json`) to `POST /api/v1/items/describe`
for an item the player looks at or carries. It names the base form by plugin, local FormID and runtime FormID (the local
ID in a full or light slot of that plugin), with the display name, a form type and the game's own text and stats.
The session and generation must be the active ones (409 otherwise). No capability is negotiated.

The answer is `synth.item.describe.result.v1` with one `outcome` and never waits for a model:
`disabled` or `no_connector` (send nothing more this session), `known` (it already has a description), `queued`,
`pending`, `described`, `tried` (failed recently) or `full`. The client reports each base form at most once per
session, one at a time. The server stores generated text only for items without a stock or authored description.

## Additive v2 extensions (orders, context, barter trade, restock, diaries, object NPCs)

All fields below are strictly optional and backward compatible with existing flat and VR v2 clients:

- **Order actions (`order-action.schema.json`, `response-line.schema.json`)**: Adds `go_through` (`action.go_through`,
  requiring `arguments.door` and optional `arguments.door_ref`), `end_order` (`action.end_order`, allowed as a group order
  with empty arguments for wordless order endings), and `travel_to` (`action.travel_to`, requiring `arguments.destination`
  with optional `location_form_id`, `location_origin_plugin`, and `anywhere` boolean).
- **Power armor orders (`order-action.schema.json`, `response-line.schema.json`)**: Adds `enter_power_armor`
  (`action.enter_power_armor`) and `exit_power_armor` (`action.exit_power_armor`), flat and VR, bound to the reply line,
  with no target and empty arguments; never group orders. The game picks the frame. The verified receipt
  (`synth.action.order.result.v1`) adds `in_power_armor` and `frame` (the entered frame, `0x00000000` on exit). The v1
  action name list carries both names so the fixtures validate.
- **Context exits & group selection (`context.schema.json`)**: Adds optional `ways_out` (up to 12 nearby load-door exits
  for `go_through`) and optional `group_roster_selected` boolean (distinguishing an explicitly selected group roster from a
  followers-only roster).
- **Barter and confirmed trade events (`world-events.schema.json`)**: Adds optional `items_transferred` event kind (sharing
  the `container_exchange` shape) and optional `trade` boolean on `container_exchange` and `items_transferred` events.
- **Silent player subtitle hold (`response-line.schema.json`, `status.schema.json`)**: Adds optional `speak_player_lines`
  boolean on response-line payloads and status frames.
- **Merchant restock RPC (`rpc-frame.schema.json`)**: Adds optional `restock` boolean on merchant-scoped `actors.positions`
  requests (requiring `merchant_generation`), replies, and per-actor `position_sample` entries.
- **Physical NPC diaries (`diary-page.schema.json`, `status.schema.json`)**: Adds optional `physical` boolean on
  `diary.book` requests, optional `physical_diary` metadata (`enabled`, `item_title`, `entry_limit`) on `diary.book.result`,
  and optional `physical_diaries` boolean on status frames.
- **Object NPC registration limits (`npc-add.schema.json`)**: Adds optional `base_name` (up to 128 characters) on
  `register` requests and widens `display_name` / registered `name` to 120 characters and `bio` to 2000 characters.
- **Narrator dynamic profiles (`narrator.schema.json`)**: Adds `"update_profile"` to `command.properties.action` (acts on
  the selected narrator; no `definition_id` override) and optional `dynamic_profile` (`{personality?, style?, goals?}`) on
  `narrator_state`, keeping generated fields separate from authored revisions.
- **Background Life combat encounters & loot (`rpc-frame.schema.json`)**: Adds flat-only game RPC methods
  `bgl.encounter.observe`, `bgl.encounter.apply`, and `bgl.encounter.loot` (VR returns `method_unavailable`) with bounded
  actor/item identities, UUID request/operation/observation IDs, consent `allowed` booleans, and idempotent receipts.
- **Player faction standing (`context.schema.json`, `event.schema.json`, `status.schema.json`)**: Adds optional
  top-level `player_standing` on v2 flat and VR contexts, only with capability `context.player_standing.v1` (listed last,
  so a full manifest drops it) and an init status carrying `player_standing: true`. It holds `observation` (`complete` or
  `partial`) and one to four `factions` rows: `faction` (`brotherhood_of_steel`, `institute`, `railroad`, `minutemen`),
  `hostile` (the faction's player-enemy flag, or an enemy reaction either way with PlayerFaction), optional `member`
  (flat only, effective rank 0 or more) and optional `rank` (Brotherhood only, the BoSPlayerRank global, 0 to 15).
  `complete` needs all four rows with `member`, so VR is always `partial`. Each faction appears once.
- **Merchant vendor-chest stock & caps (`context.schema.json`, `event.schema.json`, `status.schema.json`)**: Adds
  optional top-level `merchant_stock` on v2 flat and VR contexts, only with capability `context.merchant_stock.v1`
  (listed in the `capabilities_max >= 256` tail) and an init status carrying `merchant_stock: true`. Both flat
  (CommonLibF4) and VR (CommonLibF4VR) verify identical `RE::Actor::vendorFaction` (+0x330), `RE::TESFaction::vendorData`
  (`merchantContainer` +0x28), `RE::BGSInventoryList`, and `RE::TESContainer` layouts. `merchant_stock` holds `actor`
  (authoritative identity with `display_name`, matching an actor present in `actor_states` or `audience` of the same
  playthrough), `caps` (Bottlecaps `Fallout4.esm` `0x0000000F`, 0 to 10000000), `observation` (`complete` or `partial`),
  and `items` (0 to 24 deduplicated sellable base items, excluding Bottlecaps, each with `form_id`, `origin_plugin`,
  `display_name` up to 128 chars, `form_type` 1..255, `count` 1..99999, `value` 0..1000000). Stored nowhere in the
  database; rendered strictly from the turn's context snapshot as `<merchant_stock>` when the responding NPC matches
  the merchant (or attributed by merchant name for the Narrator).
- **Power Armor telemetry depth (`context.schema.json`, `event.schema.json`, `status.schema.json`)**: Adds optional
  top-level `power_armor_detail` on v2 flat and VR contexts, only with capability `context.power_armor_detail.v1`
  (listed in the `capabilities_max >= 256` tail) and an init status carrying `power_armor_detail: true`, and ONLY while
  the player is currently wearing Power Armor. Both flat (CommonLibF4) and VR (CommonLibF4VR) verify identical
  `RE::ActorValue::powerArmorBattery` (+0x190), `RE::TESObjectARMO` (`sizeof == 0x2E0`, `BGSBipedObjectForm` at +0x1E0),
  `RE::BGSInventoryItem::Stack` (`sizeof == 0x28`), `RE::ExtraDataList` (`sizeof == 0x28`), `RE::ExtraHealth`
  (`sizeof == 0x20`, `health` at +0x18), and `RE::BGSObjectInstanceExtra` (`sizeof == 0x28`, `values` at +0x18), plus
  verified VR Address Library IDs (`1176757` `ActorInPowerArmor`, `405390` `ActorValue::GetSingleton`, `277641` /
  `491493` inventory naming). Holds `observation` (`complete` or `partial`), optional `suit_model` (`1..64`), optional
  `paint` (`1..64`), optional `fusion_core_percent` (`0..100`), optional `fusion_cores_carried` (`0..9999`),
  `equipped_pieces` (`0..6`, non-broken mounted plates), `broken_pieces` (unique slots from `helmet`, `torso`,
  `left_arm`, `right_arm`, `left_leg`, `right_leg`), and `damaged_pieces` (unique slots disjoint from `broken_pieces`,
  `0 < ExtraHealth < 0.5`). Stored nowhere in the database; rendered strictly from the turn's context snapshot as
  `<power_armor_status>` when the player is wearing Power Armor (zero output when out of Power Armor).
- **Real Fallout 4 career misc stats (`context.schema.json`, `event.schema.json`, `status.schema.json`)**: Adds
  optional top-level `player_stats` on v2 contexts, only with capability `context.player_stats.v1` (listed in the
  `capabilities_max >= 256` tail on flat) and an init status carrying `player_stats: true`. On flat (CommonLibF4),
  reads live Pip-Boy `Data -> Stats` counters from `RE::PipboyDataManager::GetSingleton()->logData.statMap` under a
  non-blocking `TryEnterCriticalSection(&logData.pipboyDataMutex)` lock with a 30s TTL cache cleared on save load.
  VR (`CommonLibF4VR` `1c7b4fc8`) currently lacks a verified `PipboyDataManager` / `MiscStatManager` singleton
  relocation in the VR Address Library, so the live VR client does not advertise `context.player_stats.v1` (matching
  the flat-only gating of `context.world_events.radstorm.v1`), while the wire contract accepts `runtime_variant: "vr"`
  for forward compatibility. Holds `observation` (`complete` or `partial`) and a closed `counters` object of 23
  optional non-negative integer Fallout 4 Pip-Boy counters (`0..100000000`). Stored nowhere in the database; rendered
  strictly from the turn's context snapshot as a concise `<player_career_stats>` summary when noteworthy non-zero
  counters are present.
