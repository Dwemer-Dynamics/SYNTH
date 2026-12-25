# Perk descriptions

`fallout4.json` gives one short, generic description for each playable perk rank of the seven official Fallout 4
masters (`Fallout4.esm`, `DLCRobot.esm`, `DLCworkshop01.esm`, `DLCCoast.esm`, `DLCworkshop02.esm`, `DLCworkshop03.esm`,
`DLCNukaWorld.esm`). It is the Fallout 4 counterpart of the CHIM 4 spell descriptions. `managers/Fallout4/PerkDescriptions.php`
reads it at runtime; there is no database table.

When the Sole Survivor takes a perk (`player_perk_gained`, `context.world_events.perk.v1`), the comment the party hears
names the perk and adds its rank's description. The client reports the highest rank record held, so every rank record has
its own entry.

## Fields

| Field | Meaning |
| --- | --- |
| `plugin`, `local_formid` | The PERK record: its owning master and eight-digit local FormID. The lookup key. |
| `editor_id`, `name` | The record's editor ID and display name, for review only. |
| `description` | One sentence, at most 80 characters (the comment slot limit), ASCII, no double quotes. |

## Rules

- Write what the rank does as people in the world would see it: no numbers, no game terms (V.A.T.S., experience,
  ranks) and no "you". Leave out spoilers.
- Bind by plugin and local FormID only. A perk of another plugin, or a record not listed here, gets no description.
- The 326 entries cover all 333 playable, named, non-deleted PERK records of the masters except seven internal
  ones with no description of their own (combat zone, creature, hazmat suit and power armor helpers, and the courser
  and survival-mode script perks).

## Source

The descriptions are written in our own words from the effect of each PERK record in the official masters. No game text
(perk descriptions, dialogue or terminal text) is included, and no wiki text is adapted. Fallout and related names are
trademarks of their respective owners; this list is not endorsed by Bethesda Softworks.
