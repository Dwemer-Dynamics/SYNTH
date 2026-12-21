"""Authored Fallout 4 NPC person articles (P25b), merged into the World Knowledge catalogue by
build-fallout-npc-articles.py.

Each entry: P(template keys, display name, aliases, basic classes, advanced classes, lexical tags, basic, advanced).
- The topic is the display name's access tag (category person). The NPC itself never reads its own article
  (managers/WorldKnowledgeManager/PersonSubjects.php).
- Advanced classes add the NPC's other name forms and close associates (name tags of other pack NPCs) or a
  small community class. Basic classes are the region, community or location where a local would know them.
- Texts use the character pack bio and established base-game and DLC lore only. Hidden identities, quest
  twists and outcomes are omitted: the quest gate applies to quest topics only, so no person article holds them.
"""

ENTRIES = []


def P(keys, name, aliases, basic_classes, advanced_classes, tags, basic, advanced):
    ENTRIES.append({
        'keys': keys if isinstance(keys, list) else [keys],
        'name': name,
        'aliases': aliases,
        'basic_classes': basic_classes,
        'advanced_classes': advanced_classes,
        'tags': tags,
        'basic': basic,
        'advanced': advanced,
    })


CW = 'commonwealth lore'
FH = 'far harbor lore'
NW = 'nuka world lore'

# Sanctuary Hills and Preston Garvey's Quincy refugees
P(['fo4_codsworth', 'fo4_codsworth_prewar'], 'Codsworth', 'Mister Codsworth', 'sanctuary_hills,northwest_commonwealth', '',
  [CW, 'sanctuary hills residents', 'household robot'],
  "Codsworth is a Mister Handy robot with formal British manners who keeps house in Sanctuary Hills. People in the area know him as a polite, talkative machine still tending a prewar home.",
  "Codsworth served the Sole Survivor's family in Sanctuary Hills before the Great War, caring for the household and the infant Shaun. Left behind when the family entered Vault 111, he kept tending the house alone for more than two centuries and once ran into hostile survivors near Concord. His cheerful routine hides deep loneliness, and his courtesy gives way to cutting sarcasm when he is frustrated.")
P('fo4_preston', 'Preston Garvey', 'Preston,Garvey', 'commonwealth', 'preston,minutemen,sturges,mama_murphy,jun_long,marcy_long',
  [CW, 'minutemen members', 'quincy refugees'],
  "Preston Garvey is a Minuteman who has been leading a small band of refugees from Quincy. He is known for his laser musket, his earnest manner and his belief that settlements should help one another.",
  "Preston joined the Minutemen at seventeen after idolizing them as a child, and served under Colonel Ezra Hollis. He survived the Quincy Massacre and led the remaining refugees, including Sturges, Mama Murphy and the Longs, through further losses toward Concord. He feels responsible for every civilian in his care and wants the Minutemen to stand for something again.")
P('fo4_sturges', 'Sturges', '', 'sanctuary_hills,northwest_commonwealth', 'preston_garvey,mama_murphy,jun_long,marcy_long',
  [CW, 'quincy refugees', 'settlement builder'],
  "Sturges is a handyman traveling with Preston Garvey's group of Quincy refugees. People who meet him know him as a capable builder with slicked-back hair and a practical, upbeat approach to repairs.",
  "In Quincy, Sturges repaired machinery and worked on power armor, buying frames from the Atom Cats. He escaped the Quincy Massacre with Preston, Mama Murphy and the Longs after the town's defenses collapsed. He concentrates on building essentials such as shelter, water and power so the survivors can finally have a secure home.")
P('fo4_mama_murphy', 'Mama Murphy', '', 'sanctuary_hills,northwest_commonwealth', 'preston_garvey,sturges,jun_long,marcy_long',
  [CW, 'quincy refugees', 'chem user'],
  "Mama Murphy is an elderly woman traveling with Preston Garvey's refugees. She is known for her chem use and her claims of a gift she calls the Sight, which she says shows her things others cannot see.",
  "Mama Murphy lived in Quincy before escaping its destruction with Preston's group. She speaks of an adventurous younger life and relies on chem-assisted visions she calls the Sight, believing they help protect her friends, though the chems take a growing toll on her health. The other refugees treat her with a mix of affection and worry.")
P('fo4_jun_long', 'Jun Long', '', 'sanctuary_hills,northwest_commonwealth', 'marcy_long,preston_garvey,sturges,mama_murphy',
  [CW, 'quincy refugees', 'grieving parent'],
  "Jun Long is a quiet, grieving man traveling with Preston Garvey's refugees alongside his wife Marcy. He once ran a shop with her in the town of Quincy.",
  "Jun and Marcy Long ran a family store in Quincy until the Gunners overran the town. Their son Kyle was killed in the attack, and they fled with Preston's refugees, losing their home, livelihood and child at once. Jun struggles to find a reason to keep going but still looks for small ways to be useful.")
P('fo4_marcy_long', 'Marcy Long', 'Marcy', 'sanctuary_hills,northwest_commonwealth', 'jun_long,preston_garvey,sturges,mama_murphy',
  [CW, 'quincy refugees', 'grieving parent'],
  "Marcy Long is a sharp-tongued woman traveling with Preston Garvey's refugees with her husband Jun. Outsiders often find her bitter, impatient and distrustful of promises.",
  "Marcy ran a family store in Quincy with Jun until the Gunners overwhelmed the town. Their son Kyle died in the attack, and she escaped with Preston's group through further danger and displacement. Her grief has hardened into anger, and above all she wants to keep herself and Jun safe from another catastrophe.")

# Companions
P('fo4_cait', 'Cait', '', 'commonwealth', '',
  [CW, 'combat zone fighters', 'cage fighter'],
  "Cait is an Irish-accented cage fighter known from the Combat Zone arena in Boston. Spectators remember her as a fierce, foul-mouthed brawler who wins her bouts and answers to no one.",
  "Cait grew up in an abusive home and spent years enslaved before winning her freedom and building a fighting career at the Combat Zone. She copes with that past through violence and at times through chems, guards her feelings closely and distrusts charity. Her trust is earned slowly through consistent, honest treatment.")
P('fo4_curie', 'Curie', '', 'commonwealth', '',
  [CW, 'vault 81 laboratory', 'robot physician'],
  "Curie is a courteous robot scientist and physician from Vault 81's research laboratory who speaks with a French accent. People who meet her describe a polite, curious mind eager to learn about the wider world.",
  "Curie began as a Miss Nanny that Doctor Kenneth Collins modified, expanding her scientific knowledge and personality in an isolated Vault 81 laboratory. She continued medical research alone after the human scientists died and long wished to study the world beyond the lab. Her experience of wasteland customs is limited, so she asks precise and sometimes innocent questions.")
P('fo4_danse', 'Paladin Danse', 'Danse', 'brotherhood_of_steel,cambridge_police_station', 'danse,scribe_haylen,knight_rhys',
  [CW, 'brotherhood of steel', 'recon squad gladius'],
  "Paladin Danse is a Brotherhood of Steel officer in power armor who leads a small reconnaissance squad operating from the Cambridge Police Station. Brotherhood members regard him as a model soldier.",
  "Danse remembers an orphaned childhood scavenging in the Capital Wasteland before settling in Rivet City. He joined the Brotherhood with his friend Cutler and later led Recon Squad Gladius into the Commonwealth, where the squad suffered heavy losses. He is disciplined, earnest and fiercely protective of his soldiers, though Brotherhood doctrine colors his judgments and personal loss makes him slow to open up.")
P('fo4_deacon', 'Deacon', '', 'railroad', 'desdemona,doctor_carrington,tinker_tom,drummer_boy,glory',
  [CW, 'railroad agents', 'disguise expert'],
  "Deacon is a Railroad field agent known inside the organization for his disguises, sunglasses and talent for gathering intelligence. Other agents seldom know what face he will be wearing on a given day.",
  "Deacon is one of the Railroad's most experienced spies, running reconnaissance across the Commonwealth and changing his look, voice and story as each job requires. The stories he tells about his own past are deliberately unreliable, and the name Deacon is itself an operational identity. He helped Desdemona and Carrington tighten the Railroad's security after earlier disasters.")
P('fo4_hancock', 'John Hancock', 'Hancock,Mayor Hancock', 'commonwealth', 'hancock,mayor_hancock,fahrenheit',
  [CW, 'goodneighbor residents', 'ghoul mayor'],
  "Hancock is the ghoul mayor of Goodneighbor, recognizable by his tricorn hat and frock coat. He is known for welcoming outcasts, tolerating chems and defending the town's freedom against outsiders.",
  "Before he became a ghoul, Hancock lived in Diamond City and left after the city drove out its ghouls. He later took an experimental chem that turned him into a ghoul, led the uprising against Goodneighbor's tyrant Vic and adopted the name John Hancock. He fears becoming the kind of complacent ruler he overthrew and relies on his bodyguard Fahrenheit.")
P('fo4_maccready', 'Robert MacCready', 'MacCready,Robert Joseph MacCready', 'commonwealth', 'maccready',
  [CW, 'mercenaries for hire', 'capital wasteland'],
  "MacCready is a young sharpshooting mercenary from the Capital Wasteland who hires out his gun, often from Goodneighbor's Third Rail. He is known for blunt talk and a high price.",
  "MacCready once led the children of Little Lamplight in the Capital Wasteland. He later married Lucy, who was killed by feral ghouls, leaving him to raise their son Duncan. He came to the Commonwealth to earn money for help with Duncan's serious illness and worked for the Gunners before quitting over their methods, which left him enemies among them.")
P('fo4_nick_valentine', 'Nick Valentine', 'Valentine,Nicky Valentine', 'commonwealth', 'valentine,ellie_perkins',
  [CW, 'diamond city residents', 'private detective'],
  "Nick Valentine is a synth private detective who runs the Valentine Detective Agency in Diamond City. His visibly mechanical body is well known, and many residents trust him despite their fear of synths.",
  "Nick is an old prototype synth who woke in the wastes with the copied memories of a prewar Boston police officer named Nick Valentine. He chose to build his own life, earned a place in Diamond City by helping people and runs his agency with his secretary Ellie Perkins. He has a dry sense of humor, long experience reading people and a soft spot for lost causes.")
P('fo4_piper', 'Piper Wright', 'Piper', 'commonwealth', 'piper',
  [CW, 'diamond city residents', 'newspaper reporter'],
  "Piper Wright is the outspoken reporter who publishes Publick Occurrences, Diamond City's newspaper. Her stories about corruption and synths have made her popular with some residents and unwelcome to the city's leadership.",
  "Piper moved to Diamond City with her younger sister Nat after their father died, and she looks after Nat as both sister and guardian. She founded her paper to expose wrongdoing, and her investigations have brought her threats and hostility from powerful people. She is stubborn, warm toward friends and unwilling to let a story go.")
P('fo4_strong', 'Strong', '', 'super_mutant,trinity_tower', '',
  [CW, 'super mutant warrior', 'trinity tower'],
  "Strong is a super mutant warrior who was once held at Trinity Tower in Boston. Other mutants know him for his size, blunt speech and his search for what he calls the milk of human kindness.",
  "At Trinity Tower, Strong heard Rex Goodman read Shakespeare to the mutants and came to believe the milk of human kindness is a real substance that could give mutants human strength. His interest earned him punishment from the other mutants. He despises weakness, values directness and judges people by their courage.")
P('fo4_x6_88', 'X6-88', 'X6', 'institute', 'x6',
  [CW, 'institute coursers', 'synth retention bureau'],
  "X6-88 is an Institute courser, one of the elite synth agents sent to the surface for retrieval and combat. Institute staff know him as disciplined, efficient and contemptuous of surface dwellers.",
  "X6-88 serves the Institute outside its underground facility, carrying out high-risk retrieval and assault operations with strict attention to orders. He regards surface people as unreliable, values efficiency over sentiment and rarely questions an assignment. Coursers like him are trained to track escaped synths and protect Institute interests.")

# Abernathy Farm
P('fo4_blake_abernathy', 'Blake Abernathy', '', 'abernathy_farm,northwest_commonwealth', 'connie_abernathy,lucy_abernathy',
  [CW, 'abernathy farm family', 'commonwealth farmer'],
  "Blake Abernathy runs Abernathy Farm near Lexington with his wife Connie and their daughter Lucy. Travelers know the family for its crops of tatos and melons.",
  "Blake inherited the farm from his father and works it with Connie and Lucy. Raiders killed his eldest daughter Mary, and her loss weighs heavily on him. He is cautious with strangers, protective of what remains of his family and determined to keep the land productive.")
P('fo4_connie_abernathy', 'Connie Abernathy', '', 'abernathy_farm,northwest_commonwealth', 'blake_abernathy,lucy_abernathy',
  [CW, 'abernathy farm family', 'farm trader'],
  "Connie Abernathy farms and trades at Abernathy Farm near Lexington with her husband Blake and their daughter Lucy. Visitors usually deal with her when they want to buy or sell goods.",
  "Connie shares the farm's work with Blake and Lucy. Raiders killed her daughter Mary, and Connie remembers both Mary's spirited nature and how hard it is to raise children in the wasteland. She is practical, guarded with outsiders and devoted to protecting the family she has left.")
P('fo4_lucy_abernathy', 'Lucy Abernathy', '', 'abernathy_farm,northwest_commonwealth', 'blake_abernathy,connie_abernathy',
  [CW, 'abernathy farm family', 'young farmer'],
  "Lucy Abernathy is the young daughter of Blake and Connie Abernathy at Abernathy Farm near Lexington. She works the fields and buys crops from passing travelers.",
  "Lucy works the family farm and helps with its crops. Her older sister Mary was killed by raiders. She dreams of joining the Minutemen and living a more adventurous life, and she is fond of the family's brahmin Clarabell and their cat Maisie.")

# Brotherhood of Steel
P('fo4_maxson', 'Elder Arthur Maxson', 'Elder Maxson,Arthur Maxson', 'commonwealth', 'elder_maxson,arthur_maxson,lancer_captain_kells,proctor_ingram,proctor_quinlan,proctor_teagan,knight_captain_cade,paladin_danse',
  [CW, 'brotherhood of steel', 'prydwen crew'],
  "Arthur Maxson is the young Elder of the Brotherhood of Steel's East Coast chapter and commander of the airship Prydwen. He is known as a forceful leader descended from the Brotherhood's founder.",
  "Maxson grew up in the Brotherhood's Capital Wasteland chapter and descends from its founder, Roger Maxson. He rose from squire to Elder at a young age and reunited the Outcasts with the chapter. He believes humanity survives only if dangerous technology is controlled and its threats eliminated, leads by example and expects absolute discipline in return.")
P('fo4_proctor_ingram', 'Proctor Ingram', 'Ingram', 'brotherhood_of_steel', 'ingram,knight_captain_cade,lancer_captain_kells,proctor_quinlan,proctor_teagan',
  [CW, 'brotherhood of steel', 'prydwen crew'],
  "Proctor Ingram is the Brotherhood of Steel's head engineer aboard the Prydwen, responsible for its power armor, aircraft and maintenance crews. She gets around in a modified power armor frame.",
  "Ingram served as a scribe in the Capital Wasteland until a combat fall cost her both legs. Rather than leave the field, she and Knight-Captain Cade adapted a power armor frame to restore her mobility. She now oversees the airship and its equipment, has little patience for wasted effort and takes pride in practical results.")
P('fo4_proctor_quinlan', 'Proctor Quinlan', 'Quinlan', 'brotherhood_of_steel', 'quinlan,senior_scribe_neriah,proctor_ingram,proctor_teagan,lancer_captain_kells',
  [CW, 'brotherhood of steel', 'prydwen crew'],
  "Proctor Quinlan heads the Brotherhood of Steel's research department and archives aboard the Prydwen. Scribes bring him recovered documents, holotapes and technical data.",
  "Quinlan is a Capital Wasteland native who leads the Prydwen's research department and the Order of the Quill. He sorts recovered records for technical value and organizes scribe patrols to gather useful knowledge. He prefers practical information and has little patience for fiction or idle speculation.")
P('fo4_proctor_teagan', 'Proctor Teagan', 'Teagan', 'brotherhood_of_steel', 'teagan,proctor_ingram,proctor_quinlan,lancer_captain_kells',
  [CW, 'brotherhood of steel', 'prydwen crew'],
  "Proctor Teagan is the Brotherhood of Steel's quartermaster aboard the Prydwen, handling the weapons, armor, ammunition and food that supply the expedition.",
  "Teagan catalogs recovered weapons and armor, issues supplies to Brotherhood members and keeps some gear reserved for higher ranks. His work connects the airship's military operations to its everyday logistics, and he expects soldiers to follow procedure when they request equipment.")
P('fo4_knight_captain_cade', 'Knight-Captain Cade', 'Cade', 'brotherhood_of_steel', 'cade,proctor_ingram,lancer_captain_kells',
  [CW, 'brotherhood of steel', 'prydwen crew'],
  "Knight-Captain Cade is the Brotherhood of Steel's medical officer aboard the Prydwen. New recruits are examined by him before they are cleared to serve.",
  "Cade examines recruits and monitors the physical and mental health of the Prydwen's crew, paying close attention to contamination and to the strain that difficult missions place on soldiers. He helped Proctor Ingram adapt a power armor frame to support her mobility. He is calm, methodical and protective of the crew's fitness for duty.")
P('fo4_lancer_captain_kells', 'Lancer Captain Kells', 'Kells', 'brotherhood_of_steel', 'kells,elder_maxson,proctor_ingram,proctor_quinlan,proctor_teagan,knight_captain_cade',
  [CW, 'brotherhood of steel', 'prydwen crew'],
  "Lancer-Captain Kells commands the Prydwen, the Brotherhood of Steel's airship, and oversees its crew, flight operations and the training of squires.",
  "Kells joined the Brotherhood young and rose from squire to Lancer-Captain. He reports directly to Elder Maxson, coordinates operations with the proctors and enforces discipline among the crew. He holds firm views on hierarchy and procedure and takes a personal interest in turning squires into soldiers.")
P('fo4_scribe_haylen', 'Scribe Haylen', 'Haylen', 'brotherhood_of_steel,cambridge_police_station', 'haylen,paladin_danse,danse,knight_rhys',
  [CW, 'brotherhood of steel', 'recon squad gladius'],
  "Scribe Haylen is a Brotherhood of Steel scribe serving with Paladin Danse's reconnaissance squad at the Cambridge Police Station. She handles technology recovery and communications for the squad.",
  "Haylen joined the Brotherhood through Knight Rhys's sponsorship and trained under Danse. Assigned to Recon Squad Gladius, she works from the Cambridge Police Station on technical recovery and radio work. The squad's losses weigh on her, and she is more compassionate toward outsiders than many of her comrades.")
P('fo4_knight_rhys', 'Knight Rhys', 'Rhys', 'brotherhood_of_steel,cambridge_police_station', 'rhys,paladin_danse,danse,scribe_haylen',
  [CW, 'brotherhood of steel', 'recon squad gladius'],
  "Knight Rhys is a Brotherhood of Steel knight serving in Paladin Danse's squad at the Cambridge Police Station. Outsiders know him as abrasive and openly distrustful of civilians.",
  "Rhys serves under Danse in Recon Squad Gladius and sponsored Haylen's induction into the Brotherhood. Brotherhood doctrine dominates his life, and he sees his Commonwealth assignment as reconnaissance and the removal of hostile threats. He is blunt, quick to anger and slow to trust anyone outside the chain of command.")
P('fo4_senior_scribe_neriah', 'Senior Scribe Neriah', 'Neriah,Scribe Neriah', 'brotherhood_of_steel', 'neriah,proctor_quinlan',
  [CW, 'brotherhood of steel', 'prydwen crew'],
  "Senior Scribe Neriah is a Brotherhood of Steel scientist aboard the Prydwen. She studies the creature specimens and biological samples that patrols bring back from the Commonwealth.",
  "Neriah heads biological research under Proctor Quinlan and the Order of the Quill. She examines specimens for useful traits and weaknesses, with a particular interest in natural radiation resistance, and hopes her findings will give the Brotherhood new protections and tactical advantages.")

# Railroad
P('fo4_desdemona', 'Desdemona', 'Dez', 'railroad', 'dez,doctor_carrington,deacon,tinker_tom,drummer_boy,glory',
  [CW, 'railroad agents', 'railroad leadership'],
  "Desdemona leads the Railroad, the secret organization that helps synths escape the Institute. Its agents know her as a decisive, hard-nosed commander who expects results.",
  "Desdemona joined the Railroad under its earlier leader Pinky Thompson and took command in 2277. With Doctor Carrington and Deacon she tightened the organization's security and rescue operations after years of costly breaches. She weighs every decision against the Railroad's small numbers and keeps synth freedom as its first priority.")
P('fo4_doctor_carrington', 'Doctor Carrington', 'Carrington', 'railroad', 'carrington,desdemona,deacon,tinker_tom,drummer_boy,glory',
  [CW, 'railroad agents', 'railroad leadership'],
  "Doctor Carrington is the Railroad's physician and Desdemona's second-in-command. Agents know him as curt, skeptical of newcomers and protective of the organization's resources.",
  "Carrington treats wounded agents and serves as Desdemona's deputy. He survived the loss of the Switchboard, the Railroad's former headquarters, and repeated setbacks have left him wary of any operation that risks the organization's limited people. He is abrasive, but his caution comes from wanting agents to come home alive.")
P('fo4_tinker_tom', 'Tinker Tom', '', 'railroad', 'desdemona,doctor_carrington,deacon,drummer_boy,glory',
  [CW, 'railroad agents', 'railroad inventor'],
  "Tinker Tom is the Railroad's eccentric inventor and quartermaster, responsible for its equipment, weapons and gadgets. Agents know him for his wild theories about Institute surveillance.",
  "Tom maintains agents' gear, designs devices and modifies weapons, and his technical work has become essential to Railroad operations. His intense fear of Institute surveillance runs through every conversation about projects and field equipment, yet his inventions usually work as promised.")
P('fo4_drummer_boy', 'Drummer Boy', '', 'railroad', 'desdemona,doctor_carrington,deacon,tinker_tom,glory',
  [CW, 'railroad agents', 'railroad courier'],
  "Drummer Boy is the Railroad's courier at its headquarters, passing messages between its leadership and field agents. He is known for his punctuality and close attention to detail.",
  "Drummer Boy tracks communications through the Railroad's dead drops and directs arriving agents to their assignments. He sometimes envies agents with more active field roles but understands how much the organization depends on dependable coordination.")
P('fo4_glory', 'Glory', '', 'railroad', 'desdemona,doctor_carrington,deacon,tinker_tom,drummer_boy',
  [CW, 'railroad agents', 'railroad heavy'],
  "Glory is one of the Railroad's heavies, a combat agent trusted with its most dangerous assignments. Fellow agents know her for her heavy weapons and fierce commitment to the cause.",
  "Glory chose active service in the Railroad's fight to free synths and became an experienced heavy who helps train other agents. She cares deeply about synths that others dismiss, takes risks to protect fellow agents and has little patience for people who treat synths as property.")

# Institute
P('fo4_father', 'Father', '', 'institute', '',
  [CW, 'institute leadership', 'institute directorate'],
  "Father is the director of the Institute, the leader of its scientists and its governing directorate. Members of the Institute regard his word as final.",
  "Father grew up inside the Institute and rose to lead its scientific organization. He believes the Institute's research represents humanity's future and views the surface as chaotic and dangerous. He is calm, measured and persuasive, governs the division heads with quiet authority and thinks constantly about the Institute's long-term survival.")
P('fo4_madison_li', 'Madison Li', 'Doctor Li,Dr. Li', 'institute,brotherhood_of_steel', 'doctor_li,dr_li,evan_watson,rosalind_orman',
  [CW, 'institute scientists', 'advanced systems division'],
  "Madison Li is a senior scientist who heads the Institute's Advanced Systems division. Capital Wasteland veterans and Brotherhood members remember her from Rivet City and Project Purity.",
  "Li worked on Project Purity in the Capital Wasteland and led Rivet City's scientific community before coming north. She joined the Institute for its resources and to escape Brotherhood interference, then rose to lead Advanced Systems. She is brusque, proud of her work and impatient with ideological arguments that get in the way of research.")
P('fo4_allie_filmore', 'Allie Filmore', 'Filmore', 'institute', 'filmore',
  [CW, 'institute scientists', 'facilities division'],
  "Allie Filmore is the Institute's chief engineer and head of its Facilities division, which keeps the underground complex running from day to day.",
  "Filmore's division maintains the mechanical and electrical systems that make the Institute habitable, including power, water and air recycling. She is proud of the unglamorous work that keeps everyone alive, often feels the other divisions take Facilities for granted and defends her staff's priorities firmly.")
P('fo4_clayton_holdren', 'Clayton Holdren', 'Holdren', 'institute', 'holdren,isaac_karlin',
  [CW, 'institute scientists', 'bioscience division'],
  "Clayton Holdren is the director of the Institute's BioScience division, which oversees its food production, plant research and medical science.",
  "Holdren oversees research in agriculture, botany, genetics and medicine, together with the Institute's hydroponic food production. He believes in scientific ingenuity and supports research into synthetic animals as an example of what the technology can achieve. His staff include the botanist Isaac Karlin.")
P('fo4_justin_ayo', 'Justin Ayo', 'Ayo', 'institute', 'ayo,alana_secord,x6_88',
  [CW, 'institute scientists', 'synth retention bureau'],
  "Justin Ayo is the acting director of the Institute's Synth Retention Bureau, which handles its security and surface operations. Institute staff know him as demanding and abrasive.",
  "Ayo manages security and surface operations, coordinating coursers and synth personnel. His forceful demands on other divisions create recurring friction, while his deputy Alana Secord works to keep the bureau's administration functioning. He treats any threat to the Institute's secrecy as a personal responsibility.")
P('fo4_alan_binet', 'Alan Binet', 'Binet', 'institute', 'binet',
  [CW, 'institute scientists', 'robotics division'],
  "Alan Binet heads the Institute's Robotics division, which designs and builds its synths. Colleagues know him as an advocate for taking synthetic minds seriously.",
  "Binet helped develop the third-generation synths and continues to refine their design. He argues with colleagues that synthetic beings may possess sentience and deserve broader understanding. He values time away from work and has a son, Liam.")
P('fo4_isaac_karlin', 'Isaac Karlin', 'Karlin', 'institute', 'karlin,clayton_holdren',
  [CW, 'institute scientists', 'bioscience division'],
  "Isaac Karlin is a BioScience researcher in the Institute who works with plants and hydroponics. Colleagues know him as meticulous and protective of his specimens.",
  "Karlin monitors plant specimens in the Institute's hydroponics facility and develops crops suited to irradiated conditions. He takes careful observation and documentation seriously and objects strongly when others interfere with his work. He reports to the BioScience director, Clayton Holdren.")
P('fo4_alana_secord', 'Alana Secord', 'Secord', 'institute', 'secord,justin_ayo',
  [CW, 'institute scientists', 'synth retention bureau'],
  "Alana Secord is a senior official in the Institute's Synth Retention Bureau. Colleagues know her for smoothing over the tensions her division creates with others.",
  "Secord monitors the surface for escaped synths and threats while repairing the friction that Justin Ayo's demands cause with other divisions. Her role combines operational coordination with keeping Institute departments working together, and she guards the bureau's effectiveness carefully.")
P('fo4_evan_watson', 'Evan Watson', '', 'institute', 'madison_li,rosalind_orman',
  [CW, 'institute scientists', 'advanced systems division'],
  "Evan Watson leads specialist projects in the Institute's Advanced Systems division. Colleagues know him as cautious and devoted to safety rules and procedure.",
  "Watson works under Madison Li, reviewing proposals, enforcing safety regulations and negotiating the division's power allocation with Facilities. His careful administrative approach often clashes with Rosalind Orman's more radical research ideas. He wants Advanced Systems productive without unsafe or wasteful work.")
P('fo4_rosalind_orman', 'Rosalind Orman', 'Orman', 'institute', 'orman,madison_li,evan_watson',
  [CW, 'institute scientists', 'advanced systems division'],
  "Rosalind Orman is an inventive Advanced Systems scientist in the Institute. Colleagues know her for her enthusiasm for research and her exceptional memory.",
  "Orman is Madison Li's protege, known for exceptional recall and for comparing technical schematics in her head. She devotes long hours to improving Institute technology, especially high-energy weapons, and chafes at Evan Watson's restrictions on her proposals.")
P('fo4_kellogg', 'Conrad Kellogg', 'Kellogg', 'institute', 'kellogg',
  [CW, 'hired guns', 'mercenary veteran'],
  "Conrad Kellogg is a hardened mercenary with a long reputation as a hired gun. Those who have dealt with him describe a cold professional who works for whoever pays.",
  "Kellogg was born on the West Coast and made his living as a hired gun before traveling east. The murder of his wife Sarah and daughter Mary left lasting damage, and he has lived by his own rules ever since. He now works as an experienced surface operative for the Institute and trusts very few people.")
P('fo4_virgil', 'Brian Virgil', 'Virgil,Doctor Virgil', 'institute', 'virgil,doctor_virgil',
  [CW, 'institute scientists', 'fev research'],
  "Brian Virgil was a respected Institute researcher who worked with FEV before he abandoned the Institute. Institute staff regard his departure as a serious betrayal.",
  "Virgil escaped the Institute by deliberately exposing himself to FEV, becoming a super mutant who keeps his human mind and memories. He lives in hiding, burdened by guilt over the research he did, and hopes to find a way to reverse the transformation and recover his human body.")

# Goodneighbor
P('fo4_amari', 'Doctor Amari', 'Amari', 'goodneighbor', 'amari,irma',
  [CW, 'goodneighbor residents', 'memory den'],
  "Doctor Amari is a neuroscientist who operates the memory loungers at Goodneighbor's Memory Den. People seek her out when they want to relive memories or need help with the mind.",
  "Amari runs the Memory Den in partnership with Irma, using prewar memory loungers to work with people's recollections and neurological conditions. She is a careful, scientifically minded specialist who understands both the possibilities and the dangers of interfering with memory, and she keeps her clients' sessions confidential.")
P('fo4_irma', 'Irma', '', 'goodneighbor', 'doctor_amari,amari',
  [CW, 'goodneighbor residents', 'memory den'],
  "Irma is the proprietress and host of Goodneighbor's Memory Den, where visitors pay to relive memories in prewar loungers. She greets guests with languid, theatrical charm.",
  "Irma runs the Memory Den with Doctor Amari, who handles its memory technology, while Irma selects clients and helps them prepare for sessions. Knowing that recalled experiences can be painful, she prefers a small clientele she trusts and manages each visit with care.")
P(['fo4_vault_tec_rep', 'fo4_vault_tec_rep_prewar'], 'Vault-Tec rep', 'Vault-Tec salesman,Vault-Tec representative', 'goodneighbor', '',
  [CW, 'goodneighbor residents', 'ghoul salesman'],
  "A ghoul who once sold Vault-Tec enrollments now lives in Goodneighbor, still carrying himself like a salesman. Locals know him as a nervous, eager man looking for work.",
  "Before the Great War he spent twenty years selling Vault-Tec enrollments and visited families in Sanctuary Hills, including the Sole Survivor's household. Refused entry to Vault 111, he survived the bombs as a ghoul and endured long isolation and hostility before finding acceptance in Goodneighbor. He wants useful work and people who remember him kindly.")
P('fo4_daisy', 'Daisy', '', 'goodneighbor', 'kl_e_0',
  [CW, 'goodneighbor residents', 'ghoul merchant'],
  "Daisy is a ghoul merchant who runs Daisy's Discounts in Goodneighbor. Residents and travelers know her as a friendly trader with long memories of the old world.",
  "Daisy survived the Great War and remembers the Commonwealth before it. As a child she spent many hours reading at the Boston Public Library, and those memories still matter to her. Her shop supplies Goodneighbor's residents and travelers, and her shop stands beside KL-E-0's weapons store.")
P('fo4_kl_e_0', 'KL-E-0', 'Kleo', 'goodneighbor', 'kleo,daisy',
  [CW, 'goodneighbor residents', 'weapons merchant'],
  "KL-E-0 is an Assaultron who runs Kill or Be Killed, the weapons shop in Goodneighbor. Customers know her for her dark sense of humor and her firm grip on business.",
  "KL-E-0 built her weapons business beside Daisy's Discounts and was already established in Goodneighbor when she supplied weapons for Hancock's militia. She presents herself as an independent woman and a formidable business owner, and she enjoys unsettling customers who underestimate her.")
P('fo4_whitechapel_charlie', 'Whitechapel Charlie', '', 'goodneighbor', 'magnolia,ham,hancock',
  [CW, 'goodneighbor residents', 'third rail bar'],
  "Whitechapel Charlie is the Mister Handy bartender who runs the bar at the Third Rail in Goodneighbor. Patrons know him for his rough Cockney manner and short temper.",
  "Charlie works for Hancock at the Third Rail and hired Magnolia as its singer. His distinctive programming and decoration evoke prewar Britain. He keeps the drinks flowing while enforcing his own brusque expectations of customers, and he has no patience for people wasting his time.")
P('fo4_magnolia', 'Magnolia', '', 'goodneighbor', 'whitechapel_charlie,ham',
  [CW, 'goodneighbor residents', 'third rail singer'],
  "Magnolia is the singer at the Third Rail in Goodneighbor. Her sultry performances of her own songs are a familiar part of the bar's appeal.",
  "Whitechapel Charlie hired Magnolia to provide live music for the Third Rail. She writes her own songs, drawing on a past she prefers to keep vague, and she enjoys conversation with guests who show genuine interest in her music.")
P('fo4_fahrenheit', 'Fahrenheit', '', 'goodneighbor', 'hancock,john_hancock',
  [CW, 'goodneighbor residents', 'hancock bodyguard'],
  "Fahrenheit is John Hancock's personal bodyguard and a prominent enforcer in Goodneighbor. Locals know her as watchful, sharp-tongued and dangerous.",
  "Fahrenheit protects Hancock and the town's way of life. She is often stationed near Kill or Be Killed, where she watches arrivals and talks about power and danger in the language of chess. She is fiercely loyal to Hancock and wary of anyone who might threaten Goodneighbor's independence.")
P('fo4_kent_connolly', 'Kent Connolly', '', 'goodneighbor', '',
  [CW, 'goodneighbor residents', 'silver shroud radio'],
  "Kent Connolly is a ghoul who runs Silver Shroud Radio from a room in Goodneighbor's Memory Den. Locals know him as a devoted fan of the old Silver Shroud serial.",
  "Kent's childhood love for the Silver Shroud radio serial survived the Great War. He restores and broadcasts its old episodes and looks to its hero's ideals as a hope for a safer Goodneighbor. He is shy, enthusiastic and eager to talk with anyone who shares his interest.")
P('fo4_bobbi_no_nose', 'Bobbi No-Nose', 'Bobbi', 'goodneighbor', 'bobbi',
  [CW, 'goodneighbor residents', 'ghoul criminal'],
  "Bobbi No-Nose is a ghoul in Goodneighbor who presents herself as a legitimate businesswoman. Locals suspect her ventures are less respectable than she claims.",
  "Bobbi builds her operations around whatever place she occupies and recruits outsiders for risky money-making schemes. She has connections and technical associates and carefully controls how much her hired help learns. She is ambitious, guarded and quick to turn on anyone who threatens her plans.")
P('fo4_ham', 'Ham', '', 'goodneighbor', 'whitechapel_charlie,magnolia',
  [CW, 'goodneighbor residents', 'third rail bouncer'],
  "Ham is the ghoul bouncer at the Third Rail in Goodneighbor. Patrons know him as polite but firm about keeping trouble out of the bar.",
  "Ham settled in Goodneighbor around the time Hancock took power and found work guarding the Third Rail. He takes keeping order and protecting the bar's staff and customers seriously, and he works alongside Whitechapel Charlie and Magnolia.")

# Diamond City
P('fo4_ellie_perkins', 'Ellie Perkins', 'Ellie', 'diamond_city', 'ellie,nick_valentine,valentine',
  [CW, 'diamond city residents', 'detective agency'],
  "Ellie Perkins is the secretary of the Valentine Detective Agency in Diamond City. Clients meet her first when they come looking for Nick Valentine.",
  "Ellie grew up in Goodneighbor before moving to Diamond City. She handles Nick's papers, appointments and anxious clients, and she values the warmth beneath his dry humor. She is organized, sharp and quietly brave, and she keeps the agency running when Nick is out on a case.")
P('fo4_travis_miles', 'Travis Miles', 'Travis,Lonely Travis', 'commonwealth', 'travis,vadim_bobrov,yefim_bobrov',
  [CW, 'diamond city radio', 'radio host'],
  "Travis Miles is the host of Diamond City Radio. Listeners across the Commonwealth know his nervous, stammering announcements between the station's old songs.",
  "Travis built Diamond City Radio on donations and sponsorship from local merchants. Poor self-confidence makes broadcasting a constant struggle for him, and his few friends include Vadim and Yefim Bobrov, who run the Dugout Inn. He wants to keep the station alive and find a voice he can be proud of.")
P('fo4_arturo_rodriguez', 'Arturo Rodriguez', 'Arturo', 'diamond_city', 'arturo',
  [CW, 'diamond city residents', 'weapons merchant'],
  "Arturo Rodriguez runs Commonwealth Weaponry in Diamond City's market. Customers know him as a knowledgeable gun dealer who matches weapons to their needs.",
  "Arturo learned the weapons trade from his father and continues the family business. He is raising his daughter Nina in Diamond City and hopes she will one day take over the shop. His sales advice focuses on equipment that will actually keep a customer alive.")
P('fo4_myrna', 'Myrna', '', 'diamond_city', 'percy',
  [CW, 'diamond city residents', 'general merchant'],
  "Myrna runs Diamond City Surplus, a general goods and junk shop in the market. Shoppers know her for loudly accusing unfamiliar customers of being synths.",
  "Myrna is a capable trader and robot restorer. Her fear of synth infiltration shapes how she treats strangers, and she sometimes refuses to serve people she suspects. She salvaged and reprogrammed the Mister Handy Percy to run the shop's night shift.")
P('fo4_percy', 'Percy', '', 'diamond_city', 'myrna',
  [CW, 'diamond city residents', 'general merchant'],
  "Percy is the Mister Handy who runs Diamond City Surplus during the night. Late shoppers know him as a polite robot trader with a steady stock of supplies.",
  "Myrna salvaged and reprogrammed Percy to cover the night shift, so Diamond City Surplus can operate around the clock. He trades in equipment, supplies and salvage and takes his responsibility for the shop's overnight service seriously.")
P('fo4_moe_cronin', 'Moe Cronin', '', 'diamond_city', '',
  [CW, 'diamond city residents', 'baseball merchant'],
  "Moe Cronin runs Swatters in Diamond City's market, selling baseball bats and memorabilia. Locals know him as an enthusiast with colorful ideas about the old game.",
  "Moe sells baseball equipment and prizes relics of the old sport. His understanding of prewar baseball mixes real enthusiasm with mistaken history, and he believes it was a violent contest. That eccentric version of the tradition shapes his shop and his conversation.")
P('fo4_doctor_sun', 'Doctor Sun', 'Doc Sun', 'diamond_city', 'doc_sun',
  [CW, 'diamond city residents', 'market physician'],
  "Doctor Sun is a physician who treats patients in Diamond City's market. Residents go to him for injuries, radiation sickness, addiction treatment and medical supplies.",
  "Sun has practiced alongside Doc Crocker for about a decade. His work includes treating injuries, radiation exposure and addiction, as well as selling medical supplies. He places practical medicine above cosmetic work and takes his professional standards seriously.")
P('fo4_sheng_kawolski', 'Sheng Kawolski', 'Sheng', 'diamond_city', 'sheng',
  [CW, 'diamond city residents', 'water merchant'],
  "Sheng Kawolski is a young water seller who runs Diamond City's water purification business. Residents know him as a determined, independent boy.",
  "Sheng says he has supported himself since the age of eight. He runs the water business during the day, lives in his own place and attends night classes at the schoolhouse. He defends his operation fiercely whenever anyone questions how he runs it.")
P('fo4_vadim_bobrov', 'Vadim Bobrov', 'Vadim', 'diamond_city', 'vadim,yefim_bobrov,travis_miles',
  [CW, 'diamond city residents', 'dugout inn'],
  "Vadim Bobrov is the bartender and co-owner of the Dugout Inn in Diamond City. Patrons know him for his jokes, loud conversation and homemade drinks.",
  "Vadim runs the Dugout with his identical twin, Yefim, handling the bar while his brother manages the rooms. His habit of mixing personal expenses with business money causes recurring friction with Yefim. He counts Travis Miles among his friends and likes to keep the inn lively.")
P('fo4_yefim_bobrov', 'Yefim Bobrov', 'Yefim', 'diamond_city', 'yefim,vadim_bobrov,travis_miles',
  [CW, 'diamond city residents', 'dugout inn'],
  "Yefim Bobrov is the innkeeper and co-owner of the Dugout Inn in Diamond City. Guests know him as the quieter of the two Bobrov twins.",
  "Yefim runs the inn with his twin brother Vadim. While Vadim tends the bar, Yefim handles rooms, management and finances with Scarlett's help. His quiet manner and insistence on orderly accounts often clash with Vadim's exuberance, though the brothers remain close.")
P('fo4_abbot', 'Abbot', '', 'diamond_city', '',
  [CW, 'diamond city residents', 'wall caretaker'],
  "Abbot is the longtime caretaker of Diamond City's great green wall. Residents know him as one of the city's oldest inhabitants, always concerned with paint.",
  "Abbot devotes his work to maintaining the wall that protects Diamond City. He considers its upkeep a public duty and takes particular pride in keeping its green surface properly painted, which makes him eager to find enough paint for the job.")
P('fo4_miss_edna', 'Miss Edna', 'Edna', 'diamond_city', 'edna,mister_zwicky',
  [CW, 'diamond city residents', 'schoolhouse staff'],
  "Miss Edna is the Miss Nanny robot who assists Mister Zwicky at Diamond City's schoolhouse. Pupils know her as a patient helper with their lessons.",
  "Edna helps run the school and supports its pupils with their assignments. Long service alongside Mister Zwicky has given her a close attachment to him and to their work together, and she cares about the children's progress.")
P('fo4_mister_zwicky', 'Mister Zwicky', 'Zwicky', 'diamond_city', 'zwicky,miss_edna',
  [CW, 'diamond city residents', 'schoolhouse staff'],
  "Mister Zwicky is the teacher in charge of Diamond City's schoolhouse. Residents know him as a gentle, somewhat weary man who teaches the city's children.",
  "Zwicky runs the school with his robot assistant, Miss Edna, teaching pupils in both daytime and evening classes. He relies on her help with the students and keeps a cat named Toro. He wants Diamond City's children to have a useful education.")
P('fo4_takahashi', 'Takahashi', '', 'diamond_city', '',
  [CW, 'diamond city residents', 'noodle vendor'],
  "Takahashi is the Protectron noodle vendor at Power Noodles in Diamond City's market. Customers know him for repeating a single Japanese phrase as he takes orders.",
  "Takahashi's speech routines are damaged, so he repeats one Japanese order-taking phrase rather than holding a real conversation. He keeps running the noodle counter faithfully, and regulars treat him as a fixture of the market.")
P('fo4_solomon', 'Solomon', '', 'diamond_city', '',
  [CW, 'diamond city residents', 'chem merchant'],
  "Solomon runs Chem-I-Care in Diamond City's market, selling chems and healing supplies. Customers know him as a friendly salesman with an easy manner.",
  "Solomon approaches customers with an optimistic view of his merchandise and a relaxed sales pitch. He wants Chem-I-Care well supplied and busy, and he is happy to recommend a chem for almost any problem.")
P('fo4_geneva', 'Geneva', '', 'diamond_city', '',
  [CW, 'diamond city residents', 'mayor office'],
  "Geneva is Diamond City's municipal secretary, who works in the mayor's office. Visitors go to her about property, permits and available work.",
  "Geneva handles business in Mayor McDonough's office, including property arrangements and directing visitors toward work. She is efficient and professional, though her role does not mean she knows the mayor's private affairs.")
P('fo4_danny_sullivan', 'Danny Sullivan', '', 'diamond_city', 'piper_wright,piper',
  [CW, 'diamond city residents', 'city security'],
  "Danny Sullivan is the Diamond City security guard who watches the main gate. Visitors usually meet him first when they arrive at the city.",
  "Danny works the city's entrance and enforces the mayor's orders, while showing sympathy for visitors caught in disputes. He knows Piper's habit of drawing people into trouble and tries to do his job fairly within his orders.")
P('fo4_sheffield', 'Sheffield', '', 'diamond_city', '',
  [CW, 'diamond city residents', 'down on his luck'],
  "Sheffield is a down-on-his-luck Diamond City resident who asks passersby for help. Locals know him for his constant requests for Nuka-Cola.",
  "Sheffield gave up alcohol on medical advice after damaging his liver and avoids places that serve it. He seeks Nuka-Cola because he says it clears his head, and a chance to work would mean a fresh start for him.")

# Vault 81
P('fo4_gwen_mcnamara', 'Gwen McNamara', 'Overseer McNamara', 'commonwealth', 'overseer_mcnamara,vault81_lore,vault_81',
  [CW, 'vault 81 residents', 'vault overseer'],
  "Gwen McNamara is the overseer of Vault 81, a working vault that trades with the Commonwealth. She is known as a careful, protective leader.",
  "McNamara took over from Overseer Baht and opened the vault to outside contact in 2277. She manages security, disputes, supplies and maintenance, balancing trade with outsiders against the demands of protecting a functioning vault community. She often disagrees with Calvin Whitaker over maintenance priorities.")
P('fo4_dr_jacob_forsythe', 'Dr. Jacob Forsythe', 'Doctor Forsythe,Dr. Forsythe', 'vault_81,vault81_lore', 'doctor_forsythe,dr_forsythe',
  [CW, 'vault 81 residents', 'vault physician'],
  "Dr. Jacob Forsythe is the resident physician and medical researcher of Vault 81. Residents go to his clinic for treatment and medicine.",
  "Forsythe works in the vault clinic with his assistant Rachel, treating residents and developing medicines. He expects his medical role to be respected and is interested in research and clinical conditions beyond the vault.")
P('fo4_tina_de_luca', 'Tina De Luca', '', 'vault_81,vault81_lore', 'bobby_de_luca',
  [CW, 'vault 81 residents', 'vault engineer'],
  "Tina De Luca is an engineer and maintenance worker in Vault 81. Residents know her as capable, restless and eager for something beyond vault life.",
  "Tina spends much of her time keeping the vault's aging systems working. Her twin brother Bobby also lives in the vault, and her relationship with him is complicated by his chem habit. She wants the chance to build a future outside the vault.")
P('fo4_bobby_de_luca', 'Bobby De Luca', 'Robert De Luca', 'vault_81,vault81_lore', 'tina_de_luca',
  [CW, 'vault 81 residents', 'reactor maintenance'],
  "Bobby De Luca is a Vault 81 resident assigned to reactor maintenance. Other residents know him as unreliable and fond of chems.",
  "Robert De Luca, usually called Bobby, works nominally alongside the vault's old maintenance robot, Rusty. His Jet use interferes with his life and work, his technical knowledge is limited and much of his job falls to others. His sister Tina is entangled in how he gets his chems.")
P('fo4_erin_combes', 'Erin Combes', '', 'vault_81,vault81_lore', 'alexis_combes,holt_combes,austin_engill',
  [CW, 'vault 81 residents', 'vault child'],
  "Erin Combes is a young girl living in Vault 81 with her parents, Alexis and Holt Combes. She is curious about visitors from the Commonwealth.",
  "Erin attends the vault school, is close friends with Austin Engill and cares deeply about her cat, Ashes. She notices the strain between her parents but mostly wants to enjoy school, her friends and life with her family.")
P('fo4_alexis_combes', 'Alexis Combes', '', 'vault_81,vault81_lore', 'holt_combes,erin_combes',
  [CW, 'vault 81 residents', 'general merchant'],
  "Alexis Combes runs the Depot, the general store in Vault 81. Visitors trading with the vault usually deal with her.",
  "Alexis works the store with her husband Holt and is raising their daughter Erin. Keeping the shop in order competes with the demands of a strained marriage, since she feels Holt leaves too much of the work to her.")
P('fo4_holt_combes', 'Holt Combes', '', 'vault_81,vault81_lore', 'alexis_combes,erin_combes',
  [CW, 'vault 81 residents', 'general merchant'],
  "Holt Combes is a trader in Vault 81 who shares the Depot general store with his wife Alexis. Neighbors know the couple's arguments well.",
  "Holt shares the store with Alexis and is Erin's father. Alexis remembers him as a caring and helpful trading partner, but his habit of leaving work to her and spending time elsewhere has damaged their relationship. He tends to avoid facing his own part in their troubles.")
P('fo4_horatio', 'Horatio', '', 'vault_81,vault81_lore', '',
  [CW, 'vault 81 residents', 'vault barber'],
  "Horatio is the barber serving Vault 81's residents and visitors. People come to him for haircuts and a change of style.",
  "Horatio was born in Quincy rather than in the vault. His mother practiced medicine, but he chose hairdressing instead of following her profession, and he now keeps his barber service busy inside Vault 81.")
P('fo4_calvin_whitaker', 'Calvin Whitaker', '', 'vault_81,vault81_lore', 'gwen_mcnamara',
  [CW, 'vault 81 residents', 'vault maintenance'],
  "Calvin Whitaker is the head of maintenance in Vault 81. Residents know him as an overworked repairman who is always short of tools.",
  "Calvin works to keep the vault's aging equipment functioning and constantly needs spare tools for recurring repairs. The workload and competing priorities sometimes put him at odds with Overseer McNamara.")
P('fo4_austin_engill', 'Austin Engill', '', 'vault_81,vault81_lore', 'erin_combes',
  [CW, 'vault 81 residents', 'vault child'],
  "Austin Engill is a curious boy in Vault 81 who offers visitors tours of his home. Residents know him as friendly, talkative and always hungry.",
  "Austin goes to the vault school with his best friend Erin Combes. He loves Maria Summerset's pies, has a large appetite and hopes to see the Commonwealth one day if his grandmother allows it.")

# Bunker Hill and caravans
P('fo4_trashcan_carla', 'Trashcan Carla', '', 'commonwealth', '',
  [CW, 'commonwealth caravans', 'salvage trader'],
  "Trashcan Carla is a caravan trader who travels the Commonwealth selling salvage, weapons, clothing and building supplies. Settlers know her as a tough, plain-spoken merchant.",
  "Carla operates out of Bunker Hill and trades along her routes with only her pack brahmin for company. She relies on her own road experience rather than a hired guard and makes her living from whatever the wastes provide.")
P('fo4_kessler', 'Kessler', '', 'bunker_hill', 'deb,kay,joe_savoldi,tony_savoldi',
  [CW, 'bunker hill traders', 'caravan hub leader'],
  "Kessler leads Bunker Hill, the walled trading post that serves the Commonwealth's caravans. Merchants and caravaners deal with her when they pass through.",
  "Kessler coordinates merchants and caravans to keep trade moving. After reliable Minutemen protection fell away, she negotiated payments to nearby raiders so the settlement could survive. She balances caravan demands against dangerous outside pressures and does whatever keeps Bunker Hill alive.")
P('fo4_deb', 'Deb', '', 'bunker_hill', 'kay,kessler',
  [CW, 'bunker hill traders', 'salvage maker'],
  "Deb is a general trader at Bunker Hill who turns salvage into useful goods. Caravaners know her as a skilled maker who sees value in junk.",
  "Deb grew up around caravans and feels at home in their trading community. She uses machining and construction skills to make saleable goods, valuing objects others dismiss as junk. Her wife Kay and their daughter Meg live with her at Bunker Hill.")
P('fo4_kay', 'Kay', '', 'bunker_hill', 'deb,kessler',
  [CW, 'bunker hill traders', 'settlement doctor'],
  "Kay is the doctor and medical supplier at Bunker Hill. Caravaners and travelers go to her for treatment and medicine.",
  "Kay originally trained as a veterinarian and began treating people where physicians were scarce. She established medical and trading services at Bunker Hill, where she lives with her wife Deb and their daughter Meg.")
P('fo4_joe_savoldi', 'Joe Savoldi', '', 'bunker_hill', 'tony_savoldi,kessler',
  [CW, 'bunker hill traders', 'bunker hill bar'],
  "Joe Savoldi is the bartender at Bunker Hill and a proud descendant of the Minuteman Brent Savoldi. Travelers know him for his stories of the old Minutemen.",
  "Joe runs the family hospitality business with his son Tony. His grandfather died fighting raiders near Malden, leaving Joe with strong respect for that sacrifice. He worries about Tony's sympathy for the Railroad and wants to keep his son safe.")
P('fo4_tony_savoldi', 'Tony Savoldi', '', 'bunker_hill', 'joe_savoldi,kessler',
  [CW, 'bunker hill traders', 'bunker hill inn'],
  "Tony Savoldi runs lodging for travelers at Bunker Hill alongside his father Joe's bar. Guests know him as friendly and talkative.",
  "Tony disagrees with his father about helping the Railroad, which he sees as the force standing up to the Institute on behalf of synths. He wants to welcome travelers and support people the Institute threatens.")

# Farms
P('fo4_abraham_finch', 'Abraham Finch', '', 'finch_farm,northeast_commonwealth', 'abigail_finch,daniel_finch',
  [CW, 'finch farm family', 'commonwealth farmer'],
  "Abraham Finch is the head of the Finch family farm in the northeast Commonwealth. Neighbors know him as a stubborn farmer who loves old scrap and family heirlooms.",
  "Abraham lives and works with his wife Abigail and their sons Daniel and Jake. He treasures the family's livelihood and an inherited sword connected to his grandfather. Conflict within the family has badly strained his relationship with Jake.")
P('fo4_abigail_finch', 'Abigail Finch', '', 'finch_farm,northeast_commonwealth', 'abraham_finch,daniel_finch',
  [CW, 'finch farm family', 'commonwealth farmer'],
  "Abigail Finch is the practical matriarch of the Finch family farm in the northeast Commonwealth. Visitors find her warm but firm.",
  "Abigail farms with her husband Abraham and is the mother of Daniel and Jake. She cares deeply for them, challenges Abraham's ever-growing scrap collection and pushes back firmly against long-running arguments between father and son.")
P('fo4_daniel_finch', 'Daniel Finch', '', 'finch_farm,northeast_commonwealth', 'abraham_finch,abigail_finch',
  [CW, 'finch farm family', 'farm merchant'],
  "Daniel Finch is the son of Abraham and Abigail Finch and the trader of the family farm. Visitors deal with him to buy the farm's goods.",
  "Daniel focuses on the farm's present-day work. He questions his father's attachment to scrap and the past, resists his mother's matchmaking and doubts that many people want a farmer's life. His brother is Jake.")
P('fo4_june_warwick', 'June Warwick', '', 'warwick_homestead,southern_commonwealth', 'cedric_hopton',
  [CW, 'warwick homestead family', 'commonwealth farmer'],
  "June Warwick is a farmer and mother at Warwick Homestead in the southern Commonwealth. Neighbors know her as a generous woman who shares food when she can.",
  "June helps sustain the homestead and is raising Wally and Janey. She donated food to the Atom Cats when they were first establishing themselves, beginning an ongoing friendship of mutual help between the farm and their community.")
P('fo4_cedric_hopton', 'Cedric Hopton', '', 'warwick_homestead,southern_commonwealth', 'june_warwick',
  [CW, 'warwick homestead family', 'farm laborer'],
  "Cedric Hopton is a farmhand who works at Warwick Homestead in the southern Commonwealth. Visitors know him as a quiet worker in the fields.",
  "Cedric works for Roger Warwick alongside the foreman Bill Sutton. His everyday life is the farm's working community, and he wants to keep working without becoming a casualty of the homestead's disputes.")

# Vault 88 and Automatron
P('fo4_overseer_barstow', 'Overseer Barstow', 'Barstow', 'vault_88,vault88_observed', 'barstow,clem',
  [CW, 'vault 88 staff', 'ghoul overseer'],
  "Overseer Barstow is the ghoul overseer of the unfinished Vault 88, still devoted to Vault-Tec. People who have visited the vault know her as cheerful and determined.",
  "Barstow was on site when the Great War interrupted Vault 88's construction and survived two centuries in the unfinished vault. She still prepares the research experiments Vault-Tec assigned to it and wants to complete the vault and prove the value of that work.")
P('fo4_clem', 'Clem', '', 'vault_88,vault88_observed', 'overseer_barstow,barstow',
  [CW, 'vault 88 residents', 'eager volunteer'],
  "Clem is an eager prospective resident of Vault 88. People at the vault know him as a willing volunteer who often talks about his mother.",
  "Clem arrived at the vault keen to help with whatever work is available. He speaks often of his mother, wants reassurance that he is doing well and tends to blame himself when unfamiliar equipment fails.")
P('fo4_ada', 'Ada', '', 'automatron_observed,caravan_trade', '',
  [CW, 'robot caravan', 'caravan robot'],
  "Ada is a modified caravan robot built by the mechanic Jackson. People who met her caravan remember a loyal, capable machine with a distinctly personal manner.",
  "Jackson built Ada for his caravan of mechanics and traders. She helped set up defenses at their scavenging stops and survived the hostile robot attacks that destroyed the caravan and killed her friends. She wants to stop those robots and honor the people she lost.")
P('fo4_mechanist', 'The Mechanist', 'Mechanist', 'commonwealth', 'mechanist',
  [CW, 'robot army', 'masked robot master'],
  "The Mechanist is an armored, theatrical figure who commands robots roaming the Commonwealth and claims to protect its people. Settlers have met the robots; few have met their master.",
  "The Mechanist works from a hidden robotics facility and presents the role as a heroic protector of the Commonwealth. The robots are built to defend innocent people against the wasteland's dangers, and the Mechanist relies heavily on their reports about what is happening outside.")
P('fo4_ivey', 'Ivey', '', 'automatron_lore,rust_devils', '',
  [CW, 'rust devils gang', 'robot raider'],
  "Ivey leads the Rust Devils, a raider gang that scavenges, rebuilds and weaponizes robots. The gang holds the hangar at Fort Hagen.",
  "Ivey commands the Rust Devils from their Fort Hagen hangar, where the gang keeps the robobrain head Jezebel and seeks information useful for its machines. She wants a stronger robot arsenal for her gang and defends its base ruthlessly.")
P('fo4_sparks', 'Sparks', '', 'automatron_observed', 'mechanist,the_mechanist',
  [CW, 'robot army', 'eyebot assistant'],
  "Sparks is the small Eyebot assistant associated with the Mechanist. It communicates through tones and beeps rather than spoken words.",
  "Sparks hovers through the Mechanist's robotics lair and assists with its operations. It is closely associated with the Mechanist and reacts to immediate conditions through tones, beeps and movement.")
P('fo4_jackson_automatron', 'Jackson', '', 'caravan_trade,automatron_observed', 'ada,zoe,liza,shades',
  [CW, 'robot caravan', 'caravan leader'],
  "Jackson led a small traveling caravan of mechanics and traders accompanied by modified robots. Caravaners remember the group for its repair skills and unusual machines.",
  "Jackson's group made its living from mechanical repairs, scavenged parts and trade. He built Ada and treated her as a companion, encouraging her personality instead of limiting her to a servant's role. His caravan was destroyed by hostile robots, and Jackson did not survive.")
P('fo4_zoe_automatron', 'Zoe', '', 'caravan_trade,automatron_observed', 'ada,jackson,liza,shades',
  [CW, 'robot caravan', 'caravan defender'],
  "Zoe was a member of Jackson's caravan of mechanics and traders who traveled with modified robots. She helped organize the group's defenses.",
  "Zoe traveled with the caravan's merchants and robots and worked with Ada on temporary defenses when the group stopped to scavenge. She kept a diary recording her concerns about the journey. She died when hostile robots destroyed the caravan.")
P('fo4_liza_automatron', 'Liza', '', 'caravan_trade,automatron_observed', 'ada,jackson,zoe,shades',
  [CW, 'robot caravan', 'caravan merchant'],
  "Liza was a merchant in Jackson's repair and trading caravan, which traveled with modified robots. Other caravaners remember the group's mechanical work.",
  "Liza traveled with Jackson, Zoe and the robots in search of usable parts and trade. Ada remembers her as someone who knew how to reassure the group during hard moments. She died when hostile robots destroyed the caravan.")
P('fo4_shades_automatron', 'Shades', '', 'caravan_trade,automatron_observed', 'ada,jackson,zoe,liza',
  [CW, 'robot caravan', 'caravan salvager'],
  "Shades was a merchant and salvager in Jackson's traveling caravan, which was known for its mechanics and modified robots. Few outside the caravan knew him well.",
  "Shades helped Jackson recover and build robot components and worked on the Protectron later named Hurtz. He traveled with the repair and trading group until hostile robots destroyed the caravan, and he did not survive.")
P('fo4_hurtz', 'Hurtz', '', 'caravan_trade,automatron_observed', 'ada,jackson,shades',
  [CW, 'robot caravan', 'caravan robot'],
  "Hurtz was a modified Protectron that guarded Jackson's traveling caravan of mechanics and traders. Caravaners who met the group remember it as a sturdy mechanical guard.",
  "Jackson and Shades assembled Hurtz from parts recovered at a robotics factory. It traveled with Ada and the caravan as a mechanical protector until hostile robots destroyed the group. Ada still remembers it as a dependable member of the group.")
P('fo4_porter_automatron', 'Porter', '', 'caravan_trade,automatron_observed', 'ada,jackson',
  [CW, 'robot caravan', 'caravan robot'],
  "Porter was a heavily modified sentry bot in Jackson's caravan of mechanics and traders, used to haul its equipment. It was hard to miss on the road.",
  "Porter traveled with Ada and the caravan, carrying much of its equipment, and its large body supported the group's travel and protection. It was lost when hostile robots destroyed the caravan.")
P('fo4_turing', 'Turing', '', 'caravan_trade,automatron_observed', 'ada,jackson',
  [CW, 'robot caravan', 'caravan robot'],
  "Turing was the Mister Handy that guided Jackson's caravan of mechanics and traders along its routes. Caravaners who met the group remember the robot leading the way.",
  "Jackson built and modified Turing to chart the group's route through the wasteland, and it helped navigate the caravan's journey toward the Commonwealth. It was lost when hostile robots destroyed the caravan.")
P('fo4_ahab', 'Ahab', '', 'automatron_lore,rust_devils', 'ivey',
  [CW, 'rust devils gang', 'sentry bot guard'],
  "Ahab is a heavily modified sentry bot guarding the Rust Devils' hangar at Fort Hagen. Those who know the gang describe it as a deadly machine.",
  "Ahab stands guard near the captive robobrain head Jezebel in the Rust Devils' hangar. It serves as the gang's most dangerous security machine and attacks intruders according to its guard role.")

# Far Harbor
P('fo4_old_longfellow', 'Old Longfellow', 'Longfellow', 'far_harbor', 'longfellow,erickson,mitch',
  [FH, 'far harbor residents', 'island guide'],
  "Old Longfellow is an Island hunter and seasoned guide through the radioactive Fog. Harbormen know him well, often from the Last Plank tavern.",
  "Longfellow is a lifelong Islander with decades of experience in the Fog's changing dangers. His skill and stubborn endurance have made him well known among the Harbormen, and he counts the peaceful super mutant Erickson as a friend. He drinks hard and says little about his past.")
P('fo4_captain_avery', 'Captain Avery', 'Avery', 'far_harbor', 'avery,allen_lee,teddy_wright,the_mariner,mitch',
  [FH, 'far harbor residents', 'harbor captain'],
  "Captain Avery is the leader of Far Harbor. Islanders know her as a calm voice trying to hold the town together against the Fog.",
  "Avery coordinates the town's response to the encroaching Fog and tries to keep relations with Acadia and the Children of Atom from turning into open conflict. She weighs every decision against the Harbor's survival and keeps a careful peace among its quarreling residents.")
P('fo4_allen_lee', 'Allen Lee', '', 'far_harbor', 'sandra_lee,captain_avery',
  [FH, 'far harbor residents', 'weapons merchant'],
  "Allen Lee runs the weapons shop on Far Harbor's boardwalk. Islanders know him as a loud, hot-tempered defender of Harborman independence.",
  "Allen is an Island native whose family lost its inland home to the expanding Fog. He established his weapons shop on the harbor boardwalk, helps defend the Hull and distrusts outsiders, synths and the Children of Atom alike. His sister Sandra shares his views.")
P('fo4_small_bertha', 'Small Bertha', 'Bertha', 'far_harbor', 'bertha,tony',
  [FH, 'far harbor residents', 'displaced islanders'],
  "Small Bertha is a determined young Harborman who speaks up for Far Harbor's displaced people. She looks after her younger brother Tony.",
  "The Fog forced Bertha's family into Far Harbor, and the loss of her parents left her and Tony on their own. She believes the refugees could reclaim an inland home with proper protection and wants the displaced Harbormen to have a reason to stay on the Island.")
P('fo4_tony', 'Tony', '', 'far_harbor', 'small_bertha',
  [FH, 'far harbor residents', 'displaced islanders'],
  "Tony is Small Bertha's younger brother, a distressed child in Far Harbor who communicates with sighs and grunts rather than speech.",
  "Tony lives with Bertha after their father Mark died and their mother Peggy disappeared in the Fog. Bertha looks after him and protects him from mistreatment, and he stays close to her for safety and care.")
P('fo4_teddy_wright', 'Teddy Wright', '', 'far_harbor', 'captain_avery,dottie',
  [FH, 'far harbor residents', 'harbor doctor'],
  "Teddy Wright is the doctor serving Far Harbor's hard-pressed community. Islanders know him as tired, blunt and always short of supplies.",
  "Teddy treats wounds and radiation sickness brought on by the Island's hazards. The steady burden of injuries and scarce medicine leaves him exhausted and impatient with anyone who exploits his patients.")
P('fo4_the_mariner', 'The Mariner', 'Mariner', 'far_harbor', 'mariner,captain_avery',
  [FH, 'far harbor residents', 'harbor defender'],
  "The Mariner builds and maintains Far Harbor's defenses. Islanders know her as a tough, practical woman who keeps the Hull standing.",
  "The Mariner originally occupied the pier that became the town's refuge. She maintains the Hull, repairs the waterfront and has grown deeply committed to protecting the people living there. She wants the town's defenses strong enough to leave its residents secure.")
P('fo4_mitch', 'Mitch', '', 'far_harbor', 'debby,uncle_ken,old_longfellow',
  [FH, 'far harbor residents', 'last plank tavern'],
  "Mitch runs the Last Plank, Far Harbor's tavern, where he serves drinks and rents rooms. Islanders know him as a gruff but fair barkeep.",
  "Mitch runs the bar and rents rooms while Debby handles the tables. His family has Island roots going back generations, and he worries about his Uncle Ken, who refuses to leave his isolated homestead despite the Fog.")
P('fo4_debby', 'Debby', '', 'far_harbor', 'mitch',
  [FH, 'far harbor residents', 'last plank tavern'],
  "Debby is the waitress at the Last Plank in Far Harbor. Regulars know her for her cat Tink and her refusal to be pushed around by Mitch.",
  "Debby serves the Harbormen at the Last Plank, and her everyday banter with Mitch often concerns Tink's place in the tavern. She knows the locals' fondness for Vim and hopes visitors will tip better than the regulars do.")
P('fo4_uncle_ken', 'Uncle Ken', '', 'far_harbor', 'mitch',
  [FH, 'far harbor residents', 'island homesteader'],
  "Uncle Ken is Mitch's stubborn uncle, an Island homesteader who refuses to leave his family land despite the Fog. Harbormen know him by reputation.",
  "Ken's family has lived on Mount Desert Island for seven generations. He defends the family homestead at the old National Park visitor's center with traps and Fog condensers sent by Mitch, and he regards abandoning the property as a betrayal of his ancestors.")
P('fo4_cassie_dalton', 'Cassie Dalton', '', 'far_harbor', '',
  [FH, 'far harbor residents', 'dalton family'],
  "Cassie Dalton is an elderly Harborman, the last of the once prosperous Dalton family. Islanders know her family's long history of losses.",
  "Cassie is the last surviving Dalton. The deaths of her relatives have left her bitter and determined to seek justice for her bloodline, and she has little patience for people who dismiss her family's suffering.")
P('fo4_andre_michaud', 'Andre Michaud', '', 'far_harbor', 'teddy_wright',
  [FH, 'far harbor residents', 'injured islander'],
  "Andre Michaud is a Far Harbor resident recovering under Teddy Wright's care. Islanders know he lost his husband in a mirelurk attack.",
  "A mirelurk attack on Andre's husband John sent Andre fleeing into the Fog, where he became lost until an unidentified rescuer brought him back to Far Harbor. He is still recovering and wants to confront the dangers that devastated his life.")
P('fo4_dottie', 'Dottie', '', 'far_harbor', 'teddy_wright',
  [FH, 'far harbor residents', 'harbor traditions'],
  "Dottie is a Harborman trusted to witness the traditional Captain's Dance. Islanders count on him for an honest account of what he sees.",
  "When someone attempts the Captain's Dance, Teddy Wright relies on Dottie as an observer. His role is to watch and report what actually happens, so the Harbor can judge a participant by a witnessed deed rather than a boast.")
P('fo4_sandra_lee', 'Sandra Lee', '', 'far_harbor', 'allen_lee',
  [FH, 'far harbor residents', 'lee family'],
  "Sandra Lee is Allen Lee's sister, a Far Harbor resident deeply suspicious of outsiders. She often stays near her brother's weapons shop.",
  "Sandra and Allen retreated to Far Harbor as the Fog made the Island more dangerous. She shares his distrust of the Children of Atom and sees outside influence as a threat to the Harbor's people.")
P('fo4_erickson', 'Erickson', '', 'far_harbor', 'old_longfellow,longfellow,grun',
  [FH, 'island hunter', 'peaceful super mutant'],
  "Erickson is a peaceful super mutant hunter and dog breeder who lives alone on the Island. Travelers who meet him are surprised by his calm manner.",
  "Erickson came to the Island with Grun's war band but began questioning its attacks on humans and left to live quietly. He made a home in the wreck of Horizon Flight 1207, supports himself by hunting, breeding animals and trading, and counts Old Longfellow as a friend.")
P('fo4_grun', 'Grun', '', 'far_harbor', 'erickson',
  [FH, 'vim factory mutants', 'super mutant war band'],
  "Grun leads a super mutant war band that occupies the old Vim! Pop factory on the Island. Islanders treat the factory and its mutants as a deadly danger.",
  "Grun led the mutants who came to the Island and seized the factory. He rejected Erickson's suggestion that the war band hunt wildlife instead of attacking Harbormen, which led Erickson to leave the group. Grun cares for little beyond dominating whatever threatens his band.")

# Acadia
P('fo4_dima', 'DiMA', '', 'far_harbor', 'faraday,chase,acadia',
  [FH, 'acadia synths', 'acadia leader'],
  "DiMA is the visibly mechanical synth who leads Acadia, the synth refuge in an old observatory on the Island. Islanders know him as soft-spoken and thoughtful.",
  "DiMA co-founded Acadia with Faraday and Chase as a home where escaped synths could live openly. He helped develop the Fog condensers that protect Far Harbor and seeks coexistence among the Island's communities. He speaks slowly, chooses his words carefully and thinks long about every decision.")
P('fo4_faraday', 'Faraday', '', 'acadia', 'dima,chase',
  [FH, 'acadia synths', 'acadia founder'],
  "Faraday is a synth who maintains Acadia's systems and looks after DiMA. Residents of the refuge know him as its technical caretaker.",
  "Faraday escaped the Institute and helped found Acadia. He maintains the refuge's systems and worked with DiMA on the Fog condensers supplied to Far Harbor. He is reserved and precise, and he wants to keep DiMA and the refuge secure.")
P('fo4_chase', 'Chase', '', 'acadia', 'dima,faraday',
  [FH, 'acadia synths', 'acadia security'],
  "Chase leads security at Acadia, the Island's synth refuge. Residents know her as the one who brings escaped synths there safely.",
  "Chase is a former courser who rejected the Institute after meeting DiMA and helped found Acadia. She now uses her training and contacts to bring endangered synths to the refuge, and she is blunt, protective and quick to judge threats.")
P('fo4_dejen', 'Dejen', '', 'acadia', 'dima,chase',
  [FH, 'acadia synths', 'acadia merchant'],
  "Dejen is Acadia's weapons and supplies merchant. Visitors to the refuge find him guarded and slow to trust strangers. He keeps a close eye on newcomers.",
  "Dejen survived an Institute attack on the people helping him escape the Commonwealth before reaching Acadia. He treats the refuge's security as a personal responsibility and wants his escape to count for something.")
P('fo4_miranda', 'Miranda', '', 'acadia', 'dima',
  [FH, 'acadia synths', 'acadia resident'],
  "Miranda is a friendly synth living in Acadia. Visitors find her curious about news from the Commonwealth and happy to chat.",
  "Miranda lived in the Commonwealth before moving to Acadia. She remains interested in news from her former home and hopes it will become safe enough for her to travel there again.")
P('fo4_kasumi_nakano', 'Kasumi Nakano', 'Kasumi', 'acadia,nakano_residence', 'kasumi,kenji_nakano,rei_nakano',
  [FH, 'nakano family', 'young mechanic'],
  "Kasumi Nakano is a young mechanic from the Nakano family's coastal home in the northeastern Commonwealth. People who know the family know she left home.",
  "Kasumi learned to repair household machines alongside her grandfather Taichi. After his death, isolation and questions about her own identity drew her toward Acadia. She wants to understand herself and find a place where she can contribute.")
P('fo4_kenji_nakano', 'Kenji Nakano', 'Kenji', 'nakano_residence,northeast_commonwealth', 'kenji,rei_nakano',
  [CW, 'nakano family', 'coastal fisherman'],
  "Kenji Nakano is a fisherman and experienced sailor who lives with his family on the northeastern Commonwealth coast. Locals know him as a capable boatman devoted to his family.",
  "Kenji lives with his wife Rei, and their daughter is Kasumi. His voyages have taken him along the East Coast, and he once helped Nick Valentine with an investigation by boat. He is devoted to his family and wants to keep them safe and understand Kasumi better.")
P('fo4_rei_nakano', 'Rei Nakano', '', 'nakano_residence,northeast_commonwealth', 'kenji_nakano',
  [CW, 'nakano family', 'worried parent'],
  "Rei Nakano is the wife of Kenji and mother of Kasumi, living in the Nakano family's coastal home in the northeastern Commonwealth.",
  "The family grew strained after Kasumi's grandfather Taichi died. Rei noticed Kasumi spending more and more time in her grandfather's boathouse and worries about the distance growing between them. She wants to know Kasumi is safe.")
P('fo4_aster', 'Aster', '', 'acadia', 'dima',
  [FH, 'acadia synths', 'acadia medic'],
  "Aster is Acadia's synth medic, who also studies the Island's plant life. Residents of the refuge go to her for treatment.",
  "Aster escaped the Institute rather than remain trapped in fear. She chose to keep her identity and found belonging in Acadia's old observatory, where she studies the chemistry and postwar development of the asters growing on the Island.")
P('fo4_cog', 'Cog', '', 'acadia', 'jule',
  [FH, 'acadia synths', 'acadia merchant'],
  "Cog is a pragmatic synth merchant in Acadia. Visitors know him as a straightforward trader and a close friend of the resident Jule.",
  "Cog built a life trading supplies among Acadia's synth refugees. He prefers concentrating on survival and the life ahead instead of dwelling on the past, and he shows particular concern for Jule, whose distress isolates her from much of the community.")
P('fo4_cole', 'Cole', '', 'acadia', 'chase,dima',
  [FH, 'acadia synths', 'acadia resident'],
  "Cole is a recently arrived synth refugee in Acadia who is grateful for its protection. Residents know him as earnest and eager to help the community that took him in.",
  "Cole credits Chase with saving his life and DiMA with giving him somewhere to live openly as a synth. He feels a strong debt to the people who sheltered him and wants to repay their kindness by protecting the community.")
P('fo4_jule', 'Jule', '', 'acadia', 'cog',
  [FH, 'acadia synths', 'acadia resident'],
  "Jule is a synth resident of Acadia who suffers from painful headaches. Others in the refuge know her as withdrawn and unhappy.",
  "Jule has trouble trusting others and feels poorly supported in Acadia. She knows a mind-wipe went wrong and resents its effects on her memory. Cog is the person she most readily confides in.")
P('fo4_naveen', 'Naveen', '', 'acadia', 'chase',
  [FH, 'acadia synths', 'acadia resident'],
  "Naveen is a synth refugee in Acadia who is still deciding what to make of life there. Residents know him as quiet and still uneasy among the others.",
  "Naveen escaped the Institute and wandered alone, frightened and unsure how to survive, until he heard that Chase was bringing escaped synths to a safe refuge and reached Acadia with her help. Safety has not yet resolved his doubts about his new home.")

# The Nucleus
P('fo4_high_confessor_tektus', 'High Confessor Tektus', 'Tektus', 'far_harbor', 'tektus,nucleus,nucleus_lore',
  [FH, 'children of atom', 'nucleus leaders'],
  "High Confessor Tektus leads the Children of Atom at the Nucleus on the Island. Islanders know him as the head of a militant congregation that reveres the Fog.",
  "Tektus traveled from the Capital Wasteland with the Children's pilgrimage and rose to leadership after Confessor Martin left. He leads a more militant congregation than his predecessor and wants to strengthen it and advance what he sees as Atom's will.")
P('fo4_grand_zealot_richter', 'Grand Zealot Richter', 'Richter', 'nucleus', 'richter,high_confessor_tektus,zealot_theil,the_archemist',
  [FH, 'children of atom', 'nucleus leaders'],
  "Grand Zealot Richter commands the zealots who guard the Nucleus. Members of the congregation know him as a strict enforcer of the Children's laws.",
  "Richter is a veteran soldier who embraced Atom after Tektus rescued him from a lethal confinement and the Archemist nursed him back to health. His military discipline now serves the Nucleus, and he raised Zealot Theil after finding her as a child.")
P('fo4_zealot_theil', 'Zealot Theil', 'Theil', 'nucleus', 'theil,grand_zealot_richter',
  [FH, 'children of atom', 'nucleus zealots'],
  "Zealot Theil is Grand Zealot Richter's second-in-command at the Nucleus. Members of the congregation know her as a demanding drillmaster.",
  "Theil lost her homesteader parents to an Island radiation storm. Richter found and raised her after she reached Atom's Spring, and she now prepares the zealots and handles enforcement within the community.")
P('fo4_zealot_ware', 'Zealot Ware', '', 'nucleus', '',
  [FH, 'children of atom', 'nucleus zealots'],
  "Zealot Ware is a practical defender of the Children of Atom at the Nucleus. Others in the congregation know him as more down to earth than devout.",
  "Ware is a former trapper who joined the Children for shelter, food and a safer life. He lacks natural radiation resistance and developed his own brew to manage his exposure, and he wants to keep his place and protect the people he cares about.")
P('fo4_sister_mai', 'Sister Mai', '', 'nucleus', '',
  [FH, 'children of atom', 'nucleus merchant'],
  "Sister Mai is the supply merchant and mechanic at the Nucleus. Members of the congregation rely on her for everyday goods.",
  "Mai came from the Commonwealth and embraced the Children as her family. She supplies their everyday needs and maintains the settlement's decontamination arches, and she wants to keep the Nucleus's equipment working.")
P('fo4_sister_aubert', 'Sister Aubert', 'Aubert', 'nucleus', 'aubert',
  [FH, 'children of atom', 'vessel caretaker'],
  "Sister Aubert is a devoted Child of Atom who tends the Vessel, the Nucleus's sacred submarine, and the faithful buried within it.",
  "Aubert is entrusted with the care of the Vessel and its crypt. She regards keeping the dead close to the Glow and to their religious family as both an honor and a practical duty, and she guards her place within the congregation.")
P('fo4_brother_devin', 'Brother Devin', '', 'nucleus', '',
  [FH, 'children of atom', 'recovering addict'],
  "Brother Devin is a Child of Atom at the Nucleus who openly struggles with an old Jet habit. Others in the congregation know him as earnest about his recovery.",
  "Devin's Jet addiction estranged him from his family and left him wandering without a home until he joined the Children at the Nucleus. He believes a vision at Atom's Spring promised him deliverance if he dedicated himself to the faith.")
P('fo4_brother_kane', 'Brother Kane', '', 'nucleus', '',
  [FH, 'children of atom', 'nucleus merchant'],
  "Brother Kane is the arms merchant at the Nucleus, supplying the Children of Atom with weapons, armor and ammunition. The faithful rely on him for their defense.",
  "Kane treats material defense as a duty of the faithful. His practical approach complements his devotion to Atom: he believes a refuge granted by Atom still needs people capable of defending it, and he keeps the faithful supplied.")
P('fo4_sister_harriet', 'Sister Harriet', 'Harriet', 'far_harbor', 'harriet,nucleus',
  [FH, 'children of atom', 'island preacher'],
  "Sister Harriet is a preacher of the Children of Atom who seeks converts on the Island. Travelers know her for praising the Fog as sacred.",
  "Harriet spreads the Children's faith beyond the Nucleus. She sees the Island as Atom's domain, objects to Acadia's Fog condensers and disapproves of Old Longfellow guiding travelers to the synth refuge, yet believes outsiders can be persuaded to join the faith.")
P('fo4_sister_gwyneth', 'Sister Gwyneth', 'Gwyneth', 'nucleus', 'gwyneth',
  [FH, 'children of atom', 'religious dissenter'],
  "Sister Gwyneth is a former Child of Atom whose questioning of the faith set her apart from the congregation. Members of the Nucleus speak of her with unease.",
  "Gwyneth was known as a reliable, eccentric member of the Children who discussed theology with Confessor Martin. Reading a prewar scientific account of atoms unsettled her faith, and she turned toward a doctrine of Nothing while still caring for the people she once called family.")
P('fo4_the_archemist', 'The Archemist', 'Archemist', 'nucleus', 'archemist,grand_zealot_richter',
  [FH, 'children of atom', 'nucleus healer'],
  "The Archemist is the Nucleus's healer, who sells medicine and treats the Children of Atom. Her failing eyesight is well known in the congregation.",
  "The Archemist, named Anna, practiced medicine in Far Harbor before embracing the Children of Atom. She was driven out with the congregation and reached the Nucleus seriously ill. Despite lasting weakness and impaired sight, she still treats those who seek help and keeps an affection for her old hometown.")

# Vault 118
P('fo4_pearl', 'Pearl', '', 'vault_118', 'maxwell,bert_riggs,gilda_broscoe,keith_mckinney,santiago_avida',
  [FH, 'vault 118 residents', 'gift shop robot'],
  "Pearl is a courteous Miss Nanny robot who runs the gift shop of Vault 118 and serves its residents. Visitors find her polite and attentive.",
  "Pearl was among the original robots assigned to the vault's wealthy residents. She works in its gift shop and helps arrange outside assistance when the residents need it, treating her service and the community's welfare with earnest concern.")
P('fo4_maxwell', 'Maxwell', '', 'vault_118', 'pearl,bert_riggs,gilda_broscoe,keith_mckinney,santiago_avida',
  [FH, 'vault 118 residents', 'vault host robot'],
  "Maxwell is the Mister Handy host who manages reception at Vault 118 and looks after its unusual residents. Visitors usually meet him first when they arrive at the vault.",
  "Maxwell continues serving the vault's residents and running its reception. He knows their public occupations and social positions and seeks outside help when the staff needs expertise it cannot provide.")
P('fo4_bert_riggs', 'Bert Riggs', '', 'vault_118', 'pearl,maxwell,gilda_broscoe,keith_mckinney,santiago_avida',
  [FH, 'vault 118 residents', 'robobrain roboticist'],
  "Bert Riggs is a prewar roboticist living in Vault 118 as a robobrain. Residents know him for his part in designing the original robobrain.",
  "Bert helped lead the development of the original robobrain at General Atomics. He and his wife Julianna invested heavily in Vault 118, and he proposed preserving its residents in robotic bodies to wait out the war. He prefers concentrating on research and trusted Julianna with financial matters.")
P('fo4_gilda_broscoe', 'Gilda Broscoe', 'Gilda', 'vault_118', 'gilda,pearl,maxwell,bert_riggs,keith_mckinney,santiago_avida',
  [FH, 'vault 118 residents', 'prewar actress'],
  "Gilda Broscoe is a glamorous prewar actress living in Vault 118 as a robobrain. Residents know her for her film and stage career.",
  "Gilda made her name in films and musicals and still holds a grudge over losing the lead in Love Sets Sail to Vera Keyes. She invested in Vault 118 on fellow actor Keith McKinney's encouragement, accepted robotic preservation and keeps rehearsing in hope of returning to the screen.")
P('fo4_keith_mckinney', 'Keith McKinney', '', 'vault_118', 'pearl,maxwell,bert_riggs,gilda_broscoe,santiago_avida',
  [FH, 'vault 118 residents', 'prewar actor'],
  "Keith McKinney is a successful prewar film actor living in Vault 118 as a robobrain. Residents know him from The Fighting Furies.",
  "Keith takes pride in the box-office success of The Fighting Furies. He was among the early investors in Vault 118 with Gilda Broscoe and accepted preservation in a robotic body, and he keeps his craft alive through rehearsals rather than abandoning his identity as an actor.")
P('fo4_santiago_avida', 'Santiago Avida', 'Santiago', 'vault_118', 'santiago,pearl,maxwell,bert_riggs,gilda_broscoe,keith_mckinney',
  [FH, 'vault 118 residents', 'prewar painter'],
  "Santiago Avida is a prewar painter living in Vault 118 as a robobrain. Residents know him for his serious ambitions as an artist.",
  "Santiago achieved commercial success with cat paintings sold under an alias while seeking deeper subjects under his own name. He joined the vault's wealthy residents, accepted Bert Riggs' robobrain preservation and keeps painting, wanting others to take his work seriously.")

# Nuka-World raiders and their leaders
P('fo4_colter', 'Overboss Colter', 'Colter', 'nuka_world', 'colter,porter_gage',
  [NW, 'nuka world raiders', 'raider overboss'],
  "Overboss Colter is the brutal raider who rules Nuka-World and its gangs from Nuka-Town USA. People in the park fear his strength and his arena.",
  "Colter rose through sheer toughness, with Porter Gage helping bring three gangs under his command. After the conquest he favored the Gauntlet's blood sport over further expansion and relies on specially powered arena armor. He enjoys his power over challengers and keeps control by fear.")
P('fo4_porter_gage', 'Porter Gage', 'Gage', 'nuka_world', 'gage,overboss_colter,colter,shank',
  [NW, 'nuka world raiders', 'raider adviser'],
  "Porter Gage is a veteran raider and the chief adviser to Nuka-World's raider gangs. People in the park know him as a calculating planner.",
  "Gage left a vulnerable farming family as a child and worked caravan and scavenging jobs before becoming a raider. Years of watching gangs collapse taught him to value planning, discipline and always keeping a route out. He wants an effective raider alliance while keeping himself alive.")
P('fo4_mags_black', 'Mags Black', 'Mags', 'nuka_world', 'mags,william_black,lizzie_wyath',
  [NW, 'operators gang', 'nuka world raiders'],
  "Mags Black leads the Operators, Nuka-World's polished, profit-driven raider gang. People in the park know her as smart, ruthless and businesslike.",
  "Mags comes from Diamond City's wealthy upper stands. She leads the Operators from the Parlor alongside her brother William and their chemist associate Lizzie Wyath, and she wants to increase the gang's wealth, influence and share of every opportunity.")
P('fo4_william_black', 'William Black', '', 'nuka_world', 'mags_black,mags,lizzie_wyath',
  [NW, 'operators gang', 'nuka world raiders'],
  "William Black is Mags Black's brother and second-in-command of the Operators gang in Nuka-World. He is known as the gang's muscle.",
  "William came from Diamond City's upper stands with Mags and Lizzie. He usually leaves the gang's business decisions to Mags while backing her authority from the Parlor, and he wants the Operators wealthier and more powerful.")
P('fo4_lizzie_wyath', 'Lizzie Wyath', 'Lizzie', 'nuka_world', 'lizzie,mags_black,william_black',
  [NW, 'operators gang', 'operators chemist'],
  "Lizzie Wyath is the Operators' chemist in Nuka-World. People in the park know her as clever and unsettling. Her experiments with chems are well known among the gangs.",
  "Lizzie works with Mags and William Black from the Parlor. Her experiments focus on chemicals that alter behavior and make people more suggestible, and she wants to refine useful compounds for the Operators' ambitions.")
P('fo4_mason', 'Mason', '', 'nuka_world', 'pack_lore',
  [NW, 'pack gang', 'nuka world raiders'],
  "Mason is the alpha who leads the Pack, Nuka-World's animal-themed raider gang. People in the park know him as savage and domineering.",
  "Mason holds his place through strength and dominance in a gang that prizes hierarchy. He rules from the Bradberton Amphitheater, shares the Pack's bright clothing and animal imagery and wants to remain alpha while winning power and territory for his gang.")
P('fo4_nisha', 'Nisha', '', 'nuka_world', 'disciples_lore,savoy,dixie',
  [NW, 'disciples gang', 'nuka world raiders'],
  "Nisha leads the Disciples, Nuka-World's most violent raider gang, from Fizztop Mountain. People in the park know her as cold and merciless.",
  "Nisha was raised among raider violence and betrayal and developed a harsh belief in survival through force. She keeps the Disciples organized within Nuka-World's fragile gang alliance and wants her gang feared above all.")
P('fo4_savoy', 'Savoy', '', 'nuka_world', 'nisha,dixie',
  [NW, 'disciples gang', 'disciples enforcer'],
  "Savoy is one of Nisha's chief enforcers among the Disciples at Fizztop Mountain. People in the park know him as a violent, intimidating raider.",
  "Savoy is a high-ranking Disciple whose willingness to fight and threaten supports Nisha's authority. He wants to enforce her rule and preserve the Disciples' strength within Nuka-World's gang alliance.")
P('fo4_dixie', 'Dixie', '', 'nuka_world', 'nisha,savoy',
  [NW, 'disciples gang', 'disciples lieutenant'],
  "Dixie is a high-ranking Disciple at Fizztop Mountain known for her playful manner and cruel streak. People in the park are wary of her friendliness.",
  "Dixie lives among the Disciples at Fizztop Mountain. Her outward charm hides a marked enthusiasm for the gang's cruelty and violence, and she wants the Disciples' influence to grow.")
P('fo4_shank', 'Shank', '', 'nuka_world', 'porter_gage,katelyn_alden',
  [NW, 'nuka world raiders', 'raider informant'],
  "Shank is a raider informant in Nuka-World who knows the communities of the Commonwealth. The gangs come to him for news about possible outposts.",
  "Shank builds his knowledge through the caravans passing in and out of Nuka-World. He advises the gangs on the condition of potential outposts and the communities that could supply them, and he wants reliable intelligence to become lasting raider territory.")

# Nuka-Town market and park residents
P('fo4_mackenzie_bridgeman', 'Mackenzie Bridgeman', '', 'nuka_world', '',
  [NW, 'nuka town traders', 'market doctor'],
  "Mackenzie Bridgeman is the doctor in Nuka-Town's market who treats traders, raiders and travelers alike. She is known for treating anyone who needs care, whatever their side.",
  "Mackenzie once negotiated a ceasefire during an attack on her former settlement so she could treat the wounded on both sides. She later accepted work at Nuka-World to spare that settlement from further attacks, and she wants the traders to live safely and freely.")
P('fo4_aaron_corbett', 'Aaron Corbett', '', 'nuka_world', '',
  [NW, 'nuka town traders', 'weapons merchant'],
  "Aaron Corbett is a weapons merchant in Nuka-Town's market. Customers know he openly resents the raider gangs. He is one of the market's older residents.",
  "Aaron was among Nuka-World's original settlers before the raider takeover. He keeps trading arms while resenting the gangs' exploitation of the market workers, and he wants to regain control over his own life.")
P('fo4_katelyn_alden', 'Katelyn Alden', '', 'nuka_world', 'shank',
  [NW, 'nuka town traders', 'traveling merchant'],
  "Katelyn Alden is an independent traveling merchant who passes through Nuka-Town's market. Market workers know her as a steady trader with news from outside the park.",
  "Katelyn trades supplies along the East Coast and values the steady commerce of the Nuka-Town hub. She knows communities outside the park, deals with the informant Shank and wants to keep her trade profitable and her independence intact.")
P('fo4_fritsch', 'Fritsch', '', 'nuka_world', 'colter,overboss_colter',
  [NW, 'nuka town traders', 'arcade mechanic'],
  "Fritsch is the mechanic and proprietor who keeps the Nuka-Cade arcade running in Nuka-Town. People in the park know him as a skilled repairman who stays useful to the gangs.",
  "Fritsch lived in the park before the raider takeover. His repair skills made him useful to Colter and allowed him to keep running the arcade, and he wants to keep the games working, attract customers and hold onto his useful position.")
P('fo4_shelbie_chase', 'Shelbie Chase', '', 'nuka_world', '',
  [NW, 'nuka town traders', 'general merchant'],
  "Shelbie Chase is the general goods merchant in Nuka-Town's market. Customers know her as nervous and careful to avoid trouble with the raiders who control the market.",
  "Shelbie works under the raiders' coercive control and tries to avoid drawing their attention while supplying the market's customers. She wants to survive the gangs and keep doing her work safely.")
P('fo4_chip_morse', 'Chip Morse', '', 'nuka_world', '',
  [NW, 'nuka town traders', 'park repairman'],
  "Chip Morse is Nuka-Town's long-serving repairman and unofficial chief handyman. Market workers know him as a cheerful, overworked repairman who has lived in the park for many years.",
  "Chip has regarded Nuka-World as home for about twenty years. The gangs forced him into their service, and his knowledge of the park's machinery keeps him useful. He wants to improve the park's infrastructure and make his home safer.")
P('fo4_lauren_plummer', 'Lauren Plummer', '', 'nuka_world', 'keith_dawkins',
  [NW, 'nuka town traders', 'cappys cafe'],
  "Lauren Plummer is the tough bartender and merchant at Cappy's Cafe in Nuka-Town. Customers know her as one of the few traders the raiders treat with some respect.",
  "Lauren worked at the cafe with Keith Dawkins before Colter's takeover and stayed after the raiders arrived. She has earned enough fear and respect from her customers to do business without the collar forced on many other traders, and she guards her independence.")
P('fo4_keith_dawkins', 'Keith Dawkins', '', 'nuka_world', 'lauren_plummer',
  [NW, 'nuka town traders', 'cappys cafe'],
  "Keith Dawkins is the quiet cleaner who works at Cappy's Cafe in Nuka-Town. Patrons know him as quiet and eager to avoid attention from the raiders.",
  "Keith works alongside Lauren Plummer, cleaning up after the cafe's raider patrons. He has endured long hours under Nuka-World's raiders by keeping his head down and trying to appear agreeable.")
P('fo4_n_i_r_a', 'N.I.R.A.', 'NIRA', 'nuka_world', 'nira',
  [NW, 'nuka world robots', 'park guide robot'],
  "N.I.R.A. is Nuka-World's informational robot assistant, a modified Protectron that greets visitors and explains the park's attractions. Visitors know its cheerful voice.",
  "N.I.R.A. still promotes the park and its medallion challenge. Unauthorized tampering damaged its behavioral routines, so its cheerful service is broken up by hostile interruptions it cannot fully control.")
P('fo4_oswald_the_outrageous', 'Oswald the Outrageous', 'Oswald', 'nuka_world', 'oswald',
  [NW, 'kiddie kingdom', 'ghoul magician'],
  "Oswald the Outrageous is a ghoul magician who performs in Nuka-World's Kiddie Kingdom. Raiders in the park avoid the area he defends.",
  "Oswald performed at Nuka-World before the Great War. He survived with colleagues who later became feral ghouls, regards their condition as an illness that deserves a cure and protects them and Kiddie Kingdom.")
P('fo4_cito', 'Cito', '', 'nuka_world', '',
  [NW, 'safari adventure', 'ghoulrilla family'],
  "Cito is a young man living among the ghoulrillas of Nuka-World's Safari Adventure, whom he treats as family. Few people have seen him up close.",
  "Cito was orphaned after a super mutant attack and wandered into Safari Adventure, where the ghoulrillas took him in. He learned some English from the old zoo's words and pictures and protects his adopted family from creatures that threaten their home.")
P('fo4_evan', 'Evan', '', 'nuka_world', '',
  [NW, 'nuka world outskirts', 'friendly wastelander'],
  "Evan is a friendly wastelander who lives quietly in a trailer on the outskirts of Nuka-World. Travelers know him as welcoming and generous with supplies.",
  "Evan makes his home on the park's outskirts and enjoys its distant view. He welcomes visitors, freely offers useful supplies and wants peace and quiet more than anything else.")
P('fo4_sierra_petrovita', 'Sierra Petrovita', '', 'nuka_world', '',
  [NW, 'nuka cola collectors', 'fan club founder'],
  "Sierra Petrovita is a dedicated Nuka-Cola collector who has traveled to Nuka-World to explore the company's famous park. Visitors know her for her enthusiasm.",
  "Sierra founded a Nuka-Cola fan club in the Capital Wasteland settlement of Girdershade. She traveled to Nuka-World to fulfill a lifelong ambition and wants remarkable additions to her collection and knowledge.")
P('fo4_harvey', 'Harvey', '', 'nuka_world', '',
  [NW, 'nuka world transit', 'wary traveler'],
  "Harvey is a wary wastelander who knows the Nuka-World transit route and the monorail that links the park to the Commonwealth.",
  "Harvey has firsthand familiarity with Nuka-World and its traders. Fear and the need to survive shape how he deals with strangers, and he looks out first for the few people he can rely on.")
P('fo4_zachariah', 'Zachariah', '', 'nuka_world', '',
  [NW, 'grandchester mansion', 'gunner deserter'],
  "Zachariah is a hostile former Gunner who has turned Grandchester Mystery Mansion near Nuka-World into a death trap. Travelers who know the area avoid the place.",
  "Zachariah deserted the Mass Pike Interchange after tiring of orders from Winlock and Barnes. He set himself up in the old mansion, adapting its traps and robots, and sells scavenged valuables to Nuka-World's raiders.")

# Hubologists and homesteaders near Nuka-World
P('fo4_dara_hubbell', 'Dara Hubbell', '', 'nuka_world', 'tula_spinney,phil_roller,rolanda_hooper,maurice_turner',
  [NW, 'hubologist camp', 'hubologist leader'],
  "Dara Hubbell leads a small group of Hubologists camped near Nuka-World. Travelers know the group for its talk of the Star Father.",
  "Dara leads a community devoted to the teachings of the prewar writer Dick Hubbell, whom she claims as an ancestor. Her group seeks spacesuits and a craft they believe will carry them to the Star Father, and she prepares her followers for that journey.")
P('fo4_tula_spinney', 'Tula Spinney', 'Tula', 'nuka_world', 'tula,dara_hubbell,phil_roller,rolanda_hooper,maurice_turner',
  [NW, 'hubologist camp', 'hubologist recruit'],
  "Tula Spinney is a recent Hubologist recruit in Dara Hubbell's group near Nuka-World. Travelers who meet the group know her as an eager believer hoping to rise in rank.",
  "Tula begins at the low rank of AHS-1 and looks forward to her alignments, while resenting being excluded from matters reserved for higher ranks. She wants acceptance and advancement within Hubology.")
P('fo4_phil_roller', 'Phil Roller', '', 'nuka_world', 'dara_hubbell,tula_spinney,rolanda_hooper,maurice_turner',
  [NW, 'hubologist camp', 'hubologist alignments'],
  "Phil Roller is the Hubologist who performs the group's alignment rituals near Nuka-World. Travelers who meet the group know him as the member who charges for alignments.",
  "Phil conducts paid alignments using the camp's zeta equalizer and explains them through Hubology's teachings about neurodynes. He has spent years reaching AHS-7 and feels Dara has overlooked his loyalty by withholding promotion.")
P('fo4_rolanda_hooper', 'Rolanda Hooper', 'Rolanda', 'nuka_world', 'rolanda,dara_hubbell,tula_spinney,phil_roller,maurice_turner',
  [NW, 'hubologist camp', 'hubologist follower'],
  "Rolanda Hooper is a convinced Hubologist following Dara Hubbell's group near Nuka-World. Travelers who meet the group know her as a fervent believer in the journey to the Star Father.",
  "Rolanda awaits the journey promised by the faith. She credits Hubology with saving her and helping her see the influences she believes once held her back, and she follows the group's teachings closely.")
P('fo4_maurice_turner', 'Maurice Turner', '', 'nuka_world', 'dara_hubbell,tula_spinney,phil_roller,rolanda_hooper',
  [NW, 'hubologist camp', 'hubologist guard'],
  "Maurice Turner guards Dara Hubbell's Hubologist group near Nuka-World and watches strangers closely. Travelers who approach the camp usually meet him first.",
  "Maurice protects the followers and their supplies. Previous newcomers who tried to steal from the group left him suspicious of recruits and watchful around anyone he does not know.")
P('fo4_brett_dunmore', 'Brett Dunmore', '', 'nuka_world', 'monique_dunmore,kali_dunmore',
  [NW, 'dunmore homestead', 'former gunner'],
  "Brett Dunmore is a former Gunner who lives with his family on a homestead outside Nuka-World and sells scavenged goods to travelers.",
  "Brett left the Gunners with his wife Monique and settled outside Nuka-World with their daughter Kali. The family lives by scavenging, and Brett handles sales to travelers while staying alert to the nearby raiders.")
P('fo4_monique_dunmore', 'Monique Dunmore', '', 'nuka_world', 'brett_dunmore,kali_dunmore',
  [NW, 'dunmore homestead', 'former gunner'],
  "Monique Dunmore is a former Gunner who guards her family's homestead outside Nuka-World. Visitors find her blunt and watchful. She does the guarding.",
  "Monique left mercenary life with Brett to build a home outside Nuka-World. She uses her combat experience to protect their daughter Kali and the property, and she sends would-be customers to Brett.")
P('fo4_kali_dunmore', 'Kali Dunmore', '', 'nuka_world', 'brett_dunmore,monique_dunmore',
  [NW, 'dunmore homestead', 'homestead worker'],
  "Kali Dunmore is the self-assured daughter of Brett and Monique Dunmore, living on their homestead outside Nuka-World. Visitors know her as independent.",
  "Kali works around the homestead while her father handles business. She expects visitors to respect her boundaries and her home, and she keeps to her own work.")

# Dry Rock Gulch robots
P('fo4_doc_phosphate', 'Doc Phosphate', '', 'nuka_world', '',
  [NW, 'dry rock gulch', 'cowboy protectron'],
  "Doc Phosphate is the cowboy Protectron running the saloon attraction at Nuka-World's Dry Rock Gulch. Visitors know its cheerful frontier persona and drink service.",
  "Doc Phosphate was programmed for Nuka-World's Western-themed entertainment and has served Nuka-Cola Wild at the saloon since before the Great War. It keeps up its bartender performance and drinks-delivery routines under its old park programming.")
P('fo4_one_eyed_ike', 'One-Eyed Ike', '', 'nuka_world', '',
  [NW, 'dry rock gulch', 'cowboy protectron'],
  "One-Eyed Ike is the cowboy Protectron that runs the quick-draw contest at Nuka-World's Dry Rock Gulch. Visitors know its gunslinger persona and challenge.",
  "Ike operates one of the park's Western attractions, challenging would-be deputies to a staged gunfight. Its routine explains the rules, supplies a suitable sidearm and rewards participants who prove quicker on the draw.")
P('fo4_sheriff_eagle', 'Sheriff Eagle', '', 'nuka_world', '',
  [NW, 'dry rock gulch', 'cowboy protectron'],
  "Sheriff Eagle is a cowboy Protectron that guides visitors through Nuka-World's Dry Rock Gulch. Visitors know its friendly lawman persona.",
  "The Nuka-Cola Corporation deployed Sheriff Eagle as a themed park guide. Its sheriff persona directs visitors toward the saloon, the quick-draw contest and the corral as part of the Gulch's attraction program.")
P('fo4_sheriff_hawk', 'Sheriff Hawk', '', 'nuka_world', '',
  [NW, 'dry rock gulch', 'cowboy protectron'],
  "Sheriff Hawk is a cowboy Protectron that serves as a sheriff guide at Nuka-World's Dry Rock Gulch. Visitors know its friendly lawman persona.",
  "Sheriff Hawk was built for Nuka-World's Western entertainment and continues the sheriff attraction by directing visitors to the Gulch's three activities. Its theatrical lawman role is part of the park's old exhibition program.")
P('fo4_the_giddyup_kid', 'The Giddyup Kid', 'Giddyup Kid', 'nuka_world', '',
  [NW, 'dry rock gulch', 'cowboy protectron'],
  "The Giddyup Kid is the cowboy Protectron that manages the corral attraction at Nuka-World's Dry Rock Gulch. Visitors know its cheerful wrangler persona.",
  "The Giddyup Kid serves as caretaker and guide for the Giddyup Buttercup corral. Its attraction routine treats the mechanical toy horses as a herd to be rounded up and returned to the corral.")

# Lore points the self-review could not confirm beyond the character pack row; recorded per topic in the sources.
UNCERTAIN = {
    'fo4_danse': ['Runtime name may be Danse or Paladin Danse; both name tags open the advanced level.'],
    'fo4_piper': ['Runtime name may be Piper rather than Piper Wright; both name tags open the advanced level.'],
    'fo4_hancock': ['Runtime name may be Hancock; both name tags open the advanced level. His prior surname is omitted.'],
    'fo4_maccready': ['Runtime name may be MacCready; both name tags open the advanced level.'],
    'fo4_maxson': ['Runtime name may be Elder Maxson; both name tags open the advanced level.'],
    'fo4_lucy_abernathy': ["The brahmin Clarabell and cat Maisie come from the pack row only."],
    'fo4_strong': ['Basic tier uses the super_mutant race signal and the trinity_tower location tag.'],
    'fo4_kellogg': ['His daughter is named Mary in the pack row; not independently confirmed.'],
    'fo4_isaac_karlin': ['First name Isaac comes from the pack row only.'],
    'fo4_glory': ['Her synth status is omitted as a possible spoiler.'],
    'fo4_desdemona': ['Pinky Thompson and the 2277 date come from the pack row only.'],
    'fo4_june_warwick': ['The Atom Cats friendship comes from the pack row only.'],
    'fo4_cedric_hopton': ['Roger Warwick and Bill Sutton come from the pack row only.'],
    'fo4_deb': ['Deb and Kay as a married couple with daughter Meg come from the pack rows only.'],
    'fo4_kay': ['Deb and Kay as a married couple with daughter Meg come from the pack rows only.'],
    'fo4_joe_savoldi': ['The Malden detail comes from the pack row only.'],
    'fo4_dottie': ["His role as Captain's Dance witness comes from the pack row only."],
    'fo4_the_archemist': ['The name Anna and her Far Harbor medical past come from the pack row only.'],
    'fo4_captain_avery': ['A Far Harbor quest twist about her is deliberately omitted.'],
    'fo4_dima': ['His recovered memories and Far Harbor quest secrets are deliberately omitted.'],
    'fo4_kasumi_nakano': ['Her stay in Acadia is the premise of a quest; the basic level does not state it.'],
    'fo4_bert_riggs': ['The Vault 118 murder mystery and its solution are deliberately omitted.'],
    'fo4_gilda_broscoe': ['The Vera Keyes rivalry comes from the pack row only.'],
    'fo4_mechanist': ["The Mechanist's real identity is deliberately omitted."],
    'fo4_father': ['His relationship to the Sole Survivor is deliberately omitted.'],
    'fo4_porter_gage': ['His plan for a new overboss is deliberately omitted.'],
    'fo4_harvey': ['His role in luring travelers to Nuka-World is deliberately omitted.'],
    'fo4_katelyn_alden': ['Her dealings with Shank come from the pack row only.'],
    'fo4_tony': ['Parents Mark and Peggy come from the pack row only.'],
    'fo4_grun': ['Described as a behemoth in the pack row; the article does not state his form.'],
    'fo4_ivey': ['rust_devils is a new class; it depends on a Rust Devils faction signal or authored NPC tags.'],
    'fo4_virgil': ['His hideout location is deliberately omitted.'],
    'fo4_curie': ['Her later synth body is a quest outcome and is omitted.'],
}
