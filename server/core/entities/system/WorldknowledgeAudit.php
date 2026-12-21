<?php

// One row of core_worldknowledge_audit as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\WorldknowledgeAuditDao;
use Synth\Core\Entities\Base\AbstractWorldknowledgeAudit;

/** One row of core_worldknowledge_audit. */
final class WorldknowledgeAudit extends AbstractWorldknowledgeAudit
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractWorldknowledgeAudit $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * One page of retrieval decisions, newest first, with the matching total. $matchedOnly keeps grounded and
     * fallback_succeeded rows; $status ('' for any) is one exact status. Each row is projected for the audit page: topic
     * names, the articles a character received or was refused, the access decisions without article bodies (only their
     * length), and the fallback's outcome. Article text and the stored settings never leave the server here.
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
                $view = array_intersect_key($decision, array_flip(['topic', 'level', 'reason', 'matched', 'source', 'quest_rules']));
                if (array_key_exists('description', $decision)) {
                    $view['description_chars'] = strlen((string) (is_scalar($decision['description']) ? $decision['description'] : ''));
                }
                $access[] = $view;
            }
            $fallback = $json($row['fallback']);
            $tags = array_values(array_filter($json($row['context_tags']), 'is_scalar'));

            return [
                'audit_id' => (int) $row['audit_id'],
                'created_at' => (string) $row['created_at'],
                'status' => (string) $row['status'],
                'request_type' => (string) $row['request_type'],
                'npc_name' => $row['npc_name'],
                'input_text' => (string) $row['input_text'],
                'catalog_version' => $row['catalog_version'],
                'algorithm_version' => (string) $row['algorithm_version'],
                'grounded_topics' => $topics($json($row['grounded_matches'])),
                'rejected_topics' => $topics($json($row['rejected_candidates'])),
                'context_tags' => array_slice(array_map('strval', $tags), 0, 60),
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
