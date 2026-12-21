# SYNTH server Data

This directory contains seed data and SQL fragments used by the installers, importers and tests.

Current maintained data sets:

- `core_action_seed.sql`: the built-in action catalogue rows (`managers/ActionsManager`)
- `fallout4_catalogue_seed.sql` and its manifest: the generated Fallout 4 catalogue (`tools/build-fallout-content-sql.py`)
- `fallout_worldknowledge_parity_v1.csv`: the World Knowledge factory catalogue; its NPC person articles come from `tools/fallout_npc_articles.py` through `tools/build-fallout-npc-articles.py` (run it before the catalogue SQL build)
- `fallout4_creature_bio_templates.sql`: the creature biography source, with its attribution file
- Fallout 4 content packs, CSV templates and world knowledge sources
- `catalog-packs/`: the registry of shipped catalog packs that `bin/catalog-sync.php` and bootstrap install (`managers/CatalogSync`)

Tables are created only by the baseline migration (`core/dbmanager/migrations`); there are no SQL fragments here to apply by hand.
