<?php

// Reads the NPCs that may get an automatic first biography and writes it. Owns core_npc_biography_generation (one row of
// attempts per NPC) and the one conditional core_npc write that stores a generated biography only into empty fields.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Synth\Core\Entities\Base\AbstractNpcBiographyGeneration;

/** Finds NPCs due for a first biography and records each attempt. */
final class NpcBiographyGenerationDao
{
    use UsesEntityManager;

    /** The core_npc columns a first biography writes; it is stored only while every one of them is empty. */
    public const FIELDS = ['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle'];
    /** All core_npc columns that the manual Generate Biography dialog may rewrite. */
    public const REWRITABLE_FIELDS = ['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle', 'goals'];

    // The condition "every biography field is empty" on core_npc n.
    private const BLANK = "btrim(COALESCE(n.core, '')) = '' AND btrim(COALESCE(n.npc_static_bio, '')) = ''
        AND btrim(COALESCE(n.personality, '')) = '' AND btrim(COALESCE(n.occupation, '')) = ''
        AND btrim(COALESCE(n.speechstyle, '')) = ''";

    /** One row by NPC id, or null. */
    public function find(int $npcId): ?AbstractNpcBiographyGeneration
    {
        return $this->fresh()->find(AbstractNpcBiographyGeneration::class, $npcId);
    }

    /**
     * NPCs due for a first biography, lowest id first, at most $limit: linked to a Fallout 4 actor, not locked, not the
     * narrator, every biography field empty, no biography template under their name, not waiting after a failed attempt,
     * and the addressed NPC of at least $minLines delivered replies in their actor's playthrough. Lines are counted only up
     * to $minLines, so a long history costs no more than a short one. Reads only.
     *
     * @return list<array{npc_id: int, name: string, lines: int}>
     */
    public function autofillCandidates(int $minLines, int $limit): array
    {
        if ($minLines < 1 || $limit < 1) {
            throw new InvalidArgumentException('Candidates need a positive line count and limit.');
        }
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT n.id AS npc_id, n.npc_name AS name, counted.total AS lines
               FROM public.core_npc n
               JOIN public.core_actor_identity a ON a.id = n.actor_identity_id AND a.game = 'fo4'
               LEFT JOIN public.core_npc_biography_generation g ON g.npc_id = n.id
               CROSS JOIN LATERAL (
                   SELECT count(*) AS total FROM (
                       SELECT 1 FROM public.core_history_event h
                         JOIN public.core_runtime_context c ON c.session_id = h.session_id AND c.generation = h.generation
                          AND c.snapshot_sequence = h.context_sequence AND c.playthrough_id = h.playthrough_id
                        WHERE h.playthrough_id = a.playthrough_id AND c.target_identity_id = a.id
                          AND h.event_payload->>'type' = 'chat'
                          AND COALESCE(h.event_payload->>'delivery_state', '') IN ('emitted', 'spoken', 'presented')
                        LIMIT :lines) heard) counted
              WHERE COALESCE(n.lock_profile, 0) <> 1 AND n.npc_name <> 'The Narrator' AND " . self::BLANK . "
                AND NOT EXISTS (SELECT 1 FROM synth.combined_bio_templates t WHERE t.npc_name = n.npc_name)
                AND (g.next_attempt_at IS NULL OR g.next_attempt_at <= now())
                AND counted.total >= :lines
              ORDER BY n.id LIMIT :limit",
            ['lines' => $minLines, 'limit' => $limit],
            ['lines' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['npc_id' => (int) $row['npc_id'], 'name' => (string) $row['name'],
            'lines' => (int) $row['lines']], $rows);
    }

    /**
     * What a first biography is written from, and whether the NPC may get one now; null when the NPC does not exist.
     *
     * @return array{name: string, race: ?string, gender: ?string, locked: bool, has_actor: bool, has_biography: bool, has_template: bool}|null
     */
    public function subject(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT n.npc_name, n.race, n.gender, COALESCE(n.lock_profile, 0) = 1 AS locked,
                    EXISTS (SELECT 1 FROM public.core_actor_identity a WHERE a.id = n.actor_identity_id AND a.game = 'fo4') AS has_actor,
                    NOT (" . self::BLANK . ") AS has_biography,
                    EXISTS (SELECT 1 FROM synth.combined_bio_templates t WHERE t.npc_name = n.npc_name) AS has_template
               FROM public.core_npc n WHERE n.id = ?",
            [$npcId]
        );
        if ($row === false) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return ['name' => (string) $row['npc_name'], 'race' => $text($row['race']), 'gender' => $text($row['gender']),
            'locked' => (bool) $row['locked'], 'has_actor' => (bool) $row['has_actor'],
            'has_biography' => (bool) $row['has_biography'], 'has_template' => (bool) $row['has_template']];
    }

    /**
     * Stores a generated biography only while the NPC is unlocked and every biography field is still empty, and clears
     * its attempt record; returns false, storing nothing, when either no longer holds. Call inside the caller's transaction.
     *
     * @param array<string, string> $fields every column of FIELDS
     */
    public function fillEmpty(int $npcId, array $fields): bool
    {
        if (array_keys($fields) !== self::FIELDS) {
            throw new InvalidArgumentException('A first biography sets exactly the biography fields.');
        }
        $written = $this->connection()->fetchOne(
            'UPDATE public.core_npc n SET core = :core, npc_static_bio = :npc_static_bio, personality = :personality,
                    occupation = :occupation, speechstyle = :speechstyle
              WHERE n.id = :id AND COALESCE(n.lock_profile, 0) <> 1 AND ' . self::BLANK . ' RETURNING 1',
            ['id' => $npcId] + $fields
        ) !== false;
        if ($written) {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_npc_biography_generation (npc_id, failures, last_attempt_at, generated_at)
                 VALUES (?, 0, now(), now())
                 ON CONFLICT (npc_id) DO UPDATE SET failures = 0, last_attempt_at = now(), next_attempt_at = NULL,
                    last_error = NULL, generated_at = now()',
                [$npcId]
            );
        }

        return $written;
    }

    /**
     * Records a failed attempt with a fixed error code and holds the NPC back: 10 minutes after the first failure in a row,
     * doubling each time, at most a day.
     */
    public function recordFailure(int $npcId, string $errorCode): void
    {
        if (preg_match('/^[a-z_]{1,64}$/D', $errorCode) !== 1) {
            throw new InvalidArgumentException('An attempt error is a fixed code.');
        }
        $this->connection()->executeStatement(
            "INSERT INTO public.core_npc_biography_generation AS g (npc_id, failures, last_attempt_at, next_attempt_at, last_error)
             VALUES (:id, 1, now(), now() + interval '10 minutes', :error)
             ON CONFLICT (npc_id) DO UPDATE SET failures = g.failures + 1, last_attempt_at = now(), last_error = EXCLUDED.last_error,
                next_attempt_at = now() + LEAST(interval '1 day', interval '10 minutes' * power(2, LEAST(g.failures, 10)))",
            ['id' => $npcId, 'error' => $errorCode]
        );
    }

    /**
     * Reads the NPC's character sheet and metadata needed by Generate Biography rewrites; null when not found.
     *
     * @return array<string, mixed>|null
     */
    public function sheet(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT n.id, n.npc_name, n.race, n.gender, n.base, n.core, n.npc_static_bio, n.personality,
                    n.occupation, n.speechstyle, n.appearance, n.skills, n.goals, n.extended_data,
                    n.actor_identity_id, COALESCE(n.lock_profile, 0) = 1 AS locked,
                    EXISTS (SELECT 1 FROM public.core_actor_identity a WHERE a.id = n.actor_identity_id AND a.game = 'fo4') AS has_actor,
                    NOT (" . self::BLANK . ") AS has_biography,
                    EXISTS (SELECT 1 FROM synth.combined_bio_templates t WHERE t.npc_name = n.npc_name) AS has_template
               FROM public.core_npc n WHERE n.id = ?",
            [$npcId]
        );
        if ($row === false) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $sheet = [];
        foreach (['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle', 'appearance', 'skills', 'goals'] as $col) {
            $val = $text($row[$col] ?? null);
            if ($val !== null) {
                $sheet[$col] = $val;
            }
        }
        $ext = $row['extended_data'] ?? null;
        if (is_string($ext)) {
            $decoded = json_decode($ext, true);
            $ext = is_array($decoded) ? $decoded : [];
        } elseif (!is_array($ext)) {
            $ext = [];
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['npc_name'],
            'race' => $text($row['race'] ?? null),
            'gender' => $text($row['gender'] ?? null),
            'base' => $text($row['base'] ?? null),
            'actor_identity_id' => $row['actor_identity_id'] === null ? null : (int) $row['actor_identity_id'],
            'locked' => (bool) $row['locked'],
            'has_actor' => (bool) $row['has_actor'],
            'has_biography' => (bool) $row['has_biography'],
            'has_template' => (bool) $row['has_template'],
            'sheet' => $sheet,
            'extended_data' => $ext,
        ];
    }

    /**
     * Updates a validated subset of REWRITABLE_FIELDS on an unlocked NPC and records the generation timestamp.
     * Returns false when the NPC does not exist or is locked.
     *
     * @param array<string, string> $fields
     */
    public function updateFields(int $npcId, array $fields): bool
    {
        if ($fields === []) {
            return false;
        }
        $invalid = array_diff(array_keys($fields), self::REWRITABLE_FIELDS);
        if ($invalid !== []) {
            throw new InvalidArgumentException('Unsupported biography columns: ' . implode(', ', $invalid));
        }
        $sets = [];
        $params = ['id' => $npcId];
        foreach ($fields as $col => $value) {
            $sets[] = "{$col} = :{$col}";
            $params[$col] = $value;
        }
        $written = $this->connection()->fetchOne(
            'UPDATE public.core_npc SET ' . implode(', ', $sets)
            . ' WHERE id = :id AND COALESCE(lock_profile, 0) <> 1 RETURNING 1',
            $params
        ) !== false;
        if ($written) {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_npc_biography_generation (npc_id, failures, last_attempt_at, generated_at)
                 VALUES (?, 0, now(), now())
                 ON CONFLICT (npc_id) DO UPDATE SET failures = 0, last_attempt_at = now(), next_attempt_at = NULL,
                    last_error = NULL, generated_at = now()',
                [$npcId]
            );
        }

        return $written;
    }
}
