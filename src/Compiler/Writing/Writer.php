<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Expression\Bits;
use EugeneErg\Preparer\Expression\Returned;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\SessionValue;
use Closure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Compiler\Template;
use EugeneErg\Preparer\Compiler\Plain\Place;
use EugeneErg\Preparer\Compiler\Plain\Value;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Language;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\Overriding;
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
use EugeneErg\Preparer\Expression\Bytes;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Scale;
use EugeneErg\Preparer\Expression\Moment;
use EugeneErg\Preparer\Expression\Old;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Frame;
use EugeneErg\Preparer\Query\MergeCase;
use EugeneErg\Preparer\Query\Span;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Sample;
use EugeneErg\Preparer\Source\TreeOrder;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use InvalidArgumentException;
use LogicException;

/**
 * Step 2: an ordinary query → the text of one database (docs/placement.md, §5a). Knows nothing of nested access, CORRELATE
 * and lifting.
 *
 * @internal
 */
abstract class Writer
{
    private const NUMBERS = [SqlType::Integer, SqlType::Numeric, SqlType::Float];

    /** @var list<int|float|string|bool|Param|null> */
    private array $params = [];

    /** @var array<int, true> */
    private array $secrets = [];

    private int $aliases = 0;

    private bool $searches = false;

    protected bool $longConcat = false;

    protected bool $inTable = false;

    /** What is written is of an outer join: a source that may have no row for those beside it, or a condition of the join. */
    protected bool $mayBeMissing = false;

    /** @var array<int, Plain\Applied> conditions rows are chosen by */
    private array $holds = [];

    /** @var array<int, array<string, int>> by the expression written: how many times it asks each sequence for a number */
    private array $numbers = [];

    /** @var (\Closure(string): string)|null in what a change returns: how a column of the row before it is written */
    protected ?\Closure $old = null;

    /** The place read as the row that was not inserted. */
    protected ?Plain\Place $given = null;

    /** In an upsert's update: how the new row's column is written (sprintf with the quoted column). */
    private ?string $excluded = null;

    /** @param bool $inline values written into the text instead of parameters (DDL, views) */
    public function __construct(protected readonly Spelling $spelling, protected bool $inline = false)
    {
    }

    /** What it writes is of a table: a CHECK, a DEFAULT, a generated column, an index. */
    public function inTable(): static
    {
        $this->inTable = true;

        return $this;
    }

    public function write(Plain\Statement $statement): CompiledQuery
    {
        $text = $this->apart($this->text($statement), fn (int $n): string => match (true) {
            $this->params[$n] instanceof Param => ':' . $this->params[$n]->name,
            default => serialize($this->params[$n]),
        });
        $template = new Template($text, $this->params, $this->secrets, $this->placeholder(...), $this->spelling->literal(false));
        [$sql, $params, $secret] = $template->written();

        return new CompiledQuery(
            $sql,
            $params,
            $statement->columns,
            [],
            $secret,
            [],
            $this->spelling->literal(...),
            $this->searches ? $this->searchSeesUncommitted() : null,
            $statement->body instanceof Plain\Several ? $this->counted() : null,
            $template->hasLists() ? $template : null,
            $statement->shape,
        );
    }

    /**
     * The text whose subqueries the database tells one from another.
     *
     * @param callable(int): string $value what tells the n-th value, \x00n\x00 in the text, from others
     */
    protected function apart(string $sql, callable $value): string
    {
        return $sql;
    }

    private function text(Plain\Statement $statement): string
    {
        $this->aliases = $statement->aliases;
        $body = $statement->body;

        if ($body instanceof Plain\Value) {
            return $this->value($body);
        }

        if ($body instanceof Plain\SetVariable) {
            return $this->setVariable($body->name, $body->type, $this->value($body->value));
        }

        if ($body instanceof Plain\Notify) {
            return $this->notify($body->channel, $this->value($body->message));
        }

        if ($body instanceof Plain\Call) {
            $procedure = $body->procedure;
            $values = [];

            foreach ($procedure->order as $name) {
                $values[] = isset($procedure->out[$name]) ? $this->givenBack($name, $body->values[$name] ?? null) : $this->value($body->values[$name]);
            }

            return $this->procedure(($procedure->schema === null ? '' : $this->spelling->quote($procedure->schema) . '.') . $this->spelling->quote($procedure->name), $values);
        }

        if ($body instanceof Plain\Inputs) {
            return $this->inputs($body->values);
        }

        if ($body instanceof Plain\Insert) {
            return $this->hinted($this->insert($body, $statement)); // WITH goes where the database wants it
        }

        if ($body instanceof Plain\Modify) {
            return $this->change($body, $statement);
        }

        if ($body instanceof Plain\Several) {
            return $this->several($body, $statement);
        }

        if ($body instanceof Plain\Merge) {
            return $this->merge($body, $statement);
        }

        $sql = $this->select($body);

        return $this->with($statement) . $this->hinted($sql);
    }

    protected function change(Plain\Modify $modify, Plain\Statement $statement): string
    {
        $sql = $this->modify($modify);

        return $this->with($statement) . $this->hinted($sql);
    }

    /** One statement that changes several tables, each as all of them were before it. */
    abstract protected function several(Plain\Several $several, Plain\Statement $statement): string;

    /** The column of its answer that says how many rows it has changed; null — the database says it itself. */
    protected function counted(): ?string
    {
        return null;
    }

    /** What the statement asks of the database for itself. */
    protected function hint(): string
    {
        return $this->longConcat ? $this->longConcatHint() : '';
    }

    /** The database's hint for the whole statement, after its first word (MySQL: SET_VAR). */
    protected function hinted(string $sql): string
    {
        $hint = $this->hint();

        return $hint === '' ? $sql : (string) preg_replace('/^(\w+) /', '$1 ' . $hint . ' ', $sql, 1);
    }

    // ---------------------------------------------------------------- INSERT / UPDATE / DELETE

    private function insert(Plain\Insert $insert, Plain\Statement $statement): string
    {
        $rows = ' ' . (is_array($insert->rows) ? 'VALUES ' . implode(', ', array_map(
            fn (array $row): string => '(' . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $row)) . ')',
            $insert->rows,
        )) : $this->select($insert->rows));
        $end = '';

        if ($insert->conflict !== null) {
            $conflict = $insert->conflict;
            $values = is_array($insert->rows);
            $this->excluded = $this->excludedRow($values);
            $set = $conflict->set === null ? null : $this->assigned($this->assignments($conflict->set, $conflict->place, $conflict->where));
            $end = $this->onConflict($insert, $conflict, $set, $conflict->where === null ? null : $this->value($conflict->where));
            $rows = $this->conflicting($rows, $values);
        }

        [$names, $rows] = $insert->columns === [] ? ['', $this->defaultValues()] : [' (' . $this->names($insert->columns) . ')' . ($insert->overriding === null ? '' : $this->overriding($insert->overriding)), $rows];

        return $this->inserted('INSERT INTO ' . $this->table($insert->into) . $names, $this->with($statement), $rows)
            . $end . $this->returnedRows($insert->returning, $this->oldSaid());
    }

    /** MERGE of the standard. */
    protected function merge(Plain\Merge $merge, Plain\Statement $statement): string
    {
        $sql = 'MERGE INTO ' . $this->table($merge->into) . ' AS ' . $this->place($merge->place)
            . ' USING ' . $this->source($merge->using) . ' ON ' . $this->allOf($merge->using->on);

        foreach ($merge->clauses as $clause) {
            $sql .= ' WHEN ' . $this->mergeCase($clause->case) . ($clause->when === null ? '' : ' AND ' . $this->allOf([$clause->when])) . ' THEN ';

            if ($clause->nothing) {
                $sql .= 'DO NOTHING';
            } elseif ($clause->set === null) {
                $sql .= 'DELETE';
            } elseif ($clause->case !== MergeCase::NotMatched) {
                $set = $this->assigned($clause->set);
                $sql .= 'UPDATE SET ' . implode(', ', array_map(static fn (string $column, string $value): string => $column . ' = ' . $value, array_keys($set), $set));
            } else {
                $sql .= 'INSERT ' . ($clause->set === [] ? 'DEFAULT VALUES' : '(' . $this->names(array_map('strval', array_keys($clause->set))) . ')' . ($clause->overriding === null ? '' : $this->overriding($clause->overriding)) . ' VALUES ('
                    . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $clause->set)) . ')');
            }
        }

        return $this->with($statement) . $sql . $this->returnedRows($merge->returning, $this->oldSaid());
    }

    protected function mergeCase(MergeCase $case): string
    {
        return $case->value;
    }

    protected function overriding(Overriding $whose): string
    {
        return ' OVERRIDING ' . $whose->value . ' VALUE';
    }

    protected function modify(Plain\Modify $modify): string
    {
        $table = $this->table($modify->target);
        $alias = $this->place($modify->place);

        if ($modify->set === null) {
            $head = $this->deleteFrom($table, $alias, $modify->limit !== null);
        } else {
            $head = $this->updateSet($modify);
        }

        $where = $this->allOf($modify->where);
        $rows = $modify->limit === null
            ? ($where === '' ? '' : ' WHERE ' . $where)
            : $this->firstRows($modify->target, $table . ' AS ' . $alias, $where, array_map(fn (Plain\Order $o): SortKey => $this->key($o), $modify->orderBy), $modify->limit);

        return $head . $rows . $this->returnedRows($modify->returning, $this->oldSaid());
    }

    /** UPDATE t SET …, up to where its rows are said. */
    protected function updateSet(Plain\Modify $modify): string
    {
        $set = $this->assigned($this->assignments($modify->set ?? [], $modify->place));

        return 'UPDATE ' . $this->table($modify->target) . ' AS ' . $this->place($modify->place) . ' SET '
            . implode(', ', array_map(static fn (string $column, string $value): string => $column . ' = ' . $value, array_keys($set), $set));
    }

    /**
     * The rows of UPDATE and DELETE, $limit of them: WHERE … ORDER BY … LIMIT n.
     *
     * @param string $from the table under its alias
     * @param list<SortKey> $order
     */
    protected function firstRows(Table $table, string $from, string $where, array $order, int|Param $limit): string
    {
        return ($where === '' ? '' : ' WHERE ' . $where) . $this->orderBy($order) . $this->limitOffset($limit, 0);
    }

    /** @return list<string>|null the columns that tell a row of the table, quoted; null when no key without NULL is known */
    protected function rowKey(Table $table): ?array
    {
        $columns = $table->getColumns();

        foreach ($table->getKeys() as $names) {
            if (array_filter($names, static fn (string $n): bool => !isset($columns[$n]) || $columns[$n]->nullable && !$columns[$n]->primaryKey) === []) {
                return array_map(fn (string $n): string => $this->spelling->quote($n), $names);
            }
        }

        return null;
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
            $assigned[$this->spelling->quote((string) $column)] = $this->value($value);
        }

        return $assigned;
    }

    /** @return (\Closure(string): string)|null how the database itself says what a column was before the change; null — it does not */
    protected function oldSaid(): ?\Closure
    {
        return null;
    }

    /**
     * @param array<string, Plain\Value> $values
     * @param (\Closure(string): string)|null $old
     */
    protected function returnedRows(array $values, ?\Closure $old): string
    {
        $around = $this->old;
        $this->old = $old;

        try {
            return $this->returning($values);
        } finally {
            $this->old = $around;
        }
    }

    /** The database does not say what a row was before its change. */
    protected function noOld(Old $old): \Throwable
    {
        return new PlacementException(PlacementError::FeatureNotSupported, sprintf('What "%s" of "%s" was before the change.', $old->column, $old->table->getName()));
    }

    /** @param array<string, Plain\Value> $values */
    private function returning(array $values): string
    {
        $items = [];

        foreach ($values as $name => $value) {
            $items[] = $this->value($value) . ' AS ' . $this->spelling->quote((string) $name);
        }

        return $items === [] ? '' : $this->returningClause($items);
    }

    /** A part of the rows of a table by chance, TABLESAMPLE, as a source named $alias. */
    abstract protected function sampled(string $table, string $alias, Sample $sample): string;

    /** Rows of a sample are to be locked: whether the database can. */
    protected function lockSample(): void
    {
    }

    /** A table read under $alias, in FROM. */
    protected function read(Table|View $table, string $alias): string
    {
        $changed = $table instanceof Table ? $table->getChanged() : null;

        if ($changed !== null && $changed['never'] !== null) {
            throw new InvalidArgumentException($changed['never']);
        }

        if ($changed !== null && !$changed['there']) {
            return '(SELECT * FROM ' . $this->table($changed['of']) . ' WHERE FALSE)';
        }

        return $this->table($table);
    }

    protected function table(Table|View $table): string
    {
        return ($table->getSchema() === null ? '' : $this->spelling->quote($table->getSchema()) . '.') . $this->spelling->quote($table->getName());
    }

    protected function place(Plain\Place $place): string
    {
        return $place->table === null ? $this->spelling->quote((string) $place->alias) : $this->table($place->table);
    }

    // ---------------------------------------------------------------- WITH

    protected function with(Plain\Statement $query): string
    {
        $items = [];

        foreach ($query->with as $entry) {
            if ($entry->once === true) {
                $this->checkWithOnce();
            }

            if ($entry->step !== null && $entry->looped . implode('', array_keys($entry->orders)) !== '') {
                $items[] = $this->tree($entry);
                continue;
            }

            $items[] = $this->spelling->quote($entry->name)
                . ($query->recursive ? ' (' . $this->names($entry->columns) . ')' : '')
                . ' AS' . ($entry->once === null ? '' : $this->withMaterialized($entry->once))
                . ' (' . ($entry->change !== null ? $this->changeWithin($entry->change) : $this->select($entry->body ?? throw new LogicException('An empty entry of WITH.'), inside: true))
                . ($entry->step === null ? '' : ($entry->distinct ? ' UNION ' : ' UNION ALL ') . $this->select($entry->step)) . ')';
        }

        return $items === [] ? '' : 'WITH ' . ($query->recursive ? 'RECURSIVE ' : '') . implode(', ', $items) . ' ';
    }

    /** A recursive entry with CYCLE or SEARCH. */
    protected function tree(Plain\With $entry): string
    {
        return $this->treeByHand($entry);
    }

    /**
     * What CYCLE and SEARCH mean, made of columns of the tree's own: the way to a row, whether the row was on it, the
     * keys to order by.
     */
    protected function treeByHand(Plain\With $entry): string
    {
        $anchor = $entry->body ?? throw new LogicException('An empty entry of WITH.');
        $step = clone ($entry->step ?? throw new LogicException('A recursive entry without a step.'));
        $self = null;

        foreach ($step->from as $join) {
            $self = $join->source === $entry ? $this->place($join->place) : $self;
        }

        if ($self === null) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'CYCLE and SEARCH here need the tree in from() of the step itself, not inside a subquery there.');
        }

        $names = [...$entry->columns, ...$entry->looped === null ? [] : [$entry->looped], ...array_keys($entry->orders)];
        $free = static function (string $name) use (&$names): string {
            while (in_array($name, $names, true)) {
                $name .= '_';
            }

            return $names[] = $name;
        };
        $place = new Plain\Place($this->alias());
        $first = $next = [];
        $start = static fn (string $column): Plain\Value => new Plain\Column($anchor->list[$column]->of, $place, $column);
        $further = static fn (string $column): Plain\Value => $step->list[$column];
        $before = fn (string $column): string => $self . '.' . $this->spelling->quote($column);

        if ($entry->looped !== null) {
            $path = $free('path');
            $row = $this->treeRow(array_map($further, $entry->cycle));
            $first[$entry->looped] = 'FALSE';
            $next[$entry->looped] = $this->treePassed($row, $before($path));
            $first[$path] = $this->treePath($this->treeRow(array_map($start, $entry->cycle)), null);
            $next[$path] = $this->treePath($row, $before($path));
            $step->where[] = $this->raw('NOT ' . $before($entry->looped));
        }

        if (array_filter($entry->orders, static fn (TreeOrder $o): bool => !$o->depthFirst) !== []) {
            $level = $free('level');
            $first[$level] = '0';
            $next[$level] = $before($level) . ' + 1';
        }

        foreach ($entry->orders as $name => $order) {
            $first[$name] = $this->treeKey(array_map($start, $order->by), $order->depthFirst ? null : '0', null);
            $next[$name] = $this->treeKey(array_map($further, $order->by), $order->depthFirst ? null : $next[$level ?? ''], $before($name));
        }

        $step->list += array_map($this->raw(...), $next);
        $columns = [...array_map($start, array_combine($entry->columns, $entry->columns)), ...array_map($this->raw(...), $first)];

        return $this->spelling->quote($entry->name) . ' (' . $this->names([...$entry->columns, ...array_keys($next)]) . ') AS (SELECT '
            . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $columns))
            . ' FROM (' . $this->select($anchor, inside: true) . ') AS ' . $this->place($place)
            . ($entry->distinct ? ' UNION ' : ' UNION ALL ') . $this->select($step) . ')';
    }

    protected function raw(string $sql): Plain\Constant
    {
        return new Plain\Constant(new RawSql($sql, $this->spelling->family()));
    }

    /**
     * What a row is known by.
     *
     * @param list<Plain\Value> $values
     */
    abstract protected function treeRow(array $values): string;

    /** The rows on the way: the first, or one more after $before. */
    abstract protected function treePath(string $row, ?string $before): string;

    abstract protected function treePassed(string $row, string $path): string;

    /**
     * What rows are ordered by: the keys after those of the parent, or the level and the keys.
     *
     * @param list<Plain\Value> $values
     */
    abstract protected function treeKey(array $values, ?string $level, ?string $before): string;

    /** The column made by treeKey(), to order by. */
    protected function treeSort(string $order): string
    {
        return $order;
    }

    /** WITH d AS (DELETE … RETURNING …) of PostgreSQL. */
    private function changeWithin(Plain\Insert|Plain\Modify|Plain\Merge $change): string
    {
        return match (true) {
            $change instanceof Plain\Modify => $this->modify($change),
            $change instanceof Plain\Merge => $this->merge($change, new Plain\Statement($change, [], false, 0, [])),
            default => $this->insert($change, new Plain\Statement($change, [], false, 0, [])),
        };
    }

    /** @param list<string> $names */
    protected function names(array $names): string
    {
        return implode(', ', array_map(fn (string $name): string => $this->spelling->quote($name), $names));
    }

    protected function alias(): string
    {
        return 't' . ++$this->aliases;
    }

    // ---------------------------------------------------------------- a query

    /** The rows of the query being written are groups. */
    protected bool $grouped = false;

    /** @param Plain\Union|null $union it is part number $part of */
    protected function select(Plain\Select $s, ?Plain\Union $union = null, int $part = 0, bool $inside = false): string
    {
        $s = $this->adapted($s);
        $around = $this->grouped;
        $this->grouped = $s->grouped;
        $list = $s->bare ? array_map(fn (Plain\Value $v): string => $this->value($v), array_values($s->list)) : [];
        $positions = [];

        foreach ($s->bare || $union !== null ? [] : $s->list as $name => $value) {
            $list[] = ($inside ? $this->constantColumn($value) : $this->value($value)) . ' AS ' . $this->spelling->quote((string) $name);

            // written twice, its constants would be other parameters and it another expression: GROUP BY 1, ORDER BY 1;
            // MySQL also reads DISTINCT … ORDER BY by the names and numbers of the list only
            if (($value instanceof Plain\Applied || $value instanceof Plain\Windowed || $value instanceof Plain\Constant) && ($s->distinct || self::hasConstant($value))) {
                $positions[(string) $value->of->identity()] ??= [count($list), (string) $name];
            }
        }

        if ($union?->numbered === true) {
            $list[] = $part . ' AS ' . $this->spelling->quote('k');
        }

        foreach ($union === null ? [] : $union->columns as $name => $type) {
            $list[] = (isset($s->list[$name]) ? ($part === 1 ? $this->constantColumn($s->list[$name]) : $this->value($s->list[$name])) : 'CAST(NULL AS ' . $this->castType($type) . ')') . ' AS ' . $this->spelling->quote((string) $name);
        }

        $group = array_map(fn (Plain\Value $v): string => (string) ($positions[(string) $v->of->identity()][0] ?? $this->value($v)), $s->groupBy);
        $keys = array_map(fn (Plain\Value $v): string => (string) ($positions[(string) $v->of->identity()][0] ?? $this->value($v)), $s->keys);
        $sets = $s->grouping === null ? [] : array_filter($s->groupBy, static fn (Plain\Value $v): bool => !self::hasConstant($v));
        $inSets = array_fill_keys(array_map(static fn (Plain\Value $v): string => (string) $v->of->identity(), $sets), true);
        $key = fn (Plain\Order $o): SortKey => $this->key($o, $positions, $s->grouped, $s->distinct, isset($inSets[(string) $o->value->of->identity()]));

        $from = $this->joins($s->from);
        $where = $this->allOf($s->where);
        $having = $this->allOf($s->having);
        // a constant orders nothing, and FALSE written in place is a number of a column for MySQL
        $orderBy = array_map($key, $s->ties || $s->distinctOn !== [] ? $s->orderBy : array_values(array_filter($s->orderBy, static fn (Plain\Order $o): bool => !$o->value instanceof Plain\Constant || !$o->value->of instanceof Literal)));
        $distinctOn = array_map(static fn (Plain\Value $v): SortKey => $key(new Plain\Order($v)), $s->distinctOn);
        $first = array_map($key, $s->first);
        $groupBy = $s->grouping === null ? [...$group, ...$keys] : [$this->grouping(
            $s->grouping[0],
            // with constants it is known by its number in the list, as in $group
            array_map(fn (array $set): array => array_map(fn (Plain\Value $v): string => (string) (self::hasConstant($v) ? $positions[(string) $v->of->identity()][0] ?? $this->value($v) : $this->value($v)), $set), $s->grouping[1]),
            $keys,
        )];

        $this->grouped = $around;

        $locked = $s->lock[2] ?? [];

        foreach ($s->lock === null ? [] : $s->from as $join) {
            if ($join->source instanceof Table && $join->source->getSample() !== null && ($locked === [] || in_array($join->place, $locked, true))) {
                $this->lockSample();
            }
        }

        return $this->assemble(new SelectParts(
            $s->bare && $list === [] ? ['1'] : $list,
            $from,
            $where,
            $groupBy,
            $having,
            $orderBy,
            $s->limit,
            $s->offset,
            $s->lock === null ? '' : $this->lock($s->lock[0], $s->lock[1], array_map(fn (Plain\Place $p): string => $this->place($p), $s->lock[2])),
            $s->distinct,
            $distinctOn,
            $first,
            fn (): string => $this->alias(),
            $s->ties,
        ));
    }

    /** A constant of a list read by others: its type is said where the database would take it for a text. */
    private function constantColumn(Plain\Value $value): string
    {
        $sql = $this->value($value);

        return $value instanceof Plain\Constant && $value->of instanceof Literal && !$value->of->moment && $value->of->written === null && !$this->inline
            && in_array($value->of->sqlType(), [...self::NUMBERS, SqlType::Boolean], true) ? $this->constantCell($sql, $value->of->sqlType()) : $sql;
    }

    /** @param list<Plain\Join> $joins */
    private function joins(array $joins): string
    {
        $around = $this->mayBeMissing;
        $sql = '';

        foreach ($joins as $i => $join) {
            // joined by LEFT JOIN, or before a RIGHT JOIN
            $this->mayBeMissing = $around || in_array($join->type, [JoinType::Left, JoinType::Full], true)
                || array_filter(array_slice($joins, $i), static fn (Plain\Join $j): bool => in_array($j->type, [JoinType::Right, JoinType::Full], true)) !== [];
            $sql .= $this->join($join, $i);
        }

        $this->mayBeMissing = $around;

        return $sql;
    }

    private function join(Plain\Join $join, int $i): string
    {
        $source = $this->source($join);

        if ($i === 0) {
            return ' FROM ' . $source;
        }

        $keyword = $join->source instanceof Plain\Numbers ? 'CROSS JOIN' : $this->joinWord($join->type, $join->lateral, $join->on !== []);

        return ' ' . $keyword . ' ' . $source . ($keyword === 'CROSS JOIN' ? '' : ' ON ' . ($join->on === [] ? 'TRUE' : $this->allOf($join->on)));
    }

    private function source(Plain\Join $join): string
    {
        $source = $join->source;
        $alias = $this->place($join->place);

        if ($source instanceof Plain\Rows) {
            [$rows, $columns] = $this->values(
                array_map(
                    fn (array $row, int $i): array => $i === 0
                        ? array_map(fn (Plain\Value $cell, ?Expression $typical): string => $this->typedCell($cell, $typical), $row, $source->typical)
                        : array_map(function (Plain\Value $cell, ?Expression $typical): string {
                            $sql = $this->value($typical === null ? $cell : MetBytes::next($cell, $typical));

                            // beside the first row of numbers a fraction, sent as text, would make texts of them all in MySQL
                            return self::isFraction($cell->of) ? $this->fraction($sql, self::valueOf($cell->of), true) : $sql;
                        }, $row, $source->typical),
                    $source->rows,
                    array_keys($source->rows),
                ),
                $source->columns,
            );

            return $rows . ' AS ' . $alias . $columns;
        }

        if ($source instanceof Plain\Series) {
            foreach ([$source->from, $source->to] as $end) {
                if ($source->of->step instanceof Span && Moment::of($end->of)) {
                    throw new PlacementException(PlacementError::FeatureNotSupported, 'A series of moments: its days are of some zone. Take them there: $t->at->to(Column::timestamp()).');
                }
            }

            return $this->series($source, $this->value($source->from), $this->value($source->to), $alias, $this->spelling->quote($source->of->name));
        }

        if ($source instanceof Plain\Unnest) {
            $arrays = array_map(fn (Plain\Value $v): string => $this->value($v), $source->arrays);
            $names = array_map(fn (string $name): string => $this->spelling->quote($name), $source->of->names);

            return $source->of->ranges !== null
                ? $this->unnestRanges($arrays[0], $alias, $names[0], $names[1])
                : $this->unnest($arrays, $source->of->of, $alias, array_slice($names, 0, -1), $names[count($names) - 1]);
        }

        if ($source instanceof Table && ($sample = $source->getSample()) !== null) {
            return $this->sampled($this->read($source, $alias), $alias, $sample);
        }

        return match (true) {
            $source instanceof Table, $source instanceof View => $this->read($source, $alias),
            $source instanceof Plain\With => $this->spelling->quote($source->name),
            $source instanceof Plain\Select => '(' . $this->select($source, inside: true) . ')',
            $source instanceof Plain\Union => '(' . $this->union($source) . ')',
            $source instanceof Plain\Numbers => '(' . implode(' UNION ALL ', array_map(
                static fn (int $k): string => 'SELECT ' . $k . ($k === 1 ? ' AS k' : ''),
                range(1, $source->count),
            )) . ')',
        } . ' AS ' . $alias;
    }

    private function union(Plain\Union $union): string
    {
        $union = $union->operator === SetOperator::Union ? $union : $this->comparable($union);
        $parts = [];

        foreach ($union->parts as $i => $part) {
            $sql = $this->select($part, $union, $i + 1);
            // with an order or a limit of its own it is in brackets: without them it would be the whole's
            $parts[] = $part->limit !== null || $part->offset !== 0 || $part->orderBy !== [] || $part->distinctOn !== [] ? '(' . $sql . ')' : $sql;
        }

        return $union->operator === SetOperator::Union
            ? implode($union->distinct ? ' UNION ' : ' UNION ALL ', $parts)
            : $this->compared($union->operator, $union->distinct, $parts, array_map(fn ($c): string => $this->spelling->quote((string) $c), array_keys($union->columns)), fn (): string => $this->alias());
    }

    /** INTERSECT, EXCEPT: with what the database needs to tell their rows apart. */
    protected function comparable(Plain\Union $union): Plain\Union
    {
        return $union;
    }

    private function typedCell(Plain\Value $cell, ?Expression $typical): string
    {
        $type = $typical?->sqlType() ?? SqlType::Unknown;
        $bytes = $typical !== null && Bytes::of($typical);
        $sql = $this->value($bytes ? MetBytes::next($cell, $typical) : $cell);

        return match (true) {
            $bytes => $sql,
            $typical === null, $type === SqlType::Unknown => $sql,
            $type === SqlType::Array => 'CAST(' . $sql . ' AS ' . $this->arrayType(ArrayOf::of($typical) ?? throw new LogicException('An array of unknown elements in Values.')) . ')',
            default => $this->rowCell($sql, $type),
        };
    }

    /**
     * Conditions joined by AND: an OR among them in parentheses, as AND binds tighter; alone it needs none.
     *
     * @param list<Plain\Value> $conditions
     */
    protected function allOf(array $conditions): string
    {
        foreach ($conditions as $condition) {
            $this->holding($condition);
        }

        return implode(' AND ', array_map(
            fn (Plain\Value $c): string => count($conditions) > 1 && ($c->of instanceof F\AnyOf || $c->of instanceof RawSql) ? '(' . $this->value($c) . ')' : $this->value($c),
            $conditions,
        ));
    }

    // ---------------------------------------------------------------- ORDER BY

    /** @param array<string, array{int, string}> $positions values of the select list to be named by their number */
    protected function key(Plain\Order $order, array $positions = [], bool $grouped = false, bool $distinct = false, bool $inSets = false): SortKey
    {
        $of = $order->value->of;
        $nullable = !self::withoutNulls($of) || $order->lacking && !$order->value instanceof Plain\ZeroIfNull;
        $plain = self::isPlain($of);
        $position = $plain ? $positions[(string) $of->identity()] ?? null : null;

        return new SortKey(
            $this->sorted($order->value),
            $order->descending,
            $order->nulls,
            $nullable,
            $position[0] ?? null,
            $position !== null && $distinct ? $this->spelling->quote($position[1]) : null,
            $plain && $grouped && ($of instanceof F\FunctionCall || $order->value instanceof Plain\InSets) && !self::has($order->value, static fn (Plain\Value $v): bool => $v instanceof Plain\Aggregated || $v instanceof Plain\Nested),
            $inSets,
            $of instanceof F\Not || $of instanceof F\AnyOf || $of instanceof F\AllOf || $of instanceof F\Between,
        );
    }

    /** Known to have no NULLs: a NOT NULL column (of a table joined by LEFT JOIN it may have them), a value, random(), COUNT. */
    protected static function withoutNulls(Expression $of): bool
    {
        $column = $of instanceof Field && $of->source instanceof Table ? ($of->source->getColumns()[$of->name] ?? null) : null;

        return ($column !== null && !$column->nullable) || ($of instanceof Literal && $of->value !== null) || $of instanceof F\Drawn || $of instanceof A\Count || $of instanceof F\IsNull
            || $of instanceof Field && $of->source instanceof Recursive && Field::ofOrder($of)
            || $of instanceof WindowFunction && in_array($of->name, ['ROW_NUMBER', 'RANK', 'DENSE_RANK', 'COUNT'], true);
    }

    /** Sorted by itself, so its number in the list will do. */
    public static function isPlain(Expression $of): bool
    {
        return in_array($of->sqlType(), [...self::NUMBERS, SqlType::String, SqlType::Boolean, SqlType::DateTime, SqlType::Time, SqlType::Unknown], true);
    }

    /** What the value is sorted by. */
    protected function sorted(Plain\Value $value): string
    {
        $type = $value->of instanceof Field ? $value->of->columnType() : null;
        $of = ArrayOf::of($value->of);
        $sql = $this->value($value);
        $this->longConcat = $this->longConcat || $of !== null && $type?->element?->kind !== TypeKind::Enum; // a key made of every element

        return match (true) {
            $type !== null && $type->kind === TypeKind::Enum => $this->enumSort($sql, $type->values, $value instanceof Plain\Column && $value->text),
            Field::ofOrder($value->of) => $this->treeSort($sql),
            // an array of enums: by the positions of its elements in the list, as an enum sorts
            $type !== null && $type->kind === TypeKind::Array && $type->element?->kind === TypeKind::Enum => $this->arraySort(
                $this->enumPositions($sql, $type->element->values),
                new ArrayOf(ColumnType::bigInt()),
            ),
            // an array: by its elements, a NULL one greater than any value (docs/arrays.md)
            $of !== null => $this->arraySort($sql, $of),
            ($range = RangeOf::of($value->of)) !== null => $this->rangeSort($sql, $range),
            $value->of->sqlType() === SqlType::Inet => $this->inetSort($sql),
            $value->of->sqlType() === SqlType::Set => $this->setSort($sql),
            // PostGIS orders figures by their boxes, MySQL by their bytes: no order of ours (docs/geometry.md)
            $value->of->sqlType()->isFigure() => throw new PlacementException(PlacementError::FeatureNotSupported, 'Figures have no order: sort by a measure of them, ST_X or ST_Area (docs/geometry.md).'),
            default => $sql,
        };
    }

    /** @param \Closure(Plain\Value): bool $what */
    protected static function has(Plain\Value $value, \Closure $what): bool
    {
        return $what($value) || $value instanceof Plain\Applied && array_filter($value->arguments, static fn (Plain\Value $a): bool => self::has($a, $what)) !== [];
    }

    protected static function hasConstant(Plain\Value $value): bool
    {
        return self::has($value, static fn (Plain\Value $v): bool => $v instanceof Plain\Constant && ($v->of instanceof Literal || $v->of instanceof Param));
    }

    // ---------------------------------------------------------------- a value

    protected function param(int|float|string|bool|null|Param $value, bool $secret = false): string
    {
        if ($this->inline) {
            if ($value instanceof Param) {
                throw new PlacementException(PlacementError::ParamInDdl, sprintf('Parameter :%s.', $value->name));
            }

            return $this->spelling->literal($value);
        }

        $this->params[] = $value;

        if ($secret) {
            $this->secrets[count($this->params) - 1] = true;
        }

        return "\0" . (count($this->params) - 1) . "\0";
    }

    protected function value(Plain\Value $v): string
    {
        return match (true) {
            $v instanceof Plain\Constant => $this->given($v->of),
            $v instanceof Plain\Column => $this->column($v),
            $v instanceof Plain\Applied => $this->applied($v),
            $v instanceof Plain\Aggregated => $this->aggregated($v),
            $v instanceof Plain\Windowed => IgnoredNulls::text($v, $this->spelling->family(), $this->window(...), $this->value(...)) ?? $this->window($v),
            $v instanceof Plain\Nested => $this->nested($v),
            $v instanceof Plain\ZeroIfNull => 'COALESCE(' . $this->value($v->value) . ', 0)',
            $v instanceof Plain\Typed => 'CAST(' . $this->value($v->value) . ' AS ' . $this->castType($v->of->sqlType()) . ')',
            $v instanceof Plain\OfPart => sprintf('CASE WHEN %s = %d THEN %s END', $this->column($v->key), $v->part, $this->column($v->column)),
            $v instanceof Plain\Nothing => 'NULL',
            $v instanceof Plain\InSets => $this->inSets($v),
            default => throw new LogicException('No writing for ' . $v::class),
        };
    }

    private function given(Expression $e): string
    {
        return match (true) {
            $e instanceof Literal && $e->written === 'time' => $this->timeOf($this->param($e->value)),
            $e instanceof Literal && $e->written !== null => $this->dateOf($this->param($e->value), $e->written === 'date'),
            ($e instanceof Literal || $e instanceof Param) && $e->bytes => $this->bytes($e),
            $e instanceof Literal => $e->moment ? $this->moment($this->param($e->value, $e->secret)) : $this->param($e->value, $e->secret),
            $e instanceof Param => $e->moment ? $this->moment($this->param($e)) : $this->param($e),
            $e instanceof Argument => $this->readColumn($e->type, implode('.', array_map($this->spelling->quote(...), $e->path))),
            $e instanceof SessionValue => $this->readColumn($e->ofColumn(), $this->sessionValue($e->variable->name, $e->ofColumn())),
            $e instanceof Returned => $this->readColumn($e->type, $this->returned($e)),
            $e instanceof RawSql => $e->family === $this->spelling->family()
                ? $e->sql
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('SQL of %s read from the database: %s', $e->family, $e->sql)),
            $e instanceof Excluded => $this->excluded === null
                ? throw new LogicException('excluded() is a value of onConflictUpdate() only.')
                : sprintf($this->excluded, $this->spelling->quote($e->column)),
            $e instanceof Old => $this->readColumn($e->type, ($this->old ?? throw $this->noOld($e))($e->column)),
            $e instanceof DefaultValue => 'DEFAULT',
            default => throw new LogicException('Not a constant: ' . $e::class),
        };
    }

    private function column(Plain\Column $column): string
    {
        $place = $column->place;
        $sql = $place === $this->given ? $this->ofGiven($column->name) : $this->columnOf($place->alias === null && $place->table === null ? null : $this->place($place), $this->spelling->quote($column->name));

        // a column kept in another form is read as what its type says (bit(n) as a number…)
        return $column->kept === null ? $sql : $this->readColumn($column->kept, $sql);
    }

    /** A column of the row that was not inserted. */
    protected function ofGiven(string $name): string
    {
        return sprintf($this->excludedRow(true), $this->spelling->quote($name));
    }

    /** A column of what is read under $alias, both quoted. */
    protected function columnOf(?string $alias, string $name): string
    {
        return ($alias === null ? '' : $alias . '.') . $name;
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

            return (self::isOperand($v->value->of) ? '(' . $value . ')' : $value) . ' IN (' . $this->semijoin($this->select($v->select)) . ')';
        }

        return match (true) {
            $of instanceof Exists => 'EXISTS (' . $this->semijoin($this->select($v->select)) . ')',
            $of instanceof ArrayQuery && !$v->select->bare => 'COALESCE((' . $this->select($v->select) . '), ' . $this->arrayValue([], $of->of) . ')',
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
        return array_map(fn (Plain\Order $o): string => $this->orderItem($this->key($o)), $orders);
    }

    /** @param list<Plain\Value> $arguments of an object — keys and values one after another */
    private function jsonBuilt(bool $object, bool $absent, array $arguments): string
    {
        $all = [];
        $parts = [];

        foreach (array_chunk($arguments, $object ? 2 : 1) as $item) {
            $value = $this->jsonValue($item[count($item) - 1]);
            $written = $object && $item[0]->of instanceof Literal ? [$this->spelling->literal((string) $item[0]->of->value), $value] : [$value];
            array_push($all, ...$written);
            $parts[] = self::neverNull($item[count($item) - 1]->of)
                ? $this->json($object, $written)
                : "CASE WHEN $value IS NULL THEN " . $this->json($object, []) . ' ELSE ' . $this->json($object, $written) . ' END';
        }

        return $absent && $parts !== [] ? $this->jsonJoined($parts) : $this->json($object, $all);
    }

    /**
     * json @> json, where the database has no such operator; null — it has.
     *
     * @param list<Plain\Value> $arguments
     */
    protected function jsonContains(array $arguments, ?string $shape): ?string
    {
        return null;
    }

    /**
     * JSON with some of it set (JsonPatch). It is read many times, for each member on the way: what is not a column is
     * computed once, in a subquery — unless an aggregate or a window is there, which would be of the subquery's one row.
     *
     * @param list<Plain\Value> $arguments
     */
    private function jsonPatched(array $arguments, string $option): string
    {
        $columns = [];
        $ofRows = array_filter($arguments, static fn (Plain\Value $a): bool => self::has($a, static fn (Plain\Value $v): bool => $v instanceof Plain\Aggregated || $v instanceof Plain\Windowed)) !== [];
        $read = function (Plain\Value $value) use (&$columns, $ofRows): string {
            $of = $value->of;

            if ($of instanceof Field) {
                return $this->value($value);
            }

            if ($of instanceof Literal && !$of->secret) {
                return is_int($of->value) ? (string) $of->value : $this->spelling->literal((string) $of->value);
            }

            $sql = $of instanceof Param || $of instanceof Literal ? $this->typedValue($this->value($value), $of->sqlType()) : $this->value($value);

            if ($ofRows) {
                return "($sql)";
            }

            $columns[] = $sql . ' AS c' . count($columns);

            return 'p.c' . count($columns) - 1;
        };
        $json = $read($arguments[0]);
        /** @var list<array{int, mixed}> $shape */
        $shape = json_decode($option, true, flags: JSON_THROW_ON_ERROR);
        $sql = $this->jsonSet($json, $this->jsonTree($shape, $arguments, $read));

        return $columns === [] ? $sql : "(SELECT $sql FROM (" . $this->once(implode(', ', $columns)) . ') AS p)';
    }

    /**
     * @param list<array{int, mixed}> $shape
     * @param list<Plain\Value> $arguments
     * @param \Closure(Plain\Value): string $read
     * @return list<array{string, Expression, mixed}>
     */
    private function jsonTree(array $shape, array $arguments, \Closure $read): array
    {
        return array_map(fn (array $node): array => [
            $read($arguments[$node[0]]),
            $arguments[$node[0]]->of,
            is_int($node[1]) ? $this->jsonValue($arguments[$node[1]]) : $this->jsonTree($node[1], $arguments, $read),
        ], $shape);
    }

    /**
     * @param string $json the value, a column
     * @param list<array{string, Expression, mixed}> $tree a key, what it is of, and under it a value inside JSON or a tree
     */
    abstract protected function jsonSet(string $json, array $tree): string;

    /** SELECT of these, computed once however many times they are read. */
    protected function once(string $columns): string
    {
        return 'SELECT ' . $columns;
    }

    private static function neverNull(Expression $e): bool
    {
        return $e instanceof Literal && $e->value !== null || $e instanceof F\Call && in_array($e->fn, [Func::JsonObject, Func::JsonArray], true);
    }

    /** A value inside JSON: a number, a text, true or false, a date as text; JSON and an array as they are. */
    protected function jsonValue(Plain\Value $value): string
    {
        $type = $value->of->sqlType();

        if ($type === SqlType::Interval || $type === SqlType::Range || $type === SqlType::MultiRange || $type === SqlType::Set || $type === SqlType::TextVector || $type->isFigure()) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A %s inside JSON: the databases write it differently; make a text or numbers of it.', $type->value));
        }

        if (Bytes::of($value->of)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'Bytes inside JSON: the databases write them differently; make a text of them.');
        }

        $sql = $this->value($value);

        // a parameter says its type: a function of any value cannot guess it
        if ($value->of instanceof Param && !$value->of->moment || $value->of instanceof Literal && !$value->of->moment && $value->of->written === null) {
            $sql = $value->of instanceof Literal && $value->of->value === null ? 'NULL' : (self::isLong($value->of) ? $this->fraction($sql, self::valueOf($value->of), false) : $this->jsonParam($sql, $type === SqlType::Unknown ? SqlType::String : $type));
        }

        return $this->inJson($sql, $type, match (true) {
            $value->of instanceof Field => $value->of->columnType(),
            $value->of instanceof Literal && $value->of->written === 'date' => ColumnType::date(),
            default => null,
        });
    }

    private function aggregated(Plain\Aggregated $v): string
    {
        $aggregate = $v->aggregate;
        $filter = $v->filter === null ? null : $this->value($v->filter);

        if ($aggregate instanceof A\JsonArrayAgg && $v->value !== null) {
            return $this->jsonArrayAgg(
                $this->jsonValue($v->value),
                array_map(fn (Plain\Order $o): SortKey => $this->key($o), $v->order),
                array_map(fn (Plain\Order $o): SqlType => match (true) {
                    $o->value->of instanceof Field && $o->value->of->columnType()?->kind === TypeKind::Enum => SqlType::Integer, // its place in the list
                    $this->sorted($o->value) === $this->value($o->value) => $o->value->of->sqlType(),
                    default => SqlType::Unknown,
                }, $v->order),
                $aggregate->nulls || self::neverNull($v->value->of),
                $filter,
            );
        }

        if ($aggregate instanceof A\JsonObjectAgg && $v->value !== null) {
            return $this->jsonObjectAgg($this->value($v->order[0]->value), $this->jsonValue($v->value), $filter);
        }

        $value = $v->value === null ? null : $this->ofRows($v->value, $aggregate->distinct || $aggregate instanceof A\Min || $aggregate instanceof A\Max || $aggregate instanceof A\Mode);
        $value = $aggregate instanceof A\Avg ? $this->averaged((string) $value) : $value;

        if ($aggregate instanceof A\RangeAgg) {
            return $this->rangeAgg((string) $value, $aggregate->of, $filter);
        }

        if ($aggregate instanceof A\ArrayAgg || $aggregate instanceof A\StringAgg) {
            $this->longConcat = true;
            $value = ($aggregate->distinct ? 'DISTINCT ' : '') . $value;

            return $aggregate instanceof A\StringAgg
                ? $this->stringAgg($value, $this->spelling->literal($aggregate->separator), $this->orders($v->order), $filter)
                : $this->arrayAgg($value, $this->orders($v->order), $aggregate->of, $filter);
        }

        if ($aggregate instanceof A\Covariance) {
            return $this->covariance($aggregate, (string) $value, $this->value($v->order[0]->value), $filter);
        }

        if ($aggregate instanceof A\Mode) {
            return $this->mode($aggregate, (string) $value, $this->orders($v->order), $filter);
        }

        if ($aggregate instanceof A\Percentile) {
            return $this->percentile($aggregate, (string) $value, $this->orders($v->order), $filter);
        }

        if ($aggregate instanceof A\AnyValue) {
            return $this->anyValue((string) $value, $aggregate->sqlType(), $filter);
        }

        if ($aggregate instanceof A\Count && $aggregate->others !== []) {
            return $this->countDistinct([(string) $value, ...array_map(fn (Plain\Order $o): string => $this->value($o->value), $v->order)], $filter);
        }

        return $this->aggregate(match (true) {
            $aggregate instanceof A\Count => 'COUNT',
            $aggregate instanceof A\Sum => 'SUM',
            $aggregate instanceof A\Avg => 'AVG',
            $aggregate instanceof A\Min => $aggregate->sqlType() === SqlType::Boolean ? $this->boolAggregate(true) : 'MIN',
            $aggregate instanceof A\Max => $aggregate->sqlType() === SqlType::Boolean ? $this->boolAggregate(false) : 'MAX',
            $aggregate instanceof A\StdDev => $aggregate->population ? 'STDDEV_POP' : 'STDDEV_SAMP',
            $aggregate instanceof A\Variance => $aggregate->population ? 'VAR_POP' : 'VAR_SAMP',
            $aggregate instanceof A\BitAnd => 'BIT_AND',
            $aggregate instanceof A\BitOr => 'BIT_OR',
            $aggregate instanceof A\BitXor => 'BIT_XOR',
            $aggregate instanceof A\BoolAnd => $this->boolAggregate(true),
            $aggregate instanceof A\BoolOr => $this->boolAggregate(false),
            default => throw new LogicException('No rendering for ' . $aggregate::class),
        }, $value, $aggregate->distinct, $filter);
    }

    protected function window(Plain\Windowed $v): string
    {
        $function = $v->function;
        // the default takes the value's type in both databases
        $arguments = [...array_map(fn (Plain\Value $v): string => $this->ofRows($v), $v->arguments), ...array_map('strval', $function->numbers), ...($v->default === null ? [] : [$this->value($v->default)])];
        $arguments = $function->name === 'AVG' ? array_map($this->averaged(...), $arguments) : $arguments;
        $over = [];
        $name = $function->sqlType() === SqlType::Boolean && in_array($function->name, ['MIN', 'MAX'], true) ? $this->boolAggregate($function->name === 'MIN') : $function->name;

        if ($v->partition !== []) {
            $over[] = 'PARTITION BY ' . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $v->partition));
        }

        if ($v->order !== []) {
            $over[] = 'ORDER BY ' . implode(', ', $this->windowOrder($v));
        }

        if ($function->window->frame !== null) {
            $frame = $function->window->frame;
            $over[] = $frame->kind . ' BETWEEN ' . $this->bound($frame->start, 'UNBOUNDED PRECEDING') . ' AND ' . $this->bound($frame->end, 'UNBOUNDED FOLLOWING')
                . ($frame->exclude === null ? '' : ' EXCLUDE ' . $frame->exclude->value);
        }

        return match (true) {
            // PostgreSQL takes no aggregate in a FILTER, though the window is over the groups
            $v->filter !== null && self::has($v->filter, static fn (Plain\Value $p): bool => $p instanceof Plain\Aggregated)
                => $name . '(CASE WHEN ' . $this->value($v->filter) . ' THEN ' . ($arguments[0] ?? '1') . ' END)',
            $v->filter !== null => $this->aggregate($name, $arguments[0] ?? null, false, $this->value($v->filter)),
            $function->name === 'COUNT' && $arguments === [] => 'COUNT(*)',
            default => $name . '(' . implode(', ', $arguments) . ')' . ($function->ignoreNulls ? ' IGNORE NULLS' : ''),
        } . ' OVER (' . implode(' ', $over) . ')';
    }

    private function bound(int|float|Span|null $bound, string $edge): string
    {
        return match (true) {
            $bound === null => $edge,
            Frame::side($bound) === 0 => 'CURRENT ROW',
            default => ($bound instanceof Span ? $this->span($bound) : var_export(abs($bound), true)) . (Frame::side($bound) < 0 ? ' PRECEDING' : ' FOLLOWING'),
        };
    }

    /** @return list<string> */
    protected function windowOrder(Plain\Windowed $v): array
    {
        return array_map(fn (Plain\Order $o): string => $this->orderItem($this->key($o, grouped: $this->grouped)), $v->order);
    }

    // ---------------------------------------------------------------- functions

    /** In a condition rows are chosen by, NULL is the same as FALSE: so it is for what AND and OR are of there. */
    private function holding(Plain\Value $v): void
    {
        if (!$v instanceof Plain\Applied) {
            return;
        }

        $this->holds[spl_object_id($v)] = $v;

        if ($v->call instanceof F\AllOf || $v->call instanceof F\AnyOf) {
            foreach ($v->arguments as $argument) {
                $this->holding($argument);
            }
        }
    }

    /**
     * What an index finds rows by, for a condition on an array of a column (docs/ddl.md): TRUE for the same rows, though FALSE
     * may stand for NULL. Null — written as anywhere else.
     */
    private function found(Plain\Applied $v): ?string
    {
        $c = $v->call;

        return isset($this->holds[spl_object_id($v)]) && $c instanceof F\Call && in_array($c->fn, [Func::ArrayHas, Func::ArrayContains, Func::ArrayOverlaps], true)
            && ($v->arguments[0] ?? null) instanceof Plain\Column && $v->arguments[0]->of instanceof Field && $v->arguments[0]->of->source instanceof Table
            ? $this->foundInside($c->fn, ArrayOf::parse(explode('|', (string) $c->option)[0]), $v)
            : null;
    }

    /** The next number of a sequence has to be asked for once: a function written of its argument several times would take several. */
    private function applied(Plain\Applied $v): string
    {
        $sql = $this->found($v) ?? $this->written($v);
        // COALESCE(f(x), CASE … x …): the second is for a mistake only, when the first is NULL
        $counted = str_starts_with($sql, 'COALESCE(') && ($rest = strpos($sql, ', CASE WHEN ')) !== false ? substr($sql, 0, $rest) : $sql;
        $given = [];

        foreach ($v->arguments as $argument) {
            foreach ($this->numbersOf($argument->of) as $text => $times) {
                $given[$text] = ($given[$text] ?? 0) + $times;
            }
        }

        foreach ($given as $text => $times) {
            if (substr_count($counted, $text) > $times) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    '%s gives another number each time, and this is computed here from its argument read several times: take the number first, and compute from it in another query (docs/sequences.md).',
                    $text,
                ));
            }

            $this->numbers[spl_object_id($v->of)][$text] = substr_count($sql, $text);
        }

        return $sql;
    }

    /**
     * How many times each sequence is asked in what this is written as.
     *
     * @return array<string, int>
     */
    private function numbersOf(Expression $of): array
    {
        return $of instanceof F\NextValue ? [$this->nextValue($of->sequence) => 1] : $this->numbers[spl_object_id($of)] ?? [];
    }

    protected function written(Plain\Applied $v): string
    {
        $v = MetBytes::call($v);
        $c = $v->call;
        $first = $v->arguments[0]->of ?? null;

        if ($c instanceof F\RowValue) {
            return '(' . implode(', ', array_map(fn (Plain\Value $v): string => $this->value($v), $v->arguments)) . ')';
        }

        if ($c instanceof F\RowOrder) {
            return $this->rowsCompared($v, $c);
        }

        if ($c instanceof F\UserCall) {
            return ($c->function->schema === null ? '' : $this->spelling->quote($c->function->schema) . '.') . $this->spelling->quote($c->function->name)
                . '(' . implode(', ', array_map($this->value(...), $v->arguments)) . ')';
        }

        if ($c instanceof F\FunctionValue) {
            return $this->givenAs($c->type, $v->arguments[0]);
        }

        if ($c instanceof F\AtTimeZone) {
            return $this->atTimeZone($c, ...array_map($this->value(...), $v->arguments));
        }

        if ($c instanceof F\ColumnValue) {
            return $this->writeColumn($c->column, $this->value(MetBytes::into($c->column, $v->arguments[0])));
        }

        if ($c instanceof F\TextMatch || $c instanceof F\TextScore) {
            return $this->search($v, $c);
        }

        // a JSON text known now, cast to JSON: its numbers as written (docs/functions.md, JSON numbers)
        if ($c instanceof F\Call && $c->fn === Func::Cast && $c->option === SqlType::Json->value && $first instanceof Literal && is_string($first->value)) {
            return $this->exactJson($this->value($v->arguments[0]), $first->value);
        }

        if ($c instanceof F\Call && $c->fn === Func::JsonSet) {
            return $this->jsonPatched($v->arguments, (string) $c->option);
        }

        if ($c instanceof F\Call && $c->fn === Func::JsonContains && ($contains = $this->jsonContains($v->arguments, $c->option)) !== null) {
            return $contains;
        }

        if ($c instanceof F\Call && in_array($c->fn, [Func::JsonObject, Func::JsonArray], true)) {
            return $this->jsonBuilt($c->fn === Func::JsonObject, $c->option === 'absent', $v->arguments);
        }

        $of = array_map(static fn (Plain\Value $a): Expression => $a->of, $v->arguments);
        $types = array_map(static fn (Expression $e): SqlType => $e->sqlType(), $of);
        $raw = $this->arguments($c, $v->arguments);
        // Operators nested in operators get parentheses; arguments of function-style calls need none. NOT a AND b is read right as it is.
        $logic = $c instanceof F\AllOf || $c instanceof F\AnyOf || $c instanceof F\Not;
        $args = array_map(static fn (Expression $a, string $sql): string => self::isOperand($a) && !($a instanceof F\Not && $logic) ? '(' . $sql . ')' : $sql, $of, $raw);
        $typed = fn (array $sql): array => array_map(
            fn (string $sql, Expression $e): string => !Bytes::of($e) && ($e instanceof Literal || $e instanceof Param) && !$e->moment ? $this->typedValue($sql, $e->sqlType()) : $sql,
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
            $c instanceof F\Divide => $this->divide($args[0], $args[1], $of[1] instanceof Literal && is_numeric($of[1]->value) && (float) $of[1]->value !== 0.0),
            $c instanceof F\In && count($raw) === 2 && $of[1] instanceof Param && !$this->inline => Template::listed($args[0] . ' IN (', $raw[1], ')'),
            $c instanceof F\In => $args[0] . ' IN (' . implode(', ', array_slice($raw, 1)) . ')',
            $c instanceof F\Like => "$args[0] LIKE $args[1]" . (isset($args[2]) ? " ESCAPE $args[2]" : ''),
            $c instanceof F\Between => "$args[0] BETWEEN $args[1] AND $args[2]",
            $c instanceof F\CaseWhen => 'CASE' . implode('', array_map(
                static fn (array $p): string => isset($p[1]) ? " WHEN $p[0] THEN $p[1]" : " ELSE $p[0]",
                array_chunk($raw, 2),
            )) . ' END',
            $c instanceof F\Coalesce => 'COALESCE(' . implode(', ', $raw) . ')',
            $c instanceof F\RowsList => $raw[0],
            $c instanceof F\RowTexts => $this->json(false, array_map(fn (string $sql, Expression $e): string => $this->textOf($sql, Bytes::of($e)), $raw, $of)),
            $c instanceof F\Lower => "LOWER($raw[0])",
            $c instanceof F\Upper => "UPPER($raw[0])",
            $c instanceof F\Length => $this->length($raw[0]),
            $c instanceof F\Concat => $this->concat($args),
            $c instanceof F\Now => 'NOW()',
            $c instanceof F\Random => $this->random(),
            $c instanceof F\NextValue => $this->nextValue($c->sequence),
            $c instanceof F\LockTaken => $this->namedLock($c),
            $c instanceof F\NewUuid => $c->byTime ? $this->uuidByTime() : $this->randomUuid(),
            $c instanceof F\JsonMember => $this->jsonMember($raw[0], $c->as),
            $c instanceof F\Extract => $c->part === DatePart::Epoch ? $this->epoch($raw[0], Moment::known($of[0])) : $this->extract($c->part, $raw[0]),
            $c instanceof F\ArrayValue => $this->arrayValue($raw, $c->of),
            $c instanceof F\RangeCall => $this->call($c->fn, $c->option, $typed($raw), $types),
            $c instanceof F\ArrayCall => $this->call($c->fn, $c->option, $raw, $types),
            $c instanceof F\MomentCall => $this->call($c->fn, $c->option, $typed($args), $types),
            $c instanceof F\Call => $this->call($c->fn, $c->option, $typed($args), $types),
            default => throw new LogicException('No rendering for ' . $c::class),
        };
    }

    /** What is written with an operator, and so is put in parentheses beside another one: (NOT a) IS NULL is not NOT a IS NULL. */
    private static function isOperand(Expression $e): bool
    {
        return $e instanceof Operator || $e instanceof F\Not;
    }

    /**
     * @param list<Plain\Value> $arguments
     *
     * @return list<string>
     */
    private function arguments(F\FunctionCall $c, array $arguments): array
    {
        if (($chosen = Scale::chosen($c)) !== null) {
            foreach ($chosen as $i) {
                $value = $arguments[$i] ?? null;
                $arguments[$i] = $value instanceof Plain\Constant && ($filled = Scale::filled($value->of, $c)) !== $value->of ? new Plain\Constant($filled) : $arguments[$i];
            }

            $arguments = array_values($arguments);
        }

        $of = array_map(static fn (Plain\Value $a): Expression => $a->of, $arguments);
        // A column or value of JSON is read as JSON whatever it is kept as (json, text): an operation on it means JSON.
        $raw = array_map(fn (Plain\Value $a): string => $a->of->sqlType() === SqlType::Json && !$a->of instanceof F\Call
            ? 'CAST(' . $this->value($a) . ' AS ' . $this->castType(SqlType::Json) . ')'
            : $this->value($a), $arguments);
        $constant = static fn (Expression $a): bool => ($a instanceof Literal && $a->value !== null || $a instanceof Param) && in_array($a->sqlType(), self::NUMBERS, true);
        $extreme = $c instanceof F\Call && in_array($c->fn, [Func::Greatest, Func::Least], true);

        // numbers alone, no column to tell their type: 1 + 1, 9 < 10
        if (($c instanceof Operator || $extreme || Bits::isBits($c)) && array_filter($of, $constant) === $of) {
            return array_map(fn (string $sql, Expression $a): string => $this->constant($sql, $a->sqlType(), self::valueOf($a)), $raw, $of);
        }

        // 3 IN (10, id), 3 BETWEEN id AND 10: compared with a constant first, it would be a text there and a number beside the column
        if (($c instanceof F\In || $c instanceof F\Between) && self::saysType($of[0]) && !self::isFraction($of[0]) || $c instanceof F\IsNull && self::saysType($of[0])) {
            $raw[0] = $this->constantOf($raw[0], $of[0]->sqlType(), [$of[0]]);
        }

        if ($c instanceof Operator && !$c instanceof F\IsNull || $c instanceof F\Like || $c instanceof F\Call && in_array($c->fn, [Func::Nullif, Func::Same, Func::Greatest, Func::Least], true)) {
            $raw = $this->comparedText($of, $raw);
        }

        // looked for by the rules of what it is looked for in
        if ($c instanceof F\Call && $c->fn === Func::Position) {
            $raw[1] = $this->comparedText([$of[1]], [$raw[1]])[0];
        }

        // total > 5.5, total * 1.5: next to a whole number PostgreSQL would read the parameter as a whole one too
        if ($c instanceof Operator || $c instanceof F\Coalesce || $c instanceof F\CaseWhen || $extreme || $c instanceof F\Call && in_array($c->fn, [Func::Nullif, Func::Same], true)) {
            $known = array_filter($of, static fn (Expression $a): bool => $a instanceof Field && in_array($a->columnType()?->sqlType(), [SqlType::Numeric, SqlType::Float], true)) !== [];

            return $this->ofOneType($c, $of, array_map(fn (string $sql, Expression $a): string => self::isFraction($a) ? $this->fraction($sql, self::valueOf($a), $known) : $sql, $raw, $of));
        }

        // ABS(10): of a parameter alone a function of floats is taken
        if ($c instanceof F\Call && in_array($c->fn, [Func::Abs, Func::Sign, Func::Mod, Func::Floor, Func::Ceil], true) && self::saysType($of[0]) && in_array($of[0]->sqlType(), self::NUMBERS, true) && !self::isFraction($of[0])) {
            $raw[0] = $this->constantOf($raw[0], $of[0]->sqlType(), [$of[0]]);
        }

        // ROUND(0.25, 1), ROUND('12345678901234567.05', 1): of a text it would be a float
        return array_map(fn (string $sql, Expression $a): string => self::isFraction($a) ? $this->fraction($sql, self::valueOf($a), false) : $sql, $raw, $of);
    }

    /** A value as the text the database would answer with; of bytes — in hex. */
    protected function textOf(string $sql, bool $bytes): string
    {
        return "CAST($sql AS " . $this->castType(SqlType::String) . ')';
    }

    /**
     * CASE WHEN … THEN 1 ELSE 0 END, COALESCE(:n, 5): one of the values is taken, and none but constants is there to tell
     * their type.
     *
     * @param list<Expression> $of
     * @param list<string> $sql
     *
     * @return list<string>
     */
    private function ofOneType(F\FunctionCall $c, array $of, array $sql): array
    {
        $taken = match (true) {
            $c instanceof F\CaseWhen => Bytes::results($of),
            $c instanceof F\Coalesce, $c instanceof F\Call => $of,
            default => [],
        };

        foreach ($taken as $i => $value) {
            if (!$value instanceof Literal && !$value instanceof Param || $value instanceof Literal && $value->written !== null) {
                return $sql;
            }
        }

        foreach ($taken as $i => $value) {
            if ($value->sqlType() !== SqlType::Unknown && $c->sqlType() !== SqlType::String && (!$value instanceof Literal || $value->value !== null)) {
                $sql[$i] = $this->constantOf($sql[$i], $c->sqlType(), array_values($taken));

                break;
            }
        }

        return array_values($sql);
    }

    /** What an aggregate is of: SUM(1) is of a number, though nothing but the parameter is there to say so. */
    private function ofRows(Plain\Value $value, bool $compares = false): string
    {
        $sql = $this->value($value);
        $of = $value->of;

        return match (true) {
            $value instanceof Plain\Constant && self::saysType($of) => $this->constantOf($sql, $of->sqlType(), [$of]),
            $compares && !$of instanceof Literal => $this->comparedText([$of], [$sql])[0],
            default => $sql,
        };
    }

    private static function saysType(Expression $value): bool
    {
        return ($value instanceof Param || $value instanceof Literal && $value->value !== null && $value->written === null) && $value->sqlType() !== SqlType::Unknown;
    }

    /**
     * Texts compared with one another: by the rules of a column among them; where there is none, case counts.
     *
     * @param list<Expression> $of
     * @param list<string> $sql
     *
     * @return list<string>
     */
    protected function comparedText(array $of, array $sql): array
    {
        return $sql;
    }

    /**
     * A constant that tells the type of those beside it.
     *
     * @param list<Expression> $beside it and they
     */
    protected function constantOf(string $sql, SqlType $type, array $beside): string
    {
        return $sql;
    }

    private function rowsCompared(Plain\Applied $v, F\RowOrder $c): string
    {
        $written = $this->rowOrder($c, Repeat::volatile($c));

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
                $sides[$i][] = self::isFraction($e->of) ? $this->fraction($this->value($e), self::valueOf($e->of), false) : $this->value($e);
            }
        }

        return '(' . implode(', ', $sides[0]) . ') ' . $c->operator() . ' (' . implode(', ', $sides[1]) . ')';
    }

    /**
     * What the database made of the same values, written otherwise.
     *
     * @param array<int, Plain\Value> $known
     */
    private static function like(Expression $e, array $known): Plain\Value
    {
        return $known[spl_object_id($e)] ?? ($e instanceof F\FunctionCall
            ? new Plain\Applied($e, array_map(static fn (Expression $a): Plain\Value => self::like($a, $known), $e->arguments->toArray()))
            : throw new LogicException('A value nobody gave.'));
    }

    /** Full-text search (docs/search.md): the text as the database searches it, the search as parameters. */
    private function search(Plain\Applied $v, F\TextMatch|F\TextScore $c): string
    {
        $param = fn (string $value): string => $this->param($value);
        $first = $v->arguments[0]->of ?? throw new LogicException('A search without text.');

        // a tsvector: its words searched as they are, in the language it was made in (docs/search.md)
        if ($first->sqlType() === SqlType::TextVector) {
            return $this->vectorSearch($this->value($v->arguments[0]), $c->search, $param, $c instanceof F\TextScore);
        }

        $texts = array_map(fn (Plain\Value $v): string => $this->value($v), $v->arguments);

        if ($c instanceof F\TextScore) {
            return $this->textScore($texts, $c->search, $param, $c->measure);
        }

        $this->searches = true;

        return $this->textMatch($texts, $c->search, $param, array_filter($v->arguments, static fn (Plain\Value $t): bool => !$t->of instanceof Field) === []);
    }

    /** A number written as text, for a float would lose its digits. */
    private static function isLong(Expression $value): bool
    {
        return $value instanceof Literal && is_string($value->value) && self::isFraction($value);
    }

    /** A number of PHP that is not a whole one (or does not fit one), or a parameter said to be such. */
    private static function isFraction(Expression $value): bool
    {
        return in_array($value->sqlType(), self::NUMBERS, true) && match (true) {
            $value instanceof Param => $value->sqlType() !== SqlType::Integer,
            $value instanceof Literal => is_float($value->value) || $value->value !== null && !is_int($value->value) && preg_match('/^-?\d{1,18}$/', (string) $value->value) !== 1,
            default => false,
        };
    }

    private static function valueOf(Expression $value): int|float|string|null
    {
        return $value instanceof Literal && !is_bool($value->value) ? $value->value : null;
    }

    // ---------------------------------------------------------------- words of the standard; a database overrides its own

    protected function assemble(SelectParts $parts): string
    {
        return $this->selected($parts, $parts->distinct ? 'DISTINCT ' : '');
    }

    protected function selected(SelectParts $parts, string $distinct): string
    {
        return 'SELECT ' . $distinct . ($parts->list === [] ? '1' : implode(', ', $parts->list))
            . $parts->from
            . ($parts->where === '' ? '' : ' WHERE ' . $parts->where)
            . ($parts->groupBy === [] ? '' : ' GROUP BY ' . implode(', ', $parts->groupBy))
            . ($parts->having === '' ? '' : ' HAVING ' . $parts->having)
            . $this->orderBy($parts->orderBy)
            . ($parts->ties ? ($parts->offset === 0 ? '' : ' OFFSET ' . $this->rowCount($parts->offset) . ' ROWS') . ' FETCH FIRST ' . $this->rowCount($parts->limit ?? 0) . ' ROWS WITH TIES' : $this->limitOffset($parts->limit, $parts->offset))
            . $parts->lock;
    }

    /** LIMIT 5 or LIMIT ?: written in its turn, as a parameter has a place. */
    protected function rowCount(int|Param $count): string
    {
        return is_int($count) ? (string) $count : $this->param($count);
    }

    /** The sum of them, where each has to say its type. */
    private function rowCounts(int|Param ...$counts): string
    {
        $known = array_sum(array_filter($counts, is_int(...)));
        $later = array_map(fn (Param $p): string => $this->constant($this->param($p), SqlType::Integer, null), array_values(array_filter($counts, static fn (int|Param $c): bool => $c instanceof Param)));

        return implode(' + ', [...$later, ...($known === 0 && $later !== [] ? [] : [(string) $known])]);
    }

    /**
     * WITH TIES where the database has none: the rows are ranked, and those that begin within the number are read. The
     * order of the result goes along as columns.
     */
    protected function tied(SelectParts $parts): string
    {
        if ($parts->lock !== '') {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'FOR UPDATE of rows WITH TIES: they are counted here, not only read.');
        }

        if ($parts->limit === 0) {
            return $this->assemble($parts->with(limit: 0));
        }

        $around = $this->spelling->quote($this->alias());
        [$list, $columns] = $this->named($parts->list);
        // counted after DISTINCT, and where a value cannot be written twice, by the columns of the rows, not beside them
        $after = $parts->distinct || $parts->distinctOn !== [] || $parts->groupBy !== []
            || array_filter($parts->orderBy, static fn (SortKey $k): bool => $k->position !== null) !== [];
        $order = [];

        foreach ($parts->orderBy as $i => $key) {
            $column = $key->position === null ? $this->spelling->quote('__t' . ($i + 1)) : $columns[$key->position - 1];
            $order[] = $key->readAs($around . '.' . $column);

            if ($key->position === null) {
                $list[] = $key->sql . ' AS ' . $column;
            }
        }

        $counted = $after ? $order : array_map(static fn (SortKey $k): SortKey => $k->written(), $parts->orderBy);
        $counts = ['RANK() OVER (' . ltrim($this->orderBy($counted)) . ') AS ' . $this->spelling->quote('__r')];
        $where = $around . '.' . $this->spelling->quote('__r') . ' <= ' . $this->rowCounts($parts->offset, $parts->limit ?? 0);

        if ($parts->offset !== 0) {
            $counts[] = 'ROW_NUMBER() OVER (' . ltrim($this->orderBy($counted)) . ') AS ' . $this->spelling->quote('__s');
            $where .= ' AND ' . $around . '.' . $this->spelling->quote('__s') . ' > ' . $this->rowCounts($parts->offset);
        }

        $rows = $this->assemble($parts->with(
            list: $after ? $list : [...$list, ...$counts],
            orderBy: $parts->distinctOn === [] ? [] : $parts->orderBy, // it says which row of each is the first
        ));

        return 'SELECT ' . ($columns === [] ? '1' : implode(', ', array_map(static fn (string $c): string => $around . '.' . $c . ' AS ' . $c, $columns)))
            . ' FROM (' . ($after ? 'SELECT ' . $around . '.*, ' . implode(', ', $counts) . ' FROM (' . $rows . ') AS ' . $around : $rows) . ') AS ' . $around
            . ' WHERE ' . $where . $this->orderBy($order);
    }

    /**
     * The same list with a name for each value: those of EXISTS and of a scalar subquery have none.
     *
     * @param list<string> $list
     * @return array{list<string>, list<string>} [the list, its quoted names]
     */
    protected function named(array $list): array
    {
        $names = [];

        foreach ($list as $i => $item) {
            if (preg_match('/ AS (`(?:[^`]|``)+`|"(?:[^"]|"")+")$/D', $item, $name) !== 1) {
                $name = [1 => $this->spelling->quote('v' . $i)];
                $list[$i] = $item . ' AS ' . $name[1];
            }

            $names[] = $name[1];
        }

        return [$list, $names];
    }

    /** @param list<SortKey> $keys */
    protected function orderBy(array $keys): string
    {
        return $keys === [] ? '' : ' ORDER BY ' . implode(', ', array_map(fn (SortKey $k): string => $this->orderItem($k), $keys));
    }

    /** INNER JOIN, LEFT JOIN LATERAL…; CROSS JOIN when there is no condition. */
    protected function joinWord(JoinType $type, bool $lateral, bool $conditioned): string
    {
        if ($lateral && in_array($type, [JoinType::Right, JoinType::Full], true)) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'The subquery has to be LATERAL here.');
        }

        return match ($type) {
            JoinType::Inner => $conditioned || $lateral ? 'INNER JOIN' : 'CROSS JOIN',
            JoinType::Left, JoinType::Correlate => 'LEFT JOIN',
            JoinType::Right => 'RIGHT JOIN',
            JoinType::Full => 'FULL JOIN',
        } . ($lateral ? ' LATERAL' : '');
    }

    /**
     * ROLLUP, CUBE, GROUPING SETS as an item of GROUP BY, after $keys.
     *
     * @param list<list<string>> $sets
     * @param list<string> $keys
     */
    protected function grouping(string $mode, array $sets, array $keys): string
    {
        $list = array_map(static fn (array $set): string => '(' . implode(', ', $set) . ')', $sets);

        return implode(', ', [...$keys, $mode === 'GROUPING SETS' ? $mode . ' (' . implode(', ', $list) . ')' : $mode . ' ' . $list[0]]);
    }

    /** What the database lacks in the query, said in other queries: an ordinary query → an ordinary query. */
    protected function adapted(Plain\Select $select): Plain\Select
    {
        return IgnoredNulls::split($select, fn (): string => $this->alias());
    }

    /** @param list<string> $of quoted aliases */
    protected function lock(LockMode $mode, LockWait $wait, array $of): string
    {
        return ' FOR ' . $mode->value
            . ($of === [] ? '' : ' OF ' . implode(', ', $of))
            . ($wait === LockWait::Wait ? '' : ' ' . $wait->value);
    }

    /**
     * INTERSECT, EXCEPT of queries with the same columns.
     *
     * @param list<string> $queries two or more
     * @param list<string> $columns quoted
     * @param Closure(): string $alias a new table alias, unquoted
     */
    protected function compared(SetOperator $operator, bool $distinct, array $queries, array $columns, Closure $alias): string
    {
        return implode(' ' . $operator->value . ($distinct ? ' ' : ' ALL '), $queries);
    }

    /** A WITH entry read twice gives the same rows, though the query would not; refused where that is not known. */
    protected function checkWithOnce(): void
    {
    }

    /** INSERT INTO … and its rows, WITH (or "") where the database wants it. */
    protected function inserted(string $into, string $with, string $rows): string
    {
        return $with . $into . $rows;
    }

    /**
     * Assignments in an order where each value reads the columns as they were.
     *
     * @param array<string, Value> $set
     * @return array<string, Value>
     */
    protected function assignments(array $set, Place $target, ?Value $where = null): array
    {
        return $set;
    }

    /** @param non-empty-list<string> $items */
    protected function returningClause(array $items): string
    {
        return ' RETURNING ' . implode(', ', $items);
    }

    /** What a key is of, or its condition, as its index has it: values written, not sent apart, or it is another expression. */
    protected function ofIndex(Plain\Value $value): string
    {
        [$inline, $inTable] = [$this->inline, $this->inTable];
        $this->inline = $this->inTable = true;

        try {
            return $this->value($value);
        } finally {
            [$this->inline, $this->inTable] = [$inline, $inTable];
        }
    }

    /** The rows of an insert that has an ON CONFLICT. */
    protected function conflicting(string $rows, bool $values): string
    {
        return $rows;
    }

    // ---------------------------------------------------------------- words each database has its own

    /** @param int $number 1-based, in text order */
    abstract protected function placeholder(int $number): string;

    abstract protected function series(Plain\Series $series, string $from, string $to, string $alias, string $name): string;

    /** How far a frame's bound is from the row: an interval, without its sign. */
    abstract protected function span(Span $span): string;

    abstract protected function castType(SqlType $type): string;

    /** (a, b) > (x, y) as this database reads it best: the same, or written without a row. $volatile: not to be repeated. */
    abstract protected function rowOrder(\EugeneErg\Preparer\Expression\Function\RowOrder $order, bool $volatile): \EugeneErg\Preparer\Expression\Expression;

    /** A fraction of PHP next to something; $known: next to a column of fractions. */
    abstract protected function fraction(string $sql, int|float|string|null $value, bool $known): string;

    /** COUNT(*) for null; $filter: the rows it takes (FILTER of the standard). */
    abstract protected function aggregate(string $function, ?string $value, bool $distinct, ?string $filter): string;

    /**
     * A number given by PHP where nothing around says its type: next to such numbers only (1 + 1, 9 < 10), or a fraction
     * next to anything (total > 5.5, GREATEST(total, 7.5)). $value: what it is, null for one bound later.
     */
    abstract protected function constant(string $sql, SqlType $type, int|float|string|null $value): string;

    /**
     * UNNEST(a, b, …) WITH ORDINALITY AS alias(values…, ordinality): a FROM item reading the arrays of the
     * items before it.
     *
     * @param list<string> $arrays
     * @param list<\EugeneErg\Preparer\Expression\ArrayOf> $of
     * @param list<string> $values the value columns, quoted
     */
    abstract protected function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string;

    /**
     * What an array is sorted by: element by element, a NULL element greater than any value, equal up to
     * the shorter — the shorter first (docs/arrays.md).
     */
    abstract protected function arraySort(string $array, \EugeneErg\Preparer\Expression\ArrayOf $of): string;

    /** What a range sorts by: PostgreSQL's order of ranges (docs/ranges.md). */
    abstract protected function rangeSort(string $range, \EugeneErg\Preparer\Expression\RangeOf $of): string;

    /**
     * An array of enums as the positions of its elements in the list (NULL stays NULL): an array of integers,
     * sorted as an enum sorts (docs/arrays.md).
     *
     * @param list<string> $values
     */
    abstract protected function enumPositions(string $array, array $values): string;

    /** What a set sorts by: its bits as an unsigned number, as MySQL sorts a SET (docs/set.md). */
    abstract protected function setSort(string $set): string;

    /** What an address sorts by, as PostgreSQL sorts inet (MySqlInet). */
    abstract protected function inetSort(string $inet): string;

    /** RANGE_AGG of $value (ranges or multiranges, $of): a multirange; $filter where the database has no FILTER. */
    abstract protected function rangeAgg(string $value, \EugeneErg\Preparer\Expression\RangeOf $of, ?string $filter): string;

    /** UNNEST(m) WITH ORDINALITY AS $alias($value, $ordinality) of a multirange: its ranges, in order. */
    abstract protected function unnestRanges(string $multirange, string $alias, string $value, string $ordinality): string;

    /** A subquery of EXISTS or IN, as the database has to have it. */
    abstract protected function semijoin(string $query): string;

    /** The type an array of these elements is cast to in queries (docs/arrays.md). */
    abstract protected function arrayType(\EugeneErg\Preparer\Expression\ArrayOf $of): string;

    /**
     * ARRAY[a, b, …] of these elements, written.
     *
     * @param list<string> $elements
     */
    abstract protected function arrayValue(array $elements, \EugeneErg\Preparer\Expression\ArrayOf $of): string;

    /** @param bool $known the divisor is written in place and is not 0 */
    abstract protected function divide(string $left, string $right, bool $known): string;

    /** What AVG is of: its answer is to have digits enough. */
    protected function averaged(string $value): string
    {
        return $value;
    }

    /** Length in characters. */
    abstract protected function length(string $value): string;

    /**
     * NULL if any part is NULL.
     *
     * @param list<string> $parts
     */
    abstract protected function concat(array $parts): string;

    /** The part as an integer. */
    abstract protected function extract(DatePart $part, string $value): string;

    /** @param bool|null $moment whether the value is a moment or a time on some clock; null — not known */
    abstract protected function epoch(string $value, ?bool $moment): string;

    /** "DELETE FROM t AS a" in PostgreSQL, "DELETE a FROM t AS a" in MySQL; $limited: with ORDER BY and LIMIT. */
    abstract protected function deleteFrom(string $table, string $alias, bool $limited): string;

    /** " LIMIT …", " OFFSET …" or "" */
    abstract protected function limitOffset(int|Param|null $limit, int|Param $offset): string;

    /**
     * A JSON text known when the query is built, $value its SQL: cast to JSON that keeps its numbers
     * as written, where the database would round them (MySQL: docs/functions.md, JSON numbers).
     */
    abstract protected function exactJson(string $value, string $text): string;

    /**
     * The value an enum sorts by: its position in $values where the type is not sorted so already.
     *
     * @param list<string> $values
     */
    abstract protected function enumSort(string $value, array $values, bool $text): string;

    /** A column read where this database keeps it in another form: bit(n) as a number, money as numeric. */
    abstract protected function readColumn(\EugeneErg\Preparer\Schema\ColumnType $type, string $sql): string;

    /** A value written into such a column: a number into bit(n), a MAC address in one spelling. */
    /** A JSON value as one of the type, checked to be of its kind. */
    abstract protected function jsonMember(string $json, \EugeneErg\Preparer\Schema\ColumnType $type): string;

    abstract protected function writeColumn(\EugeneErg\Preparer\Schema\ColumnType $type, string $sql): string;

    /**
     * A Values array as a derived table, without its alias.
     *
     * @param list<list<string>> $rows rendered cells; the first row's cells are already cast
     * @param list<string> $columns
     * @return array{string, string} [body, text after the alias: a column list or ""]
     */
    abstract protected function values(array $rows, array $columns): array;

    /** A variable of the connection, of its type; kept as a text in both databases. */
    abstract protected function sessionValue(string $name, \EugeneErg\Preparer\Schema\ColumnType $type): string;

    /** The statement that sets it. */
    /** @param list<string> $values */
    protected function procedure(string $name, array $values): string
    {
        return "CALL $name(" . implode(', ', $values) . ')';
    }

    /** A parameter of CALL that gives a value back; $value: that takes one, too. */
    abstract protected function givenBack(string $name, ?Plain\Value $value): string;

    /** What it has given back, as a value. */
    abstract protected function returned(Returned $value): string;

    /** @param non-empty-array<string, Plain\Value> $values */
    protected function inputs(array $values): string
    {
        throw new LogicException('CALL takes values here.');
    }

    abstract protected function atTimeZone(F\AtTimeZone $of, string $value, ?string $zone = null): string;

    abstract protected function setVariable(string $name, \EugeneErg\Preparer\Schema\ColumnType $type, string $value): string;

    abstract protected function notify(string $channel, string $message): string;

    /** Equal, NULL counting as equal to NULL. */
    abstract protected function nullSafeEquals(string $left, string $right): string;

    /** The hint after AS in WITH: computed once for sure, or left to the planner. */
    abstract protected function withMaterialized(bool $once): string;

    /** A random number from 0 to 1, new per row. */
    abstract protected function random(): string;

    /** @param string|null $option of Func::Collate */
    protected function collated(string $value, ?string $option): string
    {
        [$kind, $name] = explode(':', (string) $option, 2);

        // COLLATE holds tighter than any operator
        return (preg_match('/^[\w"`.$?]+$/D', $value) === 1 ? $value : '(' . $value . ')')
            . ' COLLATE ' . $this->spelling->quote($kind === 'language' ? $this->rulesOf(Language::from($name)) : $name);
    }

    /** The rules of a language as the database names them. */
    abstract protected function rulesOf(Language $language): string;

    /** A new uuid per row, version 4. */
    abstract protected function randomUuid(): string;

    /** @see found() */
    abstract protected function foundInside(Func $fn, ArrayOf $of, Plain\Applied $v): ?string;

    abstract protected function nextValue(Sequence $sequence): string;

    /** Takes a lock of a name or releases it, and says whether it is done. */
    abstract protected function namedLock(F\LockTaken $lock): string;

    /** The same of version 7: the time in milliseconds first. */
    abstract protected function uuidByTime(): string;

    /**
     * A function of the common set, written so that it means the same in this database (docs/functions.md).
     *
     * @param list<string> $args the arguments, written
     * @param list<SqlType> $types their types
     */
    abstract protected function call(Func $fn, ?string $option, array $args, array $types): string;

    /**
     * Whether the texts, read as one document whose parts no phrase crosses, have what $search asks
     * (docs/search.md); false when all of them are NULL. $param binds a value and gives its placeholder;
     * $columns: the texts are columns of a table (MySQL searches only those).
     *
     * @param non-empty-list<string> $texts
     * @param \Closure(string): string $param
     */
    abstract protected function textMatch(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $columns): string;

    /**
     * How well the texts answer $search (docs/search.md), 0 for NULL: 'occurrences' — how many times the
     * needed words and phrases are in them, between word boundaries, case aside; 'rank' — PostgreSQL's ts_rank.
     *
     * @param non-empty-list<string> $texts
     * @param \Closure(string): string $param
     * @param 'occurrences'|'rank' $measure
     */
    abstract protected function textScore(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, string $measure): string;

    /**
     * The search in PostgreSQL's tsvector $vector (docs/search.md): whether it has it, false for NULL; with
     * $rank, its ts_rank, 0 for NULL. MySQL has no tsvector: E15.
     *
     * @param \Closure(string): string $param
     */
    abstract protected function vectorSearch(string $vector, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $rank): string;

    /** Whether textMatch() finds rows the running transaction has not committed yet. */
    abstract protected function searchSeesUncommitted(): bool;

    /** key [DESC] with its NULLs where asked; $nullable false: the key has none, so nothing is added for them. */
    abstract protected function orderItem(SortKey $key): string;

    /**
     * The values joined by a separator, in order.
     *
     * @param list<string> $order
     */
    abstract protected function stringAgg(string $value, string $separator, array $order, ?string $filter): string;

    /**
     * ARRAY_AGG(value ORDER BY …): NULLs among the elements, NULL over no rows; $filter — only the rows
     * where it holds, when the database has no FILTER.
     *
     * @param list<string> $order
     */
    abstract protected function arrayAgg(string $value, array $order, \EugeneErg\Preparer\Expression\ArrayOf $of, ?string $filter): string;

    /** BOOL_AND / BOOL_OR, or what gives the same. */
    abstract protected function boolAggregate(bool $and): string;

    /** A hint for a statement that joins strings (MySQL: no 1024-byte limit for it); '' when none is needed. */
    abstract protected function longConcatHint(): string;

    /**
     * @param list<string> $order the value itself, ascending or not
     */
    abstract protected function mode(A\Mode $of, string $value, array $order, ?string $filter): string;

    /** One of the values that are not NULL, whichever. */
    abstract protected function anyValue(string $value, SqlType $type, ?string $filter): string;

    /**
     * How many different rows of these values there are; a row with a NULL among them is not counted.
     *
     * @param non-empty-list<string> $values
     */
    abstract protected function countDistinct(array $values, ?string $filter): string;

    abstract protected function covariance(A\Covariance $of, string $value, string $other, ?string $filter): string;

    /**
     * @param list<string> $order the value itself, ascending or not
     */
    abstract protected function percentile(A\Percentile $of, string $value, array $order, ?string $filter): string;

    /** A text as a day, or as a day and a time on its own clock. */
    protected function dateOf(string $sql, bool $day): string
    {
        return "CAST($sql AS " . ($day ? 'date' : 'timestamp') . ')';
    }

    /** A text as a time of day. */
    protected function timeOf(string $sql): string
    {
        return "CAST($sql AS time)";
    }

    /** A date with its offset ('2026-01-02 03:00:00.000000+03:00') as a moment: the same one in any session's zone. */
    abstract protected function moment(string $sql): string;

    /** A string of PHP that is bytes (docs/bytes.md). */
    abstract protected function bytes(Literal|Param $value): string;

    /**
     * JSON of an object (keys and values one after another) or of an array.
     *
     * @param list<string> $parts
     */
    abstract protected function json(bool $object, array $parts): string;

    /** A parameter inside JSON, of the type it says. */
    protected function jsonParam(string $sql, SqlType $type): string
    {
        return $this->rowCell($sql, $type);
    }

    /**
     * JSON objects as one, JSON arrays as one.
     *
     * @param non-empty-list<string> $parts
     */
    abstract protected function jsonJoined(array $parts): string;

    /** A value as it stands inside JSON. */
    abstract protected function inJson(string $sql, SqlType $type, ?ColumnType $column): string;

    /**
     * @param list<SortKey> $order
     * @param list<SqlType> $types of the keys of the order; Unknown — of what the key is written as
     * @param bool $nulls a NULL is kept, as null, or there is none
     */
    abstract protected function jsonArrayAgg(string $value, array $order, array $types, bool $nulls, ?string $filter): string;

    abstract protected function jsonObjectAgg(string $key, string $value, ?string $filter): string;

    /** A row of defaults only. */
    protected function defaultValues(): string
    {
        return ' DEFAULT VALUES';
    }

    /** A cell of the first row of VALUES: it gives its column the type. */
    protected function rowCell(string $sql, SqlType $type): string
    {
        return 'CAST(' . $sql . ' AS ' . $this->castType($type) . ')';
    }

    /** A value given to a function of the database, or returned by one, of exactly this type. */
    protected function givenAs(ColumnType $type, Plain\Value $value): string
    {
        return $this->writeColumn($type, $this->value(MetBytes::into($type, $value)));
    }

    /** A number or a boolean as a column others read. */
    protected function constantCell(string $sql, SqlType $type): string
    {
        return $sql;
    }

    /** A bare value (a parameter) where a function needs its type: PostgreSQL cannot resolve EXTRACT(YEAR FROM $1). */
    abstract protected function typedValue(string $sql, SqlType $type): string;

    /** A column of the row that was not inserted: sprintf with the quoted column. $values: the rows are VALUES (…). */
    abstract protected function excludedRow(bool $values): string;

    /**
     * ON CONFLICT … DO NOTHING ($set null) or DO UPDATE.
     *
     * @param array<string, string>|null $set quoted column => value
     */
    abstract protected function onConflict(Plain\Insert $insert, Plain\Conflict $conflict, ?array $set, ?string $where): string;
}
