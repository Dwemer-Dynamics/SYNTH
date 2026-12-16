<?php

declare(strict_types=1);

namespace Synth\Drivers\Llm\Response;

use Synth\Bootstrap;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;

/** One attempt. Speech can stream, but only a cleanly finished reply can supply actions. */
final class JsonReplyStream
{
    private bool $finished = false;
    private bool $errorEvent = false;
    private bool $ended = false;
    private bool $usageSeen = false;
    public ?array $reply = null;

    /** False rejects this attempt. Null is a comment, a delimiter or a clean end of stream. */
    public function event(mixed $stream, string|false $line, bool $streaming): array|false|null
    {
        // A failed transfer can still return buffered bytes, including a complete-looking last line.
        if ($stream instanceof \SynthProviderStream) {
            if ($stream->failed()) return false;
        } elseif (!is_resource($stream) || (stream_get_meta_data($stream)['timed_out'] ?? false)) {
            return false;
        }
        if ($line === false && (!$streaming || !synth_provider_eof($stream))) return false;

        $payload = trim((string)$line, " \t\r\n");
        if ($streaming) {
            // An error event is fatal, but its data may identify a denial that also forbids retry.
            if (preg_match('/^event:\s*error$/i', $payload)) $this->errorEvent = true;
            if (stripos($payload, 'data:') === 0) {
                $payload = trim(substr($payload, 5), " \t\r\n");
            } elseif (str_starts_with($payload, ':') || preg_match('/^(event|id|retry):/', $payload)) {
                if ($this->errorEvent) return synth_provider_eof($stream) ? false : null;
                $payload = '';
            }
            if ($this->errorEvent && $payload === '') return false;
            if ($payload === '[DONE]') {
                if ($this->ended || $this->errorEvent) return false;
                $this->ended = true;
                $payload = '';
            }
        }

        $event = null;
        if ($payload !== '' || !$streaming) {
            $wire = json_decode($payload);
            OpenAiCompatibleDriver::assertStreamAccess($wire);
            if ($this->errorEvent || $this->ended) return false;
            $event = json_decode($payload, true);
            $choices = $event['choices'] ?? null;
            if (!is_array($wire->choices ?? null) || isset($event['usage']['error']) || isset($event['error'])
                || !is_array($choices) || count($choices) > 1) return false;
            if ($choices === []) {
                if (!$streaming || !$this->finished || $this->usageSeen) return false;
                // Reparse only the trailer so the native reader can distinguish JSON objects from arrays.
                $terminal = 'stop';
                try {
                    OpenAiCompatibleDriver::parseSseLine('data: ' . $payload, $terminal);
                } catch (\RuntimeException $error) {
                    return false;
                }
                if ($terminal !== 'usage') return false;
                $this->usageSeen = true;
                return $event;
            }
            $choice = $choices[0];
            if (!is_object($wire->choices[0]) || !is_array($choice) || (array_key_exists('index', $choice) && $choice['index'] !== 0) || isset($choice['error'])
                || isset($choice['delta']['error']) || isset($choice['message']['error'])) return false;
            foreach (['delta', 'message'] as $field) {
                if (!isset($choice[$field])) continue;
                if ($field !== ($streaming ? 'delta' : 'message') || !empty($choice[$field]['refusal'])
                    || !empty($choice[$field]['tool_calls']) || !empty($choice[$field]['function_call'])) return false;
                $content = $choice[$field]['content'] ?? '';
                if (!is_object($wire->choices[0]->$field) || (!is_string($content) && !is_array($content))) return false;
                if (is_string($content) && str_contains($content, "\0")) return false;
                if (is_array($content)) {
                    if (!is_array($wire->choices[0]->$field->content)) return false;
                    foreach ($content as $part) {
                        $text = is_array($part) ? ($part['text'] ?? null) : $part;
                        if (!is_string($text) || str_contains($text, "\0")) return false;
                    }
                }
            }
            $reason = $choice['finish_reason'] ?? null;
            if ($reason !== null && $reason !== 'stop') return false;
            if ($this->finished) return false;
            if ($reason === 'stop') $this->finished = true;
        }
        // Keep reading through usage and trailing events. A stop marker cannot attest transport success.
        if ((!$streaming || synth_provider_eof($stream)) && !$this->finished) return false;
        return $event;
    }

    // The incremental decoder repairs unfinished strings and objects. Never use those repairs for a command.
    public static function completeReply(string $body): ?array
    {
        $body = trim($body, " \t\r\n");
        if (str_starts_with($body, '```') && str_ends_with($body, '```')) {
            $body = trim(substr($body, 3, -3));
            if (strncasecmp($body, 'json', 4) === 0) $body = substr($body, 4);
        }
        // Keep objects distinct from lists until the envelope and its message have been checked.
        $decoded = json_decode($body);
        if (is_array($decoded) && count($decoded) === 1) $decoded = $decoded[0];
        if (!is_object($decoded) || isset($decoded->error) || is_object($decoded->message ?? null)) return null;
        $reply = (array) $decoded;
        foreach (array_keys($reply) as $key) {
            if (is_int($key)) return null;
        }
        foreach (['action', 'listener', 'target', 'mood', 'lang'] as $field) {
            if (isset($reply[$field]) && !is_string($reply[$field])) return null;
        }
        if (($reply['action'] ?? '') === 'Inspect' && (!is_string($reply['target'] ?? null)
            || trim($reply['target']) === '' || preg_match('/[\x00-\x1F\x7F]/', $reply['target']))) return null;
        return $reply;
    }

    /** Only expose plain text to recovery after the entire response arrived successfully. */
    public function snapshot(string $body, bool $done, string $prefix): array|false|null
    {
        if (!$done) {
            if (!str_contains($body, '{')) return null;
            $partial = __jpd_decode_lazy($body);
            if (isset($partial[0]) && is_array($partial[0])) $partial = $partial[0];
            if (!is_array($partial)) return null;
            foreach (['action', 'listener', 'target', 'mood', 'lang'] as $field) {
                if (isset($partial[$field]) && !is_string($partial[$field])) return null;
            }
            return $partial;
        }

        $reply = self::completeReply($body);
        if ($reply === null) {
            if ($prefix !== '' || str_contains($body, '{') || str_starts_with(ltrim($body), '[')) return false;
            Bootstrap::set('SYNTH_LLM_RAW_TEXT', $body);
            return null;
        }
        if (array_key_exists('message', $reply)) {
            if (CumulativeMessage::takeDelta($reply, $prefix) === null) return false;
        } elseif ($prefix !== '') {
            return false;
        }
        return $this->reply = $reply;
    }
}
