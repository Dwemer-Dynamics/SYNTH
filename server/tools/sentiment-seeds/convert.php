<?php

/**
 * Deterministic converter: turns legacy NPC biography relationships JSON into synth-sentiment-seed-1 documents.
 *
 *   php tools/sentiment-seeds/convert.php <old file (.csv|.json)> <new file (.csv|.json)>
 *
 * Legacy relationships JSON ({name: {aff -100..100, type, relation, note, best?, worst?}}) becomes a "sentiments"
 * column/field holding a SentimentSeed::FORMAT (`synth-sentiment-seed-1`) document. Every other cell/field is kept.
 * Output always uses LF line endings. No LLM is called; the same input always produces the same output.
 * It prints counts (rows, entries, kept, dropped, rows_without_targets, evidence, invalid, kept_outside_catalog),
 * counts per type, the kept names outside the stock catalog, and the SHA-256 of the written file.
 *
 * Rules:
 * - Targets: only individual named NPCs are kept (see Person matching); every group, faction, institution, generic
 *   NPC or creature kind, place, unnamed role or relative, god/abstract, and "Player" is dropped. A row whose
 *   targets are all dropped keeps a seed with an empty targets object (`{"format":"synth-sentiment-seed-1","targets":{}}`).
 * - Vector: each relationship type has a weight per dimension for positive affinity and one for negative affinity
 *   (RULES). A dimension is weight * |aff| rounded to the nearest multiple of 5 (halves up, clamped 0..100), so
 *   affinity 0 gives an all-zero vector.
 * - Evidence: only labels a seed may claim (Context or History source), from the type alone, with the legacy relation
 *   text as evidence (falling back to note, then type). Labels with descriptors get max(0, aff) (Familial, Professional)
 *   or |aff| (Indebted) as strength, rounded to the nearest multiple of 5 (halves up, clamped 0..100).
 * - Person matching: every kept target has kind "npc". "Player" is always dropped. A name in PERSON_NAMES is kept
 *   (including named companions, robots, and pets such as Dogmeat, Codsworth, Strong, and Curie). A name in
 *   CATALOG_KIND_NAMES (generic NPC, creature, or robot kinds) or UNNAMED_NAMES (unnamed roles or relatives) is
 *   dropped. Any other catalog NPC is kept. A name outside the catalog is dropped as a group or place when it is in
 *   GROUP_NAMES or PLACE_NAMES, joins names with " and " or " & ", ends in "faction", or when the head of the name
 *   (before " of ") has a last word that is a plural (ends in "s" but not "ss", "us", "is", or "as", and has no
 *   hyphen) or is in GROUP_WORDS, or a first word in GROUP_PREFIXES; as unnamed when it starts with a word in
 *   UNNAMED_FIRST_WORDS or names someone through someone else ("Sturges's Mother"); and as a god or abstract when it
 *   is in DEITY_NAMES. Every other name outside the catalog reads as one named individual and is kept.
 * - relation, note, best and worst are copied when they are non-blank text.
 * Every emitted seed is validated with SentimentSeed::validate(); any invalid entry or unknown type stops the run.
 */
declare(strict_types=1);

namespace Synth\Tools\SentimentSeeds;

use InvalidArgumentException;
use RuntimeException;
use Synth\Managers\SentimentManager\SentimentClassifier;
use Synth\Managers\SentimentManager\SentimentSeed;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../lib/autoload.php';

// type => [positive weights, negative weights, evidence label or null]
const RULES = [
    'familial' => [['Love' => .9, 'Affection' => .9, 'Loyalty' => .85, 'Trust' => .8, 'Protectiveness' => .6],
        ['Resentment' => .8, 'Distrust' => .6, 'Contempt' => .4], 'Familial'],
    'kinship' => [['Affection' => .8, 'Loyalty' => .8, 'Trust' => .7, 'Love' => .5],
        ['Resentment' => .7, 'Distrust' => .6], 'Family-like'],
    'romantic' => [['Love' => .95, 'Affection' => .9, 'Desire' => .85, 'Trust' => .6, 'Loyalty' => .6],
        ['Resentment' => .7, 'Jealousy' => .5, 'Distrust' => .4], null],
    'crush' => [['Desire' => .8, 'Admiration' => .7, 'Affection' => .5, 'Love' => .4],
        ['Resentment' => .5, 'Jealousy' => .5], null],
    'ex' => [['Affection' => .5, 'Desire' => .3, 'Respect' => .3],
        ['Resentment' => .8, 'Distrust' => .6, 'Contempt' => .4], 'Ex-Lover'],
    'platonic' => [['Affection' => .8, 'Trust' => .75, 'Loyalty' => .5, 'Respect' => .4],
        ['Distrust' => .5, 'Resentment' => .4], null],
    'companion' => [['Affection' => .8, 'Trust' => .8, 'Loyalty' => .7, 'Protectiveness' => .5],
        ['Distrust' => .5, 'Resentment' => .4], null],
    'protective' => [['Protectiveness' => .95, 'Affection' => .7, 'Loyalty' => .5, 'Love' => .3],
        ['Protectiveness' => .5, 'Distrust' => .5], null],
    'professional' => [['Respect' => .8, 'Trust' => .6, 'Loyalty' => .3],
        ['Distrust' => .7, 'Resentment' => .5, 'Contempt' => .3], 'Professional'],
    'transactional' => [['Trust' => .4, 'Respect' => .3],
        ['Distrust' => .7, 'Resentment' => .4], 'Transactional'],
    'mentor' => [['Respect' => .85, 'Admiration' => .7, 'Trust' => .7, 'Gratitude' => .5, 'Loyalty' => .5],
        ['Resentment' => .6, 'Distrust' => .5], 'Mentor'],
    'student' => [['Protectiveness' => .5, 'Affection' => .5, 'Respect' => .4, 'Trust' => .4],
        ['Contempt' => .5, 'Distrust' => .4], 'Student'],
    'servant' => [['Loyalty' => .8, 'Submission' => .6, 'Respect' => .5],
        ['Submission' => .7, 'Fear' => .6, 'Resentment' => .6], 'Servant'],
    'client' => [['Trust' => .5, 'Respect' => .4, 'Affection' => .3],
        ['Distrust' => .6, 'Resentment' => .4], 'Client'],
    'patron' => [['Gratitude' => .6, 'Respect' => .6, 'Loyalty' => .5, 'Trust' => .4],
        ['Resentment' => .6, 'Distrust' => .5], 'Patron'],
    'indebted' => [['Gratitude' => .85, 'Loyalty' => .5, 'Trust' => .3],
        ['Resentment' => .6, 'Fear' => .4, 'Submission' => .4], 'Indebted'],
    'grateful' => [['Gratitude' => .95, 'Affection' => .5, 'Loyalty' => .5, 'Trust' => .5],
        ['Resentment' => .5], null],
    'fanatical' => [['Admiration' => .95, 'Loyalty' => .95, 'Submission' => .8, 'Respect' => .7, 'Love' => .4],
        ['Fear' => .6, 'Submission' => .6], null],
    'admirer' => [['Admiration' => .9, 'Respect' => .7, 'Affection' => .4],
        ['Jealousy' => .5, 'Resentment' => .4], null],
    'awed' => [['Admiration' => .9, 'Respect' => .8, 'Submission' => .4, 'Fear' => .2],
        ['Fear' => .7, 'Submission' => .4], null],
    'respect' => [['Respect' => .9, 'Admiration' => .6, 'Trust' => .4],
        ['Rivalry' => .5, 'Distrust' => .4], null],
    'curious' => [['Admiration' => .5, 'Trust' => .2],
        ['Distrust' => .4], null],
    'neutral' => [['Respect' => .3, 'Trust' => .3],
        ['Distrust' => .4, 'Contempt' => .3], null],
    'pitying' => [['Affection' => .5, 'Protectiveness' => .5],
        ['Contempt' => .6], null],
    'obsessed' => [['Desire' => .9, 'Admiration' => .8, 'Love' => .5, 'Jealousy' => .5],
        ['Jealousy' => .7, 'Desire' => .5, 'Hate' => .5], null],
    'jealous' => [['Jealousy' => .7, 'Admiration' => .4],
        ['Jealousy' => .9, 'Resentment' => .6], null],
    'rival' => [['Rivalry' => .9, 'Respect' => .6],
        ['Rivalry' => .9, 'Resentment' => .6, 'Distrust' => .4], null],
    'suspicious' => [['Distrust' => .4, 'Trust' => .2, 'Respect' => .2],
        ['Distrust' => .95, 'Fear' => .3, 'Resentment' => .3], null],
    'dismissive' => [['Contempt' => .3, 'Respect' => .2],
        ['Contempt' => .9, 'Distrust' => .3], null],
    'contempt' => [['Contempt' => .4],
        ['Contempt' => .95, 'Resentment' => .5, 'Hate' => .4], null],
    'estranged' => [['Affection' => .5, 'Love' => .3, 'Resentment' => .3],
        ['Resentment' => .85, 'Distrust' => .7, 'Hate' => .3], 'Estranged'],
    'betrayed' => [['Resentment' => .4, 'Distrust' => .4, 'Affection' => .3],
        ['Resentment' => .95, 'Distrust' => .9, 'Hate' => .6], 'Betrayed'],
    'fearful' => [['Fear' => .5, 'Respect' => .5, 'Submission' => .4],
        ['Fear' => .95, 'Distrust' => .6, 'Submission' => .4], null],
    'avoidant' => [['Distrust' => .3],
        ['Distrust' => .7, 'Fear' => .5], null],
    'enemy' => [['Rivalry' => .5, 'Distrust' => .5],
        ['Hate' => .8, 'Resentment' => .8, 'Distrust' => .9, 'Contempt' => .5], null],
    'nemesis' => [['Rivalry' => .8, 'Distrust' => .6],
        ['Hate' => .95, 'Resentment' => .9, 'Distrust' => .95, 'Contempt' => .6, 'Rivalry' => .5], null],
    'predatory' => [['Desire' => .6, 'Contempt' => .4],
        ['Contempt' => .8, 'Desire' => .5, 'Hate' => .3], null],
];

const HISTORY_LABELS = ['Ex-Lover', 'Estranged', 'Betrayed'];
const STRENGTH_LABELS = ['Familial' => 'positive', 'Professional' => 'positive', 'Indebted' => 'magnitude'];

// Fallout 4 and generic group nouns (matched against the last word before " of ").
const GROUP_WORDS = [
    'family', 'clan', 'guild', 'company', 'order', 'council', 'house', 'brotherhood', 'pack', 'tribe', 'cult',
    'circle', 'community', 'population', 'band', 'gang', 'crew', 'staff', 'folk', 'townsfolk', 'people', 'children',
    'village', 'hierarchy', 'leadership', 'authority', 'guard', 'forces', 'watch', 'men', 'townspeople', 'garrison',
    'faculty', 'underground', 'settlement', 'network', 'team', 'herd', 'wildlife', 'cattle', 'faithful', 'force',
    'camp', 'line', 'faction', 'organization', 'militia', 'security', 'caravan', 'syndicate', 'corps', 'division',
    'railroad', 'minutemen', 'institute', 'gunners', 'raiders', 'triggermen', 'settlers', 'doctors', 'traders',
    'scavengers', 'enclave', 'acadia', 'harbormen', 'disciples', 'operators', 'atom', 'vault', 'synths', 'ghouls',
    'mutants', 'mercenaries', 'merchants', 'citizens', 'residents', 'fishermen', 'nobility', 'navy', 'retinue',
    'pair', 'spawn', 'poor', 'enforcement', 'group', 'non-believers', 'church', 'congregation', 'flock', 'squad',
    'patrol', 'platoon', 'regiment', 'brigade', 'unit', 'chapter', 'cell', 'bureau', 'department', 'agency',
    'corporation', 'corp', 'industries', 'mob', 'crowd', 'coalition', 'alliance', 'league', 'union', 'federation',
    'republic', 'government', 'military', 'army', 'police', 'posse', 'robots', 'creatures', 'beasts', 'animals',
    'brahmin', 'trappers', 'zealots', 'forged', 'hubologists', 'wastelanders', 'survivors', 'dwellers', 'refugees',
    'slaves', 'slavers', 'coursers', 'locals', 'outsiders', 'strangers', 'travelers', 'travellers',
];

// First words that mark a group or institution ("Brotherhood of Steel", "Vault 81", "Children of Atom").
const GROUP_PREFIXES = [
    'brotherhood', 'children', 'church', 'railroad', 'minutemen', 'institute', 'gunners', 'raiders', 'triggermen',
    'order', 'cult', 'tribe', 'clan', 'house', 'citizens', 'residents', 'settlers', 'doctors', 'traders', 'vault',
    'commonwealth', 'wasteland',
];

// Explicit faction, organization, and collective names.
const GROUP_NAMES = [
    'the brotherhood', 'brotherhood of steel', 'the railroad', 'the minutemen', 'commonwealth minutemen',
    'the institute', 'the enclave', 'the pack', 'the disciples', 'the operators', 'children of atom',
    'church of the children of atom', 'the forged', 'the atom cats', 'atom cats', 'diamond city security',
    'gunners', 'triggermen', 'rust devils', 'super mutants', 'feral ghouls', 'vault-tec', 'vault-tec corporation',
    'robco', 'robco industries', 'general atomics', 'west tek', 'nuka-cola corporation', 'hubologists',
    'pillars of the community', 'recon squad gladius', 'new california republic', 'ncr', "caesar's legion",
];

// Settlements, vaults, landmarks, and regions named as targets.
const PLACE_NAMES = [
    'commonwealth', 'the commonwealth', 'sanctuary', 'sanctuary hills', 'red rocket', 'concord', 'diamond city',
    'goodneighbor', 'bunker hill', 'covenant', 'the castle', 'fort independence', 'the prydwen', 'prydwen',
    'boston airport', 'cambridge police station', 'old north church', 'railroad hq', 'cit ruins',
    'the glowing sea', 'glowing sea', 'vault 111', 'vault 81', 'vault 88', 'vault 95', 'vault 75', 'vault 114',
    'far harbor', 'acadia', 'the nucleus', 'nucleus', 'nuka-world', 'nuka world', 'nuka-town', 'nuka-town usa',
    'fizztop grille', 'memory den', 'the third rail', 'third rail', 'dugout inn', 'combat zone', 'libertalia',
    'quincy', 'salem', 'spectacle island', 'abernathy farm', 'finch farm', 'warwick homestead', 'the slog',
    'graygarden', 'egret tours marina', "hangman's alley", 'starlight drive-in', 'tenpines bluff',
    'oberland station', 'greentop nursery', 'nordhagen beach', 'somerville place', 'murkwater construction site',
    'sunshine tidings co-op', 'jamaica plain', 'croup manor', 'kingsport lighthouse', 'coastal cottage',
    'outpost zimonja', 'boston', 'capital wasteland', 'mojave', 'new vegas', 'rivet city', 'megaton', 'the pitt',
];

// Generic NPC, creature, and robot kinds (not one named individual).
const CATALOG_KIND_NAMES = [
    'raider', 'raider psycho', 'raider survivalist', 'raider veteran', 'raider scum', 'settler', 'gunner',
    'gunner private', 'gunner corporal', 'gunner sergeant', 'gunner commander', 'guard', 'diamond city guard',
    'diamond city security guard', 'goodneighbor guard', 'bunker hill guard', 'caravan guard', 'settlement guard',
    'vault guard', 'vault 81 guard', 'brotherhood knight', 'brotherhood paladin', 'brotherhood scribe',
    'brotherhood initiate', 'brotherhood aspirant', 'brotherhood lancer', 'brotherhood soldier', 'minuteman',
    'railroad agent', 'railroad heavy', 'synth', 'gen 1 synth', 'gen 2 synth', 'synth trooper', 'synth strider',
    'courser', 'institute scientist', 'institute courser', 'scavenger', 'triggerman', 'forged', 'rust devil',
    'child of atom', 'zealot', 'disciple', 'operator', 'pack raider', 'trapper', 'harborman', 'mercenary',
    'drifter', 'traveler', 'traveller', 'caravan worker', 'provisioner', 'vault dweller', 'ghoul', 'feral ghoul',
    'glowing one', 'super mutant', 'super mutant brute', 'super mutant master', 'super mutant overlord',
    'super mutant suicider', 'behemoth', 'super mutant behemoth', 'dog', 'mongrel', 'mongrel dog', 'attack dog',
    'junkyard dog', 'mutant hound', 'cat', 'brahmin', 'pack brahmin', 'radstag', 'yao guai', 'yaoguai',
    'deathclaw', 'mirelurk', 'mirelurk king', 'mirelurk queen', 'mirelurk hunter', 'radscorpion', 'molerat',
    'mole rat', 'bloatfly', 'bloodbug', 'stingwing', 'radroach', 'gulper', 'angler', 'fog crawler', 'hermit crab',
    'wolf', 'gorilla', 'synth gorilla', 'robot', 'protectron', 'mr. handy', 'mr handy', 'mister handy',
    'miss nanny', 'mr. gutsy', 'mr gutsy', 'mister gutsy', 'assaultron', 'sentry bot', 'eyebot', 'robobrain',
    'turret',
];

// Targets that name an unnamed role, title, or relative (including player stand-ins).
const UNNAMED_NAMES = [
    'player', 'the player', 'sole survivor', 'the sole survivor',
    'mother', 'brother', 'sister', 'son', 'daughter', 'grandfather', 'grandmother', 'uncle', 'aunt', 'cousin',
    'wife', 'husband', 'spouse', 'child', 'unborn child', 'parent', 'sibling',
    'captain', 'guard captain', 'security captain', 'captain of the guard', 'mayor', 'mayor of diamond city',
    'mayor of goodneighbor', 'overseer', 'vault overseer', 'elder', 'general', 'minutemen general', 'director',
    'institute director', 'paladin', 'scribe', 'knight', 'sentinel', 'proctor', 'vendor', 'merchant', 'trader',
    'shopkeeper', 'innkeeper', 'bartender', 'barmaid', 'doctor', 'medic', 'surgeon', 'nurse', 'scientist',
    'mechanic', 'engineer', 'blacksmith', 'armorer', 'weaponsmith', 'farmer', 'hunter', 'cook', 'chef', 'cleaner',
    'janitor', 'teacher', 'preacher', 'pastor', 'priest', 'confessor', 'bodyguard', 'handler', 'informant',
    'contact', 'client', 'customer', 'patron', 'buyer', 'seller', 'broker', 'dealer', 'smuggler', 'spy', 'agent',
    'scout', 'sniper', 'soldier', 'trooper', 'officer', 'commander', 'lieutenant', 'sergeant', 'corporal',
    'private', 'chief', 'boss', 'leader', 'raider boss', 'raider leader', 'gang leader', 'caravan leader',
    'settlement leader', 'contract target', 'bounty target', 'old flame', 'stranger', 'outsider', 'newcomer',
    'neighbor', 'neighbour', 'partner', 'assistant', 'apprentice', 'intern', 'patient', 'prisoner', 'captive',
    'hostage', 'victim', 'witness', 'suspect', 'killer', 'murderer', 'thief', 'pickpocket', 'beggar', 'drunk',
    'gambler', 'chem dealer', 'chems dealer', 'scrap dealer', 'junk dealer', 'water merchant', 'caravan master',
    'brahmin driver',
];

// First words of an unnamed target ("Unnamed Mother", "Local Doctors", "Late Wife", "His Father").
const UNNAMED_FIRST_WORDS = [
    'unknown', 'unnamed', 'deceased', 'late', 'former', 'previous', 'fellow', 'local', 'missing', 'intended',
    'personal', 'adoptive', 'his', 'her', 'their', 'my', 'any', 'other', 'random', 'generic', 'nearby',
    'wandering', 'traveling', 'travelling', 'hired', 'paid', 'rival', 'enemy', 'friendly', 'hostile', 'passing',
    'stray', 'wild', 'feral',
];

// Deities, cosmic entities, and abstract ideals (never an individual NPC).
const DEITY_NAMES = [
    'atom', 'glow', 'the glow', 'god', 'the lord', 'mother of the fog', 'ug-qualtoth', 'interloper',
    'hubology', 'the hub', 'star father', 'providence', 'fate', 'destiny', 'fortune', 'justice', 'liberty',
    'freedom', 'science', 'humanity', 'mankind', 'technology', 'pre-war america', 'america', 'the wasteland',
    'wasteland',
];

// Named Fallout 4 individuals, companions, robots, and named pets (including names that read as plurals or titles).
const PERSON_NAMES = [
    'sturges', 'travis', 'travis miles', 'marcus', 'silas', 'desdemona', 'paladin danse', 'danse',
    'elder maxson', 'arthur maxson', 'proctor ingram', 'proctor teagan', 'proctor quinlan', 'scribe haylen',
    'knight rhys', 'rhys', 'knight-captain cade', 'knight captain cade', 'lancer-captain kells',
    'lancer captain kells', 'senior scribe neriah', 'preston', 'preston garvey', 'nick valentine', 'piper',
    'piper wright', 'john hancock', 'hancock', 'robert maccready', 'maccready', 'deacon', 'cait', 'curie',
    'strong', 'codsworth', 'dogmeat', 'x6-88', 'ada', 'old longfellow', 'porter gage', 'mama murphy',
    'marcy long', 'jun long', 'ronnie shaw', 'tinker tom', 'doctor carrington', 'drummer boy', 'glory',
    'father', 'shaun', 'kellogg', 'conrad kellogg', 'virgil', 'brian virgil', 'madison li', 'allie filmore',
    'doctor amari', 'amari', 'kent connolly', 'magnolia', 'fahrenheit', 'bobbi no-nose', 'daisy', 'kl-e-0',
    'arturo rodriguez', 'myrna', 'percy', 'mayor mcdonough', 'ellie perkins', 'vadim bobrov', 'yefim bobrov',
    'sheffield', 'solomon', 'doctor sun', 'doctor crocker', 'moe cronin', 'polly', 'becky fallon', 'abbot',
    'abbott', 'geneva', 'danny sullivan', 'trashcan carla', 'cricket', 'lucas miller', 'doc weathers', 'kessler',
    'deb', 'old man stockton', 'joe savoldi', 'tony savoldi', 'edward deegan', 'jack cabot', 'lorenzo cabot',
    'emogene cabot', 'wilhelmina cabot', 'pickman', 'honest dan', 'amelia stockton', 'dr. chambers', 'dr chambers',
    'penny fitzgerald', 'dima', 'kasumi nakano', 'kenji nakano', 'rei nakano', 'captain avery', 'allen lee',
    'small bertha', 'teddy wright', 'the mariner', 'high confessor tektus', 'high confessor tectus',
    'grand zealot richter', 'colter', 'mason', 'nisha', 'mags black', 'william black', 'sierra petrovita',
    'overseer barstow', 'the mechanist', 'mechanist', 'isabel cruz', 'takahashi', 'whitechapel charlie',
    'miss edna', 'mister zwicky', 'vault-tec rep', 'sheng kawolski', 'alexis combes', 'erin combes',
    'holt combes', 'bert riggs', 'keith dawkins', 'sparks', 'shades', 'hurtz', 'captain ironsides',
    'professor goodfeels', 'deezer', 'drinking buddy', 'ashes', 'maisie', 'gracie', 'mishka', 'erickson',
    'uncle ken', 'one-eyed ike', 'sheriff eagle', 'sheriff hawk', 'the giddyup kid', 'security chief andersen',
];

// A value rounded to the nearest multiple of 5, halves up, clamped 0..100; the inner round() drops float noise such as 17.4999999.
function roundToFive(float|int $value): int
{
    return max(0, min(100, (int) (round(round($value, 6) / 5, 0, PHP_ROUND_HALF_UP) * 5)));
}

/**
 * Returns 'catalog' for a catalog NPC, 'outside' for a named individual outside the catalog, and null for a group,
 * faction, institution, generic NPC/creature/robot kind, place, unnamed role or relative, deity/abstract, or player.
 *
 * @param array<string, true> $catalogNames
 */
function personMatch(string $name, array $catalogNames = []): ?string
{
    $lower = mb_strtolower(trim($name), 'UTF-8');
    if ($lower === '' || $lower === 'player') {
        return null;
    }
    $codename = preg_replace('/\s+/', '_', $lower) ?? $lower;
    $inCatalog = isset($catalogNames[$codename]) || isset($catalogNames['fo4_' . $codename]);
    if (in_array($lower, PERSON_NAMES, true)) {
        return $inCatalog ? 'catalog' : 'outside';
    }
    if (in_array($lower, CATALOG_KIND_NAMES, true) || in_array($lower, UNNAMED_NAMES, true)) {
        return null;
    }
    if ($inCatalog) {
        return 'catalog';
    }
    // "Citizens of Diamond City" is read by its head, "Citizens"; "Vault 81" by its first word.
    $head = explode(' of ', $lower)[0];
    $words = preg_split('/\s+/', trim($head)) ?: [''];
    $last = (string) end($words);
    if (in_array($lower, GROUP_NAMES, true) || in_array($lower, PLACE_NAMES, true)
        || str_contains($lower, ' and ') || str_contains($lower, ' & ')
        || str_ends_with($lower, 'faction')
        || in_array($last, GROUP_WORDS, true) || in_array($words[0], GROUP_PREFIXES, true)
        || (str_ends_with($last, 's') && !str_contains($last, '-') && !preg_match('/(ss|us|is|as)$/', $last))) {
        return null;
    }
    // "Unnamed Mother" and "Sturges's Mother" name someone only through a generic role or someone else.
    if (in_array($words[0], UNNAMED_FIRST_WORDS, true) || str_contains($lower, "'s ")
        || in_array($lower, DEITY_NAMES, true)) {
        return null;
    }

    return 'outside';
}

/**
 * @param array<string, mixed> $legacy
 * @param array<string, true> $catalogNames
 * @param array<string, int> $counts
 * @param array<string, int> $types
 * @param array<string, true> $outsideCatalog
 */
function convertLegacyRelationships(
    string $ownerName,
    array $legacy,
    array $catalogNames,
    array &$counts,
    array &$types,
    array &$outsideCatalog = []
): string {
    $targets = [];
    foreach ($legacy as $name => $entry) {
        $name = (string) $name;
        $counts['entries'] = ($counts['entries'] ?? 0) + 1;
        $person = personMatch($name, $catalogNames);
        if ($person === null) {
            $counts['dropped'] = ($counts['dropped'] ?? 0) + 1;
            continue;
        }
        if ($person === 'outside') {
            $outsideCatalog[$name] = true;
        }
        if (!is_array($entry) || !isset($entry['type']) || !is_string($entry['type'])
            || !isset($entry['aff']) || (!is_int($entry['aff']) && !is_float($entry['aff']))) {
            throw new RuntimeException("Invalid legacy relationship entry ({$ownerName} -> {$name}).");
        }
        $type = strtolower(trim($entry['type']));
        $aff = $entry['aff'];
        [$positive, $negative, $label] = RULES[$type]
            ?? throw new RuntimeException("No rule for type '{$type}' ({$ownerName} -> {$name}).");
        $vector = SentimentClassifier::zeroVector();
        foreach ($aff < 0 ? $negative : $positive as $dimension => $weight) {
            $vector[$dimension] = roundToFive($weight * abs($aff));
        }
        $texts = array_filter(
            array_intersect_key($entry, array_flip(['relation', 'note', 'best', 'worst'])),
            static fn ($text): bool => is_string($text) && trim($text) !== ''
        );
        $evidence = [];
        if ($label !== null) {
            $record = [
                'type' => $label,
                'source' => in_array($label, HISTORY_LABELS, true) ? 'History' : 'Context',
                'evidence' => $texts['relation'] ?? $texts['note'] ?? $type,
            ];
            if (isset(STRENGTH_LABELS[$label])) {
                $record['strength'] = roundToFive(STRENGTH_LABELS[$label] === 'positive' ? max(0, $aff) : abs($aff));
            }
            $evidence[] = $record;
        }
        $targets[$name] = ['kind' => 'npc', 'vector' => $vector, 'evidence' => $evidence] + $texts;
        $types[$type] = ($types[$type] ?? 0) + 1;
        $counts['kept'] = ($counts['kept'] ?? 0) + 1;
        $counts['evidence'] = ($counts['evidence'] ?? 0) + count($evidence);
    }
    if ($targets === []) {
        $counts['rows_without_targets'] = ($counts['rows_without_targets'] ?? 0) + 1;
    }

    $seed = ['format' => SentimentSeed::FORMAT, 'targets' => (object) $targets];
    $json = json_encode($seed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    SentimentSeed::validate($json);

    return $json;
}

/** @return array<string, true> */
function loadCatalogNames(string $serverRoot): array
{
    $names = [];
    $csvPath = $serverRoot . '/data/fallout4_named_bios.csv';
    if (is_file($csvPath)) {
        $handle = fopen($csvPath, 'rb');
        if ($handle !== false) {
            $header = fgetcsv($handle, 0, ',', '"', '');
            $idx = is_array($header) ? array_search('npc_name', $header, true) : false;
            if ($idx !== false) {
                while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    $npc = strtolower(trim((string) ($row[$idx] ?? '')));
                    if ($npc !== '') {
                        $names[$npc] = true;
                        if (str_starts_with($npc, 'fo4_')) {
                            $names[substr($npc, 4)] = true;
                        }
                    }
                }
            }
            fclose($handle);
        }
    }

    return $names;
}

/** @return array{counts: array<string, int>, types: array<string, int>, kept_outside_catalog: list<string>, sha256: string} */
function convertCsvFile(string $source, string $target, array $catalogNames = []): array
{
    $content = is_file($source) ? file_get_contents($source) : false;
    if ($content === false) {
        throw new RuntimeException("Cannot read {$source}.");
    }
    $in = fopen('php://temp', 'r+b');
    fwrite($in, str_replace("\r\n", "\n", $content));
    rewind($in);

    $header = fgetcsv($in, 0, ',', '"', '');
    if (!is_array($header)) {
        fclose($in);
        throw new RuntimeException("CSV file {$source} has no header.");
    }
    $relIndex = array_search('relationships', $header, true);
    if ($relIndex === false) {
        $relIndex = array_search('sentiments', $header, true);
    }
    if ($relIndex === false) {
        fclose($in);
        throw new RuntimeException("CSV file {$source} has no relationships or sentiments column.");
    }
    $nameIndex = array_search('npc_name', $header, true);
    $header[$relIndex] = 'sentiments';

    $outRows = [$header];
    $counts = [
        'rows' => 0,
        'entries' => 0,
        'kept' => 0,
        'dropped' => 0,
        'rows_without_targets' => 0,
        'evidence' => 0,
        'invalid' => 0,
    ];
    $types = [];
    $outsideCatalog = [];
    while (($row = fgetcsv($in, 0, ',', '"', '')) !== false) {
        if ($row === [null] || $row === []) {
            continue;
        }
        $ownerName = $nameIndex !== false ? (string) ($row[$nameIndex] ?? '') : 'row';
        $raw = trim((string) ($row[$relIndex] ?? ''));
        if ($raw !== '') {
            try {
                $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($decoded)) {
                    throw new InvalidArgumentException('relationships must be a JSON object.');
                }
                $row[$relIndex] = (($decoded['format'] ?? null) === SentimentSeed::FORMAT)
                    ? SentimentSeed::encode($raw)
                    : convertLegacyRelationships(
                        $ownerName,
                        $decoded,
                        $catalogNames,
                        $counts,
                        $types,
                        $outsideCatalog
                    );
            } catch (\Throwable $error) {
                $counts['invalid']++;
                fwrite(STDERR, "{$ownerName}: {$error->getMessage()}\n");
                continue;
            }
        } else {
            $row[$relIndex] = '';
        }
        $outRows[] = $row;
        $counts['rows']++;
    }
    fclose($in);

    if ($counts['invalid'] > 0) {
        throw new RuntimeException("Nothing written: {$counts['invalid']} rows are invalid.");
    }

    $out = fopen('php://temp', 'r+b');
    foreach ($outRows as $row) {
        fputcsv($out, $row, ',', '"', '', "\n");
    }
    rewind($out);
    $output = str_replace("\r\n", "\n", (string) stream_get_contents($out));
    fclose($out);
    file_put_contents($target, $output);

    arsort($types);
    ksort($outsideCatalog);
    $counts['kept_outside_catalog'] = count($outsideCatalog);

    return [
        'counts' => $counts,
        'types' => $types,
        'kept_outside_catalog' => array_keys($outsideCatalog),
        'sha256' => hash('sha256', $output),
    ];
}

/** @return array{counts: array<string, int>, types: array<string, int>, kept_outside_catalog: list<string>, sha256: string} */
function convertJsonFile(string $source, string $target, array $catalogNames = []): array
{
    $content = is_file($source) ? file_get_contents($source) : false;
    if ($content === false) {
        throw new RuntimeException("Cannot read {$source}.");
    }
    $rows = json_decode(str_replace("\r\n", "\n", $content), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($rows)) {
        throw new RuntimeException("JSON file {$source} must decode to an array of rows.");
    }
    foreach ($rows as $row) {
        if (is_array($row) && isset($row['npc_name']) && is_string($row['npc_name'])) {
            $catalogNames[strtolower(trim($row['npc_name']))] = true;
        }
    }
    $counts = [
        'rows' => 0,
        'entries' => 0,
        'kept' => 0,
        'dropped' => 0,
        'rows_without_targets' => 0,
        'evidence' => 0,
        'invalid' => 0,
    ];
    $types = [];
    $outsideCatalog = [];
    $outRows = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            $outRows[] = $row;
            continue;
        }
        $ownerName = (string) ($row['npc_name'] ?? 'row');
        if (array_key_exists('relationships', $row)) {
            $raw = $row['relationships'];
            unset($row['relationships']);
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $row['sentiments'] = null;
            } else {
                try {
                    $decoded = is_string($raw) ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : $raw;
                    if (!is_array($decoded)) {
                        throw new InvalidArgumentException('relationships must be a JSON object.');
                    }
                    $row['sentiments'] = convertLegacyRelationships(
                        $ownerName,
                        $decoded,
                        $catalogNames,
                        $counts,
                        $types,
                        $outsideCatalog
                    );
                } catch (\Throwable $error) {
                    $counts['invalid']++;
                    fwrite(STDERR, "{$ownerName}: {$error->getMessage()}\n");
                    continue;
                }
            }
        }
        $outRows[] = $row;
        $counts['rows']++;
    }
    if ($counts['invalid'] > 0) {
        throw new RuntimeException("Nothing written: {$counts['invalid']} rows are invalid.");
    }
    $output = json_encode($outRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    file_put_contents($target, $output);

    arsort($types);
    ksort($outsideCatalog);
    $counts['kept_outside_catalog'] = count($outsideCatalog);

    return [
        'counts' => $counts,
        'types' => $types,
        'kept_outside_catalog' => array_keys($outsideCatalog),
        'sha256' => hash('sha256', $output),
    ];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    [, $source, $target] = $argv + [null, null, null];
    if (!is_string($source) || !is_string($target)) {
        fwrite(STDERR, "Usage: php tools/sentiment-seeds/convert.php <old file (.csv|.json)> <new file (.csv|.json)>\n");
        exit(1);
    }
    $catalogNames = loadCatalogNames(dirname(__DIR__, 2));
    $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
    try {
        $result = $ext === 'json'
            ? convertJsonFile($source, $target, $catalogNames)
            : convertCsvFile($source, $target, $catalogNames);
    } catch (\Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
    echo json_encode([
        'counts' => $result['counts'],
        'types' => $result['types'],
        'kept_outside_catalog' => $result['kept_outside_catalog'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    echo 'sha256 ', $result['sha256'], "\n";
}
