<?php

/**
 * One terminal outcome per action, for the NPC's next turn (<action_outcomes>) and for cooldowns.
 *
 * A receipt is {outcome, reason}. Outcomes and reasons are chevo's (#728), so a later port can share the prompt text:
 * - applied: the game carried it out (command_run for a player-confirmed action, after the player chose Yes);
 * - cancelled: the player declined or moved on (player_cancel, new_line, push_to_talk, interrupted, expired, replaced);
 * - refused: the game or the server would not run it (binding_mismatch, superseded, command_refused,
 *   confirm_unavailable, and SYNTH's cooldown);
 * - expired, failed: no answer in time, or the game tried and failed;
 * - unknown: stored but never shown.
 *
 * Where a receipt comes from:
 * - fromResult(): the game's synth.action.result.* for an action it was sent. A player-confirmed action
 *   (ActionDeclaration::CONFIRM_PLAYER) must carry an explicit receipt, and succeeded counts only with
 *   {applied, command_run}; anything else is refused/binding_mismatch, so a confirm action is never taken as run
 *   without the player's Yes.
 * - refusal(): the server's refusal of an action it never sent (ActionResolver::admit()).
 *
 * The game's own detail text is never stored or shown: only the closed codes.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use InvalidArgumentException;

final class ActionReceipt
{
    public const OUTCOMES = ['applied', 'refused', 'cancelled', 'expired', 'failed', 'unknown'];

    /** The reasons each outcome may carry. An outcome may also carry no reason, except where noted in fromResult(). */
    public const REASONS = [
        'applied' => ['command_run', 'went_through'],
        'cancelled' => ['player_cancel', 'new_line', 'push_to_talk', 'interrupted', 'expired', 'replaced'],
        'refused' => [
            'binding_mismatch', 'superseded', 'command_refused', 'confirm_unavailable', 'cooldown',
            'entrance_unavailable', 'no_free_slot', 'out_of_reach', 'actors_unavailable', 'helper_unavailable',
            'item_missing',
        ],
        'expired' => ['expired'],
        'failed' => [],
        'unknown' => [],
    ];

    /** The receipt a player-confirmed action needs before it counts as run. */
    public const CONFIRMED = ['outcome' => 'applied', 'reason' => 'command_run'];

    /** synth.action.result.* status => outcome, for results that carry no receipt of their own. */
    private const STATUS_OUTCOMES = [
        'succeeded' => 'applied',
        'rejected' => 'refused',
        'unavailable' => 'refused',
        'unsupported_without_esp' => 'refused',
        'unsupported_runtime' => 'refused',
        'timed_out' => 'expired',
        'cancelled' => 'cancelled',
        'failed' => 'failed',
    ];

    /**
     * Checks a wire receipt {outcome, reason} and returns it normalised; throws on anything outside the vocabulary.
     *
     * @return array{outcome: string, reason: ?string}
     * @throws InvalidArgumentException
     */
    public static function validate(mixed $receipt): array
    {
        if (!is_array($receipt) || array_diff(array_keys($receipt), ['outcome', 'reason']) !== []) {
            throw new InvalidArgumentException('An action receipt is an object with outcome and an optional reason.');
        }
        $outcome = $receipt['outcome'] ?? null;
        $reason = $receipt['reason'] ?? null;
        if (!is_string($outcome) || !in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException('Unknown action receipt outcome.');
        }
        if ($reason !== null && (!is_string($reason) || !in_array($reason, self::REASONS[$outcome], true))) {
            throw new InvalidArgumentException("Reason not allowed for outcome {$outcome}.");
        }

        return ['outcome' => $outcome, 'reason' => $reason];
    }

    /**
     * The receipt of a terminal action result the game sent.
     *
     * @param array<string, mixed> $result The payload.result of an action_result event.
     * @return array{outcome: string, reason: ?string}
     */
    public static function fromResult(ActionDeclaration $declaration, array $result): array
    {
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        $explicit = null;
        if (array_key_exists('receipt', $result)) {
            try {
                $explicit = self::validate($result['receipt']);
            } catch (InvalidArgumentException) {
                return ['outcome' => 'refused', 'reason' => 'binding_mismatch'];
            }
        }
        if ($declaration->needsPlayerConfirm()) {
            // No Yes from the player, no run: only an explicit {applied, command_run} beside succeeded counts.
            if ($explicit === null) {
                return ['outcome' => 'refused', 'reason' => 'binding_mismatch'];
            }
            if (($status === 'succeeded') !== ($explicit === self::CONFIRMED)) {
                return ['outcome' => 'refused', 'reason' => 'binding_mismatch'];
            }

            return $explicit;
        }
        $fromStatus = self::STATUS_OUTCOMES[$status] ?? 'unknown';
        if ($explicit !== null && $explicit['outcome'] === $fromStatus) {
            return $explicit;
        }
        if ($explicit !== null) {
            // A receipt that contradicts the status is not believed; the status alone decides.
            return ['outcome' => $fromStatus, 'reason' => null];
        }

        return ['outcome' => $fromStatus, 'reason' => $fromStatus === 'expired' ? 'expired' : null];
    }

    /** True when the receipt lets a player-confirmed action run (or stand as run). */
    public static function confirms(array $receipt): bool
    {
        return ($receipt['outcome'] ?? null) === self::CONFIRMED['outcome'] && ($receipt['reason'] ?? null) === self::CONFIRMED['reason'];
    }

    /**
     * Checks whether a published action payload matches a declared receipt shape (such as GoThroughAction).
     *
     * @param array<string, mixed> $payload ['action' => string, 'fields' => array<string, mixed>]
     */
    public static function covers(array $payload): bool
    {
        $action = is_string($payload['action'] ?? null) ? $payload['action'] : '';
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        if ($action === GoThroughAction::ACTION || $action === GoThroughAction::CODE) {
            return GoThroughAction::coversReceipt($fields, $action);
        }

        return false;
    }

    /**
     * The receipt row of an action the server refused before sending it.
     *
     * The ID is derived from the request, actor, action and reason, so the same refusal in the same request is one row.
     *
     * @param array{request_id: string, session_id: string, generation: int} $scope
     * @return array<string, mixed>
     */
    public static function refusal(array $scope, string $actorName, ?string $actorFormId, string $code, string $reason, int $gameSeconds): array
    {
        return [
            'action_id' => 'refused:' . substr(hash('sha256', implode('|', [$scope['session_id'], $scope['generation'],
                $scope['request_id'], strtolower($actorName), $code, $reason])), 0, 32),
            'origin_request_id' => $scope['request_id'],
            'session_id' => $scope['session_id'],
            'generation' => $scope['generation'],
            'actor_name' => $actorName,
            'actor_form_id' => $actorFormId,
            'action' => $code,
            'outcome' => 'refused',
            'reason' => $reason,
            'game_seconds' => max(0, $gameSeconds),
        ];
    }

    /**
     * Stores a receipt row; false when the action already has one or the store is unavailable. Never throws: a lost
     * receipt only hides one line from the next prompt.
     *
     * @param array<string, mixed> $row
     */
    public static function record(?object $db, array $row): bool
    {
        try {
            $actor = trim((string) ($row['actor_name'] ?? ''));
            if ($actor === '' || strlen($actor) > 128) {
                return false;
            }
            $row['actor_name'] = $actor;
            self::validate(['outcome' => $row['outcome'] ?? null, 'reason' => $row['reason'] ?? null]);

            $recorded = \Synth\Core\DbManager\Dao\ActionReceiptDao::current($db)->record($row);
            if ($recorded && ($row['outcome'] ?? null) !== 'applied') {
                // Remove reply_action from line-by-line history when the game did not apply the action.
                try {
                    \Synth\Managers\ContextManager\TurnHistory::dropReplyAction(
                        $db,
                        (string) ($row['origin_request_id'] ?? ''),
                        is_string($row['action_id'] ?? null) ? $row['action_id'] : null
                    );
                } catch (\Throwable $dropException) {
                    if (class_exists(\Synth\Lib\Logger::class)) {
                        \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'ActionReceipt', 'Removing reply_action from history failed (' . $dropException::class . ').');
                    }
                }
            }

            return $recorded;
        } catch (\Throwable $exception) {
            if (class_exists(\Synth\Lib\Logger::class)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'ActionReceipt', 'An action receipt was not stored (' . $exception::class . ').');
            }

            return false;
        }
    }
}
