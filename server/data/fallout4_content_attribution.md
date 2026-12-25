# Fallout 4 named characters and common object descriptions

The selected base-game and DLC content pack contains concise adaptations of the Fallout Wiki
articles identified in `fallout4_content_sources.json`, credited to their respective
contributors. Each row retains its source link; Fandom sources include the page
history link, access date and original CC BY-SA 3.0 license. These adaptations are
distributed under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/),
preserving attribution and share-alike separately from the application's code license.
The original text's license is documented by [Fandom's licensing policy](https://www.fandom.com/licensing).

Changes: concise paraphrase, positive self-identity, conservative appearance and
editorial character style, explicit knowledge access tags, exact actor/object
bindings, and omission of hidden identities or unobserved quest outcomes. No article, image, audio, master file, save or proprietary asset is redistributed.
One short canonical Takahashi order phrase is retained as a speech constraint.

Independent Fallout Wiki access returned HTTP 403 during preparation. Available
search-indexed Fallout Wiki/Fandom articles were used instead. Page revision IDs
were not returned; the receipt uses an access date and history link, not a fabricated
revision. Brief factual corroboration from Game8/GameItems is identified separately
per object; no source prose from those sites is copied. Some visual descriptions
remain broad because finer detail was not established.

Form IDs, record types and editor identities were checked read-only against the
locally owned game master. The private extraction table is not shipped; only the
authored catalog's verified identifiers are included. Static facts never establish
current equipment, companionship, familiarity or player accomplishments.

Fallout and related names are trademarks of their respective owners. This content
is not endorsed by Bethesda Softworks. Local installation does not establish public
release acceptance; paired gameplay and the repository's publication gates remain open.

The current catalog contains 204 templates. The 8 October completion researched
80 additional actor rows and imported 76 suitable live identities plus four
Deacon public covers. Four authored identities are withheld with explicit reasons
in `fallout4_character_completion_review.json`. Curie, Virgil and Deacon received
conservative continuity guidance; the other original templates and all 83 object
descriptions are preserved. Three physical aliases share existing biographies.
The short fixed Takahashi order phrase is the only quoted dialogue added.

Additional sources include the linked official Prima guide for factual
corroboration and alternate community-wiki pages when direct access failed. Their
source links and access method are recorded individually; no page text was copied
wholesale. Character delivery and goals are restrained authored interpretations.
No proprietary master files, scripts, audio or raw extraction tables are shipped.

## Rare equipment and appearance refinement — 9 October 2026

18 sourced character appearance refinements and selected base-game/DLC equipment adaptations retain the per-entry Fallout Wiki source links. New authored equipment text and its CSV/JSON review copies use CC BY-SA 4.0, adapted from CC BY-SA 3.0 sources. Revision IDs remain unverified. Typed item identities were checked against the owner's installed masters without copying game assets. The separate rare-equipment review records constructor IDs as LVLI metadata, never as fake weapon/armor bases.

## Item catalog pack — 20 December 2026

The `fallout4-items` catalog pack (`fallout4_items_equipment.json`, `fallout4_items_aid.json` and
`fallout4_items_misc.json`) adds 1,775 item descriptions: weapons, armour and clothing, power armour
pieces, ammunition, chems, food and drink, magazines, bobbleheads, notable junk, keys and keepsakes,
and 81 legendary effects keyed by their OMOD form. `fallout4_items_sources.json` records every row's
Fallout Wiki source URL, permanent revision URL, revision ID, retrieval date and match rule.

The rows adapt CC BY-SA 3.0 Fallout Wiki articles and are distributed under CC BY-SA 4.0. Changes:
concise model-assisted paraphrase (DeepSeek through OpenRouter), followed by a full review that
rewrote most rows to remove unsupported detail, stat and crafting wording, and spoilers; legendary
effects are hand-written paraphrase. Every row passed the twelve-word copy guard against its full
source article. Item identities are plugin and local FormID records read from the owner's installed
masters; forms that share a display name share one description. No game text or asset is shipped.

## Named item pack — 20 December 2026

## Appearance rewrite — 24 December 2026

119 placeholder character `appearance` fields (such as Human man.) were rewritten from the actor record, the existing
biography and the credited Fallout Wiki page, under CC BY-SA 4.0. Per-row records with the previous text and the wiki
revision used are in `fallout4_appearance_sources.jsonl`.

The `fallout4-items-named` catalog pack (`fallout4_items_named.json`) adds the 43 named variants from
`fallout4_rare_equipment_review.json`, each keyed by its LVLI constructor record with its Fallout Wiki
source link. The one- or two-sentence descriptions are new hand-written paraphrase of the reviewed
effect notes under CC BY-SA 4.0, adapted from CC BY-SA 3.0 sources, without stats or quest spoilers.
