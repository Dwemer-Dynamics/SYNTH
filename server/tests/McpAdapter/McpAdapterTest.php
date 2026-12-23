<?php declare(strict_types=1);

namespace Synth\Tests\McpAdapter;

use PHPUnit\Framework\TestCase;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Managers\McpAdapter\EditRoutes;
use Synth\Managers\McpAdapter\McpAccess;
use Synth\Managers\McpAdapter\McpServer;
use Synth\Managers\McpAdapter\McpTools;

// The MCP adapter's trust boundaries without a database: who may reach the endpoint, which tools a mode shows and
// runs, and which routes the adapter can reach at all. The routes themselves are recorded, not run.
final class McpAdapterTest extends TestCase
{
    private const LOCAL = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => '127.0.0.1:8081', 'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/json'];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: ?array<string, mixed>}> */
    private array $calls = [];

    private function server(bool $writes, array $item = ['revision' => 3, 'source_kind' => 'custom']): McpServer
    {
        $routes = function (string $method, string $path, array $query, ?array $body) use ($item): array {
            $this->calls[] = [$method, $path, $query, $body];

            return ['status' => 200, 'body' => ['items' => [], 'item' => $item]];
        };

        return new McpServer(new McpTools($routes, $writes));
    }

    private function call(McpServer $server, string $tool, array $arguments): array
    {
        $answer = $server->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $arguments]]));

        return $answer['body'];
    }

    public function testOnlyADirectLoopbackCallerReachesAnEnabledEndpoint(): void
    {
        $this->assertSame(404, McpAccess::refusal(self::LOCAL, false)['status']);
        $this->assertNull(McpAccess::refusal(self::LOCAL, true));
        $this->assertNull(McpAccess::refusal(['REMOTE_ADDR' => '::1', 'HTTP_HOST' => 'localhost'] + self::LOCAL, true));

        $refused = [
            'LAN peer' => ['REMOTE_ADDR' => '192.168.1.20'] + self::LOCAL,
            'WSL peer' => ['REMOTE_ADDR' => '172.20.0.1'] + self::LOCAL,
            'forwarded' => ['HTTP_X_FORWARDED_FOR' => '127.0.0.1'] + self::LOCAL,
            'rebound host' => ['HTTP_HOST' => 'attacker.example'] + self::LOCAL,
            // A web-server login opens the edit API, never this endpoint.
            'logged-in remote user' => ['REMOTE_ADDR' => '10.0.0.5', 'REMOTE_USER' => 'admin', 'AUTH_TYPE' => 'Basic'] + self::LOCAL,
        ];
        foreach ($refused as $case => $server) {
            $this->assertSame(['status' => 403, 'error' => 'forbidden'], McpAccess::refusal($server, true), $case);
        }
        $this->assertSame('invalid_origin', McpAccess::refusal(['HTTP_ORIGIN' => 'http://attacker.example'] + self::LOCAL, true)['error']);
        $this->assertSame('invalid_origin', McpAccess::refusal(['HTTP_SEC_FETCH_SITE' => 'cross-site'] + self::LOCAL, true)['error']);
        $this->assertSame(405, McpAccess::refusal(['REQUEST_METHOD' => 'GET'] + self::LOCAL, true)['status']);
        $this->assertSame(415, McpAccess::refusal(['CONTENT_TYPE' => 'text/plain'] + self::LOCAL, true)['status']);
    }

    public function testReadOnlyHidesAndRefusesEveryWriteTool(): void
    {
        $listed = static fn (McpServer $server): array => array_column($server->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}')['body']['result']['tools'], 'name');
        $reads = ['memory_list', 'memory_read', 'event_list', 'event_read', 'npc_list', 'npc_biography_read', 'knowledge_list', 'knowledge_read',
            'server_log_overview', 'server_log_read', 'server_log_trace'];
        $writes = ['memory_update', 'npc_biography_update', 'knowledge_create', 'knowledge_update'];
        $this->assertSame($reads, $listed($this->server(false)));
        $this->assertSame([...$reads, ...$writes], $listed($this->server(true)));

        $answer = $this->call($this->server(false), 'npc_biography_update', ['npc_id' => 1, 'personality' => 'x']);
        $this->assertTrue($answer['result']['isError']);
        $this->assertStringContainsString('read_only', $answer['result']['content'][0]['text']);
        $this->assertSame([], $this->calls);
    }

    public function testSecretsAndDeletesAreOutOfReach(): void
    {
        foreach (['api_key_list', 'api-badge', 'config_read', 'connector_read'] as $tool) {
            $this->assertSame(-32602, $this->call($this->server(true), $tool, [])['error']['code'], $tool);
        }
        $this->assertTrue($this->call($this->server(true), 'npc_list', ['entity' => 'api-badge'])['result']['isError']);
        $this->assertTrue($this->call($this->server(true), 'knowledge_read', ['entry_id' => '../api-badge'])['result']['isError']);
        $this->assertSame([], $this->calls);

        // The route runner refuses every entity but four, and every delete, before the editor is used.
        $routes = new EditRoutes(new EntityEditor(), static fn (): array => [], static function (): void {});
        foreach (['api-badge', 'llm-connector', 'config', 'llm-request-log', 'profile'] as $entity) {
            $this->assertSame(404, $routes->request('GET', 'edit/' . $entity)['status'], $entity);
        }
        $this->assertSame(404, $routes->request('GET', 'edit/..%2Fapi-badge')['status']);
        $this->assertSame(405, $routes->request('DELETE', 'edit/npc/1')['status']);
        $this->assertSame(405, $routes->request('DELETE', 'edit/memory-edits/1')['status']);
    }

    public function testWritesBecomeTheEditRoutes(): void
    {
        $server = $this->server(true);
        $this->assertFalse($this->call($server, 'memory_update', ['memory_id' => 7, 'summary' => 'Met Piper.'])['result']['isError']);
        $this->assertSame(['PATCH', 'edit/memory-edits/7', [], ['revision' => 3, 'fields' => ['summary' => 'Met Piper.']]], $this->calls[1]);

        $this->calls = [];
        $this->call($server, 'knowledge_create', ['topic' => 'Vault 81, the vault', 'topic_desc' => 'A vault.']);
        $this->assertSame(['POST', 'edit/worldknowledge-article', [],
            ['topic' => 'Vault 81, the vault', 'canonical_topic' => 'Vault 81', 'topic_desc' => 'A vault.']], $this->calls[0]);

        // A bundled article is refused before anything is written.
        $this->calls = [];
        $answer = $this->call($this->server(true, ['source_kind' => 'factory']), 'knowledge_update', ['entry_id' => 4, 'tags' => 'x']);
        $this->assertTrue($answer['result']['isError']);
        $this->assertSame([['GET', 'edit/worldknowledge-article/4', [], null]], $this->calls);
    }
}
