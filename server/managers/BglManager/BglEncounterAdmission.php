<?php

/**
 * Pure consent and eligibility gate for Background Life combat encounters.
 *
 * Enforces strictly per-NPC consent settings (default false, never inherited from profile or global):
 * - Both participants must have Background Life enabled and `BGL_ENCOUNTER_PARTICIPATE === true`.
 * - Initiator must also have Auto Actions (drive) enabled and `BGL_ENCOUNTER_INITIATE === true`.
 * - Lethal outcome requires the victim's own `BGL_ENCOUNTER_LETHAL === true` (and not essential/protected).
 * - Loot transfer requires the winner's own `BGL_ENCOUNTER_LOOT === true`.
 *
 * Uses Fallout 4's game clock: GAMETS_PER_DAY = 10_000_000, 6 game hours = 2_500_000 gamets.
 * A pass is consent only: queued and executed stay false; nothing is stored, sent, or mutated.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use InvalidArgumentException;

final class BglEncounterAdmission
{
    public const PARTICIPATE = 'participate';
    public const INITIATE = 'initiate';
    public const LETHAL = 'lethal';
    public const LOOT = 'loot';
    public const STEPS = [self::PARTICIPATE, self::INITIATE, self::LETHAL, self::LOOT];

    public const KEY_PARTICIPATE = 'BGL_ENCOUNTER_PARTICIPATE';
    public const KEY_INITIATE = 'BGL_ENCOUNTER_INITIATE';
    public const KEY_LETHAL = 'BGL_ENCOUNTER_LETHAL';
    public const KEY_LOOT = 'BGL_ENCOUNTER_LOOT';

    public const PREFERENCE_KEYS = [
        self::PARTICIPATE => self::KEY_PARTICIPATE,
        self::INITIATE => self::KEY_INITIATE,
        self::LETHAL => self::KEY_LETHAL,
        self::LOOT => self::KEY_LOOT,
    ];

    /** Fallout 4 clock: 10,000,000 gamets per game day; 6 game hours = 2,500,000 gamets. */
    public const GAMETS_PER_DAY = 10_000_000;
    public const NEARBY_WINDOW_GAMETS = 2_500_000;
    public const SNAPSHOT_WINDOW_GAMETS = 2_500_000;
    public const MAX_PROXIMITY_UNITS = 4096.0;

    /** Combat encounter states that still hold a participant busy. */
    public const BUSY_STATES = ['reserved', 'resolving', 'loot_pending'];

    /** Schedule states that block background combat initiation/participation. */
    public const SCHEDULE_PHASES = ['travelling', 'waiting', 'active', 'releasing'];
    public const SCHEDULE_PENDING = ['travel', 'ensure'];

    public const ADMITTED = 'admitted';
    public const INVALID_SCOPE = 'invalid_scope';
    public const PLAYTHROUGH_MISMATCH = 'playthrough_mismatch';
    public const INVALID_ACTOR = 'invalid_actor';
    public const PLAYER = 'player';
    public const NARRATOR = 'narrator';
    public const NOT_ENABLED = 'not_enabled';
    public const AUTO_ACTIONS_OFF = 'auto_actions_off';
    public const PARTICIPATE_OFF = 'participate_off';
    public const INITIATE_OFF = 'initiate_off';
    public const LETHAL_OFF = 'lethal_off';
    public const LOOT_OFF = 'loot_off';
    public const DEAD = 'dead';
    public const STALE_NEARBY = 'stale_nearby';
    public const PROXIMITY_UNKNOWN = 'proximity_unknown';
    public const STALE_SNAPSHOT = 'stale_snapshot';
    public const STATS_UNKNOWN = 'stats_unknown';
    public const BUSY = 'busy';
    public const PARTY = 'party';
    public const SCHEDULE = 'schedule';
    public const ESSENTIAL = 'essential';
    public const PROTECTED = 'protected';
    public const SAME_ACTOR = 'same_actor';

    private const PLAYER_FORM_ID = '0x00000014';
    private const NARRATOR_NAME = 'The Narrator';
    private const FORM_ID_PATTERN = '/\A0[xX][0-9a-fA-F]{8}\z/';

    private const ACTOR_KEYS = [
        'npc_form_id', 'playthrough_id', 'name', 'bgl_enabled', 'auto_actions', 'metadata',
        'dead', 'essential', 'protected', 'stats_known', 'encounter_state', 'in_party',
        'schedule_phase', 'schedule_pending', 'inventory_gamets', 'equipment_gamets', 'stats_gamets',
    ];

    private const CASE_KEYS = [
        'step', 'playthrough_id', 'session_id', 'gamets', 'observed_gamets', 'player_name', 'actor', 'target',
    ];

    /**
     * Returns the four consent flags stored strictly on one NPC's own metadata.
     * Profile and global settings are never consulted; missing, null, or non-boolean true values evaluate to false.
     *
     * @param array<string, mixed>|null $metadata
     * @return array{participate: bool, initiate: bool, lethal: bool, loot: bool}
     */
    public static function preferences(?array $metadata): array
    {
        $metadata ??= [];
        $flags = [];
        foreach (self::PREFERENCE_KEYS as $step => $key) {
            $flags[$step] = array_key_exists($key, $metadata) && $metadata[$key] === true;
        }

        return $flags;
    }

    /**
     * Applies initiation policy after binding both participants to a verified game observation sample.
     *
     * @param array<string, mixed> $case
     * @param array<string, mixed> $observation
     * @return array{admitted: bool, step: string, reason: string, subject: ?string, queued: false, executed: false}
     */
    public function admitObservedInitiation(array $case, array $observation): array
    {
        $this->requireKeys($case, self::CASE_KEYS);
        if ($case['step'] !== self::INITIATE) {
            throw new InvalidArgumentException('A proximity observation is only valid for initiation.');
        }
        if (($observation['state'] ?? null) !== BglEncounterBroker::ACCEPTED
            || ($observation['playthrough_id'] ?? null) !== $case['playthrough_id']
            || ($observation['session_id'] ?? null) !== $case['session_id']
            || !is_int($observation['gamets'] ?? null)
            || !$this->within($case['gamets'], $observation['gamets'], self::NEARBY_WINDOW_GAMETS)
        ) {
            return $this->decision(self::INITIATE, false, self::INVALID_SCOPE, 'actor');
        }
        $rows = $observation['actors'] ?? [];
        if (!is_array($rows) || ($rows[0]['anchor_distance'] ?? null) !== 0.0) {
            return $this->decision(self::INITIATE, false, self::PROXIMITY_UNKNOWN, 'actor');
        }
        $targetRow = null;
        $targetForm = is_array($case['target'] ?? null) ? ($case['target']['npc_form_id'] ?? null) : null;
        foreach (array_slice($rows, 1) as $row) {
            if (($row['rid'] ?? null) === $targetForm) {
                $targetRow = $row;
                break;
            }
        }
        foreach (['actor' => $rows[0], 'target' => $targetRow] as $subject => $row) {
            $distance = $row['anchor_distance'] ?? null;
            if (!is_array($row)
                || ($row['status'] ?? null) !== BglEncounterBroker::STATUS_OBSERVED
                || ($row['rid'] ?? null) !== ($case[$subject]['npc_form_id'] ?? null)
                || !is_float($distance) || !is_finite($distance)
                || $distance < 0.0 || $distance > self::MAX_PROXIMITY_UNITS
            ) {
                return $this->decision(self::INITIATE, false, self::PROXIMITY_UNKNOWN, $subject);
            }
            if (!is_bool($row['is_dead'] ?? null) || !is_bool($row['is_essential'] ?? null)
                || !is_bool($row['is_protected'] ?? null) || !is_bool($row['in_party'] ?? null)
            ) {
                return $this->decision(self::INITIATE, false, self::STATS_UNKNOWN, $subject);
            }
            if (!is_array($row['inventory'] ?? null) || !is_array($row['equipment'] ?? null)) {
                return $this->decision(self::INITIATE, false, self::STALE_SNAPSHOT, $subject);
            }
            $case[$subject] = array_replace($case[$subject], [
                'dead' => $row['is_dead'],
                'essential' => $row['is_essential'],
                'protected' => $row['is_protected'],
                'in_party' => $row['in_party'],
                'stats_known' => true,
                'stats_gamets' => $observation['gamets'],
                'inventory_gamets' => $observation['gamets'],
                'equipment_gamets' => $observation['gamets'],
            ]);
        }
        $case['observed_gamets'] = $observation['gamets'];

        return $this->admit($case);
    }

    /**
     * Admits or refuses one combat encounter step for the actors named in $case.
     *
     * @param array<string, mixed> $case
     * @return array{admitted: bool, step: string, reason: string, subject: ?string, queued: false, executed: false}
     */
    public function admit(array $case): array
    {
        $this->requireKeys($case, self::CASE_KEYS);
        $step = $case['step'];
        if (!is_string($step) || !in_array($step, self::STEPS, true)) {
            throw new InvalidArgumentException('Encounter step must be participate, initiate, lethal, or loot.');
        }
        $playthrough = $this->scopeId($case['playthrough_id'], 'playthrough_id');
        $this->scopeId($case['session_id'], 'session_id');
        $gamets = $this->gamets($case['gamets'], 'gamets');
        $observed = $this->gamets($case['observed_gamets'], 'observed_gamets');
        $playerName = $this->playerName($case['player_name']);
        $actor = $this->actor($case['actor'], 'actor');

        if ($step === self::INITIATE) {
            if (!is_array($case['target'])) {
                throw new InvalidArgumentException('An initiation must name a target actor.');
            }
            $target = $this->actor($case['target'], 'target');
        } elseif ($case['target'] !== null) {
            throw new InvalidArgumentException('Only initiation names a target actor.');
        } else {
            $target = null;
        }

        $refusal = $this->actorDecision($step, $actor, $playthrough, $playerName, $gamets, $observed, true);
        if ($refusal !== null) {
            return $this->decision($step, false, $refusal, 'actor');
        }
        if ($target !== null) {
            if ($target['npc_form_id'] === $actor['npc_form_id']) {
                return $this->decision($step, false, self::SAME_ACTOR, 'target');
            }
            $targetRefusal = $this->actorDecision(self::PARTICIPATE, $target, $playthrough, $playerName, $gamets, $observed, false);
            if ($targetRefusal === null && !$target['stats_known']) {
                $targetRefusal = self::STATS_UNKNOWN;
            } elseif ($targetRefusal === null && !$this->snapshotFresh($target, $gamets)) {
                $targetRefusal = self::STALE_SNAPSHOT;
            }

            return $targetRefusal === null
                ? $this->decision($step, true, self::ADMITTED, null)
                : $this->decision($step, false, $targetRefusal, 'target');
        }

        return $this->decision($step, true, self::ADMITTED, null);
    }

    /** @param array<string, mixed> $actor */
    private function actorDecision(
        string $step,
        array $actor,
        string $playthrough,
        string $playerName,
        int $gamets,
        int $observed,
        bool $sawNearby,
    ): ?string {
        if (!is_string($actor['playthrough_id']) || $actor['playthrough_id'] === '' || strlen($actor['playthrough_id']) > 128) {
            return self::INVALID_SCOPE;
        }
        if ($actor['playthrough_id'] !== $playthrough) {
            return self::PLAYTHROUGH_MISMATCH;
        }
        if ($actor['npc_form_id'] === null && strcasecmp($actor['name'], self::NARRATOR_NAME) === 0) {
            return self::NARRATOR;
        }
        if ($actor['npc_form_id'] === null || str_starts_with($actor['npc_form_id'], '0xFF') || $actor['npc_form_id'] === '0x00000000') {
            return self::INVALID_ACTOR;
        }
        if ($actor['npc_form_id'] === self::PLAYER_FORM_ID || strcasecmp($actor['name'], $playerName) === 0) {
            return self::PLAYER;
        }
        if ($actor['bgl_enabled'] !== true) {
            return self::NOT_ENABLED;
        }
        $flags = self::preferences($actor['metadata']);
        if (($step === self::PARTICIPATE || $step === self::INITIATE || $step === self::LETHAL) && !$flags[self::PARTICIPATE]) {
            return self::PARTICIPATE_OFF;
        }
        if ($step === self::INITIATE && $actor['auto_actions'] !== true) {
            return self::AUTO_ACTIONS_OFF;
        }
        if ($step === self::INITIATE && !$flags[self::INITIATE]) {
            return self::INITIATE_OFF;
        }
        if ($step === self::LETHAL && !$flags[self::LETHAL]) {
            return self::LETHAL_OFF;
        }
        if ($step === self::LOOT && !$flags[self::LOOT]) {
            return self::LOOT_OFF;
        }
        if ($actor['dead']) {
            return self::DEAD;
        }
        if ($sawNearby && ($step === self::PARTICIPATE || $step === self::INITIATE)
            && !$this->within($gamets, $observed, self::NEARBY_WINDOW_GAMETS)
        ) {
            return self::STALE_NEARBY;
        }
        if ($step === self::INITIATE || $step === self::LETHAL) {
            if (!$actor['stats_known']) {
                return self::STATS_UNKNOWN;
            }
            if (!$this->snapshotFresh($actor, $gamets)) {
                return self::STALE_SNAPSHOT;
            }
        }
        if ($step === self::LOOT && !$this->within($gamets, $actor['inventory_gamets'], self::SNAPSHOT_WINDOW_GAMETS)) {
            return self::STALE_SNAPSHOT;
        }
        if ($this->busy($actor['encounter_state'])) {
            return self::BUSY;
        }
        if ($actor['in_party']) {
            return self::PARTY;
        }
        if ($this->scheduled($actor['schedule_phase'], $actor['schedule_pending'])) {
            return self::SCHEDULE;
        }
        if ($step === self::LETHAL && $actor['essential']) {
            return self::ESSENTIAL;
        }
        if ($step === self::LETHAL && $actor['protected']) {
            return self::PROTECTED;
        }

        return null;
    }

    /** @param array<string, mixed> $actor */
    private function snapshotFresh(array $actor, int $gamets): bool
    {
        foreach (['inventory_gamets', 'equipment_gamets', 'stats_gamets'] as $field) {
            if (!$this->within($gamets, $actor[$field], self::SNAPSHOT_WINDOW_GAMETS)) {
                return false;
            }
        }

        return true;
    }

    private function within(int $gamets, int $sample, int $windowGamets): bool
    {
        return $sample > 0 && $sample <= $gamets && ($gamets - $sample) <= $windowGamets;
    }

    private function busy(mixed $state): bool
    {
        return is_string($state) && in_array($state, self::BUSY_STATES, true);
    }

    private function scheduled(mixed $phase, mixed $pending): bool
    {
        return (is_string($phase) && in_array($phase, self::SCHEDULE_PHASES, true))
            || (is_string($pending) && in_array($pending, self::SCHEDULE_PENDING, true));
    }

    /** @return array{admitted: bool, step: string, reason: string, subject: ?string, queued: false, executed: false} */
    private function decision(string $step, bool $admitted, string $reason, ?string $subject): array
    {
        return [
            'admitted' => $admitted,
            'step' => $step,
            'reason' => $reason,
            'subject' => $subject,
            'queued' => false,
            'executed' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function actor(mixed $actor, string $label): array
    {
        if (!is_array($actor)) {
            throw new InvalidArgumentException("Encounter {$label} must be an object.");
        }
        $this->requireKeys($actor, self::ACTOR_KEYS);
        if (!is_string($actor['name']) || trim($actor['name']) === '' || strlen($actor['name']) > 200) {
            throw new InvalidArgumentException("Encounter {$label} needs a name.");
        }
        if ($actor['metadata'] !== null && !is_array($actor['metadata'])) {
            throw new InvalidArgumentException("Encounter {$label} metadata must be an array or null.");
        }
        foreach (['bgl_enabled', 'auto_actions', 'dead', 'essential', 'protected', 'stats_known', 'in_party'] as $flag) {
            if (!is_bool($actor[$flag])) {
                throw new InvalidArgumentException("Encounter {$label} {$flag} must be a boolean.");
            }
        }
        foreach (['encounter_state', 'schedule_phase', 'schedule_pending'] as $field) {
            if ($actor[$field] !== null && !is_string($actor[$field])) {
                throw new InvalidArgumentException("Encounter {$label} {$field} must be text or null.");
            }
        }
        foreach (['inventory_gamets', 'equipment_gamets', 'stats_gamets'] as $field) {
            $actor[$field] = $this->gamets($actor[$field], "{$label}.{$field}");
        }
        $formId = $actor['npc_form_id'];
        if ($formId !== null && (!is_string($formId) || preg_match(self::FORM_ID_PATTERN, strtoupper($formId)) !== 1)) {
            $formId = null;
        } elseif (is_string($formId)) {
            $formId = '0x' . strtoupper(substr($formId, 2));
        }
        $actor['npc_form_id'] = $formId;
        $actor['name'] = trim($actor['name']);
        $actor['metadata'] ??= [];

        return $actor;
    }

    private function scopeId(mixed $value, string $field): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 128) {
            throw new InvalidArgumentException("Encounter {$field} must be a non-empty scoped ID.");
        }

        return $value;
    }

    private function gamets(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException("Encounter {$field} must be a non-negative integer.");
        }

        return $value;
    }

    private function playerName(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 200) {
            throw new InvalidArgumentException('Encounter player_name must be text.');
        }

        return trim($value);
    }

    /**
     * @param array<mixed> $input
     * @param list<string> $keys
     */
    private function requireKeys(array $input, array $keys): void
    {
        $sent = array_map('strval', array_keys($input));
        sort($sent);
        $expected = $keys;
        sort($expected);
        if ($sent !== $expected) {
            throw new InvalidArgumentException('Unexpected encounter admission fields.');
        }
    }
}
