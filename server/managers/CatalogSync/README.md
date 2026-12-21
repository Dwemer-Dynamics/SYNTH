# CatalogSync (shipped catalog packs)

Installs and updates the catalog content SYNTH ships: character biographies with their actor mappings, item
descriptions and the World Knowledge catalog. The SYNTH counterpart of chevo's `ReleaseDatabase::syncContent()` and
`verify()`.

## When it runs

`tools/bootstrap-database.php` calls `CatalogSync::sync()` after the migrations, and every install, update and restore
runs that script: `bin/install-db.php` and `tools/create-synth-db-wsl.ps1` (install), `tools/deploy-synth-wsl.ps1`
(update) and the Database page restore (`managers/DatabaseBackups`). Bootstrap fails when a pack cannot be imported or
when the core catalog tables are still empty afterwards.

## Rules

- **Checksum gate.** A pack imports only when its checksum differs from the one recorded at its last import
  (`core_catalog_version`, key `pack:<pack_id>`, with `version`, `content_sha256` and `synced_at`). The checksum covers
  the manifest, every listed data file and every pack before it, so a changed earlier pack re-imports the later ones.
- **One transaction per pack.** The import and its checksum record commit together or not at all. A failed pack stops
  the sync; packs before it stay recorded, and the next run retries the failed one.
- **Factory rows only.** Stock template and item rows are inserted or replaced; unchanged rows are not rewritten, and
  keys a pack no longer ships are kept. World Knowledge replaces its factory articles. Custom rows
  (`*_custom`, custom World Knowledge articles) are never written.
- **NPC profiles.** Only `--fill-empty-profiles` (CLI) fills empty or placeholder fields of unlocked NPC profiles from
  matching templates, as the content installer always has. Bootstrap never fills profiles.
- **Readiness.** `readiness()` is ready only when `core_npc_biography_template`, `core_worldknowledge_article` and
  `core_item_description` all hold rows. When a sync ends not ready it imports every pack once more. `health.php`
  answers 503 while not ready; `health.php?check=catalog` reports the counts.

## Adding a pack

1. Put the data file in `data/` in the format of an existing kind.
2. Add `data/catalog-packs/<pack_id>.json`:

   ```json
   {
       "schema": "synth.catalog-pack.v1",
       "pack_id": "fallout4-far-harbor-characters",
       "kind": "fallout4_content",
       "version": 2027010101,
       "order": 200,
       "description": "Far Harbor character biographies.",
       "files": ["fallout4_far_harbor_characters.json"]
   }
   ```

3. Run `php bin/catalog-sync.php verify`. No sync code changes.

`pack_id` matches the file name (`[a-z0-9-]`, 3 to 61 characters). `version` is a positive integer, conventionally
`YYYYMMDDNN`, and is recorded for status; the checksum decides imports. Packs import in `order`, then `pack_id`.
Keep `fallout4_content` packs below 900: the World Knowledge pack (900) projects knowledge tags onto their templates
and must import last. Two packs that ship the same `npc_name` or item key overwrite each other in import order.

| Kind | Data file format | Importer |
| --- | --- | --- |
| `fallout4_content` | `synth.fallout4-content.v1` (`npcs` and `items`, either may be empty; at most 300 NPCs and 1000 items per file; a row maps one plugin, with up to 8 `base_aliases`, or 128 for a nonverbal creature) | `synthInstallFalloutContentPack()` |
| `worldknowledge` | `fallout_worldknowledge_manifest.json` and the files it names. Only one pack of this kind: its installer owns every factory article | `synthWorldKnowledgeInstallFactoryCatalog()` |

To extend World Knowledge, add rows to the factory CSV, update its manifest checksum and row count, and bump the
pack `version`. Supplement World Knowledge packs need a per-catalog installer first.

## Command line

`php bin/catalog-sync.php status | verify | import [--force] [--fill-empty-profiles] [--dry-run]`. See the script
header. `tools/install-fallout-content.php` forwards to it (`verify`, or `import --force` with `--apply`).
