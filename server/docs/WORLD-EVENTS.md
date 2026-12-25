# World events

`context.world_events` (protocol v2). The client sends things that happened around the player as one closed
list of 1 to 8 events on its own context: `crime_witnessed`, `fast_travel`, `furniture_used`, `item_picked_up`,
`container_exchange`, `downed` and `mod_event` (a line another mod reported through the client's public mod API). The server admits them, writes one history row per event and lets the NPCs present
refer to them. The client side and its hook evidence are in the SYNTH repository's `docs/design/WORLD-EVENTS.md`; the
schema is `protocol/v2/schemas/world-events.schema.json` (mirrored byte for byte).

Source: `managers/ContextManager/WorldEvent.php` (validation, grant, prompt sentence) and
`managers/ContextManager/WorldEventHistory.php` (storage); thin hooks in
`managers/ListenerManager/Native/synth_ingress.php` (closed payload key, validation, capability gate),
`managers/MessageHandler/Native/synth_protocol_state.php` (persist inside context admission, history types) and
`managers/MessageHandler/Native/response.php` (`status.world_events` grant).

## Behavior

- The grant: an init that is v2, flat and lists `context.world_events` receives `status.world_events: true`. VR 1.2.72
  needs v2, that same capability, `context.world_events.vr.v1` and `context.world_events.activation.v1`.
  For this offer only player furniture entry and named activator use qualify. Both status grants are required by the VR client.
  Independently, `context.vr_observations.v1` with the world grant permits one closed synthvr sleep
  or wait outcome per batch. Mixed batches and duplicate base forms are rejected.
  Additional world subtypes, dynamic bases, other actors and mixed unsupported batches are refused.
- Validation is closed per kind (see `protocol/v2/README.md`): unknown kinds, missing or foreign fields, empty
  exchanges, crimes without witnesses, zero form IDs, duplicate event IDs and more than 8 events are refused (HTTP 422).
- Storage reuses the observation timeline: one `world_event` history row per event, written inside context admission's
  session lock with the same frontier rules as reading and player events. No new table, column or migration. The context
  snapshot drops the list; the history rows are the only copy.
- Who may recall it: the player, the context's audience and every actor or witness the events name.
- Idempotency: the same `event_id` in the same session, generation and playthrough with the same content is a no-op;
  different content is a conflict (HTTP 409) that rolls the admission back. The lookup reaches back 256 contexts.
- `SMALL_GAMEPLAY_EVENTS` (on by default) is the master switch: off, no world event and no chem or food line is stored, so
  nothing comments on or learns from one. `WORLD_EVENTS_IGNORED` drops single kinds.
- `HARVEST_REPEAT_SECONDS` (0 by default, real seconds): a plant told this recently is left out of the next
  `items_harvested` line, and the line is skipped when nothing new is left. The row keeps the whole `input_event`, so a
  retry still matches, and `told_items` holds the shorter list.
- Prompt sentences (names are untrusted game text: quotes become typographic, the people separator and line or bidi
  controls are removed):
  - `<Player> was seen stealing by <Witness> and <Witness>.` (also murder, attacking someone, picking someone's pocket)
  - `<Player> fast travels to <Destination>, a journey of 3.5 hours.`
  - `<Actor> starts using the <Furniture>.`
  - `<Player> picks up <Item> x2.`
  - `<Player> gives <Partner> <Item> x3. <Player> takes <Item> from <Partner>.`
  - `<Actor> falls to the ground, badly hurt.`
  - `<Text>` for a `mod_event`: the reporting mod's line, cleaned like a name and shown as reported, never followed as
    an instruction. Its `source` and `name` are stored with the event but not shown.
  - Small deeds, only from a client that listed `context.world_events.detail.v1` (granted as `status.detail_events: true`;
    without the listing they are refused with HTTP 422): `<Player> picks the lock of something locked.`, `<Player> hacks
    the terminal <Terminal>.`, `<Player> crafts <Item> x2 and <Item> at the <Station>.`, `<Player> and party cleared
    <Location>.`
  - Settlement work and gathering, only from a client that listed `context.world_events.detail.v2` (granted as
    `status.detail_events_v2: true`; otherwise refused with HTTP 422): `<Player> builds <Item> x3, <Item> and <Item> at
    <Settlement>.`, `<Player> gathers <Item> x2 and <Item>.`
  - The player getting addicted, only from a client that listed `context.world_events.detail.v3` (granted as
    `status.detail_events_v3: true`; otherwise refused with HTTP 422): `<Player> is now addicted to <Addiction>.`
  - Activator use, only from a client that listed `context.world_events.activation.v1` (granted as
    `status.activation_events: true`; otherwise refused with HTTP 422): `<Player> uses the <Activator>.` It leaves the
    prompt after 1 game hour, like furniture use.
  - A perk the player took, only from a client that listed `context.world_events.perk.v1` (granted as
    `status.perk_events: true`; otherwise refused with HTTP 422): `<Player> took <Perk> (rank 2).` (no rank for rank 1).
    Quickstart's Reduced and Simple prompt sizes tick it in `WORLD_EVENTS_IGNORED`, as CHIM's Reduced drops skill_increase.
  - A survival illness the player came down with, only from a client that listed `context.world_events.illness.v1`
    (granted as `status.illness_events: true`; otherwise refused with HTTP 422): `<Player> has come down with <Illness>.`
    Quickstart's Simple prompt size ticks it in `WORLD_EVENTS_IGNORED`, as CHIM's Simple drops disease_contracted.
  - A perk magazine the player read for the first time, only from a client that listed `context.world_events.magazine.v1`
    (granted as `status.magazine_events: true`; otherwise refused with HTTP 422): `<Player> reads <Magazine>.` The client
    replaces that magazine's pickup with the read, so history does not say both. Quickstart's Reduced and Simple tick it
    in `WORLD_EVENTS_IGNORED` too.
  - A Charisma speech challenge the player passed or failed, only from a client that listed
    `context.world_events.speech.v1` (granted as `status.speech_events: true`; otherwise refused with HTTP 422):
    `<Player> persuaded <NPC>.` or `<Player> failed to persuade <NPC>.` (`actor` is the NPC, `outcome` is `succeeded` or
    `failed`). Quickstart's Simple prompt size ticks it in `WORLD_EVENTS_IGNORED`.
  - A place the player discovered on the map, only from a client that listed `context.world_events.discovery.v1`
    (granted as `status.discovery_events: true`; otherwise refused with HTTP 422): `<Player> discovered <Location>.`
  - A radstorm starting or ending where the player stands outdoors, only from a flat client that listed
    `context.world_events.radstorm.v1` (granted as `status.radstorm_events: true`; otherwise refused with HTTP 422):
    `A radstorm rolled in over <Player>.` or `The radstorm over <Player> passed.` The same grant admits
    `world.radstorm: true` in the world snapshot; `WorldManager::promptBlock()` then adds
    `<radstorm>A radstorm is under way.</radstorm>` to the `<world>` block.
- `PICKUP_MIN_CAPS` (0 by default) goes to a flat client that listed `context.pickup_minimum.v1` as
  `status.pickup_min_caps` in the init acknowledgement. The client drops pickups whose stack is worth less, because the
  server never sees a price. Its own `[RpgEvents] PickupMinValue` still counts: the higher of the two wins.

A nearby companion may comment on `downed`, `fast_travel`, `container_exchange`, `item_picked_up`, `furniture_used`,
`location_cleared`, `terminal_hacked`, `lock_picked`, `items_crafted`, `settlement_built`, `items_harvested`,
`player_addicted`, `object_activated`, `player_perk_gained`, `player_illness`, `player_magazine_read`,
`player_speech_challenge` and `weather_radstorm_started` (the last thirteen only when ticked in `RPG_COMMENTS`; no default
list has them) through a
`world_reaction` trigger (`managers/ContextManager/WorldEventComment.php`; see `managers/ContextManager/README.md`).

The flat client infers `fast_travel` from a game-time jump and a move to a far exterior cell (the client
`docs/design/WORLD-EVENTS.md`), and sends `crime_witnessed` only when its INI turns it on.
