<?php

// Session audience preference (normal/everyone) and the global gate that orders it against mode writes.
// Every function runs inside a caller-owned READ COMMITTED transaction on one raw connection; nothing here
// connects, reconnects, begins, commits or rolls back. A failed statement aborts the caller's transaction.
//
// Lock order: audience gate, then the session advisory lock (hashtext(session_id)), then runtime_sessions
// rows. Everyone admission and audience reads/writes take the gate shared; global mode writers take it
// exclusive, so a mode change and its audience reset are never interleaved with an Everyone admission.

require_once __DIR__.'/synth_control.php';

// Two-key advisory space, distinct from the single bigint key used by session claim locks.
const SYNTH_AUDIENCE_GATE_NAMESPACE = 1398361684;
const SYNTH_AUDIENCE_GATE_KEY = 1;
const SYNTH_AUDIENCE_MODES = ['STANDARD', 'SHOUT'];

// Re-entrant within one transaction. Refuses a shared-to-exclusive upgrade and refuses to take the gate
// after any other advisory lock (such as the session claim lock), because either could deadlock.
function synth_audience_lock_gate(\PgSql\Connection $connection, bool $exclusive): void
{
    $keys = [SYNTH_AUDIENCE_GATE_NAMESPACE, SYNTH_AUDIENCE_GATE_KEY];
    $held = \Synth\Core\DbManager\Dao\AudienceControlDao::heldLocks($connection, $keys);
    if ($held['gate'] === 't') {
        if ($exclusive && $held['exclusive'] !== 't') throw new LogicException('audience_gate_upgrade_refused');
        return;
    }
    if ($held['other'] === 't') throw new LogicException('audience_gate_lock_order');
    \Synth\Core\DbManager\Dao\AudienceControlDao::lockGate($connection, $keys, $exclusive);
}

// Locks and returns the exact active, Everyone-capable session generation with the current mode verdict.
// A claim already holds this row lock; other callers hold it only for their short transaction.
function synth_audience_locked_session(\PgSql\Connection $connection, string $sessionId, int $generation): array
{
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $sessionId) !== 1 || $generation < 1) {
        throw new DomainException('invalid_audience_session');
    }
    synth_audience_lock_gate($connection, false);
    $row = \Synth\Core\DbManager\Dao\AudienceControlDao::lockedSession($connection, $sessionId);
    if (!$row || $row['state'] !== 'active') throw new DomainException('runtime_not_initialized');
    if (intval($row['active_generation']) !== $generation) throw new DomainException('stale_generation');
    // Only the capabilities stored by init count; the request's own list is not trusted here.
    if ($row['capable'] !== 't') throw new DomainException('audience_capability_required');
    // A missing mode row is the existing STANDARD default; an unrecognised stored value is refused.
    $mode = $row['mode'] ?? 'STANDARD';
    return [
        'intent' => strval($row['audience_intent']),
        'reset_epoch' => intval($row['audience_reset_epoch']),
        'mode_allows_everyone' => in_array($mode, SYNTH_AUDIENCE_MODES, true),
    ];
}

// Structured status control_audience for one exact session generation.
function synth_audience_read(\PgSql\Connection $connection, string $sessionId, int $generation): array
{
    $audience = synth_audience_locked_session($connection, $sessionId, $generation);
    return ['intent' => $audience['intent'], 'reset_epoch' => $audience['reset_epoch']];
}

// Ordinary preference edit (control or dashboard). It never bumps the reset epoch. Returning to normal is
// always allowed; choosing everyone requires a mode that can broadcast.
function synth_audience_set(\PgSql\Connection $connection, string $sessionId, int $generation, string $intent): array
{
    if (!in_array($intent, ['normal', 'everyone'], true)) throw new DomainException('invalid_audience');
    $audience = synth_audience_locked_session($connection, $sessionId, $generation);
    if ($intent === 'everyone' && !$audience['mode_allows_everyone']) throw new DomainException('audience_mode_incompatible');
    if ($audience['intent'] !== $intent) {
        if (\Synth\Core\DbManager\Dao\AudienceControlDao::setIntent($connection, $sessionId, $generation, $intent) !== 1) throw new RuntimeException('audience_write_failed');
    }
    return ['intent' => $intent, 'reset_epoch' => $audience['reset_epoch']];
}

// First canonical claim of an Everyone input only. Replays never reach this check, so a later reset cannot
// revoke an admitted turn. There is no directed fallback: any mismatch refuses the request.
function synth_audience_assert_everyone(\PgSql\Connection $connection, string $sessionId, int $generation, int $acknowledgedEpoch): void
{
    if ($acknowledgedEpoch < 0) throw new DomainException('invalid_audience_epoch');
    $audience = synth_audience_locked_session($connection, $sessionId, $generation);
    if (!$audience['mode_allows_everyone']) throw new DomainException('audience_mode_incompatible');
    // Intentionally no audience_intent check: an acknowledged Everyone stays in force until the game
    // refreshes, so a pending dashboard edit to normal must not revoke it. Only a forced reset (epoch) does.
    if ($audience['reset_epoch'] !== $acknowledgedEpoch) throw new DomainException('audience_epoch_stale');
}

// The single global mode writer. An incompatible mode resets every active session to normal and advances
// its epoch in the same transaction; STANDARD and SHOUT keep preferences. Returns the reset session count.
function synth_audience_set_global_mode(\PgSql\Connection $connection, string $mode): int
{
    if (!synth_control_valid_change('mode', $mode)) throw new DomainException('invalid_control');
    synth_audience_lock_gate($connection, true);
    \Synth\Core\DbManager\Dao\AudienceControlDao::storeMode($connection, $mode);
    if (in_array($mode, SYNTH_AUDIENCE_MODES, true)) return 0;
    return \Synth\Core\DbManager\Dao\AudienceControlDao::resetActiveSessions($connection);
}
