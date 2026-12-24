<?php

// Reads and writes core_npc_biography_template_custom: reads by key, and the upserts and the export the NPC biography page uses.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractNpcBiographyTemplateCustom;
use Synth\Managers\SentimentManager\SentimentSeed;
use Doctrine\DBAL\Exception as DbalException;

/** Finds rows of core_npc_biography_template_custom. */
final class NpcBiographyTemplateCustomDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $npcName): ?AbstractNpcBiographyTemplateCustom
    {
        return $this->fresh()->find(AbstractNpcBiographyTemplateCustom::class, $npcName);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractNpcBiographyTemplateCustom> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractNpcBiographyTemplateCustom::class)->findBy([], ['npcName' => 'ASC'], max(1, $limit)));
    }

    /**
     * Inserts or updates one custom biography template keyed by npc_name. $fields holds npc_name, core, worldknowledge_tags,
     * npc_static_bio, personality, appearance, sentiments, occupation, skills, speechstyle, goals, voiceid, gender, race and refid.
     * Throws on a database error. @param array<string, mixed> $fields
     */
    public function upsert(array $fields): void
    {
        $rawSentiments = $fields['sentiments'] ?? null;
        $sentiments = ($rawSentiments === null || (is_string($rawSentiments) && trim($rawSentiments) === ''))
            ? null
            : SentimentSeed::encode($rawSentiments);
        $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_biography_template_custom
             (npc_name, core, worldknowledge_tags, npc_static_bio, personality, appearance, sentiments, occupation, skills, speechstyle, goals, voiceid, gender, race, refid)
             VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (npc_name)
             DO UPDATE SET
              core = EXCLUDED.core, worldknowledge_tags = EXCLUDED.worldknowledge_tags, npc_static_bio = EXCLUDED.npc_static_bio,
              personality = EXCLUDED.personality, appearance = EXCLUDED.appearance, sentiments = EXCLUDED.sentiments,
              occupation = EXCLUDED.occupation, skills = EXCLUDED.skills, speechstyle = EXCLUDED.speechstyle, goals = EXCLUDED.goals,
              voiceid = EXCLUDED.voiceid, gender = EXCLUDED.gender, race = EXCLUDED.race, refid = EXCLUDED.refid',
            [
                $fields['npc_name'], $fields['core'], $fields['worldknowledge_tags'], $fields['npc_static_bio'], $fields['personality'],
                $fields['appearance'], $sentiments, $fields['occupation'], $fields['skills'], $fields['speechstyle'],
                $fields['goals'], $fields['voiceid'], $fields['gender'], $fields['race'], $fields['refid'],
            ]
        );
    }

    /** Every custom template for the CSV export, ordered by npc_name. @return list<array<string, mixed>> */
    public function exportRows(): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT npc_name, core, worldknowledge_tags, npc_static_bio, personality, appearance, sentiments, occupation, skills,
                    speechstyle, goals, voiceid, gender, race, refid
             FROM public.core_npc_biography_template_custom ORDER BY npc_name ASC'
        );
    }

    private const IMPORT_COLUMNS = ['npc_name', 'core', 'worldknowledge_tags', 'npc_static_bio', 'appearance', 'personality', 'sentiments',
        'occupation', 'skills', 'speechstyle', 'goals', 'voiceid', 'gender', 'race', 'refid'];

    /**
     * Stores one imported biography template by npc_name, replacing every given column (a null text value is stored as '',
     * while an empty or null sentiments value is stored as SQL NULL). Columns outside the known set are refused.
     *
     * @param array<string, mixed> $row column => value, including npc_name
     */
    public function upsertImported(array $row): bool
    {
        $row = array_intersect_key($row, array_flip(self::IMPORT_COLUMNS));
        if (!isset($row['npc_name'])) {
            return false;
        }
        // An upload shows as Custom, also when it replaces a biography typed on the page.
        $updates = ["origin = 'import'"];
        $placeholders = [];
        $params = [];
        foreach ($row as $column => $value) {
            $updates[] = $column.' = EXCLUDED.'.$column;
            if ($column === 'sentiments') {
                $placeholders[] = 'CAST(? AS jsonb)';
                $params[] = ($value === null || (is_string($value) && trim($value) === ''))
                    ? null
                    : SentimentSeed::encode($value);
            } else {
                $placeholders[] = '?';
                $params[] = (string) $value;
            }
        }
        try {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_npc_biography_template_custom ('.implode(', ', array_keys($row)).') VALUES ('
                .implode(', ', $placeholders).') ON CONFLICT (npc_name) DO UPDATE SET '.implode(', ', $updates),
                $params
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }
}
