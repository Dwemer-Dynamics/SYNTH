<?php

// RpcLoopback: the server's side of the notify-server's loopback listener for game RPC. One short request per call, to the
// loopback address only; a down channel is a quiet `null`, never an exception, so callers degrade to "no game reachable".

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

use Closure;
use Synth\Managers\Notification\NotifyConfig;

/** Posts JSON to /rpc/* on the notify-server's publish port. */
final class RpcLoopback
{
    private const CONNECT_SECONDS = 0.15;

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}|null null when the channel is not running or did not answer in time
     */
    public static function post(string $path, array $body, float $readSeconds = 1.0, ?float $deadline = null): ?array
    {
        return self::startPost($path, $body, $readSeconds, $deadline)();
    }

    /**
     * Send now and collect once. The socket belongs to the returned closure, so abandoning a turn also releases it.
     * Connection, write and collection all respect the optional absolute dialogue deadline.
     *
     * @return Closure(): ?array
     */
    public static function startPost(string $path, array $body, float $readSeconds, ?float $deadline): Closure
    {
        $failed = static fn (): ?array => null;
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        $request = 'POST '.$path." HTTP/1.1\r\nHost: ".NotifyConfig::INTERNAL_HOST."\r\nContent-Type: application/json\r\nContent-Length: "
            .strlen($json)."\r\nConnection: close\r\n\r\n".$json;
        $connect = min(self::CONNECT_SECONDS, ($deadline ?? INF) - microtime(true));
        if ($connect <= 0 || ($deadline !== null && !is_finite($deadline))) {
            return $failed;
        }
        $socket = @stream_socket_client(NotifyConfig::internalAddress(), $errorNumber, $errorMessage, $connect);
        if (!is_resource($socket)) {
            return $failed;
        }
        // Other callers (workers, session registration) keep their synchronous socket timeout.
        if ($deadline === null) {
            stream_set_timeout($socket, (int) ceil($readSeconds));
        }
        if (($deadline !== null && !self::setTimeout($socket, $deadline)) || @fwrite($socket, $request) !== strlen($request)) {
            fclose($socket);
            return $failed;
        }

        $until = min($deadline ?? INF, microtime(true) + $readSeconds);

        $questRead = $path === '/rpc/call' && ($body['method'] ?? null) === GameRpcMethods::QUESTS_ACTIVE;

        return static function () use ($socket, $until, $deadline, $questRead): ?array {
            if (!is_resource($socket)) {
                return null;
            }
            try {
                $reply = '';
                while (!feof($socket) && microtime(true) < $until && strlen($reply) < 65536) {
                    if ($deadline !== null && !self::setTimeout($socket, $until)) {
                        return null;
                    }
                    $chunk = @fread($socket, 8192);
                    if (!is_string($chunk) || $chunk === '') {
                        break;
                    }
                    $reply .= $chunk;
                }

                if ($deadline !== null && (!feof($socket) || microtime(true) >= $until)) {
                    return null;
                }

                $result = self::decode($reply, $questRead);

                return $deadline !== null && microtime(true) >= $until ? null : $result;
            } finally {
                fclose($socket);
            }
        };
    }

    /** Recompute the remaining time for each blocking operation, including partial replies. */
    private static function setTimeout($socket, float $until): bool
    {
        $us = (int) floor(($until - microtime(true)) * 1_000_000);

        return $us > 0 && stream_set_timeout($socket, intdiv($us, 1_000_000), $us % 1_000_000);
    }

    /** Decode only the loopback server's HTTP response. */
    private static function decode(string $reply, bool $questRead): ?array
    {
        if (preg_match('#^HTTP/1\.1 ([0-9]{3}) #', $reply, $status) !== 1) {
            return null;
        }
        $end = strpos($reply, "\r\n\r\n");
        if ($end === false) {
            return null;
        }
        $body = substr($reply, $end + 4);
        // The bridge uses a fixed-length or close-delimited body, never chunked encoding.
        $hasLength = false;
        foreach (explode("\r\n", substr($reply, 0, $end)) as $header) {
            [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
            $name = strtolower(trim($name));
            if ($name === 'transfer-encoding') {
                return null;
            }
            if ($name === 'content-length') {
                $length = trim($value, " \t");
                if ($hasLength || preg_match('/^[0-9]+$/D', $length) !== 1 || (int) $length !== strlen($body)) {
                    return null;
                }
                $hasLength = true;
            }
        }
        $quests = $questRead ? (json_decode($body)->result->quests ?? null) : null;
        $decoded = json_decode($body, true);

        // Associative decoding turns a numeric-keyed JSON object into a list. Never count it as a binding list.
        if (isset($decoded['sessions']) && !is_array(json_decode($body)->sessions ?? null)) {
            return null;
        }

        // Preserve the legacy associative rows for journal readers. Only confirmation rejects a non-list wire shape.
        if ($questRead && is_array($decoded['result'] ?? null)) {
            if (isset($decoded['result']['dialogue']) && !is_array(json_decode($body)->result->dialogue->options ?? null)) {
                return null;
            }
            if (!is_array($quests)) {
                $decoded['result']['invalid_quest_lists'] = true;
            } else {
                foreach ($quests as $quest) {
                    if (!is_object($quest) || !is_array($quest->objectives ?? null)) {
                        $decoded['result']['invalid_quest_lists'] = true;
                        break;
                    }
                }
            }
        }

        return ['status' => (int) $status[1], 'body' => is_array($decoded) ? $decoded : []];
    }

    /** Whether a plugin RPC connection is bound to the session right now. */
    public static function isConnected(string $sessionId, ?float $deadline = null): bool
    {
        $reply = self::post('/rpc/status', ['session_id' => $sessionId], 1.0, $deadline);

        return $reply !== null && $reply['status'] === 200 && ($reply['body']['connected'] ?? false) === true;
    }

    /**
     * The sessions whose game is bound to the channel right now; [] when the channel is not running.
     *
     * @return list<string>
     */
    public static function boundSessions(): array
    {
        $reply = self::post('/rpc/sessions', []);
        if ($reply === null || $reply['status'] !== 200 || !is_array($reply['body']['sessions'] ?? null)) {
            return [];
        }

        return array_values(array_filter($reply['body']['sessions'], static fn ($id): bool => is_string($id) && $id !== ''));
    }

    /** Compare the full binding list. Filtering malformed entries could hide an ambiguous owner. */
    public static function isOnlyBoundSession(string $sessionId, float $deadline): bool
    {
        $reply = self::post('/rpc/sessions', [], 1.0, $deadline);

        return $sessionId !== '' && ($reply['status'] ?? null) === 200 && ($reply['body']['sessions'] ?? null) === [$sessionId];
    }

    /** Whether the channel answers on its loopback listener: the health check of `bin/notify-server.php --check`. */
    public static function isRunning(): bool
    {
        $reply = self::post('/rpc/status', ['session_id' => 'health'], 1.0);

        return $reply !== null && $reply['status'] === 200;
    }

    /** Mints a token for a session, registers it with the channel and returns it; null when the channel is not running or refused. */
    public static function mintSessionToken(string $sessionId): ?string
    {
        $token = bin2hex(random_bytes(32));
        $reply = self::post('/rpc/session', ['session_id' => $sessionId, 'token' => $token]);

        return $reply !== null && $reply['status'] === 204 ? $token : null;
    }
}
