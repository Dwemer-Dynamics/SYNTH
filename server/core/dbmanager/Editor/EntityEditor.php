<?php

/**
 * Reads, creates, changes and deletes records of any generic entity listed in EntityCatalog.
 *
 * The editor works from the Doctrine mapping of core/entities/base, so it needs no code per entity: columns, types,
 * keys and whether a value may be empty all come from the mapped class. The mapping is read from the attributes alone,
 * so describing entities needs no database. The mapped classes are read-only to Doctrine, so records are read and
 * written with DBAL statements built only from mapped column names; every value is a bound parameter.
 *
 * Records are exchanged as plain arrays keyed by database column name, with timestamps as ISO 8601 text, so they
 * translate directly to JSON. A composite key is given as one value per key column, in mapping order.
 *
 * This is a generic data editor: it writes columns as given and runs no domain rules. Columns EntityCatalog marks
 * write-only are never returned, searched, filtered or ordered on; server-set and generated columns are returned but
 * never written. In every JSON column, values under secret-named keys (API keys, tokens, passwords; SECRET_KEY) are
 * returned as "" and kept on update when the new value leaves the key out or sends "" (null clears it), so a client can
 * write a JSON column back whole without seeing or losing a stored secret. A record matching the entity's
 * undeletable_when is refused on delete. Database rule failures (duplicate key, missing reference, check) answer 400 or
 * 409 with a fixed message. Each write uses the session's native connection (see write()). Multi-step edits share
 * a transaction with their locking reads and verification.
 *
 * Ported from the generic core of chevo's EntityEditor (list, read, create, update, delete, describe). chevo's NPC
 * revisions, relationships, player background, settings overrides, Oghma and connector setup are not part of it.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Exception;
use PgSql\Connection as PgSqlConnection;
use RuntimeException;
use Synth\Core\DbManager\Dao\LibraryRemovedDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\MusicConnector;
use Synth\Managers\Music\MusicProvider;
use Synth\Managers\Notification\NotifyPublisher;
use Synth\Managers\SentimentManager\SentimentSeed;

final class EntityEditor
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 500;

    public const LIBRARY = ['item-description-custom', 'npc-biography-template-custom'];

    // Match JavaScript trim() when comparing aliases, preserving the actual stock spelling.
    public const BIO_PADDING = " \t\n\r\v\f\u{00A0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}"
        . "\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}\u{FEFF}";

    // Bind drafts to the physical version too, including replacements with identical text.
    private const BIO_REVISION = "encode(sha256(convert_to(json_build_array(npc_name, xmin::text, ctid::text)::text, 'UTF8')), 'hex')";
    private const ITEM_REVISION = "encode(sha256(convert_to(json_build_array(plugin, baseid, name, description, origin, xmin::text, ctid::text)::text, 'UTF8')), 'hex')";

    // Bind a web draft to one PostgreSQL row version without hashing any stored secrets.
    public const PROFILE_REVISION = "encode(sha256(convert_to(json_build_array(id, xmin::text, ctid::text)::text, 'UTF8')), 'hex')";

    public const DIARY_KEYS = ['auto_diary_enabled', 'auto_diary_wait_enabled'];
    private const COMMENT_KEYS = ['RPG_COMMENTS_COMPANION_CHANCE', 'RPG_COMMENTS_QUEST_CHANCE'];

    /** Query parameters a list accepts; anything else is refused. */
    private const LIST_PARAMETERS = ['limit', 'offset', 'order', 'q', 'filter', 'prefix', 'exclude'];

    /** Longest text a key part may have. */
    private const MAX_KEY_LENGTH = 512;

    private const INTEGER_RANGES = [
        'smallint' => [-32768, 32767],
        'integer' => [-2147483648, 2147483647],
        'bigint' => [PHP_INT_MIN, PHP_INT_MAX],
    ];
    private const TEXT_TYPES = ['text', 'string', 'ascii_string'];
    private const DATE_TYPES = ['date', 'date_immutable'];
    private const DATETIME_TYPES = [
        'datetime', 'datetime_immutable', 'datetimetz', 'datetimetz_immutable', 'datetimetz_precise',
    ];
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * JSON keys whose values are secrets. Narrower than "token" alone so max_tokens and eos_token stay readable.
     */
    private const SECRET_KEY = '/api[_.-]?key|secret|passw(or)?d|credential|(access|auth|bearer|refresh|session|api)[_.-]?token|\Atoken\z/i';

    // SQLSTATEs of values the database refuses: check violation, too long, out of range, bad text form, bad date.
    private const VALUE_STATES = ['23514', '22001', '22003', '22P02', '22007', '22008', '22023', '22021'];

    /** @var array<class-string, ClassMetadata<object>> Mapping read from the attributes, once per process. */
    private static array $metadata = [];

    /**
     * Keeps the connection every read and write uses; null serves describe() only.
     */
    public function __construct(private readonly ?Connection $connection = null)
    {
        // Columns of the project's own types (datetimetz_precise) are bound and read by type name.
        Database::registerTypes();
    }

    /**
     * Creates an editor on the shared database set up by Database::boot().
     */
    public static function createDefault(): self
    {
        return new self(Database::getEntityManager()->getConnection());
    }

    /**
     * Describes every generic entity, in the same form as describe().
     *
     * @return list<array<string, mixed>>
     */
    public function describeAll(): array
    {
        return array_map(fn (string $name): array => $this->describe($name), EntityCatalog::genericNames());
    }

    /**
     * Describes one entity: its operations, key, fields and a JSON Schema of its records.
     *
     * This is what a UI or a tool reads to know which values it may send.
     *
     * @return array<string, mixed>
     */
    public function describe(string $name): array
    {
        $settings = EntityCatalog::get($name);
        $fields = [];
        foreach ($this->columns($name) as $column) {
            $fields[] = $this->describeField($name, $column);
        }

        return [
            'name' => $name,
            'label' => $settings['label'],
            'description' => $settings['description'],
            'operations' => $settings['writable'] ? ['list', 'read', 'create', 'update', 'delete'] : ['list', 'read'],
            'key' => $this->keyColumns($name),
            'fields' => $fields,
            'json_schema' => $this->buildJsonSchema($name, $fields),
        ];
    }

    /**
     * Read one extra label to detect overflow without fetching settings or counting the table.
     *
     * @return list<array{id: int|string, label: ?string}>
     */
    public function connectorLabels(string $kind): array {
        if (!in_array($kind, EntityCatalog::CONNECTORS, true)) {
            throw new \InvalidArgumentException('Unknown connector kind.');
        }

        return $this->db()->executeQuery(
            'SELECT id, label FROM ' . $this->table($kind) . ' ORDER BY id ASC LIMIT ' . (self::MAX_LIMIT + 1)
        )->fetchAllAssociative();
    }

    /**
     * Lists records: limit (1..500, default 50), offset, order ("column" or "-column"), q (text search across text
     * columns), filter[column]=value (exact match), prefix[column]=text (a text column starting with text, any case;
     * the NPC list's letter filter) and exclude[column][]=value (none of up to 100 values; empty columns stay listed;
     * the Event Log's hidden types). The NPC list also takes npc_own[], npc_created and npc_object (npcListFilters()).
     *
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function list(string $name, array $query): array
    {
        $columns = $this->columns($name);
        $portraits = $name === 'context-event' && ($query['portraits'] ?? null) === '1';
        if ($portraits) {
            unset($query['portraits']);
        }
        $where = [];
        if ($name === 'npc') {
            $where = $this->npcListFilters($query);
            unset($query['npc_own'], $query['npc_created'], $query['npc_object']);
        }
        foreach (array_keys($query) as $parameter) {
            if (!in_array($parameter, self::LIST_PARAMETERS, true)) {
                throw EditError::invalid('Lists accept only limit, offset, order, q, filter[column], prefix[column] and exclude[column].', 'unknown_parameter');
            }
        }
        $limit = $this->readPageNumber($query, 'limit', self::DEFAULT_LIMIT);
        $offset = $this->readPageNumber($query, 'offset', 0);
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw EditError::invalid('limit must be from 1 to ' . self::MAX_LIMIT . '.');
        }

        $params = [];
        $types = [];
        $filters = $query['filter'] ?? [];
        if (!is_array($filters)) {
            throw EditError::invalid('filter must be given as filter[column]=value.');
        }
        foreach ($filters as $columnName => $text) {
            $column = $this->readableColumn($name, (string) $columnName);
            if ($column['type'] === 'json') {
                throw EditError::invalid('JSON columns cannot be filtered.', 'unfilterable');
            }
            if (!is_string($text)) {
                throw EditError::invalid('A filter must be a single value.');
            }
            $where[] = $this->quote($column['column']) . ' = ?';
            $params[] = $this->convertQueryText($column, $text);
            $types[] = $column['type'];
        }

        $prefixes = $query['prefix'] ?? [];
        if (!is_array($prefixes)) {
            throw EditError::invalid('prefix must be given as prefix[column]=text.');
        }
        foreach ($prefixes as $columnName => $text) {
            $column = $this->readableColumn($name, (string) $columnName);
            if (!in_array($column['type'], self::TEXT_TYPES, true)) {
                throw EditError::invalid('Only text columns take a prefix.', 'unfilterable');
            }
            if (!is_string($text) || $text === '') {
                throw EditError::invalid('A prefix must be a single, non-empty text.');
            }
            $where[] = 'LOWER(' . $this->quote($column['column']) . ') LIKE ?';
            $params[] = addcslashes(mb_strtolower(mb_substr($text, 0, 200)), '%_\\') . '%';
            $types[] = 'text';
        }

        $exclusions = $query['exclude'] ?? [];
        if (!is_array($exclusions)) {
            throw EditError::invalid('exclude must be given as exclude[column][]=value.');
        }
        foreach ($exclusions as $columnName => $values) {
            $column = $this->readableColumn($name, (string) $columnName);
            if ($column['type'] === 'json') {
                throw EditError::invalid('JSON columns cannot be filtered.', 'unfilterable');
            }
            $values = is_string($values) ? [$values] : $values;
            if (!is_array($values) || $values === [] || count($values) > 100 || !array_is_list($values)) {
                throw EditError::invalid('exclude takes from 1 to 100 values per column.');
            }
            $marks = [];
            foreach ($values as $text) {
                if (!is_string($text)) {
                    throw EditError::invalid('An excluded value must be text.');
                }
                $marks[] = '?';
                $params[] = $this->convertQueryText($column, $text);
                $types[] = $column['type'];
            }
            $quoted = $this->quote($column['column']);
            $where[] = '(' . $quoted . ' IS NULL OR ' . $quoted . ' NOT IN (' . implode(', ', $marks) . '))';
        }

        $search = $query['q'] ?? '';
        if (!is_string($search)) {
            throw EditError::invalid('q must be a single text.');
        }
        if ($search !== '') {
            $conditions = [];
            foreach ($columns as $column) {
                if (in_array($column['type'], self::TEXT_TYPES, true) && !$this->isWriteOnly($name, $column['column'])) {
                    $conditions[] = 'LOWER(' . $this->quote($column['column']) . ') LIKE ?';
                    $params[] = '%' . addcslashes(mb_strtolower(mb_substr($search, 0, 200)), '%_\\') . '%';
                    $types[] = 'text';
                }
            }
            if ($conditions === []) {
                throw EditError::invalid('This entity has no text columns to search.', 'unsearchable');
            }
            $where[] = '(' . implode(' OR ', $conditions) . ')';
        }

        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $table = $this->readTable($name);
        $total = (int) $this->db()->executeQuery("SELECT COUNT(*) FROM {$table}{$whereSql}", $params, $types)->fetchOne();

        $order = [];
        foreach ($this->readOrder($name, $query['order'] ?? null) as $columnName => $direction) {
            $order[] = $this->quote($columnName) . ' ' . $direction;
        }
        $rows = $this->db()->executeQuery(
            'SELECT ' . $this->selectList($name) . " FROM {$table}{$whereSql} ORDER BY " . implode(', ', $order)
                . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params,
            $types
        )->fetchAllAssociative();

        $items = array_map(fn (array $row): array => $this->toArray($name, $row), $rows);
        if ($portraits && $items !== []) {
            $pictures = $this->eventPortraits(array_column($items, 'rowid'));
            foreach ($items as $index => $item) {
                $items[$index]['portraits'] = $pictures[$item['rowid']] ?? [];
            }
        }

        return [
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * The NPC list's own filters as fixed SQL conditions.
     *
     * npc_own[]=recollections|auto_greeting: the NPC's own switch is on (what it inherits does not count), read as
     * synth_middleterm_enabled() and synthResolveAutoGreetingEnabled() read it. npc_created=1: made with Create Character, or
     * added or imported in the editor and neither registered by nor bound to a game actor. npc_object=1: Item NPCs.
     *
     * @param array<string, mixed> $query
     * @return list<string>
     */
    private function npcListFilters(array $query): array
    {
        $where = [];
        if (array_key_exists('npc_own', $query)) {
            $own = $query['npc_own'];
            if (!is_array($own) || $own === [] || !array_is_list($own)) {
                throw EditError::invalid('npc_own must be given as npc_own[]=value.');
            }
            foreach ($own as $switch) {
                $key = match ($switch) {
                    'recollections' => 'middle_term_enabled',
                    'auto_greeting' => 'salutation_after_a_while',
                    default => throw EditError::invalid('npc_own takes recollections and auto_greeting.'),
                };
                $where[$key] = "LOWER(BTRIM(extended_data->>'{$key}')) IN ('1', 'true', 't', 'yes', 'on')";
            }
        }
        if (array_key_exists('npc_created', $query)) {
            if ($query['npc_created'] !== '1') {
                throw EditError::invalid('npc_created takes only 1.');
            }
            // The game's registration always records last_seen_by, also for a legacy NPC with no actor identity.
            $where[] = "(EXISTS (SELECT 1 FROM public.core_character_creation made WHERE made.character_id = core_npc.id)
                OR (actor_identity_id IS NULL AND scope_playthrough_id IS NULL AND metadata->>'last_seen_by' IS NULL
                    AND NOT EXISTS (SELECT 1 FROM public.core_npc_actor actor WHERE actor.character_id = core_npc.id)))";
        }
        if (array_key_exists('npc_object', $query)) {
            if ($query['npc_object'] !== '1') {
                throw EditError::invalid('npc_object takes only 1.');
            }
            $where[] = "(object_binding IS NOT NULL OR (jsonb_typeof(metadata) = 'object' AND metadata->'object_npc' = 'true'::jsonb))";
        }

        return array_values($where);
    }

    /** Match recorded names only within the event's own snapshot. Never guess between namesakes. */
    private function eventPortraits(array $ids): array
    {
        $rows = $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT e.rowid, recorded.display_name, max(n.metadata->>'portrait') AS picture,
                max(n.metadata->>'portrait_media_id') AS media
            FROM public.core_context_event e
            JOIN public.core_runtime_context c ON c.session_id=e.synth_session_id AND c.generation=e.synth_generation
                AND c.snapshot_sequence=e.synth_context_sequence AND c.playthrough_id=e.sess
            -- A target may also appear in the audience. Collapse only identical name and identity pairs.
            JOIN LATERAL (
                SELECT c.context_payload#>>'{player,display_name}', c.player_identity_id::text
                UNION
                SELECT c.context_payload#>>'{target,display_name}', c.target_identity_id::text
                UNION
                SELECT entry.actor->>'display_name', c.audience_identity_ids->>(entry.ordinality::int - 1)
                FROM jsonb_array_elements(CASE WHEN jsonb_typeof(c.context_payload->'audience')='array'
                    THEN c.context_payload->'audience' ELSE '[]'::jsonb END) WITH ORDINALITY AS entry(actor, ordinality)
            ) AS recorded(display_name, identity_id) ON recorded.display_name=ANY(string_to_array(e.people, '|'))
            LEFT JOIN public.core_actor_identity a ON a.game='fo4' AND a.playthrough_id=c.playthrough_id
                AND a.id<>c.player_identity_id
                AND a.id=CASE WHEN recorded.identity_id ~ '^[1-9][0-9]{0,18}$'
                    AND (length(recorded.identity_id)<19 OR recorded.identity_id<='9223372036854775807')
                    THEN recorded.identity_id::bigint END
            LEFT JOIN public.core_npc n ON n.actor_identity_id=a.id
                AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id=c.playthrough_id)
            WHERE e.rowid=ANY(CAST(? AS bigint[]))
            GROUP BY e.rowid, recorded.display_name HAVING count(*)=1
            SQL, ['{' . implode(',', array_map('intval', $ids)) . '}']);

        $pictures = [];
        foreach ($rows as $row) {
            $picture = (string) $row['picture'];
            $media = (string) $row['media'];
            if (preg_match('~\Aprofile/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp|gif)\z~', $picture)) {
                $pictures[$row['rowid']][$row['display_name']] = $picture;
            } elseif (preg_match('~\Amedia/[a-f0-9]{64}\z~', $media)) {
                $pictures[$row['rowid']][$row['display_name']] = $media;
            }
        }
        return $pictures;
    }

    /**
     * Reads one record by its key, one value per key column.
     *
     * @param list<string> $key
     * @return array<string, mixed>
     */
    public function read(string $name, array $key): array
    {
        [$whereSql, $params, $types] = $this->keyCondition($name, $key);
        $row = $this->db()->executeQuery(
            'SELECT ' . $this->selectList($name) . ' FROM ' . $this->readTable($name) . $whereSql,
            $params,
            $types
        )->fetchAssociative();
        if ($row === false) {
            throw EditError::notFound('No record has this key.', 'record_not_found');
        }

        return $this->toArray($name, $row);
    }

    /** Exact authored lookup. A supplied item never proves a draft was saved. */
    public function libraryRow(string $name, array $key, bool $lock = false): ?array
    {
        if (!in_array($name, self::LIBRARY, true)) {
            throw EditError::invalid('Expected an authored Library entity.');
        }
        [$where, $params, $types] = $this->keyCondition($name, $key);
        if (in_array('', array_map('trim', $params), true)) {
            throw EditError::invalid('Supply a nonblank key.', 'invalid_key');
        }
        if ($name === 'npc-biography-template-custom') {
            $where = ' WHERE lower(btrim(npc_name, ?)) = lower(btrim(?, ?))';
            $params = [self::BIO_PADDING, $params[0], self::BIO_PADDING];
            $types = array_fill(0, 3, 'string');
        }
        $rows = $this->db()->executeQuery(
            'SELECT ' . $this->selectList($name) . ' FROM ' . $this->readTable($name) . $where
                . ' LIMIT 2' . ($lock ? ' FOR UPDATE' : ''), $params, $types
        )->fetchAllAssociative();
        if (count($rows) > 1) {
            throw EditError::conflict('More than one template matches this name.', 'ambiguous_key');
        }

        return $rows === [] ? null : $this->toArray($name, $rows[0]);
    }

    /** Creation and Undo must both resolve to a key accepted by the single-record reader. */
    public function biographyInsertName(string $name): string
    {
        $canonical = $this->db()->fetchOne('SELECT lower(btrim(?, ?))', [$name, self::BIO_PADDING]);
        $stock = $this->db()->fetchFirstColumn(
            'SELECT npc_name FROM public.core_npc_biography_template WHERE lower(btrim(npc_name, ?)) = ? LIMIT 2',
            [self::BIO_PADDING, $canonical]
        );
        if (count($stock) > 1) {
            throw EditError::conflict('More than one stock template matches this name.', 'ambiguous_key');
        }
        $target = $stock[0] ?? $canonical;
        if ($canonical === '' || mb_strlen($target, 'UTF-8') > 128 || strlen($target) > self::MAX_KEY_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $target)) {
            throw EditError::invalid('Cannot use this biography name for creation or Undo.', 'invalid_key');
        }
        return $target;
    }

    /** Lock the displayed version through verification. Absent creates also rely on the unique key at INSERT. */
    private function changeLibraryRow(string $name, ?array $key, ?array $values, ?string $revision): ?array
    {
        $create = $key === null;
        if (!$create && !preg_match('/^[a-f0-9]{64}$/D', $revision ?? '')) {
            throw EditError::invalid('Supply the current expected_revision.', 'invalid_revision');
        }
        $columns = $this->keyColumns($name);
        if ($values !== null) {
            $this->writeValues($name, $values, $create);
            if (!$create && $values === []) {
                throw EditError::invalid('Send at least one column to change.', 'empty_change');
            }
            if ($name === 'npc-biography-template-custom') {
                if ($create) {
                    $values['npc_name'] = $this->biographyInsertName($values['npc_name'] ?? '');
                }
                if (($create || array_key_exists('core', $values)) && trim($values['core'] ?? '') === '') {
                    throw EditError::invalid('Supply a summary biography.', 'invalid_value');
                }
                if (isset($values['sentiments'])) {
                    try {
                        $values['sentiments'] = SentimentSeed::toObject($values['sentiments']);
                    } catch (\InvalidArgumentException $error) {
                        throw EditError::invalid($error->getMessage(), 'invalid_value');
                    }
                }
            }
        }
        if ($create) {
            $key = array_map(static fn ($column) => $values[$column] ?? null, $columns);
        }
        $work = function () use ($name, $key, $columns, $values, $revision, $create): ?array {
            $before = $this->libraryRow($name, $key, true);
            if ($create && $before !== null) {
                throw EditError::conflict('An authored row already exists.', 'duplicate');
            }
            if (!$create && ($before === null || $before['revision'] !== $revision)) {
                throw EditError::conflict('The record changed. Reload before saving.', 'stale_revision');
            }
            if ($before !== null) {
                $key = array_map(static fn ($column) => $before[$column], $columns);
            }
            if ($values === null) {
                // Imported JSON can exceed the decoder depth accepted by the restore endpoint.
                if ($name === 'npc-biography-template-custom') {
                    $this->biographyInsertName($before['npc_name']);
                    if ($before['sentiments'] !== null) {
                        try {
                            SentimentSeed::validate($before['sentiments']);
                        } catch (\InvalidArgumentException) {
                            throw EditError::invalid('Edit Sentiments before deleting so Undo can restore this biography.', 'invalid_value');
                        }
                    }
                }
                // Recently Deleted keeps the whole row, on the same transaction as the delete.
                if ($name === 'item-description-custom') {
                    LibraryRemovedDao::keep($this->db(), 'items', $before['plugin'], $before['baseid']);
                } else {
                    LibraryRemovedDao::keep($this->db(), 'npcbio', '', $before['npc_name']);
                }
                $this->deleteRecord($name, $key);
                if ($this->libraryRow($name, $key) !== null) {
                    throw EditError::conflict('Deletion could not be verified.', 'verification_failed');
                }
                return null;
            }
            $initial = $before ?? array_fill_keys(array_column($this->columns($name), 'column'), null);
            $expected = array_replace($initial, $values);
            $sameLibraryValue = static fn (string $field, mixed $left, mixed $right): bool =>
                $name === 'npc-biography-template-custom' && $field === 'sentiments'
                    ? SentimentSeed::same($left, $right)
                    : $left === $right;
            if (!$create) {
                $unchanged = true;
                foreach ($expected as $field => $value) {
                    if (!array_key_exists($field, $before) || !$sameLibraryValue($field, $before[$field], $value)) {
                        $unchanged = false;
                        break;
                    }
                }
                if ($unchanged) {
                    return $before;
                }
            }
            $expected['origin'] = 'manual';
            unset($expected['revision']);
            $stored = $create ? $this->insertRecord($name, $values) : $this->updateRecord($name, $key, $values);
            foreach ($expected as $field => $value) {
                if (!array_key_exists($field, $stored) || !$sameLibraryValue($field, $stored[$field], $value)) {
                    throw EditError::conflict('The saved record did not match the draft.', 'verification_failed');
                }
            }

            return $stored;
        };
        $driver = $this->db()->getDriver();

        return $driver instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? $driver->session()->withManagementTransaction($work)
            : $this->db()->transactional($work);
    }

    // Source IDs belong to the file. Never let a missing mapping select a local connector.
    private static function importId(mixed $value): int {
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1 || $value > 2147483647) {
            throw EditError::invalid('Invalid connector source ID.', 'invalid_value');
        }
        return $value;
    }

    // Only accept exported values. Keep empty redaction markers, never supplied credentials.
    private static function importValues(mixed $values): array {
        // Redaction mutates objects. Inspect the original without changing its contents.
        $hasSecret = false;
        self::publicContent($values, $hasSecret);
        if (!is_array($values) || array_is_list($values) || array_key_exists('slot', $values) || $hasSecret) {
            throw EditError::invalid('Invalid profile or connector values.', 'invalid_value');
        }
        return $values;
    }

    // Create each source once. Shared roles reuse the same new ID, including metadata backups.
    // The browser receives the result only after all inserts and editor readbacks commit.
    public function importProfile(array $body): array {
        if (array_diff_key($body, array_flip(['profile', 'llm_connectors', 'tts_connector', 'itt_connector']))
            || !array_key_exists('tts_connector', $body)
            || !is_array($body['llm_connectors'] ?? null) || !array_is_list($body['llm_connectors'])
            || count($body['llm_connectors']) > 17) {
            throw EditError::invalid('Invalid profile import.', 'bad_body');
        }
        $profile = self::importValues($body['profile'] ?? null);
        $rows = ['llm-connector' => $body['llm_connectors'],
            'itt-connector' => isset($body['itt_connector']) ? [$body['itt_connector']] : [],
            'tts-connector' => $body['tts_connector'] === null ? [] : [$body['tts_connector']]];
        $work = function () use ($profile, $rows): array {
            $ids = $llmIds = [];
            $ttsId = $ittId = null;
            foreach ($rows as $kind => $connectors) {
                foreach ($connectors as $row) {
                    if (!is_array($row) || count($row) !== 2) {
                        throw EditError::invalid('Invalid connector entry.', 'bad_body');
                    }
                    $source = self::importId($row['source_id'] ?? null);
                    if (isset($ids[$kind][$source])) {
                        throw EditError::invalid('Duplicate connector source ID.', 'invalid_value');
                    }
                    $connector = $this->create($kind, self::importValues($row['values'] ?? null));
                    $ids[$kind][$source] = $connector['id'];
                    if ($kind === 'llm-connector') {
                        $llmIds[] = ['source_id' => $source, 'id' => $connector['id']];
                    } elseif ($kind === 'itt-connector') {
                        $ittId = $connector['id'];
                    } else {
                        $ttsId = $connector['id'];
                    }
                }
            }

            $unused = $ids;
            $resolve = static function (string $kind, mixed $value) use ($ids, &$unused): ?int {
                if (in_array($value, [null, '', 0, '0'], true)) {
                    return null;
                }
                $source = self::importId($value);
                unset($unused[$kind][$source]);
                return $ids[$kind][$source] ?? throw EditError::invalid('Missing connector.', 'invalid_value');
            };
            foreach (EntityCatalog::get('profile')['references'] as $column => $kind) {
                if (array_key_exists($column, $profile)) {
                    $profile[$column] = $resolve($kind, $profile[$column]);
                }
            }
            foreach (['LLM_FALLBACK_2_ID', 'LLM_FALLBACK_3_ID'] as $key) {
                if (is_array($profile['metadata'] ?? null) && isset($profile['metadata'][$key])) {
                    $id = $resolve('llm-connector', $profile['metadata'][$key]);
                    if ($id !== null) {
                        $profile['metadata'][$key] = (string) $id;
                    }
                }
            }
            foreach ((array) ($profile['metadata'] ?? []) as $field => $value) {
                if (str_starts_with((string) $field, 'CHAT_MODE_CONNECTOR_') || $field === 'PROFILE_ITT_ID') {
                    $kind = $field === 'PROFILE_ITT_ID' ? 'itt-connector' : 'llm-connector';
                    $profile['metadata'][$field] = (string) $resolve($kind, self::importId($value));
                }
            }
            if (array_filter($unused)) {
                throw EditError::invalid('Unreferenced connector.', 'invalid_value');
            }
            return ['item' => $this->create('profile', $profile), 'llm_ids' => $llmIds, 'tts_id' => $ttsId, 'itt_id' => $ittId];
        };
        return $this->inProfileTransaction($work);
    }

    /**
     * Creates a record from column => value and returns it as stored.
     *
     * Generated key columns are filled in by the database; touch columns are set to now.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function create(string $name, array $values): array
    {
        if ($name === 'music-connector') {
            throw EditError::conflict('Music connectors are fixed presets, one per service. Change a preset instead.');
        }
        if (in_array($name, self::LIBRARY, true)) {
            return $this->changeLibraryRow($name, null, $values, null);
        }

        if ($name === 'profile') {
            // A clone or import inserts all overrides together and reads them back before commit.
            return $this->inProfileTransaction(fn () => $this->withConnectorLocks(
                (array) ($values['metadata'] ?? []), fn () => $this->insertRecord($name, $values)
            ));
        }
        return $this->insertRecord($name, $values);
    }

    // Insert a validated record and read back the stored values using its exact key.
    private function insertRecord(string $name, array $values): array
    {
        $this->requireWritable($name);
        $insert = $this->writeValues($name, $values, true);
        foreach (EntityCatalog::get($name)['touch'] ?? [] as $columnName) {
            $insert[$columnName] = [new DateTimeImmutable(), $this->column($name, $columnName)['type']];
        }

        $conflict = '';
        if ($name === 'npc-biography-template-custom') {
            // The column defaults to import, for every other writer.
            $insert['origin'] = ['manual', 'text'];
        }
        if ($name === 'item-description-custom') {
            // Validate both readback keys before an upsert can replace supplied text.
            $this->keyCondition($name, [$insert['baseid'][0] ?? null, $insert['plugin'][0] ?? null]);
            // Edit copy expects no authored row. Only a supplied row may be consumed.
            $conflict = " ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name,"
                . " description = EXCLUDED.description, origin = 'manual'"
                . " WHERE core_item_description_custom.origin IN ('game', 'picture', 'auto')";
        }
        $keys = implode(', ', array_map($this->quote(...), $this->keyColumns($name)));
        if ($insert === []) {
            $sql = 'INSERT INTO ' . $this->table($name) . " DEFAULT VALUES RETURNING {$keys}";
        } else {
            $sql = 'INSERT INTO ' . $this->table($name)
                . ' (' . implode(', ', array_map($this->quote(...), array_keys($insert))) . ')'
                . ' VALUES (' . implode(', ', array_fill(0, count($insert), '?')) . "){$conflict} RETURNING {$keys}";
        }
        $stored = $this->write($sql, array_column(array_values($insert), 0), array_column(array_values($insert), 1))['rows'][0] ?? null;
        if (!is_array($stored)) {
            throw EditError::conflict('The record was not stored.');
        }

        return $this->read($name, array_map(static fn (mixed $part): string => (string) $part, array_values($stored)));
    }


    /**
     * Changes the given columns of one record and returns it as stored. Key columns cannot change.
     * When an object NPC's private or talk_while_carried metadata changes, publishes the content-free
     * object_npc.settings_changed wake hint so the game refreshes stored object NPC settings at once.
     *
     * @param list<string> $key
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function update(string $name, array $key, array $values, ?string $expectedRevision = null): array
    {
        if ($name === 'music-connector') {
            return $this->inProfileTransaction(function () use ($name, $key, $values, $expectedRevision): array {
                $this->requireWritable($name);
                [$whereSql, $keyParams, $keyTypes] = $this->keyCondition($name, $key);
                $locked = $this->db()->executeQuery(
                    'SELECT ' . $this->selectList($name) . ' FROM ' . $this->table($name) . $whereSql . ' FOR UPDATE',
                    $keyParams,
                    $keyTypes
                )->fetchAssociative();
                if (!is_array($locked)) {
                    throw EditError::notFound('No record has this key.', 'record_not_found');
                }
                $current = $this->toArray($name, $locked);
                if (array_key_exists('driver', $values) && $values['driver'] !== $current['driver']) {
                    throw EditError::invalid('A music preset keeps its service.');
                }
                $merged = $values + $current;
                MusicConnector::validate($merged);
                return $this->updateRecord($name, $key, $values, $expectedRevision);
            });
        }
        if (in_array($name, self::LIBRARY, true)) {
            return $this->changeLibraryRow($name, $key, $values, $expectedRevision);
        }

        if (in_array($name, ['profile', 'npc'], true) && array_key_exists('comment_chances', $values)) {
            return $this->changeCommentChances($name, $key, $values, $expectedRevision);
        }
        if ($name === 'npc' && array_intersect(['metadata', 'extended_data'], array_keys($values))) {
            // An import has no revision. Lock the document until its protected fields are restored.
            $watchObjectSettings = array_key_exists('metadata', $values);
            $objectSettingsChanged = false;
            $after = $this->inProfileTransaction(function () use ($name, $key, $values, $watchObjectSettings, &$objectSettingsChanged): array {
                $beforeSettings = null;
                if ($watchObjectSettings) {
                    [$whereSql, $keyParams, $keyTypes] = $this->keyCondition($name, $key);
                    $row = $this->db()->executeQuery(
                        'SELECT metadata::text AS metadata, (object_binding IS NOT NULL) AS is_object FROM ' . $this->table($name) . $whereSql . ' FOR UPDATE',
                        $keyParams,
                        $keyTypes
                    )->fetchAssociative();
                    if (is_array($row)) {
                        $beforeMeta = is_string($row['metadata'] ?? null) ? json_decode($row['metadata'], true) : null;
                        $beforeMeta = is_array($beforeMeta) ? $beforeMeta : [];
                        $isObject = in_array($row['is_object'] ?? false, [true, 't', 'true', 1, '1'], true)
                            || ($beforeMeta['object_npc'] ?? false) === true;
                        if ($isObject) {
                            $beforeSettings = NpcDao::objectSettingsOf($beforeMeta);
                        }
                    }
                }
                $updated = $this->updateRecord($name, $key, $values);
                if ($beforeSettings !== null) {
                    $afterMeta = is_object($updated['metadata'] ?? null)
                        ? (array) $updated['metadata']
                        : (is_array($updated['metadata'] ?? null) ? $updated['metadata'] : []);
                    $objectSettingsChanged = NpcDao::objectSettingsOf($afterMeta) !== $beforeSettings;
                }

                return $updated;
            });
            if ($objectSettingsChanged) {
                NotifyPublisher::publish('object_npc.settings_changed');
            }

            return $after;
        }
        if ($name === 'profile' && isset($values['metadata'])) {
            return $this->withConnectorLocks((array) $values['metadata'], fn () => $this->updateRecord($name, $key, $values, $expectedRevision));
        }
        return $this->updateRecord($name, $key, $values, $expectedRevision);
    }

    // recordedEdit already owns the NPC lock and must commit history and the edit together.
    private function inProfileTransaction(\Closure $work): mixed {
        $db = $this->db();
        $driver = $db->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            // The shared session manages BEGIN outside DBAL, so only PostgreSQL sees its transaction.
            return pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
                ? $work()
                : $driver->session()->withManagementTransaction($work);
        }
        return $db->isTransactionActive() ? $work() : $db->transactional($work);
    }

    // Only an explicit, versioned edit may override a saved opt-out. Keep unrelated JSON in PostgreSQL.
    private function changeCommentChances(string $name, array $key, array $values, ?string $revision): array {
        $this->requireWritable($name);
        [$where, $params, $types] = $this->keyCondition($name, $key);
        if ($name === 'npc') {
            $revision = $values['expected_revision'] ?? null;
            unset($values['expected_revision']);
        }
        if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
            throw EditError::invalid('Supply the current expected_revision.', 'invalid_revision');
        }
        $changes = $values['comment_chances'];
        if (count($values) !== 1 || !is_array($changes) || !$changes || array_diff(array_keys($changes), self::COMMENT_KEYS)) {
            throw EditError::invalid('Send only supported comment chances.', 'invalid_value');
        }

        // Empty PHP maps may have been stored as []. Never replace a nonempty list or scalar.
        $expression = "CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END";
        $where .= ' AND ' . self::PROFILE_REVISION . " = ? AND (metadata IS NULL OR metadata = '[]'::jsonb"
            . " OR jsonb_typeof(metadata) = 'object')";
        $percentages = [];
        foreach ($changes as $field => $value) {
            // Field names come exclusively from COMMENT_KEYS. Extended data takes precedence.
            if ($name === 'npc') {
                $where .= " AND NOT COALESCE(jsonb_exists(extended_data, '{$field}'), false)";
            }
            if ($value === ['clear' => true]) {
                $expression = "({$expression} - '{$field}'::text)";
            } elseif (is_int($value) && $value >= 0 && $value <= 100) {
                $expression = "jsonb_set({$expression}, ARRAY['{$field}'], to_jsonb(?::integer))";
                $percentages[] = $value;
            } else {
                throw EditError::invalid('Use a whole percentage from 0 to 100 or clear.', 'invalid_value');
            }
        }
        return $this->inProfileTransaction(function () use (
            $name, $key, $expression, $where, $params, $types, $revision, $percentages
        ): array {
            $sql = 'UPDATE ' . $this->table($name) . " SET metadata = {$expression}{$where}";
            $bindings = [...array_fill(0, count($percentages), 'integer'), ...$types, 'text'];
            if ($this->write($sql, [...$percentages, ...$params, $revision], $bindings)['count'] !== 1) {
                throw EditError::conflict('Reload and check the row revision, metadata and overrides.', 'stale_revision');
            }
            return $this->read($name, $key);
        });
    }

    // Compare the visible JSON by value. Object order can change in a browser, but lists and scalar types matter.
    private static function sameChanceEcho(mixed $incoming, mixed $visible): bool {
        if (!is_object($visible) && !is_array($visible)) {
            return $incoming === $visible || (is_float($visible) && is_int($incoming) && (float) $incoming === $visible);
        }
        $list = is_array($visible) && array_is_list($visible);
        if ((!is_object($incoming) && !is_array($incoming)) || $list !== (is_array($incoming) && array_is_list($incoming))) {
            return false;
        }
        $fields = (array) $incoming;
        foreach ($visible as $key => $value) {
            if (!array_key_exists($key, $fields) || !self::sameChanceEcho($fields[$key], $value)) {
                return false;
            }
        }
        return count($fields) === count((array) $visible);
    }

    // Keep protected values from the locked row in PostgreSQL, including nulls and legacy JSON.
    private static function preserveProtectedFields(string $name, string $column, array|\stdClass|null $document, ?string $raw): string {
        // Inspect a field map without changing the JSON object bound to the update.
        $incoming = (array) $document;
        // Profile PATCH preserves JSON objects. NPC PATCH decodes them as associative arrays.
        $stored = $raw === null ? [] : (array) json_decode($raw, $name === 'npc', 512, JSON_THROW_ON_ERROR);
        $expression = '?';
        $fields = self::COMMENT_KEYS;
        if ($name === 'npc' && $column === 'extended_data') {
            // Diary copies were discarded before binding. Restore only keys present on the current NPC.
            $fields = array_merge($fields, self::DIARY_KEYS);
        }
        foreach ($fields as $field) {
            $exists = array_key_exists($field, $stored);
            if (array_key_exists($field, $incoming)) {
                // Accept the editor's off projection and older browser echoes. SQL restores the original JSON.
                $visible = self::redactSecrets($stored[$field] ?? null);
                $off = is_float($visible) && $incoming[$field] === 0;
                if (!$exists || (!$off && !self::sameChanceEcho($incoming[$field], $visible))) {
                    throw EditError::invalid('Edit comment chances separately.', 'invalid_value');
                }
            }
            if (!$exists) {
                continue;
            }
            if (is_array($document) && $incoming && array_is_list($incoming)) {
                throw EditError::invalid('Cannot preserve protected settings in a list.', 'invalid_value');
            }
            if ($expression === '?') {
                $expression = $incoming ? '?::jsonb' : "COALESCE(NULLIF(?::jsonb, '[]'::jsonb), '{}'::jsonb)";
            }
            $expression .= " || jsonb_build_object('{$field}', {$column}->'{$field}')";
        }
        return $expression;
    }

    // Apply the field changes after any required Library row lock has been acquired.
    private function updateRecord(string $name, array $key, array $values, ?string $expectedRevision = null): array
    {
        $this->requireWritable($name);
        [$whereSql, $keyParams, $keyTypes] = $this->keyCondition($name, $key);
        $set = $this->writeValues($name, $values, false);
        if ($set === []) {
            throw EditError::invalid('Send at least one column to change.', 'empty_change');
        }
        if ($name === 'profile') {
            if ($expectedRevision === null || !preg_match('/^[a-f0-9]{64}$/D', $expectedRevision)) {
                throw EditError::invalid('Supply the current expected_revision.', 'invalid_revision');
            }
            // Use the same predicate for secret restoration and the final UPDATE.
            $whereSql .= ' AND ' . self::PROFILE_REVISION . ' = ?';
            $keyParams[] = $expectedRevision;
            $keyTypes[] = 'text';
        }
        if (in_array($name, self::LIBRARY, true)) {
            $set['origin'] = ['manual', 'text'];
        }
        $expressions = [];
        $jsonColumns = array_keys(array_filter($set, static fn (array $value): bool => $value[1] === 'json'));
        if ($jsonColumns !== []) {
            // The client saw "" for each stored secret; put the stored value back wherever it was left out or sent as "".
            $stored = $this->db()->executeQuery(
                'SELECT ' . implode(', ', array_map($this->quote(...), $jsonColumns)) . ' FROM ' . $this->table($name) . $whereSql
                    . ($name === 'npc' ? ' FOR UPDATE' : ''),
                $keyParams,
                $keyTypes
            )->fetchAssociative() ?: [];
            foreach ($jsonColumns as $columnName) {
                if (($name === 'profile' || $name === 'npc') && in_array($columnName, ['metadata', 'extended_data'], true)) {
                    if (!$stored && $name === 'profile') {
                        throw EditError::conflict('The profile changed. Reload before saving.', 'stale_revision');
                    }
                    $expressions[$columnName] = self::preserveProtectedFields($name, $columnName, $set[$columnName][0], $stored[$columnName] ?? null);
                }
                $set[$columnName][0] = self::restoreSecrets($this->db(), $set[$columnName][0], $stored[$columnName] ?? null);
            }
        }
        foreach (EntityCatalog::get($name)['touch'] ?? [] as $columnName) {
            $set[$columnName] = [new DateTimeImmutable(), $this->column($name, $columnName)['type']];
        }

        $assignments = implode(', ', array_map(fn (string $column): string => $this->quote($column) . ' = ' . ($expressions[$column] ?? '?'), array_keys($set)));
        $changed = $this->write(
            'UPDATE ' . $this->table($name) . " SET {$assignments}{$whereSql}",
            [...array_column(array_values($set), 0), ...$keyParams],
            [...array_column(array_values($set), 1), ...$keyTypes]
        )['count'];
        if ($changed === 0) {
            if (in_array($name, self::LIBRARY, true)) {
                throw EditError::conflict('The update could not be verified.', 'verification_failed');
            }
            if ($name === 'profile') {
                throw EditError::conflict('The profile changed. Reload before saving.', 'stale_revision');
            }
            throw EditError::notFound('No record has this key.', 'record_not_found');
        }

        return $this->read($name, $key);
    }

    /**
     * Deletes one record. A record other records still point at is refused (409) unless the database cascades.
     *
     * @param list<string> $key
     */
    public function delete(string $name, array $key, ?string $expectedRevision = null): void
    {
        if ($name === 'music-connector') {
            throw EditError::conflict('Music presets cannot be deleted. Turn music off in Global Settings instead.');
        }
        if (in_array($name, self::LIBRARY, true)) {
            $this->changeLibraryRow($name, $key, null, $expectedRevision);
            return;
        }

        if ($name === 'profile') {
            if (!preg_match('/^[a-f0-9]{64}$/D', $expectedRevision ?? '')) {
                throw EditError::invalid('Supply the current expected_revision.', 'invalid_revision');
            }
            [, $params] = $this->keyCondition($name, $key);
            $this->inProfileTransaction(function () use ($name, $key, $params, $expectedRevision): void {
                $db = $this->db();
                // Take DELETE's table lock before the row lock to avoid a lock upgrade against ProfileDefaults.
                $db->executeStatement('LOCK TABLE core_profiles IN ROW EXCLUSIVE MODE');
                $profile = $db->fetchAssociative(
                    'SELECT default_npc, default_narrator, ' . self::PROFILE_REVISION . ' AS revision
                     FROM core_profiles WHERE id = ? FOR UPDATE',
                    $params
                );
                if (!$profile || $profile['revision'] !== $expectedRevision) {
                    throw EditError::conflict('The profile changed. Reload before deleting.', 'stale_revision');
                }
                $guard = EntityCatalog::get($name)['undeletable_when'];
                foreach ($guard['columns'] as $column => $value) {
                    if ($profile[$column] === $value) {
                        throw EditError::conflict($guard['message'], $guard['code']);
                    }
                }

                // Foreign key writers take KEY SHARE. A fresh statement sees assignments committed while we waited.
                // Never let ON DELETE SET NULL clear an NPC assignment, even for a locked NPC.
                if ($db->fetchOne('SELECT 1 FROM core_npc WHERE profile_id = ? LIMIT 1', $params) !== false) {
                    throw EditError::conflict('Reassign NPCs using this profile before deleting it.', 'reference');
                }
                if ($db->fetchOne('SELECT 1 FROM core_npc_profile_rule WHERE profile = ? LIMIT 1', $params) !== false) {
                    throw EditError::conflict('Change or remove rules using this profile before deleting it.', 'reference');
                }
                if ($this->narratorUsesProfile((int) $params[0])) {
                    throw EditError::conflict('This profile is in use. Reassign it before deleting.', 'reference');
                }
                $this->deleteRecord($name, $key);
            });
            return;
        }

        if (in_array($name, ['chat-mode', 'itt-connector'], true)) {
            [, $params] = $this->keyCondition($name, $key);
            $this->inProfileTransaction(function () use ($name, $key, $params): void {
                // Serialize deletes with profile saves before checking the committed references.
                $db = $this->db();
                $mode = $name === 'chat-mode';
                $value = $db->fetchOne($mode
                    ? 'SELECT mode_key FROM core_chat_mode WHERE id = ? FOR UPDATE'
                    : 'SELECT id FROM core_itt_connector WHERE id = ? FOR UPDATE', $params);
                if ($value === false) {
                    throw EditError::notFound('No record has this key.', 'record_not_found');
                }
                $used = $mode
                    ? $db->fetchOne('SELECT 1 FROM core_profiles WHERE jsonb_exists(metadata, ?) LIMIT 1',
                        ['CHAT_MODE_CONNECTOR_' . $value])
                    : $db->fetchOne("SELECT 1 FROM core_profiles WHERE metadata->>'PROFILE_ITT_ID' = ? LIMIT 1",
                        [(string) $value]);
                if ($used !== false) {
                    throw EditError::conflict('Clear the profile override before deleting.', 'reference');
                }
                $this->deleteRecord($name, $key);
            });
            return;
        }

        if ($name === 'llm-connector') {
            [, $params] = $this->keyCondition($name, $key);
            $this->inProfileTransaction(function () use ($name, $key, $params): void {
                $db = $this->db();
                if ($db->fetchOne('SELECT id FROM core_llm_connector WHERE id = ? FOR UPDATE', $params) === false) {
                    throw EditError::notFound('No record has this key.', 'record_not_found');
                }
                // A separate READ COMMITTED statement sees profiles committed while the lock waited.
                if ($db->fetchOne(
                    "SELECT 1 FROM core_profiles p, LATERAL jsonb_each_text(
                        CASE WHEN jsonb_typeof(p.metadata) = 'object' THEN p.metadata ELSE '{}'::jsonb END
                    ) entry WHERE starts_with(entry.key, 'CHAT_MODE_CONNECTOR_') AND entry.value = ? LIMIT 1",
                    [(string) $params[0]]
                ) !== false) {
                    throw EditError::conflict('A profile uses this chat connector.', 'reference');
                }
                $rows = $db->iterateAssociative(
                    "SELECT metadata->'LLM_FALLBACK_2_ID' AS second, metadata->'LLM_FALLBACK_3_ID' AS third
                     FROM core_profiles WHERE metadata->'LLM_FALLBACK_2_ID' IS NOT NULL
                        OR metadata->'LLM_FALLBACK_3_ID' IS NOT NULL"
                );
                foreach ($rows as $row) {
                    if (self::fallbackId(json_decode($row['second'] ?? 'null')) === $params[0]
                        || self::fallbackId(json_decode($row['third'] ?? 'null')) === $params[0]) {
                        throw EditError::conflict('A profile uses this backup connector.', 'reference');
                    }
                }
                $this->deleteRecord($name, $key);
            });
            return;
        }

        $this->deleteRecord($name, $key);
    }

    // Accept integer JSON numbers and text IDs, including padded values. Empty and zero mean no backup.
    private static function fallbackId(mixed $value): ?int
    {
        if (!is_scalar($value) || !preg_match('/^\+?0*([1-9]\d*)(?:\.0+)?$/D', trim((string) $value), $match)) {
            return null;
        }

        return filter_var($match[1], FILTER_VALIDATE_INT) ?: null;
    }

    // Metadata has no foreign keys. Hold the same row locks as a foreign key until the profile is stored.
    private function withConnectorLocks(array $metadata, \Closure $save): array
    {
        $ids = [];
        foreach (['LLM_FALLBACK_2_ID', 'LLM_FALLBACK_3_ID'] as $key) {
            $value = $metadata[$key] ?? null;
            if (is_numeric($value) && $value > self::INTEGER_RANGES['integer'][1]) {
                throw EditError::invalid('Backup connector ID is out of range.', 'invalid_value');
            }
            $id = self::fallbackId($value);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }
        $modes = [];
        $vision = null;
        foreach ($metadata as $field => $value) {
            if ($field === 'PROFILE_ITT_ID') {
                $vision = self::importId($value);
            } elseif (str_starts_with((string) $field, 'CHAT_MODE_CONNECTOR_')) {
                $key = substr($field, strlen('CHAT_MODE_CONNECTOR_'));
                if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) || count($modes) >= 8) {
                    throw EditError::invalid('Invalid profile chat mode.', 'invalid_value');
                }
                $modes[] = $key;
                $id = self::importId($value);
                $ids[$id] = $id;
            }
        }
        if (!$ids && $vision === null) {
            return $save();
        }
        sort($ids);

        return $this->inProfileTransaction(function () use ($ids, $modes, $vision, $save): array {
            foreach ($modes as $key) {
                if ($this->db()->fetchOne('SELECT id FROM core_chat_mode WHERE mode_key = ? FOR KEY SHARE', [$key]) === false) {
                    throw EditError::conflict('A profile chat mode no longer exists.', 'reference');
                }
            }
            if ($vision !== null && $this->db()->fetchOne(
                'SELECT id FROM core_itt_connector WHERE id = ? FOR KEY SHARE', [$vision]
            ) === false) {
                throw EditError::conflict('The vision connector no longer exists.', 'reference');
            }
            foreach ($ids as $id) {
                if ($this->db()->fetchOne('SELECT id FROM core_llm_connector WHERE id = ? FOR KEY SHARE', [$id]) === false) {
                    throw EditError::conflict('A profile connector no longer exists.', 'reference');
                }
            }

            return $save();
        });
    }

    // Check usable assignments on the deleting session after the profile lock. History alone does not block deletion.
    private function narratorUsesProfile(int $profileId): bool
    {
        $db = $this->db();
        // Match Narrator::getProfileId even for legacy text without casting arbitrary settings in SQL.
        $saved = $db->fetchOne(
            "SELECT config_value FROM core_config_setting WHERE scope = 'narrator' AND config_key = 'profile_id'"
        );
        if ($saved !== false && $saved !== null && intval($saved) === $profileId) {
            return true;
        }

        // A selected revision survives retirement. Live peers can switch at their applied revision.
        // An update may still be accepted after a newer library edit, but only on its target head.
        return $db->fetchOne(
            "SELECT 1 FROM core_narrator_definition_revision r
             JOIN core_narrator_definition d USING (definition_id)
             WHERE r.profile_id = ? AND d.retired_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM core_narrator_definition_revision newer
                               WHERE newer.definition_id = r.definition_id AND newer.revision_id > r.revision_id)
             UNION ALL
             SELECT 1 FROM core_narrator_definition_revision r
             JOIN core_narrator_definition d USING (definition_id)
             JOIN core_narrator_state s ON s.applied_revisions ->> r.definition_id = r.revision_id::text
             JOIN core_narrator_lane_head h USING (state_id, playthrough_id)
             WHERE r.profile_id = ? AND NOT h.superseded
               AND (d.retired_at IS NULL OR s.selected_definition_id = r.definition_id)
             UNION ALL
             SELECT 1 FROM core_narrator_offer o
             JOIN core_narrator_definition_revision r USING (definition_id, revision_id)
             JOIN core_narrator_definition d USING (definition_id)
             JOIN core_narrator_lane_head h ON h.playthrough_id = o.playthrough_id AND h.state_id = o.target_state_id
             JOIN core_narrator_state s ON s.state_id = h.state_id AND s.playthrough_id = h.playthrough_id
             JOIN core_narrator_definition_revision applied
               ON applied.definition_id = o.definition_id
              AND applied.revision_id::text = s.applied_revisions ->> o.definition_id
             WHERE r.profile_id = ? AND NOT h.superseded AND d.retired_at IS NULL
               AND NOT o.switch_selection AND o.state = 'pending' AND o.revision_id > applied.revision_id
               AND o.created_at > statement_timestamp() - ? * INTERVAL '1 minute'
             LIMIT 1",
            [$profileId, $profileId, $profileId, \Synth\Core\DbManager\Dao\NarratorOfferDao::LIFETIME_MINUTES]
        ) !== false;
    }

    // Delete by exact key after the caller checks the Library revision.
    private function deleteRecord(string $name, array $key): void
    {
        $this->requireWritable($name);
        [$whereSql, $params, $types] = $this->keyCondition($name, $key);
        $guard = EntityCatalog::get($name)['undeletable_when'] ?? null;
        $guardSql = '';
        foreach ($guard['columns'] ?? [] as $columnName => $value) {
            // Checked in the statement, so a record that becomes protected while this runs is not deleted.
            $guardSql .= ' AND ' . $this->quote($this->column($name, $columnName)['column']) . ' IS DISTINCT FROM ?';
            $params[] = $value;
            $types[] = 'text';
        }
        $deleted = $this->write('DELETE FROM ' . $this->table($name) . $whereSql . $guardSql, $params, $types)['count'];
        if ($deleted === 0) {
            if (in_array($name, self::LIBRARY, true)) {
                throw EditError::conflict('Deletion could not be verified.', 'verification_failed');
            }
            if ($guard !== null) {
                [$whereSql, $params, $types] = $this->keyCondition($name, $key);
                $exists = $this->db()->executeQuery('SELECT 1 FROM ' . $this->table($name) . $whereSql, $params, $types)->fetchOne() !== false;
                if ($exists) {
                    throw EditError::conflict($guard['message'], $guard['code']);
                }
            }
            throw EditError::notFound('No record has this key.', 'record_not_found');
        }
    }

    /**
     * Returns the key column names of an entity, in mapping order.
     *
     * @return list<string>
     */
    public function keyColumns(string $name): array
    {
        $metadata = $this->metadataFor($name);

        return array_map(
            static fn (string $field): string => $metadata->getColumnName($field),
            $metadata->getIdentifierFieldNames()
        );
    }

    // ---- columns and mapping

    /**
     * Returns the mapping of an entity, read from the attributes of its class without a database.
     *
     * @return ClassMetadata<object>
     */
    private function metadataFor(string $name): ClassMetadata
    {
        $class = EntityCatalog::get($name)['class'];
        if (!isset(self::$metadata[$class])) {
            $metadata = new ClassMetadata($class);
            $metadata->initializeReflection(new RuntimeReflectionService());
            (new AttributeDriver([dirname(__DIR__, 2) . '/entities/base']))->loadMetadataForClass($class, $metadata);
            self::$metadata[$class] = $metadata;
        }

        return self::$metadata[$class];
    }

    /**
     * Returns every mapped column of an entity: column name, type, whether it may be null and whether it is a key.
     *
     * @return list<array{column: string, type: string, nullable: bool, key: bool}>
     */
    private function columns(string $name): array
    {
        $metadata = $this->metadataFor($name);
        $keys = $metadata->getIdentifierFieldNames();
        $columns = [];
        foreach ($metadata->getFieldNames() as $field) {
            $mapping = $metadata->getFieldMapping($field);
            $columns[] = [
                'column' => $metadata->getColumnName($field),
                'type' => (string) $mapping->type,
                'nullable' => (bool) ($mapping->nullable ?? false),
                'key' => in_array($field, $keys, true),
            ];
        }

        return $columns;
    }

    /**
     * Returns one mapped column by its database name.
     *
     * @return array{column: string, type: string, nullable: bool, key: bool}
     * @throws EditError When the entity has no such column.
     */
    private function column(string $name, string $columnName): array
    {
        foreach ($this->columns($name) as $column) {
            if ($column['column'] === $columnName) {
                return $column;
            }
        }

        throw EditError::invalid('Unknown column ' . self::safeName($columnName) . '.', 'unknown_column');
    }

    /**
     * Returns a column that may be returned, searched, filtered or ordered on.
     *
     * @return array{column: string, type: string, nullable: bool, key: bool}
     */
    private function readableColumn(string $name, string $columnName): array
    {
        if ($this->isWriteOnly($name, $columnName)) {
            throw EditError::invalid('Unknown column ' . self::safeName($columnName) . '.', 'unknown_column');
        }

        return $this->column($name, $columnName);
    }

    private function isWriteOnly(string $name, string $columnName): bool
    {
        return in_array($columnName, EntityCatalog::get($name)['write_only'] ?? [], true);
    }

    /**
     * Returns why a client may not write a column, or null when it may.
     */
    private function writeRefusal(string $name, array $column, bool $creating): ?string
    {
        $settings = EntityCatalog::get($name);
        if (in_array($column['column'], $settings['generated'] ?? [], true)) {
            return 'is filled in by the database';
        }
        if (in_array($column['column'], $settings['server_set'] ?? [], true)
            || in_array($column['column'], $settings['touch'] ?? [], true)) {
            return 'is set by the server';
        }
        if (!$creating && $column['key']) {
            return 'is part of the key and cannot change';
        }

        return null;
    }

    /**
     * Checks and converts a write body into column => [value, type], refusing unknown or protected columns.
     *
     * @param array<string, mixed> $values
     * @return array<string, array{0: mixed, 1: string}>
     */
    private function writeValues(string $name, array $values, bool $creating): array
    {
        if ($values !== [] && array_is_list($values)) {
            throw EditError::invalid('The request body must be a JSON object of column => value.', 'bad_body');
        }
        $converted = [];
        foreach ($values as $columnName => $value) {
            $column = $this->column($name, (string) $columnName);
            $refusal = $this->writeRefusal($name, $column, $creating);
            if ($refusal !== null) {
                throw EditError::invalid('Column ' . $column['column'] . ' ' . $refusal . '.', 'not_writable');
            }
            if ($creating && in_array($name, ['npc', 'profile'], true) && in_array($columnName, ['metadata', 'extended_data'], true)
                && is_array($value)) {
                // Missing keys inherit. A new profile can carry a saved zero, but never a PATCH clear instruction.
                foreach (array_intersect(self::COMMENT_KEYS, array_keys($value)) as $field) {
                    if ($name !== 'profile' || $columnName !== 'metadata') {
                        throw EditError::invalid('Edit comment chances after creation.', 'invalid_value');
                    }
                    if (!is_int($value[$field]) || $value[$field] < 0 || $value[$field] > 100) {
                        throw EditError::invalid('Use a whole percentage from 0 to 100.', 'invalid_value');
                    }
                }
            }
            if ($name === 'npc' && $columnName === 'extended_data' && (is_array($value) || $value instanceof \stdClass)) {
                // Old imports and snapshots carry stale overrides. A new NPC always inherits both.
                $data = (array) $value;
                if (array_intersect(self::DIARY_KEYS, array_keys($data))) {
                    $value = (object) array_diff_key($data, array_flip(self::DIARY_KEYS));
                }
            }
            $converted[$column['column']] = [$this->convertInput($column, $value), $column['type']];
        }

        return $converted;
    }

    // ---- keys, order and paging

    /**
     * Builds " WHERE k1 = ? AND k2 = ?" for a key given as one text per key column, converted to each column's type.
     *
     * @param list<string> $key
     * @return array{0: string, 1: list<mixed>, 2: list<string>}
     */
    private function keyCondition(string $name, array $key): array
    {
        $keyColumns = $this->keyColumns($name);
        if (count($key) !== count($keyColumns)) {
            throw EditError::invalid(
                'This entity\'s key has ' . count($keyColumns) . ' part(s): ' . implode(', ', $keyColumns) . '.',
                'invalid_key'
            );
        }
        $conditions = [];
        $params = [];
        $types = [];
        foreach (array_values($key) as $index => $part) {
            $column = $this->column($name, $keyColumns[$index]);
            $conditions[] = $this->quote($column['column']) . ' = ?';
            $params[] = $this->convertKeyText($column, $part);
            $types[] = $column['type'];
        }

        return [' WHERE ' . implode(' AND ', $conditions), $params, $types];
    }

    /**
     * Converts one key part to its column's type, refusing anything that could not be a stored key.
     *
     * @param array{column: string, type: string, nullable: bool, key: bool} $column
     */
    private function convertKeyText(array $column, mixed $text): mixed
    {
        if (!is_string($text) || $text === '' || strlen($text) > self::MAX_KEY_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
            throw EditError::invalid('Key part ' . $column['column'] . ' is not valid.', 'invalid_key');
        }
        try {
            return $this->convertQueryText($column, $text);
        } catch (EditError) {
            throw EditError::invalid('Key part ' . $column['column'] . ' is not valid.', 'invalid_key');
        }
    }

    /**
     * Reads "column" or "-column" into column => direction, followed by the key columns for a stable order.
     *
     * @return array<string, 'ASC'|'DESC'>
     */
    private function readOrder(string $name, mixed $order): array
    {
        $sort = [];
        if ($order !== null && $order !== '') {
            if (!is_string($order)) {
                throw EditError::invalid('order must be a column name, with a leading - for descending order.');
            }
            $column = $this->readableColumn($name, ltrim($order, '-'));
            if ($column['type'] === 'json') {
                throw EditError::invalid('JSON columns cannot be ordered on.', 'unorderable');
            }
            $sort[$column['column']] = str_starts_with($order, '-') ? 'DESC' : 'ASC';
        }
        foreach ($this->keyColumns($name) as $keyColumn) {
            $sort[$keyColumn] ??= 'ASC';
        }

        return $sort;
    }

    /**
     * Reads a non-negative whole number from the query, or returns the default when it is absent.
     *
     * @param array<string, mixed> $query
     */
    private function readPageNumber(array $query, string $option, int $default): int
    {
        if (!isset($query[$option]) || $query[$option] === '') {
            return $default;
        }
        $value = $query[$option];
        if ((!is_string($value) && !is_int($value)) || preg_match('/\A[0-9]{1,9}\z/', (string) $value) !== 1) {
            throw EditError::invalid("{$option} must be a whole number.");
        }

        return (int) $value;
    }

    // ---- values

    /**
     * Converts a JSON value to the PHP value DBAL binds for the column's type.
     *
     * @param array{column: string, type: string, nullable: bool, key: bool} $column
     */
    private function convertInput(array $column, mixed $value): mixed
    {
        $name = $column['column'];
        $type = $column['type'];
        if ($value === null) {
            if (!$column['nullable']) {
                throw EditError::invalid("Column {$name} cannot be empty.", 'invalid_value');
            }

            return null;
        }
        if (isset(self::INTEGER_RANGES[$type])) {
            if (is_string($value) && preg_match('/\A-?[0-9]{1,19}\z/', $value) === 1 && filter_var($value, FILTER_VALIDATE_INT) !== false) {
                $value = (int) $value;
            }
            [$min, $max] = self::INTEGER_RANGES[$type];
            if (!is_int($value) || $value < $min || $value > $max) {
                throw EditError::invalid("Column {$name} takes a whole number from {$min} to {$max}.", 'invalid_value');
            }

            return $value;
        }
        if ($type === 'decimal' || $type === 'float') {
            $numeric = (is_int($value) || (is_float($value) && is_finite($value)))
                || (is_string($value) && preg_match('/\A-?[0-9]{1,30}(\.[0-9]{1,30})?\z/', $value) === 1);
            if (!$numeric) {
                throw EditError::invalid("Column {$name} takes a number.", 'invalid_value');
            }

            return $type === 'float' ? (float) $value : (string) $value;
        }
        if ($type === 'boolean') {
            if (!is_bool($value)) {
                throw EditError::invalid("Column {$name} takes true or false.", 'invalid_value');
            }

            return $value;
        }
        if ($type === 'json') {
            if (!is_array($value) && !$value instanceof \stdClass) {
                throw EditError::invalid("Column {$name} takes a JSON object or array.", 'invalid_value');
            }

            return $value;
        }
        if ($type === 'guid') {
            if (!is_string($value) || preg_match(self::UUID_PATTERN, strtolower($value)) !== 1) {
                throw EditError::invalid("Column {$name} takes a UUID.", 'invalid_value');
            }

            return strtolower($value);
        }
        if (in_array($type, self::DATETIME_TYPES, true) || in_array($type, self::DATE_TYPES, true)) {
            return $this->parseDate($column, $value);
        }
        if (!is_string($value)) {
            throw EditError::invalid("Column {$name} takes text.", 'invalid_value');
        }
        if (str_contains($value, "\0")) {
            throw EditError::invalid("Column {$name} cannot hold a NUL character.", 'invalid_value');
        }

        return $value;
    }

    /**
     * Converts the text of a filter or key to the column's type.
     *
     * @param array{column: string, type: string, nullable: bool, key: bool} $column
     */
    private function convertQueryText(array $column, string $text): mixed
    {
        $type = $column['type'];
        if (isset(self::INTEGER_RANGES[$type]) || $type === 'decimal' || $type === 'float' || $type === 'guid'
            || in_array($type, self::DATETIME_TYPES, true) || in_array($type, self::DATE_TYPES, true)) {
            return $this->convertInput(['nullable' => false] + $column, $text);
        }
        if ($type === 'boolean') {
            return match (strtolower($text)) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw EditError::invalid('Column ' . $column['column'] . ' takes true or false.', 'invalid_value'),
            };
        }
        if (str_contains($text, "\0")) {
            throw EditError::invalid('Column ' . $column['column'] . ' cannot hold a NUL character.', 'invalid_value');
        }

        return $text;
    }

    /**
     * Parses ISO 8601 text into the date object the column's type binds.
     *
     * @param array{column: string, type: string, nullable: bool, key: bool} $column
     */
    private function parseDate(array $column, mixed $value): DateTimeInterface
    {
        if (!is_string($value) || strlen($value) > 64
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}([T ][0-9:.]+(Z|[+-][0-9:]+)?)?\z/', $value) !== 1) {
            throw EditError::invalid('Column ' . $column['column'] . ' takes an ISO 8601 date and time.', 'invalid_value');
        }
        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception) {
            throw EditError::invalid('Column ' . $column['column'] . ' takes an ISO 8601 date and time.', 'invalid_value');
        }

        return in_array($column['type'], ['datetime', 'datetimetz', 'date'], true) ? DateTime::createFromImmutable($date) : $date;
    }

    /**
     * Converts a database row into the array the API returns, leaving out write-only columns.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function toArray(string $name, array $row): array
    {
        $platform = $this->platform();
        $record = [];
        if (isset($row['biography_alias'])) {
            $record['biography_alias'] = $row['biography_alias'];
        }
        foreach ($this->columns($name) as $column) {
            if ($this->isWriteOnly($name, $column['column'])) {
                continue;
            }
            $raw = $row[$column['column']] ?? null;
            if ($column['type'] === 'json' && is_string($raw)) {
                // Decoded as objects so an empty object stays {} in the answer instead of becoming [].
                $value = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
                if (is_object($value) && in_array($name, ['profile', 'npc'], true)
                    && in_array($column['column'], ['metadata', 'extended_data'], true)) {
                    // Diary switches reject floats. Keep 1.0 off when JSON or a browser would turn it into integer 1.
                    if ($name === 'profile' && $column['column'] === 'metadata') {
                        foreach (['AUTO_DIARY_ENABLED', 'AUTO_DIARY_WAIT_ENABLED'] as $field) {
                            if (($value->{$field} ?? null) === 1.0) {
                                $value->{$field} = false;
                            }
                        }
                    }
                    // EventCommentChance treats floats as off. Project that before a copy can turn 37.0 into 37.
                    foreach (self::COMMENT_KEYS as $field) {
                        if (is_float($value->{$field} ?? null)) {
                            $value->{$field} = 0;
                        }
                    }
                }
                $record[$column['column']] = self::redactSecrets($value);
                continue;
            }
            $value = Type::getType($column['type'])->convertToPHPValue($raw, $platform);
            if ($value instanceof DateTimeInterface) {
                $value = in_array($column['type'], self::DATE_TYPES, true) ? $value->format('Y-m-d') : $value->format('Y-m-d\TH:i:s.uP');
            }
            $record[$column['column']] = $value;
        }

        if ($name === 'npc-profile-rule' && array_key_exists('match_mods', $row)) {
            $mods = json_decode($row['match_mods'] ?? 'null', false, 8, JSON_THROW_ON_ERROR);
            // Omit unsupported arrays rather than representing a restriction as unrestricted.
            if ($mods === null || (is_array($mods) && !array_filter($mods, static fn ($mod) => !is_string($mod)))) {
                $record['match_mods'] = $mods;
            }
        }
        if ($name === 'profile' || $name === 'npc' || $name === 'npc-biography-template-custom') {
            $record['revision'] = $row['revision'];
        }
        if ($name === 'npc') {
            $metaObj = is_object($record['metadata'] ?? null) ? $record['metadata'] : null;
            $isItemNpc = array_key_exists('is_item_npc', $row)
                ? in_array($row['is_item_npc'], [true, 't', 1, '1'], true)
                : (($row['object_binding'] ?? null) !== null || ($metaObj?->object_npc ?? false) === true);
            $privateObject = array_key_exists('private_object', $row)
                ? in_array($row['private_object'], [true, 't', 1, '1'], true)
                : ($isItemNpc && ($metaObj?->private ?? false) === true);
            $record['is_item_npc'] = $isItemNpc;
            $record['private_object'] = $privateObject;
        }
        if ($name === 'npc-biography-template-custom') {
            $record['origin'] = $row['origin'];
        }
        if ($name === 'item-description-custom' || $name === 'item-description') {
            $record['origin'] = $row['origin'];
            $record['revision'] = $row['revision'] ?? null;
        }
        if ($name === 'music-connector') {
            $record['service'] = MusicConnector::SERVICES[$record['driver']] ?? $record['driver'];
            $record['key_status'] = MusicProvider::keyStatus($record);
        }

        return $record;
    }

    /**
     * Replaces the value under every secret-named key of decoded JSON, at any depth, with "" (null stays null).
     */
    private static function redactSecrets(mixed $value): mixed
    {
        if (!is_array($value) && !is_object($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $item = is_string($key) && preg_match(self::SECRET_KEY, $key) === 1 && $item !== null ? '' : self::redactSecrets($item);
            if (is_object($value)) {
                $value->{$key} = $item;
            } else {
                $value[$key] = $item;
            }
        }

        return $value;
    }

    // Keep masked objects intact, including {} and objects with only numeric keys. PHP can silently
    // round PostgreSQL numbers, so verify the original document before reusing any decoded secret.
    public static function restoreSecrets(Connection $db, array|\stdClass|null $new, ?string $raw): array|\stdClass|null
    {
        if ($raw === null) {
            return $new;
        }
        $stored = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        $kept = false;
        $result = self::keepSecrets($new, $stored, $kept);
        if ($kept) {
            $encoded = json_encode($stored);
            if ($encoded === false || (int) $db->fetchOne('SELECT (?::jsonb = ?::jsonb)::int', [$raw, $encoded]) !== 1) {
                throw EditError::invalid('Cannot safely preserve masked data.', 'invalid_value');
            }
        }

        return $result;
    }

    // Compare object members independently of key order. Omitted, blank and explicit secret fields
    // have no bearing on identity. Only non-empty stored values need protection.
    private static function publicContent(mixed $value, bool &$hasSecret = false): mixed
    {
        $object = is_object($value);
        if ($object) {
            $value = (array) $value;
        }
        // A browser serializes 1.0 as 1. Never coerce strings or booleans to numbers.
        if (is_float($value) && abs($value) < PHP_INT_MAX && (float) (int) $value === $value) {
            return (int) $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $list = !$object && array_is_list($value);
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
                $hasSecret = $hasSecret || ($item !== null && $item !== '');
                unset($value[$key]);
            } else {
                $value[$key] = self::publicContent($item, $hasSecret);
            }
        }
        if (!$list) {
            ksort($value, SORT_STRING);
            // Keep numeric object keys distinct from list offsets after removing secret fields.
            return ['object', $value];
        }

        return $value === [] ? [] : ['list', $value];
    }

    /**
     * Returns the new JSON value with each stored secret kept where the new value leaves its key out or sends "".
     * Secrets are matched by key at the same path; null in the new value clears one.
     *
     * @param bool $kept Whether the result reuses any stored value.
     */
    public static function keepSecrets(mixed $new, mixed $stored, bool &$kept = false): mixed
    {
        if (is_array($stored) && array_is_list($stored)) {
            // Generic JSON has no declared item ID. Require unchanged public content in the same order
            // and a unique match for each protected item, even when a list sits inside another list.
            $protected = [];
            $matches = [];
            $content = [];
            foreach ($stored as $index => $item) {
                $hasSecret = false;
                $content[$index] = self::publicContent($item, $hasSecret);
                $identity = serialize($content[$index]);
                $matches[$identity] = ($matches[$identity] ?? 0) + 1;
                if ($hasSecret) {
                    $protected[$index] = $identity;
                }
            }
            if ($protected === []) {
                return $new;
            }
            if (!is_array($new) || !array_is_list($new) || array_map(self::publicContent(...), $new) !== $content) {
                throw EditError::invalid('Keep list entries unchanged when editing masked data.', 'invalid_value');
            }
            unset($content);
            foreach ($protected as $index => $identity) {
                if ($matches[$identity] !== 1) {
                    throw EditError::invalid('Cannot distinguish list entries with masked data.', 'invalid_value');
                }
                $new[$index] = self::keepSecrets($new[$index], $stored[$index], $kept);
            }

            return $new;
        }
        // Associative input decoding can turn a numeric-key object into a list even outside a parent list.
        if (is_object($stored) && is_array($new) && $new !== [] && array_is_list($new)) {
            $protected = false;
            self::publicContent($stored, $protected);
            if ($protected) {
                throw EditError::invalid('Keep objects with masked data intact.', 'invalid_value');
            }
        }
        // Restore masked members by key without converting numeric-key objects to lists.
        $object = $new instanceof \stdClass;
        if ((!is_object($stored) && !is_array($stored))
            || (!$object && (!is_array($new) || ($new !== [] && array_is_list($new))))) {
            return $new;
        }
        $new = (array) $new;
        foreach ($stored as $key => $old) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
                if ((!array_key_exists($key, $new) || $new[$key] === '') && $old !== null && $old !== '') {
                    $kept = true;
                    $new[$key] = $old;
                }
            } elseif (array_key_exists($key, $new)) {
                $new[$key] = self::keepSecrets($new[$key], $old, $kept);
            }
        }

        return $object ? (object) $new : $new;
    }

    // ---- description

    /**
     * Describes one column for a UI: its types, whether it can be written on create or update, and what it points at.
     *
     * @param array{column: string, type: string, nullable: bool, key: bool} $column
     * @return array<string, mixed>
     */
    private function describeField(string $name, array $column): array
    {
        $settings = EntityCatalog::get($name);
        $writable = $settings['writable'];
        $field = [
            'name' => $column['column'],
            'type' => $this->jsonTypeOf($column['type']),
            'db_type' => $column['type'],
            'nullable' => $column['nullable'],
            'key' => $column['key'],
            'generated' => in_array($column['column'], $settings['generated'] ?? [], true),
            'writable_on_create' => $writable && $this->writeRefusal($name, $column, true) === null,
            'writable_on_update' => $writable && $this->writeRefusal($name, $column, false) === null,
            'write_only' => $this->isWriteOnly($name, $column['column']),
            'server_set' => in_array($column['column'], [...($settings['server_set'] ?? []), ...($settings['touch'] ?? [])], true),
        ];
        if (isset($settings['references'][$column['column']])) {
            $field['references'] = $settings['references'][$column['column']];
        }

        return $field;
    }

    /**
     * Builds the JSON Schema (draft 2020-12) of a record as a client sends it on create.
     *
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function buildJsonSchema(string $name, array $fields): array
    {
        $properties = [];
        $required = [];
        foreach ($fields as $field) {
            if ($field['write_only'] === false && !$field['writable_on_create'] && !$field['writable_on_update']) {
                $property = ['readOnly' => true];
            } else {
                $property = [];
            }
            $type = $field['type'];
            $property['type'] = $field['nullable'] ? [...(array) $type, 'null'] : $type;
            if ($field['db_type'] === 'guid') {
                $property['format'] = 'uuid';
            } elseif (in_array($field['db_type'], self::DATETIME_TYPES, true)) {
                $property['format'] = 'date-time';
            }
            if ($field['write_only']) {
                $property['writeOnly'] = true;
            }
            $properties[$field['name']] = $property;
            if ($field['key'] && $field['writable_on_create']) {
                $required[] = $field['name'];
            }
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => EntityCatalog::get($name)['label'],
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * Returns the JSON type (or types) a column's values take.
     *
     * @return string|list<string>
     */
    private function jsonTypeOf(string $type): string|array
    {
        return match (true) {
            isset(self::INTEGER_RANGES[$type]) => 'integer',
            $type === 'float' => 'number',
            $type === 'decimal' => ['number', 'string'],
            $type === 'boolean' => 'boolean',
            $type === 'json' => ['object', 'array'],
            default => 'string',
        };
    }

    // ---- SQL helpers

    /**
     * Runs one write statement ("?" placeholders) on the session's native connection and returns its rows and count.
     *
     * The statement goes straight to PostgreSQL so its SQLSTATE is known and a refused value is never written to the
     * server log: duplicate key and missing reference answer 409, a missing required value or a value the table refuses
     * answers 400 with a fixed message. Any other failure throws a RuntimeException without the database's text.
     *
     * @param list<mixed> $params
     * @param list<string> $types
     * @return array{rows: list<array<string, mixed>>, count: int}
     */
    private function write(string $sql, array $params, array $types): array
    {
        $platform = $this->platform();
        $values = [];
        foreach ($params as $index => $value) {
            $stored = Type::getType($types[$index])->convertToDatabaseValue($value, $platform);
            $values[] = match (true) {
                $stored === null => null,
                is_bool($stored) => $stored ? 't' : 'f',
                default => (string) $stored,
            };
        }
        $number = 0;
        $sql = (string) preg_replace_callback('/\?/', static function () use (&$number): string {
            return '$' . ++$number;
        }, $sql);

        $native = $this->db()->getNativeConnection();
        if (!$native instanceof PgSqlConnection || !pg_send_query_params($native, $sql, $values)) {
            throw new RuntimeException('The edit statement could not be sent.');
        }
        $result = pg_get_result($native);
        while (pg_get_result($native) !== false) {
            // A single statement yields one result; anything after it is drained so the session stays usable.
        }
        if ($result === false) {
            throw new RuntimeException('The edit statement returned no result.');
        }
        $state = (string) pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
        $status = pg_result_status($result);
        if ($status === PGSQL_COMMAND_OK || $status === PGSQL_TUPLES_OK) {
            return ['rows' => pg_fetch_all($result, PGSQL_ASSOC), 'count' => pg_affected_rows($result)];
        }

        throw match (true) {
            $state === '23505' => EditError::conflict('A record with this key or unique value already exists.', 'duplicate'),
            $state === '23503' => EditError::conflict(
                'The change points at a record that does not exist, or other records still point at this one.',
                'reference'
            ),
            $state === '23502' => EditError::invalid('A required column is missing or empty.', 'required'),
            in_array($state, self::VALUE_STATES, true)
                => EditError::invalid('A value does not fit its column or breaks a rule of this table.', 'invalid_value'),
            default => new RuntimeException('The edit statement failed with SQLSTATE ' . preg_replace('/[^0-9A-Z]/', '', $state) . '.'),
        };
    }

    private function requireWritable(string $name): void
    {
        if (!EntityCatalog::get($name)['writable']) {
            throw EditError::notAllowed('This entity is read-only here.');
        }
    }

    /** Returns the quoted schema and table of an entity. */
    private function table(string $name): string
    {
        $metadata = $this->metadataFor($name);
        $schema = $metadata->getSchemaName();

        return ($schema !== null && $schema !== '' ? $this->quote($schema) . '.' : '') . $this->quote($metadata->getTableName());
    }

    /** Returns the quoted list of readable columns. */
    private function selectList(string $name): string
    {
        $list = [];
        foreach ($this->columns($name) as $column) {
            if (!$this->isWriteOnly($name, $column['column'])) {
                $list[] = $this->quote($column['column']);
            }
        }

        // Read the unmapped text[] with the rule, without adding it to editable columns.
        if ($name === 'npc-profile-rule') {
            $list[] = 'to_json(match_mods) AS match_mods';
        }
        // Use database case folding for the editor's stock and custom name comparison.
        if (in_array($name, ['npc-biography-template', 'npc-biography-template-custom'], true)) {
            $list[] = 'lower(npc_name) AS biography_alias';
        }
        if ($name === 'profile' || $name === 'npc') {
            $list[] = self::PROFILE_REVISION . ' AS revision';
        }
        if ($name === 'npc') {
            $list[] = "(object_binding IS NOT NULL OR (jsonb_typeof(metadata) = 'object' AND metadata->'object_npc' = 'true'::jsonb)) AS is_item_npc";
            $list[] = "((object_binding IS NOT NULL OR (jsonb_typeof(metadata) = 'object' AND metadata->'object_npc' = 'true'::jsonb)) AND jsonb_typeof(metadata) = 'object' AND metadata->'private' = 'true'::jsonb) AS private_object";
        } elseif ($name === 'npc-biography-template-custom') {
            $list[] = 'origin';
            $list[] = self::BIO_REVISION . ' AS revision';
        } elseif ($name === 'item-description-custom') {
            $list[] = 'origin';
            $list[] = self::ITEM_REVISION . ' AS revision';
        } elseif ($name === 'item-description') {
            $list[] = 'origin';
        }

        return implode(', ', $list);
    }

    // Resolve the supplied layer before filtering, counting and paging. Keep stock placeholders
    // available for editing unless a nonblank generated description fills that exact gap.
    private function readTable(string $name): string
    {
        return match ($name) {
            'item-description-custom' => "(SELECT *, xmin, ctid FROM public.core_item_description_custom WHERE origin IN ('manual', 'import')) authored",
            'item-description' => <<<'SQL'
                (SELECT plugin, baseid,
                        CASE WHEN g.origin IS NULL OR s.description ~ '[^[:space:]]' THEN s.name ELSE g.name END AS name,
                        CASE WHEN s.description ~ '[^[:space:]]' THEN s.description ELSE COALESCE(g.description, s.description) END AS description,
                        CASE WHEN s.description ~ '[^[:space:]]' THEN 'stock' ELSE COALESCE(g.origin, 'stock') END AS origin
                 FROM public.core_item_description s
                 FULL JOIN (SELECT * FROM public.core_item_description_custom
                            WHERE origin IN ('game', 'picture', 'auto') AND description ~ '[^[:space:]]') g
                   USING (plugin, baseid)) supplied
                SQL,
            default => $this->table($name),
        };
    }

    /** Quotes a mapped identifier; only names from the mapping reach this. */
    private function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private function db(): Connection
    {
        return $this->connection ?? throw new \LogicException('This editor was created without a database connection.');
    }

    private function platform(): AbstractPlatform
    {
        return $this->db()->getDatabasePlatform();
    }

    /** Returns a client-sent column name for a message, or a neutral word when it is not a plain name. */
    private static function safeName(string $name): string
    {
        return preg_match('/\A[a-z0-9_]{1,64}\z/', $name) === 1 ? $name : '(invalid name)';
    }
}
