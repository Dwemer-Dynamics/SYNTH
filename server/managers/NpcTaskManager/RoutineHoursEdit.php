<?php

/** Review and confirmation for one daily window. */

declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

final class RoutineHoursEdit {
    /** Trusted dependencies only. The system entity supplies the transaction, never request data. */
    public function __construct(private readonly \Closure $store, private readonly \Closure $verifyLoad) {
    }

    /** Preview the proposed hours against the current load without saving. */
    public function review(int $id, array $hours): ?array {
        return ($this->store)($id, $hours, RoutineHoursProposal::review(...), $this->verifyLoad, null);
    }

    /** False means refused. On an exception refresh before retrying, since commit may be uncertain. */
    public function confirm(int $id, array $hours, array $decision): bool {
        if (count($decision) !== 2 || ($decision['confirm'] ?? null) !== 'EDIT_ROUTINE_HOURS'
            || !is_string($decision['expected'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $decision['expected'])) {
            return false;
        }

        return ($this->store)($id, $hours, RoutineHoursProposal::review(...), $this->verifyLoad,
            $decision['expected']) === ['saved' => true];
    }
}
