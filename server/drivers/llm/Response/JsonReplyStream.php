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
            if (OpenAiCompatibleDriver::hasStreamError($wire)) return false;
            if ($this->errorEvent || $this->ended) return false;
            $event = json_decode($payload, true);
            $choices = $event['choices'] ?? null;
            if (!is_array($wire->choices ?? null)
                || !is_array($choices) || count($choices) > 1) return false;
            $isTrailerCandidate = $choices === []
                || ($streaming && $this->finished && !$this->usageSeen && count($choices) === 1 && isset($event['usage']));
            if ($isTrailerCandidate) {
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

    /**
     * Strips optional markdown code fences and a single-element outer array wrapper around a JSON object.
     */
    public static function unwrapJsonObject(string $body): string
    {
        $body = trim($body, " \t\r\n");
        if (str_starts_with($body, '```') && str_ends_with($body, '```')) {
            $body = trim(substr($body, 3, -3));
            if (strncasecmp($body, 'json', 4) === 0) {
                $body = trim(substr($body, 4), " \t\r\n");
            }
        }
        if (str_starts_with($body, '[') && str_ends_with($body, ']')) {
            $inner = trim(substr($body, 1, -1), " \t\r\n");
            if (str_starts_with($inner, '{') && str_ends_with($inner, '}')) {
                $body = $inner;
            }
        }

        return $body;
    }

    /**
     * Inspects the raw JSON object before json_decode collapses duplicate keys.
     * Returns whether top-level $field appears more than once, or whether its nested object/array value contains
     * multiple top-level entries (commas at depth 1 inside that value).
     *
     * @return array{top_count: int, multiple_nested: bool}
     */
    public static function inspectObjectField(string $rawJson, string $field): array
    {
        $json = self::unwrapJsonObject($rawJson);
        $len = strlen($json);
        $topCount = 0;
        $multipleNested = false;
        if ($len < 2 || $json[0] !== '{') {
            return ['top_count' => 0, 'multiple_nested' => false];
        }

        $i = 1;
        $depth = 1;
        $expectKey = true;
        $currentKey = null;
        $trackingField = false;
        $fieldDepth = 0;

        while ($i < $len) {
            $ch = $json[$i];
            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                $i++;
                continue;
            }
            if ($ch === '"') {
                $start = $i;
                $i++;
                $escaped = false;
                while ($i < $len) {
                    $c = $json[$i];
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($c === '\\') {
                        $escaped = true;
                    } elseif ($c === '"') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                if ($depth === 1 && $expectKey) {
                    $decodedKey = json_decode(substr($json, $start, $i - $start), true);
                    $currentKey = is_string($decodedKey) ? $decodedKey : null;
                    if ($currentKey === $field) {
                        $topCount++;
                    }
                    $expectKey = false;
                }
                continue;
            }
            if ($depth === 1) {
                if ($ch === ':') {
                    $trackingField = ($currentKey === $field);
                    $fieldDepth = 0;
                    $i++;
                    continue;
                }
                if ($ch === ',') {
                    $trackingField = false;
                    $currentKey = null;
                    $expectKey = true;
                    $i++;
                    continue;
                }
                if ($ch === '}') {
                    break;
                }
            }
            if ($ch === '{' || $ch === '[') {
                $depth++;
                if ($trackingField) {
                    $fieldDepth++;
                }
                $i++;
                continue;
            }
            if ($ch === '}' || $ch === ']') {
                if ($trackingField && $fieldDepth > 0) {
                    $fieldDepth--;
                    if ($fieldDepth === 0) {
                        $trackingField = false;
                    }
                }
                $depth--;
                $i++;
                if ($depth <= 0) {
                    break;
                }
                continue;
            }
            if ($ch === ',' && $trackingField && $fieldDepth === 1) {
                $multipleNested = true;
            }
            $i++;
        }

        return ['top_count' => $topCount, 'multiple_nested' => $multipleNested];
    }

    /**
     * True when top-level $field holds a nested object/array with more than one entry in raw JSON
     * (catching duplicate keys such as {"target":"A","target":"B"} before json_decode collapses them).
     */
    public static function hasMultipleEntries(string $rawJson, string $field): bool
    {
        return self::inspectObjectField($rawJson, $field)['multiple_nested'];
    }

    /**
     * True when top-level $field appears more than once in the raw JSON object.
     */
    public static function hasDuplicateTopLevelKey(string $rawJson, string $field): bool
    {
        return self::inspectObjectField($rawJson, $field)['top_count'] > 1;
    }

    /**
     * Normalizes a nested {"action":"attack","arguments":{"target":"..."}} reply into the flat target path
     * while rejecting conflicting top-level/nested targets and duplicate JSON keys.
     *
     * @param array<string, mixed> $reply
     * @return array<string, mixed>|null
     */
    public static function normalizeNestedAttackTarget(array $reply, string $rawJson = ''): ?array
    {
        $action = is_string($reply['action'] ?? null) ? trim($reply['action']) : '';
        if (strcasecmp($action, 'attack') !== 0) {
            return $reply;
        }
        if ($rawJson !== '' && self::hasDuplicateTopLevelKey($rawJson, 'target')) {
            return null;
        }
        if (!array_key_exists('arguments', $reply)) {
            return $reply;
        }
        // Reject conflicting top-level target alongside arguments, or duplicate arguments/nested target keys.
        if (array_key_exists('target', $reply)) {
            return null;
        }
        if ($rawJson !== '' && (self::hasDuplicateTopLevelKey($rawJson, 'arguments')
            || self::hasMultipleEntries($rawJson, 'arguments'))) {
            return null;
        }
        $arguments = $reply['arguments'];
        if ($arguments instanceof \stdClass) {
            $arguments = (array) $arguments;
        }
        if (!is_array($arguments) || array_keys($arguments) !== ['target']
            || !is_string($arguments['target']) || trim($arguments['target']) === ''
            || preg_match('/[\x00-\x1F\x7F]/', $arguments['target']) === 1) {
            return null;
        }
        unset($reply['arguments']);
        $reply['target'] = $arguments['target'];

        return $reply;
    }

    // The incremental decoder repairs unfinished strings and objects. Never use those repairs for a command.
    public static function completeReply(string $body): ?array
    {
        $body = self::unwrapJsonObject($body);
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
        $reply = self::normalizeNestedAttackTarget($reply, $body);
        if ($reply === null) return null;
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
