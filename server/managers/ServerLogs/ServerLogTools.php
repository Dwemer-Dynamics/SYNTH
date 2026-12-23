<?php

/**
 * The read-only tools the Diagnose assistant may call: the log overview, one log read, a request trace, and the LLM
 * request log. Every log read goes through ServerLogReader (bounded and redacted); request-log text is redacted here.
 * Each tool returns compact text for the model, a one-line summary for the player, and an optional page link
 * (query values for the Server Logs or Request Logs page). Nothing here writes or opens a path a caller names.
 */
declare(strict_types=1);

namespace Synth\Managers\ServerLogs;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Synth\Core\Entities\System\LlmRequestLog;

final class ServerLogTools
{
    public const MAX_TOOL_CHARS = 6000;
    public const MAX_LINES = 60;
    public const MAX_REQUESTS = 15;
    private const FIELD_CHARS = 1500;

    public function __construct(private readonly ServerLogReader $reader)
    {
    }

    /** @return array<string, array{description: string, args: array<string, string>}> the tools, described for a model */
    public static function definitions(): array
    {
        return [
            'overview' => ['description' => 'Error and warning counts of the last hour in each main log, with the newest errors.', 'args' => []],
            'read_log' => ['description' => 'Reads one log, newest first.', 'args' => [
                'source' => 'One of: ' . implode(', ', array_keys(ServerLogReader::SOURCES)) . '.',
                'levels' => 'Optional comma list of error, warn, info, debug.',
                'query' => 'Optional search text, up to 80 characters.',
                'minutes' => 'Optional: only entries from the last N minutes (1-10080).',
                'limit' => 'Optional row count, 1-' . self::MAX_LINES . ' (default 30).',
            ]],
            'trace_request' => ['description' => 'Every log entry of one request id (rid) across the main logs.', 'args' => ['id' => 'The request id.']],
            'recent_llm_requests' => ['description' => 'The newest model requests: purpose, model, status, timing and error, without payloads.',
                'args' => ['limit' => 'Optional, 1-' . self::MAX_REQUESTS . ' (default 10).', 'failed_only' => 'Optional true to list only failed requests.']],
            'llm_request' => ['description' => 'One model request: status, error, model, timing, the last prompt message and the reply, shortened.',
                'args' => ['id' => 'The request log id (a whole number).']],
        ];
    }

    /**
     * Runs one tool.
     *
     * @param array<mixed> $args
     * @return array{summary: string, text: string, link: array<string, string>|null}
     * @throws InvalidArgumentException When the tool or an argument is not accepted.
     */
    public function call(string $name, array $args): array
    {
        return match ($name) {
            'overview' => $this->overview(),
            'read_log' => $this->readLog($args),
            'trace_request' => $this->trace($args),
            'recent_llm_requests' => self::recentRequests($args),
            'llm_request' => self::request($args),
            default => throw new InvalidArgumentException('Unknown tool.'),
        };
    }

    /** @return array{summary: string, text: string, link: null} */
    private function overview(): array
    {
        $since = (new DateTimeImmutable('-1 hour', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        $lines = ["Last hour (UTC since {$since}):"];
        $total = 0;
        foreach (ServerLogReader::TIMELINE as $source) {
            $page = $this->reader->timeline([$source], ServerLogReader::filters(['levels' => 'error,warn', 'since' => $since, 'limit' => '50']));
            $errors = array_values(array_filter($page['items'], static fn (array $row): bool => $row['severity'] === 'error'));
            $total += count($errors);
            if ($page['items'] === []) {
                continue;
            }
            $more = $page['next_cursor'] !== null ? '+' : '';
            $lines[] = "- {$source}: " . count($errors) . "{$more} errors, " . (count($page['items']) - count($errors)) . ' warnings';
            foreach (array_slice($errors, 0, 3) as $row) {
                $lines[] = '    ' . self::line($row, 300);
            }
        }
        if (count($lines) === 1) {
            $lines[] = '(no errors or warnings in the main logs)';
        }

        return ['summary' => "Checked the main logs: {$total} errors in the last hour", 'text' => self::cap(implode("\n", $lines)), 'link' => null];
    }

    /** @return array{summary: string, text: string, link: array<string, string>} */
    private function readLog(array $args): array
    {
        self::onlyKeys($args, ['source', 'levels', 'query', 'minutes', 'limit']);
        $source = $args['source'] ?? null;
        if (!is_string($source) || !isset(ServerLogReader::SOURCES[$source])) {
            throw new InvalidArgumentException('Unknown log source.');
        }
        $query = ['limit' => (string) self::intArg($args, 'limit', 1, self::MAX_LINES, 30)];
        foreach (['levels', 'query'] as $arg) {
            if (isset($args[$arg]) && !is_string($args[$arg])) {
                throw new InvalidArgumentException("{$arg} must be text.");
            }
        }
        $query['levels'] = str_replace(' ', '', strtolower((string) ($args['levels'] ?? '')));
        $query['q'] = trim((string) ($args['query'] ?? ''));
        $minutes = self::intArg($args, 'minutes', 1, 10080, 0);
        if ($minutes > 0) {
            $query['since'] = (new DateTimeImmutable("-{$minutes} minutes", new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        }
        $page = $this->reader->timeline([$source], ServerLogReader::filters($query));
        $text = implode("\n", array_map(static fn (array $row): string => self::line($row, 600), $page['items']));

        return ['summary' => 'Read ' . count($page['items']) . " entries from {$source}" . ($query['q'] !== '' ? " matching \"{$query['q']}\"" : ''),
            'text' => self::cap(($text === '' ? '(no matching entries)' : $text) . ($page['next_cursor'] !== null ? "\n(older entries exist)" : '')),
            'link' => array_filter(['source' => $source, 'levels' => $query['levels'], 'q' => $query['q']])];
    }

    /** @return array{summary: string, text: string, link: array<string, string>} */
    private function trace(array $args): array
    {
        self::onlyKeys($args, ['id']);
        $id = $args['id'] ?? null;
        if (!is_string($id) || preg_match('/\A[A-Za-z0-9_.:-]{1,80}\z/', $id) !== 1) {
            throw new InvalidArgumentException('id must be a request id.');
        }
        $page = $this->reader->timeline(ServerLogReader::TIMELINE, ServerLogReader::filters(['request' => $id, 'limit' => (string) self::MAX_LINES]));
        $text = implode("\n", array_map(static fn (array $row): string => self::line($row, 600), array_reverse($page['items'])));

        return ['summary' => 'Traced ' . count($page['items']) . " entries of request {$id}", 'text' => self::cap($text === '' ? '(no entries with this id)' : $text),
            'link' => ['request' => $id]];
    }

    /** @return array{summary: string, text: string, link: null} */
    private static function recentRequests(array $args): array
    {
        self::onlyKeys($args, ['limit', 'failed_only']);
        $limit = self::intArg($args, 'limit', 1, self::MAX_REQUESTS, 10);
        $failedOnly = ($args['failed_only'] ?? false) === true;
        $lines = [];
        foreach (LlmRequestLog::recent($failedOnly ? 100 : $limit) as $entry) {
            if ($failedOnly && $entry->getErrorClass() === null && in_array($entry->getStatus(), ['completed', 'running'], true)) {
                continue;
            }
            $lines[] = self::requestLine($entry);
            if (count($lines) >= $limit) {
                break;
            }
        }

        return ['summary' => 'Listed ' . count($lines) . ($failedOnly ? ' failed' : '') . ' recent model requests',
            'text' => self::cap($lines === [] ? '(no requests)' : implode("\n", $lines)), 'link' => null];
    }

    /** @return array{summary: string, text: string, link: array<string, string>|null} */
    private static function request(array $args): array
    {
        self::onlyKeys($args, ['id']);
        $id = self::intArg($args, 'id', 1, 2147483647, 0);
        $entry = $id === 0 ? null : LlmRequestLog::findById($id);
        if ($entry === null) {
            return ['summary' => "Model request #{$id} was not found", 'text' => '(not found)', 'link' => null];
        }
        $lines = [self::requestLine($entry), 'driver=' . $entry->getDriver() . ' http=' . ($entry->getHttpStatus() ?? '-')
            . ' tokens=' . ($entry->getPromptTokens() ?? '-') . '/' . ($entry->getCompletionTokens() ?? '-')];
        $messages = is_array($entry->getRequest()['messages'] ?? null) ? $entry->getRequest()['messages'] : [];
        $last = end($messages);
        if (is_array($last) && is_string($last['content'] ?? null)) {
            $lines[] = 'last prompt message (' . ($last['role'] ?? '?') . ', ' . count($messages) . ' in total): ' . self::text($last['content'], self::FIELD_CHARS);
        }
        if ($entry->getResponseContent() !== null) {
            $lines[] = 'reply: ' . self::text($entry->getResponseContent(), self::FIELD_CHARS);
        }

        return ['summary' => "Read model request #{$id}", 'text' => self::cap(implode("\n", $lines)), 'link' => ['request_log' => (string) $id]];
    }

    private static function requestLine(LlmRequestLog $entry): string
    {
        $error = $entry->getErrorClass() === null ? '' : ' error=' . self::text((string) $entry->getErrorClass(), 120)
            . ($entry->getErrorMessage() !== null ? ': ' . self::text($entry->getErrorMessage(), 240) : '');

        return '#' . $entry->getId() . ' ' . $entry->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')
            . ' ' . self::text((string) ($entry->getPurpose() ?? '-'), 80) . ' model=' . self::text($entry->getModel(), 80)
            . ' status=' . $entry->getStatus() . ' ms=' . ($entry->getDurationMs() ?? '-') . ' request=' . self::text((string) ($entry->getCorrelationId() ?? '-'), 80) . $error;
    }

    /** One compact line: time, level, source, component, request id, message and a bounded detail. */
    private static function line(array $row, int $detailChars): string
    {
        $line = $row['ts'] . ' ' . strtoupper(substr($row['severity'], 0, 4)) . ' ' . $row['source'] . ' ' . ($row['component'] ?? '')
            . (isset($row['request_id']) ? ' rid=' . $row['request_id'] : '') . ' | ' . $row['message'];

        return isset($row['detail']) ? $line . ' | ' . str_replace("\n", ' / ', self::text($row['detail'], $detailChars)) : $line;
    }

    /** Redacted text within a character bound. */
    public static function text(string $value, int $chars): string
    {
        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', ' ', ServerLogReader::redact($value)) ?? '';

        return mb_strlen($value, 'UTF-8') > $chars ? mb_substr($value, 0, $chars, 'UTF-8') . '…' : $value;
    }

    private static function cap(string $text): string
    {
        return mb_strlen($text, 'UTF-8') > self::MAX_TOOL_CHARS ? mb_substr($text, 0, self::MAX_TOOL_CHARS, 'UTF-8') . "\n(cut short)" : $text;
    }

    private static function intArg(array $args, string $key, int $min, int $max, int $default): int
    {
        $value = $args[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (is_string($value) && preg_match('/\A[0-9]{1,10}\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("{$key} must be a whole number from {$min} to {$max}.");
        }

        return $value;
    }

    private static function onlyKeys(array $args, array $allowed): void
    {
        if (array_diff(array_keys($args), $allowed) !== []) {
            throw new InvalidArgumentException('Unknown argument.');
        }
    }
}
