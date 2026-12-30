<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Compiler\Dialect\MySqlMessages;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\LockTaken;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Compiler\Dialect\MySqlSequences;
use EugeneErg\Preparer\Compiler\Dialect\MySqlBits;
use EugeneErg\Preparer\Compiler\Dialect\MySqlStrings;
use EugeneErg\Preparer\Expression\Bits;
use EugeneErg\Preparer\Expression\Function\AtTimeZone;
use EugeneErg\Preparer\Compiler\Dialect\MySqlZones;
use EugeneErg\Preparer\Compiler\Dialect\MySqlNumbers;
use EugeneErg\Preparer\Expression\Returned;
use EugeneErg\Preparer\Compiler\Dialect\MySqlSeries;
use EugeneErg\Preparer\Expression\Field;
use Closure;
use EugeneErg\Preparer\Compiler\Dialect\IntervalOrder;
use EugeneErg\Preparer\Compiler\Dialect\JsonNumbers;
use EugeneErg\Preparer\Compiler\Dialect\MySqlAlike;
use EugeneErg\Preparer\Compiler\Dialect\MySqlArrays;
use EugeneErg\Preparer\Compiler\Dialect\MySqlColumns;
use EugeneErg\Preparer\Compiler\Dialect\MySqlDates;
use EugeneErg\Preparer\Compiler\Dialect\MySqlInet;
use EugeneErg\Preparer\Compiler\Dialect\JsonSteps;
use EugeneErg\Preparer\Compiler\Dialect\MySqlJson;
use EugeneErg\Preparer\Compiler\Dialect\MySqlMultiRanges;
use EugeneErg\Preparer\Compiler\Dialect\MySqlJsonBuild;
use EugeneErg\Preparer\Compiler\Dialect\MySqlFrames;
use EugeneErg\Preparer\Compiler\Dialect\MySqlCovariance;
use EugeneErg\Preparer\Compiler\Dialect\MySqlPercentile;
use EugeneErg\Preparer\Query\Frame;
use EugeneErg\Preparer\Query\Span;
use EugeneErg\Preparer\Compiler\Dialect\MySqlRanges;
use EugeneErg\Preparer\Compiler\Dialect\MySqlRefusal;
use EugeneErg\Preparer\Compiler\Dialect\MySqlText;
use EugeneErg\Preparer\Compiler\Dialect\MySqlSpelling;
use EugeneErg\Preparer\Compiler\Dialect\MySqlTree;
use EugeneErg\Preparer\Compiler\Dialect\MySqlUuid;
use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Compiler\Dialect\Texts;
use EugeneErg\Preparer\Compiler\Dialect\WholeMonths;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Compiler\Plain\Place;
use EugeneErg\Preparer\Compiler\Plain\Reading;
use EugeneErg\Preparer\Compiler\Plain\Value;
use EugeneErg\Preparer\Expression\Bytes;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Language;
use EugeneErg\Preparer\Compiler\Dialect\Collations;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Sample;
use EugeneErg\Preparer\Source\Table;
use LogicException;
use EugeneErg\Preparer\Source\View;

/**
 * MySQL 8.0. LATERAL needs 8.0.14, VALUES ROW(…) 8.0.19; below that VALUES becomes UNION ALL.
 *
 * @internal
 */
final class MySqlWriter extends Writer
{
    /** Rows are ordered by the keys of a tree. */
    private bool $longKeys = false;

    /** @var list<string> the columns the alias of the new rows has as they would be kept */
    private array $insertedColumns = [];

    private const COPY = '__before';

    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     * @param bool $inTransaction the query runs in an open transaction: a FULLTEXT index sees only committed
     *        rows, so a search there reads the text itself (REGEXP_LIKE), without the index
     */
    public function __construct(Spelling $spelling, bool $inline, private readonly array $searchWords, private readonly bool $inTransaction)
    {
        parent::__construct($spelling, $inline);
    }

    protected function searchSeesUncommitted(): bool
    {
        return $this->inTransaction;
    }

    protected function vectorSearch(string $vector, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $rank): string
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector (docs/search.md).');
    }

    /**
     * occurrences: each match replaced by a mark (U+E000, private use), the marks counted — those the text
     * had of its own taken off. rank is PostgreSQL's: MATCH's weight depends on the other rows (docs/search.md).
     */
    protected function textScore(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, string $measure): string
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
    protected function textMatch(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $columns): string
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

    /** The table being changed: a subquery of the statement may not read it here. */
    private ?Table $changed = null;

    /** @var array<string, true> aliases it is read under all the same */
    private array $own = [];

    /** @var array<string, array<string, true>> alias => the columns read of it, all quoted */
    private array $columnsRead = [];

    /** Its columns read each other: no order of assignments is right. */
    private bool $crossed = false;

    /**
     * MySQL refuses to change a table that a subquery reads (error 1093), and assigns columns one by one. As the standard
     * has it, everything is read as it was before the statement: the rows and their new values are found first, then
     * changed.
     */
    protected function change(Plain\Modify $modify, Plain\Statement $statement): string
    {
        $this->changed = $modify->target;
        $sql = parent::change($modify, $statement);

        if ($this->own === [] && !$this->crossed) {
            return $sql;
        }

        $key = $this->rowKey($modify->target);

        return $key === null ? $this->copied($modify, $statement) : $this->foundFirst($modify, $statement, $key);
    }

    /**
     * The rows by their key, with their new values, in a table of its own — LIMIT keeps it so — joined to the one changed.
     *
     * @param list<string> $key
     */
    private function foundFirst(Plain\Modify $modify, Plain\Statement $statement, array $key): string
    {
        $this->changed = null;
        $alias = $this->place($modify->place);
        $table = $this->table($modify->target) . ' AS ' . $alias;
        $rows = $this->spelling->quote('__rows');
        $list = $on = $set = [];

        foreach ($key as $i => $column) {
            $list[] = $alias . '.' . $column . ' AS ' . $this->spelling->quote('__k' . $i);
            $on[] = $alias . '.' . $column . ' = ' . $rows . '.' . $this->spelling->quote('__k' . $i);
        }

        foreach ($modify->set ?? [] as $column => $value) {
            $new = $this->value($value);

            // a constant, DEFAULT: nothing to be found
            if (!$value instanceof Plain\Constant) {
                $name = $this->spelling->quote('__v' . count($set));
                $list[] = $new . ' AS ' . $name;
                $new = $rows . '.' . $name;
            }

            $set[] = $alias . '.' . $this->spelling->quote((string) $column) . ' = ' . $new;
        }

        $found = 'SELECT ' . implode(', ', $list) . ' FROM ' . $table . $this->firstRows(
            $modify->target,
            $table,
            $this->allOf($modify->where),
            array_map(fn (Plain\Order $o): SortKey => $this->key($o), $modify->orderBy),
            $modify->limit ?? PHP_INT_MAX,
        );
        $join = $table . ' INNER JOIN (' . $found . ') AS ' . $rows . ' ON ' . implode(' AND ', $on);

        return $this->with($statement) . $this->hinted($modify->set === null ? 'DELETE ' . $alias . ' FROM ' . $join : 'UPDATE ' . $join . ' SET ' . implode(', ', $set));
    }

    /**
     * MySQL's own UPDATE a JOIN b counts the second table's values when the first is changed already. So the rows of each
     * table, by their keys, and their new values are found first, all in one table of its own (a UNION is always made so),
     * and the tables are joined to it, each to its part. A row deleted is refused while another one refers to it: those
     * that refer go first.
     */
    protected function several(Plain\Several $several, Plain\Statement $statement): string
    {
        $this->changed = null;
        $rows = $this->spelling->quote('__rows');
        $which = $this->spelling->quote('__t');
        $columns = $joins = $set = $parts = [];
        $changes = $several->changes[0]->set === null ? self::referringFirst($several->changes) : $several->changes;

        foreach ($changes as $n => $modify) {
            $key = $this->rowKey($modify->target) ?? throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'A change of several tables in MySQL finds the rows of "%s" by a key, and it has none described: Column::integer()->primaryKey().',
                $modify->target->getName(),
            ));
            $alias = $this->place($modify->place);
            $list = [];
            $on = [$rows . '.' . $which . ' = ' . $n];
            $add = function (string $value) use (&$columns, &$list, $rows): string {
                $name = $this->spelling->quote('__' . count($columns));
                $columns[] = $name;
                $list[$name] = $value;

                return $rows . '.' . $name;
            };

            foreach ($key as $column) {
                $on[] = $alias . '.' . $column . ' = ' . $add($alias . '.' . $column);
            }

            foreach ($modify->set ?? [] as $column => $value) {
                $new = $this->value($value);
                $set[] = $alias . '.' . $this->spelling->quote((string) $column) . ' = ' . ($value instanceof Plain\Constant ? $new : $add($new)); // DEFAULT is no value to be found
            }

            $table = $this->table($modify->target) . ' AS ' . $alias;
            $where = $this->allOf($modify->where);
            $joins[] = ' LEFT JOIN ' . $table . ' ON ' . implode(' AND ', $on);
            $parts[] = [$n, $list, ' FROM ' . $table . ($where === '' ? '' : ' WHERE ' . $where) . ' FOR UPDATE OF ' . $alias];
        }

        $found = implode(' UNION ALL ', array_map(static fn (array $part): string => '(SELECT ' . $part[0] . ' AS ' . $which . ', '
            . implode(', ', array_map(static fn (string $name): string => ($part[1][$name] ?? 'NULL') . ' AS ' . $name, $columns)) . $part[2] . ')', $parts));
        $from = '(' . $found . ') AS ' . $rows . implode('', $joins);

        return $this->with($statement) . $this->hinted($set === []
            ? 'DELETE ' . implode(', ', array_map(fn (Plain\Modify $m): string => $this->place($m->place), $changes)) . ' FROM ' . $from
            : 'UPDATE ' . $from . ' SET ' . implode(', ', $set));
    }

    /**
     * @param non-empty-list<Plain\Modify> $changes
     * @return non-empty-list<Plain\Modify>
     */
    private static function referringFirst(array $changes): array
    {
        $name = static fn (Table $t): string => $t->getSchema() . '.' . $t->getName();
        $refers = static function (Table $from, Table $to) use ($name): bool {
            $fields = array_filter(array_map(static fn (Column $c): ?Field => $c->references, $from->getColumns()));

            foreach ($from->getConstraints() as $constraint) {
                array_push($fields, ...$constraint->references);
            }

            return array_filter($fields, static fn (Field $f): bool => $f->source instanceof Table && $name($f->source) === $name($to)) !== [];
        };
        $ordered = [];

        while ($changes !== []) {
            $next = 0; // they refer to each other: as they are said

            foreach ($changes as $i => $change) {
                if (array_filter($changes, static fn (Plain\Modify $other): bool => $other !== $change && $refers($other->target, $change->target)) === []) {
                    $next = $i;
                    break;
                }
            }

            $ordered[] = $changes[$next];
            array_splice($changes, $next, 1);
        }

        return $ordered;
    }

    /**
     * No key is known to find the rows by: what the subqueries read is a copy of the table. It is made before the first
     * row is changed because the first condition counts it: left to its first reader, it could be made after some rows are
     * gone.
     */
    private function copied(Plain\Modify $modify, Plain\Statement $statement): string
    {
        $copy = $this->spelling->quote(self::COPY);
        $sql = parent::change(new Plain\Modify(
            $modify->target,
            $modify->place,
            $modify->set,
            [new Plain\Constant(new RawSql("(SELECT COUNT(*) FROM $copy) >= 0", $this->spelling->family())), ...$modify->where],
            $modify->returning,
            $modify->orderBy,
            $modify->limit,
        ), $statement);
        $columns = array_keys(array_merge([], ...array_values(array_intersect_key($this->columnsRead, $this->own))));
        $copy .= ' AS (SELECT ' . ($columns === [] ? '1 AS `x`' : implode(', ', $columns)) . ' FROM ' . $this->table($modify->target) . $this->limitOffset(PHP_INT_MAX, 0) . ')';

        return (string) preg_replace('/^(?:WITH (RECURSIVE )?)?/', 'WITH $1' . addcslashes($copy, '\\$') . (str_starts_with($sql, 'WITH ') ? ', ' : ' '), $sql, 1);
    }

    protected function read(Table|View $table, string $alias): string
    {
        if ($this->changed === null || !$table instanceof Table || $table->getName() !== $this->changed->getName() || $table->getSchema() !== $this->changed->getSchema()) {
            return parent::read($table, $alias);
        }

        $this->own[$alias] = true;

        return $this->spelling->quote(self::COPY);
    }

    protected function columnOf(?string $alias, string $name): string
    {
        $this->columnsRead[(string) $alias][$name] = true;

        return parent::columnOf($alias, $name);
    }

    protected function placeholder(int $number): string
    {
        return '?';
    }

    protected function sessionValue(string $name, ColumnType $type): string
    {
        $value = '@' . $this->spelling->quote($name);

        return match ($type->kind) {
            TypeKind::Boolean => "($value = 'true')",
            TypeKind::String => 'CONVERT(NULLIF(' . $value . ", '') USING utf8mb4) COLLATE utf8mb4_0900_as_cs",
            default => 'CAST(' . $value . ' AS ' . self::sessionType($type) . ')',
        };
    }

    /** In a variable: SET before it where it takes a value, SELECT after it (MySqlPlanner). */
    protected function givenBack(string $name, ?Plain\Value $value): string
    {
        return $this->callVariable($name);
    }

    protected function returned(Returned $value): string
    {
        return $this->callVariable($value->name);
    }

    protected function inputs(array $values): string
    {
        return 'SET ' . implode(', ', array_map(fn (string $name, Plain\Value $value): string => $this->callVariable($name) . ' = ' . $this->value($value), array_keys($values), $values));
    }

    private function callVariable(string $name): string
    {
        return '@' . $this->spelling->quote('preparer_' . $name);
    }

    protected function atTimeZone(AtTimeZone $of, string $value, ?string $zone = null): string
    {
        return MySqlZones::at($of, $value, $zone);
    }

    protected function setVariable(string $name, ColumnType $type, string $value): string
    {
        return 'SET @' . $this->spelling->quote($name) . ' = ' . match ($type->kind) {
            TypeKind::Boolean => "CASE WHEN $value THEN 'true' WHEN NOT $value THEN 'false' END",
            TypeKind::String => "CAST($value AS CHAR)",
            default => 'CAST(CAST(' . $value . ' AS ' . self::sessionType($type) . ') AS CHAR)',
        };
    }

    protected function notify(string $channel, string $message): never
    {
        throw MySqlMessages::none();
    }

    private static function sessionType(ColumnType $type): string
    {
        return match ($type->kind) {
            TypeKind::Integer => $type->unsigned ? 'UNSIGNED' : 'SIGNED',
            TypeKind::Decimal => sprintf('DECIMAL(%d, %d)', $type->precision, $type->scale),
            TypeKind::Float => 'DOUBLE',
            TypeKind::Date => 'DATE',
            default => 'DATETIME(6)',
        };
    }

    protected function castType(SqlType $type): string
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
            SqlType::Time => 'TIME(6)',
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

    protected function arraySort(string $array, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return MySqlArrays::sort($array, MySqlRefusal::noMatrix($of));
    }

    /**
     * MySQL 8.0 answers EXISTS / IN wrongly when it makes them a semijoin: over a JSON_TABLE of the outer row (an array with
     * 'c' found in none), and in an outer join, where the condition is lost: LEFT JOIN b ON b.id = a.n AND EXISTS (…) joins
     * rows that have none. Such a subquery is kept a subquery.
     */
    protected function semijoin(string $query): string
    {
        return $this->mayBeMissing || str_contains($query, 'JSON_TABLE(') ? (string) preg_replace('/^SELECT\b/', 'SELECT /*+ NO_SEMIJOIN() */', $query, 1) : $query;
    }

    protected function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string
    {
        return MySqlArrays::unnest($arrays, array_map(static fn (ArrayOf $a): ArrayOf => MySqlRefusal::noMatrix($a), $of), $alias, $values, $ordinality);
    }

    protected function arrayType(\EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return 'JSON';
    }

    protected function arrayValue(array $elements, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return MySqlArrays::value($elements, MySqlRefusal::noMatrix($of));
    }

    protected function divide(string $left, string $right, bool $known): string
    {
        return MySqlNumbers::divide($left, $right, $known || $this->inTable); // a row it is not divided for is not written
    }

    protected function averaged(string $value): string
    {
        return MySqlNumbers::averaged($value);
    }

    /** LENGTH counts bytes in MySQL. */
    protected function length(string $value): string
    {
        return "CHAR_LENGTH($value)";
    }

    /** CONCAT is NULL if any part is NULL in MySQL. */
    protected function concat(array $parts): string
    {
        return 'CONCAT(' . implode(', ', $parts) . ')';
    }

    protected function extract(DatePart $part, string $value): string
    {
        return match ($part) {
            DatePart::Week => "WEEK($value, 3)",
            DatePart::IsoYear => "(YEARWEEK($value, 3) DIV 100)",
            DatePart::DayOfYear => "DAYOFYEAR($value)",
            default => "EXTRACT({$part->value} FROM $value)",
        };
    }

    protected function epoch(string $value, ?bool $moment): string
    {
        return match ($moment) {
            true => "FLOOR(UNIX_TIMESTAMP($value))",
            false => "FLOOR(TIMESTAMPDIFF(MICROSECOND, '1970-01-01', $value) / 1000000)",
            null => throw new PlacementException(PlacementError::TypeUnknown, 'EXTRACT(EPOCH …) of a value of which it is not known whether it is a moment or a time on some clock: say it, $t->column(\'at\', Column::timestampTz()) or Column::timestamp() (docs/functions.md).'),
        };
    }

    protected function rulesOf(Language $language): string
    {
        return $this->spelling->atLeast(Collations::since($language))
            ? Collations::mySql($language)
            : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('Comparing by the rules of %s before MySQL %s.', $language->name, Collations::since($language)));
    }

    protected function deleteFrom(string $table, string $alias, bool $limited): string
    {
        // the form that takes a LIMIT has an alias from 8.0.16
        if ($limited) {
            return $this->spelling->atLeast('8.0.16') ? 'DELETE FROM ' . $table . ' AS ' . $alias : throw new PlacementException(PlacementError::FeatureNotSupported, 'DELETE … LIMIT before MySQL 8.0.16.');
        }

        return 'DELETE ' . $alias . ' FROM ' . $table . ' AS ' . $alias;
    }

    protected function limitOffset(int|Param|null $limit, int|Param $offset): string
    {
        if ($offset === 0) {
            return $limit === null ? '' : ' LIMIT ' . $this->rowCount($limit);
        }

        // MySQL has no OFFSET without LIMIT; this is the documented "no limit" value.
        return ' LIMIT ' . ($limit === null ? '18446744073709551615' : $this->rowCount($limit)) . ' OFFSET ' . $this->rowCount($offset);
    }

    protected function values(array $rows, array $columns): array
    {
        if ($this->spelling->atLeast('8.0.19')) {
            return [
                '(VALUES ' . implode(', ', array_map(static fn (array $r): string => 'ROW(' . implode(', ', $r) . ')', $rows)) . ')',
                ' (' . implode(', ', array_map(fn (string $name): string => $this->spelling->quote($name), $columns)) . ')',
            ];
        }

        $selects = [];

        foreach ($rows as $i => $row) {
            $cells = $i === 0
                ? array_map(fn (string $cell, string $column): string => $cell . ' AS ' . $this->spelling->quote($column), $row, $columns)
                : $row;
            $selects[] = 'SELECT ' . implode(', ', $cells);
        }

        return ['(' . implode(' UNION ALL ', $selects) . ')', ''];
    }

    /**
     * MySQL reads a number with a fraction or past 64 bits as a double: those are put back as DECIMAL, as
     * written (docs/functions.md, JSON numbers); a text with none is cast as it is.
     */
    protected function exactJson(string $value, string $text): string
    {
        $json = "CAST($value AS JSON)";
        $numbers = JsonNumbers::inexact($text);

        if ($numbers === []) {
            return $json;
        }

        $sets = [];

        foreach ($numbers as $path => [$digits, $precision, $scale]) {
            $sets[] = $this->spelling->literal($path) . ', CAST(' . $this->spelling->literal($digits) . " AS DECIMAL($precision, $scale))";
        }

        return "JSON_SET($json, " . implode(', ', $sets) . ')';
    }

    protected function enumSort(string $value, array $values, bool $text): string
    {
        // an ENUM sorts by its list already
        return $text ? "NULLIF(FIELD($value, " . implode(', ', array_map(fn (string $v): string => $this->spelling->literal($v), $values)) . '), 0)' : $value;
    }

    protected function nullSafeEquals(string $left, string $right): string
    {
        return "$left <=> $right";
    }

    protected function withMaterialized(bool $once): string
    {
        return '';
    }

    /** By what a multi-valued index has; it knows NULLs as equal, so where there may be one the full condition stands beside. */
    protected function foundInside(Func $fn, ArrayOf $of, Plain\Applied $v): ?string
    {
        if ($of->nested() || $of->matrix || !MySqlArrays::isSearched($of->element) || !$this->spelling->atLeast('8.0.17')) {
            return null;
        }

        $found = MySqlArrays::found($fn, $of->element, $this->value($v->arguments[0]), $this->value($v->arguments[1]));
        $other = $v->call->arguments->toArray()[1];

        return $fn === Func::ArrayHas || $other instanceof ArrayValue && !$other->arguments->any(static fn (Expression $e): bool => !$e instanceof Literal || $e->value === null)
            ? $found
            : '(' . $found . ' AND ' . $this->written($v) . ')';
    }

    /** Its names are of the whole server, in any case, and of 64 characters: a hash of the database and the name is. */
    protected function namedLock(LockTaken $lock): string
    {
        $name = 'SHA2(CONCAT_WS(CHAR(0), DATABASE(), ' . $this->spelling->literal($lock->lock->name) . '), 256)';

        return '(COALESCE(' . ($lock->take ? "GET_LOCK($name, " . ($lock->wait ?? -1) . ')' : "RELEASE_LOCK($name)") . ', 0) = 1)';
    }

    protected function nextValue(Sequence $sequence): string
    {
        return $this->inTable
            ? throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL takes no function of the database in a DEFAULT, a CHECK or an index: write $sequence->next() in the insert (docs/sequences.md).')
            : MySqlSequences::function($this->spelling, $sequence) . '()';
    }

    protected function randomUuid(): string
    {
        return MySqlUuid::random();
    }

    protected function uuidByTime(): string
    {
        return MySqlUuid::byTime();
    }

    protected function random(): string
    {
        return 'RAND()';
    }

    protected function call(Func $fn, ?string $option, array $args, array $types): string
    {
        $a = $args[0] ?? '';
        $b = $args[1] ?? '';

        if (str_starts_with($fn->value, 'range_')) {
            return MySqlRanges::call($fn, (string) $option, $args, MySqlRefusal::fail(...));
        }

        if (str_starts_with($fn->value, 'inet_')) {
            return MySqlInet::call($fn, $args, MySqlRefusal::fail(...));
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
                    . " WHEN 'GEOMCOLLECTION' THEN " . MySqlRefusal::fail("CONCAT('MySQL has no length of a GEOMETRYCOLLECTION', LEFT(ST_GeometryType($a), 0))", 'DOUBLE')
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
                Func::GeoAs => $option === Dimension::XY->value ? $a : throw MySqlRefusal::flat(),
                Func::GeoZ, Func::GeoM, Func::GeoDistance3d => throw MySqlRefusal::flat(),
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
            $of = MySqlRefusal::noMatrix(\EugeneErg\Preparer\Expression\ArrayOf::parse($parts[0]));
            MySqlRefusal::noMatrix(\EugeneErg\Preparer\Expression\ArrayOf::parse($parts[1] ?? $parts[0]));

            if ($fn === Func::ArrayToJson) {
                return MySqlArrays::export($a, $of);
            }

            if ($fn === Func::ArrayFromJson) {
                return MySqlArrays::import($a, $of, MySqlRefusal::fail(...));
            }

            if ($of->nested() || $type === SqlType::Json) {
                return $fn === Func::ArrayCast
                    ? MySqlArrays::castNested($a, $of, \EugeneErg\Preparer\Expression\ArrayOf::parse($parts[1] ?? $parts[0]))
                    : MySqlArrays::nested($fn, $of, $args, MySqlRefusal::fail(...));
            }

            return $fn === Func::ArrayCast
                ? MySqlArrays::cast($a, $type, $decimal, ...\EugeneErg\Preparer\Expression\ArrayOf::fromOption($parts[1] ?? $parts[0]))
                : (MySqlArrays::call($fn, $type, $decimal, $args, MySqlRefusal::fail(...)) ?? throw new \LogicException('No array function ' . $fn->value));
        }

        return match ($fn) {
            // MySQL's LIKE follows the column's collation; lower case on both sides is case-insensitive in any
            Func::Round, Func::Floor, Func::Ceil, Func::Sqrt, Func::Truncate, Func::Exp, Func::Ln, Func::Log, Func::Root, Func::Sin, Func::Cos, Func::Tan, Func::Asin, Func::Acos, Func::Atan, Func::Atan2, Func::Degrees, Func::Radians => MySqlNumbers::call($fn, $option, $args, $types[0] ?? null),
            Func::Mod => MySqlNumbers::remainder($a, $b, $this->inTable),
            Func::Pi, Func::Gcd, Func::Lcm, Func::Factorial, Func::ToHex, Func::WidthBucket, Func::BitCount => MySqlNumbers::counted($fn, $args),
            Func::BitAnd, Func::BitOr, Func::BitXor, Func::BitNot, Func::ShiftLeft, Func::ShiftRight => MySqlBits::call($fn, $a, $b, $option === Bits::KNOWN || $this->inTable),
            Func::IsNotTrue => "($a) IS NOT TRUE",
            Func::Same => '(' . $this->nullSafeEquals($a, $b) . ')',
            Func::Collate => $this->collated($a, $option),
            Func::Ilike => "(LOWER($a) LIKE LOWER($b))",
            // match type 'c' as well: without it the collation decides the case
            Func::RegexMatch => "REGEXP_LIKE($a, $b, '" . ($option === 'i' ? 'i' : 'c') . "')",
            Func::RegexReplace => "REGEXP_REPLACE($a, $b, " . $this->spelling->literal(substr((string) $option, 1)) . ", 1, 0, '" . (str_starts_with((string) $option, 'i') ? 'i' : 'c') . "')",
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
            Func::GeometryValue => $option !== null ? throw MySqlRefusal::flat() : "ST_GeomFromWKB(UNHEX($a), $b, 'axis-order=long-lat')",
            Func::RegexSubstr => "REGEXP_SUBSTR($a, $b, 1, 1, '" . ($option === 'i' ? 'i' : 'c') . "')",
            // GREATEST/LEAST are NULL when any value is NULL in MySQL; PostgreSQL skips NULLs: each value
            // stands in for itself or, when NULL, for the others
            // NULLIF of its own forgets that there are parts of a second, and counted from it they are rounded up
            Func::Nullif => ($types[0] ?? null) === SqlType::DateTime ? "CASE WHEN $args[0] = $args[1] THEN NULL ELSE $args[0] END" : "NULLIF($args[0], $args[1])",
            Func::Greatest, Func::Least => strtoupper($fn->value) . '(' . implode(', ', array_map(
                static fn (int $i): string => count($args) === 1 ? $args[0] : 'COALESCE(' . implode(', ', [$args[$i], ...array_values(array_diff_key($args, [$i => true]))]) . ')',
                array_keys($args),
            )) . ')',
            Func::Cast => $this->cast($a, $types[0] ?? null, (string) $option),
            Func::JsonGet => array_reduce(
                array_keys(array_slice($args, 1)),
                static fn (string $json, int $i): string => ($types[$i + 1] ?? null) === SqlType::Integer
                    // $[0] of what is not an array is the value itself in MySQL: NULL, as in PostgreSQL
                    ? "IF(JSON_TYPE($json) = 'ARRAY'" . (ctype_digit($args[$i + 1]) || str_starts_with($args[$i + 1], "\0") ? '' : " AND {$args[$i + 1]} >= 0") . ", JSON_EXTRACT($json, CONCAT('\$[', {$args[$i + 1]}, ']')), NULL)"
                    : "JSON_EXTRACT($json, CONCAT('\$.', JSON_QUOTE({$args[$i + 1]})))",
                $a,
            ),
            Func::JsonNumber => MySqlJson::jsonCast($a, 'number', "CAST($a AS DECIMAL(65, 30))", 'numeric', 'DECIMAL(65, 30)'),
            Func::JsonBool => MySqlJson::jsonCast($a, 'boolean', "$a = CAST('true' AS JSON)", 'boolean', 'SIGNED'),
            Func::JsonValue => MySqlJson::jsonValue($a, JsonSteps::of($args, $types, MySqlJson::jsonOption($option)), MySqlJson::jsonOption($option)),
            Func::JsonExists => MySqlJson::jsonExists($a, JsonSteps::of($args, $types, MySqlJson::jsonOption($option)), MySqlJson::jsonOption($option)),
            Func::JsonQuery => MySqlJson::jsonQuery($a, JsonSteps::of($args, $types, MySqlJson::jsonOption($option)), MySqlJson::jsonOption($option)),
            Func::IsJson => MySqlJson::isJson($a, (string) $option),
            Func::JsonKind => MySqlJson::jsonKind($a),
            Func::JsonRemove => MySqlJson::remove($a, count($args) === 2 ? $a : $this->call(Func::JsonGet, null, array_slice($args, 0, -1), array_slice($types, 0, -1)), array_slice($args, 1), array_slice($types, 1)),
            Func::JsonStripNulls => MySqlJson::stripNulls($a),
            Func::JsonLength => MySqlJson::ofKind($a, 'ARRAY', "JSON_LENGTH($a)", 'SIGNED', 'the elements'),
            Func::JsonKeys => MySqlJson::ofKind($a, 'OBJECT', "JSON_KEYS($a)", 'JSON', 'the names'),
            Func::JsonValues => MySqlJson::ofKind($a, 'OBJECT', "COALESCE(JSON_EXTRACT($a, '$.*'), JSON_ARRAY())", 'JSON', 'the values'),
            Func::JsonMerge => MySqlJson::merge($a, $args[1]),
            Func::Format => MySqlZones::format($a, (string) $option, ($types[0] ?? null) === SqlType::Time),
            Func::CurrentDate => 'CURRENT_DATE',
            Func::CurrentTime => 'CURRENT_TIME(6)',
            // compared as our columns are: by itself 'ANNA@localhost' would be equal to it
            Func::CurrentUser => 'CONVERT(CURRENT_USER() USING utf8mb4) COLLATE utf8mb4_0900_as_cs',
            Func::AddTime => MySqlDates::addTime($a, $b, (string) $option),
            Func::TimeDiff => "TIMESTAMPDIFF(MICROSECOND, TIMESTAMP('2000-01-01', $b), TIMESTAMP('2000-01-01', $a))",
            Func::MakeDate, Func::MakeTimestamp, Func::ToTimestamp, Func::LastDay, Func::DateBin, Func::LocalTimestamp => MySqlDates::made($fn, $option, $args),
            Func::ParseDate => MySqlZones::read($a, (string) $option, $this->spelling->literal(...)),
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
            Func::AddInterval => $option === 'interval' ? MySqlDates::addMixed($a, $b) : MySqlDates::addInterval($a, $b, (string) $option),
            Func::IntervalOf => $option === 'months' ? "(CAST($a AS DECIMAL(65, 0)) * " . MySqlDates::SHIFT . ')' : "CAST($a AS DECIMAL(65, 0))",
            Func::IntervalMonths => MySqlDates::intervalMonths($a),
            Func::IntervalTime => MySqlDates::intervalTime($a),
            Func::IntervalCompare => IntervalOrder::compare((string) $option, $a, $b, 'DECIMAL(65, 0)', MySqlDates::monthDays(...)),
            Func::Is => "($a IS $option)",
            // the standard's own words for it: a period turned about if need be, its first moment in it, its last one not
            Func::Overlaps => "(SELECT p.a > p.c AND NOT (p.a >= p.d AND p.b >= p.d) OR p.c > p.a AND NOT (p.c >= p.b AND p.d >= p.b) OR p.a = p.c AND (p.b <> p.d OR p.b = p.d)"
                . " FROM (SELECT COALESCE(LEAST(o.a, o.b), o.a, o.b) AS a, GREATEST(o.a, o.b) AS b, COALESCE(LEAST(o.c, o.d), o.c, o.d) AS c, GREATEST(o.c, o.d) AS d"
                . ' FROM (SELECT ' . implode(', ', array_map(static fn (string $v, string $n): string => "CAST($v AS DATETIME(6)) AS $n", $args, ['a', 'b', 'c', 'd'])) . ') AS o) AS p)',
            Func::Whole => "CASE WHEN $a = TRUNCATE($a, 0) THEN CAST($a AS SIGNED) ELSE CAST(UUID_TO_BIN(CONCAT('not a whole number of months: ', $a)) AS SIGNED) END",
            Func::Diff => match ($option) {
                'month', 'quarter', 'year' => WholeMonths::diff(MySqlDates::months($b, $a), (string) $option, 'DIV'),
                'interval' => IntervalOrder::period($b, $a, MySqlDates::months(...), static fn (string $later, string $earlier, string $months): string
                    => "TIMESTAMPDIFF(MICROSECOND, ($earlier + INTERVAL $months MONTH), $later)", 'DECIMAL(65, 0)'),
                default => 'TIMESTAMPDIFF(' . strtoupper((string) $option) . ", $b, $a)", // whole units elapsed; MICROSECOND: exact
            },
            Func::DayOfWeek => "(WEEKDAY($a) + 1)",
            Func::Repeat, Func::SplitPart, Func::SplitToArray, Func::JoinArray, Func::ConcatWs, Func::Overlay, Func::Translate, Func::Initcap, Func::Encode, Func::Decode, Func::OctetLength, Func::Ascii, Func::Chr => $this->ofString($fn, $option, $args),
            // of a text its bytes in UTF-8, whatever the column keeps
            Func::Md5, Func::Sha1, Func::Sha2 => strtoupper($fn->value) . '('
                . (str_ends_with((string) $option, 'b') ? $a : "CONVERT($a USING utf8mb4)")
                . ($fn === Func::Sha2 ? ', ' . (int) $option : '') . ')',
            default => strtoupper($fn->value) . '(' . implode(', ', $args) . ')',
        };
    }

    /** @param list<string> $args */
    private function ofString(Func $fn, ?string $option, array $args): string
    {
        $this->longConcat = $this->longConcat || $fn === Func::JoinArray || $fn === Func::Initcap || $fn === Func::Translate && $option === null;

        return MySqlStrings::call($fn, $option, $args);
    }

    protected function stringAgg(string $value, string $separator, array $order, ?string $filter): string
    {
        if ($filter !== null) {
            $distinct = str_starts_with($value, 'DISTINCT ') ? 'DISTINCT ' : '';
            $value = $distinct . 'CASE WHEN ' . $filter . ' THEN ' . substr($value, strlen($distinct)) . ' END';
        }

        return 'GROUP_CONCAT(' . $value . ($order === [] ? '' : ' ORDER BY ' . implode(', ', $order)) . ' SEPARATOR ' . $separator . ')';
    }

    protected function arrayAgg(string $value, array $order, \EugeneErg\Preparer\Expression\ArrayOf $of, ?string $filter): string
    {
        return MySqlArrays::aggregate($value, $order, MySqlRefusal::noMatrix($of), $filter);
    }

    /** A boolean is 0 or 1 here: all true is the least of them, any true the greatest. */
    protected function boolAggregate(bool $and): string
    {
        return $and ? 'MIN' : 'MAX';
    }

    protected function percentile(\EugeneErg\Preparer\Expression\Aggregate\Percentile $of, string $value, array $order, ?string $filter): string
    {
        $this->longConcat = true;

        return MySqlPercentile::of($of, $value, $order, $filter);
    }

    protected function mode(\EugeneErg\Preparer\Expression\Aggregate\Mode $of, string $value, array $order, ?string $filter): string
    {
        $this->longConcat = true;

        return MySqlPercentile::mode($of, $value, $order, $filter);
    }

    /** ANY_VALUE of MySQL is of any row, a NULL too: the least is one of the values. */
    protected function anyValue(string $value, SqlType $type, ?string $filter): string
    {
        return $type->isFigure()
            ? throw new PlacementException(PlacementError::FeatureNotSupported, 'ANY_VALUE of a figure in MySQL: it gives that of any row, NULL too, and has no other aggregate of figures.')
            : $this->aggregate('MIN', $value, false, $filter);
    }

    protected function countDistinct(array $values, ?string $filter): string
    {
        $values[0] = $filter === null ? $values[0] : "CASE WHEN $filter THEN $values[0] END";

        return 'COUNT(DISTINCT ' . implode(', ', $values) . ')';
    }

    protected function covariance(\EugeneErg\Preparer\Expression\Aggregate\Covariance $of, string $value, string $other, ?string $filter): string
    {
        return MySqlCovariance::of($of, $value, $other, $filter);
    }

    protected function treeRow(array $values): string
    {
        return MySqlTree::row(array_map(fn (Plain\Value $v): string => Bytes::of($v->of) ? 'HEX(' . $this->value($v) . ')' : $this->jsonValue($v), $values));
    }

    protected function treePath(string $row, ?string $before): string
    {
        return MySqlTree::path($row, $before);
    }

    protected function treePassed(string $row, string $path): string
    {
        return MySqlTree::passed($row, $path);
    }

    protected function treeKey(array $values, ?string $level, ?string $before): string
    {
        $keys = array_map(fn (Plain\Value $v): string => MySqlTree::key($this->sorted($v), $v->of->sqlType()), $values);

        return $level === null ? MySqlTree::depth($keys, $before) : MySqlTree::level($level, $keys);
    }

    protected function treeSort(string $order): string
    {
        $this->longKeys = true;

        return MySqlTree::sort($order);
    }

    /** The keys of a deep tree are long, and a sort of rows longer than a part of the buffer fails: it takes as much of it as it needs. */
    protected function hint(): string
    {
        return $this->longKeys
            ? str_replace('/*+ ', '/*+ SET_VAR(sort_buffer_size = 67108864) ', parent::hint() ?: '/*+ */')
            : parent::hint();
    }

    /** GROUP_CONCAT stops at group_concat_max_len (1024 by default): lifted for this statement only. */
    protected function longConcatHint(): string
    {
        return '/*+ SET_VAR(group_concat_max_len = 4294967295) */';
    }

    protected function series(Plain\Series $series, string $from, string $to, string $alias, string $name): string
    {
        $beside = !$series->from instanceof Plain\Constant || !$series->to instanceof Plain\Constant;

        if ($beside && !$this->spelling->atLeast('8.0.14')) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'A series between values of the query has to be LATERAL.');
        }

        return MySqlSeries::of($from, $to, $series->of->step, $series->ofDays(), $beside, $alias, $name);
    }

    protected function span(Span $span): string
    {
        if ($span->months !== 0 && $span->microseconds !== 0) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'A RANGE measured in months and days at once.');
        }

        [$amount, $unit] = $span->months === 0 ? $span->time() : [abs($span->months), 'MONTH'];

        return "INTERVAL $amount $unit";
    }

    protected function window(Plain\Windowed $v): string
    {
        $v = $this->overGroups(MySqlFrames::simple($v));
        $frame = $v->function->window->frame;

        if ($frame?->exclude !== null && $frame->kind === Frame::RANGE) {
            $key = $this->key($v->order[0]);

            // a row without the value would take all the others, which are not at a distance from it
            if ($key->nullable && ($key->nulls === Nulls::Last ? $frame->start : $frame->end) === null) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'EXCLUDE from a RANGE between an edge and a distance, ordered by a value that may be NULL: describe the column as NOT NULL, or give both bounds.');
            }
        }

        $pieces = MySqlFrames::pieces($v);
        $write = fn (Plain\Windowed $piece): string => parent::window($this->measured($piece));

        return $pieces === null ? $write($v) : MySqlFrames::joined($v, $write, $pieces, fn (Plain\Value $key): string => $this->value($key));
    }

    /** An expression the rows are grouped by is not known in the arguments of a window; its one value of a group is. */
    private function overGroups(Plain\Windowed $v): Plain\Windowed
    {
        if (!$this->grouped) {
            return $v;
        }

        $known = new Rewriting(fn (Plain\Value $a): ?Plain\Value => $a instanceof Plain\Applied && !self::has($a, static fn (Plain\Value $p): bool => $p instanceof Plain\Aggregated || $p instanceof Plain\Nested)
            ? new Plain\Constant(new RawSql('ANY_VALUE(' . $this->value($a) . ')', $this->spelling->family(), $a->of->sqlType()))
            : null);

        return new Plain\Windowed($v->function, $known->all($v->arguments), $v->default === null ? null : $known->value($v->default), $v->partition, $v->order, $v->filter);
    }

    /**
     * A frame measured by the value has one key, so no x IS NULL before it. Where the NULLs go the other way and an
     * edge of the frame depends on it, the key is turned over: -x DESC is x with NULLs last.
     */
    private function measured(Plain\Windowed $v): Plain\Windowed
    {
        $frame = $v->function->window->frame;

        if ($frame === null || $frame->kind !== Frame::RANGE || !$frame->measured()) {
            return $v;
        }

        $key = $this->key($v->order[0]);
        $of = $v->order[0]->value->of;
        $signed = $of instanceof Field && $of->columnType()?->unsigned === false;
        $sql = $of->sqlType() === SqlType::Integer && !$signed ? "CAST($key->sql AS SIGNED)" : $key->sql; // an unsigned number is not measured below 0
        $turned = $key->nullable && $key->nulls !== ($key->descending ? Nulls::Last : Nulls::First) && ($frame->start === null || $frame->end === null);

        if ($turned && ($frame->start instanceof Span || $frame->end instanceof Span)) {
            $time = static fn (int|float|Span|null $b): int|float|null => !$b instanceof Span ? $b : ($b->months === 0 ? $b->microseconds : throw new PlacementException(
                PlacementError::FeatureNotSupported,
                'A RANGE from the edge to a number of months, ordered by a date that may be NULL: describe the column as NOT NULL, leave its NULLs out, or measure in days.',
            ));
            $frame = new Frame($frame->kind, $time($frame->start), $time($frame->end));
            $sql = "TIMESTAMPDIFF(MICROSECOND, $sql, TIMESTAMP'1970-01-01 00:00:00')";
        } elseif ($turned) {
            $sql = "-($sql)";
        }

        $v = MySqlFrames::framed($v, $frame);
        $order = new Plain\Order(new Plain\Constant(new RawSql($sql, $this->spelling->family())), $turned ? !$key->descending : $key->descending);

        return new Plain\Windowed($v->function, $v->arguments, $v->default, $v->partition, [$order], $v->filter);
    }

    protected function windowOrder(Plain\Windowed $v): array
    {
        $only = $v->order[0]->value ?? null;

        return $only instanceof Plain\Constant && $only->of instanceof RawSql ? [$only->of->sql . ($v->order[0]->descending ? ' DESC' : '')] : parent::windowOrder($v);
    }

    protected function orderItem(SortKey $key): string
    {
        // MySQL's own: NULL less than any value; no NULLS FIRST / LAST, so x IS NULL goes first where it differs
        $own = $key->descending ? Nulls::Last : Nulls::First;
        $plain = $key . ($key->descending ? ' DESC' : '');
        // a grouped expression is known by itself, not inside x IS NULL; of a DISTINCT query — by its name
        $test = ($key->grouped ? 'ANY_VALUE(' . $key->sql . ')' : $key->listed ?? ($key->loose ? "($key->sql)" : $key->sql)) . ' IS NULL';
        // the total row of ROLLUP is NULL where the column never is: MySQL takes x IS NULL for false there
        $test = $key->inSets ? "(GROUPING($key->sql) = 1 OR $test)" : $test;

        return $key->nulls === $own || !$key->nullable ? $plain : $test . ($key->nulls === Nulls::First ? ' DESC' : '') . ', ' . $plain;
    }

    protected function inetSort(string $inet): string
    {
        return MySqlInet::sort($inet);
    }

    protected function enumPositions(string $array, array $values): string
    {
        $field = 'FIELD(j.e, ' . implode(', ', array_map(fn (int|float|string|bool|null $v): string => $this->spelling->literal($v), $values)) . ')';

        // in their order: JSON_ARRAYAGG of a window ordered by the elements' numbers
        return "(SELECT CASE WHEN q.a IS NULL THEN NULL ELSE COALESCE((SELECT JSON_ARRAYAGG(CASE WHEN j.e IS NULL THEN NULL ELSE $field END)"
            . " OVER (ORDER BY j.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) FROM JSON_TABLE(q.a, '\$[*]' COLUMNS (n FOR ORDINALITY, e VARCHAR(16383) PATH '\$')) AS j LIMIT 1), JSON_ARRAY()) END"
            . " FROM (SELECT (SELECT $array) AS a) AS q)";
    }

    protected function setSort(string $set): string
    {
        return $set; // an unsigned number
    }

    protected function rangeAgg(string $value, \EugeneErg\Preparer\Expression\RangeOf $of, ?string $filter): string
    {
        return MySqlMultiRanges::aggregate($filter === null ? $value : "CASE WHEN $filter THEN $value END", $of);
    }

    protected function unnestRanges(string $multirange, string $alias, string $value, string $ordinality): string
    {
        return MySqlMultiRanges::unnest($multirange, $alias, $value, $ordinality);
    }

    protected function rangeSort(string $range, \EugeneErg\Preparer\Expression\RangeOf $of): string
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
            return MySqlInet::cast($a, MySqlRefusal::fail(...));
        }

        $type = match (true) {
            $to === SqlType::Numeric && $detail !== '' => "DECIMAL($detail)",
            $to === SqlType::Float && $detail !== '' => 'FLOAT',
            $to === SqlType::String && $detail !== '' => "CHAR($detail)",
            $to === SqlType::DateTime => $detail === 'date' ? 'DATE' : 'DATETIME' . ($detail === '0' ? '' : '(' . ($detail === '' ? '6' : $detail) . ')'),
            $to === SqlType::Time && $detail !== '' => "TIME($detail)",
            default => $this->castType($to),
        };
        $cast = "CAST($a AS $type)";
        $number = in_array($from, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true);

        if ($to === SqlType::String && in_array($from, [SqlType::Boolean, SqlType::DateTime, SqlType::Time], true)) {
            $text = match ($from) {
                SqlType::Boolean => "CASE WHEN $a THEN 'true' WHEN NOT $a THEN 'false' END", // PostgreSQL's text of a boolean
                SqlType::Time => "TIME_FORMAT($a, '%H:%i:%s')",
                default => "DATE_FORMAT($a, '%Y-%m-%d %H:%i:%s')", // Y-m-d H:i:s whatever fractions the column keeps
            };

            return $detail === '' ? $text : MySqlText::computed("CAST($text AS $type)");
        }

        if ($to === SqlType::Boolean && $number) {
            return "($a <> 0)";
        }

        // an enum is its number to a CAST: its text first
        $text = "CAST($a AS CHAR)";
        // of constants alone MySQL would compute the failure beforehand, even where it is not reached: RAND() is no constant
        $late = str_contains($a, '`') ? '' : ', LEFT(RAND(), 0)';
        $fails = static fn (string $name): string => MySqlRefusal::fail("CONCAT('invalid input for type $name: ', $text$late)", $to === SqlType::Boolean || $to === SqlType::Integer ? 'SIGNED' : $type);
        $checked = static fn (string $fits, string $value, string $name): string => "CASE WHEN $a IS NULL THEN NULL WHEN $fits THEN $value ELSE " . $fails($name) . ' END';

        if ($to === SqlType::Integer && ($from === SqlType::String || $number && ($from !== SqlType::Integer || str_ends_with($detail, '!') || $detail === '2'))) {
            [$min, $max] = \EugeneErg\Preparer\Schema\ColumnType::integer($detail === '' ? 4 : (int) $detail)->range();

            return $from === SqlType::String
                ? $checked("REGEXP_LIKE($text, '^[[:space:]]*[+-]?[0-9]+[[:space:]]*$') AND CAST($text AS DECIMAL(65, 0)) BETWEEN $min AND $max", "CAST($text AS SIGNED)", 'integer')
                : $checked("ROUND($a) BETWEEN $min AND $max", $cast, 'integer');
        }

        if (($to === SqlType::Numeric || $to === SqlType::Float) && ($from === SqlType::String || $number && $detail !== '' && $to === SqlType::Numeric)) {
            $fits = $from === SqlType::String ? ["REGEXP_LIKE($text, '" . Texts::JSON_NUMBER . "')"] : [];
            $exact = $from === SqlType::String ? $text : $a;

            if ($to === SqlType::Numeric) {
                [$precision, $scale] = $detail === '' ? [65, 30] : array_map(static fn (string $n): int => (int) $n, explode(',', $detail));
                $fits[] = "ABS(CAST($exact AS DOUBLE)) < 1e35";
                $fits[] = $detail === '' ? '' : "ABS(ROUND(CAST($exact AS DECIMAL(65, 30)), $scale)) < 1" . str_repeat('0', $precision - $scale);
            }

            return $checked(implode(' AND ', array_filter($fits)), "CAST($exact AS $type)", $to === SqlType::Numeric ? 'numeric' : 'double precision');
        }

        // of an unknown type too: whatever the column is, its text tells — 5, 0.5, 'yes'; a bit is a byte
        if ($to === SqlType::Boolean && ($from === SqlType::String || $from === SqlType::Unknown)) {
            $word = "LOWER(TRIM($text))";
            $any = $from === SqlType::String ? '' : " WHEN CAST($a AS BINARY) = 0x01 THEN TRUE WHEN CAST($a AS BINARY) = 0x00 THEN FALSE"
                . " WHEN REGEXP_LIKE($word, '" . Texts::JSON_NUMBER . "') THEN CAST($word AS DOUBLE) <> 0";

            return "CASE WHEN $a IS NULL THEN NULL WHEN $word IN (" . Texts::TRUE_WORDS . ") THEN TRUE WHEN $word IN (" . Texts::FALSE_WORDS . ") THEN FALSE$any ELSE "
                . $fails('boolean') . ' END';
        }

        if ($to === SqlType::DateTime && $from === SqlType::String) {
            return $checked("REGEXP_LIKE($text, '" . Texts::DATE_TEXT . "') AND CAST($text AS $type) IS NOT NULL", "CAST($text AS $type)", 'timestamp');
        }

        if ($to === SqlType::Time && $from === SqlType::String) {
            return $checked("REGEXP_LIKE($text, '" . Texts::TIME_TEXT . "')", "CAST($text AS $type)", 'time');
        }

        // an index takes no text without an end, and compares by the rules of its table
        return $to === SqlType::String && !$this->inTable ? MySqlText::computed($cast) : $cast;
    }

    /** MySQL 8.0.19+ reads the offset and gives the time in the session's zone, as a TIMESTAMP column shows it. */
    protected function dateOf(string $sql, bool $day): string
    {
        return "CAST($sql AS " . ($day ? 'DATE' : 'DATETIME(6)') . ')';
    }

    protected function timeOf(string $sql): string
    {
        return "CAST($sql AS TIME(6))";
    }

    protected function bytes(Literal|Param $value): string
    {
        if ($value instanceof Literal && $this->inline && is_string($value->value)) {
            return MySqlSpelling::hex($value->value);
        }

        // a parameter alone is a text of the connection's letters
        return 'CAST(' . ($value instanceof Param ? $this->param($value) : $this->param($value->value, $value->secret)) . ' AS BINARY)';
    }

    protected function moment(string $sql): string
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

    /** No index is read by (a, b) > (x, y); taken apart, it is. */
    protected function rowOrder(\EugeneErg\Preparer\Expression\Function\RowOrder $order, bool $volatile): \EugeneErg\Preparer\Expression\Expression
    {
        return $volatile ? $order : $order->apart();
    }

    /** It comes as text, and next to it numbers are compared as texts or counted as floats, whatever the column. */
    protected function fraction(string $sql, int|float|string|null $value, bool $known): string
    {
        return $this->constant($sql, SqlType::Numeric, $value);
    }

    /** No FILTER: CASE WHEN … THEN value END inside, which skips the same rows (docs/functions.md). */
    protected function aggregate(string $function, ?string $value, bool $distinct, ?string $filter): string
    {
        $value = $filter === null ? $value : 'CASE WHEN ' . $filter . ' THEN ' . ($value ?? '1') . ' END';

        if ($value !== null && in_array($function, ['BIT_AND', 'BIT_OR', 'BIT_XOR'], true)) {
            return MySqlBits::aggregate($function, $value);
        }

        return $function . '(' . ($value === null ? '*' : ($distinct ? 'DISTINCT ' : '') . $value) . ')';
    }

    protected function constant(string $sql, SqlType $type, int|float|string|null $value): string
    {
        // as many digits as it has: GREATEST(10, '7.5') is '7.5', and 0.1 * '0.2' is a float
        if (is_int($value) || preg_match('/^-?(\d+)(?:\.(\d+))?$/', (string) $value, $digits) !== 1) {
            return $sql;
        }

        $scale = strlen($digits[2] ?? '');
        $precision = strlen($digits[1]) + $scale;

        return $scale <= 30 && $precision <= 65 ? sprintf('CAST(%s AS DECIMAL(%d, %d))', $sql, $precision, $scale) : $sql;
    }

    protected function json(bool $object, array $parts): string
    {
        return ($object ? 'JSON_OBJECT(' : 'JSON_ARRAY(') . implode(', ', $parts) . ')';
    }

    protected function jsonParam(string $sql, SqlType $type): string
    {
        return $type === SqlType::Numeric ? "($sql + 0)" : parent::jsonParam($sql, $type); // a float of PHP: 1.5, not 1.500000…
    }

    /** MySQL has no TABLESAMPLE: each row is taken by chance. The limit keeps them counted once: without it MySQL would do it anew for each row joined. */
    protected function sampled(string $table, string $alias, Sample $sample): string
    {
        $percent = $sample->percent;

        if ($percent instanceof Param) {
            $given = 'CAST(' . $this->param($percent) . ' AS DOUBLE)';
            $percent = "CASE WHEN $given BETWEEN 0 AND 100 THEN $given ELSE " . MySqlRefusal::fail("CONCAT('a sample is of 0 to 100 percent, not ', COALESCE($given, 'NULL'))", 'DOUBLE') . ' END';
        } else {
            $percent = json_encode($percent, JSON_THROW_ON_ERROR);
        }

        $seed = $sample->seed instanceof Param ? $this->param($sample->seed) : (string) $sample->seed;

        return "(SELECT * FROM $table WHERE RAND($seed) * 100 < $percent LIMIT 18446744073709551615) AS $alias";
    }

    protected function lockSample(): void
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, 'FOR UPDATE of a sample in MySQL: it is a subquery there, and its rows are not locked. Take the keys, then lock the rows of the table by them.');
    }

    protected function jsonContains(array $arguments, ?string $shape): string
    {
        [$json, $what] = $arguments;

        if ($shape === null) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'In MySQL what JSON contains is looked for by its members, and here they are not known: an array of them, ->contains([\'a\' => $t->b]), not JSON of a column.');
        }

        /** @var array{string, array<mixed>} $shape */
        $shape = json_decode($shape, true, flags: JSON_THROW_ON_ERROR);
        $of = [$this->value($json), $this->value($what)];
        $ofRows = static fn (Plain\Value $v): bool => $v instanceof Plain\Aggregated || $v instanceof Plain\Windowed;
        $columns = [];

        // each is read many times: what is neither a column nor written in the query is counted once
        foreach ([$json->of instanceof Field, !self::has($what, static fn (Plain\Value $v): bool => !$v instanceof Plain\Constant && !$v instanceof Plain\Applied)] as $i => $simple) {
            if (!$simple && !self::has($json, $ofRows) && !self::has($what, $ofRows)) {
                $columns[] = "$of[$i] AS c$i";
                $of[$i] = "p.c$i";
            }
        }

        $sql = 'CASE WHEN ' . $of[0] . ' IS NOT NULL THEN COALESCE(' . MySqlJson::contains($of[0], $of[1], $shape, $this->spelling->literal(...)) . ', FALSE) END';

        return $columns === [] ? "($sql)" : "(SELECT $sql FROM (SELECT " . implode(', ', $columns) . ') AS p)';
    }

    protected function jsonSet(string $json, array $tree): string
    {
        return MySqlJson::set($json, '\'$\'', $tree);
    }

    protected function jsonJoined(array $parts): string
    {
        return count($parts) === 1 ? $parts[0] : 'JSON_MERGE_PRESERVE(' . implode(', ', $parts) . ')';
    }

    protected function inJson(string $sql, SqlType $type, ?ColumnType $column): string
    {
        return MySqlJsonBuild::value($sql, $type, $column);
    }

    protected function jsonArrayAgg(string $value, array $order, array $types, bool $nulls, ?string $filter): string
    {
        return $order === [] && $nulls && $filter === null
            ? "JSON_ARRAYAGG($value)"
            : MySqlJsonBuild::array($value, array_map(static fn (SortKey $k): string => $k->sql, $order), $types, $nulls, $filter, fn (array $columns): string => $this->orderBy(
                array_map(static fn (SortKey $k, string $column): SortKey => $k->readAs($column), $order, $columns),
            ));
    }

    protected function comparedText(array $of, array $sql): array
    {
        foreach ($of as $value) {
            if ($value->sqlType() !== SqlType::String || Bytes::of($value) || MySqlText::isRuled($value) || $value instanceof Literal && $value->value === null) {
                return $sql;
            }
        }

        $sql[0] = MySqlText::computed($sql[0]);

        return $sql;
    }

    protected function textOf(string $sql, bool $bytes): string
    {
        return $bytes ? "HEX($sql)" : parent::textOf($sql, $bytes);
    }

    protected function jsonObjectAgg(string $key, string $value, ?string $filter): string
    {
        return $filter === null ? "JSON_OBJECTAGG($key, $value)" : MySqlJsonBuild::object($key, $value, $filter);
    }

    protected function defaultValues(): string
    {
        return ' () VALUES ()';
    }

    protected function rowCell(string $sql, SqlType $type): string
    {
        // compared as our columns are, case and accents counting, and with a column of any other collation; without
        // it the connection's collation is the column's, and MySQL refuses to compare the two
        return $type === SqlType::String
            ? 'CAST(' . $sql . ' AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_as_cs'
            : parent::rowCell($sql, $type);
    }

    protected function typedValue(string $sql, SqlType $type): string
    {
        return $sql;
    }

    protected function assemble(SelectParts $parts): string
    {
        return match (true) {
            $parts->ties => $this->tied($parts),
            $parts->distinctOn !== [] => $this->firstOfEach($parts),
            default => parent::assemble($parts),
        };
    }

    /** No DISTINCT ON: the rows numbered within each, the first ones read. The order of the result goes along as columns. */
    private function firstOfEach(SelectParts $parts): string
    {
        $around = $this->spelling->quote(($parts->alias)());
        [$list, $columns] = $this->named($parts->list);
        $names = array_map(static fn (string $c): string => $around . '.' . $c . ' AS ' . $c, $columns);
        $order = [];

        foreach ($parts->orderBy as $i => $key) {
            $column = $this->spelling->quote('__o' . ($i + 1));
            $list[] = $key->sql . ' AS ' . $column;
            $order[] = $key->readAs($around . '.' . $column);
        }

        $number = $this->spelling->quote('__n');
        $list[] = 'ROW_NUMBER() OVER (PARTITION BY ' . implode(', ', array_map(static fn (SortKey $key): string => $key->sql, $parts->distinctOn))
            . $this->orderBy(array_map(static fn (SortKey $key): SortKey => $key->written(), $parts->first)) . ') AS ' . $number;
        $rows = $this->selected(new SelectParts(
            $list,
            $parts->from,
            $parts->where,
            $parts->groupBy,
            $parts->having,
            [],
            null,
            0,
            '',
            false,
            [],
            [],
            $parts->alias,
        ), '');

        return 'SELECT ' . ($names === [] ? '1' : implode(', ', $names)) . ' FROM (' . $rows . ') AS ' . $around
            . ' WHERE ' . $around . '.' . $number . ' = 1' . $this->orderBy($order) . $this->limitOffset($parts->limit, $parts->offset);
    }

    protected function joinWord(JoinType $type, bool $lateral, bool $conditioned): string
    {
        if ($lateral && !$this->spelling->atLeast('8.0.14')) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'The subquery has to be LATERAL here.');
        }

        return parent::joinWord($type, $lateral, $conditioned);
    }

    protected function adapted(Plain\Select $select): Plain\Select
    {
        $select = MySqlFrames::ranked(UnreadJoins::without(parent::adapted($select)), fn (): string => $this->alias());
        $select = (new FullJoin(fn (): string => $this->alias()))->replace($select);
        $select = $select->grouping !== null && !$this->writesGrouping($select->grouping[0], $select->keys !== [])
            ? (new SpreadGrouping())->spread($select)
            : $select;

        return (new InnerKeys(fn (): string => $this->alias()))->split($select, static fn (): bool => true, static fn (): bool => false, true);
    }

    /** Only WITH ROLLUP, and it would roll up the keys of a joined subquery too. */
    private function writesGrouping(string $mode, bool $withKeys): bool
    {
        return $mode === 'ROLLUP' && !$withKeys;
    }

    protected function grouping(string $mode, array $sets, array $keys): string
    {
        return $this->writesGrouping($mode, $keys !== [])
            ? implode(', ', $sets[0]) . ' WITH ROLLUP'
            : throw new PlacementException(PlacementError::FeatureNotSupported, $mode . ': MySQL has only WITH ROLLUP.');
    }

    protected function lock(LockMode $mode, LockWait $wait, array $of): string
    {
        return in_array($mode, [LockMode::Update, LockMode::Share], true)
            ? parent::lock($mode, $wait, $of)
            : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('FOR %s %s.', $mode->value, $wait->value));
    }

    /**
     * Inside another query MySQL (8.0.46) compares a NULL by what was in its place in the row before: among (3, NULL) and
     * (NULL, 'x') it finds (3, 'x'). Whether each value is NULL is compared too, and is right.
     */
    protected function comparable(Plain\Union $union): Plain\Union
    {
        if (!$this->spelling->atLeast('8.0.31')) {
            return $union; // [NOT] EXISTS, see compared()
        }

        $columns = $union->columns;
        $parts = array_map(static fn (Plain\Select $p): Plain\Select => clone $p, $union->parts);
        $mayBeNull = static fn (Plain\Select $p, string $name): bool => !isset($p->list[$name]) || count($p->from) !== 1 || !$p->from[0]->source instanceof Table || !self::withoutNulls($p->list[$name]->of);

        foreach (array_map('strval', array_keys($union->columns)) as $i => $name) {
            if (array_filter($parts, static fn (Plain\Select $p): bool => $mayBeNull($p, $name)) === []) {
                continue;
            }

            foreach ($parts as $part) {
                $value = $part->list[$name] ?? null;
                $part->list["__n$i"] = $value === null ? $this->raw('TRUE') : new Plain\Applied(new IsNull($value->of), [$value]);
            }

            $columns["__n$i"] = SqlType::Boolean;
        }

        return count($columns) === count($union->columns) ? $union : new Plain\Union($union->operator, $union->distinct, $parts, $columns, $union->numbered);
    }

    /**
     * MySQL before 8.0.31 has no INTERSECT and EXCEPT: the DISTINCT form is written with [NOT] EXISTS and NULL-safe
     * equality, which means the same; the ALL form has no such equivalent (E15).
     */
    protected function compared(SetOperator $operator, bool $distinct, array $queries, array $columns, Closure $alias): string
    {
        if ($this->spelling->atLeast('8.0.31')) {
            // joined to by an index it makes for that, the result has the rows taken out of it too: read whole first
            return 'SELECT ' . implode(', ', array_filter($columns, static fn (string $c): bool => !str_starts_with($c, '`__n')))
                . ' FROM (' . parent::compared($operator, $distinct, $queries, $columns, $alias) . ') AS ' . $this->spelling->quote($alias()) . ' LIMIT 18446744073709551615';
        }

        if (!$distinct) {
            throw new PlacementException(PlacementError::FeatureNotSupported, $operator->value . ' ALL.');
        }

        $first = $this->spelling->quote($alias());
        $conditions = [];

        foreach (array_slice($queries, 1) as $query) {
            $other = $this->spelling->quote($alias());
            $same = array_map(fn (string $c): string => $this->nullSafeEquals($first . '.' . $c, $other . '.' . $c), $columns);
            $conditions[] = ($operator === SetOperator::Except ? 'NOT ' : '')
                . 'EXISTS (SELECT 1 FROM (' . $query . ') AS ' . $other . ' WHERE ' . implode(' AND ', $same) . ')';
        }

        return 'SELECT DISTINCT ' . implode(', ', array_map(static fn (string $c): string => $first . '.' . $c . ' AS ' . $c, $columns))
            . ' FROM (' . $queries[0] . ') AS ' . $first . ' WHERE ' . implode(' AND ', $conditions);
    }

    protected function checkWithOnce(): void
    {
        if (!$this->spelling->atLeast('8.0.46')) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'The same rows of a query with randomness, read twice: this version is not known to compute WITH once.');
        }
    }

    /** AUTO_INCREMENT always takes the number given. */
    protected function overriding(Overriding $whose): string
    {
        return $whose === Overriding::System
            ? ''
            : throw new PlacementException(PlacementError::FeatureNotSupported, 'OVERRIDING USER VALUE: leave the numbered column out of the insert.');
    }

    protected function inserted(string $into, string $with, string $rows): string
    {
        return $into . ' ' . $with . ltrim($rows);
    }

    /**
     * Assignments in an order where each value reads the columns before any is changed: MySQL assigns
     * left to right, and a value reading a column assigned before it would see the new value. A column
     * read by others goes after them; columns reading each other cannot be ordered (E15).
     *
     * @param array<string, Value> $set
     * @return array<string, Value>
     */
    protected function assignments(array $set, Place $target, ?Value $where = null): array
    {
        $columns = array_map('strval', array_keys($set));
        $common = Reading::columns($where, $target);
        $before = []; // column => columns it must be assigned before

        foreach ($set as $column => $value) {
            foreach ([...Reading::columns($value, $target), ...$common] as $read) {
                if ($read !== (string) $column && isset($set[$read])) {
                    $before[(string) $column][$read] = true; // (string) $column reads $read: assign it first
                }
            }
        }

        $ordered = [];

        while (count($ordered) < count($columns)) {
            $next = null;

            foreach ($columns as $column) {
                if (isset($ordered[$column])) {
                    continue;
                }

                // $column may go now unless an unplaced column reads it
                foreach ($columns as $reader) {
                    if (!isset($ordered[$reader]) && $reader !== $column && isset($before[$reader][$column])) {
                        continue 2;
                    }
                }

                $next = $column;
                break;
            }

            // of an UPDATE of a table with a key the new values are found first
            if ($next === null && $this->changed !== null && $this->rowKey($this->changed) !== null) {
                $this->crossed = true;

                return $set;
            }

            if ($next === null) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'MySQL assigns columns one by one, and %s read each other: there is no order in which each reads the old values. Of a table whose key is described the values are found first.',
                    implode(', ', array_diff($columns, array_keys($ordered))),
                ));
            }

            $ordered[$next] = $set[$next];
        }

        return $ordered;
    }

    protected function merge(Plain\Merge $merge, Plain\Statement $statement): string
    {
        throw new PlacementException(PlacementError::MergeByParts, 'MERGE in one statement.');
    }

    protected function returningClause(array $items): string
    {
        throw new PlacementException(PlacementError::ReturningNotSupported, 'RETURNING in one statement: run the query itself by fetchAll() of Connection.');
    }

    protected function noOld(\EugeneErg\Preparer\Expression\Old $old): \Throwable
    {
        return new PlacementException(PlacementError::ReturningNotSupported, 'RETURNING in one statement: run the query itself by fetchAll() of Connection.');
    }

    /** The row alias; VALUES(col) before 8.0.19, which has none. */
    protected function excludedRow(bool $values): string
    {
        return $values && !$this->spelling->atLeast('8.0.19') ? 'VALUES(%s)' : $this->spelling->quote('excluded') . '.%s';
    }

    protected function conflicting(string $rows, bool $values): string
    {
        $alias = ' AS ' . $this->spelling->quote('excluded');

        return match (true) {
            !$values => ' SELECT * FROM (' . ltrim($rows) . ')' . $alias,
            $this->spelling->atLeast('8.0.19') => $rows . $alias,
            default => $rows,
        };
    }

    /**
     * MySQL finds the row by any unique key, and takes no word of which: the row found is compared by the key asked for,
     * and when it is another one, with another e-mail and the same phone, the statement fails, as in PostgreSQL.
     */
    protected function onConflict(Plain\Insert $insert, Plain\Conflict $conflict, ?array $set, ?string $where): string
    {
        if ($conflict->among !== null) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'A unique index of some rows, among: …: MySQL has none.');
        }

        $table = $this->table($insert->into);
        $first = $this->spelling->quote($insert->columns[0]);
        $set ??= [$first => "$table.$first"]; // set to itself nothing changes

        foreach ($where === null ? [] : $set as $column => $value) {
            $set[$column] = "CASE WHEN $where THEN $value ELSE $table.$column END";
        }

        if ($conflict->key !== []) {
            // the first is assigned before anything is changed
            $column = array_key_first($set) ?? throw new LogicException('An upsert that sets nothing.');
            $set[$column] = $this->foundBy($insert, $conflict, $table, $set[$column]);
        }

        return ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $column, string $value): string => "$column = $value", array_keys($set), $set));
    }

    /** $value, when the row that is there and the one that was not inserted are the same by the key; an error otherwise. */
    private function foundBy(Plain\Insert $insert, Plain\Conflict $conflict, string $table, string $value): string
    {
        $this->insertedColumns = is_array($insert->rows) ? $insert->columns : [];
        $same = $names = [];

        foreach ($conflict->key as $key) {
            if (is_string($key)) {
                $names[] = $key;
                $same[] = $table . '.' . $this->spelling->quote($key) . ' = ' . $this->ofGiven($key);
                continue;
            }

            $names[] = $is = $this->ofIndex($key);
            $this->given = $conflict->place;
            $same[] = "($is) = (" . $this->ofIndex($key) . ')';
            $this->given = null;
        }

        // read from the row, or MySQL would work the reason out before there is a row
        $reason = 'CONCAT(' . $this->spelling->literal('the row is there by another unique key, not by ' . implode(', ', $names))
            . ", LEFT(CONCAT_WS('', $table." . $this->spelling->quote($insert->columns[0]) . '), 0))';

        return 'CASE WHEN ' . implode(' AND ', $same) . " THEN $value WHEN UUID_TO_BIN($reason) IS NULL THEN NULL END";
    }

    /** As the column would keep it. The alias has only what is given, and of a SELECT only what it was before it was put into the column. */
    protected function ofGiven(string $name): string
    {
        return in_array($name, $this->insertedColumns, true) ? parent::ofGiven($name) : 'VALUES(' . $this->spelling->quote($name) . ')';
    }

    protected function readColumn(ColumnType $type, string $sql): string
    {
        return MySqlColumns::readColumn($type, $sql);
    }

    protected function jsonMember(string $json, ColumnType $type): string
    {
        return MySqlArrays::member($json, $type, MySqlRefusal::fail(...));
    }

    protected function writeColumn(ColumnType $type, string $sql): string
    {
        return MySqlColumns::writeColumn($type, $sql);
    }

    protected function apart(string $sql, callable $value): string
    {
        return MySqlAlike::apart($sql, $value);
    }
}
