# WorldKnowledgeManager (namespace home)

The `Synth\Managers\WorldKnowledgeManager\WorldKnowledgeManager` class is `WorldKnowledgeManager.php` here. This folder also holds the World Knowledge and Fallout content logic that lived in `lib/`; the old `lib/` paths are thin `require_once` hooks over these files, so entry points, tools and tests are unchanged.

`NpcKnowledgeTags.php` combines the saved template keys, name, race and factions for the NPC editor
and dialogue. Turn location is transient. Stored exclusions apply after the sources combine and
also filter rumor audiences. They do not change the template or other actors.

`WorldKnowledgeLibrary.php` holds the writes of the World Knowledge library page (`/ui/configuration?tab=worldknowledge`, served by `api/v1/editing/worldknowledge-library.php`): save, Edit copy of a stock article, recoverable remove (the article is marked inactive, not erased) and recover. It applies the legacy page's topic, alias and access-rule rules and refreshes the search vector.

`GameplayKnowledge.php` and `GameplayLearning.php` are the gameplay layer (P25, chevo's Gameplay Dynamic Oghma); see
[Gameplay World Knowledge](#gameplay-world-knowledge).

`QuestStageUpdates.php` is the quest-stage layer (chevo's Dynamic Oghma appends); see
[Quest-stage appends](#quest-stage-appends).

`TurnWorldKnowledge.php` is World Knowledge for a legacy dialogue turn, formerly the gate in `main_synth_pipeline.php`
and `processor/worldknowledge.php` (R14a): when `WORLDKNOWLEDGE_INFINIUM` is on, the grounded articles for the
player's input, with the stored current topic, the previous exchange and the extractor fallback, then the forced
location and actor context, rendered into `WORLDKNOWLEDGE_HINT` and audited. `settingEnabled()` and `enabled()` replace
the global `isWorldKnowledgeSettingEnabled()` and `isWorldKnowledgeEnabled()`. Moved unchanged; no plain globals.

| Folder | What it holds | Old home |
| --- | --- | --- |
| `Native/worldknowledge_catalog.php`, `_topic.php`, `_vocabulary.php` | The shipped factory catalogue and its validation, topic identifiers, everyday vocabulary. | `lib/` |
| `Native/worldknowledge_runtime.php`, `_retrieval.php`, `_forced_context.php`, `_llm_service.php` | Effective settings, deterministic retrieval, forced context and the LLM topic extractor. | `lib/` |
| `Fallout/fallout_content_pack.php`, `_catalog.php`, `_stats.php` | The Fallout content pack installers. | `lib/` |

## Shared Fallout counters

`GET /api/v1/home/stats` accepts no query options and uses the Home management guard.
It returns `ok`, `scope` set to `shared_settings` and `fallout_stats_stored`. HEAD is also allowed.
`Fallout/StoredStats.php` groups the catalogued `conf` keys by category and name. With at least
one valid value, all names appear. Canonical decimal integers from 0 through 2147483647
remain numbers. Missing and invalid entries become null. With no valid value the result is `{}`.

Home summary derives this field and the existing zero-filled `fallout_stats` from one read.
A partial update can leave earlier values in place. These settings have no capture time or save identity.

## Quest-stage appends

What the quest stages a playthrough reached add to the articles (`QuestStageUpdates`, chevo's `core_oghma_update`
rule appends), read from `data/fallout_quest_stage_rules.json` (`QuestManager\QuestStageRules`) and
`core_quest_milestone`. Never written anywhere: authored rows stay as they are.

- **Where.** `synthWorldKnowledgeAccessDecision` passes each article outside the quest gate through
  `QuestStageUpdates::texts()` before choosing its level, next to the acquaintance join and the own-article guard. The
  native turn binds its playthrough, game time and player name (`WorldKnowledgeManager::context()`); the legacy turn uses
  `SYNTH_PLAYER_IDENTITY` and `SYNTH_TURN_WORLD_STATE`. Without a playthrough nothing is appended.
- **Which.** A rule fires when its stage and every required stage are `stage` milestones at or before the loaded game
  time; its appends are ordered by when the last of those stages was reached.
- **How.** Appends follow the level's authored text, oldest first; the advanced level gives each append's basic then
  advanced text and starts from the basic text when it has none of its own. At most `TAIL_CHARS` (800) characters of
  appended text are kept per level, newest kept. `{{player}}` becomes the player's name.
- **Access.** The article's classes still decide the level, so appended text reaches that level's audience only.
- **Audit.** A decision that used appends carries `quest_rules` (rule IDs), listed in the audit page's access decisions.
- **Cost.** One query per request (at most 4096 rows, milestone time index), cached per playthrough and game time.

## Gameplay World Knowledge

What play teaches NPCs, recorded beside the authored articles and never changing them (migration
`Version20261212100000`, `WorldKnowledgeGameplay`, `WorldKnowledgeGameplayDao`). Subjects and readers are access
tags: an NPC's name as `synthWorldKnowledgeNormalizeAccessTag` makes it (`Preston Garvey` is `preston_garvey`).

| Table | Holds | How it reaches prompts |
| --- | --- | --- |
| `core_worldknowledge_acquaintance` | Who knows whom: one row per subject, reader and level (`basic`, `advanced`), with the rule that taught it | The reader's name tag joins that level of every article about the subject (its topic or an alias as a tag), so it opens only what the article says. `<gameplay_knowledge>` lists how the NPC knows the people present or named |
| `core_worldknowledge_fact` | A short fact with its audience tags and spread steps (`{after, tags}`) | `<gameplay_knowledge>` lists the newest facts that reached the NPC: its tags meet the audience, or a spread step's tags once its game time passed |

**NPC-subject articles.** An article with category `person` is about the NPC whose name tag is its topic:
acquaintances open the level they know. A restricted level gains tags; an unrestricted one stays unrestricted. Negative
tags, the quest gate and the prewar rule still apply.

**Own-article guard (CHIM 4's Oghma subjects).** The speaking NPC never reads its own person article; its profile and
biography already speak for it. `PersonSubjects.php` denies it (reason `own_subject`) in
`synthWorldKnowledgeAccessDecision`, so prompts, forced context and the NPC knowledge map all leave it out. An article
is the NPC's own when `data/fallout_worldknowledge_subjects.csv` binds it to the NPC's captured base record (plugin and
the last six FormID digits of `extended_data`), or when it is a person article whose topic is the NPC's name tag. The
bindings file is written by `tools/build-fallout-npc-articles.py`: every pack template's base record and base aliases,
and the subjects of the subject-bound articles. It is read from disk, so no database table or catalog import is
involved; without the file only the name rule applies.

**Reader tags.** A binding also carries reader tags (CHIM 4's `reader_tags.json`): the home region, community and
affiliation classes of a subject-bound NPC. `NpcKnowledgeTags::inherited()` adds them to the NPC's tags, so a named NPC
without a biography template still reads the articles of its home and faction. Pack templates keep their own
`worldknowledge_tags`; their bindings carry none. Prewar and long-dead subjects carry none.

**Producers** (`GameplayLearning`, no model or network call; only registered NPCs, never the player):

- **Introductions.** After an NPC answers the player (legacy v2 pipeline, `TurnPostRequest`), it and each companion
  have met (`talk`, or `party` when the speaker is a companion too). Meeting on `WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS`
  or `_PARTY_DAYS` (3) different game days makes it advanced.
- **Overheard names.** A registered NPC named in the player's line is heard of by the answering NPC and the party; in
  the answer, by the party; in an overheard vanilla line (`context.observed_dialogue`), by its granted witnesses; in
  the title or text of a newly recorded reading (book, magazine, holotape title or terminal), by the companions present
  (`actor_states` teammates). At most 3 names a line (a reading counts as one, its first 2 KB), whole words of four
  letters or more.
- **Quest milestones.** A started quest with reviewed participants (`data/fallout_quest_knowledge_rules.json`)
  introduces its participants to each other.
- **World events.** `crime_witnessed`: "{{player}} was seen stealing at <place>." for the witnesses, spread by its
  severity (below). `downed` of a registered NPC: "<name> was badly hurt at
  <place>." for the audience present, the place after a game day.
- **Deaths.** A `death` record in a new `context.actor_events` batch whose victim is a registered NPC: "<victim> was
  killed by <killer> at <place>." ("<victim> was killed with <weapon> by <killer> at <place>." when the client names the killing
  blow's weapon; "<victim> died at <place>." with no known killer) for the victim, a registered
  killer and the audience present, spread by its severity (below). Names come from
  the context's `actor_states`; a batch retry adds nothing. Deaths outside the captured actors are not seen. With
  `WORLDKNOWLEDGE_GAMEPLAY_FACTS_PLACE_ARTICLES` on (default), the place keeps a copy of the death (`happening`, source and
  renew key ending `:place`), so an NPC asked about the place hears of it too.
- **Places found.** With `WORLDKNOWLEDGE_GAMEPLAY_PLACES_DISCOVERED` on (default off): "{{player}} found <place>." about a
  location whose map marker was not discovered yet in the last location catalog, for the audience present and the
  companions, told in its region after the region days. Once a place (source `found:<plugin>|<form>`). A place without a
  map marker reports no discovered flag and teaches nothing.
- **Happenings.** CHIM 4's GameplayOghma happenings (`happening` facts about the player; migration
  `Version20270106100000` allows the rule). `location_cleared` (detail world event): "{{player}} and party cleared
  <place>." ("and party" only when a companion, an `actor_states` teammate, is present) for the audience present and
  the companions, spread from the cleared place by its severity (base `cleared` 2). A `death` record of an unregistered
  foe the player killed (`other_actor` `0x00000014`) whose name starts "Legendary " or whose captured level is at least
  10 (`RumorSeverity::HARD_KILL_LEVELS`, the combat-over remark's rule) above the player's: "{{player}} killed a legendary
  <foe> at <place>." or "{{player}} killed <foe>, a far stronger foe, at <place>." for the same audience, spread from
  the place (base `feat` 2). The player counts as a profiled subject (+2), so either is notable at least. Nobody present
  and no companion means no fact. Other unregistered deaths teach nothing on their own. The "Legendary" match is
  English-only.
- **Group deaths.** CHIM 4's groupDeaths (`happening` facts about a place). Every `death` record but the player's,
  registered or not, at a known place (`world.location`) and game time is counted in `core_worldknowledge_death_tally`
  (migration `Version20270107100000`; one row per batch record, so a retry counts nothing; rows older than 30 game days
  before a new death at that place are dropped). When `WORLDKNOWLEDGE_GROUP_DEATHS_MIN` (3, 2 to 50) deaths happened
  there within `WORLDKNOWLEDGE_GROUP_DEATHS_WINDOW_HOURS` (24, 1 to 168) game hours: "{{player}} killed <n> people at
  <place>." when the player killed every one, else "<n> people were killed at <place>.", for the audience present and
  the companions, spread from the place (base `group` 2, plus 1 for each death past the first). A later death there
  renews it (renew key `group:<place>`); a group fact learned in the window and no longer told is not written again.
  Nobody present and no companion means no fact. Deaths without a place or game time are not counted. Loading an
  earlier save drops the deaths tallied after it.
- **Returns from the dead.** A `resurrected` record (flat or VR 1.2.72, `context.actor_events.resurrected.v1`) of a registered NPC
  requires one NPC linked by playthrough, origin plugin and full form ID. Raw batches remain independent.
  Death renewal keys start with `actor-death:<actor identity id>:`. Older name-only facts expire normally.
  A verified return ends its own death facts learned before (and a witnessed murder it folded into): they are no longer told, spread or
  renewed, and a later death adds a new fact. The copy on the place ends with them. The history line "<name> has returned from the dead." is written at
  admission. Loading a save from before the return does not bring the ended fact back.
- **Witnessed player kills.** The client sends the kill (`actor_events`) and the witnessed murder (`world_events`) in
  separate contexts, in either order. The second folds into the first when both are at the same place within one game
  hour: one witnessed (`crime`) fact, "<victim> was killed by {{player}} at <place>.", for the witnesses and the
  audience present. Each fact pairs once. The witnessed murder names no victim, so two kills at one place within the
  hour may pair the wrong way round.
- **Loading an earlier save.** The first v2 context of a new session generation (a load or reconnect) removes the
  facts the game taught after its game time (hand-written rumors stay, hidden), and the rumor scan markers of those days, whatever the setting, so a kill a reload undid is never told. Later contexts of
  the same generation never rewind, since world, actor, reading and dialogue events and their retries arrive out of
  game-time order. Acquaintances are only hidden after the loaded game time.
- **Retries.** A world event or actor event batch already recorded adds no fact again, so a retry after a fold never
  repeats the crime.
- **Party changes.** A flat `player_event` of kind `party_changed`: each registered companion who joined "<name> now
  travels with {{player}}.", each who left "<name> no longer travels with {{player}}.", for itself and the companions
  present (`actor_states` teammates), the place after a game day. There is no join or leave remark.

- **Facts per day.** At most `WORLDKNOWLEDGE_GAMEPLAY_FACTS_MAX_PER_DAY` (3) new facts a game day are written about one
  subject, and about the player at one place. Renewals, group deaths and hand-written rumors neither count nor stop at it.
- **Rumors of the day.** The `rumor-scan` worker (`workers/RumorScan`, general lane, off by default with
  `WORLDKNOWLEDGE_RUMOR_SCANNER`) reads each finished game day once, for the sole active load: the newest day before
  the loaded day with dialogue in the load's saved history (player and NPC lines, background chatter included; private
  and narrator lines left out) and that day's facts, the player's lines and the facts first, within
  `WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS` (6000). After a skip of several days only the newest is read. It asks the
  Summaries connector (`CORE_CONNECTOR_SUMMARY`) once, with no transaction open, for at most
  `WORLDKNOWLEDGE_RUMOR_SCAN_MAX_PER_DAY` (3) rumors of at most 300 characters, using only what the log shows. Rumors
  about anyone but the player or a registered NPC are dropped. Each kept one is a `rumor` fact (source
  `rumor:<day>:<n>`) for the NPCs who heard the day's lines (at most 16), spread from its place (one the day named, else
  the last line's) by its severity (below). The day's marker
  (`core_worldknowledge_rumor_scan`) and its facts are written in one transaction after the load is checked again,
  both dated at the day's last line or fact, so loading a save from before it removes both and the day is read again.
  A day without a player line or a fact gets its marker and no call; an unusable answer gets its marker and no rumor;
  a failed call leaves the day for a later run.
- **Rumor severity.** Crimes, deaths, happenings and rumors of the day are scored when they are written (`RumorSeverity`, CHIM 4's
  rumor severity for Fallout 4): the rule's base (death 2, murder 3, assault 2, other crime 1, rumor 1, cleared 2, feat 2), +2
  when the subject is a registered NPC (or the player, for a rumor of the day or a happening), +1 for a follower (an
  `actor_states` teammate), +1 when the place or its region is a settlement or city in the location catalog (an unknown
  place adds nothing), +1 for 3 or more witnesses (`crowd`) or for 1 or 2 (`witnessed`; not for a rumor of the day), +7 for a
  famous subject (`famous`). `RumorSubject` calls a subject famous when its article's or NPC row's basic lore tags are open to
  all (`common`) or name a faction. The subject's factions hear a notable or bigger rumor
  `WORLDKNOWLEDGE_RUMORS_FACTION_DAYS` (2; 0: never) game days later. A death and a witnessed murder score at least 6 (major), the reach
  they had before severity; a player kill folded into its witnessed murder keeps the higher rating of the two. Below 3 is minor (witnesses only), 3 to 5 notable (the place after a
  game day), 6 to 8 major (the place after a day, the worldspace region after three: the reach every death had before)
  and 9 and up legendary (the place and region after a day, every region after five). A fact is told for
  `WORLDKNOWLEDGE_RUMOR_LIFETIME_<SEVERITY>` game days (2, 7, 30, 90; 1 to 365) and then no longer reaches a prompt.
  `core_worldknowledge_fact` stores `severity`, `score`, `expires_gamets` and `judge`; older rows and `downed` and
  `party` facts have none and keep their fixed reach and the 10-day window. Expired rows stay stored unless retirement
  is on (below).
- **Rumor judge.** The `rumor-judge` worker (`workers/RumorJudge`, general lane, off by default with
  `WORLDKNOWLEDGE_RUMOR_JUDGE`) reads up to 8 undecided rumors of the sole active load (a spreading severity, no verdict,
  not expired) and asks the Two-Step connector (`CORE_CONNECTOR_TWO_STEP`) once, with no transaction open, `spread` or
  `none` for each. The verdicts are written in one transaction after the load is checked again, so a load meanwhile drops
  them. An answer that leaves a rumor out counts as `spread`; a failed call leaves them for a later run. Nothing waits for
  a verdict: a rumor spreads by its severity until judged `none`, which keeps it with its audience.
  A death's copy on its place is not asked about and takes the death's verdict. CHIM 4's judged
  severities are not built.
- **Repeats (renewals).** A witnessed crime other than murder, a downed NPC, a death, a party change and a happening carry
  a renew key (`crime:<kind>:<place>`, `downed:<victim>:<place>`, `death:<victim>:<killer>`, `party:<companion>:<joined|left>`,
  `cleared:<place>`, `feat:<foe>:<place>`, `group:<place>`, with `:place` added for a death's copy on its place; migration
  `Version20270101110000`). A repeat while a fact with its key is still told and not judged `none` renews that fact
  instead of adding one: `renewed_gamets` is set, it is told for its own severity's lifetime from the repeat (10 game
  days for `downed` and `party`, which then get an `expires_gamets`) and the repeat's audience joins its audience (at most
  16 tags). One renewal per fact and game day; a repeat on the day the fact was learned or last renewed changes nothing.
  A witnessed murder names no victim, so murders never renew. A party fact is not renewed once a newer opposite change
  (joined after left) exists. A renewal updates the row in place, with no audit row, so loading an earlier save keeps a
  renewal made after it (its lifetime and new audience), like acquaintances' meeting counts, but forgets its day
  (`renewed_gamets` is cleared), so a repeat or Extend in the reloaded timeline renews again. No model call; it rides
  `WORLDKNOWLEDGE_GAMEPLAY`.
- **Hand-written rumors.** The rumors view of the playthrough inspector has an Add rumor form (`POST
  /api/v1/edit/worldknowledge/rumor` `{where, text, lifetime_days?}`): a `rumor` fact with `source = 'manual'` about
  "Word of mouth", for the place tag of `where` (a place name or tag) or, for `everywhere`, every region tag
  (`commonwealth`, `far_harbor`, `nuka_world`; an NPC in a place with no worldspace region does not hear it). It is heard
  at once, dated at the sole active load's newest game time, told for 1 to 365 game days (default 7), never judged and
  never spread. Loading an earlier save keeps it, hidden until the game reaches its time again. Extend (`POST
  .../rumor/{id}/extend {days}`, a button on every fact still told) renews any live fact once per game day: it is told
  `days` more game days from the load's game time, and stays as it is when it already lives longer. Both need `WORLDKNOWLEDGE_GAMEPLAY` on and one active load.
- **Retirement.** With `WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS` above 0 (0 to 365, default 0: never), the `rumor-judge`
  worker deletes, with no model call and whether or not the judge is on, up to 200 facts per unit of the sole active
  load that expired more than that many game days before its game time, in one transaction. A deleted fact does not
  come back when an earlier save is loaded.

The admission producers run inside context admission's transaction; every value is checked against the table
constraints first.

**Prompt.** `<gameplay_knowledge>` holds at most 4 people and 4 facts (not expired, or no more than 10 game days old for a
fact without a severity, facts about the people present or named first, never facts about the NPC itself), within 1600
bytes. The legacy v2 turn adds it in
`TurnPromptBuilder`; the native turn appends it to `WorldKnowledgeManager::context()`. The narrator never gets it.
Rows learned after the loaded game time are ignored, so loading an earlier save hides them.

**Setting.** `WORLDKNOWLEDGE_GAMEPLAY` (global, on): records and reads the layer; needs World Knowledge on.
The other `WORLDKNOWLEDGE_GAMEPLAY_*` switches (`WorldKnowledgeGameplaySettings`) turn single producers off, for the
worker and for `GameplayLearning` alike. `_NPC_LEARNS` and `_NPC_TRACKED` resolve NPC, then profile, then global.
`WORLDKNOWLEDGE_RUMORS_ENABLED` off keeps every new fact with the audience that saw it.
`WORLDKNOWLEDGE_RUMOR_SCANNER` (global, off) adds the rumors of the day: one model call per game day with talk.
`WORLDKNOWLEDGE_RUMOR_LIFETIME_MINOR`, `_NOTABLE`, `_MAJOR` and `_LEGENDARY` (global, 2, 7, 30, 90 game days) set how
long rumors are told. `WORLDKNOWLEDGE_RUMOR_JUDGE` (global, off) adds the rumor judge: one model call per 8 new rumors.
`WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS` (global, 0: never) deletes rumors that many game days after they expired.

**NPC article pack (P25b, K3, K14a).** The factory catalogue ships 560 `person` articles: 193 for the named NPCs in
`data/fallout4_named_bios.csv`, authored in `tools/fallout_npc_articles.py` and merged by
`tools/build-fallout-npc-articles.py` (then `tools/build-fallout-content-sql.py`). The topic is the NPC's name tag;
the advanced level also lists close associates (other person articles' topics; aliases are never tags) and their
faction or community, and the basic level a region or community tag (`diamond_city`, `vault_81`, `acadia`...). Tags
come from the closed vocabulary; see [Access tags](../../docs/WORLDKNOWLEDGE-PARITY-V1.md#access-tags).
The quest gate applies to quest topics only, so hidden identities and quest outcomes are left out of these articles.
The other 367 are subject-bound articles (K3, K14a) for named NPCs from the cast pack or without a
template, and for 94 character pack templates that have no authored article (`EXCLUDED` in the builder says
which). They are kept in
`tools/fallout_npc_lore_articles.jsonl`, one entry per NPC with its base records (`subjects`), reader tags, both levels
and its wiki source record (URL and revision ID), and the builder appends them after the pack articles.
An installed database picks the catalogue up on its next bootstrap (deploy or restore) through the catalog sync
(`managers/CatalogSync`), or at once through the Library page's catalogue sync or `php bin/catalog-sync.php import`.

**Not built.** Background Life, suppression,
per-NPC learn and track switches, and learning on the native turn (it runs no post-reply side effects).

**Playthrough inspector.** World Knowledge links to quest milestones, acquaintances, facts and rumors
(facts with a spread schedule, and hand-written rumors), with each fact's severity, expiry, latest renewal and judge
verdict. The management read `control/worldknowledge-play` accepts view, limit, offset and literal search (q). Facts and rumors also
accept state (live, expired or suppressed), origin (manual or gameplay) and severity. Dynamic Knowledge shows global
learning and rumor settings, the last scanned game day and entry counts, with links to their editors. Add and Extend accept optional
playthrough and load_key values that must match the active load when supplied.
Only one active session with a matching current-generation snapshot provides a scope. The newest snapshot sequence
sets the time ceiling. This is stored history, including expired facts, not a prediction of prompt selection.
The inspector never edits articles. It omits meeting totals that can include later visits.

Suppress and Restore post to `edit/worldknowledge/rumor/{fact_id}/suppress` or `/restore` with the
displayed playthrough, load_key and revision. A changed row or load requires a refresh. Suppression takes
precedence over Live and Expired in the filters. It hides the incident from prompts, scans, judging and
extensions. Restore changes no dates, audience tags or verdicts. Ordinary rewind and retirement still apply.
Previously generated dialogue and independent rumors remain in history.

## Narrator knowledge

`WorldKnowledgeNarrator::knowledgeFor()` finds the World Knowledge articles a named narrator knows for its scene and
latest player line. Because a narrator has no actor identity or stored NPC tags, its caller supplies the narrator's
knowledge tags and profile ID. It uses the same search index, topic order, tier semantics, quest-stage appends and
character bounds as `WorldKnowledgeRules`, with these boundaries:

- **No positive tag, knows all.** Null, blank, or only `common`, `esoteric` or `!tag` bypasses class-tag gating and
  gives every non-protected level of each candidate topic (preferring `advanced`, else `basic`) and every
  `QuestStageUpdates` append, whatever their tags, while still honoring reviewed quest-access gates (reviewed quest
  topics return their reviewed safe premise rather than placeholder stubs, and unreviewed `quest_*` topics stay
  fail-closed). Positive tags narrow it to what an NPC with those tags knows.
- **No topic routing, nothing forced.** No decision-connector routing runs, `force_location` and `force_race` do not
  apply, no audit rows are written, and own-subject exclusion does not apply. The current location stays a candidate
  while World Knowledge is enabled, and every topic named in the player's line is kept within the article limit.
- **Profile and section gates.** Settings resolve from the narrator's profile, then defaults profile, then global
  settings (`WORLDKNOWLEDGE_INFINIUM`, `WORLDKNOWLEDGE_RESULT_LIMIT` / `worldknowledge.max_articles`, and
  `context.prompt_excluded_sections`). When World Knowledge is disabled or `knowledge` is excluded, nothing is returned
  even when the narrator has no knowledge tags.
