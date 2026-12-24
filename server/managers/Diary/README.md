# Diary: narrator diaries, diary audio & NPC diary consent

## Narrator Diary

Open **Diaries -> Narrator Diary** in game or **Playthrough -> Diaries -> Narrator Diary** on the dashboard.
Allow diary requests for the active private narrator, choose **Preview events**, inspect the model destination
and witnessed Wasteland events, then choose **Write diary entry**. Each narrator starts off and no automatic
requests ever run.

The narrator's profile Diary Connector takes precedence over `CORE_CONNECTOR_DIARY` and `CORE_CONNECTOR_LARGE`.
The model receives the confirmed narrator's name, personality, background, and speech style, the Sole Survivor's
name, and up to 30 recent player-witnessed events (public player dialogue, quest objectives, and completed waits
or sleeps). Routes under `POST /api/v1/narrator-diary/{book,settings,preview,request}` require same-origin plus
`X-Synth-Request: narrator-diary`, enforce a 512-byte body cap, return `Cache-Control: no-store`, and re-verify
the SHA-256 `source_fingerprint` both before and after generation. Retired narrators remain readable in history.

## Diary audio playback

Select **Play** on any NPC or private narrator diary entry in the dashboard (or in-game flat UI) to read that
published entry aloud through the author's configured TTS voice. Each section is bounded to at most 300 characters
(`VoicePreviewManager::MAX_TEXT_CHARACTERS`, up to 32 sections) and bypasses text hooks and payload logging.
**Stop**, turning a page, changing authors, or reloading cancels playback and prevents further sections.

`POST /api/v1/diary/audio` requires `X-Synth-Request: diary-audio`, accepts `playthrough_id`, `session_id`,
`author_kind` (`npc` or `narrator`), author identifier (`character_id`/`npc_name` or `definition_id`), `entry_id`,
and zero-based `part` (`0..31`). It returns `audio/wav` with `Cache-Control: no-store` and `X-Synth-More: 0|1`.
No client text or voice override is accepted.

## NPC automatic diary consent

Standing consent for automatic NPC diaries. An NPC diary written after a wait or a sleep sends that NPC's
recent history to the selected diary connector without the player asking, so it needs the player's consent
for that exact destination first. Manual diaries, the player's diary and the narrator's diary need none.

The saved NPC settings read explains master and wait separately through NpcDiarySettings.
A wait of a party member needs both switches. An NPC near the player but not in the party (after a wait or a sleep) needs
Auto Diary and `AUTO_DIARY_NEARBY_ENABLED` (Nearby Waits & Sleeps, on by default; profile or global). No switch grants consent.

## Diary model

A relationship update, management repair or profile refresh on an existing NPC keeps the stored
`auto_diary_enabled` and `auto_diary_wait_enabled` values. An absent key stays absent so the NPC
continues to inherit that setting. These operations do not grant approval.

Global Settings → Global Connectors → Diary model is optional. None (0 or no setting) preserves the existing
defaults. The saved general setting is `CORE_CONNECTOR_DIARY`. Profile and NPC metadata cannot override it.

- NPCs use forced Player2 first, then the profile's Diary LLM, then the global diary model. An NPC without
  an assigned profile needs the global option enabled. No profile is created.
- Players use their own diary connector first, then the global model. With neither set, the existing summary,
  player, profiles and legacy driver rules apply. The player diary switch still gates all requests.
- Narrators keep their own profile rules. An unavailable explicit diary choice never selects a different model.
- Native automatic NPC jobs bind the reviewed destination, grant ID and exact grant time in the admission fingerprint.
  Renewing a grant or revoking and granting again cannot revive queued work. Older jobs without this binding cannot
  send. Changing the global setting invalidates grants made through it, even after switching back.
- The preview shows the endpoint origin and effective account, including a provider default. The full endpoint,
  connector settings, model and account revision are bound to the fingerprint. A missing model blocks automatic
  NPC approval. Player2 and KoboldCpp choose the loaded model themselves.

## Scopes

| Scope | Granted for | Written today |
| --- | --- | --- |
| `party_wait` | party members' diaries after the player waits (`diary_request` reason `wait`) | yes |
| `nearby_sleep` | diaries after the player sleeps (`diary_request` reason `sleep`) | yes |
| `nearby_wait` | diaries of NPCs near the player but not in the party after a wait; at most four per wait | yes |

## How it works

- `core_wait_diary_consent` holds one grant per NPC and scope (`WaitDiaryConsent`, `WaitDiaryConsentDao`). Each grant
  stores the connector and a SHA-256 digest of the destination: NPC id, name and profile, and the connector's label,
  driver, URL, model, provider, service and key binding.
- `DiaryConsent::status()` shows that destination and its digest (the consent fingerprint). `grant()` needs
  `consent: true` and the fingerprint the player reviewed; it refuses with `destination_changed` when the live digest differs.
- Triggers delete grants on NPC rename, profile changes and edits to the original destination fields. The fingerprint
  also checks the connector configuration and the key actually selected at its endpoint.
- Automatic NPC admission requires a grant. At claim time the worker freezes the approved settings in memory.
  The native and legacy writers both recheck selection, forced Player2 policy, grant and credential immediately
  before the driver call. Any mismatch blocks the call. Only the original settings can be sent, outside transactions.
- Until the client reports wait completion, jobs are queued from the existing `diary_request` (a wait maps to
  `party_wait`, or `nearby_wait` outside the party; a sleep to `nearby_sleep`) in `core_worker_job`. Published diaries reach memory through the existing
  diary store and memory sources.

## Upgrade

Migration `Version20261208130000` recorded upgrade grants for existing automatic diaries. Those fingerprints, and
any grant stored before the full-destination fingerprint, omit settings such as token limits and the effective account.
They no longer match and require fresh consent in the NPC editor. New NPCs need an explicit grant.

## Where to change it

- API: `api/v1/diary/wait-consent.php` (`/api/v1/diary/wait-consent`, `/grant`, `/revoke`; POST only).
- UI: the "Diary consent" block on the SYNTH NPCs editor's Info tab (`ui/assets/npcs.js`, R13d), saved at once and not part of Save.

## Diary request event

`DiaryRequestEvent::admit()` answers the v2 `diary_request` event: it admits one generation job
(`synth_diary_admit_request` in `workers/Memory/Native/synth_diary_jobs.php`) and returns that admission stream, or
`diary_rejected` when nothing was queued. api/v2 `PipelineRouter` calls it.

## Diary prompt upgrades

Wait, sleep, and manual NPC diaries send:

- The diarist's full profile, including identity (name, race, gender, occupation) and factions (`DiaryPage::buildNpcProfileContext()`).
- The previous diary page (when one exists) and the NPC's latest middle-term recollection (`DiaryPage::latestRecollection()`).
- Up to `DIARY_HISTORY_EVENTS` (5 to 60, default 30) recent history lines, including group conversation lines.
- Private first-person framing (`DiaryPage::PRIVATE_DIARY`) and plain-text output (`DiaryPage::NO_HEADING`) so the diary book writes the Fallout 4 date and time rather than the model.

## Physical NPC diaries (server read)

When `PHYSICAL_DIARIES_ENABLED` is enabled globally or on an NPC's metadata, the Fallout 4 client may poll `POST /api/v1/diary/page` with `{"type": "diary.physical", ..., "revision": "<sha256>"}`.

- Returns each opted-in diarist's 10 newest visible entries with Fallout 4 dates and times.
- A matching `revision` returns `unchanged: true` with an empty `books` array so unchanged diary text is not resent.

## Manual CLI (`tools/diary-request.php`)

From the `server/` directory, preview or inspect a manual NPC diary request with:

```bash
php tools/diary-request.php <npc_id|name> [--dry-run]
```

The tool inspects Auto Diary settings, builds the upgraded full-profile and recollection preview, and requires explicit confirmation before running any provider call.
