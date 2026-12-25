# ContextManager

`Synth\Managers\ContextManager\ContextManager` builds the bounded turn context: situation, heard history,
latest diary and quest knowledge.

## Player mood

With v2 control.menu and control.player_mood, wait for player_mood true on an accepted init response.
This includes init_accepted and the specialized inventory, actor, player and quest acknowledgements.
On direct typed or spoken input, payload.control may carry either player_mood (see PlayerMood::MOODS)
or player_mood_custom (one UTF-8 line of 1 to 80 characters after trimming spaces, 320 before).
Neutral and omission leave the prompt unchanged. Only STANDARD, WHISPER, CLOSE and SHOUT accept mood.
The selected description stays in the canonical request for retries. Only the current user prompt
receives the tone cue. Speech, dialogue history and quest evidence use the original words.

## History sources

`EVENT_TYPE_FILTER` lists event types and history sources left out of prompts. `HistorySources` names the sources a type
alone does not tell: `npc_action`, `player_action`, `travel`, `waiting`, `bgl_thought`, `bgl_talk` and `editor_note`.
A hidden source only leaves the prompt; its rows stay stored and return when it is switched back on. The older value
`infoaction` still hides every action and wait row; the settings page opens it into the three tiles that replaced it.

## Actor condition

Turn context helpers beside it.

- `ActorConditionValidator` validates the optional v2 `actor_states[].actor_condition` object
  (capability `context.actor_condition`, acknowledged by init status `actor_condition: true`). It is called
  from the protocol ingress hook in `managers/ListenerManager/Native/synth_ingress.php`.
- `ConditionProjector` turns the player's and the exact responder's snapshot rows into one bounded condition
  line: radiation tier, addictions, active chems and effects, crippled limbs, low health and power armor, and the
  player's Survival needs (hunger, thirst and sleep tiers, capability `context.actor_condition.survival.v1`, only
  while the snapshot says Survival mode is on).
  Low health and power armor come from the existing `health_percent` and `in_power_armor` fields, so a client
  without the capability still gets them.

Rules: rows match by exact form, origin plugin and playthrough, never a name; names are untrusted, normalised to
64 characters, deduplicated case-insensitively and capped; the line is at most 700 characters. Nothing is stored
and there are no tables. The general setting `CONDITION_CONTEXT_ENABLED` (default on) removes the line.
See `protocol/v2/README.md` for the wire shape.

## Player faction standing

`PlayerStanding` validates the optional v2 `player_standing` context object (capability `context.player_standing.v1`,
acknowledged by init status `player_standing: true`; VR never reports membership) and renders it as the
`<player_faction_standing>` block for NPC answers and the narrator (`TurnPromptBuilder`) and as the native turn's
`faction_standing` line. It reads only the turn's own context snapshot. Without a live reading there is no block and
the quest-milestone knowledge works as before. Nothing is stored. See `protocol/v2/README.md` for the wire shape.

## Merchant stock

`MerchantStock` validates the optional v2 `merchant_stock` context object (capability `context.merchant_stock.v1`,
acknowledged by init status `merchant_stock: true` on flat and VR) and renders it as `<merchant_stock>` for the
matching merchant NPC (canonical `form_id`, `origin_plugin`, `playthrough_id`) or attributed by merchant name for the
narrator (`TurnPromptBuilder`), and as `$situation['merchant_stock']` in `ContextManager`. Companions and bystanders
never receive another NPC's stock as their own. Nothing is stored in the database. See `protocol/v2/README.md`.

## Power Armor detail & career stats

- `PowerArmorDetail` validates the optional v2 `power_armor_detail` context object (capability
  `context.power_armor_detail.v1`, acknowledged by init status `power_armor_detail: true` on flat and VR) and renders
  `<power_armor_status>` ONLY while the player is wearing Power Armor (`TurnPromptBuilder` and `$situation['power_armor_status']`).
  Nothing is stored in the database.
- `PlayerCareerStats` validates the optional v2 `player_stats` context object (capability `context.player_stats.v1`,
  acknowledged by init status `player_stats: true`; flat client live reader, VR gated off) and renders a concise
  `<player_career_stats>` milestone summary (at most 8 salient non-zero cues) in `TurnPromptBuilder` and
  `$situation['player_career_stats']`. Nothing is stored in the database.

## WorldEvent and WorldEventHistory

`WorldEvent` validates the optional v2 `context.world_events` list (capability `context.world_events`, acknowledged by
init status `world_events: true`) and writes each event's prompt sentence. `WorldEventHistory` stores one history row
per event inside context admission. See `docs/WORLD-EVENTS.md`.

## NativeHistoryFold

`NativeHistoryFold::fold()` keeps spam out of a v2 NPC prompt history (`buildHistoricContext`, after CHIM 4's
`HistoryFold`). It runs on the fetched rows before the history window is cut, so a folded run frees slots: furniture use
and equipment swaps leave after 1 game hour, item pickups and ambient barks after 6; back-to-back pickups (or crafts at
one station) become one list of at most 8 stacks; back-to-back identical observations within 30 game minutes get
"(N times)"; back-to-back lines of one speaker identity to the same listener within 10 game minutes are joined; and a
bark repeated word for word keeps its newest copy. World event keys come from the stored `input_event`, never prose.
Heard NPC replies (`utterance_id` set) join like other speech unless a delivery receipt or rechat route decides their
speaker; they are never counted or listed. Stored rows are never changed, and diary requests read the history verbatim.
Always on for v2; no setting, model call or schema change.

After the fold, `buildHistoricContext` caps the v2 history by tokens (after CHIM 4 #627): walking from the newest row,
each row costs `ceil(strlen(data)/4) + 8` (only the text the prompt shows; a folded line counts once), and rows stop
before the one that would pass `CONTEXT_HISTORY_MAX_TOKENS` (default 10,000; 0 = no cap). The newest 2 rows always stay,
order is kept, and private thoughts are noted only on the kept rows. Diary requests and the legacy (v1) path are not
capped. It only drops the oldest rows; no model call or schema change.

## NpcPerception

What the responding NPC can see from where it stands, as `<in_sight>` in its prompt (chevo's `VisionManager/NpcPerception`,
text scan only). When a v2 reply is built for a placed NPC (never the player or the narrator), it asks the game's
`actor.perception` read over the game RPC channel (`managers/GameRpc`; flat clients only) with the request's game-read
budget and at most 600 ms. The answer must name exactly that NPC and playthrough; each tag is checked against the closed
shape (kind, bearing, height, distance, flags) and a broken one is dropped, which marks the scan partial. Names lose control
and markup characters and are cut to 80 characters; they are shown as labels, never instructions.

A live scan is stored as the NPC's newest (`core_npc_perception`, one row per playthrough, form ID and lower-case plugin,
migration `Version20261209210000`). When the live read fails, the stored scan is shown while it is from the same session and
at most 60 seconds old, and is checked again first. Any failure shows nothing. The section lists at most 24 tags, nearest
first, with Fallout 4 distances in metres (70 units per metre). The general setting `NPC_PERCEPTION_ENABLED`
(Context group, default on) skips the game read and the section.
With `NPC_PERCEPTION_REMEMBER` on (default off), `NotableSights` keeps up to 5 bodies or enemies of a live scan as private
notes of that NPC, each at most once per game day. They are `npc_editor` history rows marked `Private sighting`, so they follow
the save, show on the NPC's History and can be deleted there. `EditorNotes` shows the newest 5 as `<things_you_noticed>`.
`stored()` lists the newest scan of each NPC for "What NPCs See" on the PipVision page (`GET /api/v1/roleplay/perception`):
the save being played, or the last scanned one, at most 100 NPCs. It reads the table only and never asks the game.

`ObjectNotes` adds a short note after a seen object's line saying what it is for (chevo's `VisionManager/ObjectNotes`),
for at most 8 tags per section. Furniture, terminals, activators and containers are matched on whole words of their game
name against built-in Fallout 4 fixtures (workbenches and stations, the settlement workshop, beds and seats, terminals,
settlement machines, vending machines, storage, mannequins and weapon racks), longest fragment first; a terminal without a
match gets the terminal note. A loose item takes its stored description (`ItemDescriptionDao::combinedDescriptionByName`),
cut to 100 characters. People, creatures and doors get no note, and any failure leaves the line as it was. Notes ride
`NPC_PERCEPTION_ENABLED`; there is no separate setting and no model call.

A view picture (`VisualContext/NpcView`, `NPC_VIEW_PICTURE_MODE`, off by default, flat only) adds one line to the section:
what a picture of the NPC's own view showed. It is used while it is from the same session and generation and at most
`NPC_PERCEPTION_MAX_AGE_SECONDS` old, never in a Spectator turn. The picture is taken after a scan, so it helps the NPC's
next reply; no reply waits for it.

## NearbyPublicProfiles

What everyone knows about the saved NPCs standing near the answering NPC, as `<nearby_public_profiles>` in its prompt
(chevo's `ContextManager/NearbyPublicProfiles`). An author opts an NPC in by filling **Public summary** (at most 240
characters) or **Public appearance** (at most 480) on the NPC editor's Roleplay tab (`core_npc.public_summary`,
`public_appearance`, migration `Version20270104100000`). Empty fields mean no section, so nothing changes until an author
writes text. No private field is read.

Only the answering NPC's ordinary answer to the player (`inputtext`, `inputtext_s`, `input_audio`) gets it: never the
narrator, a spectated NPC turn or a Background Life run. The first 16 rows of the turn's actor states are read and at most
8 actors are resolved. A row is skipped when it is the player, the answering NPC, a disabled or runtime (`0xFF`) actor, or
not of the answering NPC's playthrough. Each actor resolves by its exact form ID, plugin and playthrough
(`NpcDao::publicProfilesByActor`), never by name; zero or several saved NPCs, or one NPC reached by two rows, leaves it out.
Each row is `{name, summary?, appearance?}`, encoded with `json_encode`; a text longer than its column is left out, never
cut, and the rows keep to 2400 characters in total. No setting, no model call, nothing stored.

## NpcActionOutcomes

Reads the responding NPC's recent action receipts (`core_action_receipt`, see `managers/ActionsManager/README.md`) for
the request's own session and writes them as `<action_outcomes>` in its next prompt: the last 10 minutes, at most 4,
oldest first, closed codes only, never the game's detail text. Nothing is written to history or memory.

## Event comments

`EventCommentCatalog` is the one table of game events a nearby NPC may comment on: label, rank, audience (`party` =
followers only, `nearby` = any registered NPC), cooldown and the Fallout 4 fact the line is about. The `RPG_COMMENTS`
keys `levelup`, `sleep` and `location_changed` are aliases of `level_up`, `woke_up` and `location_entered`. The v2
player-reaction facts (`managers/ContextManager/Native/player_reaction.php`) are filled from it.

`EventCommentSpeaker` admits a v2 `player_reaction` or `companion_combat_comment` in place of the old shared RPG
window (`managers/ActionsManager/TurnRpgCommentWindow.php`). Checks, in order: a 30-second gap after any unprompted line
(player reaction, post-combat remark, bored line), at most 3 such lines per 10 minutes by default, the event's catalog cooldown,
the NPC's `RPG_COMMENTS` list (and a follower for a party event), and a 90-second per-NPC cooldown. The candidates are
scored (follower +3, last unprompted speaker -2, up to -2 for distance, +0.5 for line of sight). History is the
session's triggers that produced a dialogue line (`ProtocolEventDao::unpromptedLinesSince`), so a declined or failed
request never counts; a `core_config_setting` gap claim stops two concurrent requests both speaking.
`EventCommentTuning` lets the Conversations settings change the gap, the limit per 10 minutes, the per-NPC wait and each
event's wait and chance (`RPG_COMMENTS_MIN_GAP_SECONDS`, `RPG_COMMENTS_MAX_PER_10_MINUTES`, `RPG_COMMENTS_NPC_WAIT_SECONDS`, `RPG_COMMENTS_QUEST_WAIT_SECONDS`, `RPG_COMMENTS_RULES`).

EventCommentChance checks the active prompt once before the gap claim. RPG_COMMENTS_COMPANION_CHANCE
applies to bound companion combat, RPG_COMMENTS_QUEST_CHANCE to bound quest updates. Both inherit RPG_COMMENTS_CHANCE
(default 20) when absent. A nearer shared zero blocks a wider family value. A zero quest chance removes that
NPC before scoring. A missed roll ends the turn without another pick.

A `party_changed` player reaction (someone joined or left the party) is off by default: RPG_COMMENTS_PARTY_CHANCE
(conf schema, default 0) never inherits the shared chance, and init status grants `party_reactions: true` only to a
client listing `dialogue.party_reactions`, only while it is above 0 and `party_changed` is in the server's `RPG_COMMENTS`. Only a granted flat client keeps the transition for a
remark, offering joined members first, then idle teammates. The bound fact names only the stored transition's members
("<names> just joined <player>'s party." and/or "<names> just left <player>'s party."). `EventCommentSpeaker::pickParty()`
picks a joined member when one passes, else a remaining teammate, and never a member who left.

A client with `dialogue.event_comments` (flat, granted by init status `event_comments: true`) offers up to 8 idle NPCs
as `candidates` on a `player_reaction` or `world_reaction`. `EventCommentSpeaker::pick()` keeps the offered NPCs the
captured context heard and holds as alive, calm, free and registered, reads each one's own `RPG_COMMENTS` and runs the
same checks and scoring; nothing is claimed yet. The picked NPC becomes the request's target
(`synth_protocol_current_context()`), so its profile, prompt and dialogue `speaker` follow, and `admit()` checks it
again and claims the gap. The history takes the speaker from the recorded dialogue route, not the asked actor.

`WorldEventComment` binds a `world_reaction` to a world event this session stored (`WorldEventHistory`): `downed`,
`fast_travel`, `container_exchange`, `item_picked_up` or `furniture_used`, at most 60 seconds old, first claim only,
with the Sole Survivor alive and out of combat. Its catalog fact is built from the stored event, never from client text;
a fast-travel arrival reads "You and <player> have just arrived at <destination> after travelling about <n> hours", with
"their destination" when the trip named none. These five events are listed in the profile `RPG_COMMENTS` choices; a
saved list does not contain them until it is edited.

`OverheardComment` binds an `overheard_reaction` (event `dialogue:<n>`) to a first-observed NPC line this session stored
(`Native/observed_dialogue.php`) and its partner: the newest earlier stored line within 20 seconds by another speaker,
both `scene` lines of the same witness cell or both `misc` lines, each at most 45 seconds old, first claim only. Only
followers who witnessed both lines and spoke neither may be picked. The fact is built from the two stored rows: "You
have just overheard <A> and <B> talking nearby: "<line A>" / "<line B>"", each line cut to 160 characters. The catalog
row `overheard_conversation` is party only, ranked last, with a 300-second cooldown. Its chance is the server-wide
`RPG_COMMENTS_OVERHEARD_CHANCE` (default 0, never inherited from `RPG_COMMENTS_CHANCE`); the init grants
`overheard_reactions` only while it is above 0, so by default the client never asks and no model call is made.

A bound `combat_end` (the generic `player_reaction` and the `companion_combat_comment`) names one hard kill when the
stored death evidence allows it (`synthCombatHardKill()` in `Native/player_reaction.php`): a `death` actor event whose
batch was recorded in the last 15 real minutes, captured in the two game hours before the combat ended and after the
previous stored `combat_end` of that playthrough (so an earlier fight's kill is not named again), with the Sole
Survivor or a teammate as killer and a victim at least 10 levels above the player's level after the fight. Names and
levels come from that batch's own capture context. The fact then reads "<killer> just brought down <victim>." in
place of "The cause and outcome are unknown."; with no such death it stays neutral. No new comment, model call or
setting is added: the line is the combat comment the player already gets.

The leading instruction of each player-reaction cue is editable in the Prompts Manager (`PromptDefaults`):
`npc_party_change_comment`, `npc_combat_over_comment` (companion) and `npc_observation_comment` (level-up and other
combat ends). The bound fact goes in at `{comment}`; the grounding, no-follow-up and format sentences and the
template stay in code. Defaults are the previous wording.

## Control event

`ControlEvent::acknowledge()` answers the v2 `control` event (`control_state` with the mode and, for an Everyone
session, the audience). The change itself commits inside the request claim (`synth_control_apply`). api/v2
`PipelineRouter` calls it.

## TurnHistoryLoader

`TurnHistoryLoader::load()` loads the context of a legacy dialogue turn: the narrator stop, the speaker's history
window (`CONTEXT_HISTORY`, the diary and focus-chat windows), the world context, the current task, the offered memory,
the Whisper, Close, Shout and Everyone notes on the command prompt, and the disabled action enforcement. It takes the
turn's `DialogueManager\TurnContext`, the history type filter and the pipeline's model request (from which an unused
memory statement is removed) and returns a `TurnHistory`. Moved unchanged from `main_synth_pipeline.php` (R07a).

## TurnPartyContext

`TurnPartyContext::prepare()` caches the current party (`CACHE_PARTY`) for a legacy dialogue turn and sets `IS_NPC` when
the speaker is outside it. Moved unchanged from `main_synth_pipeline.php` (R07b).

## TurnPeopleScope

`TurnPeopleScope::apply()` caches a legacy turn's nearby people, location and party, then scopes the people to the
request's audience: the authoritative snapshot, the rechat chain, the Whisper listener or the event's spatial scope.
It then writes the request's `core_context_event` row; combat grunts are skipped, and Auto Chat's player row goes
through its own owner. Moved unchanged from `main_synth_pipeline.php` (R07b).

## TurnHistoryCompaction

`TurnHistoryCompaction::apply()` prepares a legacy turn's history for the prompt, in this order:
- logs the offered memory for the speaker
- hides Narrator-only lines from NPCs (legacy protocol)
- adds short-term memory
- compacts the history when the profile asks for it (`SYNTH_CONTEXT`)
- joins the world context
- appends the protocol-owned rechat chain

It returns a `TurnCompactHistory`. Moved unchanged from `main_synth_pipeline.php` (R07b).

## TurnExecutionMode

`TurnExecutionMode::apply()` sets a legacy turn's execution mode, formerly `processor/synth_modes.php`: the stored
`synth_mode` or the mode the player input asks for (a native turn keeps its admission-time selection), stored as
`SYNTH_EXECUTION_MODE`, then the request rewrite of each mode (Narrator, Director, Cheat Mode, event injection) and
`CLEAN_CONTEXT_FOCUS_CHAT` from `synth_context_mode`. Director mode on legacy input and `INJECTION_LOG` end the request.
The mode list is in the class comment. Moved unchanged (R14a); it creates no plain globals.

## Event Log edits and the Adventure journal

The Roleplay pages' Event Log (P37). A row Delete sends just its ID. Undoable deletes skip
accepted diary results and their recorded history sources, counting these separately from absent IDs.
The typed Delete all operation remains separate. `EventLogEdits` deletes chosen lines, or the newest 5 to 100, and moves them in the
same statement into `core_event_removal` (one row per delete, the removed rows as a JSON array), so Undo can put them
back with their own rowids; a rowid in use again is skipped and reported. Save rollback removes rolled-back lines from pending web and CLI archives,
leaving unrelated lines available for Undo. Deletes are kept 30 days and each new delete
purges older ones. Memories, diaries and sentiment changes already made from a deleted line are not touched.
`AdventureJournal` reads the story event types of the legacy Adventure Log by game day (`gamets / 10,000,000`) and dates
each day in the Fallout calendar from the `fallout_start_date` setting. Routes: `edit/event-edits` and `roleplay/adventure`
(`api/v1/README.md`).

## SceneNote

`SceneNote` serves `POST /api/v1/dialogue/scene-note` for the in-game chat panel (P48): `scene.note.read`, `scene.note.save`
and `scene.note.clear` of one player-written note (1 to 500 characters, one line, no angle brackets). Saving replaces the
previous note for that playthrough and restarts its one-hour lifetime. Clearing removes only that row. The panel locks the
active session and checks the supplied generation and context request ID against the latest completed v2 context for that player.
Saves and clears serialize by playthrough, including when a note does not yet exist.

The ordinary dialogue pipeline supplies its session, generation and exact context sequence for the `<scene_notes>` section.
Without a matching active capture only global rolemaster notes are visible. Version20261220120720 creates
`core_player_scene_note` keyed by playthrough. Old unscoped `player_scenenote` director rows stay in place and are never
assigned to a player, rendered in prompts or cleared by a legacy rollback.

## EditorNotes

The NPC editor's History > Add Event tells one NPC a private note (`NpcEditorEvent`, stored by `NpcEditorEventDao` in
`core_npc_editor_memory`). `EditorNotes::promptBlock` reads the speaking NPC's ten newest notes through the native history
CTE (`NpcRecentHistory::notesForReader`) and `TurnPromptBuilder` adds them to the character block as things it learned.
Only native turns read them; notes from another save or a rolled-back branch never appear. A note added after the last
published context appears from the next turn.

## FirstMeeting

`<first_meeting>` tells an NPC that has answered you fewer than `FIRST_MEETING_EXCHANGES` times (0-50, 0 = off) to treat you as someone
new. An exchange is a request the NPC answered to you aloud, counted through the loaded save's history ancestry. Player turns only.

## GameStartDate

`GAME_START_DATE` moves the date that game time counts from, in prompts, diaries, first-met memories and the Adventure journal. The SQL
date functions still count from 2287-10-23, so their readers work the date out again when the setting is changed.

## Spectator

`Spectator` holds the request-time checks for the global `general / player.spectator` policy (Version20261222130000,
`SpectatorPolicyDao`). The policy starts disabled at revision 0 and nothing in this tree writes it, so every check here
reads off and the ordinary paths run unchanged. When the policy is on, player speech is refused at admission
(`DialogueManager/SpectatorAdmission`), prompts drop the player from the scene, player-directed NPC lines are cancelled
before route persistence and Director replies need a verified NPC listener.

A claimed dialogue or rechat request stores the policy epoch and revision it was admitted under. `Spectator::protects()`
compares that stamp with the current row at route persistence, line release, terminal commit, replay and first receipt:
the request is protected while the policy is on, when it was admitted on, or when the revision has moved since admission.
Revision 0 means the policy was never enabled, so unstamped work keeps its ordinary path. Legacy rolemaster workers and
unrouted legacy dialogue still read the live boolean only.

Replies the game already holds are withdrawn on the client (`dialogue.spectator.v1`, protocol/v2/README.md "Spectator
policy sync"). Once the policy has left revision 0, `grantInit()` binds an accepted init that listed the capability.
`withoutGrant()` keeps that binding out of the stored, replayable init reply. `markPlayerDirected()` marks a routed NPC
line addressed to the player with its request's admitted revision, from the route `synth_rechat_record_emitted_route`
persists. `POST /api/v1/spectator/sync` reads the policy and records the revision each runtime has applied. The
policy still starts off at revision 0 and nothing in this tree writes it, so none of this is active yet.
