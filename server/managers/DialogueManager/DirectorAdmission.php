<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Closure;
use Doctrine\ORM\EntityManager;
use LogicException;
use Synth\Core\Entities\System\DirectorAudioAttempt;
use Synth\Core\Entities\System\DirectorSceneRecord;

// Private boundary only. No dispatch, extension hooks or provider work inside admission.
final class DirectorAdmission
{
    private const CONTEXT_SECONDS = 120;

    // Typed requests and authenticated replay only. A fresh audio claim requires verified bytes.
    public static function admit(EntityManager $em, string $raw, #[\SensitiveParameter] string $binding,
        array $settings): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $binding)) return null;
        $input = DirectorSubmission::decode($raw);
        return $input === null ? null : self::attempt($em, $input, $binding, $settings, null);
    }

    // One authenticated body contains canonical JSON, LF and the exact audio bytes. Never fetch by ID.
    public static function audio(EntityManager $em, #[\SensitiveParameter] string $frame,
        #[\SensitiveParameter] string $binding, array $settings, Closure $transcribe,
        ?string &$failure = null): ?array
    {
        $failure = 'refused';
        if (!preg_match('/^[a-f0-9]{64}$/D', $binding)
            || strlen($frame) > SYNTH_PROTOCOL_MAX_JSON_BYTES + 1 + SYNTH_MEDIA_MAX_BYTES) return null;
        $split = strpos($frame, "\n");
        if (!$split || $split > SYNTH_PROTOCOL_MAX_JSON_BYTES) return null;
        $input = DirectorSubmission::decode(substr($frame, 0, $split));
        if ($input === null || $input->event['type'] !== 'input_audio') return null;
        $event = $input->event;
        $media = $event['payload']['media'];
        if (strlen($frame) !== $split + 1 + $media['size']) return null;
        $bytes = substr($frame, $split + 1);
        if (!hash_equals($media['sha256'], hash('sha256', $bytes))) return null;
        try {
            \synth_media_validate_bytes($bytes, $media['content_type']);
        } catch (\SynthMediaException) {
            return null;
        }

        $result = DirectorSceneRecord::withAudioOwner($em, $event['session_id'], $event['request_id'],
            static function () use ($em, $input, $binding, $settings, $bytes, $media, $transcribe, &$failure): ?array {
                // Spend the request before calling out. An ambiguous outcome never grants another attempt.
                $attempt = bin2hex(random_bytes(16));
                $trial = self::attempt($em, $input, $binding, $settings, 'pending', true, $attempt);
                if ($trial === null || $trial['replay']) return $trial;
                $failure = 'pending_or_uncertain';
                $owner = $input;
                $text = $transcribe($bytes, $media['content_type'], $owner);
                return is_string($text) ? self::attempt($em, $input, $binding, $settings, $text, false, $attempt, $trial['admission']) : null;
            });
        if ($result !== null) {
            $failure = null;
        } elseif ($failure === 'refused' && DirectorAudioAttempt::audioPending(
            $em, $event, $input->digest, $input->epoch, $input->revision, hash('sha256', $binding)
        )) {
            $failure = 'pending_or_uncertain';
        }
        return $result;
    }

    private static function attempt(EntityManager $em, DirectorSubmission $input,
        #[\SensitiveParameter] string $binding, array $settings, #[\SensitiveParameter] ?string $transcript,
        bool $trial = false, ?string $attempt = null, ?array $expectedAdmission = null): ?array
    {
        $event = $input->event;
        $policy = \synth_dialogue_origin_policy($settings, 'DIRECTOR');
        // A duplicate audio request needs no second transcription.
        try {
            $text = $event['type'] === 'input_audio' && $transcript === null
                ? null : \synth_dialogue_origin_input($event, $transcript);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $owner = array_intersect_key($event, array_flip([
            'session_id', 'request_id', 'turn_id', 'generation', 'context_sequence', 'runtime_variant',
        ])) + [
            'mode' => 'DIRECTOR', 'spectator_enabled' => true, 'spectator_epoch' => $input->epoch,
            'spectator_revision' => $input->revision, 'request_sha256' => $input->digest,
            'playthrough_id' => $event['payload']['director_cast'][0]['playthrough_id'],
        ];
        $scene = hash('sha256', "director.v1\n".$input->digest);
        $db = $em->getConnection();
        DirectorSceneRecord::requireIdle($em);
        $db->beginTransaction();
        try {
            $replay = DirectorSceneRecord::claim($em, $owner, $event['type'], \synth_protocol_canonical_json($event),
                hash('sha256', $binding), json_encode($policy, JSON_THROW_ON_ERROR), $text, $trial, $attempt);
            $result = $replay === null ? null : DirectorScene::submit(
                $em, $owner, $scene, self::CONTEXT_SECONDS, $input, $binding
            );
            // A refused new claim must disappear. A stale existing journal must stay retired.
            if ($replay === null || ($result === null && !$replay)) {
                $db->rollBack();
                return null;
            }
            if ($result !== null && $result['replay'] !== $replay) {
                throw new LogicException('Director claim and journal disagree.');
            }
            // Recognition runs outside the transaction. Pin the original capture and ordered cast.
            if ($expectedAdmission !== null && ($result['admission'] ?? null) !== $expectedAdmission) {
                $db->rollBack();
                return null;
            }
            if ($trial && !$replay) $db->rollbackSavepoint('director_trial');
            $db->commit();
            if ($trial && !$replay) return $result;
            return $result === null ? null : ['scene_id' => $scene, 'replay' => $replay];
        } catch (\Throwable $error) {
            if ($db->isTransactionActive()) $db->rollBack();
            throw $error;
        }
    }
}
