<?php

// The native relationship reads of managers/Relationships/Native (synth_relationship.php, synth_relationship_interaction.php).
// Each runs on the connection of the caller's native request lock, after the relationship visibility CTE the caller built
// for its saved frontier. Same SQL, parameters and failure messages as before.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads saved native relationship state at one actor's frontier. */
final class NativeRelationshipDao
{
    /** The newest relationship row toward this subject, or false; throws when unreadable. */
    public static function latestToward($connection, string $visibleCte, mixed $subjectId): array|false
    {
        $result = @pg_query_params($connection, $visibleCte
            .'SELECT history_event_id,affinity,relationship_type,details FROM native_relationships
                WHERE subject_identity_id=$1 ORDER BY history_event_id DESC LIMIT 1', [$subjectId]);
        if (!$result) throw new \RuntimeException('Unable to read native relationship');

        return pg_fetch_assoc($result);
    }

    /** True when some subject's current relationship already has this type. */
    public static function typeInUse($connection, string $visibleCte, string $type): bool
    {
        $known = @pg_query_params($connection, $visibleCte
            .'SELECT 1 FROM (SELECT DISTINCT ON(subject_identity_id) relationship_type FROM native_relationships
                    ORDER BY subject_identity_id,history_event_id DESC) current_types WHERE relationship_type=$1 LIMIT 1', [$type]);

        return $known && pg_fetch_assoc($known);
    }

    /** This request's own relationship response (id and payload), or false; throws when unreadable. */
    public static function ownedResponse($connection, string $visibleCte, array $event): array|false
    {
        $result = @pg_query_params($connection, $visibleCte
            .'SELECT history_event_id,response_payload FROM relationship_response_evidence
                WHERE session_id=$1 AND request_id=$2 AND generation=$3 AND context_sequence=$4',
            [$event['session_id'], $event['request_id'], $event['generation'], $event['context_sequence']]);
        if (!$result) throw new \RuntimeException('Unable to load owned relationship response');

        return pg_fetch_assoc($result);
    }

    /** One visible relationship response's payload, or false; throws when unreadable. */
    public static function responsePayload($connection, string $visibleCte, int $responseId): array|false
    {
        $result = @pg_query_params($connection, $visibleCte
            .'SELECT response_payload FROM relationship_response_evidence WHERE history_event_id=$1', [$responseId]);
        if (!$result) throw new \RuntimeException('Unable to resolve relationship interaction evidence');

        return pg_fetch_assoc($result);
    }

    /**
     * Whether the reader's frontier exists (available) and its newest relationship toward the subject, or false; throws when
     * unreadable.
     */
    public static function participantState($connection, string $visibleCte, mixed $subjectId): array|false
    {
        $result = @pg_query_params($connection, $visibleCte
            .'SELECT EXISTS(SELECT 1 FROM native_ancestry WHERE depth=1) AS available,r.*
                    FROM (SELECT 1) one LEFT JOIN LATERAL (SELECT history_event_id,affinity,relationship_type,details
                        FROM native_relationships WHERE subject_identity_id=$1 ORDER BY history_event_id DESC LIMIT 1) r ON TRUE', [$subjectId]);
        if (!$result) throw new \RuntimeException('Unable to read relationship participant state');

        return pg_fetch_assoc($result);
    }
}
