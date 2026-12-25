# SYNTH server

The SYNTH server is the Fallout 4 backend for the [SYNTH client](../client/). It owns
the runtime, management UI, PostgreSQL schema, prompts, memory, and the LLM, TTS and STT
connector configuration used by the native SYNTH (F4SE) and SYNTHVR (F4SEVR) plugins.

## Development branches

**Start all work from `unstable` and open every topic pull request as a draft targeting
`unstable`**, whether from this repository or from a fork branch of any name. `synth` is the
default and main/release branch, `dev` is the testing lane, and `alpha` is a legacy branch that
accepts no PRs. Only same-repository managed branches have promotion semantics: maintainers
promote `unstable` to `dev` and `dev` to `synth`. Branch names do not imply gameplay acceptance.

```powershell
git clone --branch unstable https://github.com/Dwemer-Dynamics/SYNTH.git
cd SYNTH
git switch -c feature/my-change
```

Read [CONTRIBUTING.md](CONTRIBUTING.md) and [docs/HANDOFF.md](docs/HANDOFF.md).
GitHub may preselect the default `synth` branch for a new PR: change its base to `unstable`.
The repository's PR branch-policy check rejects any other topic base and any other promotion.

## Status

Open-alpha preparation. The tracked source-tree safety audit and server tests run in CI; CI
builds no release package. **Paired in-game
acceptance has not been performed.** See [docs/HANDOFF.md](docs/HANDOFF.md) and
[docs/ALPHA-ACCEPTANCE.md](docs/ALPHA-ACCEPTANCE.md).

- `main.php` is the strict JSON/NDJSON endpoint for both plugins. It accepts protocol versions
  1 and 2 (the shared `../protocol/` tree).
- `api/v2/pipeline.php` (loaded by `main.php`) runs dialogue, rechat, actions, memories, STT and TTS. The
  background processor (`bin/synth-services.sh`) runs the memory, relationship and speech workers in `workers/`.
- Vision connector support is currently disabled.

## Topology

| Piece | Where | Address |
|---|---|---|
| SYNTH client | Windows, Fallout 4 / Fallout 4 VR | sends to `BaseUrl` |
| Apache and PHP (normal) | WSL, `/var/www/html/synth` | `http://127.0.0.1:8110/synth/` |
| PostgreSQL 17 with `pgvector` and `pg_trgm` | WSL, database `synth` | `127.0.0.1:5432`, loopback only |
| Optional standalone dev launcher | Windows PHP, `start-dev.ps1` | `http://127.0.0.1:8085/synth/` by default |

The client's default `BaseUrl=http://127.0.0.1:8110/synth/` matches the Apache site in
`tools/apache/synth.conf`. Apache allows local requests only. To connect from another machine,
set `AllowRemote=true` and `BaseUrl=http://<server-host>:8110/synth/` in `SYNTH.ini`, and expose
the server on your LAN or tunnel. The dashboard also refuses a `Host` header that
is not loopback, an IP address or this machine's name; to open it by another name, list that name in
`SYNTH_ALLOWED_HOSTS` (see [docs/HANDOFF.md](docs/HANDOFF.md), Dashboard request safety).

Clients editing profiles must send the revision from the same read with every PATCH.
See the [API v1 profile routes](api/v1/README.md) for the query parameter and conflict handling.

## Install

1. **WSL environment.** You need a WSL 2 distribution with `sudo`, `rsync`, Apache 2, PHP 8
   (CLI plus the Apache module, with the `curl`, `mbstring`, `pgsql` and `xml` extensions),
   Composer on the default `sudo` `PATH`, and PostgreSQL 17 with `pgvector`. Check each one in your
   distribution, including DwemerDistro, and install any that are missing with its package
   manager first; the deploy script does not install them. On Debian or Ubuntu, PostgreSQL 17 and
   its `pgvector` package come from the PostgreSQL project's apt repository (PGDG):

   ```bash
   sudo apt-get install --yes postgresql-common
   sudo /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh
   sudo apt-get install --yes postgresql-17 postgresql-client-17 postgresql-17-pgvector
   pg_lsclusters
   ```

   `pg_lsclusters` must show a 17 cluster online. The database script below runs in your default
   WSL distribution and reaches that distribution's default PostgreSQL cluster (port 5432), the
   port the sample `$SYNTH_DB_PORT` uses. For any other port or cluster, create the database
   manually and set `$SYNTH_DB_PORT` (and the other `$SYNTH_DB_*` values) in `conf/conf.php`.
2. **Database role.** Create the loopback-only role used by the sample configuration, if it
   does not exist:

   ```bash
   sudo -u postgres psql -c "CREATE ROLE dwemer LOGIN PASSWORD 'dwemer' CREATEDB;"
   ```

   `dwemer`/`dwemer` is a local development default. Keep PostgreSQL bound to loopback.
3. **Checkout.** Clone `Dwemer-Dynamics/SYNTH` on Windows and run the steps below from its `server/` folder.
4. **Database.** This step uses your default WSL distribution and needs passwordless `sudo` and the
   production dependencies. Install them from the tracked `composer.lock` in `server/` first:

   ```bash
   composer install --no-dev --no-interaction --prefer-dist
   ```

   Then create and migrate the database:

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\tools\create-synth-db-wsl.ps1
   ```

   The script creates `synth` as a UTF-8 database if it is missing, enables the extensions and
   runs the migrations (`tools/bootstrap-database.php`, see
   [docs/SCHEMA-MIGRATIONS.md](docs/SCHEMA-MIGRATIONS.md)). On an empty database the baseline
   migration installs the complete schema and stock data in one transaction. Without `vendor/` it fails before
   touching the database. It **never drops data** unless you pass `-Reset`.
5. **Deploy to Apache:**

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\tools\deploy-synth-wsl.ps1 -Distro <your-wsl-distro>
   ```

   The script only deploys to `/var/www/html/synth`. It installs the production PHP
   dependencies from the tracked `composer.lock` with the distribution's Composer, and syncs them
   before the source (see [docs/DOCTRINE-SETTINGS-PILOT.md](docs/DOCTRINE-SETTINGS-PILOT.md)).
   This step needs network access to the locked package sources. It preserves `conf/conf.php`,
   voices, uploads, caches and logs. It creates `conf/conf.php` from `conf/conf.sample.php` only
   when the file is missing. It installs the Apache site only after `apache2ctl configtest`
   passes. When `-Distro` is omitted, it uses the DwemerDistro default distribution name.

   Before creating or syncing anything, it runs the read-only
   `tools/check-php-runtime-security.sh` inside that distribution. Deployment stops unless the
   PHP CLI and every PHP runtime Apache has enabled (`libapache2-mod-phpX.Y` or `phpX.Y-fpm`)
   are at or above the PHP2Shell (CVE-2026-109618/109619) patched floor of a supported branch:
   8.2.35, 8.3.36, 8.4.27 or 8.5.12, each the distro's packaged binary matching dpkg's checksums
   with a patched embedded PHP version. Older releases, pre-releases, other branches, custom or
   unknown PHP paths and running Apache, PHP-FPM or PHP processes using a replaced or unverifiable
   PHP binary are refused. The single exception is a running process, under any name, whose
   executable is under `/opt/chevo-runtime`: it passes only when that executable is the protected
   chevo PHP 8.4.27 CLI or FPM in `/opt/chevo-runtime/php-8.4.27` and the process maps it. That
   executable and every extension the process maps must be byte-identical to the retained
   root-owned outputs in `/opt/chevo-build`, each with the SHA-256 pinned when the build was
   reviewed. The pinned official release archive must be present, and the build's
   `main/php_version.h` and the five `ext/sodium` sources the sodium build compiled must equal the
   archive's (other sources are not compared). Every other executable mapping must be a `.so` of
   an installed dpkg package that matches dpkg's recorded checksum, all checked by device and
   inode. The check never runs that PHP, and the CLI and Apache checks above stay distro-only.
   If it fails, update only the distribution's PHP packages, keeping
   existing configuration files: DwemerDistro launcher **Update Distro**, or `sudo apt-get update`
   inside the distribution and then, for the branch the check names,
   `sudo apt-get install --only-upgrade -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold $(dpkg-query -W -f='${binary:Package} ' 'phpX.Y*' libapache2-mod-phpX.Y)`.
   Stop if apt proposes removing packages; a full distribution upgrade is not needed. Restart
   Apache, PHP-FPM and PHP workers, then deploy again. A refused deployment changes no configuration, data or database. The deploy script
   never installs distribution (apt) packages; the only packages it installs are the locked
   Composer dependencies, into a private staging directory. If Composer is missing it stops
   before changing the deployment target.
6. **Check.** Open `http://127.0.0.1:8110/synth/health.php`, then
   `http://127.0.0.1:8110/synth/ui/quickstart`. Health answers HTTP 200 only when the
   database, its UTF8 encoding, the schema and the migration ledger are ready. Otherwise it answers
   503 with an `error` naming the fix, for example running `php tools/bootstrap-database.php` in
   the server root (see [docs/SCHEMA-MIGRATIONS.md](docs/SCHEMA-MIGRATIONS.md#readiness)). The
   `background_processor` field is advisory. `health.php?check=live|db|api-keys|npcs|llm|all` answers
   one granular, read-only question each ([docs/HEALTH-CHECKS.md](docs/HEALTH-CHECKS.md)). While the database is unreachable or not ready,
   Quickstart answers 503 with a link to health.php (its GET also requires a current migration
   ledger and installed vendor dependencies) and its saves are refused before any settings are
   saved.

### Optional development launcher

An existing local WSL/Docker installation can also use the Windows `SYNTH.exe`
candidate to resume services, check readiness and open the dashboard. Fallout
launching remains a separate button. See [docs/WINDOWS-LAUNCHER.md](docs/WINDOWS-LAUNCHER.md)
for its supported topology, offline build and remaining manual acceptance.

```powershell
powershell -ExecutionPolicy Bypass -File .\start-dev.ps1            # 127.0.0.1:8085
powershell -ExecutionPolicy Bypass -File .\start-dev.ps1 -Port 8110 # match the client default
```

The launcher serves the checkout's parent folder with the PHP built-in server. It still needs
the WSL database above, and `composer install --no-dev` in `server/`. If you keep port 8085, set the client's `BaseUrl` to match.

## Configuration

- `conf/conf.sample.php` is the tracked sample. `conf/conf.php` is local and Git-ignored. It
  holds the database connection and defaults.
- Enter provider API keys in the UI (Quickstart or Configuration Hub). Never commit them or
  put them in the client INI.
- If the API Keys list is incomplete or fails to load, choose **Retry loading keys**. This reloads the list
  without resending changes or running a provider test. If the shared store is unavailable,
  you can still view SYNTH-only keys.

Quickstart steps:

1. Enter an OpenRouter API key, or enable the local Player2 connector.
2. Select the initial TTS connector.
3. Select Parakeet or Deepgram for microphone STT. Deepgram needs a key.
4. Review the Standard, Fast, Powerful and Experimental LLM presets.
5. Click **Save and Continue**. Each save step is validated.

The player name is detected from Fallout 4. Advanced settings are in the Configuration Hub.

## Database maintenance

SYNTH requires UTF-8 because NPC `metadata` and `extended_data` are stored as `jsonb`. Older
test builds could inherit `SQL_ASCII`. To migrate without losing data, run this inside WSL:

```bash
sudo bash /var/www/html/synth/tools/migrate-synth-db-utf8-wsl.sh
```

It creates a safety dump and a rollback database, and compares row counts before switching.
`create-synth-db-wsl.ps1 -Reset` drops and rebuilds the database. Use it only on a database you
intend to discard.

## Tests and release audit

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\audit-release-tree.ps1
```

The audit follows the [file layout](docs/SERVER-FILE-LAYOUT.md). It lints tracked PHP,
validates JSON and World Knowledge checksums, and checks the TTS, STT and ITT drivers. It
rejects runtime files, vendored test dependencies and assets without verified redistribution
rights.

### Tests

Unit-test dependencies are not committed. Run PHPUnit only against a **disposable** PostgreSQL 17
cluster with pgvector and a `dwemer` superuser (password `dwemer`), never the live one. On the
DwemerDistro machine the live cluster `17/dwemer` on port 5432 serves chevo, Dialectic and SYNTH;
tests use the shared test cluster `17/regress` on port **5433**. CI builds the same kind of
cluster on 5433 (see `.github/workflows/server.yml`). The suite is a small core (list in
[docs/SERVER-FILE-LAYOUT.md](docs/SERVER-FILE-LAYOUT.md#tests)):

```bash
composer install
PGHOST=localhost PGPORT=5433 ./vendor/bin/phpunit
```

The test server is `SYNTH_DB_HOST`/`SYNTH_DB_PORT` when set, otherwise `PGHOST`/`PGPORT`, otherwise
`localhost:5432`; the database is `SYNTH_DB_NAME` or `testdb`. The PHPUnit bootstrap
(`tests/bootstrap.php`) **refuses to start**, before any connection, when
that is local port 5432 or the database is a live name (`dwemer`, `synth`). Otherwise it exports
the full `SYNTH_DB_*` settings and `SYNTH_TEST_ENVIRONMENT=1`, and every `php -S` server, worker and
CLI child a test spawns takes its environment from `synthTestDatabaseEnvironment()`
(`tests/Fixtures/test_database_guard.php`). While `SYNTH_TEST_ENVIRONMENT=1` is set,
`lib/db_connection_settings.php` and the `sql` class also refuse local port 5432, a live database
name, and the 5432 fallback when no `SYNTH_DB_PORT` is set. Production never sets the marker. On a
throwaway machine whose only cluster is 5432, `SYNTH_TEST_SHARE_LIVE_SERVER=1` turns the refusal off.

Give every run its own databases with `SYNTH_TEST_DB_SUFFIX` (1-24 characters of a-z, 0-9
and `_`): the tests then use `testdb_<suffix>`, `testdb_bkp_<suffix>` and
`dwemer_unit_keys_<suffix>` instead of the shared names, so runs with different suffixes can
run at the same time on the 5433 cluster without a lock. Run only the tests for the code you
touched, capped at 10 minutes, and drop your databases afterwards:

```bash
SYNTH_TEST_DB_SUFFIX=p39 PGHOST=localhost PGPORT=5433 timeout 10m ./vendor/bin/phpunit --filter NpcEditor
for db in testdb testdb_bkp dwemer_unit_keys; do
  psql "host=localhost port=5433 dbname=postgres user=dwemer password=dwemer" -c "DROP DATABASE IF EXISTS ${db}_p39 WITH (FORCE)"
done
```

A run without a suffix uses the shared names, so run only **one at a time** across every local
session sharing the port-5433 test cluster: hold a shared lock file with `flock` only for that
capped command, for example
`flock <lock-file> timeout 15m env PGHOST=localhost PGPORT=5433 ./vendor/bin/phpunit --filter <Test>`.
The full suite runs in CI on the pull request; do not run it per lane on the shared machine.
Never run tests, migrations or scratch databases against 5432, and never stop or restart the live
cluster.

Set `SYNTH_CLIENT_ROOT` to a SYNTH checkout to enable the cross-repository wiring test.

## Documents

- [Documentation index](docs/README.md): components, notes, source entry points and tests
- [Developer handoff](docs/HANDOFF.md) and [alpha acceptance and publication gates](docs/ALPHA-ACCEPTANCE.md)
- [Protocol](docs/PROTOCOL.md), [file layout](docs/SERVER-FILE-LAYOUT.md) and [feature parity matrix](docs/FEATURE-PARITY-MATRIX.md)
- [Migration source audit](docs/MIGRATION-SOURCE-AUDIT.md), [voice cloning](docs/VOICE-CLONING.md), [curated voice catalog](docs/CURATED-VOICE-CATALOG.md)
- [JSON data transfer audit](docs/json-data-transfer-audit.md)

## Contributing and license

See [CONTRIBUTING.md](CONTRIBUTING.md).

Project code is licensed under the [GNU GPL v3.0](LICENSE).
Third-party components retain their original licenses and notices.
Bethesda game content is not covered by this license and is not distributed here.

Code inherited from HerikaServer/DialecticServer keeps its [MIT-LICENSE](MIT-LICENSE)
("Copyright (c) 2023-2024 Augusto Beiro and others"); the GPLv3 does not narrow those MIT
terms. Bundled data and fonts keep their own terms; see
[THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
