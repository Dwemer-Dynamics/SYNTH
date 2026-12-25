# Knowledge catalog pipeline

`tools/catalog-sources/` turns two private sources into reviewable catalog rows:

- the seven official Fallout 4 masters, read directly from a legal install;
- Fallout Wiki pages, read through the MediaWiki API.

A content lane runs it in five steps: dump, fetch, candidates, generate, review. Generated rows go into a
review file in the cache. A person moves approved rows into the shipped data files. The existing builders then
validate and package them.

The tools use only the Python standard library (3.11 or newer). They never connect to the SYNTH database and
never change game files. Every cache and output must sit outside the checkout, and each tool refuses a path
inside it.

## Cache layout

Pick one cache root outside the checkout. These examples use `CACHE`.

| Path | Written by | Contents |
| --- | --- | --- |
| `CACHE/dump/parts/<plugin>.json` | `dump_records.py` | One master's raw records (resumable per master) |
| `CACHE/dump/<TYPE>.jsonl`, `manifest.json` | `dump_records.py` | Records after load-order overrides, one file per record type |
| `CACHE/wiki/categories/<host>/<kind>.json` | `fetch_wiki.py` | Category walk results (page titles) |
| `CACHE/wiki/pages/<host>/..` | `fetch_wiki.py` | One JSON file per page: infobox, cleaned text, source record |
| `CACHE/wiki/sources.jsonl`, `runs.jsonl` | `fetch_wiki.py` | Source URL, title, revision ID and licence per page; run log |
| `CACHE/candidates-run/` | `build_candidates.py` | `candidates/<category>.jsonl`, `wanted_titles/<category>.txt`, `gap_report.json` |
| `CACHE/generated/<category>/` | `generate.py` | One cached model response per prompt (resume without paying again) |
| `CACHE/usage.jsonl` (or `--usage-log`) | `generate.py` | Token and USD cost ledger for each call |
| any `*.jsonl` you pass as `--out` | `generate.py`, `guards.py` | Review file plus `<name>.queue.jsonl` of rows needing a human |

Nothing in the cache is shipped or committed. It holds game names and titles, some perk and effect
descriptions, and wiki text.

## 1. Dump the game records

```powershell
python tools/catalog-sources/dump_records.py --data "GAME/Data" --cache CACHE
```

This reads `Fallout4.esm`, `DLCRobot.esm`, `DLCworkshop01.esm`, `DLCCoast.esm`, `DLCworkshop02.esm`,
`DLCworkshop03.esm` and `DLCNukaWorld.esm` with the reader in `tools/export-fallout-actors.py`. It resolves names
from the English STRINGS, DLSTRINGS and ILSTRINGS tables. A full run takes seconds. Masters already cached are
skipped unless you pass `--force`. Use `--plugin` to re-dump one master.

What it dumps:

- **NPC_**: name, editor ID, unique, essential and protected flags, race, voice type, class, template,
  factions with rank, and placements (ACHR cell, location and worldspace).
- **Items**: WEAP, ARMO, ALCH, MISC, BOOK, NOTE and TERM, with names, keywords and the non-playable flag. Only
  titles are kept for books, notes and terminals, never their text.
- **World**: QUST (name, object-window filter, stage indices), FACT, LCTN (with parent) and map-marker REFR
  (marker name, type and worldspace).
- **Effects**: PERK (with description, level and ranks) and OMOD and MGEF (legendary ones are flagged).
- **Animation**: IDLE (editor ID, animation event, animation file, behaviour graph, parent and previous sibling,
  and a compact conditions list).
- **Ties**: RELA (parent and child actor, rank such as friend or lover, secret flag, association type).
- **Dialogue metadata**: DIAL (quest, branch, category and subtype) and INFO (topic, quest, speaker, speaker and
  listener idles, response count, and the conditions that say who speaks: GetIsID, GetIsVoiceType, GetInFaction,
  GetIsRace, GetIsSex, GetIsClass, GetIsAliasRef, GetIsReference, HasKeyword, GetStage and GetStageDone). DIAL and
  INFO never keep prompt or response text.
- **Lookups**: KYWD, RACE, VTYP, CLAS, WRLD and ASTP, used to resolve names.

Each condition is stored as `fn` (a name, or the raw function number when it has no name in `dump_records.py`),
`op`, `value`, `param` (a `plugin|local` key when the function takes a form), `run_on`, and `alias`, `stage`,
`reference` or `or` where they apply.

Identity is the owning plugin plus the 8-hex local FormID, for example `Fallout4.esm|0001A4D7`. That is the
same rule the content pack uses. Load-order prefixes are never stored.

## 2. Fetch wiki pages

```powershell
python tools/catalog-sources/fetch_wiki.py --cache CACHE/wiki --kind characters --kind locations
python tools/catalog-sources/fetch_wiki.py --cache CACHE/wiki --titles CACHE/candidates-run/wanted_titles/factions.txt
```

- `--kind` walks a category set: characters, locations, creatures, factions, items, quests or perks. Each set
  covers the base game and the add-ons that have such a category (Far Harbor, Nuka-World, Automatron and
  Vault-Tec Workshop). Add any other category with `--category "Name"`. Subcategories are followed one level deep
  by default (`--depth`); dialogue, script, cut and mentioned-only categories are skipped. A walk is cached per kind
  in `categories/<host>/<kind>.json`; delete that file to walk again at another depth.
- `--titles` fetches exact page titles, for example the unmatched names the candidate step writes out.
- It uses only `api.php` on fallout.fandom.com. If Fandom refuses the request (HTTP 403), it falls back to
  fallout.wiki; turn that off with `--no-fallback`. It sends a descriptive User-Agent, makes at most one request per
  second, backs off on 429 and 5xx (honouring Retry-After), and sends `maxlag`.
- It stops cleanly after `--max-seconds` (default 540). Run it again to continue; cached pages are skipped.
- Each page keeps its infobox fields and cleaned lead and lore sections. Walkthroughs, notes, bugs, galleries,
  dialogue and stat tables are dropped. Text is capped at 12,000 characters.
- `sources.jsonl` records the source URL, permanent `oldid` URL, title, revision ID, retrieval date and licence
  for every page. Fandom pages are CC BY-SA 3.0; fallout.wiki pages are CC BY-SA 4.0. Adapted rows are CC BY-SA 4.0,
  as in the existing attribution files.

Fandom's robots.txt sits behind a challenge page. The fetcher records that in `runs.jsonl` and does not try to get
past it. A readable robots.txt that disallows `api.php` stops that host.

## 3. Build candidates and the gap report

```powershell
python tools/catalog-sources/build_candidates.py --cache CACHE
```

This joins the dump with the wiki cache and with what SYNTH already ships. It reads these files in `data/`:

- `fallout4_content_pack.json`
- `fallout_worldknowledge_parity_v1.csv`
- `fallout_quest_knowledge_rules.json`
- `fallout4_creature_bio_templates.sql`

An entity counts as covered when it is shipped by plugin and local FormID (in any `fallout4_content` catalog pack), by
World Knowledge topic or alias, or (for creatures) by race. Covered entities get no candidate.

| Category | Entities | Lane |
| --- | --- | --- |
| `bios` | Unique, named, humanoid or robot `NPC_` groups (one per display name; generic names such as Raider are skipped), split into placed, unplaced and dead (every placement starts dead) | K2 |
| `creature_bios` | Creature races used by actors | K2 |
| `npc_lore` | The same named cast, without a person article | K3 |
| `topic_lore` | Named locations and map markers, plus wiki creature pages | K4 |
| `items` | Playable WEAP, ARMO, ALCH (chem, drink, food), MISC, BOOK (magazine, book) and legendary OMOD names | K5 |
| `quests` | Named QUST records, grouped by object-window filter | K6 |
| `factions` | Named FACT records that are not internal script factions | K7 |
| `perks` | Playable, named PERK records, by plugin | K15 |
| `gestures` | IDLE records that official dialogue plays on the speaker, with their use count; covered when `managers/DialogueManager/GestureCatalog.php` or a `resources/gestures/*.csv` preset cues the FormID | K16 |
| `ties` | RELA relationships, by association type; nothing ships yet, so all are missing | K17 |

Each `bios` candidate also carries `facts.dialogue_lines`: the INFO records that name it as speaker or in a
`GetIsID` condition. `gap_report.json` adds `bios.missing_speaking`, the missing bios with at least one line.

Wiki pages are matched in this order:

1. Infobox editor ID.
2. Infobox FormID, which must also agree on the name.
3. A unique name match, preferring the expected category.

`wiki.match` on each candidate records which rule matched. Treat a name match as weaker evidence than an ID
match.

`gap_report.json` gives total, covered, missing and missing-with-wiki counts per category and subcategory.
`wanted_titles/<category>.txt` lists missing names with no wiki page. Feed it back to `fetch_wiki.py --titles`,
then rebuild the candidates.

## 4. Generate rows

Generation uses one model, `deepseek/deepseek-v4.1-flash`, through OpenRouter. It is only for catalog text.

```powershell
$env:OPENROUTER_API_KEY = "<read at runtime; never stored>"
python tools/catalog-sources/generate.py --cache CACHE --category bios `
  --candidates CACHE/candidates-run/candidates/bios.jsonl `
  --out CACHE/review/k2-bios.jsonl --usage-log CACHE/usage-k2.jsonl --budget-usd 1.00 --limit 50 --require-wiki
```

- The key comes only from `OPENROUTER_API_KEY` in the process environment. The tool never logs or writes it.
  Your lane brief says where to read it at runtime.
- `--budget-usd` is a hard cap on the total in the `--usage-log` ledger, so it holds across resumed runs. Give
  each lane its own ledger. Before each new call, the run stops if the ledger total plus 1.5 times the largest
  call so far would pass the cap.
- Each call asks for strict JSON (`response_format: json_object`) and OpenRouter usage accounting. The ledger
  records prompt and completion tokens, the cost OpenRouter reports, and the running total.
- Responses are cached per prompt. Re-running after a stop pays nothing for rows already answered. Rows already
  in the review file are skipped.
- `--dry-run` prints the first prompt and makes no call. Use `--only "Name"` to pick subjects.
- The model sees only the candidate's game facts, its infobox and up to 4,000 characters of cleaned wiki text. It
  is told to paraphrase, to describe the subject as of October 2287, and to leave out outcomes, hidden identities
  and anything outside the game world.

Each review row holds:

- `row`: the shipped shape for its category (below);
- `source`: the attribution record in the shape of `fallout_worldknowledge_sources.jsonl`, with the revision ID;
- the candidate it came from;
- `status` and `reasons` from the guards.

A reply that fails its schema or copy check is retried once with the reasons.

`quest_rules` candidates carry each quest's stage table: the stages that both the game dump and the Fallout Wiki
quest-stage table list, with their objective and journal text as model input only. A reply is rejected unless every
rule's stage is one of those stages and every append names a shipped World Knowledge article. Quest rules state
outcomes by design, so the spoiler check does not apply; a person still checks each rule's stage and audience.

Measured cost on the K01 pilot is in the PR. At the model's listed price ($0.13 per million input tokens and
$0.59 per million output tokens) a row costs well under one cent.

## 5. Guards and review

`generate.py` runs the guards on every reply. `python tools/catalog-sources/guards.py REVIEW.jsonl` runs them again
on a review file after you edit it, and rewrites its `.queue.jsonl`.

The guards set one of three statuses:

- **rejected**: a hard check failed.
  - Copy guard: twelve or more consecutive words match the row's wiki text or infobox, its dump facts, or any
    shipped biography, description or World Knowledge text. This is CHIM's oghma rule.
  - Schema: the shipped formats and limits. Person articles use the checks in `build-fallout-npc-articles.py`:
    access tags from the vocabulary, two tiers that do not overlap, four to eight tags, 20-220 and 40-280 words,
    ASCII with no double quotes. Biographies have nine non-empty fields and a valid `fo4_` key and base ID.
    Descriptions are 12-70 words.
- **flagged**: a lore check needs a person.
  - A prewar identity has postwar facts or tags.
  - A `prewar` basic tier carries a postwar fact (see [LORE-ACCURACY.md](LORE-ACCURACY.md)).
  - A faction secret appears in a public basic tier.
  - A spoiler word appears ("killed by", "turns out", "secretly" and similar).
  - Out-of-world wording appears ("player", "quest", "DLC", "FormID" and similar).
  - Gameplay detail appears: loot, scrap yields, lock levels, counts.
  - The text uses "you".
  - A biography carries `prewar` without a prewar identity.
  - A person's basic tier is `common`.
  - Every placement of the actor starts dead.
- **ok**: no guard fired. A person must still read the row before it ships.

The `.queue.jsonl` file lists every row that is not ok.

## Moving approved rows into shipped data

`row` already uses the shipped shape. Move rows in by hand or with a lane script, then run the existing builders
and their `--check` modes.

| Category | Goes to | Then run |
| --- | --- | --- |
| `bios` | `data/fallout4_content_pack.json` `npcs`, `data/fallout4_named_bios.csv` (fifteen columns, blank optional fields), `data/fallout4_content_sources.json` receipt | `python tools/build-fallout-content-sql.py` |
| `bios` (later lanes) | A separate content pack such as `data/fallout4_cast.json` with its sources file and a `data/catalog-packs/` manifest | `php bin/catalog-sync.php verify` |
| `creature_bios` | The matching plugin file of the `fallout4-creatures` pack (`data/fallout4_creatures*.json`) and `data/fallout4_creatures_sources.jsonl` | `php bin/catalog-sync.php verify` |
| `npc_lore` | With a biography template: a `P(...)` entry in `tools/fallout_npc_articles.py` (`keys`, `name`, `aliases`, classes, tags, `basic`, `advanced`; the builder adds the closing sentence). Without one: a line in `tools/fallout_npc_lore_articles.jsonl` (`subjects` as `Plugin.esm|00XXXXXX`, `reader_tags`, the `source` record; the text is shipped as written) | `python tools/build-fallout-npc-articles.py` (also writes `data/fallout_worldknowledge_subjects.csv`), then the SQL builder |
| `topic_lore`, `factions` | `data/fallout_worldknowledge_parity_v1.csv` row plus the `source` record in `fallout_worldknowledge_sources.jsonl`; update the manifest checksums | `python tools/build-fallout-npc-articles.py` (rewrites the manifest), then the SQL builder |
| `items` | `data/fallout4_content_pack.json` `items` and `data/fallout4_common_descriptions.csv`, or the `fallout4-items` pack files (`data/fallout4_items_*.json`, sources in `data/fallout4_items_sources.json`); named variants of shared bases go in `data/fallout4_items_named.json` (`fallout4-items-named`, keyed by constructor, with `display_name` and `carriers`) | `python tools/build-fallout-content-sql.py`, or `php bin/catalog-sync.php verify` for the pack |
| `quests` | `data/fallout_quest_knowledge_rules.json` `quests` (add participants with exact actor references by hand) | the quest rule loader's existing checks |
| `quest_rules` | `data/fallout_quest_stage_rules.json` `rules`, plus a row in `docs/QUEST-RULE-COVERAGE.md` | `php bin/quest-stage-rules.php verify` |

`build-fallout-content-sql.py` asserts the current counts (300 biographies, 303 mappings, 1310 articles). A lane
that adds rows updates those counts in the same PR. Bump the catalog and content versions the way the builders
expect, and add the source records and attribution notes.

## Rules for content lanes

- Ship paraphrase only. Never put verbatim game text, dialogue, book or terminal text, or wiki sentences in the
  repo. The copy guard is a floor, not proof of originality; read every row.
- Bind by exact plugin and local FormID. Never bind a biography by display name alone. Name-only wiki matches need
  a person to confirm the identity.
- Keep caches and review files outside the checkout. Commit only reviewed rows, their sources and attribution.
- Stay inside your lane's budget. Check the OpenRouter balance before and after a run and report the ledger total.
