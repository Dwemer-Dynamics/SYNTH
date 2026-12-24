<?php

namespace Synth\Core\DbManager\Dao;

use Synth\Core\NarratorRejected;

require_once dirname(__DIR__, 2).'/contracts/narrator.php';

// Private narrator persistence. Definitions are a shared library of immutable revisions; everything a save restores
// (applied revisions, selection, transcript head) is an immutable state node reached from the lane head of one
// runtime session generation. Every write runs under the explicit claimed owner's session lock and transaction, the
// same lock the context claim takes, so a publication captures either all or none of each private change. Ordinary
// narrator turns never touch eventlog, history_events or any diary/memory source; Smart Wait replies alone atomically
// record the narrator's generated account (never the player's wait text) as one targeted infoaction for nearby NPCs.
class PrivateNarratorDao
{
    public const LIBRARY_LIMIT = 16;

    public function __construct(private $db, private \SYNTHClaimedRequest $owner) {}

    /** The runtime session id of this claimed request. */
    public function sessionId(): string
    {
        return (string) ($this->owner->event['session_id'] ?? '');
    }

    /** The live lane head of this request's session generation; null when the lane was never captured. */
    public function lane(): ?array
    {
        $event = $this->owner->event;
        $row = $this->one('SELECT state_id,playthrough_id FROM public.core_narrator_lane_head WHERE session_id=$1 AND generation=$2 AND NOT superseded',
            [$event['session_id'], $event['generation']]);
        return $row === null ? null : ['state_id' => $row['state_id'] === null ? null : intval($row['state_id']),
            'playthrough_id' => strval($row['playthrough_id'])];
    }

    /** Applied revisions, selection and transcript head of one immutable state; the empty state for null. */
    public function state(?int $stateId): array
    {
        if ($stateId === null) return ['state_id' => 0, 'applied' => [], 'persona_heads' => [], 'objects' => [], 'selected' => null,
            'transcript_head' => null];
        $row = $this->one('SELECT applied_revisions,persona_heads,objects,selected_definition_id,transcript_head_entry_id FROM public.core_narrator_state
            WHERE state_id=$1', [$stateId]);
        if ($row === null) throw new \RuntimeException('Private narrator state unavailable');
        $applied = json_decode(strval($row['applied_revisions']), true, 4, JSON_THROW_ON_ERROR);
        $objects = json_decode(strval($row['objects']), true, 4, JSON_THROW_ON_ERROR);
        return ['state_id' => $stateId, 'applied' => array_map('intval', is_array($applied) ? $applied : []),
            'persona_heads' => array_map('intval', json_decode($row['persona_heads'], true, 4, JSON_THROW_ON_ERROR)),
            // Talking-object bindings in this state: definition ID => {ref_plugin, ref_id, base_plugin, base_id}.
            'objects' => array_map([self::class, 'objectIdentity'], is_array($objects) ? $objects : []),
            'selected' => $row['selected_definition_id'],
            'transcript_head' => $row['transcript_head_entry_id'] === null ? null : intval($row['transcript_head_entry_id'])];
    }

    public function revision(int $revisionId): ?array
    {
        return $this->one('SELECT r.*,d.edit_generation,d.scope,d.object_hint FROM public.core_narrator_definition_revision r
            JOIN public.core_narrator_definition d USING(definition_id) WHERE revision_id=$1', [$revisionId]);
    }

    /** One identity in the wire field order, so a stored binding compares exactly with a request's object. */
    public static function objectIdentity(array $object): array
    {
        return ['ref_plugin' => $object['ref_plugin'] ?? null, 'ref_id' => $object['ref_id'] ?? null,
            'base_plugin' => $object['base_plugin'] ?? null, 'base_id' => $object['base_id'] ?? null];
    }

    /** Latest revision of every live library definition of one scope ('narrator' or 'object'), by name. */
    public function library(string $scope = 'narrator'): array
    {
        $result = $this->db->execQuery('SELECT DISTINCT ON (r.definition_id) r.definition_id,r.revision_id,r.name
            FROM public.core_narrator_definition d JOIN public.core_narrator_definition_revision r USING(definition_id)
            WHERE d.retired_at IS NULL AND d.scope=$1 ORDER BY r.definition_id,r.revision_id DESC', [$scope]);
        if ($result === false) throw new \RuntimeException('Unable to read narrator definitions');
        $rows = pg_fetch_all($result) ?: [];
        usort($rows, static fn($a, $b) => [mb_strtolower($a['name']), $a['definition_id']] <=> [mb_strtolower($b['name']), $b['definition_id']]);
        return array_slice($rows, 0, self::LIBRARY_LIMIT);
    }

    /** Oldest first: up to $limit entries of a transcript branch ending at $head, optionally one definition's own. */
    public function transcript(?int $head, int $limit, ?string $definitionId = null): array
    {
        if ($head === null || $limit < 1) return [];
        $parent = $definitionId === null ? 'parent_entry_id' : 'parent_persona_entry_id';
        $result = $this->db->execQuery('WITH RECURSIVE chain AS (
                SELECT e.*,1 AS depth FROM public.core_narrator_transcript_entry e WHERE e.entry_id=$1
                UNION ALL SELECT p.*,c.depth+1 FROM chain c
                    JOIN public.core_narrator_transcript_entry p ON p.entry_id=c.'.$parent.' WHERE c.depth<$2
            ) SELECT entry_id,parent_entry_id,parent_persona_entry_id,role,kind,definition_id,speaker_name,text FROM chain
            WHERE $3::text IS NULL OR definition_id=$3 ORDER BY depth ASC LIMIT $2', [$head, $limit, $definitionId]);
        if ($result === false) throw new \RuntimeException('Unable to read private narrator transcript');
        return array_reverse(pg_fetch_all($result) ?: []);
    }

    // A page visits at most 24 parent links. Only cursors issued from this exact immutable state can continue it. With
    // $definitionId it pages that talking object's own chain (its persona head) instead of the shared transcript.
    public function transcriptPage(array $state, ?string $cursor = null, ?string $definitionId = null): array
    {
        $head = $definitionId === null ? $state['transcript_head'] : ($state['persona_heads'][$definitionId] ?? null);
        if ($cursor !== null) {
            $page = $this->one('SELECT next_entry_id FROM public.core_narrator_transcript_cursor WHERE cursor_id=$1 AND state_id=$2',
                [$cursor, $state['state_id']]);
            if ($page === null) throw new NarratorRejected('narrator_cursor_stale');
            $head = intval($page['next_entry_id']);
        }
        $entries = $this->transcript($head, 24, $definitionId);
        $next = $entries[0][$definitionId === null ? 'parent_entry_id' : 'parent_persona_entry_id'] ?? null;
        $nextCursor = null;
        if ($next !== null) {
            $nextCursor = hash('sha256', 'narrator-page:'.$state['state_id'].':'.$next.($definitionId === null ? '' : ':'.$definitionId));
            if ($this->db->execQuery('INSERT INTO public.core_narrator_transcript_cursor(cursor_id,state_id,next_entry_id)
                VALUES($1,$2,$3) ON CONFLICT DO NOTHING', [$nextCursor, $state['state_id'], $next]) === false)
                throw new \RuntimeException('Unable to issue narrator transcript cursor');
        }
        return [$entries, $nextCursor];
    }

    /** The definition's own profile, else the server's default narrator profile; with its primary LLM connector. */
    public function profile(?int $profileId): ?array
    {
        $profile = $profileId !== null ? $this->one('SELECT * FROM public.core_profiles WHERE id=$1', [$profileId])
            : $this->one("SELECT * FROM public.core_profiles WHERE default_narrator='1' ORDER BY id LIMIT 1", []);
        if ($profile === null) return null;
        $connector = $this->one('SELECT * FROM core_llm_connector WHERE id=$1', [intval($profile['llm_primary_id'] ?? 0)]);
        return $connector === null ? null : ['profile' => $profile, 'connector' => $connector];
    }

    // The authored player background is read live, like provider settings and profile contents.
    public function playerBackground(): string
    {
        $row = $this->one("SELECT config_value AS value FROM public.core_config_setting WHERE scope = 'player' AND config_key IN ('background','bio') AND btrim(config_value)<>''
            ORDER BY CASE config_key WHEN 'background' THEN 0 ELSE 1 END LIMIT 1", []);
        return trim(strval($row['value'] ?? ''));
    }

    /** Selecting applies the library's latest revision of that definition; the other applied revisions are kept. */
    public function select(string $definitionId): int
    {
        return $this->locked(function ($connection, array $event, array $head) use ($definitionId): int {
            // Exclude retirement and read the newest revision after any concurrent edit has committed.
            // A talking object is never selectable; it is bound to its object instead.
            $live = $this->lockedOne($connection, "SELECT 1 FROM public.core_narrator_definition
                WHERE definition_id=$1 AND retired_at IS NULL AND scope='narrator' FOR SHARE", [$definitionId]);
            $latest = $live ? $this->lockedOne($connection, 'SELECT revision_id,profile_id FROM public.core_narrator_definition_revision
                WHERE definition_id=$1 ORDER BY revision_id DESC LIMIT 1', [$definitionId]) : null;
            if ($latest === null) throw new NarratorRejected('narrator_definition_unknown');
            $state = $this->state($head['state_id']);
            $revision = intval($latest['revision_id']);
            if ($state['selected'] === $definitionId && ($state['applied'][$definitionId] ?? null) === $revision) {
                return intval($head['state_id']);
            }
            $applied = $state['applied'];
            if (!isset($applied[$definitionId]) && count($applied) >= self::LIBRARY_LIMIT)
                throw new NarratorRejected('narrator_save_definition_limit');
            $this->lockAssignment($connection, $latest['profile_id']);
            $applied[$definitionId] = $revision;
            $stateId = $this->insertState($connection, $event, $head, $applied, $definitionId, $state['transcript_head'], 'select');
            self::retireLane($connection, $event, $head);
            return $stateId;
        });
    }

    /**
     * Retiring a narrator from the save's roster: a new state without that definition's applied revision, and no
     * selection when it was the selected one. Its transcript entries stay; older saves still apply it.
     */
    public function retireFromSave(string $definitionId): int
    {
        return $this->locked(function ($connection, array $event, array $head) use ($definitionId): int {
            $state = $this->state($head['state_id']);
            if (!isset($state['applied'][$definitionId])) throw new NarratorRejected('narrator_not_applied');
            $applied = $state['applied'];
            unset($applied[$definitionId]);
            $selected = $state['selected'] === $definitionId ? null : $state['selected'];
            // Take the selected definition's foreign key lock before retiring executions and pending output.
            $stateId = $this->insertState($connection, $event, $head, $applied, $selected, $state['transcript_head'], 'select');
            self::retireLane($connection, $event, $head);
            return $stateId;
        });
    }

    /**
     * Binds a talking-object definition to one world object in a child of the lane's state (cause 'bind'): its library
     * revision is applied (counted against the 16 per save) and objects[definition] records the identity. A binding is
     * written once: a definition already bound, or an object that already has a definition, is refused. The check reads
     * the parent state under the claimed request lock, in the same transaction that writes the child.
     * @return int the new state ID
     */
    public function bindObject(string $definitionId, array $object): int
    {
        $object = self::objectIdentity($object);
        return $this->locked(function ($connection, array $event, array $head) use ($definitionId, $object): int {
            $definition = $this->lockedOne($connection, 'SELECT scope FROM public.core_narrator_definition
                WHERE definition_id=$1 AND retired_at IS NULL FOR SHARE', [$definitionId]);
            if ($definition === null) throw new NarratorRejected('narrator_definition_unknown');
            if ($definition['scope'] !== 'object') throw new NarratorRejected('narrator_object_invalid');
            $latest = $this->lockedOne($connection, 'SELECT revision_id,profile_id FROM public.core_narrator_definition_revision
                WHERE definition_id=$1 ORDER BY revision_id DESC LIMIT 1', [$definitionId]);
            if ($latest === null) throw new NarratorRejected('narrator_definition_unknown');
            $state = $this->state($head['state_id']);
            if (isset($state['objects'][$definitionId]) || in_array($object, $state['objects'], true))
                throw new NarratorRejected('narrator_object_bound');
            $applied = $state['applied'];
            if ((!isset($applied[$definitionId]) && count($applied) >= self::LIBRARY_LIMIT) || count($state['objects']) >= self::LIBRARY_LIMIT)
                throw new NarratorRejected('narrator_save_definition_limit');
            $this->lockAssignment($connection, $latest['profile_id']);
            $applied[$definitionId] = intval($latest['revision_id']);
            $objects = $state['objects'];
            $objects[$definitionId] = $object;
            $stateId = $this->insertState($connection, $event, $head, $applied, $state['selected'], $state['transcript_head'], 'bind',
                objects: $objects);
            self::retireLane($connection, $event, $head);
            return $stateId;
        });
    }

    /** Only show the pending update for the checkpoint carried by this response. */
    public function pendingOffer(?int $stateId, bool $switches): ?array
    {
        $lane = $this->lane();
        if ($lane === null || $stateId === null || $lane['state_id'] !== $stateId) return null;
        return $this->one("SELECT o.offer_id,o.definition_id,o.revision_id,o.switch_selection,r.name FROM public.core_narrator_offer o
            JOIN public.core_narrator_definition_revision r ON r.revision_id=o.revision_id
            WHERE o.playthrough_id=$1 AND o.target_state_id=$3 AND (NOT o.switch_selection OR $4::boolean) AND o.state='pending' AND o.created_at > NOW() - $2 * INTERVAL '1 minute'
            ORDER BY o.offer_id DESC LIMIT 1", [$lane['playthrough_id'], NarratorOfferDao::LIFETIME_MINUTES, $lane['state_id'], $switches ? 't' : 'f']);
    }

    /**
     * A switch keeps the save's revision. A revision offer keeps its selection. Both require this exact state.
     */
    public function answerOffer(int $offerId, bool $accept, bool $switches): ?int
    {
        return $this->locked(function ($connection, array $event, array $head) use ($offerId, $accept, $switches): ?int {
            $offer = $this->lockedOne($connection, "SELECT definition_id,revision_id,switch_selection FROM public.core_narrator_offer
                WHERE offer_id=$1 AND playthrough_id=$2 AND target_state_id=$4 AND (NOT switch_selection OR $5::boolean)
                  AND state='pending' AND created_at > NOW() - $3 * INTERVAL '1 minute' FOR UPDATE",
                [$offerId, $head['playthrough_id'], NarratorOfferDao::LIFETIME_MINUTES, $head['state_id'], $switches ? 't' : 'f']);
            if ($offer === null) throw new NarratorRejected('narrator_offer_unavailable');
            $stateId = $head['state_id'];
            if ($accept) {
                $state = $this->state($head['state_id']);
                if (!isset($state['applied'][$offer['definition_id']])) throw new NarratorRejected('narrator_not_applied');
                $applied = $state['applied'];
                $id = $offer['definition_id'];
                $selected = $state['selected'];
                $revision = intval($offer['revision_id']);
                $live = $this->lockedOne($connection, 'SELECT r.profile_id FROM public.core_narrator_definition d
                    JOIN public.core_narrator_definition_revision r USING (definition_id)
                    WHERE d.definition_id=$1 AND d.retired_at IS NULL AND r.revision_id=$2 FOR SHARE OF d', [$id, $revision]);
                if (!$live) throw new NarratorRejected('narrator_offer_unavailable');
                $this->lockAssignment($connection, $live['profile_id']);
                // A wait on either row can outlast the offer. NOW() is frozen at transaction start.
                if (!$this->lockedOne($connection, "SELECT 1 FROM public.core_narrator_offer
                    WHERE offer_id=$1 AND created_at > clock_timestamp() - $2 * INTERVAL '1 minute'",
                    [$offerId, NarratorOfferDao::LIFETIME_MINUTES])) throw new NarratorRejected('narrator_offer_unavailable');
                if ($offer['switch_selection'] === 't') {
                    if ($applied[$id] !== $revision) throw new NarratorRejected('narrator_offer_unavailable');
                    $selected = $id;
                } else {
                    if ($applied[$id] >= $revision) throw new NarratorRejected('narrator_offer_unavailable');
                    $applied[$id] = $revision;
                }
                $stateId = $this->insertState($connection, $event, $head, $applied, $selected, $state['transcript_head'], 'select');
                self::retireLane($connection, $event, $head);
            }
            $answered = @pg_query_params($connection, 'UPDATE public.core_narrator_offer SET state=$2,decided_at=NOW() WHERE offer_id=$1',
                [$offerId, $accept ? 'accepted' : 'declined']);
            if (!$answered) throw new \RuntimeException('Unable to record the narrator update answer');
            return $stateId;
        });
    }

    /**
     * Claims one automatic line of $kind for this playthrough: refused while the last one is younger than
     * $cooldownSeconds, and for a welcome also when this runtime session generation already had one.
     */
    public function claimTrigger(string $kind, int $cooldownSeconds, bool $oncePerLane): bool
    {
        return $this->locked(function ($connection, array $event, array $head) use ($kind, $cooldownSeconds, $oncePerLane): bool {
            $last = $this->lockedOne($connection, 'SELECT session_id,generation,EXTRACT(EPOCH FROM (NOW()-fired_at)) AS age
                FROM public.core_narrator_trigger WHERE playthrough_id=$1 AND kind=$2 FOR UPDATE', [$head['playthrough_id'], $kind]);
            if ($last !== null && ((float) $last['age'] < $cooldownSeconds || ($oncePerLane
                && $last['session_id'] === $event['session_id'] && intval($last['generation']) === $event['generation']))) return false;
            $claimed = @pg_query_params($connection, 'INSERT INTO public.core_narrator_trigger(playthrough_id,kind,session_id,generation,fired_at)
                VALUES($1,$2,$3,$4,NOW()) ON CONFLICT (playthrough_id,kind) DO UPDATE SET session_id=EXCLUDED.session_id,
                generation=EXCLUDED.generation,fired_at=EXCLUDED.fired_at', [$head['playthrough_id'], $kind, $event['session_id'], $event['generation']]);
            if (!$claimed) throw new \RuntimeException('Unable to claim private narrator trigger');
            return true;
        });
    }

    /**
     * Records one player-confirmed action the private narrator offers, as the ordinary dialogue path does: the intent
     * the game's confirm result is checked against, and its funccall issuance row. Nothing runs until the player agrees.
     */
    public function recordActionIntent(array $action, int $gamets): void
    {
        $this->db->withClaimedRequestLock($this->owner, function ($connection, array $event) use ($action, $gamets): void {
            // Context publication locks the player before the lane. A replacement can win while we wait.
            $actorId = \synth_protocol_actor_identity_id($this->db, $action['actor']);
            $targetId = \synth_protocol_actor_identity_id($this->db, $action['target']);
            $head = $this->lockedOne($connection, "SELECT 1 FROM public.core_narrator_lane_head h
                JOIN public.core_narrator_pending_output p USING (session_id, generation, playthrough_id)
                WHERE h.session_id=$1 AND h.generation=$2 AND h.playthrough_id=$3 AND NOT h.superseded
                    AND p.request_id=$4 AND p.parent_state_id=h.state_id AND p.state='generated'
                    AND EXISTS (SELECT 1 FROM public.core_narrator_definition_revision r
                        WHERE r.definition_id=p.definition_id AND r.revision_id=p.revision_id AND r.narrator_actions_enabled)
                FOR UPDATE OF h FOR SHARE OF p",
                [$event['session_id'], $event['generation'], $action['actor']['playthrough_id'], $event['request_id']]);
            if (!$head) throw new \SYNTHProtocolCancelled('narrator_reply_retired');
            $arguments = json_encode($action['arguments'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (!ActionIntentDao::current($this->db)->insertIntent(strval($action['action_id']), strval($action['idempotency_key']),
                \synth_protocol_session_id($event), strval($event['request_id']), strval($event['turn_id']), intval($event['generation']),
                strval($action['server_code']), strval($action['capability']), $actorId, $targetId, $arguments, intval($action['deadline_ms'])))
                throw new \RuntimeException('Unable to persist private narrator action intent');
            if (!$this->db->insert('core_context_event', ['type' => 'funccall', 'data' => $action['action_id'], 'gamets' => $gamets,
                'ts' => time(), 'localts' => time(), 'sess' => $event['session_id'], 'people' => '']))
                throw new \RuntimeException('Unable to persist private narrator action issuance');
        }, 2000);
    }

    // Cancel Reply: every unfinished reply of this lane, and its in-flight request, is retired. State is unchanged.
    public function cancelLane(): ?int
    {
        return $this->locked(static function ($connection, array $event, array $head): ?int {
            self::retireLane($connection, $event, $head);
            return $head['state_id'];
        });
    }

    /**
     * Player input is committed before any provider call: a transcript entry, a new state naming it, the moved lane
     * head and this request's pending reply, whose parent checkpoint is that new state. A talking-object turn ($object)
     * needs that exact binding in the state instead of the selection; an addressed turn ($addressed) needs an applied,
     * unselected roster narrator at this revision. Either input starts from that definition's own chain and leaves the
     * shared transcript head and the selection unchanged. A chorus turn ($group, with $preferences) may name any chorus
     * member (the selected narrator or an included one); its input joins the shared transcript and the selection stays.
     * @return int the new state ID
     */
    public function recordInput(int $expectedState, string $definitionId, int $revisionId, string $kind, string $speaker, string $text,
        int $editGeneration, ?array $preferences, ?array $object = null, bool $addressed = false, bool $group = false): int
    {
        return $this->locked(function ($connection, array $event, array $head) use (
            $expectedState, $definitionId, $revisionId, $kind, $speaker, $text, $editGeneration, $preferences, $object, $addressed, $group
        ): int {
            $definition = $this->lockedOne($connection, 'SELECT edit_generation,scope FROM public.core_narrator_definition WHERE definition_id=$1 FOR SHARE', [$definitionId]);
            if ($definition === null || intval($definition['edit_generation']) !== $editGeneration)
                throw new NarratorRejected('narrator_definition_changed');
            if (intval($head['state_id'] ?? 0) !== $expectedState) throw new NarratorRejected('narrator_state_changed');
            $state = $this->state($head['state_id']);
            if ($object !== null || $addressed) {
                if ($addressed) {
                    if (($state['applied'][$definitionId] ?? null) !== $revisionId) throw new NarratorRejected('narrator_definition_unknown');
                    if ($definition['scope'] !== 'narrator' || $state['selected'] === $definitionId)
                        throw new NarratorRejected('narrator_address_invalid');
                } else {
                    if ($definition['scope'] !== 'object') throw new NarratorRejected('narrator_object_invalid');
                    if (!isset($state['objects'][$definitionId]) || ($state['applied'][$definitionId] ?? null) !== $revisionId)
                        throw new NarratorRejected('narrator_object_unbound');
                    if ($state['objects'][$definitionId] !== self::objectIdentity($object)) throw new NarratorRejected('narrator_object_mismatch');
                }
                self::retireLane($connection, $event, $head);
                $chain = $state['persona_heads'][$definitionId] ?? null;
                $entry = $this->lockedOne($connection, "INSERT INTO public.core_narrator_transcript_entry
                    (parent_entry_id,playthrough_id,role,kind,definition_id,revision_id,speaker_name,text,session_id,generation,request_id,parent_persona_entry_id)
                    VALUES($1,$2,'player',$3,$4,$5,$6,$7,$8,$9,$10,$1) RETURNING entry_id",
                    [$chain, $head['playthrough_id'], $kind, $definitionId, $revisionId, $speaker, $text,
                        $event['session_id'], $event['generation'], $event['request_id']]);
                if ($entry === null) throw new \RuntimeException('Unable to record private narrator input');
                $stateId = $this->insertState($connection, $event, $head, $state['applied'], $state['selected'], $state['transcript_head'],
                    'input', $definitionId, personaEntry: intval($entry['entry_id']));
                $this->insertPending($connection, $event, $head, $definitionId, $revisionId, $stateId, (int) $entry['entry_id'], $editGeneration);
                return $stateId;
            }
            $members = $group && $preferences !== null && $state['selected'] !== null ? [$state['selected'], ...$preferences['included']] : [];
            if (($group ? !in_array($definitionId, $members, true) : $state['selected'] !== $definitionId)
                || ($state['applied'][$definitionId] ?? null) !== $revisionId)
                throw new NarratorRejected('narrator_selection_changed');
            // A voice transcription can outlive the player's consent. Refuse before writing input or sharing history.
            if ($preferences !== null && !$this->canShare($connection, $event, $head, $preferences, null))
                throw new NarratorRejected('narrator_state_changed');
            self::retireLane($connection, $event, $head);
            // Automatic/Smart Wait triggers store their transcript cue under 'scene' to satisfy narrator_transcript_entries_kind_check.
            $entryKind = $kind === 'trigger' ? 'scene' : $kind;
            $entry = $this->lockedOne($connection, "INSERT INTO public.core_narrator_transcript_entry
                (parent_entry_id,playthrough_id,role,kind,definition_id,revision_id,speaker_name,text,session_id,generation,request_id,parent_persona_entry_id)
                VALUES($1,$2,'player',$3,$4,$5,$6,$7,$8,$9,$10,$11) RETURNING entry_id",
                [$state['transcript_head'], $head['playthrough_id'], $entryKind, $definitionId, $revisionId, $speaker, $text,
                    $event['session_id'], $event['generation'], $event['request_id'], $state['persona_heads'][$definitionId] ?? null]);
            if ($entry === null) throw new \RuntimeException('Unable to record private narrator input');
            $stateId = $this->insertState($connection, $event, $head, $state['applied'], $group ? $state['selected'] : $definitionId,
                intval($entry['entry_id']), 'input', $definitionId);
            $this->insertPending($connection, $event, $head, $definitionId, $revisionId, $stateId, (int) $entry['entry_id'], $editGeneration);
            return $stateId;
        });
    }

    private function insertPending($connection, array $event, array $head, string $definitionId, int $revisionId,
        int $stateId, int $entryId, int $editGeneration): void
    {
        $pending = @pg_query_params($connection, 'INSERT INTO public.core_narrator_pending_output
            (session_id,request_id,generation,turn_id,context_sequence,playthrough_id,line_id,definition_id,revision_id,parent_state_id,input_entry_id,definition_edit_generation)
            VALUES($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12)', [$event['session_id'], $event['request_id'], $event['generation'],
            $event['turn_id'], $event['context_sequence'], $head['playthrough_id'], $event['request_id'].':narrator',
            $definitionId, $revisionId, $stateId, $entryId, $editGeneration]);
        if (!$pending) throw new \RuntimeException('Unable to record private narrator reply owner');
    }

    /** Only applied, still live guests participate. A missing settings row means a solo conversation. */
    public function conversation(string $playthrough, array $state): ?array
    {
        $row = $this->one('SELECT revision, preferences FROM public.core_narrator_conversation WHERE playthrough_id=$1', [$playthrough]);
        if (!$row) return null;
        $prefs = json_decode($row['preferences'], true, 4, JSON_THROW_ON_ERROR);
        $guests = array_diff(array_intersect($prefs['included'], array_keys($state['applied'])), [$state['selected']]);
        if (!$guests) return null;
        $prefs['included'] = array_values(array_intersect($guests, array_column($this->library(), 'definition_id')));
        // Automatic comments: 'lead' (the lead voice makes them all, the default) or 'decide' (the decision model picks).
        $prefs['automatic'] = ($prefs['automatic'] ?? null) === 'decide' ? 'decide' : 'lead';
        return $prefs['included'] ? ['revision' => (int) $row['revision']] + $prefs : null;
    }

    // Validate the entire set whose history would be shared. Retirement can remove a guest without a settings edit.
    private function canShare($connection, array $event, array $head, array $preferences, ?array $invite): bool
    {
        $included = $preferences['included'];
        $members = @pg_query_params($connection, "SELECT d.definition_id FROM public.core_narrator_conversation c
            JOIN public.core_narrator_definition d ON jsonb_exists(c.preferences->'included', d.definition_id)
            WHERE c.playthrough_id=$1 AND c.revision=$2 AND d.retired_at IS NULL
                AND d.definition_id IN (SELECT jsonb_array_elements_text($3::jsonb))
            ORDER BY d.definition_id FOR SHARE OF c, d",
            [$head['playthrough_id'], $preferences['revision'], json_encode($included, JSON_THROW_ON_ERROR)]);
        if (!$members) throw new \RuntimeException('Unable to verify narrator conversation');
        // Only a receipt arming the lead voice of a chorus chain checks an empty set: its invitation is still verified below.
        if ((!$included && $invite === null) || pg_num_rows($members) !== count($included)) return false;
        if ($invite === null) return true;

        // Request-only cancellation leaves the active turn intact. For a second guest both the selected
        // narrator and the preceding guest must still have a successful execution and a spoken receipt.
        $origins = @pg_query_params($connection, "SELECT e.request_id FROM public.core_request_execution e
            JOIN public.core_narrator_pending_output p USING (session_id, request_id, generation, turn_id)
            WHERE e.session_id=$1 AND e.generation=$2 AND e.turn_id=$3 AND e.request_id IN ($4,$5)
                AND e.event_type='narrator_turn' AND e.state='complete' AND e.error_code IS NULL
                AND p.context_sequence=$6 AND p.playthrough_id=$7 AND p.state='spoken'
            ORDER BY e.request_id FOR SHARE OF e", [$event['session_id'], $event['generation'], $event['turn_id'],
            $invite['request'], $invite['origin'], $event['context_sequence'], $head['playthrough_id']]);
        if (!$origins) throw new \RuntimeException('Unable to verify narrator invitation');
        return pg_num_rows($origins) === ($invite['request'] === $invite['origin'] ? 1 : 2);
    }

    /** Consume and return the invitation under the cancellation lock, without recording fictitious player input. */
    public function claimGuest(array $state, array $revision, array $preferences): array
    {
        return $this->locked(function ($connection, array $event, array $head) use ($state, $revision, $preferences): array {
            $invite = json_decode($head['invitation'] ?? 'null', true, 4, JSON_THROW_ON_ERROR);
            $id = $revision['definition_id'];
            if ($head['state_id'] !== $state['state_id'] || ($invite['state'] ?? null) !== $state['state_id']
                || $invite['turn'] !== $event['turn_id'] || $invite['sequence'] !== $event['context_sequence']
                || $invite['revision'] !== $preferences['revision'] || $invite['guests'][0] !== $id
                || !isset($invite['request'], $invite['origin'])
                // In a chorus chain the lead voice (the selected narrator) may add a line too; otherwise only included narrators.
                || !($id === $state['selected'] ? ($invite['group'] ?? false) === true : in_array($id, $preferences['included'], true))
                || ($state['applied'][$id] ?? null) !== (int) $revision['revision_id']) {
                throw new NarratorRejected('narrator_invitation_stale');
            }
            $current = $this->lockedOne($connection, 'SELECT 1 FROM public.core_narrator_definition
                WHERE definition_id=$1 AND retired_at IS NULL AND edit_generation=$2 FOR SHARE', [$id, $revision['edit_generation']]);
            if (!$current || !$this->canShare($connection, $event, $head, $preferences, $invite))
                throw new NarratorRejected('narrator_invitation_stale');
            self::retireLane($connection, $event, $head);
            $this->insertPending($connection, $event, $head, $id, (int) $revision['revision_id'], $state['state_id'],
                $state['transcript_head'], (int) $revision['edit_generation']);
            return $invite;
        });
    }

    // State delivery and prompt construction run outside the claim. Recheck just before the provider boundary.
    public function canSendHistory(array $preferences, ?array $invite): bool
    {
        return $this->locked(function ($connection, array $event, array $head) use ($preferences, $invite): bool {
            return $this->canShare($connection, $event, $head, $preferences, $invite)
                && $this->lockedOne($connection, "SELECT 1 FROM public.core_narrator_pending_output
                    WHERE session_id=$1 AND request_id=$2 AND parent_state_id=$3 AND state='pending'",
                    [$event['session_id'], $event['request_id'], $head['state_id']]) !== null;
        });
    }

    /** The fo4 actor identity ID for this form ID, origin plugin and playthrough, or null when unknown. */
    public function actorIdentityId(string $formId, string $originPlugin, string $playthroughId): ?int
    {
        $row = $this->one("SELECT id FROM public.core_actor_identity WHERE game='fo4'
            AND upper(full_form_id)=upper($1) AND lower(origin_plugin)=lower($2) AND playthrough_id=$3",
            [$formId, $originPlugin, $playthroughId]);
        return $row === null ? null : intval($row['id']);
    }

    // The generated reply text is stored before its line is sent. A reply retired meanwhile is a cancellation.
    // For Smart Wait turns with nearby NPCs ($smartWaitMemory), the narrator's generated account is also recorded
    // atomically as one targeted infoaction history event inside the same locked transaction.
    /** @param array{hearer_ids: list<int>, recipient_names: list<string>, gamets?: int, location?: string}|null $smartWaitMemory */
    public function recordGenerated(string $text, ?array $invitation, ?array $smartWaitMemory = null): void
    {
        $this->locked(static function ($connection, array $event, array $head) use ($text, $invitation, $smartWaitMemory): void {
            $result = @pg_query_params($connection, "UPDATE public.core_narrator_pending_output SET state='generated',text=$3,updated_at=NOW()
                WHERE session_id=$1 AND request_id=$2 AND state='pending'
                    AND definition_edit_generation=(SELECT edit_generation FROM public.core_narrator_definition d
                        WHERE d.definition_id=core_narrator_pending_output.definition_id)", [$event['session_id'], $event['request_id'], $text]);
            if (!$result) throw new \RuntimeException('Unable to record private narrator reply');
            if (pg_affected_rows($result) !== 1) throw new \SYNTHProtocolCancelled('narrator_reply_retired');
            if ($invitation !== null) {
                $invitation += ['request' => $event['request_id'], 'turn' => $event['turn_id'], 'sequence' => $event['context_sequence']];
                if (!@pg_query_params($connection, 'UPDATE public.core_narrator_lane_head h SET invitation=$3::jsonb
                    WHERE session_id=$1 AND generation=$2 AND EXISTS (SELECT 1 FROM public.core_narrator_conversation c
                        WHERE c.playthrough_id=h.playthrough_id AND c.revision=$4)',
                    [$event['session_id'], $event['generation'], json_encode($invitation, JSON_THROW_ON_ERROR), $invitation['revision']]))
                    throw new \RuntimeException('Unable to queue narrator invitation');
            }
            if ($smartWaitMemory !== null) {
                self::recordSmartWaitMemory($connection, $event, $head, $text, $smartWaitMemory);
            }
        });
    }

    /**
     * Inserts one emitted infoaction context event and paired core_history_event for the narrator's Smart Wait account,
     * scoped to the nearby NPC hearer identities. Idempotently guarded per (session_id, generation, request_id).
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $head
     * @param array{hearer_ids?: list<int>, recipient_names?: list<string>, gamets?: int, location?: string} $smartWaitMemory
     */
    private static function recordSmartWaitMemory($connection, array $event, array $head, string $text, array $smartWaitMemory): void
    {
        $account = trim($text);
        if ($account === '') return;
        $hearerIds = [];
        foreach (is_array($smartWaitMemory['hearer_ids'] ?? null) ? $smartWaitMemory['hearer_ids'] : [] as $rawId) {
            $id = intval($rawId);
            if ($id > 0 && !in_array($id, $hearerIds, true)) {
                $hearerIds[] = $id;
                if (count($hearerIds) >= 12) break;
            }
        }
        $recipientNames = [];
        foreach (is_array($smartWaitMemory['recipient_names'] ?? null) ? $smartWaitMemory['recipient_names'] : [] as $rawName) {
            $name = trim(str_replace('|', ' ', strval($rawName)));
            if ($name !== '' && strcasecmp($name, 'The Narrator') !== 0 && !in_array($name, $recipientNames, true)) {
                $recipientNames[] = $name;
                if (count($recipientNames) >= 12) break;
            }
        }
        if ($hearerIds === [] || $recipientNames === []) return;
        $requestId = strval($event['request_id']);
        $playthroughId = strval($head['playthrough_id']);
        $gamets = max(0, intval($smartWaitMemory['gamets'] ?? 0));
        $location = trim(strval($smartWaitMemory['location'] ?? ''));
        $now = time();
        $people = '|'.implode('|', $recipientNames).'|';
        $partyJson = json_encode(['source' => 'smart_wait', 'request_id' => $requestId], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hearerIdsJson = json_encode($hearerIds, JSON_THROW_ON_ERROR);
        $recorded = @pg_query_params($connection, "WITH guard AS (
                SELECT 1 WHERE NOT EXISTS (
                    SELECT 1 FROM public.core_history_event
                    WHERE session_id=$1 AND generation=$2 AND request_id=$3
                        AND event_payload->>'synth_smart_wait_source'='smart_wait'
                )
            ), publication AS (
                INSERT INTO public.core_context_event
                    (type,data,sess,gamets,localts,ts,people,location,party,delivery_state,
                     synth_session_id,synth_generation,synth_context_sequence,synth_request_id)
                SELECT 'infoaction',$4,$5,$6,$7,$7,$8,$9,$10,'emitted',$1,$2,$11,$3
                FROM guard RETURNING *
            )
            INSERT INTO public.core_history_event
                (session_id,generation,context_sequence,request_id,playthrough_id,eventlog_rowid,event_payload)
            SELECT synth_session_id,synth_generation,synth_context_sequence,synth_request_id,sess,rowid,
                to_jsonb(publication)||jsonb_build_object(
                    'synth_dialogue_hearer_ids',CAST($12 AS jsonb),
                    'synth_smart_wait_source',to_jsonb('smart_wait'::text)
                )
            FROM publication",
            [$event['session_id'], intval($event['generation']), $requestId, $account, $playthroughId, $gamets, $now,
                $people, $location, $partyJson, intval($event['context_sequence']), $hearerIdsJson]);
        if (!$recorded) throw new \RuntimeException('Unable to record smart wait narrator memory');
    }

    public function failPending(): void
    {
        $this->locked(static function ($connection, array $event): void {
            if (!@pg_query_params($connection, "UPDATE public.core_narrator_pending_output SET state='failed',updated_at=NOW()
                WHERE session_id=$1 AND request_id=$2 AND state='pending'", [$event['session_id'], $event['request_id']]))
                throw new \RuntimeException('Unable to retire private narrator reply');
        });
    }

    /**
     * One receipt transaction for the exact reply: same session, generation, request, turn, context, definition,
     * revision and parent checkpoint. The first outcome is kept and repeats replay it. Completed audio of a reply whose
     * parent is still the lane head appends it to the transcript; any other change since its input retires it, which
     * is committed and reported as "cancelled".
     * @return array{0:string,1:?int,2?:?string} stored outcome, state and optional guest after first completed audio
     */
    public function recordReceipt(array $payload, string $outcome): array
    {
        return $this->locked(function ($connection, array $event, array $head) use ($payload, $outcome): array {
            // Match library edits: definition, execution, then output. A later turn can own the session
            // while the exact origin still holds replayable bytes, so ownership must not filter the lock.
            $definition = $this->lockedOne($connection, 'SELECT edit_generation,scope FROM public.core_narrator_definition
                WHERE definition_id=$1 FOR SHARE', [$payload['definition_id']]);
            $origin = $this->lockedOne($connection, "SELECT e.state,e.error_code,EXISTS (
                    SELECT 1 FROM public.core_runtime_session r WHERE r.session_id=e.session_id AND r.state='active'
                        AND r.active_generation=e.generation AND r.active_turn_id=e.turn_id AND r.active_turn_sequence=$4
                ) AS active_owner FROM public.core_request_execution e
                WHERE e.session_id=$1 AND e.request_id=$2 AND e.generation=$3 AND e.turn_id=$5 AND e.event_type='narrator_turn'
                FOR UPDATE OF e",
                [$event['session_id'], $payload['narrator_request_id'], $event['generation'], $event['context_sequence'], $event['turn_id']]);
            $row = $this->lockedOne($connection, 'SELECT * FROM public.core_narrator_pending_output
                WHERE session_id=$1 AND request_id=$2 FOR UPDATE', [$event['session_id'], $payload['narrator_request_id']]);
            if ($row === null || $row['line_id'] !== $payload['line_id'] || intval($row['generation']) !== $event['generation']
                || $row['playthrough_id'] !== $head['playthrough_id']
                || $row['turn_id'] !== $event['turn_id'] || intval($row['context_sequence']) !== $event['context_sequence']
                || $row['definition_id'] !== $payload['definition_id'] || intval($row['revision_id']) !== $payload['revision_id']
                || intval($row['parent_state_id']) !== $payload['parent_state_id']) throw new NarratorRejected('receipt_owner_mismatch');
            // A generation failure has no presentation receipt to replay.
            if ($row['state'] === $outcome && $row['receipt_request_id'] !== null) return [$outcome, $head['state_id']];
            if ($row['state'] === 'cancelled') return ['cancelled', $head['state_id']];
            if ($row['state'] !== 'generated') throw new NarratorRejected('receipt_conflict');
            if (!$origin) throw new NarratorRejected('receipt_owner_mismatch');
            // An early receipt cannot retire a turn still finishing under its current owner.
            if ($origin['active_owner'] === 't' && in_array($origin['state'], ['claimed', 'streaming'], true))
                return ['cancelled', $head['state_id']];
            $guest = null;
            $stale = $origin['active_owner'] !== 't' || $origin['state'] !== 'complete' || $origin['error_code'] !== null
                || !$definition || $definition['edit_generation'] !== $row['definition_edit_generation']
                || intval($head['state_id'] ?? 0) !== intval($row['parent_state_id']);
            $stored = $stale ? 'cancelled' : $outcome;
            // Keep the receipt outcome for retries, but never replay an unheard line.
            if ($stored !== 'spoken') {
                if ($origin['state'] !== 'cancelled') {
                    $retired = @pg_query_params($connection, "UPDATE public.core_request_execution
                        SET state='cancelled',response_body=NULL,error_code='request_cancelled',completed_at=NOW()
                        WHERE session_id=$1 AND request_id=$2 AND generation=$3 AND turn_id=$4
                            AND event_type='narrator_turn' AND state=$5",
                        [$event['session_id'], $row['request_id'], $event['generation'], $event['turn_id'], $origin['state']]);
                    if (!$retired || pg_affected_rows($retired) !== 1) throw new \RuntimeException('Unable to retire narrator reply');
                }
            } elseif ($definition['scope'] === 'object'
                || $this->state($head['state_id'])['transcript_head'] !== intval($row['input_entry_id'])) {
                // A talking object's or an addressed narrator's reply (its input is off the shared transcript) extends only
                // its own chain; the shared transcript and the selection stay.
                $state = $this->state($head['state_id']);
                $revision = $this->revision(intval($row['revision_id']));
                $entry = $this->lockedOne($connection, "INSERT INTO public.core_narrator_transcript_entry
                    (parent_entry_id,playthrough_id,role,kind,definition_id,revision_id,speaker_name,text,session_id,generation,request_id,parent_persona_entry_id)
                    VALUES($1,$2,'narrator','reply',$3,$4,$5,$6,$7,$8,$9,$1) RETURNING entry_id",
                    [$row['input_entry_id'], $row['playthrough_id'], $row['definition_id'], $row['revision_id'],
                        mb_substr(trim(strval($revision['name'] ?? '')), 0, 64) ?: ($definition['scope'] === 'object' ? 'Object' : 'Narrator'),
                        $row['text'], $event['session_id'],
                        $event['generation'], $row['request_id']]);
                if ($entry === null || ($state['persona_heads'][$row['definition_id']] ?? null) !== intval($row['input_entry_id']))
                    throw new \RuntimeException('Private narrator chain branch mismatch');
                $child = $this->insertState($connection, $event, $head, $state['applied'], $state['selected'],
                    $state['transcript_head'], 'reply', $row['definition_id'], personaEntry: intval($entry['entry_id']));
            } else {
                $state = $this->state($head['state_id']);
                $revision = $this->revision(intval($row['revision_id']));
                $entry = $this->lockedOne($connection, "INSERT INTO public.core_narrator_transcript_entry
                    (parent_entry_id,playthrough_id,role,kind,definition_id,revision_id,speaker_name,text,session_id,generation,request_id,parent_persona_entry_id)
                    VALUES($1,$2,'narrator','reply',$3,$4,$5,$6,$7,$8,$9,$10) RETURNING entry_id",
                    [$row['input_entry_id'], $row['playthrough_id'], $row['definition_id'], $row['revision_id'],
                        strval($revision['name'] ?? 'Narrator'), $row['text'], $event['session_id'], $event['generation'],
                        $row['request_id'], $state['persona_heads'][$row['definition_id']] ?? null]);
                if ($entry === null || $state['transcript_head'] !== intval($row['input_entry_id']))
                    throw new \RuntimeException('Private narrator transcript branch mismatch');
                $child = $this->insertState($connection, $event, $head, $state['applied'], $state['selected'],
                    intval($entry['entry_id']), 'reply', $row['definition_id']);
            }
            $update = @pg_query_params($connection, "UPDATE public.core_narrator_pending_output SET state=$3,receipt_request_id=$4,
                updated_at=NOW() WHERE session_id=$1 AND request_id=$2 AND state='generated'",
                [$event['session_id'], $row['request_id'], $stored, $event['request_id']]);
            if (!$update || pg_affected_rows($update) !== 1) throw new \RuntimeException('Unable to record private narrator receipt');
            // Only the first spoken receipt can arm this exact child. Drop an interrupted or revoked invitation.
            $invite = json_decode($head['invitation'] ?? 'null', true, 4, JSON_THROW_ON_ERROR);
            if (($invite['request'] ?? null) === $row['request_id']) {
                $next = null;
                if ($stored === 'spoken' && isset($invite['origin']) && $this->canShare($connection, $event, $head,
                    ['included' => array_values(array_diff([$invite['guests'][0]], ($invite['group'] ?? false) === true
                        ? [$this->state($head['state_id'])['selected']] : [])), 'revision' => $invite['revision']], $invite)) {
                    $invite['state'] = $child;
                    $guest = $invite['guests'][0];
                    $next = json_encode($invite, JSON_THROW_ON_ERROR);
                }
                if (!@pg_query_params($connection, 'UPDATE public.core_narrator_lane_head SET invitation=$3::jsonb
                    WHERE session_id=$1 AND generation=$2', [$event['session_id'], $event['generation'], $next]))
                    throw new \RuntimeException('Unable to update narrator invitation');
            }
            $after = $this->lockedOne($connection, 'SELECT state_id FROM public.core_narrator_lane_head WHERE session_id=$1 AND generation=$2',
                [$event['session_id'], $event['generation']]);
            return [$stored, $after['state_id'] === null ? null : intval($after['state_id']), $guest];
        });
    }

    /**
     * `/narrator read`, read only: this load's reading position, whether a companion is reading aloud on this load, and for
     * a start the readable the player opened last in this session and generation. That is the newest reading capture (a
     * terminal entry, magazine, holotape or mod book) or the newest note the player shared, whichever came later; a
     * private note read is never a candidate. Its text comes from core_readable only, never from the request. Otherwise the
     * readable is the one the position names.
     * @return array{cursor: ?array, busy: bool, readable: ?array{id: int, kind: string, title: string, content: string}}
     */
    public function readingPlan(string $playthrough, bool $start): array
    {
        $event = $this->owner->event;
        $load = [$playthrough, $event['session_id'], $event['generation']];
        $cursor = $this->one('SELECT * FROM public.core_narrator_reading WHERE playthrough_id=$1 AND session_id=$2 AND generation=$3', $load);
        $busy = $this->one('SELECT 1 FROM public.core_companion_reading WHERE playthrough_id=$1 AND session_id=$2 AND generation=$3', $load) !== null;
        if ($cursor !== null) $cursor = ['readable_id' => intval($cursor['readable_id']), 'text_sha256' => $cursor['text_sha256'],
            'cursor' => intval($cursor['cursor']), 'status' => $cursor['status'], 'definition_id' => $cursor['definition_id']];
        $text = static fn(?array $row): ?array => $row === null ? null : ['id' => intval($row['id']), 'kind' => $row['kind'],
            'title' => strval($row['title']), 'content' => strval($row['content'])];
        if (!$start) return ['cursor' => $cursor, 'busy' => $busy, 'readable' => $cursor === null ? null
            : $text($this->one('SELECT id,kind,title,content FROM public.core_readable WHERE id=$1', [$cursor['readable_id']]))];
        $read = $this->one("SELECT h.id,(h.event_payload->>'party')::jsonb->'input_event'->>'kind' AS kind,
                (h.event_payload->>'party')::jsonb->>'readable_id' AS readable_id
            FROM public.core_history_event h WHERE h.session_id=$2 AND h.generation=$3 AND h.playthrough_id=$1
                AND h.event_payload->>'type'='reading_event' ORDER BY h.id DESC LIMIT 1", $load);
        $shared = $this->one("SELECT x.history_event_id AS id,'note' AS kind,x.readable_id FROM public.core_note_share x
            JOIN public.core_request_execution e ON e.session_id=x.session_id AND e.request_id=x.request_id AND e.state='complete'
            WHERE x.session_id=$2 AND x.generation=$3 AND x.playthrough_id=$1 ORDER BY x.history_event_id DESC LIMIT 1", $load);
        $newest = $shared !== null && ($read === null || intval($shared['id']) > intval($read['id'])) ? $shared : $read;
        if ($newest === null) throw new NarratorRejected('reading_unavailable');
        // A magazine has next to no text and a holotape already speaks, as for companion reading aloud.
        if (in_array($newest['kind'], ['magazine', 'holotape'], true)) throw new NarratorRejected('reading_kind_unsupported');
        $readable = $newest['readable_id'] === null ? null
            : $this->one('SELECT id,kind,title,content FROM public.core_readable WHERE id=$1', [intval($newest['readable_id'])]);
        if ($readable === null) throw new NarratorRejected('reading_unavailable');
        if (!in_array($readable['kind'], ['terminal', 'note', 'book'], true))
            throw new NarratorRejected('reading_kind_unsupported');
        return ['cursor' => $cursor, 'busy' => $busy, 'readable' => $text($readable)];
    }

    /**
     * Commits one `/narrator read` step under the lane lock, if this load's reading position is still $expected (null: none):
     * the position becomes $next and, for a passage read, one narrator transcript line ($line) and a new state record it.
     * Unfinished narrator replies are retired, as for new input. Returns the lane's state ID.
     * @param array{definition_id: string, readable_id: int, text_sha256: string, cursor: int, status: string} $next
     */
    public function recordReading(string $playthrough, ?array $expected, array $next, ?string $line): ?int
    {
        return $this->locked(function ($connection, array $event, array $head) use ($playthrough, $expected, $next, $line): ?int {
            if ($head['playthrough_id'] !== $playthrough) throw new NarratorRejected('narrator_state_changed');
            $row = $this->lockedOne($connection, 'SELECT readable_id,text_sha256,cursor,status,definition_id FROM public.core_narrator_reading
                WHERE playthrough_id=$1 AND session_id=$2 AND generation=$3 FOR UPDATE', [$playthrough, $event['session_id'], $event['generation']]);
            if ($row !== null) $row = ['readable_id' => intval($row['readable_id']), 'text_sha256' => $row['text_sha256'],
                'cursor' => intval($row['cursor']), 'status' => $row['status'], 'definition_id' => $row['definition_id']];
            if ($row != $expected) throw new NarratorRejected('narrator_state_changed');
            $stateId = $head['state_id'];
            if ($line !== null) {
                $state = $this->state($head['state_id']);
                $revisionId = $state['applied'][$next['definition_id']] ?? null;
                if ($state['selected'] !== $next['definition_id'] || $revisionId === null) throw new NarratorRejected('narrator_selection_changed');
                self::retireLane($connection, $event, $head);
                $entry = $this->lockedOne($connection, "INSERT INTO public.core_narrator_transcript_entry
                    (parent_entry_id,playthrough_id,role,kind,definition_id,revision_id,speaker_name,text,session_id,generation,request_id,parent_persona_entry_id)
                    VALUES($1,$2,'narrator','reply',$3,$4,$5,$6,$7,$8,$9,$10) RETURNING entry_id",
                    [$state['transcript_head'], $playthrough, $next['definition_id'], $revisionId,
                        mb_substr(trim(strval($this->revision($revisionId)['name'] ?? '')), 0, 64) ?: 'Narrator', $line,
                        $event['session_id'], $event['generation'], $event['request_id'], $state['persona_heads'][$next['definition_id']] ?? null]);
                if ($entry === null) throw new \RuntimeException('Unable to record private narrator reading');
                $stateId = $this->insertState($connection, $event, $head, $state['applied'], $state['selected'],
                    intval($entry['entry_id']), 'reply', $next['definition_id']);
            }
            if (!@pg_query_params($connection, 'INSERT INTO public.core_narrator_reading
                    (playthrough_id,session_id,generation,definition_id,readable_id,text_sha256,cursor,status)
                VALUES($1,$2,$3,$4,$5,$6,$7,$8) ON CONFLICT (playthrough_id,session_id) DO UPDATE SET generation=EXCLUDED.generation,
                    definition_id=EXCLUDED.definition_id,readable_id=EXCLUDED.readable_id,text_sha256=EXCLUDED.text_sha256,
                    cursor=EXCLUDED.cursor,status=EXCLUDED.status,updated_at=NOW()',
                [$playthrough, $event['session_id'], $event['generation'], $next['definition_id'], $next['readable_id'],
                    $next['text_sha256'], $next['cursor'], $next['status']]))
                throw new \RuntimeException('Unable to record private narrator reading position');
            return $stateId;
        });
    }

    // Stop in-flight turns and revoke replay of unheard replies, except the caller's own.
    private static function retireLane($connection, array $event, array $head): void
    {
        if ($head['invitation'] !== null && !@pg_query_params($connection, 'UPDATE public.core_narrator_lane_head SET invitation=NULL
            WHERE session_id=$1 AND generation=$2 AND invitation IS NOT NULL', [$event['session_id'], $event['generation']]))
            throw new \RuntimeException('Unable to retire narrator invitation');
        $params = [$event['session_id'], $event['generation'], $event['request_id'], $head['playthrough_id']];
        // Match definition edits, which cancel executions before pending output.
        if (!@pg_query_params($connection, "UPDATE public.core_request_execution e SET state='cancelled',response_body=NULL,
                error_code='request_cancelled',completed_at=NOW() WHERE e.session_id=$1 AND e.generation=$2 AND e.request_id<>$3
                AND e.event_type='narrator_turn' AND (e.state IN ('claimed','streaming') OR (e.state IN ('complete','failed') AND EXISTS (
                    SELECT 1 FROM public.core_narrator_pending_output p
                    WHERE p.session_id=e.session_id AND p.generation=e.generation AND p.request_id=e.request_id
                        AND p.turn_id=e.turn_id AND p.playthrough_id=$4 AND p.state IN ('pending','generated','cancelled')
                )))", $params)
            || !@pg_query_params($connection, "UPDATE public.core_narrator_pending_output SET state='cancelled',updated_at=NOW()
                WHERE session_id=$1 AND generation=$2 AND request_id<>$3 AND playthrough_id=$4 AND state IN ('pending','generated')", $params))
            throw new \RuntimeException('Unable to retire private narrator replies');
    }

    // Writes the child state of the lane head and moves the head to it. Bindings carry over unless $objects replaces
    // them; an input or reply moves its speaker's persona head to $personaEntry (a talking object) or $transcriptHead.
    private function insertState($connection, array $event, array $head, array $applied, ?string $selected, ?int $transcriptHead, string $cause,
        ?string $speaker = null, ?array $objects = null, ?int $personaEntry = null): int
    {
        $parent = $this->state($head['state_id']);
        $personaHeads = $parent['persona_heads'];
        if (($speaker ?? $selected) !== null && in_array($cause, ['input', 'reply'], true))
            $personaHeads[$speaker ?? $selected] = $personaEntry ?? $transcriptHead;
        $row = $this->lockedOne($connection, 'INSERT INTO public.core_narrator_state
            (parent_state_id,playthrough_id,applied_revisions,selected_definition_id,transcript_head_entry_id,cause,session_id,generation,request_id,persona_heads,objects)
            VALUES($1,$2,$3::jsonb,$4,$5,$6,$7,$8,$9,$10::jsonb,$11::jsonb) RETURNING state_id', [$head['state_id'], $head['playthrough_id'],
            json_encode((object)$applied, JSON_THROW_ON_ERROR), $selected, $transcriptHead, $cause,
            $event['session_id'], $event['generation'], $event['request_id'], json_encode((object)$personaHeads, JSON_THROW_ON_ERROR),
            json_encode((object)($objects ?? $parent['objects']), JSON_THROW_ON_ERROR)]);
        if ($row === null) throw new \RuntimeException('Unable to record private narrator state');
        $moved = @pg_query_params($connection, 'UPDATE public.core_narrator_lane_head SET state_id=$3,updated_at=NOW()
            WHERE session_id=$1 AND generation=$2', [$event['session_id'], $event['generation'], $row['state_id']]);
        if (!$moved || pg_affected_rows($moved) !== 1) throw new \RuntimeException('Unable to move private narrator lane');
        return intval($row['state_id']);
    }

    // The claimed owner's session lock and transaction with the lane head locked; a lane never captured is refused.
    private function locked(callable $operation)
    {
        return $this->db->withClaimedRequestLock($this->owner, function ($connection, array $event) use ($operation) {
            $head = $this->lockedOne($connection, 'SELECT state_id,playthrough_id,invitation,superseded FROM public.core_narrator_lane_head
                WHERE session_id=$1 AND generation=$2 FOR UPDATE', [$event['session_id'], $event['generation']]);
            if ($head === null) throw new NarratorRejected('narrator_state_unavailable');
            if ($head['superseded'] === 't') throw new \SYNTHProtocolCancelled('narrator_reply_retired');
            $head['state_id'] = $head['state_id'] === null ? null : intval($head['state_id']);
            return $operation($connection, $event, $head);
        }, 2000);
    }

    // Only the newly applied revision needs protection. Never validate historical peers during cleanup.
    private function lockAssignment($connection, ?string $profileId): void
    {
        if ($profileId !== null && !$this->lockedOne($connection,
            'SELECT 1 FROM public.core_profiles WHERE id=$1 FOR KEY SHARE', [$profileId])) {
            throw new NarratorRejected('narrator_provider_unsupported');
        }
    }

    private function lockedOne($connection, string $sql, array $params): ?array
    {
        $result = @pg_query_params($connection, $sql, $params);
        if (!$result) throw new \RuntimeException('Private narrator query failed');
        $row = pg_fetch_assoc($result);
        return is_array($row) ? $row : null;
    }

    private function one(string $sql, array $params): ?array
    {
        $result = $this->db->execQuery($sql, $params);
        if ($result === false) throw new \RuntimeException('Private narrator query failed');
        $row = pg_fetch_assoc($result);
        return is_array($row) ? $row : null;
    }
}
