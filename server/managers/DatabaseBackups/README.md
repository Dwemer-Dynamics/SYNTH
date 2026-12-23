# DatabaseBackups

The Control Panel's Database page (`/ui/?section=control&tab=database`), served by `api/v1/editing/database.php`
(`/api/v1/edit/database`). The SYNTH counterpart of chevo's `managers/DatabaseBackups`.

- `DatabaseBackups`: the page's actions and their safety rules (database identity check, live game session check,
  safety backups).
- `BackupStore` and `BackupManifest`: the backup folder, one subfolder per backup (`database.dump`, `manifest.json`, and
  an empty `protected` file while the backup is protected).
- `BackupRunner`: one verified `pg_dump` backup.
- `BackupRestore`: an in-place restore in one `psql --single-transaction` run.
- `PgTools`: runs the PostgreSQL client programs with fixed arguments and the password in the environment only.
- Statistics, VACUUM (ANALYZE) and the game-data reset are SQL, so they live in `core/dbmanager/dao/DatabaseAdminDao.php`
  behind `core/entities/system/DatabaseAdmin.php`.

## Setup

- The backup folder is `SYNTH_DB_BACKUP_DIR` (environment, then `conf.php`), by default `/var/lib/synth/db-backups`.
  Nothing creates it: make it outside the checkout, writable by the web server only, and give each install its own.
- `pg_dump`, `pg_restore` and `psql` must be in `/usr/bin` or `/usr/local/bin`, at the server's major version or newer.
- The install's database account must own its tables (it does after `create-db.sh`); a restore drops and recreates them.

## Safety

- Only the configured database is used: every program gets the install's own connection settings, and nothing runs
  when the connection's `current_database()` differs from the configured name. No other database is created, renamed or
  dropped, and nothing needs root.
- Delete, restore and reset need a typed confirmation (the backup id, `RESTORE`, `RESET`); restore and reset also need
  a single-use 15-minute preview token from this browser session, so they act on exactly what was previewed.
- A protected backup is never pruned, does not count towards the number kept, and cannot be deleted (409 `protected`)
  until it is unprotected. Delete and protect do not wait: they answer 409 `busy` while a backup or restore runs.
- "Previous Databases Kept After A Restore" on the page lists the `pre-restore` safety backups. chevo renames the live
  database and keeps it; SYNTH restores in place and never creates, renames or drops a database, so its previous
  database is that backup. It is restored, protected and deleted like any other. The newest 5 unprotected ones stay.
- Every write takes the edit API's write gate (`X-Synth-Request: edit-api`, LocalAccess, host and origin checks) and
  the dashboard session token.
- Restore and reset are refused while a game session is live: a `core_runtime_session` row that is `active` and was
  heard from (session update or protocol event) within the last 15 minutes.
- Restore and reset first make a verified safety backup (`pre-restore`, `pre-reset`, the newest 5 of each kept);
  nothing is changed when it fails.
- The Playthrough Manager's delete of one inactive playthrough (`POST api/v1/control/playthrough-delete`) first makes a
  verified `pre-delete` safety backup through `DatabaseBackups::safetyBackup()` (newest 5 kept) and deletes nothing when
  it fails. The delete itself is `core/dbmanager/dao/PlaythroughDeleteDao.php`: that playthrough's rows in every
  `playthrough_id` table and the rows that reference them, in one transaction under the playthrough's lock. Its
  `KEPT_TABLES` list (settings, profiles, connectors and keys, NPC registrations, World Knowledge articles, the location
  catalog, prompts, extensions) stays, and a delete that would reach a kept or `ext_*` row is refused.
- Restore checks the database name, core migration version and dump checksum. The restore transaction
  replaces user objects, including SYNTH extension tables. It preserves objects managed by PostgreSQL
  extensions and omits owners and grants. A transaction failure rolls back the replacement.
- For older core schemas, `tools/bootstrap-database.php` runs after commit. If that step fails, the
  restored database remains in place. Resolve the migration warning before resuming work.
- Reset targets public `core_*` tables with a `playthrough_id` column and optionally the request log and
  message queue. It deletes referencing rows first in one transaction with a 10-second lock timeout.
  Settings, profiles, connectors, NPC registrations, libraries, prompts and backups stay. Reset leaves `ext_*` tables and extension store keys intact, even for a reset playthrough.

## Restoring with SYNTH extensions

A database backup includes `core_extension_store`, `core_extension_migration` and extension tables.
Restoring it can remove tables created since the snapshot. Installed code, `conf/extensions.json`,
queued files and legacy files under `data/extensions/` stay on disk. First use can import missing keys
from a remaining legacy file.

1. Pause extension traffic and workers before restoring. Keep a matching copy of the installed files
   and settings separately from the database backup.
2. After restore and successful core migration, run `php bin/extensions.php check-migrations` from
   the server root while package changes and migrations are paused. It compares forward SQL with the
   restored `core_extension_migration` rows, including disabled extensions. Match `extension_id`, the
   filename without `.sql` and the SHA-256 of the exact file bytes. Check both directions.
   This read-only check cannot verify archive contents, table ownership or runtime readiness.
3. Stay paused if inspection fails. Keep affected extensions paused if files are missing,
   unreadable, changed or pending, or if a recorded extension is absent.
   Reconcile versions before enabling or migrating. Matching core
   versions alone cannot confirm compatibility. Restart workers after reconciliation.

## Not here

- Keeping the previous database as a live database beside the restored one (chevo's root helper does).
- Playthrough copies and the timeline archive: in SYNTH they are the legacy playthrough snapshots
  (`managers/SaveState/Native/playthrough_snapshot.php`), which stay paused by the owner.
