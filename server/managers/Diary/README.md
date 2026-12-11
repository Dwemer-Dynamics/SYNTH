# Diary consent

Standing consent for automatic NPC diaries. An NPC diary written after a wait or a sleep sends that NPC's
recent history to the profile's diary connector without the player asking, so it needs the player's consent
for that exact destination first. Manual diaries, the player's diary and the narrator's diary need none.

## Scopes

| Scope | Granted for | Written today |
| --- | --- | --- |
| `party_wait` | diaries after the player waits (`diary_request` reason `wait`) | yes |
| `nearby_sleep` | diaries after the player sleeps (`diary_request` reason `sleep`) | yes |
| `nearby_wait` | reserved for nearby NPCs after a wait | no writer yet |

## How it works

- `core_wait_diary_consent` holds one grant per NPC and scope (`WaitDiaryConsent`, `WaitDiaryConsentDao`). Each grant
  stores the connector and a SHA-256 digest of the destination: NPC id, name and profile, and the connector's label,
  driver, URL, model, provider, service and key binding.
- `DiaryConsent::status()` shows that destination and its digest (the consent fingerprint). `grant()` needs
  `consent: true` and the fingerprint the player reviewed; it refuses with `destination_changed` when the live digest differs.
- Triggers delete a grant as soon as any digest input changes (connector edit, NPC rename or profile switch, the
  profile's diary connector). Changing the value back does not revive it.
- The gate runs twice. At admission (`synth_diary_prepare_npc`) a missing grant means no frozen input, no job and no
  provider call. Before the provider call (`synth_diary_run_job`) a grant revoked or spent since admission closes the job
  as `no_consent`, with no provider call and no diary row.
- Until the client reports wait completion, jobs are queued from the existing `diary_request` (wait maps to
  `party_wait`, sleep to `nearby_sleep`) in `core_worker_job`. Published diaries reach memory through the existing
  diary store and memory sources.

## Upgrade

Migration `Version20261208130000` keeps existing automatic diaries on: an NPC with automatic diaries on gets
`nearby_sleep`, and `party_wait` too when wait diaries are on, against its profile's current diary connector
(`granted_via = 'upgrade'`). New NPCs need an explicit grant.

## Where to change it

- API: `api/v1/diary/wait-consent.php` (`/api/v1/diary/wait-consent`, `/grant`, `/revoke`; POST only).
- UI: the "Diary consent" block on the SYNTH NPCs editor's Info tab (`ui/assets/npcs.js`, R13d), saved at once and not part of Save.

## Diary request event

`DiaryRequestEvent::admit()` answers the v2 `diary_request` event: it admits one generation job
(`synth_diary_admit_request` in `workers/Memory/Native/synth_diary_jobs.php`) and returns that admission stream, or
`diary_rejected` when nothing was queued. api/v2 `PipelineRouter` calls it.
