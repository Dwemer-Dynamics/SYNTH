# Fallout 4 cast biography provenance

`fallout4_cast.json` (catalog pack `fallout4-cast`) adds biography templates for named Fallout 4 and DLC characters
that `fallout4_content_pack.json` does not cover. Rows were drafted on 2026-12-20 with the catalog pipeline
(`tools/catalog-sources`, model `deepseek/deepseek-v4.1-flash`) from the official masters and Fallout Wiki pages,
then every row was reviewed and edited in SYNTH: identity against the actor record, accuracy against the source page,
spoilers, era, access tags and paraphrase.

- Each row binds an exact owning plugin and local FormID (`baseid`, plus `base_aliases` for another form of the same
  person). Names are never the identity key.
- Per-row sources are in `fallout4_cast_sources.jsonl`: source title, URL, permanent `oldid` URL, revision ID,
  retrieval date and the wiki match rule. Fandom pages are CC BY-SA 3.0; the adapted rows are CC BY-SA 4.0.
- Text is paraphrase only. No game dialogue, book, terminal or holotape text is included. No game assets are included.
- Prewar identities (the 2077 Sanctuary Hills neighbors) carry only prewar tags and no postwar facts.

Scope: placed actors, plus actors spawned at runtime by encounters and quests, with a matching wiki page. Not
included: actors whose every placement starts dead (including Vault 111 cryo-pod bodies), generic roles, cut
content, player and memory-simulation records, voice-only records (holotapes, terminals, radio drama, announcers),
and the Vault 118 robobrain Julianna Riggs, whose identity is a story reveal.
