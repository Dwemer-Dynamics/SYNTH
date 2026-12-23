<?php

// Reads and writes public.core_worldknowledge_audit using a bounded 1,000-slot request_id-correlated ring buffer.
// Privacy-preserving: new ring rows never store raw player input, NPC names, or NPC tags.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use Synth\Core\Entities\Base\AbstractWorldknowledgeAudit;

/** Finds and writes bounded ring rows of core_worldknowledge_audit. */
class WorldknowledgeAuditDao
{
    use UsesEntityManager;

    public const RETAINED = 1000;
    public const ROUTING_OUTCOMES = [
        'not_attempted',
        'native',
        'no_connector',
        'no_shortlist',
        'no_match',
        'none',
        'routed',
        'failed',
        'error',
        'timeout',
    ];

    /** One row by its primary key, or null. */
    public function find(int|string $auditId): ?AbstractWorldknowledgeAudit
    {
        return $this->fresh()->find(AbstractWorldknowledgeAudit::class, $auditId);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractWorldknowledgeAudit> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractWorldknowledgeAudit::class)->findBy([], ['auditId' => 'ASC'], max(1, $limit)));
    }

    /** Number of audit rows, optionally only matched ones and/or one status. */
    public function countFiltered(bool $matchedOnly, string $status = ''): int
    {
        [$where, $params] = $this->where($matchedOnly, $status);

        return (int) $this->connection()->fetchOne('SELECT COUNT(*) AS total FROM public.core_worldknowledge_audit ' . $where, $params);
    }

    /** One page of audit rows for the admin list, newest first. @return list<array<string, mixed>> */
    public function pageFiltered(int $limit, int $offset, bool $matchedOnly, string $status = ''): array
    {
        [$where, $params] = $this->where($matchedOnly, $status);

        return $this->connection()->fetchAllAssociative(
            'SELECT audit_id, slot, request_id, routing_outcome, topics, created_at, algorithm_version, status, request_type, '
            . 'npc_name, input_text, normalized_input, catalog_id, catalog_version, catalog_checksum, '
            . 'grounded_matches, rejected_candidates, tag_decisions, context_tags, fallback, '
            . 'forced_signals, access_decisions, selected_articles, settings, prompt_hash, '
            . 'retrieval_elapsed_ms, elapsed_ms '
            . 'FROM public.core_worldknowledge_audit ' . $where . ' '
            . 'ORDER BY audit_id DESC LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    /**
     * Reads one bounded page of ring-buffer audit rows, newest first, with exact optional routing and request_id filters.
     *
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    public function pageRing(int $limit, int $offset, ?string $routing = null, ?string $requestId = null, ?string $status = null): array
    {
        $where = ['slot IS NOT NULL'];
        $params = [];
        if ($routing !== null && $routing !== '') {
            $where[] = 'routing_outcome = ?';
            $params[] = $routing;
        }
        if ($requestId !== null && $requestId !== '') {
            $where[] = 'request_id = ?';
            $params[] = $requestId;
        }
        if ($status !== null && $status !== '') {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        $limit = max(1, min(50, $limit));
        $offset = max(0, min(self::RETAINED, $offset));
        $sql = "SELECT audit_id AS id, slot, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at, "
            . 'request_id, status, routing_outcome, topics '
            . 'FROM public.core_worldknowledge_audit';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $rows = $this->connection()->fetchAllAssociative(
            $sql . ' ORDER BY audit_id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset,
            $params
        );
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        foreach ($rows as &$row) {
            $decoded = is_string($row['topics'] ?? null) ? json_decode($row['topics'], true) : [];
            $row['topics'] = is_array($decoded) ? $decoded : [];
            $row['id'] = (int) $row['id'];
            $row['slot'] = $row['slot'] === null ? null : (int) $row['slot'];
        }
        unset($row);

        return ['items' => $rows, 'has_more' => $more];
    }

    /**
     * Writes one bounded privacy-preserving ring row correlated by request_id (UUID).
     * Never stores raw player input, NPC names, or NPC knowledge tags.
     *
     * @param list<array<string, mixed>> $topics Up to 200 structured topic decision rows.
     * @param array<string, mixed> $meta Optional non-PII operational metadata.
     */
    public function recordRing(
        ?string $requestId,
        string $status,
        string $routingOutcome,
        array $topics,
        array $meta = []
    ): bool {
        $routing = in_array($routingOutcome, self::ROUTING_OUTCOMES, true) ? $routingOutcome : 'not_attempted';
        $validUuid = is_string($requestId)
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $requestId) === 1
            ? strtolower($requestId)
            : null;
        $boundedTopics = array_slice(array_values($topics), 0, 200);
        try {
            $topicsJson = json_encode($boundedTopics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $fallbackJson = is_string($meta['fallback'] ?? null)
                ? $meta['fallback']
                : json_encode($meta['fallback'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $groundedJson = is_string($meta['grounded_matches'] ?? null)
                ? $meta['grounded_matches']
                : json_encode($meta['grounded_matches'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $accessJson = is_string($meta['access_decisions'] ?? null)
                ? $meta['access_decisions']
                : json_encode($meta['access_decisions'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $selectedJson = is_string($meta['selected_articles'] ?? null)
                ? $meta['selected_articles']
                : json_encode($meta['selected_articles'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $rejectedJson = is_string($meta['rejected_candidates'] ?? null)
                ? $meta['rejected_candidates']
                : json_encode($meta['rejected_candidates'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $forcedJson = is_string($meta['forced_signals'] ?? null)
                ? $meta['forced_signals']
                : json_encode($meta['forced_signals'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $this->connection()->executeStatement(
                "WITH next AS (SELECT nextval('public.worldknowledge_audit_audit_id_seq') AS id)
                 INSERT INTO public.core_worldknowledge_audit (
                     audit_id, slot, request_id, created_at, algorithm_version, status, routing_outcome, topics,
                     request_type, npc_name, input_text, normalized_input, catalog_id, catalog_version,
                     grounded_matches, rejected_candidates, tag_decisions, context_tags, fallback,
                     forced_signals, access_decisions, selected_articles, settings, catalog_checksum,
                     prompt_hash, retrieval_elapsed_ms, elapsed_ms
                 )
                 SELECT id, (id % " . self::RETAINED . ")::smallint, CAST(? AS uuid), CURRENT_TIMESTAMP, ?, ?, ?, CAST(? AS jsonb),
                        ?, NULL, '', '', ?, ?,
                        CAST(? AS jsonb), CAST(? AS jsonb), '[]'::jsonb, '[]'::jsonb, CAST(? AS jsonb),
                        CAST(? AS jsonb), CAST(? AS jsonb), CAST(? AS jsonb), '{}'::jsonb, ?,
                        ?, ?, ?
                   FROM next
                 ON CONFLICT (slot) DO UPDATE SET
                     audit_id = EXCLUDED.audit_id,
                     request_id = EXCLUDED.request_id,
                     created_at = EXCLUDED.created_at,
                     algorithm_version = EXCLUDED.algorithm_version,
                     status = EXCLUDED.status,
                     routing_outcome = EXCLUDED.routing_outcome,
                     topics = EXCLUDED.topics,
                     request_type = EXCLUDED.request_type,
                     npc_name = NULL,
                     input_text = '',
                     normalized_input = '',
                     catalog_id = EXCLUDED.catalog_id,
                     catalog_version = EXCLUDED.catalog_version,
                     grounded_matches = EXCLUDED.grounded_matches,
                     rejected_candidates = EXCLUDED.rejected_candidates,
                     tag_decisions = '[]'::jsonb,
                     context_tags = '[]'::jsonb,
                     fallback = EXCLUDED.fallback,
                     forced_signals = EXCLUDED.forced_signals,
                     access_decisions = EXCLUDED.access_decisions,
                     selected_articles = EXCLUDED.selected_articles,
                     settings = '{}'::jsonb,
                     catalog_checksum = EXCLUDED.catalog_checksum,
                     prompt_hash = EXCLUDED.prompt_hash,
                     retrieval_elapsed_ms = EXCLUDED.retrieval_elapsed_ms,
                     elapsed_ms = EXCLUDED.elapsed_ms
                 WHERE public.core_worldknowledge_audit.audit_id < EXCLUDED.audit_id",
                [
                    $validUuid,
                    strval($meta['algorithm_version'] ?? 'wk-ring-v2'),
                    $status,
                    $routing,
                    $topicsJson,
                    strval($meta['request_type'] ?? 'conversation'),
                    $meta['catalog_id'] ?? null,
                    $meta['catalog_version'] ?? null,
                    $groundedJson,
                    $rejectedJson,
                    $fallbackJson,
                    $forcedJson,
                    $accessJson,
                    $selectedJson,
                    $meta['catalog_checksum'] ?? null,
                    $meta['prompt_hash'] ?? null,
                    strval($meta['retrieval_elapsed_ms'] ?? '0'),
                    strval($meta['elapsed_ms'] ?? '0'),
                ]
            );

            return true;
        } catch (DbalException|DriverException|\JsonException) {
            return false;
        }
    }

    /**
     * Compatibility entry point for callers passing a structured trace array.
     * Routes directly into the bounded 1,000-slot ring buffer with zero PII / raw input / NPC tags persisted.
     *
     * @param array<string, mixed> $values keyed by column name
     */
    public function record(array $values): bool
    {
        $requestId = isset($values['request_id']) && is_string($values['request_id']) ? $values['request_id'] : null;
        $status = strval($values['status'] ?? 'no_match');
        $routing = strval($values['routing_outcome'] ?? 'not_attempted');
        if (!in_array($routing, self::ROUTING_OUTCOMES, true)) {
            $routing = 'not_attempted';
        }
        $topics = [];
        if (isset($values['topics'])) {
            $decoded = is_string($values['topics']) ? json_decode($values['topics'], true) : $values['topics'];
            if (is_array($decoded)) {
                $topics = array_values($decoded);
            }
        } elseif (isset($values['access_decisions'])) {
            $decoded = is_string($values['access_decisions']) ? json_decode($values['access_decisions'], true) : $values['access_decisions'];
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    if (!is_array($entry) || trim(strval($entry['topic'] ?? '')) === '') {
                        continue;
                    }
                    $topics[] = [
                        'topic' => trim(strval($entry['topic'])),
                        'why' => trim(strval($entry['source'] ?? 'named')),
                        'decision' => trim(strval($entry['reason'] ?? ($entry['level'] ?? 'denied'))),
                        'access' => trim(strval($entry['level'] ?? 'denied')),
                    ];
                }
            }
        }

        // Strip any description bodies from access_decisions before persisting.
        $sanitizedAccess = [];
        if (isset($values['access_decisions'])) {
            $decoded = is_string($values['access_decisions']) ? json_decode($values['access_decisions'], true) : $values['access_decisions'];
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $clean = array_intersect_key($entry, array_flip(['topic', 'level', 'reason', 'source', 'quest_rules']));
                    if (array_key_exists('description', $entry)) {
                        $clean['description_chars'] = strlen(strval(is_scalar($entry['description']) ? $entry['description'] : ''));
                    }
                    $sanitizedAccess[] = $clean;
                }
            }
        }

        return $this->recordRing($requestId, $status, $routing, $topics, [
            'algorithm_version' => $values['algorithm_version'] ?? 'wk-ring-v2',
            'request_type' => $values['request_type'] ?? '',
            'catalog_id' => $values['catalog_id'] ?? null,
            'catalog_version' => $values['catalog_version'] ?? null,
            'catalog_checksum' => $values['catalog_checksum'] ?? null,
            'prompt_hash' => $values['prompt_hash'] ?? null,
            'retrieval_elapsed_ms' => $values['retrieval_elapsed_ms'] ?? '0',
            'elapsed_ms' => $values['elapsed_ms'] ?? '0',
            'grounded_matches' => $values['grounded_matches'] ?? '[]',
            'rejected_candidates' => $values['rejected_candidates'] ?? '[]',
            'fallback' => $values['fallback'] ?? '{}',
            'forced_signals' => $values['forced_signals'] ?? '[]',
            'access_decisions' => $sanitizedAccess,
            'selected_articles' => $values['selected_articles'] ?? '[]',
        ]);
    }

    /** @return array{0: string, 1: list<string>} */
    private function where(bool $matchedOnly, string $status): array
    {
        $clauses = [];
        $params = [];
        if ($matchedOnly) {
            $clauses[] = "status IN ('grounded', 'fallback_succeeded', 'ok')";
        }
        if ($status !== '') {
            $clauses[] = 'status = ?';
            $params[] = $status;
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }
}
