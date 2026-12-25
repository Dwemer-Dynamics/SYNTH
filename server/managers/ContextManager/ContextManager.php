<?php

namespace Synth\Managers\ContextManager;

use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRequest;
use Synth\Managers\SaveState\SaveState;

require_once dirname(__DIR__, 2).'/core/entities/dialogue.php';
require_once dirname(__DIR__, 2).'/managers/CharacterManager/Native/synth_biography.php';
require_once dirname(__DIR__, 2).'/managers/ListenerManager/Native/synth_location.php';
require_once dirname(__DIR__, 2).'/managers/PromptManager/Native/synth_condition_prompt.php';
require_once dirname(__DIR__, 2).'/managers/ContextManager/Native/synth_control.php';
require_once dirname(__DIR__, 2).'/managers/QuestManager/Native/quest_knowledge.php';

// Bounded turn context: the snapshot's situation and recent heard conversation with this NPC.
final class ContextManager
{
    public const HISTORY_ROWS = 12;
    public const LINE_CHARS = 1000;
    public const DIARY_TOPIC_CHARS = 200;
    public const DIARY_CHARS = 2000;

    // The database and claimed owner are optional so pure history/situation callers need neither. Without them
    // the quest reader is unavailable and no diary is read.
    public function __construct(private SaveState $saves, private $db = null, private ?\SYNTHClaimedRequest $owner = null) {}

    public function situation(TurnRequest $request, ?PlacedCharacter $character = null): array
    {
        $payload = $request->context['payload'];
        $spectating = $this->db !== null && Spectator::enabled($this->db);
        if ($spectating) $payload['audience'] = Spectator::withoutPlayer($payload['audience'] ?? []);
        $situation = ['player' => strval($request->context['player']['display_name'] ?? ''),
            'audience' => array_values(array_filter(array_map(static fn($actor) => is_array($actor)
                ? strval($actor['display_name'] ?? '') : '', $payload['audience'] ?? [])))];
        if (is_array($payload['world'] ?? null)) {
            $situation['world'] = array_intersect_key($payload['world'], array_flip(['location', 'time', 'weather']));
            if (isset($situation['world']['weather']) && is_string($situation['world']['weather'])) {
                $normalizedWeather = \Synth\Managers\WorldManager\WeatherNormalizer::normalize($situation['world']['weather']);
                if ($normalizedWeather !== '') {
                    $situation['world']['weather'] = $normalizedWeather;
                } else {
                    unset($situation['world']['weather']);
                }
            }
        }
        // The location catalog adds the kind of place, the discovered and named places nearby and the named place the player
        // is at, on the current map only; the `location.vicinity` setting (LOCATION_VICINITY) turns them all off. The player's
        // game location overrides (Locations page) rename or hide the current location and add its description (location_about).
        $vicinity = ['place' => '', 'near' => '', 'named' => '', 'about' => '', 'names' => [], 'world_location' => null];
        if ($this->db !== null && is_array($payload) && \Synth\Managers\LocationManager\LocationVicinity::enabled($this->db))
            $vicinity = \Synth\Managers\LocationManager\LocationVicinity::lines($payload, $this->db);
        if ($vicinity['world_location'] !== null && isset($situation['world'])) {
            if ($vicinity['world_location'] === '') unset($situation['world']['location']);
            else $situation['world']['location'] = $vicinity['world_location'];
        }
        $location = synth_location_prompt_line($payload['world'] ?? null, $vicinity['place'], $vicinity['names']);
        if ($location !== '') $situation['location'] = $location;
        if ($vicinity['about'] !== '') $situation['location_about'] = $vicinity['about'];
        if ($vicinity['near'] !== '') $situation['nearby'] = $vicinity['near'];
        if ($vicinity['named'] !== '') $situation['named_place'] = $vicinity['named'];
        // The settlement the player is in (context.settlements.v1): its name and workshop ratings.
        $settlement = \Synth\Managers\WorldManager\SettlementContext::promptLine(is_array($payload) ? $payload : null);
        if ($settlement !== '') $situation['settlement'] = $settlement;
        // Only this snapshot's rows for the exact player and responder; never a name match or an older value.
        $situation['condition'] = \synth_condition_prompt(is_array($payload) ? $payload : [],
            is_array($request->context['player'] ?? null) ? $request->context['player'] : [],
            is_array($request->context['target'] ?? null) ? $request->context['target'] : []);
        // One bounded, deduplicated line from the same exact rows; the stored setting can turn it off.
        $line = ConditionProjector::line($request->event, is_array($payload) ? $payload : [],
            !$spectating && is_array($request->context['player'] ?? null) ? $request->context['player'] : [],
            is_array($request->context['target'] ?? null) ? $request->context['target'] : [],
            ['player' => $request->context['player']['display_name'] ?? '', 'responder' => $request->context['target']['display_name'] ?? ''],
            ConditionProjector::enabled($this->db, [],
                ConditionProjector::metadata($character?->profile['metadata'] ?? null),
                ConditionProjector::metadata($character?->npc['metadata'] ?? null)
                + ConditionProjector::metadata($character?->npc['extended_data'] ?? null)));
        if ($line !== '') $situation['condition_line'] = $line;
        // The player's live standing with the major factions from this snapshot (context.player_standing.v1).
        $standing = trim(PlayerStanding::promptSection(is_array($payload) ? $payload : [], $situation['player'] !== '' ? $situation['player'] : 'The player'));
        if ($standing !== '' && !$spectating) $situation['faction_standing'] = $standing;
        // Live merchant vendor-chest stock & caps from this snapshot (context.merchant_stock.v1).
        $responderIdentity = $character !== null ? $character->identity
            : (is_array($request->context['target'] ?? null) ? $request->context['target'] : []);
        $merchantStock = trim(MerchantStock::promptSection(is_array($payload) ? $payload : [], $responderIdentity));
        if ($merchantStock !== '' && !$spectating) $situation['merchant_stock'] = $merchantStock;
        // Detailed player Power Armor telemetry (context.power_armor_detail.v1) and career stats (context.player_stats.v1).
        $playerLabel = $situation['player'] !== '' ? $situation['player'] : 'The player';
        $powerArmorStatus = trim(PowerArmorDetail::promptSection(is_array($payload) ? $payload : [], $playerLabel));
        if ($powerArmorStatus !== '' && !$spectating) $situation['power_armor_status'] = $powerArmorStatus;
        $careerStats = trim(PlayerCareerStats::promptSection(is_array($payload) ? $payload : [], $playerLabel));
        if ($careerStats !== '' && !$spectating) $situation['player_career_stats'] = $careerStats;
        if ($spectating) {
            unset($situation['player'], $situation['condition']['player']);
            return $situation;
        }
        // Explicit public address: the player spoke to everyone in the audience, not to this responder alone.
        if (\synth_control_everyone_input($request->event)) $situation['addressed_everyone'] = true;
        return $situation;
    }

    // The addressed actor's own SPECIAL values from this bound snapshot; never a name or stored profile.
    public function skills(TurnRequest $request, PlacedCharacter $character): string
    {
        return \synth_actor_stats_prompt($request->event, \synth_actor_stats_state($request->context, $character->identity));
    }

    // Oldest first. This NPC's own lines and player input addressed to it lose the speaker prefix and
    // talking-to suffix. Player input addressed to someone else, or without a readable addressee, keeps its
    // stored attribution so it is never presented as direct input to this NPC; its talking-to suffix, even one
    // with an unparseable name, leads the line so truncation of a long body cannot cut it off. Observed vanilla
    // lines (`backgroundchat`) are never player input and stay verbatim whatever their literal text ends with.
    public function history(TurnRequest $request, PlacedCharacter $character): array
    {
        $messages = [];
        foreach (array_reverse($this->saves->conversationRows($request->event, $character->displayName(), self::HISTORY_ROWS)) as $row) {
            $text = strval($row['data']);
            $suffix = preg_match('/\s+\((?:talking|Talking) to ([^()]*)\)$/u', $text, $match, PREG_OFFSET_CAPTURE) === 1;
            // Only this NPC's own delivered replies are assistant turns; witnessed lines by others stay attributed.
            $own = $row['type'] === 'chat' && intval($row['own'] ?? 1) === 1;
            if ($own || ($row['type'] === 'inputtext' && $suffix && $match[1][0] === $character->displayName())) {
                if ($suffix) $text = substr($text, 0, $match[0][1]);
                $colon = strpos($text, ': ');
                $text = $colon === false ? $text : substr($text, $colon + 2);
            } elseif (in_array($row['type'], ['inputtext', 'chat'], true)
                && preg_match('/^(.*)\s+(\((?:talking|Talking) to .*\))$/su', $text, $tail) === 1) {
                $text = $tail[2].' '.$tail[1];
            }
            $text = trim($text);
            if ($text !== '') $messages[] = ['role' => $own ? 'assistant' : 'user',
                'content' => mb_substr($text, 0, self::LINE_CHARS)];
        }
        return $messages;
    }

    // The addressed actor's latest diary entry visible at this turn's saved frontier, when its profile opts in.
    // synth_diary_visible is the authority: the canonical identity bound to this placed NPC and the save's
    // ancestry, never the profile's actor, a display name or a newer save. It is read under the claim lock, so a
    // stale or superseded turn reads nothing; cancellation propagates and any other failure omits the entry.
    // Returns escaped, bounded text; no provider is called and nothing is written.
    public function latestDiary(TurnRequest $request, PlacedCharacter $character): string
    {
        $metadata = json_decode(strval($character->profile['metadata'] ?? ''), true);
        if ($this->db === null || $this->owner === null || $this->owner->event !== $request->event || !is_array($metadata)
            || !filter_var($metadata['LATEST_DIARY_CONTEXT_ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN)) return '';
        try {
            require_once dirname(__DIR__, 2).'/managers/MemoryManager/Native/synth_diary_state.php';
            $entry = $this->db->withClaimedRequestLock($this->owner,
                fn($connection, array $event): ?array => \synth_diary_visible($this->db, $event, $character->identityId), 2000);
        } catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\Throwable) { return ''; }
        $content = trim(mb_substr(strval($entry['content'] ?? ''), 0, self::DIARY_CHARS));
        if ($content === '') return '';
        $topic = trim(mb_substr(strval($entry['topic'] ?? ''), 0, self::DIARY_TOPIC_CHARS));
        return htmlspecialchars(($topic !== '' ? "Date: {$topic}\n" : '').$content, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    // The existing locked quest reader for this exact claimed request and addressed NPC: attributed player reports
    // and authored participant background, never the player's journal. Native /talk modes are never the narrator.
    // A failed read is optional context and yields the unavailable view.
    public function questKnowledge(TurnRequest $request, PlacedCharacter $character): array
    {
        if ($this->db === null || $this->owner === null) return \synthQuestKnowledgeUnavailable();
        try {
            return \synthQuestKnowledgeView($this->db, $request->event, $request->context, $character->identity, false, $this->owner);
        } catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\Throwable) { return \synthQuestKnowledgeUnavailable(); }
    }

    // Notes the player explicitly handed to this exact NPC in the request's saved ancestry, as the bounded quoted
    // <shared_notes> block (ReadingManager\ReadableNotes). The player's private reads never qualify; a failed read is
    // optional context and yields no block.
    public function noteKnowledge(TurnRequest $request, PlacedCharacter $character): string
    {
        if ($this->db === null || $this->owner === null || $this->owner->event !== $request->event) return '';
        return \Synth\Managers\ReadingManager\ReadableNotes::knowledge($this->db, $this->owner, $character->identity);
    }

    // Titles the player read while this NPC stood by unaddressed, as the short <recent_reads> block
    // (ReadingManager\RecentReads). Optional context: a failed read yields no block.
    public function recentReads(PlacedCharacter $character): string
    {
        return $this->db === null ? '' : \Synth\Managers\ReadingManager\RecentReads::knowledge($this->db, $character->identity);
    }
}
