<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

/** Inspect and replace only the reviewed custom rows, on the pinned management connection. */
final class LibraryImport
{
    public const NAME_PADDING = EntityEditor::BIO_PADDING;

    private readonly string $table;

    public function __construct(private readonly \PgSql\Connection $connection, private readonly bool $items)
    {
        $this->table = $items ? 'public.core_item_description_custom' : 'public.core_npc_biography_template_custom';
    }

    // EXCLUSIVE also conflicts with SELECT FOR UPDATE, ordinary DML and TRUNCATE.
    public function lock(): void
    {
        if (!$this->items) {
            // Keep stock spelling and absence stable from reinspection through commit.
            $this->query('LOCK TABLE public.core_npc_biography_template IN SHARE MODE');
        }
        $this->query("LOCK TABLE {$this->table} IN EXCLUSIVE MODE");
    }

    /** Match the editor's PostgreSQL name folding and retain legacy stored spelling. */
    public function inspect(array $rows): \Generator
    {
        $params = [json_encode(array_values($rows), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
        if (!$this->items) {
            $params[] = self::NAME_PADDING;
        }
        $match = $this->items
            ? "t.plugin = r.data->>'plugin' AND t.baseid = r.data->>'baseid'"
            : "lower(btrim(t.npc_name, $2)) = lower(btrim(r.data->>'npc_name', $2))";
        // Group before joining so stock aliases cannot multiply custom matches.
        $stock = $this->items ? '' : "LEFT JOIN (
                SELECT lower(btrim(npc_name, $2)) AS normalized, count(*) AS stock_matches,
                       min(npc_name) AS stock_name, min(xmin::text) AS stock_version, min(ctid::text) AS stock_location
                FROM public.core_npc_biography_template
                GROUP BY lower(btrim(npc_name, $2))
             ) s ON s.normalized = lower(btrim(r.data->>'npc_name', $2))";
        $fields = $this->items
            ? 't.origin'
            : "t.origin, lower(btrim(r.data->>'npc_name', $2)) AS normalized, t.npc_name,
               s.stock_matches, s.stock_name, s.stock_version, s.stock_location,
               count(t.npc_name) OVER (PARTITION BY r.position) AS matches";
        $result = $this->query(
            "SELECT DISTINCT ON (r.position) $fields, t.xmin AS version, t.ctid AS location,
                    encode(sha256(convert_to(to_jsonb(t)::text, 'UTF8')), 'hex') AS digest,
                    (to_jsonb(t) @> r.data)::int AS identical
             FROM jsonb_array_elements($1::jsonb) WITH ORDINALITY AS r(data, position)
             LEFT JOIN {$this->table} t ON $match
             $stock
             ORDER BY r.position",
            $params
        );
        foreach ($rows as $number => $_) {
            yield $number => pg_fetch_assoc($result);
        }
    }

    /** All identifiers come from the two fixed custom table schemas. */
    public function replace(array $rows): void
    {
        $keys = $this->items ? 'plugin, baseid' : 'npc_name';
        $values = $this->items ? 'name, description, origin'
            : 'core, worldknowledge_tags, npc_static_bio, personality, appearance, relationships, occupation, skills, speechstyle, goals, voiceid, gender, race, refid, origin';
        $result = $this->query(
            "INSERT INTO {$this->table} ($keys, $values)
             SELECT $keys, $values FROM jsonb_populate_recordset(NULL::{$this->table}, $1::jsonb)
             ON CONFLICT ($keys) DO UPDATE SET ($values) = ("
                . 'excluded.' . str_replace(', ', ', excluded.', $values) . ')',
            [json_encode(array_values($rows), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]
        );
        if (pg_affected_rows($result) !== count($rows)) {
            throw new \RuntimeException('Incomplete library import.');
        }
        foreach ($this->inspect($rows) as $stored) {
            if ($stored['identical'] !== '1' || (int) ($stored['matches'] ?? 1) !== 1) {
                throw new \RuntimeException('The stored library rows differ from the review.');
            }
        }
    }

    // Never reconnect mid-transaction or put PostgreSQL's input values in a diagnostic.
    private function query(string $sql, array $params = []): \PgSql\Result
    {
        $result = @pg_query_params($this->connection, $sql, $params);
        if (!$result) {
            throw new \RuntimeException('Library query failed.');
        }

        return $result;
    }
}
