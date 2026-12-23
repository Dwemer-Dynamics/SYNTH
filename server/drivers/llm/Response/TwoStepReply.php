<?php

declare(strict_types=1);

namespace Synth\Drivers\Llm\Response;

/** Fast dialogue calls must retain the provider's finish evidence until the formatter is checked. */
final class TwoStepReply
{
    // Preserve the fast_request text contract, and prepare the normal process() reader only for a valid formatter.
    public static function decode(string $body, array $headers, string $stage, string $reader, mixed &$handler): ?array
    {
        $status = 0;
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/i', $header, $match)) $status = (int) $match[1];
        }
        if ($status === 401 || $status === 403) throw new \DomainException('provider_access_denied');
        if ($status < 200 || $status >= 300) return null;

        $body = trim($body, " \t\r\n");
        $streaming = !str_starts_with($body, '{');
        $stream = fopen('php://memory', 'w+');
        if (!$stream || fwrite($stream, $body) !== strlen($body) || !rewind($stream)) return null;
        $parser = new JsonReplyStream();
        $text = '';
        $finish = null;
        $usage = null;
        try {
            do {
                $line = $streaming ? fgets($stream) : stream_get_contents($stream);
                if ($streaming && $line !== false && trim($line) !== ''
                    && !preg_match('/^\s*(?:data|event|id|retry)?:/', $line)) return null;
                $event = $parser->event($stream, $line, $streaming);
                if ($event === false) return null;
                if ($event === null) continue;
                if (isset($event['usage']['error'])) return null;
                $usage = $event['usage'] ?? $usage;
                if ($event['choices'] === []) continue;
                $choice = $event['choices'][0];
                $finish = $choice['finish_reason'] ?? null;
                $part = $streaming ? ($choice['delta'] ?? []) : ($choice['message'] ?? []);
                if (isset($choice[$streaming ? 'message' : 'delta']) || !empty($part['refusal'])
                    || !empty($part['tool_calls']) || !empty($part['function_call'])) return null;
                $content = $part['content'] ?? '';
                if (is_array($content) && array_is_list($content)) {
                    foreach ($content as $partText) {
                        $segment = is_array($partText) ? ($partText['text'] ?? null) : $partText;
                        if (!is_string($segment)) return null;
                        $text .= $segment;
                    }
                    continue;
                }
                if (!is_string($content)) return null;
                $text .= $content;
            } while ($streaming && !feof($stream));
        } finally {
            fclose($stream);
        }

        // A delimiter, clean EOF or valid-looking JSON alone cannot certify either step.
        if ($finish !== 'stop' || trim($text) === '' || str_contains($text, "\0")) return null;
        if ($stage === 'formatter') {
            $line = self::formatterFrame($text, $finish, $reader);
            if ($line === null) return null;
            $handler = fopen('php://memory', 'w+');
            if (!$handler || fwrite($handler, $line) !== strlen($line) || !rewind($handler)) return null;
        }

        if (!$streaming) {
            $event['choices'][0]['message']['content'] = $text;
            return $event;
        }
        $choice = ['index' => 0, 'finish_reason' => $finish, 'message' => ['role' => 'assistant', 'content' => $text]];
        return ['choices' => [$choice], 'usage' => $usage];
    }

    /**
     * Parses a two-step action resolution JSON reply strictly, accepting a single nested attack target
     * {"action":"attack","arguments":{"target":"..."}} while rejecting conflicting targets and duplicate keys.
     *
     * @param list<string> $allowedActions Action names accepted when non-empty (case-insensitive).
     * @return array<string, mixed>|null
     */
    public static function parseActionReply(string $text, array $allowedActions = []): ?array
    {
        $reply = JsonReplyStream::completeReply($text);
        if ($reply === null || !is_string($reply['action'] ?? null) || trim($reply['action']) === '') {
            return null;
        }
        if ($allowedActions !== []) {
            $matched = false;
            foreach ($allowedActions as $allowed) {
                if (strcasecmp($reply['action'], $allowed) === 0) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return null;
            }
        }
        if (strcasecmp(trim($reply['action']), 'attack') === 0) {
            if (!is_string($reply['target'] ?? null) || trim($reply['target']) === '') {
                return null;
            }
            $extraKeys = array_diff(array_keys($reply), ['action', 'target']);
            if ($extraKeys !== []) {
                return null;
            }
        }

        return $reply;
    }

    // The configured reader may expect a different wire format from the fast request.
    private static function formatterFrame(string $text, string $finish, string $reader): ?string
    {
        $reply = JsonReplyStream::completeReply($text);
        if ($reply === null) return null;
        $prefix = '';
        if (array_key_exists('message', $reply) && CumulativeMessage::takeDelta($reply, $prefix) === null) return null;
        $json = json_encode($reply, JSON_THROW_ON_ERROR);
        $frame = $reader === 'token' ? ['token' => $json, 'finish_reason' => $finish] : ['choices' => [[
            'index' => 0, 'finish_reason' => $finish, $reader => ['role' => 'assistant', 'content' => $json],
        ]]];
        return ($reader === 'message' ? '' : 'data: ') . json_encode($frame, JSON_THROW_ON_ERROR);
    }
}
