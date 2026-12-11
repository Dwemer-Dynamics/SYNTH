# QuestManager

The quest engine: quest-aware knowledge (see [docs/QUEST-AWARE-KNOWLEDGE.md](../../docs/QUEST-AWARE-KNOWLEDGE.md)),
quest reactions ([docs/QUEST-REACTIONS.md](../../docs/QUEST-REACTIONS.md)), quest memory and shadow quest decisions.
The old `lib/` hooks were removed in R03; callers require the `Native/` files directly.

| File | What it holds | Old home |
| --- | --- | --- |
| `Native/quest_knowledge.php` | The derived, per-reader quest knowledge view and its prompt block. | `lib/quest_knowledge.php` |
| `Native/quest_access.php` | Reviewed catalogue access: canonical topics and the quest gate for World Knowledge. | `lib/quest_access.php` |
| `Native/quest_reaction.php` | Tracked-objective change detection and the quest reaction binding. | `lib/quest_reaction.php` |
| `QuestMilestones.php` | Quest memory (P22): each quest started, stage set or stopped, once per playthrough, and the narrator's `<quest_progress>` section. | new |
| `QuestShadowDecision.php` | Shadow quest decisions (P22): which displayed quest an exchange moved on, logged only. | new |

The reads over `core_runtime_context`, `core_protocol_event` and `synth.actor_identities` stay as they are: those tables have no DAO yet.

## Quest memory (chevo `QuestEngine/QuestProgress`)

chevo watches the quest stages its Dynamic Oghma rules name. SYNTH has no such rules yet (P25), so the watch set is
the player's own journal: the flat client reports every native quest transition, and ingress admits one only with a
journal witness that showed the quest. `synth_protocol_persist_quest_events` and `synth_protocol_persist_active_quests`
hand the admitted steps to `QuestMilestones`, which keeps each once per playthrough in `core_quest_milestone`
(`QuestMilestone`, `QuestMilestoneDao`), with the game time it was first seen.

Only the narrator reads it: `TurnPromptBuilder` adds `<quest_progress>` (the 12 newest steps at or before the loaded
game time) when the narrator answers on v2. NPCs never see the player's journal. A stopped quest is worded as ended,
never completed, unless the game flagged it failed.

## Shadow quest decisions (chevo `QuestEngine/VanillaQuestDecision`)

chevo picks one of the quest lines the game's dialogue menu offers and can run it. The SYNTH client does not read
Fallout 4's dialogue menu, and the owner allowed shadow mode only (2026-12-11), so:

- the options are the quests the journal displays (`core_quest`, at most 12), with `none` allowed;
- the decision runs after an NPC answered a v2 player turn (`TurnPostRequest`), through `DecisionManager`'s Jev lane
  (`CORE_CONNECTOR_DECISION`), with a 0.6 confidence floor and a 4-second limit;
- it is only stored, one row per request, in `core_quest_shadow_decision` (`mode` is always `shadow`): quest keys,
  probabilities and the outcome, never the exchange text. Nothing reaches the game.

Off unless `QUEST_SHADOW_DECIDE_ENABLED` is on (default off: each answer costs one decision call).

## Quest comment speakers

A `quest_updated` trigger may offer `candidates` (protocol `dialogue.event_comments`, flat only). First
`QuestCommentCandidates` keeps only the offered NPCs the player already told about a changed quest (each tried through
the quest reaction binding). Then `EventCommentSpeaker` picks among them (catalog event `quest_updated`, 5-minute
cooldown, the shared unprompted pacing). With no informed NPC there is no comment (`not_eligible`). The quest knowledge
reader reads a picked speaker as itself, not the client's captured target. Without `candidates` the client's own pick
and the shared 60-second RPG window stay as before.

## Not built

- chevo's watch and progress routes: the watch set comes from Dynamic Oghma rules (P25).
- AI-driven progression and `ai-stop`: they act on AI-authored quests, which need quest authoring (P23).
- VR: quest events and reactions stay flat only.
