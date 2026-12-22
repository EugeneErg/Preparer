<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Compiler\Dialect\Writing\SelectParts;
use EugeneErg\Preparer\Compiler\Dialect\Writing\SortKey;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Aggregate as A;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\ArrayQuery;
use EugeneErg\Preparer\Expression\DefaultValue;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function as F;
use EugeneErg\Preparer\Expression\Function\Operator;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use LogicException;

/**
 * Step 2: an ordinary query → the text of one database (docs/placement.md, §5a). Knows nothing of nested access, CORRELATE
 * and lifting.
 *
 * @internal
 */
final class Writer
{
    private const NUMBERS = [SqlType::Integer, SqlType::Numeric, SqlType::Float];

    /** @var list<int|float|string|bool|Param|null> */
    private array $params = [];

    /** @var array<int, true> */
    private array $secrets = [];

    private int $aliases = 0;

    private bool $searches = false;

    private bool $longConcat = false;

    /** In an upsert's update: how the new row's column is written (sprintf with the quoted column). */
    private ?string $excluded = null;

    /** @param bool $inline values written into the text instead of parameters (DDL, views) */
    public function __construct(private readonly Dialect $dialect, private readonly bool $inline = false)
    {
    }

    public function statement(Plain\Statement $statement): CompiledQuery
    {
        $params = $secret = [];
        // placeholders are numbered in text order, whatever order they were created in
        $sql = (string) preg_replace_callback('/\x00(\d+)\x00/', function (array $m) use (&$params, &$secret): string {
            if (isset($this->secrets[(int) $m[1]])) {
                $secret[] = count($params);
            }

            $params[] = $this->params[(int) $m[1]];

            return $this->dialect->placeholder(count($params));
        }, $this->text($statement));

        return new CompiledQuery(
            $sql,
            $params,
            $statement->columns,
            [],
            $secret,
            [],
            $this->dialect->literal(...),
            $this->searches ? $this->dialect->searchSeesUncommitted() : null,
        );
    }

    public function text(Plain\Statement $statement): string
    {
        $this->aliases = $statement->aliases;
        $body = $statement->body;

        if ($body instanceof Plain\Insert) {
            return $this->hinted($this->insert($body, $statement)); // WITH goes where the dialect wants it
        }

        $sql = $body instanceof Plain\Select ? $this->select($body) : $this->modify($body);

        return $this->with($statement) . $this->hinted($sql);
    }

    /** An expression of a CHECK, a DEFAULT, an index. */
    public function expression(Plain\Value $value): string
    {
        return $this->value($value);
    }

    /** The dialect's hint for the whole statement, after its first word (MySQL: SET_VAR). */
    private function hinted(string $sql): string
    {
        $hint = $this->longConcat ? $this->dialect->longConcatHint() : '';

        return $hint === '' ? $sql : (string) preg_replace('/^(\w+) /', '$1 ' . $hint . ' ', $sql, 1);
    }

    // ---------------------------------------------------------------- INSERT / UPDATE / DELETE

    private function insert(Plain\Insert $insert, Plain\Statement $statement): string
    {
        $writer = $this->dialect->modify();
        $rows = ' ' . (is_array($insert->rows) ? 'VALUES ' . implode(', ', array_map(
            fn (array $row): string => '(' . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $row)) . ')',
            $insert->rows,
        )) : $this->select($insert->rows));
        $end = '';

        if ($insert->conflict !== null) {
            $conflict = $insert->conflict;
            $values = is_array($insert->rows);
            $writer->checkConflictKey($insert->into, $conflict->columns, $insert->columns);
            $this->excluded = $writer->excluded($values);
            $set = $conflict->set === null ? null : $this->assigned($writer->assignments($conflict->set, $conflict->place, $conflict->where));
            $end = $writer->onConflict(
                $this->table($insert->into),
                array_map(fn (string $name): string => $this->dialect->quote($name), $conflict->columns),
                $this->dialect->quote($insert->columns[0]),
                $set,
                $conflict->where === null ? null : $this->value($conflict->where),
            );
            $rows = $writer->conflicting($rows, $values);
        }

        return $writer->insert('INSERT INTO ' . $this->table($insert->into) . ' (' . $this->names($insert->columns) . ')', $this->with($statement), $rows)
            . $end . $this->returning($insert->returning);
    }

    private function modify(Plain\Modify $modify): string
    {
        $table = $this->table($modify->target);
        $alias = $this->place($modify->place);

        if ($modify->set === null) {
            $head = $this->dialect->deleteFrom($table, $alias);
        } else {
            $set = $this->assigned($this->dialect->modify()->assignments($modify->set, $modify->place));
            $head = 'UPDATE ' . $table . ' AS ' . $alias . ' SET '
                . implode(', ', array_map(static fn (string $column, string $value): string => $column . ' = ' . $value, array_keys($set), $set));
        }

        return $head . ($modify->where === [] ? '' : ' WHERE ' . $this->allOf($modify->where)) . $this->returning($modify->returning);
    }

    /**
     * @param array<string, Plain\Value> $set
     *
     * @return array<string, string> quoted column => value
     */
    private function assigned(array $set): array
    {
        $assigned = [];

        foreach ($set as $column => $value) {
            $assigned[$this->dialect->quote((string) $column)] = $this->value($value);
        }

        return $assigned;
    }

    /** @param array<string, Plain\Value> $values */
    private function returning(array $values): string
    {
        $items = [];

        foreach ($values as $name => $value) {
            $items[] = $this->value($value) . ' AS ' . $this->dialect->quote((string) $name);
        }

        return $items === [] ? '' : $this->dialect->modify()->returning($items);
    }

    private function table(Table|View $table): string
    {
        return ($table->getSchema() === null ? '' : $this->dialect->quote($table->getSchema()) . '.') . $this->dialect->quote($table->getName());
    }

    private function place(Plain\Place $place): string
    {
        return $place->table === null ? $this->dialect->quote((string) $place->alias) : $this->table($place->table);
    }

    // ---------------------------------------------------------------- WITH

    private function with(Plain\Statement $query): string
    {
        $items = [];

        foreach ($query->with as $entry) {
            if ($entry->once === true) {
                $this->dialect->select()->checkWithOnce();
            }

            $items[] = $this->dialect->quote($entry->name)
                . ($query->recursive ? ' (' . $this->names($entry->columns) . ')' : '')
                . ' AS' . ($entry->once === null ? '' : $this->dialect->withMaterialized($entry->once))
                . ' (' . $this->select($entry->body ?? throw new LogicException('An empty entry of WITH.'))
                . ($entry->step === null ? '' : ($entry->distinct ? ' UNION ' : ' UNION ALL ') . $this->select($entry->step)) . ')';
        }

        return $items === [] ? '' : 'WITH ' . ($query->recursive ? 'RECURSIVE ' : '') . implode(', ', $items) . ' ';
    }

    /** @param list<string> $names */
    private function names(array $names): string
    {
        return implode(', ', array_map(fn (string $name): string => $this->dialect->quote($name), $names));
    }

    private function alias(): string
    {
        return 't' . ++$this->aliases;
    }

    // ---------------------------------------------------------------- a query

    /** @param Plain\Union|null $union it is part number $part of */
    private function select(Plain\Select $s, ?Plain\Union $union = null, int $part = 0): string
    {
        if ($s->grouping !== null && !$this->dialect->select()->writesGrouping($s->grouping[0], $s->keys !== [])) {
            $s = (new SpreadGrouping())->spread($s);
        }

        $list = $s->bare ? array_map(fn (Plain\Value $v): string => $this->value($v), array_values($s->list)) : [];
        $positions = [];

        foreach ($s->bare || $union !== null ? [] : $s->list as $name => $value) {
            $list[] = $this->value($value) . ' AS ' . $this->dialect->quote((string) $name);

            // written twice, its constants would be other parameters and it another expression: GROUP BY 1, ORDER BY 1;
            // MySQL also reads DISTINCT … ORDER BY by the names and numbers of the list only
            if ($value instanceof Plain\Applied && ($s->distinct || self::hasConstant($value))) {
                $positions[(string) $value->of->identity()] ??= [count($list), (string) $name];
            }
        }

        if ($union?->numbered === true) {
            $list[] = $part . ' AS ' . $this->dialect->quote('k');
        }

        foreach ($union === null ? [] : $union->columns as $name => $type) {
            $list[] = (isset($s->list[$name]) ? $this->value($s->list[$name]) : 'CAST(NULL AS ' . $this->dialect->castType($type) . ')') . ' AS ' . $this->dialect->quote((string) $name);
        }

        $group = array_map(fn (Plain\Value $v): string => (string) ($positions[(string) $v->of->identity()][0] ?? $this->value($v)), $s->groupBy);
        $keys = array_map(fn (Plain\Value $v): string => $this->value($v), $s->keys);
        $key = fn (Plain\Order $o): SortKey => $this->key($o, $positions, $s->grouped, $s->distinct);

        $from = implode('', array_map(fn (Plain\Join $j, int $i): string => $this->join($j, $i), $s->from, array_keys($s->from)));
        $where = $this->allOf($s->where);
        $having = $this->allOf($s->having);
        $orderBy = array_map($key, $s->orderBy);
        $distinctOn = array_map(static fn (Plain\Value $v): SortKey => $key(new Plain\Order($v)), $s->distinctOn);
        $first = array_map($key, $s->first);
        $groupBy = $s->grouping === null ? [...$group, ...$keys] : [$this->dialect->select()->grouping(
            $s->grouping[0],
            array_map(fn (array $set): array => array_map(fn (Plain\Value $v): string => $this->value($v), $set), $s->grouping[1]),
            $keys,
        )];

        return $this->dialect->select()->select(new SelectParts(
            $s->bare && $list === [] ? ['1'] : $list,
            $from,
            $where,
            $groupBy,
            $having,
            $orderBy,
            $s->limit,
            $s->offset,
            $s->lock === null ? '' : $this->dialect->select()->lock($s->lock[0], $s->lock[1], array_map(fn (Plain\Place $p): string => $this->place($p), $s->lock[2])),
            $s->distinct,
            $distinctOn,
            $first,
            fn (): string => $this->alias(),
        ));
    }

    private function join(Plain\Join $join, int $i): string
    {
        $source = $this->source($join);

        if ($i === 0) {
            return ' FROM ' . $source;
        }

        $keyword = $join->source instanceof Plain\Numbers ? 'CROSS JOIN' : $this->dialect->select()->join($join->type, $join->lateral, $join->on !== []);

        return ' ' . $keyword . ' ' . $source . ($keyword === 'CROSS JOIN' ? '' : ' ON ' . ($join->on === [] ? 'TRUE' : $this->allOf($join->on)));
    }

    private function source(Plain\Join $join): string
    {
        $source = $join->source;
        $alias = $this->place($join->place);

        if ($source instanceof Plain\Rows) {
            [$rows, $columns] = $this->dialect->values(
                array_map(fn (array $row, int $i): array => array_map(fn (Plain\Value $cell): string => $i === 0 ? $this->typedCell($cell) : $this->value($cell), $row), $source->rows, array_keys($source->rows)),
                $source->columns,
            );

            return $rows . ' AS ' . $alias . $columns;
        }

        if ($source instanceof Plain\Unnest) {
            $arrays = array_map(fn (Plain\Value $v): string => $this->value($v), $source->arrays);
            $names = array_map(fn (string $name): string => $this->dialect->quote($name), $source->of->names);

            return $source->of->ranges !== null
                ? $this->dialect->unnestRanges($arrays[0], $alias, $names[0], $names[1])
                : $this->dialect->unnest($arrays, $source->of->of, $alias, array_slice($names, 0, -1), $names[count($names) - 1]);
        }

        return match (true) {
            $source instanceof Table, $source instanceof View => $this->table($source),
            $source instanceof Plain\With => $this->dialect->quote($source->name),
            $source instanceof Plain\Select => '(' . $this->select($source) . ')',
            $source instanceof Plain\Union => '(' . $this->union($source) . ')',
            $source instanceof Plain\Numbers => '(' . implode(' UNION ALL ', array_map(
                static fn (int $k): string => 'SELECT ' . $k . ($k === 1 ? ' AS k' : ''),
                range(1, $source->count),
            )) . ')',
        } . ' AS ' . $alias;
    }

    private function union(Plain\Union $union): string
    {
        $parts = [];

        foreach ($union->parts as $i => $part) {
            $sql = $this->select($part, $union, $i + 1);
            // with an order or a limit of its own it is in brackets: without them it would be the whole's
            $parts[] = $part->limit !== null || $part->offset !== 0 || $part->orderBy !== [] || $part->distinctOn !== [] ? '(' . $sql . ')' : $sql;
        }

        return $union->operator === SetOperator::Union
            ? implode($union->distinct ? ' UNION ' : ' UNION ALL ', $parts)
            : $this->dialect->select()->compared($union->operator, $union->distinct, $parts, array_map(fn ($c): string => $this->dialect->quote((string) $c), array_keys($union->columns)), fn (): string => $this->alias());
    }

    private function typedCell(Plain\Value $cell): string
    {
        $type = $cell->of->sqlType();
        $sql = $this->value($cell);

        return $type === SqlType::Unknown ? $sql : 'CAST(' . $sql . ' AS ' . ($type === SqlType::Array
            ? $this->dialect->arrayType(ArrayOf::of($cell->of) ?? throw new LogicException('An array of unknown elements in Values.'))
            : $this->dialect->castType($type)) . ')';
    }

    /**
     * Conditions joined by AND: an OR among them in parentheses, as AND binds tighter; alone it needs none.
     *
     * @param list<Plain\Value> $conditions
     */
    private function allOf(array $conditions): string
    {
        return implode(' AND ', array_map(
            fn (Plain\Value $c): string => count($conditions) > 1 && ($c->of instanceof F\AnyOf || $c->of instanceof RawSql) ? '(' . $this->value($c) . ')' : $this->value($c),
            $conditions,
        ));
    }

    // ---------------------------------------------------------------- ORDER BY

    /** @param array<string, array{int, string}> $positions values of the select list to be named by their number */
    private function key(Plain\Order $order, array $positions = [], bool $grouped = false, bool $distinct = false): SortKey
    {
        $of = $order->value->of;
        $column = $of instanceof Field && $of->source instanceof Table ? ($of->source->getColumns()[$of->name] ?? null) : null;
        // what has no NULLs needs nothing for them: a NOT NULL column, a value, random(), COUNT
        $nullable = !($column !== null && !$column->nullable) && !($of instanceof Literal && $of->value !== null) && !$of instanceof F\Random && !$of instanceof A\Count;
        $plain = in_array($of->sqlType(), [...self::NUMBERS, SqlType::String, SqlType::Boolean, SqlType::DateTime, SqlType::Unknown], true);
        $position = $plain ? $positions[(string) $of->identity()] ?? null : null;

        return new SortKey(
            $this->sorted($order->value),
            $order->descending,
            $order->nulls,
            $nullable,
            $position[0] ?? null,
            $position !== null && $distinct ? $this->dialect->quote($position[1]) : null,
            $plain && $grouped && $of instanceof F\FunctionCall && !self::has($order->value, static fn (Plain\Value $v): bool => $v instanceof Plain\Aggregated || $v instanceof Plain\Nested),
        );
    }

    /** What the value is sorted by. */
    private function sorted(Plain\Value $value): string
    {
        $type = $value->of instanceof Field ? $value->of->columnType() : null;
        $of = ArrayOf::of($value->of);
        $sql = $this->value($value);
        $this->longConcat = $this->longConcat || $of !== null && $type?->element?->kind !== TypeKind::Enum; // a key made of every element

        return match (true) {
            $type !== null && $type->kind === TypeKind::Enum => $this->dialect->enumSort($sql, $type->values),
            // an array of enums: by the positions of its elements in the list, as an enum sorts
            $type !== null && $type->kind === TypeKind::Array && $type->element?->kind === TypeKind::Enum => $this->dialect->arraySort(
                $this->dialect->enumPositions($sql, $type->element->values),
                new ArrayOf(ColumnType::bigInt()),
            ),
            // an array: by its elements, a NULL one greater than any value (docs/arrays.md)
            $of !== null => $this->dialect->arraySort($sql, $of),
            ($range = RangeOf::of($value->of)) !== null => $this->dialect->rangeSort($sql, $range),
            $value->of->sqlType() === SqlType::Inet => $this->dialect->inetSort($sql),
            $value->of->sqlType() === SqlType::Set => $this->dialect->setSort($sql),
            // PostGIS orders figures by their boxes, MySQL by their bytes: no order of ours (docs/geometry.md)
            $value->of->sqlType()->isFigure() => throw new PlacementException(PlacementError::FeatureNotSupported, 'Figures have no order: sort by a measure of them, ST_X or ST_Area (docs/geometry.md).'),
            default => $sql,
        };
    }

    /** @param \Closure(Plain\Value): bool $what */
    private static function has(Plain\Value $value, \Closure $what): bool
    {
        return $what($value) || $value instanceof Plain\Applied && array_filter($value->arguments, static fn (Plain\Value $a): bool => self::has($a, $what)) !== [];
    }

    private static function hasConstant(Plain\Value $value): bool
    {
        return self::has($value, static fn (Plain\Value $v): bool => $v instanceof Plain\Constant && ($v->of instanceof Literal || $v->of instanceof Param));
    }

    // ---------------------------------------------------------------- a value

    private function param(int|float|string|bool|null|Param $value, bool $secret = false): string
    {
        if ($this->inline) {
            if ($value instanceof Param) {
                throw new PlacementException(PlacementError::ParamInDdl, sprintf('Parameter :%s.', $value->name));
            }

            return $this->dialect->literal($value);
        }

        $this->params[] = $value;

        if ($secret) {
            $this->secrets[count($this->params) - 1] = true;
        }

        return "\0" . (count($this->params) - 1) . "\0";
    }

    private function value(Plain\Value $v): string
    {
        return match (true) {
            $v instanceof Plain\Constant => $this->constant($v->of),
            $v instanceof Plain\Column => $this->column($v),
            $v instanceof Plain\Applied => $this->call($v),
            $v instanceof Plain\Aggregated => $this->aggregate($v),
            $v instanceof Plain\Windowed => $this->window($v),
            $v instanceof Plain\Nested => $this->nested($v),
            $v instanceof Plain\ZeroIfNull => 'COALESCE(' . $this->value($v->value) . ', 0)',
            $v instanceof Plain\Typed => 'CAST(' . $this->value($v->value) . ' AS ' . $this->dialect->castType($v->of->sqlType()) . ')',
            $v instanceof Plain\OfPart => sprintf('CASE WHEN %s.%s = %d THEN %s END', $this->place($v->column->place), $this->dialect->quote('k'), $v->part, $this->column($v->column)),
            $v instanceof Plain\InSets => $this->inSets($v),
            default => throw new LogicException('No writing for ' . $v::class),
        };
    }

    private function constant(Expression $e): string
    {
        return match (true) {
            $e instanceof Literal => $e->moment ? $this->dialect->moment($this->param($e->value, $e->secret)) : $this->param($e->value, $e->secret),
            $e instanceof Param => $this->param($e),
            $e instanceof RawSql => $e->family === $this->dialect->family()
                ? $e->sql
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('SQL of %s read from the database: %s', $e->family, $e->sql)),
            $e instanceof Excluded => $this->excluded === null
                ? throw new LogicException('excluded() is a value of onConflictUpdate() only.')
                : sprintf($this->excluded, $this->dialect->quote($e->column)),
            $e instanceof DefaultValue => 'DEFAULT',
            default => throw new LogicException('Not a constant: ' . $e::class),
        };
    }

    private function column(Plain\Column $column): string
    {
        $place = $column->place;
        $sql = ($place->alias === null && $place->table === null ? '' : $this->place($place) . '.') . $this->dialect->quote($column->name);

        // a column kept in another form is read as what its type says (bit(n) as a number…)
        return $column->kept === null ? $sql : $this->dialect->readColumn($column->kept, $sql);
    }

    /** CUBE, GROUPING SETS by hand: a value outside the set of this row is NULL. */
    private function inSets(Plain\InSets $v): string
    {
        return $v->lacking === [] ? '0' : 'CASE WHEN ' . $this->column($v->set) . ' IN (' . implode(', ', $v->lacking) . ') THEN ' . ($v->value === null ? '1 ELSE 0' : 'NULL ELSE ' . $this->value($v->value)) . ' END';
    }

    private function nested(Plain\Nested $v): string
    {
        $of = $v->of;

        if ($v->value !== null) {
            $value = $this->value($v->value);

            return ($v->value->of instanceof Operator ? '(' . $value . ')' : $value) . ' IN (' . $this->dialect->semijoin($this->select($v->select)) . ')';
        }

        return match (true) {
            $of instanceof Exists => 'EXISTS (' . $this->dialect->semijoin($this->select($v->select)) . ')',
            $of instanceof ArrayQuery && !$v->select->bare => 'COALESCE((' . $this->select($v->select) . '), ' . $this->dialect->arrayValue([], $of->of) . ')',
            default => '(' . $this->select($v->select) . ')',
        };
    }

    /**
     * @param list<Plain\Order> $orders
     *
     * @return list<string>
     */
    private function orders(array $orders): array
    {
        return array_map(fn (Plain\Order $o): string => $this->dialect->orderItem($this->key($o)), $orders);
    }

    private function aggregate(Plain\Aggregated $v): string
    {
        $aggregate = $v->aggregate;
        $filter = $v->filter === null ? null : $this->value($v->filter);
        $value = $v->value === null ? null : $this->value($v->value);

        if ($aggregate instanceof A\RangeAgg) {
            return $this->dialect->rangeAgg((string) $value, $aggregate->of, $filter);
        }

        if ($aggregate instanceof A\ArrayAgg || $aggregate instanceof A\StringAgg) {
            $this->longConcat = true;
            $value = ($aggregate->distinct ? 'DISTINCT ' : '') . $value;

            return $aggregate instanceof A\StringAgg
                ? $this->dialect->stringAgg($value, $this->dialect->literal($aggregate->separator), $this->orders($v->order), $filter)
                : $this->dialect->arrayAgg($value, $this->orders($v->order), $aggregate->of, $filter);
        }

        return $this->dialect->aggregate(match (true) {
            $aggregate instanceof A\Count => 'COUNT',
            $aggregate instanceof A\Sum => 'SUM',
            $aggregate instanceof A\Avg => 'AVG',
            $aggregate instanceof A\Min => 'MIN',
            $aggregate instanceof A\Max => 'MAX',
            $aggregate instanceof A\StdDev => 'STDDEV_SAMP',
            $aggregate instanceof A\Variance => 'VAR_SAMP',
            $aggregate instanceof A\BoolAnd => $this->dialect->boolAggregate(true),
            $aggregate instanceof A\BoolOr => $this->dialect->boolAggregate(false),
            default => throw new LogicException('No rendering for ' . $aggregate::class),
        }, $value, $aggregate->distinct, $filter);
    }

    private function window(Plain\Windowed $v): string
    {
        $function = $v->function;
        // the default takes the value's type in both databases
        $arguments = [...array_map(fn (Plain\Value $v): string => $this->value($v), $v->arguments), ...array_map('strval', $function->numbers), ...($v->default === null ? [] : [$this->value($v->default)])];
        $over = [];

        if ($v->partition !== []) {
            $over[] = 'PARTITION BY ' . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $v->partition));
        }

        if ($v->order !== []) {
            $over[] = 'ORDER BY ' . implode(', ', $this->orders($v->order));
        }

        if ($function->window->frame !== null) {
            [$kind, $start, $end] = $function->window->frame;
            $bound = static fn (?int $offset, string $unbounded): string => match (true) {
                $offset === null => $unbounded,
                $offset === 0 => 'CURRENT ROW',
                $offset < 0 => -$offset . ' PRECEDING',
                default => $offset . ' FOLLOWING',
            };
            $over[] = $kind . ' BETWEEN ' . $bound($start, 'UNBOUNDED PRECEDING') . ' AND ' . $bound($end, 'UNBOUNDED FOLLOWING');
        }

        return ($function->name === 'COUNT' && $arguments === [] ? 'COUNT(*)' : $function->name . '(' . implode(', ', $arguments) . ')') . ' OVER (' . implode(' ', $over) . ')';
    }

    // ---------------------------------------------------------------- functions

    private function call(Plain\Applied $v): string
    {
        $c = $v->call;
        $first = $v->arguments[0]->of ?? null;

        if ($c instanceof F\RowValue) {
            return '(' . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $v->arguments)) . ')';
        }

        if ($c instanceof F\RowOrder) {
            return $this->rowOrder($v, $c);
        }

        if ($c instanceof F\ColumnValue) {
            return $this->dialect->writeColumn($c->column, $this->value($v->arguments[0]));
        }

        if ($c instanceof F\TextMatch || $c instanceof F\TextScore) {
            return $this->search($v, $c);
        }

        // a JSON text known now, cast to JSON: its numbers as written (docs/functions.md, JSON numbers)
        if ($c instanceof F\Call && $c->fn === Func::Cast && $c->option === SqlType::Json->value && $first instanceof Literal && is_string($first->value)) {
            return $this->dialect->exactJson($this->value($v->arguments[0]), $first->value);
        }

        $of = array_map(static fn (Plain\Value $a): Expression => $a->of, $v->arguments);
        $types = array_map(static fn (Expression $e): SqlType => $e->sqlType(), $of);
        $raw = $this->arguments($c, $v->arguments);
        // Operators nested in operators get parentheses; arguments of function-style calls need none.
        $args = array_map(static fn (Expression $a, string $sql): string => $a instanceof Operator ? '(' . $sql . ')' : $sql, $of, $raw);
        $typed = fn (array $sql): array => array_map(
            fn (string $sql, Expression $e): string => ($e instanceof Literal && !$e->moment) || $e instanceof Param ? $this->dialect->typedValue($sql, $e->sqlType()) : $sql,
            $sql,
            $of,
        );

        return match (true) {
            $c instanceof F\Equals => "$args[0] = $args[1]",
            $c instanceof F\NotEquals => "$args[0] <> $args[1]",
            $c instanceof F\Greater => "$args[0] > $args[1]",
            $c instanceof F\GreaterOrEquals => "$args[0] >= $args[1]",
            $c instanceof F\Less => "$args[0] < $args[1]",
            $c instanceof F\LessOrEquals => "$args[0] <= $args[1]",
            $c instanceof F\AllOf => implode(' AND ', $args),
            $c instanceof F\AnyOf => implode(' OR ', $args),
            $c instanceof F\Not => "NOT $args[0]",
            $c instanceof F\IsNull => "$args[0] IS NULL",
            $c instanceof F\Plus => "$args[0] + $args[1]",
            $c instanceof F\Minus => "$args[0] - $args[1]",
            $c instanceof F\Times => "$args[0] * $args[1]",
            $c instanceof F\Divide => $this->dialect->divide($args[0], $args[1]),
            $c instanceof F\In => $args[0] . ' IN (' . implode(', ', array_slice($raw, 1)) . ')',
            $c instanceof F\Like => "$args[0] LIKE $args[1]" . (isset($args[2]) ? " ESCAPE $args[2]" : ''),
            $c instanceof F\Between => "$args[0] BETWEEN $args[1] AND $args[2]",
            $c instanceof F\CaseWhen => 'CASE' . implode('', array_map(
                static fn (array $p): string => isset($p[1]) ? " WHEN $p[0] THEN $p[1]" : " ELSE $p[0]",
                array_chunk($raw, 2),
            )) . ' END',
            $c instanceof F\Coalesce => 'COALESCE(' . implode(', ', $raw) . ')',
            $c instanceof F\Lower => "LOWER($raw[0])",
            $c instanceof F\Upper => "UPPER($raw[0])",
            $c instanceof F\Length => $this->dialect->length($raw[0]),
            $c instanceof F\Concat => $this->dialect->concat($args),
            $c instanceof F\Now => 'NOW()',
            $c instanceof F\Random => $this->dialect->random(),
            $c instanceof F\Extract => $this->dialect->extract($c->part, $raw[0]),
            $c instanceof F\ArrayValue => $this->dialect->arrayValue($raw, $c->of),
            $c instanceof F\RangeCall => $this->dialect->call($c->fn, $c->option, $typed($raw), $types),
            $c instanceof F\ArrayCall => $this->dialect->call($c->fn, $c->option, $raw, $types),
            $c instanceof F\Call => $this->dialect->call($c->fn, $c->option, $typed($args), $types),
            default => throw new LogicException('No rendering for ' . $c::class),
        };
    }

    /**
     * @param list<Plain\Value> $arguments
     *
     * @return list<string>
     */
    private function arguments(F\FunctionCall $c, array $arguments): array
    {
        $of = array_map(static fn (Plain\Value $a): Expression => $a->of, $arguments);
        // A column or value of JSON is read as JSON whatever it is kept as (json, text): an operation on it means JSON.
        $raw = array_map(fn (Plain\Value $a): string => $a->of->sqlType() === SqlType::Json && !$a->of instanceof F\Call
            ? 'CAST(' . $this->value($a) . ' AS ' . $this->dialect->castType(SqlType::Json) . ')'
            : $this->value($a), $arguments);
        $constant = static fn (Expression $a): bool => ($a instanceof Literal && $a->value !== null || $a instanceof Param) && in_array($a->sqlType(), self::NUMBERS, true);
        $extreme = $c instanceof F\Call && in_array($c->fn, [Func::Greatest, Func::Least], true);

        // numbers alone, no column to tell their type: 1 + 1, 9 < 10
        if (($c instanceof Operator || $extreme) && array_filter($of, $constant) === $of) {
            return array_map(fn (string $sql, Expression $a): string => $this->dialect->constant($sql, $a->sqlType(), self::valueOf($a)), $raw, $of);
        }

        // total > 5.5, total * 1.5: next to a whole number PostgreSQL would read the parameter as a whole one too
        if ($c instanceof Operator || $c instanceof F\Coalesce || $c instanceof F\CaseWhen || $extreme || $c instanceof F\Call && in_array($c->fn, [Func::Nullif, Func::Same], true)) {
            $known = array_filter($of, static fn (Expression $a): bool => $a instanceof Field && in_array($a->columnType()?->sqlType(), [SqlType::Numeric, SqlType::Float], true)) !== [];

            return array_map(fn (string $sql, Expression $a): string => self::isFraction($a) ? $this->dialect->fraction($sql, self::valueOf($a), $known) : $sql, $raw, $of);
        }

        return $raw;
    }

    private function rowOrder(Plain\Applied $v, F\RowOrder $c): string
    {
        $written = $this->dialect->rowOrder($c, Repeat::volatile($c));

        if ($written !== $c) {
            $known = [];

            foreach ($v->arguments as $pair) {
                if ($pair instanceof Plain\Applied) {
                    foreach ($pair->call->arguments->toArray() as $i => $side) {
                        $known[spl_object_id($side)] = $pair->arguments[$i];
                    }
                }
            }

            return $this->value(self::like($written, $known));
        }

        $sides = [[], []];

        foreach ($v->arguments as $pair) {
            if (!$pair instanceof Plain\Applied) {
                throw new LogicException('Rows are compared pair by pair.');
            }

            foreach ($pair->arguments as $i => $e) {
                $sides[$i][] = self::isFraction($e->of) ? $this->dialect->fraction($this->value($e), self::valueOf($e->of), false) : $this->value($e);
            }
        }

        return '(' . implode(', ', $sides[0]) . ') ' . $c->operator() . ' (' . implode(', ', $sides[1]) . ')';
    }

    /**
     * What the dialect made of the same values, written otherwise.
     *
     * @param array<int, Plain\Value> $known
     */
    private static function like(Expression $e, array $known): Plain\Value
    {
        return $known[spl_object_id($e)] ?? ($e instanceof F\FunctionCall
            ? new Plain\Applied($e, array_map(static fn (Expression $a): Plain\Value => self::like($a, $known), $e->arguments->toArray()))
            : throw new LogicException('A value nobody gave.'));
    }

    /** Full-text search (docs/search.md): the text as the dialect searches it, the search as parameters. */
    private function search(Plain\Applied $v, F\TextMatch|F\TextScore $c): string
    {
        $param = fn (string $value): string => $this->param($value);
        $first = $v->arguments[0]->of ?? throw new LogicException('A search without text.');

        // a tsvector: its words searched as they are, in the language it was made in (docs/search.md)
        if ($first->sqlType() === SqlType::TextVector) {
            return $this->dialect->vectorSearch($this->value($v->arguments[0]), $c->search, $param, $c instanceof F\TextScore);
        }

        $texts = array_map(fn (Plain\Value $v): string => $this->value($v), $v->arguments);

        if ($c instanceof F\TextScore) {
            return $this->dialect->textScore($texts, $c->search, $param, $c->measure);
        }

        $this->searches = true;

        return $this->dialect->textMatch($texts, $c->search, $param, array_filter($v->arguments, static fn (Plain\Value $t): bool => !$t->of instanceof Field) === []);
    }

    /** A number of PHP that is not a whole one (or does not fit one), or a parameter said to be such. */
    private static function isFraction(Expression $value): bool
    {
        return in_array($value->sqlType(), self::NUMBERS, true) && match (true) {
            $value instanceof Param => $value->sqlType() !== SqlType::Integer,
            $value instanceof Literal => $value->value !== null && !is_int($value->value) && preg_match('/^-?\d{1,18}$/', (string) $value->value) !== 1,
            default => false,
        };
    }

    private static function valueOf(Expression $value): int|float|string|null
    {
        return $value instanceof Literal && !is_bool($value->value) ? $value->value : null;
    }
}
