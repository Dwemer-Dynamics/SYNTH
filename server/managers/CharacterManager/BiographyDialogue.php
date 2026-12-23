<?php

/**
 * Reads optional dialogue, recent events, and middle-term recollections for Generate Biography rewrites.
 */
declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Doctrine\DBAL\ParameterType;
use Synth\Core\DbManager\Database;

final class BiographyDialogue
{
    public const DEFAULT_DIALOGUE_LIMIT = 30;
    public const MAX_DIALOGUE_LIMIT = 80;
    public const MAX_DIALOGUE_CHARS = 6000;
    public const DEFAULT_EVENT_LIMIT = 100;
    public const MAX_EVENT_LIMIT = 200;
    public const MAX_EVENT_CHARS = 10000;

    /**
     * Reads the newest spoken dialogue exchanges involving the NPC, returned oldest first.
     *
     * @return list<string>
     */
    public static function recentDialogue(int $npcId, int $limit = self::DEFAULT_DIALOGUE_LIMIT, int $maxChars = self::MAX_DIALOGUE_CHARS): array
    {
        $limit = max(1, min(self::MAX_DIALOGUE_LIMIT, $limit));
        $maxChars = max(500, $maxChars);
        try {
            $conn = Database::getEntityManager()->getConnection();
            $rows = $conn->fetchAllAssociative(
                "SELECT h.event_payload->>'speaker' AS speaker,
                        h.event_payload->>'text' AS line_text,
                        h.event_payload->>'data' AS legacy_data
                   FROM public.core_npc n
                   JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
                   JOIN public.core_history_event h ON h.playthrough_id = a.playthrough_id
                   JOIN public.core_runtime_context c ON c.session_id = h.session_id
                    AND c.generation = h.generation
                    AND c.snapshot_sequence = h.context_sequence
                    AND c.playthrough_id = h.playthrough_id
                  WHERE n.id = :npc_id
                    AND c.target_identity_id = a.id
                    AND h.event_payload->>'type' IN ('chat', 'inputtext', 'inputtext_s', 'rechat')
                  ORDER BY h.id DESC
                  LIMIT :limit",
                ['npc_id' => $npcId, 'limit' => $limit],
                ['npc_id' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
            );
        } catch (\Throwable) {
            return [];
        }

        return self::formatBoundedLines($rows, $maxChars);
    }

    /**
     * Reads recent non-dialogue world/context events for the NPC when the caller did not supply selected events.
     *
     * @return list<string>
     */
    public static function recentEvents(int $npcId, int $limit = self::DEFAULT_EVENT_LIMIT, int $maxChars = self::MAX_EVENT_CHARS): array
    {
        $limit = max(1, min(self::MAX_EVENT_LIMIT, $limit));
        $maxChars = max(500, $maxChars);
        try {
            $conn = Database::getEntityManager()->getConnection();
            $rows = $conn->fetchAllAssociative(
                "SELECT h.event_payload->>'type' AS event_type,
                        h.event_payload->>'text' AS line_text,
                        h.event_payload->>'data' AS legacy_data
                   FROM public.core_npc n
                   JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
                   JOIN public.core_history_event h ON h.playthrough_id = a.playthrough_id
                   JOIN public.core_runtime_context c ON c.session_id = h.session_id
                    AND c.generation = h.generation
                    AND c.snapshot_sequence = h.context_sequence
                    AND c.playthrough_id = h.playthrough_id
                  WHERE n.id = :npc_id
                    AND c.target_identity_id = a.id
                    AND COALESCE(h.event_payload->>'type', '') NOT IN ('chat', 'inputtext', 'inputtext_s', 'rechat')
                  ORDER BY h.id DESC
                  LIMIT :limit",
                ['npc_id' => $npcId, 'limit' => $limit],
                ['npc_id' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
            );
        } catch (\Throwable) {
            return [];
        }

        return self::formatBoundedLines($rows, $maxChars);
    }

    /**
     * Normalizes selected preview event objects into bounded text lines.
     *
     * @param array<int, mixed> $selectedEvents
     * @return list<string>
     */
    public static function normalizeSelectedEvents(array $selectedEvents, int $maxChars = self::MAX_EVENT_CHARS): array
    {
        $lines = [];
        $used = 0;
        foreach ($selectedEvents as $entry) {
            if (is_string($entry)) {
                $line = trim($entry);
            } elseif (is_array($entry)) {
                $label = trim((string) ($entry['label'] ?? ''));
                $content = trim((string) ($entry['content'] ?? ($entry['data'] ?? '')));
                $line = $label !== '' && $content !== '' ? "{$label}: {$content}" : ($content !== '' ? $content : $label);
            } else {
                continue;
            }
            if ($line === '') {
                continue;
            }
            $line = mb_substr($line, 0, 400, 'UTF-8');
            if ($used + mb_strlen($line, 'UTF-8') > $maxChars) {
                break;
            }
            $lines[] = $line;
            $used += mb_strlen($line, 'UTF-8') + 1;
        }

        return $lines;
    }

    /**
     * Extracts the latest middle-term recollection from an NPC's extended_data.
     *
     * @param array<string, mixed> $extendedData
     */
    public static function latestMemory(array $extendedData, int $maxChars = 2500): ?string
    {
        $memories = $extendedData['middle_term_memory'] ?? null;
        if (is_string($memories) && trim($memories) !== '') {
            return mb_substr(trim($memories), 0, $maxChars, 'UTF-8');
        }
        if (is_array($memories) && $memories !== []) {
            $last = end($memories);
            if (is_string($last) && trim($last) !== '') {
                return mb_substr(trim($last), 0, $maxChars, 'UTF-8');
            }
            if (is_array($last) && is_string($last['summary'] ?? null) && trim($last['summary']) !== '') {
                return mb_substr(trim($last['summary']), 0, $maxChars, 'UTF-8');
            }
        }

        return null;
    }

    /**
     * Formats newest-first DB rows into oldest-first bounded text lines.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function formatBoundedLines(array $rows, int $maxChars): array
    {
        $kept = [];
        $used = 0;
        foreach ($rows as $row) {
            $body = trim((string) ($row['line_text'] ?? ''));
            if ($body === '') {
                $body = trim((string) ($row['legacy_data'] ?? ''));
            }
            if ($body === '') {
                continue;
            }
            $prefix = trim((string) ($row['speaker'] ?? ($row['event_type'] ?? '')));
            $line = $prefix !== '' && !str_starts_with($body, $prefix . ':') ? "{$prefix}: {$body}" : $body;
            $line = mb_substr(preg_replace('/\s+/u', ' ', $line) ?? $line, 0, 400, 'UTF-8');
            $len = mb_strlen($line, 'UTF-8') + 1;
            if ($used + $len > $maxChars && $kept !== []) {
                break;
            }
            $kept[] = $line;
            $used += $len;
        }

        return array_reverse($kept);
    }
}
