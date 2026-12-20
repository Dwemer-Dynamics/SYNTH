<?php

// Reads and writes core_relationship_config: the authored relationship of one directed pair in one playthrough
// (docs/AUTHORED-RELATIONSHIPS.md). There are no foreign keys, so a save, a load or an NPC deletion never blocks on it, and a
// row survives its characters. Every write is one parameterized statement guarded by the revision, so it is safe inside the
// caller's legacy transaction. Prompt-safe reads never select the private notes or the lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Exception as DbalException;
use InvalidArgumentException;
use Synth\Core\Entities\Base\AbstractRelationshipConfig;

/** Finds, creates and edits authored relationships. */
final class RelationshipConfigDao
{
    use UsesEntityManager;

    public const ACCEPTED = 'accepted';
    public const STALE_REVISION = 'stale_revision';
    public const NOT_FOUND = 'not_found';
    public const REVISION_EXHAUSTED = 'revision_exhausted';
    public const BUSY = 'busy';

    /** At most this many target characters per prompt read, and this many pairs per prompt. */
    public const MAX_TARGETS = 8;

    private const MAX_REVISION = PHP_INT_MAX;
    private const EDITABLE = ['relation_detail', 'custom_info', 'private_notes', 'automatic_updates_locked', 'baseline_affinity', 'baseline_type'];

    /** The full row of one directed pair, or null. Includes the private notes: for the editor, never for a prompt. */
    public function read(string $playthroughId, int $sourceCharacterId, int $targetCharacterId): ?AbstractRelationshipConfig
    {
        return $this->fresh()->find(AbstractRelationshipConfig::class,
            ['playthroughId' => $playthroughId, 'sourceCharacterId' => $sourceCharacterId, 'targetCharacterId' => $targetCharacterId]);
    }

    /**
     * The prompt-safe fields of one pair (never private_notes or the lock), or null.
     *
     * @return array{relation_detail: ?string, custom_info: ?string, baseline_affinity: ?int, baseline_type: ?string, revision: int,
     *     affinity_baseline_revision: int, type_baseline_revision: int}|null
     */
    public function readPromptSafe(string $playthroughId, int $sourceCharacterId, int $targetCharacterId): ?array
    {
        $rows = $this->readForPrompt($playthroughId, $sourceCharacterId, [$targetCharacterId]);

        return $rows[$targetCharacterId] ?? null;
    }

    /**
     * Prompt-safe rows of one speaker toward up to MAX_TARGETS targets, keyed by target character id; targets without a row are absent.
     *
     * @param list<int> $targetCharacterIds
     * @return array<int, array<string, mixed>>
     */
    public function readForPrompt(string $playthroughId, int $sourceCharacterId, array $targetCharacterIds): array
    {
        $targets = array_values(array_unique(array_map('intval', $targetCharacterIds)));
        if (count($targets) > self::MAX_TARGETS) {
            throw new InvalidArgumentException('A prompt read covers at most '.self::MAX_TARGETS.' targets.');
        }
        if ($targets === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT target_character_id, relation_detail, custom_info, baseline_affinity, baseline_type, revision,
                    affinity_baseline_revision, type_baseline_revision
               FROM public.core_relationship_config
              WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = ANY(CAST(:targets AS integer[]))',
            ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'targets' => '{'.implode(',', $targets).'}']
        );
        $byTarget = [];
        foreach ($rows as $row) {
            $byTarget[(int) $row['target_character_id']] = [
                'relation_detail' => $row['relation_detail'], 'custom_info' => $row['custom_info'],
                'baseline_affinity' => $row['baseline_affinity'] === null ? null : (int) $row['baseline_affinity'],
                'baseline_type' => $row['baseline_type'], 'revision' => (int) $row['revision'],
                'affinity_baseline_revision' => (int) $row['affinity_baseline_revision'], 'type_baseline_revision' => (int) $row['type_baseline_revision'],
            ];
        }

        return $byTarget;
    }

    /**
     * Creates the row of a pair at revision 1; false when it already exists.
     *
     * @param array<string, mixed> $fields any of the editable fields
     */
    public function create(string $playthroughId, int $sourceCharacterId, int $targetCharacterId, array $fields): bool
    {
        $fields = $this->validated($fields, $sourceCharacterId, $targetCharacterId);

        return $this->connection()->executeStatement(
            'INSERT INTO public.core_relationship_config (playthrough_id, source_character_id, target_character_id, relation_detail, custom_info,
               private_notes, automatic_updates_locked, baseline_affinity, baseline_type, affinity_baseline_revision, type_baseline_revision)
             VALUES (:playthrough_id, :source, :target, :relation_detail, :custom_info, :private_notes, :locked, CAST(:baseline_affinity AS smallint), CAST(:baseline_type AS varchar),
               CASE WHEN CAST(:baseline_affinity AS smallint) IS NULL THEN 0 ELSE 1 END, CASE WHEN CAST(:baseline_type AS varchar) IS NULL THEN 0 ELSE 1 END)
             ON CONFLICT DO NOTHING',
            ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'target' => $targetCharacterId,
                'relation_detail' => $fields['relation_detail'] ?? null, 'custom_info' => $fields['custom_info'] ?? null,
                'private_notes' => $fields['private_notes'] ?? null, 'locked' => (bool) ($fields['automatic_updates_locked'] ?? false),
                'baseline_affinity' => $fields['baseline_affinity'] ?? null, 'baseline_type' => $fields['baseline_type'] ?? null],
            ['locked' => \Doctrine\DBAL\ParameterType::BOOLEAN]
        ) === 1;
    }

    /**
     * Applies the given editable fields when the stored revision is still the expected one, and raises the revision by one.
     * A changed baseline records the revision it was last set at, so evaluators can tell stale work.
     *
     * @param array<string, mixed> $fields only the keys to change; null clears a nullable field
     * @return string one of the class answer constants
     */
    public function update(string $playthroughId, int $sourceCharacterId, int $targetCharacterId, array $fields, int $expectedRevision): string
    {
        $fields = $this->validated($fields, $sourceCharacterId, $targetCharacterId);
        if ($expectedRevision >= self::MAX_REVISION) {
            return self::REVISION_EXHAUSTED;
        }
        $sets = ['revision = revision + 1', 'updated_at = now()'];
        $params = ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'target' => $targetCharacterId, 'expected' => $expectedRevision];
        $types = [];
        foreach ($fields as $column => $value) {
            $sets[] = $column.' = :'.$column;
            $params[$column] = $value;
            if ($column === 'automatic_updates_locked') {
                $types[$column] = \Doctrine\DBAL\ParameterType::BOOLEAN;
            }
        }
        if (array_key_exists('baseline_affinity', $fields)) {
            $sets[] = 'affinity_baseline_revision = revision + 1';
        }
        if (array_key_exists('baseline_type', $fields)) {
            $sets[] = 'type_baseline_revision = revision + 1';
        }
        try {
            $changed = $this->connection()->executeStatement(
                'UPDATE public.core_relationship_config SET '.implode(', ', $sets).'
                  WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = :target AND revision = :expected',
                $params,
                $types
            );
        } catch (DbalException $error) {
            // lock_not_available (55P03) and query_canceled by a lock timeout (57014): another writer holds the row.
            if (in_array((string) $error->getPrevious()?->getCode(), ['55P03', '57014'], true) || str_contains($error->getMessage(), 'lock timeout')) {
                return self::BUSY;
            }
            throw $error;
        }
        if ($changed === 1) {
            return self::ACCEPTED;
        }
        $exists = $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_relationship_config WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = :target',
            ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'target' => $targetCharacterId]
        );

        return $exists === false ? self::NOT_FOUND : self::STALE_REVISION;
    }

    /** The stored signals of a pair that has none written: empty texts and null deltas. */
    public const DEFAULT_SIGNALS = ['last' => '', 'best' => '', 'worst' => '', 'best_delta' => null, 'worst_delta' => null];

    /** At most this many named targets are considered for "mentioned" in one prompt read. */
    public const MAX_NAMED_TARGETS = 64;

    /** Fallout 4's player reference; a player pair has no authored row. */
    private const PLAYER_FORM_ID = '0x00000014';
    private const PLAYER_PLUGIN = 'fallout4.esm';

    /**
     * The characters of one playthrough among $ids (core_actor_identity.id), keyed by id: display name and whether it is the
     * player. Ids of other playthroughs, or that do not exist, are absent.
     *
     * @param list<int> $ids
     * @return array<int, array{name: string, player: bool}>
     */
    public function characters(string $playthroughId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0 && $id <= 2147483647)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, COALESCE(display_name, \'\') AS name,
                    (upper(full_form_id) = upper(:player_form) AND lower(origin_plugin) = :player_plugin) AS player
               FROM public.core_actor_identity
              WHERE playthrough_id = :playthrough_id AND id = ANY(CAST(:ids AS bigint[]))',
            ['playthrough_id' => $playthroughId, 'ids' => '{'.implode(',', $ids).'}',
                'player_form' => self::PLAYER_FORM_ID, 'player_plugin' => self::PLAYER_PLUGIN]
        );
        $characters = [];
        foreach ($rows as $row) {
            $characters[(int) $row['id']] = ['name' => (string) $row['name'], 'player' => in_array($row['player'], [true, 't', 1, '1'], true)];
        }

        return $characters;
    }

    /** The player character's id in one playthrough, or null when the player has not been seen in it. */
    public function playerCharacterId(string $playthroughId): ?int
    {
        $id = $this->connection()->fetchOne(
            'SELECT id FROM public.core_actor_identity WHERE playthrough_id = :playthrough_id
                AND upper(full_form_id) = upper(:player_form) AND lower(origin_plugin) = :player_plugin ORDER BY id LIMIT 1',
            ['playthrough_id' => $playthroughId, 'player_form' => self::PLAYER_FORM_ID, 'player_plugin' => self::PLAYER_PLUGIN]
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * Names of the targets of one speaker's rows whose prompt fields are not all default, keyed by target id, at most $limit,
     * so dialogue can tell which named characters the request text mentions. Never selects the private notes or the lock.
     *
     * @return array<int, string>
     */
    public function outgoingTargetNames(string $playthroughId, int $sourceCharacterId, int $limit = self::MAX_NAMED_TARGETS): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.target_character_id, COALESCE(a.display_name, \'\') AS name
               FROM public.core_relationship_config c
               JOIN public.core_actor_identity a ON a.id = c.target_character_id AND a.playthrough_id = c.playthrough_id
              WHERE c.playthrough_id = :playthrough_id AND c.source_character_id = :source
                AND (COALESCE(c.relation_detail, \'\') <> \'\' OR COALESCE(c.custom_info, \'\') <> \'\'
                    OR COALESCE(c.baseline_affinity, 0) <> 0 OR COALESCE(c.baseline_type, \'neutral\') <> \'neutral\')
              ORDER BY c.target_character_id LIMIT :limit',
            ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'limit' => max(1, min(self::MAX_NAMED_TARGETS, $limit))],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]
        );
        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['target_character_id']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * One page of a speaker's stored rows toward others, with the target's name, the baseline, the stance and the signals.
     * The private notes are never selected.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listOutgoing(string $playthroughId, int $sourceCharacterId, int $limit, int $offset): array
    {
        $params = ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId];
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.target_character_id, COALESCE(a.display_name, \'\') AS target_name, COALESCE(c.relation_detail, \'\') AS relation_detail,
                    COALESCE(c.baseline_affinity, 0) AS baseline_affinity, COALESCE(c.baseline_type, \'neutral\') AS baseline_type,
                    c.automatic_updates_locked, c.signals, c.revision
               FROM public.core_relationship_config c
               LEFT JOIN public.core_actor_identity a ON a.id = c.target_character_id AND a.playthrough_id = c.playthrough_id
              WHERE c.playthrough_id = :playthrough_id AND c.source_character_id = :source
              ORDER BY c.target_character_id LIMIT :limit OFFSET :offset',
            $params + ['limit' => $limit, 'offset' => $offset],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER, 'offset' => \Doctrine\DBAL\ParameterType::INTEGER]
        );
        $total = (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM public.core_relationship_config WHERE playthrough_id = :playthrough_id AND source_character_id = :source', $params);
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'target_character_id' => (int) $row['target_character_id'], 'target_name' => (string) $row['target_name'],
                'relation_detail' => (string) $row['relation_detail'], 'baseline_affinity' => (int) $row['baseline_affinity'],
                'baseline_type' => (string) $row['baseline_type'],
                'automatic_updates_locked' => in_array($row['automatic_updates_locked'], [true, 't', 1, '1'], true),
                'signals' => self::decodeSignals($row['signals']), 'revision' => (int) $row['revision'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The full pair for the editor, private notes included, with stored defaults for empty columns; revision 0 and stored false
     * when the pair has no row.
     *
     * @return array<string, mixed>
     */
    public function readPair(string $playthroughId, int $sourceCharacterId, int $targetCharacterId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT relation_detail, custom_info, private_notes, automatic_updates_locked, baseline_affinity, baseline_type, signals,
                    revision, affinity_baseline_revision, type_baseline_revision, updated_at
               FROM public.core_relationship_config
              WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = :target',
            ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'target' => $targetCharacterId]
        );
        if ($row === false) {
            return self::defaults() + ['signals' => self::DEFAULT_SIGNALS, 'revision' => 0, 'affinity_baseline_revision' => 0,
                'type_baseline_revision' => 0, 'stored' => false, 'updated_at' => null];
        }

        return [
            'relation_detail' => (string) ($row['relation_detail'] ?? ''), 'custom_info' => (string) ($row['custom_info'] ?? ''),
            'private_notes' => (string) ($row['private_notes'] ?? ''),
            'automatic_updates_locked' => in_array($row['automatic_updates_locked'], [true, 't', 1, '1'], true),
            'baseline_affinity' => (int) ($row['baseline_affinity'] ?? 0), 'baseline_type' => (string) ($row['baseline_type'] ?? 'neutral'),
            'signals' => self::decodeSignals($row['signals']), 'revision' => (int) $row['revision'],
            'affinity_baseline_revision' => (int) $row['affinity_baseline_revision'], 'type_baseline_revision' => (int) $row['type_baseline_revision'],
            'stored' => true, 'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * What resolve() needs for one pair (docs/AUTHORED-RELATIONSHIPS.md#precedence): the lock, both baselines and the revisions
     * they were last set at, or null when the pair has no row. Never the texts or the private notes.
     *
     * @return array{automatic_updates_locked: bool, baseline_affinity: int, baseline_type: string, affinity_baseline_revision: int, type_baseline_revision: int}|null
     */
    public function baseline(string $playthroughId, int $sourceCharacterId, int $targetCharacterId): ?array
    {
        if ($sourceCharacterId < 1 || $targetCharacterId < 1 || $sourceCharacterId > 2147483647 || $targetCharacterId > 2147483647) {
            return null;
        }
        $row = $this->connection()->fetchAssociative(
            'SELECT automatic_updates_locked, baseline_affinity, baseline_type, affinity_baseline_revision, type_baseline_revision
               FROM public.core_relationship_config
              WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = :target',
            ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'target' => $targetCharacterId]
        );
        if ($row === false) {
            return null;
        }

        return [
            'automatic_updates_locked' => in_array($row['automatic_updates_locked'], [true, 't', 1, '1'], true),
            'baseline_affinity' => (int) ($row['baseline_affinity'] ?? 0), 'baseline_type' => (string) ($row['baseline_type'] ?? 'neutral'),
            'affinity_baseline_revision' => (int) $row['affinity_baseline_revision'], 'type_baseline_revision' => (int) $row['type_baseline_revision'],
        ];
    }

    /**
     * Replaces the six authored fields of a pair (and the signals, when given) if $expectedRevision is still its revision.
     * Revision 0 means the pair has no row yet: the row is created at revision 1. The same values again change nothing.
     * Each baseline marker moves only when that baseline's value changes. The caller has checked both characters exist.
     *
     * @param array{relation_detail: string, custom_info: string, private_notes: string, automatic_updates_locked: bool,
     *     baseline_affinity: int, baseline_type: string} $fields validated, complete
     * @param array<string, mixed>|null $signals validated, complete, or null to keep the stored signals
     * @return array{outcome: string, changed: bool}
     */
    public function replace(string $playthroughId, int $sourceCharacterId, int $targetCharacterId, array $fields, ?array $signals, int $expectedRevision): array
    {
        $this->validated($fields, $sourceCharacterId, $targetCharacterId);
        $key = ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'target' => $targetCharacterId];
        $values = [
            'relation_detail' => $fields['relation_detail'], 'custom_info' => $fields['custom_info'], 'private_notes' => $fields['private_notes'],
            'locked' => $fields['automatic_updates_locked'], 'affinity' => $fields['baseline_affinity'], 'type' => $fields['baseline_type'],
        ];
        $types = ['locked' => \Doctrine\DBAL\ParameterType::BOOLEAN];
        $signalsJson = $signals === null ? null : json_encode($signals, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($expectedRevision === 0) {
            $current = $this->readPair($playthroughId, $sourceCharacterId, $targetCharacterId);
            if ($current['stored']) {
                return ['outcome' => self::STALE_REVISION, 'changed' => false];
            }
            // A never-configured pair already reads as the defaults: writing them stores nothing.
            if ($fields == self::defaults() && ($signals === null || $signals == self::DEFAULT_SIGNALS)) {
                return ['outcome' => self::ACCEPTED, 'changed' => false];
            }
            $inserted = $this->connection()->executeStatement(
                'INSERT INTO public.core_relationship_config (playthrough_id, source_character_id, target_character_id, relation_detail, custom_info,
                   private_notes, automatic_updates_locked, baseline_affinity, baseline_type, signals, revision, affinity_baseline_revision, type_baseline_revision)
                 VALUES (:playthrough_id, :source, :target, :relation_detail, :custom_info, :private_notes, :locked, CAST(:affinity AS smallint),
                   CAST(:type AS varchar), COALESCE(CAST(:signals AS jsonb), CAST(:default_signals AS jsonb)), 1,
                   CASE WHEN CAST(:affinity AS smallint) = 0 THEN 0 ELSE 1 END, CASE WHEN CAST(:type AS varchar) = \'neutral\' THEN 0 ELSE 1 END)
                 ON CONFLICT DO NOTHING',
                $key + $values + ['signals' => $signalsJson, 'default_signals' => json_encode(self::DEFAULT_SIGNALS, JSON_THROW_ON_ERROR)],
                $types
            );

            return ['outcome' => $inserted === 1 ? self::ACCEPTED : self::STALE_REVISION, 'changed' => $inserted === 1];
        }
        if ($expectedRevision < 0) {
            throw new InvalidArgumentException('expected_revision must be 0 or more.');
        }
        if ($expectedRevision >= self::MAX_REVISION) {
            return ['outcome' => self::REVISION_EXHAUSTED, 'changed' => false];
        }
        // One compare-and-set statement: it changes the row only at the expected revision and only when a value differs.
        $changed = $this->connection()->executeStatement(
            'UPDATE public.core_relationship_config SET
                affinity_baseline_revision = CASE WHEN COALESCE(baseline_affinity, 0) <> CAST(:affinity AS smallint) THEN revision + 1 ELSE affinity_baseline_revision END,
                type_baseline_revision = CASE WHEN COALESCE(baseline_type, \'neutral\') <> CAST(:type AS varchar) THEN revision + 1 ELSE type_baseline_revision END,
                relation_detail = :relation_detail, custom_info = :custom_info, private_notes = :private_notes, automatic_updates_locked = :locked,
                baseline_affinity = CAST(:affinity AS smallint), baseline_type = CAST(:type AS varchar),
                signals = COALESCE(CAST(:signals AS jsonb), signals), revision = revision + 1, updated_at = now()
              WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = :target AND revision = :expected
                AND (COALESCE(relation_detail, \'\') IS DISTINCT FROM :relation_detail OR COALESCE(custom_info, \'\') IS DISTINCT FROM :custom_info
                    OR COALESCE(private_notes, \'\') IS DISTINCT FROM :private_notes OR automatic_updates_locked IS DISTINCT FROM :locked
                    OR COALESCE(baseline_affinity, 0) <> CAST(:affinity AS smallint) OR COALESCE(baseline_type, \'neutral\') <> CAST(:type AS varchar)
                    OR (CAST(:signals AS jsonb) IS NOT NULL AND signals IS DISTINCT FROM CAST(:signals AS jsonb)))',
            $key + $values + ['signals' => $signalsJson, 'expected' => $expectedRevision],
            $types
        );
        if ($changed === 1) {
            return ['outcome' => self::ACCEPTED, 'changed' => true];
        }
        $revision = $this->connection()->fetchOne(
            'SELECT revision FROM public.core_relationship_config
              WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = :target', $key);

        return ['outcome' => $revision !== false && (int) $revision === $expectedRevision ? self::ACCEPTED : self::STALE_REVISION, 'changed' => false];
    }

    /** Whether any character of this playthrough has been seen. */
    public function playthroughKnown(string $playthroughId): bool
    {
        return $this->connection()->fetchOne('SELECT 1 FROM public.core_actor_identity WHERE playthrough_id = :p LIMIT 1', ['p' => $playthroughId]) !== false;
    }

    /**
     * Playthroughs that have characters, newest identity first, at most $limit, for the editor's picker.
     *
     * @return list<array{playthrough_id: string, characters: int}>
     */
    public function playthroughs(int $limit = 100): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT playthrough_id, count(*) AS characters FROM public.core_actor_identity
              GROUP BY playthrough_id ORDER BY max(id) DESC LIMIT :limit',
            ['limit' => max(1, min(500, $limit))], ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]);

        return array_map(static fn(array $row): array => ['playthrough_id' => (string) $row['playthrough_id'], 'characters' => (int) $row['characters']], $rows);
    }

    /**
     * The non-player characters of one playthrough with ids an authored row can hold, by name, at most $limit, for the
     * editor's pickers.
     *
     * @return list<array{id: int, name: string}>
     */
    public function nonPlayerCharacters(string $playthroughId, int $limit = 2000): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, COALESCE(display_name, \'\') AS name FROM public.core_actor_identity
              WHERE playthrough_id = :playthrough_id AND id <= 2147483647
                AND NOT COALESCE(upper(full_form_id) = upper(:player_form) AND lower(origin_plugin) = :player_plugin, false)
              ORDER BY lower(COALESCE(display_name, \'\')), id LIMIT :limit',
            ['playthrough_id' => $playthroughId, 'player_form' => self::PLAYER_FORM_ID, 'player_plugin' => self::PLAYER_PLUGIN,
                'limit' => max(1, min(5000, $limit))], ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]);

        return array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $rows);
    }

    /** The playthrough of the most recently active game session, or null when no session is active. */
    public function loadedPlaythroughId(): ?string
    {
        $id = $this->connection()->fetchOne(
            "SELECT playthrough_id FROM public.core_runtime_session WHERE state = 'active' ORDER BY updated_at DESC, created_at DESC LIMIT 1");

        return $id === false ? null : (string) $id;
    }

    /**
     * The evaluator's newest published state of one directed pair visible through the loaded save frontier, or null.
     * A reset revision reads as affinity and type null.
     *
     * @return array{affinity: ?int, type: ?string}|null
     */
    public function latestEvaluatedState(string $playthroughId, int $actorId, int $subjectId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'WITH RECURSIVE ' . NativeHistorySql::attitudeAncestry() . '
             SELECT r.affinity, r.relationship_type FROM public.core_relationship_revision r
               JOIN public.core_history_event h ON h.id = r.history_event_id
               JOIN native_ancestry n USING (session_id, generation, playthrough_id)
              WHERE r.actor_identity_id = n.reader_identity_id AND r.subject_identity_id = n.reader_player_id
                AND h.id <= n.history_event_id
              ORDER BY r.history_event_id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'actor' => $actorId, 'subject' => $subjectId]
        );
        if ($row === false) {
            return null;
        }

        return ['affinity' => $row['affinity'] === null ? null : (int) $row['affinity'],
            'type' => $row['relationship_type'] === null ? null : (string) $row['relationship_type']];
    }

    /**
     * The stored revision of each of one speaker's pairs among $targetIds; a pair with no row is absent (revision 0).
     *
     * @param list<int> $targetIds
     * @return array<int, int>
     */
    public function revisions(string $playthroughId, int $sourceCharacterId, array $targetIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $targetIds)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT target_character_id, revision FROM public.core_relationship_config
              WHERE playthrough_id = :playthrough_id AND source_character_id = :source AND target_character_id = ANY(CAST(:targets AS integer[]))',
            ['playthrough_id' => $playthroughId, 'source' => $sourceCharacterId, 'targets' => '{'.implode(',', $ids).'}']
        );
        $revisions = [];
        foreach ($rows as $row) {
            $revisions[(int) $row['target_character_id']] = (int) $row['revision'];
        }

        return $revisions;
    }

    /** The six authored fields at their defaults. @return array<string, mixed> */
    public static function defaults(): array
    {
        return ['relation_detail' => '', 'custom_info' => '', 'private_notes' => '', 'automatic_updates_locked' => false,
            'baseline_affinity' => 0, 'baseline_type' => 'neutral'];
    }

    /** The stored signals object, or the defaults when it is missing or not an object of the five keys. @return array<string, mixed> */
    public static function decodeSignals(mixed $value): array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 4, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return self::DEFAULT_SIGNALS;
            }
        }
        // jsonb keeps its own key order, so the five keys are compared as a set and returned in the documented order.
        if (!is_array($value) || array_diff_key($value, self::DEFAULT_SIGNALS) !== [] || array_diff_key(self::DEFAULT_SIGNALS, $value) !== []) {
            return self::DEFAULT_SIGNALS;
        }

        return array_replace(self::DEFAULT_SIGNALS, $value);
    }

    /**
     * Keeps only editable keys and checks their bounds, so the database checks are a second line, not the first.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function validated(array $fields, int $source, int $target): array
    {
        if ($source < 1 || $target < 1 || $source === $target) {
            throw new InvalidArgumentException('A relationship needs two different characters.');
        }
        $fields = array_intersect_key($fields, array_flip(self::EDITABLE));
        $limits = ['relation_detail' => 512, 'custom_info' => 4096, 'private_notes' => 4096];
        foreach ($limits as $column => $limit) {
            if (isset($fields[$column]) && mb_strlen((string) $fields[$column]) > $limit) {
                throw new InvalidArgumentException($column.' is longer than '.$limit.' characters.');
            }
        }
        if (isset($fields['baseline_affinity']) && ((int) $fields['baseline_affinity'] < -100 || (int) $fields['baseline_affinity'] > 100)) {
            throw new InvalidArgumentException('baseline_affinity must be between -100 and 100.');
        }
        if (isset($fields['baseline_type']) && preg_match('/^[a-z][a-z0-9_-]{0,49}$/D', (string) $fields['baseline_type']) !== 1) {
            throw new InvalidArgumentException('baseline_type is not a valid type name.');
        }

        return $fields;
    }
}
