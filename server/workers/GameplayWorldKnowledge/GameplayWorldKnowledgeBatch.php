<?php

/**
 * Cursor-driven transactional Gameplay World Knowledge batch processor for SYNTH's
 * PostgreSQL schema and Fallout 4.
 *
 * Reads new records strictly after the playthrough's cursors in core_worldknowledge_gameplay_state
 * inside one DB transaction, writes distinct contact days to core_worldknowledge_gameplay_contact
 * (linked via source_event_id FK ON DELETE CASCADE for exact save-rewind), writes knows/fact/spread
 * rows to core_worldknowledge_update, and advances cursors idempotently.
 *
 * Covers:
 * - Native /talk and legacy turns (talk & party encounters -> basic knows -> advanced knows)
 * - Relationship progression (core_relationship_revision -> advanced knows)
 * - Lore heard in conversation -> unlocks matching catalog topic articles (basic) for listeners
 * - Books/readables read -> unlocks topic articles per book for present companions
 * - Followers joined / left party
 * - Places / locations discovered (when WORLDKNOWLEDGE_GAMEPLAY_PLACES_DISCOVERED is on)
 * - Background Life encounters/fights & delivered letters
 * - Deaths (with weapon suffix), resurrected, downed, location_cleared, and crimes
 * - Rumor spread progression (witnesses -> region -> faction -> neighbours -> commonwealth)
 * - Shadow mode (WORLDKNOWLEDGE_GAMEPLAY_SHADOW tags rows as shadow without prompt leakage)
 * - A switch for lore, books, followers and Background Life, and a limit per line and per book
 * - Per-NPC learns/tracked gating via WorldKnowledgeGameplaySettings
 * - Limits per article: names on one level, and new facts in one game day
 */
declare(strict_types=1);

namespace Synth\Workers\GameplayWorldKnowledge;

use Doctrine\DBAL\Connection;
use Synth\Core\DbManager\Dao\SessionTransactionDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayContactDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayStateDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\WorldKnowledgeSubject;
use Synth\Managers\WorldKnowledgeManager\DynamicWorldKnowledgeAdmin;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;
use Synth\Managers\WorldKnowledgeManager\RumorSeverity;
use Synth\Managers\WorldKnowledgeManager\RumorSubject;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplayRules;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplaySettings;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules;
use Throwable;

require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_retrieval.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_topic.php';

final class GameplayWorldKnowledgeBatch
{
    private const KIND_TALK = 'talk';
    private const KIND_PARTY = 'party';
    private const DEFAULT_BATCH = 500;

    /** @var array<string, array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> indexed by lowercase name */
    private array $npcsByName = [];

    /** @var array<int, array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> indexed by core_npc.id */
    private array $npcsById = [];

    /** @var array<int, int> actor_identity_id => core_npc.id */
    private array $identityToNpcId = [];

    /** @var array<string, string>|null lowercase phrase => canonical topic for lore/place articles */
    private ?array $loreNames = null;

    /** @var array<string, string>|null lowercase phrase => canonical topic for all articles (books) */
    private ?array $allTopicNames = null;

    /** @var array<string, list<string>> topic => list of base tags */
    private array $subjectTopicsByNpcId = [];

    /** @var array{events: int, contacts: int, knows: int, facts: int, spreads: int, relationships: int, bgl_encounters: int, bgl_letters: int, milestones: int} */
    public array $stats = [
        'events' => 0,
        'contacts' => 0,
        'knows' => 0,
        'facts' => 0,
        'spreads' => 0,
        'relationships' => 0,
        'bgl_encounters' => 0,
        'bgl_letters' => 0,
        'milestones' => 0,
    ];

    public function __construct(
        private readonly string $playthroughId,
        private readonly WorldKnowledgeGameplaySettings $settings,
        private readonly ?object $db = null,
        private readonly int $batchSize = self::DEFAULT_BATCH,
    ) {
    }

    /**
     * Runs one transactional batch for $playthroughId. Returns true if any new records were processed.
     */
    public function run(): bool
    {
        if ($this->playthroughId === '') {
            return false;
        }
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($this->db);

        return (bool) $this->inTransaction($conn, fn (): bool => $this->executeBatch($conn));
    }

    /**
     * Advances all cursors to current latest IDs without writing any gameplay rows (used when disabled).
     */
    public function skipToLatest(): void
    {
        if ($this->playthroughId === '') {
            return;
        }
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($this->db);
        $this->inTransaction($conn, function () use ($conn): void {
            $stateDao = WorldKnowledgeGameplayStateDao::current($this->db);
            $state = $stateDao->lockState($this->playthroughId);

            $state['last_event_id'] = max($state['last_event_id'], (int) ($conn->fetchOne('SELECT COALESCE(MAX(rowid), 0) FROM public.core_context_event') ?: 0));
            $state['last_milestone_id'] = max($state['last_milestone_id'], (int) ($conn->fetchOne(
                'SELECT COALESCE(MAX(id), 0) FROM public.core_quest_milestone WHERE playthrough_id = :p',
                ['p' => $this->playthroughId]
            ) ?: 0));
            $state['last_relationship_change_id'] = max($state['last_relationship_change_id'], (int) ($conn->fetchOne(
                'SELECT COALESCE(MAX(r.history_event_id), 0) FROM public.core_relationship_revision r
                 JOIN public.core_history_event h ON h.id = r.history_event_id WHERE h.playthrough_id = :p',
                ['p' => $this->playthroughId]
            ) ?: 0));
            $state['last_bgl_encounter_id'] = max($state['last_bgl_encounter_id'], (int) ($conn->fetchOne(
                'SELECT COALESCE(MAX(id), 0) FROM public.core_bgl_encounter WHERE playthrough_id = :p',
                ['p' => $this->playthroughId]
            ) ?: 0));
            $state['last_bgl_letter_id'] = max($state['last_bgl_letter_id'], (int) ($conn->fetchOne(
                'SELECT COALESCE(MAX(id), 0) FROM public.core_bgl_letter_delivery WHERE playthrough_id = :p',
                ['p' => $this->playthroughId]
            ) ?: 0));

            $stateDao->saveState($this->playthroughId, $state);
        });
    }

    /**
     * Runs $fn inside an active DB transaction (joining any caller-owned transaction).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function inTransaction(Connection $conn, callable $fn): mixed
    {
        $driver = $conn->getDriver();
        $alreadyInTx = $driver instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? ($driver->session()->isTransactionIdle() === false)
            : $conn->isTransactionActive();
        if ($alreadyInTx) {
            return $fn();
        }
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $tx = new SessionTransactionDao($driver->session());
            if ($tx->begin() === false) {
                throw new \RuntimeException('Unable to begin GameplayWorldKnowledge transaction.');
            }
            try {
                $result = $fn();
                if ($tx->commit() === false) {
                    throw new \RuntimeException('Unable to commit GameplayWorldKnowledge transaction.');
                }

                return $result;
            } catch (Throwable $error) {
                $tx->rollback();
                throw $error;
            }
        }

        return $conn->transactional(static fn (): mixed => $fn());
    }

    /**
     * Counts pending items across events, relationships, BGL encounters, and BGL letters.
     */
    public static function pendingCount(string $playthroughId, ?object $db = null, int $cap = 10000): int
    {
        if ($playthroughId === '') {
            return 0;
        }
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $state = $conn->fetchAssociative(
            'SELECT last_event_id, last_milestone_id, last_relationship_change_id, last_bgl_encounter_id, last_bgl_letter_id
             FROM public.core_worldknowledge_gameplay_state WHERE playthrough_id = :p',
            ['p' => $playthroughId]
        );
        $lastEvent = is_array($state) ? (int) $state['last_event_id'] : 0;
        $lastMilestone = is_array($state) ? (int) $state['last_milestone_id'] : 0;
        $lastRel = is_array($state) ? (int) $state['last_relationship_change_id'] : 0;
        $lastEnc = is_array($state) ? (int) $state['last_bgl_encounter_id'] : 0;
        $lastLet = is_array($state) ? (int) $state['last_bgl_letter_id'] : 0;

        $count = 0;
        $count += (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM public.core_context_event WHERE rowid > :id LIMIT :cap) t',
            ['id' => $lastEvent, 'cap' => $cap]
        );
        if ($count >= $cap) {
            return $cap;
        }
        $count += (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM (
                SELECT 1 FROM public.core_relationship_revision r
                JOIN public.core_history_event h ON h.id = r.history_event_id
                WHERE h.playthrough_id = :p AND r.history_event_id > :id LIMIT :cap
             ) t',
            ['p' => $playthroughId, 'id' => $lastRel, 'cap' => $cap]
        );
        $count += (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM public.core_bgl_encounter WHERE playthrough_id = :p AND id > :id LIMIT :cap) t',
            ['p' => $playthroughId, 'id' => $lastEnc, 'cap' => $cap]
        );
        $count += (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM public.core_bgl_letter_delivery WHERE playthrough_id = :p AND id > :id LIMIT :cap) t',
            ['p' => $playthroughId, 'id' => $lastLet, 'cap' => $cap]
        );
        $count += (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM public.core_quest_milestone WHERE playthrough_id = :p AND id > :id LIMIT :cap) t',
            ['p' => $playthroughId, 'id' => $lastMilestone, 'cap' => $cap]
        );

        return min($cap, $count);
    }

    private function executeBatch(Connection $conn): bool
    {
        $stateDao = WorldKnowledgeGameplayStateDao::current($this->db);
        $contactDao = WorldKnowledgeGameplayContactDao::current($this->db);
        $state = $stateDao->lockState($this->playthroughId);
        $this->loadNpcDirectory($conn);

        $limit = max(1, min(1000, $this->batchSize));
        $nowGamets = 0;

        // 1. Context events (both native /talk and legacy events).
        $events = $conn->fetchAllAssociative(
            'SELECT rowid, type, data, gamets, people, location, party, context_metadata
             FROM public.core_context_event
             WHERE rowid > :lastId
             ORDER BY rowid ASC
             LIMIT ' . $limit,
            ['lastId' => $state['last_event_id']]
        );
        foreach ($events as $event) {
            $eventId = (int) $event['rowid'];
            $gamets = max(0, (int) ($event['gamets'] ?? 0));
            if ($gamets > $nowGamets) {
                $nowGamets = $gamets;
            }
            $meta = is_string($event['context_metadata'] ?? null) ? json_decode($event['context_metadata'], true) : [];
            if (!is_array($meta)) {
                $meta = [];
            }
            // Skip events explicitly belonging to a different playthrough.
            $eventPlaythrough = (string) ($meta['playthrough_id'] ?? '');
            if ($eventPlaythrough !== '' && $eventPlaythrough !== $this->playthroughId) {
                $state['last_event_id'] = $eventId;
                continue;
            }

            $this->processEvent($conn, $contactDao, $event, $meta, $eventId, $gamets);
            $state['last_party'] = $this->processFollowers($conn, $event, $meta, $eventId, $gamets, $state['last_party']);
            $state['last_event_id'] = $eventId;
            $this->stats['events']++;
        }

        // 2. Relationship progression -> unlocks advanced knows for acquaintances/allies.
        $relRows = $conn->fetchAllAssociative(
            'SELECT r.history_event_id, r.actor_identity_id, r.subject_identity_id, r.affinity, r.relationship_type,
                    COALESCE((h.event_payload ->> \'gamets\')::bigint, 0) AS gamets,
                    h.eventlog_rowid
             FROM public.core_relationship_revision r
             JOIN public.core_history_event h ON h.id = r.history_event_id
             WHERE h.playthrough_id = :p AND r.history_event_id > :lastId
             ORDER BY r.history_event_id ASC
             LIMIT ' . $limit,
            ['p' => $this->playthroughId, 'lastId' => $state['last_relationship_change_id']]
        );
        foreach ($relRows as $rel) {
            $relId = (int) $rel['history_event_id'];
            $gamets = max(0, (int) ($rel['gamets'] ?? 0));
            if ($gamets > $nowGamets) {
                $nowGamets = $gamets;
            }
            $this->processRelationship($conn, $rel, $gamets);
            $state['last_relationship_change_id'] = $relId;
            $this->stats['relationships']++;
        }

        // 3. Background Life encounters & fights.
        $encounters = $conn->fetchAllAssociative(
            'SELECT id, npc_name, other_name, place_name, gamets, conversation, summary
             FROM public.core_bgl_encounter
             WHERE playthrough_id = :p AND id > :lastId
             ORDER BY id ASC
             LIMIT ' . $limit,
            ['p' => $this->playthroughId, 'lastId' => $state['last_bgl_encounter_id']]
        );
        foreach ($encounters as $enc) {
            $encId = (int) $enc['id'];
            $gamets = max(0, (int) ($enc['gamets'] ?? 0));
            if ($gamets > $nowGamets) {
                $nowGamets = $gamets;
            }
            $this->processBglEncounter($conn, $enc, $gamets);
            $state['last_bgl_encounter_id'] = $encId;
            $this->stats['bgl_encounters']++;
        }

        // 4. Background Life delivered letters.
        $letters = $conn->fetchAllAssociative(
            'SELECT d.id, d.gamets, e.npc_name AS author_name, e.recipient, e.title, e.body, e.location_name
             FROM public.core_bgl_letter_delivery d
             JOIN public.core_bgl_entry e ON e.id = d.entry_id
             WHERE d.playthrough_id = :p AND d.id > :lastId
             ORDER BY d.id ASC
             LIMIT ' . $limit,
            ['p' => $this->playthroughId, 'lastId' => $state['last_bgl_letter_id']]
        );
        foreach ($letters as $letter) {
            $letterId = (int) $letter['id'];
            $gamets = max(0, (int) ($letter['gamets'] ?? 0));
            if ($gamets > $nowGamets) {
                $nowGamets = $gamets;
            }
            $this->processBglLetter($conn, $letter, $gamets);
            $state['last_bgl_letter_id'] = $letterId;
            $this->stats['bgl_letters']++;
        }

        // 5. Materialize newly reached quest/actor_death milestones into core_worldknowledge_update.
        $maxMilestoneId = (int) ($conn->fetchOne(
            'SELECT COALESCE(MAX(id), 0) FROM public.core_quest_milestone WHERE playthrough_id = :p',
            ['p' => $this->playthroughId]
        ) ?: 0);
        if ($maxMilestoneId > $state['last_milestone_id']) {
            DynamicWorldKnowledgeAdmin::reapply($this->playthroughId, $this->db);
            $state['last_milestone_id'] = $maxMilestoneId;
            $this->stats['milestones']++;
        }

        // 6. Rumor spread step progression as game days pass.
        if ($nowGamets <= 0) {
            $nowGamets = (int) ($conn->fetchOne(
                'SELECT COALESCE(MAX(gamets), 0) FROM public.core_worldknowledge_update WHERE playthrough_id = :p',
                ['p' => $this->playthroughId]
            ) ?: 0);
        }
        if ($this->settings->rumors && $nowGamets > 0) {
            $this->advanceSpreads($conn, $nowGamets);
        }

        $stateDao->saveState($this->playthroughId, $state);

        $totalProcessed = $this->stats['events']
            + $this->stats['relationships']
            + $this->stats['bgl_encounters']
            + $this->stats['bgl_letters']
            + $this->stats['spreads']
            + $this->stats['milestones'];

        return $totalProcessed > 0;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $meta
     */
    private function processEvent(
        Connection $conn,
        WorldKnowledgeGameplayContactDao $contactDao,
        array $event,
        array $meta,
        int $eventId,
        int $gamets
    ): void {
        $type = strtolower(trim((string) ($event['type'] ?? '')));
        $data = (string) ($event['data'] ?? '');
        $location = trim((string) ($event['location'] ?? ($meta['location'] ?? '')));
        $day = WorldKnowledgeGameplayRules::gameDay($gamets);

        $presentNpcs = $this->resolvePresentNpcs($event, $meta);
        $partyNpcs = $this->resolvePartyNpcs($event, $meta);

        // Talk & party contact days + lore heard on native /talk & legacy dialogue turns.
        if ($this->settings->knows) {
            $isDialogue = in_array($type, [
                'dialogue', 'menu_dialogue', 'talk', 'chat', 'inputtext', 'ginputtext',
                'rechat', 'player_talk', 'npc_talk', 'narration',
            ], true);
            if ($isDialogue) {
                $speakerNpc = $this->resolveSpeakerNpc($event, $meta, $data);
                $listeners = $presentNpcs;
                if ($speakerNpc !== null) {
                    foreach ($listeners as $listener) {
                        if ($listener['id'] === $speakerNpc['id']) {
                            continue;
                        }
                        $this->recordTalkContact($conn, $contactDao, $speakerNpc, $listener, $day, $eventId, $gamets);
                    }
                } elseif (count($listeners) >= 2) {
                    // Pairwise talk contact among present NPCs when speaker metadata is implicit.
                    $count = min(count($listeners), 8);
                    for ($i = 0; $i < $count; $i++) {
                        for ($j = $i + 1; $j < $count; $j++) {
                            $this->recordTalkContact($conn, $contactDao, $listeners[$i], $listeners[$j], $day, $eventId, $gamets);
                        }
                    }
                }
                // Lore heard in spoken dialogue unlocks matching catalog topic articles (basic) for listeners.
                $this->processLoreHeard($conn, $data, $listeners, $speakerNpc, $eventId, $gamets);
            }

            // Party companions gain party contact days with each other.
            if (count($partyNpcs) >= 2) {
                $count = min(count($partyNpcs), 8);
                for ($i = 0; $i < $count; $i++) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        $this->recordPartyContact($conn, $contactDao, $partyNpcs[$i], $partyNpcs[$j], $day, $eventId, $gamets);
                    }
                }
            }
        }

        // Books / readables read -> unlocks up to 3 catalog topic articles for present companions/listeners.
        if (in_array($type, ['book', 'book.read', 'readable', 'readable.read'], true)) {
            $title = trim((string) ($meta['title'] ?? ''));
            $body = trim((string) ($meta['body'] ?? $data));
            if ($title === '' && str_contains($body, ':')) {
                [$maybeTitle, $rest] = explode(':', $body, 2);
                if (mb_strlen($maybeTitle, 'UTF-8') <= 120) {
                    $title = trim($maybeTitle);
                    $body = trim($rest);
                }
            }
            $readers = $partyNpcs !== [] ? $partyNpcs : $presentNpcs;
            $this->processBookRead($conn, $title, $body, $readers, $eventId, $gamets);
        }

        // Places / locations discovered (opt-in via WORLDKNOWLEDGE_GAMEPLAY_PLACES_DISCOVERED).
        if (in_array($type, ['location', 'location.discovered'], true) && $this->settings->placesDiscovered) {
            $placeName = trim((string) ($meta['place'] ?? $location ?: $data));
            if ($placeName !== '') {
                $this->processPlaceDiscovered($conn, $placeName, $presentNpcs, $eventId, $gamets);
            }
        }

        // Deaths, resurrected, downed, location_cleared, and crimes.
        $action = strtolower(trim((string) ($meta['action'] ?? $type)));
        if (in_array($action, ['death', 'killed', 'died'], true) && $this->settings->deaths) {
            $this->processDeathEvent($conn, $meta, $location, $presentNpcs, $eventId, $gamets);
        } elseif ($action === 'resurrected' && $this->settings->deaths) {
            $this->processResurrectedEvent($conn, $meta, $location, $presentNpcs, $eventId, $gamets);
        } elseif ($action === 'downed' && $this->settings->deaths) {
            $this->processDownedEvent($conn, $meta, $location, $presentNpcs, $eventId, $gamets);
        } elseif ($action === 'location_cleared') {
            $this->processLocationClearedEvent($conn, $meta, $location, $presentNpcs, $eventId, $gamets);
        } elseif ($action === 'crime' || in_array($action, WorldKnowledgeGameplayRules::CRIMES, true)) {
            $this->processCrimeEvent($conn, $meta, $action, $location, $presentNpcs, $eventId, $gamets);
        }
    }

    /**
     * @param array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool} $a
     * @param array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool} $b
     */
    private function recordTalkContact(
        Connection $conn,
        WorldKnowledgeGameplayContactDao $contactDao,
        array $a,
        array $b,
        int $day,
        int $eventId,
        int $gamets
    ): void {
        if ($contactDao->addContact($this->playthroughId, $a['id'], $b['id'], self::KIND_TALK, $day, $eventId)) {
            $this->stats['contacts']++;
        }
        $days = $contactDao->contactDays($this->playthroughId, $a['id'], $b['id'], self::KIND_TALK);
        $level = $days >= $this->settings->talkDays ? 'advanced' : 'basic';

        $this->grantNpcKnowsNpc($conn, $a, $b, $level, 'talk', $eventId, $gamets);
        $this->grantNpcKnowsNpc($conn, $b, $a, $level, 'talk', $eventId, $gamets);
    }

    /**
     * @param array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool} $a
     * @param array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool} $b
     */
    private function recordPartyContact(
        Connection $conn,
        WorldKnowledgeGameplayContactDao $contactDao,
        array $a,
        array $b,
        int $day,
        int $eventId,
        int $gamets
    ): void {
        if ($contactDao->addContact($this->playthroughId, $a['id'], $b['id'], self::KIND_PARTY, $day, $eventId)) {
            $this->stats['contacts']++;
        }
        $days = $contactDao->contactDays($this->playthroughId, $a['id'], $b['id'], self::KIND_PARTY);
        $level = $days >= $this->settings->partyDays ? 'advanced' : 'basic';

        $this->grantNpcKnowsNpc($conn, $a, $b, $level, 'party', $eventId, $gamets);
        $this->grantNpcKnowsNpc($conn, $b, $a, $level, 'party', $eventId, $gamets);
    }

    /**
     * @param array<string, mixed> $rel
     */
    private function processRelationship(Connection $conn, array $rel, int $gamets): void
    {
        if (!$this->settings->knows) {
            return;
        }
        $affinity = (int) ($rel['affinity'] ?? 0);
        $relType = strtolower(trim((string) ($rel['relationship_type'] ?? 'neutral')));
        $strongAffinity = abs($affinity) >= $this->settings->relationshipAffinity;
        $nonNeutral = $relType !== '' && !in_array($relType, ['neutral', 'stranger', 'unknown'], true);
        if (!$strongAffinity && !$nonNeutral) {
            return;
        }

        $actorNpcId = $this->identityToNpcId[(int) ($rel['actor_identity_id'] ?? 0)] ?? null;
        $subjectNpcId = $this->identityToNpcId[(int) ($rel['subject_identity_id'] ?? 0)] ?? null;
        if ($actorNpcId === null || $subjectNpcId === null || $actorNpcId === $subjectNpcId) {
            return;
        }
        $a = $this->npcsById[$actorNpcId] ?? null;
        $b = $this->npcsById[$subjectNpcId] ?? null;
        if ($a === null || $b === null) {
            return;
        }
        $eventId = isset($rel['eventlog_rowid']) && $rel['eventlog_rowid'] !== null ? (int) $rel['eventlog_rowid'] : null;

        $this->grantNpcKnowsNpc($conn, $a, $b, 'advanced', 'relationship', $eventId, $gamets, ['affinity' => $affinity, 'relationship_type' => $relType]);
        $this->grantNpcKnowsNpc($conn, $b, $a, 'advanced', 'relationship', $eventId, $gamets, ['affinity' => $affinity, 'relationship_type' => $relType]);
    }

    /**
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $listeners
     * @param array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}|null $speaker
     */
    private function processLoreHeard(
        Connection $conn,
        string $text,
        array $listeners,
        ?array $speaker,
        int $eventId,
        int $gamets
    ): void {
        if ($this->settings->lorePerLine === 0 || $listeners === [] || trim($text) === '') {
            return;
        }
        $loreTopics = WorldKnowledgeGameplayRules::matchNamedTopics($text, $this->loreTopicNames(), $this->settings->lorePerLine);
        if ($loreTopics === []) {
            return;
        }
        foreach ($listeners as $listener) {
            if (!$listener['learns'] || ($speaker !== null && $listener['id'] === $speaker['id'])) {
                continue;
            }
            if (!WorldKnowledgeGameplayRules::validTag($listener['tag'])) {
                continue;
            }
            foreach ($loreTopics as $topic) {
                $this->insertKnows($conn, $topic, $listener['tag'], 'basic', 'lore_heard', $eventId, $gamets);
            }
        }
    }

    /**
     * Books/readables read unlock up to 3 matching catalog topics (basic) for present companions/readers.
     *
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $readers
     */
    private function processBookRead(
        Connection $conn,
        string $title,
        string $body,
        array $readers,
        int $eventId,
        int $gamets
    ): void {
        if ($this->settings->bookTopics === 0 || $readers === [] || ($title === '' && $body === '')) {
            return;
        }
        $topics = WorldKnowledgeGameplayRules::bookTopics($title, $body, $this->allTopicNames(), $this->settings->bookTopics);
        if ($topics === []) {
            return;
        }
        foreach ($readers as $reader) {
            if (!$reader['learns'] || !WorldKnowledgeGameplayRules::validTag($reader['tag'])) {
                continue;
            }
            foreach ($topics as $topic) {
                $this->insertKnows($conn, $topic, $reader['tag'], 'basic', 'book_read', $eventId, $gamets, ['book_title' => $title]);
            }
        }
    }

    /**
     * Tracks follower joins and leaves against $lastParty and records facts on tracked NPC articles.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $meta
     * @param list<int> $lastParty
     * @return list<int>
     */
    private function processFollowers(
        Connection $conn,
        array $event,
        array $meta,
        int $eventId,
        int $gamets,
        array $lastParty
    ): array {
        $partyField = $event['party'] ?? null;
        if (($partyField === null || trim((string) $partyField) === '') && !array_key_exists('party', $meta)) {
            return $lastParty;
        }
        $currentNpcs = $this->resolvePartyNpcs($event, $meta);
        $currentIds = array_values(array_unique(array_map(static fn (array $n): int => $n['id'], $currentNpcs)));

        if (!$this->settings->followers) {
            return $currentIds;
        }
        $joined = array_diff($currentIds, $lastParty);
        $left = array_diff($lastParty, $currentIds);
        $witnessTags = $this->witnessTags($currentNpcs);

        foreach ($joined as $npcId) {
            $npc = $this->npcsById[$npcId] ?? null;
            if ($npc === null || !$npc['tracked'] || $npc['topics'] === []) {
                continue;
            }
            $text = WorldKnowledgeGameplayRules::followerJoinedText($npc['name']);
            $this->insertFact($conn, $npc['topics'][0], $text, 'follower_joined', $witnessTags, $eventId, $gamets, [
                'subject_name' => $npc['name'],
                'severity' => RumorSeverity::MINOR,
                'happening_key' => "follower_join:{$npcId}:{$eventId}",
            ]);
        }
        foreach ($left as $npcId) {
            $npc = $this->npcsById[$npcId] ?? null;
            if ($npc === null || !$npc['tracked'] || $npc['topics'] === []) {
                continue;
            }
            $text = WorldKnowledgeGameplayRules::followerLeftText($npc['name']);
            $this->insertFact($conn, $npc['topics'][0], $text, 'follower_left', $witnessTags, $eventId, $gamets, [
                'subject_name' => $npc['name'],
                'severity' => RumorSeverity::MINOR,
                'happening_key' => "follower_leave:{$npcId}:{$eventId}",
            ]);
        }

        return $currentIds;
    }

    /**
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $presentNpcs
     */
    private function processPlaceDiscovered(
        Connection $conn,
        string $placeName,
        array $presentNpcs,
        int $eventId,
        int $gamets
    ): void {
        $matches = WorldKnowledgeGameplayRules::matchNamedTopics($placeName, $this->loreTopicNames(), 1);
        $topic = $matches[0] ?? (WorldKnowledgeGameplayRules::regionTag($placeName) ?? '');
        if ($topic === '') {
            return;
        }
        $text = WorldKnowledgeGameplayRules::placeFoundText($placeName);
        $witnessTags = $this->witnessTags($presentNpcs);
        $this->insertFact($conn, $topic, $text, 'place_discovered', $witnessTags !== [] ? $witnessTags : [$topic], $eventId, $gamets, [
            'subject_name' => $placeName,
            'severity' => RumorSeverity::MINOR,
            'happening_key' => "place:{$topic}:{$eventId}",
        ]);
    }

    /**
     * @param array<string, mixed> $meta
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $presentNpcs
     */
    private function processDeathEvent(
        Connection $conn,
        array $meta,
        string $location,
        array $presentNpcs,
        int $eventId,
        int $gamets
    ): void {
        $victimName = trim((string) ($meta['victim'] ?? $meta['actor'] ?? ''));
        if ($victimName === '') {
            return;
        }
        $killerName = trim((string) ($meta['killer'] ?? ''));
        $weapon = trim((string) ($meta['weapon'] ?? ''));
        $place = trim((string) ($meta['place'] ?? $location));
        $victimNpc = $this->lookupNpcByName($victimName);
        $killerNpc = $killerName !== '' ? $this->lookupNpcByName($killerName) : null;

        if ($victimNpc !== null && !$victimNpc['tracked']) {
            return;
        }

        $text = WorldKnowledgeGameplayRules::deathText(
            $victimName,
            $killerName !== '' ? ($killerName === 'player' ? WorldKnowledgeGameplayRules::PLAYER : $killerName) : null,
            $place !== '' ? $place : null,
            $weapon !== '' ? $weapon : null
        );
        $witnessTags = $this->witnessTags($presentNpcs);
        if ($killerNpc !== null && WorldKnowledgeGameplayRules::validTag($killerNpc['tag']) && !in_array($killerNpc['tag'], $witnessTags, true)) {
            $witnessTags[] = $killerNpc['tag'];
        }

        $regionTag = WorldKnowledgeGameplayRules::regionTag($place) ?? 'commonwealth';
        $victimTopic = ($victimNpc !== null && $victimNpc['topics'] !== []) ? $victimNpc['topics'][0] : null;
        $about = $victimNpc === null ? ['famous' => false, 'factions' => []]
            : RumorSubject::of($this->db, $victimTopic ?? $victimNpc['tag'], $victimNpc['tags']);
        $score = RumorSeverity::score(
            $killerName !== '' ? 'murder' : 'death',
            $victimNpc !== null && $victimNpc['topics'] !== [],
            false,
            $regionTag !== 'commonwealth',
            count($witnessTags),
            $this->settings->severity,
            $about['famous']
        );
        $severity = $this->settings->severity->fromScore($score);
        $plan = $this->buildSpreadPlan($regionTag, $severity, $about['factions']);
        $happeningKey = "death:{$eventId}:" . strtolower(preg_replace('/\s+/', '_', $victimName) ?? 'unknown');

        $targets = [];
        if ($victimTopic !== null) {
            $targets[] = $victimTopic;
        }
        if ($killerNpc !== null && $killerNpc['tracked'] && $killerNpc['topics'] !== []) {
            $targets[] = $killerNpc['topics'][0];
        }
        $placeTopic = $this->settings->placeArticles && $place !== ''
            ? (WorldKnowledgeGameplayRules::matchNamedTopics($place, $this->loreTopicNames(), 1)[0] ?? $regionTag)
            : $regionTag;
        if ($targets === [] || ($this->settings->placeArticles && $place !== '')) {
            $targets[] = $placeTopic;
        }

        foreach (array_values(array_unique($targets)) as $topic) {
            $deathRole = $victimTopic !== null && $topic === $victimTopic
                ? 'victim'
                : ($topic === $placeTopic ? 'region' : 'killer');
            $this->insertFact($conn, $topic, $text, 'death', $witnessTags !== [] ? $witnessTags : [$regionTag], $eventId, $gamets, [
                'subject_name' => $victimName,
                'death_role' => $deathRole,
                'severity' => $severity,
                'score' => $score,
                'plan' => $plan,
                'where' => $regionTag,
                'weapon' => $weapon !== '' ? $weapon : null,
                'happening_key' => $happeningKey,
                'judge' => $this->settings->rumorJudge ? 'pending' : 'spread',
            ], $this->settings->rumorJudge ? 'pending' : 'active');
        }

        // Ensure non-shadow subject-bound victim deaths also materialize a real core_quest_milestone row for actor_death rules.
        if (!$this->settings->shadow && $victimTopic !== null) {
            foreach (WorldKnowledgeUpdateRules::allSubjects($this->db) as $binding) {
                if ($binding['topic'] === $victimTopic) {
                    DynamicWorldKnowledgeAdmin::ensureActorDeathMilestone(
                        $conn,
                        $this->playthroughId,
                        $binding['plugin'],
                        $binding['formid'],
                        $victimTopic,
                        $gamets
                    );
                }
            }
        }
    }

    /**
     * Fallout 4 resurrected actor event.
     *
     * @param array<string, mixed> $meta
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $presentNpcs
     */
    private function processResurrectedEvent(
        Connection $conn,
        array $meta,
        string $location,
        array $presentNpcs,
        int $eventId,
        int $gamets
    ): void {
        $actorName = trim((string) ($meta['actor'] ?? $meta['victim'] ?? ''));
        if ($actorName === '') {
            return;
        }
        $npc = $this->lookupNpcByName($actorName);
        if ($npc !== null && !$npc['tracked']) {
            return;
        }
        $place = trim((string) ($meta['place'] ?? $location));
        $regionTag = WorldKnowledgeGameplayRules::regionTag($place) ?? 'commonwealth';
        $topic = ($npc !== null && $npc['topics'] !== []) ? $npc['topics'][0] : $regionTag;
        $text = WorldKnowledgeGameplayRules::resurrectedText($actorName, $place !== '' ? $place : null);
        $witnessTags = $this->witnessTags($presentNpcs);

        $this->insertFact($conn, $topic, $text, 'resurrected', $witnessTags !== [] ? $witnessTags : [$regionTag], $eventId, $gamets, [
            'subject_name' => $actorName,
            'severity' => RumorSeverity::NOTABLE,
            'where' => $regionTag,
            'happening_key' => "resurrected:{$eventId}:{$topic}",
            'judge' => 'spread',
        ]);
    }

    /**
     * Fallout 4 downed-in-combat actor event.
     *
     * @param array<string, mixed> $meta
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $presentNpcs
     */
    private function processDownedEvent(
        Connection $conn,
        array $meta,
        string $location,
        array $presentNpcs,
        int $eventId,
        int $gamets
    ): void {
        $actorName = trim((string) ($meta['actor'] ?? $meta['victim'] ?? ''));
        if ($actorName === '') {
            return;
        }
        $npc = $this->lookupNpcByName($actorName);
        if ($npc !== null && !$npc['tracked']) {
            return;
        }
        $attacker = trim((string) ($meta['attacker'] ?? $meta['killer'] ?? ''));
        $place = trim((string) ($meta['place'] ?? $location));
        $regionTag = WorldKnowledgeGameplayRules::regionTag($place) ?? 'commonwealth';
        $topic = ($npc !== null && $npc['topics'] !== []) ? $npc['topics'][0] : $regionTag;
        $text = WorldKnowledgeGameplayRules::downedText(
            $actorName,
            $attacker !== '' ? $attacker : null,
            $place !== '' ? $place : null
        );
        $witnessTags = $this->witnessTags($presentNpcs);

        $this->insertFact($conn, $topic, $text, 'downed', $witnessTags !== [] ? $witnessTags : [$regionTag], $eventId, $gamets, [
            'subject_name' => $actorName,
            'severity' => RumorSeverity::MINOR,
            'where' => $regionTag,
            'happening_key' => "downed:{$eventId}:{$topic}",
            'judge' => 'spread',
        ]);
    }

    /**
     * Fallout 4 location-cleared event.
     *
     * @param array<string, mixed> $meta
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $presentNpcs
     */
    private function processLocationClearedEvent(
        Connection $conn,
        array $meta,
        string $location,
        array $presentNpcs,
        int $eventId,
        int $gamets
    ): void {
        $place = trim((string) ($meta['place'] ?? $location));
        if ($place === '') {
            return;
        }
        $regionTag = WorldKnowledgeGameplayRules::regionTag($place) ?? 'commonwealth';
        $matches = WorldKnowledgeGameplayRules::matchNamedTopics($place, $this->loreTopicNames(), 1);
        $topic = $matches[0] ?? $regionTag;
        $text = WorldKnowledgeGameplayRules::locationClearedText($place);
        $witnessTags = $this->witnessTags($presentNpcs);
        $severity = RumorSeverity::NOTABLE;

        $this->insertFact($conn, $topic, $text, 'location_cleared', $witnessTags !== [] ? $witnessTags : [$regionTag], $eventId, $gamets, [
            'subject_name' => $place,
            'severity' => $severity,
            'plan' => $this->buildSpreadPlan($regionTag, $severity),
            'where' => $regionTag,
            'happening_key' => "cleared:{$eventId}:{$topic}",
            'judge' => 'spread',
        ]);
    }

    /**
     * Witnessed crime event (murder, assault, theft, pickpocket).
     *
     * @param array<string, mixed> $meta
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $presentNpcs
     */
    private function processCrimeEvent(
        Connection $conn,
        array $meta,
        string $action,
        string $location,
        array $presentNpcs,
        int $eventId,
        int $gamets
    ): void {
        $crime = strtolower(trim((string) ($meta['crime'] ?? ($action !== 'crime' ? $action : 'theft'))));
        if (!in_array($crime, WorldKnowledgeGameplayRules::CRIMES, true)) {
            return;
        }
        $allowed = match ($crime) {
            'murder' => ($this->settings->crimes['murder'] ?? true),
            'assault' => ($this->settings->crimes['assault'] ?? true),
            'theft' => ($this->settings->crimes['theft'] ?? true),
            'pickpocket' => ($this->settings->crimes['pickpocket'] ?? true),
            default => false,
        };
        if (!$allowed) {
            return;
        }

        $victimName = trim((string) ($meta['victim'] ?? ''));
        $place = trim((string) ($meta['place'] ?? $location));
        $victimNpc = $victimName !== '' ? $this->lookupNpcByName($victimName) : null;
        if ($victimNpc !== null && !$victimNpc['tracked']) {
            return;
        }

        $regionTag = WorldKnowledgeGameplayRules::regionTag($place) ?? 'commonwealth';
        $topic = ($victimNpc !== null && $victimNpc['topics'] !== []) ? $victimNpc['topics'][0] : $regionTag;
        $witnessTags = $this->witnessTags($presentNpcs);
        $text = WorldKnowledgeGameplayRules::crimeText($crime, $victimName !== '' ? $victimName : null, $place !== '' ? $place : null);

        $base = $crime === 'murder' ? 'murder' : ($crime === 'assault' ? 'assault' : 'crime');
        $about = $victimNpc === null ? ['famous' => false, 'factions' => []]
            : RumorSubject::of($this->db, $victimNpc['topics'][0] ?? $victimNpc['tag'], $victimNpc['tags']);
        $score = RumorSeverity::score($base, $victimNpc !== null, false, $regionTag !== 'commonwealth', count($witnessTags),
            $this->settings->severity, $about['famous']);
        $severity = $this->settings->severity->fromScore($score);

        $this->insertFact($conn, $topic, $text, $crime, $witnessTags !== [] ? $witnessTags : [$regionTag], $eventId, $gamets, [
            'subject_name' => $victimName !== '' ? $victimName : $place,
            'severity' => $severity,
            'score' => $score,
            'plan' => $this->buildSpreadPlan($regionTag, $severity, $about['factions']),
            'where' => $regionTag,
            'happening_key' => "crime:{$crime}:{$eventId}:{$topic}",
            'judge' => $this->settings->rumorJudge ? 'pending' : 'spread',
        ], $this->settings->rumorJudge ? 'pending' : 'active');
    }

    /**
     * Background Life encounter / fight processing.
     *
     * @param array<string, mixed> $enc
     */
    private function processBglEncounter(Connection $conn, array $enc, int $gamets): void
    {
        $aName = trim((string) ($enc['npc_name'] ?? ''));
        $bName = trim((string) ($enc['other_name'] ?? ''));
        $place = trim((string) ($enc['place_name'] ?? ''));
        $summary = trim((string) ($enc['summary'] ?? $enc['conversation'] ?? ''));
        $a = $this->lookupNpcByName($aName);
        $b = $this->lookupNpcByName($bName);

        if ($this->settings->knows && $this->settings->bgl && $this->settings->bglCounts && $a !== null && $b !== null) {
            $this->grantNpcKnowsNpc($conn, $a, $b, 'basic', 'bgl_encounter', null, $gamets);
            $this->grantNpcKnowsNpc($conn, $b, $a, 'basic', 'bgl_encounter', null, $gamets);
        }

        // Write fight fact if encounter summary/conversation indicates a fight or brawl.
        if ($this->settings->bglFacts && preg_match('/\b(fight|fought|brawl|duel|attacked|ambush|shootout|skirmish)\b/i', $summary) === 1
            && $aName !== '' && $bName !== '') {
            $regionTag = WorldKnowledgeGameplayRules::regionTag($place) ?? 'commonwealth';
            $text = WorldKnowledgeGameplayRules::fightText($aName, $bName, $place !== '' ? $place : null);
            $audience = array_values(array_filter([$a['tag'] ?? '', $b['tag'] ?? '', $regionTag], static fn (string $t): bool => $t !== '' && WorldKnowledgeGameplayRules::validTag($t)));
            $targets = [];
            if ($a !== null && $a['tracked'] && $a['topics'] !== []) {
                $targets[] = $a['topics'][0];
            }
            if ($b !== null && $b['tracked'] && $b['topics'] !== []) {
                $targets[] = $b['topics'][0];
            }
            if ($targets === []) {
                $targets[] = $regionTag;
            }
            // Nobody but the two fighters is known to have seen it.
            $famous = false;
            $factions = [];
            foreach ([$a, $b] as $fighter) {
                if ($fighter !== null) {
                    $about = RumorSubject::of($this->db, $fighter['topics'][0] ?? $fighter['tag'], $fighter['tags']);
                    $famous = $famous || $about['famous'];
                    $factions = array_values(array_unique([...$factions, ...$about['factions']]));
                }
            }
            $score = RumorSeverity::score('fight', $a !== null || $b !== null, false, $regionTag !== 'commonwealth', 0,
                $this->settings->severity, $famous);
            $severity = $this->settings->severity->fromScore($score);
            $hKey = 'bgl_fight:' . (int) $enc['id'];
            foreach (array_values(array_unique($targets)) as $topic) {
                $this->insertFact($conn, $topic, $text, 'bgl_fight', $audience, null, $gamets, [
                    'subject_name' => $aName,
                    'severity' => $severity,
                    'score' => $score,
                    'plan' => $this->buildSpreadPlan($regionTag, $severity, $factions),
                    'where' => $regionTag,
                    'happening_key' => $hKey,
                    'judge' => 'spread',
                ]);
            }
        }
    }

    /**
     * Background Life delivered letter processing.
     *
     * @param array<string, mixed> $letter
     */
    private function processBglLetter(Connection $conn, array $letter, int $gamets): void
    {
        $authorName = trim((string) ($letter['author_name'] ?? ''));
        $recipientRaw = trim((string) ($letter['recipient'] ?? ''));
        $recipientName = strcasecmp($recipientRaw, 'player') === 0 ? WorldKnowledgeGameplayRules::PLAYER : $recipientRaw;
        $place = trim((string) ($letter['location_name'] ?? ''));
        $author = $this->lookupNpcByName($authorName);
        $recipient = $this->lookupNpcByName($recipientName);

        if ($this->settings->knows && $this->settings->bgl && $this->settings->bglCounts && $author !== null && $recipient !== null) {
            $this->grantNpcKnowsNpc($conn, $author, $recipient, 'basic', 'bgl_letter', null, $gamets);
            $this->grantNpcKnowsNpc($conn, $recipient, $author, 'basic', 'bgl_letter', null, $gamets);
        }

        if ($this->settings->bglLetters && $authorName !== '' && $recipientName !== '') {
            $regionTag = WorldKnowledgeGameplayRules::regionTag($place) ?? 'commonwealth';
            $text = WorldKnowledgeGameplayRules::letterText($authorName, $recipientName, $place !== '' ? $place : null);
            $audience = array_values(array_filter([$author['tag'] ?? '', $recipient['tag'] ?? ''], static fn (string $t): bool => $t !== '' && WorldKnowledgeGameplayRules::validTag($t)));
            $targets = [];
            if ($author !== null && $author['tracked'] && $author['topics'] !== []) {
                $targets[] = $author['topics'][0];
            }
            if ($recipient !== null && $recipient['tracked'] && $recipient['topics'] !== []) {
                $targets[] = $recipient['topics'][0];
            }
            if ($targets === []) {
                $targets[] = $regionTag;
            }
            $hKey = 'bgl_letter:' . (int) $letter['id'];
            foreach (array_values(array_unique($targets)) as $topic) {
                $this->insertFact($conn, $topic, $text, 'bgl_letter', $audience !== [] ? $audience : [$regionTag], null, $gamets, [
                    'subject_name' => $authorName,
                    'severity' => RumorSeverity::MINOR,
                    'where' => $regionTag,
                    'happening_key' => $hKey,
                    'judge' => 'spread',
                ]);
            }
        }
    }

    /**
     * Advances due spread steps for active, judged rumors in core_worldknowledge_update.
     */
    private function advanceSpreads(Connection $conn, int $nowGamets): void
    {
        $rows = $conn->fetchAllAssociative(
            "SELECT update_id, topic, gamets, expires_gamets, provenance
             FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND gameplay_kind = 'fact' AND status = 'active'
               AND source = 'gameplay'
               AND (expires_gamets IS NULL OR expires_gamets > :now)
             ORDER BY gamets DESC, update_id DESC
             LIMIT 200",
            ['p' => $this->playthroughId, 'now' => $nowGamets]
        );
        $steps = [
            WorldKnowledgeGameplayRules::STEP_REGION,
            WorldKnowledgeGameplayRules::STEP_FACTION,
            WorldKnowledgeGameplayRules::STEP_NEIGHBOUR,
            WorldKnowledgeGameplayRules::STEP_COMMON,
        ];
        foreach ($rows as $row) {
            $prov = is_string($row['provenance'] ?? null) ? json_decode($row['provenance'], true) : [];
            if (!is_array($prov) || !is_array($prov['plan'] ?? null)) {
                continue;
            }
            $judge = (string) ($prov['judge'] ?? 'spread');
            if ($judge === 'pending' || $judge === 'none') {
                continue;
            }
            $parentId = (int) $row['update_id'];
            $baseGamets = (int) $row['gamets'];
            $plan = $prov['plan'];

            foreach ($steps as $stepName) {
                $tags = is_array($plan[$stepName] ?? null) ? array_values(array_filter($plan[$stepName], 'is_string')) : [];
                $days = WorldKnowledgeGameplayRules::stepDays($stepName, $this->settings->rumorDays);
                if ($tags === [] || $days === null) {
                    continue;
                }
                $due = $baseGamets + $days * GameplayKnowledge::GAMETS_PER_DAY;
                if ($due > $nowGamets) {
                    continue;
                }
                if ($row['expires_gamets'] !== null && $due >= (int) $row['expires_gamets']) {
                    continue;
                }
                $spreadProv = ['step' => $stepName];
                if ($this->settings->shadow) {
                    $spreadProv['shadow'] = true;
                }
                $inserted = $conn->executeStatement(
                    "INSERT INTO public.core_worldknowledge_update
                        (playthrough_id, gamets, gametm, topic, source, status, provenance,
                         gameplay_kind, audience_tags, parent_update_id)
                     VALUES (:p, :gamets, 0, :topic, 'gameplay', 'active', CAST(:prov AS jsonb),
                             'spread', :audience, :parent)
                     ON CONFLICT (parent_update_id, ((provenance ->> 'step'))) WHERE (gameplay_kind = 'spread') DO NOTHING",
                    [
                        'p' => $this->playthroughId,
                        'gamets' => $due,
                        'topic' => (string) $row['topic'],
                        'prov' => json_encode($spreadProv, JSON_THROW_ON_ERROR),
                        'audience' => implode(',', $tags),
                        'parent' => $parentId,
                    ]
                );
                if ($inserted > 0) {
                    $this->stats['spreads']++;
                }
            }
        }
    }

    /**
     * Grants $reader knowledge of $subject's article(s) while enforcing per-NPC learns & tracked flags.
     *
     * @param array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool} $reader
     * @param array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool} $subject
     * @param array<string, mixed> $extraProv
     */
    private function grantNpcKnowsNpc(
        Connection $conn,
        array $reader,
        array $subject,
        string $level,
        string $rule,
        ?int $eventId,
        int $gamets,
        array $extraProv = []
    ): void {
        if (!$reader['learns'] || !$subject['tracked'] || $subject['topics'] === []) {
            return;
        }
        if (!WorldKnowledgeGameplayRules::validTag($reader['tag'])) {
            return;
        }
        foreach ($subject['topics'] as $topic) {
            $this->insertKnows($conn, $topic, $reader['tag'], $level, $rule, $eventId, $gamets, $extraProv);
        }
    }

    /**
     * @param array<string, mixed> $extraProv
     */
    private function insertKnows(
        Connection $conn,
        string $topic,
        string $readerTag,
        string $level,
        string $rule,
        ?int $eventId,
        int $gamets,
        array $extraProv = []
    ): void {
        $basicTags = $level === 'basic' ? $readerTag : null;
        $advancedTags = $level === 'advanced' ? $readerTag : null;
        $prov = ['rule' => $rule] + $extraProv;
        if ($this->settings->shadow) {
            $prov['shadow'] = true;
        }
        // One level of one article takes no more names than the limit.
        $inserted = $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_tags, advanced_tags, source, status,
                 provenance, gameplay_kind, source_event_id)
             SELECT CAST(:p AS text), CAST(:gamets AS bigint), 0, CAST(:topic AS text), CAST(:btags AS text), CAST(:atags AS text),
                    'gameplay', 'active', CAST(:prov AS jsonb), 'knows', CAST(:eventId AS bigint)
              WHERE (SELECT count(*) FROM public.core_worldknowledge_update
                      WHERE playthrough_id = :p AND topic = :topic AND gameplay_kind = 'knows'
                        AND " . ($level === 'advanced' ? 'advanced_tags' : 'basic_tags') . " IS NOT NULL) < :max
             ON CONFLICT (playthrough_id, topic, COALESCE(basic_tags, ''), COALESCE(advanced_tags, ''))
             WHERE (gameplay_kind = 'knows') DO NOTHING",
            [
                'p' => $this->playthroughId,
                'gamets' => $gamets,
                'topic' => $topic,
                'btags' => $basicTags,
                'atags' => $advancedTags,
                'prov' => json_encode($prov, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'eventId' => $eventId,
                'max' => $this->settings->maxNamesPerLevel,
            ]
        );
        if ($inserted > 0) {
            $this->stats['knows']++;
        }
    }

    /**
     * @param list<string> $audienceTags
     * @param array<string, mixed> $prov
     */
    private function insertFact(
        Connection $conn,
        string $topic,
        string $text,
        string $rule,
        array $audienceTags,
        ?int $eventId,
        int $gamets,
        array $prov = [],
        string $status = 'active'
    ): void {
        $severity = is_string($prov['severity'] ?? null) ? $prov['severity'] : RumorSeverity::NOTABLE;
        $lifetimeDays = $this->settings->severity->lifetime($severity);
        $expires = $gamets > 0 ? ($gamets + $lifetimeDays * GameplayKnowledge::GAMETS_PER_DAY) : null;

        $fullProv = ['rule' => $rule] + $prov;
        if ($this->settings->shadow) {
            $fullProv['shadow'] = true;
        }

        $cleanAudience = array_values(array_unique(array_filter(
            $audienceTags,
            static fn (string $t): bool => $t !== '' && (WorldKnowledgeGameplayRules::validTag($t) || $t === 'common')
        )));

        // One article takes no more new facts in one game day than the limit.
        $day = $gamets - $gamets % GameplayKnowledge::GAMETS_PER_DAY;
        $inserted = $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance,
                 gameplay_kind, audience_tags, source_event_id, expires_gamets)
             SELECT CAST(:p AS text), CAST(:gamets AS bigint), 0, CAST(:topic AS text), CAST(:text AS text), 'gameplay',
                    CAST(:status AS text), CAST(:prov AS jsonb), 'fact', CAST(:audience AS text), CAST(:eventId AS bigint),
                    CAST(:expires AS bigint)
              WHERE CAST(:gamets AS bigint) <= 0 OR (SELECT count(*) FROM public.core_worldknowledge_update
                      WHERE playthrough_id = :p AND topic = :topic AND gameplay_kind = 'fact'
                        AND gamets >= :dayStart AND gamets < :dayEnd) < :max",
            [
                'p' => $this->playthroughId,
                'gamets' => $gamets,
                'topic' => $topic,
                'text' => $text,
                'status' => $status,
                'prov' => json_encode($fullProv, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'audience' => $cleanAudience !== [] ? implode(',', $cleanAudience) : null,
                'eventId' => $eventId,
                'expires' => $expires,
                'dayStart' => $day,
                'dayEnd' => $day + GameplayKnowledge::GAMETS_PER_DAY,
                'max' => $this->settings->maxFactsPerDay,
            ]
        );
        $this->stats['facts'] += (int) $inserted;
    }

    /**
     * Builds a severity-capped rumor spread plan for a Fallout 4 region and the factions of who it is about.
     *
     * @param list<string> $factions
     * @return array<string, list<string>>
     */
    private function buildSpreadPlan(string $regionTag, string $severity, array $factions = []): array
    {
        $rawPlan = [
            WorldKnowledgeGameplayRules::STEP_REGION => [$regionTag],
            WorldKnowledgeGameplayRules::STEP_FACTION => $factions,
            WorldKnowledgeGameplayRules::STEP_NEIGHBOUR => WorldKnowledgeGameplayRules::neighbours($regionTag),
            WorldKnowledgeGameplayRules::STEP_COMMON => ['common'],
        ];
        $reach = $this->settings->severity->reach($severity);

        return match ($reach) {
            RumorSeverity::REACH_WITNESSES => [],
            RumorSeverity::REACH_REGION => [
                WorldKnowledgeGameplayRules::STEP_REGION => $rawPlan[WorldKnowledgeGameplayRules::STEP_REGION],
                WorldKnowledgeGameplayRules::STEP_FACTION => $rawPlan[WorldKnowledgeGameplayRules::STEP_FACTION],
            ],
            RumorSeverity::REACH_NEIGHBOURS => [
                WorldKnowledgeGameplayRules::STEP_REGION => $rawPlan[WorldKnowledgeGameplayRules::STEP_REGION],
                WorldKnowledgeGameplayRules::STEP_FACTION => $rawPlan[WorldKnowledgeGameplayRules::STEP_FACTION],
                WorldKnowledgeGameplayRules::STEP_NEIGHBOUR => $rawPlan[WorldKnowledgeGameplayRules::STEP_NEIGHBOUR],
            ],
            default => $rawPlan,
        };
    }

    /** Loads NPC directory + per-NPC learns/tracked settings + subject bindings once per batch. */
    private function loadNpcDirectory(Connection $conn): void
    {
        $this->npcsByName = [];
        $this->npcsById = [];
        $this->identityToNpcId = [];
        $this->subjectTopicsByNpcId = [];

        $subjectByBase = [];
        $subjectTopics = [];
        foreach (WorldKnowledgeUpdateRules::allSubjects($this->db) as $binding) {
            $key = strtolower($binding['plugin']) . '|' . strtoupper($binding['formid']);
            $subjectByBase[$key][] = $binding['topic'];
            $subjectTopics[$binding['topic']] = true;
        }

        // Load profile metadata once for per-profile learns/tracked overrides.
        $profileMetaById = [];
        $profiles = $conn->fetchAllAssociative('SELECT id, metadata FROM public.core_profiles');
        foreach ($profiles as $p) {
            $meta = is_string($p['metadata'] ?? null) ? json_decode($p['metadata'], true) : [];
            $profileMetaById[(int) $p['id']] = is_array($meta) ? $meta : [];
        }

        // Map character_id -> base_plugin/base_formid from core_npc_actor.
        $baseByNpcId = [];
        $actorRows = $conn->fetchAllAssociative(
            'SELECT character_id, base_plugin, base_formid FROM public.core_npc_actor WHERE character_id IS NOT NULL'
        );
        foreach ($actorRows as $ar) {
            $cid = (int) $ar['character_id'];
            $bp = strtolower(trim((string) ($ar['base_plugin'] ?? '')));
            $bf = WorldKnowledgeUpdateRules::normalizeFormId((string) ($ar['base_formid'] ?? ''));
            if ($cid > 0 && $bp !== '' && $bf !== '') {
                $baseByNpcId[$cid][] = $bp . '|' . $bf;
            }
        }

        $npcRows = $conn->fetchAllAssociative(
            'SELECT id, npc_name, profile_id, actor_identity_id, metadata, extended_data, worldknowledge_tags
             FROM public.core_npc
             ORDER BY id ASC
             LIMIT 4000'
        );
        foreach ($npcRows as $row) {
            $id = (int) $row['id'];
            $name = trim((string) ($row['npc_name'] ?? ''));
            if ($id <= 0 || $name === '') {
                continue;
            }
            $tag = GameplayKnowledge::tag($name);
            $meta = is_string($row['metadata'] ?? null) ? json_decode($row['metadata'], true) : [];
            $ext = is_string($row['extended_data'] ?? null) ? json_decode($row['extended_data'], true) : [];
            $npcSettings = array_merge(is_array($meta) ? $meta : [], is_array($ext) ? $ext : []);
            $profileSettings = isset($row['profile_id']) ? ($profileMetaById[(int) $row['profile_id']] ?? null) : null;

            $learns = $this->settings->learns($profileSettings, $npcSettings, 'npc:' . $id);
            $tracked = $this->settings->tracked($profileSettings, $npcSettings, 'npc:' . $id);

            $topics = [];
            foreach ($baseByNpcId[$id] ?? [] as $baseKey) {
                foreach ($subjectByBase[$baseKey] ?? [] as $t) {
                    $topics[$t] = true;
                }
            }
            // Fallback: match NPC's canonical name slug to a subject topic if no core_npc_actor row exists.
            $nameTopic = \synthWorldKnowledgeNormalizeCanonicalTopic($name);
            if ($nameTopic !== '' && isset($subjectTopics[$nameTopic])) {
                $topics[$nameTopic] = true;
            }

            $entry = [
                'id' => $id,
                'name' => $name,
                'tag' => $tag,
                'tags' => (string) ($row['worldknowledge_tags'] ?? ''),
                'topics' => array_keys($topics),
                'learns' => $learns,
                'tracked' => $tracked,
            ];
            $this->npcsById[$id] = $entry;
            $this->npcsByName[mb_strtolower($name, 'UTF-8')] = $entry;
            if ($row['actor_identity_id'] !== null) {
                $this->identityToNpcId[(int) $row['actor_identity_id']] = $id;
            }
        }
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $meta
     * @return list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}>
     */
    private function resolvePresentNpcs(array $event, array $meta): array
    {
        $names = [];
        $peopleRaw = trim((string) ($event['people'] ?? ''));
        if ($peopleRaw !== '') {
            foreach (preg_split('/[|,]+/', $peopleRaw) ?: [] as $part) {
                $clean = trim($part, " \t\n\r\0\x0B()");
                if ($clean !== '') {
                    $names[] = $clean;
                }
            }
        }
        foreach (['listeners', 'people', 'witnesses'] as $key) {
            if (is_array($meta[$key] ?? null)) {
                foreach ($meta[$key] as $n) {
                    if (is_string($n) && trim($n) !== '') {
                        $names[] = trim($n);
                    }
                }
            }
        }
        if (is_string($meta['speaker'] ?? null) && trim($meta['speaker']) !== '') {
            $names[] = trim($meta['speaker']);
        }
        if (is_string($meta['listener'] ?? null) && trim($meta['listener']) !== '') {
            $names[] = trim($meta['listener']);
        }

        return $this->resolveNpcList($names);
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $meta
     * @return list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}>
     */
    private function resolvePartyNpcs(array $event, array $meta): array
    {
        $names = [];
        $partyRaw = trim((string) ($event['party'] ?? ''));
        if ($partyRaw !== '') {
            $decoded = json_decode($partyRaw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_string($item)) {
                        $names[] = $item;
                    } elseif (is_array($item) && is_string($item['name'] ?? null)) {
                        $names[] = $item['name'];
                    }
                }
            } else {
                foreach (preg_split('/[|,]+/', $partyRaw) ?: [] as $part) {
                    $clean = trim($part, " \t\n\r\0\x0B()");
                    if ($clean !== '') {
                        $names[] = $clean;
                    }
                }
            }
        }
        if (is_array($meta['party'] ?? null)) {
            foreach ($meta['party'] as $n) {
                if (is_string($n) && trim($n) !== '') {
                    $names[] = trim($n);
                }
            }
        }

        return $this->resolveNpcList($names);
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $meta
     * @return array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}|null
     */
    private function resolveSpeakerNpc(array $event, array $meta, string $data): ?array
    {
        if (is_string($meta['speaker'] ?? null) && trim($meta['speaker']) !== '') {
            return $this->lookupNpcByName(trim($meta['speaker']));
        }
        if (preg_match('/^([^:]{1,64}):\s+/', $data, $m) === 1) {
            return $this->lookupNpcByName(trim($m[1]));
        }

        return null;
    }

    /**
     * @param list<string> $names
     * @return list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}>
     */
    private function resolveNpcList(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $npc = $this->lookupNpcByName($name);
            if ($npc !== null) {
                $out[$npc['id']] = $npc;
            }
        }

        return array_values($out);
    }

    /** @return array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}|null */
    private function lookupNpcByName(string $name): ?array
    {
        $key = mb_strtolower(trim($name), 'UTF-8');

        return $key !== '' ? ($this->npcsByName[$key] ?? null) : null;
    }

    /**
     * @param list<array{id: int, name: string, tag: string, tags: string, topics: list<string>, learns: bool, tracked: bool}> $npcs
     * @return list<string>
     */
    private function witnessTags(array $npcs): array
    {
        $tags = [];
        foreach ($npcs as $npc) {
            if ($npc['learns'] && WorldKnowledgeGameplayRules::validTag($npc['tag'])) {
                $tags[$npc['tag']] = true;
            }
        }

        return array_keys($tags);
    }

    /** @return array<string, string> */
    private function loreTopicNames(): array
    {
        if ($this->loreNames !== null) {
            return $this->loreNames;
        }
        $index = \synthWorldKnowledgeFetchSearchIndex($this->db);
        $personTopics = [];
        foreach (WorldKnowledgeUpdateRules::allSubjects($this->db) as $b) {
            $personTopics[$b['topic']] = true;
        }
        $this->loreNames = WorldKnowledgeGameplayRules::uniqueNames(
            $index,
            $personTopics,
            static fn (string $topic, string $category): bool => !isset($personTopics[$topic]) && $category !== 'person',
            4
        );

        return $this->loreNames;
    }

    /** @return array<string, string> */
    private function allTopicNames(): array
    {
        if ($this->allTopicNames !== null) {
            return $this->allTopicNames;
        }
        $index = \synthWorldKnowledgeFetchSearchIndex($this->db);
        $personTopics = [];
        foreach (WorldKnowledgeUpdateRules::allSubjects($this->db) as $b) {
            $personTopics[$b['topic']] = true;
        }
        $this->allTopicNames = WorldKnowledgeGameplayRules::uniqueNames(
            $index,
            $personTopics,
            static fn (string $topic, string $category): bool => true,
            4
        );

        return $this->allTopicNames;
    }
}
