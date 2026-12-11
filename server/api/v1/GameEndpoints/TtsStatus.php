<?php

namespace Synth\Api\V1\GameEndpoints;

use Synth\Managers\TtsStudio\TtsStatusRead;

// GET /tts_status.php?cache_key=: the delivery state of one NPC line's speech (synth.tts_status.v1); also the cache-key
// form of GET /api/v1/messages/<id>. Moved from the root script unchanged (coercive typing, as it ran there).
final class TtsStatus
{
    public static function serve(string $root, string $cacheKey): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        $status = TtsStatusRead::initial($root, $cacheKey);
        if (($status['status'] ?? '') === 'invalid') {
            http_response_code(400);
        }
        $status = TtsStatusRead::verified($root, $status);

        echo json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    }
}
