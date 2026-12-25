# Quest-stage rule coverage

Which Fallout 4 quests and stages `data/fallout_quest_stage_rules.json` covers, and which it deliberately leaves out.
Generated with the rules (K6 lane, extended by K15); regenerate rather than edit by hand. The format and loader are described in
[QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md#quest-stage-rules-world-updates).

## Summary

- Package `fallout4-vanilla-v1`, content version `2026-12-24-k15-1`.
- Rules: 244 on 155 quests; appends: 404 to 83 World Knowledge articles.
- Quests reviewed for rules: 181 (main, the four faction lines, Automatron, Far Harbor, Nuka-World, Vault-Tec Workshop, companion and side quests). K15 reviewed 57 more: 34 got rules, 2 were skipped as personal errands and 21 had no usable stage table.
- Named quest records in the game masters: 876 (K01 gap report); the rest are left out for the reasons below.

## How stages were chosen

- Every stage index is one the game records (a read-only dump of the official masters) and the Fallout Wiki quest-stage table both list.
  The journal entry at that stage had to show the event already happened; branch outcomes use their own branch stage.
- Texts were drafted by `deepseek/deepseek-v4.1-flash` through `tools/catalog-sources/generate.py --category quest_rules`, then every rule
  was checked by an independent reviewer for stage correctness, spoilers past the stage, audience (faction secrets stay in advanced texts) and lore.
- Guards: 12-word copy guard against the wiki text, journal entries and shipped catalogue; schema, stage and topic checks.

## Covered quests

### Main quest

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| War Never Changes | `MQ101` | 1 | 1000 |
| Out of Time | `MQ102` | 3 | 10, 20, 55 |
| Jewel of the Commonwealth | `MQ103` | 1 | 100 |
| Unlikely Valentine | `MQ104` | 1 | 210 |
| Getting a Clue | `MQ105` | 2 | 60, 1000 |
| Reunions | `MQ106` | 2 | 902, 2000 |
| Dangerous Minds | `MQ202` | 1 | 320 |
| Shattered (none: unmarked subquest of Dangerous Minds with no journal entry, so its stages are never admitted) | `MQ203` | 0 | - |
| The Glowing Sea | `MQ204` | 1 | 200 |
| Hunter/Hunted | `MQ205` | 1 | 100 |
| The Molecular Level | `MQ206` | 2 | 60, 1200 |
| Institutionalized | `MQ207` | 2 | 150, 180 |
| The Nuclear Option (Minutemen) | `MQ302Min` | 3 | 1400, 1600, 1900 |
| The Nuclear Option (Brotherhood of Steel) | `MQ302BoS` | 1 | 900 |
| The Nuclear Option (Railroad) | `MQ302RR` | 2 | 900, 1000 |
| The Sight | `MQ00MamaMurphy` | 2 | 700, 900 |

### Minutemen

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| When Freedom Calls | `Min00` | 2 | 80, 1000 |
| The First Step | `MinRecruit00` | 3 | 400, 450, 500 |
| Taking Independence | `Min02` | 2 | 500, 600 |
| Old Guns | `Min03` | 2 | 540, 920 |
| Defend The Castle | `MinDefendCastle` | 2 | 100, 200 |
| Inside Job | `Min207` | 1 | 200 |
| Form Ranks | `Min301` | 1 | 50 |
| With Our Powers Combined | `MinDestBoS` | 3 | 300, 500, 580 |
| Pinned | `MinVsInst` | 1 | 200 |
| Returning the Favor | `MinRecruit03` | 1 | 200 |

### Brotherhood of Steel

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Fire Support | `BoS100` | 2 | 40, 255 |
| Call to Arms | `BoS101` | 1 | 555 |
| Semper Invicta | `BoS200` | 2 | 200, 255 |
| Shadow of Steel | `BoS201` | 3 | 30, 150, 255 |
| Tour of Duty | `BoS201B` | 1 | 255 |
| Show No Mercy | `BoS202` | 2 | 100, 255 |
| The Lost Patrol | `BoSM01` | 1 | 200 |
| Duty or Dishonor | `BoSM02` | 1 | 430 |
| Blind Betrayal | `BoS302` | 3 | 110, 160, 255 |
| Tactical Thinking | `BoS302B` | 2 | 30, 255 |
| A Loose End | `BoSM04` | 1 | 255 |
| Spoils of War | `BoS303` | 1 | 255 |
| Ad Victoriam | `BoS304` | 3 | 50, 60, 70 |
| A New Dawn | `BoS305` | 1 | 255 |
| Leading by Example | `BoSR03` | 1 | 30 |
| Reveille | `BoS000` | 1 | 10 |
| Outside the Wire | `BoS204` | 2 | 200, 255 |

### Institute

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Synth Retention | `Inst301` | 3 | 600, 800 |
| Building a Better Crop | `InstM01` | 1 | 1400 |
| Plugging a Leak | `InstM02` | 1 | 2000 |
| A House Divided | `InstM03` | 2 | 200, 2000 |
| The Battle of Bunker Hill | `Inst302` | 1 | 200 |
| Mass Fusion | `InstMassFusion` | 1 | 300 |
| Mankind - Redefined | `Inst303` | 1 | 350 |
| Powering Up | `Inst305` | 2 | 80, 200 |
| End of the Line | `Inst306` | 1 | 200 |
| Airship Down | `Inst307` | 1 | 200 |
| Nuclear Family | `Inst308` | 1 | 200 |

### Railroad

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Road to Freedom | `RR101` | 1 | 1100 |
| Tradecraft | `RR102` | 1 | 800 |
| Underground Undercover | `RR201` | 3 | 300, 550, 1050 |
| Boston After Dark | `RRM01` | 1 | 700 |
| Memory Interrupted | `RRM02` | 2 | 400, 500 |
| Operation Ticonderoga | `RR301` | 2 | 300, 500 |
| Precipice of War | `RR302` | 2 | 600, 900 |
| Rockets' Red Glare | `RR303` | 1 | 1400 |
| Burning Cover | `RRAct3Lost` | 2 | 200, 400 |
| Butcher's Bill | `RRR01a` | 1 | 400 |
| Butcher's Bill 2 | `RRR01b` | 1 | 400 |
| Mercer Safehouse | `RRR04` | 1 | 400 |

### Automatron

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Mechanical Menace | `DLC01MQ01` | 2 | 2400, 3000 |
| A New Threat | `DLC01MQ02` | 1 | 3000 |
| Headhunting | `DLC01MQ04` | 1 | 255 |
| Restoring Order | `DLC01MQ05` | 1 | 1000 |

### Far Harbor

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Far From Home | `DLC03MQ01` | 1 | 500 |
| Walk in the Park | `DLC03MQ02` | 3 | 400, 500, 700 |
| Where You Belong | `DLC03MQ03` | 3 | 100, 1000 |
| Best Left Forgotten | `DLC03MQ04` | 2 | 150, 2000 |
| The Way Life Should Be | `DLC03MQ05` | 0 | - |
| Cleansing the Land | `DLC03MQ06` | 1 | 250 |
| Reformation | `DLC03MQ06a` | 1 | 300 |
| Close to Home | `DLC03MQPostQuest` | 1 | 500 |
| The Arrival | `DLC03AcadiaM01` | 1 | 600 |
| Hunting the Hunter | `DLC03AcadiaM02` | 2 | 500 |
| Forbidden Knowledge | `DLC03Acadia_Institute` | 1 | 500 |
| Search and Destroy | `DLC03Acadia_BoS` | 1 | 500 |
| Visions in the Fog | `DLC03AtomM01` | 2 | 100, 150 |
| The Heretic | `DLC03AtomM02` | 2 | 550, 700 |
| The Trial of Brother Devin | `DLC03CoA_FFNucleus01` | 1 | 200 |
| Rite of Passage | `DLC03FarHarborM01` | 1 | 500 |
| The Hold Out | `DLC03FarHarborS01` | 2 | 300, 500 |
| Turn Back the Fog | `DLC03FarHarborS02` | 2 | 200, 400 |
| The Great Hunt | `DLC03FarHarborS03` | 1 | 600 |
| The Changing Tide | `DLC03FarHarborM03` | 1 | 1100 |
| Blood Tide | `DLC03FarHarborFF01` | 3 | 110, 210, 310 |
| Brain Dead | `DLC03_V118_Quest` | 2 | 390, 1000 |
| Living on the Edge | `DLC03FarHarborM02` | 1 | 700 |
| Hull Breach | `DLC03FarHarborFF03a` | 2 | 250, 300 |
| Hull Breach 2 | `DLC03FarHarborFF03b` | 1 | 300 |
| Hull Breach 3 | `DLC03FarHarborFF03c` | 1 | 300 |
| Data Recovery | `DLC03AcadiaM03` | 1 | 400 |
| The Price of Memory | `DLC03AcadiaM04` | 2 | 500, 700 |
| Witch Hunt | `DLC03CoA_FFNucleus02` | 3 | 300, 310, 320 |
| Ablutions | `DLC03CoA_FFNucleus03` | 1 | 40 |

### Nuka-World

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| All Aboard | `DLC04MQ00` | 1 | 1000 |
| Taken For A Ride | `DLC04MQ01` | 1 | 1000 |
| An Ambitious Plan | `DLC04MQ02` | 1 | 1000 |
| The Grand Tour | `DLC04MQ03` | 1 | 655 |
| Home Sweet Home | `DLC04MQ04` | 1 | 1000 |
| Power Play | `DLC04MQ05` | 2 | 120, 255 |
| Open Season | `DLC04RaiderKickout` | 2 | 100, 255 |
| Cappy in a Haystack | `DLC04MS01` | 2 | 80, 1000 |
| Trip to the Stars | `DLC04MS02` | 2 | 700, 900 |
| Star Control | `DLC04GZMainQuest` | 3 | 35, 80, 1500 |
| A Magical Kingdom | `DLC04_KiddieKingdomMain` | 3 | 200, 210, 2000 |
| A World of Refreshment | `DLC04_BottlingPlantMAIN` | 1 | 2000 |
| Safari Adventure | `DLC04SafariAdventureQuest` | 3 | 175, 1000, 2000 |
| High Noon at the Gulch | `DLC04DryRockGulch` | 2 | 110, 2000 |
| Cleaning House | `DLC04MQ05Cleanup` | 1 | 500 |

### Vault-Tec Workshop

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Vault-Tec Calling | `DLC06MQ01` | 1 | 150 |
| Better Living Underground | `DLC06MQ02` | 1 | 600 |
| A Model Citizen | `DLC06MQ03` | 2 | 400, 700 |
| Explore Vault 88 | `DLC06MQ04` | 1 | 500 |
| Power to the People | `DLC06E01` | 1 | 1100 |
| The Watering Hole | `DLC06E02` | 1 | 900 |
| Vision of the Future | `DLC06E03` | 1 | 700 |
| Lady Luck | `DLC06E04` | 1 | 600 |

### Companion quests

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Emergent Behavior | `COMCurieQuest` | 1 | 600 |
| Benign Intervention | `COMCaitQuest` | 1 | 255 |
| Long Road Ahead | `COMMacCreadyQuest` | 2 | 120, 255 |
| Long Time Coming | `MS07c` | 2 | 250, 600 |
| Story of the Century | `FFDiamondCity07` | 1 | 100 |

### Side quests

| Quest | Editor ID | Rules | Stages |
|---|---|---|---|
| Here There Be Monsters | `MS02` | 1 | 950 |
| The Silver Shroud | `MS04` | 3 | 400, 700, 1400 |
| The Devil's Due | `MS05B` | 2 | 400, 500 |
| The Secret of Cabot House | `MS09` | 1 | 2000 |
| Last Voyage of the U.S.S. Constitution | `MS11` | 3 | 100, 900, 960 |
| Diamond City Blues | `MS13` | 2 | 830, 900 |
| Confidence Man | `MS14` | 1 | 200 |
| The Big Dig | `MS16` | 3 | 215, 240, 250 |
| Human Error | `MS17` | 2 | 700, 740 |
| Hole in the Wall | `MS19` | 2 | 1000 |
| Vault 81 | `V81_00_Intro` | 1 | 1000 |
| Pickman's Gift | `DN101` | 2 | 100, 150 |
| Out of the Fire | `DN121` | 1 | 455 |
| Mystery Meat | `DN079` | 2 | 510, 900 |
| Troubled Waters | `DN151` | 1 | 200 |
| Trouble Brewin' | `DialogueGoodneighborRufus` | 1 | 507 |
| In Sheep's Clothing | `FFDiamondCity10` | 1 | 500 |
| The Disappearing Act | `MS07a` | 1 | 200 |
| The Combat Zone | `CZ` | 1 | 550 |
| Kid in a Fridge | `MS01` | 2 | 500, 1300 |
| The Gilded Grasshopper | `MS07b` | 1 | 40 |
| Emogene Takes a Lover | `MS09Mission02` | 1 | 100 |
| The Marowski Heist | `MS13FindPhoto` | 1 | 510 |
| Curtain Call | `MS10b` | 2 | 950, 1000 |
| Here Kitty, Kitty | `V81_01` | 1 | 200 |
| Dependency | `V81_03` | 2 | 500, 1100 |
| Short Stories (none: a small favor for a class, no lasting change) | `V81_04` | 0 | - |
| Order Up | `DialogueDrumlinDiner` | 3 | 1000, 2000, 3000 |
| Pull the Plug | `DN138` | 2 | 1000, 1500 |
| Public Knowledge | `FFGoodneighbor02` | 1 | 100 |
| The Memory Den (none: a personal errand, no news others would hear) | `FFGoodneighbor01` | 0 | - |

## Deliberately not covered

| Group | Reason |
|---|---|
| Random encounters (284 records) | Ambient scenes that reuse their stages; no lasting world change. |
| Radiant and repeatable jobs (Minutemen settlement calls, Brotherhood and Institute radiant quests, Railroad Jackpot/Weathervane/Lost Soul and similar, Nuka-World raids and radiant quests, Far Harbor workshop radiants) | Repeat their stages per job, so a stage set once is not one event; no lasting world-knowledge change. |
| Dialogue, handler, tracking, controller and change-location quests | System quests with no journal story (for example `MQ302`, `DLC04MasterQuest`, `DLC03MQ06_NukeHandling`). |
| Companion dialogue and affinity quests (`COM*`, interaction scenes) | Relationship tracking, not world events; companion personal quests are covered above. |
| Dungeon quests and minor side quests not listed above | Local clear-outs and errands; Gameplay World Knowledge already records cleared locations. K15 also checked Safe Passage, Precious Medals, Overseer's Most Wanted, Detective Case Files, Special Delivery, Vault 75, Vault 114, Gun Run, Giddyup 'n Go, Cambridge Polymer Labs, Atom Cats, Quality Assurance, East Boston Preparatory School, the small Goodneighbor and Diamond City errands, Brother Against Brother, Tough Times and Banished from the Institute: their wiki pages have no stage table, or no listed stage matched the game record, so no stage could be confirmed. |
| Diamond City and Goodneighbor errands not listed above | Minor favors with no change worth an article append. |
| Cut content (`MQ201` The Enemy of My Enemy) | Not in the shipped game. |
| Contraptions and Wasteland Workshop | No story quests with world consequences. Vault-Tec Workshop's Vault 88 quests are covered above. |

## Known limits

- Appends are merged at retrieval (`QuestStageUpdates`, see [QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md#quest-stage-rules-world-updates)).
  A rule fires only on its exact stage: a stage the journal skipped between two reads (VR, which sends no quest events) is never seen.
- Appends target only articles shipped today; topics added later (K3, K4, K7, K14) can take rules in a later pass.
- The Marowski Heist keeps only the public outcome (Latimer's death): the robbers' names and the payoffs have no article whose insider audience is that small.
- Stages of a quest the journal never shows are not admitted by ingress, so a rule on such a stage would not fire.
