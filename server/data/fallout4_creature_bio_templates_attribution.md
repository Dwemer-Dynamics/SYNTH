# Fallout 4 creature biography seed provenance

This factory seed is independent Fallout 4 data. It does not copy the Dialectic
Fallout: New Vegas/TTW creature catalog. Profile prose was authored for SYNTH.

Stable identities use the originating plugin plus the eight-digit local FormID.
The initial `Fallout4.esm` records were cross-checked against the Fallout Wiki
variant tables and the Fallout Cheats Fallout 4 NPC ID list on 2026-08-31. The
runtime still sends and persists its actual base plugin and full runtime FormID;
the server converts that pair through the current load-order manifest before a
template can match. Display names are retained only for review and are never the
identity key.

Sources:

- https://fallout.fandom.com/wiki/Form_ID
- https://fallout.fandom.com/wiki/Radroach_(Fallout_4)
- https://fallout.fandom.com/wiki/Mole_rat_(Fallout_4)
- https://fallout.fandom.com/wiki/Feral_ghoul_(Fallout_4)
- https://falloutcheats.com/npcs

Dogmeat, robots, super mutants, non-feral ghouls, and other potentially verbal
actors are deliberately excluded from automatic nonverbal mapping.

## Catalog pack (update path)

`fallout4_creature_bio_templates.sql` is the frozen baseline loaded by the fresh migration. Updates now ship as the
`fallout4-creatures` catalog pack (`catalog-packs/fallout4-creatures.json`), which the catalog sync installs and
re-imports when it changes. Its data files hold one row per creature template and owning plugin:
`fallout4_creatures.json` (Fallout4.esm), `fallout4_creatures_workshop01.json`, `fallout4_creatures_far_harbor.json`,
`fallout4_creatures_workshop03.json` and `fallout4_creatures_nuka_world.json`. A template that also has DLC actor
records repeats the same `npc_name` and fields in that plugin's file, so its mappings follow the plugin-local rule.

- The 14 baseline templates keep their `npc_name` and prose. Their tags now use World Knowledge classes (region plus
  the creature's own topic where one exists) because the content pack accepts only snake_case access tags.
- Each template maps every non-deleted `NPC_` record of its races, read from the official masters: leveled lists,
  variants, legendary and named animals. Baseline mappings are all kept. Creature rows may carry up to 128 base
  aliases; person rows keep the limit of 8.
- New templates (2026-12-20): mirelurk hunter, cat, synthetic gorilla, ghoulrilla, super mutant behemoth, guard dog,
  angler, fog crawler, gulper, giant hermit crab, wolf, rad rabbit, rad chicken, bloodworm, cave cricket, rad-rat,
  ant (with flying ant swarms), gatorclaw and brahmiluff. Mirelurk king and queen records join `creature_mirelurk`,
  as in the baseline; the Nuka-World quantum deathclaw joins `creature_deathclaw`.
- New prose is original SYNTH text written from the Fallout Wiki pages listed with revision IDs in
  `fallout4_creatures_sources.jsonl` (Fandom pages CC BY-SA 3.0; the adaptation is CC BY-SA 4.0).

Case-by-case decisions:

- Robots stay excluded, including Automatron's robots: many robots speak, so a nonverbal race mapping would silence
  them. Automatron adds no organic creatures.
- Ordinary super mutants stay excluded because they talk. Behemoths are included: they never speak.
- Dogmeat (its own race) stays unmapped. Guard and attack dogs (`RaiderDogRace`) are nonverbal and included.
- Non-feral ghouls stay excluded. Feral ghoul records of both feral races are included.
- Synthetic Institute gorillas and irradiated Nuka-World ghoulrillas are separate templates.
