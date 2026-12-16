<?php

// The pronunciation dictionary statements of managers/TtsStudio/Native/tts_pronunciation.php on core_tts_pronunciation:
// the built-in seed, the table check, the list and the custom-row writes. Same SQL and literals on the same legacy session,
// so results (false when a statement failed) are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes pronunciation dictionary rows on one legacy session. */
final class PronunciationDictionaryDao
{
    private const TABLE = 'core_tts_pronunciation';

    public function __construct(private readonly object $db) {}

    /**
     * Adds one built-in entry unless its source already has a row; it starts disabled when the user turned off a matching
     * unscoped custom row. False when the statement failed.
     */
    public function seedBuiltin(string $sourceText, string $spokenText, string $oghmaTags): bool
    {
        $source = $this->db->escapeLiteral($sourceText);
        $spoken = $this->db->escapeLiteral($spokenText);
        $tags = $this->db->escapeLiteral($oghmaTags);
        $inserted = $this->db->execQuery(
            "INSERT INTO public.core_tts_pronunciation
                (source_text, spoken_text, npc_names, races, oghma_tags, is_builtin, enabled, updated_at)
             SELECT {$source}, {$spoken}, '', '', {$tags}, TRUE,
                 NOT EXISTS (
                     SELECT 1 FROM public.core_tts_pronunciation existing
                     WHERE LOWER(existing.source_text) = LOWER({$source})
                       AND existing.is_builtin = FALSE AND existing.enabled = FALSE
                       AND BTRIM(existing.npc_names) = '' AND BTRIM(existing.races) = ''
                       AND BTRIM(existing.oghma_tags) = ''
                 ), CURRENT_TIMESTAMP
             WHERE NOT EXISTS (
                 SELECT 1 FROM public.core_tts_pronunciation builtin
                 WHERE builtin.is_builtin AND LOWER(builtin.source_text) = LOWER({$source})
                   AND builtin.npc_names = '' AND builtin.races = ''
                   AND LOWER(builtin.oghma_tags) = LOWER({$tags})
             )
             ON CONFLICT DO NOTHING"
        );

        return $inserted !== false;
    }

    /** True when the table exists. */
    public function tableExists(): bool
    {
        $table = $this->db->escapeLiteral(self::TABLE);
        $row = $this->db->fetchOne(
            "SELECT 1 AS present
             FROM information_schema.tables
             WHERE table_schema = 'public' AND table_name = {$table}
             LIMIT 1"
        );

        return is_array($row) && intval($row['present'] ?? 0) === 1;
    }

    /** Up to 1024 rows, built-ins first, then by source text. */
    public function rows(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, source_text, spoken_text, npc_names, races, oghma_tags,
                    is_builtin, enabled, created_at, updated_at
             FROM public.' . self::TABLE . '
             ORDER BY is_builtin DESC, LOWER(source_text), id
             LIMIT 1024'
        );

        return is_array($rows) ? $rows : [];
    }

    /** Updates a custom row (when $id is positive) or adds one. The texts are already trimmed and length-limited. */
    public function saveCustom(?int $id, string $source, string $spoken, string $names, string $races, string $tags, bool $enabled): bool
    {
        $sourceValue = $this->db->escapeLiteral($source);
        $spokenValue = $this->db->escapeLiteral($spoken);
        $namesValue = $this->db->escapeLiteral($names);
        $racesValue = $this->db->escapeLiteral($races);
        $tagsValue = $this->db->escapeLiteral($tags);
        $enabledValue = $enabled ? 'TRUE' : 'FALSE';

        if ($id !== null && $id > 0) {
            return $this->db->execQuery(
                "UPDATE public." . self::TABLE . "
                 SET source_text = {$sourceValue}, spoken_text = {$spokenValue},
                     npc_names = {$namesValue}, races = {$racesValue}, oghma_tags = {$tagsValue},
                     enabled = {$enabledValue}, updated_at = CURRENT_TIMESTAMP
                 WHERE id = " . intval($id) . " AND is_builtin = FALSE"
            ) !== false;
        }

        return $this->db->execQuery(
            "INSERT INTO public." . self::TABLE . "
                (source_text, spoken_text, npc_names, races, oghma_tags, is_builtin, enabled, updated_at)
             VALUES ({$sourceValue}, {$spokenValue}, {$namesValue}, {$racesValue}, {$tagsValue},
                     FALSE, {$enabledValue}, CURRENT_TIMESTAMP)"
        ) !== false;
    }

    /** Turns one row on or off. */
    public function setEnabled(int $id, bool $enabled): bool
    {
        return $this->db->execQuery(
            'UPDATE public.' . self::TABLE . '
             SET enabled = ' . ($enabled ? 'TRUE' : 'FALSE') . ', updated_at = CURRENT_TIMESTAMP
             WHERE id = ' . intval($id)
        ) !== false;
    }

    /** Deletes one custom row. */
    public function deleteCustom(int $id): bool
    {
        return $this->db->execQuery(
            'DELETE FROM public.' . self::TABLE . '
             WHERE id = ' . intval($id) . ' AND is_builtin = FALSE'
        ) !== false;
    }
}
