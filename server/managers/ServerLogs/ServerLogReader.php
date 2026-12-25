<?php

/**
 * Reads the server's text logs under log/ for the Server Logs page and the Diagnose assistant. Read-only.
 *
 * Only the fixed files in SOURCES are opened (the current file and the three rotated generations Logger keeps); the
 * client names a source id, never a path. A read walks each file newest first in 64 KiB windows, within a byte budget,
 * and turns lines into entries: a line that starts with a timestamp opens an entry, and the untimed lines below it
 * (stack traces, model replies) become its detail. Every entry is redacted before it is filtered or returned, so a
 * search cannot probe for a secret.
 *
 * timeline() merges several sources into one newest-first page and answers an opaque cursor for older entries and a
 * tail token; tail() then answers only what was appended since. A cursor or tail that no longer matches the files
 * (a rotation moved them) answers refresh, and the page reloads.
 */
declare(strict_types=1);

namespace Synth\Managers\ServerLogs;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Synth\Lib\Logger;

final class ServerLogReader
{
    /** Source id => [file name under log/, label]. */
    public const SOURCES = [
        'synth' => ['synth.log', 'SYNTH runtime'],
        'manager' => ['manager.log', 'Background manager'],
        'monitor' => ['monitor.log', 'Background monitor'],
        'plugin-output' => ['output_to_plugin.log', 'Output to plugin'],
        'llm-output' => ['output_from_llm.log', 'Model output'],
        'llm-context' => ['context_sent_to_llm.log', 'Context sent to model'],
        'stt' => ['stt.log', 'Speech to text'],
        'vision' => ['vision.log', 'PipVision'],
        'service' => ['service.log', 'Service'],
        'apache-error' => ['apache_error.log', 'Apache errors'],
        'stream' => ['debugStream.log', 'Raw stream'],
        'parsed-stream' => ['debugStreamParsed.log', 'Parsed stream'],
    ];
    /** The sources "All logs" merges: the large prompt and stream dumps are left out, but stay readable one at a time. */
    public const TIMELINE = ['synth', 'manager', 'monitor', 'plugin-output', 'llm-output', 'stt', 'vision', 'service', 'apache-error'];
    public const LEVELS = ['error', 'warn', 'info', 'debug'];
    public const MAX_LIMIT = 500;
    public const GENERATIONS = 4;

    private const WINDOW = 65536;
    private const SOURCE_BUDGET = 524288;
    private const TIMELINE_BUDGET = 262144;
    private const MAX_LINE = 8192;
    private const MAX_MESSAGE = 2000;
    private const MAX_DETAIL = 4000;
    private const MAX_DETAIL_LINES = 40;
    private const HEAD = 64;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Resolves this server's runtime log directory: the folder of PHP's error_log when that is an absolute
     * php-errors.log path (as set by distro-deploy.sh, synth-init, or an isolated lab/test runtime), else this
     * installation's server/log/ folder.
     */
    public static function directory(): string
    {
        $file = ini_get('error_log');
        if (is_string($file) && str_starts_with($file, '/') && basename($file) === 'php-errors.log') {
            $dir = dirname($file);
            if ($dir !== '' && is_dir($dir)) {
                return $dir;
            }
        }

        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'log';
    }

    /** The reader over this installation's runtime log directory. */
    public static function forInstallation(): self
    {
        return new self(self::directory());
    }

    /**
     * The sources with their labels, sizes and change times; no paths.
     *
     * @return list<array{id: string, label: string, file: string, size: int, modified: ?int, timeline: bool}>
     */
    public function sources(): array
    {
        $list = [];
        foreach (self::SOURCES as $id => [$file, $label]) {
            $path = $this->path($id, 0);
            $exists = $path !== null && is_file($path);
            $list[] = ['id' => $id, 'label' => $label, 'file' => $file, 'size' => $exists ? (int) filesize($path) : 0,
                'modified' => $exists ? (int) filemtime($path) : null, 'timeline' => in_array($id, self::TIMELINE, true)];
        }

        return $list;
    }

    /**
     * Checks the filters shared by every read. levels is a comma list, q up to 80 printable characters, request an
     * exact request id, component an exact component name, since a UTC instant (Y-m-d\TH:i:s\Z), limit 1-500.
     *
     * @param array<string, mixed> $query
     * @return array{levels: list<string>, q: string, request: string, since: string, limit: int}
     */
    public static function filters(array $query): array
    {
        $text = static fn (string $name): string => is_string($query[$name] ?? '') ? trim((string) ($query[$name] ?? '')) : throw new InvalidArgumentException("{$name} must be text.");
        $levels = $text('levels') === '' ? [] : explode(',', strtolower($text('levels')));
        if (array_diff($levels, self::LEVELS) !== []) {
            throw new InvalidArgumentException('Unknown level.');
        }
        $q = $text('q');
        if (!mb_check_encoding($q, 'UTF-8') || mb_strlen($q, 'UTF-8') > 80 || preg_match('/[\x00-\x1F\x7F]/', $q) === 1) {
            throw new InvalidArgumentException('Search text is limited to 80 printable characters.');
        }
        $request = $text('request');
        if ($request !== '' && preg_match('/\A[A-Za-z0-9_.:-]{1,80}\z/', $request) !== 1) {
            throw new InvalidArgumentException('Invalid request id.');
        }
        $component = strtolower($text('component'));
        if ($component !== '' && preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $component) !== 1) {
            throw new InvalidArgumentException('Component must start with a letter and use letters, digits, dashes or underscores.');
        }
        $since = $text('since');
        if ($since !== '' && (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $since) !== 1
            || DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $since, new DateTimeZone('UTC')) === false)) {
            throw new InvalidArgumentException('since must be a UTC time such as 2026-01-31T12:00:00Z.');
        }
        $limit = $text('limit') === '' ? '200' : $text('limit');
        if (preg_match('/\A[1-9][0-9]{0,2}\z/', $limit) !== 1 || (int) $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be 1 to ' . self::MAX_LIMIT . '.');
        }

        return ['levels' => array_values(array_unique($levels)), 'q' => mb_strtolower($q, 'UTF-8'), 'request' => strtolower($request),
            'component' => $component, 'since' => $since === '' ? '' : substr($since, 0, 19) . '.000Z', 'limit' => (int) $limit];
    }

    /**
     * Parses a comma list of source ids (at most every source once).
     *
     * @return list<string>
     */
    public static function sourceList(string $list): array
    {
        $ids = $list === '' ? self::TIMELINE : explode(',', $list);
        if (count($ids) > count(self::SOURCES) || count(array_unique($ids)) !== count($ids) || array_diff($ids, array_keys(self::SOURCES)) !== []) {
            throw new InvalidArgumentException('Unknown log source.');
        }

        return $ids;
    }

    /**
     * One newest-first page of several sources merged by time.
     *
     * Each source is read up to the row limit. An entry is kept only while it is not older than the oldest entry read
     * from a source that still has more, so the merged order never skips an entry; the cursor resumes every source
     * where its last kept entry began. The first page also answers the tail token for live updates.
     *
     * @param list<string> $sources
     * @param array{levels: list<string>, q: string, request: string, since: string, limit: int} $filters
     * @return array{items: list<array<string, string>>, next_cursor: ?string, tail?: string, missing: list<string>}
     */
    public function timeline(array $sources, array $filters, ?string $cursor = null): array
    {
        $positions = $cursor === null ? [] : $this->decode($cursor, 'c');
        if ($cursor !== null && array_diff(array_keys($positions), $sources) !== []) {
            throw new InvalidArgumentException('The cursor belongs to another view.');
        }
        $budget = count($sources) > 1 ? self::TIMELINE_BUDGET : self::SOURCE_BUDGET;
        $reads = [];
        $missing = [];
        foreach ($sources as $source) {
            if (($positions[$source] ?? null) === 'end') {
                continue;
            }
            if ($this->path($source, 0) === null || !is_file((string) $this->path($source, 0))) {
                $missing[] = $source;
            }
            $reads[$source] = $this->readSource($source, $filters, $positions[$source] ?? null, $budget);
        }

        // The newest "oldest entry read" among sources with more to read: nothing older than it is certain yet. A source
        // whose budget ran out before it found any entry (a large file of untimed lines) sets no bound: it would
        // otherwise hold back every other source and answer an empty page; its cursor still moves past the read block.
        $cutoff = '';
        foreach ($reads as $read) {
            if (!$read['finished'] && $read['rows'] !== []) {
                $cutoff = max($cutoff, end($read['rows'])['ts']);
            }
        }
        $all = [];
        foreach ($reads as $read) {
            foreach ($read['rows'] as $row) {
                if ($row['ts'] >= $cutoff) {
                    $all[] = $row;
                }
            }
        }
        usort($all, static fn (array $a, array $b): int => [$b['ts'], $b['source']] <=> [$a['ts'], $a['source']]);
        $items = array_slice($all, 0, $filters['limit']);

        $next = $positions;
        foreach ($reads as $source => $read) {
            $taken = array_values(array_filter($items, static fn (array $row): bool => $row['source'] === $source));
            if ($read['finished'] && count($taken) === count($read['rows'])) {
                $next[$source] = 'end';
            } elseif ($taken !== []) {
                $next[$source] = end($taken)['pos'];
            } elseif ($read['rows'] === [] && $read['resume'] !== null) {
                // A budget-bound read that found no entry still moves on, so Load older always makes progress.
                $next[$source] = $read['resume'];
            }
        }
        $more = array_filter($sources, static fn (string $source): bool => ($next[$source] ?? null) !== 'end');
        $answer = [
            'items' => array_map(static function (array $row): array {
                unset($row['pos']);

                return $row;
            }, $items),
            'next_cursor' => $more === [] ? null : $this->encode('c', array_intersect_key($next + array_fill_keys($sources, null), array_flip($sources))),
            'missing' => $missing,
        ];
        if ($cursor === null) {
            $tail = [];
            foreach ($sources as $source) {
                $tail[$source] = $reads[$source]['tail'] ?? null;
            }
            $answer['tail'] = $this->encode('t', $tail);
        }

        return $answer;
    }

    /**
     * The entries appended since a tail token, newest first, with the next token. refresh lists the sources whose
     * file was rotated or cut since, and gap says some new entries were skipped (more than the limit or the budget).
     *
     * @param array{levels: list<string>, q: string, request: string, since: string, limit: int} $filters
     * @return array{items: list<array<string, string>>, tail: string, gap: bool, refresh: list<string>}
     */
    public function tail(string $token, array $filters): array
    {
        $marks = $this->decode($token, 't');
        $rows = [];
        $gap = false;
        $refresh = [];
        foreach ($marks as $source => $mark) {
            $path = $this->path($source, 0);
            $handle = $path !== null && is_file($path) ? @fopen($path, 'rb') : false;
            if ($handle === false) {
                if ($mark !== null) {
                    $refresh[] = $source;
                }
                continue;
            }
            try {
                $size = (int) fstat($handle)['size'];
                if ($mark !== null && ($size < $mark[3] || !$this->sameHead($handle, $size, $mark))) {
                    $refresh[] = $source;
                    continue;
                }
                $from = $mark === null ? 0 : $mark[3];
                if ($size - $from > self::SOURCE_BUDGET) {
                    $from = $size - self::SOURCE_BUDGET;
                    $gap = true;
                }
                fseek($handle, $from);
                $buffer = $size > $from ? (string) fread($handle, $size - $from) : '';
                $complete = strrpos($buffer, "\n");
                $buffer = $complete === false ? '' : substr($buffer, 0, $complete + 1);
                if ($gap && $from > 0 && ($cut = strpos($buffer, "\n")) !== false) {
                    $buffer = substr($buffer, $cut + 1);
                }
                $entry = null;
                foreach (explode("\n", rtrim($buffer, "\n")) as $line) {
                    if ($line === '') {
                        continue;
                    }
                    $header = $this->header($source, $line);
                    if ($header !== null) {
                        if ($entry !== null) {
                            $rows[] = $entry;
                        }
                        $entry = $header;
                    } elseif ($entry !== null) {
                        $entry = $this->attach($entry, [$line]);
                    }
                }
                if ($entry !== null) {
                    $rows[] = $entry;
                }
                $marks[$source] = $this->mark($handle, $from + ($complete === false ? 0 : $complete + 1));
            } finally {
                fclose($handle);
            }
        }
        $rows = array_values(array_filter(array_map(fn (array $row): array => $this->finish($row), $rows),
            fn (array $row): bool => $this->matches($row, $filters)));
        usort($rows, static fn (array $a, array $b): int => [$b['ts'], $b['source']] <=> [$a['ts'], $a['source']]);
        if (count($rows) > $filters['limit']) {
            $gap = true;
            $rows = array_slice($rows, 0, $filters['limit']);
        }

        return ['items' => array_map(static function (array $row): array {
            unset($row['pos']);

            return $row;
        }, $rows), 'tail' => $this->encode('t', $marks), 'gap' => $gap, 'refresh' => $refresh];
    }

    /**
     * Reads one source newest first from a position (or the end) until the row limit, the since bound or the budget.
     *
     * @param array{levels: list<string>, q: string, request: string, since: string, limit: int} $filters
     * @param array{0: int, 1: string, 2: int, 3: int}|null $position generation, head hash, head length, offset
     * @return array{rows: list<array<string, mixed>>, finished: bool, resume: ?array, tail: ?array}
     */
    private function readSource(string $source, array $filters, ?array $position, int $budget): array
    {
        $generation = 0;
        $end = null;
        if ($position !== null) {
            [$generation, $end] = $this->locate($source, $position);
        }
        $startedAt = [$generation];
        $rows = [];
        $tail = null;
        for (; $generation < self::GENERATIONS; $generation++, $end = null) {
            $path = $this->path($source, $generation);
            $handle = $path !== null && is_file($path) ? @fopen($path, 'rb') : false;
            if ($handle === false) {
                continue;
            }
            try {
                $size = (int) fstat($handle)['size'];
                if ($end === null) {
                    // The newest file may end in a line still being written; it is read whole by the next tail.
                    $end = $generation === 0 ? $this->lastLineEnd($handle, $size) : $size;
                    if ($generation === 0 && $position === null) {
                        $tail = $this->mark($handle, $end);
                    }
                }
                $mark = $this->mark($handle, $end);
                $pending = [];
                $carry = '';
                $boundary = $end;
                while ($end > 0) {
                    if ($budget <= 0) {
                        // Resume above the last whole entry; when none was found since the cursor, skip the unread block.
                        $stuck = $generation === $startedAt[0] && $boundary === $mark[3];
                        $resume = [$generation, $mark[1], $mark[2], $stuck ? $end : $boundary];

                        return ['rows' => $rows, 'finished' => false, 'resume' => $resume, 'tail' => $tail];
                    }
                    $length = min(self::WINDOW, $end, $budget);
                    $start = $end - $length;
                    fseek($handle, $start);
                    $buffer = (string) fread($handle, $length) . $carry;
                    $budget -= $length;
                    $lines = explode("\n", $buffer);
                    // The first piece may be the tail of an older line; it is read again with the next window.
                    $first = $start > 0 ? (string) array_shift($lines) : '';
                    $offset = $start > 0 ? $start + strlen($first) + 1 : 0;
                    $carry = strlen($first) > self::MAX_LINE * 4 ? '' : $first;
                    $offsets = [];
                    foreach ($lines as $line) {
                        $offsets[] = $offset;
                        $offset += strlen($line) + 1;
                    }
                    for ($index = count($lines) - 1; $index >= 0; $index--) {
                        $line = rtrim($lines[$index], "\r");
                        if ($line === '') {
                            continue;
                        }
                        $header = $this->header($source, substr($line, 0, self::MAX_LINE));
                        if ($header === null) {
                            if (count($pending) < self::MAX_DETAIL_LINES) {
                                $pending[] = substr($line, 0, self::MAX_LINE);
                            }
                            continue;
                        }
                        $row = $this->finish($this->attach($header, array_reverse($pending)));
                        $pending = [];
                        $boundary = $offsets[$index];
                        $row['pos'] = [$generation, $mark[1], $mark[2], $boundary];
                        if ($filters['since'] !== '' && $row['ts'] < $filters['since']) {
                            return ['rows' => $rows, 'finished' => true, 'resume' => null, 'tail' => $tail];
                        }
                        if ($this->matches($row, $filters)) {
                            $rows[] = $row;
                            if (count($rows) >= $filters['limit']) {
                                return ['rows' => $rows, 'finished' => false, 'resume' => $row['pos'], 'tail' => $tail];
                            }
                        }
                    }
                    $end = $start;
                }
            } finally {
                fclose($handle);
            }
        }

        return ['rows' => $rows, 'finished' => true, 'resume' => null, 'tail' => $tail];
    }

    /**
     * Finds the generation a cursor position now lives in: rotation renames a file one step older, so the same head is
     * looked for there too.
     *
     * @param array{0: int, 1: string, 2: int, 3: int} $position
     * @return array{0: int, 1: int}
     */
    private function locate(string $source, array $position): array
    {
        for ($generation = $position[0]; $generation < min(self::GENERATIONS, $position[0] + 2); $generation++) {
            $path = $this->path($source, $generation);
            $handle = $path !== null && is_file($path) ? @fopen($path, 'rb') : false;
            if ($handle === false) {
                continue;
            }
            try {
                $size = (int) fstat($handle)['size'];
                if ($size >= $position[3] && $this->sameHead($handle, $size, $position)) {
                    return [$generation, $position[3]];
                }
            } finally {
                fclose($handle);
            }
        }

        throw new ServerLogRefresh();
    }

    /**
     * A position: generation (set by the caller), hash and length of the file's first bytes, offset.
     *
     * @param resource $handle
     * @return array{0: int, 1: string, 2: int, 3: int}
     */
    private function mark($handle, int $offset): array
    {
        $length = min(self::HEAD, (int) fstat($handle)['size']);
        fseek($handle, 0);
        $head = $length > 0 ? (string) fread($handle, $length) : '';

        return [0, substr(hash('sha256', $head), 0, 16), $length, $offset];
    }

    /** @param resource $handle */
    private function sameHead($handle, int $size, array $mark): bool
    {
        if ($size < $mark[2]) {
            return false;
        }
        fseek($handle, 0);
        $head = $mark[2] > 0 ? (string) fread($handle, $mark[2]) : '';

        return hash_equals($mark[1], substr(hash('sha256', $head), 0, 16));
    }

    /** @param resource $handle */
    private function lastLineEnd($handle, int $size): int
    {
        if ($size === 0) {
            return 0;
        }
        $length = min($size, self::MAX_LINE);
        fseek($handle, $size - $length);
        $cut = strrpos((string) fread($handle, $length), "\n");

        return $cut === false ? ($length === $size ? 0 : $size) : $size - $length + $cut + 1;
    }

    /**
     * Recognises the line that opens an entry, in the formats the server's logs use:
     * SYNTH's Logger ("[2026-…+00:00] [warn] [rid=…] [classifier] [file:line] text"), PHP's error_log ("[09-Dec-2026 10:00:00 UTC] PHP …"),
     * Apache ("[Wed Dec 09 10:00:00.1 2026] [core:error] …") and a line or "== … START" marker that starts with an ISO time.
     *
     * @return array<string, string>|null
     */
    private function header(string $source, string $line): ?array
    {
        $row = null;
        if (preg_match('/\A\[(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)\] \[(error|warn|info|debug|trace)\] (?:\[rid=([A-Za-z0-9_.:-]{1,80})\] )?\[([^\]]{0,80})\] (?:\[([^\]\s]{1,120}:\d+)\] )?(.*)\z/s', $line, $m) === 1) {
            $row = ['time' => $m[1], 'severity' => $m[2] === 'trace' ? 'debug' : $m[2], 'component' => $m[4], 'request_id' => $m[3], 'where' => $m[5], 'message' => $m[6]];
        } elseif (preg_match('/\A\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2})(?: ([A-Za-z_\/+-]{1,40}))?\] (.*)\z/s', $line, $m) === 1) {
            $severity = preg_match('/\APHP (?:Fatal|Parse|Recoverable fatal) error/i', $m[3]) === 1 ? 'error'
                : (preg_match('/\APHP Warning/i', $m[3]) === 1 ? 'warn' : (preg_match('/\APHP (?:Notice|Deprecated)/i', $m[3]) === 1 ? 'info' : 'error'));
            $row = ['time' => $m[1] . ' ' . ($m[2] !== '' ? $m[2] : 'UTC'), 'severity' => $severity, 'component' => 'php', 'message' => $m[3]];
        } elseif (preg_match('/\A\[[A-Za-z]{3} ([A-Za-z]{3}) (\d{2}) (\d{2}:\d{2}:\d{2})(?:\.\d+)? (\d{4})\] \[(?:[a-z_]+:)?([a-z0-9]+)\] (.*)\z/s', $line, $m) === 1) {
            $severity = match (true) {
                in_array($m[5], ['emerg', 'alert', 'crit', 'error'], true) => 'error',
                $m[5] === 'warn' => 'warn',
                in_array($m[5], ['notice', 'info'], true) => 'info',
                default => 'debug',
            };
            $row = ['time' => "{$m[2]} {$m[1]} {$m[4]} {$m[3]}", 'severity' => $severity, 'component' => 'apache', 'message' => $m[6]];
        } elseif (preg_match('/\A\[([A-Z][A-Z0-9_-]{1,40})\] (\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2}))\s+(.*)\z/s', $line, $m) === 1) {
            // A tagged service line: "[WORKER-SUPERVISOR] 2026-12-20T17:43:13Z {…}".
            $severity = preg_match('/"status"\s*:\s*"(?:failed|error)"|"units_failed"\s*:\s*[1-9]/', $m[3]) === 1 ? 'warn' : 'info';
            $row = ['time' => $m[2], 'severity' => $severity, 'component' => strtolower($m[1]), 'message' => $m[3]];
        } elseif (preg_match('/\A(?:==+ )?(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)(?:\s+(.*))?\z/s', $line, $m) === 1) {
            $message = trim($m[2] ?? '');
            $severity = preg_match('/\A\[?(error|fatal|critical)\b/i', $message) === 1 ? 'error'
                : (preg_match('/\A\[?warn(?:ing)?\b/i', $message) === 1 ? 'warn' : (preg_match('/\A\[?debug\b/i', $message) === 1 ? 'debug' : 'info'));
            $row = ['time' => $m[1], 'severity' => $severity, 'component' => $source, 'message' => $message];
        }
        if ($row === null) {
            return null;
        }
        try {
            $time = new DateTimeImmutable($row['time']);
        } catch (\Exception) {
            return null;
        }
        unset($row['time']);

        return ['source' => $source, 'ts' => $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z')] + $row;
    }

    /** @param list<string> $lines */
    private function attach(array $row, array $lines): array
    {
        if ($lines === []) {
            return $row;
        }
        $detail = trim(($row['detail'] ?? '') . "\n" . implode("\n", $lines), "\n");
        $row['detail'] = strlen($detail) > self::MAX_DETAIL ? mb_strcut($detail, 0, self::MAX_DETAIL, 'UTF-8') . '…' : $detail;

        return $row;
    }

    /** Redacts and bounds every text field, and drops empty optional fields. */
    private function finish(array $row): array
    {
        foreach (['component', 'request_id', 'where', 'message', 'detail'] as $key) {
            if (!isset($row[$key]) || $row[$key] === '') {
                unset($row[$key]);
                continue;
            }
            $text = self::redact($row[$key]);
            $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', ' ', $text) ?? '';
            $max = $key === 'detail' ? self::MAX_DETAIL : ($key === 'message' ? self::MAX_MESSAGE : 120);
            $row[$key] = mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max, 'UTF-8') . '…' : $text;
        }
        $row['message'] ??= '';

        return $row;
    }

    /**
     * Logger's redaction, plus URL user info, JWTs and code-host access tokens, which old log lines can hold.
     */
    public static function redact(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = Logger::redact($text);
        $result = preg_replace([
            '~([a-z][a-z0-9+.-]*://)[^/\s:@]+:[^/\s@]+@~i',
            '~\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}~',
            '~\b(?:gh[pousr]|github_pat)_[A-Za-z0-9_]{20,}~',
            '~\bsk-[A-Za-z0-9_-]{16,}~',
        ], ['$1[REDACTED]@', '[REDACTED]', '[REDACTED]', '[REDACTED]'], $text);

        // A pattern failure must never let the original text through.
        return is_string($result) ? $result : '[REDACTED]';
    }

    /** @param array{levels: list<string>, q: string, request: string, since: string, limit: int} $filters */
    private function matches(array $row, array $filters): bool
    {
        if ($filters['levels'] !== [] && !in_array($row['severity'], $filters['levels'], true)) {
            return false;
        }
        if (($filters['component'] ?? '') !== '' && strtolower($row['component'] ?? '') !== $filters['component']) {
            return false;
        }
        if ($filters['request'] !== '' && strtolower($row['request_id'] ?? '') !== $filters['request']
            && !str_contains(strtolower($row['message'] . "\n" . ($row['detail'] ?? '')), $filters['request'])) {
            return false;
        }
        if ($filters['q'] === '') {
            return true;
        }
        foreach (['message', 'detail', 'component', 'where', 'request_id'] as $key) {
            if (isset($row[$key]) && str_contains(mb_strtolower($row[$key], 'UTF-8'), $filters['q'])) {
                return true;
            }
        }

        return false;
    }

    private function path(string $source, int $generation): ?string
    {
        if (!isset(self::SOURCES[$source]) || $generation < 0 || $generation >= self::GENERATIONS || is_link($this->directory)) {
            return null;
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . self::SOURCES[$source][0] . ($generation === 0 ? '' : '.' . $generation);

        return is_link($path) ? null : $path;
    }

    /** Packs per-source positions so the client cannot point a read at another file. */
    private function encode(string $kind, array $positions): string
    {
        return rtrim(strtr(base64_encode(json_encode(['v' => 1, 'k' => $kind, 'p' => (object) $positions], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array<string, array{0: int, 1: string, 2: int, 3: int}|string|null> */
    private function decode(string $token, string $kind): array
    {
        $json = strlen($token) <= 8192 && preg_match('/\A[A-Za-z0-9_-]+\z/', $token) === 1 ? base64_decode(strtr($token, '-_', '+/'), true) : false;
        $data = $json === false ? null : json_decode($json, true, 5);
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || ($data['k'] ?? null) !== $kind || !is_array($data['p'] ?? null)) {
            throw new InvalidArgumentException('Invalid log position.');
        }
        foreach ($data['p'] as $source => $position) {
            $valid = isset(self::SOURCES[$source]) && ($position === null || ($kind === 'c' && $position === 'end')
                || (is_array($position) && array_is_list($position) && count($position) === 4
                    && is_int($position[0]) && $position[0] >= 0 && $position[0] < self::GENERATIONS
                    && is_string($position[1]) && preg_match('/\A[0-9a-f]{16}\z/', $position[1]) === 1
                    && is_int($position[2]) && $position[2] >= 0 && $position[2] <= self::HEAD
                    && is_int($position[3]) && $position[3] >= 0));
            if (!$valid) {
                throw new InvalidArgumentException('Invalid log position.');
            }
        }

        return $data['p'];
    }
}
