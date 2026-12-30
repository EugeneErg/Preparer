<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;

/**
 * How PostgreSQL answers about its schema: format_type() names, pg_get_expr() expressions.
 *
 * @internal
 */
final class PostgresReading implements SchemaReading
{
    public function __construct(private readonly Spelling $spelling, private readonly bool $questionMarks = true)
    {
    }

    public function asked(string $sql, array $params): CompiledQuery
    {
        $next = 0;

        return new CompiledQuery($this->questionMarks ? $sql : (string) preg_replace_callback('/\?/', static function () use (&$next): string {
            return '$' . ++$next;
        }, $sql), $params);
    }

    public function family(): string
    {
        return $this->spelling->family();
    }

    public function name(string $table, ?string $schema): string
    {
        return ($schema === null ? '' : $this->spelling->quote($schema) . '.') . $this->spelling->quote($table);
    }

    public function tablesSql(): string
    {
        return "SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND n.nspname = COALESCE(?, current_schema()) ORDER BY c.relname";
    }

    public function sequencesSql(): string
    {
        // those of identity columns and serial belong to their tables
        return "SELECT c.relname AS name, s.seqstart AS start, s.seqincrement AS step
            FROM pg_sequence s JOIN pg_class c ON c.oid = s.seqrelid JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = COALESCE(?, current_schema())
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('i', 'a', 'e')) ORDER BY c.relname";
    }

    public function partitionsSql(): string
    {
        return "SELECT p.partstrat AS kind, CASE WHEN p.partnatts = 1 AND p.partexprs IS NULL THEN a.attname END AS column, pc.relname AS name, pg_get_expr(pc.relpartbound, pc.oid) AS bound
            FROM pg_partitioned_table p JOIN pg_class c ON c.oid = p.partrelid JOIN pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = p.partattrs[0]
            LEFT JOIN pg_inherits i ON i.inhparent = c.oid LEFT JOIN pg_class pc ON pc.oid = i.inhrelid
            WHERE n.nspname = COALESCE(?, current_schema()) AND c.relname = ? ORDER BY pc.oid";
    }

    public function readPartitions(string $table, array $rows): ?Partitioning
    {
        $kind = match ($rows[0]['kind']) {
            'r' => PartitionKind::Range,
            'l' => PartitionKind::List,
            default => PartitionKind::Hash,
        };
        $column = $rows[0]['column'];
        $parts = [];

        if (!is_string($column)) {
            return null;
        }

        foreach ($rows as $row) {
            if (!is_string($row['name']) || !str_starts_with($row['name'], $table . '_')) {
                return null; // none yet, or named otherwise
            }

            $bound = (string) $row['bound'];
            $part = match (true) {
                $bound === 'DEFAULT' => Partition::Rest,
                preg_match('/^FOR VALUES FROM \((.*)\) TO \((.*)\)$/s', $bound, $m) === 1 => Range::of(self::bound($m[1]), self::bound($m[2])),
                preg_match('/^FOR VALUES IN \((.*)\)$/s', $bound, $m) === 1 => BoundList::read($m[1]),
                default => null,
            };
            $kind === PartitionKind::Hash || $part === null ?: $parts[substr($row['name'], strlen($table) + 1)] = $part;
        }

        return new Partitioning($kind, $column, $parts, $kind === PartitionKind::Hash ? count($rows) : 0);
    }

    private static function bound(string $written): int|string|null
    {
        $value = in_array($written, ['MINVALUE', 'MAXVALUE'], true) ? null : BoundList::read($written)[0] ?? null;

        return is_bool($value) ? (int) $value : $value;
    }

    public function schemasSql(): string
    {
        return "SELECT nspname AS name FROM pg_namespace
            WHERE nspname NOT LIKE 'pg\\_%' AND nspname <> 'information_schema' ORDER BY nspname";
    }

    public function functionsSql(): string
    {
        return "SELECT DISTINCT p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = COALESCE(?, current_schema()) AND p.prokind = 'f' AND NOT p.proretset AND p.prorettype NOT IN ('trigger'::regtype, 'void'::regtype)
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = p.oid AND d.classid = 'pg_proc'::regclass AND d.deptype = 'e') ORDER BY 1";
    }

    public function functionSql(): string
    {
        return "SELECT CASE WHEN a.i > 0 THEN COALESCE(NULLIF(p.proargnames[a.i], ''), 'p' || a.i) END AS name, format_type(a.type, NULL) AS type, NULL AS collation,
                p.oid AS of, p.provolatile = 'v' AS volatile,
                (SELECT json_agg(e.enumlabel ORDER BY e.enumsortorder) FROM pg_enum e WHERE e.enumtypid = COALESCE(NULLIF(t.typelem, 0), t.oid)) AS enum,
                et.typname AS type_name, NULLIF(tn.nspname, n.nspname) AS type_schema, obj_description(et.oid, 'pg_type') AS type_comment
            FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            CROSS JOIN LATERAL (SELECT 0 AS i, p.prorettype AS type UNION ALL SELECT u.i, u.type FROM unnest(p.proargtypes) WITH ORDINALITY AS u(type, i)) a
            JOIN pg_type t ON t.oid = a.type
            JOIN pg_type et ON et.oid = COALESCE(NULLIF(t.typelem, 0), t.oid)
            JOIN pg_namespace tn ON tn.oid = et.typnamespace
            WHERE n.nspname = COALESCE(?, current_schema()) AND p.proname = ? AND p.prokind = 'f' AND NOT p.proretset
            ORDER BY p.oid, a.i";
    }

    public function proceduresSql(): string
    {
        return "SELECT DISTINCT p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = COALESCE(?, current_schema()) AND p.prokind = 'p'
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = p.oid AND d.classid = 'pg_proc'::regclass AND d.deptype = 'e') ORDER BY 1";
    }

    public function procedureSql(): string
    {
        return "SELECT COALESCE(NULLIF(p.proargnames[a.i], ''), 'p' || a.i) AS name, format_type(a.type, NULL) AS type, NULL AS collation, p.oid AS of,
                CASE WHEN a.i IS NOT NULL THEN CASE p.proargmodes[a.i] WHEN 'o' THEN 'OUT' WHEN 'b' THEN 'INOUT' ELSE 'IN' END END AS mode,
                (SELECT json_agg(e.enumlabel ORDER BY e.enumsortorder) FROM pg_enum e WHERE e.enumtypid = COALESCE(NULLIF(t.typelem, 0), t.oid)) AS enum,
                et.typname AS type_name, NULLIF(tn.nspname, n.nspname) AS type_schema, obj_description(et.oid, 'pg_type') AS type_comment
            FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            LEFT JOIN LATERAL unnest(COALESCE(p.proallargtypes, CAST(p.proargtypes AS oid[]))) WITH ORDINALITY AS a(type, i) ON TRUE
            LEFT JOIN pg_type t ON t.oid = a.type
            LEFT JOIN pg_type et ON et.oid = COALESCE(NULLIF(t.typelem, 0), t.oid)
            LEFT JOIN pg_namespace tn ON tn.oid = et.typnamespace
            WHERE n.nspname = COALESCE(?, current_schema()) AND p.proname = ? AND p.prokind = 'p'
            ORDER BY p.oid, a.i";
    }

    public function columnsSql(): string
    {
        return "SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, NOT a.attnotnull AS nullable,
                pg_get_expr(d.adbin, d.adrelid) AS \"default\", a.attidentity <> '' AS identity, NULL AS collation, a.attgenerated <> '' AS generated, a.attgenerated <> 'v' AS stored,
                (SELECT json_agg(e.enumlabel ORDER BY e.enumsortorder) FROM pg_type t JOIN pg_enum e ON e.enumtypid = COALESCE(NULLIF(t.typelem, 0), t.oid)
                    WHERE t.oid = a.atttypid) AS enum,
                (SELECT et.typname FROM pg_type t JOIN pg_type et ON et.oid = COALESCE(NULLIF(t.typelem, 0), t.oid) WHERE t.oid = a.atttypid) AS type_name,
                (SELECT NULLIF(tn.nspname, n.nspname) FROM pg_type t JOIN pg_type et ON et.oid = COALESCE(NULLIF(t.typelem, 0), t.oid)
                    JOIN pg_namespace tn ON tn.oid = et.typnamespace WHERE t.oid = a.atttypid) AS type_schema,
                (SELECT obj_description(et.oid, 'pg_type') FROM pg_type t JOIN pg_type et ON et.oid = COALESCE(NULLIF(t.typelem, 0), t.oid) WHERE t.oid = a.atttypid) AS type_comment,
                col_description(a.attrelid, a.attnum) AS comment, obj_description(c.oid, 'pg_class') AS table_comment
            FROM pg_attribute a
            JOIN pg_class c ON c.oid = a.attrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
            WHERE n.nspname = COALESCE(?, current_schema()) AND c.relname = ? AND a.attnum > 0 AND NOT a.attisdropped
            ORDER BY a.attnum";
    }

    public function constraintsSql(): string
    {
        $columns = static fn (string $keys, string $relation, string $which = 'TRUE'): string => "(SELECT json_agg(a.attname ORDER BY k.i)
            FROM unnest($keys) WITH ORDINALITY AS k(num, i) JOIN pg_attribute a ON a.attrelid = $relation AND a.attnum = k.num WHERE $which)";
        $action = static fn (string $code): string => "CASE $code WHEN 'r' THEN 'RESTRICT' WHEN 'c' THEN 'CASCADE'
            WHEN 'n' THEN 'SET NULL' WHEN 'd' THEN 'SET DEFAULT' ELSE 'NO ACTION' END";

        // of ranges that may not overlap: by = of columns and && of one, in PostgreSQL 18 UNIQUE (… WITHOUT OVERLAPS) too
        $overlaps = "(con.contype IN ('x', 'u') AND con.conexclop IS NOT NULL AND 0 <> ALL (con.conkey)
            AND (SELECT COUNT(*) FILTER (WHERE o.oprname = '&&') = 1 AND bool_and(o.oprname IN ('=', '&&')) FROM pg_operator o WHERE o.oid = ANY (con.conexclop)))";

        return 'SELECT con.conname AS name, CASE WHEN ' . $overlaps . " THEN 'x' ELSE con.contype END AS kind, " . $columns('con.conkey', 'con.conrelid', 'con.conexclop IS NULL OR (SELECT o.oprname FROM pg_operator o WHERE o.oid = con.conexclop[k.i]) = \'=\'') . ' AS columns,
                NULLIF(fn.nspname, n.nspname) AS ref_schema, fc.relname AS ref_table, '
            . 'CASE WHEN con.conexclop IS NOT NULL THEN ' . $columns('con.conkey', 'con.conrelid', '(SELECT o.oprname FROM pg_operator o WHERE o.oid = con.conexclop[k.i]) = \'&&\'')
            . ' ELSE ' . $columns('con.confkey', 'con.confrelid') . ' END AS ref_columns, '
            . "(SELECT COALESCE(CAST(to_jsonb(ix) ->> 'indnullsnotdistinct' AS boolean), FALSE) FROM pg_index ix WHERE ix.indexrelid = con.conindid AND con.contype = 'u') AS nulls_equal, "
            . $action('con.confdeltype') . ' AS on_delete, ' . $action('con.confupdtype') . " AS on_update,
                CASE con.contype WHEN 'c' THEN pg_get_expr(con.conbin, con.conrelid) WHEN 'x' THEN (SELECT pg_get_expr(ix.indpred, ix.indrelid) FROM pg_index ix WHERE ix.indexrelid = con.conindid) END AS \"check\",
                con.condeferrable AS deferrable, con.condeferred AS deferred
            FROM pg_constraint con
            JOIN pg_class c ON c.oid = con.conrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_class fc ON fc.oid = con.confrelid
            LEFT JOIN pg_namespace fn ON fn.oid = fc.relnamespace
            WHERE n.nspname = COALESCE(?, current_schema()) AND c.relname = ? AND (con.contype IN ('p', 'u', 'f', 'c') OR $overlaps)
            ORDER BY con.conname";
    }

    /**
     * Rows {schema}: the index of that name that is there and serves no query, unless somebody is building it now or that
     * cannot be known. Parameters: index, table, schema.
     */
    public function brokenIndexSql(): string
    {
        // a session of another user shows that it builds, not what: its index_relid is NULL
        return "SELECT n.nspname AS schema FROM pg_index ix JOIN pg_class i ON i.oid = ix.indexrelid JOIN pg_namespace n ON n.oid = i.relnamespace
                JOIN pg_class t ON t.oid = ix.indrelid
                WHERE NOT ix.indisvalid AND i.relkind = 'i' AND i.relname = ? AND t.relname = ? AND n.nspname = COALESCE(CAST(? AS text), current_schema())
                    AND NOT EXISTS (SELECT 1 FROM pg_stat_progress_create_index p WHERE p.datname = current_database() AND (p.index_relid IS NULL OR p.index_relid = i.oid))";
    }

    public function indexesSql(): string
    {
        return "SELECT i.relname AS name, ix.indisunique AS \"unique\", COALESCE(CAST(to_jsonb(ix) ->> 'indnullsnotdistinct' AS boolean), FALSE) AS nulls_equal,
                (SELECT json_agg(json_build_object(
                        'expr', pg_get_indexdef(ix.indexrelid, k.i, true),
                        'column', a.attname,
                        'desc', (ix.indoption[k.i - 1] & 1) = 1,
                        'prefix', NULL
                    ) ORDER BY k.i)
                    FROM generate_series(1, ix.indnkeyatts) AS k(i)
                    LEFT JOIN pg_attribute a ON a.attrelid = ix.indrelid AND ix.indkey[k.i - 1] <> 0 AND a.attnum = ix.indkey[k.i - 1]) AS parts,
                pg_get_expr(ix.indpred, ix.indrelid) AS \"where\",
                (SELECT json_agg(a.attname ORDER BY k.i) FROM generate_series(ix.indnkeyatts + 1, ix.indnatts) AS k(i)
                    JOIN pg_attribute a ON a.attrelid = ix.indrelid AND a.attnum = ix.indkey[k.i - 1]) AS include,
                CASE WHEN am.amname <> 'btree' THEN pg_get_indexdef(ix.indexrelid) END AS raw,
                am.amname AS method, ix.indisvalid AS valid
            FROM pg_index ix
            JOIN pg_class i ON i.oid = ix.indexrelid
            JOIN pg_class t ON t.oid = ix.indrelid
            JOIN pg_namespace n ON n.oid = t.relnamespace
            JOIN pg_am am ON am.oid = i.relam
            WHERE n.nspname = COALESCE(?, current_schema()) AND t.relname = ?
                AND NOT EXISTS (SELECT 1 FROM pg_constraint c
                    WHERE c.conrelid = ix.indrelid AND c.conindid = ix.indexrelid AND c.contype IN ('p', 'u', 'x'))
            ORDER BY i.relname";
    }

    public function rawIndex(array $index, string $table): ?string
    {
        return is_string($index['raw'] ?? null) ? $index['raw'] : null;
    }

    public function spatialColumn(array $index, array $solid): ?string
    {
        $parts = json_decode((string) $index['parts'], true);

        if (($index['method'] ?? null) !== 'gist' || $index['where'] !== null || !is_array($parts) || count($parts) !== 1 || !is_array($parts[0])) {
            return null;
        }

        // of a path, a segment, a box: of the figure PostgresFigures::figure() makes of it
        if (preg_match('/^[\s(]*(?:CASE\s+WHEN isclosed\(|st_makeline\(+|st_reverse\(+)("?)((?:[^"]|"")+?)\1(?:\)\s+THEN st_addpoint\(|\)*\[0\]\)*::geometry|\)*::polygon\)*::geometry\)*$)/', (string) $parts[0]['expr'], $m) === 1) {
            return str_replace('""', '"', $m[2]);
        }

        // of the column, or on the Earth of its geography: (at)::geography; of a solid polygon — of its figure,
        // PostgreSQL's own index of polygon is for its own operators and stays as it is
        return is_string($parts[0]['column'] ?? null)
            ? (in_array($parts[0]['column'], $solid, true) ? null : $parts[0]['column'])
            : (preg_match('/^\(*("?)((?:[^"]|"")+?)\1\)?::(?:geography|geometry)\)*$/', (string) $parts[0]['expr'], $m) === 1 ? str_replace('""', '"', $m[2]) : null);
    }

    public function insideColumns(array $index): ?array
    {
        $parts = json_decode((string) $index['parts'], true);

        // of other operators, jsonb_path_ops, or with settings: as it is
        if (($index['method'] ?? null) !== 'gin' || !is_array($parts) || $parts === [] || preg_match('/_ops\b|\)\s+WITH\s+\(/', (string) $index['raw']) === 1) {
            return null;
        }

        $columns = [];

        foreach ($parts as $part) {
            $column = !is_array($part) ? null : (is_string($part['column'] ?? null) ? $part['column']
                : (preg_match('/^\(*("?)((?:[^"]|"")+?)\1\)?::[a-z ()0-9]+(?:\[\])?\)*$/', (string) $part['expr'], $m) === 1 ? str_replace('""', '"', $m[2]) : null));

            if ($column === null) {
                return null;
            }

            $columns[] = $column;
        }

        return $columns;
    }

    public function fulltextColumn(array $index): ?array
    {
        $parts = json_decode((string) $index['parts'], true);
        $part = is_array($parts) && count($parts) === 1 && is_array($parts[0]) ? $parts[0] : null;

        if (($index['method'] ?? null) !== 'gin' || $index['where'] !== null || $part === null) {
            return null;
        }

        // GIN of a column: of a tsvector one, the language is the column's (SchemaReader checks the type)
        return is_string($part['column'] ?? null) ? [[$part['column']], ''] : self::documentOf((string) $part['expr']);
    }

    /**
     * The columns and the language of our document (PostgresSearch::tsVector) as PostgreSQL writes it back,
     * or null for any other expression.
     *
     * @return array{non-empty-list<string>, string}|null
     */
    private static function documentOf(string $expr): ?array
    {
        $ident = '("?)((?:[^"]|"")+?)';
        $name = static fn (array $m): string => $m[2] === '"' ? str_replace('""', '"', $m[3]) : $m[3];

        if (preg_match('/^to_tsvector\(\'([a-z_][a-z0-9_]*)\'::regconfig, ' . $ident . '\2\)$/', $expr, $m) === 1) {
            return [[$name($m)], $m[1]];
        }

        if (!str_starts_with($expr, 'ts_delete(') || !str_ends_with($expr, ", '|'::text)")) {
            return null;
        }

        $expr = substr($expr, strlen('ts_delete('), -strlen(", '|'::text)"));
        $vector = '/to_tsvector\(\'([a-z_][a-z0-9_]*)\'::regconfig, COALESCE\(' . $ident . '\2, \'\'::text\)\)/';

        if (preg_match_all($vector, $expr, $all, PREG_SET_ORDER) < 2 || count(array_unique(array_column($all, 1))) !== 1) {
            return null;
        }

        $skeleton = 'V';

        for ($i = 1; $i < count($all); $i++) {
            $skeleton = '((' . $skeleton . " || '''|'':1'::tsvector) || V)";
        }

        $columns = array_map($name, $all);

        // an index writes the argument without its outer parentheses, a generated column with them
        $written = (string) preg_replace($vector, 'V', $expr);

        return in_array($skeleton, [$written, '(' . $written . ')'], true) && $columns !== [] ? [$columns, $all[0][1]] : null;
    }

    public function viewsSql(): string
    {
        return "SELECT c.relname AS name, c.relkind = 'm' AS materialized FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind IN ('v', 'm') AND n.nspname = COALESCE(?, current_schema()) ORDER BY c.relname";
    }

    public function viewSql(): string
    {
        return "SELECT pg_get_viewdef(c.oid, true) AS definition, c.relkind = 'm' AS materialized,
                (SELECT option_value FROM pg_options_to_table(c.reloptions) WHERE option_name = 'check_option') AS check_option
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind IN ('v', 'm') AND n.nspname = COALESCE(?, current_schema()) AND c.relname = ?";
    }

    public function viewText(array $view): string
    {
        return (string) $view['definition'];
    }

    public function readType(array $column): ColumnType
    {
        // PostgreSQL's own enum: its values in their order, its type by name (docs/ddl.md, Т1); an array of an
        // enum marked 'set' is a set of ours (docs/set.md), any other an array of enums
        if (is_string($column['enum'] ?? null)) {
            $values = array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', (array) json_decode($column['enum'], true)));
            $name = (string) ($column['type_name'] ?? '');
            $schema = is_string($column['type_schema'] ?? null) ? $column['type_schema'] : null;
            $array = str_ends_with((string) $column['type'], '[]');

            if ($values !== [] && !$array) {
                return ColumnType::enum($values)->named($name, $schema);
            }

            if ($values !== [] && ($column['type_comment'] ?? null) === 'set') {
                return ColumnType::set($values)->named($name, $schema);
            }
        }

        // integer[]: an array of what is before the brackets, when we hold such an array (docs/arrays.md)
        if (str_ends_with((string) $column['type'], '[]')) {
            $element = $this->readType(['type' => substr((string) $column['type'], 0, -2)] + $column);

            try {
                return ColumnType::array($element);
            } catch (\InvalidArgumentException) {
                return ColumnType::raw((string) $column['type']);
            }
        }

        $type = strtolower((string) $column['type']);

        // a range of PostgreSQL's (docs/ranges.md)
        $range = match ($type) {
            'int4range' => ColumnType::integer(),
            'int8range' => ColumnType::bigInt(),
            'numrange' => ColumnType::numeric(),
            'daterange' => ColumnType::date(),
            'tsrange' => ColumnType::dateTime(),
            'tstzrange' => ColumnType::dateTime(timeZone: true),
            default => null,
        };

        // and its multirange
        $multi = match ($type) {
            'int4multirange' => ColumnType::integer(),
            'int8multirange' => ColumnType::bigInt(),
            'nummultirange' => ColumnType::numeric(),
            'datemultirange' => ColumnType::date(),
            'tsmultirange' => ColumnType::dateTime(),
            'tstzmultirange' => ColumnType::dateTime(timeZone: true),
            default => null,
        };

        if ($multi !== null) {
            return ColumnType::multirangeOf($multi);
        }

        if ($range !== null) {
            return ColumnType::rangeOf($range);
        }

        // PostGIS: geometry(Point,4326), geography(Point,4326), geometry
        if (preg_match('/^(geometry|geography)(?:\(([a-z]+?)(ZM|Z|M)?(?:,(\d+))?\))?$/i', $type, $g) === 1) {
            $shape = isset($g[2]) && strcasecmp($g[2], 'Geometry') !== 0
                ? (\EugeneErg\Preparer\Geometry::TYPES[array_search(strtolower($g[2]), array_map('strtolower', \EugeneErg\Preparer\Geometry::TYPES), true) ?: 0] ?? null)
                : null;
            $suffix = strtoupper($g[3] ?? '');

            return isset($g[2]) && $shape === null && strcasecmp($g[2], 'Geometry') !== 0
                ? ColumnType::raw($type, SqlType::Unknown) // curves, surfaces: not ours
                : ColumnType::geometry(
                    $shape,
                    isset($g[4]) && (int) $g[4] !== 0 ? (int) $g[4] : null,
                    isset($g[2]) ? Dimension::of(str_starts_with($suffix, 'Z'), str_ends_with($suffix, 'M')) : Dimension::Any,
                    strtolower($g[1]) === 'geography',
                );
        }

        $size = preg_match('/\((\d+)(?:,(\d+))?\)/', $type, $m) === 1 ? [(int) $m[1], isset($m[2]) ? (int) $m[2] : null] : [null, null];
        $base = trim((string) preg_replace('/\(.*?\)/', '', $type));

        return match ($base) {
            'smallint' => ColumnType::integer(2),
            'integer' => ColumnType::integer(4),
            'bigint' => ColumnType::integer(8),
            'numeric' => $size[0] === null ? ColumnType::raw('numeric', SqlType::Numeric) : ColumnType::decimal($size[0], $size[1] ?? 0),
            'real' => ColumnType::float(4),
            'double precision' => ColumnType::float(8),
            'character varying' => ColumnType::string($size[0]),
            'character' => ColumnType::string($size[0] ?? 1, true),
            'text' => ColumnType::string(),
            'citext' => ColumnType::string()->caseInsensitive(),
            'boolean' => ColumnType::boolean(),
            'date' => ColumnType::date(),
            'time without time zone', 'time with time zone' => ColumnType::time($size[0] ?? 6, str_contains($base, 'with time')),
            'timestamp without time zone', 'timestamp with time zone' => ColumnType::dateTime(str_contains($base, 'with time'), $size[0] ?? 6),
            'interval year to month' => ColumnType::months(),
            'interval day to second' => ColumnType::duration(),
            'interval' => ColumnType::interval(),
            'jsonb' => ColumnType::json(),
            'json' => ColumnType::json(true),
            'bit' => ColumnType::bits($size[0] ?? 1),
            'money' => ColumnType::money(),
            'macaddr' => ColumnType::macaddr(),
            'macaddr8' => ColumnType::macaddr(8),
            'point' => ColumnType::point(),
            'polygon' => ColumnType::solidPolygon(),
            'path' => ColumnType::path(),
            'lseg' => ColumnType::segment(),
            'circle' => ColumnType::circle(),
            'line' => ColumnType::line(),
            'box' => ColumnType::box(),
            // PostgreSQL's own types of no kind of ours: an integer or a string, the type kept (docs/ddl.md, Т1)
            'oid' => ColumnType::integer(4, true)->native('oid'),
            '"char"' => ColumnType::string(1, true)->native('"char"'),
            'name' => ColumnType::string(63)->native('name'),
            'bpchar' => ColumnType::string()->native('bpchar'),
            'bit varying' => ColumnType::string($size[0])->native((string) $column['type']),
            'regclass', 'pg_lsn', 'pg_snapshot', 'jsonpath' => ColumnType::string()->native($base),
            'inet' => ColumnType::inet(),
            'cidr' => ColumnType::cidr(),
            // generated of our document: its columns and language; of another expression: kept as written
            'tsvector' => match (true) {
                ($column['generated'] ?? false) !== true || !is_string($column['default'] ?? null) => ColumnType::textVector(null),
                ($document = self::documentOf($column['default'])) !== null => ColumnType::textVector($document[1], $document[0]),
                default => ColumnType::generatedTextVector(
                    $column['default'],
                    preg_match('/^to_tsvector\(\'([a-z_][a-z0-9_]*)\'::regconfig, /', $column['default'], $m) === 1 ? $m[1] : null,
                ),
            },
            'uuid' => ColumnType::uuid(),
            'bytea' => ColumnType::bytes(),
            default => ColumnType::raw((string) $column['type'], Sql::typeOf((string) $column['type'])),
        };
    }

    public function resultType(array $meta): SqlType
    {
        return match ($meta['native_type'] ?? null) {
            'int2', 'int4', 'int8' => SqlType::Integer,
            'numeric' => SqlType::Numeric,
            'float4', 'float8' => SqlType::Float,
            'bool' => SqlType::Boolean,
            'json', 'jsonb' => SqlType::Json,
            'date', 'timestamp', 'timestamptz' => SqlType::DateTime,
            'text', 'varchar', 'bpchar', 'name', 'uuid', 'citext', 'macaddr', 'timetz' => SqlType::String,
            'time' => SqlType::Time,
            'inet', 'cidr' => SqlType::Inet,
            default => SqlType::Unknown, // arrays, intervals, ranges, money: their own types, later
        };
    }

    public function readDefault(array $column, ColumnType $type, Table $table): ?Expression
    {
        $text = $column['default'];

        // a generated column's expression is no default
        if (!is_string($text) || $column['identity'] === true || ($column['generated'] ?? false) === true) {
            return null;
        }

        if ($type->kind === TypeKind::Bytes && preg_match('/^\'\\\\x((?:[0-9a-f]{2})*)\'::bytea$/D', $text, $m) === 1) {
            return new Literal((string) hex2bin($m[1]), SqlType::String, bytes: true);
        }

        return match (true) {
            in_array(strtolower($text), ['current_timestamp', 'now()', 'localtimestamp'], true) => new Now(),
            str_starts_with($text, 'nextval(') => new RawSql($text, 'postgres', $type->sqlType()), // serial: a sequence of its own
            default => PostgresUuid::read($text) ?? $this->readCondition($text, $table),
        };
    }

    public function readGenerated(array $column, ColumnType $type): ?array
    {
        $sql = $column['default'];

        if (($column['generated'] ?? false) !== true || !is_string($sql)) {
            return null;
        }

        // an enum of ours is chosen by its text (generatedValue()): the text is the expression
        if ($type->kind === TypeKind::Enum && $type->values !== []) {
            $first = str_replace("'", "''", $type->values[0]);
            $sql = preg_match('/^\s*CASE\s+(.*)\s+WHEN \'' . preg_quote($first, '/') . '\'::text THEN \'' . preg_quote($first, '/') . '\'::.*is no value of the enum/s', $sql, $m) === 1 ? trim($m[1]) : $sql;
        }

        return [$sql, (bool) $column['stored']];
    }

    public function readCondition(string $sql, Table $table): Expression
    {
        try {
            return Sql::exprOver($sql, $table)->expression;
        } catch (SyntaxException) {
            return new RawSql($sql, 'postgres');
        }
    }

    public function readRange(ColumnType $type, string $check): ?ColumnType
    {
        $numbers = preg_match_all('/(?<!\w)-?\d+/', $check, $m) > 0 ? $m[0] : [];

        if (in_array($type->kind, [TypeKind::Integer, TypeKind::Decimal], true) && count($numbers) === 2) {
            foreach ([[1, false], [1, true], [2, true], [3, false], [3, true], [4, true], [8, true]] as [$bytes, $unsigned]) {
                $candidate = ColumnType::integer($bytes, $unsigned);

                if (array_map('strval', $candidate->range()) === $numbers && PostgresColumns::columnType($candidate) === PostgresColumns::columnType($type)) {
                    return $candidate;
                }
            }
        }

        if (in_array($type->kind, [TypeKind::String, TypeKind::Bytes], true)
            && preg_match('/^\(?(char|octet)_length\(.*\) (<=|=) (\d+)\)?$/', $check, $l) === 1) {
            return $type->kind === TypeKind::String && $l[1] === 'octet'
                ? $type->limited(bytes: (int) $l[3])
                : $type->limited(length: (int) $l[3], fixed: $l[2] === '=');
        }

        // jsonb with our CHECK of an array of arrays: the type it names
        if ($type->kind === TypeKind::Json && preg_match("/'([^']* ARRAY(?:\\[\\d+\\])?)'(?:::text)? IS NOT NULL/", $check, $s) === 1) {
            return ArraySpelling::parse($s[1]) ?? $type;
        }

        // (array_ndims(x) = 2) AND (array_length(x, 1) <= 5): a matrix, and its most rows
        if ($type->kind === TypeKind::Array && $type->element !== null && $type->element->kind !== TypeKind::Array
            && preg_match('/array_ndims\(.*\) = 2/', $check) === 1) {
            return ColumnType::matrix($type->element, preg_match('/array_length\(.*, 1\) <= (\d+)/', $check, $c) === 1 ? (int) $c[1] : null);
        }

        // (array_ndims(x) <= 1) AND (cardinality(x) <= 5): an array of ours, and its most elements
        if ($type->kind === TypeKind::Array && $type->element !== null && str_contains($check, 'array_ndims(')) {
            return ColumnType::array($type->element, preg_match('/cardinality\(.*\) <= (\d+)/', $check, $c) === 1 ? (int) $c[1] : null);
        }

        // what PostGIS's own type does not hold, our CHECK does: SRID 0, any dimension of one figure or SRID, x and y alone
        if ($type->kind === TypeKind::Geometry && !$type->geography) {
            $shape = preg_match("/st_geometrytype\([^()]+\) = 'ST_(\w+)'/i", $check, $c) === 1 ? $c[1] : $type->shape;
            $srid = preg_match('/st_srid\([^()]+\) = (\d+)/', $check, $c) === 1 ? (int) $c[1] : $type->srid;
            $rest = preg_replace([
                "/st_geometrytype\([^()]+\) = 'ST_\w+'(::text)?/i", '/st_srid\([^()]+\) = \d+/', '/st_coorddim\([^()]+\) = 2/',
                '/st_[xy](min|max)\((?:[^()]|\([^()]*\))+\) [<>]= \(?\'?-?\d+\'?(?:::(?:integer|double precision))?\)?(::double precision)?/', '/[\s()]|\bAND\b/',
            ], '', $check);

            return $rest === '' && in_array($shape, [null, ...\EugeneErg\Preparer\Geometry::TYPES], true)
                ? ColumnType::geometry($shape, $srid, str_contains($check, 'st_coorddim(') ? Dimension::XY : $type->dimension)
                : null;
        }

        if ($type->kind === TypeKind::Integer && $type->bytes === 2 && $numbers === ['0', '1901', '2155']) {
            return ColumnType::year();
        }

        // x IN ('a', 'b') comes back as x = ANY (ARRAY['a'::text, 'b'::text])
        if ($type->kind === TypeKind::String && $type->length === null && str_contains($check, 'ANY (ARRAY[')
            && preg_match_all("/'((?:[^']|'')*)'/", $check, $v) > 0) {
            $values = array_map(static fn (string $value): string => str_replace("''", "'", $value), $v[1]);

            if ($values === []) {
                return null;
            }

            // an enum of case insensitive values: citext and a CHECK, PostgreSQL's own enum tells cases apart
            return $type->caseInsensitive ? ColumnType::enum($values)->caseInsensitive() : null;
        }

        return null;
    }
}
