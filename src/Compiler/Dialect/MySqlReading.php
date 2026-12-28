<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Compiler\Ddl\MySqlExclusion;
use EugeneErg\Preparer\Compiler\CompiledQuery;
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
 * How MySQL answers about its schema: information_schema, COLUMN_TYPE, collations, CHECK_CLAUSE.
 *
 * @internal
 */
final class MySqlReading implements SchemaReading
{
    public function __construct(private readonly Spelling $spelling)
    {
    }

    public function asked(string $sql, array $params): CompiledQuery
    {
        return new CompiledQuery($sql, $params);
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
        return "SELECT TABLE_NAME AS name FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = COALESCE(?, DATABASE()) AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COMMENT NOT IN ('" . MySqlSequences::MARK . "', '" . MySqlExclusion::MARK . "') ORDER BY TABLE_NAME";
    }

    public function partitionsSql(): string
    {
        return "SELECT PARTITION_METHOD AS kind, PARTITION_EXPRESSION AS `column`, PARTITION_NAME AS name, PARTITION_DESCRIPTION AS bound
            FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = COALESCE(?, DATABASE()) AND TABLE_NAME = ? AND PARTITION_NAME IS NOT NULL AND SUBPARTITION_NAME IS NULL
            ORDER BY PARTITION_ORDINAL_POSITION";
    }

    public function readPartitions(string $table, array $rows): ?Partitioning
    {
        $kind = match ($rows[0]['kind']) {
            'RANGE COLUMNS' => PartitionKind::Range,
            'LIST COLUMNS' => PartitionKind::List,
            'KEY' => PartitionKind::Hash,
            default => null,
        };

        if ($kind === null || preg_match('/^`((?:[^`]|``)+)`$/', (string) $rows[0]['column'], $m) !== 1) {
            return null;
        }

        $parts = [];
        $before = null;

        foreach ($kind === PartitionKind::Hash ? [] : $rows as $row) {
            $values = $row['bound'] === 'MAXVALUE' ? [null] : BoundList::read((string) $row['bound']);

            if ($kind === PartitionKind::Range) {
                $upper = is_bool($values[0]) ? (int) $values[0] : $values[0];
                $values = Range::of($before, $upper);
                $before = $upper;
            }

            $parts[(string) $row['name']] = $values;
        }

        return new Partitioning($kind, str_replace('``', '`', $m[1]), $parts, $kind === PartitionKind::Hash ? count($rows) : 0);
    }

    public function sequencesSql(): string
    {
        return "SELECT LEFT(t.TABLE_NAME, CHAR_LENGTH(t.TABLE_NAME) - " . strlen(MySqlSequences::TABLE) . ") AS name,
                MAX(CASE WHEN c.COLUMN_NAME = 'start' THEN c.COLUMN_DEFAULT END) AS start, MAX(CASE WHEN c.COLUMN_NAME = 'step' THEN c.COLUMN_DEFAULT END) AS step
            FROM information_schema.TABLES t JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
            WHERE t.TABLE_SCHEMA = COALESCE(?, DATABASE()) AND t.TABLE_COMMENT = '" . MySqlSequences::MARK . "' GROUP BY t.TABLE_NAME ORDER BY t.TABLE_NAME";
    }

    public function schemasSql(): string
    {
        return "SELECT SCHEMA_NAME AS name FROM information_schema.SCHEMATA
            WHERE SCHEMA_NAME NOT IN ('mysql', 'information_schema', 'performance_schema', 'sys') ORDER BY SCHEMA_NAME";
    }

    public function functionsSql(): string
    {
        return "SELECT ROUTINE_NAME AS name FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA = COALESCE(?, DATABASE()) AND ROUTINE_TYPE = 'FUNCTION' AND ROUTINE_COMMENT <> '" . MySqlSequences::MARK . "' ORDER BY ROUTINE_NAME";
    }

    public function functionSql(): string
    {
        return "SELECT p.PARAMETER_NAME AS name, p.DTD_IDENTIFIER AS type, p.COLLATION_NAME AS collation, 1 AS `of`,
                r.IS_DETERMINISTIC = 'NO' AND r.SQL_DATA_ACCESS <> 'READS SQL DATA' AS volatile
            FROM information_schema.ROUTINES r
            JOIN information_schema.PARAMETERS p ON p.SPECIFIC_SCHEMA = r.ROUTINE_SCHEMA AND p.SPECIFIC_NAME = r.SPECIFIC_NAME AND p.ROUTINE_TYPE = 'FUNCTION'
            WHERE r.ROUTINE_SCHEMA = COALESCE(?, DATABASE()) AND r.ROUTINE_NAME = ? AND r.ROUTINE_TYPE = 'FUNCTION' ORDER BY p.ORDINAL_POSITION";
    }

    public function proceduresSql(): string
    {
        return "SELECT ROUTINE_NAME AS name FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA = COALESCE(?, DATABASE()) AND ROUTINE_TYPE = 'PROCEDURE' ORDER BY ROUTINE_NAME";
    }

    public function procedureSql(): string
    {
        return "SELECT p.PARAMETER_NAME AS name, p.PARAMETER_MODE AS mode, p.DTD_IDENTIFIER AS type, p.COLLATION_NAME AS collation, 1 AS `of`
            FROM information_schema.ROUTINES r
            LEFT JOIN information_schema.PARAMETERS p ON p.SPECIFIC_SCHEMA = r.ROUTINE_SCHEMA AND p.SPECIFIC_NAME = r.SPECIFIC_NAME AND p.ROUTINE_TYPE = 'PROCEDURE'
            WHERE r.ROUTINE_SCHEMA = COALESCE(?, DATABASE()) AND r.ROUTINE_NAME = ? AND r.ROUTINE_TYPE = 'PROCEDURE' ORDER BY p.ORDINAL_POSITION";
    }

    public function columnsSql(): string
    {
        return "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE = 'YES' AS nullable,
                COLUMN_DEFAULT AS `default`, EXTRA AS extra, EXTRA LIKE '%auto_increment%' AS identity, COLLATION_NAME AS collation,
                SRS_ID AS srid, NULLIF(GENERATION_EXPRESSION, '') AS `generated`, NULLIF(COLUMN_COMMENT, '') AS comment,
                (SELECT NULLIF(t.TABLE_COMMENT, '') FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME) AS table_comment
            FROM information_schema.COLUMNS c
            WHERE TABLE_SCHEMA = COALESCE(?, DATABASE()) AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
    }

    public function constraintsSql(): string
    {
        $keys = static fn (string $what): string => "(SELECT JSON_EXTRACT(CONCAT('[', GROUP_CONCAT(JSON_QUOTE(k.$what) ORDER BY k.ORDINAL_POSITION), ']'), '$')
            FROM information_schema.KEY_COLUMN_USAGE k
            WHERE k.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND k.TABLE_NAME = tc.TABLE_NAME AND k.CONSTRAINT_NAME = tc.CONSTRAINT_NAME)";

        return "WITH g AS (SELECT COALESCE(?, DATABASE()) AS s, ? AS t)
            SELECT NULLIF(tc.CONSTRAINT_NAME, 'PRIMARY') AS name,
                CASE tc.CONSTRAINT_TYPE WHEN 'PRIMARY KEY' THEN 'p' WHEN 'UNIQUE' THEN 'u' WHEN 'FOREIGN KEY' THEN 'f' ELSE 'c' END AS kind,
                " . $keys('COLUMN_NAME') . ' AS columns, ' . $keys('REFERENCED_COLUMN_NAME') . " AS ref_columns,
                NULLIF(rc.UNIQUE_CONSTRAINT_SCHEMA, tc.TABLE_SCHEMA) AS ref_schema, rc.REFERENCED_TABLE_NAME AS ref_table,
                rc.DELETE_RULE AS on_delete, rc.UPDATE_RULE AS on_update, cc.CHECK_CLAUSE AS `check`
            FROM information_schema.TABLE_CONSTRAINTS tc
            LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                ON rc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND rc.TABLE_NAME = tc.TABLE_NAME AND rc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
            LEFT JOIN information_schema.CHECK_CONSTRAINTS cc
                ON tc.CONSTRAINT_TYPE = 'CHECK' AND cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
            WHERE tc.TABLE_SCHEMA = (SELECT g.s FROM g) AND tc.TABLE_NAME = (SELECT g.t FROM g)
                AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS st WHERE st.TABLE_SCHEMA = tc.TABLE_SCHEMA
                    AND st.TABLE_NAME = tc.TABLE_NAME AND st.INDEX_NAME = tc.CONSTRAINT_NAME AND st.EXPRESSION IS NOT NULL)
            UNION ALL
            SELECT LEFT(x.TRIGGER_NAME, CHAR_LENGTH(x.TRIGGER_NAME) - 7), 'x', JSON_EXTRACT(x.`is`, '$.columns'), JSON_ARRAY(JSON_UNQUOTE(JSON_EXTRACT(x.`is`, '$.withoutOverlaps'))),
                NULL, NULL, NULL, NULL, JSON_UNQUOTE(NULLIF(JSON_EXTRACT(x.`is`, '$.where'), CAST('null' AS JSON)))
            FROM (SELECT tr.TRIGGER_NAME, CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(tr.ACTION_STATEMENT, '/* preparer ', -1), ' */', 1) AS JSON) AS `is` FROM information_schema.TRIGGERS tr
                WHERE tr.TRIGGER_SCHEMA = (SELECT g.s FROM g) AND tr.EVENT_OBJECT_TABLE = (SELECT g.t FROM g) AND tr.EVENT_MANIPULATION = 'INSERT' AND tr.ACTION_STATEMENT LIKE 'BEGIN /* preparer {%') x
            ORDER BY name";
    }

    public function indexesSql(): string
    {
        return "SELECT s.INDEX_NAME AS name, MAX(s.NON_UNIQUE) = 0 AS `unique`,
                CONCAT('[', GROUP_CONCAT(JSON_OBJECT('expr', s.EXPRESSION, 'column', s.COLUMN_NAME, 'desc', s.COLLATION = 'D',
                    'prefix', s.SUB_PART) ORDER BY s.SEQ_IN_INDEX), ']') AS parts,
                NULL AS `where`, MAX(s.INDEX_TYPE) AS method, 1 AS valid
            FROM information_schema.STATISTICS s
            WHERE s.TABLE_SCHEMA = COALESCE(?, DATABASE()) AND s.TABLE_NAME = ? AND s.INDEX_NAME <> 'PRIMARY'
                AND (s.INDEX_NAME NOT IN (SELECT tc.CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS tc
                    WHERE tc.TABLE_SCHEMA = s.TABLE_SCHEMA AND tc.TABLE_NAME = s.TABLE_NAME)
                    OR s.INDEX_NAME IN (SELECT st.INDEX_NAME FROM information_schema.STATISTICS st WHERE st.TABLE_SCHEMA = s.TABLE_SCHEMA
                        AND st.TABLE_NAME = s.TABLE_NAME AND st.EXPRESSION IS NOT NULL))
                AND NOT EXISTS (SELECT 1 FROM information_schema.TRIGGERS tr WHERE tr.TRIGGER_SCHEMA = s.TABLE_SCHEMA AND tr.EVENT_OBJECT_TABLE = s.TABLE_NAME
                    AND tr.TRIGGER_NAME = CONCAT(s.INDEX_NAME, '_insert') AND tr.ACTION_STATEMENT LIKE 'BEGIN /* preparer {%')
            GROUP BY s.INDEX_NAME
            ORDER BY s.INDEX_NAME";
    }

    public function spatialColumn(array $index, array $solid): ?string
    {
        $parts = json_decode((string) $index['parts'], true);

        return $index['method'] === 'SPATIAL' && is_array($parts) && count($parts) === 1 && is_array($parts[0]) && is_string($parts[0]['column'] ?? null)
            ? $parts[0]['column'] : null;
    }

    public function insideColumns(array $index): ?array
    {
        $parts = json_decode((string) $index['parts'], true);
        $part = is_array($parts) && count($parts) === 1 && is_array($parts[0]) ? $parts[0]['expr'] ?? null : null;

        return is_string($part) && preg_match('/^cast\(`((?:[^`]|``)+)` as (?:char\(\d+\)|signed|unsigned)(?: character set \w+)? array\)$/', $part, $m) === 1 ? [str_replace('``', '`', $m[1])] : null;
    }

    public function fulltextColumn(array $index): ?array
    {
        $parts = json_decode((string) $index['parts'], true);
        $columns = is_array($parts) ? array_map(static fn (mixed $p): mixed => is_array($p) ? $p['column'] : null, $parts) : [];

        return $index['method'] === 'FULLTEXT' && $columns !== [] && array_filter($columns, 'is_string') === $columns
            ? [array_values($columns), 'simple']
            : null;
    }

    public function rawIndex(array $index, string $table): ?string
    {
        $parts = json_decode((string) $index['parts'], true);
        $parts = is_array($parts) ? $parts : [];
        $prefixed = array_filter($parts, static fn (mixed $p): bool => is_array($p) && $p['prefix'] !== null);
        $kind = in_array($index['method'], ['FULLTEXT', 'SPATIAL'], true) ? $index['method'] . ' ' : '';

        if ($prefixed === [] && $kind === '') {
            return null;
        }

        return 'CREATE ' . ($kind !== '' ? $kind : ((bool) $index['unique'] ? 'UNIQUE ' : '')) . 'INDEX ' . $this->spelling->quote((string) $index['name'])
            . ' ON ' . $table . ' (' . implode(', ', array_map(fn (array $p): string => is_string($p['column'])
                ? $this->spelling->quote($p['column']) . ($p['prefix'] !== null ? '(' . (int) $p['prefix'] . ')' : '') . ((bool) $p['desc'] ? ' DESC' : '')
                : '(' . (string) $p['expr'] . ')' . ((bool) $p['desc'] ? ' DESC' : ''), array_values(array_filter($parts, 'is_array')))) . ')';
    }

    public function viewsSql(): string
    {
        return 'SELECT TABLE_NAME AS name, 0 AS materialized FROM information_schema.VIEWS
            WHERE TABLE_SCHEMA = COALESCE(?, DATABASE()) ORDER BY TABLE_NAME';
    }

    public function viewSql(): string
    {
        return 'SELECT VIEW_DEFINITION AS definition, 0 AS materialized, TABLE_SCHEMA AS `schema`, CHECK_OPTION AS check_option FROM information_schema.VIEWS
            WHERE TABLE_SCHEMA = COALESCE(?, DATABASE()) AND TABLE_NAME = ?';
    }

    public function viewText(array $view): string
    {
        // `db`.`t` for every table of the view's own database: the name alone means the same there
        return str_replace($this->spelling->quote((string) $view['schema']) . '.', '', (string) $view['definition']);
    }

    public function readType(array $column): ColumnType
    {
        $type = strtolower((string) $column['type']);
        $unsigned = str_contains($type, 'unsigned');
        $size = preg_match('/\((\d+)(?:,(\d+))?\)/', $type, $m) === 1 ? [(int) $m[1], isset($m[2]) ? (int) $m[2] : null] : [null, null];
        $base = trim((string) preg_replace('/\(.*\)|\bunsigned\b|\bzerofill\b/', '', $type));

        if ($type === 'tinyint(1)') {
            return ColumnType::boolean(); // BOOLEAN is stored so; a plain TINYINT shows no width
        }

        // a figure (docs/geometry.md): POINT, its SRID from SRS_ID; geomcollection is GeometryCollection
        $shapes = ['geometry' => null, 'point' => 'Point', 'linestring' => 'LineString', 'polygon' => 'Polygon', 'multipoint' => 'MultiPoint',
            'multilinestring' => 'MultiLineString', 'multipolygon' => 'MultiPolygon', 'geomcollection' => 'GeometryCollection', 'geometrycollection' => 'GeometryCollection'];

        if (array_key_exists($base, $shapes)) {
            return ColumnType::geometry($shapes[$base], is_numeric($column['srid'] ?? null) ? (int) $column['srid'] : null);
        }

        $result = match ($base) {
            'tinyint', 'smallint', 'mediumint', 'int', 'bigint' => ColumnType::integer(
                ['tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4, 'bigint' => 8][$base],
                $unsigned,
            ),
            'decimal' => ColumnType::decimal($size[0] ?? 10, $size[1] ?? 0),
            'float' => ColumnType::float(4),
            'double' => ColumnType::float(8),
            'varchar' => ColumnType::string($size[0]),
            'char' => ColumnType::string($size[0] ?? 1, true),
            'longtext' => ColumnType::string(),
            'tinytext' => ColumnType::string(bytes: 255),
            'text' => ColumnType::string(bytes: 65535),
            'mediumtext' => ColumnType::string(bytes: 16777215),
            'tinyblob' => ColumnType::bytes(255),
            'blob' => ColumnType::bytes(65535),
            'mediumblob' => ColumnType::bytes(16777215),
            'year' => ColumnType::year(),
            'bit' => ColumnType::bits($size[0] ?? 1),
            'enum' => ColumnType::enum(self::quoted((string) $column['type'])),
            'set' => ColumnType::set(self::quoted((string) $column['type'])),
            'date' => ColumnType::date(),
            'time' => ColumnType::time($size[0] ?? 0),
            'datetime' => ColumnType::dateTime(false, $size[0] ?? 0),
            'timestamp' => ColumnType::dateTime(true, $size[0] ?? 0),
            'json' => ColumnType::json(),
            'longblob' => ColumnType::bytes(),
            'varbinary' => ColumnType::bytes($size[0]),
            'binary' => ColumnType::bytes($size[0] ?? 1, true),
            default => ColumnType::raw((string) $column['type'], Sql::typeOf((string) $column['type'])),
        };

        return in_array($result->kind, [TypeKind::String, TypeKind::Enum], true) ? self::collated($result, (string) $column['collation']) : $result;
    }

    /** @return non-empty-list<string> the values of enum('a','b''c') */
    private static function quoted(string $type): array
    {
        preg_match_all("/'((?:[^']|'')*)'/", $type, $m);
        $values = array_map(static fn (string $value): string => str_replace("''", "'", $value), $m[1]);

        return $values === [] ? [''] : $values;
    }

    /** _as_cs, _bin: as written; _as_ci: case ignored; _ai_ci and the old _general_ci, _unicode_ci: case and accents. */
    private static function collated(ColumnType $type, string $collation): ColumnType
    {
        return match (true) {
            str_ends_with($collation, '_as_ci') => $type->caseInsensitive(),
            str_ends_with($collation, '_ci') => $type->caseInsensitive()->accentInsensitive(),
            default => $type,
        };
    }

    public function resultType(array $meta): SqlType
    {
        $type = $meta['native_type'] ?? null;

        return match (true) {
            $type === 'TINY' && ($meta['len'] ?? null) === 1 => SqlType::Boolean, // TINYINT(1), as the schema reads it
            in_array($type, ['TINY', 'SHORT', 'INT24', 'LONG', 'LONGLONG', 'YEAR'], true) => SqlType::Integer,
            $type === 'NEWDECIMAL' => SqlType::Numeric,
            in_array($type, ['FLOAT', 'DOUBLE'], true) => SqlType::Float,
            in_array($type, ['DATE', 'DATETIME', 'TIMESTAMP'], true) => SqlType::DateTime,
            $type === 'TIME' => SqlType::Time,
            in_array($type, ['VAR_STRING', 'STRING'], true) => SqlType::String,
            $type === 'JSON' => SqlType::Json,
            default => SqlType::Unknown, // BLOB is text or bytes, BIT is bytes: as the driver gave them
        };
    }

    public function readDefault(array $column, ColumnType $type, Table $table): ?Expression
    {
        $text = $column['default'];

        if (!is_string($text)) {
            return null;
        }

        // bytes, shown in hex: 0xFF
        if ($type->kind === TypeKind::Bytes && preg_match('/^0x((?:[0-9a-f]{2})*)$/iD', $text, $m) === 1) {
            return new Literal((string) hex2bin($m[1]), SqlType::String, bytes: true);
        }

        if (!str_contains(strtoupper((string) $column['extra']), 'DEFAULT_GENERATED')) {
            // a literal, written without quotes
            return match ($type->kind) {
                TypeKind::Boolean => new Literal($text !== '0'),
                TypeKind::Integer => new Literal((int) $text),
                TypeKind::Float => new Literal((float) $text),
                TypeKind::Decimal => new Literal(self::number($text), SqlType::Numeric),
                default => new Literal($text, $type->sqlType()),
            };
        }

        return preg_match('/^current_timestamp(\(\d\))?$/i', $text) === 1 ? new Now() : MySqlUuid::read($text) ?? $this->readCondition($text, $table);
    }

    /** '0.00' → 0, '12.50' → 12.5: the number as one would write it, the scale is the column's */
    private static function number(string $text): int|float|string
    {
        if (!is_numeric($text)) {
            return $text;
        }

        $trimmed = str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;

        return match (true) {
            preg_match('/^-?\d+$/', $trimmed) === 1 && (string) (int) $trimmed === $trimmed => (int) $trimmed,
            (string) (float) $trimmed === $trimmed => (float) $trimmed,
            default => $trimmed,
        };
    }

    public function readGenerated(array $column, ColumnType $type): ?array
    {
        return is_string($column['generated'] ?? null) ? [$column['generated'], str_contains(strtoupper((string) $column['extra']), 'STORED')] : null;
    }

    public function readCondition(string $sql, Table $table): Expression
    {
        $sql = MySqlBits::read(MySqlNumbers::read($sql));

        // information_schema escapes the whole text once more: _utf8mb4\'a\'
        if (preg_match("/_[a-z0-9]+\\\\'/i", $sql) === 1) {
            $sql = (string) preg_replace('/\\\\(.)/s', '$1', $sql);
        }

        // _utf8mb4'a' — the character set of a literal; in it \' and '' are a quote, \\ a backslash
        $plain = (string) preg_replace_callback(
            "/_[a-z0-9]+'((?:[^'\\\\]|\\\\.|'')*)'/is",
            static fn (array $m): string => "'" . str_replace("'", "''", (string) preg_replace_callback(
                "/\\\\(.)|''/s",
                static fn (array $e): string => isset($e[1]) ? (['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1a"][$e[1]] ?? $e[1]) : "'",
                $m[1],
            )) . "'",
            $sql,
        );

        try {
            return Sql::exprOver($plain, $table)->expression;
        } catch (SyntaxException) {
            return new RawSql($sql, 'mysql');
        }
    }

    public function readRange(ColumnType $type, string $check): ?ColumnType
    {
        return match (true) {
            // a limit in bytes between the TEXT sizes: (length(`x`) <= 1000)
            $type->kind === TypeKind::String && $type->bytes !== null && preg_match('/^\(length\(`[^`]+`\) <= (\d+)\)$/i', $check, $m) === 1
                => $type->limited(bytes: (int) $m[1]),
            $type->kind === TypeKind::Geometry && $type->shape === 'Polygon' && $type->srid === 0 && stripos($check, 'st_numinteriorrings(') !== false
                => ColumnType::solidPolygon(),
            $type->kind === TypeKind::Geometry && $type->shape === 'Polygon' && $type->srid === 0 && stripos($check, 'st_envelope(') !== false
                => ColumnType::box(),
            $type->kind === TypeKind::Geometry && $type->shape === 'LineString' && $type->srid === 0 && stripos($check, 'st_numpoints(') !== false
                => stripos($check, 'st_startpoint(') !== false ? ColumnType::line() : (stripos($check, 'st_endpoint(') !== false ? ColumnType::circle() : ColumnType::segment()),
            $type->kind === TypeKind::Geometry && $type->shape === null && $type->srid === 0 && stripos($check, 'st_isclosed(') !== false
                => ColumnType::path(),
            // an address of ours (MySqlInet): its CHECK reads it by INET6_NTOA; a cidr's masks it by UNHEX
            $type->kind === TypeKind::Bytes && $type->length === 17 && !$type->fixed && stripos($check, 'inet6_ntoa(') !== false
                => stripos($check, 'unhex(') !== false ? ColumnType::cidr() : ColumnType::inet(),
            $type->kind === TypeKind::String && in_array($type->length, [17, 23], true) && $type->fixed && stripos($check, 'regexp_like(') !== false
                => ColumnType::macaddr($type->length === 23 ? 8 : 6),
            $type->kind === TypeKind::String && $type->length === null && $type->bytes === null && preg_match('/^\(?json_valid\(`[^`]+`\)\)?$/i', $check) === 1
                => ColumnType::json(true),
            $type->kind === TypeKind::String && $type->length === 48 && !$type->fixed && stripos($check, MySqlDates::INTERVAL_TEXT) !== false
                => ColumnType::interval(),
            $type->kind === TypeKind::Json && stripos($check, 'json_schema_valid(') !== false => self::array($check),
            $type->kind === TypeKind::Integer && $type->bytes === 4 && self::between($check, MySqlDates::MONTHS) => ColumnType::months(),
            $type->kind === TypeKind::Integer && $type->bytes === 8 && self::between($check, MySqlDates::MICROSECONDS) => ColumnType::duration(),
            default => null,
        };
    }

    /** json_schema_valid(_utf8mb4'{…}',`x`): the array type of ours its schema describes (docs/arrays.md). */
    private static function array(string $check): ?ColumnType
    {
        // the schema is a quoted literal, its quotes escaped as information_schema writes them
        if (preg_match('/json_schema_valid\((?:_\w+)?\\\\?\'(\{.*\})\\\\?\'\s*,/is', $check, $m) !== 1) {
            return null;
        }

        return MySqlArrays::fromSchema(stripslashes(str_replace("''", "'", $m[1])));
    }

    /** (`x` between -(n) and n), as MySQL writes back a CHECK of ours. */
    private static function between(string $check, int $bound): bool
    {
        return preg_match('/^\(?`[^`]+` between -\(?' . $bound . '\)? and ' . $bound . '\)?$/i', trim($check)) === 1;
    }
}
