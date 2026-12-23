<?php

/**
 * The producers of the gameplay layer of World Knowledge (chevo's GameplayOghma worker rules, #719 and #732, for
 * Fallout 4): what play itself teaches NPCs, written to core_worldknowledge_acquaintance and core_worldknowledge_fact
 * and read by GameplayKnowledge. No model or network call; only registered NPCs (core_npc) learn, never the player.
 *
 * - Introductions (talk, party): when an NPC answers the player, it and each companion in the party have met (basic).
 *   Meeting on enough different game days (WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS or _PARTY_DAYS, 3) makes it advanced.
 *   Two companions travelling together count as party.
 * - Overheard names (heard_of): a registered NPC named in the player's line is heard of by the answering NPC and the
 *   party; named in the answer, by the party; named in an overheard vanilla line (context.observed_dialogue), by its
 *   granted witnesses; named in a book, magazine or terminal the player read, by the companions present. At most
 *   HEARD_PER_LINE names a line, and WORLDKNOWLEDGE_GAMEPLAY_BOOKS_TOPICS_PER_BOOK (3) a reading.
 * - Quest milestones (quest): when the game reports a quest started that has reviewed participants
 *   (data/fallout_quest_knowledge_rules.json), its participants have met.
 * - World events (crime, downed): a witnessed crime (context.world_events crime_witnessed) is a fact about the player
 *   for its witnesses. A registered NPC downed is a fact for the audience present, heard in the place after a game day.
 * - Deaths (death): a registered NPC's death in context.actor_events is a fact for itself, its registered killer and
 *   the audience present. With WORLDKNOWLEDGE_GAMEPLAY_FACTS_PLACE_ARTICLES on, the place gets a copy (rule happening).
 * - Places found (happening, off by default): the player at a location the location catalog reported as not discovered yet
 *   is a fact about that place, "{{player}} found <place>.", for the audience present and the companions.
 * - Happenings (happening, CHIM 4's GameplayOghma happenings): a location the player cleared (context.world_events
 *   location_cleared) is a fact about the player, "{{player}} [and party] cleared <place>.", for the audience present and
 *   the companions (actor_states teammates; "and party" only when one is present). An unregistered foe the player killed
 *   (actor_events death, other_actor 0x00000014) is one when its name starts "Legendary " or its captured level is at least
 *   RumorSeverity::HARD_KILL_LEVELS above the player's: "{{player}} killed a legendary <foe> at <place>." or "{{player}}
 *   killed <foe>, a far stronger foe, at <place>.". Both are rated by RumorSeverity (cleared and feat, the player counting
 *   as a profiled subject) and spread from the cleared place or the place of the kill. Other unregistered deaths teach
 *   nothing on their own.
 * - Group deaths (happening, CHIM 4's groupDeaths): every death record but the player's, registered or not, at a known place
 *   (world.location) and game time is counted in core_worldknowledge_death_tally (once per batch record, so a retry counts
 *   nothing). When WORLDKNOWLEDGE_GROUP_DEATHS_MIN (3) deaths happened there within WORLDKNOWLEDGE_GROUP_DEATHS_WINDOW_HOURS
 *   (24) game hours, the place gets one fact, "{{player}} killed <n> people at <place>." when the player killed every one,
 *   else "<n> people were killed at <place>.", for the audience present and the companions, spread from the place (base
 *   group 2, plus the Extra Death points for each death past the first). A death without a place or game time is not
 *   counted.
 * - Returns from the dead (context.actor_events kind resurrected): a registered NPC alive again ends its death facts
 *   learned before, so they are no longer told, spread or renewed. A later death adds a new fact.
 * - Rumors of the day (rumor): written by the daily rumor scan (workers/RumorScan) through rumor(), off by default.
 * - Crimes, deaths, happenings and rumors of the day are rated by RumorSeverity: their score sets how far they spread (witnesses
 *   only, the place, the region, every region) and until when they are told (expires_gamets).
 * - Who it is about (RumorSubject): a famous victim adds the Famous points, and its factions hear the rumor on their own day.
 * - At most WORLDKNOWLEDGE_GAMEPLAY_FACTS_MAX_PER_DAY (3) new facts a game day are written about one subject, and about the
 *   player at one place. Renewals, group deaths and hand-written rumors do not count toward it or stop at it.
 * - Party changes (party): a registered companion joining or leaving (player_event party_changed) is a fact for itself
 *   and the companions present, heard in the place after a game day.
 * - Repeats (renewals): a crime other than murder, a downed NPC, a death or a party change carries a renew key (crime:
 *   <kind>:<place>, downed:<victim>:<place>, death:<victim>:<killer>, party:<companion>:<joined|left>, cleared:<place>,
 *   feat:<foe>:<place>, group:<place>; a death's copy on its place adds :place). A repeat while a fact with
 *   its key is still told (and not judged none) renews that fact instead of adding one: it is told for its own severity's
 *   lifetime (MAX_AGE_DAYS without one) from the repeat and the repeat's audience hears it, once per fact and game day.
 *   A witnessed murder names no victim, so murders never renew. A party fact never renews past a newer opposite change.
 *   A group fact is written once a window: one learned in the window that is no longer told (judged none) is not written again.
 * - Hand-written rumors (plantRumor, extendRumor): written from the World Knowledge playthrough page for a place or
 *   everywhere (every region tag), heard at once, never judged and never spread; Extend renews any live fact.
 * - A player kill and the witnessed murder of it arrive in separate contexts, in either order. Whichever comes second
 *   folds into the first (same place, within MURDER_PAIR_GAMETS): one witnessed fact, "<victim> was killed by
 *   {{player}} at <place>.", for the witnesses and the audience present, with the higher-scored rating of the two.
 *   Each fact pairs once.
 * - Loading an earlier save removes the facts learned after the game time of the first context of the new session
 *   generation, so a kill undone by a reload is never told once game time passes it again (rewind()). Later contexts of
 *   one generation never rewind: they arrive out of game-time order. A retried world event adds no second fact.
 *
 * Settings (WorldKnowledgeGameplaySettings) switch producers off: Knows every acquaintance, Followers party changes, Deaths
 * downed NPCs and every death fact, one switch a crime, and Rumors the spread of any fact past its audience. An NPC that does
 * not learn (GameplayLearners) is never a reader, and nothing is recorded about one that may not be learned about.
 *
 * The context-admission producers run inside admission's transaction, so every value is checked against the table
 * constraints before it is written. Nothing is recorded while WORLDKNOWLEDGE_GAMEPLAY is off.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\DbManager\Dao\WorldKnowledgeDeathTallyDao;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\WorldKnowledgeGameplay;
use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\LocationManager\LocationTags;
use Synth\Managers\LocationManager\LocationVicinity;
use Throwable;

require_once __DIR__ . '/GameplayKnowledge.php';
require_once __DIR__ . '/RumorSeverity.php';
require_once dirname(__DIR__) . '/QuestManager/Native/quest_access.php';
require_once dirname(__DIR__) . '/ExtensionManager/Native/game_plugins.php';

final class GameplayLearning
{
    public const HEARD_PER_LINE = 3;
    /** How far apart in game time (one game hour) a player kill and a witnessed murder may be and still be one event. */
    public const MURDER_PAIR_GAMETS = 416_666; // GAMETS_PER_DAY / 24
    private const MAX_PARTY = 8;
    private const MAX_AUDIENCE = 12;
    private const MAX_QUEST_PARTICIPANTS = 6;
    private const MAX_LINE_BYTES = 2048;
    public const PLAYER_TAG = 'sole_survivor';
    /** The subject of a hand-written rumor: nobody in particular. */
    private const MANUAL_SUBJECT = ['word_of_mouth', 'Word of mouth'];
    public const MANUAL_DAYS = 7;
    public const MAX_MANUAL_DAYS = 365;
    /** The most deaths a group-deaths count reads (CHIM 4's GROUP_MAX_DEATHS). */
    private const GROUP_MAX_DEATHS = 200;

    /** After an NPC answered a v2 player turn on the legacy pipeline (TurnPostRequest). Never throws. */
    public static function afterReply(TurnContext $turn): void
    {
        $event = $turn->wireEvent;
        $player = \Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY');
        if (($event['protocol_version'] ?? 1) !== 2 || !in_array($turn->gameRequest[0] ?? '', ['inputtext', 'inputtext_s'], true)
            || \synth_protocol_response_is_narrator() || !is_array($player)) {
            return;
        }
        $world = \Synth\Bootstrap::config('SYNTH_TURN_WORLD_STATE');
        self::learnFromExchange($turn->db, strval($player['playthrough_id'] ?? ''),
            is_array($world) ? intval($world['game_time_ticks'] ?? 0) : 0, strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''),
            strval($player['display_name'] ?? ''),
            array_keys((array) json_decode(strval(\Synth\Bootstrap::config('CACHE_PARTY') ?? ''), true)),
            strval($turn->gameRequest[3] ?? ''),
            implode(' ', array_filter((array) \Synth\Managers\DialogueManager\TurnState::current()->talkedSoFar, 'is_string')));
    }

    /**
     * Introductions and overheard names of one answered exchange. $party are the companions' names; the player's own
     * name is never a subject. Never throws.
     *
     * @param list<mixed> $party
     */
    public static function learnFromExchange(?object $db, string $playthrough, int $gamets, string $speaker, string $playerName,
        array $party, string $playerLine, string $reply): void
    {
        $speakerTag = GameplayKnowledge::tag($speaker);
        if ($playthrough === '' || $speakerTag === '' || !GameplayKnowledge::enabled()) {
            return;
        }
        try {
            $companions = [];
            foreach (array_slice(array_filter($party, 'is_string'), 0, self::MAX_PARTY) as $name) {
                $tag = GameplayKnowledge::tag($name);
                if ($tag !== '' && $tag !== GameplayKnowledge::tag($playerName)) {
                    $companions[$tag] = self::name($name);
                }
            }
            $who = GameplayLearners::load($db, $playthrough);
            $day = intdiv(max(0, $gamets), GameplayKnowledge::GAMETS_PER_DAY);
            $inParty = isset($companions[$speakerTag]);
            foreach ($companions as $tag => $name) {
                if ($tag !== $speakerTag) {
                    self::meet($db, $who, $playthrough, $gamets, $day, $inParty ? 'party' : 'talk', [$speakerTag, self::name($speaker)], [$tag, $name]);
                }
            }
            $listeners = $companions;
            unset($listeners[$speakerTag]);
            self::hear($db, $playthrough, $gamets, $playerLine, [$speakerTag => true] + array_fill_keys(array_keys($listeners), true), $playerName);
            self::hear($db, $playthrough, $gamets, $reply, array_fill_keys(array_keys($listeners), true), $playerName);
        } catch (Throwable $exception) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'GameplayLearning', 'Nothing learned from the exchange (' . $exception::class . ').');
        }
    }

    /**
     * Names in an admitted overheard vanilla line, heard by its granted witnesses. Runs inside context admission.
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     */
    public static function observedDialogue(object $db, array $event): void
    {
        $payload = $event['payload'] ?? [];
        $observed = $payload['observed_dialogue'] ?? null;
        if (!is_array($observed) || !is_string($payload['playthrough_id'] ?? null) || !GameplayKnowledge::enabled()) {
            return;
        }
        $witnesses = [];
        foreach (array_slice((array) ($observed['witnesses']['actors'] ?? []), 0, self::MAX_AUDIENCE) as $actor) {
            $tag = is_array($actor) ? GameplayKnowledge::tag(strval($actor['display_name'] ?? '')) : '';
            if ($tag !== '') {
                $witnesses[$tag] = true;
            }
        }
        self::hear($db, $payload['playthrough_id'], self::gamets($payload), strval($observed['text'] ?? ''), $witnesses,
            strval($payload['player']['display_name'] ?? ''));
    }

    /**
     * Names in a newly recorded reading (title and text), heard of by the companions present (actor_states teammates,
     * never the player). Runs inside context admission, after ReadingHistory stored the reading.
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     */
    public static function readTogether(object $db, array $event, string $title, string $text): void
    {
        $payload = $event['payload'] ?? [];
        if (!is_string($payload['playthrough_id'] ?? null) || !GameplayKnowledge::enabled()) {
            return;
        }
        $names = WorldKnowledgeGameplaySettings::load()->bookTopics;
        if ($names === 0) {
            return;
        }
        $playerTag = GameplayKnowledge::tag(strval($payload['player']['display_name'] ?? ''));
        $companions = [];
        foreach ((array) ($payload['actor_states'] ?? []) as $state) {
            $tag = is_array($state) && ($state['teammate'] ?? false) === true ? GameplayKnowledge::tag(strval($state['actor']['display_name'] ?? '')) : '';
            if ($tag !== '' && $tag !== $playerTag && count($companions) < self::MAX_PARTY) {
                $companions[$tag] = true;
            }
        }
        self::hear($db, $payload['playthrough_id'], self::gamets($payload), $title . '. ' . $text, $companions,
            strval($payload['player']['display_name'] ?? ''), $names);
    }

    /**
     * Facts from an admitted context's world events: witnessed crimes, registered NPCs downed and locations the player
     * cleared. Runs inside context
     * admission, after WorldEventHistory stored them, only for the events it recorded for the first time ($new), so a
     * retried event never adds a second fact after its first folded into a death.
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     * @param array<string, true> $new The event IDs WorldEventHistory recorded from this context.
     */
    public static function worldEvents(object $db, array $event, array $new): void
    {
        $payload = $event['payload'] ?? [];
        $playthrough = $payload['playthrough_id'] ?? null;
        if (!isset($payload['world_events']) || !is_string($playthrough) || $playthrough === '' || !GameplayKnowledge::enabled()) {
            return;
        }
        $gamets = self::gamets($payload);
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        [$at, $place, $regions, $playerTag, $present] = self::scene($payload);
        $who = GameplayLearners::load($db, $playthrough);
        $registered = null;
        $settlement = null;
        $companions = null;
        foreach (\Synth\Managers\ContextManager\WorldEvent::validate($payload['world_events']) as $world) {
            $key = 'world:' . strval($event['session_id'] ?? '') . ':' . $world['event_id'];
            if (!isset($new[$world['event_id']]) || strlen($key) > 200) {
                continue;
            }
            if ($world['kind'] === 'crime_witnessed') {
                if (!($who->settings->crimes[$world['crime']] ?? true)) {
                    continue;
                }
                $witnesses = [];
                foreach ($world['witnesses'] as $form) {
                    $tag = GameplayKnowledge::tag($form['display_name']);
                    if ($tag !== '' && $tag !== $playerTag) {
                        $witnesses[] = $tag;
                    }
                }
                $settlement ??= self::inSettlement($db, $payload);
                $rating = $who->rate(RumorSeverity::score(in_array($world['crime'], ['murder', 'assault'], true)
                    ? $world['crime'] : 'crime', false, false, $settlement, count(array_unique($witnesses))), $gamets, $place, $regions);
                // A player kill already held as a death fact becomes this witnessed murder, with the higher rating.
                if ($world['crime'] === 'murder' && $gamets > 0 && WorldKnowledgeGameplay::foldMurder($db, $playthrough, 'death',
                    ' by ' . GameplayKnowledge::PLAYER . $at . '.', $gamets - self::MURDER_PAIR_GAMETS,
                    $gamets + self::MURDER_PAIR_GAMETS, null, null, null, array_slice($who->readers(array_values(array_unique($witnesses))), 0, 16),
                    $rating['spread'], $rating)) {
                    continue;
                }
                $what = ['murder' => 'committing murder', 'assault' => 'attacking someone', 'theft' => 'stealing',
                    'pickpocket' => 'picking someone\'s pocket'][$world['crime']];
                // A murder never renews: the witnessed murder names no victim, so two murders at a place are not one.
                self::fact($db, $who, $playthrough, self::PLAYER_TAG, 'the Sole Survivor', 'crime',
                    GameplayKnowledge::PLAYER . ' was seen ' . $what . $at . '.', $witnesses, $rating['spread'], $key, $gamets, $rating,
                    $world['crime'] === 'murder' || $place === '' ? null : 'crime:' . $world['crime'] . ':' . $place,
                    where: substr($at, 4));
            } elseif ($world['kind'] === 'downed') {
                $name = self::name($world['actor']['display_name']);
                $tag = GameplayKnowledge::tag($name);
                $registered ??= array_map(static fn (string $npc): string => GameplayKnowledge::tag($npc),
                    Npc::namesForPlaythrough($db, $playthrough, 2000));
                if ($tag === '' || $tag === $playerTag || !$who->settings->deaths || !$who->tracked($tag) || !in_array($tag, $registered, true)) {
                    continue;
                }
                self::fact($db, $who, $playthrough, $tag, $name, 'downed', $name . ' was badly hurt' . $at . '.',
                    array_values(array_unique(array_merge([$tag], $present))),
                    $place === '' ? [] : [['after' => $gamets + $day, 'tags' => [$place]]], $key, $gamets, null,
                    'downed:' . $tag . ':' . $place);
            } elseif ($world['kind'] === 'location_cleared') {
                // The player cleared a location: a fact for the audience present and the companions, spread from that place.
                $where = self::name($world['object']['display_name']);
                $whereTag = GameplayKnowledge::tag($where);
                if ($whereTag === '') {
                    continue;
                }
                $companions ??= self::companions($payload, $playerTag);
                $audience = array_values(array_unique(array_merge($present, $companions)));
                $settlement ??= self::inSettlement($db, $payload);
                $rating = $who->rate(RumorSeverity::score('cleared', true, false, $settlement, count($audience)),
                    $gamets, $whereTag, $regions);
                self::fact($db, $who, $playthrough, self::PLAYER_TAG, 'the Sole Survivor', 'happening', GameplayKnowledge::PLAYER
                    . ($companions === [] ? '' : ' and party') . ' cleared ' . $where . '.', $audience, $rating['spread'], $key,
                    $gamets, $rating, 'cleared:' . $whereTag, where: $where);
            }
        }
    }

    /**
     * Facts from the deaths in a newly admitted actor_events batch (death records, killer in other_actor): a registered
     * NPC killed or dead is a fact for itself, its registered killer and the audience present, spread by its severity
     * (RumorSeverity); an unregistered legendary or far stronger foe the player killed is a happening about the player.
     * Every death at a known place is tallied, and enough deaths there in the group window are a happening about the place.
     * Runs inside context admission, after worldEvents, only for a new batch. A player kill folds into a held witnessed murder fact instead (see the class comment).
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     */
    public static function actorDeaths(object $db, array $event): void
    {
        $payload = $event['payload'] ?? [];
        $playthrough = $payload['playthrough_id'] ?? null;
        $batch = $payload['actor_events'] ?? null;
        if (!is_array($batch) || !is_string($playthrough) || $playthrough === '' || !GameplayKnowledge::enabled()) {
            return;
        }
        $gamets = self::gamets($payload);
        [$at, $place, $regions, $playerTag, $present] = self::scene($payload);
        // Names come from this context's actor_states, where admission already bound each actor exactly once.
        $names = [];
        $levels = [];
        $playerLevel = null;
        $followers = [];
        foreach ((array) ($payload['actor_states'] ?? []) as $state) {
            $actor = is_array($state) ? ($state['actor'] ?? null) : null;
            if (is_array($actor) && is_string($actor['form_id'] ?? null) && is_string($actor['origin_plugin'] ?? null)) {
                $names[strtoupper($actor['form_id']) . '|' . strtolower($actor['origin_plugin'])] = self::name(strval($actor['display_name'] ?? ''));
                $level = is_int($state['level'] ?? null) && $state['level'] > 0 ? $state['level'] : null;
                $levels[strtoupper($actor['form_id']) . '|' . strtolower($actor['origin_plugin'])] = $level;
                if (strtoupper($actor['form_id']) === '0X00000014') {
                    $playerLevel = $level;
                }
                if (($state['teammate'] ?? false) === true) {
                    $followers[GameplayKnowledge::tag(strval($actor['display_name'] ?? ''))] = true;
                }
            }
        }
        $settlement = null;
        $nameOf = static fn (mixed $actor): string => is_array($actor)
            ? ($names[strtoupper(strval($actor['form_id'] ?? '')) . '|' . strtolower(strval($actor['origin_plugin'] ?? ''))] ?? '') : '';
        $registered = null;
        $companions = null;
        $tallied = null;
        $who = null;
        foreach ((array) ($batch['events'] ?? []) as $index => $record) {
            $kind = is_array($record) ? ($record['kind'] ?? '') : '';
            if ($kind !== 'death' && $kind !== 'resurrected') {
                continue;
            }
            $who ??= GameplayLearners::load($db, $playthrough);
            if ($kind === 'death' && !$who->settings->deaths) {
                continue;
            }
            // Every death but the player's at a known place and game time counts toward a group of deaths there.
            $tallyKey = strval($event['session_id'] ?? '') . ':' . strval($event['generation'] ?? '') . ':'
                . strval($batch['batch_id'] ?? '') . ':' . $index;
            if ($kind === 'death' && $place !== '' && $gamets > 0 && strlen($tallyKey) <= 190
                && strtoupper(strval($record['actor']['form_id'] ?? '')) !== '0X00000014'
                && WorldKnowledgeDeathTallyDao::current($db)->record($playthrough, $place, $gamets,
                    strtoupper(strval($record['other_actor']['form_id'] ?? '')) === '0X00000014', $tallyKey,
                    GameplayKnowledge::GAMETS_PER_DAY)) {
                $tallied = $tallyKey;
            }
            $owner = Npc::registeredEventActor($db, $playthrough, $record['actor']);
            // Alive again (context.actor_events.resurrected.v1): its death is no longer told, nor spread or renewed.
            if ($kind === 'resurrected') {
                if ($owner !== null && $gamets > 0) {
                    WorldKnowledgeGameplay::endDeathFacts($db, $playthrough, $owner, $gamets);
                }
                continue;
            }
            $victim = $nameOf($record['actor'] ?? null);
            $victimTag = GameplayKnowledge::tag($victim);
            if ($victimTag === '' || $victimTag === $playerTag) {
                continue;
            }
            if ($owner === null) {
                // An unregistered foe the player killed is a feat when legendary or far stronger (RumorSeverity::legendary,
                // HARD_KILL_LEVELS above the player's captured level): a fact about the player for the audience present
                // and the companions. Any other unregistered death teaches nothing.
                $level = is_array($record['actor'] ?? null) ? ($levels[strtoupper(strval($record['actor']['form_id'] ?? ''))
                    . '|' . strtolower(strval($record['actor']['origin_plugin'] ?? ''))] ?? null) : null;
                $legendary = RumorSeverity::legendary($victim);
                if (strtoupper(strval($record['other_actor']['form_id'] ?? '')) !== '0X00000014'
                    || (!$legendary && ($level === null || $playerLevel === null || $level < $playerLevel + RumorSeverity::HARD_KILL_LEVELS))) {
                    continue;
                }
                $key = 'feat:' . strval($event['session_id'] ?? '') . ':' . strval($event['generation'] ?? '') . ':'
                    . strval($batch['batch_id'] ?? '') . ':' . $index;
                $foe = $legendary ? trim(mb_substr($victim, 10, null, 'UTF-8')) : $victim;
                if (strlen($key) > 200 || $foe === '') {
                    continue;
                }
                $companions ??= self::companions($payload, $playerTag);
                $audience = array_values(array_unique(array_merge($present, $companions)));
                $settlement ??= self::inSettlement($db, $payload);
                $rating = $who->rate(RumorSeverity::score('feat', true, false, $settlement, count($audience)),
                    $gamets, $place, $regions);
                self::fact($db, $who, $playthrough, self::PLAYER_TAG, 'the Sole Survivor', 'happening', GameplayKnowledge::PLAYER . ' killed '
                    . ($legendary ? 'a legendary ' . $foe . $at : $foe . ', a far stronger foe' . ($at === '' ? '' : ',' . $at)) . '.',
                    $audience, $rating['spread'], $key, $gamets, $rating, $place === '' ? null : 'feat:' . $victimTag . ':' . $place,
                    where: substr($at, 4));
                continue;
            }
            if (!$who->tracked($victimTag)) {
                continue;
            }
            $byPlayer = strtoupper(strval($record['other_actor']['form_id'] ?? '')) === '0X00000014';
            $killer = $byPlayer ? GameplayKnowledge::PLAYER : $nameOf($record['other_actor'] ?? null);
            $killerTag = $byPlayer ? '' : GameplayKnowledge::tag($killer);
            $audience = [$victimTag];
            $registered ??= array_map(static fn (string $npc): string => GameplayKnowledge::tag($npc),
                Npc::namesForPlaythrough($db, $playthrough, 2000));
            if ($killerTag !== '' && $killerTag !== $victimTag && in_array($killerTag, $registered, true)) {
                $audience[] = $killerTag;
            }
            // A death item is the killing blow's weapon, validated as a weapon at admission. It goes before the killer, so
            // every player kill still ends " by {{player}} at <place>." for the witnessed-murder fold.
            $weapon = is_array($record['item'] ?? null) ? self::name(strval($record['item']['display_name'] ?? '')) : '';
            $text = $killer === '' || $killerTag === $victimTag
                ? $victim . ' died' . $at . '.'
                : $victim . ' was killed' . ($weapon !== '' ? ' with ' . $weapon : '') . ' by ' . $killer . $at . '.';
            // The victim is a registered NPC, so it scores as a profiled subject.
            $settlement ??= self::inSettlement($db, $payload);
            $subject = RumorSubject::npc($db, $playthrough, $victimTag, $victim);
            $rating = $who->rate(RumorSeverity::score('death', true, isset($followers[$victimTag]), $settlement,
                count(array_diff(array_unique($present), [$victimTag])), famous: $subject['famous']), $gamets, $place, $regions,
                $subject['factions']);
            // The identity prefix survives either murder fold. Legacy name keys never match a new death.
            $renewKey = 'actor-death:' . $owner . ':' . ($byPlayer ? 'player' : ($killerTag === '' ? 'none' : $killerTag));
            $key = 'death:' . strval($event['session_id'] ?? '') . ':' . strval($event['generation'] ?? '') . ':'
                . strval($batch['batch_id'] ?? '') . ':' . $index;
            // The place keeps its own copy, under its own rule so a murder never folds into it.
            if ($who->settings->placeArticles && $place !== '' && $place !== $victimTag && strlen($key) <= 194) {
                self::fact($db, $who, $playthrough, $place, substr($at, 4), 'happening', $text, array_merge($audience, $present),
                    $rating['spread'], $key . ':place', $gamets, $rating, $renewKey . ':place');
            }
            // A witnessed murder of the player already held becomes this death, named, with the higher rating.
            if ($byPlayer && $gamets > 0 && WorldKnowledgeGameplay::foldMurder($db, $playthrough, 'crime',
                GameplayKnowledge::PLAYER . ' was seen committing murder' . $at . '.', $gamets - self::MURDER_PAIR_GAMETS,
                $gamets + self::MURDER_PAIR_GAMETS, $victimTag, mb_substr($victim, 0, 120, 'UTF-8'), mb_substr($text, 0, 300, 'UTF-8'),
                array_slice($who->readers(array_values(array_unique(array_merge($audience, $present)))), 0, 16), $rating['spread'], $rating, $renewKey)) {
                continue;
            }
            if (strlen($key) > 200) {
                continue;
            }
            self::fact($db, $who, $playthrough, $victimTag, $victim, 'death', $text, array_merge($audience, $present), $rating['spread'],
                $key, $gamets, $rating, $renewKey);
        }
        if ($tallied === null) {
            return;
        }
        // Enough deaths at this place within the group window: one happening about the place, renewed by later deaths.
        $from = max(1, $gamets - intdiv($who->settings->groupWindowHours * GameplayKnowledge::GAMETS_PER_DAY, 24));
        $deaths = WorldKnowledgeDeathTallyDao::current($db)->countSince($playthrough, $place, $from, $gamets, self::GROUP_MAX_DEATHS);
        if ($deaths['count'] < $who->settings->groupMinDeaths) {
            return;
        }
        $companions ??= self::companions($payload, $playerTag);
        $audience = array_values(array_unique(array_merge($present, $companions)));
        $settlement ??= self::inSettlement($db, $payload);
        $rating = $who->rate(RumorSeverity::score('group', false, false, $settlement, count($audience))
            + ($deaths['count'] - 1) * $who->settings->severity->points('extra_death'), $gamets, $place, $regions);
        self::fact($db, $who, $playthrough, $place, substr($at, 4), 'happening', ($deaths['by_player']
            ? GameplayKnowledge::PLAYER . ' killed ' . $deaths['count'] . ' people' : $deaths['count'] . ' people were killed') . $at . '.',
            $audience, $rating['spread'], 'group:' . $tallied, $gamets, $rating, 'group:' . $place, null, $from);
    }

    /**
     * The player standing at a place its map marker had not discovered when the game last sent the location catalog has
     * found it: a fact about the place for the audience present and the companions, told in its region after the region
     * days. Off by default. Once a place, until an earlier save is loaded. Runs inside context admission, after actorDeaths.
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     */
    public static function placeFound(object $db, array $event): void
    {
        $payload = $event['payload'] ?? [];
        $playthrough = $payload['playthrough_id'] ?? null;
        $ref = LocationVicinity::localRef($payload['world']['location_ref'] ?? null);
        $gamets = self::gamets($payload);
        if ($ref === null || $gamets <= 0 || !is_string($playthrough) || $playthrough === '' || !GameplayKnowledge::enabled()) {
            return;
        }
        $who = GameplayLearners::load($db, $playthrough);
        if (!$who->settings->placesDiscovered) {
            return;
        }
        $found = \Synth\Core\DbManager\Dao\LocationDao::current($db)->placeFacts($ref[0], $ref[1], $playthrough);
        $name = self::name(strval($found['name'] ?? ''));
        $tag = GameplayKnowledge::tag($name);
        $key = 'found:' . $ref[0] . '|' . $ref[1];
        // A place without a map marker reports no discovered flag, so it cannot be told apart from one known for long.
        if ($found === null || $found['discovered'] !== false || $tag === '' || strlen($key) > 200) {
            return;
        }
        [, , $regions, $playerTag, $present] = self::scene($payload);
        self::fact($db, $who, $playthrough, $tag, $name, 'happening', GameplayKnowledge::PLAYER . ' found ' . $name . '.',
            array_merge($present, self::companions($payload, $playerTag)), $regions === [] ? [] : [['after' => $gamets
            + $who->settings->rumorDays['region_days'] * GameplayKnowledge::GAMETS_PER_DAY, 'tags' => $regions]], $key, $gamets);
    }

    /**
     * Facts from a newly recorded party_changed player event: each registered companion who joined "now travels with"
     * the player, each who left "no longer travels with" them, for itself and the companions present (actor_states
     * teammates), heard in the place after a game day. Runs inside context admission, after the event was stored.
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     * @param array<string, mixed> $transition The validated player_event.
     */
    public static function partyChanged(object $db, array $event, array $transition): void
    {
        $payload = $event['payload'] ?? [];
        $playthrough = $payload['playthrough_id'] ?? null;
        if (!is_string($playthrough) || $playthrough === '' || !GameplayKnowledge::enabled()) {
            return;
        }
        $who = GameplayLearners::load($db, $playthrough);
        if (!$who->settings->followers) {
            return;
        }
        $gamets = self::gamets($payload);
        [, $place, , $playerTag] = self::scene($payload);
        $companions = [];
        foreach ((array) ($payload['actor_states'] ?? []) as $state) {
            $tag = is_array($state) && ($state['teammate'] ?? false) === true ? GameplayKnowledge::tag(strval($state['actor']['display_name'] ?? '')) : '';
            if ($tag !== '' && $tag !== $playerTag && count($companions) < self::MAX_PARTY) {
                $companions[] = $tag;
            }
        }
        $registered = array_map(static fn (string $npc): string => GameplayKnowledge::tag($npc),
            Npc::namesForPlaythrough($db, $playthrough, 2000));
        $spread = $place === '' ? [] : [['after' => $gamets + GameplayKnowledge::GAMETS_PER_DAY, 'tags' => [$place]]];
        foreach (['joined' => ' now travels with ', 'left' => ' no longer travels with '] as $field => $verb) {
            foreach ((array) ($transition[$field] ?? []) as $member) {
                $name = self::name(strval($member['display_name'] ?? ''));
                $tag = GameplayKnowledge::tag($name);
                if ($tag === '' || $tag === $playerTag || !$who->tracked($tag) || !in_array($tag, $registered, true)) {
                    continue;
                }
                $key = 'party:' . strval($event['session_id'] ?? '') . ':' . strval($event['generation'] ?? '') . ':'
                    . strval($transition['event_id'] ?? '') . ':' . strval($member['form_id'] ?? '');
                if (strlen($key) <= 200) {
                    self::fact($db, $who, $playthrough, $tag, $name, 'party', $name . $verb . GameplayKnowledge::PLAYER . '.',
                        array_merge([$tag], $companions), $spread, $key, $gamets, null, 'party:' . $tag . ':' . $field,
                        'party:' . $tag . ':' . ($field === 'joined' ? 'left' : 'joined'));
                }
            }
        }
    }

    /**
     * Forgets the facts an earlier save never reached: the facts of the playthrough learned after the game time of the
     * first context of a session generation (a load or reconnect) are removed, and so are the quest steps its companions
     * witnessed after it (core_quest_witness) and the deaths tallied after it (core_worldknowledge_death_tally). Runs
     * inside context admission, before the producers, whether or not WORLDKNOWLEDGE_GAMEPLAY is on, and only for that
     * first context: later contexts of one generation arrive out of game-time order, so their game time is never a reload
     * signal.
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     */
    public static function rewind(object $db, array $event): void
    {
        $playthrough = $event['payload']['playthrough_id'] ?? null;
        $gamets = self::gamets($event['payload'] ?? []);
        if (is_string($playthrough) && $playthrough !== '' && $gamets > 0) {
            WorldKnowledgeGameplay::forgetFactsAfter($db, $playthrough, $gamets);
            // The deaths the loaded save never reached no longer count toward a group of deaths.
            WorldKnowledgeDeathTallyDao::current($db)->forgetAfter($playthrough, $gamets);
            // Companion quest memory forgets the steps the loaded save never reached too (QuestMilestones).
            \Synth\Core\Entities\System\QuestWitness::forgetAfter($db, $playthrough, $gamets);
        }
    }

    /**
     * Quest participants meet when the game reports their quest started. Runs inside context admission, after
     * QuestMilestones stored the steps.
     *
     * @param array<string, mixed> $event The admitted v2 context event.
     * @param list<array{event: array<string, mixed>, journal_witness: array<string, mixed>}> $grounded
     */
    public static function questSteps(object $db, array $event, array $grounded): void
    {
        $playthrough = $event['payload']['playthrough_id'] ?? null;
        if (!is_string($playthrough) || $playthrough === '' || !GameplayKnowledge::enabled()) {
            return;
        }
        $started = [];
        foreach ($grounded as $item) {
            $record = $item['event'];
            if (($record['kind'] ?? '') === 'started' && is_string($record['origin_plugin'] ?? null) && is_string($record['form_id'] ?? null)) {
                $started[mb_strtolower($record['origin_plugin'], 'UTF-8') . '|' . \synthExtractLocalFormIdFromRuntimeFormId($record['form_id'])] = true;
            }
        }
        if ($started === []) {
            return;
        }
        $who = GameplayLearners::load($db, $playthrough);
        if (!$who->settings->knows) {
            return;
        }
        $gamets = self::gamets($event['payload']);
        try {
            $quests = \synthQuestAccessCatalogue()['quests'];
        } catch (Throwable) {
            // An unreadable reviewed catalogue names no participants; the quest step itself is already stored.
            return;
        }
        foreach ($quests as $quest) {
            if (!isset($started[$quest['quest_key']])) {
                continue;
            }
            $people = [];
            foreach (array_slice($quest['participants'], 0, self::MAX_QUEST_PARTICIPANTS) as $participant) {
                $tag = GameplayKnowledge::tag(strval($participant['actor_name'] ?? ''));
                if ($tag !== '') {
                    $people[$tag] = self::name(strval($participant['actor_name']));
                }
            }
            foreach ($people as $subject => $name) {
                foreach (array_keys($people) as $reader) {
                    if ($reader !== $subject && $who->tracked((string) $subject) && $who->learns((string) $reader)) {
                        WorldKnowledgeGameplay::addAcquaintance($db, $playthrough, $subject, $name, $reader, 'basic', 'quest', $gamets);
                    }
                }
            }
        }
    }

    /**
     * Two Background Life roster NPCs the position reads found in one place (BglManager\BglEncounters): they met, as the
     * people present at an exchange do (rule `talk`). Never throws.
     */
    public static function metInBackground(?object $db, string $playthrough, int $gamets, string $left, string $right): void
    {
        $leftTag = GameplayKnowledge::tag($left);
        $rightTag = GameplayKnowledge::tag($right);
        if ($playthrough === '' || $gamets <= 0 || $leftTag === '' || $rightTag === '' || $leftTag === $rightTag
            || !GameplayKnowledge::enabled()) {
            return;
        }
        try {
            $who = GameplayLearners::load($db, $playthrough);
            if (!$who->settings->bgl || !$who->settings->bglCounts) {
                return;
            }
            self::meet($db, $who, $playthrough, $gamets, intdiv($gamets, GameplayKnowledge::GAMETS_PER_DAY), 'talk',
                [$leftTag, self::name($left)], [$rightTag, self::name($right)]);
        } catch (Throwable $exception) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'GameplayLearning', 'Nothing learned from the meeting (' . $exception::class . ').');
        }
    }

    /**
     * A rumor of the day (workers/RumorScan): rule `rumor`, within the table's bounds, skipped when nobody can read it, spread
     * from $place and $regions by its severity. A rumor about the player or a registered NPC scores as a profiled subject.
     * Runs inside the scan's marker transaction.
     *
     * @param list<string> $audience
     * @param list<string> $regions
     */
    public static function rumor(string $playthrough, string $subject, string $subjectName, string $text, array $audience,
        string $place, array $regions, string $sourceKey, int $gamets): void
    {
        $who = GameplayLearners::load(null, $playthrough);
        $registered = in_array($subject, array_map(static fn (string $npc): string
            => GameplayKnowledge::tag($npc), Npc::namesForPlaythrough(null, $playthrough, 2000)), true);
        if ($registered && !$who->tracked($subject)) {
            return;
        }
        $profiled = $subject === self::PLAYER_TAG || $registered;
        $about = $registered ? RumorSubject::npc(null, $playthrough, $subject, $subjectName) : ['famous' => false, 'factions' => []];
        $rating = $who->rate(RumorSeverity::score('rumor', $profiled, false, false, count(array_unique($audience)),
            famous: $about['famous']), $gamets, $place, $regions, $about['factions']);
        self::fact(null, $who, $playthrough, $subject, self::name($subjectName), 'rumor', $text, $audience, $rating['spread'], $sourceKey,
            $gamets, $rating);
    }

    // Whether a context happened in a settlement or a city: the location catalog's tags of its place or the place's region.
    // An unknown place (no location_ref or not in the catalog) is not one.
    private static function inSettlement(object $db, array $payload): bool
    {
        $ref = LocationVicinity::localRef($payload['world']['location_ref'] ?? null);
        $place = $ref === null ? null
            : \Synth\Core\DbManager\Dao\LocationDao::current($db)->placeFacts($ref[0], $ref[1], strval($payload['playthrough_id'] ?? ''));

        return $place !== null && (LocationTags::isRegion($place['tags']) || LocationTags::isRegion($place['region_tags']));
    }

    // Both NPCs met on game day $day; enough different days of the rule (party or talk) make it advanced, both ways.
    private static function meet(?object $db, GameplayLearners $who, string $playthrough, int $gamets, int $day, string $rule, array $left, array $right): void
    {
        if (!$who->settings->knows) {
            return;
        }
        $needed = $rule === 'party' ? $who->settings->partyDays : $who->settings->talkDays;
        foreach ([[$left, $right], [$right, $left]] as [[$subject, $subjectName], [$reader]]) {
            if ($subjectName === '' || !$who->tracked($subject) || !$who->learns($reader)) {
                continue;
            }
            $days = WorldKnowledgeGameplay::countMeeting($db, $playthrough, $subject, $subjectName, $reader, $rule, $gamets, $day);
            if ($days >= $needed) {
                WorldKnowledgeGameplay::addAcquaintance($db, $playthrough, $subject, $subjectName, $reader, 'advanced', $rule, $gamets);
            }
        }
    }

    // The registered NPCs a line names become heard of (basic) for each listener tag.
    private static function hear(?object $db, string $playthrough, int $gamets, string $line, array $listeners, string $playerName,
        int $limit = self::HEARD_PER_LINE): void
    {
        if ($listeners === [] || trim($line) === '') {
            return;
        }
        $names = GameplayKnowledge::mentioned($db, $playthrough, mb_strcut($line, 0, self::MAX_LINE_BYTES, 'UTF-8'), $limit);
        if ($names === []) {
            return;
        }
        $who = GameplayLearners::load($db, $playthrough);
        if (!$who->settings->knows) {
            return;
        }
        $playerTag = GameplayKnowledge::tag($playerName);
        foreach ($names as $name) {
            $subject = GameplayKnowledge::tag($name);
            $name = self::name($name);
            if ($subject === '' || $subject === $playerTag || $name === '' || !$who->tracked($subject)) {
                continue;
            }
            foreach (array_keys($listeners) as $reader) {
                if ($reader !== $subject && $who->learns((string) $reader)) {
                    WorldKnowledgeGameplay::addAcquaintance($db, $playthrough, $subject, $name, $reader, 'basic', 'heard_of', $gamets);
                }
            }
        }
    }

    // A fact with a valid audience, within the table's bounds; skipped when nobody can read it. $rating is its severity, or null.
    // With a $renewKey, a live fact of that key is renewed instead (unless a fact of the $supersededBy key is newer); with
    // $heldSince too, no fact is added while one of that key learned from that game time on is held, told or not. Without
    // $heldSince, a new fact stops at the day's limit for its subject (for the player: at $where, the place its text ends with).
    private static function fact(?object $db, GameplayLearners $who, string $playthrough, string $subject, string $subjectName, string $rule, string $text,
        array $audience, array $spread, string $sourceKey, int $gamets, ?array $rating = null, ?string $renewKey = null,
        ?string $supersededBy = null, ?int $heldSince = null, string $where = ''): void
    {
        $audience = array_slice($who->readers(array_values(array_unique($audience))), 0, 16);
        $spread = $who->settings->rumors ? $spread : [];
        if ($audience === [] || $subjectName === '') {
            return;
        }
        if ($renewKey !== null && $gamets > 0 && WorldKnowledgeGameplay::renewFact($db, $playthrough, $renewKey, $gamets, $audience,
            GameplayKnowledge::GAMETS_PER_DAY, GameplayKnowledge::MAX_AGE_DAYS, static fn (?string $severity): int
                => $severity === null ? GameplayKnowledge::MAX_AGE_DAYS : RumorSeverity::lifetimeDays($severity), $supersededBy)) {
            return;
        }
        if ($renewKey !== null && $heldSince !== null
            && WorldKnowledgeDeathTallyDao::current($db)->hasFactSince($playthrough, $renewKey, $heldSince)) {
            return;
        }
        $day = $gamets - $gamets % GameplayKnowledge::GAMETS_PER_DAY;
        if ($heldSince === null && $gamets > 0 && WorldKnowledgeGameplay::countFacts($db, $playthrough, $subject, $day,
            $day + GameplayKnowledge::GAMETS_PER_DAY, $subject === self::PLAYER_TAG && $where !== '' ? $where . '.' : '')
            >= $who->settings->maxFactsPerDay) {
            return;
        }
        $spreadTags = 0;
        foreach ($spread as $index => $step) {
            $spread[$index]['tags'] = array_slice(array_values(array_unique($step['tags'])), 0, max(0, 16 - $spreadTags));
            $spreadTags += count($spread[$index]['tags']);
        }
        WorldKnowledgeGameplay::addFact($db, $playthrough, $subject, mb_substr($subjectName, 0, 120, 'UTF-8'), $rule,
            mb_substr($text, 0, 300, 'UTF-8'), $audience, $spread, $sourceKey, $gamets, $rating, $renewKey);
    }

    /**
     * A hand-written rumor from the World Knowledge playthrough page, for the sole active load: {where: a place name or tag,
     * or "everywhere"; text: at most 300 characters; lifetime_days: 1 to 365, default 7}. It is heard at once by that place
     * (or every region), dated at the load's newest game time, never judged and never spread. Throws EditError.
     *
     * @param array<string, mixed> $body
     * @return array{fact_id: int, audience: list<string>, gamets: int, expires_gamets: int}
     */
    public static function plantRumor(array $body): array
    {
        if (array_diff(array_keys($body), ['where', 'text', 'lifetime_days', 'playthrough', 'load_key']) !== []) {
            throw EditError::invalid('Send only where, text, lifetime_days and optional playthrough and load_key.', 'bad_body');
        }
        $where = is_string($body['where'] ?? null) ? trim($body['where']) : '';
        $place = mb_strtolower($where, 'UTF-8') === 'everywhere' ? '' : GameplayKnowledge::tag($where);
        if ($place === '' && mb_strtolower($where, 'UTF-8') !== 'everywhere') {
            throw EditError::invalid('Name a place, or everywhere.', 'invalid_where');
        }
        $text = is_string($body['text'] ?? null)
            ? trim(preg_replace('/\s+/u', ' ', preg_replace('/[\p{C}<>{}]+/u', ' ', $body['text']) ?? '') ?? '') : '';
        if ($text === '' || mb_strlen($text, 'UTF-8') > 300) {
            throw EditError::invalid('Write the rumor in 1 to 300 characters.', 'invalid_text');
        }
        $days = $body['lifetime_days'] ?? self::MANUAL_DAYS;
        if (!is_int($days) || $days < 1 || $days > self::MAX_MANUAL_DAYS) {
            throw EditError::invalid('A rumor is told for 1 to 365 game days.', 'invalid_days');
        }
        $load = self::editableLoad($body);
        $audience = $place === '' ? RumorSeverity::ALL_REGIONS : [$place];
        $id = WorldKnowledgeGameplay::addManualRumor($load, self::MANUAL_SUBJECT[0], self::MANUAL_SUBJECT[1], $text, $audience,
            'manual:' . bin2hex(random_bytes(8)), $days, GameplayKnowledge::GAMETS_PER_DAY);
        if ($id === null) {
            throw EditError::conflict('The loaded game changed. Refresh and try again.', 'load_changed');
        }

        return ['fact_id' => $id, 'audience' => $audience, 'gamets' => $load['gamets'],
            'expires_gamets' => $load['gamets'] + $days * GameplayKnowledge::GAMETS_PER_DAY];
    }

    /**
     * Extend from the playthrough page: one live fact of the sole active load (told at its game time) is told {days: 1 to 365}
     * more game days from that time, once per fact and game day. Throws EditError.
     *
     * @param array<string, mixed> $body
     * @return array{fact_id: int, expires_gamets: int}
     */
    public static function extendRumor(int $factId, array $body): array
    {
        $days = $body['days'] ?? null;
        if (array_diff(array_keys($body), ['days', 'playthrough', 'load_key']) !== [] || !is_int($days) || $days < 1 || $days > self::MAX_MANUAL_DAYS) {
            throw EditError::invalid('Send days: 1 to 365.', 'invalid_days');
        }
        $result = WorldKnowledgeGameplay::extendFact(self::editableLoad($body), $factId, $days, GameplayKnowledge::GAMETS_PER_DAY,
            GameplayKnowledge::MAX_AGE_DAYS);

        return match (true) {
            is_array($result) => ['fact_id' => $factId] + $result,
            $result === 'renewed_today' => throw EditError::conflict('This rumor was already renewed today (game time).', 'renewed_today'),
            $result === 'lives_longer' => throw EditError::conflict('This rumor already lives longer.', 'lives_longer'),
            $result === 'not_live' => throw EditError::notFound('No rumor told now has that id.'),
            default => throw EditError::conflict('The loaded game changed. Refresh and try again.', 'load_changed'),
        };
    }

    // Visibility changes require a reviewed load and row, even for clients that omit scope on older edits.
    public static function setRumorSuppressed(int $factId, array $body, bool $suppressed): array
    {
        if ($factId < 1 || count($body) !== 3 || !is_string($body['playthrough'] ?? null)
            || !is_string($body['load_key'] ?? null) || !is_string($body['revision'] ?? null)
            || !preg_match('/\A[a-f0-9]{32}\z/', $body['revision'])) {
            throw EditError::invalid('Refresh to review this rumor before editing.', 'invalid_review');
        }
        $load = self::editableLoad($body);
        if (!WorldKnowledgeGameplay::setSuppressed($load, $factId, $body['revision'], $suppressed)) {
            throw EditError::conflict('The rumor or load changed. Refresh before writing.', 'rumor_changed');
        }

        return ['fact_id' => $factId, 'suppressed' => $suppressed];
    }

    // The sole active load for dashboard edits. Older Add and Extend clients can omit the load key.
    private static function editableLoad(array $body): array
    {
        if (!GameplayKnowledge::enabled()) {
            throw EditError::conflict('Gameplay World Knowledge is off.', 'disabled');
        }
        $load = WorldKnowledgeGameplay::rumorScanLoad();
        if ($load === null) {
            throw EditError::conflict('One active playthrough with a game clock is required. Load a save first.', 'no_load');
        }

        if ((array_key_exists('playthrough', $body) && $body['playthrough'] !== $load['playthrough_id'])
            || (array_key_exists('load_key', $body) && $body['load_key'] !== $load['load_key'])) {
            throw EditError::conflict('The playthrough changed. Refresh before writing.', 'load_changed');
        }
        return $load;
    }

    // The tags of the companions present (actor_states teammates, never the player), at most MAX_PARTY.
    private static function companions(array $payload, string $playerTag): array
    {
        $companions = [];
        foreach ((array) ($payload['actor_states'] ?? []) as $state) {
            $tag = is_array($state) && ($state['teammate'] ?? false) === true ? GameplayKnowledge::tag(strval($state['actor']['display_name'] ?? '')) : '';
            if ($tag !== '' && $tag !== $playerTag && count($companions) < self::MAX_PARTY) {
                $companions[$tag] = $tag;
            }
        }

        return array_values($companions);
    }

    /**
     * Where a context happened, for facts: the " at <place>" suffix, the place tag, the region tags, the player's tag and
     * the tags of the audience present (never the player).
     *
     * @return array{0: string, 1: string, 2: list<string>, 3: string, 4: list<string>}
     */
    private static function scene(array $payload): array
    {
        $location = self::name(strval($payload['world']['location'] ?? ''));
        $regions = array_values(array_filter(\synthWorldKnowledgeNormalizeRegionTags(strval($payload['world']['worldspace'] ?? '')),
            static fn (string $tag): bool => GameplayKnowledge::tag($tag) === $tag));
        $playerTag = GameplayKnowledge::tag(strval($payload['player']['display_name'] ?? ''));
        $present = [];
        foreach (array_slice((array) ($payload['audience'] ?? []), 0, self::MAX_AUDIENCE) as $member) {
            $tag = is_array($member) ? GameplayKnowledge::tag(strval($member['display_name'] ?? '')) : '';
            if ($tag !== '' && $tag !== $playerTag) {
                $present[] = $tag;
            }
        }

        return [$location === '' ? '' : ' at ' . $location, GameplayKnowledge::tag($location), $regions, $playerTag, $present];
    }

    // An NPC or place name as plain text: no markup or control characters, at most 60 characters.
    private static function name(string $name): string
    {
        $name = preg_replace('/\s*\[[^\]]*\]\s*$/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\p{C}<>{}]+/u', ' ', $name) ?? '') ?? '');

        return mb_substr($name, 0, 60, 'UTF-8');
    }

    /** The captured game time of a context payload; 0 when it has none. */
    private static function gamets(array $payload): int
    {
        $ticks = $payload['world']['game_time_ticks'] ?? 0;

        return is_int($ticks) && $ticks > 0 ? $ticks : 0;
    }
}
