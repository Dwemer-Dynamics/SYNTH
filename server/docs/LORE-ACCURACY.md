# Everyday Fallout lore and pronunciation

The catalog contains 1310 articles: 750 topic articles and 560 NPC person articles (193 for biography templates, 367 bound to NPC records)
(see `managers/WorldKnowledgeManager/README.md`). Among the first 125 topic articles, twenty new topics and one farming correction
cover tatos, mutfruit, razorgrain, tarberries, familiar foods, bottle caps, chems,
American consumer culture and common vocabulary. The other 104 articles retain
their authored text. Sources, interpretation and uncertainty remain in the JSONL
attribution records, outside dialogue prose. This is selected coverage.
Content migration `20261008003` installs this catalog on existing source upgrades;
its factory-only test import preserves complete existing NPC sheets.

## Knowledge in ordinary dialogue

Eligible requests with World Knowledge enabled receive the effective
`wasteland_vocabulary` article's basic text as one bounded reference, in addition
to topic-specific retrieval. It explains that tatos combine tomato/potato traits,
caps are money, common chems have distinct effects, Rad-X differs from RadAway,
and familiar consumer imagery does not give every character the same slang.
The reference is capped at 2,000 UTF-8 bytes and never grants its advanced tier.
Custom overrides, disabled articles and access restrictions are honored. A known
prewar identity or prewar-only tags deny the postwar baseline. The global/profile
World Knowledge switch also controls this reference, including boolean false.

Definition questions such as “What is a tato?” and “What does Jet do?” now count
as explicit knowledge requests. Unique short terms can resolve to actual catalog
entities; ambiguous ordinary references still retain their existing protection.
Tomato/tomatoes are not aliases for tato and are never globally replaced. Basic
recognition is public postwar knowledge; farming, medicine, trade and historical
expertise remain scoped. Neutral prewar products have explicit prewar basic access
only where sourced. Jet origins and Addictol's uncertain prewar dating are withheld.
No inventory, current treatment, player experience or quest result is manufactured.

## Spoken pronunciation

Explicit database setup runs the migrations, then fills in missing built-ins.
The fresh SQL seeds the two radroach forms. The full setup list also serves
as the fallback when the dictionary table is unavailable.

| Written | Spoken |
| --- | --- |
| Dogmeat | Dog Meat |
| Goodneighbor | Good Neighbor |
| Mr. Handy | Mister Handy |
| Pip-Boy | Pip Boy |
| radroach | rad roach |
| radroaches | rad roaches |

Reading the dictionary never reseeds it. Setup preserves existing built-in
toggles. A matching disabled, unscoped custom rule starts a missing built-in
disabled. Enabled custom rules take precedence.

The native chat path in `MemoryManager/Native/chat_memory.php` applies
whole-term replacements before computing the audio cache key. Subtitles and
history keep the written spelling. The separate profile speech path does
not explicitly apply this dictionary.

Confirm pronunciation by listening to the resulting audio. Tato and mutfruit
overrides remain pending an observed problem and a reference recording.
Optional emotional delivery remains a separate opt-in roadmap item.

## Return checks

Ask a postwar NPC about tatos versus tomatoes, paying in caps, Jet/Psycho/Buffout/
Mentats, and Rad-X versus RadAway. A nonexpert may recognize basics without claiming
medical practice or current stock. Check a robot and a DLC NPC as well. Known 2077
actors must not receive mutated crop/cap-currency facts. American imagery should
preserve each speaker's own speech style.

Have the selected voice say radroach/radroaches in an ordinary response. Confirm
short-a “rad”, canonical subtitles and a newly generated audio key. Test a custom
rule and the built-in disable toggle. Provider/voice-specific audible behavior
requires a paired game capture; backend tests do not establish it.
