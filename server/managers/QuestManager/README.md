# QuestManager

The quest engine: quest-aware knowledge (see [docs/QUEST-AWARE-KNOWLEDGE.md](../../docs/QUEST-AWARE-KNOWLEDGE.md)),
quest reactions ([docs/QUEST-REACTIONS.md](../../docs/QUEST-REACTIONS.md)), quest memory and shadow quest decisions.
The old `lib/` hooks were removed in R03; callers require the `Native/` files directly.

| File | What it holds | Old home |
| --- | --- | --- |
| `Native/quest_knowledge.php` | The derived, per-reader quest knowledge view and its prompt block. | `lib/quest_knowledge.php` |
| `Native/quest_access.php` | Reviewed catalogue access: canonical topics and the quest gate for World Knowledge. | `lib/quest_access.php` |
| `Native/quest_reaction.php` | Tracked-objective change detection and the quest reaction binding. | `lib/quest_reaction.php` |
| `QuestMilestones.php` | Quest memory (P22): each quest started, stage set or stopped, once per playthrough, the narrator's `<quest_progress>` section and a companion's witnessed `<quest_memory>`. | new |
| `QuestStageRules.php` | Reads the quest-stage rule package (`data/fallout_quest_stage_rules.json`, chevo's `OghmaUpdateRules`): which quest stages append what to which World Knowledge article. See [docs/QUEST-RULE-COVERAGE.md](../../docs/QUEST-RULE-COVERAGE.md). | new |
| `QuestShadowDecision.php` | Shadow quest decisions (P22): which displayed quest an exchange moved on, logged only. | new |
| `QuestDefinition.php` | The authored quest definition (P23): validation and the NPCs a quest names. | new |
| `AuthoredQuests.php` | The AI Quest Manager (P23): saving revisions, activation, the page's operations and the `<authored_quests>` prompt section. | new |
| `AuthoredQuestProgression.php` | Authored quest progress (P23): whether an exchange completed the NPC's current step. | new |
| `QuestDraftGenerator.php` | AI quest drafts (A85-3): one model call writes a definition from the author's idea and chosen NPCs. | new |

The reads over `core_runtime_context`, `core_protocol_event` and `synth.actor_identities` stay as they are: those tables have no DAO yet.

## Quest memory (chevo `QuestEngine/QuestProgress`)

chevo watches the quest stages its Dynamic Oghma rules name. SYNTH ships those rules (`QuestStageRules`, applied to
World Knowledge articles by `WorldKnowledgeManager\QuestStageUpdates`), but the watch set is still the player's own journal: the flat client reports every native quest transition, and ingress admits one only with a
journal witness that showed the quest. `synth_protocol_persist_quest_events` and `synth_protocol_persist_active_quests`
hand the admitted steps to `QuestMilestones`, which keeps each once per playthrough in `core_quest_milestone`
(`QuestMilestone`, `QuestMilestoneDao`), with the game time it was first seen.

The narrator reads it all: `TurnPromptBuilder` adds `<quest_progress>` (the 12 newest steps at or before the loaded
game time) when the narrator answers on v2. A stopped quest is worded as ended, never completed, unless the game flagged
it failed.

Witnessed steps (CHIM 4's quest party witnesses, off unless `QUEST_COMPANION_MEMORY` is on). This overrides the earlier
narrator-only rule for companions alone. When a quest step is admitted, each teammate captured in that context's
`actor_states` (alive, enabled, `life_state` alive, one unambiguous identity in target/audience, at most 5) is kept as
its witness in `core_quest_witness` (`QuestWitness`, `QuestWitnessDao`). The row holds the journal's quest name and the
one displayed objective when the journal showed exactly one. When that companion answers on v2, `TurnPromptBuilder`
adds `<quest_memory>`: at most 6 witnessed steps at or before the loaded game time. While it is a teammate in the
current context, the section also shows the journal's tracked quest with up to 3 open objectives. Other NPCs never see
the player's journal, and `read_quests` stays narrator-only. Loading an earlier save removes later witnessed steps
(`GameplayLearning::rewind`). No model call.

## Shadow quest decisions (chevo `QuestEngine/VanillaQuestDecision`)

The automatic journal analysis remains shadow-only.

- the options are the quests the journal displays (`core_quest`, at most 12), with `none` allowed;
- the decision runs after an NPC answered a v2 player turn (`TurnPostRequest`), through `DecisionManager`'s Jev lane
  (`CORE_CONNECTOR_DECISION`), with a 0.6 confidence floor and a 4-second limit;
- it is only stored, one row per request, in `core_quest_shadow_decision` (`mode` is always `shadow`): quest keys,
  probabilities and the outcome, never the exchange text. Nothing reaches the game.

Off unless `QUEST_SHADOW_DECIDE_ENABLED` (Quests › Game Quest Lines: Off or Watch only) is on (default off: each answer costs
one decision call). CHIM 4's Live mode is left out: Fallout 4 dialogue choices can only be read reliably while the dialogue
menu is open, and no verified call runs a quest line.

## Live dialogue in AI Quest Manager

With desktop dialogue observations enabled, open a conversation in the game, then use **Read candidates or check subtitles**.
The local editor requests a snapshot for the loaded playthrough. Only **Suggest a response** with explicit confirmation
sends the typed intent and candidate spoken lines to the decision model. Each request can incur a charge.
A snapshot expires within 45 seconds despite polling. One confirmation consumes the offer even on failure.
The model can abstain. The game must still report the same options after the decision.

Choose the matching button in the game to activate the line. Button labels can differ from recorded words.
Global visibility does not establish individual button availability. Refresh to check observed subtitle order.
A matching NPC line after the player line proves neither a linked followup nor quest progression.
Only simple one-to-one topic pairs qualify. The client stops offering assistance after six observed selections
in a rolling hour across the game process. Stock dialogue remains available. VR has no live reader.

## Quest comment speakers

A `quest_updated` trigger may offer `candidates` (protocol `dialogue.event_comments`, flat only). First
`QuestCommentCandidates` keeps only the offered NPCs the player already told about a changed quest (each tried through
the quest reaction binding). Then `EventCommentSpeaker` picks among them (catalog event `quest_updated`, 5-minute
cooldown, the shared unprompted pacing). With no informed NPC there is no comment (`not_eligible`). The quest knowledge
reader reads a picked speaker as itself, not the client's captured target. Without `candidates` the client's own pick
and the shared 60-second RPG window stay as before.

## Authored AI quests (chevo `QuestAuthoring` and `QuestEngine/QuestProgression`)

The AI Quest Manager page (Playthrough > AI Quest Manager, `/ui/?section=roleplay&tab=questgen`, routes
`/api/v1/edit/quests/{pt}`) writes quests for one playthrough. A definition (`QuestDefinition`, version 1) has a title,
a briefing, 1 to 8 ordered steps and optional cast and topics. A step names one NPC (a `core_actor_identity` id of the
playthrough), the objective and what the player must convey to that NPC; it may carry a reward of caps (1 to 1000) or
an item by name (count 1 to 20). At most 16 NPCs per quest, 64 quests per playthrough, 50 revisions per quest and 16
active quests.

- **Storage.** Every save is a new revision (`core_ai_quest_definition`, insert-only); `core_ai_quest_activation` holds
  the one active revision; `core_ai_quest_progress` keeps each step reached with its game time (`AiQuest`,
  `AiQuestDao`). Switching an active quest to another revision starts it at its first step.
- **Prompts.** An NPC named by an active quest (step NPC, cast or topic giver) gets `<authored_quests>`: the briefing,
  the current objective, what completes the step when it is that step's NPC, and its own topics. The narrator gets
  each active quest's current objective and its NPC. Only steps reached at or before the loaded game time count, so
  loading an earlier save rewinds a quest. `QUEST_AUTHORED_ENABLED` off (default on) pauses prompts, progress and HUD
  notices; the page still edits quests.
- **Progress.** After an NPC answered a v2 player turn (`TurnPostRequest`), `AuthoredQuestProgression` offers the
  active quests whose current step names that NPC to the Jev decision connector (`CORE_CONNECTOR_DECISION`), with
  `none` allowed, a 0.6 confidence floor and a 4-second limit. A model answer completes at most one step. On by default
  while `QUEST_AUTHORED_PROGRESSION_ENABLED` is unset or true (explicit `false` turns it off).
  With `QUEST_AUTHORED_PLAYER_ONLY` on (default off) the model sees only the player's line, not the NPC's answer. The page can also
  mark the current step done, restart, stop or delete a quest.
- **Stop AI Quests in game.** The flat Utilities card asks twice, then sends control `ai_quests`/`stop_all` (capability
  `control.ai_quests`). `ControlEvent` stops every activation of the playthrough only while the asking session and
  generation are still the loaded game (`AiQuestDao::stopAllForGame`) and answers `control_state.ai_quests.stopped`.
  The game's own request is the confirmation, so no fingerprint or token is exchanged.
- **Stop all AI quests.** Opening the editor reads only stored data. Clicking Stop all checks the displayed
  activations against the last reported load and requests a token. Typing `STOP ALL` submits that token.
  Older clients can still show the journal but cannot confirm a stop without a generation.
  Each step requires one connected game and a fresh `quests.active` reply matching the session, generation,
  playthrough and request within two seconds. Both checks finish before the database transaction, which
  rechecks ownership and the activation fingerprint under lock. A changed load or different active list requires
  a refresh and fresh confirmation. A confirmed retry on an empty list returns zero. Only activation rows are
  removed. Reactivating the same revision uses the saved steps and game-time cutoff. A late step decision must still
  match the original activation. Stopping issues no reward or game command and does not recall actions already sent.
- **Rewards.** With `QUEST_AUTHORED_REWARDS_ENABLED` on (default off: it moves caps and items to the player), the NPC of
  a completed step with a reward is told what it owes and to hand it over with its own `GiveCapsTo` or `GiveItemTo`.
  The reminder ends once an applied receipt of either action by that NPC is stored after the step was reached. The NPC
  pays from its own inventory; nothing is spawned.
- **HUD notices.** While `QUEST_AUTHORED_NOTICES` is on (default on), every accepted context of a flat game that lists
  `context.quest_events` carries up to 4 recent events as `authored_quest_notices` (`AuthoredQuestNotices`): "AI quest
  started: title" for an activation, "AI quest updated: title: objective" (the new current objective) for a step and
  "AI quest completed: title" for the last step, each only within the last two game hours before the loaded game time.
  An activation, and a step completed from the dashboard (stored without a game time), takes the game time of the
  session's newest context received by then; one from before the current load never shows. The game shows each new one once in the HUD ([Quests] AiQuestNotices); the first accepted
  context after a load or a new session shows nothing, so an older save never replays old notices. No model call, no
  game command, no Pip-Boy entry or marker. VR gets none.
- **Drafts.** On by default while `QUEST_DRAFTS_ENABLED` is unset or true (explicit `false` turns it off; drafts only
  run when clicked), the page's Generate draft sends
  the author's idea (at most 2000 characters) and 1-8 chosen NPCs to `POST edit/quests/{pt}/generate`.
  `QuestDraftGenerator` makes one JSON completion on `QUEST_DRAFTS_CONNECTOR`, or the Summaries connector
  (`CORE_CONNECTOR_SUMMARY`) when that is 0, through Diagnose's connector call (4000 tokens, answers over 32 KiB
  refused). Off or no JSON chat connector answers 409 before any call; one draft runs at a time (409
  `generation_in_progress`). The answer must pass `QuestDefinition` naming only the chosen NPCs (else 422
  `invalid_generated_definition`); any reward is dropped, so only the author adds rewards. The playthrough's NPCs and the
  settings are read again after the call. The draft fills the editor unsaved; nothing is stored or activated.
- Drafts send nothing to the game: no protocol change, no Pip-Boy entry, no marker.

## Not built

- chevo's watch and progress routes: the watch set comes from Dynamic Oghma rules (P25).
- A rule-driven watch set: `QuestStageRules::watched()` lists the stages to watch, but the client still reports only
  journal quests, so a stage the journal skips never fires its rule.
- Authored quests: game-placed NPCs, items and letters in drafts and quests (chevo
  `QuestAssetSync`, needs client code) and a Pip-Boy quest entry for authored quests (client).
- VR: quest events and reactions stay flat only.
