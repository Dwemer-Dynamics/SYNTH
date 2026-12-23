<?php

// Reads and writes core_vision_look, the PipVision looks of places and NPCs (managers/VisualContext/VisionLooks).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractVisionLook;

/** Finds, lists and writes looks. */
final class VisionLookDao
{
    use UsesEntityManager;

    private const COLUMNS = 'id, subject_kind, subject_key, playthrough_id, subject_name, description, authored, locked, worn,
        source_capture_id, described_at, updated_at::text AS updated_at';

    /** Locked and authored looks always count; a described one while younger than the bound hours (0: always). */
    private const KNOWN = "(locked OR COALESCE(authored, '') <> '' OR (description <> '' AND (CAST(? AS integer) = 0
        OR described_at IS NULL OR described_at > now() - (CAST(? AS integer) * INTERVAL '1 hour'))))";

    /** One look by id, or null. */
    public function find(int|string $id): ?AbstractVisionLook
    {
        return $this->fresh()->find(AbstractVisionLook::class, $id);
    }

    /** One look as a row, or null. @return array<string, mixed>|null */
    public function row(int $id): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT ' . self::COLUMNS . ' FROM public.core_vision_look WHERE id = ?', [$id]);

        return $row === false ? null : $row;
    }

    /** Every look, places first, then by name, at most $limit. @return list<array<string, mixed>> */
    public function listAll(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . " FROM public.core_vision_look
             ORDER BY subject_kind = 'npc', lower(subject_name), playthrough_id, id LIMIT " . max(1, $limit)
        );
    }

    /** Whether the place look $placeKey is locked, authored or described within $maxAgeHours (0: ever). */
    public function placeKnown(string $placeKey, int $maxAgeHours): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_vision_look
              WHERE subject_kind = 'location' AND subject_key = ? AND playthrough_id = ''
                AND " . self::KNOWN . ' LIMIT 1',
            [$placeKey, $maxAgeHours, $maxAgeHours]
        ) !== false;
    }

    /**
     * The keys of place looks placeKnown() accepts, most recently changed first, at most $limit,
     * each at most $maxBytes bytes. @return list<string>
     */
    public function knownPlaceKeys(int $limit, int $maxBytes, int $maxAgeHours): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT subject_key FROM public.core_vision_look
              WHERE subject_kind = 'location' AND playthrough_id = '' AND octet_length(subject_key) <= ?
                AND " . self::KNOWN . '
              ORDER BY updated_at DESC, id DESC LIMIT ' . max(1, $limit),
            [$maxBytes, $maxAgeHours, $maxAgeHours]
        ));
    }

    /** Whether the NPC look $npcKey of this playthrough is locked, authored or described within $maxAgeHours (0: ever). */
    public function npcKnown(string $npcKey, string $playthroughId, int $maxAgeHours): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_vision_look
              WHERE subject_kind = 'npc' AND subject_key = ? AND playthrough_id = ? AND " . self::KNOWN . ' LIMIT 1',
            [$npcKey, $playthroughId, $maxAgeHours, $maxAgeHours]
        ) !== false;
    }

    /**
     * The lowercase playthrough|plugin|form id of the NPCs npcKnown() accepts, most recently changed first, at most $limit,
     * each at most $maxBytes bytes. @return list<string>
     */
    public function knownNpcKeys(int $limit, int $maxBytes, int $maxAgeHours): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT lower(l.playthrough_id) || '|' || lower(a.origin_plugin) || '|' || lower(a.full_form_id)
               FROM (SELECT id, subject_key, playthrough_id, updated_at FROM public.core_vision_look
                      WHERE subject_kind = 'npc' AND " . self::KNOWN . ") l
               JOIN public.core_npc n ON n.id::text = l.subject_key
               JOIN public.core_actor_identity a ON a.id = n.actor_identity_id AND a.game = 'fo4' AND a.playthrough_id = l.playthrough_id
              WHERE octet_length(l.playthrough_id) + octet_length(a.origin_plugin) + octet_length(a.full_form_id) + 2 <= ?
              ORDER BY l.updated_at DESC, l.id DESC LIMIT " . max(1, $limit),
            [$maxAgeHours, $maxAgeHours, $maxBytes]
        ));
    }

    /**
     * Stores a description made from a capture, creating the look when missing. A locked look keeps its text: false then.
     * The authored text is never changed.
     */
    public function describe(string $kind, string $key, string $playthroughId, string $name, string $description, string $worn, ?int $captureId): bool
    {
        return $this->connection()->executeStatement(
            "INSERT INTO public.core_vision_look AS l
                (subject_kind, subject_key, playthrough_id, subject_name, description, worn, source_capture_id, described_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, now(), now())
             ON CONFLICT (subject_kind, subject_key, playthrough_id) DO UPDATE SET
                subject_name = EXCLUDED.subject_name, description = EXCLUDED.description, worn = EXCLUDED.worn,
                source_capture_id = EXCLUDED.source_capture_id, described_at = EXCLUDED.described_at, updated_at = now()
             WHERE NOT l.locked",
            [$kind, $key, $playthroughId, $name, $description, $worn, $captureId]
        ) > 0;
    }

    /** Makes $text the authored, locked look of a subject, creating the look when missing. */
    public function keepAuthored(string $kind, string $key, string $playthroughId, string $name, string $text, ?int $captureId): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO public.core_vision_look AS l
                (subject_kind, subject_key, playthrough_id, subject_name, authored, locked, source_capture_id, updated_at)
             VALUES (?, ?, ?, ?, ?, TRUE, ?, now())
             ON CONFLICT (subject_kind, subject_key, playthrough_id) DO UPDATE SET
                authored = EXCLUDED.authored, locked = TRUE, source_capture_id = EXCLUDED.source_capture_id, updated_at = now()",
            [$kind, $key, $playthroughId, $name, $text, $captureId]
        );
    }

    /**
     * Writes the authored text (null for none) and the lock of one look, only while it is unchanged since $expected (its
     * updated_at as read). False when it does not exist or changed.
     */
    public function edit(int $id, ?string $authored, bool $locked, string $expected): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_vision_look SET authored = ?, locked = CAST(? AS boolean), updated_at = now() WHERE id = ? AND updated_at::text = ?',
            [$authored, $locked ? 'true' : 'false', $id, $expected]
        ) > 0;
    }

    /** Forgets the described text of an unlocked look; the authored text and the lock stay. False when nothing changed. */
    public function forget(int $id): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_vision_look SET description = '', worn = '', source_capture_id = NULL, described_at = NULL, updated_at = now()
             WHERE id = ? AND NOT locked AND (description <> '' OR described_at IS NOT NULL)",
            [$id]
        ) > 0;
    }

    /** Deletes one look. False when it does not exist. */
    public function delete(int $id): bool
    {
        return $this->connection()->executeStatement('DELETE FROM public.core_vision_look WHERE id = ?', [$id]) > 0;
    }

    /**
     * The looks a prompt shows: the place's look and, when $npcKey is given, that NPC's look in $playthroughId, else one kept
     * without a playthrough (a capture that named none). Rows without authored or described text are left out; the place
     * comes first, then the NPC's own playthrough. @return list<array<string, mixed>>
     */
    public function forPrompt(string $placeKey, ?string $npcKey, string $playthroughId): array
    {
        $sql = "SELECT subject_kind, subject_name, COALESCE(NULLIF(authored, ''), description) AS text,
                       (authored IS NOT NULL AND authored <> '') AS is_authored, worn
                  FROM public.core_vision_look
                 WHERE ((subject_kind = 'location' AND subject_key = ? AND playthrough_id = '')";
        $params = [$placeKey];
        if ($npcKey !== null) {
            $sql .= " OR (subject_kind = 'npc' AND subject_key = ? AND playthrough_id IN (?, ''))";
            array_push($params, $npcKey, $playthroughId);
        }
        $sql .= ") AND COALESCE(NULLIF(authored, ''), description) <> '' ORDER BY subject_kind = 'npc', playthrough_id = '' LIMIT 3";

        return $this->connection()->fetchAllAssociative($sql, $params);
    }
}
