<?php

/**
 * Dispatches and verifies Background Life combat encounter RPC calls against the running Fallout 4 client:
 * - `bgl.encounter.observe`
 * - `bgl.encounter.apply`
 * - `bgl.encounter.loot`
 *
 * Matches protocol/v2/schemas/rpc-frame.schema.json and GameRpcMethods.php 100%.
 * Uses Fallout 4 clock bounds: GAMETS_PER_DAY = 10_000_000, max clock advance = 2_500_000 (6 game hours).
 * Re-checks live per-NPC consent before every write dispatch (`allowed: bool`); a revoked write passes
 * `allowed: false` (receipt retrieval only, never starts a new mutation). Never re-offers loot when a
 * transfer receipt returns `unknown` or `partial`.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Closure;
use Synth\Core\DbManager\Dao\BglCombatEncounterDao;
use Synth\Managers\GameRpc\GameCallFailedException;
use Synth\Managers\GameRpc\GameNotConnectedException;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\GameRpc\GameTimeoutException;
use Synth\Managers\GameRpc\NotifyGameRpcClient;

final class BglEncounterBroker
{
    public const METHOD = GameRpcMethods::BGL_ENCOUNTER_OBSERVE;
    public const APPLY_METHOD = GameRpcMethods::BGL_ENCOUNTER_APPLY;
    public const LOOT_METHOD = GameRpcMethods::BGL_ENCOUNTER_LOOT;

    public const ACCEPTED = 'accepted';
    public const INACTIVE = 'inactive';
    public const UNAVAILABLE = 'unavailable';

    public const STATUS_OBSERVED = 'observed';
    public const STATUS_MISSING = 'missing';
    public const STATUS_UNAVAILABLE = 'unavailable';
    public const STATUS_DUPLICATE = 'duplicate';

    public const NOT_FOUND = 'not_found';
    public const INVALID_ROSTER = 'invalid_roster';
    public const IDENTITY_CHANGED = 'identity_changed';
    public const TIMEOUT = 'timeout';
    public const NOT_CONNECTED = 'not_connected';
    public const UNSUPPORTED = 'unsupported';
    public const GAME_ERROR = 'game_error';
    public const INVALID_REPLY = 'invalid_reply';
    public const SWAPPED = 'swapped';
    public const DUPLICATE = 'duplicate';
    public const SPOOFED = 'spoofed';
    public const STALE_SCOPE = 'stale_scope';
    public const STALE_CLOCK = 'stale_clock';
    public const FUTURE_CLOCK = 'future_clock';
    public const TIME_MOVED = 'time_moved';
    public const WRONG_COUNT = 'wrong_count';
    public const INCOMPLETE = 'incomplete';

    /** Fallout 4 clock: 10,000,000 gamets/day -> 6 game hours = 2,500,000 gamets. */
    public const GAMETS_PER_DAY = 10_000_000;
    public const MAX_CLOCK_ADVANCE_GAMETS = 2_500_000;

    public const MAX_ACTORS = GameRpcMethods::MAX_ENCOUNTER_ACTORS;
    public const STACK_LIMIT = 16;
    public const NAME_BYTES = 160;
    public const MAX_BYTES = 49152;
    public const MAX_LEVEL = 65535;
    public const MAX_METER = 1_000_000;
    public const MAX_VALUE = 100_000_000;

    public const GAME_TIMEOUT_MS = 3000;

    private const MIN_METER = -1_000_000;
    private const MAX_STACK_COUNT = 2_147_483_647;
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const LOCAL_REF = '/\A00(?!000000)[0-9A-F]{6}\z/';
    private const SCOPE_KEYS = ['gamets', 'playthrough_id', 'session_id'];
    private const ROSTER_KEYS = ['plugin', 'refid', 'rid'];
    private const REPLY_KEYS = ['actors', 'gamets', 'playthrough_id', 'request_id', 'session_id'];
    private const OBSERVED_KEYS = [
        'anchor_distance', 'ap', 'equipment', 'health', 'in_party', 'inventory', 'is_dead', 'is_essential',
        'is_protected', 'level', 'plugin', 'rads', 'refid', 'rid', 'stamina', 'status',
    ];
    private const OBSERVED_REQUIRED = ['inventory', 'is_dead', 'plugin', 'refid', 'rid', 'status'];
    private const ABSENT_KEYS = ['plugin', 'reason', 'refid', 'status'];
    private const INVENTORY_KEYS = ['caps', 'items', 'truncated'];
    private const INVENTORY_REQUIRED = ['items', 'truncated'];
    private const STACK_KEYS = ['base_id', 'count', 'equipped', 'is_quest_item', 'name', 'plugin', 'type', 'value'];
    private const STACK_REQUIRED = ['base_id', 'count', 'equipped', 'name', 'plugin'];
    private const WORN_KEYS = ['base_id', 'count', 'plugin', 'type', 'value'];
    private const WORN_REQUIRED = ['base_id', 'count', 'plugin'];
    private const METER_KEYS = ['current', 'maximum'];
    private const UNAVAILABLE_REASONS = ['deleted', 'disabled', 'not_loaded'];
    private const APPLY_STATUSES = ['applied', 'failed', 'refused', 'unknown'];
    private const LOOT_STATUSES = ['applied', 'partial', 'failed', 'refused', 'unknown'];

    /**
     * @param Closure(string, array<string, mixed>, int): array<string, mixed> $call
     * @param Closure(): (array{playthrough_id: string, session_id: string, gamets: int}|null) $currentScope
     * @param Closure(): (list<array{plugin: string, refid: string, rid: string}>|null) $roster
     */
    public function __construct(
        private readonly Closure $call,
        private readonly Closure $currentScope,
        private readonly Closure $roster,
    ) {
    }

    /**
     * Builds a broker backed by NotifyGameRpcClient (or a supplied GameRpcClient) for one session.
     *
     * @param Closure(): (array{playthrough_id: string, session_id: string, gamets: int}|null) $currentScope
     * @param Closure(): (list<array{plugin: string, refid: string, rid: string}>|null) $roster
     */
    public static function forSession(
        string $sessionId,
        Closure $currentScope,
        Closure $roster,
        ?GameRpcClient $client = null,
    ): self {
        $rpc = $client ?? new NotifyGameRpcClient($sessionId);

        return new self(
            static fn (string $method, array $params, int $timeoutMs): array => $rpc->call($method, $params, $timeoutMs),
            $currentScope,
            $roster,
        );
    }

    /**
     * Computes the local form ID (`00XXXXXX`) from a runtime placed form ID (`0xXXXXXXXX`) and plugin name.
     */
    public static function localRefOf(string $formId, string $plugin): string
    {
        $canonical = BglEncounterResolution::canonicalFormId($formId);
        if ($canonical === '') {
            return '';
        }
        $hex = substr($canonical, 2);
        if (str_starts_with($hex, 'FE') && str_ends_with(strtolower($plugin), '.esl')) {
            return '00000' . substr($hex, 5, 3);
        }

        return '00' . substr($hex, 2, 6);
    }

    /**
     * Observes the ordered roster actors on the active session and verifies scope, clock, and actor identity.
     *
     * @return array<string, mixed>
     */
    public function observe(string $playthroughId, string $sessionId): array
    {
        if (!self::isScopeId($playthroughId) || !self::isScopeId($sessionId)) {
            return self::unavailable(self::INVALID_REPLY);
        }
        $scope = $this->scope($playthroughId, $sessionId);
        if ($scope === null) {
            return self::inactive();
        }
        $roster = $this->rosterRows();
        if (isset($roster['reason'])) {
            return self::unavailable($roster['reason']);
        }
        $requestId = BglCombatEncounterDao::newUuid();
        $params = [
            'playthrough_id' => $scope['playthrough_id'],
            'session_id' => $scope['session_id'],
            'request_id' => $requestId,
            'actors' => array_map(static fn (array $actor): array => [
                'plugin' => $actor['plugin'],
                'refid' => $actor['refid'],
            ], $roster),
        ];
        if (GameRpcMethods::cleanParams(self::METHOD, $params) === null) {
            return self::unavailable(self::INVALID_ROSTER);
        }

        try {
            $reply = ($this->call)(self::METHOD, $params, self::GAME_TIMEOUT_MS);
        } catch (GameTimeoutException) {
            return self::unavailable(self::TIMEOUT);
        } catch (GameCallFailedException $exception) {
            return self::unavailable($exception->errorCode === 'method_unavailable' ? self::UNSUPPORTED : self::GAME_ERROR);
        } catch (GameNotConnectedException|GameRpcException) {
            return self::unavailable(self::NOT_CONNECTED);
        }

        $sample = self::validateObservationReply($reply, $scope['playthrough_id'], $scope['session_id'], $requestId, $scope['gamets'], $roster);
        if (isset($sample['reason'])) {
            return self::unavailable($sample['reason']);
        }
        $current = $this->scope($playthroughId, $sessionId);
        if ($current === null) {
            return self::inactive();
        }
        if ($current['gamets'] !== $scope['gamets']) {
            return self::unavailable(self::TIME_MOVED);
        }
        $again = $this->rosterRows();
        if (isset($again['reason']) || $again !== $roster) {
            return self::unavailable(self::IDENTITY_CHANGED);
        }

        return [
            'state' => self::ACCEPTED,
            'playthrough_id' => $scope['playthrough_id'],
            'session_id' => $scope['session_id'],
            'request_id' => $requestId,
            'gamets' => $scope['gamets'],
            'observed_gamets' => $sample['gamets'],
            'actors' => $sample['actors'],
        ];
    }

    /**
     * Dispatches reserved outcomes for an encounter, re-checking live consent before each RPC.
     * Revoked consent passes `allowed: false` (receipt retrieval only, never starts a new mutation).
     *
     * @param Closure(array<string, mixed>, ?string): bool|null $permitted ($encounter, $recipientFormId) => bool
     * @return array<string, mixed>
     */
    public function dispatchOutcomes(
        BglCombatEncounterDao $ledger,
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        string $operationId,
        ?Closure $permitted = null,
    ): array {
        $scope = $this->scope($playthroughId, $sessionId);
        if ($scope === null) {
            return self::inactive();
        }
        $existing = $ledger->findByKey($playthroughId, $encounterKey);
        $dispatchGamets = max($scope['gamets'], (int) ($existing['latest_gamets'] ?? 0));
        $dispatch = $ledger->advance($playthroughId, $sessionId, $encounterKey, $operationId, BglCombatEncounterDao::GATE_DISPATCH, $dispatchGamets);
        if ($dispatch['outcome'] !== BglCombatEncounterDao::ACCEPTED) {
            return self::unavailable((string) ($dispatch['reason'] ?? self::GAME_ERROR));
        }
        $encounter = $dispatch['encounter'];

        foreach ($encounter['participants'] as $participant) {
            if ($participant['applied_outcome'] !== null) {
                continue;
            }
            $formId = (string) $participant['npc_form_id'];
            $allowed = $permitted !== null && $permitted($encounter, null);
            $result = $this->apply(
                $playthroughId,
                $sessionId,
                $operationId,
                $formId,
                (string) $participant['intended_outcome'],
                $allowed
            );
            if ($result['state'] !== self::ACCEPTED) {
                return $result;
            }
            $scope = $this->scope($playthroughId, $sessionId);
            if ($scope === null) {
                return self::inactive();
            }
            $receipt = $result['receipt'];
            if ($receipt['status'] === 'unknown') {
                // Unknown outcome leaves the encounter resolving for safe idempotent receipt retry on this session.
                return ['state' => self::UNAVAILABLE, 'reason' => self::GAME_ERROR, 'encounter' => $encounter];
            }
            $gate = $receipt['status'] === 'applied'
                ? BglCombatEncounterDao::GATE_APPLY_OUTCOME
                : BglCombatEncounterDao::GATE_FAIL_OUTCOME;
            $ack = $ledger->acknowledgeOutcome(
                $playthroughId,
                $sessionId,
                $encounterKey,
                $operationId,
                $gate,
                $formId,
                $receipt['status'],
                $receipt['intended_outcome'],
                $receipt['status'] === 'applied' ? $receipt['applied_outcome'] : null,
                max($scope['gamets'], $receipt['gamets'], (int) $encounter['latest_gamets'])
            );
            if ($ack['outcome'] !== BglCombatEncounterDao::ACCEPTED) {
                return self::unavailable((string) ($ack['reason'] ?? self::GAME_ERROR));
            }
            $encounter = $ack['encounter'];
            if ($receipt['status'] !== 'applied') {
                break;
            }
        }

        return ['state' => self::ACCEPTED, 'encounter' => $encounter];
    }

    /**
     * Dispatches reserved loot lines for a `loot_pending` encounter, re-checking live winner consent before each call.
     * Stops permanently (sets `loot_status = 'not_available'`) on `unknown` or `partial` receipts so loot is never re-offered.
     *
     * @param Closure(array<string, mixed>, ?string): bool|null $permitted ($encounter, $recipientFormId) => bool
     * @return array<string, mixed>
     */
    public function dispatchLoot(
        BglCombatEncounterDao $ledger,
        string $playthroughId,
        string $sessionId,
        array $encounter,
        ?Closure $permitted = null,
    ): array {
        $encounterKey = (string) $encounter['encounter_key'];
        $lootOperationId = (string) ($encounter['loot_operation_id'] ?? '');
        $observationId = (string) $encounter['outcome_operation_id'];
        if (!self::isUuid($lootOperationId) || !self::isUuid($observationId)) {
            return self::unavailable(self::INVALID_REPLY);
        }

        foreach ($encounter['loot'] as $line) {
            if (($line['status'] ?? null) === 'applied') {
                continue;
            }
            $scopeBefore = $this->scope($playthroughId, $sessionId);
            if ($scopeBefore === null) {
                return self::inactive();
            }
            $source = (string) $line['source_form_id'];
            $recipient = (string) $line['recipient_form_id'];
            $plugin = (string) $line['item_plugin'];
            $baseId = (string) $line['item_base_id'];
            $count = (int) $line['requested_count'];
            $allowed = $permitted !== null && $permitted($encounter, $recipient);

            $result = $this->transferLoot(
                $playthroughId,
                $sessionId,
                $lootOperationId,
                $source,
                $recipient,
                $plugin,
                $baseId,
                $count,
                $observationId,
                $allowed
            );
            if ($result['state'] !== self::ACCEPTED) {
                return $result;
            }
            $scopeAfter = $this->scope($playthroughId, $sessionId);
            if ($scopeAfter === null) {
                return self::inactive();
            }
            $receipt = $result['receipt'];
            $gate = match ($receipt['status']) {
                'applied' => BglCombatEncounterDao::GATE_APPLY_LOOT,
                'partial', 'unknown' => BglCombatEncounterDao::GATE_STOP_LOOT,
                default => BglCombatEncounterDao::GATE_FAIL_LOOT,
            };
            $ack = $ledger->acknowledgeLoot(
                $playthroughId,
                $sessionId,
                $encounterKey,
                $lootOperationId,
                $gate,
                $source,
                $recipient,
                $plugin,
                $baseId,
                $receipt['status'],
                $receipt['applied_count'],
                max($scopeAfter['gamets'], $receipt['gamets'], (int) $encounter['latest_gamets'])
            );
            if ($ack['outcome'] !== BglCombatEncounterDao::ACCEPTED) {
                return self::unavailable((string) ($ack['reason'] ?? self::GAME_ERROR));
            }
            $encounter = $ack['encounter'];
            if ($receipt['status'] !== 'applied') {
                break;
            }
        }

        return ['state' => self::ACCEPTED, 'encounter' => $encounter];
    }

    /**
     * Applies one participant's combat outcome using a deterministic per-actor UUIDv5 operation_id.
     *
     * @return array<string, mixed>
     */
    public function apply(
        string $playthroughId,
        string $sessionId,
        string $encounterOperationId,
        string $actorFormId,
        string $outcome,
        bool $allowed = false,
    ): array {
        if (!self::isScopeId($playthroughId) || !self::isScopeId($sessionId)
            || !self::isUuid($encounterOperationId) || !in_array($outcome, GameRpcMethods::ENCOUNTER_OUTCOMES, true)
        ) {
            return self::unavailable(self::INVALID_REPLY);
        }
        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        $roster = $this->rosterRows();
        if (isset($roster['reason'])) {
            return self::unavailable($roster['reason']);
        }
        $matches = array_values(array_filter($roster, static fn (array $row): bool => $row['rid'] === $actorFormId));
        $others = array_values(array_filter($roster, static fn (array $row): bool => $row['rid'] !== $actorFormId));
        if (count($matches) !== 1 || count($others) !== 1) {
            return self::unavailable(self::INVALID_ROSTER);
        }
        $actor = ['plugin' => $matches[0]['plugin'], 'refid' => $matches[0]['refid']];
        $other = ['plugin' => $others[0]['plugin'], 'refid' => $others[0]['refid']];
        $operationId = self::actorOperationId($encounterOperationId, $actor['plugin'] . "\0" . $actor['refid']);
        $params = [
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'operation_id' => $operationId,
            'observation_id' => $encounterOperationId,
            'actor' => $actor,
            'other' => $other,
            'outcome' => $outcome,
            'allowed' => $allowed,
        ];
        if (GameRpcMethods::cleanParams(self::APPLY_METHOD, $params) === null) {
            return self::unavailable(self::INVALID_ROSTER);
        }

        try {
            $reply = ($this->call)(self::APPLY_METHOD, $params, self::GAME_TIMEOUT_MS);
        } catch (GameTimeoutException) {
            return self::unavailable(self::TIMEOUT);
        } catch (GameCallFailedException $exception) {
            return self::unavailable($exception->errorCode === 'method_unavailable' ? self::UNSUPPORTED : self::GAME_ERROR);
        } catch (GameNotConnectedException|GameRpcException) {
            return self::unavailable(self::NOT_CONNECTED);
        }

        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        if ($this->rosterRows() !== $roster) {
            return self::unavailable(self::IDENTITY_CHANGED);
        }

        $receiptActor = $reply['actor'] ?? null;
        $receiptOther = $reply['other'] ?? null;
        $applied = $reply['applied_outcome'] ?? null;
        $status = $reply['status'] ?? null;
        $downgraded = $outcome === 'dead' && $applied === 'incapacitated';

        if (($reply['playthrough_id'] ?? null) !== $playthroughId
            || ($reply['session_id'] ?? null) !== $sessionId
            || !is_int($reply['gamets'] ?? null) || $reply['gamets'] < 1
            || ($reply['observation_id'] ?? null) !== $encounterOperationId
            || ($reply['operation_id'] ?? null) !== $operationId
            || ($reply['intended_outcome'] ?? null) !== $outcome
            || !self::matchesActorRef($receiptActor, $actor)
            || !self::matchesActorRef($receiptOther, $other)
            || !is_string($status) || !in_array($status, self::APPLY_STATUSES, true)
            || !is_string($applied) || !in_array($applied, GameRpcMethods::ENCOUNTER_OUTCOMES, true)
            || ($status === 'applied' && $applied !== $outcome && !$downgraded)
            || !is_bool($reply['downgraded'] ?? null)
            || ($status === 'applied' && $reply['downgraded'] !== $downgraded)
            || !is_bool($reply['repeat'] ?? null)
            || !is_bool($reply['mutated'] ?? null)
            || !is_bool($reply['dead'] ?? null)
            || !array_key_exists('reason', $reply)
            || ($reply['reason'] !== null && (!is_string($reply['reason']) || strlen($reply['reason']) > 128))
            || ($status === 'applied' && ($reply['reason'] !== null || $reply['dead'] !== ($applied === 'dead')))
        ) {
            return self::unavailable(self::INVALID_REPLY);
        }

        return ['state' => self::ACCEPTED, 'receipt' => $reply];
    }

    /**
     * Transfers one reserved plain item stack and verifies exact before/after inventory witnesses.
     *
     * @return array<string, mixed>
     */
    public function transferLoot(
        string $playthroughId,
        string $sessionId,
        string $lootOperationId,
        string $sourceFormId,
        string $recipientFormId,
        string $itemPlugin,
        string $itemBaseId,
        int $count,
        string $observationId,
        bool $allowed,
    ): array {
        $baseId = strtoupper(str_starts_with($itemBaseId, '0x') || str_starts_with($itemBaseId, '0X')
            ? substr($itemBaseId, 2) : $itemBaseId);
        if (!self::isScopeId($playthroughId) || !self::isScopeId($sessionId)
            || !self::isUuid($lootOperationId) || !self::isUuid($observationId)
            || !self::isPluginFile($itemPlugin) || !self::isLocalRef($baseId)
            || $sourceFormId === $recipientFormId || $count < 1 || $count > GameRpcMethods::MAX_ENCOUNTER_LOOT_COUNT
        ) {
            return self::unavailable(self::INVALID_REPLY);
        }
        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        $roster = $this->rosterRows();
        if (isset($roster['reason'])) {
            return self::unavailable($roster['reason']);
        }
        $byRid = array_column($roster, null, 'rid');
        if (count($byRid) !== count($roster) || !isset($byRid[$sourceFormId], $byRid[$recipientFormId])) {
            return self::unavailable(self::INVALID_ROSTER);
        }
        $source = ['plugin' => $byRid[$sourceFormId]['plugin'], 'refid' => $byRid[$sourceFormId]['refid']];
        $recipient = ['plugin' => $byRid[$recipientFormId]['plugin'], 'refid' => $byRid[$recipientFormId]['refid']];
        $item = ['plugin' => $itemPlugin, 'baseid' => $baseId];
        $operationId = self::actorOperationId(
            $lootOperationId,
            implode("\0", [$source['plugin'], $source['refid'], $recipient['plugin'], $recipient['refid'], strtolower($itemPlugin), $baseId])
        );
        $params = [
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'operation_id' => $operationId,
            'observation_id' => $observationId,
            'source' => $source,
            'recipient' => $recipient,
            'item' => $item,
            'count' => $count,
            'allowed' => $allowed,
        ];
        if (GameRpcMethods::cleanParams(self::LOOT_METHOD, $params) === null) {
            return self::unavailable(self::INVALID_ROSTER);
        }

        try {
            $reply = ($this->call)(self::LOOT_METHOD, $params, self::GAME_TIMEOUT_MS);
        } catch (GameTimeoutException) {
            return self::unavailable(self::TIMEOUT);
        } catch (GameCallFailedException $exception) {
            return self::unavailable($exception->errorCode === 'method_unavailable' ? self::UNSUPPORTED : self::GAME_ERROR);
        } catch (GameNotConnectedException|GameRpcException) {
            return self::unavailable(self::NOT_CONNECTED);
        }

        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        if ($this->rosterRows() !== $roster) {
            return self::unavailable(self::IDENTITY_CHANGED);
        }

        foreach (['playthrough_id', 'session_id', 'operation_id', 'observation_id'] as $field) {
            if (($reply[$field] ?? null) !== $params[$field]) {
                return self::unavailable(self::INVALID_REPLY);
            }
        }
        if (!self::matchesActorRef($reply['source'] ?? null, $source)
            || !self::matchesActorRef($reply['recipient'] ?? null, $recipient)
            || !self::matchesItemRef($reply['item'] ?? null, $item)
        ) {
            return self::unavailable(self::INVALID_REPLY);
        }
        $status = $reply['status'] ?? null;
        $applied = $reply['applied_count'] ?? null;
        $validCount = match ($status) {
            'applied' => $applied === $count,
            'partial' => is_int($applied) && $applied > 0 && $applied <= GameRpcMethods::MAX_ENCOUNTER_LOOT_COUNT && $applied !== $count,
            'failed', 'refused' => $applied === 0 || $applied === null,
            'unknown' => $applied === null,
            default => false,
        };
        if (!is_int($reply['gamets'] ?? null) || $reply['gamets'] < 1
            || !is_string($status) || !in_array($status, self::LOOT_STATUSES, true)
            || !$validCount
            || !array_key_exists('applied_count', $reply)
            || !is_bool($reply['repeat'] ?? null)
            || ($reply['requested_count'] ?? null) !== $count
        ) {
            return self::unavailable(self::INVALID_REPLY);
        }

        foreach (['source_count', 'recipient_count'] as $witness) {
            $values = $reply[$witness] ?? null;
            if (!is_array($values) || self::objectKeys($values) !== ['after', 'before']) {
                return self::unavailable(self::INVALID_REPLY);
            }
            foreach ($values as $value) {
                if ($value !== null && (!is_int($value) || $value < 0 || $value > self::MAX_STACK_COUNT)) {
                    return self::unavailable(self::INVALID_REPLY);
                }
            }
        }
        if (in_array($status, ['applied', 'partial'], true)) {
            $from = $reply['source_count'];
            $to = $reply['recipient_count'];
            if (in_array(null, [$from['before'], $from['after'], $to['before'], $to['after']], true)
                || $from['before'] - $from['after'] !== $applied
                || $to['after'] - $to['before'] !== $applied
            ) {
                return self::unavailable(self::INVALID_REPLY);
            }
        }

        return ['state' => self::ACCEPTED, 'receipt' => $reply];
    }

    /**
     * Deterministic UUIDv5 derived from an encounter/loot operation UUID and actor/transfer identity.
     */
    public static function actorOperationId(string $operationId, string $identity): string
    {
        $bytes = substr(sha1(hex2bin(str_replace('-', '', $operationId)) . $identity, true), 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @return array{playthrough_id: string, session_id: string, gamets: int}|null */
    private function scope(string $playthroughId, string $sessionId): ?array
    {
        $scope = ($this->currentScope)();
        if (!is_array($scope) || self::objectKeys($scope) !== self::SCOPE_KEYS
            || $scope['playthrough_id'] !== $playthroughId || $scope['session_id'] !== $sessionId
            || !self::isScopeId($scope['playthrough_id']) || !self::isScopeId($scope['session_id'])
            || !is_int($scope['gamets']) || $scope['gamets'] < 1
        ) {
            return null;
        }

        return [
            'playthrough_id' => $scope['playthrough_id'],
            'session_id' => $scope['session_id'],
            'gamets' => $scope['gamets'],
        ];
    }

    /** @return list<array{plugin: string, refid: string, rid: string}>|array{reason: string} */
    private function rosterRows(): array
    {
        $roster = ($this->roster)();
        if ($roster === null) {
            return ['reason' => self::NOT_FOUND];
        }
        $rows = self::validatedRoster($roster);

        return $rows === null ? ['reason' => self::INVALID_ROSTER] : $rows;
    }

    /** @return list<array{plugin: string, refid: string, rid: string}>|null */
    private static function validatedRoster(mixed $roster): ?array
    {
        if (!is_array($roster) || !array_is_list($roster) || $roster === [] || count($roster) > self::MAX_ACTORS) {
            return null;
        }
        $rows = [];
        $seen = [];
        foreach ($roster as $actor) {
            if (!is_array($actor) || self::objectKeys($actor) !== self::ROSTER_KEYS
                || !is_string($actor['plugin']) || !is_string($actor['refid']) || !is_string($actor['rid'])
                || !self::isPluginFile($actor['plugin']) || !self::isLocalRef($actor['refid'])
            ) {
                return null;
            }
            $rid = BglEncounterResolution::canonicalFormId($actor['rid']);
            if ($rid === '' || $actor['rid'] !== $rid) {
                return null;
            }
            if (self::localRefOf($rid, $actor['plugin']) !== $actor['refid']) {
                return null;
            }
            $key = strtolower($actor['plugin']) . "\0" . $actor['refid'];
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            $rows[] = ['plugin' => $actor['plugin'], 'refid' => $actor['refid'], 'rid' => $rid];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $reply
     * @param list<array{plugin: string, refid: string, rid: string}> $roster
     * @return array{gamets: int, actors: list<array<string, mixed>>}|array{reason: string}
     */
    private static function validateObservationReply(
        array $reply,
        string $playthroughId,
        string $sessionId,
        string $requestId,
        int $gamets,
        array $roster,
    ): array {
        if (self::objectKeys($reply) !== self::REPLY_KEYS
            || !is_string($reply['playthrough_id']) || !is_string($reply['session_id']) || !is_string($reply['request_id'])
        ) {
            return ['reason' => self::INVALID_REPLY];
        }
        if ($reply['playthrough_id'] !== $playthroughId || $reply['session_id'] !== $sessionId) {
            return ['reason' => self::STALE_SCOPE];
        }
        if ($reply['request_id'] !== $requestId) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (!is_int($reply['gamets']) || $reply['gamets'] < 1) {
            return ['reason' => self::INVALID_REPLY];
        }
        if ($reply['gamets'] < $gamets) {
            return ['reason' => self::STALE_CLOCK];
        }
        if ($reply['gamets'] - $gamets > self::MAX_CLOCK_ADVANCE_GAMETS) {
            return ['reason' => self::FUTURE_CLOCK];
        }
        if (!is_array($reply['actors']) || !array_is_list($reply['actors'])) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (count($reply['actors']) !== count($roster)) {
            return ['reason' => self::WRONG_COUNT];
        }
        $encoded = json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES) {
            return ['reason' => self::INVALID_REPLY];
        }

        $actors = [];
        foreach ($reply['actors'] as $index => $row) {
            $projected = self::validateObservedActor($row, $roster[$index]);
            if (isset($projected['reason'])) {
                return $projected;
            }
            $actors[] = $projected['actor'];
        }

        $anchorDistance = $actors[0]['anchor_distance'] ?? null;
        foreach ($actors as $actor) {
            if (isset($actor['anchor_distance']) && $anchorDistance !== 0.0) {
                return ['reason' => self::INVALID_REPLY];
            }
        }

        return ['gamets' => $reply['gamets'], 'actors' => $actors];
    }

    /**
     * @param array{plugin: string, refid: string, rid: string} $expected
     * @return array{actor: array<string, mixed>}|array{reason: string}
     */
    private static function validateObservedActor(mixed $row, array $expected): array
    {
        if (!is_array($row) || self::objectKeys($row) === null) {
            return ['reason' => self::INVALID_REPLY];
        }
        $plugin = $row['plugin'] ?? null;
        $refid = $row['refid'] ?? null;
        if (!is_string($plugin) || !is_string($refid) || !self::isPluginFile($plugin)) {
            return ['reason' => self::INVALID_REPLY];
        }
        $normRef = strtoupper(str_starts_with($refid, '0x') || str_starts_with($refid, '0X') ? substr($refid, 2) : $refid);
        if (!self::isLocalRef($normRef)) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (strcasecmp($plugin, $expected['plugin']) !== 0 || $normRef !== $expected['refid']) {
            return ['reason' => self::SWAPPED];
        }
        $status = $row['status'] ?? null;
        if (!is_string($status)) {
            return ['reason' => self::INVALID_REPLY];
        }
        if ($status === self::STATUS_DUPLICATE) {
            return ['reason' => self::DUPLICATE];
        }
        if ($status === self::STATUS_MISSING || $status === self::STATUS_UNAVAILABLE) {
            if (self::objectKeys($row) !== self::ABSENT_KEYS || !is_string($row['reason'] ?? null)) {
                return ['reason' => self::INVALID_REPLY];
            }
            $reason = $row['reason'];
            if ($status === self::STATUS_MISSING && $reason !== self::NOT_FOUND) {
                return ['reason' => self::INVALID_REPLY];
            }
            if ($status === self::STATUS_UNAVAILABLE) {
                if ($reason === 'player') {
                    return ['reason' => self::SPOOFED];
                }
                if (!in_array($reason, self::UNAVAILABLE_REASONS, true)) {
                    return ['reason' => self::INVALID_REPLY];
                }
            }

            return ['actor' => ['plugin' => $expected['plugin'], 'refid' => $expected['refid'], 'status' => $status, 'reason' => $reason]];
        }
        if ($status !== self::STATUS_OBSERVED) {
            return ['reason' => self::INVALID_REPLY];
        }

        $keys = self::objectKeys($row);
        if ($keys === null || array_diff($keys, self::OBSERVED_KEYS) !== []) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (array_diff(self::OBSERVED_REQUIRED, $keys) !== []) {
            return ['reason' => self::INCOMPLETE];
        }
        if (!is_bool($row['is_dead'])) {
            return ['reason' => self::INVALID_REPLY];
        }
        $rid = BglEncounterResolution::canonicalFormId($row['rid']);
        if ($rid === '') {
            return ['reason' => is_string($row['rid']) ? self::SPOOFED : self::INVALID_REPLY];
        }
        if ($rid !== $expected['rid']) {
            return ['reason' => self::SPOOFED];
        }

        $actor = [
            'plugin' => $expected['plugin'],
            'refid' => $expected['refid'],
            'status' => self::STATUS_OBSERVED,
            'rid' => $expected['rid'],
            'is_dead' => $row['is_dead'],
        ];
        if (array_key_exists('anchor_distance', $row)) {
            if ($row['is_dead'] || !self::isFiniteNumber($row['anchor_distance'], 0, 4096)) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor['anchor_distance'] = (float) $row['anchor_distance'];
        }
        foreach (['is_essential', 'is_protected', 'in_party'] as $flag) {
            if (!array_key_exists($flag, $row)) {
                continue;
            }
            if (!is_bool($row[$flag])) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor[$flag] = $row[$flag];
        }
        if (array_key_exists('level', $row)) {
            if (!is_int($row['level']) || $row['level'] < 1 || $row['level'] > self::MAX_LEVEL) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor['level'] = $row['level'];
        }
        foreach (['health', 'ap', 'stamina', 'rads'] as $meter) {
            if (!array_key_exists($meter, $row)) {
                continue;
            }
            $value = self::validateMeter($row[$meter]);
            if ($value === null) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor[$meter] = $value;
        }

        $inventory = self::validateInventory($row['inventory'], array_key_exists('equipment', $row), $row['equipment'] ?? null);
        if (isset($inventory['reason'])) {
            return $inventory;
        }
        $actor['inventory'] = $inventory['inventory'];
        if (isset($inventory['equipment'])) {
            $actor['equipment'] = $inventory['equipment'];
        }

        return ['actor' => $actor];
    }

    /** @return array{inventory: array<string, mixed>, equipment?: list<array<string, mixed>>}|array{reason: string} */
    private static function validateInventory(mixed $inventory, bool $hasEquipment, mixed $equipment): array
    {
        if (!is_array($inventory)) {
            return ['reason' => self::INVALID_REPLY];
        }
        $keys = self::objectKeys($inventory);
        if ($keys === null || array_diff($keys, self::INVENTORY_KEYS) !== [] || array_diff(self::INVENTORY_REQUIRED, $keys) !== []) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (!is_bool($inventory['truncated']) || !is_array($inventory['items']) || !array_is_list($inventory['items'])
            || count($inventory['items']) > self::STACK_LIMIT
        ) {
            return ['reason' => self::INVALID_REPLY];
        }
        $hasCaps = array_key_exists('caps', $inventory);
        if ($hasCaps && (!is_int($inventory['caps']) || $inventory['caps'] < 0 || $inventory['caps'] > self::MAX_STACK_COUNT)) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (!$hasCaps && $inventory['truncated'] !== true) {
            return ['reason' => self::INCOMPLETE];
        }
        $items = [];
        $worn = [];
        foreach ($inventory['items'] as $stack) {
            $item = self::validateStack($stack, false);
            if ($item === null) {
                return ['reason' => self::INVALID_REPLY];
            }
            if ($item['equipped'] === true) {
                $copy = $item;
                unset($copy['equipped'], $copy['name'], $copy['is_quest_item']);
                $worn[] = $copy;
            }
            $items[] = $item;
        }
        $projected = ['items' => $items, 'truncated' => $inventory['truncated']];
        if ($hasCaps) {
            $projected['caps'] = $inventory['caps'];
        }
        if (!$hasEquipment) {
            return ['inventory' => $projected];
        }
        if (!is_array($equipment) || !array_is_list($equipment)) {
            return ['reason' => self::INVALID_REPLY];
        }
        $listed = [];
        foreach ($equipment as $stack) {
            $item = self::validateStack($stack, true);
            if ($item === null) {
                return ['reason' => self::INVALID_REPLY];
            }
            $listed[] = $item;
        }
        if ($listed !== $worn) {
            return ['reason' => self::INVALID_REPLY];
        }

        return ['inventory' => $projected, 'equipment' => $listed];
    }

    /** @return array<string, mixed>|null */
    private static function validateStack(mixed $stack, bool $worn): ?array
    {
        if (!is_array($stack)) {
            return null;
        }
        $keys = self::objectKeys($stack);
        $allowed = $worn ? self::WORN_KEYS : self::STACK_KEYS;
        $required = $worn ? self::WORN_REQUIRED : self::STACK_REQUIRED;
        if ($keys === null || array_diff($keys, $allowed) !== [] || array_diff($required, $keys) !== []) {
            return null;
        }
        $plugin = $stack['plugin'];
        $baseId = $stack['base_id'];
        if (!is_string($plugin) || !self::isPluginFile($plugin) || !is_string($baseId)) {
            return null;
        }
        $normBase = strtoupper(str_starts_with($baseId, '0x') || str_starts_with($baseId, '0X') ? substr($baseId, 2) : $baseId);
        if (!self::isLocalRef($normBase)) {
            return null;
        }
        if (array_key_exists('name', $stack) && !self::isItemName($stack['name'])) {
            return null;
        }
        if (!is_int($stack['count']) || $stack['count'] < 1 || $stack['count'] > self::MAX_STACK_COUNT) {
            return null;
        }
        if (!$worn && !is_bool($stack['equipped'])) {
            return null;
        }
        $item = ['plugin' => $plugin, 'base_id' => $normBase];
        if (array_key_exists('name', $stack)) {
            $item['name'] = $stack['name'];
        }
        $item['count'] = $stack['count'];
        if (!$worn) {
            $item['equipped'] = $stack['equipped'];
        }
        if (array_key_exists('is_quest_item', $stack)) {
            if (!is_bool($stack['is_quest_item'])) {
                return null;
            }
            $item['is_quest_item'] = $stack['is_quest_item'];
        }
        if (array_key_exists('type', $stack)) {
            if (!is_string($stack['type']) || preg_match('/\A[A-Z0-9_]{2,5}\z/', $stack['type']) !== 1) {
                return null;
            }
            $item['type'] = $stack['type'];
        }
        if (array_key_exists('value', $stack)) {
            if (!is_int($stack['value']) || $stack['value'] < 0 || $stack['value'] > self::MAX_VALUE) {
                return null;
            }
            $item['value'] = $stack['value'];
        }

        return $item;
    }

    /** @return array{current: int|float, maximum: int|float}|null */
    private static function validateMeter(mixed $value): ?array
    {
        if (!is_array($value) || self::objectKeys($value) !== self::METER_KEYS
            || !self::isFiniteNumber($value['current'], self::MIN_METER, self::MAX_METER)
            || !self::isFiniteNumber($value['maximum'], 0, self::MAX_METER) || $value['maximum'] <= 0
        ) {
            return null;
        }

        return ['current' => $value['current'], 'maximum' => $value['maximum']];
    }

    /** @param array{plugin: string, refid: string} $expected */
    private static function matchesActorRef(mixed $actual, array $expected): bool
    {
        if (!is_array($actual) || self::objectKeys($actual) !== ['plugin', 'refid']
            || !is_string($actual['plugin'] ?? null) || !is_string($actual['refid'] ?? null)
        ) {
            return false;
        }
        $ref = strtoupper(str_starts_with($actual['refid'], '0x') || str_starts_with($actual['refid'], '0X')
            ? substr($actual['refid'], 2) : $actual['refid']);

        return strcasecmp($actual['plugin'], $expected['plugin']) === 0 && $ref === $expected['refid'];
    }

    /** @param array{plugin: string, baseid: string} $expected */
    private static function matchesItemRef(mixed $actual, array $expected): bool
    {
        if (!is_array($actual) || self::objectKeys($actual) !== ['baseid', 'plugin']
            || !is_string($actual['plugin'] ?? null) || !is_string($actual['baseid'] ?? null)
        ) {
            return false;
        }
        $base = strtoupper(str_starts_with($actual['baseid'], '0x') || str_starts_with($actual['baseid'], '0X')
            ? substr($actual['baseid'], 2) : $actual['baseid']);

        return strcasecmp($actual['plugin'], $expected['plugin']) === 0 && $base === $expected['baseid'];
    }

    private static function isPluginFile(string $name): bool
    {
        return strlen($name) >= 5 && strlen($name) <= 255
            && preg_match('#\A[^/\\\\\x00-\x1f\x7f]+\.[eE][sS][mMpPlL]\z#', $name) === 1;
    }

    private static function isLocalRef(string $refid): bool
    {
        return preg_match(self::LOCAL_REF, $refid) === 1;
    }

    private static function isItemName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && strlen($name) <= self::NAME_BYTES
            && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1
            && mb_check_encoding($name, 'UTF-8');
    }

    private static function isScopeId(string $value): bool
    {
        return $value !== '' && strlen($value) <= 128;
    }

    private static function isUuid(string $value): bool
    {
        return preg_match(self::UUID, $value) === 1;
    }

    /** @return list<string>|null */
    private static function objectKeys(array $value): ?array
    {
        if (array_is_list($value)) {
            return null;
        }
        $keys = array_map('strval', array_keys($value));
        sort($keys);

        return $keys;
    }

    private static function isFiniteNumber(mixed $value, int $min, int $max): bool
    {
        if (is_int($value)) {
            return $value >= $min && $value <= $max;
        }

        return is_float($value) && is_finite($value) && $value >= $min && $value <= $max;
    }

    /** @return array{state: string, reason: string} */
    private static function unavailable(string $reason): array
    {
        return ['state' => self::UNAVAILABLE, 'reason' => $reason];
    }

    /** @return array{state: string} */
    private static function inactive(): array
    {
        return ['state' => self::INACTIVE];
    }
}
