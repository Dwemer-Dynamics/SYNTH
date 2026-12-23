# Server packages and extensions

For requests, context events or action callbacks in the game, see the
[mod API](../../../../client/docs/design/MOD-API.md).

## Bundled server packages

The [package endpoint](../../../ui/api/plugin_packages.php) loads
[the package manager](plugin_package_manager.php) directly for probes, uploads, status
and inventory. The [game plugin wrapper](../../../lib/core/game_plugins.php) loads
[game plugin helpers](game_plugins.php) separately.

A package contains `manifest.json`, `checksums.sha256` and a nonempty `server/` payload.
Set `schema_version` to the integer `4` and supply `name`, `version` and `server` settings.
The package version is a token of 1–64 ASCII characters. Start with a letter or digit.
Later characters may also include `.`, `_`, `+` or `-`. Activation targets `ext/<name>/`.

Settings search uses the [names-only catalog](../InstalledPackageInventory.php).
[Server Plugins](../../../ui/assets/server-plugins.js) shows read-only package cards.
A missing or ambiguous name cannot select a card.

## Server extensions

Follow the [extension guide](../README.md) to add server behavior. The
[extension manager](../ExtensionManager.php) discovers `extensions/<id>/extension.json`.
The [validator](../ManifestValidator.php) requires `id`, `name`, `version`, `api`, `entry`
and `autoload`. It rejects unknown fields.

Use `version` for the extension release (for example, `1.0.0`) and `api` for the required
[hook API](../Hooks.php). Only `^major.minor` is accepted. The major must match and the
requested minor cannot exceed the host minor. On host `1.3`, `^1.0` and `^1.3` work.
`^1.4`, `^2.0` and `^1.0.0` fail.

Matching names and versions do not link a package to an extension. Manage extension
enablement and supported settings separately in Extensions.
