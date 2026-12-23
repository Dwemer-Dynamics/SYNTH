<?php

// Stores and reads the latest correlated World Knowledge retrieval decisions in a bounded 1,000-slot ring buffer.
// Privacy-preserving: zero PII, zero raw player input, and zero NPC tags are persisted or returned.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\WorldknowledgeAuditDao;
use Synth\Core\Entities\Base\AbstractWorldknowledgeAudit;
use Throwable;

/** One row of core_worldknowledge_audit plus bounded 1,000-slot request_id-correlated ring operations. */
final class WorldknowledgeAudit extends AbstractWorldknowledgeAudit
{
    use CopiesMappedEntity;

    public const RETAINED = WorldknowledgeAuditDao::RETAINED;
    public const ROUTING = WorldknowledgeAuditDao::ROUTING_OUTCOMES;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractWorldknowledgeAudit $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Accepts only lowercase/canonical UUID correlation strings. */
    public static function validRequestId(?string $id): bool
    {
        return $id !== null && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $id) === 1;
    }

    /**
     * Writes at most one bounded privacy-preserving ring record correlated by UUID request_id.
     * Silently skips invalid request IDs or unavailable databases so retrieval is never interrupted.
     *
     * @param list<array<string, mixed>> $topics
     */
    public static function recordRing(
        ?string $requestId,
        string $status,
        string $routing,
        array $topics,
        ?object $db = null
    ): void {
        if (!self::validRequestId($requestId)) {
            return;
        }
        try {
            WorldknowledgeAuditDao::current($db)->recordRing($requestId, $status, $routing, $topics);
        } catch (Throwable) {
            // Optional audit must never disrupt dialogue retrieval.
        }
    }

    /**
     * Reads one bounded page of ring-buffer audit rows, newest first, with optional exact routing and request_id filters.
     *
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    public static function pageRing(
        int $limit,
        int $offset,
        ?string $routing = null,
        ?string $requestId = null,
        ?object $db = null,
        ?string $status = null
    ): array {
        return WorldknowledgeAuditDao::current($db)->pageRing($limit, $offset, $routing, $requestId, $status);
    }

    /**
     * One page of retrieval decisions, newest first, with matching total (control panel compatibility view).
     * Never exposes raw player input or NPC tags for ring rows.
     *
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public static function page(int $limit, int $offset, bool $matchedOnly, string $status): array
    {
        $dao = WorldknowledgeAuditDao::current();
        $json = static function (mixed $value): array {
            $decoded = is_string($value) ? json_decode($value, true) : null;

            return is_array($decoded) ? $decoded : [];
        };
        $topics = static function (array $entries, int $limit = 12): array {
            $names = [];
            foreach ($entries as $entry) {
                $topic = is_array($entry) ? trim((string) ($entry['topic'] ?? '')) : '';
                if ($topic !== '' && !in_array($topic, $names, true) && count($names) < $limit) {
                    $names[] = $topic;
                }
            }

            return $names;
        };
        $items = array_map(static function (array $row) use ($json, $topics): array {
            $shared = [];
            $withheld = [];
            foreach ($json($row['selected_articles']) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $level = strtolower(trim((string) ($entry['level'] ?? '')));
                $view = ['topic' => trim((string) ($entry['topic'] ?? '')), 'level' => $level];
                if ($level === 'denied') {
                    $withheld[] = $view;
                } else {
                    $shared[] = $view;
                }
            }
            $access = [];
            foreach ($json($row['access_decisions']) as $decision) {
                if (!is_array($decision)) {
                    continue;
                }
                $view = array_intersect_key($decision, array_flip(['topic', 'level', 'reason', 'matched', 'source', 'quest_rules', 'description_chars']));
                if (array_key_exists('description', $decision)) {
                    $view['description_chars'] = strlen((string) (is_scalar($decision['description']) ? $decision['description'] : ''));
                }
                $access[] = $view;
            }
            $fallback = $json($row['fallback']);

            return [
                'audit_id' => (int) $row['audit_id'],
                'slot' => $row['slot'] === null ? null : (int) $row['slot'],
                'request_id' => $row['request_id'],
                'routing_outcome' => (string) ($row['routing_outcome'] ?? 'not_attempted'),
                'topics' => $json($row['topics'] ?? '[]'),
                'created_at' => (string) $row['created_at'],
                'status' => (string) $row['status'],
                'request_type' => (string) $row['request_type'],
                'npc_name' => null,
                'input_text' => '',
                'catalog_version' => $row['catalog_version'],
                'algorithm_version' => (string) $row['algorithm_version'],
                'grounded_topics' => $topics($json($row['grounded_matches'])),
                'rejected_topics' => $topics($json($row['rejected_candidates'])),
                'context_tags' => [],
                'shared' => $shared,
                'withheld' => $withheld,
                'access' => $access,
                'fallback' => [
                    'eligible' => !empty($fallback['eligible']),
                    'attempted' => !empty($fallback['attempted']),
                    'error' => trim((string) (is_scalar($fallback['error'] ?? null) ? $fallback['error'] : '')),
                    'resolved' => count(is_array($fallback['resolved_topics'] ?? null) ? $fallback['resolved_topics'] : []),
                ],
                'retrieval_elapsed_ms' => $row['retrieval_elapsed_ms'] === null ? null : round((float) $row['retrieval_elapsed_ms'], 2),
                'elapsed_ms' => $row['elapsed_ms'] === null ? null : round((float) $row['elapsed_ms'], 2),
            ];
        }, $dao->pageFiltered($limit, $offset, $matchedOnly, $status));

        return ['total' => $dao->countFiltered($matchedOnly, $status), 'items' => $items];
    }
}
