<?php

// Reads and writes core_npc_profile_revision: each change of an NPC's authored profile text, with who made it, when, the
// fields it changed and the whole profile before and after. A change is recorded in the same transaction as the edit;
// recordChange() runs inside the caller's, withRecordedEdit() and revert() open their own on the shared session.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\CharacterKey;
use Synth\Core\Entities\Base\AbstractNpcProfileRevision;
use Synth\Core\Entities\System\NpcProfileRevision;

/** Profile versions of core_npc rows. */
final class NpcProfileRevisionDao
{
    use UsesEntityManager;
    use ProfileInspection;
    use ModelSelection;

    /** Save one unbound generation atomically, leaving an enclosing transaction under its caller's control. */
    public function saveGenerated(int $id, string $name, array $fields, array $flags, ?int $stamp, ?string $jobId = null): void {
        $db = $this->connection();
        $write = function () use ($db, $id, $name, $fields, $flags, $stamp, $jobId): void {
            $columns = implode(', ', NpcProfileRevision::FIELDS);
            $select = $jobId === null ? $columns : "$columns, extended_data";
            $before = $db->fetchAssociative(
                "SELECT $select FROM public.core_npc WHERE id = ? AND npc_name = ? AND actor_identity_id IS NULL FOR UPDATE",
                [$id, $name]
            );
            if (!$before) {
                throw new \RuntimeException('Dynamic profile target changed.');
            }

            // A replacement, cancellation or completed job retires the worker before any history is written.
            if ($jobId !== null) {
                $state = json_decode($before['extended_data'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                unset($before['extended_data']);
                if (empty($state['auto_profile_pending']) || ($state['auto_profile_last_error'] ?? null) !== 'queued_async'
                    || ($state['auto_profile_job_id'] ?? null) !== $jobId) {
                    throw new \RuntimeException('Autofill attempt changed.');
                }
            }

            // Copy the locked row in PostgreSQL so JSON objects and numeric values survive unchanged.
            $snapshot = "$columns, npc_name, npc_favorite, lock_profile, relationships, voiceid, metadata, gender, race,
                refid, profile_id, dynamic_profile, extended_data, md5, gamets_last_updated, scope_playthrough_id";
            if ($db->executeStatement(
                "INSERT INTO public.core_npc_history (npc_id, $snapshot) SELECT id, $snapshot FROM public.core_npc WHERE id = ?",
                [$id]
            ) !== 1) {
                throw new \RuntimeException('Dynamic profile backup failed.');
            }

            $changes = array_intersect_key($fields, array_flip(NpcProfileRevision::FIELDS));
            $set = array_map(static fn (string $field): string => "$field = ?", array_keys($changes));
            $values = array_values($changes);
            if ($stamp !== null) {
                $set[] = 'gamets_last_updated = ?';
                $values[] = $stamp;
            }
            if ($flags) {
                $set[] = "extended_data = (COALESCE(NULLIF(extended_data, '[]'::jsonb), '{}'::jsonb)
                    - 'auto_profile_last_error' - 'auto_profile_last_attempt_ts' - 'auto_profile_job_id') || CAST(? AS jsonb)";
                $values[] = json_encode($flags, JSON_THROW_ON_ERROR);
            }
            $after = $db->fetchAssociative(
                'UPDATE public.core_npc SET ' . implode(', ', $set) . ' WHERE id = ?'
                . ($flags ? " AND (extended_data IS NULL OR extended_data = '[]'::jsonb OR jsonb_typeof(extended_data) = 'object')" : '')
                . " RETURNING $columns",
                [...$values, $id]
            );
            if (!$after || $this->recordChange($id, 'server', $before, $after) === 0) {
                throw new \RuntimeException('Dynamic profile update or revision failed.');
            }
        };

        $driver = $db->getDriver();
        if (!$driver instanceof \Synth\Core\Doctrine\SharedSessionDriver || $driver->session()->isTransactionIdle()) {
            $this->inTransaction($write);
            return;
        }

        $db->executeStatement('SAVEPOINT synth_generated_profile');
        try {
            $write();
        } catch (\Throwable $e) {
            $db->executeStatement('ROLLBACK TO SAVEPOINT synth_generated_profile');
            throw $e;
        } finally {
            $db->executeStatement('RELEASE SAVEPOINT synth_generated_profile');
        }
    }

    /** Serialize with native context claims, then compare and write on the same locked NPC and profile rows. */
    public function chatProfile(array $request): array
    {
        return $this->inTransaction(function () use ($request): array {
            $db = $this->connection();
            $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$request['session_id']]);
            $id = $this->sceneNpc($request);
            if ($request['type'] === 'profile.portrait.read') {
                // Private witness for the second check after decoding outside the transaction.
                return $db->fetchAssociative(
                    "SELECT id, actor_identity_id, xmin::text AS version,
                        CASE WHEN jsonb_typeof(metadata->'portrait') = 'string'
                            THEN left(metadata->>'portrait', 264) END AS picture,
                        CASE WHEN jsonb_typeof(metadata->'portrait_media_id') = 'string'
                            THEN left(metadata->>'portrait_media_id', 71) END AS media
                     FROM public.core_npc WHERE id = ?", [$id]
                );
            }
            $before = $this->menuSnapshot($id, $request, $membership, $request['type'] !== 'profile.read');
            if ($request['type'] === 'profile.read') {
                return $before;
            }
            if ($before['locked'] || !hash_equals($before['revision'], $request['expected_revision'])) {
                throw new \DomainException();
            }
            if ($request['type'] === 'profile.assign') {
                if (!in_array($request['profile'], array_column($before['slots'], 'id'), true)) {
                    throw new \DomainException();
                }
                $count = $db->executeStatement('UPDATE public.core_npc SET profile_id = ? WHERE id = ?', [$request['profile'], $id]);
            } elseif ($request['type'] === 'profile.roleplay') {
                // Only a client that read the full roleplay text may replace it; the change joins the NPC's profile history.
                if (!is_array($before['roleplay'] ?? null)) {
                    throw new \DomainException();
                }
                $old = $this->currentProfile($id, true);
                $set = implode(', ', array_map(static fn (string $column): string => "$column = ?", NpcProfileRevision::ROLEPLAY));
                $values = array_map(static fn (string $text): ?string => trim($text) === '' ? null : $text, $request['roleplay']);
                $count = $db->executeStatement("UPDATE public.core_npc SET $set WHERE id = ?", [...array_values($values), $id]);
                $this->recordChange($id, 'game', $old['profile'], $this->currentProfile($id)['profile']);
            } elseif ($request['type'] === 'profile.bgl') {
                // The player's own roster choice, as the Background Life page makes it: enrolling brings back a removed NPC.
                if ($membership === null || $before['bgl']['on'] === $request['enabled']) {
                    throw new \DomainException();
                }
                [$npc, $member] = $membership;
                $roster = BglEnrollmentDao::current();
                $gamets = $roster->newestGamets(null, $request['playthrough_id']) ?? 0;
                $count = ($request['enabled']
                    ? $roster->enrollInTransaction($request['playthrough_id'], $npc['form_id'], $npc['plugin'], $npc['name'],
                        'manual', $gamets, $request['bgl_max'], true, $member, $npc['id'])
                    : $roster->removeInTransaction($request['playthrough_id'], $npc['form_id'], $npc['plugin'],
                        $gamets, $member)) ? 1 : 0;
            } elseif ($request['type'] === 'profile.middle_term') {
                $count = $db->executeStatement(
                    "UPDATE public.core_npc SET extended_data = jsonb_set(COALESCE(extended_data, '{}'::jsonb),
                        '{middle_term_enabled}', CAST(? AS jsonb)) WHERE id = ?
                        AND (extended_data IS NULL OR jsonb_typeof(extended_data) = 'object')",
                    [$request['enabled'] ? 'true' : 'false', $id]
                );
            } else {
                throw new \InvalidArgumentException();
            }
            $after = $this->menuSnapshot($id, $request);
            if ($count !== 1 || $after['revision'] === $before['revision']
                || (isset($request['profile']) && $after['profile']['id'] !== $request['profile'])
                || ($request['type'] === 'profile.middle_term' && $after['middleTerm']['on'] !== $request['enabled'])
                || ($request['type'] === 'profile.bgl' && $after['bgl']['on'] !== $request['enabled'])
                || (isset($request['roleplay']) && $after['roleplay'] !== array_map(
                    static fn (string $text): string => trim($text) === '' ? '' : $text, $request['roleplay']))) {
                throw new \DomainException();
            }

            return $after;
        });
    }

    /** Require a unique placed reference in the latest completed context, just as native dialogue does. */
    private function sceneNpc(array $request): int
    {
        require_once dirname(__DIR__, 2).'/entities/dialogue.php';
        $local = CharacterKey::localReference($request['form_id']);
        if ($local === null || array_key_exists('runtime_actor_id', $request)) {
            throw new \DomainException();
        }
        $db = $this->connection();
        $actors = $db->fetchFirstColumn(
            "SELECT a.id FROM public.core_runtime_session r
             JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                AND c.playthrough_id = r.playthrough_id AND c.history_event_id IS NOT NULL
             JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
                AND p.request_id = ? AND p.event_type = 'context' AND p.canonical_event->>'protocol_version' = '2'
                AND p.canonical_event->>'runtime_variant' = r.runtime_variant AND p.canonical_event->>'type' = 'context'
                AND p.canonical_event->>'session_id' = p.session_id AND p.canonical_event->>'request_id' = p.request_id
                AND p.canonical_event->>'generation' = p.generation::text AND p.canonical_event->>'turn_id' = p.turn_id
                AND p.canonical_event->'payload' = c.context_payload
             JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.request_id = p.request_id
                AND e.generation = p.generation AND e.turn_id = p.turn_id AND e.event_type = 'context'
                AND e.request_sha256 = p.event_sha256 AND e.state = 'complete'
             JOIN public.core_actor_identity a ON a.game = 'fo4' AND a.playthrough_id = r.playthrough_id
                AND upper(a.full_form_id) = upper(?) AND lower(a.origin_plugin) = lower(?) AND a.id <> c.player_identity_id
                AND (a.id = c.target_identity_id OR c.audience_identity_ids @> jsonb_build_array(a.id))
             WHERE r.session_id = ? AND r.active_generation = ? AND r.playthrough_id = ? AND r.state = 'active'
                AND (CAST(? AS text) <> 'profile.portrait.read' OR jsonb_exists(r.capabilities, 'menu.portrait.v1'))
                AND r.capabilities @> '[\"menu.profile_scene.v1\"]'::jsonb
                AND r.game = 'fo4' AND r.runtime_variant = 'flat' AND r.playthrough_id <> 'unknown'
                AND r.playthrough_id NOT LIKE 'unbound:%' AND c.snapshot_sequence = ?
                AND c.context_payload->>'snapshot_sequence' = c.snapshot_sequence::text
                AND c.context_payload->>'playthrough_id' = r.playthrough_id
                AND c.context_payload#>>'{player,playthrough_id}' = r.playthrough_id
                AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer WHERE newer.session_id = c.session_id
                    AND newer.generation = c.generation AND newer.snapshot_sequence > c.snapshot_sequence)
                AND EXISTS (SELECT 1 FROM jsonb_array_elements(jsonb_build_array(c.context_payload->'target')
                    || (c.context_payload->'audience')) actor
                    WHERE upper(actor->>'form_id') = upper(a.full_form_id)
                      AND lower(actor->>'origin_plugin') = lower(a.origin_plugin)
                      AND actor->>'playthrough_id' = r.playthrough_id
                      AND COALESCE(actor->>'reference_kind', 'placed') = 'placed'
                      AND NOT jsonb_exists(actor, 'runtime_actor_id'))
             FOR SHARE OF r,c,p,e,a",
            [$request['context_request_id'], $request['form_id'], $request['origin_plugin'], $request['session_id'],
                $request['generation'], $request['playthrough_id'], $request['type'], $request['context_sequence']]
        );
        if (count($actors) !== 1) {
            throw new \DomainException();
        }
        $ids = $db->fetchFirstColumn(
            "SELECT id FROM public.core_npc WHERE actor_identity_id = ? AND npc_name <> 'The Narrator'
                AND (scope_playthrough_id IS NULL OR scope_playthrough_id = ?) FOR UPDATE",
            [$actors[0], $request['playthrough_id']]
        );
        if (count($ids) !== 1) {
            throw new \DomainException();
        }

        // A changed load order can leave an older binding even without a second NPC row.
        $others = $db->fetchFirstColumn(
            "SELECT full_form_id FROM public.core_actor_identity WHERE game = 'fo4'
                AND lower(origin_plugin) = lower(?) AND playthrough_id = ? AND id <> ?",
            [$request['origin_plugin'], $request['playthrough_id'], $actors[0]]
        );
        foreach ($others as $other) {
            if (CharacterKey::localReference($other) === $local) {
                throw new \DomainException();
            }
        }

        return (int) $ids[0];
    }

    /** The roster identity of a scene NPC: its placed actor's form id, plugin and name, as Background Life stores them. */
    private function bglNpc(int $id, string $playthroughId): ?array
    {
        $identity = $this->connection()->fetchOne('SELECT actor_identity_id FROM public.core_npc WHERE id = ?', [$id]);

        return $identity === false ? null : BglEnrollmentDao::current()->identity($playthroughId, (int) $identity);
    }

    /** PostgreSQL tuple versions also invalidate a witness when an edit is undone before the next save. */
    private function menuSnapshot(int $id, array $request, ?array &$membership = null, bool $lockRoster = false): array
    {
        $db = $this->connection();
        $npc = $db->fetchAssociative(
            "SELECT xmin::text AS version, profile_id, lock_profile,
                extended_data->'middle_term_enabled' AS middle, " . implode(', ', NpcProfileRevision::ROLEPLAY) . "
             FROM public.core_npc WHERE id = ?", [$id]
        );
        // Older clients keep their seven-field snapshot; only a client that lists menu.profile_edit.v1 sees the text.
        $membership = null;
        $caps = $db->fetchAssociative(
            "SELECT jsonb_exists(capabilities, 'menu.profile_edit.v1') AS editable,
                    jsonb_exists(capabilities, 'menu.profile_bgl.v1') AS bgl
               FROM public.core_runtime_session WHERE session_id = ?",
            [$request['session_id']]
        );
        $rows = $db->fetchAllAssociative(
            "SELECT id, xmin::text AS version, left(label, 128) AS label, slot, default_npc,
                COALESCE(metadata->'MIDDLE_TERM_MEMORY_ENABLED', to_jsonb((SELECT config_value FROM public.core_config_setting WHERE scope = 'general' AND config_key = 'MIDDLE_TERM_MEMORY_ENABLED'))) AS middle, metadata->>'LLM_RANDOMIZER_ENABLED' AS random,
                llm_primary_id, llm_secondary_id, llm_tertiary_id, llm_quaternary_id
             FROM public.core_profiles WHERE slot > 0 OR id = ? OR default_npc = '1'
             ORDER BY slot, id LIMIT 259 FOR SHARE", [$npc['profile_id']]
        );
        $slots = [];
        $assigned = $default = null;
        foreach ($rows as $row) {
            if ((int) $row['slot'] > 0 && (int) $row['id'] > 0) {
                $slots[] = ['id' => (int) $row['id'], 'label' => (string) $row['label']];
            }
            if ($npc['profile_id'] !== null && (int) $npc['profile_id'] === (int) $row['id']) {
                $assigned = $row;
            }
            if ($row['default_npc'] === '1' && (!$default || (int) $row['id'] < (int) $default['id'])) {
                $default = $row;
            }
        }
        // The display default does not supply memory settings to capture or regeneration.
        $current = $assigned ?? $default;
        // Keep JSON null distinct from a missing override, then coerce scalars as synth_middleterm_enabled does.
        $middle = json_decode($npc['middle'] ?? $assigned['middle'] ?? 'false', true, 512, JSON_THROW_ON_ERROR);
        $middle = is_scalar($middle) ? strtolower(trim((string) $middle)) : '';
        if (!$current || count($slots) > 256 || count($rows) >= 259) {
            throw new \DomainException();
        }
        $connectors = $db->fetchAllAssociative(
            "SELECT slot.role, left(c.label, 128) AS label
             FROM (VALUES (1, 'Primary', CAST(? AS int)), (2, 'Secondary', CAST(? AS int)),
                          (3, 'Tertiary', CAST(? AS int)), (4, 'Quaternary', CAST(? AS int))) slot(position, role, id)
             JOIN public.core_llm_connector c ON c.id = slot.id WHERE c.label IS NOT NULL ORDER BY slot.position",
            [$current['llm_primary_id'], $current['llm_secondary_id'], $current['llm_tertiary_id'], $current['llm_quaternary_id']]
        );
        $revision = hash('sha256', json_encode([$request['session_id'], $request['playthrough_id'], $request['generation'],
            $request['form_id'], $request['origin_plugin'], $id, $npc, $rows], JSON_THROW_ON_ERROR));

        $snapshot = ['revision' => $revision, 'profile' => ['id' => (int) $current['id'], 'label' => (string) $current['label']],
            'slots' => $slots, 'locked' => (int) $npc['lock_profile'] !== 0, 'connectors' => $connectors,
            'middleTerm' => ['on' => in_array($middle, ['1', 'true', 't', 'yes', 'on'], true)],
            'random' => ['on' => in_array(strtolower(trim($current['random'] ?? '')), ['1', 'true', 'yes', 'on'], true)]];
        $yes = [true, 1, '1', 't', 'true'];
        if (in_array($caps['editable'], $yes, true)) {
            // Null when any field is too long for the in-game editor, so a save can never truncate it.
            $roleplay = array_map(static fn (string $column): string => (string) ($npc[$column] ?? ''), NpcProfileRevision::ROLEPLAY);
            $fits = max(array_map('strlen', $roleplay)) <= NpcProfileRevision::ROLEPLAY_LIMIT;
            $snapshot['roleplay'] = $fits ? $roleplay : null;
            if (($request['bgl_max'] ?? 0) > 0 && in_array($caps['bgl'], $yes, true)
                && ($actor = $this->bglNpc($id, $request['playthrough_id'])) !== null) {
                $roster = BglEnrollmentDao::current();
                // Session, scene and profile rows first. Only the pre-write snapshot takes the roster lock.
                if ($lockRoster) {
                    $roster->lockRoster($request['playthrough_id']);
                }
                $member = $roster->membership($request['playthrough_id'], $actor['form_id'], $actor['plugin']);
                if ($member !== null) {
                    $membership = [$actor, $member];
                    $snapshot['bgl'] = ['on' => $member['state'] === 'enrolled'];
                    $snapshot['revision'] = hash('sha256', $revision . '|bgl|' . json_encode($member, JSON_THROW_ON_ERROR));
                }
            }
        }

        return $snapshot;
    }

    /** One row by its primary key, or null. */
    public function find(int|string $revisionId): ?AbstractNpcProfileRevision
    {
        return $this->fresh()->find(AbstractNpcProfileRevision::class, $revisionId);
    }

    /** The witness of an NPC's current profile: 0 when nothing is recorded, otherwise its newest revision id. */
    public function witness(int $npcId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COALESCE(MAX(revision_id), 0) FROM public.core_npc_profile_revision WHERE npc_id = ?',
            [$npcId]
        );
    }

    /**
     * The retained changes of one NPC, newest first, at most the retention cap.
     *
     * @return list<array{revision_id: int, source: string, created_at: string, changed_fields: list<string>, before: array<string, ?string>, after: array<string, ?string>}>
     */
    public function listForNpc(int $npcId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT revision_id, source, created_at, changed_fields, before_profile, after_profile FROM public.core_npc_profile_revision '
            . 'WHERE npc_id = ? ORDER BY revision_id DESC LIMIT ' . NpcProfileRevision::RETENTION,
            [$npcId]
        );

        return array_map(static fn (array $row): array => [
            'revision_id' => (int) $row['revision_id'],
            'source' => (string) $row['source'],
            'created_at' => (new \DateTimeImmutable((string) $row['created_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'changed_fields' => array_values(array_filter(self::decode($row['changed_fields']), 'is_string')),
            'before' => NpcProfileRevision::profileOf(self::decode($row['before_profile'])),
            'after' => NpcProfileRevision::profileOf(self::decode($row['after_profile'])),
        ], $rows);
    }

    /** The NPC's current allowlisted profile and lock flag, or null when the NPC does not exist. @return array{profile: array<string, ?string>, locked: bool}|null */
    public function currentProfile(int $npcId, bool $lock = false): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT ' . implode(', ', NpcProfileRevision::FIELDS) . ', lock_profile FROM public.core_npc WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$npcId]
        );

        return $row === false ? null : ['profile' => NpcProfileRevision::profileOf($row), 'locked' => (int) ($row['lock_profile'] ?? 0) === 1];
    }

    /**
     * Records one change when an allowlisted field differs and drops the oldest rows past the retention cap. Runs inside
     * the caller's transaction, which holds the NPC row. Returns the new revision id, or null when nothing changed.
     *
     * @param array<string, mixed> $before the NPC row (or profile) before the write
     * @param array<string, mixed> $after the NPC row (or profile) after it
     */
    public function recordChange(int $npcId, string $source, array $before, array $after): ?int
    {
        if (!in_array($source, NpcProfileRevision::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown profile change source.');
        }
        $before = NpcProfileRevision::profileOf($before);
        $after = NpcProfileRevision::profileOf($after);
        $changed = NpcProfileRevision::changedFields($before, $after);
        if ($changed === []) {
            return null;
        }
        $json = static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $revisionId = (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_npc_profile_revision (npc_id, source, changed_fields, before_profile, after_profile) '
            . 'VALUES (?, ?, CAST(? AS jsonb), CAST(? AS jsonb), CAST(? AS jsonb)) RETURNING revision_id',
            [$npcId, $source, $json($changed), $json($before), $json($after)]
        );
        // Keep the newest ids: the nested select is the oldest id that still fits, and older ids go.
        $this->connection()->executeStatement(
            'DELETE FROM public.core_npc_profile_revision WHERE npc_id = ? AND revision_id < ('
            . 'SELECT MIN(revision_id) FROM (SELECT revision_id FROM public.core_npc_profile_revision WHERE npc_id = ? '
            . 'ORDER BY revision_id DESC LIMIT ' . NpcProfileRevision::RETENTION . ') AS kept)',
            [$npcId, $npcId]
        );

        return $revisionId;
    }

    // Compare persisted values, including settings outside biography history. Exclude physical row revisions.
    private function editorSnapshot(int $npcId, bool $lock): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT ' . implode(', ', NpcProfileRevision::FIELDS) . ', scope_playthrough_id, encode(sha256(convert_to(to_jsonb(n)::text, \'UTF8\')), \'hex\') AS contents
             FROM public.core_npc n WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$npcId]
        );

        return $row === false ? null : $row;
    }

    /** Keep profile history and the saved row under one lock. Only return change metadata after commit. */
    public function withRecordedEdit(int $npcId, string $source, \Closure $write, ?array &$change = null): mixed
    {
        [$result, $change] = $this->inTransaction(function () use ($npcId, $source, $write): array {
            $before = $this->editorSnapshot($npcId, true);
            $result = $write();
            $after = $before === null ? null : $this->editorSnapshot($npcId, false);
            $saved = null;
            if ($before !== null && $after !== null) {
                $this->recordChange($npcId, $source, $before, $after);
                if ($before['contents'] !== $after['contents'] && $before['scope_playthrough_id'] === $after['scope_playthrough_id']) {
                    $saved = ['npc_id' => $npcId, 'playthrough_id' => $after['scope_playthrough_id']];
                }
            }

            return [$result, $saved];
        });

        return $result;
    }

    /**
     * Puts back the profile an NPC had before one recorded change, while $expectedRevision is still the NPC's witness,
     * and records the revert as a change of its own. One transaction does both.
     *
     * @return array{outcome: 'reverted'|'unchanged'|'not_found'|'no_revision'|'locked'|'stale', revision: int}
     */
    public function revert(int $npcId, int $revisionId, int $expectedRevision): array
    {
        return $this->inTransaction(function () use ($npcId, $revisionId, $expectedRevision): array {
            $current = $this->currentProfile($npcId, true);
            if ($current === null) {
                return ['outcome' => 'not_found', 'revision' => 0];
            }
            $witness = $this->witness($npcId);
            if ($current['locked']) {
                return ['outcome' => 'locked', 'revision' => $witness];
            }
            if ($witness !== $expectedRevision) {
                return ['outcome' => 'stale', 'revision' => $witness];
            }
            $stored = $this->connection()->fetchOne(
                'SELECT before_profile FROM public.core_npc_profile_revision WHERE revision_id = ? AND npc_id = ?',
                [$revisionId, $npcId]
            );
            if ($stored === false) {
                return ['outcome' => 'no_revision', 'revision' => $witness];
            }
            $profile = NpcProfileRevision::profileOf(self::decode($stored));
            if (NpcProfileRevision::changedFields($current['profile'], $profile) === []) {
                return ['outcome' => 'unchanged', 'revision' => $witness];
            }
            // Column names come from the fixed allowlist; every value is bound.
            $this->connection()->executeStatement(
                'UPDATE public.core_npc SET ' . implode(', ', array_map(static fn (string $field): string => $field . ' = ?', NpcProfileRevision::FIELDS))
                . ' WHERE id = ?',
                [...array_values($profile), $npcId]
            );
            $this->recordChange($npcId, 'revert', $current['profile'], $profile);

            return ['outcome' => 'reverted', 'revision' => $this->witness($npcId)];
        });
    }

    /**
     * Writes a Hypnosis answer while the NPC is unlocked and its profile is still exactly $expected (the one the model
     * was shown), and records it as a 'server' change. One transaction holds the NPC row for both.
     *
     * @param array<string, ?string> $expected the profile read before the model call
     * @param array<string, string> $values new texts for core, npc_static_bio, occupation, personality, speechstyle and goals
     * @return array{outcome: 'changed'|'unchanged'|'not_found'|'locked'|'stale', revision: int}
     */
    public function hypnotize(int $npcId, int $expectedRevision, array $expected, array $values): array
    {
        return $this->inTransaction(function () use ($npcId, $expectedRevision, $expected, $values): array {
            $current = $this->currentProfile($npcId, true);
            if ($current === null) {
                return ['outcome' => 'not_found', 'revision' => 0];
            }
            $witness = $this->witness($npcId);
            if ($current['locked']) {
                return ['outcome' => 'locked', 'revision' => $witness];
            }
            if ($witness !== $expectedRevision || $current['profile'] !== $expected) {
                return ['outcome' => 'stale', 'revision' => $witness];
            }
            $this->connection()->executeStatement(
                'UPDATE public.core_npc SET core = ?, npc_static_bio = ?, occupation = ?, personality = ?, speechstyle = ?, goals = ? WHERE id = ?',
                [$values['core'], $values['npc_static_bio'], $values['occupation'], $values['personality'], $values['speechstyle'], $values['goals'], $npcId]
            );
            $revisionId = $this->recordChange($npcId, 'server', $current['profile'], $this->currentProfile($npcId)['profile']);

            return ['outcome' => $revisionId === null ? 'unchanged' : 'changed', 'revision' => $revisionId ?? $witness];
        });
    }

    /** Whether an unlocked, non-object NPC has no appearance yet; $createdOnly takes only characters made with Create Character. */
    public function wantsAppearance(int $npcId, bool $createdOnly): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_npc n
              WHERE n.id = ? AND COALESCE(n.lock_profile, 0) = 0 AND n.object_binding IS NULL
                AND COALESCE(n.appearance, '') !~ '[^[:space:]]'"
                . ($createdOnly ? ' AND EXISTS (SELECT 1 FROM public.core_character_creation c WHERE c.character_id = n.id)' : ''),
            [$npcId]
        ) !== false;
    }

    /** Writes a described appearance while the NPC still wants one, and records it as a 'server' change; false when it no longer does. */
    public function fillAppearance(int $npcId, bool $createdOnly, string $appearance): bool
    {
        return $this->inTransaction(function () use ($npcId, $createdOnly, $appearance): bool {
            $current = $this->currentProfile($npcId, true);
            if ($current === null || !$this->wantsAppearance($npcId, $createdOnly)) {
                return false;
            }
            $this->connection()->executeStatement('UPDATE public.core_npc SET appearance = ? WHERE id = ?', [$appearance, $npcId]);
            $this->recordChange($npcId, 'server', $current['profile'], $this->currentProfile($npcId)['profile']);

            return true;
        });
    }

    /** A stored jsonb value as an array. @return array<mixed> */
    private static function decode(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? $decoded : [];
    }
}
