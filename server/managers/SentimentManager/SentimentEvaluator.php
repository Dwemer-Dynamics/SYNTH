<?php

/**
 * Evaluates sentiment decision questions through the configured decision connector, fronted by
 * tmp_sentiment_decision_cache (SHA-256 of the exact request body: model, state and questions).
 *
 * A cache hit makes no HTTP call, writes no core_llm_request_log row and incurs zero cost.
 * A cache miss posts to OpenRouter's alpha decisions endpoint (or an injected offline transport for tests/dry-runs),
 * validates every score/choice answer strictly, logs usage and cost under purpose "decision.worker.sentiments",
 * and caches the validated answers.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use Closure;
use RuntimeException;
use Synth\Core\DbManager\Dao\LlmRequestLogDao;
use Synth\Core\DbManager\Dao\SentimentDecisionCacheDao;
use Synth\Core\Entities\Base\AbstractLlmRequestLog;
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;

final class SentimentEvaluator
{
    public const LOG_PURPOSE = 'decision.worker.sentiments';
    public const STATE_TOO_LARGE = 'state_too_large';

    /** Maximum request body bytes allowed by the decision endpoint. */
    public const MAX_REQUEST_BYTES = 16384;
    /** Maximum response bytes read for a multi-question (18..31 questions) reply. */
    private const MAX_RESPONSE_BYTES = 131072;
    private const TIMEOUT_MS = 45000;
    private const MAX_SHRINKS = 12;

    public int $requests = 0;
    public int $cacheHits = 0;

    /**
     * @param array{id: int, model: string, key: string} $connector Resolved decision connector from JevDecisionsDriver::connector().
     * @param (Closure(array<string, mixed>): array<string, mixed>)|null $transport Optional offline/test transport receiving decoded request body and returning decoded reply JSON.
     */
    public function __construct(
        private readonly array $connector,
        private readonly bool $cache = true,
        private readonly bool $record = true,
        private readonly bool $cacheOnly = false,
        private readonly ?Closure $transport = null,
        private readonly ?object $db = null,
        private readonly string $endpoint = JevDecisionsDriver::ENDPOINT,
    ) {
    }

    /**
     * Returns the model name of the configured decision connector.
     */
    public function model(): string
    {
        return (string) $this->connector['model'];
    }

    /**
     * Builds and validates the canonical JSON request body for $state and $questions.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $questions
     * @throws RuntimeException With message starting with STATE_TOO_LARGE when over MAX_REQUEST_BYTES.
     */
    public function previewBody(array $state, array $questions): string
    {
        $body = [
            'state' => (object) $state,
            'questions' => $questions,
            'model' => $this->connector['model'],
        ];
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::MAX_REQUEST_BYTES) {
            throw new RuntimeException(self::STATE_TOO_LARGE . ': request body exceeds ' . self::MAX_REQUEST_BYTES . ' bytes.');
        }

        return $json;
    }

    /**
     * Returns validated answers to $questions for $state, reading the SHA-256 reply cache first.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $questions
     * @param (Closure(array<string, mixed>): ?array<string, mixed>)|null $shrink
     * @return array<string, array<string, mixed>>
     */
    public function ask(array $state, array $questions, ?Closure $shrink = null): array
    {
        $bodyJson = '';
        for ($attempt = 0; ; $attempt++) {
            try {
                $bodyJson = $this->previewBody($state, $questions);
                break;
            } catch (RuntimeException $exception) {
                $smaller = $shrink !== null && $attempt < self::MAX_SHRINKS && str_starts_with($exception->getMessage(), self::STATE_TOO_LARGE)
                    ? $shrink($state)
                    : null;
                if ($smaller === null) {
                    throw $exception;
                }
                $state = $smaller;
            }
        }

        $key = hash('sha256', $bodyJson);
        if ($this->cache) {
            $cached = SentimentDecisionCacheDao::current($this->db)->find($key);
            if (is_array($cached['answers'] ?? null)) {
                $this->cacheHits++;

                return $cached['answers'];
            }
        }
        if ($this->cacheOnly) {
            throw new SentimentNotCached('The answer is not in the sentiment reply cache.');
        }

        $this->requests++;
        $decodedBody = json_decode($bodyJson, true, 64, JSON_THROW_ON_ERROR);
        $answers = $this->sendAndLog($decodedBody, $bodyJson, $questions);
        if ($this->cache) {
            SentimentDecisionCacheDao::current($this->db)->store($key, (string) $this->connector['model'], ['answers' => $answers]);
        }

        return $answers;
    }

    /**
     * Sends one multi-question decision request, validates all answers, and logs usage/cost in core_llm_request_log.
     *
     * @param array<string, mixed> $body
     * @param array<string, array<string, mixed>> $questions
     * @return array<string, array<string, mixed>>
     */
    private function sendAndLog(array $body, string $bodyJson, array $questions): array
    {
        $logId = null;
        $started = hrtime(true);
        if ($this->record) {
            $logId = LlmRequestLogDao::current($this->db)->start([
                'call_kind' => AbstractLlmRequestLog::KIND_FAST,
                'purpose' => self::LOG_PURPOSE,
                'connector_id' => (int) ($this->connector['id'] ?? 0) > 0 ? (int) $this->connector['id'] : null,
                'driver' => JevDecisionsDriver::LOG_DRIVER,
                'model' => (string) $this->connector['model'],
                'url' => $this->endpoint,
                'request' => ['question_count' => count($questions), 'question_ids' => array_keys($questions)],
                'request_body' => $body,
            ]);
        }

        try {
            $rawReply = $this->transport !== null
                ? ($this->transport)($body)
                : $this->postCurl($bodyJson);
            $answers = self::validateAnswers($rawReply, $questions);
            $usage = self::extractUsage($rawReply);
            if ($logId !== null) {
                $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
                LlmRequestLogDao::current($this->db)->finish($logId, [
                    'status' => AbstractLlmRequestLog::STATUS_COMPLETED,
                    'duration_ms' => max(0, $durationMs),
                    'http_status' => 200,
                    'response_content' => json_encode(['answers' => $answers], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'usage' => $usage['usage'],
                    'prompt_tokens' => $usage['prompt_tokens'],
                    'completion_tokens' => $usage['completion_tokens'],
                    'total_tokens' => $usage['total_tokens'],
                ]);
            }

            return $answers;
        } catch (\Throwable $error) {
            if ($logId !== null) {
                $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
                LlmRequestLogDao::current($this->db)->finish($logId, [
                    'status' => AbstractLlmRequestLog::STATUS_FAILED,
                    'duration_ms' => max(0, $durationMs),
                    'error_class' => $error::class,
                    'error_message' => substr($error->getMessage(), 0, 256),
                ]);
            }
            throw $error;
        }
    }

    /**
     * Validates every question answer from a decoded provider reply.
     *
     * @param mixed $reply
     * @param array<string, array<string, mixed>> $questions
     * @return array<string, array<string, mixed>>
     */
    public static function validateAnswers(mixed $reply, array $questions): array
    {
        if (!is_array($reply) || !is_array($reply['answers'] ?? null)) {
            throw new RuntimeException('malformed: decision reply has no answers object.');
        }
        $validated = [];
        foreach ($questions as $questionId => $definition) {
            $answer = $reply['answers'][$questionId] ?? null;
            if (!is_array($answer)) {
                throw new RuntimeException("malformed: missing answer for {$questionId}.");
            }
            $type = $definition['type'] ?? '';
            if ($type === 'score') {
                $score = $answer['score'] ?? null;
                if (($answer['type'] ?? '') !== 'score' || (!is_int($score) && !is_float($score)) || !is_finite((float) $score) || $score < 0 || $score > 4) {
                    throw new RuntimeException("malformed: invalid score answer for {$questionId}.");
                }
                $validated[$questionId] = ['type' => 'score', 'score' => (float) $score];
            } elseif ($type === 'choice') {
                $keys = array_keys(is_array($definition['criteria'] ?? null) ? $definition['criteria'] : []);
                $choice = $answer['choice'] ?? null;
                if (($answer['type'] ?? '') !== 'choice' || !is_string($choice) || !in_array($choice, $keys, true)) {
                    throw new RuntimeException("malformed: invalid choice answer for {$questionId}.");
                }
                $confidence = $answer['confidence'] ?? 1.0;
                if ((!is_int($confidence) && !is_float($confidence)) || !is_finite((float) $confidence) || $confidence < 0 || $confidence > 1) {
                    throw new RuntimeException("malformed: invalid confidence for {$questionId}.");
                }
                $validated[$questionId] = ['type' => 'choice', 'choice' => $choice, 'confidence' => (float) $confidence];
            } else {
                throw new RuntimeException("malformed: unsupported question type for {$questionId}.");
            }
        }

        return $validated;
    }

    /**
     * Normalizes provider token usage and cost fields for core_llm_request_log.
     *
     * @param array<string, mixed> $reply
     * @return array{usage: ?array<string, mixed>, prompt_tokens: ?int, completion_tokens: ?int, total_tokens: ?int}
     */
    private static function extractUsage(array $reply): array
    {
        $raw = is_array($reply['usage'] ?? null) ? $reply['usage'] : null;
        if ($raw === null) {
            return ['usage' => null, 'prompt_tokens' => null, 'completion_tokens' => null, 'total_tokens' => null];
        }
        $prompt = isset($raw['prompt_tokens']) ? (int) $raw['prompt_tokens'] : (isset($raw['input_tokens']) ? (int) $raw['input_tokens'] : null);
        $completion = isset($raw['completion_tokens']) ? (int) $raw['completion_tokens'] : (isset($raw['output_tokens']) ? (int) $raw['output_tokens'] : null);
        $total = isset($raw['total_tokens'])
            ? (int) $raw['total_tokens']
            : ($prompt !== null && $completion !== null ? $prompt + $completion : null);

        return [
            'usage' => $raw,
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $total,
        ];
    }

    /**
     * Performs a bounded curl-multi POST to the OpenRouter alpha decisions endpoint.
     *
     * @return array<string, mixed>
     */
    private function postCurl(string $bodyJson): array
    {
        if (!extension_loaded('curl') || (curl_version()['features'] & CURL_VERSION_ASYNCHDNS) === 0) {
            throw new RuntimeException('unavailable');
        }
        $assertActive = static function (): void {
            if (function_exists('synth_protocol_assert_request_active')) {
                \synth_protocol_assert_request_active();
            }
        };
        $assertActive();
        $slot = \Synth\Drivers\Llm\ModelSlot::enter($this->endpoint, (string) $this->connector['model'], self::TIMEOUT_MS, $assertActive);
        $handle = curl_init($this->endpoint);
        $multi = curl_multi_init();
        $received = '';
        $oversized = false;
        $deadline = hrtime(true) + self::TIMEOUT_MS * 1_000_000;
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $bodyJson,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $this->connector['key']],
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => self::TIMEOUT_MS,
            CURLOPT_CONNECTTIMEOUT_MS => min(10000, self::TIMEOUT_MS),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$received, &$oversized): int {
                if (strlen($received) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $oversized = true;

                    return 0;
                }
                $received .= $chunk;

                return strlen($chunk);
            },
        ]);
        curl_multi_add_handle($multi, $handle);
        try {
            do {
                $assertActive();
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('timeout');
                }
                do {
                    $slot?->check();
                    $status = curl_multi_exec($multi, $running);
                } while ($status === CURLM_CALL_MULTI_PERFORM);
                if ($status !== CURLM_OK) {
                    throw new RuntimeException('transport');
                }
                if ($running) {
                    $remaining = max(0.0, ($deadline - hrtime(true)) / 1_000_000_000);
                    $ready = curl_multi_select($multi, min(0.05, $remaining));
                    if ($ready < 0) {
                        usleep(1000);
                    }
                }
            } while ($running);

            $completion = curl_multi_info_read($multi);
            if ($oversized) {
                throw new RuntimeException('oversized');
            }
            if (($completion['result'] ?? CURLE_FAILED_INIT) === CURLE_OPERATION_TIMEDOUT) {
                throw new RuntimeException('timeout');
            }
            if (($completion['result'] ?? CURLE_FAILED_INIT) !== CURLE_OK) {
                throw new RuntimeException('transport');
            }
            if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new RuntimeException('http_error');
            }
            $decoded = json_decode($received, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new RuntimeException('malformed');
            }

            return $decoded;
        } finally {
            curl_multi_remove_handle($multi, $handle);
            curl_reset($handle);
            $slot?->release();
            curl_multi_close($multi);
        }
    }
}
