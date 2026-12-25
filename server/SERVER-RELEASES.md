# SYNTH Server Releases

## Versioning

SYNTH releases start at **`1.0.0`** (`2026-12-24`).

- `server/.version_number.txt` stores the semantic release version (for example `1.0.0`).
- `server/.version.txt` stores the release build stamp.
- `health.php` reports both fields (`version` and `build`) alongside database, migration ledger, catalog and
  background-service readiness.
- Client-server wire compatibility is governed by the versioned schemas in `../protocol/` (protocol versions 1 and 2).

## Official release feed

Stable server releases are published as non-prerelease GitHub releases on `Dwemer-Dynamics/SYNTH`. Pre-release and
development builds come from the `dev` or `unstable` branches and are not promoted automatically.

## 1.0.0 schema baseline and no-wipe upgrade policy

SYNTH `1.0.0` consolidates the pre-1.0 schema history into a single clean 1.0.0 release baseline migration.

- **Fresh installs:** running `php tools/bootstrap-database.php` installs the full 1.0.0 schema and syncs all shipped
  Fallout 4 catalog packs in one step.
- **Upgrading existing pre-1.0 databases:** databases already at the pre-1.0 migration head are re-stamped onto the
  1.0.0 baseline automatically without wiping existing NPCs, memories, diaries, profiles, or settings.
- **Safety rule:** always take a verified database backup before upgrading, and never pass `-Reset` to
  `tools/create-synth-db-wsl.ps1` on a live database.

## Pre-release audit and staging a server archive

Before cutting a server release archive, run the tracked source-tree audit from `server/`:

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\audit-release-tree.ps1
```

On the target Linux/WSL host, verify that the PHP runtime meets the patched security floor:

```bash
bash tools/check-php-runtime-security.sh
```

To stage a clean `synth-server.tar.gz` from a pinned commit (preserving LF endings, legal notices and the paired
`protocol/` contract while excluding test caches, runtime state and local config):

```bash
commit="$(git rev-parse HEAD)"
stage="$(mktemp -d)"
git -c core.autocrlf=false archive "$commit:server" -- . \
  ':(exclude).phpunit.result.cache' \
  ':(exclude).github' \
  ':(exclude)conf/conf.php' \
  ':(exclude)conf/conf.php' \
  ':(exclude)cache/*.lock' | tar -x -C "$stage"
mkdir -p "$stage/protocol"
git -c core.autocrlf=false archive "$commit:protocol" -- . | tar -x -C "$stage/protocol"
cp LICENSE CREDITS.md "$stage/"
tar -czf synth-server.tar.gz -C "$stage" .
rm -rf "$stage"
```

Keep `LICENSE`, `CREDITS.md`, `MIT-LICENSE`, `THIRD_PARTY_NOTICES.md`, `data/fonts/OFL.txt` and
`ui/assets/vendor/bootstrap-icons/LICENSE` in every distributed server archive.

## Default port allocation (`8110-8119`)

SYNTH reserves a dedicated 10-port block on DwemerDistro (`8110-8119`):

- `8110`: Apache HTTP (Web UI, `/synth/` API, `/synth/ws` WebSocket proxy, MCP endpoint, client default `BaseUrl=http://127.0.0.1:8110/synth/`).
- `8111`: `notify-server.php` WebSocket wake-up & Game RPC backend (`SYNTH_NOTIFY_PORT`, loopback by default).
- `8112`: `notify-server.php` internal publish API (`SYNTH_NOTIFY_INTERNAL_PORT`, loopback-only, no auth).
- `8113`: Background supervisor heartbeat port (`SYNTH_BACKGROUND_PORT`, loopback-only).
- `8114-8119`: Reserved for future SYNTH services.

## Manual upgrade steps

1. Back up the database:
   ```bash
   cd /var/www/html/synth
   php bin/db-backup.php --scheduled
   ```
   (or take a manual backup from the Database UI page / `pg_dump -Fc synth > synth-pre-upgrade.dump`).
2. Stop background services:
   ```bash
   bash bin/synth-services.sh stop
   ```
3. Unpack or sync the new server release files while preserving:
   - `conf/conf.php`
   - `data/voices/` (excluding tracked source updates) and uploaded media
   - `log/` and `/var/lib/synth/` (including `/var/lib/synth/db-backups/`)
4. Install locked production PHP dependencies:
   ```bash
   composer install --no-dev --no-interaction --prefer-dist
   ```
5. Apply schema migrations and sync catalog packs:
   ```bash
   php tools/bootstrap-database.php
   ```
6. Restart background services and verify readiness:
   ```bash
   bash bin/synth-services.sh start
   bash bin/synth-services.sh status
   curl -fsS http://127.0.0.1:8110/synth/health.php
   ```

## Recovery and rollback

If an upgrade fails or behaves unexpectedly:

1. Stop services with `bash bin/synth-services.sh stop`.
2. Restore the previous server directory snapshot.
3. Restore your PostgreSQL backup from `/var/lib/synth/db-backups/` (or `pg_restore`) into the `synth` database.
4. Restart services with `bash bin/synth-services.sh start` and confirm `health.php` answers HTTP 200.
