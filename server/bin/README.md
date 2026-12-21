# bin

Command-line entry points: `worker.php` (run one worker once), a worker supervisor, notification and
maintenance scripts. Scripts here have no namespace and stay thin: parse arguments, call a worker
or manager, print a result and exit with a status code. They contain no business rules and no SQL.

Deployment and developer helpers (`deploy-*.ps1`, schema and import tools) stay in `tools/`. The
worker supervisor here is the default runtime, started by `synth-services.sh run` (`start|stop|restart|status` control it); `workers/Legacy/manager.php` runs only
with `SYNTH_LEGACY_MANAGER=1` for one release (see [workers/README.md](../workers/README.md)). See [docs/SERVER-FILE-LAYOUT.md](../docs/SERVER-FILE-LAYOUT.md).

`notify-server.php` runs the wake-up and game-RPC channel (`managers/Notification/README.md`). `bin/synth-services.sh` keeps it
running (`SYNTH_NOTIFY_SERVER=0` turns that off), `tools/notify-server-wsl.sh` restarts it after a WSL deploy, and
`notify-server.php --check` exits 0 when it answers.

`catalog-sync.php` checks and imports the shipped catalog packs (`status|verify|import`); `tools/bootstrap-database.php`
runs the same import on every install, update and restore (see [managers/CatalogSync/README.md](../managers/CatalogSync/README.md)).

`mcp-access.php` reads or sets the MCP adapter's access mode (`status|off|read-only|read-write`); it runs only as root
(see [docs/MCP-ADAPTER.md](../docs/MCP-ADAPTER.md)).

`bgl-nav-graph.php` reads a Fallout 4 load order's navigation graph from its plugin files and, with `--store`, stores it for
Background Life travel estimates (see [managers/BglManager/README.md](../managers/BglManager/README.md)).
