# NpcRegistration

Stores the actors a client names and handles the `actor_profile` game-data record. Design: [`docs/RUNTIME-ACTORS.md`](../../docs/RUNTIME-ACTORS.md)
(sections 2, 5 and 6).

## Classes

- `NpcRegistration`: placed and runtime (`0xFF`) actors over `NpcActorDao`, `NpcRuntimeActorDao` and `NpcDao`.
  - `registerPlaced()`: keyed by plugin and plugin-local id, never a load-order prefix. A form id with the `FF` prefix is refused
    (`invalid_identity`) even when a plugin is named. The character must exist already; a second registration of the same key
    updates the actor and keeps its character.
  - `registerRuntime()` / `registerRuntimeBatch()`: keyed by the client-minted `runtime_actor_id` in one playthrough. Idempotent;
    a second call renames the actor and updates the form-id hint, the character never changes. A new id whose fingerprint matches
    exactly one actor that left the save, with a claim hint equal to that actor's last form id, takes over its character
    (`re_adopted`) and marks the old row `replaced`. Caps: 32 per batch, 20000 per playthrough (`registry_full`).
  - `retireRuntime()` (`deleted`, `id_reused`) and `syncRuntime()` (post-load: refresh the re-bound ids, mark the rest `not_in_save`).
  - `registerObject()`: object NPCs (`npc.object.v1`). One exact placed item becomes a public or private NPC of its playthrough:
    an ordinary `core_npc` row bound to the item's actor identity, with the talking-object binding in `object_binding` (unique
    per playthrough, migration `Version20270102100000`), `metadata.private` (`true` or `false`, set on creation and owned by the
    server NPC editor's Item tab afterwards alongside `metadata.talk_while_carried`, where absent means `true`), a chosen Fallout 4
    vanilla voice or playable local voice sample (or one random game voice chosen once when omitted), the locked name and the
    player's bio. `core_npc_actor` links its plugin and local id while no other character holds that link. Refused: runtime (`0xFF`)
    items, an identity that does not match the binding, an item that is a talking object of the playthrough or already an NPC,
    and a 33rd object NPC. Nothing is stored on a refusal. The game sends the same `register` from `/npc make` and from the
    flat launcher's Item NPC panel (the aimed or held item, then up to 24 named single items within 1024 units).
- `ObjectNpcWire`: the `npc_add` ingress contract and handler (route `npc_add`): `register` (with optional `bio`, `private`,
  and `voice_id`) and `list` (emitting `private: true` on private object NPCs and `talk_while_carried: false` only when disabled,
  omitting it when `true`, matching `NpcDao::objectSettingsOf()`), checked against the session like the runtime actor messages,
  no request claim. When the NPC editor saves a change to an object NPC's `private` or `talk_while_carried` metadata through
  `EntityEditor::update()`, the server publishes the content-free `object_npc.settings_changed` wake hint (`NotifyHint`) so the
  running game re-lists stored object NPC settings at once; missed wakes catch up on the next load. An object NPC is never offered
  actions (`ActionsManager/TurnActionScope`), its prompt says it is an object that cannot move (`PromptManager/TurnPromptBuilder`),
  and `bind_object` refuses it (`Narrator/PrivateNarratorManager`). When `metadata.private` is `true`, turns targeting it strip
  bystander witness visibility from player and reply history, force Rechat admission private (`budget = 0`), and prevent shared
  conversation-group attachment while keeping nearby actors visible in the object NPC's own prompt.
- `ActorProfileRegistration`: the `actor_profile` record, moved out of `gamedata.php` with unchanged behaviour. `gamedata.php`
  and `api/v1/npc/add.php` are thin adapters over it.
- `NpcProfileRuleLadder`: the Profiles page's rules ladder (`/api/v1/edit/npc-profile-rule/preview`, `order`, `apply-preview`,
  `apply`). It tests every stored NPC (at most 5000) with `NpcProfileRuleDao::matching()`, the query registration uses, on the
  stored name, race, gender, base and the factions the last `actor_profile` left in metadata; mods are not stored, so a rule
  that needs mods catches none. Reorder writes priorities 10 apart in one transaction and refuses when the rules changed.
  Apply sets at most 500 reviewed NPCs through `NpcMaster::assignProfileIfUnchanged()`: locked NPCs and rows whose profile
  changed since the review are skipped. Undo posts the changed rows back the same way. Nothing runs on its own.
- `ProfileStarters`: the Profiles page's Starter profiles (`/api/v1/edit/profile-starters/preview`, `create`, `remove`). One
  starter ships, Followers v1: history 80, companion-combat and quest comment chances 40, private thoughts on, and Auto
  Diary on (sleep and party-wait diaries, one extra model call each, still gated by each NPC's diary approval). Create
  copies the default NPC profile (connectors, voice, prompt, settings), writes those keys over it through
  `EntityEditor`, marks `metadata.starter = {key, version}` and sets `FOLLOWER_PROFILE_ID` when it is 0, in one
  management transaction against the preview's revision. A user's own "Followers" makes it "Followers (starter)". An edited
  starter is never overwritten; an unedited older version upgrades. Remove deletes it when no NPC, rule, Narrator or default
  role uses it and clears `FOLLOWER_PROFILE_ID` when it pointed there. Nothing is created until the user presses Create.
- `RegistrationResult`: `registered`, `existing`, `re_adopted` or `rejected` with a reason.

Every input is untrusted: UUID format, `FF` prefix, plugin names, name length and control characters, the `spawn.kind`
allowlist and the fingerprint format are checked here; the playthrough comes from the caller (the session), never the body.

## Wiring

`RuntimeActorWire` is the ingress contract of `runtime_actor_register`, `_retire` and `_sync` (capability
`identity.runtime_actors`), and `RuntimeActorService` answers them (`api/v2/dispatch.php`, route `runtime_actor`): it checks the
session is active in the event's playthrough at its generation with the capability, runs each write in its own database
transaction and resolves the pending references that waited for the actor. `actor_profile` still does not register placed
actors; placed identity stays on the legacy path.

## Known limits

- Runtime characters are `core_npc` rows with `scope_playthrough_id` set. The legacy unique index on `npc_name` where
  `actor_identity_id` is null allows one such row per name, so a second same-name actor gets its form id appended to the
  character name; the real display name lives on `core_npc_runtime_actor`. The identity redesign should replace that index.
- A rename keeps no name history yet (the design keeps the old name).
- The per-session cap (512) belongs to the endpoint that knows the session; it is not enforced here.
- Creating the character and the actor row are two statements without a transaction: the shared-session DAO adapter refuses
  transactions. A failure between them leaves an unused scoped character, nothing inconsistent.
