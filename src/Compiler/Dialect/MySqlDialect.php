<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\TypeKind;

/** MySQL 8.0. LATERAL needs 8.0.14, VALUES ROW(…) 8.0.19; below that VALUES becomes UNION ALL. */
final class MySqlDialect implements Dialect
{
    use MySqlReading;

    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     * @param bool $inTransaction the query runs in an open transaction: a FULLTEXT index sees only committed
     *        rows, so a search there reads the text itself (REGEXP_LIKE), without the index
     */
    public function __construct(
        private readonly string $version = '8.0.19',
        private readonly array $searchWords = [3, 84],
        private readonly bool $inTransaction = false,
    ) {
    }

    public function searchSeesUncommitted(): bool
    {
        return $this->inTransaction;
    }

    public function vectorSearch(string $vector, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $rank): string
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector (docs/search.md).');
    }

    public function spatialIndex(string $name, string $table, string $column, bool $nullable, ColumnType $type): string
    {
        if (in_array($type->kind, [TypeKind::Circle, TypeKind::Line], true)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no index of circles and endless lines: it keeps their numbers (docs/geometry.md).');
        }

        if ($nullable) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('MySQL\'s SPATIAL index takes no NULL: %s is to be NOT NULL (docs/geometry.md).', $column));
        }

        return 'CREATE SPATIAL INDEX ' . $this->quote($name) . ' ON ' . $table . ' (' . $this->quote($column) . ')';
    }

    public function vectorIndex(string $name, string $table, string $column): string
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector (docs/search.md).');
    }

    public function generatedClause(ColumnType $type): ?string
    {
        return null;
    }

    /**
     * occurrences: each match replaced by a mark (U+E000, private use), the marks counted — those the text
     * had of its own taken off. rank is PostgreSQL's: MATCH's weight depends on the other rows (docs/search.md).
     */
    public function textScore(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, string $measure): string
    {
        if ($measure === 'rank') {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'rank() is PostgreSQL\'s ts_rank; MySQL weighs a row by the other rows of the table: occurrences() is the same in both (docs/search.md).');
        }

        if ($search->language !== 'simple') {
            throw new \LogicException('occurrences() counts words as they are: a language is for search() and rank() (docs/search.md).');
        }

        $mark = "_utf8mb4 X'EE8080'";
        $marks = static fn (string $s): string => "(CHAR_LENGTH($s) - CHAR_LENGTH(REPLACE($s, $mark, '')))";
        $counts = [];

        foreach ($search->needed() as $words) {
            $this->searchTerm($words);

            foreach ($texts as $text) {
                $pattern = $param(self::wordPattern($words));
                $counts[] = 'COALESCE(' . $marks("REGEXP_REPLACE($text, $pattern, $mark, 1, 0, 'i')") . ' - ' . $marks($text) . ', 0)';
            }
        }

        return $counts === [] ? '0' : '(' . implode(' + ', $counts) . ')';
    }

    /**
     * MATCH … AGAINST in boolean mode (docs/search.md): the alternatives with a needed word as groups of one
     * AGAINST, one with none as NOT MATCH of its words. Only a column with a FULLTEXT index is searched, and
     * a word the index does not keep (too short, too long) would find nothing: E15 instead.
     */
    public function textMatch(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $columns): string
    {
        if (!$columns) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL searches the text only of a column with a FULLTEXT index (docs/search.md).');
        }

        if ($search->language !== 'simple') {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('Search in \'%s\': word forms of a language are PostgreSQL\'s alone (docs/search.md).', $search->language));
        }

        if ($search->isEmpty()) {
            return 'FALSE';
        }

        if ($this->inTransaction) {
            return $this->textRegex($texts, $search, $param);
        }

        $text = implode(', ', $texts);
        $present = count($texts) === 1 ? "$text IS NOT NULL" : '(' . implode(' IS NOT NULL OR ', $texts) . ' IS NOT NULL)';

        $groups = [];
        $without = [];

        foreach ($search->branches as $branch) {
            $needed = array_filter($branch, static fn (array $term): bool => !$term['negated']);
            $terms = array_map(fn (array $term): string => ($needed === [] ? '' : ($term['negated'] ? '-' : '+')) . $this->searchTerm($term['words']), $branch);

            if ($needed === []) {
                $without[] = implode(' ', $terms);
            } else {
                $groups[] = implode(' ', $terms);
            }
        }

        $parts = [];

        if ($groups !== []) {
            $against = count($groups) === 1 ? $groups[0] : implode(' ', array_map(static fn (string $g): string => '(' . $g . ')', $groups));
            $parts[] = "MATCH ($text) AGAINST (" . $param($against) . ' IN BOOLEAN MODE) > 0';
        }

        foreach ($without as $words) {
            $parts[] = "NOT (MATCH ($text) AGAINST (" . $param($words) . " IN BOOLEAN MODE) > 0) AND $present";
        }

        return count($parts) === 1 && $groups !== [] ? '(' . $parts[0] . ')' : '((' . implode(') OR (', $parts) . '))';
    }

    /**
     * The search read from the texts themselves, in a transaction (docs/search.md): each term a regular
     * expression of its words between word boundaries, without regard to case, found in any of the texts.
     *
     * @param non-empty-list<string> $texts
     * @param \Closure(string): string $param
     */
    private function textRegex(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param): string
    {
        $branches = array_map(fn (array $branch): string => implode(' AND ', array_map(function (array $term) use ($texts, $param): string {
            $this->searchTerm($term['words']); // the same words refused as with the index
            $found = implode(' OR ', array_map(
                static fn (string $text): string => "COALESCE(REGEXP_LIKE($text, " . $param(self::wordPattern($term['words'])) . ", 'i'), FALSE)",
                $texts,
            ));

            return ($term['negated'] ? 'NOT ' : '') . '(' . $found . ')';
        }, $branch)), $search->branches);

        return '(((' . implode(') OR (', $branches) . ')) AND (' . implode(' IS NOT NULL OR ', $texts) . ' IS NOT NULL))';
    }

    /** @param non-empty-list<string> $words the words in a row, between word boundaries */
    private static function wordPattern(array $words): string
    {
        return '(?<![\\p{L}\\p{N}_])' . implode('[^\\p{L}\\p{N}_]+', $words) . '(?![\\p{L}\\p{N}_])';
    }

    /** @param non-empty-list<string> $words */
    private function searchTerm(array $words): string
    {
        [$shortest, $longest] = $this->searchWords;

        foreach ($words as $word) {
            $length = mb_strlen($word);

            if ($length < $shortest || $length > $longest) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'MySQL full-text indexes keep words of %d to %d characters, "%s" would never be found: set innodb_ft_min_token_size '
                    . '(innodb_ft_max_token_size) on the server and rebuild the index (docs/search.md).',
                    $shortest,
                    $longest,
                    $word,
                ));
            }
        }

        return '"' . implode(' ', $words) . '"';
    }

    /**
     * Without stop words, which PostgreSQL's 'simple' does not drop: the setting counts when the index is built.
     *
     * @return non-empty-list<string>
     */
    public function fulltextIndex(string $name, string $table, array $columns, string $language): array
    {
        if ($language !== 'simple') {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A full-text index in \'%s\': word forms of a language are PostgreSQL\'s alone (docs/search.md).', $language));
        }

        return [
            'SET @preparer_stopwords = @@SESSION.innodb_ft_enable_stopword',
            'SET SESSION innodb_ft_enable_stopword = OFF',
            'CREATE FULLTEXT INDEX ' . $this->quote($name) . ' ON ' . $table . ' (' . implode(', ', array_map($this->quote(...), $columns)) . ')',
            'SET SESSION innodb_ft_enable_stopword = @preparer_stopwords',
        ];
    }

    public function family(): string
    {
        return 'mysql';
    }

    public function atLeast(string $version): bool
    {
        return version_compare($this->version, $version, '>=');
    }

    public function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    public function placeholder(int $number): string
    {
        return '?';
    }

    public function castType(SqlType $type): string
    {
        if ($type === SqlType::Unknown) {
            throw new PlacementException(PlacementError::TypeUnknown, 'A column of unknown type is cast.');
        }

        return match ($type) {
            SqlType::Integer, SqlType::Boolean => 'SIGNED',
            SqlType::Numeric => 'DECIMAL(65, 30)',
            SqlType::Float => 'DOUBLE',
            SqlType::String => 'CHAR',
            SqlType::DateTime => 'DATETIME',
            SqlType::Json => 'JSON',
            SqlType::Months, SqlType::Duration => 'SIGNED',
            SqlType::Interval => 'DECIMAL(65, 0)',
            SqlType::Array, SqlType::Range, SqlType::MultiRange => 'JSON',
            SqlType::Inet => 'CHAR', // the text form of queries (MySqlInet)
            SqlType::Set => 'UNSIGNED', // its bits (docs/set.md)
            SqlType::TextVector => throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector (docs/search.md).'),
            SqlType::Geometry, SqlType::Point, SqlType::SolidPolygon, SqlType::Path, SqlType::Segment, SqlType::Box, SqlType::Circle, SqlType::Line => throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL casts nothing to a figure: ST_GeomFromText(…) (docs/geometry.md).'),
        };
    }

    public function arraySort(string $array, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return MySqlArrays::sort($array, self::noMatrix($of));
    }

    /** PostgreSQL's matrix is its own: MySQL has no arrays but JSON (docs/arrays.md). */
    private static function noMatrix(\EugeneErg\Preparer\Expression\ArrayOf $of): \EugeneErg\Preparer\Expression\ArrayOf
    {
        for ($o = $of; $o !== null; $o = $o->nested() ? $o->inner() : null) {
            if ($o->matrix) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'A matrix is PostgreSQL\'s own: MySQL keeps arrays of arrays as JSON (docs/arrays.md).');
            }
        }

        return $of;
    }

    /**
     * MySQL 8.0 answers EXISTS / IN over a JSON_TABLE of the outer row wrongly when it makes them a
     * semijoin (an array with 'c' found in none): such a subquery is kept a subquery.
     */
    public function semijoin(string $query): string
    {
        return str_contains($query, 'JSON_TABLE(') ? (string) preg_replace('/^SELECT\b/', 'SELECT /*+ NO_SEMIJOIN() */', $query, 1) : $query;
    }

    public function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string
    {
        return MySqlArrays::unnest($arrays, array_map(self::noMatrix(...), $of), $alias, $values, $ordinality);
    }

    public function arrayType(\EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return 'JSON';
    }

    public function arrayValue(array $elements, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return MySqlArrays::value($elements, self::noMatrix($of));
    }

    public function divide(string $left, string $right): string
    {
        return "$left / $right";
    }

    /** LENGTH counts bytes in MySQL. */
    public function length(string $value): string
    {
        return "CHAR_LENGTH($value)";
    }

    /** CONCAT is NULL if any part is NULL in MySQL. */
    public function concat(array $parts): string
    {
        return 'CONCAT(' . implode(', ', $parts) . ')';
    }

    public function extract(DatePart $part, string $value): string
    {
        return "EXTRACT({$part->value} FROM $value)";
    }

    public function deleteFrom(string $table, string $alias): string
    {
        return 'DELETE ' . $alias . ' FROM ' . $table . ' AS ' . $alias;
    }

    public function limitOffset(?int $limit, int $offset): string
    {
        if ($offset === 0) {
            return $limit === null ? '' : ' LIMIT ' . $limit;
        }

        // MySQL has no OFFSET without LIMIT; this is the documented "no limit" value.
        return ' LIMIT ' . ($limit ?? '18446744073709551615') . ' OFFSET ' . $offset;
    }

    public function values(array $rows, array $columns): array
    {
        if (version_compare($this->version, '8.0.19', '>=')) {
            return [
                '(VALUES ' . implode(', ', array_map(static fn (array $r): string => 'ROW(' . implode(', ', $r) . ')', $rows)) . ')',
                ' (' . implode(', ', array_map($this->quote(...), $columns)) . ')',
            ];
        }

        $selects = [];

        foreach ($rows as $i => $row) {
            $cells = $i === 0
                ? array_map(fn (string $cell, string $column): string => $cell . ' AS ' . $this->quote($column), $row, $columns)
                : $row;
            $selects[] = 'SELECT ' . implode(', ', $cells);
        }

        return ['(' . implode(' UNION ALL ', $selects) . ')', ''];
    }

    /**
     * MySQL reads a number with a fraction or past 64 bits as a double: those are put back as DECIMAL, as
     * written (docs/functions.md, JSON numbers); a text with none is cast as it is.
     */
    public function exactJson(string $value, string $text): string
    {
        $json = "CAST($value AS JSON)";
        $numbers = JsonNumbers::inexact($text);

        if ($numbers === []) {
            return $json;
        }

        $sets = [];

        foreach ($numbers as $path => [$digits, $precision, $scale]) {
            $sets[] = $this->literal($path) . ', CAST(' . $this->literal($digits) . " AS DECIMAL($precision, $scale))";
        }

        return "JSON_SET($json, " . implode(', ', $sets) . ')';
    }

    /** Backslashes are escaped too: MySQL reads them as escapes unless NO_BACKSLASH_ESCAPES. */
    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $s) . "'");
    }

    public function columnType(ColumnType $type): string
    {
        return match ($type->kind) {
            TypeKind::Integer => ['', 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', '', '', '', 'BIGINT'][(int) $type->bytes]
                . ($type->unsigned ? ' UNSIGNED' : ''),
            TypeKind::Decimal => sprintf('DECIMAL(%d, %d)', $type->precision, $type->scale),
            TypeKind::Float => $type->bytes === 4 ? 'FLOAT' : 'DOUBLE',
            TypeKind::String => match (true) {
                $type->bytes !== null => self::sized($type->bytes, 'TEXT'),
                $type->length === null => 'LONGTEXT', // TEXT stops at 64 KB
                $type->fixed => sprintf('CHAR(%d)', $type->length),
                default => sprintf('VARCHAR(%d)', $type->length),
            } . ' COLLATE ' . $this->collation($type),
            TypeKind::Boolean => 'BOOLEAN',
            TypeKind::Date => 'DATE',
            TypeKind::Time => $type->timeZone
                ? throw new PlacementException(PlacementError::FeatureNotSupported, 'A time of day with a time zone: MySQL has none.')
                : 'TIME' . ($type->fraction === 0 ? '' : sprintf('(%d)', $type->fraction)),
            // TIMESTAMP keeps a moment (UTC inside, the session's zone outside); DATETIME a wall-clock time
            TypeKind::DateTime => ($type->timeZone ? 'TIMESTAMP' : 'DATETIME') . ($type->fraction === 0 ? '' : sprintf('(%d)', $type->fraction)),
            TypeKind::Json => $type->verbatim ? 'LONGTEXT COLLATE utf8mb4_bin' : 'JSON', // JSON would normalize the text
            // no interval type: a number, and a CHECK of ours that says which (read back into the type)
            TypeKind::Months => 'INT',
            TypeKind::Duration => 'BIGINT',
            TypeKind::Interval => 'VARCHAR(48)', // '14 93784.000007': months, seconds
            TypeKind::Set => 'SET(' . implode(', ', array_map($this->literal(...), $type->values)) . ')',
            TypeKind::Inet, TypeKind::Cidr => 'VARBINARY(17)', // the address's bytes and the mask's (MySqlInet)
            TypeKind::Range, TypeKind::MultiRange => 'JSON', // a JSON value of ours (MySqlRanges, MySqlMultiRanges), kept by a CHECK
            TypeKind::Array => $type->matrix
                ? throw new PlacementException(PlacementError::FeatureNotSupported, 'A matrix is PostgreSQL\'s own: in MySQL an array of arrays is Column::array(Column::array(…)) (docs/arrays.md).')
                : 'JSON', // a JSON array; its elements kept by a CHECK of ours (typeCheck)
            TypeKind::Uuid => 'CHAR(36) COLLATE utf8mb4_0900_as_ci', // PostgreSQL reads 'A1…' and 'a1…' as one uuid
            TypeKind::Bytes => match (true) {
                $type->length === null => 'LONGBLOB',
                !$type->fixed && in_array($type->length, self::SIZES, true) => self::sized($type->length, 'BLOB'),
                $type->fixed => sprintf('BINARY(%d)', $type->length),
                default => sprintf('VARBINARY(%d)', $type->length),
            },
            TypeKind::Year => 'YEAR',
            TypeKind::Bits => sprintf('BIT(%d)', $type->length),
            TypeKind::Money => 'DECIMAL(19, 2)',
            TypeKind::Macaddr => ($type->bytes === 8 ? 'CHAR(23)' : 'CHAR(17)') . ' COLLATE utf8mb4_bin', // one spelling, kept by writeColumn and a CHECK
            TypeKind::Enum => 'ENUM(' . implode(', ', array_map($this->literal(...), $type->values)) . ') COLLATE ' . $this->collation($type),
            TypeKind::Raw => (string) $type->raw,
            // the words of a text with their places: in MySQL its FULLTEXT index, no value (docs/search.md)
            TypeKind::Point => 'POINT SRID 0',
            TypeKind::SolidPolygon => 'POLYGON SRID 0', // its holes refused by a CHECK
            // a closed one is the only line of a MULTILINESTRING: JSON would lose the last digit of a coordinate
            TypeKind::Path => 'GEOMETRY SRID 0',
            TypeKind::Segment, TypeKind::Circle, TypeKind::Line => 'LINESTRING SRID 0',
            TypeKind::Box => 'POLYGON SRID 0',
            // POINT SRID 4326: the SRID kept with the type, as SHOW CREATE TABLE writes it
            TypeKind::Geometry => !in_array($type->dimension, [Dimension::XY, Dimension::Any], true) ? throw self::flat() : strtoupper($type->shape ?? 'Geometry') . ($type->srid === null ? '' : ' SRID ' . $type->srid),
            TypeKind::TextVector => throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector: Sql::search() over the text columns, with a FULLTEXT index of them (docs/search.md).'),
        };
    }

    /** TINY…, plain, MEDIUM… and LONG… TEXT or BLOB: the bytes each holds */
    private const SIZES = [255, 65535, 16777215];

    /** The bounds of an interval column, which mark it as one (the standard's YEAR(4) TO MONTH, DAY(8) TO SECOND(6)). */
    public const MONTHS = 119999;

    public const MICROSECONDS = 8639999999999999999;

    /** A mixed interval's text: months, then seconds to the microsecond. */
    public const INTERVAL_TEXT = '^-?[0-9]+ -?[0-9]+[.][0-9]{6}$';

    private const SHIFT = '100000000000000000000';

    /** The smallest TEXT / BLOB that holds $bytes; a CHECK keeps a limit between the sizes. */
    private static function sized(int $bytes, string $family): string
    {
        foreach (array_combine(self::SIZES, ['TINY', '', 'MEDIUM']) as $size => $prefix) {
            if ($bytes <= $size) {
                return $prefix . $family;
            }
        }

        return 'LONG' . $family;
    }

    public function readColumn(ColumnType $type, string $sql): string
    {
        return match ($type->kind) {
            TypeKind::Bits => "($sql + 0)", // BIT comes as bytes otherwise
            TypeKind::Inet, TypeKind::Cidr => MySqlInet::read($sql),
            // its bits, as an unsigned number: | 0 — + 0 gives a double, which drops bits of a set of 64 values
            TypeKind::Set => "($sql | 0)",
            TypeKind::Interval => "(CAST(SUBSTRING_INDEX($sql, ' ', 1) AS DECIMAL(65, 0)) * " . self::SHIFT
                . " + CAST(ROUND(CAST(SUBSTRING_INDEX($sql, ' ', -1) AS DECIMAL(30, 6)) * 1000000) AS DECIMAL(65, 0)))",
            default => $sql,
        };
    }

    public function writeColumn(ColumnType $type, string $sql): string
    {
        if ($type->kind === TypeKind::Inet || $type->kind === TypeKind::Cidr) {
            return MySqlInet::write($sql, $type->kind === TypeKind::Cidr, self::fail(...));
        }

        if ($type->kind === TypeKind::Interval) {
            return "CONCAT(" . self::intervalMonths($sql) . ", ' ', CAST(" . self::intervalTime($sql) . ' / 1000000 AS DECIMAL(30, 6)))';
        }

        if ($type->kind !== TypeKind::Macaddr) {
            return $sql;
        }

        // PostgreSQL takes 08-00-2B-01-02-03, 0800.2b01.0203, 08002b010203…: the hex digits, then 08:00:2b:01:02:03;
        // of 8 bytes, a 6-byte one with ff:fe in its middle (EUI-64), as macaddr8 takes it
        $hex = "LOWER(REGEXP_REPLACE($sql, '[^0-9A-Fa-f]', ''))";

        if ($type->bytes === 8) {
            $hex = "IF(LENGTH($hex) = 12, CONCAT(LEFT($hex, 6), 'fffe', RIGHT($hex, 6)), $hex)";
        }

        return "IF($sql IS NULL, NULL, CONCAT_WS(':', " . implode(', ', array_map(
            static fn (int $i): string => "SUBSTR($hex, $i, 2)",
            $type->bytes === 8 ? [1, 3, 5, 7, 9, 11, 13, 15] : [1, 3, 5, 7, 9, 11],
        )) . '))';
    }

    public function enumSort(string $value, array $values): string
    {
        return $value; // an ENUM sorts by its list already
    }

    private const CASE_SENSITIVE = 'utf8mb4_0900_as_cs';

    /** Strings compare as in PostgreSQL and PHP unless the type says otherwise: the server's default would not. */
    private function collation(ColumnType $type): string
    {
        return match (true) {
            !$type->caseInsensitive && !$type->accentInsensitive => self::CASE_SENSITIVE,
            !$type->accentInsensitive => 'utf8mb4_0900_as_ci',
            $type->caseInsensitive => 'utf8mb4_0900_ai_ci',
            default => throw new PlacementException(PlacementError::FeatureNotSupported, 'Accents ignored but case kept: MySQL has no such collation.'),
        };
    }

    public function typeCheck(ColumnType $type, string $column): ?string
    {
        return match (true) {
            // TEXT holds 65535 bytes; a limit between the sizes is a CHECK
            $type->kind === TypeKind::String && $type->bytes !== null && !in_array($type->bytes, [...self::SIZES, 4294967295], true)
                => sprintf('LENGTH(%s) <= %d', $column, $type->bytes),
            $type->kind === TypeKind::Inet || $type->kind === TypeKind::Cidr => MySqlInet::check($column, $type->kind === TypeKind::Cidr),
            $type->kind === TypeKind::SolidPolygon => sprintf('ST_NumInteriorRings(%s) = 0', $column),
            // a rectangle is the polygon of its own bounds, written in one order of corners
            $type->kind === TypeKind::Box => sprintf('%1$s = ST_Envelope(%1$s)', $column),
            // x y, r 0 and a b, c 0: the numbers exact (docs/geometry.md)
            $type->kind === TypeKind::Circle => sprintf('ST_NumPoints(%1$s) = 2 AND ST_Y(ST_EndPoint(%1$s)) = 0 AND ST_X(ST_EndPoint(%1$s)) >= 0', $column),
            $type->kind === TypeKind::Line => sprintf('ST_NumPoints(%1$s) = 2 AND ST_Y(ST_EndPoint(%1$s)) = 0 AND (ABS(ST_X(ST_StartPoint(%1$s))) > 0.000001 OR ABS(ST_Y(ST_StartPoint(%1$s))) > 0.000001)', $column),
            $type->kind === TypeKind::Segment => sprintf('ST_NumPoints(%s) = 2', $column),
            $type->kind === TypeKind::Path => sprintf(
                "ST_GeometryType(%1\$s) = 'LINESTRING' OR (ST_GeometryType(%1\$s) = 'MULTILINESTRING' AND ST_NumGeometries(%1\$s) = 1 AND ST_IsClosed(%1\$s) = 1)",
                $column,
            ),
            $type->kind === TypeKind::Macaddr => sprintf("REGEXP_LIKE(%s, '^([0-9a-f]{2}:){%d}[0-9a-f]{2}$', 'c')", $column, $type->bytes === 8 ? 7 : 5),
            $type->kind === TypeKind::Json && $type->verbatim => sprintf('JSON_VALID(%s)', $column),
            // the standard's bounds: 9999 years of months; 99999999 days of microseconds
            $type->kind === TypeKind::Months => sprintf('%s BETWEEN %d AND %d', $column, -self::MONTHS, self::MONTHS),
            $type->kind === TypeKind::Duration => sprintf('%s BETWEEN %d AND %d', $column, -self::MICROSECONDS, self::MICROSECONDS),
            $type->kind === TypeKind::Interval => sprintf("REGEXP_LIKE(%s, '%s')", $column, self::INTERVAL_TEXT),
            $type->kind === TypeKind::Array => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->literal(MySqlArrays::schema($type)), $column),
            in_array($type->kind, [TypeKind::Range, TypeKind::MultiRange], true) => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->literal(MySqlArrays::rangeSchema($type)), $column),
            default => null,
        };
    }

    public function identityClause(): string
    {
        return 'AUTO_INCREMENT';
    }

    /** TEXT, BLOB and JSON take a default only as an expression in parentheses (8.0.13+). */
    public function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        if ($isNow) {
            // the default's fractions must be the column's: DATETIME(6) takes CURRENT_TIMESTAMP(6)
            return 'DEFAULT CURRENT_TIMESTAMP' . ((int) $type->fraction > 0 ? '(' . $type->fraction . ')' : '');
        }

        $blob = self::isBlob($type);

        return 'DEFAULT ' . ($isLiteral && !$blob ? $value : '(' . $value . ')');
    }

    public function checkKeyType(ColumnType $type, string $column): void
    {
        if (self::isBlob($type)) {
            throw new PlacementException(
                PlacementError::FeatureNotSupported,
                sprintf('MySQL cannot build a key on "%s" (TEXT, BLOB or JSON) without a prefix length: make it varchar(n).', $column),
            );
        }
    }

    public function supports(DdlFeature $feature): bool
    {
        return match ($feature) {
            DdlFeature::CheckConstraints => version_compare($this->version, '8.0.16', '>='),
            DdlFeature::DropConstraintByName => version_compare($this->version, '8.0.19', '>='),
            DdlFeature::RenameWithOtherChanges => true,
            DdlFeature::MaterializedViews, DdlFeature::Cascade, DdlFeature::IndexIfExists, DdlFeature::PartialIndexes, DdlFeature::IndexNullsOrder,
            DdlFeature::ReplaceMaterializedView, DdlFeature::SetDefaultAction, DdlFeature::DropSchemaRestrict => false,
        };
    }

    public function truncate(string $table, bool $restartIdentity, bool $cascade): string
    {
        if (!$restartIdentity) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL always restarts AUTO_INCREMENT on TRUNCATE.');
        }

        if ($cascade) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'TRUNCATE … CASCADE.');
        }

        return 'TRUNCATE TABLE ' . $table;
    }

    public function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        if ($ifExists) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP INDEX IF EXISTS.');
        }

        return 'DROP INDEX ' . $this->quote($index) . ' ON ' . $table;
    }

    public function dropConstraint(Constraint|string $constraint, string $table): string
    {
        if (is_string($constraint)) {
            if (!$this->supports(DdlFeature::DropConstraintByName)) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP CONSTRAINT by name before MySQL 8.0.19: give the constraint itself.');
            }

            return 'DROP CONSTRAINT ' . $this->quote($constraint);
        }

        $name = $this->quote($constraint->nameIn($table));

        return match ($constraint->kind) {
            ConstraintKind::PrimaryKey => 'DROP PRIMARY KEY',
            ConstraintKind::Unique => 'DROP INDEX ' . $name,
            ConstraintKind::ForeignKey => 'DROP FOREIGN KEY ' . $name,
            ConstraintKind::Check => 'DROP CHECK ' . $name,
        };
    }

    /** MySQL changes a column by writing it anew. */
    public function generatedValue(ColumnType $type, string $sql): string
    {
        return $this->writeColumn($type, $sql);
    }

    public function generatedColumn(string $expression, bool $stored): string
    {
        return "GENERATED ALWAYS AS ($expression) " . ($stored ? 'STORED' : 'VIRTUAL');
    }

    public function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array
    {
        return ['MODIFY COLUMN ' . $definition];
    }

    /** Qualified, or MySQL would move the table into the default database. */
    public function renameTo(string $name, ?string $schema): string
    {
        return ($schema === null ? '' : $this->quote($schema) . '.') . $this->quote($name);
    }

    public function nullSafeEquals(string $left, string $right): string
    {
        return "$left <=> $right";
    }

    public function withMaterialized(bool $once): string
    {
        return '';
    }

    public function random(): string
    {
        return 'RAND()';
    }

    public function call(Func $fn, ?string $option, array $args, array $types): string
    {
        $a = $args[0] ?? '';
        $b = $args[1] ?? '';

        if (str_starts_with($fn->value, 'range_')) {
            return MySqlRanges::call($fn, (string) $option, $args, self::fail(...));
        }

        if (str_starts_with($fn->value, 'inet_')) {
            return MySqlInet::call($fn, $args, self::fail(...));
        }

        if (str_starts_with($fn->value, 'circle_') || $fn === Func::LineDistance) {
            return self::roundCall($fn, $option, $args);
        }

        // figures (docs/geometry.md): MySQL measures by the SRID itself — metres on the Earth
        if (str_starts_with($fn->value, 'geo_')) {
            // a path of a column as it is stored: a closed one measures the same there, and its index serves
            [$a, $b] = array_map(static fn (string $x): string => (string) preg_replace(
                '/^IF\(ST_NumGeometries\(((?:`(?:[^`]|``)+`\.)?`(?:[^`]|``)+`)\) = 1, ST_GeometryN\(\1, 1\), \1\)$/',
                '$1',
                $x,
            ), [$a, $b]);

            return match ($fn) {
                Func::GeoDistance => "ST_Distance($a, $b)",
                // the radius PostGIS takes for its sphere; MySQL's own default differs by 20 m
                Func::GeoSphereDistance => in_array($option, ['plane', 'points'], true)
                    ? throw new PlacementException(PlacementError::FeatureNotSupported, 'sphereDistance() is on the Earth: SRID 4326 (docs/geometry.md).')
                    : "ST_Distance_Sphere($a, $b, 6371008.7714)",
                // 0 for what has no area (no length), as PostGIS; MySQL alone fails (gives NULL). A collection
                // fails in both: MySQL does not add its parts up
                Func::GeoArea => "CASE WHEN ST_GeometryType($a) IN ('POINT', 'MULTIPOINT', 'LINESTRING', 'MULTILINESTRING') THEN 0 ELSE ST_Area($a) END",
                Func::GeoLength => "CASE ST_GeometryType($a) WHEN 'LINESTRING' THEN ST_Length($a) WHEN 'MULTILINESTRING' THEN ST_Length($a)"
                    . " WHEN 'GEOMCOLLECTION' THEN " . self::fail("CONCAT('MySQL has no length of a GEOMETRYCOLLECTION', LEFT(ST_GeometryType($a), 0))", 'DOUBLE')
                    . " ELSE CHAR_LENGTH(ST_GeometryType($a)) * 0 END",
                Func::GeoContains => "ST_Contains($a, $b)",
                Func::GeoIntersects => "ST_Intersects($a, $b)",
                // the SPATIAL index finds what meets a circle around the second (a polygon of 32 sides drawn
                // inside it, so 1% wider); the distance then decides
                Func::GeoWithinDistance => "(ST_Intersects($a, ST_Buffer($b, {$args[2]} * 1.01)) AND ST_Distance($a, $b) <= {$args[2]})",
                // x before y: on the Earth ST_X is the latitude; with the SRID set to 0 the stored order shows
                Func::GeoX => "ST_X(ST_SRID($a, 0))",
                Func::GeoY => "ST_Y(ST_SRID($a, 0))",
                Func::GeoSrid => "ST_SRID($a)",
                Func::GeoFlat => $a,
                Func::GeoAs => $option === Dimension::XY->value ? $a : throw self::flat(),
                Func::GeoZ, Func::GeoM, Func::GeoDistance3d => throw self::flat(),
                default => throw new \LogicException('Not a function of figures: ' . $fn->value),
            };
        }

        if (str_starts_with($fn->value, 'set_')) {
            [$a, $b] = array_pad($args, 2, 'NULL');

            return match ($fn) {
                // a signed number of 64 bits as its bits: a negative one wraps
                Func::SetMask => "CAST($a AS UNSIGNED)",
                Func::SetHasAny => "(($a & $b) <> 0)",
                Func::SetHasAll => "(($a & $b) = $b)",
                Func::SetWith => "($a | $b)",
                Func::SetWithout => "($a & ~$b)",
                Func::SetCount => "BIT_COUNT($a)",
                default => throw new \LogicException('Not a set function: ' . $fn->value),
            };
        }

        if (str_starts_with($fn->value, 'array_')) {
            $parts = explode('|', (string) $option);
            [$type, $decimal] = \EugeneErg\Preparer\Expression\ArrayOf::fromOption($parts[0]);
            $of = self::noMatrix(\EugeneErg\Preparer\Expression\ArrayOf::parse($parts[0]));
            self::noMatrix(\EugeneErg\Preparer\Expression\ArrayOf::parse($parts[1] ?? $parts[0]));

            if ($fn === Func::ArrayToJson) {
                return MySqlArrays::export($a, $of);
            }

            if ($fn === Func::ArrayFromJson) {
                return MySqlArrays::import($a, $of, self::fail(...));
            }

            if ($of->nested()) {
                return $fn === Func::ArrayCast
                    ? MySqlArrays::castNested($a, $of, \EugeneErg\Preparer\Expression\ArrayOf::parse($parts[1] ?? $parts[0]))
                    : MySqlArrays::nested($fn, $of, $args, self::fail(...));
            }

            return $fn === Func::ArrayCast
                ? MySqlArrays::cast($a, $type, $decimal, ...\EugeneErg\Preparer\Expression\ArrayOf::fromOption($parts[1] ?? $parts[0]))
                : (MySqlArrays::call($fn, $type, $decimal, $args, self::fail(...)) ?? throw new \LogicException('No array function ' . $fn->value));
        }

        return match ($fn) {
            // MySQL's LIKE follows the column's collation; lower case on both sides is case-insensitive in any
            Func::IsNotTrue => "($a) IS NOT TRUE",
            Func::Same => '(' . $this->nullSafeEquals($a, $b) . ')',
            Func::Ilike => "(LOWER($a) LIKE LOWER($b))",
            // match type 'c' as well: without it the collation decides the case
            Func::RegexMatch => "REGEXP_LIKE($a, $b, '" . ($option === 'i' ? 'i' : 'c') . "')",
            Func::RegexReplace => "REGEXP_REPLACE($a, $b, " . $this->literal(substr((string) $option, 1)) . ", 1, 0, '" . (str_starts_with((string) $option, 'i') ? 'i' : 'c') . "')",
            // a figure from its WKB: x before y, longitude before latitude on the Earth (docs/geometry.md)
            // a point of a plane is a figure like the others here
            Func::PointValue => "POINT(CAST($a AS DOUBLE), CAST($b AS DOUBLE))",
            Func::PointToGeometry, Func::GeometryToPoint => $a,
            // a closed path as its line, the first point also the last
            Func::PlaneToGeometry => $option === SqlType::Path->value ? "IF(ST_NumGeometries($a) = 1, ST_GeometryN($a, 1), $a)" : $a,
            Func::PathIsClosed => "(ST_GeometryType($a) = 'MULTILINESTRING')",
            Func::PlaneValue => match ($option) {
                'polygon', 'box', 'closed' => 'ST_GeomFromText(CONCAT(' . ($option !== 'closed' ? "'POLYGON(('" : "'MULTILINESTRING(('") . ", $a, ',', SUBSTRING_INDEX($a, ',', 1), '))'))",
                default => "ST_GeomFromText(CONCAT('LINESTRING(', $a, ')'))",
            },
            Func::GeometryValue => $option !== null ? throw self::flat() : "ST_GeomFromWKB(UNHEX($a), $b, 'axis-order=long-lat')",
            Func::RegexSubstr => "REGEXP_SUBSTR($a, $b, 1, 1, '" . ($option === 'i' ? 'i' : 'c') . "')",
            // GREATEST/LEAST are NULL when any value is NULL in MySQL; PostgreSQL skips NULLs: each value
            // stands in for itself or, when NULL, for the others
            Func::Greatest, Func::Least => strtoupper($fn->value) . '(' . implode(', ', array_map(
                static fn (int $i): string => count($args) === 1 ? $args[0] : 'COALESCE(' . implode(', ', [$args[$i], ...array_values(array_diff_key($args, [$i => true]))]) . ')',
                array_keys($args),
            )) . ')',
            Func::Cast => $this->cast($a, $types[0] ?? null, (string) $option),
            Func::JsonGet => array_reduce(
                array_keys(array_slice($args, 1)),
                static fn (string $json, int $i): string => ($types[$i + 1] ?? null) === SqlType::Integer
                    // $[0] of what is not an array is the value itself in MySQL: NULL, as in PostgreSQL
                    ? "IF(JSON_TYPE($json) = 'ARRAY', JSON_EXTRACT($json, CONCAT('\$[', {$args[$i + 1]}, ']')), NULL)"
                    : "JSON_EXTRACT($json, CONCAT('\$.', JSON_QUOTE({$args[$i + 1]})))",
                $a,
            ),
            Func::JsonNumber => self::jsonCast($a, 'number', "CAST($a AS DECIMAL(65, 30))", 'numeric', 'DECIMAL(65, 30)'),
            Func::JsonBool => self::jsonCast($a, 'boolean', "$a = CAST('true' AS JSON)", 'boolean', 'SIGNED'),
            Func::JsonValue => self::jsonValue($a, array_slice($args, 1), array_slice($types, 1), self::jsonOption($option)),
            Func::JsonExists => self::jsonExists($a, array_slice($args, 1), array_slice($types, 1), self::jsonOption($option)),
            Func::JsonQuery => self::jsonQuery($a, array_slice($args, 1), array_slice($types, 1), self::jsonOption($option)),
            Func::IsJson => self::isJson($a, (string) $option),
            Func::JsonKind => self::jsonKind($a),
            Func::CurrentDate => 'CURRENT_DATE',
            Func::Position => "POSITION($a IN $b)",
            Func::DateTrunc => match ($option) {
                'week' => "CAST(DATE($a) - INTERVAL WEEKDAY($a) DAY AS DATETIME)",
                'quarter' => "CAST(MAKEDATE(YEAR($a), 1) + INTERVAL (QUARTER($a) - 1) QUARTER AS DATETIME)",
                default => "CAST(DATE_FORMAT($a, '" . [
                    'second' => '%Y-%m-%d %H:%i:%s',
                    'minute' => '%Y-%m-%d %H:%i:00',
                    'hour' => '%Y-%m-%d %H:00:00',
                    'day' => '%Y-%m-%d 00:00:00',
                    'month' => '%Y-%m-01 00:00:00',
                    'year' => '%Y-01-01 00:00:00',
                ][$option ?? 'day'] . "') AS DATETIME)",
            },
            Func::AddInterval => $option === 'interval' ? self::addMixed($a, $b) : self::addInterval($a, $b, (string) $option),
            Func::IntervalOf => $option === 'months' ? "(CAST($a AS DECIMAL(65, 0)) * " . self::SHIFT . ')' : "CAST($a AS DECIMAL(65, 0))",
            Func::IntervalMonths => self::intervalMonths($a),
            Func::IntervalTime => self::intervalTime($a),
            Func::IntervalCompare => IntervalOrder::compare((string) $option, $a, $b, 'DECIMAL(65, 0)', self::monthDays(...)),
            Func::Whole => "CASE WHEN $a = TRUNCATE($a, 0) THEN CAST($a AS SIGNED) ELSE CAST(UUID_TO_BIN(CONCAT('not a whole number of months: ', $a)) AS SIGNED) END",
            Func::Diff => match ($option) {
                'month', 'quarter', 'year' => WholeMonths::diff(self::months($b, $a), (string) $option, 'DIV'),
                'interval' => IntervalOrder::period($b, $a, self::months(...), static fn (string $later, string $earlier, string $months): string
                    => "TIMESTAMPDIFF(MICROSECOND, ($earlier + INTERVAL $months MONTH), $later)", 'DECIMAL(65, 0)'),
                default => 'TIMESTAMPDIFF(' . strtoupper((string) $option) . ", $b, $a)", // whole units elapsed; MICROSECOND: exact
            },
            Func::DayOfWeek => "(WEEKDAY($a) + 1)",
            default => strtoupper($fn->value) . '(' . implode(', ', $args) . ')',
        };
    }

    public function stringAgg(string $value, string $separator, array $order, ?string $filter): string
    {
        if ($filter !== null) {
            $distinct = str_starts_with($value, 'DISTINCT ') ? 'DISTINCT ' : '';
            $value = $distinct . 'CASE WHEN ' . $filter . ' THEN ' . substr($value, strlen($distinct)) . ' END';
        }

        return 'GROUP_CONCAT(' . $value . ($order === [] ? '' : ' ORDER BY ' . implode(', ', $order)) . ' SEPARATOR ' . $separator . ')';
    }

    public function arrayAgg(string $value, array $order, \EugeneErg\Preparer\Expression\ArrayOf $of, ?string $filter): string
    {
        return MySqlArrays::aggregate($value, $order, self::noMatrix($of), $filter);
    }

    /** A boolean is 0 or 1 here: all true is the least of them, any true the greatest. */
    public function boolAggregate(bool $and): string
    {
        return $and ? 'MIN' : 'MAX';
    }

    /** GROUP_CONCAT stops at group_concat_max_len (1024 by default): lifted for this statement only. */
    public function longConcatHint(): string
    {
        return '/*+ SET_VAR(group_concat_max_len = 4294967295) */';
    }

    public function orderItem(Writing\SortKey $key): string
    {
        // MySQL's own: NULL less than any value; no NULLS FIRST / LAST, so x IS NULL goes first where it differs
        $own = $key->descending ? Nulls::Last : Nulls::First;
        $plain = $key . ($key->descending ? ' DESC' : '');
        // a grouped expression is known by itself, not inside x IS NULL; of a DISTINCT query — by its name
        $test = $key->grouped ? 'ANY_VALUE(' . $key->sql . ')' : $key->listed ?? $key->sql;

        return $key->nulls === $own || !$key->nullable ? $plain : $test . ' IS NULL' . ($key->nulls === Nulls::First ? ' DESC' : '') . ', ' . $plain;
    }

    /** MySQL's ENUM is in the column: no type of its own. */
    public function columnTypes(ColumnType $type): array
    {
        return ['create' => [], 'drop' => []];
    }

    public function retypeEnum(string $table, string $column, ColumnType $type): array
    {
        return [];
    }

    public function inetSort(string $inet): string
    {
        return MySqlInet::sort($inet);
    }

    public function enumPositions(string $array, array $values): string
    {
        $field = 'FIELD(j.e, ' . implode(', ', array_map($this->literal(...), $values)) . ')';

        // in their order: JSON_ARRAYAGG of a window ordered by the elements' numbers
        return "(SELECT CASE WHEN q.a IS NULL THEN NULL ELSE COALESCE((SELECT JSON_ARRAYAGG(CASE WHEN j.e IS NULL THEN NULL ELSE $field END)"
            . " OVER (ORDER BY j.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) FROM JSON_TABLE(q.a, '\$[*]' COLUMNS (n FOR ORDINALITY, e VARCHAR(16383) PATH '\$')) AS j LIMIT 1), JSON_ARRAY()) END"
            . " FROM (SELECT (SELECT $array) AS a) AS q)";
    }

    public function setSort(string $set): string
    {
        return $set; // an unsigned number
    }

    public function rangeAgg(string $value, \EugeneErg\Preparer\Expression\RangeOf $of, ?string $filter): string
    {
        return MySqlMultiRanges::aggregate($filter === null ? $value : "CASE WHEN $filter THEN $value END", $of);
    }

    public function unnestRanges(string $multirange, string $alias, string $value, string $ordinality): string
    {
        return MySqlMultiRanges::unnest($multirange, $alias, $value, $ordinality);
    }

    public function rangeSort(string $range, \EugeneErg\Preparer\Expression\RangeOf $of): string
    {
        return $of->multi ? MySqlMultiRanges::sort($range, $of) : MySqlRanges::sort($range, $of);
    }

    /**
     * CAST(x AS type) (docs/functions.md, Conversions); $option — as Expression\Cast writes it. MySQL's own CAST never
     * fails: '12abc' is 12, '' is 0, what does not fit is the nearest that does, a wrong date is NULL. Of a known type
     * it fails here as in PostgreSQL; of an unknown one it is MySQL's own.
     */
    private function cast(string $a, ?SqlType $from, string $option): string
    {
        [$name, $detail] = [...explode(':', $option), ''];
        $to = SqlType::from($name);

        if ($to === SqlType::Inet) {
            return MySqlInet::cast($a, self::fail(...));
        }

        $type = match (true) {
            $to === SqlType::Numeric && $detail !== '' => "DECIMAL($detail)",
            $to === SqlType::Float && $detail !== '' => 'FLOAT',
            $to === SqlType::String && $detail !== '' => "CHAR($detail)",
            $to === SqlType::DateTime => $detail === 'date' ? 'DATE' : 'DATETIME' . ($detail === '0' ? '' : '(' . ($detail === '' ? '6' : $detail) . ')'),
            default => $this->castType($to),
        };
        $cast = "CAST($a AS $type)";
        $number = in_array($from, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true);

        if ($to === SqlType::String && ($from === SqlType::Boolean || $from === SqlType::DateTime)) {
            $text = $from === SqlType::Boolean
                ? "CASE WHEN $a THEN 'true' WHEN NOT $a THEN 'false' END" // PostgreSQL's text of a boolean
                : "DATE_FORMAT($a, '%Y-%m-%d %H:%i:%s')"; // Y-m-d H:i:s whatever fractions the column keeps

            return $detail === '' ? $text : "CAST($text AS $type)";
        }

        if ($to === SqlType::Boolean && $number) {
            return "($a <> 0)";
        }

        // an enum is its number to a CAST: its text first
        $text = "CAST($a AS CHAR)";
        // of constants alone MySQL would compute the failure beforehand, even where it is not reached: RAND() is no constant
        $late = str_contains($a, '`') ? '' : ', LEFT(RAND(), 0)';
        $fails = static fn (string $name): string => self::fail("CONCAT('invalid input for type $name: ', $text$late)", $to === SqlType::Boolean || $to === SqlType::Integer ? 'SIGNED' : $type);
        $checked = static fn (string $fits, string $value, string $name): string => "CASE WHEN $a IS NULL THEN NULL WHEN $fits THEN $value ELSE " . $fails($name) . ' END';

        if ($to === SqlType::Integer && ($from === SqlType::String || $number && ($from !== SqlType::Integer || str_ends_with($detail, '!') || $detail === '2'))) {
            [$min, $max] = \EugeneErg\Preparer\Schema\ColumnType::integer($detail === '' ? 4 : (int) $detail)->range();

            return $from === SqlType::String
                ? $checked("REGEXP_LIKE($text, '^[[:space:]]*[+-]?[0-9]+[[:space:]]*$') AND CAST($text AS DECIMAL(65, 0)) BETWEEN $min AND $max", "CAST($text AS SIGNED)", 'integer')
                : $checked("ROUND($a) BETWEEN $min AND $max", $cast, 'integer');
        }

        if (($to === SqlType::Numeric || $to === SqlType::Float) && ($from === SqlType::String || $number && $detail !== '' && $to === SqlType::Numeric)) {
            $fits = $from === SqlType::String ? ["REGEXP_LIKE($text, '" . self::JSON_NUMBER . "')"] : [];
            $exact = $from === SqlType::String ? $text : $a;

            if ($to === SqlType::Numeric) {
                [$precision, $scale] = $detail === '' ? [65, 30] : array_map(intval(...), explode(',', $detail));
                $fits[] = "ABS(CAST($exact AS DOUBLE)) < 1e35";
                $fits[] = $detail === '' ? '' : "ABS(ROUND(CAST($exact AS DECIMAL(65, 30)), $scale)) < 1" . str_repeat('0', $precision - $scale);
            }

            return $checked(implode(' AND ', array_filter($fits)), "CAST($exact AS $type)", $to === SqlType::Numeric ? 'numeric' : 'double precision');
        }

        // of an unknown type too: whatever the column is, its text tells — 5, 0.5, 'yes'; a bit is a byte
        if ($to === SqlType::Boolean && ($from === SqlType::String || $from === SqlType::Unknown)) {
            $word = "LOWER(TRIM($text))";
            $any = $from === SqlType::String ? '' : " WHEN CAST($a AS BINARY) = 0x01 THEN TRUE WHEN CAST($a AS BINARY) = 0x00 THEN FALSE"
                . " WHEN REGEXP_LIKE($word, '" . self::JSON_NUMBER . "') THEN CAST($word AS DOUBLE) <> 0";

            return "CASE WHEN $a IS NULL THEN NULL WHEN $word IN (" . self::TRUE_WORDS . ") THEN TRUE WHEN $word IN (" . self::FALSE_WORDS . ") THEN FALSE$any ELSE "
                . $fails('boolean') . ' END';
        }

        if ($to === SqlType::DateTime && $from === SqlType::String) {
            return $checked("REGEXP_LIKE($text, '" . self::DATE_TEXT . "') AND CAST($text AS $type) IS NOT NULL", "CAST($text AS $type)", 'timestamp');
        }

        return $cast;
    }

    /** MySQL 8.0.19+ reads the offset and gives the time in the session's zone, as a TIMESTAMP column shows it. */
    public function moment(string $sql): string
    {
        return "CAST($sql AS DATETIME(6))";
    }

    /**
     * Functions of a circle and an endless line, kept as LINESTRING(x y, r 0) and LINESTRING(a b, c 0).
     *
     * @param list<string> $args
     */
    private static function roundCall(Func $fn, ?string $option, array $args): string
    {
        $center = static fn (string $c): string => "ST_StartPoint($c)";
        $last = static fn (string $c): string => "ST_X(ST_EndPoint($c))";
        [$c, $other] = $args + [1 => ''];

        if ($fn === Func::LineDistance) {
            [$a, $b] = ["ST_X({$center($c)})", "ST_Y({$center($c)})"];

            return "(ABS($a * ST_X($other) + $b * ST_Y($other) + {$last($c)}) / SQRT($a * $a + $b * $b))";
        }

        $round = $option === 'circle';
        $far = "ST_Distance({$center($c)}, " . ($round ? $center($other) : $other) . ')';

        return match ($fn) {
            Func::CircleCenter => $center($c),
            Func::CircleRadius => $last($c),
            Func::CircleArea => "(PI() * {$last($c)} * {$last($c)})",
            Func::CircleContains => $round ? "($far + {$last($other)} <= {$last($c)})" : "($far < {$last($c)})",
            Func::CircleDistance => "GREATEST($far - {$last($c)}" . ($round ? " - {$last($other)}" : '') . ', 0)',
            Func::CircleWithin => "($far <= {$last($c)} + " . ($round ? $last($other) . ' + ' : '') . "$args[2])",
            default => throw new \LogicException('Not a function of circles: ' . $fn->value),
        };
    }

    private static function flat(): PlacementException
    {
        return new PlacementException(PlacementError::FeatureNotSupported, 'MySQL keeps x and y of a point only, no height nor measure (docs/geometry.md).');
    }

    public function select(): Writing\SelectWriter
    {
        return new Writing\MySqlSelect($this);
    }

    public function modify(): Writing\ModifyWriter
    {
        return new Writing\MySqlModify($this);
    }

    /** No index is read by (a, b) > (x, y); taken apart, it is. */
    public function rowOrder(\EugeneErg\Preparer\Expression\Function\RowOrder $order, bool $volatile): \EugeneErg\Preparer\Expression\Expression
    {
        return $volatile ? $order : $order->apart();
    }

    /** It comes as text, and next to it numbers are compared as texts or counted as floats, whatever the column. */
    public function fraction(string $sql, int|float|string|null $value, bool $known): string
    {
        return $this->constant($sql, SqlType::Numeric, $value);
    }

    /** No FILTER: CASE WHEN … THEN value END inside, which skips the same rows (docs/functions.md). */
    public function aggregate(string $function, ?string $value, bool $distinct, ?string $filter): string
    {
        $value = $filter === null ? $value : 'CASE WHEN ' . $filter . ' THEN ' . ($value ?? '1') . ' END';

        return $function . '(' . ($value === null ? '*' : ($distinct ? 'DISTINCT ' : '') . $value) . ')';
    }

    public function constant(string $sql, SqlType $type, int|float|string|null $value): string
    {
        // as many digits as it has: GREATEST(10, '7.5') is '7.5', and 0.1 * '0.2' is a float
        if (is_int($value) || preg_match('/^-?(\d+)(?:\.(\d+))?$/', (string) $value, $digits) !== 1) {
            return $sql;
        }

        $scale = strlen($digits[2] ?? '');
        $precision = strlen($digits[1]) + $scale;

        return $scale <= 30 && $precision <= 65 ? sprintf('CAST(%s AS DECIMAL(%d, %d))', $sql, $precision, $scale) : $sql;
    }

    public function typedValue(string $sql, SqlType $type): string
    {
        return $sql;
    }

    /** JSON_TYPE as PostgreSQL's jsonb_typeof names it: INTEGER, DOUBLE, DECIMAL are 'number'. */
    private static function jsonKind(string $json): string
    {
        return "CASE JSON_TYPE($json) WHEN 'OBJECT' THEN 'object' WHEN 'ARRAY' THEN 'array' WHEN 'STRING' THEN 'string'"
            . " WHEN 'BOOLEAN' THEN 'boolean' WHEN 'NULL' THEN 'null' WHEN 'INTEGER' THEN 'number' WHEN 'UNSIGNED INTEGER' THEN 'number'"
            . " WHEN 'DOUBLE' THEN 'number' WHEN 'DECIMAL' THEN 'number' ELSE LOWER(JSON_TYPE($json)) END";
    }

    /** The months of a mixed interval's number. */
    public static function intervalMonths(string $code): string
    {
        // exact: a parameter would otherwise be read as a float
        return "CAST(ROUND(CAST($code AS DECIMAL(65, 0)) / " . self::SHIFT . ') AS SIGNED)';
    }

    /** The microseconds of a mixed interval's number. */
    public static function intervalTime(string $code): string
    {
        return "CAST(CAST($code AS DECIMAL(65, 0)) - ROUND(CAST($code AS DECIMAL(65, 0)) / " . self::SHIFT . ') * ' . self::SHIFT . ' AS SIGNED)';
    }

    /*
     * A derived table's values taken from the row outside are each a subquery of their own, as in MySqlArrays:
     * MySQL 8.0 refuses a column of the outer row read both there and in a derived table further down
     * ("Reference … not supported (forward reference in item list)").
     */

    /** date + (months, time): months first going forward, time first going back — so it can be taken back (docs/intervals.md). */
    private static function addMixed(string $date, string $code): string
    {
        $time = static fn (string $d): string => "($d + INTERVAL iv.s MICROSECOND)";

        return '(SELECT CASE WHEN iv.m >= 0 THEN ' . $time(self::addInterval($date, 'iv.m', 'month'))
            . ' ELSE ' . self::addInterval($time($date), 'iv.m', 'month') . ' END'
            . ' FROM (SELECT (SELECT ' . self::intervalMonths($code) . ') AS m, (SELECT ' . self::intervalTime($code) . ') AS s) AS iv)';
    }

    /** Days from $start to $months months after it ($months below 4800): a date written in the text. */
    public static function monthDays(string $start, string $months): string
    {
        return "DATEDIFF(DATE '$start' + INTERVAL $months MONTH, DATE '$start')";
    }

    /** Whole months from $from to $to, the day kept (WholeMonths): an integer. */
    public static function months(string $from, string $to): string
    {
        return WholeMonths::months(
            $from,
            $to,
            static fn (string $a, string $b): string => "((YEAR($b) * 12 + MONTH($b)) - (YEAR($a) * 12 + MONTH($a)))",
            static fn (string $d): string => "TIMESTAMPDIFF(MICROSECOND, DATE_FORMAT($d, '%Y-%m-01'), $d)",
            static fn (string $d): string => "DAY($d)",
            static fn (string $d, string $n): string => "($d + INTERVAL $n MONTH)",
        );
    }

    /**
     * A date later by a number of units. Months keep the day, as the standard does: a day the month lacks
     * (January 31 + 1 month) fails instead of moving to the last day, so taking the months away gives the date back.
     */
    private static function addInterval(string $date, string $amount, string $unit): string
    {
        $result = "($date + INTERVAL $amount " . strtoupper($unit) . ')';

        if (!in_array($unit, ['month', 'quarter', 'year'], true)) {
            return $result;
        }

        return "CASE WHEN DAY($result) = DAY($date) THEN $result ELSE "
            . "CAST(UUID_TO_BIN(CONCAT('no such date: ', DATE_FORMAT($date, '%Y-%m-%d'), ' + ', $amount, ' $unit')) AS DATETIME) END";
    }

    /**
     * (json)::numeric / ::boolean of PostgreSQL: the value of that kind; any other, JSON null too, fails as there.
     * UUID_TO_BIN of the reason fails with the reason in its text: MySQL has no other way to fail inside an expression.
     */
    private static function jsonCast(string $json, string $kind, string $value, string $name, string $type): string
    {
        $types = $kind === 'number' ? "'INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL'" : "'BOOLEAN'";

        return "CASE WHEN $json IS NULL THEN NULL WHEN JSON_TYPE($json) IN ($types) THEN $value ELSE "
            . self::fail("CONCAT('cannot cast jsonb ', " . self::jsonKind($json) . ", ' to type $name')", $type) . ' END';
    }

    /** An expression of $type that fails with $reason, an SQL string, as its text. */
    private static function fail(string $reason, string $type): string
    {
        return $type === 'SIGNED' ? "(UUID_TO_BIN($reason) IS NULL AND NULL)" : "CAST(UUID_TO_BIN($reason) AS $type)";
    }

    /**
     * The items a lax path finds, as a JSON array, as the standard reads it: a member of an array is the member
     * of each of its elements, an element of what is not an array is [0] of it. MySQL's [*] does the first,
     * its own wrapping of [0] the second. A strict path is refused (E15): MySQL cannot tell its errors.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     */
    private static function jsonItems(string $json, array $steps, array $types, bool $strict): string
    {
        if ($strict) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'A strict JSON path is not read in MySQL: its errors are not told apart.');
        }

        $items = "JSON_ARRAY($json)";

        foreach ($steps as $i => $step) {
            $items = $types[$i] === SqlType::Integer
                ? "COALESCE(JSON_EXTRACT($items, CONCAT('\$[*][', $step, ']')), JSON_ARRAY())"
                : "COALESCE(JSON_EXTRACT($items, CONCAT('\$[*].', JSON_QUOTE($step)), CONCAT('\$[*][*].', JSON_QUOTE($step))), JSON_ARRAY())";
        }

        return $items;
    }

    /**
     * JSON_VALUE: one scalar, converted as the standard casts it; anything else fails, or is NULL ON ERROR.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     * @param array{strict: bool, type?: string, null?: bool} $option
     */
    private static function jsonValue(string $json, array $steps, array $types, array $option): string
    {
        $type = SqlType::from((string) ($option['type'] ?? 'string'));
        $null = (bool) ($option['null'] ?? false);
        $items = 'json.items'; // computed once, in the subquery below
        $item = "JSON_EXTRACT($items, '\$[0]')";
        $kind = self::jsonKind($item);
        $text = "JSON_UNQUOTE($item)";
        $count = "JSON_LENGTH($items)";
        $sqlType = match ($type) {
            SqlType::Boolean => 'SIGNED',
            SqlType::String => 'CHAR',
            default => 'DECIMAL(65, 30)',
        };
        $fail = static fn (string $reason): string => $null ? 'NULL' : self::fail($reason, $sqlType);
        $number = "CASE $kind WHEN 'number' THEN CAST($item AS DECIMAL(65, 30))"
            . " WHEN 'string' THEN CASE WHEN REGEXP_LIKE($text, '" . self::JSON_NUMBER . "') AND ABS(CAST($text AS DOUBLE)) < 1e35"
            . " THEN CAST($text AS DECIMAL(65, 30)) END END";
        $inRange = "CASE $kind WHEN 'number' THEN ABS(CAST($item AS DOUBLE)) < 1e35 ELSE TRUE END";
        $numeric = "CASE WHEN $inRange AND $number IS NOT NULL THEN $number ELSE " . $fail("CONCAT('JSON_VALUE: not a number in range: a ', $kind)") . ' END';
        $scalar = match ($type) {
            SqlType::Integer => "CAST(ROUND($numeric) AS SIGNED)",
            SqlType::Float => "CAST($numeric AS DOUBLE)",
            SqlType::Numeric => $numeric,
            SqlType::String => "CASE WHEN $kind <> 'number' THEN $text WHEN ABS(CAST($item AS DOUBLE)) < 1e35 THEN "
                . self::trimmed("CAST(CAST($item AS DECIMAL(65, 30)) AS CHAR)") . ' ELSE ' . $fail("CONCAT('JSON_VALUE: not a number in range: a ', $kind)") . ' END',
            default => "CASE WHEN $kind = 'boolean' THEN $item = CAST('true' AS JSON) WHEN $kind = 'string' AND LOWER(TRIM($text)) IN ('true', 'false')"
                . " THEN LOWER(TRIM($text)) = 'true' ELSE " . $fail("CONCAT('JSON_VALUE: a ', $kind, ' is not a boolean')") . ' END',
        };

        return "(SELECT CASE WHEN json.missing OR $count = 0 OR $kind = 'null' THEN NULL"
            . " WHEN $count > 1 THEN " . $fail("CONCAT('JSON_VALUE: ', $count, ' items, one expected')")
            . " WHEN $kind IN ('object', 'array') THEN " . $fail("CONCAT('JSON_VALUE: an ', $kind, ' is not a scalar')")
            . " ELSE $scalar END FROM (SELECT (SELECT $json IS NULL) AS missing, (SELECT " . self::jsonItems($json, $steps, $types, $option['strict']) . ') AS items) AS json)';
    }

    /**
     * JSON_QUERY: the items of the path, one or wrapped (JsonWrapper); none — NULL.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     * @param array{strict: bool, wrapper?: string, null?: bool} $option
     */
    private static function jsonQuery(string $json, array $steps, array $types, array $option): string
    {
        $null = (bool) ($option['null'] ?? false);
        $items = 'json.items';
        $count = "JSON_LENGTH($items)";
        $item = "JSON_EXTRACT($items, '\$[0]')";

        return "(SELECT CASE WHEN json.missing OR $count = 0 THEN NULL " . match ($option['wrapper'] ?? 'without') {
            'unconditional' => "ELSE $items",
            'conditional' => "WHEN $count = 1 AND JSON_TYPE($item) IN ('OBJECT', 'ARRAY') THEN $item ELSE $items",
            default => "WHEN $count > 1 THEN " . ($null ? 'NULL' : self::fail("CONCAT('JSON_QUERY: ', $count, ' items, one expected: a wrapper puts them in an array')", 'JSON')) . " ELSE $item",
        } . " END FROM (SELECT (SELECT $json IS NULL) AS missing, (SELECT " . self::jsonItems($json, $steps, $types, $option['strict']) . ') AS items) AS json)';
    }

    /**
     * JSON_EXISTS, FALSE ON ERROR; NULL for NULL.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     * @param array{strict: bool} $option
     */
    private static function jsonExists(string $json, array $steps, array $types, array $option): string
    {
        return "CASE WHEN $json IS NULL THEN NULL ELSE JSON_LENGTH(" . self::jsonItems($json, $steps, $types, $option['strict']) . ') > 0 END';
    }

    /** IS JSON of the standard: JSON_VALID, and the shape by JSON_TYPE. */
    private static function isJson(string $text, string $shape): string
    {
        $valid = "JSON_VALID($text)";

        return match ($shape) {
            'object' => "($valid AND JSON_TYPE($text) = 'OBJECT')",
            'array' => "($valid AND JSON_TYPE($text) = 'ARRAY')",
            'scalar' => "($valid AND JSON_TYPE($text) NOT IN ('OBJECT', 'ARRAY'))",
            default => $valid,
        };
    }

    /** @return array{strict: bool, type?: string, null?: bool, wrapper?: string} */
    private static function jsonOption(?string $option): array
    {
        /** @var array{strict: bool, type?: string, null?: bool, wrapper?: string} */
        return json_decode((string) $option, true, flags: JSON_THROW_ON_ERROR);
    }

    /** A decimal's text without the zeros after the point: 18.500 is 18.5, 18.000 is 18. */
    private static function trimmed(string $text): string
    {
        return "CASE WHEN $text LIKE '%.%' THEN TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM $text)) ELSE $text END";
    }

    /** LONGTEXT, LONGBLOB, JSON: no plain default, no key without a prefix. */
    private static function isBlob(ColumnType $type): bool
    {
        return $type->kind === TypeKind::Json
            || ($type->kind === TypeKind::String && ($type->length === null || $type->bytes !== null))
            || ($type->kind === TypeKind::Bytes && ($type->length === null || (!$type->fixed && in_array($type->length, self::SIZES, true))));
    }
}
