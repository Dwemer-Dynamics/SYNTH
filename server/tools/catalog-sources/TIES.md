# Who knows whom: ties and person appends

These tools decide who knows each person article's subject personally, and add quest news to the articles of the
people it names. They are a Fallout 4 port of CHIM 4's `oghma-npcs` tie tools. They run offline from the catalog
cache (see [CATALOG-PIPELINE.md](../../docs/CATALOG-PIPELINE.md)); the server never runs them.

A reader NPC always holds its own name tag (`preston_garvey`). A tie adds that tag to the advanced level of the
subject's person article, so the acquaintance reads what close people know. Ties are only between person articles.

## Ties

1. **Candidates.** `python build_ties.py --cache CACHE --out CACHE/lanes/<lane>/ties` reads the dump (`NPC_`,
   `RELA`, `INFO`, `QUST`) and the subject bindings. Each article gets the people who:
   - share a relationship record (`relationship`, always kept);
   - belong to one small faction (at most 12 article people; script, combat and curated factions whose tag the article
     already lists are skipped);
   - are placed in one cell (at most 8);
   - speak in one named story quest (at most 6).
2. **Prune.** `python prune_ties.py --cache CACHE --candidates .../candidates.jsonl --out .../ties-0.jsonl
   --budget-usd 1 --usage-log CACHE/lanes/<lane>/usage.jsonl` asks the catalog model which shared-place, group and
   quest candidates know the subject personally. The key is read from `OPENROUTER_API_KEY` only.
3. **Review.** Read every article's kept and dropped lists, and every advanced text that gains readers: a reader
   is removed when the text holds a hidden identity, a later event or private history that reader would not know.
   Corrections go in `tie_overrides.json` (`add`, `remove`, `why`).
4. **Apply.** `python apply_ties.py --candidates ... --ties <dir with ties-*.jsonl>` writes
   `data/fallout_worldknowledge_ties.json`. Then run `python tools/build-fallout-npc-articles.py`, which adds the
   tags to each article's `knowledge_class`, and `python tools/build-fallout-content-sql.py`. `--check` on
   `apply_ties.py` fails when the shipped file is stale.

## Person appends

1. **Draft.** `python draft_person_appends.py --cache CACHE --out .../appends/drafts.jsonl --budget-usd 1` finds
   quest-stage rules whose text names a person article with no append for that person, and asks the model for the same
   news as it concerns that person (basic for their community, advanced for people close to them).
2. **Review.** Drop passing mentions, unsupported claims and secrets in basic text; keep a rule within 6 appends.
   Reviewed appends go in `person_appends.json`.
3. **Apply.** `python apply_person_appends.py` adds them at the end of each rule in
   `data/fallout_quest_stage_rules.json`, so earlier appends keep their indexes. Running it again adds nothing;
   `--check` fails when an append is missing. Then run `php bin/quest-stage-rules.php verify`.
