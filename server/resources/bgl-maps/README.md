# Background Life maps

The Background Life map page (Playthrough › World & Quests › Background Life Map, `managers/BglManager/BglMap.php`) can
switch between the Commonwealth, Far Harbor and Nuka-World. Each map is one small JSON file here. The files are text only:
SYNTH ships no map picture.

## Why there is no picture

The game's own world and Pip-Boy map art belongs to the game's publisher and may not be redistributed, and no openly licensed Fallout 4 map
with a clear licence was found. So by default a map is drawn from the location catalog the game sends (each catalog
place as a dot, discovered places named) under a cell grid. A user may lay their own picture under it (below). The picture
stays on their machine and is never committed.

## Fields

| Field | Meaning |
| --- | --- |
| `id` | Lower-case letters, digits and dashes; the file name without `.json`. |
| `name` | Shown in the map switcher. |
| `order` | Lower first in the switcher. |
| `worldspace.plugin`, `worldspace.editor_id` | The map's worldspace. It is matched to the location catalog's map worldspaces on the plugin and editor id, else to the plugin's map worldspace with the most catalog places. |
| `cells` | `x0`, `y0`, `x1`, `y1`: the cells shown before the catalog has places on the map. Once it has, the view is their extent plus two cells. |

Coordinates are game units: x grows east, y north, a cell is 4096 units.

## Your own map picture

1. Put a JPEG, PNG or WebP picture of at most 16 MB in the server's `data/bgl-maps/` folder (Git ignores it), for example
   one you exported from your own game files.
2. Next to it, save `data/bgl-maps/<map id>.json`:

```json
{
  "image": {"file": "commonwealth.jpg", "nw": [-200000, 200000], "se": [200000, -200000]}
}
```

`nw` and `se` are the game coordinates `[x, y]` of the picture's top-left and bottom-right corners. The page stretches the
picture between them, and every marker is placed by the same coordinates. To find them, stand at two far-apart spots in
game and compare the markers with the picture; adjust the corners until they match.

`{"enabled": false}` in that file hides the map from the switcher. A file that is malformed, larger than 4 KB or names a
missing picture is ignored. The picture is served only to the dashboard (`GET /api/v1/edit/bgl/map-image/<map id>`).
