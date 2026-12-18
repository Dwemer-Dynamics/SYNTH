# LibraryManager

The CSV tools of the three library pages (`Synth\Managers\LibraryManager\*`, R13c).

| Class | Role |
| --- | --- |
| `ItemDescriptionResolver` | Disconnected base-item lookup. Requires a current raw manifest, matching generation and uppercase eight-digit runtime and local base IDs. Authored blanks allow stock and block generation. Eligibility is advisory and must be rechecked under serialization before any future write. |
| ItemGameTextWriter | Disconnected localized text admission. Requires a trusted session verifier and exclusive session ownership through commit. Rechecks the resolver under catalogue locks. No runtime caller. |
| `LibraryCsv` | Import, export, example file and delete-all for NPC Biographies (`npcbio`), Descriptions (`items`) and World Knowledge (`worldknowledge`). Imports read the file as the classic upload pages did (UTF-16/UTF-8/Windows-1252, the biography page's delimiter detection, the same column order and normalisation) and replace your entry with the same key; stock entries are never touched. One `.csv` of at most 8 MiB and 20,000 rows. |

Routes: `GET /api/v1/library/{kind}/export.csv|example.csv`, `POST /api/v1/library/{kind}/delete-all`, `POST /api/v1/library/worldknowledge/import` and
`POST /api/v1/library/worldknowledge/catalog-sync` (`api/v1/library/files.php`; writes take the edit API write gate and the
session token, and delete-all the typed words). The rows themselves are edited through the edit API and
`WorldKnowledgeManager\WorldKnowledgeLibrary`.

For descriptions and biographies, POST multipart to `/api/v1/library/{items|npcbio}/import/review` with
`csrf_token`, `file` and `action=preview`. Check every replacement, including ownership changes from game,
picture or manual to import. Invalid records, duplicate keys and ambiguous biography names block the file.
An item key is the exact trimmed plugin and normalized base ID. Biography names use the editor's PostgreSQL
case folding. Replacements retain stored name spelling. Missing or empty optional biography values become
SQL null except for empty tags. Item CSV has no null marker, so empty item fields import as empty strings.

Biography exports write legacy empty Relationships arrays as empty objects. Other arrays remain invalid.
Headerless biographies require a consistent column count. Include a header when the first name matches
a column such as Race or when the first record could be mistaken for a header.

To commit, resend the same bytes with `action=apply` and the returned `review_token`. Each session has
one pending review per library. Apply consumes it, locks that custom table, checks the destination again
and verifies all rows before commit. On a 409 preview again. If acknowledgement is lost, reload and check
the saved entries before retrying. World Knowledge keeps its own article importer.
