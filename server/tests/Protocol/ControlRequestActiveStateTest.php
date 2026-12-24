<?php

declare(strict_types=1);

namespace Synth\Tests\Protocol;

use ErrorException;
use Synth\Bootstrap;
use Synth\Core\DbManager\Database;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';

/**
 * P1-1 regression: claimed v2 control events omit context_sequence and turn_id;
 * synth_protocol_assert_request_active() must succeed with zero PHP warnings.
 */
final class ControlRequestActiveStateTest extends \DatabaseTestCase
{
    public function testClaimedControlRequestWithoutContextSequenceEmitsZeroWarnings(): void
    {
        Database::reset();
        \sql::resetConnection();
        $db = new \sql();
        Bootstrap::set('db', $db);
        Database::boot($db);
        $conn = Database::getEntityManager()->getConnection();

        $sessionId = 'sess-control-p1-1';
        $requestId = 'req-control-p1-1';
        $generation = 7;

        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, runtime_version, client_version, active_generation, state)
             VALUES
                (?, 'pt-p1-1', 'fo4', 'flat', '1.10.163', '1.0.0', ?, 'active')",
            [$sessionId, $generation]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution
                (session_id, request_id, generation, turn_id, event_type, request_sha256, state)
             VALUES
                (?, ?, ?, 'turn-control-1', 'control', ?, 'claimed')",
            [$sessionId, $requestId, $generation, str_repeat('a', 64)]
        );

        $controlEvent = [
            'protocol_version' => 2,
            'type' => 'control',
            'session_id' => $sessionId,
            'request_id' => $requestId,
            'generation' => $generation,
            'capabilities' => ['dialogue.turn_ownership'],
        ];

        Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
        Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $controlEvent]);

        $warnings = [];
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
            $warnings[] = "{$severity}: {$message} ({$file}:{$line})";
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            \synth_protocol_assert_request_active();
        } finally {
            restore_error_handler();
            Bootstrap::forget('SYNTH_PROTOCOL_REQUEST_CLAIMED');
            Bootstrap::forget('SYNTH_REQUEST_EVENT');
        }

        self::assertSame([], $warnings);

        // Cancelled execution still throws SYNTHProtocolCancelled cleanly without warnings.
        $conn->executeStatement(
            "UPDATE public.core_request_execution
                SET error_code = 'request_cancelled'
              WHERE session_id = ? AND request_id = ?",
            [$sessionId, $requestId]
        );
        Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
        Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $controlEvent]);
        try {
            $this->expectException(\SYNTHProtocolCancelled::class);
            \synth_protocol_assert_request_active();
        } finally {
            Bootstrap::forget('SYNTH_PROTOCOL_REQUEST_CLAIMED');
            Bootstrap::forget('SYNTH_REQUEST_EVENT');
        }
    }
}
