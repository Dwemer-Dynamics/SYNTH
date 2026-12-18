<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\DbManager\Editor\EditError;

/** The review and the write share one selection, including skipped and blocked matches. */
final class NpcBulkDao
{
    private const CONFLICT = 'The NPC list changed or is busy. Review it again.';
    private const TOO_LARGE = 'The complete NPC review exceeds the size limit. No changes were made.';
    private int $deadline;

    public function __construct(private readonly object $db) {}

    public function run(string $action, array $options, ?string $digest, #[\SensitiveParameter] string $key): array
    {
        $this->deadline = hrtime(true) + 5_000_000_000;
        return $this->db->withManagementTransaction(function ($connection) use ($action, $options, $digest, $key): array {
            if ($digest === null) {
                $this->query($connection, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } else {
                // Exclude inserts and row-lock upgrades before taking the first membership snapshot.
                $this->query($connection, 'LOCK TABLE public.core_npc IN EXCLUSIVE MODE NOWAIT');
                if ($action === 'delete') {
                    $this->query($connection, 'LOCK TABLE public.core_npc_runtime_actor IN SHARE MODE NOWAIT');
                }
            }
            try {
                $result = $this->review($connection, $action, $options, $digest, $key);
            } catch (\InvalidArgumentException $error) {
                if ($digest !== null) {
                    throw EditError::conflict(self::CONFLICT);
                }
                throw $error;
            }
            if (hrtime(true) >= $this->deadline) {
                throw EditError::conflict(self::CONFLICT);
            }
            return $result;
        });
    }

    /** Stay on the owner's exact connection and retain SQLSTATE without logging query data. */
    private function query(\PgSql\Connection $connection, string $sql, array $params = []): array
    {
        if (hrtime(true) >= $this->deadline) {
            throw EditError::conflict(self::CONFLICT);
        }
        if (pg_transaction_status($connection) !== PGSQL_TRANSACTION_INTRANS
            || !@pg_send_query_params($connection, $sql, $params) || !($result = pg_get_result($connection))) {
            throw new \RuntimeException('NPC review query failed.');
        }
        while (pg_get_result($connection) !== false) {}
        if (pg_result_status($result) === PGSQL_COMMAND_OK) {
            return [];
        }
        if (pg_result_status($result) === PGSQL_TUPLES_OK) {
            return pg_fetch_all($result);
        }
        $state = pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
        if (in_array($state, ['55P03', '57014', '40P01', '40001', '23503'], true)) {
            throw EditError::conflict(self::CONFLICT);
        }
        throw new \RuntimeException('NPC review query failed.');
    }

    /** Derive the exact write set and the signed public projection from the same ordered rows. */
    private function review(\PgSql\Connection $connection, string $action, array $options, ?string $digest,
        #[\SensitiveParameter] string $key): array
    {
        $switch = $action === 'switch-profile';
        $params = $switch ? [$options['source_profile_id']] : [];
        $where = "trim(lower(npc_name)) <> 'the narrator' AND " . match ($action) {
            'unlock' => 'COALESCE(lock_profile, 0) = 1',
            'delete' => 'COALESCE(lock_profile, 0) = 0',
            'switch-profile' => 'profile_id = $1 AND id <> 1',
        };
        $blocker = $action === 'delete'
            ? 'EXISTS (SELECT 1 FROM public.core_npc_runtime_actor r WHERE r.character_id = n.id)'
            : 'false';
        $rows = $this->query($connection, "SELECT id, profile_id, lock_profile, xmin, ctid,
            CASE WHEN octet_length(npc_name) <= 1024 THEN npc_name END AS npc_name,
            CASE WHEN octet_length(scope_playthrough_id) <= 1024 THEN scope_playthrough_id END AS scope,
            octet_length(scope_playthrough_id) > 1024 AS oversized, $blocker AS blocked
            FROM public.core_npc n WHERE $where ORDER BY id LIMIT 2001", $params);
        if (count($rows) > 2000) {
            throw new \InvalidArgumentException(self::TOO_LARGE);
        }

        $ids = array_column($rows, 'profile_id');
        if ($switch) {
            array_push($ids, $options['source_profile_id'], $options['target_profile_id']);
        }
        $profileIds = array_unique(array_filter($ids, 'is_numeric'));
        $profiles = $versions = [];
        $profileRows = $this->query($connection, 'SELECT id, xmin, ctid,
            CASE WHEN octet_length(label) <= 1024 THEN label END AS label, octet_length(label) > 1024 AS oversized
            FROM public.core_profiles WHERE id = ANY($1::int[]) ORDER BY id'
            . ($digest === null ? '' : ' FOR SHARE NOWAIT'), ['{' . implode(',', $profileIds) . '}']);
        foreach ($profileRows as $profile) {
            if ($profile['oversized'] === 't') {
                throw new \InvalidArgumentException(self::TOO_LARGE);
            }
            $id = (int) $profile['id'];
            $profiles[$id] = ['id' => $id, 'label' => $profile['label']];
            $versions['profiles'][$id] = [$profile['xmin'], $profile['ctid']];
        }
        if ($switch && !isset($profiles[$options['source_profile_id']], $profiles[$options['target_profile_id']])) {
            throw new \InvalidArgumentException('Choose existing profiles.');
        }

        $items = $affected = [];
        $blocked = $skipped = 0;
        foreach ($rows as $row) {
            if ($row['npc_name'] === null || $row['oversized'] === 't') {
                throw new \InvalidArgumentException(self::TOO_LARGE);
            }
            $id = (int) $row['id'];
            $profile = $row['profile_id'] === null ? null : (int) $row['profile_id'];
            $lock = $row['lock_profile'] === null ? null : (int) $row['lock_profile'];
            $versions['npcs'][$id] = [$row['xmin'], $row['ctid']];
            if ($switch && !$options['include_locked'] && ($lock ?? 0) !== 0) {
                ++$skipped;
                $disposition = 'skipped_locked';
            } else {
                $affected[] = $id;
                $disposition = 'affected';
                if ($row['blocked'] === 't') {
                    ++$blocked;
                    $disposition = 'blocked';
                }
            }
            $items[] = ['id' => $id, 'npc_name' => $row['npc_name'], 'scope_playthrough_id' => $row['scope'],
                'profile_id' => $profile, 'profile_label' => $profiles[$profile]['label'] ?? null,
                'lock_profile' => $lock, 'disposition' => $disposition];
        }
        $review = ['action' => $action, 'options' => (object) $options,
            'source_profile' => $switch ? $profiles[$options['source_profile_id']] : null,
            'target_profile' => $switch ? $profiles[$options['target_profile_id']] : null,
            'matched' => count($items), 'affected' => count($affected), 'skipped_locked' => $skipped,
            'blocked' => $blocked, 'items' => $items];
        $expires = $digest === null ? time() + 300 : (int) substr($digest, 0, 10);
        $token = null;
        if ($affected && !$blocked) {
            $payload = json_encode(['npc-bulk-v1', $expires, $review, $versions], JSON_THROW_ON_ERROR);
            $token = $expires . '.' . hash_hmac('sha256', $payload, $key);
        }
        if ($digest === null) {
            $review['preview_digest'] = $token;
            $json = json_encode(['ok' => true] + $review, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (strlen($json) + 1 > 1048576) {
                throw new \InvalidArgumentException(self::TOO_LARGE);
            }
            return $review;
        }
        if ($token === null || !hash_equals($token, $digest) || $expires <= time()) {
            throw EditError::conflict(self::CONFLICT);
        }

        return $this->apply($connection, $review, $affected, $where, $params);
    }

    /** Restrict the original predicate to reviewed IDs and reject partial writes before commit. */
    private function apply(\PgSql\Connection $connection, array $review, array $affected, string $where, array $params): array
    {
        $action = $review['action'];
        $options = $review['options'];
        $write = match ($action) {
            'unlock' => 'UPDATE public.core_npc SET lock_profile = 0',
            'delete' => 'DELETE FROM public.core_npc',
            'switch-profile' => 'UPDATE public.core_npc SET profile_id = $2',
        };
        if ($action === 'switch-profile') {
            $params[] = $options->target_profile_id;
            if (!$options->include_locked) {
                $where .= ' AND COALESCE(lock_profile, 0) = 0';
            }
        }
        $params[] = '{' . implode(',', $affected) . '}';
        $sql = "$write WHERE $where AND id = ANY($" . count($params) . '::int[]) RETURNING id';
        $written = array_map('intval', array_column($this->query($connection, $sql, $params), 'id'));
        sort($written, SORT_NUMERIC);
        if ($written !== $affected) {
            throw EditError::conflict(self::CONFLICT);
        }
        return match ($action) {
            'unlock' => ['unlocked' => count($written)],
            'delete' => ['deleted' => count($written)],
            'switch-profile' => ['updated' => count($written), 'matched' => $review['matched'], 'skipped_locked' => $review['skipped_locked']],
        };
    }
}
