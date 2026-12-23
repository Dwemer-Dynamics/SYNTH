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
    /** The core_npc columns an Item NPC profile autofill may fill into blank slots (preserving player-authored text). */
    public const OBJECT_FIELDS = ['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle', 'appearance', 'goals'];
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
              WHERE COALESCE(n.lock_profile, 0) <> 1 AND n.object_binding IS NULL AND COALESCE(n.metadata->>'object_npc', '') <> 'true' AND n.npc_name <> 'The Narrator' AND " . self::BLANK . "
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
     * Newly registered Item NPCs waiting for their automatic profile fill (metadata.object_profile = 'pending'),
     * independent of ambient actor dialogue line counts. Respects retry backoff in core_npc_biography_generation.
     *
     * @return list<array{npc_id: int, name: string, lines: int}>
     */
    public function pendingObjects(int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Pending object lookup needs a positive limit.');
        }
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT n.id AS npc_id, n.npc_name AS name, 0 AS lines
               FROM public.core_npc n
               JOIN public.core_actor_identity a ON a.id = n.actor_identity_id AND a.game = 'fo4'
               LEFT JOIN public.core_npc_biography_generation g ON g.npc_id = n.id
              WHERE (n.object_binding IS NOT NULL OR (jsonb_typeof(n.metadata) = 'object' AND n.metadata->'object_npc' = 'true'::jsonb))
                AND jsonb_typeof(n.metadata) = 'object'
                AND n.metadata->>'object_profile' = 'pending'
                AND (g.next_attempt_at IS NULL OR g.next_attempt_at <= now())
              ORDER BY n.id LIMIT :limit",
            ['limit' => $limit],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['npc_id' => (int) $row['npc_id'], 'name' => (string) $row['name'],
            'lines' => 0], $rows);
    }

    /** Retires a pending object profile request on terminal refusal so it cannot block the worker queue. */
    public function retireObject(int $npcId): void
    {
        $this->connection()->executeStatement(
            "UPDATE public.core_npc
                SET metadata = metadata - 'object_profile'
              WHERE id = :id
                AND (object_binding IS NOT NULL OR (jsonb_typeof(metadata) = 'object' AND metadata->'object_npc' = 'true'::jsonb))
                AND jsonb_typeof(metadata) = 'object'
                AND metadata->>'object_profile' = 'pending'",
            ['id' => $npcId]
        );
    }

    /**
     * What a first biography or Item NPC profile fill is written from, and whether the NPC may get one now; null when not found.
     *
     * @return array{name: string, race: ?string, gender: ?string, base: ?string, locked: bool, has_actor: bool, has_biography: bool, has_template: bool, object: bool, object_complete: bool, existing: array<string, string>, base_label: ?string, binding: ?array<string, mixed>, form: string}|null
     */
    public function subject(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT n.npc_name, n.race, n.gender, n.base, n.core, n.npc_static_bio, n.personality, n.occupation,
                    n.speechstyle, n.appearance, n.goals,
                    n.object_binding::text AS object_binding,
                    CASE WHEN jsonb_typeof(n.metadata) = 'object' THEN n.metadata::text ELSE NULL END AS metadata,
                    COALESCE(n.lock_profile, 0) = 1 AS locked,
                    EXISTS (SELECT 1 FROM public.core_actor_identity a WHERE a.id = n.actor_identity_id AND a.game = 'fo4') AS has_actor,
                    NOT (" . self::BLANK . ") AS has_biography,
                    EXISTS (SELECT 1 FROM synth.combined_bio_templates t WHERE t.npc_name = n.npc_name) AS has_template,
                    na.actor_class, na.base_plugin, na.base_formid
               FROM public.core_npc n
               LEFT JOIN LATERAL (
                   SELECT a.actor_class, a.base_plugin, a.base_formid
                     FROM public.core_npc_actor a
                    WHERE a.character_id = n.id
                    ORDER BY a.plugin, a.refid
                    LIMIT 1
               ) na ON true
              WHERE n.id = ?",
            [$npcId]
        );
        if ($row === false) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $meta = is_string($row['metadata'] ?? null) ? json_decode($row['metadata'], true) : null;
        $meta = is_array($meta) ? $meta : [];
        $binding = is_string($row['object_binding'] ?? null) ? json_decode($row['object_binding'], true) : null;
        $binding = is_array($binding) ? $binding : null;
        $isObject = $binding !== null || (($meta['object_npc'] ?? false) === true);

        $existing = [];
        if ($isObject) {
            foreach (self::OBJECT_FIELDS as $column) {
                $val = $text($row[$column] ?? null);
                if ($val !== null) {
                    $existing[$column] = $val;
                }
            }
        }
        $objectComplete = $isObject && (($meta[NpcDao::OBJECT_PROFILE] ?? null) === NpcDao::OBJECT_PROFILE_DONE
            || count($existing) === count(self::OBJECT_FIELDS));
        $form = '';
        if ($binding !== null && is_string($binding['base_plugin'] ?? null) && is_string($binding['base_id'] ?? null)) {
            $form = $binding['base_plugin'] . ':' . $binding['base_id'];
        } elseif ($text($row['base_plugin'] ?? null) !== null && $text($row['base_formid'] ?? null) !== null) {
            $form = $text($row['base_plugin']) . ':' . $text($row['base_formid']);
        }

        return [
            'name' => (string) $row['npc_name'],
            'race' => $text($row['race']),
            'gender' => $text($row['gender']),
            'base' => $text($row['base'] ?? null),
            'locked' => (bool) $row['locked'],
            'has_actor' => (bool) $row['has_actor'],
            'has_biography' => (bool) $row['has_biography'],
            'has_template' => (bool) $row['has_template'],
            'object' => $isObject,
            'object_complete' => $objectComplete,
            'existing' => $existing,
            'base_label' => $text($row['actor_class'] ?? null),
            'binding' => $binding,
            'form' => $form,
        ];
    }

    /**
     * Stores a generated biography into empty fields and clears its attempt record; returns false, storing nothing,
     * when preconditions no longer hold. Call inside the caller's transaction.
     *
     * Regular NPCs (FIELDS) must be unlocked with every biography field still blank. Item NPCs (OBJECT_FIELDS) keep
     * lock_profile = 1, fill only blank columns while preserving player-authored fields, and stamp object_profile = 'done'.
     *
     * @param array<string, string> $fields every column of FIELDS or OBJECT_FIELDS
     */
    public function fillEmpty(int $npcId, array $fields): bool
    {
        $keys = array_keys($fields);
        if ($keys === self::OBJECT_FIELDS) {
            $assignments = [];
            $params = ['id' => $npcId];
            foreach (self::OBJECT_FIELDS as $column) {
                $assignments[] = "{$column} = CASE WHEN btrim(COALESCE({$column}, ''), E' \\t\\n\\r') = '' THEN :{$column} ELSE {$column} END";
                $params[$column] = $fields[$column];
            }
            $written = $this->connection()->fetchOne(
                'UPDATE public.core_npc n SET ' . implode(', ', $assignments)
                . ", metadata = (CASE WHEN jsonb_typeof(n.metadata) = 'object' THEN n.metadata ELSE '{}'::jsonb END) || jsonb_build_object('object_profile', 'done')"
                . " WHERE n.id = :id AND (n.object_binding IS NOT NULL OR (jsonb_typeof(n.metadata) = 'object' AND n.metadata->'object_npc' = 'true'::jsonb))"
                . " AND COALESCE(n.metadata->>'object_profile', '') IS DISTINCT FROM 'done' RETURNING 1",
                $params
            ) !== false;
        } elseif ($keys === self::FIELDS) {
            $written = $this->connection()->fetchOne(
                'UPDATE public.core_npc n SET core = :core, npc_static_bio = :npc_static_bio, personality = :personality,
                        occupation = :occupation, speechstyle = :speechstyle
                  WHERE n.id = :id AND COALESCE(n.lock_profile, 0) <> 1 AND ' . self::BLANK . ' RETURNING 1',
                ['id' => $npcId] + $fields
            ) !== false;
        } else {
            throw new InvalidArgumentException('A first biography sets exactly the biography fields.');
        }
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
