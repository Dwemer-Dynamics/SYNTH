<?php

declare(strict_types=1);

namespace Synth\Tests\Ui;

use ErrorException;
use Synth\Bootstrap;
use Synth\Core\DbManager\Database;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

if (!defined('SYNTH_NPC_MANAGER_NO_DISPATCH')) {
    define('SYNTH_NPC_MANAGER_NO_DISPATCH', true);
}
require_once dirname(__DIR__, 2) . '/ui/api/synth_npc_manager.php';

/**
 * P1-2 regression:
 * - operation=history no longer throws TypeError on undefined $relationshipEvents
 * - POST mutations (inject_event / delete_event) enforce same-origin, JSON Content-Type, body size, and CSRF token
 */
final class SynthNpcManagerSecurityTest extends \DatabaseTestCase
{
    public function testHistoryReturnsZeroRelationshipCountWithoutWarningsOrTypeError(): void
    {
        $db = new \sql();
        Bootstrap::set('db', $db);
        Database::boot($db);

        $row = $db->fetchOne(
            "INSERT INTO public.core_npc (npc_name, refid) VALUES ('Piper Wright', '0x00002F1F') RETURNING id"
        );
        self::assertIsArray($row);
        $npcId = (int) $row['id'];

        $db->execQuery(
            "INSERT INTO public.core_context_event (ts, gamets, type, data, sess, localts, people, location, party)
             VALUES (100, 123456, 'chat', 'Piper Wright: Diamond City is quiet today.', 'npc_editor', 1700000000, '|Piper Wright|', 'Diamond City', '[]')"
        );

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $result = \synthNpcManagerHistory(['id' => $npcId]);
        } finally {
            restore_error_handler();
        }

        self::assertSame($npcId, $result['npc']['id']);
        self::assertSame('Piper Wright', $result['npc']['name']);
        self::assertSame(0, $result['relationship_change_count']);
        self::assertCount(1, $result['events']);
        self::assertSame('chat', $result['events'][0]['type']);
    }

    public function testPostMutationsRequireSameOriginJsonAndCsrf(): void
    {
        $baseServer = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => '127.0.0.1:8087',
            'CONTENT_TYPE' => 'application/json; charset=utf-8',
            'HTTP_ORIGIN' => 'http://127.0.0.1:8087',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
        $payload = json_encode([
            'operation' => 'inject_event',
            'id' => 1,
            'event' => 'Heard a rumor.',
            'csrf_token' => 'valid-token',
        ], JSON_THROW_ON_ERROR);
        $acceptToken = static fn (mixed $token): bool => $token === 'valid-token';

        // Cross-origin refused (403)
        $crossOrigin = \synthNpcManagerValidatePostRequest(
            ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site'] + $baseServer,
            $payload,
            $acceptToken
        );
        self::assertFalse($crossOrigin['ok']);
        self::assertSame(403, $crossOrigin['status']);

        // Browser POST with missing Origin/Referer/Sec-Fetch-Site refused (403)
        $unidentifiedBrowser = \synthNpcManagerValidatePostRequest(
            [
                'REQUEST_METHOD' => 'POST',
                'HTTP_HOST' => '127.0.0.1:8087',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_USER_AGENT' => 'Mozilla/5.0',
            ],
            $payload,
            $acceptToken
        );
        self::assertFalse($unidentifiedBrowser['ok']);
        self::assertSame(403, $unidentifiedBrowser['status']);

        // Non-JSON Content-Type refused (415)
        $nonJson = \synthNpcManagerValidatePostRequest(
            ['CONTENT_TYPE' => 'text/plain'] + $baseServer,
            $payload,
            $acceptToken
        );
        self::assertFalse($nonJson['ok']);
        self::assertSame(415, $nonJson['status']);

        // Oversized body refused (413)
        $tooBig = \synthNpcManagerValidatePostRequest($baseServer, str_repeat('a', 65537), $acceptToken);
        self::assertFalse($tooBig['ok']);
        self::assertSame(413, $tooBig['status']);

        // Missing or wrong CSRF token refused (403)
        $badCsrf = \synthNpcManagerValidatePostRequest(
            $baseServer,
            json_encode(['operation' => 'delete_event', 'id' => 1, 'rowid' => 10, 'csrf_token' => 'wrong'], JSON_THROW_ON_ERROR),
            $acceptToken
        );
        self::assertFalse($badCsrf['ok']);
        self::assertSame(403, $badCsrf['status']);

        // Valid same-origin JSON + CSRF token accepted
        $valid = \synthNpcManagerValidatePostRequest($baseServer, $payload, $acceptToken);
        self::assertTrue($valid['ok']);
        self::assertSame('inject_event', $valid['input']['operation']);
    }

    public function testManagementRequestGuardIsLoadedBeforeBootstrap(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/ui/api/synth_npc_manager.php');
        $guardPos = strpos($source, 'management_request_guard.php');
        $bootstrapPos = strpos($source, 'runtime_bootstrap.php');
        self::assertIsInt($guardPos);
        self::assertIsInt($bootstrapPos);
        self::assertLessThan($bootstrapPos, $guardPos);
        self::assertStringNotContainsString('$relationshipEvents', $source);
    }
}
