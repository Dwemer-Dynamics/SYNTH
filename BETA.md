# SYNTH 1.0.0 Release Notes

Release date: `2026-12-24`

## What This Is

- SYNTH is an AI companion and world-reactivity mod for **Fallout 4 (Flat)** and **Fallout 4 VR**.
- It has two halves that release together:
  - The game plugin package (`SYNTH.dll` for Flat or `SYNTHVR.dll` for VR, plus `SYNTH.esp`, `SYNTHWait.pex`, and
    lane-specific UI files).
  - The SYNTH server (`server/` + `protocol/`), backed by PHP, Apache, PostgreSQL 17 and background workers.
- Back up your Fallout 4 saves and your PostgreSQL database before installing or upgrading.

## Requirements

### Server

- Debian 13 (trixie) with PHP 8.4 (recommended; `composer.json` supports PHP 8.2+ at or above the patched runtime
  security floor documented in [server/install.txt](server/install.txt)), including `php-zip`, `pcntl`/`posix` (CLI),
  and `ffmpeg` (for voice-sample conversion, TTS transcoding and music previews).
- PostgreSQL 17 with the `pgvector` and `pg_trgm` extensions, using a UTF-8 database (`synth`).
- Apache 2.4 (`mod_rewrite`, plus `mod_proxy`, `mod_proxy_http`, and `mod_proxy_wstunnel` when proxying WebSockets).
- Composer (for installing locked production PHP dependencies).
- DwemerDistro deploys SYNTH automatically via `server/bin/distro-deploy.sh` and `/etc/init.d/synth`; for manual
  setups, see [server/install.txt](server/install.txt).

### Fallout 4 (Flat)

- Fallout 4 runtime `1.11.240`.
- F4SE `0.7.9`.
- Address Library for F4SE Plugins matching Fallout 4 `1.11.240`.
- Optional: **F4SE Menu Framework** (native in-game hotkeys, settings pages, chatbox and SYNTH Control menu).
- Optional: **PrismaUI for Fallout 4** (in-game overlay views; without it, SYNTH falls back to the system browser and
  INI configuration).
- Flat package details: [client/packaging/README-flat.txt](client/packaging/README-flat.txt).

### Fallout 4 VR

- Fallout 4 VR `1.2.72`.
- F4SEVR `0.6.21`.
- Fallout VR Address Library `v1.14.0` (earlier versions such as `v1.13.1` lack required addresses).
- Optional: **MCM VR** (VR controller, wrist, haptics, subtitle, gesture and FRIK settings pages).
- Optional: **FRIK** (read-only wrist Pip-Boy and held-item awareness).
- VR package details: [client/packaging/README-vr.txt](client/packaging/README-vr.txt).

## First-Start `SYNTH.ini` and Configuration

- Starting in SYNTH 1.0.0, release archives do not ship a pre-populated `SYNTH.ini` that could overwrite your settings
  on upgrade.
- On first start, `SYNTH.dll` (Flat) or `SYNTHVR.dll` (VR) creates `Data/F4SE/Plugins/SYNTH.ini` with safe
  loopback-only defaults (`BaseUrl=http://127.0.0.1:8087/synth/`, `AllowRemote=false`) if the file is missing. An
  existing `SYNTH.ini` is never overwritten.
- Place personal overrides in `Data/F4SE/Plugins/SYNTH_custom.ini`. Precedence order is `SYNTH.ini`, then VR MCM
  settings (`Data/MCM/Settings/SYNTH.ini`, VR only), then `SYNTH_custom.ini`.
- Never put API keys, passwords, or tokens in `SYNTH.ini` or `SYNTH_custom.ini`. Configure provider keys in the server
  UI (`Quickstart` or `API Keys`).

## Game PC and Server on Different Machines

`SYNTH.dll` and `SYNTHVR.dll` allow plain `http://` only for loopback (`127.0.0.1` / `localhost`). Any non-loopback
`BaseUrl` requires `https://` (`AllowRemote=true` with a TLS-terminated reverse proxy or Apache HTTPS virtual host):

```ini
[Server]
AllowRemote=true
BaseUrl=https://<server-host>/synth/
```

Open the server dashboard from a browser at `https://<server-host>/synth/ui/` (or `http://<server LAN IP>:8087/synth/ui/`
for LAN HTTP dashboard access). If you open the dashboard by a custom hostname instead of an IP address or localhost,
add that hostname to `$SYNTH_ALLOWED_HOSTS` in `server/conf/conf.php` (or the `SYNTH_ALLOWED_HOSTS` environment
variable). See [server/install.txt](server/install.txt), section 7.

Anyone who can reach port 8087 (or any proxy fronting `/synth`) has full control of SYNTH. They can change any setting,
use the API keys saved in it and install server extensions, which run code on the server. Expose port 8087 only on a
trusted network, bound and firewalled in the web server and host firewall (see section 7 of
[server/install.txt](server/install.txt)).

## Upgrading to 1.0.0 (No-Wipe Upgrade)

- SYNTH 1.0.0 consolidates pre-1.0 schema migrations into a single clean 1.0.0 release baseline without wiping existing
  user data.
- Before upgrading, back up your PostgreSQL database (`php bin/db-backup.php --scheduled`, the Database UI page, or
  `pg_dump -Fc`).
- Deploy the 1.0.0 server files while preserving `conf/conf.php`, `data/voices/`, `log/`,
  and `/var/lib/synth/`.
- Run `composer install --no-dev --no-interaction --prefer-dist`, then run `php tools/bootstrap-database.php` from the
  server folder. Pre-1.0 databases already at the pre-1.0 migration head are re-stamped onto the 1.0.0 baseline
  automatically while preserving NPCs, memories, diaries, profiles, and settings.
- Install the matching 1.0.0 Flat or VR client ZIP in MO2 or Vortex as a clean mod update (never mix Flat and VR files).
- Full release and rollback steps: [server/SERVER-RELEASES.md](server/SERVER-RELEASES.md).

## Known Limitations

- **Fallout 4 VR headset validation:** VR-specific features (motion-controller chords, wrist panel, haptics,
  directional subtitles, gestures, FRIK integration, and `[VRContext]` opt-in hooks) have been built and tested
  offline, but have not yet been verified in a headset.
- **Flat-only features:** F4SE Menu Framework pages, PrismaUI views, paper notes and terminal text reading, tracked
  quests, quest reactions, overheard dialogue, and detailed world events (locks, terminals, perks, illness, speech
  checks) are Flat-only in 1.0.0.
- **Vision (ITT) connectors:** Image-to-text connector support remains disabled pending paired in-game validation.
- **Manual updates:** SYNTH 1.0.0 does not include an automatic in-app self-updater; apply server and client updates
  manually following [server/SERVER-RELEASES.md](server/SERVER-RELEASES.md).

## Support

Ask in the Dwemer Dynamics Discord: https://discord.gg/NDn9qud2ug

## Uninstall or Roll Back

1. Disable the SYNTH mod in MO2 or Vortex.
2. Stop the SYNTH server services (`bash bin/synth-services.sh stop`).
3. Restore your PostgreSQL database backup if rolling back to an earlier server version.

Saves made with `SYNTH.esp` enabled may report missing plugin records after you disable it.

## Licence

GNU General Public License, version 3. See [LICENSE](LICENSE), [CREDITS.md](CREDITS.md),
[client/THIRD_PARTY_NOTICES.md](client/THIRD_PARTY_NOTICES.md) and
[server/THIRD_PARTY_NOTICES.md](server/THIRD_PARTY_NOTICES.md).
