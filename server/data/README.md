# SYNTH server Data

This directory contains seed data and SQL fragments used by the installers, importers and tests.

Current maintained data sets:

- `core_action_seed.sql`: the built-in action catalogue rows (`managers/ActionsManager`)
- `fallout4_catalogue_seed.sql` and its manifest: the generated Fallout 4 catalogue (`tools/build-fallout-content-sql.py`)
- `fallout_worldknowledge_parity_v1.csv`: the World Knowledge factory catalogue; its NPC person articles come from `tools/fallout_npc_articles.py` through `tools/build-fallout-npc-articles.py` (run it before the catalogue SQL build)
- `fallout4_creature_bio_templates.sql`: the frozen creature biography baseline, with its attribution file; updates ship as the `fallout4-creatures` pack (`fallout4_creatures*.json`, sources in `fallout4_creatures_sources.jsonl`)
- `fallout4_cast.json`: biographies for the rest of the named cast (pack `fallout4-cast`), with `fallout4_cast_sources.jsonl` and `fallout4_cast_attribution.md`
- `fallout4_appearance_sources.jsonl`: per-row source records for the rewritten appearance fields of the character and cast packs
- Fallout 4 content packs, CSV templates and world knowledge sources
- `catalog-packs/`: the registry of shipped catalog packs that `bin/catalog-sync.php` and bootstrap install (`managers/CatalogSync`)

Tables are created only by the baseline migration (`core/dbmanager/migrations`); there are no SQL fragments here to apply by hand.
