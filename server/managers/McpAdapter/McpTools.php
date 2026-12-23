<?php

/**
 * The tools a local agent may call, and the edit API route (or read-only ServerLogTools tool) each one becomes.
 *
 * Every tool is declared once in TOOLS: its description, whether it writes and the JSON Schema of its arguments. The
 * same schema is shown to the agent and used to check a call before any route runs. A tool never touches data itself:
 * it asks for a route ("GET edit/npc/12") and reports what the route answered, refusals included.
 *
 * SYNTH keeps one loaded playthrough in its core tables (a load swaps them), so the tools need no playthrough id: they
 * always see the playthrough the server has loaded. World knowledge tools see only the articles added on this server
 * (source_kind "custom"), as chevo's knowledge tools see only its custom additions; bundled articles stay out of reach.
 */
declare(strict_types=1);

namespace Synth\Managers\McpAdapter;

use Closure;
use InvalidArgumentException;

final class McpTools
{
    public const MAX_LIMIT = 50;
    public const DEFAULT_LIMIT = 20;
    public const MAX_OFFSET = 1000000;
    public const MAX_SEARCH = 128;
    public const MAX_TEXT = 4000;
    public const MAX_TAGS = 500;
    public const MAX_RECORD_ID = 2147483647;

    // Columns each answer keeps; no other column of these entities is returned or written.
    private const MEMORY_LIST_COLUMNS = ['rowid', 'summary', 'tags', 'companions', 'source_type', 'status', 'revision', 'topic', 'location', 'gamets'];
    private const NPC_LIST_COLUMNS = ['id', 'npc_name', 'occupation'];
    private const BIOGRAPHY_COLUMNS = ['npc_static_bio', 'personality', 'appearance', 'occupation'];
    private const KNOWLEDGE_LIST_COLUMNS = ['entry_id', 'topic', 'aliases', 'category', 'tags', 'is_active'];
    private const KNOWLEDGE_COLUMNS = ['entry_id', 'topic', 'canonical_topic', 'aliases', 'category', 'tags', 'topic_desc', 'topic_desc_basic',
        'knowledge_class', 'knowledge_class_basic', 'is_active', 'updated_at'];
    private const KNOWLEDGE_WRITABLE = ['aliases', 'category', 'tags', 'topic_desc', 'topic_desc_basic'];

    private const LIMIT = ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Page size, 20 by default.'];
    private const OFFSET = ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_OFFSET, 'description' => 'Records to skip.'];
    private const SEARCH = ['type' => 'string', 'maxLength' => self::MAX_SEARCH, 'description' => 'Search text, matched anywhere in the text columns.'];
    private const RECORD_ID = ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_RECORD_ID];
    private const TEXT = ['type' => 'string', 'maxLength' => self::MAX_TEXT];
    private const TAGS = ['type' => 'string', 'maxLength' => self::MAX_TAGS];
    private const CLEARABLE_TEXT = ['type' => ['string', 'null'], 'maxLength' => self::MAX_TEXT];
    private const CLEARABLE_TAGS = ['type' => ['string', 'null'], 'maxLength' => self::MAX_TAGS];
    // MCP tool name => ServerLogTools tool name. The request-log tools of ServerLogTools are not offered, as in chevo.
    private const LOG_TOOLS = ['server_log_overview' => 'overview', 'server_log_read' => 'read_log', 'server_log_trace' => 'trace_request'];

    /**
     * Every tool. "one_of" names arguments of which a call must give at least one; it is not part of the schema.
     */
    private const TOOLS = [
        'memory_list' => [
            'description' => 'Lists memories of the loaded playthrough, newest first. Route: GET /edit/memory.',
            'properties' => [
                'q' => self::SEARCH,
                'source' => ['type' => 'string', 'maxLength' => self::MAX_SEARCH, 'description' => 'Exact source type, such as "diary".'],
                'status' => ['type' => 'string', 'enum' => ['active', 'forgotten'], 'description' => 'active (default) or forgotten.'],
                'limit' => self::LIMIT,
                'offset' => self::OFFSET,
            ],
        ],
        'memory_read' => [
            'description' => 'Reads one memory of the loaded playthrough in full. Route: GET /edit/memory/{memory_id}.',
            'properties' => ['memory_id' => self::RECORD_ID],
            'required' => ['memory_id'],
        ],
        'event_list' => [
            'description' => 'Lists recorded events of the loaded playthrough (dialogue, actions, books read), newest first. '
                . 'Route: GET /edit/context-event.',
            'properties' => [
                'event_type' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Exact event type.'],
                'q' => self::SEARCH,
                'limit' => self::LIMIT,
                'offset' => self::OFFSET,
            ],
        ],
        'event_read' => [
            'description' => 'Reads one recorded event of the loaded playthrough. Route: GET /edit/context-event/{event_id}.',
            'properties' => ['event_id' => self::RECORD_ID],
            'required' => ['event_id'],
        ],
        'npc_list' => [
            'description' => 'Finds NPCs by name or other text; returns id, npc_name and occupation. Route: GET /edit/npc.',
            'properties' => ['q' => self::SEARCH, 'limit' => self::LIMIT, 'offset' => self::OFFSET],
        ],
        'npc_biography_read' => [
            'description' => 'Reads one NPC\'s biography: background, personality, appearance and occupation. Route: GET /edit/npc/{npc_id}.',
            'properties' => ['npc_id' => self::RECORD_ID],
            'required' => ['npc_id'],
        ],
        'knowledge_list' => [
            'description' => 'Lists the world knowledge articles added on this server. Route: GET /edit/worldknowledge-article.',
            'properties' => ['q' => self::SEARCH, 'limit' => self::LIMIT, 'offset' => self::OFFSET],
        ],
        'knowledge_read' => [
            'description' => 'Reads one world knowledge article added on this server. Route: GET /edit/worldknowledge-article/{entry_id}.',
            'properties' => ['entry_id' => self::RECORD_ID],
            'required' => ['entry_id'],
        ],
        'server_log_overview' => [
            'description' => 'Read-only diagnostics: error and warning counts of the last hour in the main server logs, with the newest '
                . 'errors. Credentials are redacted.',
            'properties' => [],
        ],
        'server_log_read' => [
            'description' => 'Read-only diagnostics: reads one server log newest first (the sources of the Server Logs page). '
                . 'Credentials are redacted.',
            'properties' => [
                'source' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 32, 'description' => 'Log ID, such as "synth".'],
                'levels' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Comma list of error, warn, info, debug.'],
                'query' => ['type' => 'string', 'maxLength' => 80, 'description' => 'Search text.'],
                'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10080, 'description' => 'Only entries from the last N minutes.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'description' => 'Rows, 30 by default.'],
            ],
            'required' => ['source'],
        ],
        'server_log_trace' => [
            'description' => 'Read-only diagnostics: every server log entry of one request id across the main logs.',
            'properties' => ['id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80]],
            'required' => ['id'],
        ],
        'memory_update' => [
            'write' => true,
            'description' => 'WRITES. Changes the summary or tags of one memory; the change is recorded and can be undone on the '
                . 'Memories page. Route: the memory read, then the memory edit of /edit/memory-edits.',
            'properties' => ['memory_id' => self::RECORD_ID, 'summary' => self::TEXT, 'tags' => self::TAGS],
            'required' => ['memory_id'],
            'one_of' => ['summary', 'tags'],
        ],
        'npc_biography_update' => [
            'write' => true,
            'description' => 'WRITES. Changes biography fields of one NPC; fields left out are kept. Route: PATCH /edit/npc/{npc_id}.',
            'properties' => [
                'npc_id' => self::RECORD_ID,
                'npc_static_bio' => self::TEXT,
                'personality' => self::TEXT,
                'appearance' => self::TEXT,
                'occupation' => ['type' => 'string', 'maxLength' => 255],
            ],
            'required' => ['npc_id'],
            'one_of' => self::BIOGRAPHY_COLUMNS,
        ],
        'knowledge_create' => [
            'write' => true,
            'description' => 'WRITES. Adds a world knowledge article for a topic that has none added on this server yet. '
                . 'Route: POST /edit/worldknowledge-article.',
            'properties' => [
                'topic' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'description' => 'The topic; text after a comma is ignored for matching.'],
                'aliases' => self::TAGS,
                'category' => ['type' => 'string', 'maxLength' => 128],
                'tags' => self::TAGS,
                'topic_desc' => self::TEXT,
                'topic_desc_basic' => self::TEXT,
            ],
            'required' => ['topic'],
            'one_of' => ['topic_desc', 'topic_desc_basic'],
        ],
        'knowledge_update' => [
            'write' => true,
            'description' => 'WRITES. Changes fields of a world knowledge article added on this server; null clears a field. '
                . 'Route: PATCH /edit/worldknowledge-article/{entry_id}.',
            'properties' => [
                'entry_id' => self::RECORD_ID,
                'aliases' => self::TAGS,
                'category' => ['type' => ['string', 'null'], 'maxLength' => 128],
                'tags' => self::CLEARABLE_TAGS,
                'topic_desc' => self::CLEARABLE_TEXT,
                'topic_desc_basic' => self::CLEARABLE_TEXT,
            ],
            'required' => ['entry_id'],
            'one_of' => self::KNOWLEDGE_WRITABLE,
        ],
    ];

    /**
     * @param Closure(string, string, array<string, mixed>, ?array<string, mixed>): array{status: int, body: array<string, mixed>} $routes
     *        Runs a route; EditRoutes::request() in the server.
     * @param (Closure(string, array<string, mixed>): array{summary: string, text: string})|null $logTools
     *        Runs a ServerLogTools tool; null when the server logs cannot be read.
     */
    public function __construct(
        private readonly Closure $routes,
        private readonly bool $allowWrites,
        private readonly ?Closure $logTools = null
    ) {
    }

    /**
     * Returns whether a tool of that name exists, callable or not.
     */
    public static function exists(string $name): bool
    {
        return array_key_exists($name, self::TOOLS);
    }

    /**
     * Lists the tools the agent may call now: the write tools only when writing is switched on.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach (self::TOOLS as $name => $tool) {
            if (($tool['write'] ?? false) && !$this->allowWrites) {
                continue;
            }
            $definitions[] = [
                'name' => $name,
                'description' => $tool['description'],
                'inputSchema' => [
                    'type' => 'object',
                    // An empty map must stay a JSON object.
                    'properties' => $tool['properties'] === [] ? new \stdClass() : $tool['properties'],
                    'required' => $tool['required'] ?? [],
                    'additionalProperties' => false,
                ],
            ];
        }

        return $definitions;
    }

    /**
     * Checks a call, runs its route and returns the data for the agent.
     *
     * @param array<mixed> $arguments
     * @return array<string, mixed>
     * @throws ToolRefusal when the call is not allowed, an argument is wrong, or the route refuses.
     */
    public function call(string $name, array $arguments): array
    {
        $tool = self::TOOLS[$name];
        if (($tool['write'] ?? false) && !$this->allowWrites) {
            throw new ToolRefusal('read_only: the local administrator has not allowed MCP edits.');
        }
        $this->checkArguments($tool, $arguments);
        if (isset(self::LOG_TOOLS[$name])) {
            return $this->serverLogs(self::LOG_TOOLS[$name], $arguments);
        }
        $page =['limit' => (string) ($arguments['limit'] ?? self::DEFAULT_LIMIT)];
        if (isset($arguments['offset'])) {
            $page['offset'] = (string) $arguments['offset'];
        }
        $search = isset($arguments['q']) && $arguments['q'] !== '' ? ['q' => $arguments['q']] : [];

        switch ($name) {
            case 'memory_list':
                $filter = ['status' => $arguments['status'] ?? 'active'];
                if (isset($arguments['source'])) {
                    $filter['source_type'] = $arguments['source'];
                }
                return $this->listOf('edit/memory', ['filter' => $filter, 'order' => '-rowid'] + $search + $page, self::MEMORY_LIST_COLUMNS);
            case 'memory_read':
                return $this->route('GET', 'edit/memory/' . $arguments['memory_id']);
            case 'memory_update':
                // The read gives the revision the edit is made at; MemoryEditor refuses it if the memory changed meanwhile
                // and writes the edit audit (channel mcp), so the change can be undone on the Memories page.
                $read = $this->route('GET', 'edit/memory/' . $arguments['memory_id']);
                $this->route('PATCH', 'edit/memory-edits/' . $arguments['memory_id'], [], [
                    'revision' => (int) ($read['item']['revision'] ?? 0),
                    'fields' => $this->only($arguments, ['summary', 'tags']),
                ]);
                return $this->route('GET', 'edit/memory/' . $arguments['memory_id']);
            case 'event_list':
                $filter = isset($arguments['event_type']) ? ['filter' => ['type' => $arguments['event_type']]] : [];
                return $this->route('GET', 'edit/context-event', $filter + ['order' => '-rowid'] + $search + $page);
            case 'event_read':
                return $this->route('GET', 'edit/context-event/' . $arguments['event_id']);
            case 'npc_list':
                return $this->listOf('edit/npc', ['order' => 'npc_name'] + $search + $page, self::NPC_LIST_COLUMNS);
            case 'npc_biography_read':
                return $this->biography($this->route('GET', 'edit/npc/' . $arguments['npc_id']));
            case 'npc_biography_update':
                return $this->biography($this->route('PATCH', 'edit/npc/' . $arguments['npc_id'], [],
                    $this->only($arguments, self::BIOGRAPHY_COLUMNS)));
            case 'knowledge_list':
                return $this->listOf('edit/worldknowledge-article', ['filter' => ['source_kind' => 'custom'], 'order' => 'topic'] + $search + $page,
                    self::KNOWLEDGE_LIST_COLUMNS);
            case 'knowledge_read':
                return ['item' => $this->only($this->customArticle($arguments['entry_id']), self::KNOWLEDGE_COLUMNS)];
            case 'knowledge_create':
                // The World Knowledge page matches a topic by its first comma-separated part; a client of the edit API
                // sends that canonical topic itself, and so does this tool.
                $canonical = trim(explode(',', $arguments['topic'])[0]);
                if ($canonical === '') {
                    throw new ToolRefusal('invalid_argument: "topic" must start with a name.');
                }
                $answer = $this->route('POST', 'edit/worldknowledge-article', [],
                    ['topic' => $arguments['topic'], 'canonical_topic' => $canonical] + $this->only($arguments, self::KNOWLEDGE_WRITABLE));
                return ['item' => $this->only($answer['item'] ?? [], self::KNOWLEDGE_COLUMNS)];
            default:
                // knowledge_update: bundled articles are refused before anything is written.
                $this->customArticle($arguments['entry_id']);
                $answer = $this->route('PATCH', 'edit/worldknowledge-article/' . $arguments['entry_id'], [],
                    $this->only($arguments, self::KNOWLEDGE_WRITABLE));
                return ['item' => $this->only($answer['item'] ?? [], self::KNOWLEDGE_COLUMNS)];
        }
    }

    /**
     * Runs a read-only server log tool; a refused argument refuses the call. The page link is left out.
     *
     * @param array<string, mixed> $arguments
     * @return array{summary: string, text: string}
     */
    private function serverLogs(string $tool, array $arguments): array
    {
        if ($this->logTools === null) {
            throw new ToolRefusal('unavailable: the server logs cannot be read.', 503);
        }
        try {
            $result = ($this->logTools)($tool, $arguments);
        } catch (InvalidArgumentException $exception) {
            throw new ToolRefusal('invalid_argument: ' . $exception->getMessage());
        }

        return ['summary' => $result['summary'], 'text' => $result['text']];
    }

    /**
     * Runs a route and returns its body, or refuses with the route's own status and message.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function route(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $answer = ($this->routes)($method, $path, $query, $body);
        if ($answer['status'] >= 400) {
            $error = $answer['body']['error'] ?? null;
            throw new ToolRefusal(is_string($error) ? $error : 'The route refused the request.', $answer['status']);
        }

        return $answer['body'];
    }

    /**
     * Runs a list route and keeps the named columns of each item.
     *
     * @param array<string, mixed> $query
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private function listOf(string $path, array $query, array $columns): array
    {
        $answer = $this->route('GET', $path, $query);
        $answer['items'] = array_map(fn (array $item): array => $this->only($item, $columns), $answer['items'] ?? []);

        return $answer;
    }

    /**
     * Reads a world knowledge article and hides it unless it was added on this server.
     *
     * @return array<string, mixed>
     */
    private function customArticle(int $entryId): array
    {
        $item = $this->route('GET', 'edit/worldknowledge-article/' . $entryId)['item'] ?? [];
        if (($item['source_kind'] ?? null) !== 'custom') {
            throw new ToolRefusal('No world knowledge article added on this server has this entry_id.', 404);
        }

        return $item;
    }

    /**
     * Reduces an NPC record to its identity and biography columns.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function biography(array $answer): array
    {
        return ['item' => $this->only($answer['item'] ?? [], ['id', 'npc_name', ...self::BIOGRAPHY_COLUMNS])];
    }

    /**
     * Returns the named entries of an array that are present, null values included.
     *
     * @param array<string, mixed> $values
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function only(array $values, array $names): array
    {
        return array_intersect_key($values, array_flip($names));
    }

    /**
     * Refuses a call whose arguments do not fit the tool's schema, naming the argument at fault.
     *
     * Only the schema words the tools use are checked: type, minimum, maximum, minLength, maxLength and enum.
     *
     * @param array<string, mixed> $tool
     * @param array<mixed> $arguments
     */
    private function checkArguments(array $tool, array $arguments): void
    {
        foreach ($arguments as $name => $value) {
            $schema = is_string($name) ? ($tool['properties'][$name] ?? null) : null;
            if ($schema === null) {
                throw new ToolRefusal('invalid_argument: unknown argument "' . mb_substr((string) $name, 0, 64) . '".');
            }
            $this->checkValue($name, $value, $schema);
        }
        foreach ($tool['required'] ?? [] as $name) {
            if (!array_key_exists($name, $arguments)) {
                throw new ToolRefusal("invalid_argument: \"{$name}\" is required.");
            }
        }
        $oneOf = $tool['one_of'] ?? [];
        if ($oneOf !== [] && array_intersect_key($arguments, array_flip($oneOf)) === []) {
            throw new ToolRefusal('invalid_argument: give at least one of ' . implode(', ', $oneOf) . '.');
        }
    }

    /**
     * Checks one argument against its schema.
     *
     * @param array<string, mixed> $schema
     */
    private function checkValue(string $name, mixed $value, array $schema): void
    {
        $types = (array) $schema['type'];
        if ($value === null && in_array('null', $types, true)) {
            return;
        }
        if (in_array('integer', $types, true)) {
            if (!is_int($value) || $value < $schema['minimum'] || $value > $schema['maximum']) {
                throw new ToolRefusal("invalid_argument: \"{$name}\" must be a whole number from {$schema['minimum']} to {$schema['maximum']}.");
            }
            return;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new ToolRefusal("invalid_argument: \"{$name}\" must be text.");
        }
        if (isset($schema['enum'])) {
            if (!in_array($value, $schema['enum'], true)) {
                throw new ToolRefusal("invalid_argument: \"{$name}\" must be one of " . implode(', ', $schema['enum']) . '.');
            }
            return;
        }
        $length = mb_strlen($value);
        if ($length > $schema['maxLength'] || $length < ($schema['minLength'] ?? 0)) {
            throw new ToolRefusal("invalid_argument: \"{$name}\" must be " . ($schema['minLength'] ?? 0) . " to {$schema['maxLength']} characters.");
        }
    }
}
