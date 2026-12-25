# World events

Negotiated `context.world_events`: things that happen around the player travel as one closed
`payload.world_events` list (1 to 8 events) on their own context. The server stores one history row per event and
shows one sentence each in the prompt. The [optional VR observer](READING-EVENTS.md#optional-vr-observations) sends only rest outcomes.

VR 1.2.72 can independently report player furniture entry and named activations. Both typed
sources must map and register. Both world and activation grants are required. DetailEvents
controls activations. Menus, workshops and queue saturation can drop observations. Static
base forms share a 30-second cooldown after admission, even across placed copies.
See `src/fallout/vr/VrWorldEvents.cpp`. Quest transitions remain disabled.

Source: `src/fallout/flat/flat_world_events.hpp`, `src/core/world_event.hpp`, `src/client/world_event_delivery.hpp`;
schema `protocol/v2/schemas/world-events.schema.json`. Server: `server/docs/WORLD-EVENTS.md`.

## Kinds

| Kind | Flat client | Source |
| --- | --- | --- |
| `furniture_used` | sent | pinned `TESFurnitureEvent` source; enter only; the player or a teammate |
| `item_picked_up` | sent | pinned `TESContainerChangedEvent` source; a move from no container into the player (`actor` omitted) or a confirmed teammate world pickup (`actor` set after `teammate()` + nonblocking game-thread inventory confirmation and 64-entry claim-ring dedup, excluded during `ContainerMenu` exchanges). FO4 teammate `TESContainerChangedEvent` firing and `referenceFormID` population are not verified in game yet |
| `container_exchange` | sent | same source; moves between the player and a teammate while the container menu is open |
| `downed` | sent | exact bleedout slot (trigger only, below); the player or a teammate in bleedout or essential-down |
| `crime_witnessed` | off by default (`[RpgEvents] CrimeEvents=false`) | exact crime misc-stat slots (trigger only, below) |
| `fast_travel` | sent | inferred on the game pump from two samples (below); no engine event exists |
| `mod_event` | sent | another mod's context event through the public mod API ([MOD-API.md](MOD-API.md)); queued by `src/features/plugins/ModEvents`, added after the game's own events within the batch limit |
| `lock_picked` | sent after `detail_events` (`[RpgEvents] DetailEvents=true`) | pinned `LocksPicked` source; empty event, so no `object` |
| `terminal_hacked` | same | pinned `TerminalHacked` source; its handle names the terminal |
| `items_crafted` | same | `ItemCrafted` sink, one per item; one event per station visit (up to 8 stacks), sent once no crafting menu is open for 3 seconds |
| `location_cleared` | same | pinned `TESLocationClearedEvent` source; only while the player stands in that location, once per location per load |
| `settlement_built` | sent after `detail_events_v2` (same setting) | `Workshop::RegisterForItemPlaced`, kept only while `WorkshopMenu` is open; one event per workshop visit (up to 8 stacks, the workshop's location as `object`), sent once the menu is closed for 3 seconds; scrapping is not reported |
| `items_harvested` | same | `TESHarvestEvent::ItemHarvested` source, kept only when the player harvested; harvests within 30 seconds of the first become one event (up to 8 stacks) |
| `player_addicted` | sent after `detail_events_v3` (same setting) | `TESMagicEffectApplyEvent` on the player whose effect belongs to an ALCH's `addictionItem` spell (map read from `TESDataHandler`, no hard-coded FormIDs); `object` is the addiction spell named by the ALCH's `addictionName`; once per addiction per 10 game minutes; effects during a load and for 10 seconds after are dropped. Not checked in game yet |
| `object_activated` | sent after `activation_events` (same setting) | a second `TESActivateEvent` sink (`src/fallout/flat/flat_activation_events.hpp`), kept only when the player activated a base form of type ACTI with a name; terminals, doors, containers and furniture have other form types; skipped while `WorkshopMenu` is open; one event per object per 30 seconds |
| `player_perk_gained` | sent after `perk_events` (same setting) | the game's PerkAdded event has no reachable source, so `src/fallout/flat/flat_perk_events.hpp` diffs: 10 seconds after a load it reads every playable, visible `BGSPerk` rank chain (`nextPerk`) from `TESDataHandler` and sums `Actor::GetPerkRank` for the player; when `LevelUpMenu` closes it reads again and sends one event per chain whose rank rose (`object` is the highest held rank's perk, `rank` the new total), at most 8. Console or quest perks show up at the next `LevelUpMenu` close. Not checked in game yet |
| `player_illness` | sent after `illness_events` (same setting) | the `player_addicted` sink: survival mode gives an illness by equipping its ALCH on the player, so the map is every effect of an ALCH carrying the `HC_EffectType_Disease` keyword (matched by EditorID; no hard-coded FormIDs) minus any effect an ALCH without that keyword also lists (antibiotics carry the keyword on their effect); `object` is the illness ALCH (for example `Infection`); once per illness per game hour; the same 10-second load settle, so a load that re-applies current illnesses is dropped; a cure is not reported. The log says `N illness effects mapped` (6 on vanilla). The illness ALCH equip is also dropped from actor events, so it is never told as the player using an aid item. Not checked in game yet |
| `player_magazine_read` | sent after `magazine_events` (same setting) | `BooksRead` has no reachable source, so `src/fallout/flat/flat_magazine_events.hpp` diffs perk ranks: once per process it maps every `TESObjectBOOK` whose `data.flags` has 0x10 (adds a perk) to `data.teaches.perk` (about 100 on vanilla; the log says how many); 10 seconds after a load it reads `Actor::GetPerkRank` for each mapped perk, then every 2 seconds and at once when a pickup of a mapped BOOK arrives; a rank that rose is one event whose `object` is the BOOK. The pickup of that BOOK is held up to 3 seconds and replaced by the read, so history does not say both; a copy already read raises no rank, so its pickup goes out unchanged. A magazine perk added from the console counts as a read. The cost of one full read is logged once. Not checked in game yet |

| `player_speech_challenge` | sent after `speech_events` (same setting) | rides on `FlatVanillaDialogue`: each new eligible NPC line goes to `src/fallout/flat/flat_speech_challenge_events.hpp`, which reads that INFO's own condition list. Fallout4.esm keeps the challenge level (`INCC`) on the player's choice INFO and the result on the NPC's reply INFO as a `GetSpeechChallengeSuccessLevel` condition (== 1 success, == 0 failure, about 750 vanilla INFOs). One such AND condition with a literal value makes one event: `actor` is the speaker, `outcome` `succeeded` or `failed`. A reply with no conditions counts as `failed` only when it is its topic's lone fallback: every other INFO in the topic is a success reply, at most 16 INFOs, no shared response, and not one of five vanilla replies that also answer a non-challenge choice (170 Fallout4.esm topics). Needs the observed-dialogue sampler running (server `observed_dialogue` grant); the same 10-second load settle; once per INFO per game hour; every hit is logged. Not checked in game yet |
| `location_discovered` | sent after `discovery_events` (same setting) | the game's discovery event has no pinned source, so `src/fallout/flat/flat_discovery_events.hpp` diffs map markers: 10 seconds after a load it lists every named plugin location's map marker (`MapMarkerRefType` special references, then `worldLocMarker`) and remembers which can be travelled to; every 3 seconds it reads the undiscovered ones again and sends one event per location whose marker turned. More than 8 at once (a console command) is taken as the new baseline and not told. A marker the game has not loaded cannot be read. Not checked in game yet |
| `weather_radstorm_started`, `weather_radstorm_ended` | sent after `radstorm_events` (not behind `DetailEvents`) | no weather-change event exists, so `src/fallout/flat/flat_radstorm_events.hpp` reads `Sky::currentWeather` every 2 seconds outdoors and matches it against the explicit list in `src/core/radstorm_weather.hpp` (defining plugin + plugin-local FormID: Fallout4.esm 0x1C3D5E, 0x2392A3, 0x222394; DLCCoast.esm 0x0074C6, 0x0247B6; DLCworkshop02.esm 0x000A4F). WTHR records have no radstorm flag or keyword, so a new mod weather is ignored; an override of a listed record still counts. A change counts after two reads in a row agree; indoors the state is held; 10 seconds after a load the first read is only the baseline, so a save loaded mid-storm reports no start. No fields beside `event_id`. Not checked in game yet |

The last eight live in `src/fallout/flat/flat_detail_events.hpp` and need capability `context.world_events.detail.v1` plus
the server's `status.detail_events: true`, because an older server refuses the whole list over one unknown kind. They
only add history rows; a remark needs its key ticked in the server's `RPG_COMMENTS`, which no default list does.
`settlement_built` and `items_harvested` need `context.world_events.detail.v2` and `status.detail_events_v2: true`; the
capability is listed after `context.nearby_equipment.v1`, so only a server that took 256 capabilities sees it.
`player_addicted` needs `context.world_events.detail.v3` and `status.detail_events_v3: true`, listed after
`action.take_held_item` in the same guarded tail.
`object_activated` needs `context.world_events.activation.v1` (listed after detail.v3) and `status.activation_events: true`.
`player_perk_gained` needs `context.world_events.perk.v1` (listed after activation.v1) and `status.perk_events: true`.
`player_illness` needs `context.world_events.illness.v1` (listed after action.before_reply.v1) and `status.illness_events: true`.
`player_magazine_read` needs `context.world_events.magazine.v1` (listed after illness.v1) and `status.magazine_events: true`.
`player_speech_challenge` needs `context.world_events.speech.v1` (listed after vision.place_background.v1, only once the
server took 256 capabilities) and `status.speech_events: true`.
`location_discovered` needs `context.world_events.discovery.v1` (listed last, only once the server took 256 capabilities)
and `status.discovery_events: true`. `context.pickup_minimum.v1`, listed beside it, asks for the server's
`status.pickup_min_caps`; the pickup observer uses the higher of that and `[RpgEvents] PickupMinValue`.

`weather_radstorm_started` and `weather_radstorm_ended` need `context.world_events.radstorm.v1` (listed after
discovery.v1, only once the server took 256 capabilities) and `status.radstorm_events: true`. The same grant lets the
world snapshot carry `world.radstorm: true` while the player stands outdoors under a listed radstorm weather; the server
then adds a radstorm line to the prompt's world block. VR never lists the capability: its world events are a closed
subset, so radstorms are flat only.

`current_package.procedure` is not added: see "Package procedure" below.

## Contract

- The capability is advertised only by the flat client whose observers installed, and used only after the server's
  init acknowledgement carries `status.world_events: true`. Older servers never acknowledge it, so no `world_events`
  key reaches their closed context schema.
- Sinks and hooks copy form IDs or set a flag and return. Names, teammate checks, life state and detection are read on
  the game pump. Each pump turns what it saw into at most eight events, captures one isolated scene for them and queues
  them (four batches per session; overflow drops and is counted, never waits). A retry reuses the original batch,
  event IDs and scene, so a lost response never duplicates a row.
- Repeats are dropped: the same furniture by the same actor or the same actor going down within 60 seconds, the same
  item picked up by the same actor (player or teammate) or the same crime kind within 30 seconds. Several stacks of one
  item picked up by the same actor in one pump are summed. Non-player world pickups also pass through a 64-entry
  thread-safe claim/dedup ring (`FlatWorldEvents::claim_pickup`) keyed by `(receiver, base, reference, epoch)` before
  queuing so scripted or handoff pickups can exclude themselves and distinct placed references of one base still count
  separately. Teammate pickups require `teammate()` plus a live nonblocking inventory count of at least `itemCount` on
  the game pump and are excluded while `ContainerMenu` transfers are open.
- A container exchange is collected while the container menu is open and sent when it closes, one event per partner.
  Moves outside that window (scripts, SYNTH's own give actions) are not reported. More than eight stacks on a side set
  `truncated`.
- Names are cleaned like reading titles (markup and control characters dropped, at most 128 code points). An item or
  actor without a usable name is skipped.

## Hook evidence (Fallout4.exe 1.11.240.0)

Read-only RTTI inspection of the installed `Fallout4.exe` (SHA-256
`FDCEF37AC1230AF6D0B0050EB2142B139EF3A867B37B9211FB6EDFCC646072F8`, the same build as
[FLAT-REST-EVENT-EVIDENCE.md](FLAT-REST-EVENT-EVIDENCE.md)). Each vtable was found from its complete-object locator; the
subobject offset and base class come from the class hierarchy descriptor. The check reproduces the existing death slot
(`BasicEventHandler` offset 0xC8, slot 1 RVA 0x011931A0) used by the actor events.

| Handler | CommonLibF4 VTABLE ID | Subobject / base | Vtable RVA | Slot 1 RVA |
| --- | --- | --- | --- | --- |
| `GameScript::BasicEventHandler` | `GameScript__BasicEventHandler[28]` | 0xE0 `BSTEventSink<TESEnterBleedoutEvent>` | 0x025DA3A0 | 0x011937F0 |
| `MiscStatIncrementer<MurderCrime::Event>` | `__MiscStatIncrementer_MurderCrime__Event_[0]` | 0x0 `BSTEventSink<MurderCrime::Event>` | 0x02567180 | 0x00C52900 |
| `MiscStatIncrementer<AssaultCrime::Event>` | `__MiscStatIncrementer_AssaultCrime__Event_[0]` | 0x0 `BSTEventSink<AssaultCrime::Event>` | 0x02567150 | 0x00C52880 |
| `ItemsStolenToMiscStatHandler` | `__ItemsStolenToMiscStatHandler[0]` | 0x0 `BSTEventSink<ItemSteal::Event>` | 0x02566F70 | 0x00C521D0 |
| `ItemsPickpocketedToMiscStatHandler` | `__ItemsPickpocketedToMiscStatHandler[0]` | 0x0 `BSTEventSink<ItemPickpocketed::Event>` | 0x02566F10 | 0x00C520A0 |

Installed-code guards require the exact executable version and the original slot target before writing a slot; a
changed slot (another mod's hook included) leaves the handler untouched and the kind off. The crime slots are all
checked before any is written. No event payload layout is assumed: none of these event types is pinned in
CommonLibF4, so the hooks forward `self/event/source` unchanged and only set a flag.

- **downed**: the bleedout flag makes the pump look at the player and up to 64 high-process teammates for life state
  `bleedout` or `essential_down` (the same reader as `actor_states[].life_state`). Someone who went down and got up
  before the pump is missed.
- **crime_witnessed**: the flag names the crime kind only. The pump keeps it when an alive, non-teammate high-process
  actor within 2048 units detects the player with line of sight (`CalculateDetectionFormula`, as the enemy awareness
  capture does); up to four become `witnesses`. The victim is not known. Whether the game raises these events for
  unwitnessed crimes, and whether the witness test matches who reports the crime, is not checked in game. This is why
  the kind is off by default and its slots are written only after the INI turns it on.

## Comments on world events

With the flat-only `dialogue.event_comments` (init status `event_comments: true`), an acknowledged `downed`,
`container_exchange`, `item_picked_up`, `furniture_used` or `weather_radstorm_started` may get one companion remark. After the server acknowledges a
batch, the client keeps its most important commentable event for 45 seconds and, on a quiet pump, sends a
`world_reaction` trigger with that `world:<n>` ID and up to 8 idle NPCs nearby as `candidates` (the crosshair or nearest
one first, the others nearest first). The server picks who speaks, or no one, under its unprompted-line pacing; the
client plays the line only from an offered NPC. Player reactions offer candidates the same way. VR does not offer event comments.
Source: `src/client/plugin_session.hpp` (`maybe_trigger_world_reaction`), `src/client/activation_triggers.hpp`.

## Fast travel inference

CommonLibF4 pins no fast-travel event, and the executable has no event sink type for it (`FastTravelCommand` is a
Pip-Boy command object; `TravelMarkerStateChange` is the map marker selection). `poll()` therefore compares its own
samples of game hours (`Calendar::GetHoursPassed`, `timeScale`), cell, worldspace and position, read only through
calls the capture already uses. It reports `fast_travel` only when all of these hold:

- game time moved at least 0.1 hours further than the real time between the samples explains at the current time scale;
- the sleep/wait menu is not open, and no loading menu is open now;
- the player now stands in an exterior cell other than the last sample's, in another worldspace or at least 8192 units
  away.

`game_hours` is that extra time rounded to 0.1 hours; `destination` is the current location's name when it has one.
Sleeping and waiting move time but not the player; a load door moves the player but not time. A save load or new game
clears the sample (`reset()`), so no comparison crosses a load. A trip shorter than 0.1 game hours is not reported.

## Not sent

- **Package procedure**: every package record in `Fallout4.esm` (3,828) is type Package (18) or Package Template (19),
  so `PACKAGE_DATA::packType` never names a procedure; the running procedure lives in the template's procedure tree,
  whose runtime layout CommonLibF4 does not pin. `actor_states[].current_package` keeps its editor ID and name.

No gameplay evidence exists. The codec, schema, claim ring and queue are covered off game; the adapter compiles in the
flat lane only. In-game Fallout 4 verification of teammate `TESContainerChangedEvent` delivery (including whether the
engine populates a nonzero `referenceFormID` for autonomous or commanded follower world pickups) remains open.
