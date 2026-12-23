<?php

/**
 * Tests World Knowledge pure rules, value validation, tail protection, Fallout 4 access invariants,
 * library tag rules and prompt XML framing completely offline (no database or network required).
 */
declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Managers\WorldKnowledgeManager\NpcKnowledgeTags;
use Synth\Managers\WorldKnowledgeManager\PersonSubjects;
use Synth\Managers\WorldKnowledgeManager\QuestStageUpdates;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeLibrary;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues;

require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_runtime.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_topic.php';

final class WorldKnowledgeRulesTest extends TestCase
{
    // A supplied Fallout 4 article with a public basic level and a specialist advanced level.
    private const INSTITUTE = [
        'basic_text' => 'The Institute is a shadowy faction rumored to build synthetic humans.',
        'basic_tags' => 'common',
        'advanced_text' => 'The Institute operates beneath the CIT ruins using molecular relay telemetry.',
        'advanced_tags' => 'institute',
    ];

    protected function tearDown(): void
    {
        QuestStageUpdates::bind(null, '', 0, '');
    }

    /**
     * Value normalization and validation match canonical topic, tag, and text rules.
     */
    public function testValuesValidationAndNormalization(): void
    {
        self::assertSame("nick_valentine's_agency", WorldKnowledgeValues::canonicalTopic("  Nick Valentine\u{2019}s Agency  "));
        self::assertSame('vault-tec_hq', WorldKnowledgeValues::canonicalTopic('Vault-Tec HQ'));
        self::assertNull(WorldKnowledgeValues::canonicalTopic(''));
        self::assertNull(WorldKnowledgeValues::canonicalTopic('bad/topic'));
        self::assertNull(WorldKnowledgeValues::canonicalTopic(str_repeat('a', WorldKnowledgeValues::MAX_TOPIC_LENGTH + 1)));

        self::assertSame('diamond_city', WorldKnowledgeValues::validateTopic('Diamond City'));
        $invalidTopic = false;
        try {
            WorldKnowledgeValues::validateTopic('bad$topic');
        } catch (InvalidArgumentException $error) {
            $invalidTopic = str_contains($error->getMessage(), 'topic must be');
        }
        self::assertTrue($invalidTopic, 'Expected InvalidArgumentException for invalid topic.');

        self::assertSame(['brotherhood_of_steel', '!raider', 'common'], WorldKnowledgeValues::parseTags('Brotherhood of Steel, !raider, bad$tag, common, !raider'));
        self::assertSame([], WorldKnowledgeValues::parseTags(null));

        // Standalone advanced allows "common"; additions to supplied text refuse it.
        self::assertSame('common', WorldKnowledgeValues::validateTags('common', 'advanced_tags', WorldKnowledgeValues::LEVEL_ADVANCED, true));
        self::assertSame('common, diamond_city', WorldKnowledgeValues::validateTags('common, Diamond City', 'basic_tags', WorldKnowledgeValues::LEVEL_BASIC, false));
        self::assertNull(WorldKnowledgeValues::validateTags('   ', 'basic_tags', WorldKnowledgeValues::LEVEL_BASIC));

        $refused = false;
        try {
            WorldKnowledgeValues::validateTags('common', 'advanced_tags', WorldKnowledgeValues::LEVEL_ADVANCED, false);
        } catch (InvalidArgumentException $error) {
            $refused = str_contains($error->getMessage(), "cannot hold 'common'");
        }
        self::assertTrue($refused, 'Expected common to be refused on advanced additions to supplied text.');

        $tooLong = false;
        try {
            WorldKnowledgeValues::validateText(str_repeat('x', WorldKnowledgeValues::MAX_TEXT_LENGTH + 1), 'basic_text');
        } catch (InvalidArgumentException) {
            $tooLong = true;
        }
        self::assertTrue($tooLong);
        self::assertNull(WorldKnowledgeValues::validateText("  \n\t ", 'basic_text'));
        self::assertSame('Sanctuary Hills', WorldKnowledgeValues::validateText('  Sanctuary Hills  ', 'basic_text'));
    }

    /**
     * Supplied and authored text are joined by knowledge tags. Inactive retrieval columns do not change that.
     */
    public function testRowsAreChosenByKnowledgeTags(): void
    {
        $article = [
            'factory' => self::INSTITUTE,
            'custom' => [
                'kind' => 'addition',
                'basic_text' => 'Commonwealth wastelanders fear being replaced overnight.',
                'basic_tags' => null,
                'advanced_text' => null,
                'advanced_tags' => 'railroad',
                'known_by_races' => 'HumanRace',
                'known_by_factions' => 'minutemen',
                'always_include' => true,
                'version_key' => 'institute',
                'version_priority' => 30,
            ],
        ];
        $basic = [
            'topic' => 'the_institute',
            'source' => 'factory+custom',
            'access' => 'basic',
            'content' => self::INSTITUTE['basic_text'] . "\n\nCommonwealth wastelanders fear being replaced overnight.",
        ];
        $advanced = [
            'topic' => 'the_institute',
            'source' => 'factory',
            'access' => 'advanced',
            'content' => self::INSTITUTE['advanced_text'],
        ];

        self::assertSame($basic, WorldKnowledgeRules::selectArticle('the_institute', $article, []));
        self::assertSame($advanced, WorldKnowledgeRules::selectArticle('the_institute', $article, ['railroad']));
        self::assertNull(WorldKnowledgeRules::selectArticle('nothing', ['factory' => null, 'custom' => null], []));

        // Without always-included topics the order is the line's topics, then the location's.
        $index = [
            ['topic' => 'prydwen', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => 'the_institute', 'aliases' => 'boogeymen', 'retrieval_phrases' => ''],
            ['topic' => 'diamond_city', 'aliases' => '', 'retrieval_phrases' => ''],
        ];
        self::assertSame(
            ['diamond_city', 'the_institute', 'prydwen'],
            WorldKnowledgeRules::rankTopics($index, 'Prydwen', 'Is Diamond City safe from the boogeymen?')
        );
        self::assertSame(['prydwen'], WorldKnowledgeRules::rankTopics($index, 'Prydwen', null));
        self::assertSame([], WorldKnowledgeRules::rankTopics($index, null, null));
    }

    /**
     * Stored race and faction columns do not grant or deny a level. The level's own tags still do.
     */
    public function testRetiredConditionColumnsDoNotChangeTagAccess(): void
    {
        $open = ['factory' => null, 'custom' => self::entry('Sanctuary Hills stood before the Great War.', ['known_by_races' => 'HumanRace, GhoulRace'])];
        self::assertSame(
            ['topic' => 'sanctuary_hills', 'source' => 'custom', 'access' => 'basic', 'content' => 'Sanctuary Hills stood before the Great War.'],
            WorldKnowledgeRules::selectArticle('sanctuary_hills', $open, [])
        );

        $denied = ['factory' => null, 'custom' => self::entry('The Railroad operates a safe house network.', ['known_by_factions' => 'railroad', 'basic_tags' => '!raider'])];
        self::assertNotNull(WorldKnowledgeRules::selectArticle('railroad_safehouse', $denied, []));
        self::assertNull(WorldKnowledgeRules::selectArticle('railroad_safehouse', $denied, ['raider']));
        self::assertNull(WorldKnowledgeRules::selectArticle('railroad_safehouse', $denied, ['knowall', 'raider']));

        $custom = self::entry('Minutemen patrols report synth sightings near Lexington.', ['kind' => 'addition', 'known_by_races' => 'HumanRace', 'known_by_factions' => 'minutemen']);
        $joined = WorldKnowledgeRules::selectArticle('the_institute', ['factory' => self::INSTITUTE, 'custom' => $custom], []);
        self::assertSame('factory+custom', $joined['source']);
        self::assertStringEndsWith('Minutemen patrols report synth sightings near Lexington.', $joined['content']);
    }

    /**
     * Always-included topics come after named topics and before the location, inside the article limits.
     */
    public function testAlwaysIncludedTopicsFollowNamedTopicsWithinTheCaps(): void
    {
        $index = [
            ['topic' => 'railroad_codes', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => 'prydwen', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => 'the_institute', 'aliases' => 'boogeymen', 'retrieval_phrases' => ''],
            ['topic' => 'minutemen_oath', 'aliases' => '', 'retrieval_phrases' => ''],
        ];
        $always = ['minutemen_oath', 'railroad_codes'];

        $topics = WorldKnowledgeRules::rankTopics($index, 'Prydwen', 'Tell me of the boogeymen.', $always);
        self::assertSame(['the_institute', 'minutemen_oath', 'railroad_codes', 'prydwen'], $topics);
        self::assertSame(['railroad_codes', 'minutemen_oath', 'prydwen'], WorldKnowledgeRules::rankTopics($index, 'Prydwen', 'What are the railroad codes?', $always));
        self::assertSame($always, WorldKnowledgeRules::rankTopics($index, null, null, $always));

        $combined = [
            'the_institute' => ['factory' => self::INSTITUTE, 'custom' => null],
            'minutemen_oath' => ['factory' => null, 'custom' => self::entry(str_repeat('Protect the people at a minute notice. ', 80))],
            'railroad_codes' => ['factory' => null, 'custom' => self::entry('Lantern signs mark safe houses.', ['basic_tags' => 'railroad'])],
            'prydwen' => ['factory' => ['basic_text' => 'The Prydwen is the Brotherhood airship.', 'basic_tags' => 'common', 'advanced_text' => '', 'advanced_tags' => ''], 'custom' => null],
        ];

        $known = WorldKnowledgeRules::selectKnown($topics, $combined, []);
        self::assertSame(['the_institute', 'minutemen_oath', 'prydwen'], array_column($known, 'topic'));
        $known = WorldKnowledgeRules::selectKnown($topics, $combined, ['railroad']);
        self::assertSame(['the_institute', 'minutemen_oath', 'railroad_codes', 'prydwen'], array_column($known, 'topic'));

        $bounded = WorldKnowledgeRules::boundArticles($known);
        self::assertSame(['the_institute', 'minutemen_oath', 'railroad_codes'], array_column($bounded, 'topic'));
        self::assertLessThanOrEqual(WorldKnowledgeRules::MAX_ARTICLE_CHARS, mb_strlen($bounded[1]['content'], 'UTF-8'));
        self::assertLessThanOrEqual(
            WorldKnowledgeRules::MAX_TOTAL_CHARS,
            array_sum(array_map(static fn (array $article): int => mb_strlen($article['content'], 'UTF-8'), $bounded))
        );
        self::assertSame(['the_institute'], array_column(WorldKnowledgeRules::boundArticles($known, 1), 'topic'));
    }

    /**
     * Line and location topic groups stay separate and join cleanly into the ranked order.
     */
    public function testTopicGroupsJoinToTheRankedOrder(): void
    {
        $index = [
            ['topic' => 'prydwen', 'aliases' => 'Brotherhood Airship', 'retrieval_phrases' => ''],
            ['topic' => 'the_institute', 'aliases' => 'boogeymen', 'retrieval_phrases' => ''],
            ['topic' => 'institute_ruins', 'aliases' => 'cit ruins', 'retrieval_phrases' => ''],
            ['topic' => 'minutemen_oath', 'aliases' => '', 'retrieval_phrases' => ''],
            ['topic' => '123', 'aliases' => 'Prydwen', 'retrieval_phrases' => ''],
        ];
        $cases = [
            ['Prydwen', 'Tell me of the boogeymen and the CIT ruins.', ['minutemen_oath']],
            ['Prydwen', 'Is the Prydwen airship safe? The boogeymen?', ['the_institute', 'minutemen_oath']],
            [null, null, ['minutemen_oath', 'minutemen_oath']],
            ['Prydwen', null, []],
            [null, 'nothing named', []],
        ];
        foreach ($cases as [$place, $line, $always]) {
            $groups = WorldKnowledgeRules::topicGroups($index, $place, $line);
            self::assertSame(
                WorldKnowledgeRules::rankTopics($index, $place, $line, $always),
                WorldKnowledgeRules::orderTopics($groups['line'], $always, $groups['location']),
                json_encode([$place, $line, $always], JSON_THROW_ON_ERROR)
            );
        }

        self::assertSame(
            ['line' => ['institute_ruins', 'the_institute', '123', 'prydwen'], 'location' => ['123', 'prydwen']],
            WorldKnowledgeRules::topicGroups($index, 'Prydwen', 'The CIT ruins, the boogeymen, and the Prydwen.')
        );
        self::assertSame(['a', 'b', 'c'], WorldKnowledgeRules::orderTopics(['a'], ['b', 'a'], [], ['c', 'b']));
        self::assertCount(WorldKnowledgeRules::MAX_CANDIDATES, WorldKnowledgeRules::orderTopics(array_map('strval', range(1, 250))));
    }

    /**
     * Each named topic is decided on its own. Version columns do not collapse or rank topics.
     */
    public function testVersionColumnsDoNotCollapseTopics(): void
    {
        $combined = [
            'mayor_rumor' => ['factory' => null, 'custom' => self::entry('Mayor McDonough is acting strangely.', ['version_key' => 'mayor_secret', 'version_priority' => 10])],
            'mayor_security_view' => ['factory' => null, 'custom' => self::entry('Diamond City Security guards his office.', ['version_key' => 'mayor_secret', 'version_priority' => 20, 'basic_tags' => 'diamond_city'])],
            'mayor_truth' => ['factory' => null, 'custom' => self::entry('The mayor is an Institute infiltrator.', ['version_key' => 'mayor_secret', 'version_priority' => 30, 'known_by_factions' => 'institute'])],
            'mayor_truth_copy' => ['factory' => null, 'custom' => self::entry('Same priority, later topic.', ['version_key' => 'mayor_secret', 'version_priority' => 30, 'known_by_factions' => 'institute'])],
            'the_institute' => ['factory' => self::INSTITUTE, 'custom' => null],
        ];
        $topics = ['mayor_security_view', 'mayor_rumor', 'mayor_truth', 'mayor_truth_copy', 'the_institute'];

        self::assertSame(
            ['mayor_rumor', 'mayor_truth', 'mayor_truth_copy', 'the_institute'],
            array_column(WorldKnowledgeRules::selectKnown($topics, $combined, []), 'topic')
        );
        self::assertSame(
            ['mayor_security_view', 'mayor_rumor', 'mayor_truth', 'mayor_truth_copy', 'the_institute'],
            array_column(WorldKnowledgeRules::selectKnown($topics, $combined, ['diamond_city']), 'topic')
        );
        self::assertSame(
            ['mayor_rumor'],
            array_column(WorldKnowledgeRules::selectKnown(['mayor_rumor'], $combined, []), 'topic')
        );
    }

    /**
     * Verifies the exact 5-step levelAllows() contract and NPC tag stripping.
     */
    public function testFiveStepLevelAccessOrderAndNpcTagStripping(): void
    {
        // npcTags() strips !tag, common, and esoteric; empty/null never implies knowall.
        self::assertSame([], WorldKnowledgeRules::npcTags(null));
        self::assertSame([], WorldKnowledgeRules::npcTags(''));
        self::assertSame(['brotherhood_of_steel', 'knowall'], WorldKnowledgeRules::npcTags('!raider, common, esoteric, Brotherhood of Steel, knowall'));
        self::assertSame(['brotherhood_of_steel'], NpcKnowledgeTags::effective('common, esoteric, blocked, !raider, brotherhood', ['raider', 'esoteric']));

        // Step 1: !tag denies even a knowall NPC on both levels.
        self::assertFalse(WorldKnowledgeRules::levelAllows(['institute', '!minutemen'], ['knowall', 'minutemen'], WorldKnowledgeValues::LEVEL_ADVANCED));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['!raider'], ['knowall', 'raider'], WorldKnowledgeValues::LEVEL_ADVANCED));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['common', '!raider'], ['knowall', 'raider'], WorldKnowledgeValues::LEVEL_BASIC));

        // Step 2: no positive tags (empty or denial-only after non-matching denials) is open to everyone.
        self::assertTrue(WorldKnowledgeRules::levelAllows([], [], WorldKnowledgeValues::LEVEL_ADVANCED));
        self::assertTrue(WorldKnowledgeRules::levelAllows(['!raider'], [], WorldKnowledgeValues::LEVEL_ADVANCED));
        self::assertTrue(WorldKnowledgeRules::levelAllows(['!raider'], ['settler'], WorldKnowledgeValues::LEVEL_BASIC));

        // Step 3: common opens basic to everyone, and standalone advanced only when common is the sole positive tag.
        self::assertTrue(WorldKnowledgeRules::levelAllows(['common', 'diamond_city'], [], WorldKnowledgeValues::LEVEL_BASIC));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['common'], [], WorldKnowledgeValues::LEVEL_ADVANCED, false));
        self::assertTrue(WorldKnowledgeRules::levelAllows(['common'], [], WorldKnowledgeValues::LEVEL_ADVANCED, true));
        self::assertTrue(WorldKnowledgeRules::levelAllows(['common', '!raider'], ['settler'], WorldKnowledgeValues::LEVEL_ADVANCED, true));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['common', '!raider'], ['raider'], WorldKnowledgeValues::LEVEL_ADVANCED, true));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['common', 'institute'], [], WorldKnowledgeValues::LEVEL_ADVANCED, true));

        // Step 4: positive tag opens level; esoteric never opens from NPC tags because NPCs cannot hold esoteric.
        self::assertTrue(WorldKnowledgeRules::levelAllows(['esoteric', 'railroad'], ['railroad'], WorldKnowledgeValues::LEVEL_BASIC));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['esoteric'], WorldKnowledgeRules::npcTags('esoteric'), WorldKnowledgeValues::LEVEL_BASIC));

        // Step 5: knowall opens advanced only, never basic.
        self::assertTrue(WorldKnowledgeRules::levelAllows(['esoteric'], ['knowall'], WorldKnowledgeValues::LEVEL_ADVANCED));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['esoteric'], ['knowall'], WorldKnowledgeValues::LEVEL_BASIC));
        self::assertFalse(WorldKnowledgeRules::levelAllows(['railroad'], ['knowall'], WorldKnowledgeValues::LEVEL_BASIC));
    }

    /**
     * Dynamic tail protection, word-boundary cuts, budgets, and duplicate-text deduplication.
     */
    public function testDynamicTailProtectionBudgetsAndDeduplication(): void
    {
        // Single append > 800 chars is cut at word boundary with ellipsis.
        $longAppend = str_repeat('Commonwealth patrol reports heavy synth movement near Concord. ', 20);
        $singleTail = WorldKnowledgeRules::dynamicTail([['basic_text' => $longAppend]], WorldKnowledgeValues::LEVEL_BASIC);
        self::assertLessThanOrEqual(WorldKnowledgeRules::DYNAMIC_TAIL_CHARS, mb_strlen($singleTail, 'UTF-8'));
        self::assertStringEndsWith('…', $singleTail);
        self::assertDoesNotMatchRegularExpression('/\s…$/u', $singleTail);

        // Multiple appends drop oldest first to stay within DYNAMIC_TAIL_CHARS.
        $old = str_repeat('Old event. ', 45);
        $mid = str_repeat('Middle event. ', 30);
        $newest = 'The Prydwen arrived over Boston Airport.';
        $multiTail = WorldKnowledgeRules::dynamicTail([
            ['basic_text' => $old],
            ['basic_text' => $mid],
            ['basic_text' => $newest],
        ], WorldKnowledgeValues::LEVEL_BASIC);
        self::assertLessThanOrEqual(WorldKnowledgeRules::DYNAMIC_TAIL_CHARS, mb_strlen($multiTail, 'UTF-8'));
        self::assertStringNotContainsString('Old event.', $multiTail);
        self::assertStringEndsWith($newest, $multiTail);

        // joinWithin trims earlier base text first and preserves the dynamic tail.
        $longBase = str_repeat('Historical archive entry about the Commonwealth Minutemen. ', 60);
        $joined = WorldKnowledgeRules::joinWithin($longBase, $newest, WorldKnowledgeRules::MAX_ARTICLE_CHARS);
        self::assertLessThanOrEqual(WorldKnowledgeRules::MAX_ARTICLE_CHARS, mb_strlen($joined, 'UTF-8'));
        self::assertStringEndsWith("\n\n" . $newest, $joined);
        self::assertStringContainsString('…' . "\n\n" . $newest, $joined);

        // When room left for base is below MIN_USEFUL_CHARS, base is dropped and tail stays intact.
        $tightTail = str_repeat('Recent update. ', 30);
        $tight = WorldKnowledgeRules::joinWithin($longBase, $tightTail, mb_strlen($tightTail, 'UTF-8') + WorldKnowledgeRules::MIN_USEFUL_CHARS);
        self::assertSame($tightTail, $tight);

        // fitTail drops oldest paragraphs first.
        $fitted = WorldKnowledgeRules::fitTail("First paragraph.\n\nSecond paragraph.\n\nFinal update.", 25);
        self::assertSame('Final update.', $fitted);

        // selectArticle preserves tail on dynamic appends, sets +dynamic, and falls back to readable gameplay facts.
        $withDynamic = [
            'factory' => [
                'basic_text' => $longBase,
                'basic_tags' => 'common',
                'advanced_text' => '',
                'advanced_tags' => 'minutemen',
            ],
            'custom' => null,
            'dynamic' => [
                ['basic_text' => 'The Castle was retaken.', 'advanced_text' => 'Ronnie Shaw reopened the armory.'],
            ],
        ];
        $advSelected = WorldKnowledgeRules::selectArticle('the_castle', $withDynamic, ['minutemen']);
        self::assertNotNull($advSelected);
        self::assertSame('factory+dynamic', $advSelected['source']);
        self::assertSame('advanced', $advSelected['access']);
        self::assertStringEndsWith("The Castle was retaken.\n\nRonnie Shaw reopened the armory.", $advSelected['content']);
        self::assertSame("The Castle was retaken.\n\nRonnie Shaw reopened the armory.", $advSelected['tail']);

        // Gameplay fact alone when reader has no level access, and withoutGameplayFacts() removes it.
        $factOnlyArticle = [
            'factory' => ['basic_text' => 'Secret.', 'basic_tags' => 'institute', 'advanced_text' => '', 'advanced_tags' => ''],
            'custom' => null,
            'dynamic' => [
                ['basic_text' => 'Witnessed a synth ambush at Bunker Hill.', 'audience' => ['bunker_hill']],
            ],
        ];
        $factOnly = WorldKnowledgeRules::selectArticle('synth_ambush', $factOnlyArticle, ['bunker_hill']);
        self::assertNotNull($factOnly);
        self::assertSame('factory+dynamic', $factOnly['source']);
        self::assertSame('basic', $factOnly['access']);
        self::assertSame('Witnessed a synth ambush at Bunker Hill.', $factOnly['content']);
        $stripped = WorldKnowledgeRules::withoutGameplayFacts(['synth_ambush' => $factOnlyArticle]);
        self::assertNull(WorldKnowledgeRules::selectArticle('synth_ambush', $stripped['synth_ambush'], ['bunker_hill']));

        // boundArticles enforces MAX_ARTICLE_CHARS, MAX_TOTAL_CHARS, MIN_USEFUL_CHARS, duplicate_text, article_limit, and tail preservation.
        $tailMarker = 'Latest Brotherhood mobilization order.';
        $art1 = ['topic' => 'a1', 'source' => 'factory', 'access' => 'basic', 'content' => str_repeat('Alpha sector report text. ', 100)];
        $art2 = ['topic' => 'a2', 'source' => 'factory', 'access' => 'basic', 'content' => str_repeat('Beta sector report text. ', 100)];
        $artDup = ['topic' => 'a2_dup', 'source' => 'factory', 'access' => 'basic', 'content' => $art2['content']];
        $art3 = [
            'topic' => 'a3',
            'source' => 'factory+dynamic',
            'access' => 'basic',
            'content' => str_repeat('Gamma archive background. ', 60) . "\n\n" . $tailMarker,
            'tail' => $tailMarker,
        ];
        $art4 = ['topic' => 'a4', 'source' => 'factory', 'access' => 'basic', 'content' => 'Fourth topic exceeds budget.'];

        $decisions = [];
        $bounded = WorldKnowledgeRules::boundArticles([$art1, $art2, $artDup, $art3, $art4], 5, $decisions);
        self::assertSame(['a1', 'a2', 'a3'], array_column($bounded, 'topic'));
        self::assertSame('included', $decisions['a1']);
        self::assertSame('included', $decisions['a2']);
        self::assertSame('duplicate_text', $decisions['a2_dup']);
        self::assertSame('included', $decisions['a3']);
        self::assertSame('character_budget', $decisions['a4']);
        self::assertArrayNotHasKey('tail', $bounded[2]);
        self::assertStringEndsWith($tailMarker, $bounded[2]['content']);
        self::assertLessThanOrEqual(
            WorldKnowledgeRules::MAX_TOTAL_CHARS,
            array_sum(array_map(static fn (array $a): int => mb_strlen($a['content'], 'UTF-8'), $bounded))
        );

        $limitDecisions = [];
        WorldKnowledgeRules::boundArticles([
            ['topic' => 't1', 'source' => 'factory', 'access' => 'basic', 'content' => 'One.'],
            ['topic' => 't2', 'source' => 'factory', 'access' => 'basic', 'content' => 'Two.'],
        ], 1, $limitDecisions);
        self::assertSame(['t1' => 'included', 't2' => 'article_limit'], $limitDecisions);
    }

    /**
     * Tests asksForLore(), decisionShortlist(12), topicsNamed(), and searchText().
     */
    public function testLoreQueryDetectionShortlistAndSearchText(): void
    {
        self::assertSame("nick valentine's agency", WorldKnowledgeRules::searchText("Nick Valentine\u{2019}s — Agency!"));
        self::assertTrue(WorldKnowledgeRules::asksForLore('Tell me about the Glowing Sea.'));
        self::assertTrue(WorldKnowledgeRules::asksForLore('What have you heard about Far Harbor?'));
        self::assertTrue(WorldKnowledgeRules::asksForLore('Do you know anything about Vault 81?'));
        self::assertTrue(WorldKnowledgeRules::asksForLore('History of the Minutemen?'));
        self::assertFalse(WorldKnowledgeRules::asksForLore("Don't tell me about the Institute."));
        self::assertFalse(WorldKnowledgeRules::asksForLore('Never mind, forget explaining that.'));
        self::assertFalse(WorldKnowledgeRules::asksForLore('Hand me a stimpak.'));

        // Build 15 topics sharing content words to confirm SHORTLIST_LIMIT = 12 and stable ranking.
        $index = [];
        for ($i = 1; $i <= 15; $i++) {
            $index[] = [
                'topic' => sprintf('vault_%02d', $i),
                'aliases' => $i === 14 ? 'vault experiment reactor' : 'vault shelter',
                'retrieval_phrases' => '',
            ];
        }
        $shortlist = WorldKnowledgeRules::decisionShortlist($index, 'Tell me about the reactor vault experiment.');
        self::assertCount(WorldKnowledgeRules::SHORTLIST_LIMIT, $shortlist);
        self::assertSame('vault_14', $shortlist[0]['id']);
        self::assertSame($shortlist, WorldKnowledgeRules::decisionShortlist($index, 'Tell me about the reactor vault experiment.'));

        // Stop words alone yield empty shortlist.
        self::assertSame([], WorldKnowledgeRules::decisionShortlist($index, 'Tell me about lore history please.'));
        self::assertSame(['vault_14'], WorldKnowledgeRules::topicsNamed($index, 'Vault Experiment Reactor'));
        self::assertSame([], WorldKnowledgeRules::topicsNamed($index, 'Vault'));
    }

    /**
     * Runtime access rules preserve K3 own-subject exclusion, Fallout prewar isolation,
     * reviewed quest-access gates, !tag over knowall, denial-only rules, and standalone advanced common.
     */
    public function testRuntimeAccessRulesAndFalloutInvariants(): void
    {
        // Denial-only rule parses as unrestricted with denied list, allowing non-raiders and denying raiders (even knowall).
        $parsed = \synthWorldKnowledgeParseAccessRule('!raider');
        self::assertSame([], $parsed['allowed']);
        self::assertSame(['raider'], $parsed['denied']);
        self::assertTrue($parsed['unrestricted']);

        $denialOnlyRow = [
            'topic' => 'settler_trade_route',
            'canonical_topic' => 'settler_trade_route',
            'topic_desc' => 'Caravans pass through Bunker Hill weekly.',
            'knowledge_class' => '!raider',
            'topic_desc_basic' => 'Traders travel the Commonwealth roads.',
            'knowledge_class_basic' => '!raider',
            'source_kind' => 'factory',
        ];
        $settler = \synthWorldKnowledgeAccessDecision($denialOnlyRow, ['settler'], ['npc' => [], 'quest_view' => []]);
        self::assertSame('advanced', $settler['level']);
        self::assertSame('unrestricted', $settler['reason']);

        $raiderKnowall = \synthWorldKnowledgeAccessDecision($denialOnlyRow, ['knowall', 'raider'], ['npc' => [], 'quest_view' => []]);
        self::assertSame('denied', $raiderKnowall['level']);
        self::assertSame('negative_class', $raiderKnowall['reason']);

        // !tag denies knowall even when positive tags are also present.
        $positivePlusDeny = [
            'topic' => 'railroad_hq',
            'canonical_topic' => 'railroad_hq',
            'topic_desc' => 'The Old North Church crypt hides Railroad HQ.',
            'knowledge_class' => 'railroad, !institute',
            'topic_desc_basic' => 'The Railroad hides somewhere in Boston.',
            'knowledge_class_basic' => 'common',
            'source_kind' => 'factory',
        ];
        $instituteKnowall = \synthWorldKnowledgeAccessDecision($positivePlusDeny, ['knowall', 'institute'], ['npc' => [], 'quest_view' => []]);
        self::assertSame('basic', $instituteKnowall['level']);
        self::assertSame('common', $instituteKnowall['reason']);

        // Standalone custom row allows "common" on advanced when it is the sole positive tag; factory row does not.
        $standaloneCommon = [
            'topic' => 'custom_wasteland_note',
            'canonical_topic' => 'custom_wasteland_note',
            'topic_desc' => 'Everyone in the Commonwealth knows this custom note.',
            'knowledge_class' => 'common',
            'topic_desc_basic' => '',
            'knowledge_class_basic' => '',
            'source_kind' => 'custom',
        ];
        $allowedStandalone = \synthWorldKnowledgeAccessDecision($standaloneCommon, [], ['npc' => [], 'quest_view' => []]);
        self::assertSame('advanced', $allowedStandalone['level']);
        self::assertSame('common', $allowedStandalone['reason']);

        $factoryCommonAdv = $standaloneCommon;
        $factoryCommonAdv['source_kind'] = 'factory';
        $deniedFactory = \synthWorldKnowledgeAccessDecision($factoryCommonAdv, [], ['npc' => [], 'quest_view' => []]);
        self::assertSame('denied', $deniedFactory['level']);

        // K3 PersonSubjects: own person article is denied with own_subject even for knowall.
        $prestonRow = [
            'topic' => 'preston_garvey',
            'canonical_topic' => 'preston_garvey',
            'category' => 'person',
            'topic_desc' => 'Preston Garvey leads the surviving Minutemen.',
            'knowledge_class' => 'minutemen',
            'topic_desc_basic' => 'Preston Garvey is a Minuteman.',
            'knowledge_class_basic' => 'common',
            'source_kind' => 'factory',
        ];
        $prestonNpc = [
            'npc_name' => 'Preston Garvey',
            'extended_data' => ['base_origin_plugin' => 'Fallout4.esm', 'baseid' => '0001A4D7'],
        ];
        self::assertTrue(PersonSubjects::isOwnArticle($prestonRow, $prestonNpc));
        $ownDecision = \synthWorldKnowledgeAccessDecision($prestonRow, ['knowall', 'minutemen'], ['npc' => $prestonNpc, 'quest_view' => []]);
        self::assertSame('denied', $ownDecision['level']);
        self::assertSame('own_subject', $ownDecision['reason']);

        // Another NPC reads Preston's article normally.
        $piperNpc = ['npc_name' => 'Piper Wright', 'extended_data' => ['base_origin_plugin' => 'Fallout4.esm', 'baseid' => '00002F1E']];
        $otherDecision = \synthWorldKnowledgeAccessDecision($prestonRow, ['commonwealth'], ['npc' => $piperNpc, 'quest_view' => []]);
        self::assertSame('basic', $otherDecision['level']);

        // Fallout prewar isolation: MQ101 Prewar Codsworth (000AA763) cannot read blank/common postwar rows even with knowall.
        $prewarCodsworth = [
            'actor_identity_id' => 77,
            'npc_name' => 'Codsworth',
            'extended_data' => ['base_origin_plugin' => 'Fallout4.esm', 'baseid' => '000AA763'],
        ];
        self::assertTrue(\synthWorldKnowledgeCurrentNpcIsPrewar($prewarCodsworth));
        $postwarRow = [
            'topic' => 'diamond_city',
            'canonical_topic' => 'diamond_city',
            'topic_desc' => 'Diamond City was built inside Fenway Park after the bombs.',
            'knowledge_class' => '',
            'topic_desc_basic' => 'A settlement in Fenway Park.',
            'knowledge_class_basic' => 'common',
            'source_kind' => 'factory',
        ];
        $prewarDenied = \synthWorldKnowledgeAccessDecision($postwarRow, ['knowall', 'commonwealth'], ['npc' => $prewarCodsworth, 'quest_view' => []]);
        self::assertSame('denied', $prewarDenied['level']);
        self::assertSame('era_not_authorized', $prewarDenied['reason']);

        $prewarRow = [
            'topic' => 'vault_tec',
            'canonical_topic' => 'vault_tec',
            'topic_desc' => 'Vault-Tec builds underground fallout shelters in 2077.',
            'knowledge_class' => 'prewar',
            'topic_desc_basic' => 'Vault-Tec markets nuclear shelters.',
            'knowledge_class_basic' => 'prewar, common',
            'source_kind' => 'factory',
        ];
        $prewarAllowed = \synthWorldKnowledgeAccessDecision($prewarRow, ['commonwealth'], ['npc' => $prewarCodsworth, 'quest_view' => []]);
        self::assertSame('advanced', $prewarAllowed['level']);

        // Reviewed Fallout quest-access gate: non-participant gets safe_basic only; verified participant gets reviewed advanced facts.
        $questRow = [
            'topic' => 'quest_when_freedom_calls',
            'canonical_topic' => 'quest_when_freedom_calls',
            'topic_desc' => 'UNREVIEWED RAW SPOILER TEXT MUST NEVER LEAK.',
            'knowledge_class' => '',
            'topic_desc_basic' => 'RAW BASIC TEXT.',
            'knowledge_class_basic' => 'region:commonwealth',
            'source_kind' => 'quest_rules',
        ];
        $nonParticipant = \synthWorldKnowledgeAccessDecision($questRow, ['knowall', 'commonwealth'], ['npc' => $piperNpc, 'quest_view' => []]);
        self::assertSame('basic', $nonParticipant['level']);
        self::assertSame('quest_public_premise', $nonParticipant['reason']);
        self::assertStringNotContainsString('SPOILER', $nonParticipant['description']);
        self::assertStringContainsString('Museum of Freedom', $nonParticipant['description']);

        $participantView = [
            'schema' => 'synth.quest.access.v1',
            'perspective' => 'npc',
            'observation' => 'complete',
            'roles' => [[
                'quest_key' => 'fallout4.esm|001A001C',
                'actor_key' => 'fallout4.esm|0001A4D7',
                'role' => 'quest_giver',
            ]],
        ];
        $participant = \synthWorldKnowledgeAccessDecision($questRow, ['commonwealth'], ['npc' => $prestonNpc, 'quest_view' => $participantView]);
        self::assertSame('advanced', $participant['level']);
        self::assertSame('quest_authored_participant', $participant['reason']);
        self::assertStringContainsString('Quincy', $participant['description']);
        self::assertStringNotContainsString('SPOILER', $participant['description']);

        // Unreviewed quest topic fails closed even for knowall.
        $unreviewedQuest = [
            'topic' => 'quest_unreviewed_secret',
            'canonical_topic' => 'quest_unreviewed_secret',
            'topic_desc' => 'Secret quest spoiler.',
            'knowledge_class' => '',
            'topic_desc_basic' => 'Basic quest spoiler.',
            'knowledge_class_basic' => 'common',
            'source_kind' => 'custom',
        ];
        $unreviewedDecision = \synthWorldKnowledgeAccessDecision($unreviewedQuest, ['knowall'], ['npc' => $piperNpc, 'quest_view' => []]);
        self::assertSame('denied', $unreviewedDecision['level']);
        self::assertSame('quest_rule_denied', $unreviewedDecision['reason']);
    }

    /**
     * K6b QuestStageUpdates preserves dynamic tails under long base text with word-boundary cuts.
     */
    public function testQuestStageUpdatesTailProtectionAndWordBoundaryCut(): void
    {
        $longBase = str_repeat('Concord was once a quiet Massachusetts town before the Great War. ', 50);
        $singleLongAppend = str_repeat('{{player}} helped the Minutemen drive off raiders at Concord. ', 20);
        $updated = QuestStageUpdates::applyAppends(
            [['rule' => 'mq_concord_100', 'basic' => $singleLongAppend, 'advanced' => '']],
            '',
            $longBase,
            'Nora'
        );

        // Single append > 800 chars is cut cleanly at word boundary with ellipsis and player name replaced.
        self::assertLessThanOrEqual(QuestStageUpdates::TAIL_CHARS, mb_strlen($updated['tails']['basic'], 'UTF-8'));
        self::assertStringEndsWith('…', $updated['tails']['basic']);
        self::assertStringContainsString('Nora helped', $updated['tails']['basic']);
        self::assertStringNotContainsString('{{player}}', $updated['tails']['basic']);

        // Long base is trimmed first so total stays within MAX_ARTICLE_CHARS and dynamic tail is intact at the end.
        self::assertLessThanOrEqual(WorldKnowledgeRules::MAX_ARTICLE_CHARS, mb_strlen($updated['basic'], 'UTF-8'));
        self::assertStringEndsWith($updated['tails']['basic'], $updated['basic']);
        self::assertSame(['mq_concord_100'], $updated['rules']['basic']);

        // Empty advanced base with basic-only append does NOT fabricate an advanced level.
        self::assertSame('', $updated['advanced']);
        self::assertSame([], $updated['rules']['advanced']);

        // Empty advanced base with an advanced append seeds from basic base and keeps basic+advanced tail.
        $seeded = QuestStageUpdates::applyAppends(
            [
                ['rule' => 'r_old', 'basic' => str_repeat('Ancient rumor. ', 55), 'advanced' => ''],
                ['rule' => 'r_new', 'basic' => '{{player}} secured the Castle.', 'advanced' => 'Artillery schematics were recovered.'],
            ],
            '',
            $longBase,
            'Nate'
        );
        self::assertLessThanOrEqual(WorldKnowledgeRules::MAX_ARTICLE_CHARS, mb_strlen($seeded['advanced'], 'UTF-8'));
        self::assertStringEndsWith("Nate secured the Castle.\n\nArtillery schematics were recovered.", $seeded['advanced']);
        self::assertSame(['r_new'], $seeded['rules']['advanced']);
    }

    /**
     * WorldKnowledgeLibrary allows cross-tier tag overlap, enforces valid tag syntax,
     * and refuses "common" on advanced edits of stock articles.
     */
    public function testWorldKnowledgeLibraryAllowsCrossTierOverlapAndRefusesStockAdvancedCommon(): void
    {
        $dao = new class extends WorldknowledgeArticleDao {
            public array $inserted = [];
            public array $refreshed = [];
            public array $rowsById = [
                10 => [
                    'entry_id' => 10,
                    'source_kind' => 'factory',
                    'is_active' => true,
                    'topic' => 'brotherhood_of_steel',
                    'canonical_topic' => 'brotherhood_of_steel',
                ],
            ];

            public function __construct()
            {
            }

            public function ownership(int $entryId): ?array
            {
                return $this->rowsById[$entryId] ?? null;
            }

            public function effectiveAliasRows(): array
            {
                return [];
            }

            public function effectiveOrigin(string $canonicalTopic): ?array
            {
                return $canonicalTopic === 'brotherhood_of_steel'
                    ? ['topic' => 'brotherhood_of_steel', 'canonical_topic' => 'brotherhood_of_steel', 'source_kind' => 'factory']
                    : null;
            }

            public function insertCustom(array $f): int
            {
                $this->inserted[] = $f;
                return 100 + count($this->inserted);
            }

            public function refreshCustomVector(string $canonicalTopic): void
            {
                $this->refreshed[] = $canonicalTopic;
            }
        };

        $library = new WorldKnowledgeLibrary($dao);

        // Cross-tier overlap (same tag on both advanced and basic, plus positive/negative across tiers) succeeds.
        $saved = $library->save([
            'topic' => 'paladin_danse_dossier',
            'aliases' => '',
            'topic_desc' => 'Danse leads Recon Squad Gladius.',
            'knowledge_class' => 'brotherhood_of_steel, !raider',
            'topic_desc_basic' => 'A Brotherhood Paladin stationed at Cambridge Police Station.',
            'knowledge_class_basic' => 'brotherhood_of_steel, raider, common',
            'tags' => 'brotherhood',
            'category' => 'person',
        ]);
        self::assertSame('created', $saved['mode']);
        self::assertSame('brotherhood_of_steel,!raider', $dao->inserted[0]['knowledge_class']);
        self::assertSame('brotherhood_of_steel,raider,common', $dao->inserted[0]['knowledge_class_basic']);

        // Standalone custom article allows "common" on advanced tier.
        $standaloneSaved = $library->save([
            'topic' => 'commonwealth_weather_almanac',
            'aliases' => '',
            'topic_desc' => 'Radstorms roll in from the Glowing Sea.',
            'knowledge_class' => 'common',
            'topic_desc_basic' => '',
            'knowledge_class_basic' => '',
            'tags' => '',
            'category' => 'lore',
        ]);
        self::assertSame('created', $standaloneSaved['mode']);
        self::assertSame('common', $dao->inserted[1]['knowledge_class']);

        // Stock article edit refuses "common" on advanced tier.
        $refusedStockCommon = false;
        try {
            $library->save([
                'origin' => 10,
                'topic' => 'brotherhood_of_steel',
                'aliases' => '',
                'topic_desc' => 'Extra Brotherhood detail.',
                'knowledge_class' => 'common',
                'topic_desc_basic' => 'Public Brotherhood summary.',
                'knowledge_class_basic' => 'common',
                'tags' => '',
                'category' => 'faction',
            ]);
        } catch (EditError $error) {
            $refusedStockCommon = $error->errorCode() === 'invalid_tags';
        }
        self::assertTrue($refusedStockCommon, 'Expected invalid_tags when adding common to stock advanced tier.');

        // Invalid tag syntax is refused.
        $refusedInvalid = false;
        try {
            $library->save([
                'topic' => 'bad_tag_topic',
                'aliases' => '',
                'topic_desc' => 'Details.',
                'knowledge_class' => 'bad$tag',
                'topic_desc_basic' => '',
                'knowledge_class_basic' => '',
                'tags' => '',
                'category' => 'lore',
            ]);
        } catch (EditError $error) {
            $refusedInvalid = $error->errorCode() === 'invalid_tags';
        }
        self::assertTrue($refusedInvalid, 'Expected invalid_tags for malformed tag syntax.');
    }

    /**
     * Prompt XML renderer omits denied articles cleanly, never emits denial or legacy tags,
     * uses <world_knowledge>, marks +dynamic sources, and enforces bounds & dedup.
     */
    public function testPromptXmlFramingOmitsDenialsAndEnforcesBounds(): void
    {
        $deniedXml = \synthWorldKnowledgeRenderArticleXml(
            ['source_kind' => 'factory'],
            ['topic' => 'secret', 'level' => 'denied', 'reason' => 'negative_class', 'description' => ''],
            'conversation'
        );
        self::assertSame('', $deniedXml);

        $tail = 'The Minutemen rebuilt the Castle radio tower.';
        $dynamicRow = ['source_kind' => 'factory'];
        $dynamicDecision = [
            'topic' => 'the_castle',
            'level' => 'basic',
            'reason' => 'common',
            'description' => str_repeat('Historical fortress overlooking Boston Harbor. ', 60) . "\n\n" . $tail,
            'quest_rules' => ['minutemen_castle_100'],
            'tail' => $tail,
        ];
        $articleXml = \synthWorldKnowledgeRenderArticleXml($dynamicRow, $dynamicDecision, 'conversation');
        self::assertStringContainsString('source="factory+dynamic"', $articleXml);
        self::assertStringContainsString($tail, $articleXml);
        self::assertStringNotContainsString('<denial', $articleXml);

        $decisions = [];
        $promptBlock = \synthWorldKnowledgeRenderXml([
            ['row' => ['source_kind' => 'factory'], 'decision' => ['topic' => 'denied_topic', 'level' => 'denied', 'reason' => 'own_subject', 'description' => '']],
            ['row' => $dynamicRow, 'decision' => $dynamicDecision, 'source' => 'conversation'],
            ['row' => ['source_kind' => 'custom'], 'decision' => ['topic' => 'dup_topic', 'level' => 'basic', 'reason' => 'common', 'description' => $dynamicDecision['description']]],
            ['row' => ['source_kind' => 'custom'], 'decision' => ['topic' => 'goodneighbor', 'level' => 'advanced', 'reason' => 'positive_class', 'description' => 'Hancock runs Goodneighbor for drifters and outcasts.']],
        ], WorldKnowledgeRules::DEFAULT_ARTICLES, 'grounded', $decisions);

        self::assertStringStartsWith('<world_knowledge status="grounded">', $promptBlock);
        self::assertStringEndsWith('</world_knowledge>', $promptBlock);
        $xml = new \SimpleXMLElement($promptBlock);
        self::assertSame('world_knowledge', $xml->getName());
        self::assertSame('grounded', (string) $xml['status']);
        self::assertCount(2, $xml->article);
        self::assertStringNotContainsString('<denial', $promptBlock);
        self::assertStringNotContainsString('denied_topic', $promptBlock);
        self::assertStringContainsString('topic="the_castle" source="factory+dynamic" access="basic"', $promptBlock);
        self::assertStringContainsString('topic="goodneighbor" source="custom" access="advanced"', $promptBlock);
        self::assertSame(['the_castle' => 'included', 'dup_topic' => 'duplicate_text', 'goodneighbor' => 'included'], $decisions);

        // All-denied input renders an empty string rather than an empty wrapper.
        self::assertSame('', \synthWorldKnowledgeRenderXml([
            ['row' => ['source_kind' => 'factory'], 'decision' => ['topic' => 'denied_only', 'level' => 'denied', 'reason' => 'missing_class', 'description' => '']],
        ]));
    }

    /**
     * With $knowsAll = true, selectArticle() and selectKnown() read every level (preferring advanced,
     * else basic) and every dynamic append regardless of level tags, !tag denials, or append audiences.
     */
    public function testSelectArticleAndSelectKnownWithKnowsAll(): void
    {
        $restrictedAdvanced = [
            'factory' => [
                'basic_text' => 'Secret basic summary.',
                'basic_tags' => 'railroad',
                'advanced_text' => 'Classified relay coordinates under CIT.',
                'advanced_tags' => 'institute, !minutemen',
            ],
            'custom' => null,
            'dynamic' => [
                [
                    'basic_text' => 'A Brotherhood patrol spotted relay activity.',
                    'advanced_text' => 'Teleporter telemetry spiked near Greenetech.',
                    'audience' => ['brotherhood_of_steel'],
                ],
            ],
        ];
        $basicOnlyEsoteric = [
            'factory' => [
                'basic_text' => 'Esoteric Vault-Tec engineering notes.',
                'basic_tags' => 'esoteric, !settler',
                'advanced_text' => '',
                'advanced_tags' => '',
            ],
            'custom' => null,
            'dynamic' => [
                [
                    'basic_text' => 'Diamond City scouts recovered a holotape.',
                    'audience' => ['diamond_city'],
                ],
            ],
        ];
        $customDenied = [
            'factory' => null,
            'custom' => self::entry('Hidden Railroad dead drop.', ['basic_tags' => 'railroad, !institute']),
        ];

        // Default ($knowsAll = false) with no tags denies all three articles and skips audience-restricted appends.
        self::assertNull(WorldKnowledgeRules::selectArticle('the_institute', $restrictedAdvanced, []));
        self::assertNull(WorldKnowledgeRules::selectArticle('vault_notes', $basicOnlyEsoteric, []));
        self::assertNull(WorldKnowledgeRules::selectArticle('dead_drop', $customDenied, []));
        self::assertSame([], WorldKnowledgeRules::selectKnown(
            ['the_institute', 'vault_notes', 'dead_drop'],
            [
                'the_institute' => $restrictedAdvanced,
                'vault_notes' => $basicOnlyEsoteric,
                'dead_drop' => $customDenied,
            ],
            []
        ));

        // $knowsAll = true reads the tagged advanced level and audience-restricted dynamic appends.
        $adv = WorldKnowledgeRules::selectArticle('the_institute', $restrictedAdvanced, [], true);
        self::assertNotNull($adv);
        self::assertSame('advanced', $adv['access']);
        self::assertSame('factory+dynamic', $adv['source']);
        self::assertSame(
            "Classified relay coordinates under CIT.\n\nA Brotherhood patrol spotted relay activity.\n\nTeleporter telemetry spiked near Greenetech.",
            $adv['content']
        );
        self::assertSame(
            "A Brotherhood patrol spotted relay activity.\n\nTeleporter telemetry spiked near Greenetech.",
            $adv['tail']
        );

        // Even when $npcTags holds a denied tag, $knowsAll = true bypasses levelAllows().
        $advDespiteDeny = WorldKnowledgeRules::selectArticle('the_institute', $restrictedAdvanced, ['minutemen'], true);
        self::assertNotNull($advDespiteDeny);
        self::assertSame('advanced', $advDespiteDeny['access']);

        // Basic-only esoteric article falls back to basic and includes its audience-restricted append.
        $basic = WorldKnowledgeRules::selectArticle('vault_notes', $basicOnlyEsoteric, [], true);
        self::assertNotNull($basic);
        self::assertSame('basic', $basic['access']);
        self::assertSame('factory+dynamic', $basic['source']);
        self::assertSame(
            "Esoteric Vault-Tec engineering notes.\n\nDiamond City scouts recovered a holotape.",
            $basic['content']
        );

        // Empty article still returns null under $knowsAll = true.
        self::assertNull(WorldKnowledgeRules::selectArticle('empty', ['factory' => null, 'custom' => null], [], true));

        // selectKnown() propagates $knowsAll = true across all candidate topics in order.
        $knownAll = WorldKnowledgeRules::selectKnown(
            ['the_institute', 'vault_notes', 'dead_drop', 'missing'],
            [
                'the_institute' => $restrictedAdvanced,
                'vault_notes' => $basicOnlyEsoteric,
                'dead_drop' => $customDenied,
            ],
            [],
            true
        );
        self::assertSame(
            ['the_institute' => 'advanced', 'vault_notes' => 'basic', 'dead_drop' => 'basic'],
            array_column($knownAll, 'access', 'topic')
        );
    }

    /**
     * Builds a custom-only authored row with basic text and the given columns overridden.
     *
     * @param array<string, mixed> $columns
     * @return array<string, mixed>
     */
    private static function entry(string $basicText, array $columns = []): array
    {
        return $columns + [
            'kind' => 'custom_only',
            'basic_text' => $basicText,
            'basic_tags' => null,
            'advanced_text' => null,
            'advanced_tags' => null,
            'known_by_races' => null,
            'known_by_factions' => null,
            'version_key' => null,
            'version_priority' => 0,
        ];
    }
}
