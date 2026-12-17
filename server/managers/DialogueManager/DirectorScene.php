<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use DomainException;
use Synth\Core\Entities\System\DirectorSceneRecord;
use Synth\Core\CharacterKey;

// Private scene state for one claimed Director request. Only the server supplies snapshots and approved offers.
// The caller serializes transitions under the request lock and commits each result with its outbox effects.
final class DirectorScene
{
    private array $lines = [];
    private array $performed = [];
    private int $completed = 0;
    private bool $pending = false;
    private bool $cancelled = false;

    private function __construct(private array $owner, private array $cast) {}

    // A selected companion gets an order decision only. An unmatched order is silent.
    public static function order(array $snapshot, ?string $approvedOffer): ?array
    {
        $scene = self::admit($snapshot, 1, 1);
        if ($approvedOffer === null) return null;
        $actor = $scene->cast['a1'];
        if (!in_array($approvedOffer, $actor['offers'], true)) throw new DomainException('director_order');
        return ['actor' => $actor['actor'], 'offer' => $approvedOffer];
    }

    // An explicit group is ordered by selection, never by proximity, name or generated text.
    public static function plan(array $snapshot, array $lines): self
    {
        $scene = self::admit($snapshot, 2, 6);
        if (!array_is_list($lines) || !$lines || count($lines) > 5) throw new DomainException('director_plan');
        $tokens = array_keys($scene->cast);
        $used = [];
        foreach ($lines as $line) {
            $speaker = $line['speaker'] ?? null;
            $listener = $line['listener'] ?? null;
            $instruction = $line['instruction'] ?? null;
            if (!is_array($line) || array_diff(array_keys($line), ['speaker','listener','instruction','offer'])
                || !is_string($speaker) || !isset($scene->cast[$speaker]) || !is_string($listener)
                || !is_string($instruction) || trim($instruction) === '' || strlen($instruction) > 2400
                || preg_match('/\p{Cc}/u', $instruction) !== 0 || mb_strlen($instruction) > 600) {
                throw new DomainException('director_line');
            }
            if ($listener === 'player' || $listener === $speaker) {
                $listener = $tokens[(array_search($speaker, $tokens, true) + 1) % count($tokens)];
            }
            if (!isset($scene->cast[$listener])) throw new DomainException('director_listener');
            $offer = $line['offer'] ?? null;
            if ($offer !== null) {
                if (!is_string($offer) || !in_array($offer, $scene->cast[$speaker]['offers'], true)
                    || isset($used[$offer]) || count($used) >= 3) throw new DomainException('director_offer');
                $used[$offer] = true;
            }
            $scene->lines[] = ['speaker' => $scene->cast[$speaker]['actor'],
                'listener' => $scene->cast[$listener]['actor'], 'instruction' => trim($instruction), 'offer' => $offer];
        }
        return $scene;
    }

    // Normalize the trusted adapter's active owner and explicitly selected, resolved NPCs.
    private static function admit(array $snapshot, int $min, int $max): self
    {
        $owner = $snapshot['owner'] ?? null;
        $selected = $snapshot['selected'] ?? null;
        if (($snapshot['negotiated'] ?? false) !== true || ($snapshot['active'] ?? false) !== true
            || ($owner['mode'] ?? null) !== 'DIRECTOR' || ($owner['spectator_enabled'] ?? null) !== true
            || !is_array($selected) || !array_is_list($selected) || count($selected) < $min || count($selected) > $max) {
            throw new DomainException('director_admission');
        }
        foreach (['playthrough_id','session_id','request_id','turn_id','spectator_epoch'] as $field) {
            if (!\synth_protocol_valid_id($owner[$field] ?? null)) throw new DomainException('director_owner');
        }
        foreach (['generation','context_sequence'] as $field) {
            if (!is_int($owner[$field] ?? null) || $owner[$field] < 1) throw new DomainException('director_owner');
        }
        if (!is_string($owner['request_sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $owner['request_sha256'])
            || !is_string($owner['spectator_revision'] ?? null)
            || !preg_match('/^(?:[1-9][0-9]*)?[13579]$/D', $owner['spectator_revision'])) {
            throw new DomainException('director_owner');
        }
        $context = $snapshot['context'] ?? [];
        if (!in_array($owner['runtime_variant'] ?? null, ['flat','vr'], true)
            || ($context['player']['playthrough_id'] ?? null) !== $owner['playthrough_id']
            || !in_array($context['audience_observation'] ?? null, ['complete','partial'], true)
            || !is_array($context['audience'] ?? null) || count($context['audience']) > 16
            || !is_array($context['actor_states'] ?? null) || count($context['actor_states']) > 16) {
            throw new DomainException('director_context');
        }
        $player = $context['player'];
        if (!is_string($player['origin_plugin'] ?? null) || ($playerId = CharacterKey::of($player)) === null) {
            throw new DomainException('director_player');
        }
        $present = [];
        foreach ($context['audience'] as $candidate) {
            if (!is_array($candidate) || ($key = \synth_rechat_actor_key($candidate)) === null || isset($present[$key])) {
                throw new DomainException('director_audience');
            }
            ksort($candidate);
            $present[$key] = $candidate;
        }
        if (is_array($context['target'] ?? null)) {
            $target = $context['target'];
            ksort($target);
            $present[\synth_rechat_actor_key($target)] = $target;
        }
        $states = [];
        foreach ($context['actor_states'] as $state) {
            if (!is_array($state['actor'] ?? null) || ($key = \synth_rechat_actor_key($state['actor'])) === null
                || isset($states[$key])) throw new DomainException('director_state');
            $states[$key] = \synth_rechat_state_available($state);
        }
        ksort($owner);
        $cast = $ids = $forms = $offers = [];
        foreach ($selected as $index => $row) {
            $actor = $row['actor'] ?? null;
            $allowed = $row['offers'] ?? null;
            if (!is_array($actor) || ($actor['playthrough_id'] ?? null) !== $owner['playthrough_id']
                || !is_string($actor['origin_plugin'] ?? null) || !is_array($allowed) || !array_is_list($allowed)
                || ($row['eligible'] ?? false) !== true || ($id = CharacterKey::of($actor)) === null) {
                throw new DomainException('director_participant');
            }
            $key = \synth_rechat_actor_key($actor);
            ksort($actor);
            if ($id === $playerId || isset($actor['kind']) || ($present[$key] ?? null) !== $actor || !($states[$key] ?? false)) throw new DomainException('director_unavailable');
            $form = CharacterKey::runtimeFormId($actor['form_id']);
            if (in_array($form, ['0x00000000','0x00000014'], true) || isset($ids[$id]) || isset($forms[$form])) {
                throw new DomainException('director_identity');
            }
            $ids[$id] = $forms[$form] = true;
            foreach ($allowed as $offer) {
                if (!\synth_protocol_valid_id($offer) || isset($offers[$offer])) throw new DomainException('director_offer');
                $offers[$offer] = true;
            }
            $cast['a'.($index + 1)] = ['actor' => $actor, 'offers' => $allowed];
        }
        return new self($owner, $cast);
    }

    // A lost participant or stale load permanently retires even a previously prepared plan.
    private function current(array $snapshot): bool
    {
        if ($this->cancelled || $this->completed === count($this->lines)) return false;
        try {
            $live = self::admit($snapshot, 2, 6);
            if ($this->owner === $live->owner && $this->cast === $live->cast) return true;
        } catch (DomainException) {
            // A failed eligibility read cannot authorize a retry on another load.
        }
        $this->cancel();
        return false;
    }

    public function cancel(): void
    {
        $this->cancelled = true;
        $this->pending = false;
    }

    // Prepare all performances in sequence before releasing any speech. No order data enters the cue.
    public function cue(array $snapshot): ?array
    {
        $index = count($this->performed);
        if (!$this->current($snapshot) || !isset($this->lines[$index])) return null;
        $line = $this->lines[$index];
        unset($line['offer']);
        return ['number' => $index + 1, 'previous' => $this->performed] + $line;
    }

    public function perform(array $snapshot, int $number, array $speaker, string $text): bool
    {
        $cue = $this->cue($snapshot);
        ksort($speaker);
        if ($cue === null || $cue['number'] !== $number || $cue['speaker'] !== $speaker
            || trim($text) === '' || strlen($text) > 2400 || preg_match('/\p{Cc}/u', $text) !== 0
            || mb_strlen($text) > 600) return false;
        $this->performed[] = ['speaker' => $speaker, 'listener' => $cue['listener'], 'text' => $text];
        return true;
    }

    // Claim exactly one outbox line. Retries replay stored bytes outside the manager.
    public function release(array $snapshot, string $lineId): ?array
    {
        if (!$this->current($snapshot) || $this->pending || count($this->performed) !== count($this->lines)
            || !\synth_protocol_valid_id($lineId) || in_array($lineId, array_column($this->performed, 'line_id'), true)) {
            return null;
        }
        $this->pending = true;
        $this->performed[$this->completed]['line_id'] = $lineId;
        return $this->performed[$this->completed];
    }

    // Only a verified stored receipt can advance the cursor or claim its one authorized action.
    public function receipt(array $snapshot, string $lineId, array $speaker, array $listener, string $textHash, string $state): ?array
    {
        if (!$this->current($snapshot) || !$this->pending) return null;
        $line = $this->performed[$this->completed];
        ksort($speaker);
        ksort($listener);
        if ($line['line_id'] !== $lineId || $line['speaker'] !== $speaker || $line['listener'] !== $listener
            || !hash_equals(hash('sha256', $line['text']), $textHash)) return null;
        if (!in_array($state, ['spoken','presented'], true)) {
            $this->cancel();
            return null;
        }
        $this->pending = false;
        $offer = $this->lines[$this->completed++]['offer'];
        return ['complete' => $this->completed === count($this->lines), 'actor' => $speaker, 'offer' => $offer];
    }

    // The server supplies the capture lifetime. Commands are internal positional lists, never wire objects.
    public static function transition(object $db, array $owner, string $id, int $maxAgeSeconds, array $command): ?array
    {
        return self::reduce($db, $owner, $id, $maxAgeSeconds, $command, null, null);
    }

    // The caller owns the exact claimed execution, stable scene ID and transaction. No delivery on replay.
    public static function submit(object $db, array $owner, string $id, int $maxAgeSeconds,
        DirectorSubmission $input, #[\SensitiveParameter] string $binding): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $binding)
            || ($owner['request_sha256'] ?? null) !== $input->digest
            || ($owner['spectator_epoch'] ?? null) !== $input->epoch
            || ($owner['spectator_revision'] ?? null) !== $input->revision) return null;
        return self::reduce($db, $owner, $id, $maxAgeSeconds, [], $input, hash('sha256', $binding));
    }

    private static function reduce(object $db, array $owner, string $id, int $maxAgeSeconds, array $command,
        ?DirectorSubmission $input, ?string $verifier): ?array
    {
        ksort($owner);
        return DirectorSceneRecord::transition($db, $owner, $id, static function (?array $journal, array $proof, array $rows) use ($owner, $maxAgeSeconds, $command, $input, $verifier): array {
            $admission = ['operation' => 'synth.director.scene.submit.v1',
                'binding_stamp' => hash('sha256', $proof['spectator_verifier']),
                'capture' => [$proof['context_request_id'], $proof['context_turn_id'], $proof['context_sha256']],
                'actors' => array_map('intval', array_column($rows, 'actor_identity_id')),
                'lifetime' => $maxAgeSeconds];
            if ($journal !== null && ($journal['admission'] ?? null) !== $admission) return [$journal, null, true];
            if ($input !== null && (!hash_equals($proof['spectator_verifier'], $verifier)
                || !hash_equals($owner['request_sha256'], hash('sha256', \synth_protocol_canonical_json($input->event))))) {
                return [$journal, null, false];
            }
            $live = DirectorSceneSnapshot::submission($owner, $proof, $rows, $maxAgeSeconds);
            if ($live === null) return [$journal, null, true];
            if ($journal === null) {
                if ($input === null || $proof['execution_state'] !== 'claimed') return [null, null, false];
                $scene = self::admit($live, 2, 6);
                if ($scene->owner !== $owner) throw new DomainException('director_owner');
                // Replay admission from the selected cast alone. Inventory, coordinates and other
                // transient state are neither eligibility evidence nor part of the scene identity.
                $context = ['player' => array_intersect_key($live['context']['player'],
                    array_flip(['form_id','origin_plugin','playthrough_id'])),
                    'audience_observation' => $live['context']['audience_observation'],
                    'audience' => [], 'actor_states' => []];
                $selected = $keys = [];
                foreach ($scene->cast as $member) {
                    $actor = $member['actor'];
                    if (strlen(json_encode($actor, JSON_THROW_ON_ERROR)) > 3072) throw new DomainException('director_size');
                    $keys[\synth_rechat_actor_key($actor)] = true;
                    $context['audience'][] = $actor;
                    $selected[] = $member + ['eligible' => true];
                }
                foreach ($live['context']['actor_states'] as $state) {
                    if (isset($keys[\synth_rechat_actor_key($state['actor'])])) {
                        $context['actor_states'][] = array_intersect_key($state,
                            array_flip(['actor','alive','disabled','life_state','conversation_held','posture']));
                    }
                }
                $journal = ['version' => 2, 'owner' => $owner, 'admission' => $admission, 'context' => $context,
                    'selected' => $selected, 'plan' => null, 'events' => []];
                return [$journal, ['replay' => false, 'outcome' => true, 'admission' => $admission], false];
            }
            if (array_keys($journal) !== ['version','owner','admission','context','selected','plan','events']
                || $journal['version'] !== 2 || !is_array($journal['events']) || !array_is_list($journal['events'])
                || count($journal['events']) > 15) throw new DomainException('director_journal');

            if ($input !== null) return [$journal, ['replay' => true, 'outcome' => true], false];
            if ($journal['plan'] === null) {
                if ($command === ['cancel']) return [$journal, null, true];
                if (array_keys($command) !== [0, 1] || $command[0] !== 'plan' || $journal['events'] !== []) {
                    throw new DomainException('director_missing');
                }
                $scene = self::plan($live, $command[1]);
                if ($scene->owner !== $owner) throw new DomainException('director_owner');
                $journal['plan'] = $command[1];
                return [$journal, ['replay' => false, 'outcome' => true], false];
            }

            // Replay only successful operations. Recompute every outcome, including consumed offers and pending line.
            $seed = ['active' => true, 'negotiated' => true, 'owner' => $owner,
                'context' => $journal['context'], 'selected' => $journal['selected']];
            $scene = self::plan($seed, $journal['plan']);
            $duplicate = null;
            foreach ($journal['events'] as $event) {
                if (!is_array($event) || array_keys($event) !== [0, 1] || !is_array($event[0])
                    || ($outcome = $scene->applyEvent($seed, $event[0])) === null || $outcome !== $event[1]) {
                    throw new DomainException('director_history');
                }
                if ($event[0] === $command) $duplicate = $outcome;
            }
            try {
                $current = self::admit($live, 2, 6);
                if ($current->owner !== $owner || $current->cast !== $scene->cast
                    || CharacterKey::of($live['context']['player']) !== CharacterKey::of($seed['context']['player'])) {
                    return [$journal, null, true];
                }
            } catch (DomainException|\TypeError) {
                return [$journal, null, true];
            }
            if ($command === ['cancel']) return [$journal, null, true];
            if ($command === ['plan', $journal['plan']]) $duplicate = true;
            if ($duplicate !== null) return [$journal, ['replay' => true, 'outcome' => $duplicate], false];
            if ($command === ['cue']) {
                $cue = $scene->cue($live);
                return [$journal, $cue === null ? null : ['replay' => false, 'outcome' => $cue], $scene->cancelled];
            }
            $outcome = $scene->applyEvent($live, $command);
            if ($outcome === null) return [$journal, null, $scene->cancelled];
            $journal['events'][] = [$command, $outcome];

            return [$journal, ['replay' => false, 'outcome' => $outcome], false];
        });
    }

    // A release names its expected ordinal so a late worker cannot claim the following line.
    private function applyEvent(array $snapshot, array $event): array|bool|null
    {
        if (!array_is_list($event) || !$event) throw new DomainException('director_event');
        return match (true) {
            $event[0] === 'perform' && count($event) === 4 =>
                $this->perform($snapshot, $event[1], $event[2], $event[3]) ?: null,
            $event[0] === 'release' && count($event) === 3 && $event[1] === $this->completed + 1 =>
                $this->release($snapshot, $event[2]),
            $event[0] === 'receipt' && count($event) === 6 =>
                $this->receipt($snapshot, $event[1], $event[2], $event[3], $event[4], $event[5]),
            default => throw new DomainException('director_event'),
        };
    }
}
