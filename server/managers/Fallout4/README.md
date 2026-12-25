# Fallout4

Fallout 4 game specifics that are not one feature's: readers of the game's own file formats and of shipped Fallout 4
reference data.

## NavmeshReader

`NavmeshReader::read($paths)` reads the navigation graph of a Fallout 4 load order straight from its plugin files, offline:
no game, client or engine. Background Life stores it for travel estimates (`managers/BglManager/BglRoutes.php`, run by
`bin/bgl-nav-graph.php`). It is flat Fallout 4's format (record version 15); VR is not qualified.

**Input.** The plugin paths in load order, masters first. The order decides overrides; every master a file names must come
earlier. A light plugin is one with the light flag or the `.esl` extension.

**What it reads.** Only three kinds of record; every other record and top-level group is skipped by size.

- `NAVI.NVMI` (version 15): per navmesh, its centre, its frame (a worldspace and grid cell, or an interior cell), its
  first adjacency list and its door portals. The second adjacency list has no established meaning and is not used.
- `NAVM.NVNM` (version 15): the winning mesh's frame and edge links. A deleted mesh removes its node and the links into it
  until a later plugin brings it back.
- `REFR.XTEL`: where a door leads. A later override without one removes it.

Every form is keyed by its owning plugin and local id, resolved through the file's own master list, so the key survives
load-order slot changes.

**Graph.** A node is an indexed navmesh that is not deleted, with its frame and centre (rounded game units). Links are
unique unordered pairs: first the index's adjacency, then the winning mesh's edges, then doors whose destination door is
a portal of another indexed mesh. No link is ever invented: a door is never made two-way. A mesh edge to a mesh no plugin
defines is skipped and counted as `dangling_links`; the game's own Far Harbor and Nuka-World meshes have such edges.

**Fail closed.** Only `ok` carries a graph. Otherwise the status says why: `manifest` (bad name, missing or repeated master,
form of an unknown plugin, light id overflow), `io`, `malformed`, `unsupported` (another record version or layout),
`limit` or `incomplete` (an index entry whose mesh is missing or in another frame, an index link to a mesh no plugin
defines, or more dangling mesh edges than 1,024 or 1% of all mesh edges).

**Limits.** 254 plugins, 400 MiB per file and 1536 MiB of file and inflated record bytes in all, 16 MiB per stored and
32 MiB per inflated record (inflated in 16 KiB steps), group depth 16, 6 million records, 32 million fields, 2 million list
entries, 4,096 per list, 100,000 nodes, 400,000 links, 20,000 frames and 64 meshes per door. One top-level record group
of one file is held in memory at a time; `Fallout4.esm` needs about 450 MB and 10 seconds.

**Measured** on the game's own files: `Fallout4.esm` gives 7,799 nodes (7,113 exterior) in 324 frames and 10,402 links
(8,906 from the index, 9,977 with mesh edges, 425 more from doors), 988 components, the largest of 6,407 nodes.
`Fallout4.esm DLCRobot.esm` gives 7,823 nodes (one mesh deleted), 331 frames and 10,405 links. Far Harbor (`DLCCoast.esm`)
and Nuka-World (`DLCNukaWorld.esm`) each have mesh edges to meshes no plugin defines: 32 and 112, skipped as
`dangling_links`. `Fallout4.esm DLCCoast.esm` gives 10,390 nodes, 351 frames and 13,913 links; `Fallout4.esm
DLCNukaWorld.esm` gives 9,683 nodes (seven meshes deleted), 362 frames and 12,356 links. The full DLC order (Robot,
Workshop 1, Far Harbor, Workshop 2 and 3, Nuka-World) gives 12,305 nodes, 401 frames and 15,871 links, 144 dangling.

## PerkDescriptions

`PerkDescriptions::describe($plugin, $formId)` returns the shipped description of one perk rank of an official master,
or null. It reads `resources/perk-descriptions/fallout4.json` once per process and keys it by plugin and local FormID
(the low six hex digits of the runtime ID; every official master is a full plugin). `ContextManager/WorldEventComment`
adds it to the comment on a perk the player took. Format and rules: `resources/perk-descriptions/README.md`.
