<?php

// Read the local web registration and send bounded requests to Core.

declare(strict_types=1);

namespace Synth\Managers\AssistantManager;

use RuntimeException;

final class CoreClient {
    private const TOKEN = '/etc/dwemerdistro/assistant-clients/synth.token';

    /** Accept only the dedicated root-provisioned web identity. */
    public static function token(): string {
        $stat = @lstat(self::TOKEN);
        if (!$stat || $stat['uid'] !== 0 || ($stat['mode'] & 0177777) !== 0100640) {
            throw new RuntimeException();
        }
        $token = @file_get_contents(self::TOKEN, false, null, 0, 44);
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) {
            throw new RuntimeException();
        }
        return $token;
    }

    /** Keep the bearer on Core's loopback listener, even with a proxy environment or redirect. */
    public static function request(#[\SensitiveParameter] string $token, string $path, ?array $body = null): array {
        $curl = curl_init('http://127.0.0.1:18423/v1/' . $path);
        $reply = '';
        $options = [
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 4000,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$reply): int {
                if (strlen($reply) + strlen($chunk) > 1048576) {
                    return 0;
                }
                $reply .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode((object) $body, JSON_THROW_ON_ERROR);
        }
        if (!curl_setopt_array($curl, $options) || !curl_exec($curl) || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
            throw new RuntimeException();
        }
        return json_decode($reply, true, 16, JSON_THROW_ON_ERROR);
    }
}
