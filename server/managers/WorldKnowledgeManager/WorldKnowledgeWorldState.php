<?php

/**
 * Describes the active playthrough's Fallout 4 World State for the World Knowledge dashboard:
 * Main Quest progression, Commonwealth Factions (Minutemen, Brotherhood of Steel, Railroad,
 * Institute), DLC Campaigns (Automatron, Far Harbor, Nuka-World), Settlements & Player
 * milestones, and Notable Deaths (subject-bound NPCs observed dead in play).
 *
 * Read-only and derived directly from reached core_quest_milestone rows matched against
 * WorldKnowledgeUpdateRules (built on K6's 196 Fallout 4 rules) plus observed death facts
 * and subject bindings in core_worldknowledge_subject.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\WorldKnowledgeGameplay;
use Synth\Core\Entities\System\WorldKnowledgeSubject;
use Throwable;

final class WorldKnowledgeWorldState
{
    /**
     * Authentic Fallout 4 World State sections mapped directly to K6 rule IDs in
     * server/data/fallout_quest_stage_rules.json. Multiple rule IDs separated by "|"
     * mark a state reached when any one branch is reached.
     *
     * @var list<array{id: string, title: string, states: array<string, string>}>
     */
    private const SECTIONS = [
        [
            'id' => 'main_quest',
            'title' => 'Main Quest',
            'states' => [
                'mq101.vault-111-sealed' => 'War Never Changes: Vault 111 sealed',
                'mq102.vault-111-opened' => 'Out of Time: Emerged from Vault 111',
                'mq103.diamond-city-search' => 'Jewel of the Commonwealth: Reached Diamond City',
                'mq104.valentine-freed-from-vault' => 'Unlikely Valentine: Freed Nick Valentine from Vault 114',
                'mq106.kellogg-killed-fort-hagen' => 'Reunions: Conrad Kellogg killed at Fort Hagen',
                'mq106.brotherhood-arrives-commonwealth' => 'The Prydwen arrived over the Commonwealth',
                'mq202.kellogg-memory-extraction' => 'Dangerous Minds: Explored Kellogg\'s memories',
                'mq204.virgil-found-in-sea' => 'The Glowing Sea: Located Brian Virgil',
                'mq205.courser-killed-greenetech' => 'Hunter/Hunted: Courser destroyed at Greentech Genetics',
                'mq206.teleporter-reaches-institute' => 'The Molecular Level: Teleported into the Institute',
                'mq207.survivor-joins-institute|mq207.survivor-declines-institute' => 'Institutionalized: Met Father in the Institute',
                'inst302.bunker-hill-battle' => 'The Battle of Bunker Hill',
                'bos303.agitator-taken-from-mass-fusion|instmassfusion.agitator-taken-to-institute' => 'Mass Fusion: Beryllium Agitator claimed',
                'mq302min.institute-destroyed-minutemen|mq302bos.institute-destroyed-brotherhood|mq302rr.institute-destroyed-railroad|bos305.institute-destroyed-sentinel-named|inst308.shaun-dead-director-assumed' => 'Endgame: Nuclear Option or Nuclear Family',
            ],
        ],
        [
            'id' => 'factions',
            'title' => 'Commonwealth Factions',
            'states' => [
                'min00.concord-raiders-cleared' => 'Minutemen: Concord raiders cleared',
                'minrecruit00.minutemen-general-named' => 'Minutemen: Named General of the Minutemen',
                'min02.castle-retaken' => 'Minutemen: The Castle retaken',
                'min03.artillery-test-fired' => 'Minutemen: Castle artillery restored',
                'mindefendcastle.castle-attack-repelled' => 'Minutemen: Defended the Castle',
                'mindestbos.prydwen-destroyed' => 'Minutemen: Destroyed the Prydwen',
                'bos100.recruit-joins-recon-team' => 'Brotherhood of Steel: Fire Support at Cambridge Police Station',
                'bos200.survivor-joins-brotherhood' => 'Brotherhood of Steel: Sworn into the Brotherhood',
                'bos201.knight-promotion' => 'Brotherhood of Steel: Promoted to Knight aboard the Prydwen',
                'bos202.fort-strong-cleared' => 'Brotherhood of Steel: Fort Strong secured',
                'bos302.danse-executed-brotherhood|bos302.danse-spared-exiled|bos302.danse-matter-resolved' => 'Brotherhood of Steel: Blind Betrayal resolved',
                'bos302b.railroad-destroyed' => 'Brotherhood of Steel: Tactical Thinking — Railroad destroyed',
                'bos304.liberty-prime-marches' => 'Brotherhood of Steel: Liberty Prime deployed',
                'rr101.railroad-found' => 'Railroad: Road to Freedom — Railroad HQ located',
                'rr102.switchboard-prototype-recovered' => 'Railroad: Tradecraft — Switchboard cleared',
                'rr201.railroad-shifts-to-uprising' => 'Railroad: Underground Undercover — Synth uprising prepared',
                'rr303.prydwen-destroyed-railroad' => 'Railroad: Rockets\' Red Glare — Prydwen destroyed',
                'inst303.father-names-successor' => 'Institute: Mankind-Redefined — Named successor',
                'inst305.institute-reactor-activated' => 'Institute: Powering Up — Reactor online',
                'inst306.railroad-leaders-eliminated' => 'Institute: End of the Line — Railroad eliminated',
                'inst307.brotherhood-annihilated' => 'Institute: Airship Down — Brotherhood defeated',
                'inst308.shaun-dead-director-assumed' => 'Institute: Nuclear Family — Assumed Directorship',
            ],
        ],
        [
            'id' => 'dlc',
            'title' => 'DLC Campaigns',
            'states' => [
                'dlc01mq01.caravan-massacre-found' => 'Automatron: Mechanical Menace — Ada rescued',
                'dlc01mq02.mechanist-signal-tracked' => 'Automatron: Mechanist signal tracked',
                'dlc01mq05.mechanist-stopped' => 'Automatron: Restoring Order — The Mechanist stopped',
                'dlc03mq01.nakano-boat-to-far-harbor' => 'Far Harbor: Far From Home — Sailed to the Island',
                'dlc03mq02.traveler-reaches-acadia' => 'Far Harbor: Walk in the Park — Reached Acadia',
                'dlc03mq04.memories-fully-retrieved' => 'Far Harbor: Best Left Forgotten — DiMA\'s memories recovered',
                'dlc03mq06.nucleus-destroyed|dlc03mq06a.tektus-replaced-nucleus' => 'Far Harbor: Nucleus fate resolved',
                'dlc03acadia_institute.acadia-synths-recaptured|dlc03acadia_bos.acadia-strike-complete|dlc03mqpostquest.nakano-case-closed' => 'Far Harbor: Island storyline concluded',
                'dlc04mq01.gauntlet-survivor-named-overboss' => 'Nuka-World: Taken for a Ride — Named Overboss',
                'dlc04mq03.parks-secured-gangs-assigned' => 'Nuka-World: The Grand Tour — Parks secured',
                'dlc04mq04.raider-outposts-commonwealth' => 'Nuka-World: Home Sweet Home — Raider outposts in Commonwealth',
                'dlc04mq05.nuka-world-power-restored' => 'Nuka-World: Power Play — Nuka-World power restored',
                'dlc04raiderkickout.traders-freed' => 'Nuka-World: Open Season — Raiders defeated & traders freed',
            ],
        ],
        [
            'id' => 'settlements_player',
            'title' => 'Settlements & Player',
            'states' => [
                'min00.sanctuary-settlers-arrive' => 'Sanctuary Hills: Settlers arrived from Concord',
                'min02.radio-freedom-broadcast' => 'The Castle: Radio Freedom broadcasting',
                'ffdiamondcity07.publick-occurrences-interview' => 'Diamond City: Publick Occurrences interview',
                'ffdiamondcity10.mcdonough-removed-from-office' => 'Diamond City: Mayor McDonough exposed',
                'ms14.travis-confidence-rescue' => 'Diamond City Radio: Confidence Man completed',
                'ms16.goodneighbor-strongroom-heist|ms04.sinjin-defeated' => 'Goodneighbor: The Big Dig / Silver Shroud',
                'v81_00_intro.vault-81-opens-trade' => 'Vault 81: Vault opened for trade',
                'ms19.austin-cured-vault-81' => 'Vault 81: Hole in the Wall completed',
                'ms17.covenant-compound-exposed|ms17.chambers-deal-kept' => 'Covenant: Human Error resolved',
                'ms11.constitution-takes-flight' => 'USS Constitution: Launched toward the Atlantic',
            ],
        ],
    ];

    /** Story rules whose completion marks a notable character's death. */
    private const STORY_DEATH_RULES = [
        'mq106.kellogg-killed-fort-hagen' => ['topic' => 'conrad_kellogg', 'name' => 'Conrad Kellogg'],
        'mq00mamamurphy.mama-murphy-death' => ['topic' => 'mama_murphy', 'name' => 'Mama Murphy'],
        'bos302.danse-executed-brotherhood' => ['topic' => 'paladin_danse', 'name' => 'Paladin Danse'],
        'inst308.shaun-dead-director-assumed' => ['topic' => 'father', 'name' => 'Father (Shaun)'],
        'ms07c.eddie-winter-killed' => ['topic' => 'eddie_winter', 'name' => 'Eddie Winter'],
        'dn101.pickman-killed-gallery' => ['topic' => 'pickman', 'name' => 'Pickman'],
        'ms16.fahrenheit-killed-in-strongroom' => ['topic' => 'fahrenheit', 'name' => 'Fahrenheit'],
    ];

    /**
     * Computes the full Fallout 4 World State snapshot for the active (or specified) playthrough.
     *
     * @return array<string, mixed>
     */
    public static function describe(?string $playthroughId = null, ?object $db = null): array
    {
        $resolvedPlaythrough = $playthroughId ?? self::activePlaythroughId($db);
        $rules = WorldKnowledgeUpdateRules::current($db);
        $listing = $rules->listing();

        $held = [];
        $failed = [];
        $latestGamets = 0;
        if ($resolvedPlaythrough !== null && $resolvedPlaythrough !== '') {
            [$held, $failed, $latestGamets] = self::heldMilestones($resolvedPlaythrough, $db);
        }

        $sections = [];
        $reachedTotal = 0;
        $statesTotal = 0;
        $furthestMain = null;

        foreach (self::SECTIONS as $sectionDef) {
            $states = [];
            $sectionReached = 0;
            foreach ($sectionDef['states'] as $ruleSpec => $label) {
                $candidateIds = explode('|', $ruleSpec);
                $presentIds = array_values(array_filter(
                    $candidateIds,
                    static fn (string $id): bool => isset($listing[$id])
                ));
                if ($presentIds === []) {
                    continue;
                }
                $statesTotal++;
                $matchedRuleId = null;
                $matchedGamets = null;
                $matchedText = null;
                foreach ($presentIds as $candidateId) {
                    $raw = $listing[$candidateId]['raw'];
                    $gamets = self::reachedAt($raw['trigger'], $held, $failed);
                    if ($gamets !== null && ($matchedGamets === null || $gamets < $matchedGamets)) {
                        $matchedRuleId = $candidateId;
                        $matchedGamets = $gamets;
                        $matchedText = self::firstText($raw);
                    }
                }
                $isReached = $matchedRuleId !== null;
                if ($isReached) {
                    $reachedTotal++;
                    $sectionReached++;
                    if ($sectionDef['id'] === 'main_quest') {
                        $furthestMain = ['rule_id' => $matchedRuleId, 'label' => $label, 'gamets' => $matchedGamets];
                    }
                } else {
                    $matchedText = self::firstText($listing[$presentIds[0]]['raw']);
                }
                $states[] = [
                    'rule_id' => $matchedRuleId ?? $presentIds[0],
                    'rule_ids' => $presentIds,
                    'label' => $label,
                    'reached' => $isReached,
                    'gamets' => $matchedGamets,
                    'text' => $matchedText,
                ];
            }

            $sections[] = [
                'id' => $sectionDef['id'],
                'title' => $sectionDef['title'],
                'reached' => $sectionReached,
                'total' => count($states),
                'states' => $states,
            ];
        }

        // Player homes (house_owned / player_home rules, e.g. Home Plate).
        $playerHomes = self::playerHomeStates($listing, $held, $failed);
        if ($playerHomes !== []) {
            foreach ($sections as &$sec) {
                if ($sec['id'] === 'settlements_player') {
                    foreach ($playerHomes as $home) {
                        $sec['states'][] = $home;
                        $sec['total']++;
                        $statesTotal++;
                        if ($home['reached']) {
                            $sec['reached']++;
                            $reachedTotal++;
                        }
                    }
                    break;
                }
            }
            unset($sec);
        }

        // Notable deaths: story rules + subject-bound NPC deaths observed in play.
        $deaths = self::notableDeaths($resolvedPlaythrough, $listing, $held, $failed, $db);
        $sections[] = [
            'id' => 'notable_deaths',
            'title' => 'Notable Deaths',
            'reached' => count($deaths),
            'total' => count($deaths),
            'states' => $deaths,
        ];

        $factions = self::factionStandings($listing, $held, $failed);

        return [
            'playthrough_id' => $resolvedPlaythrough,
            'gamets' => $latestGamets,
            'rules_version' => $rules->version,
            'summary' => [
                'reached' => $reachedTotal,
                'total' => $statesTotal,
                'furthest_main_quest' => $furthestMain,
                'endgame_faction' => $factions['endgame'],
                'factions' => $factions['standings'],
                'notable_deaths_count' => count($deaths),
            ],
            'sections' => $sections,
            'notable_deaths' => $deaths,
        ];
    }

    /**
     * Reads all reached milestones of $playthroughId into triggerKey => gamets and failedKey => true maps.
     *
     * @return array{0: array<string, int>, 1: array<string, true>, 2: int}
     */
    public static function heldMilestones(string $playthroughId, ?object $db = null): array
    {
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $rows = $conn->fetchAllAssociative(
            "SELECT quest_plugin, quest_form_id, quest_name, kind, stage, failed, gamets FROM public.core_quest_milestone
             WHERE playthrough_id = :playthrough
             ORDER BY gamets ASC, id ASC LIMIT 8192",
            ['playthrough' => $playthroughId]
        );
        $held = [];
        $failed = [];
        $maxGamets = 0;
        foreach ($rows as $row) {
            $gamets = (int) ($row['gamets'] ?? 0);
            if ($gamets > $maxGamets) {
                $maxGamets = $gamets;
            }
            $kind = (string) ($row['kind'] ?? 'stage');
            $plugin = (string) ($row['quest_plugin'] ?? '');
            $formId = (string) ($row['quest_form_id'] ?? '');
            $stage = (int) ($row['stage'] ?? 0);
            $questName = (string) ($row['quest_name'] ?? '');
            if ($kind === 'stopped' && $stage === 0 && str_starts_with($questName, 'actor_death:')) {
                $key = WorldKnowledgeUpdateRules::actorDeathKey($plugin, $formId);
                if (!isset($held[$key]) || $gamets < $held[$key]) {
                    $held[$key] = $gamets;
                }
                continue;
            }
            if ($kind === 'stage' || $kind === 'started' || $kind === 'stopped') {
                $key = WorldKnowledgeUpdateRules::questStageKey($plugin, $formId, $stage);
                if (!isset($held[$key]) || $gamets < $held[$key]) {
                    $held[$key] = $gamets;
                }
                if ((bool) ($row['failed'] ?? false)) {
                    $failed[$key] = true;
                }
            }
        }

        // Also inspect observed death facts and updates so actor_death rules reflect play.
        $deathRows = $conn->fetchAllAssociative(
            "SELECT topic, gamets, provenance FROM public.core_worldknowledge_update
             WHERE playthrough_id = :playthrough AND status = 'active'
               AND (provenance ->> 'rule' IN ('death', 'murder', 'actor_death') OR rule_id LIKE 'subject-death.%')
               AND COALESCE(provenance ->> 'shadow', 'false') <> 'true'
               AND COALESCE(provenance ->> 'death_role', 'victim') = 'victim'
             ORDER BY gamets ASC, update_id ASC LIMIT 2048",
            ['playthrough' => $playthroughId]
        );
        $subjectsByTopic = [];
        foreach (WorldKnowledgeUpdateRules::allSubjects($db) as $binding) {
            $subjectsByTopic[$binding['topic']][] = $binding;
        }
        foreach ($deathRows as $row) {
            $topic = (string) ($row['topic'] ?? '');
            $gamets = (int) ($row['gamets'] ?? 0);
            if ($gamets > $maxGamets) {
                $maxGamets = $gamets;
            }
            foreach ($subjectsByTopic[$topic] ?? [] as $binding) {
                $key = WorldKnowledgeUpdateRules::actorDeathKey($binding['plugin'], $binding['formid']);
                if (!isset($held[$key]) || $gamets < $held[$key]) {
                    $held[$key] = $gamets;
                }
            }
        }

        return [$held, $failed, $maxGamets];
    }

    /**
     * Resolves the active playthrough ID from the live session or fallback latest milestone/profile.
     */
    public static function activePlaythroughId(?object $db = null): ?string
    {
        try {
            $load = WorldKnowledgeGameplay::rumorScanLoad();
            if (is_array($load) && is_string($load['playthrough_id'] ?? null) && $load['playthrough_id'] !== '') {
                return $load['playthrough_id'];
            }
        } catch (Throwable) {
            // Fall through to DB check.
        }
        try {
            $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
            $active = $conn->fetchOne(
                "SELECT playthrough_id FROM public.core_runtime_session WHERE state = 'active' AND playthrough_id <> '' ORDER BY updated_at DESC LIMIT 1"
            );
            if (is_string($active) && $active !== '') {
                return $active;
            }
            $profile = $conn->fetchOne(
                "SELECT name FROM public.core_playthrough_profile WHERE is_active = true ORDER BY id DESC LIMIT 1"
            );
            if (is_string($profile) && $profile !== '') {
                return $profile;
            }
        } catch (Throwable) {
            // No active playthrough.
        }

        return null;
    }

    /**
     * @param array<string, mixed> $trigger
     * @param array<string, int> $held
     * @param array<string, true> $failed
     */
    private static function reachedAt(array $trigger, array $held, array $failed): ?int
    {
        $key = WorldKnowledgeUpdateRules::triggerKey($trigger);
        if (!WorldKnowledgeUpdateRules::conditionsMet($trigger, $key, $held, $failed)) {
            return null;
        }
        $gamets = $held[$key];
        foreach (is_array($trigger['requires'] ?? null) ? $trigger['requires'] : [] as $req) {
            if (!is_array($req)) {
                return null;
            }
            $reqKey = WorldKnowledgeUpdateRules::questStageKey(
                (string) ($req['plugin'] ?? ''),
                (string) ($req['form_id'] ?? ''),
                (int) ($req['stage'] ?? -1)
            );
            $gamets = max($gamets, (int) ($held[$reqKey] ?? 0));
        }

        return $gamets;
    }

    /**
     * @param array<string, array{raw: array<string, mixed>}> $listing
     * @param array<string, int> $held
     * @param array<string, true> $failed
     * @return list<array<string, mixed>>
     */
    private static function playerHomeStates(array $listing, array $held, array $failed): array
    {
        $homes = [];
        foreach ($listing as $ruleId => $entry) {
            $raw = $entry['raw'];
            if (($raw['trigger']['kind'] ?? '') !== WorldKnowledgeUpdateRules::KIND_HOUSE_OWNED) {
                continue;
            }
            $gamets = self::reachedAt($raw['trigger'], $held, $failed);
            $label = is_string($raw['note'] ?? null) && trim($raw['note']) !== ''
                ? trim($raw['note'])
                : 'Player Home: ' . (string) ($raw['trigger']['editor_id'] ?? $ruleId);
            $homes[] = [
                'rule_id' => $ruleId,
                'rule_ids' => [$ruleId],
                'label' => $label,
                'reached' => $gamets !== null,
                'gamets' => $gamets,
                'text' => self::firstText($raw),
            ];
        }

        return $homes;
    }

    /**
     * Builds the Notable Deaths list from reached story-death rules and observed subject deaths.
     *
     * @param array<string, array{raw: array<string, mixed>}> $listing
     * @param array<string, int> $held
     * @param array<string, true> $failed
     * @return list<array<string, mixed>>
     */
    private static function notableDeaths(?string $playthroughId, array $listing, array $held, array $failed, ?object $db): array
    {
        $byTopic = [];

        foreach (self::STORY_DEATH_RULES as $ruleId => $info) {
            if (!isset($listing[$ruleId])) {
                continue;
            }
            $gamets = self::reachedAt($listing[$ruleId]['raw']['trigger'], $held, $failed);
            if ($gamets === null) {
                continue;
            }
            $byTopic[$info['topic']] = [
                'rule_id' => $ruleId,
                'topic' => $info['topic'],
                'label' => $info['name'],
                'reached' => true,
                'gamets' => $gamets,
                'source' => 'story',
                'text' => self::firstText($listing[$ruleId]['raw']),
            ];
        }

        if ($playthroughId === null || $playthroughId === '') {
            return array_values($byTopic);
        }

        $subjectsByTopic = [];
        foreach (WorldKnowledgeUpdateRules::allSubjects($db) as $binding) {
            $subjectsByTopic[$binding['topic']] = $binding;
        }

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);

        // Deaths recorded in core_worldknowledge_update (gameplay facts or actor_death rule updates).
        $updateDeaths = $conn->fetchAllAssociative(
            "SELECT topic, basic_text, advanced_text, gamets, rule_id, source
             FROM public.core_worldknowledge_update
             WHERE playthrough_id = :playthrough AND status = 'active'
               AND (provenance ->> 'rule' IN ('death', 'murder', 'actor_death') OR rule_id LIKE 'subject-death.%')
               AND COALESCE(provenance ->> 'shadow', 'false') <> 'true'
               AND COALESCE(provenance ->> 'death_role', 'victim') = 'victim'
             ORDER BY gamets ASC, update_id ASC LIMIT 500",
            ['playthrough' => $playthroughId]
        );
        foreach ($updateDeaths as $row) {
            $topic = (string) ($row['topic'] ?? '');
            if ($topic === '' || !isset($subjectsByTopic[$topic]) || isset($byTopic[$topic])) {
                continue;
            }
            $byTopic[$topic] = [
                'rule_id' => is_string($row['rule_id'] ?? null) ? $row['rule_id'] : ('death:' . $topic),
                'topic' => $topic,
                'label' => WorldKnowledgeUpdateRules::subjectName($topic),
                'reached' => true,
                'gamets' => (int) ($row['gamets'] ?? 0),
                'source' => (string) ($row['source'] ?? 'gameplay'),
                'text' => (string) ($row['basic_text'] ?? $row['advanced_text'] ?? (WorldKnowledgeUpdateRules::subjectName($topic) . ' has died.')),
            ];
        }

        // Also include deaths recorded in legacy core_worldknowledge_fact for subject-bound NPCs.
        $factDeaths = $conn->fetchAllAssociative(
            "SELECT subject_tag, subject_name, fact_text, gamets
             FROM public.core_worldknowledge_fact
             WHERE playthrough_id = :playthrough AND suppressed = false AND rule IN ('death', 'murder')
             ORDER BY gamets ASC, id ASC LIMIT 500",
            ['playthrough' => $playthroughId]
        );
        foreach ($factDeaths as $row) {
            $topic = (string) ($row['subject_tag'] ?? '');
            if ($topic === '' || !isset($subjectsByTopic[$topic]) || isset($byTopic[$topic])) {
                continue;
            }
            $label = trim((string) ($row['subject_name'] ?? ''));
            $byTopic[$topic] = [
                'rule_id' => 'death:' . $topic,
                'topic' => $topic,
                'label' => $label !== '' ? $label : WorldKnowledgeUpdateRules::subjectName($topic),
                'reached' => true,
                'gamets' => (int) ($row['gamets'] ?? 0),
                'source' => 'gameplay',
                'text' => (string) ($row['fact_text'] ?? ''),
            ];
        }

        $deaths = array_values($byTopic);
        usort($deaths, static fn (array $a, array $b): int => ($a['gamets'] <=> $b['gamets']) ?: strcmp($a['label'], $b['label']));

        return $deaths;
    }

    /**
     * Computes high-level Commonwealth faction standings & endgame status.
     *
     * @param array<string, array{raw: array<string, mixed>}> $listing
     * @param array<string, int> $held
     * @param array<string, true> $failed
     * @return array{endgame: ?string, standings: array<string, string>}
     */
    private static function factionStandings(array $listing, array $held, array $failed): array
    {
        $isReached = static function (string $id) use ($listing, $held, $failed): bool {
            return isset($listing[$id]) && self::reachedAt($listing[$id]['raw']['trigger'], $held, $failed) !== null;
        };

        $endgame = null;
        if ($isReached('mq302min.institute-destroyed-minutemen')) {
            $endgame = 'minutemen';
        } elseif ($isReached('mq302bos.institute-destroyed-brotherhood') || $isReached('bos305.institute-destroyed-sentinel-named')) {
            $endgame = 'brotherhood';
        } elseif ($isReached('mq302rr.institute-destroyed-railroad')) {
            $endgame = 'railroad';
        } elseif ($isReached('inst308.shaun-dead-director-assumed')) {
            $endgame = 'institute';
        }

        $minutemen = $isReached('mq302min.institute-destroyed-minutemen')
            ? 'victorious'
            : ($isReached('min02.castle-retaken') ? 'rebuilt' : ($isReached('minrecruit00.minutemen-general-named') ? 'allied' : 'scattered'));

        $brotherhood = ($isReached('mindestbos.prydwen-destroyed') || $isReached('rr303.prydwen-destroyed-railroad') || $isReached('inst307.brotherhood-annihilated'))
            ? 'destroyed'
            : ($isReached('bos305.institute-destroyed-sentinel-named') || $isReached('mq302bos.institute-destroyed-brotherhood')
                ? 'victorious'
                : ($isReached('mq106.brotherhood-arrives-commonwealth') ? 'arrived' : 'recon_only'));

        $railroad = ($isReached('bos302b.railroad-destroyed') || $isReached('inst306.railroad-leaders-eliminated'))
            ? 'destroyed'
            : ($isReached('mq302rr.institute-destroyed-railroad')
                ? 'victorious'
                : ($isReached('rr101.railroad-found') ? 'active' : 'hidden'));

        $institute = ($isReached('mq302min.institute-destroyed-minutemen') || $isReached('mq302bos.institute-destroyed-brotherhood') || $isReached('mq302rr.institute-destroyed-railroad'))
            ? 'destroyed'
            : ($isReached('inst308.shaun-dead-director-assumed')
                ? 'victorious'
                : ($isReached('mq206.teleporter-reaches-institute') ? 'contacted' : 'underground'));

        return [
            'endgame' => $endgame,
            'standings' => [
                'minutemen' => $minutemen,
                'brotherhood' => $brotherhood,
                'railroad' => $railroad,
                'institute' => $institute,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rule
     */
    private static function firstText(array $rule): ?string
    {
        foreach (is_array($rule['appends'] ?? null) ? $rule['appends'] : [] as $append) {
            foreach (['basic_text', 'advanced_text'] as $field) {
                if (is_string($append[$field] ?? null) && trim($append[$field]) !== '') {
                    return trim($append[$field]);
                }
            }
        }

        return null;
    }
}
