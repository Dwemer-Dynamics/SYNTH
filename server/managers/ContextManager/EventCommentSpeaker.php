<?php

/**
 * Decides whether a game event gets a comment, and which of the offered NPCs says it.
 *
 * Candidates come from the captured context (candidatesFromContext()). The checks
 * run in a fixed order and the first that fails is the reason nothing is said:
 *
 * 1. gap: an unprompted line (event comment, post-combat remark, bored line) was
 *    spoken within the gap (MIN_GAP_SECONDS unless a setting changes it);
 * 2. budget: MAX_PER_10_MINUTES unprompted lines (unless a setting changes it) were spoken in the last 10 minutes;
 * 3. cooldown: this event was commented on within its wait (the catalog cooldown by default);
 * 4. disabled: no candidate has the event in its RPG_COMMENTS list, or a party
 *    event was offered no follower;
 * 5. npc_cooldown: every candidate left commented on an event within the NPC's wait (NPC_COOLDOWN_SECONDS by default).
 *
 * EventCommentTuning reads the settings behind the gap, the budget and both waits.
 *
 * The candidates left are scored: a follower +3, the speaker of the last
 * unprompted line -2, -1 per 1000 units of distance (at most -2), +0.5 when it
 * sees the Sole Survivor; ties go to the nearer, then the lower actor key.
 *
 * Only the chosen turn rolls before admission. The
 * history holds only lines that reached the client (see
 * ProtocolEventDao::unpromptedLinesSince), so a declined or failed request never counts.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Closure;
use Synth\Core\DbManager\Dao\ConfigSettingDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Dao\ProtocolEventDao;
use Synth\Core\Doctrine\EntityManagerFactory;

final class EventCommentSpeaker
{
    public const MIN_GAP_SECONDS = 30;
    public const MAX_PER_10_MINUTES = 3;
    public const NPC_COOLDOWN_SECONDS = 90;
    // NPCs one trigger may offer as speakers.
    public const MAX_CANDIDATES = 8;
    // Real seconds the budget counts lines over.
    public const BUDGET_WINDOW_SECONDS = 600;

    public const CHOSEN = 'chosen';
    public const GAP = 'gap';
    public const BUDGET = 'budget';
    public const COOLDOWN = 'cooldown';
    public const DISABLED = 'disabled';
    public const NPC_COOLDOWN = 'npc_cooldown';
    // None of the offered NPCs passed the caller's own filter (pick()'s $only), such as being told about a quest.
    public const NOT_ELIGIBLE = 'not_eligible';

    /**
     * @param Closure(string): mixed $npcTypes The RPG_COMMENTS list of one candidate, by actor key.
     */
    public function __construct(private readonly Closure $npcTypes)
    {
    }

    /** History window a caller must load: the budget window or the longest cooldown, whichever is longer. */
    public static function historySeconds(): int
    {
        return max(self::BUDGET_WINDOW_SECONDS, EventCommentTuning::longestWait(), EventCommentTuning::npcWait());
    }

    /**
     * Picks the NPC who comments on $event, or none with the reason.
     *
     * @param list<array{key: string, distance: float, follower: bool, sees_player: bool}> $candidates
     * @param list<array{event: ?string, speaker: ?string, at: float}> $history Spoken unprompted lines, newest first;
     *     event is the catalog event commented on (null for a bored line) and at is Unix seconds.
     * @return array{reason: string, candidate: ?array{key: string, distance: float, follower: bool, sees_player: bool}}
     */
    public function choose(string $event, array $candidates, array $history, float $now): array
    {
        $row = EventCommentCatalog::row($event);
        $none = static fn (string $reason): array => ['reason' => $reason, 'candidate' => null];
        $within = static fn (array $line, int $seconds): bool => $line['at'] > $now - $seconds;

        if ($history !== [] && $within($history[0], EventCommentTuning::gap())) {
            return $none(self::GAP);
        }
        $budget = EventCommentTuning::maxPerTenMinutes();
        if ($budget > 0 && count(array_filter($history, static fn (array $line): bool => $within($line, self::BUDGET_WINDOW_SECONDS))) >= $budget) {
            return $none(self::BUDGET);
        }
        $comments = array_values(array_filter($history, static fn (array $line): bool => $line['event'] !== null));
        $cooldown = EventCommentTuning::cooldown($event);
        foreach ($comments as $line) {
            if ($line['event'] === $event && $within($line, $cooldown)) {
                return $none(self::COOLDOWN);
            }
        }

        $enabled = array_values(array_filter($candidates, function (array $candidate) use ($event, $row): bool {
            if ($row['audience'] === EventCommentCatalog::AUDIENCE_PARTY && !$candidate['follower']) {
                return false;
            }
            $types = ($this->npcTypes)($candidate['key']);
            return is_array($types) && in_array($event, array_map(EventCommentCatalog::canonical(...), $types), true);
        }));
        if ($enabled === []) {
            return $none(self::DISABLED);
        }
        $npcWait = EventCommentTuning::npcWait();
        $rested = array_values(array_filter($enabled, static function (array $candidate) use ($comments, $within, $npcWait): bool {
            foreach ($comments as $line) {
                if ($line['speaker'] === $candidate['key'] && $within($line, $npcWait)) {
                    return false;
                }
            }
            return true;
        }));
        if ($rested === []) {
            return $none(self::NPC_COOLDOWN);
        }

        $lastSpeaker = $history[0]['speaker'] ?? null;
        usort($rested, static fn (array $a, array $b): int => [self::score($b, $lastSpeaker), $a['distance'], $a['key']]
            <=> [self::score($a, $lastSpeaker), $b['distance'], $b['key']]);

        return ['reason' => self::CHOSEN, 'candidate' => $rested[0]];
    }

    /**
     * Admits one v2 event comment for the NPC the client asked: reads the spoken unprompted lines, runs choose() and,
     * when chosen, claims the unprompted gap under $gapKey so two concurrent requests cannot both speak. Returns CHOSEN,
     * a reason from choose(), or 'gap_claimed' when another request took the gap first.
     *
     * @param array<string, mixed> $event The admitted trigger.
     * @param array<string, mixed> $context synth_protocol_current_context() for it.
     * @param mixed $types The asked NPC's RPG_COMMENTS list.
     * @throws \DomainException When the context or event is unusable.
     * @throws \RuntimeException When the history read failed.
     */
    public static function admit($db, array $event, array $context, string $rpgType, mixed $types, string $gapKey): string
    {
        $name = EventCommentCatalog::canonical($rpgType);
        $target = is_array($context['target'] ?? null) ? self::key($context['target']) : null;
        if ($target === null || !is_array($context['payload'] ?? null) || !EventCommentCatalog::has($name)) {
            throw new \DomainException('event_comment_context_required');
        }
        $result = (new self(static fn (string $key): mixed => $key === $target ? $types : null))
            ->choose($name, self::candidatesFromContext($context['payload'], [$target]), self::history($db, $event, $context), microtime(true));
        if ($result['reason'] !== self::CHOSEN) {
            return $result['reason'];
        }

        require_once dirname(__DIR__, 2) . '/core/dbmanager/EntityManagerFactory.php';
        return ConfigSettingDao::using(EntityManagerFactory::forSharedSession($db))->claimCooldown('conf', $gapKey, EventCommentTuning::gap())
            ? self::CHOSEN : 'gap_claimed';
    }

    /**
     * Picks which offered NPC of a v2 trigger's candidates comments on $rpgType, without claiming anything: the offered
     * NPCs the captured context heard and holds as alive, calm, free and registered, each with its own profile's
     * RPG_COMMENTS list. admit() later checks the pick again and claims the gap. Returns the picked identity as the
     * context captured it, or the reason nothing is said.
     *
     * @param array<string, mixed> $event The admitted trigger with payload.candidates.
     * @param array<string, mixed> $context synth_protocol_current_context() for it.
     * @param mixed $defaultTypes The RPG_COMMENTS list of a profile that sets none.
     * @return array{reason: string, identity: ?array<string, mixed>, npc_id?: int}
     * @throws \DomainException When the context or event is unusable.
     * @throws \RuntimeException When a read failed.
     */
    public static function pick($db, array $event, array $context, string $rpgType, mixed $defaultTypes, ?array $only = null): array
    {
        $name = EventCommentCatalog::canonical($rpgType);
        $offered = self::offeredKeys($event['payload'] ?? []);
        if ($offered === null || !is_array($context['payload'] ?? null) || !EventCommentCatalog::has($name)) {
            throw new \DomainException('event_comment_context_required');
        }
        // A caller may narrow the offer to the NPCs it found eligible (quest comments: those told about the quest).
        if ($only !== null) {
            $offered = array_values(array_intersect($offered, $only));
            if ($offered === []) {
                return ['reason' => self::NOT_ELIGIBLE, 'identity' => null];
            }
        }
        // Who the context heard, by key, with the name it captured.
        $heard = [];
        foreach ($context['payload']['audience'] ?? [] as $member) {
            $key = is_array($member) ? self::key($member) : null;
            if ($key !== null && in_array($key, $offered, true)) {
                $heard[$key] ??= $member;
            }
        }
        $free = [];
        foreach ($context['payload']['actor_states'] ?? [] as $state) {
            $key = is_array($state['actor'] ?? null) ? self::key($state['actor']) : null;
            if ($key !== null && ($state['disabled'] ?? true) === false && ($state['talking_to_player'] ?? true) === false
                && ($state['life_state'] ?? '') === 'alive') {
                $free[$key] = true;
            }
        }
        $candidates = array_values(array_filter(self::candidatesFromContext($context['payload'], array_keys($heard)),
            static fn (array $candidate): bool => isset($free[$candidate['key']])));
        $types = [];
        $npcIds = [];
        if ($candidates !== []) {
            $found = NpcDao::current()->rechatCandidates(json_encode(array_values(array_intersect_key($heard,
                array_flip(array_column($candidates, 'key')))), JSON_THROW_ON_ERROR), (string) $event['session_id']);
            if ($found === null) {
                throw new \RuntimeException('event_comment_candidates_read_failed');
            }
            foreach ($found as $row) {
                $metadata = json_decode((string) ($row['profile_metadata'] ?? '{}'), true);
                if (!is_array($metadata) && $name === EventCommentCatalog::QUEST_UPDATED) {
                    continue;
                }
                $metadata = is_array($metadata) ? $metadata : [];
                $key = self::key(json_decode((string) $row['identity'], true) ?: []);
                if ($key !== null) {
                    // A zero quest chance excludes this informed NPC before scoring. No draw or second query.
                    if ($name === EventCommentCatalog::QUEST_UPDATED) {
                        $npc = json_decode((string) ($row['npc'] ?? ''), true);
                        if (!is_array($npc) || empty($row['npc_id'])
                            || EventCommentChance::percent(EventCommentChance::QUEST, $metadata, $npc) === 0) {
                            continue;
                        }
                        $npcIds[$key] = (int) $row['npc_id'];
                    }
                    $types[$key] = array_key_exists('RPG_COMMENTS', $metadata) ? $metadata['RPG_COMMENTS'] : $defaultTypes;
                }
            }
        }
        $result = (new self(static fn (string $key): mixed => $types[$key] ?? null))
            ->choose($name, $candidates, self::history($db, $event, $context), microtime(true));

        $key = $result['candidate']['key'] ?? null;
        $pick = ['reason' => $result['reason'], 'identity' => $key === null ? null : $heard[$key]];
        if (isset($npcIds[$key])) {
            $pick['npc_id'] = $npcIds[$key];
        }
        return $pick;
    }

    /**
     * pick() for a party change: a joined member when one is offered and passes, else a remaining offered NPC. A member
     * who left is never picked, even when the context still shows it as a teammate.
     *
     * @param array<string, mixed> $transition The bound party_changed transition (joined and/or left members).
     * @return array{reason: string, identity: ?array<string, mixed>}
     * @throws \DomainException When the context or event is unusable.
     * @throws \RuntimeException When a read failed.
     */
    public static function pickParty($db, array $event, array $context, array $transition, mixed $defaultTypes): array
    {
        $offered = self::offeredKeys($event['payload'] ?? []);
        if ($offered === null) {
            throw new \DomainException('event_comment_context_required');
        }
        $keys = static fn (string $field): array => array_values(array_filter(array_map(
            static fn (array $member): ?string => self::key($member), $transition[$field] ?? [])));
        $offered = array_values(array_diff($offered, $keys('left')));
        $joined = array_values(array_intersect($offered, $keys('joined')));
        $remaining = array_values(array_diff($offered, $joined));
        $pick = ['reason' => self::NOT_ELIGIBLE, 'identity' => null];
        if ($joined !== []) {
            $pick = self::pick($db, $event, $context, EventCommentCatalog::PARTY_CHANGED, $defaultTypes, $joined);
            // Gap, budget and event cooldown hold for every speaker; only a joined member's own state falls through.
            if ($pick['identity'] !== null || in_array($pick['reason'], [self::GAP, self::BUDGET, self::COOLDOWN], true)) {
                return $pick;
            }
        }
        return $remaining === [] ? $pick
            : self::pick($db, $event, $context, EventCommentCatalog::PARTY_CHANGED, $defaultTypes, $remaining);
    }

    /**
     * The actor keys a trigger offers as speakers, or null when its candidates are malformed: 1 to MAX_CANDIDATES
     * distinct identities of the actor's playthrough, the actor among them. Shapes are checked at ingress first.
     *
     * @param array<string, mixed> $payload The trigger payload.
     * @return list<string>|null
     */
    public static function offeredKeys(array $payload): ?array
    {
        $candidates = $payload['candidates'] ?? null;
        $actor = is_array($payload['actor'] ?? null) ? self::key($payload['actor']) : null;
        if (!is_array($candidates) || !array_is_list($candidates) || $candidates === [] || count($candidates) > self::MAX_CANDIDATES
            || $actor === null) {
            return null;
        }
        $keys = [];
        foreach ($candidates as $candidate) {
            $key = is_array($candidate) ? self::key($candidate) : null;
            if ($key === null || in_array($key, $keys, true) || $candidate['playthrough_id'] !== $payload['actor']['playthrough_id']) {
                return null;
            }
            $keys[] = $key;
        }

        return in_array($actor, $keys, true) ? $keys : null;
    }

    /** Whether an init asks for server-chosen event comments on a lane that may have them: v2, flat and listed, or VR 1.2.72 with its world event token. */
    public static function isOffered(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && ((($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
            && in_array('dialogue.event_comments', $event['capabilities'] ?? [], true)) || VrPlayerEvents::eventCommentsAdmitted($event));
    }

    // The spoken unprompted lines of this session and playthrough over historySeconds(), newest first, as choose() reads them.
    private static function history($db, array $event, array $context): array
    {
        $rows = ProtocolEventDao::current($db)->unpromptedLinesSince(strval($event['session_id'] ?? ''), intval($event['generation'] ?? 0),
            strval($context['payload']['playthrough_id'] ?? ''), self::historySeconds(), strval($event['request_id'] ?? ''));
        if ($rows === false) {
            throw new \RuntimeException('event_comment_history_read_failed');
        }

        return array_map(static fn (array $row): array => [
            'event' => match ($row['kind']) {
                'companion_combat_comment' => EventCommentCatalog::COMBAT_END,
                'player_reaction', 'world_reaction' => $row['event_kind'],
                'quest_updated' => EventCommentCatalog::QUEST_UPDATED,
                'overheard_reaction' => EventCommentCatalog::OVERHEARD,
                default => null,
            },
            'speaker' => self::key(json_decode((string) $row['speaker'], true) ?: []),
            'at' => (float) $row['at'],
        ], $rows);
    }

    /**
     * The candidates of a captured v2 context: each named actor in its actor_states that is alive, calm and not
     * the Sole Survivor. $only limits them to those actor keys (the NPC the client asked for, today).
     *
     * @param array<string, mixed> $payload The context payload.
     * @param list<string>|null $only
     * @return list<array{key: string, distance: float, follower: bool, sees_player: bool}>
     */
    public static function candidatesFromContext(array $payload, ?array $only = null): array
    {
        $player = is_array($payload['player'] ?? null) ? self::key($payload['player']) : null;
        $candidates = [];
        foreach ($payload['actor_states'] ?? [] as $state) {
            $key = is_array($state['actor'] ?? null) ? self::key($state['actor']) : null;
            if ($key === null || $key === $player || isset($candidates[$key]) || ($only !== null && !in_array($key, $only, true))
                || ($state['alive'] ?? false) !== true || ($state['in_combat'] ?? true) !== false
                || ($state['hostile_to_player'] ?? true) !== false) {
                continue;
            }
            $distance = $state['distance'] ?? null;
            $candidates[$key] = [
                'key' => $key,
                'distance' => (is_int($distance) || is_float($distance)) && $distance >= 0 ? (float) $distance : 0.0,
                'follower' => ($state['teammate'] ?? false) === true,
                'sees_player' => ($state['line_of_sight'] ?? '') === 'visible',
            ];
        }

        return array_values($candidates);
    }

    /** One actor's key: upper-case form ID, lower-case plugin and playthrough; null when any is missing. */
    public static function key(array $identity): ?string
    {
        foreach (['form_id', 'origin_plugin', 'playthrough_id'] as $field) {
            if (!is_string($identity[$field] ?? null) || $identity[$field] === '') {
                return null;
            }
        }

        return strtoupper($identity['form_id']) . '|' . strtolower($identity['origin_plugin']) . '|' . $identity['playthrough_id'];
    }

    /** The plain score of one candidate; see the class comment. */
    private static function score(array $candidate, ?string $lastSpeaker): float
    {
        return ($candidate['follower'] ? 3.0 : 0.0)
            - ($lastSpeaker !== null && $candidate['key'] === $lastSpeaker ? 2.0 : 0.0)
            - min(2.0, $candidate['distance'] / 1000.0)
            + ($candidate['sees_player'] ? 0.5 : 0.0);
    }
}
