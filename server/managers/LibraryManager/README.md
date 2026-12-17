# LibraryManager

The CSV tools of the three library pages (`Synth\Managers\LibraryManager\*`, R13c).

| Class | Role |
| --- | --- |
| `ItemDescriptionResolver` | Disconnected base-item lookup. Requires a current raw manifest, matching generation and uppercase eight-digit runtime and local base IDs. Authored blanks allow stock and block generation. Eligibility is advisory and must be rechecked under serialization before any future write. |
| ItemGameTextWriter | Disconnected localized text admission. Requires a trusted session verifier and exclusive session ownership through commit. Rechecks the resolver under catalogue locks. No runtime caller. |
| `LibraryCsv` | Import, export, example file and delete-all for NPC Biographies (`npcbio`), Descriptions (`items`) and World Knowledge (`worldknowledge`). Imports read the file as the classic upload pages did (UTF-16/UTF-8/Windows-1252, the biography page's delimiter detection, the same column order and normalisation) and replace your entry with the same key; stock entries are never touched. One `.csv` of at most 8 MiB and 20,000 rows. |

Routes: `GET /api/v1/library/{kind}/export.csv|example.csv`, `POST /api/v1/library/{kind}/import|delete-all` and
`POST /api/v1/library/worldknowledge/catalog-sync` (`api/v1/library/files.php`; writes take the edit API write gate and the
session token, and delete-all the typed words). The rows themselves are edited through the edit API and
`WorldKnowledgeManager\WorldKnowledgeLibrary`.
