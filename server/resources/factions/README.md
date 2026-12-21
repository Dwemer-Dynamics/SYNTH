# Curated factions

`fallout4-curated.json` names, describes and sets the default visibility of factions in the seven official
Fallout 4 masters (`Fallout4.esm`, `DLCRobot.esm`, `DLCworkshop01.esm`, `DLCCoast.esm`, `DLCworkshop02.esm`,
`DLCworkshop03.esm`, `DLCNukaWorld.esm`). `managers/FactionManager/FactionCatalog.php` reads it.

Most faction records in those masters only steer scripts, crime, vendors or combat, and many important groups have no
display name at all. So a faction of an official master shows in prompts only when this list names it. Every other
faction of those masters is hidden. Factions of other plugins keep the automatic rules.

## Fields

| Field | Meaning |
| --- | --- |
| `plugin`, `local_formid` | The faction record: its owning master and eight-digit local FormID. |
| `editor_id` | The record's editor ID. When the game reports a different editor ID, the faction counts as unlisted. |
| `name` | The name shown in prompts and on the Factions page. |
| `description` | One or two sentences for the member's own profile; nearby actors see the start of it. |
| `visibility` | `public` (the member and nearby actors), `secret` (only the member) or `hidden` (no prompt). |
| `knowledge_tag` | Optional. The World Knowledge access tag a member holds (a vocabulary class), whatever the visibility. |
| `source` | The Fallout Wiki page revision the description adapts: permanent `url` and `revision_id`. |

Two records may share a name, for example a town's inner and outer guard. A prompt lists the same line once.

Values saved on the Factions page win over this list, and so do names and descriptions from the item description
catalog (yours or stock) for the same record. Clearing a Factions page value restores these defaults.

## Attribution

The descriptions are short paraphrases of the Fallout Wiki at Fandom article named in each entry's `source`, by its
contributors, licensed under [CC BY-SA 3.0](https://creativecommons.org/licenses/by-sa/3.0/). The adapted text in
this file is distributed under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/). Changes: rewritten
in our own words, cut to one or two sentences, spoilers and hidden identities left out. No game dialogue or other game
text is included. Fallout and related names are trademarks of their respective owners; this list is not endorsed by
Bethesda Softworks or Fandom.
