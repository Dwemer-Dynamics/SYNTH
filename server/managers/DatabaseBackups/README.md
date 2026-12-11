# DatabaseBackups

The Control Panel's Database page (`/ui/?section=control&tab=database`), served by `api/v1/editing/database.php`
(`/api/v1/edit/database`). The SYNTH counterpart of chevo's `managers/DatabaseBackups`.

- `DatabaseBackups`: the page's actions and their safety rules (database identity check, live game session check,
  safety backups).
- `BackupStore` and `BackupManifest`: the backup folder, one subfolder per backup (`database.dump`, `manifest.json`).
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
- Every write takes the edit API's write gate (`X-Synth-Request: edit-api`, LocalAccess, host and origin checks) and
  the dashboard session token.
- Restore and reset are refused while a game session is live: a `core_runtime_session` row that is `active` and was
  heard from (session update or protocol event) within the last 15 minutes.
- Restore and reset first make a verified safety backup (`pre-restore`, `pre-reset`, the newest 5 of each kept);
  nothing is changed when it fails.
- A restore refuses a backup made from another database name or from a newer server. It verifies the dump's SHA-256,
  then runs, in one transaction, a prelude that drops the database's own objects (never an extension's) and the
  archive's SQL (without schema and extension entries, owners or grants). Any error rolls everything back. A backup
  from an older schema is then brought up to date with `tools/bootstrap-database.php`.
- The reset deletes every row of every public table with a `playthrough_id` column (and, when asked, the LLM request log
  and message queue) in one transaction, referencing tables first, with a 10 second lock timeout. Settings, profiles,
  connectors, NPC registrations, libraries, prompts and backups stay.

## Not here

- Upload of a backup file, protecting a backup from pruning, and scheduled backups (chevo has them).
- Playthrough copies and the timeline archive: in SYNTH they are the legacy playthrough snapshots
  (`managers/SaveState/Native/playthrough_snapshot.php`), which stay paused by the owner.
