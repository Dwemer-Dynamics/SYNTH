<?php

// Internal evidence for explicitly retained server contexts. No game file inventory or automatic capture.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Synth\Core\Doctrine\SchemaCheck;

require_once dirname(__DIR__).'/SchemaCheck.php';

final class ContextCheckpointDao {
    // Both capture and recheck require the original completed receipt and its two placed identities.
    // Never consult a rebound session for historical version or playthrough information.
    private const EVIDENCE = <<<'SQL'
        JOIN public.core_runtime_context c ON c.session_id = k.session_id AND c.generation = k.generation
            AND c.snapshot_sequence = k.snapshot_sequence AND c.playthrough_id = k.playthrough_id
            AND c.history_event_id IS NOT NULL AND c.context_payload->>'playthrough_id' = k.playthrough_id
            AND c.context_payload->>'snapshot_sequence' = c.snapshot_sequence::text
        JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
            AND p.request_id = k.request_id AND p.event_type = 'context'
            AND p.canonical_event @> jsonb_build_object('protocol_version', 2, 'type', 'context', 'game', 'fo4',
                'session_id', p.session_id, 'request_id', p.request_id, 'turn_id', p.turn_id,
                'generation', p.generation, 'runtime_variant', k.runtime_variant,
                'client_version', k.client_version, 'runtime_version', k.runtime_version)
            AND p.canonical_event->'payload' = c.context_payload
        JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.generation = p.generation
            AND e.request_id = p.request_id AND e.turn_id = p.turn_id AND e.event_type = p.event_type
            AND e.request_sha256 = p.event_sha256 AND e.state = 'complete' AND e.error_code IS NULL
        JOIN public.core_actor_identity pc ON pc.id = c.player_identity_id AND pc.game = 'fo4'
            AND pc.playthrough_id = k.playthrough_id AND c.context_payload#>>'{player,playthrough_id}' = k.playthrough_id
            AND upper(pc.full_form_id) = upper(c.context_payload#>>'{player,form_id}')
            AND lower(pc.origin_plugin) = lower(c.context_payload#>>'{player,origin_plugin}')
        JOIN public.core_actor_identity a ON a.id = c.target_identity_id AND a.game = 'fo4' AND a.id <> pc.id
            AND a.playthrough_id = k.playthrough_id AND c.context_payload#>>'{target,playthrough_id}' = k.playthrough_id
            AND upper(a.full_form_id) = upper(c.context_payload#>>'{target,form_id}')
            AND lower(a.origin_plugin) = lower(c.context_payload#>>'{target,origin_plugin}')
            AND COALESCE(c.context_payload#>>'{target,reference_kind}', 'placed') = 'placed'
            AND NOT jsonb_exists(c.context_payload->'target', 'runtime_actor_id')
        SQL;

    /** Claim one exact completed context. A duplicate never updates or returns an existing owner's ID. */
    public static function retain(
        Connection $db,
        string $playthrough,
        string $variant,
        string $session,
        string $clientVersion,
        string $runtimeVersion,
        int $generation,
        int $sequence,
        string $request,
        int $player,
        int $target
    ): ?string {
        // Capture directly from the locked source rows. A save notification has no such sequence.
        $joins = self::EVIDENCE;
        $sql = <<<SQL
            INSERT INTO public.core_context_checkpoint (playthrough_id, session_id, generation, snapshot_sequence,
                history_event_id, runtime_variant, client_version, runtime_version, request_id, event_sha256, receipt_digest,
                player_identity_id, target_identity_id)
            SELECT k.playthrough_id, k.session_id, k.generation, k.snapshot_sequence, c.history_event_id,
                k.runtime_variant, k.client_version, k.runtime_version, p.request_id, p.event_sha256,
                sha256(convert_to(p.canonical_event::text, 'UTF8')), pc.id, a.id
            FROM public.core_runtime_session r
            CROSS JOIN LATERAL (SELECT r.playthrough_id, r.session_id, r.active_generation AS generation,
                r.runtime_variant, r.client_version, r.runtime_version, CAST(? AS bigint) AS snapshot_sequence,
                CAST(? AS text) AS request_id) k
            {$joins}
            WHERE r.game = 'fo4' AND r.state = 'active' AND r.playthrough_id = ? AND r.runtime_variant = ?
              AND r.session_id = ? AND r.client_version = ? AND r.runtime_version = ? AND r.active_generation = ? AND pc.id = ? AND a.id = ?
            FOR SHARE OF r, c, p, e, pc, a
            ON CONFLICT DO NOTHING RETURNING checkpoint_id
            SQL;
        $params = [$sequence, $request, $playthrough, $variant, $session, $clientVersion, $runtimeVersion, $generation, $player, $target];

        return $db->transactional(static function (Connection $db) use ($sql, $params): ?string {
            $db->executeStatement('LOCK TABLE public.core_context_checkpoint IN ROW EXCLUSIVE MODE');
            if (!SchemaCheck::checkpointGuardValid($db)) {
                return null;
            }
            $id = $db->fetchOne($sql, $params);

            return $id === false ? null : (string) $id;
        });
    }

    /** A nonempty, complete server set for the whole playthrough across both lanes. */
    public static function fingerprint(Connection $db, string $playthrough): ?string {
        // Exclude concurrent inserts through the caller's transaction. A stale snapshot could hide a new point.
        if (!$db->isTransactionActive() || $db->fetchOne('SHOW transaction_isolation') !== 'read committed') {
            throw new \LogicException('Checkpoint comparison requires a read committed transaction.');
        }
        $db->executeStatement('LOCK TABLE public.core_context_checkpoint IN SHARE MODE');
        if (!SchemaCheck::checkpointGuardValid($db)) {
            return null;
        }
        $joins = self::EVIDENCE;
        $rows = $db->fetchFirstColumn(<<<SQL
            SELECT jsonb_set(to_jsonb(k), '{receipt_digest}', to_jsonb(encode(k.receipt_digest, 'hex')))::text
            FROM public.core_context_checkpoint k
            {$joins}
            WHERE k.playthrough_id = ? AND k.history_event_id = c.history_event_id
              AND k.player_identity_id = pc.id AND k.target_identity_id = a.id AND k.event_sha256 = p.event_sha256
              AND k.receipt_digest = sha256(convert_to(p.canonical_event::text, 'UTF8'))
            ORDER BY k.checkpoint_id FOR SHARE OF c, p, e, pc, a
            SQL, [$playthrough]);
        // Losing even one source witness must invalidate the set, never shrink it silently.
        $count = $db->fetchOne('SELECT count(*) FROM public.core_context_checkpoint WHERE playthrough_id = ?', [$playthrough]);
        if (!$rows || count($rows) !== (int) $count || count(array_unique($rows)) !== count($rows)) {
            return null;
        }

        return hash('sha256', implode("\n", $rows));
    }

    /** Compare under fresh locks. The result expires when the caller ends the transaction. */
    public static function compatible(Connection $db, string $playthrough, string $expected): bool {
        $current = self::fingerprint($db, $playthrough);

        return $current !== null && hash_equals($current, $expected);
    }
}
