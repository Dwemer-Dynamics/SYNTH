# Fallout 4 World Knowledge Attribution

The catalog in `fallout_worldknowledge_parity_v1.csv` holds 750 topic articles and
560 NPC person articles (see the person article sections). The first 125 topic articles combine 15
corrected starter summaries with 40 source-bound Commonwealth summaries and 50 additional public regional/occupation summaries.
The 5 faction articles and the 621 catalog pipeline topic articles (471 plus 150) are described in their own sections below.
The everyday lore pass adds 20 sourced topics and revises the existing farming
summary; the other 104 existing articles retain their authored text.
This adapted catalog is distributed under
[CC BY-SA 4.0 International](https://creativecommons.org/licenses/by-sa/4.0/).
Application code retains its separate applicable license.

## Inherited starter attribution

The original starter summaries were previously shipped in
`fallout_worldknowledge_basic.csv`. The inherited notice credits
[The Fallout Wiki](https://fallout.wiki/) and its contributors under
CC BY-SA 4.0. That credit remains applicable to the inherited material.
The old JSONL instead recorded a generic Bethesda landing page and a dated
revision label. Those records are preserved under `legacy_source_record` for
the 15 corrected topics; they are historical receipts, not verified immutable
page revisions. No missing revision identifier has been invented.

## New source summaries and corrections

The new articles and source-checked starter corrections adapt the named
[Fallout Wiki at Fandom](https://fallout.fandom.com/) articles by their
contributors. Their original wiki text is credited under
[CC BY-SA 3.0 Unported](https://creativecommons.org/licenses/by-sa/3.0/),
consistent with [Fandom's licensing policy](https://www.fandom.com/licensing).
Article, page-history and license links accompany each topic in
`fallout_worldknowledge_sources.jsonl`. Original source license records remain
3.0; the concise adaptations use 4.0 as permitted by section 4(b) of the
[3.0 legal code](https://creativecommons.org/licenses/by-sa/3.0/legalcode).
The Lexington summary also lists a short factual corroboration from Gamer
Guides, separately credited in its source URLs; that page is not labeled as
Creative Commons licensed.

Changes made on 7 October 2026: concise paraphrases, independent basic and
advanced knowledge tiers, neutral pre-war product descriptions, restrictions
on personal/faction knowledge, and omission of quest outcomes and hidden
identities. Source records identify the reviewed sections. General catalogs
do not establish current nearby actors, weather, player appearance or learned
relationships. No verbatim game dialogue or game images, voice recordings or
other game assets are included. Revision identifiers are null when the browser
returned no reliable immutable revision metadata.

Local editorial approval means this preparation passed the local content
review. It does not imply approval by Rangroo, Bethesda or a beta release.

Fallout and related names are trademarks or registered trademarks of their
respective owners. This fan-created dataset is not endorsed by Bethesda
Softworks, The Fallout Wiki, Fandom or Gamer Guides.

## Selected DLC and occupation expansion

The 8 October expansion adds 50 public topics across Far Harbor, Nuka-World, robot technology, workshop technology and Commonwealth livelihoods. The sources and their contributors retain CC BY-SA 3.0 attribution; these concise adaptations join the catalog under CC BY-SA 4.0. Sources were read through indexed article extracts; no immutable revision or raw-page snapshot is claimed. Detailed regional expertise requires the scoped classes documented in the vocabulary. Hidden identities, private experiments and future quest outcomes are omitted. This selected catalog is incomplete.

## Everyday lore accuracy

The later 8 October pass adds 20 concise topics for crops, food, caps, chems and
American consumer culture. In-game dialogue/loading-screen/item evidence is
identified through the cited article/transcript pages. The farming correction
distinguishes tatos from ordinary tomatoes; no blanket extinction claim or
disputed Jet-origin account is asserted. Addictol's uncertain prewar dating stays
in source review notes and does not grant prewar access. Brand recognition does
not manufacture inventory, and basic knowledge does not grant specialist facts.
The source records retain uncertainty, attribution and null unverified revision
IDs. No proprietary audio/assets or verbatim dialogue are distributed.

## Named NPC person articles

The 11 December 2026 pass adds 193 `person` articles for the named characters in
`fallout4_named_bios.csv`. They adapt that character pack, which credits the Fallout
Wiki contributors under CC BY-SA 3.0 (see `fallout4_content_attribution.md` and
`fallout4_content_sources.json`), together with established base-game and DLC lore.
These concise adaptations join the catalog under CC BY-SA 4.0. Each topic's source
record names its character pack row and source page; no page was retrieved again, so
`retrieved_at` and revision IDs are null. Hidden identities, quest twists and
outcomes are omitted, and facts carried only by the character pack are listed as
`uncertainties`. Deacon's disguise roles, two unnamed Vault 88 applicants and two
feral ghouls have no article. No verbatim game dialogue or game assets are included.

## Faction articles

The 20 December 2026 pass adds 5 `faction` articles for groups that had none: the
Triggermen, the Forged, the Hubologists, scavengers and the Cabot family.
Each adapts the named Fallout Wiki at Fandom article (CC BY-SA 3.0); its source
record keeps the permanent URL and revision ID retrieved on 20 December 2026. The
text was drafted with model assistance, then rewritten by hand to remove quest
outcomes, hidden identities and gameplay detail, and to put faction secrets behind
the faction's own access tag. These adaptations join the catalog under CC BY-SA 4.0.
No verbatim game dialogue or game assets are included.

## Catalog pipeline topic articles

The 20 December 2026 pass adds 471 topic articles for named Fallout 4, Far Harbor and
Nuka-World map locations, creatures, robots, technology, prewar companies, products,
history, regions, food, drink and medicine. Each adapts one Fallout Wiki page fetched
through the MediaWiki API; its source record gives the page URL, permanent `oldid`
URL, revision ID and retrieval date. Fandom pages are CC BY-SA 3.0; these adaptations
join the catalog under CC BY-SA 4.0. The text is a model-assisted paraphrase
(`tools/catalog-sources/generate.py`) that passed the twelve-word copy guard and was
then read and edited row by row for spoilers, faction secrets, prewar access and
walkthrough detail. Places known only to one faction open their basic tier to that
faction and their deeper tier to the topic's own tag. Loot, locks, traps, terminal
contents and quest outcomes are omitted. No verbatim game text or assets are included.

## Catalog pipeline topic articles, second pass

The 24 December 2026 pass (K14b) adds 150 topic articles: 115 Fallout 4, Far Harbor and
Nuka-World places, plus history, technology, organizations, robots, factions, concepts and
culture. Each adapts one Fallout Wiki page (Fandom, CC BY-SA 3.0) fetched through the
MediaWiki API, recorded in `fallout_worldknowledge_sources.jsonl` with the page URL,
permanent `oldid` URL, revision ID and retrieval date. The adaptations join the catalog
under CC BY-SA 4.0. The text is a model-assisted paraphrase that passed the twelve-word
copy guard and was read and edited row by row for accuracy, spoilers, faction secrets,
prewar access and walkthrough detail. Topics known only inside one faction keep that
faction as their basic tier. Loot, locks, terminal contents and quest outcomes are
omitted. No verbatim game text or assets are included.

## Subject-bound NPC person articles

The 20 December 2026 pass (K3) adds 221 `person` articles for named characters that
have no biography template. Each adapts one Fallout Wiki page by its contributors
(Fandom, CC BY-SA 3.0), matched to the game record by editor ID, FormID or a reviewed
name match. The text is a concise model-assisted paraphrase, checked by the catalog
pipeline's twelve-word copy guard and read in full by reviewers for accuracy, spoilers,
hidden identities and access tiers. The adaptations join the catalog under CC BY-SA 4.0.
Each topic's source record in `fallout_worldknowledge_sources.jsonl` gives the page URL,
its permanent revision URL and revision ID, and the retrieval date. Characters whose
only role is a hidden identity (two Bunker Hill runaway synths and one courser) and
the two central main-story identities have no article. No verbatim game dialogue,
book or terminal text, or game assets are included.

## Subject-bound person articles for templates and further NPCs

The 24 December 2026 pass (K14a) adds 146 `person` articles in the same subject-bound form: 94 for
biography templates that had no authored article, 35 for the new cast pack characters and 17 for further
named characters, including people known only from records left before the war. Each adapts one Fallout Wiki page by its contributors
(Fandom, CC BY-SA 3.0), matched to the game record by editor ID, FormID or a reviewed name match; template
articles are bound to the template's own base records. The text is a concise model-assisted paraphrase,
checked by the twelve-word copy guard and read in full by reviewers for accuracy, spoilers, hidden
identities and access tiers; prewar people use the prewar basic tier with no postwar facts. The
adaptations join the catalog under CC BY-SA 4.0, with each page's URL, permanent revision URL, revision ID
and retrieval date in `fallout_worldknowledge_sources.jsonl`. Lorenzo Cabot and the people whose story is
a hidden crime have no article. No verbatim game dialogue, book or terminal text, or game assets are included.
