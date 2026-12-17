<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use LogicException;

final class DirectorAudioAttemptDao
{
    use UsesEntityManager;

    // Lock contention alone does not authenticate a duplicate. Never disclose another owner's attempt.
    public function audioPending(array $event, string $digest, string $epoch, string $revision, string $verifier): bool
    {
        return (bool) $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_director_audio_attempt a
             JOIN public.core_runtime_session s USING (session_id)
             WHERE a.session_id = ? AND a.request_id = ? AND a.request_sha256 = ?
               AND a.state = 'pending_or_uncertain' AND s.state = 'active' AND s.spectator_verifier = ?
               AND s.active_generation = ? AND s.spectator_generation = s.active_generation
               AND s.spectator_epoch = ? AND s.spectator_applied = ? AND s.playthrough_id = ?",
            [$event['session_id'], $event['request_id'], $digest, $verifier, $event['generation'],
                $epoch, $revision, $event['payload']['director_cast'][0]['playthrough_id']]
        );
    }

    public function reserve(string $session, string $request, string $digest, string $attempt): bool
    {
        $db = $this->connection();
        if (!$db->isTransactionActive()) {
            throw new LogicException('Director audio reservation outside transaction.');
        }
        $db->executeStatement('SET LOCAL synchronous_commit = on');

        return $db->executeStatement(
            "INSERT INTO public.core_director_audio_attempt
                (session_id, request_id, request_sha256, attempt_id, state)
             VALUES (?, ?, ?, ?, 'pending_or_uncertain') ON CONFLICT DO NOTHING",
            [$session, $request, $digest, $attempt]
        ) === 1;
    }

    public function markCommitted(string $session, string $request, string $digest, string $attempt): bool
    {
        $db = $this->connection();
        if (!$db->isTransactionActive()) {
            throw new LogicException('Director audio completion outside transaction.');
        }

        return $db->executeStatement(
            "UPDATE public.core_director_audio_attempt SET state = 'committed'
             WHERE session_id = ? AND request_id = ? AND request_sha256 = ? AND attempt_id = ?
               AND state = 'pending_or_uncertain'",
            [$session, $request, $digest, $attempt]
        ) === 1;
    }
}
