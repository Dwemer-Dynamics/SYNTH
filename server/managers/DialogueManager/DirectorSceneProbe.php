<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Doctrine\ORM\EntityManager;
use Synth\Core\Entities\System\SpectatorPolicy;

// Unregistered POST /api/v1/director/scene/probe. A proof confirms negotiation only, never admission.
final class DirectorSceneProbe
{
    // The adapter must bound the raw read, accept only one X-SYNTH-Binding and return these exact bytes.
    public static function answer(EntityManager $em, string $raw, #[\SensitiveParameter] string $binding): ?string
    {
        if (strlen($raw) > 768 || !preg_match('/^[a-f0-9]{64}$/D', $binding)) return null;
        try {
            $p = json_decode($raw, true, 3, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($p) || array_keys($p) !== ['schema', 'session_id', 'generation', 'runtime_variant',
            'epoch', 'revision', 'request_sha256', 'nonce']
            || $p['schema'] !== 'synth.director.scene.probe.v1'
            || !is_int($p['generation']) || $p['generation'] < 1 || $p['generation'] > 9007199254740991
            || !in_array($p['runtime_variant'], ['flat', 'vr'], true)
            || !is_string($p['session_id']) || !\synth_protocol_valid_id($p['session_id'])
            || !is_string($p['epoch']) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $p['epoch'])
            || !is_string($p['revision']) || !preg_match('/^(?:[1-9][0-9]{0,16})?[13579]$/D', $p['revision'])
            || !is_string($p['request_sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $p['request_sha256'])
            || !is_string($p['nonce']) || !preg_match('/^[a-f0-9]{32}$/D', $p['nonce'])
            || json_encode($p, JSON_THROW_ON_ERROR) !== $raw) return null;

        $caps = SpectatorPolicy::directorManifest($em, $p, $binding);
        if (!$caps || !array_is_list($caps) || count($caps) > 128
            || count(array_filter($caps, 'is_string')) !== count($caps)
            || count(array_unique($caps)) !== count($caps) || in_array(DirectorCast::REQUIRED[0], $caps, true)
            || array_diff(array_slice(DirectorCast::REQUIRED, 1), $caps)) return null;
        $p['schema'] = 'synth.director.scene.proof.v1';
        $p['supported'] = true;
        return json_encode($p, JSON_THROW_ON_ERROR);
    }
}
