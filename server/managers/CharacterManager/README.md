# CharacterManager

`Synth\Managers\CharacterManager\CharacterManager::resolve(TurnRequest)` resolves the addressed target to a
registered placed NPC (`PlacedCharacter`): the stable placed key, the current runtime binding, the profile that owns
its model, backup models and voice, and the save-visible dynamic profile.

- Reads go through `CharacterDao`; the manager holds no SQL.
- A target without a placed reference, an unregistered NPC or an ambiguous load order throws `TurnRejected` with a
  fixed code (`target_missing`, `target_not_placed_reference`, `npc_not_registered`,
  `load_order_identity_ambiguous`); it never guesses by name.
- The admitted save's latest revision replaces only the five dynamic profile fields of this turn's copy.
- Backup dialogue connectors: when the profile's metadata sets `LLM_FALLBACK_ENABLED`, `llm_fallback_id`, then
  `LLM_FALLBACK_2_ID` and `LLM_FALLBACK_3_ID` (`Profile::dialogueFallbackConnectorIds()`) ride on `PlacedCharacter`.
  `DialogueManager` tries them in order, each once, only while no line of the turn has been sent: after a provider
  failure or an empty reply. Over-limit output and any failure after the first line stand.

## BiographyGenerator

`BiographyGenerator::generate($npcId, $publish)` writes a first biography (core, background, personality, occupation,
speech style) for an NPC that has none, from its name, race and gender, with one call to the Dynamic Profile connector
(`CORE_CONNECTOR_PROFILES`). It returns a reason instead of calling the model when the NPC is locked, has no Fallout 4
actor, already has biography text, or a biography template carries its name. The answer is stored only while the NPC
is still unlocked and every one of those fields is still empty, so authored text is never replaced. The
`biography-autofill` worker calls it while `BIOGRAPHY_AUTOFILL_ENABLED` is on (see [workers/README.md](../../workers/README.md)).

See the CharacterManager row in
[docs/CHEVO-PARITY.md](../../docs/CHEVO-PARITY.md).

## CharacterCreator

Create Character in the in-game menu (CHIM 4's character creator, for Fallout 4), behind the native panel route
`POST /api/v1/character/creator` (`{type: "character.creator", playthrough_id, session_id, request_id, operation, payload}`).
Operations: `list`, `state`, `catalog`, `generate`, `generate_status`, `create`, `save` and `spawn`, each for the loaded
game only.

- A created character is an ordinary `core_npc` profile of the playthrough (name, occupation, backstory, personality,
  speech style, goal, voice, race, gender) plus its recipe in `core_character_creation`: face, disposition, protection,
  outfit and up to 64 distinct items whose worn pieces share no slot.
- The catalog is `resources/creator.json`, built from Fallout4.esm by `client/plugin/build_creator_catalog.py`: the
  character-creation face presets (Human, both sexes), the five adult ghoul faces (male; Fallout 4 has no female one),
  vanilla outfits whose pieces are playable named apparel, and playable named items. Voices are the generic vanilla voice
  types plus any generic adult voice type Initialize SYNTH recorded.
- `generate` queues a draft in `core_character_generate_job` and answers its job id at once; the `character-generate`
  worker (first in the general lane, woken by WorkerWake) asks the profile connector (`CORE_CONNECTOR_PROFILES`) once, and
  `generate_status` answers the draft. Locked fields and sections not asked for keep the player's values; no character is
  stored.
- `spawn` reserves one `creation_key` per character before the game is asked, so an uncertain answer is retried as the
  same actor, and calls game RPC `character.spawn` (flat only). The flat client places a SYNTH.esp Create Character base
  (Traits only from the Fallout4.esm face donor) with Papyrus PlaceAtMe, names it, gives its items and registers it as a
  runtime actor; `NpcRegistration::registerRuntime` then links that actor to the created profile by its reference
  (`NpcDao::placedCreatedCharacter`) instead of creating a new one. The menu shows the tile only while the client offers
  the method.

## DrunkState

`DrunkState::forCurrentRequest()` adds a short `<drunk>` section to the answering NPC's prompt while it is drunk. An
NPC gets drunk when `NPC_DRUNK_DRINKS` (3) alcoholic drinks fall within `NPC_DRUNK_WINDOW_HOURS` (2) game hours and stays
drunk `NPC_DRUNK_DURATION_HOURS` (4) game hours after its last drink; each drink while drunk extends it. On by default
(`NPC_DRUNK_ENABLED`, as in CHIM 4); no model call, nothing stored.

- A drink is one succeeded `Consume` action of that NPC, read through its `funccall` history row over the loaded save's
  history scopes (`ActionIntentDao::succeededConsumes`), so a rollback undoes it. Drinks taken any other way do not count.
- Alcohol is matched by whole English words in the item name (beer, whiskey, vodka, wine, bourbon, scotch, rum,
  moonshine, brandy, gin, ale, lager, Nukashine, Gwinnett, Ballistic Bock); SYNTH item descriptions carry no tags.
- A death or a return from the dead of that NPC (`context.actor_events`) after the last drink sobers it
  (`ActorEventBatchDao::lifeChangedBetween`).
- While drunk, `SpeechManager/NpcDelivery` puts CHIM 4's drunk voice graph (`TTS_FFMPEG_FILTERS['npc_drunk']`) in front of
  the reply's other audio filters (`NPC_DRUNK_VOICE`, on). The narrator and other speakers never get it.
- Failed reads count as sober. With global `NPC_DRUNK_STUMBLE` and flat `[Speech] Stumbles` enabled (both off
  by default), NPC dialogue carries the same absolute game-time expiry. An absent expiry on the next presented
  NPC reply clears the client's timer. Voice and prompt settings are independent of the idle.

## TurnProfileBinding

`TurnProfileBinding::bind()` picks the active runtime profile for a legacy dialogue turn before the profile loads: a
game event (bored, auto_greeting, level-up, combat, ...) binds to its named NPC, player input and external speech bind
to the addressed NPC (created or updated from the turn's actor state), and a bored event can route to The Narrator by
the narrator's `bored_chance` roll. It takes the turn's `DialogueManager\TurnContext` and was moved unchanged from
`main_synth_pipeline.php` (R07a).

## TurnProfileLoader

`TurnProfileLoader::load()` then loads the profile the turn speaks with: the captured ambient or rechat speaker, the
active NPC or The Narrator (with the unknown-hash recovery to a default profile), the connector slot and the legacy
settings globals each row installs. It also refuses a request model slot the profile leaves empty, checks the voice
refresh, stops an empty player line and sets the final active profile. It returns a `TurnProfile` with the NPC,
profile and connector rows and the legacy objects the rest of the pipeline still reads; the pipeline copies them back
into its globals. Moved unchanged from `main_synth_pipeline.php` (R07a).

## Named chat modes

Open **Settings → Models → Chat**
(`/ui/configuration?tab=settings&settings_tab=global-connectors`) to manage up to eight
global modes including Standard. The editor edits `/api/v1/edit/chat-mode`. Its
**Chat Mode** row reads and updates `/api/v1/edit/chat-mode/selection` with GET and PATCH. SYNTH Control reads the selection when it next opens.

- **Model slots** (empty key) keeps each profile's existing connector slots.
- Named modes use the speaker profile's choice, then the mode's shared connector.
  Missing or unassigned modes repeat that lookup for Standard, then use the profile primary.
  Profiles stores each choice under `CHAT_MODE_CONNECTOR_<mode_key>`. Clearing removes it.
  Rechat keeps the mode key and resolves the new speaker's own choice.
- **Rotate** picks once per exchange from distinct connectors marked for rotation
  with a valid endpoint, a nonempty model and driver support on the active route.
  Decision models are excluded. An empty pool or a speaker without
  `LLM_RANDOMIZER_ENABLED` uses Standard.

`ChatModes::exchange()` reads `control.model_mode` on non-narrator text or audio
input with protocol v2 and both `control.menu` and `control.chat_modes`.

## TurnRuntimePreparation

`TurnRuntimePreparation::prepare()` settles the profile after `ListenerManager\TurnEvents` and rechat pre-management: the default NPC
profile when input arrived without a connector, the funcret follow-up's actor, and the Narrator's profile, connector
and welcome prompt for a welcome or quest comment. It then ends a turn that needs no model (`MUST_END`,
`INJECTION_LOG`) and records the previous speaker of a `continue`. Moved unchanged from `main_synth_pipeline.php`
(R07b); the welcome and quest comment loaders, which differed only in their log tag, are one method.

## TurnNarratorScope

`TurnNarratorScope::resync()` runs before the prompt is built. It marks direct Narrator dialogue
(`DIRECT_NARRATOR_DIALOGUE`) and re-loads the Narrator's profile, connector and character for a Narrator-scoped turn that
loaded an NPC profile. Moved unchanged from `main_synth_pipeline.php` (R07b).

## NpcAdmin

`NpcAdmin` (R13c) serves the SYNTH NPCs page's actions the edit API does not cover: the bulk actions (unlock all, delete
every unlocked NPC, move the NPCs on one profile to another; each needs its typed word) and the portrait chosen from the
image gallery (copied to `data/pictures/profile`, stored as `metadata.portrait`). Routes: `GET /api/v1/npcs/pictures`,
`POST /api/v1/npcs/bulk/{unlock|delete|switch-profile}` and `POST /api/v1/npcs/{id}/picture` (`api/v1/npc/admin.php`; the
edit API write gate and the session token). Export, import and history restore run on the page through the edit API.
Before a bulk write, POST the same options and session token to the action URL with `/preview` appended.
Review every matched NPC across saves, including skipped locks and blocked deletions. The review is
limited to 2,000 matches and 1 MiB of encoded response data. Empty or blocked operations have no digest.
Apply requires the same session and options, the typed word and the returned `preview_digest` within
five minutes. The database transaction rechecks membership, row versions and profiles before writing.
A conflict requires a fresh preview. Never automatically repeat a write after a lost response.

R13d moved the classic page's last tools here and deleted `ui/core/npc_master.php` and `npc_report.php`:
`GET /api/v1/npcs/{id}/template` (`NpcAdmin::template`, Reset from template: the biography template with the NPC's
saved name; the page fills the form and Save keeps it), `POST /api/v1/npcs/{id}/evolution-report`
(`NpcAdmin::evolutionReport`, one call to the Memory summary connector) and AI Generate Profile,
`POST /api/v1/npcs/{id}/ai-profile/preview` and `POST /api/v1/npcs/{id}/ai-profile` (`api/v1/npc/ai.php`, a call-through to
the legacy generator in `ui/cmd/ai_profile_generation_service.php`, which writes the profile). Model calls run only when
pressed, behind the same gate and token.

## NpcMood

`NpcMood::record()` keeps each NPC's latest emitted mood (a one-line hook in `MemoryManager/Native/chat_memory.php`) in
`core_config_setting` scope `npc_mood`, one row per NPC name, bound to the session and generation it was spoken in. The
history read (`SaveState\HistoryRead`) shows the addressed NPC's mood in the in-game chat panel (P48); a mood from another
load is never shown. Recording never throws.

## ProfileRefresh and profile history (P13b)

**Update now.** `ProfileRefresh::request($npcId)` stores one request per NPC (`core_npc_profile_refresh_request`) for an
NPC the game has registered (`no_actor` otherwise) and publishes the wake topic `profile.refresh_requested`. The game
answers on its next frame with a `profile_refresh` whose payload carries `"requested": true` and the audible nearby
actors. `ProfileRefresh::admit()` runs in that refresh's admission (`synth_protocol_bind_profile_refresh`): it marks the
waiting requests of the bound NPCs as sent and, for a requested refresh, keeps only those NPCs. Requests expire after
ten minutes; any ordinary refresh that includes a waiting NPC answers it too. The profile is generated by the usual
dynamic profile worker, so an NPC whose dynamic profile is off is skipped as always.

**Revert.** `core_npc_profile_revision` records each change of an NPC's authored profile text
(`NpcProfileRevision::FIELDS`: prompt head, core, base, backstory, personality, occupation, appearance, skills, speech
style, goals, moods and tags) with its source (`web` for the NPC editor, `revert`, `game` for a native request,
`server` for other server work such as AI Generate), time, changed fields and the whole profile before and after. The
edit API's NPC PATCH (`NpcProfileRevision::recordedEdit`) and `NpcMaster`'s ID-based writes record in the same
transaction as the change; at most 30 changes are kept per NPC. `NpcProfileRevision::revert()` puts back the profile
from before one change while the list's witness (`revision`) is still current and the NPC is unlocked, and records the
revert. The save-bound dynamic profile revisions (`core_character_generation_revision`) are not touched.

## NpcHypnosis

**Hypnosis** (NPC editor, More > Hypnosis; chevo's `NpcHypnosis`) rewrites one NPC's Core (`short_description` to
`core`, max 400 characters), Backstory (`background` to `npc_static_bio`, max 2500), Occupation (`occupation`, max 300),
Personality (`personality`, max 1500), Speech Style (`speech_style` to `speechstyle`, max 1200) and 1 to 5 active
`goals` (stored as one `- goal` line each) from one instruction of 1 to 500 characters. All six fields are required even
when initially blank. It is off unless `NPC_HYPNOSIS_ENABLED` is on, because it costs one model call on the Dynamic
Profile connector (`CORE_CONNECTOR_PROFILES`, through `BiographyGenerator::connectorCompletion`) and changes the NPC for
good. While it is off, `POST /api/v1/npcs/{id}/hypnosis` (in `api/v1/npc/ai.php`, behind the same write gate and session
token as AI Generate) answers `409 disabled` before any model call. A locked profile is refused (`profile_locked`), as
is a missing connector (`no_connector`). Name, voice, actor links, appearance and the rest are untouched. The model
answers one JSON object with all six fields; any missing or unusable field or unusable goal entry rejects the whole
answer (`502`) and nothing is stored.

The save (`NpcProfileRevision::hypnotize`) locks the NPC row and writes only while the NPC is unlocked and its whole
profile and history witness are still the ones read before the model call; otherwise it answers `changed_meanwhile`. It
records one `server` change in `core_npc_profile_revision` in the same transaction. The answer's `undo`
(`revision_id` and `expected_revision`, both that change) is the body of the ordinary Revert,
`POST /edit/npc/{id}/profile-revisions`: it puts back the exact profile from before while that change is still the newest,
and a second Undo is refused as `stale_revision`. The answer's `shadowed` lists the rewritten fields not visible in game: a
save's dynamic profile revision (`core_character_generation_revision`, role `npc`, for the NPC's actor identity) replaces
all five dynamic fields on every turn, whatever `dynamic_profile` says now. Core and Backstory (`core` and
`npc_static_bio`) stay outside automatic dynamic updates, so when any save holds a revision, `occupation`, `personality`,
`speechstyle` and `goals` are listed and the dialog says so.

**In game** (`NpcHypnosisWire`, capability `npc.hypnosis.v1`, flat only): the chat's `/hypnosis <instruction>` and
`/hypnosis undo` send one v2 `npc_hypnosis` event for the NPC an ordinary typed turn would address, after the player's
Yes in the confirmation box. The init grants the capability only while `NPC_HYPNOSIS_ENABLED` is on; an event while it
is off is refused `disabled` before any lookup or model call. The actor is resolved to the NPC the game registered for
the session's playthrough (`not_found` otherwise, and for runtime `0xFF` actors). Apply is `NpcHypnosis::apply`; undo is
the same `NpcProfileRevision::revert` as the editor's Revert with the apply's token, refused `stale_revision` once
anything changed. The api/v2 Dispatcher runs it after the committed request claim with no transaction open, so a retry
of the same request is answered `request_pending` or replayed, never a second model call. The game keeps the last undo
token in memory for the session only; after a load the editor's profile history still reverts the change.

## NPC editor observations

GET /edit/npc/{id}/observations reads up to eight addressed snapshots from the latest initialized load.
Only completed, owned player speech with an explicit dialogue mode qualifies. Each fact keeps its source time.
A partial inventory replaces the older inventory as a unit. An unavailable one leaves an earlier reading visible.
This view writes nothing and grants no item or dialogue permissions.
