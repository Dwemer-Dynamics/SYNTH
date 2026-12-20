<?php

/**
 * Asks OpenRouter's Jev Decisions API one closed-choice question.
 *
 * This is not a chat driver: Jev takes a state, questions keyed by question ID and criteria keyed by option, and
 * answers each question with a choice and a confidence (and, from newer models, a probability per option). One bounded
 * POST through curl-multi, no redirects, no retry. The request and the reply carry game text and the key, so nothing of
 * either is logged or recorded here, and every failure is a RuntimeException with a fixed message (timeout, oversized,
 * http_error, transport, unavailable, malformed) that never quotes the provider. A cancelled turn is rethrown as
 * SYNTHProtocolCancelled by synth_protocol_assert_request_active(), checked while the call is pumped.
 *
 * The model comes from the connector row; it is never pinned here.
 */
declare(strict_types=1);

namespace Synth\Drivers\Llm\Drivers;

use InvalidArgumentException;
use RuntimeException;
use Synth\Core\DbManager\Connectors\ApiBadge;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\SharedApiKeyStore;
use Synth\Managers\DecisionManager\ChoiceQuestion;

final class JevDecisionsDriver
{
    public const ENDPOINT = 'https://openrouter.ai/api/alpha/decisions';

    /** The longest request body sent and the longest reply read. */
    public const MAX_BYTES = 16384;

    /** The driver name the request log shows for this lane. */
    public const LOG_DRIVER = 'jev_decisions';

    /** The most an answer's probabilities may sum away from 1, for rounding by the provider. */
    private const SUM_TOLERANCE = 0.01;

    /** The fixed failure codes post() throws; anything else a caller sees is reported as "error". */
    public const FAILURES = ['timeout', 'oversized', 'http_error', 'transport', 'unavailable', 'malformed'];

    /**
     * Reads a decision connector row without touching the dialogue connector globals: an openrouterjson row naming a
     * typesafe/jev-* model with a usable OpenRouter key. Returns null for any other row.
     *
     * @return array{id: int, model: string, key: string}|null
     */
    public static function connector(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = (new LLMConnector())->getById($id);
        return is_array($row) ? self::fromSavedRow($row) : null;
    }

    // Validate a saved assignment without resolving credentials during preview.
    public static function supportsSavedRow(array $row): bool
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0 || ($row['driver'] ?? '') !== 'openrouterjson'
            || !is_string($row['model'] ?? null)
            || preg_match('/^(?:typesafe\/jev-[a-z0-9.-]+|~typesafe\/jev-latest)$/D', $row['model']) !== 1) {
            return false;
        }
        // Legacy chat URLs are valid only on the origin where post() sends the decision.
        $url = LLMConnector::endpoint($row);
        if (!LLMConnector::validEndpoint($url)
            || SharedApiKeyStore::originOfUrl($url) !== SharedApiKeyStore::originOfUrl(self::ENDPOINT)) {
            return false;
        }
        return true;
    }

    // A test must dispatch the same row that passed its saved revision check.
    public static function fromSavedRow(array $row): ?array
    {
        if (!self::supportsSavedRow($row)) {
            return null;
        }
        $id = (int) $row['id'];
        $key = ApiBadge::keyForConnector($row, 'OpenRouter', self::ENDPOINT, requireProvider: true);
        if (!is_string($key) || trim($key) === '' || strlen($key) > 2048 || preg_match('/[\x00-\x20\x7F]/', $key)) {
            return null;
        }

        return ['id' => $id, 'model' => $row['model'], 'key' => $key];
    }

    /**
     * Builds the request body of one question: the context as state, the instruction, and one criterion per option
     * under its own ID, plus the question's "none" key when it allows none.
     *
     * @return array{state: mixed, questions: array<string, array{type: string, instructions: string, criteria: array<string, string>}>, model: string}
     */
    public static function requestBody(ChoiceQuestion $question, string $model): array
    {
        $criteria = [];
        foreach ($question->options as $option) {
            $criteria[$option['id']] = $option['description'];
        }
        if ($question->allowNone) {
            $criteria[$question->noneKey] = $question->noneDescription ?? 'None of the other options is right.';
        }

        return [
            'state' => $question->context === [] ? new \stdClass() : $question->context,
            'questions' => [$question->questionId => [
                'type' => 'choice',
                'instructions' => $question->instruction,
                'criteria' => $criteria,
            ]],
            'model' => $model,
        ];
    }

    /**
     * Sends one request and returns the decoded reply. A single bounded request: no redirects, no retries and no
     * provider-body logging. Pumping on the PHP worker keeps durable cancellation and never blocks the game thread.
     *
     * @param array<string, mixed> $body From requestBody().
     * @param int $budgetMs Whole-call limit, clamped to 1..750 ms.
     * @param string $endpoint Production always uses ENDPOINT; a loopback fixture may name http://127.0.0.1:<port>/<path>.
     * @return array<mixed>
     * @throws RuntimeException With one of FAILURES.
     */
    public static function post(array $body, string $key, int $budgetMs, string $endpoint = self::ENDPOINT): array
    {
        // A synchronous DNS resolver can ignore a sub-second timeout with NOSIGNAL.
        // Abstain instead of introducing an unbounded name-resolution wait.
        if (!extension_loaded('curl') || (curl_version()['features'] & CURL_VERSION_ASYNCHDNS) === 0) {
            throw new RuntimeException('unavailable');
        }
        if ($endpoint !== self::ENDPOINT
            && preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}/[a-z_-]+$~D', $endpoint) !== 1) {
            throw new InvalidArgumentException('invalid_endpoint');
        }
        $budgetMs = max(1, min(750, $budgetMs));
        self::assertActive();
        $slot = \Synth\Drivers\Llm\ModelSlot::enter($endpoint, $body['model'] ?? null, $budgetMs, self::assertActive(...));
        $handle = curl_init($endpoint);
        $multi = curl_multi_init();
        $received = '';
        $oversized = false;
        $deadline = hrtime(true) + $budgetMs * 1000000;
        curl_setopt_array($handle, [CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_NOSIGNAL => true, CURLOPT_TIMEOUT_MS => $budgetMs, CURLOPT_CONNECTTIMEOUT_MS => $budgetMs,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received, &$oversized): int {
                if (strlen($received) + strlen($chunk) > self::MAX_BYTES) {
                    $oversized = true;
                    return 0;
                }
                $received .= $chunk;
                return strlen($chunk);
            }]);
        curl_multi_add_handle($multi, $handle);
        try {
            do {
                self::assertActive();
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
                    $remaining = max(0, ($deadline - hrtime(true)) / 1000000000);
                    $ready = curl_multi_select($multi, min(0.01, $remaining));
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
            $decoded = json_decode($received, true, 16, JSON_THROW_ON_ERROR);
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

    /**
     * Reads one question's answer strictly: a choice answer, a choice among $keys, and a finite confidence from 0 to 1.
     * Per-option probabilities are returned only when they cover exactly $keys, are each from 0 to 1 and sum to 1.
     *
     * Provider-reported confidence is a routing signal, not a calibrated accuracy probability.
     *
     * @param array<mixed> $reply The decoded reply.
     * @param list<string> $keys The criteria keys that were sent.
     * @return array{choice: string, confidence: float, probabilities: array<string, float>|null}|null Null when unusable.
     */
    public static function answer(array $reply, string $questionId, array $keys): ?array
    {
        $answer = $reply['answers'][$questionId] ?? null;
        if (!is_array($answer) || ($answer['type'] ?? '') !== 'choice'
            || !is_string($answer['choice'] ?? null) || !in_array($answer['choice'], $keys, true)
            || !(is_float($answer['confidence'] ?? null) || is_int($answer['confidence'] ?? null))
            || !is_finite((float) $answer['confidence']) || $answer['confidence'] > 1 || $answer['confidence'] < 0) {
            return null;
        }

        return ['choice' => $answer['choice'], 'confidence' => (float) $answer['confidence'],
            'probabilities' => self::probabilities($answer['probabilities'] ?? null, $keys)];
    }

    /**
     * Returns the probability of every key, or null when the answer has none or they are not usable.
     *
     * @param list<string> $keys
     * @return array<string, float>|null
     */
    private static function probabilities(mixed $given, array $keys): ?array
    {
        if (!is_array($given) || count($given) !== count($keys)) {
            return null;
        }
        $probabilities = [];
        foreach ($keys as $key) {
            $value = $given[$key] ?? null;
            if (!(is_float($value) || is_int($value)) || !is_finite((float) $value) || $value < 0 || $value > 1) {
                return null;
            }
            $probabilities[$key] = (float) $value;
        }

        return abs(array_sum($probabilities) - 1.0) <= self::SUM_TOLERANCE ? $probabilities : null;
    }

    /** Rethrows a cancelled turn while the call is pumped; outside a SYNTH request there is nothing to check. */
    private static function assertActive(): void
    {
        if (function_exists('synth_protocol_assert_request_active')) {
            \synth_protocol_assert_request_active();
        }
    }
}
