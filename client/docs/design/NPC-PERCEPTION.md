# NPC perception (client)

When the server builds a reply for an NPC, it can ask the game what that NPC has in front of its eyes and show it in
the prompt as `<in_sight>`. The scan is text only and takes no picture; an
optional view picture is a separate capture (HANDOFF.md, "NPC view pictures candidate"). The wire
contract is the game RPC method `actor.perception` in [protocol/v2/README.md](../../../protocol/v2/README.md) ("Game RPC
over the wake-up channel"); the server half is `server/managers/ContextManager/NpcPerception`. Not yet exercised
in the game: see [ALPHA-ACCEPTANCE.md](ALPHA-ACCEPTANCE.md#npc-perception).

Code: `src/features/vision/NpcPerception.{h,cpp}` (plain data, the eye-cone math and the bounds),
`src/fallout/flat/FlatPerceptionScan.{h,cpp}` (the flat game walk), the `actor.perception` handler in
`src/net/game_rpc_reads.hpp`, and `IFalloutRuntime::scan_perception`. Tests: the transport suite and the R01 wire
golden gate.

## Why a game RPC read

The scan is a server read, not a new context field. The server knows which NPC will answer only when it builds the
prompt (the listener, a Rechat responder, an ambient speaker), so it asks for exactly that NPC, once per reply. A context
field would scan on every capture and only for the scene's target. The read uses the existing `rpc.game` channel (on by
default), is bound to the dialogue's game-read budget, and fails closed: without the channel, or on VR, the prompt goes
on without the section.

## The scan

Game thread only, through the session's dispatcher, like every other game read.

- **Who:** a loaded, enabled, living NPC in the player's area. Never the player.
- **Cone:** 110 degrees around the NPC's horizontal eye direction, 2048 units indoors and 4096 outdoors.
  The eye position and direction come from the responding NPC with camera offset disabled. Each tag says where it is: `ahead`, `ahead_left`, `ahead_right`, `left` or `right`; `level`, `above`
  or `below`; and its distance.
- **People and creatures:** the player and the high-process actors in the cone. One is kept only when the NPC's own
  detection reports a line of sight and a visual level to it (the same check enemy awareness uses). Flags: `player`,
  `dead`, `hostile`, `in_combat`, `sitting`, `sleeping`, `weapon_drawn`, `teammate`, `in_reach`. A person or creature
  carries its form ID and plugin.
- **Objects:** named loose items, containers, doors, furniture, terminals and activators of the NPC's own cell, in the
  cone. Flat aims at each loaded object's world bound center. A clear ray or a first hit in that object's
  scene tree qualifies. A different first hit blocks it. Actors spend the sight budget first, then objects
  nearest first, after releasing the cell lock. Flags: `locked` (doors, containers, terminals) and `in_reach` (150 units).
- **Bounds:** at most 64 actors, 48 sight checks, 512 cell references and 24 tags, nearest first. A bound that was hit
  makes the scan `partial`. Names lose control and markup characters and are cut to 80 characters. The result holds
  copied values only.

## Limits

- Collision geometry can differ from visible surfaces. A single ray may miss a partially visible object.
  Failed picks or invalid bounds omit that object and mark the scan partial. Missing physics or an invalid
  eye pose leaves partial actor text with the body heading or estimated eye height as needed.
- A failed request may reuse text for the same session, playthrough, form and plugin for up to 60 seconds.
  A fresh scan can therefore differ from a prompt built during a timeout.
- Only the NPC's own cell is walked for objects; an object across an exterior cell border is missed.
- Door destinations are not read (that needs the teleport extra data, which takes the extra-data lock).
- VR never registers the method, so the server never asks.
