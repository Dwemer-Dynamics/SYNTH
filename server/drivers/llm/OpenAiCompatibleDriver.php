<?php

namespace Synth\Drivers\Llm;


require_once dirname(__DIR__, 2).'/drivers/llm/Native/provider_stream.php';

// Plain OpenAI-compatible chat streaming from the stored connector; credentials stay in memory. Reasoning,
// quickstart-managed and other drivers keep their legacy connector semantics and are not supported here.
final class OpenAiCompatibleDriver implements LlmDriverInterface
{
    public const NAME = 'openai-compatible';
    public const DEFAULT_TIMEOUT_SECONDS = 120;
    public const MIN_TIMEOUT_SECONDS = 120;
    public const MAX_TIMEOUT_SECONDS = 1200;
    /**
     * @param \Closure():void $assertActive liveness check before connecting, during provider waits and at every line
     * @param \Closure(array):array $config url, model, api_key and sampling options of one stored connector
     */
    public function __construct(private \Closure $assertActive, private \Closure $config, private int $maxBytes = 2 * 1024 * 1024,
        private ?\Closure $beforeTransport = null, private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS) {}

    /** Enforces the 120s floor so slower reasoning/local models are not cut off mid-reply. */
    public static function resolveTimeout(int $requested = self::DEFAULT_TIMEOUT_SECONDS): int
    {
        return max(self::MIN_TIMEOUT_SECONDS, min(self::MAX_TIMEOUT_SECONDS, $requested));
    }

    public function getName(): string { return self::NAME; }

    public function supports(array $connector): bool
    {
        $metadata = json_decode(strval($connector['metadata'] ?? '{}'), true);
        return ($connector['driver'] ?? '') === 'openaijson'
            && !filter_var($connector['reasoning_model'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && !filter_var(is_array($metadata) ? ($metadata['quickstart_managed'] ?? false) : false, FILTER_VALIDATE_BOOLEAN)
            && trim(strval($connector['url'] ?? '')) !== '' && trim(strval($connector['model'] ?? '')) !== '';
    }

    public function stream(array $connector, array $messages, callable $onText, ?array &$providerUsage = null): void
    {
        // Keep accounting local to this call, including when delivery re-enters the wrapper.
        $providerUsage = null;
        if (!$this->supports($connector)) throw new \DomainException('provider_unsupported');
        $config = ($this->config)($connector);
        $headers = ['Content-Type: application/json', 'Accept: text/event-stream'];
        if ($config['api_key'] !== '') $headers[] = 'Authorization: Bearer '.$config['api_key'];
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => $headers,
            'follow_location' => ($config['api_key'] === ''),
            'content' => self::requestBody($config, $messages), 'timeout' => self::resolveTimeout($this->timeoutSeconds)]]);
        // The owner check also runs before connecting and at the stream's bounded waits, not only per line.
        $stream = new \SynthProviderStream($config['url'], $context, $this->maxBytes, $this->assertActive,
            (int) ($connector['id'] ?? $connector['connector_id'] ?? 0), $this->beforeTransport);
        try {
            // Error bodies may still be valid SSE; never parse or echo them.
            $status = $stream->status();
            $this->assertAuthorized($status);
            if ($stream->failed() || $status < 200 || $status > 299) throw new \RuntimeException('provider_failed');
            $usage = self::parseSse(static function () use ($stream) {
                $line = $stream->readLine();
                // The same pump can buffer a complete delta and report a transfer failure.
                if ($stream->failed() || ($line === false && !$stream->eof())) {
                    throw new \RuntimeException('provider_failed');
                }
                return $line;
            }, $onText, $this->assertActive);
        } finally { $stream->close(); }
        $providerUsage = $usage;
    }

    // A denied request must never move the conversation to a profile backup.
    private function assertAuthorized(int $status): void
    {
        if ($status === 401 || $status === 403) {
            ($this->assertActive)();
            throw new \DomainException('provider_access_denied');
        }
    }

    public static function requestBody(array $config, array $messages): string
    {
        $body = ['model' => $config['model'], 'messages' => $messages, 'stream' => true,
            'stream_options' => ['include_usage' => true],
            'max_tokens' => max(16, min(2048, intval($config['max_tokens'])))];
        foreach (['temperature', 'top_p', 'presence_penalty', 'frequency_penalty'] as $key)
            if (isset($config[$key])) $body[$key] = $config[$key];
        return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    // Inspect every error before allowing fallback. A denial takes priority over other failures.
    public static function hasStreamError(mixed $chunk): bool
    {
        $failed = false;
        $choices = $chunk->choices ?? null;
        foreach ([$chunk, $chunk->usage ?? null] as $part) {
            if (!isset($part->error)) continue;
            self::checkStreamError($part->error);
            $failed = true;
        }
        foreach (is_array($choices) ? $choices : [] as $choice) {
            foreach ([$choice, $choice->delta ?? null, $choice->message ?? null] as $part) {
                if (!isset($part->error)) continue;
                self::checkStreamError($part->error);
                $failed = true;
            }
        }
        return $failed;
    }

    private static function checkStreamError(mixed $error): void
    {
        if (in_array($error->code ?? null, [401, 403, '401', '403'], true)) {
            throw new \DomainException('provider_access_denied');
        }
    }

    // Plain text may end at [DONE] or stop. Usage requires a preceding stop. Keep reading to catch late errors and require clean EOF.
    public static function parseSse(callable $readLine, callable $onText, callable $assertActive): ?array
    {
        $terminal = null;
        $usage = null;
        while (($line = $readLine()) !== false) {
            $assertActive();
            $delta = self::parseSseLine($line, $terminal, $usage);
            if ($delta !== '') $onText($delta);
        }
        if ($terminal === 'error') throw new \RuntimeException('provider_stream_malformed');
        if ($terminal === null) throw new \RuntimeException('provider_stream_incomplete');

        // Only publish a single trailer after clean EOF. An empty array means conflicting evidence.
        return $usage ?: null;
    }

    // Legacy readers share the same strict usage trailer validation.
    public static function parseSseLine(string $line, ?string &$terminal, ?array &$usageCounts = null): string
    {
        $line = trim($line, " \t\r\n");
        if (preg_match('/^event:\s*error$/i', $line)) {
            $terminal = 'error';
            return '';
        }
        if ($terminal === 'error' && $line === '') throw new \RuntimeException('provider_stream_malformed');
        if ($line === '' || str_starts_with($line, ':') || preg_match('/^(event|id|retry):/', $line)) return '';
        if (!str_starts_with($line, 'data:')) {
            throw new \RuntimeException('provider_stream_malformed');
        }
        $data = trim(substr($line, 5), " \t\r\n");
        if ($data === '[DONE]' && $terminal !== 'error' && $terminal !== 'done') {
            $terminal = 'done';
            return '';
        }

        // Decode objects distinctly so an object with numeric keys cannot masquerade as a choices list.
        $chunk = json_decode($data);
        $choices = $chunk->choices ?? null;
        if (self::hasStreamError($chunk)) throw new \RuntimeException('provider_stream_malformed');
        if ($terminal === 'error' || $terminal === 'done') throw new \RuntimeException('provider_stream_malformed');
        if (!is_array($choices)) throw new \RuntimeException('provider_stream_malformed');
        $isUsageTrailer = $terminal === 'stop'
            && ($choices === [] || (count($choices) === 1 && isset($chunk->usage) && self::isEmptyStopChoice($choices[0])));
        if ($isUsageTrailer) {
            $usage = $chunk->usage ?? null;
            if (!is_object($usage) || isset($usage->error) || isset($chunk->content) || isset($chunk->delta)
                || isset($chunk->message) || isset($chunk->finish_reason)) {
                throw new \RuntimeException('provider_stream_malformed');
            }
            $counts = array_intersect_key((array) $usage, ['prompt_tokens' => true, 'completion_tokens' => true, 'total_tokens' => true]);
            if ($counts === []) throw new \RuntimeException('provider_stream_malformed');
            foreach ($counts as $count) {
                if (!is_int($count) || $count < 0) throw new \RuntimeException('provider_stream_malformed');
            }
            if ($usageCounts === null) {
                $usageCounts = self::trailerCounts($data, $chunk, $counts);
            }
            $terminal = 'usage';
            return '';
        }
        if ($terminal !== null || count($choices) !== 1) throw new \RuntimeException('provider_stream_malformed');
        // A non-null report alongside a choice makes a later trailer ambiguous.
        if (isset($chunk->usage) || !self::hasUniqueMembers($data, $chunk)) {
            $usageCounts = [];
        }
        $choice = $choices[0];
        $delta = $choice->delta ?? null;
        $reason = $choice->finish_reason ?? null;
        $content = $delta->content ?? '';
        if (!is_object($choice) || (property_exists($choice, 'index') && $choice->index !== 0) || isset($choice->error)
            || isset($choice->message) || !empty($delta->refusal) || !empty($delta->tool_calls)
            || !empty($delta->function_call) || isset($delta->error) || isset($choice->message->error) || !is_string($content)
            || (!is_object($delta) && !($delta === null && $reason === 'stop'))) {
            throw new \RuntimeException('provider_stream_malformed');
        }
        if ($reason !== null) {
            if ($reason !== 'stop') throw new \RuntimeException('provider_stream_incomplete');
            $terminal = 'stop';
        }
        return $content;
    }

    /** True when a trailing usage chunk repeats an empty-content stop choice (OpenRouter SSE format). */
    private static function isEmptyStopChoice(mixed $choice): bool
    {
        if (!is_object($choice) || (property_exists($choice, 'index') && $choice->index !== 0)
            || isset($choice->error) || isset($choice->message)) {
            return false;
        }
        $reason = $choice->finish_reason ?? null;
        if ($reason !== null && $reason !== 'stop') {
            return false;
        }
        $delta = $choice->delta ?? null;
        if ($delta === null) {
            return true;
        }
        if (!is_object($delta) || !empty($delta->refusal) || !empty($delta->tool_calls)
            || !empty($delta->function_call) || isset($delta->error)) {
            return false;
        }
        $content = $delta->content ?? '';

        return is_string($content) && $content === '';
    }

    // A duplicate member can hide a usage report even when the last value is null.
    private static function hasUniqueMembers(string $data, \stdClass $chunk): bool
    {
        // json_decode collapses duplicate keys, including escaped spellings. Compare the number of
        // object members before and after decoding, ignoring colons inside JSON strings.
        $encoded = json_encode($chunk);
        if ($encoded === false) {
            return false;
        }
        $structure = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/', '', [$data, $encoded]);
        return $structure !== null && substr_count($structure[0], ':') === substr_count($structure[1], ':');
    }

    // Reject ambiguous accounting without changing delivery. Only the validated counters may be stored.
    private static function trailerCounts(string $data, \stdClass $chunk, array $counts): ?array
    {
        if (max($counts) > 2147483647 || !self::hasUniqueMembers($data, $chunk)) {
            return null;
        }

        // Do not infer a missing count from the other two.
        $total = $counts['total_tokens'] ?? null;
        $known = ($counts['prompt_tokens'] ?? 0) + ($counts['completion_tokens'] ?? 0);
        if ($total !== null && ($total < $known || (count($counts) === 3 && $total !== $known))) {
            return null;
        }

        return $counts;
    }
}
