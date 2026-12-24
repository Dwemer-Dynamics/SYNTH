# LibraryManager

The file tools of the three library pages (`Synth\Managers\LibraryManager\*`, R13c).

| Class | Role |
| --- | --- |
| `ItemDescriptionResolver` | Disconnected base-item lookup. Requires a current raw manifest, matching generation and uppercase eight-digit runtime and local base IDs. Authored blanks allow stock and block generation. Eligibility is advisory and must be rechecked under serialization before any future write. |
| ItemGameTextWriter | Disconnected localized text admission. Requires a trusted session verifier and exclusive session ownership through commit. Rechecks the resolver under catalogue locks. No runtime caller. |
| `AutoItemDescriptions` | Automatic item descriptions, off unless `ITEM_AUTO_DESCRIPTIONS_ENABLED`. The game posts `synth.item.describe.v1` to `POST /api/v1/items/describe` (`protocol/v2/schemas/item-describe.schema.json`) for an item it saw or carries: plugin, local and runtime FormID, name, form type and its own text and stats. The answer (`synth.item.describe.result.v1`) is `disabled`, `no_connector`, `known`, `queued`, `pending`, `described`, `tried` or `full`; no model is called. An item with a stock description, any authored row (even blank) or generated text is `known`. Others are queued once in `core_item_description_request` (at most 200 waiting). The `item-descriptions` worker asks the Small Tasks Model (`CORE_CONNECTOR_SMALL`, prompt `item_auto_description`) for one to three sentences, at most `ITEM_AUTO_DESCRIPTIONS_PER_HOUR` (20) calls an hour, and stores the answer in `core_item_description_custom` with origin `auto` only where the key has no row and no stock text. A failed or UNKNOWN answer waits 24 hours before the game may queue the item again. Readers treat `auto` rows like game and picture rows. The Descriptions page marks them Auto: Edit saves the text as yours (`manual`), Delete (`POST /api/v1/library/items/auto-delete`) removes it and the item is not described again. |
| `ItemInstanceDescriptions` | Extra equipment-prompt text for one equipped item, beside its base description (`TurnPromptBuilder` passes `forItem` to `synth_protocol_equipment_prompt`). `effect`: the first fitted mod (`mod_form_ids`, `context.item_effects.v1`, flat) with catalog text, cut to one sentence; the 81 legendary effects of `fallout4-items` are keyed by their OMOD form. `named_item`: the reviewed named variant (`data/fallout4_items_named.json`) whose display name and carrier base both match; its text is the constructor-keyed row, so your row for that key wins. Both read through `ItemDescriptionResolver::readMapped` and never write. |
| `LibraryCsv` | Import, export, example file and delete-all for NPC Biographies (`npcbio`), Descriptions (`items`) and World Knowledge (`worldknowledge`). Imports read the file as the classic upload pages did (UTF-16/UTF-8/Windows-1252, the biography page's delimiter detection, the same column order and normalisation) and replace your entry with the same key; stock entries are never touched. One `.csv` of at most 8 MiB and 20,000 rows. Biographies and descriptions also take the `.json` file their JSON export makes: at most 4 MiB, and 2,000 biographies or 10,000 descriptions. |

Routes: `GET /api/v1/library/{kind}/export.csv|example.csv`, `GET /api/v1/library/{npcbio|items}/export.json|removed`,
`POST /api/v1/library/{npcbio|items}/restore|restore-all`, `POST /api/v1/library/{kind}/delete-all`, `POST /api/v1/library/worldknowledge/import` and
`POST /api/v1/library/worldknowledge/catalog-sync` (`api/v1/library/files.php`; writes take the edit API write gate and the
session token, and delete-all the typed words). The rows themselves are edited through the edit API and
`WorldKnowledgeManager\WorldKnowledgeLibrary`.

Each biography and description records its `origin`: `manual` when it was typed or copied in an editor, `import` when it was
uploaded. The pages show them as Manual and Custom. Biographies saved before the column existed count as `import`.

Deleting a biography or description, one or all, moves the whole row to `core_library_removed` in the same transaction
(`LibraryRemoved`, Recently Deleted on the pages). A second deletion of the same key replaces the first. Restore puts back the
text, spelling and origin. It is all-or-nothing: when an entry clashes with a current one of yours, nothing is restored.

A JSON file has `format` (`synth-npc-biography-templates-1` or `synth-item-descriptions-1`) and a list (`items` or `rows`) with the
CSV columns. It goes through the same review as a CSV file; JSON null and empty text import as a blank CSV cell does.

For descriptions and biographies, POST multipart to `/api/v1/library/{items|npcbio}/import/review` with
`csrf_token`, `file` and `action=preview`. Check every replacement, including ownership changes from game,
picture or manual to import. Invalid records, duplicate keys and ambiguous biography names block the file.
An item key is the exact trimmed plugin and normalized base ID. Biography names use the editor's PostgreSQL
case folding. Replacements retain stored name spelling. Missing or empty optional biography values become
SQL null except for empty tags. Item CSV has no null marker, so empty item fields import as empty strings.

Biography templates store starting feelings in `sentiments` as a `synth-sentiment-seed-1` JSON document (`SentimentSeed::validate()`); a classic `relationships` CSV column is accepted and ignored.
Headerless biographies require a consistent column count. Include a header when the first name matches
a column such as Race or when the first record could be mistaken for a header.

To commit, resend the same bytes with `action=apply` and the returned `review_token`. Each session has
one pending review per library. Apply consumes it, locks that custom table, checks the destination again
and verifies all rows before commit. On a 409 preview again. If acknowledgement is lost, reload and check
the saved entries before retrying. World Knowledge keeps its own article importer.
