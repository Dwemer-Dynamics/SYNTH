<?php

/**
 * Performs an edit API route inside this process and returns its status and JSON body.
 *
 * The MCP tools speak in routes ("GET edit/npc/12"). The server cannot call its own address reliably, and the edit
 * script answers by sending output, so this class runs the same calls the edit routes run (EntityEditor, and
 * MemoryEditor for a memory change) and answers refusals with the same status and message. It can only do less than the
 * routes: four named entities, the memory text edit, never a delete, and never the API keys, connectors, settings or
 * request log. Every write is logged by tool route and key, never by content; a memory change is also recorded in
 * core_memory_edit_audit with the channel "mcp".
 */
declare(strict_types=1);

namespace Synth\Managers\McpAdapter;

use Closure;
use InvalidArgumentException;
use JsonException;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\WorldknowledgeArticle;
use Synth\Lib\Logger;
use Synth\Managers\MemoryManager\MemoryEditor;
use Synth\Managers\MemoryManager\MemoryEditRefused;
use Throwable;

final class EditRoutes
{
    // The only entities reachable through the generic list, read, create and update routes. None holds a secret.
    public const ENTITIES = ['memory', 'context-event', 'npc', 'worldknowledge-article'];

    /**
     * @param Closure(int, int, array<string, mixed>): array{audit_id: int, revision: int} $memoryEdit
     *        Changes one memory at an expected revision (MemoryEditor::edit() on the "mcp" channel).
     * @param Closure(string): void $knowledgeWritten Refreshes the search vector of a custom article after a write.
     */
    public function __construct(
        private readonly EntityEditor $editor,
        private readonly Closure $memoryEdit,
        private readonly Closure $knowledgeWritten
    ) {
    }

    /**
     * Builds the caller the endpoint uses: the default editor, the memory editor and the world knowledge search refresh.
     */
    public static function createDefault(?string $remoteAddr): self
    {
        return new self(
            EntityEditor::createDefault(),
            static fn (int $rowid, int $revision, array $fields): array
                => (new MemoryEditor(\Synth\Bootstrap::db(), 'mcp', $remoteAddr))->edit($rowid, $revision, $fields),
            WorldknowledgeArticle::refreshCustomVector(...)
        );
    }

    /**
     * Runs one route and returns what the route script would have answered.
     *
     * The path is the part after /api/v1/, with each segment URL-encoded as in a real request. Query values are text,
     * as they arrive in $_GET.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        try {
            $segments = array_map('rawurldecode', explode('/', $path));
            if (array_shift($segments) !== 'edit' || $segments === [] || in_array('', $segments, true)) {
                throw EditError::notFound('Route not found');
            }
            $answer = $segments[0] === 'memory-edits'
                ? $this->memoryEdit($method, array_slice($segments, 1), $body ?? [])
                : $this->edit($method, $segments[0], array_slice($segments, 1), $query, $body ?? []);
            if ($method !== 'GET') {
                Logger::log(Logger::INFO, 'McpAdapter', 'write ' . $method . ' ' . implode('/', array_map('rawurlencode', $segments)));
            }

            return $answer;
        } catch (EditError $exception) {
            return ['status' => $exception->getStatus(), 'body' => ['error' => $exception->getMessage()]];
        } catch (MemoryEditRefused $refused) {
            $status = match ($refused->reason) {
                MemoryEditRefused::NOT_FOUND => 404,
                MemoryEditRefused::CONFLICT => 409,
                default => 400,
            };

            return ['status' => $status, 'body' => ['error' => $refused->getMessage()]];
        } catch (JsonException|InvalidArgumentException $exception) {
            return ['status' => 400, 'body' => ['error' => $exception->getMessage()]];
        } catch (Throwable $exception) {
            // Database messages can hold stored text, so only a fixed marker and the class are logged.
            Logger::log(Logger::ERROR, 'McpAdapter', 'route_failed (' . $exception::class . ')');

            return ['status' => 500, 'body' => ['error' => 'The edit could not be completed.']];
        }
    }

    /**
     * Runs list, read, create or update on a named entity. EntityEditor refuses writes to a read-only entity.
     *
     * @param list<string> $key
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function edit(string $method, string $entity, array $key, array $query, array $body): array
    {
        if (!in_array($entity, self::ENTITIES, true)) {
            throw EditError::notFound('This entity is not available to the MCP adapter.');
        }
        if ($key === []) {
            $this->requireMethod($method, ['GET', 'POST']);
            if ($method === 'GET') {
                return ['status' => 200, 'body' => ['entity' => $entity] + $this->editor->list($entity, $query)];
            }
            $item = $this->editor->create($entity, $body);
            $this->afterWrite($entity, $item);

            return ['status' => 201, 'body' => ['item' => $item]];
        }
        // The edit API also deletes here; the adapter never does.
        $this->requireMethod($method, ['GET', 'PATCH']);
        if ($method === 'GET') {
            return ['status' => 200, 'body' => ['item' => $this->editor->read($entity, $key)]];
        }
        $item = $this->editor->update($entity, $key, $body);
        $this->afterWrite($entity, $item);

        return ['status' => 200, 'body' => ['item' => $item]];
    }

    /**
     * Runs PATCH edit/memory-edits/{rowid}: summary and tags at the revision the caller read.
     *
     * @param list<string> $key
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function memoryEdit(string $method, array $key, array $body): array
    {
        $this->requireMethod($method, ['PATCH']);
        if (count($key) !== 1 || preg_match('/\A[1-9][0-9]{0,17}\z/', $key[0]) !== 1) {
            throw EditError::notFound('Memory not found.');
        }
        $revision = $body['revision'] ?? null;
        $fields = $body['fields'] ?? null;
        if (!is_int($revision) || !is_array($fields) || array_diff(array_keys($fields), ['summary', 'tags']) !== []) {
            throw new InvalidArgumentException('Change summary or tags at the revision read.');
        }

        return ['status' => 200, 'body' => ($this->memoryEdit)((int) $key[0], $revision, $fields)];
    }

    /**
     * Keeps a custom world knowledge article findable after a write, as the World Knowledge page does.
     *
     * @param array<string, mixed> $item
     */
    private function afterWrite(string $entity, array $item): void
    {
        if ($entity === 'worldknowledge-article' && ($item['source_kind'] ?? null) === 'custom' && is_string($item['canonical_topic'] ?? null)) {
            ($this->knowledgeWritten)($item['canonical_topic']);
        }
    }

    /**
     * Refuses a method the route does not offer, as the edit API does.
     *
     * @param list<string> $allowed
     */
    private function requireMethod(string $method, array $allowed): void
    {
        if (!in_array($method, $allowed, true)) {
            throw EditError::notAllowed('Method not allowed. Use ' . implode(' or ', $allowed) . '.', 'method_not_allowed');
        }
    }
}
