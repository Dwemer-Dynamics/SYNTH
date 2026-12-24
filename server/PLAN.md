# SYNTH server: structure rework plan

## 1. Purpose

The SYNTH server is the PHP and PostgreSQL server for SYNTH, the Fallout 4 AI mod (flat and VR). It sits
between the F4SE plugin, game data, AI providers and the management UI.

On 2026-12-08 the owner ordered the SYNTH server and the SYNTH client to be reworked to match the CHIM 4
layout: the chevo server (`abeiro/chevo`) and the CHIM_4 client (`abeiro/CHIM_4`). The work runs as
the **R-series** of packages listed below. Each package is one draft PR to `unstable`; the command
centre merges.

The target tree, the SYNTH-specific parts that stay, and the legacy paths each package removes are in
[docs/SERVER-FILE-LAYOUT.md](docs/SERVER-FILE-LAYOUT.md). Code style is in
[docs/CODING-STANDARDS.md](docs/CODING-STANDARDS.md).

## 2. Principles

- **Match chevo's layout, keep SYNTH's product.** Same directories, layering and naming; Fallout 4
  behaviour, data, branding and wire contract stay SYNTH's own.
- **Classes, not global functions.** Moved code becomes namespaced, autoloaded classes.
- **Only `core/dbmanager` touches the database.** Release `1.0.0` flattens the schema into one Doctrine baseline (`Version00000000000001`) with verified in-place ledger re-stamping from complete pre-1.0 (`Version20270309100000`) databases; post-1.0 schema changes append new migrations after `Version00000000000001`.
- **The game must not notice.** The root game URLs stay as shims and the v2 wire bytes do not change.
  The R01 golden-byte tests guard every move.
- **Delete what is replaced.** Once a merged R package replaces a legacy file, the file is deleted
  (owner's blanket approval, 2026-12-08).

## 3. Owner decisions (2026-12-08)

1. `main.php` and the other root game paths stay as permanent shims of 20 lines or fewer.
2. The client uses CHIM_4-style `get()` singletons with `install()`.
3. Entities are renamed to chevo names; UI labels stay Fallout.
4. Blanket approval to delete legacy files once a merged R package has replaced them.
5. The Menu Framework header stays fetched at build time (client).

## 4. Package order

R00, R01, R02 and R20 run first and in parallel. Then a server track and a client track run side by
side. The UI track (R11, R12, R13) can start at once, because it touches only `ui/` and
`api/v1/editing`. Finish the open P-series drafts that define the registry, actor and relationship
classes before R05 and R07.

| # | Package | Repo | Depends on |
| --- | --- | --- | --- |
| R00 | Layout docs rewritten to the CHIM 4 shape (this file, `docs/SERVER-FILE-LAYOUT.md`, client `docs/design/ARCHITECTURE.md`) | both | none |
| R01 | Wire safety net: golden-byte tests of every client v2 encoder, plus a server replay of every v2 event type through `main.php` | both | none |
| R02 | Autoload hygiene: `Synth\Lib\` to `lib/`, loose manager files into folders, no `class_alias` stubs, `api/v2` as classes | server | R00 |
| R03 | Remove shim layers: `connector/`, `tts/`, `stt/`, `itt/`, `ext/` and the `lib/` shims | server | R02 |
| R04 | One test suite: `unittests/` into `tests/<Area>/`, one composer, one phpunit | server | R02 |
| R05 | Wire router: every v2 event type through `api/v2` into managers, replacing `main_synth_pipeline.php`, `functions/` and `processor/` one event family at a time | server | R01, R02 |
| R06 | Root game endpoints into `api/v1` and managers; the roots become shims | server | R05 |
| R07 | `Native/` code into classes, one PR per manager, plus drivers and workers | server | R02, R05 |
| R08 | Data layer: raw SQL behind DAOs, legacy DB layers deleted, entities renamed to chevo names | server | R07 |
| R09 | Workers and services into `workers/<Name>/`, `bin/synth-services.sh`, `examples/services/` | server | R07 |
| R10 | Configuration through `ConfigManager`; no settings in `$GLOBALS` | server | R07, R08 |
| R11 | UI foundation: `SynthUi` library, tokens, primitives, Slim page tables, legacy-redirect table, four menus | server | none |
| R12 | UI page ports, one PR per page group | server | R11 |
| R13 | UI cutover: bare `/ui/` to Slim; iframe hubs, `?embed=1` and the fully ported classic pages retired (the nav bridge stays for the classic pages still in use, docs/UI-PAGE-SHELL.md) | server | R12 |
| R14 | Final cleanup: `functions/`, `processor/` (except the `npc_tts_play.php` shim), `prompts/`, `service/`, `conf/`, `debug/` deleted; `index.php` gets the ServerStatus page. Done: what live code needed moved to `api/v2/pipeline.php` and `Native/` folders; `conf/` stays (the install's `conf.php`, `extensions.json`, the sample, loader and schema); the status index is in `managers/ServerStatus/README.md` | server | R05 to R13 |
| R20 to R27 | Client moves and rewrites (see the client's `docs/design/ARCHITECTURE.md`) | client | R00, R01 |

## 5. Gates for every package

- `php -l` on changed files and the tests for the touched code on the 5433 test cluster with a per-run
  `SYNTH_TEST_DB_SUFFIX` (no lock needed); CI runs the full suites.
- The client's `verify_protocol.py` (on the shared root `protocol/`) and the R01 golden-byte tests.
- Browser checks at 1920px and 390px for UI packages.
- For R05 and R06, in-game evidence on flat Fallout 4 and on VR before merge.

## 6. Guiding rule

Move code into the chevo shape without changing what the game sees. Do not assume the server is
deployed at the web root: `http://localhost/synth/` and `http://localhost/` are both valid.
