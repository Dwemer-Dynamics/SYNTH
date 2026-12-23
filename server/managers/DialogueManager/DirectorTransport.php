<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Closure;
use Doctrine\ORM\EntityManager;
use Synth\Core\Entities\System\DirectorSceneRecord;

// Unregistered. The HTTP owner must supply original header pairs and a bounded-time body stream.
final class DirectorTransport
{
    public static function receive(string $method, string $target, #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] $stream, #[\SensitiveParameter] array $settings, ?Closure $recognize = null): ?string
    {
        if ($method !== 'POST' || !is_resource($stream) || get_resource_type($stream) !== 'stream') return null;
        $probe = $target === '/api/v1/director/scene/probe';
        if (!$probe && $target !== '/api/v1/director/scene/submit') return null;
        $fields = [];
        foreach ($headers as $pair) {
            if (!is_array($pair) || array_keys($pair) !== [0, 1] || !is_string($pair[0]) || !is_string($pair[1])
                || !preg_match('/^[A-Za-z0-9-]+$/D', $pair[0]) || preg_match('/[\x00-\x1f\x7f]/', $pair[1])) return null;
            $name = strtolower($pair[0]);
            if (isset($fields[$name]) || in_array($name, ['transfer-encoding', 'content-encoding'], true)) return null;
            $fields[$name] = $pair[1];
        }
        $binding = $fields['x-synth-binding'] ?? '';
        $length = $fields['content-length'] ?? '';
        $mime = $fields['content-type'] ?? '';
        $binary = !$probe && $mime === 'application/octet-stream';
        if (!preg_match('/^[a-f0-9]{64}$/D', $binding) || !preg_match('/^[1-9][0-9]{0,7}$/D', $length)
            || ($binary ? !$recognize : $mime !== 'application/json')) return null;

        try {
            $limit = $probe ? 768 : SYNTH_PROTOCOL_MAX_JSON_BYTES + ($binary ? 1 + SYNTH_MEDIA_MAX_BYTES : 0);
            if ((int) $length > $limit) return null;
            $raw = stream_get_contents($stream, (int) $length + 1);
            if (!is_string($raw) || strlen($raw) !== (int) $length || !feof($stream)
                || (stream_get_meta_data($stream)['timed_out'] ?? false)) return null;

            return DirectorSceneRecord::withDedicatedSession(static function (EntityManager $em) use (
                $probe, $raw, $binding, $binary, $settings, $recognize
            ): ?string {
                if ($probe) return DirectorSceneProbe::answer($em, $raw, $binding);
                $result = $binary
                    ? DirectorAdmission::audio($em, $raw, $binding, $settings, $recognize)
                    : DirectorAdmission::admit($em, $raw, $binding, $settings);
                if ($result === null) return null;
                return json_encode(['schema' => 'synth.director.scene.admission.v1',
                    'scene_id' => $result['scene_id'], 'replay' => $result['replay']], JSON_THROW_ON_ERROR);
            });
        } catch (\Throwable) {
            // An uncertain commit is terminal for automatic processing.
            return null;
        }
    }
}
