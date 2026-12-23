<?php

namespace Synth\Managers\ContextManager;

// What TurnHistoryLoader::load() leaves for the rest of the legacy dialogue pipeline: the speaker's historic context,
// the world (location and nearby) context and the memory offered for this turn.
final class TurnHistory
{
    /** Metadata key holding the action a reply actually sent to the game (cleared if refused/cancelled/expired/failed). */
    public const REPLY_ACTION = 'reply_action';

    public $contextDataHistoric = null;
    public $contextDataWorld = null;
    public $memoryInjectionCtx = null;

    /**
     * Records the action a turn actually sent on the latest dialogue event row for $requestId
     * (`context_metadata.reply_action`), unless a non-applied receipt already exists for $actionId.
     */
    public static function noteReplyAction(?object $db, string $requestId, string $action, string $item = '', ?string $actionId = null): bool
    {
        $requestId = trim($requestId);
        $action = trim($action);
        if ($requestId === '' || $action === '') {
            return false;
        }
        $entry = [
            'action' => $action,
            'item' => mb_substr(trim($item), 0, 256, 'UTF-8'),
            'action_id' => $actionId ?? '',
        ];
        \Synth\Bootstrap::setAt('SYNTH_HISTORY_REPLY_ACTIONS', $requestId, $entry);
        $connection = self::dbalConnection($db);
        if ($connection === null) {
            return true;
        }
        try {
            if ($actionId !== null && $actionId !== '') {
                $rejected = $connection->fetchOne(
                    "SELECT 1 FROM public.core_action_receipt WHERE action_id = ? AND outcome <> 'applied' LIMIT 1",
                    [$actionId]
                );
                if ($rejected !== false) {
                    \Synth\Bootstrap::unsetPath('SYNTH_HISTORY_REPLY_ACTIONS', [$requestId]);
                    return false;
                }
            }
            $rowid = $connection->fetchOne(
                "SELECT rowid FROM public.core_context_event WHERE type = 'chat' AND synth_request_id = ? ORDER BY rowid DESC LIMIT 1",
                [$requestId]
            );
            if ($rowid === false || $rowid === null) {
                \Synth\Bootstrap::unsetPath('SYNTH_HISTORY_REPLY_ACTIONS', [$requestId]);
                return false;
            }
            $json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $updated = $connection->executeStatement(
                "UPDATE public.core_context_event
                 SET context_metadata = (CASE WHEN jsonb_typeof(context_metadata) = 'object' THEN context_metadata ELSE '{}'::jsonb END)
                     || jsonb_build_object('reply_action', CAST(? AS jsonb))
                 WHERE rowid = ?",
                [$json, (int) $rowid]
            ) > 0;
            if (!$updated) {
                \Synth\Bootstrap::unsetPath('SYNTH_HISTORY_REPLY_ACTIONS', [$requestId]);
            }

            return $updated;
        } catch (\Throwable) {
            \Synth\Bootstrap::unsetPath('SYNTH_HISTORY_REPLY_ACTIONS', [$requestId]);
            return false;
        }
    }

    /**
     * Removes `context_metadata.reply_action` for $requestId (optionally matching $actionId) when a receipt
     * reports refusal, cancellation, expiry or failure.
     */
    public static function dropReplyAction(?object $db, string $requestId, ?string $actionId = null): int
    {
        $requestId = trim($requestId);
        if ($requestId === '') {
            return 0;
        }
        $existing = \Synth\Bootstrap::config('SYNTH_HISTORY_REPLY_ACTIONS')[$requestId] ?? null;
        if (is_array($existing) && ($actionId === null || $actionId === '' || ($existing['action_id'] ?? '') === '' || ($existing['action_id'] ?? '') === $actionId)) {
            \Synth\Bootstrap::unsetPath('SYNTH_HISTORY_REPLY_ACTIONS', [$requestId]);
        }
        $connection = self::dbalConnection($db);
        if ($connection === null) {
            return is_array($existing) ? 1 : 0;
        }
        try {
            if ($actionId !== null && $actionId !== '') {
                return (int) $connection->executeStatement(
                    "UPDATE public.core_context_event
                     SET context_metadata = context_metadata - 'reply_action'
                     WHERE type = 'chat' AND synth_request_id = ?
                       AND (context_metadata -> 'reply_action') IS NOT NULL
                       AND COALESCE(context_metadata->'reply_action'->>'action_id', '') IN ('', ?)",
                    [$requestId, $actionId]
                );
            }

            return (int) $connection->executeStatement(
                "UPDATE public.core_context_event
                 SET context_metadata = context_metadata - 'reply_action'
                 WHERE type = 'chat' AND synth_request_id = ? AND (context_metadata -> 'reply_action') IS NOT NULL",
                [$requestId]
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Attaches `action` and `action_item` from context_metadata.reply_action onto an own history line.
     *
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    public static function attachReplyAction(array $line, mixed $metadata, bool $own = true): array
    {
        $replyAction = is_array($metadata) ? ($metadata[self::REPLY_ACTION] ?? null) : null;
        if ($own && is_array($replyAction) && is_string($replyAction['action'] ?? null) && $replyAction['action'] !== '') {
            $line['action'] = $replyAction['action'];
            $line['action_item'] = is_string($replyAction['item'] ?? null) ? $replyAction['item'] : '';
        }

        return $line;
    }

    /**
     * Carries the sent action from the last segment of a multi-segment reply onto the joined history line.
     *
     * @param array<string, mixed> $joined
     * @param array<string, mixed> $segment
     * @return array<string, mixed>
     */
    public static function mergeReplyAction(array $joined, array $segment): array
    {
        if (!isset($joined['action']) && isset($segment['action']) && is_string($segment['action']) && $segment['action'] !== '') {
            $joined['action'] = $segment['action'];
            $joined['action_item'] = is_string($segment['action_item'] ?? null) ? $segment['action_item'] : '';
        }

        return $joined;
    }

    /**
     * Resolves a Doctrine DBAL Connection from an explicit connection or legacy session.
     * An explicit null $db stays strictly in-memory so offline/unit callers never touch a stale booted EntityManager.
     */
    private static function dbalConnection(?object $db): ?\Doctrine\DBAL\Connection
    {
        if ($db === null) {
            return null;
        }
        if ($db instanceof \Doctrine\DBAL\Connection) {
            return $db;
        }
        if (class_exists(\Synth\Core\Doctrine\EntityManagerFactory::class)) {
            try {
                return \Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($db)->getConnection();
            } catch (\Throwable) {
                // Fall through to booted EntityManager if the shared session came from an already-booted runtime.
            }
        }
        if (class_exists(\Synth\Core\DbManager\Database::class)) {
            try {
                return \Synth\Core\DbManager\Database::getEntityManager()->getConnection();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
