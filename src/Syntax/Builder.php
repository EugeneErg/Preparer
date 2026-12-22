<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Expression\Aggregate\BoolAnd;
use EugeneErg\Preparer\Expression\Aggregate\BoolOr;
use EugeneErg\Preparer\Expression\Aggregate\StdDev;
use EugeneErg\Preparer\Expression\Aggregate\StringAgg;
use EugeneErg\Preparer\Expression\Aggregate\Variance;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Expression\Function\Random;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Expression\Function\RowOrder;
use EugeneErg\Preparer\Expression\Function\RowValue;
use EugeneErg\Preparer\Query\Join;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\Window;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\Avg;
use EugeneErg\Preparer\Expression\Aggregate\Count;
use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Aggregate\Sum;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\Divide;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\Times;
use EugeneErg\Preparer\Expression\Function\Between;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Expression\Function\Extract;
use EugeneErg\Preparer\Expression\Function\In;
use EugeneErg\Preparer\Expression\Function\Length;
use EugeneErg\Preparer\Expression\Function\Like;
use EugeneErg\Preparer\Expression\Function\Lower;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\UnionPart;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\JsonPath;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\MonthsType;
use EugeneErg\Preparer\Type\DurationType;
use EugeneErg\Preparer\Type\IntervalType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\GeometryType;
use EugeneErg\Preparer\Type\InetType;
use EugeneErg\Preparer\Type\MultiRangeType;
use EugeneErg\Preparer\Type\RangeType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Expression\Aggregate\ArrayAgg;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * Turns the parse tree of SqlGrammar into the same objects the API builds by hand.
 * Nothing is compiled here: the result goes to the usual compilers.
 *
 * @internal
 */
final class Builder
{
    /** The SELECT written in EXISTS (…), its list of 1 or * not read. */
    private ?Node $existsSelect = null;

    /** The SELECT of IN (SELECT …): nobody reads its columns by name. */
    private ?Node $namelessSelect = null;

    /** @var array<string, true> */
    private array $usedBindings = [];

    /**
     * WITH names in reach, innermost last: lower-case name => what it is and how often it was read.
     *
     * @var list<array<string, CteEntry>>
     */
    private array $ctes = [];

    /** While ON CONFLICT … DO UPDATE is built: the insert whose excluded.col is meant. */
    private ?InsertQuery $conflicting = null;

    /**
     * @param array<string, int|float|string|bool|null|\EugeneErg\Preparer\Secret> $bindings
     * @param bool $native the text a database wrote (a view, a default): its own spellings are read too;
     *     a program's string has one spelling per operation (docs/syntax.md, C5)
     */
    public function __construct(
        private readonly string $subject,
        private readonly array $bindings,
        private readonly bool $native = false,
    ) {
    }

    /**
     * One spelling per operation (C5): the standard's, else PostgreSQL's, else ours. Another one — a database's
     * own or a synonym — is refused with the one to write, unless the text is a database's (a view read back).
     */
    public function canonical(Node|Token|null $at, string $write): void
    {
        if (!$this->native) {
            throw $this->error($at, 'Write ' . $write . ' (one spelling per operation: docs/syntax.md, C5).');
        }
    }

    public function statement(Node $root): Statement
    {
        $nodes = $this->nodes($root);
        $with = ($nodes[0] ?? null)?->name === 'with' ? array_shift($nodes) : null;
        $node = $nodes[0] ?? throw $this->error($root, 'Empty statement.');
        $pushed = $this->pushWith($with);
        $result = match ($node->name) {
            'query' => $this->topQuery($node),
            'insert' => $this->insert($node),
            'update', 'delete' => $this->modifying($node),
            'createTable', 'alterTable', 'dropTable', 'truncate', 'createIndex', 'dropIndex',
            'createView', 'dropView', 'refresh', 'createSchema', 'dropSchema' => (new DdlBuilder($this))->statement($node),
            'createUser', 'alterUser', 'dropUser', 'renameUser', 'grant', 'revoke', 'changeOwner' => (new AccessBuilder($this))->statement($node),
            default => throw $this->error($node, 'Unexpected ' . $node->name . '.'),
        };
        $this->popWith($pushed);
        $this->checkBindings($root);

        return $result;
    }

    /** An expression alone; with $table, bare names are its columns (a CHECK or DEFAULT read from the database). */
    public function fragment(Node $root, ?Table $table = null): AbstractType
    {
        $node = $this->nodes($root)[0] ?? throw $this->error($root, 'Empty expression.');
        $scope = new Scope($table === null ? null : new SelectQuery());

        if ($table !== null) {
            $scope->add($table, $table->getName());
        }

        $result = AbstractType::of($this->expr($node, $scope));
        $this->checkBindings($root);

        return $result;
    }

    // ------------------------------------------------------------ statements

    private function topQuery(Node $node): SelectQuery
    {
        return $this->asQuery($this->query($node, null));
    }

    public function query(Node $node, ?Scope $outer): SelectQuery|Union
    {
        $pushed = $this->pushWith($this->first($node, 'with', false));

        try {
            return $this->setOf($node, $outer);
        } finally {
            $this->popWith($pushed);
        }
    }

    /** Where a query is needed and a union is given: SELECT * FROM (… UNION …). */
    public function asQuery(SelectQuery|Union $source): SelectQuery
    {
        return $source instanceof SelectQuery ? $source : (new SelectQuery())->from($source)->select($source->all());
    }

    private function setOf(Node $node, ?Scope $outer): SelectQuery|Union
    {
        $parts = [$this->nodes($node)[$this->first($node, 'with', false) === null ? 0 : 1]];
        $distinct = null;
        $operator = null;

        foreach ($this->all($node, 'union') as $union) {
            $parts[] = $this->nodes($union)[0];
            $all = $union->get('all') !== null;
            $op = ($token = $union->get('op')) instanceof Token ? strtoupper(trim($token->value)) : 'UNION';
            $written = $op . ($all ? ' ALL' : '');

            if ($operator !== null && $operator !== $op) {
                // INTERSECT binds tighter than the others in SQL; we do not make the reader remember it.
                throw $this->error($union, sprintf('%s and %s are mixed; put one of them into brackets.', $operator, $op));
            }

            if ($distinct !== null && $distinct === $all) {
                throw $this->error($union, sprintf('%s and %s are mixed; write one of them, or put one into brackets.', $op, $written === $op ? $op . ' ALL' : $op));
            }

            $operator = $op;
            $distinct = !$all;
        }

        $tail = $this->first($node, 'tail', false);
        $tail = $tail !== null && $tail->children !== [] ? $tail : null;

        if (count($parts) === 1) {
            if ($parts[0]->name === 'select') {
                return $this->select($parts[0], $outer);
            }

            $inner = $this->query($this->nodes($parts[0])[0], $outer);

            return $tail === null ? $inner : $this->ordered($inner, $tail, $outer);
        }

        $queries = [];
        $last = count($parts) - 1;

        foreach ($parts as $i => $part) {
            if ($part->name === 'part') {
                $queries[] = $this->asQuery($this->query($this->nodes($part)[0], $outer));
                continue;
            }

            $own = $this->first($part, 'order', false) !== null || $part->get('limit') !== null || $part->get('offset') !== null;

            if ($this->first($part, 'lock', false) !== null) {
                throw $this->error($part, sprintf('Rows of %s are not locked: FOR … is of one SELECT.', $operator));
            }

            if ($own && $i !== $last) {
                throw $this->error($part, sprintf('ORDER BY and LIMIT stand after the last SELECT and are of the whole %s; for one part put it into brackets: (SELECT … LIMIT 1).', $operator));
            }

            // after the last SELECT they are of the whole, as the standard says
            $tail = $own ? $part : $tail;
            $unordered = $i === $last;

            if ($i === 0) {
                $queries[] = $this->select($part, $outer, unordered: $unordered);
                continue;
            }

            // named by the first part, whatever is written: no name is asked for
            $items = [];
            $query = $this->select($part, $outer, $items, $unordered);
            $names = array_map('strval', array_keys($queries[0]->getSelect()));
            $values = array_map(static fn (array $item): AbstractType => $item[0], $items ?? []);
            $select = [];

            foreach ($values as $n => $value) {
                $select[$names[$n] ?? 'c' . $n] = $value; // one too many: aligned() says so
            }

            $queries[] = $query->select($select);
        }

        $queries = $this->aligned($queries, $parts);
        $distinct = (bool) $distinct;
        $union = match ($operator) {
            'INTERSECT' => Union::intersect($distinct, ...$queries),
            'EXCEPT' => Union::except($distinct, ...$queries),
            default => new Union($distinct, ...$queries),
        };

        return $tail === null ? $union : $this->ordered($union, $tail, $outer);
    }

    /**
     * The columns of a set of queries go by their places and are named by the first, as the standard has it: a part
     * whose names differ is read through a query that names them so.
     *
     * @param non-empty-list<SelectQuery> $queries
     * @param non-empty-list<Node> $parts
     * @return non-empty-list<SelectQuery>
     */
    private function aligned(array $queries, array $parts): array
    {
        $names = array_keys($queries[0]->getSelect());

        foreach ($queries as $i => $query) {
            $select = $query->getSelect();

            if (count($select) !== count($names)) {
                throw $this->error($parts[$i], sprintf(
                    'The parts select the same number of columns: %d here, %d in the first. What a part lacks is written NULL.',
                    count($select),
                    count($names),
                ));
            }

            if (array_keys($select) !== $names) {
                $queries[$i] = $query->renamed(array_map('strval', $names));
            }
        }

        return $queries;
    }

    /** ORDER BY and LIMIT of a whole union, or of a query in brackets: a query over it. */
    private function ordered(SelectQuery|Union $source, Node $tail, ?Scope $outer): SelectQuery
    {
        $this->paging($tail);
        $query = $this->empty($tail)->from($source);
        $all = $source instanceof Union ? $source->all() : $source->getSelect();
        $query->select($all);
        $scope = new Scope($query, $outer);
        $scope->add($source, null);

        foreach ($all as $name => $value) {
            $scope->selected[strtolower((string) $name)] = $value->expression;
            $scope->list[] = $value->expression;
        }

        $this->orderBy($tail, $query, $scope);

        return $query;
    }

    private function empty(Node $node, bool $unordered = false): SelectQuery
    {
        return new SelectQuery(
            $node->get('distinct') !== null,
            !$unordered && ($limit = $node->get('limit')) instanceof Token ? (int) $limit->value : null,
            !$unordered && ($offset = $node->get('offset')) instanceof Token ? (int) $offset->value : 0,
        );
    }

    private function orderBy(Node $node, SelectQuery $query, Scope $scope): void
    {
        foreach ($this->all($this->first($node, 'order', false), 'orderItem') as $order) {
            $direction = $order->get('direction');
            $query->orderBy(
                AbstractType::of($this->byName($this->nodes($order)[0], $scope, true)),
                $direction instanceof Token && strtolower($direction->value) === 'desc',
                $this->nulls($order),
            );
        }
    }

    /** NULLS FIRST / NULLS LAST of an order item; null when not said. */
    public function nulls(Node $item): ?Nulls
    {
        $nulls = $item->get('nulls');

        return $nulls instanceof Token ? Nulls::from(strtolower((string) preg_replace('/^nulls\s+/i', '', trim($nulls->value)))) : null;
    }

    /** OFFSET n ROWS FETCH FIRST n ROWS ONLY of the standard, or LIMIT n [OFFSET n], which everybody writes: the one exception to C5. */
    private function paging(Node $node): void
    {
        $word = $node->get('limitWord');
        $limits = $this->tokens($node, 'limit');

        if (count($limits) > 1) {
            throw $this->error($node, 'LIMIT and FETCH FIRST are the same: write one of them.');
        }

        if ($word instanceof Token) {
            return;
        }

        $offset = $node->get('offset');
        $rows = array_map(static fn (Token $t): string => strtolower($t->value), $this->tokens($node, 'rows'));
        $first = $node->get('first');

        if (($offset instanceof Token && count($rows) < ($first instanceof Token ? 2 : 1))
            || $rows !== [] && in_array('row', $rows, true) && !($first instanceof Token && end($rows) === 'row' && ($limits[0]->value ?? '') === '1' && !in_array('row', array_slice($rows, 0, -1), true))
            || ($first instanceof Token && strtolower($first->value) === 'next')) {
            $this->canonical($offset ?? $first, 'OFFSET n ROWS FETCH FIRST n ROWS ONLY');
        }
    }

    /**
     * @param list<array{AbstractType, ?string}>|null $items receives the select list instead of select() (INSERT … SELECT)
     * @param-out list<array{AbstractType, ?string}>|null $items
     * @param bool $unordered its ORDER BY and LIMIT are of the union it ends
     */
    private function select(Node $node, ?Scope $outer, ?array &$items = null, bool $unordered = false): SelectQuery
    {
        $this->paging($node);
        $on = $this->first($node, 'distinctOn', false);
        $query = $on === null ? $this->empty($node, $unordered) : new SelectQuery();
        $scope = new Scope($query, $outer);
        $exists = $node === $this->existsSelect;

        $this->sources($node, $scope, static fn (Source $s, ?BooleanType $on, JoinType $t) => $query->from($s, $on, $t));

        $list = [];

        // * and 1 in EXISTS (SELECT * …) say nothing: there is a row, or there is none
        foreach ($this->items($this->first($node, 'items', false), $scope, $exists, array_values(array_map(
            static fn (Join $j): Source => $j->source,
            array_filter($query->getJoins(), static fn (Join $j): bool => $j->type !== JoinType::Correlate),
        ))) as $item) {
            if (!$exists || !$item[0]->expression instanceof Literal) {
                $list[] = $item;
            }
        }

        if ($items !== null) {
            $items = $list;
        } else {
            $query->select($this->selected($list, $node));
        }

        // the names of the list, for GROUP BY, HAVING and ORDER BY
        foreach ($list as [$value, $alias]) {
            $scope->list[] = $value->expression;

            if ($alias !== null) {
                $scope->selected[strtolower($alias)] = $value->expression;
            }
        }

        if (($where = $this->first($node, 'where', false)) !== null) {
            $query->where($this->condition($where, $scope));
        }

        if (($group = $this->first($node, 'group', false)) !== null) {
            $values = fn (Node $n): array => array_map(fn (Node $e): AbstractType => AbstractType::of($this->byName($e, $scope, false)), $this->nodes($n));
            $mode = $this->nodes($group)[0];

            match (true) {
                $mode->name === 'rollup' && strtolower($this->token($mode, 'mode')->value) === 'cube' => $query->groupByCube(...$values($mode)),
                $mode->name === 'rollup' => $query->groupByRollup(...$values($mode)),
                $mode->name === 'sets' => $query->groupingSets(...array_map($values, $this->nodes($mode))),
                $group->get('withRollup') !== null => $query->groupByRollup(...$values($group)),
                default => $query->groupBy(...$values($group)),
            };
        }

        if (($having = $this->first($node, 'having', false)) !== null) {
            $scope->reading = true;
            $query->having($this->condition($having, $scope));
            $scope->reading = false;
        }

        if (!$unordered) {
            $this->orderBy($node, $query, $scope);
        }

        if (($lock = $this->first($node, 'lock', false)) !== null) {
            $this->lock($lock, $query, $scope);
        }

        if ($on !== null) {
            $by = array_map(fn (Node $e): AbstractType => AbstractType::of($this->byName($e, $scope, true)), $this->nodes($on));
            $of = $this->empty($node, $unordered);

            try {
                $result = $query->distinctOn($by !== [] ? $by : throw $this->error($on, 'DISTINCT ON names what one row is of.'), $of->limit, $of->offset);
                $query->unordered();

                return $result;
            } catch (\InvalidArgumentException $e) {
                throw $this->error($on, $e->getMessage());
            }
        }

        return $query;
    }

    /**
     * The columns of a list, * and u.* written out: value, its name, null for a computed one without.
     *
     * @param list<Source> $all what * alone is of: the sources of FROM and JOIN — the rows of CORRELATE are many to a row
     * @return list<array{AbstractType, ?string}>
     */
    private function items(?Node $items, Scope $scope, bool $exists, array $all): array
    {
        $result = [];

        foreach ($items === null ? [] : $this->nodes($items) as $item) {
            if ($item->name !== 'star') {
                $value = AbstractType::of($this->expr($this->nodes($item)[0], $scope));
                $result[] = [$value, $this->nameOf($item) ?? $this->writtenName($item) ?? ($value->expression instanceof Field ? $value->expression->name : null)];
                continue;
            }

            if ($exists) {
                continue;
            }

            $object = $item->get('object');
            $name = $this->nameOf($item);
            $of = $object instanceof Token ? $this->object($object) : ($name === null ? null : $this->sourceNamed($item, $name, $scope));

            if ($of !== null && !$of instanceof Source) {
                throw $this->error($item, 'x.* takes a source.');
            }

            if ($of === null && $all === []) {
                throw $this->error($item, 'SELECT * is of what FROM has, and there is no FROM.');
            }

            foreach ($of === null ? $all : [$of] as $source) {
                foreach ($this->allColumns($source, $item) as $column => $value) {
                    $result[] = [$value, (string) $column];
                }
            }
        }

        return $result;
    }

    /** @return array<string, AbstractType> */
    private function allColumns(Source $source, Node $at): array
    {
        try {
            $names = match (true) {
                $source instanceof Table, $source instanceof View => array_keys($source->all()),
                $source instanceof SelectQuery => array_keys($source->getSelect()),
                $source instanceof Recursive => array_keys($source->getDefinition()->query->getSelect()),
                $source instanceof Values => $source->columns,
                $source instanceof Union => array_keys($source->all()),
                $source instanceof Unnest => $source->names,
                default => [],
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->error($at, $e->getMessage());
        }

        if ($names === []) {
            throw $this->error($at, 'What * stands for is not known here: name the columns.');
        }

        $all = [];

        foreach ($names as $name) {
            $all[(string) $name] = AbstractType::of($this->property($source, (string) $name, $at));
        }

        return $all;
    }

    /**
     * @param list<array{AbstractType, ?string}> $list
     * @return array<string, AbstractType>
     */
    private function selected(array $list, Node $at): array
    {
        $select = [];

        foreach ($list as [$value, $name]) {
            $name ??= $at === $this->namelessSelect ? 'c' . (count($select) + 1) : throw $this->error($at, 'A computed column needs a name: write … AS name.');

            if (isset($select[$name])) {
                throw $this->error($at, sprintf('Two columns are named "%s", a row has one: write … AS another name.', $name));
            }

            $select[$name] = $value;
        }

        return $select;
    }

    /**
     * A value of GROUP BY or ORDER BY: a name of the select list is that column of it. ORDER BY name alone is always
     * the list's, as the standard says; elsewhere a name that is also a column of the source is not guessed.
     */
    private function byName(Node $node, Scope $scope, bool $order): Expression
    {
        $bare = $this->unwrap($node);
        $names = $bare->name === 'column' ? $this->tokens($bare, 'name') : [];
        $name = count($names) === 1 ? strtolower($this->unquote($names[0]->value)) : null;

        if ($order && $name !== null && isset($scope->selected[$name])) {
            return $scope->selected[$name];
        }

        // GROUP BY 1, ORDER BY 1: the first column of the list, as the standard had it and both databases read it
        if ($bare->name === 'number') {
            return $scope->list[(int) trim($bare->text) - 1]
                ?? throw $this->error($node, sprintf('The select list has no column number %s.', trim($bare->text)));
        }

        $scope->reading = true;

        try {
            return $this->expr($node, $scope);
        } finally {
            $scope->reading = false;
        }
    }

    private function lock(Node $node, SelectQuery $query, Scope $scope): void
    {
        $mode = (string) preg_replace('/\s+/', ' ', strtoupper($this->token($node, 'mode')->value));
        $wait = $node->get('wait');
        $of = [];

        foreach (($list = $this->first($node, 'of', false)) === null ? [] : $list->children as $target) {
            if (!$target instanceof Token) {
                continue;
            }

            if ($target->name === 'object') {
                $source = $this->object($target);
                $of[] = $source instanceof Source ? $source : throw $this->error($target, 'FOR … OF takes sources.');
                continue;
            }

            $found = $scope->find($this->unquote($target->value));
            $of[] = count($found) === 1 ? $found[0] : throw $this->error($target, sprintf('No source named "%s".', $target->value));
        }

        $query->lock(
            LockMode::from(trim($mode)),
            $wait instanceof Token ? LockWait::from((string) preg_replace('/\s+/', ' ', strtoupper(trim($wait->value)))) : LockWait::Wait,
            ...$of,
        );
    }

    // ------------------------------------------------------------ WITH

    private function pushWith(?Node $with): bool
    {
        if ($with === null) {
            return false;
        }

        $frame = [];

        foreach ($this->all($with, 'cte') as $cte) {
            $name = strtolower($this->unquote($this->tokens($cte, 'name')[0]->value));

            if (isset($frame[$name])) {
                throw $this->error($cte, sprintf('WITH names "%s" twice.', $name));
            }

            $frame[$name] = new CteEntry($cte, $with->get('recursive') !== null);
        }

        $this->ctes[] = $frame;

        return true;
    }

    private function popWith(bool $pushed): void
    {
        if ($pushed) {
            array_pop($this->ctes);
        }
    }

    /**
     * A WITH name read in FROM: the query the first time, its reuse() after — the same rows, as the
     * databases compute a WITH entry read twice (docs/syntax.md). Null when no WITH has the name.
     */
    private function cte(string $name, Node $at): SelectQuery|Recursive|null
    {
        $key = strtolower($name);

        for ($i = count($this->ctes) - 1; $i >= 0; --$i) {
            if (!isset($this->ctes[$i][$key])) {
                continue;
            }

            $entry = $this->ctes[$i][$key];

            if ($entry->self !== null) {
                return $entry->selfUses++ === 0 ? $entry->self : $entry->self->reuse();
            }

            if ($entry->building) {
                throw $this->error($at, sprintf('"%s" reads itself: write WITH RECURSIVE.', $name));
            }

            if ($entry->built === null) {
                $entry->building = true;
                $entry->built = $this->buildCte($entry, $key);
                $entry->building = false;
            }

            return $entry->uses++ === 0 ? $entry->built : $entry->built->reuse();
        }

        return null;
    }

    private function buildCte(CteEntry $entry, string $key): SelectQuery|Recursive
    {
        $cte = $entry->node;
        $columns = ($list = $this->first($cte, 'columns', false)) === null
            ? null
            : array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($list, 'name'));
        $body = $this->first($cte, 'query');
        $parts = [$this->nodes($body)[$this->first($body, 'with', false) === null ? 0 : 1], ...array_map(fn (Node $u): Node => $this->nodes($u)[0], $this->all($body, 'union'))];

        if ($entry->recursive && count($parts) === 2 && $parts[0]->name === 'select' && $parts[1]->name === 'select' && $this->mentions($parts[1], $key)) {
            $union = $this->all($body, 'union')[0];
            $op = ($token = $union->get('op')) instanceof Token ? strtoupper(trim($token->value)) : 'UNION';

            if ($op !== 'UNION') {
                throw $this->error($union, 'A recursive query is anchor UNION [ALL] step.');
            }

            $anchor = $this->named($parts[0], $columns);
            $names = array_map('strval', array_keys($anchor->getSelect()));
            $step = $parts[1];

            return Recursive::of(
                $anchor,
                function (Recursive $self) use ($entry, $step, $names): SelectQuery {
                    $entry->self = $self;

                    try {
                        return $this->named($step, $names);
                    } finally {
                        $entry->self = null;
                    }
                },
                $union->get('all') === null,
            );
        }

        if (count($parts) === 1 && $parts[0]->name === 'select' && $this->first($body, 'with', false) === null) {
            return $this->named($parts[0], $columns);
        }

        // A union in WITH: read through a query over it, so that it can be read again.
        $query = $this->asQuery($this->query($body, null));

        if ($columns === null) {
            return $query;
        }

        if (count($columns) !== count($query->getSelect())) {
            throw $this->error($cte, sprintf('%d column names for %d columns.', count($columns), count($query->getSelect())));
        }

        return $query->renamed($columns);
    }

    /** @param list<string>|null $names the columns, in the order of the select list; null — as written */
    private function named(Node $select, ?array $names): SelectQuery
    {
        if ($names === null) {
            return $this->select($select, null);
        }

        $items = [];
        $query = $this->select($select, null, $items);

        if (count($items ?? []) !== count($names)) {
            throw $this->error($select, sprintf('%d column names for %d columns.', count($names), count($items ?? [])));
        }

        $query->select(array_combine($names, array_map(static fn (array $item): AbstractType => $item[0], $items ?? [])));

        return $query;
    }

    /** The name is read somewhere in the node (a recursive step reads its own query). */
    private function mentions(Node $node, string $key): bool
    {
        foreach ($node->children as $child) {
            if ($child instanceof Token ? $child->name === 'name' && strtolower($this->unquote($child->value)) === $key : $this->mentions($child, $key)) {
                return true;
            }
        }

        return false;
    }

    /** The one SELECT of a query that is nothing more; null for WITH, a union, brackets. */
    private function simple(Node $query): ?Node
    {
        $nodes = $this->nodes($query);

        return $nodes[0]->name === 'select' && $this->all($query, 'union') === [] ? $nodes[0] : null;
    }

    private function insert(Node $node): InsertQuery
    {
        [$table] = $this->target($this->first($node, 'target'), new Scope());
        $columns = array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($node, 'name'));

        if (($values = $this->first($node, 'values', false)) !== null) {
            $rows = [];

            foreach ($this->nodes($values) as $row) {
                $cells = array_map(fn (Node $e): AbstractType => AbstractType::of($this->expr($e, new Scope())), $this->nodes($row));

                if (count($cells) !== count($columns)) {
                    throw $this->error($row, sprintf('%d columns, %d values.', count($columns), count($cells)));
                }

                $rows[] = $cells;
            }

            if (count($rows) === 1) {
                $insert = new InsertQuery($table);
                $expressions = $rows[0];
            } else {
                // several rows: an insert from Values, a PHP value where the cell is one
                $insert = new InsertQuery($table, new Values(...array_map(
                    static fn (array $cells): array => array_combine($columns, array_map(
                        static fn (AbstractType $cell): mixed => $cell->expression instanceof Literal && !$cell->expression->secret
                            && ($cell->expression->value === null || $cell->expression->type === SqlType::ofValue($cell->expression->value))
                            ? $cell->expression->value
                            : $cell,
                        $cells,
                    )),
                    $rows,
                )));
                $expressions = [];
            }
        } else {
            $queryNode = $this->first($node, 'query');
            $source = $this->simple($queryNode);

            if ($source !== null) {
                $items = [];
                $source = $this->select($source, null, $items);
                $expressions = array_map(static fn (array $item): AbstractType => $item[0], $items ?? []);
            } else {
                $read = $this->asQuery($this->query($queryNode, null));
                $expressions = array_values($read->getSelect());
                $source = (new SelectQuery())->from($read);
            }

            if (count($columns) !== count($expressions)) {
                throw $this->error($node, sprintf('%d columns, %d values.', count($columns), count($expressions)));
            }

            // INSERT INTO t (cols) SELECT …: the select is the body, its columns named after the target's.
            $source->select(array_combine($columns, $expressions));
            $insert = new InsertQuery($table, $source);
        }

        if ($insert->source === null) {
            if (count($columns) !== count($expressions)) {
                throw $this->error($node, sprintf('%d columns, %d values.', count($columns), count($expressions)));
            }

            $insert->set(array_combine($columns, $expressions));
        }
        $scope = new Scope();
        $scope->add($table, $this->aliasOf($this->first($node, 'target')) ?? $table->getName());
        $this->conflict($node, $insert, $scope);
        $this->returning($node, $scope, $insert->returning(...));

        return $insert;
    }

    /** ON CONFLICT [(key)] DO NOTHING | DO UPDATE SET … [WHERE …]; excluded.col is the row not inserted. */
    private function conflict(Node $node, InsertQuery $insert, Scope $scope): void
    {
        $conflict = $this->first($node, 'conflict', false);

        if ($conflict === null) {
            return;
        }

        $key = ($list = $this->first($conflict, 'key', false)) === null
            ? []
            : array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($list, 'name'));
        $update = $this->first($conflict, 'doUpdate', false);

        if ($update === null) {
            $insert->onConflictDoNothing(...$key);

            return;
        }

        if ($key === []) {
            throw $this->error($conflict, 'DO UPDATE needs the key: ON CONFLICT (column, …).');
        }

        $this->conflicting = $insert;

        try {
            $set = [];

            foreach ($this->all($update, 'assign') as $assign) {
                [$column, $value] = $this->nodes($assign);
                $names = $this->tokens($column, 'name');
                $set[$this->unquote($names[count($names) - 1]->value)] = AbstractType::of($this->expr($value, $scope));
            }

            $where = $this->first($update, 'where', false);
            $insert->onConflictUpdate($key, $set, $where === null ? null : $this->condition($where, $scope));
        } finally {
            $this->conflicting = null;
        }
    }

    private function modifying(Node $node): ModifyingQuery
    {
        $scope = new Scope();
        [$table] = $this->target($this->first($node, 'target'), $scope);
        $statement = $node->name === 'update' ? new UpdateQuery($table) : new DeleteQuery($table);
        $add = static fn (Source $s, ?BooleanType $on, JoinType $t) => $statement->from($s, $on, $t);

        foreach ($this->all($node, 'join') as $join) {
            $this->join($join, $scope, $add);
        }

        if (($using = $this->first($node, 'using', false)) !== null) {
            $this->sources($using, $scope, $add);
        }

        if ($statement instanceof UpdateQuery) {
            $set = [];

            foreach ($this->all($node, 'assign') as $assign) {
                [$name, $value] = $this->assignment($assign, $scope, $table);
                $set[$name] = $value;
            }

            $statement->set($set);
        }

        if (($where = $this->first($node, 'where', false)) !== null) {
            $statement->where($this->condition($where, $scope));
        }

        $this->returning($node, $scope, $statement->returning(...));

        return $statement;
    }

    /**
     * column = x, or column[i] = x: the array with that element set.
     *
     * @return array{string, AbstractType}
     */
    private function assignment(Node $assign, Scope $scope, Table $table): array
    {
        $parts = $this->nodes($assign);
        $names = $this->tokens($parts[0], 'name');
        $name = $this->unquote($names[count($names) - 1]->value);
        $value = AbstractType::of($this->expr($parts[count($parts) - 1], $scope));

        if ($parts[1]->name !== 'subscript') {
            return [$name, $value];
        }

        $array = $this->array($assign, $this->property($table, $name, $assign));

        return [$name, $array->with(new NumericType($this->expr($this->nodes($parts[1])[0], $scope)), $value)];
    }

    /** @return array{Table, ?string} */
    private function target(Node $node, Scope $scope): array
    {
        $first = $node->children[0];
        $table = $first instanceof Token && $first->name === 'object' ? $this->object($first) : null;
        $table ??= $first instanceof Token ? new Table($this->unquote($first->value)) : null;

        if (!$table instanceof Table) {
            throw $this->error($node, 'The target must be a table.');
        }

        $alias = $this->aliasOf($node);
        $scope->add($table, $alias ?? $table->getName());

        return [$table, $alias];
    }

    /** @param callable(array<string, AbstractType>): mixed $returning */
    private function returning(Node $node, Scope $scope, callable $returning): void
    {
        $list = $this->first($node, 'returning', false);

        if ($list === null) {
            return;
        }

        $returning($this->selected($this->items($this->first($list, 'items'), $scope, false, $scope->sources), $node));
    }

    // ------------------------------------------------------------ sources

    /** @param callable(Source, ?BooleanType, JoinType): mixed $add */
    private function sources(Node $node, Scope $scope, callable $add): void
    {
        $first = $this->first($node, 'source', false);

        if ($first === null) {
            return;
        }

        $add($this->source($first, $scope), null, JoinType::Inner);

        foreach ($this->all($node, 'join') as $join) {
            $this->join($join, $scope, $add);
        }
    }

    /** @param callable(Source, ?BooleanType, JoinType): mixed $add */
    private function join(Node $node, Scope $scope, callable $add): void
    {
        $type = $node->get('type');
        $joinType = match ($type instanceof Token ? strtolower($type->value) : 'inner') {
            'inner', 'cross' => JoinType::Inner,
            'left' => JoinType::Left,
            'right' => JoinType::Right,
            'full' => JoinType::Full,
            'correlate' => JoinType::Correlate,
            default => throw $this->error($node, 'Unknown join.'),
        };
        $source = $this->source($this->first($node, 'source'), $scope);
        $on = $this->first($node, 'on', false);

        if (($word = $node->get('correlateJoin')) instanceof Token) {
            $this->canonical($word, 'CORRELATE x ON …');
        }

        // the rows of each row: what o.count() counts and EXISTS o asks of
        if ($joinType === JoinType::Correlate && !$source instanceof SelectQuery) {
            $rows = (new SelectQuery())->from($source);
            $scope->correlated($source, $rows);
            $add($rows, $on === null ? null : $this->condition($on, $scope), $joinType);

            return;
        }

        // CORRELATE (FROM orders o WHERE …): o.count() is of these rows
        if ($joinType === JoinType::Correlate && $source->getOrigin() === null && count($source->getJoins()) === 1
            && !$source->getJoins()[0]->source instanceof SelectQuery && !Walk::aggregates($source)) {
            $scope->correlated($source->getJoins()[0]->source, $source);
        }

        $add($source, $on === null ? null : $this->condition($on, $scope), $joinType);
    }

    private function source(Node $node, Scope $scope): Source
    {
        $first = $node->children[0];
        $alias = $this->aliasOf($node);

        if ($first instanceof Node && $first->name === 'unnest') {
            $source = $this->unnest($first, $scope);
            $alias = $this->unquote($this->token($this->first($first, 'unnestAlias'), 'name')->value);
        } elseif ($first instanceof Node) {
            $source = $this->query($this->first($first, 'query'), $scope);
        } elseif ($first->name === 'object') {
            $source = $this->object($first);

            if (!$source instanceof Source) {
                throw $this->error($node, 'This object is not a source: a table, a query, a union or Values.');
            }
        } else {
            $name = $this->unquote($first->value);
            $source = $this->cte($name, $node) ?? new Table($name);
            $alias ??= $name;
        }

        if (!$scope->add($source, $alias)) {
            throw $this->error($node, sprintf('Two sources named "%s" in one query: give one of them another name with AS.', $alias));
        }

        return $source;
    }

    /**
     * UNNEST(a, b) [WITH ORDINALITY] AS u(x, y[, n]): the arrays read in this scope, before the UNNEST;
     * without names the columns are value, value2… and ordinality; without WITH ORDINALITY, no number.
     */
    private function unnest(Node $node, Scope $scope): Unnest
    {
        $values = array_map(
            fn (Node $e): Expression => $this->expr($e, $scope),
            array_values(array_filter($this->nodes($node), static fn (Node $n): bool => !in_array($n->name, ['columns', 'unnestAlias'], true))),
        );

        // UNNEST(m) of a multirange: its ranges (docs/ranges.md)
        if (count($values) === 1 && $values[0]->sqlType() === SqlType::MultiRange) {
            $arrays = [$values[0]];
            $unnest = Unnest::ranges(new MultiRangeType($values[0]));
        } else {
            $arrays = array_map(fn (Expression $e): ArrayType => $this->array($node, $e), $values);
            $unnest = Unnest::of(...$arrays);
        }
        $columns = $node->get('columns');

        if (!$columns instanceof Node) {
            return $unnest;
        }

        $names = array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($columns, 'name'));
        $ordinality = $node->get('ordinality') !== null;

        if (count($names) !== count($arrays) + ($ordinality ? 1 : 0)) {
            throw $this->error($columns, sprintf('UNNEST of %d arrays%s names %d columns.', count($arrays), $ordinality ? ' WITH ORDINALITY' : '', count($arrays) + ($ordinality ? 1 : 0)));
        }

        try {
            return $unnest->named($ordinality ? $names : [...$names, 'ordinality']);
        } catch (\InvalidArgumentException $e) {
            throw $this->error($columns, $e->getMessage());
        }
    }

    // ------------------------------------------------------------ expressions

    public function condition(Node $node, Scope $scope): BooleanType
    {
        return new BooleanType($this->expr($this->nodes($node)[0], $scope));
    }

    public function expr(Node $node, Scope $scope): Expression
    {
        $parts = $this->nodes($node);

        return match ($node->name) {
            'or' => count($parts) === 1 ? $this->expr($parts[0], $scope) : new AnyOf(...$this->each($parts, $scope)),
            'and' => count($parts) === 1 ? $this->expr($parts[0], $scope) : new AllOf(...$this->each($parts, $scope)),
            'not' => count($this->tokens($node, 'negate')) % 2 === 1 ? new Not($this->expr($parts[0], $scope)) : $this->expr($parts[0], $scope),
            'compare' => $this->compare($node, $scope),
            'access' => $this->access($node, $scope),
            'sum', 'product' => $this->arithmetic($node, $scope),
            'jsonValue' => $this->jsonValue($node, $scope),
            'jsonQuery' => $this->jsonQuery($node, $scope),
            'trimFrom' => $this->trimFrom($node, $scope),
            'regexFunction' => $this->regexFunction($node, $scope),
            'jsonExists' => $this->jsonExists($node, $scope),
            'jsonRefused' => throw $this->error($node, match (strtolower($this->token($node, 'function')->value)) {
                'json_contains' => "JSON_CONTAINS is MySQL's: compare as JSON, x -> 'tags' = CAST('[1, 2]' AS jsonb).",
                default => "JSON_VALUE(json, '\$.a.b' RETURNING type ERROR ON ERROR) reads a scalar, json -> 'a' -> 'b' a part of JSON.",
            }),
            'unary' => $this->unary($node, $parts, $scope),
            'paren' => $this->expr($parts[0], $scope),
            'row' => throw $this->error($node, '(a, b) is compared: =, <>, <, <=, >, >=, IN. It is no value by itself.'),
            'exists' => $this->exists($node, $scope),
            'rowsCall' => $this->rowsCall($node, $scope),
            'window' => $this->window($node, $scope),
            'call' => $this->call($node, $scope),
            'cast' => $this->cast($node, $scope),
            'position' => new Call(Func::Position, SqlType::Integer, null, ...$this->each($parts, $scope)),
            'substringFrom' => new Call(Func::Substring, SqlType::String, null, ...$this->each($parts, $scope)),
            'timestampdiff' => $this->native ? $this->diff($node, strtolower($this->token($node, 'unit')->value), $this->expr($parts[1], $scope), $this->expr($parts[0], $scope))
                : throw $this->error($node, "Write date_diff('unit', from, to) (one spelling per operation: docs/syntax.md, C5)."),
            'quantified' => throw $this->error($node, sprintf(
                '%s (…) is not supported: write (SELECT …).every(x < col) or .some(x = col) — there NULL means no, not unknown.',
                strtoupper($this->token($node, 'quantifier')->value),
            )),
            'subqueryCall' => $this->subqueryCall($node, $scope),
            'subqueryValue' => $this->subqueryValue($node, $scope),
            'default' => new \EugeneErg\Preparer\Expression\DefaultValue(),
            'interval' => $this->intervalValue($node, $scope)->expression,
            'array' => $this->arrayValue($node, $scope),
            'arrayQuery' => $this->arrayQuery($node, $scope),
            'case' => $this->caseWhen($node, $scope),
            'function' => $this->function($node, $scope),
            'extract' => strtolower($this->token($node, 'part')->value) === 'isodow'
                ? new Call(Func::DayOfWeek, SqlType::Integer, null, $this->expr($parts[0], $scope))
                : new Extract(DatePart::from(strtoupper($this->token($node, 'part')->value)), $this->expr($parts[0], $scope)),
            'reference' => $this->reference($node, $scope),
            'column' => $this->column($node, $scope),
            'param' => $this->param($node),
            'number' => new Literal(str_contains($node->text, '.') ? (float) trim($node->text) : (int) trim($node->text)),
            'string' => new Literal(str_replace("''", "'", $this->token($node, 'string')->groups['value'] ?? '')),
            'constant' => match (strtolower(trim($node->text))) {
                'true' => new Literal(true),
                'false' => new Literal(false),
                default => new Literal(null),
            },
            default => throw $this->error($node, 'Unexpected ' . $node->name . '.'),
        };
    }

    /**
     * @param list<Node> $nodes
     * @return list<Expression>
     */
    private function each(array $nodes, Scope $scope): array
    {
        return array_map(fn (Node $n): Expression => $this->expr($n, $scope), $nodes);
    }

    private function compare(Node $node, Scope $scope): Expression
    {
        $parts = $this->nodes($node);
        $row = $this->unwrap($parts[0]);

        if ($row->name === 'row' && count($node->children) > 1) {
            return $this->compareRow($node, $row, $scope);
        }

        $left = $this->expr($parts[0], $scope);

        if ($node->get('isNull') !== null) {
            return $node->get('isNot') !== null ? new Not(new IsNull($left)) : new IsNull($left);
        }

        if ($node->get('isDistinct') !== null) {
            $same = AbstractType::of($left)->same(AbstractType::of($this->expr($parts[1], $scope)))->expression;

            return $node->get('isNot') !== null ? $same : new Not($same);
        }

        if ($node->get('isJson') !== null) {
            $shape = $node->get('shape');
            $isJson = new Call(Func::IsJson, SqlType::Boolean, strtolower($shape instanceof Token ? $shape->value : 'value'), $left);

            return $node->get('isNot') !== null ? new Not($isJson) : $isJson;
        }

        foreach (['in', 'like', 'ilike', 'regexp', 'likeRegex', 'between'] as $name) {
            $predicate = $this->first($node, $name, false);

            if ($predicate !== null) {
                $result = $this->predicate($predicate, $left, $scope);

                return $node->get('notOp') !== null ? new Not($result) : $result;
            }
        }

        $op = $node->get('op');

        if (!$op instanceof Token) {
            return $left;
        }

        $list = $this->arrayOf($parts[1]);

        if ($list !== null) {
            // x = ANY (ARRAY[…]) is IN, x <> ALL (ARRAY[…]) NOT IN: how PostgreSQL writes them back
            $this->canonical($node, 'x IN (…)');
            $quantifier = strtolower($this->token($this->unwrap($parts[1]), 'quantifier')->value);

            return match (true) {
                $op->value === '=' && $quantifier !== 'all' => new In($left, ...$this->each($list, $scope)),
                in_array($op->value, ['<>', '!='], true) && $quantifier === 'all' => new Not(new In($left, ...$this->each($list, $scope))),
                default => throw $this->error($node, 'ANY / ALL of a list: only = ANY (IN) and <> ALL (NOT IN).'),
            };
        }

        $quantified = $this->unwrap($parts[1]);

        // x = ANY (a), x <> ALL (a): whether an array has x, as IN
        if ($quantified->name === 'quantified' && ($inner = $this->nodes($quantified)[0] ?? null) !== null && $inner->name !== 'query') {
            $quantifier = strtolower($this->token($quantified, 'quantifier')->value);
            $has = $this->array($quantified, $this->expr($inner, $scope))->has(AbstractType::of($left));

            return match (true) {
                $op->value === '=' && $quantifier !== 'all' => $has->expression,
                in_array($op->value, ['<>', '!='], true) && $quantifier === 'all' => new Not($has->expression),
                default => throw $this->error($node, 'ANY / ALL of an array: = ANY (a) and <> ALL (a).'),
            };
        }

        return $this->comparison($node, $op->value, $left, $this->expr($parts[1], $scope));
    }

    /** @return list<Expression> the values of (a, b), as many as asked */
    private function rowValues(Node $node, Scope $scope, ?int $count = null): array
    {
        $row = $this->unwrap($node);

        if ($row->name !== 'row' || $count !== null && count($this->nodes($row)) !== $count) {
            throw $this->error($node, sprintf('(a, b) is compared with as many values in brackets: %s here.', $count ?? 'two or more'));
        }

        if (($word = $row->get('rowWord')) instanceof Token) {
            $this->canonical($word, '(a, b)');
        }

        return $this->each($this->nodes($row), $scope);
    }

    /** (a, b) = (x, y), (a, b) > (x, y), (a, b) IN ((x, y), …), (a, b) IN (SELECT x, y …): docs/syntax.md */
    private function compareRow(Node $node, Node $row, Scope $scope): Expression
    {
        $left = $this->rowValues($row, $scope);
        $op = $node->get('op');
        $in = $this->first($node, 'in', false);

        if ($node->get('isDistinct') !== null) {
            $same = new AllOf(...array_map(
                static fn (Expression $a, Expression $b): Expression => AbstractType::of($a)->same(AbstractType::of($b))->expression,
                $left,
                $this->rowValues($this->nodes($node)[1], $scope, count($left)),
            ));

            return $node->get('isNot') !== null ? $same : new Not($same);
        }

        $pairs = fn (Node $other, string $by): array => array_map(
            fn (Expression $a, Expression $b): Expression => $this->comparison($node, $by, $a, $b),
            $left,
            $this->rowValues($other, $scope, count($left)),
        );

        if ($in !== null) {
            $query = $in->get('object') instanceof Token || $this->first($in, 'query', false) !== null;
            $rows = $query ? [] : array_map(static fn (Node $other): Expression => new AllOf(...$pairs($other, '=')), $this->nodes($in));
            $result = match (true) {
                $query => $this->in($in, new RowValue(...$left), $scope),
                count($rows) === 1 => $rows[0],
                default => new AnyOf(...$rows),
            };

            return $node->get('notOp') !== null ? new Not($result) : $result;
        }

        $by = $op instanceof Token ? $op->value : '';

        if ($by === '!=') {
            $this->canonical($op, '<>');
        }

        $other = $this->nodes($node)[1] ?? $node;

        try {
            return match ($by) {
                '=' => new AllOf(...$pairs($other, $by)),
                '<>', '!=' => new AnyOf(...$pairs($other, $by)),
                '<', '<=', '>', '>=' => RowOrder::of(...$pairs($other, $by)),
                default => throw $this->error($node, '(a, b) has =, <>, <, <=, >, >= and IN.'),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    private function comparison(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        // to_tsvector('simple', text) @@ websearch_to_tsquery('simple', '…'): full-text search (docs/search.md)
        if ($op === '@@') {
            if ($left instanceof \EugeneErg\Preparer\Expression\Function\TextVector && $right instanceof \EugeneErg\Preparer\Expression\Function\TextQuery
                && $left->language !== $right->search->language) {
                throw $this->error($node, sprintf("@@ of text in '%s' and a search in '%s': one configuration on both sides (docs/search.md).", $left->language, $right->search->language));
            }

            return $left instanceof \EugeneErg\Preparer\Expression\Function\TextVector && $right instanceof \EugeneErg\Preparer\Expression\Function\TextQuery
                ? new \EugeneErg\Preparer\Expression\Function\TextMatch($right->search, ...$left->arguments->toArray())
                : throw $this->error($node, "@@ is full-text search: to_tsvector('simple', text) @@ websearch_to_tsquery('simple', '…') (docs/search.md).");
        }

        if (in_array($op, ['=', '<>'], true) && $left->sqlType()->isFigure() && $right->sqlType()->isFigure()) {
            GeometryType::comparable($left, $right);
        }

        // figures: a point of a plane meets another as such, any other as a figure of the standard (docs/geometry.md)
        if (in_array($op, ['=', '<>'], true) && in_array(SqlType::Point, [$left->sqlType(), $right->sqlType()], true)) {
            [$left, $right] = GeometryType::unify($left, $right);
        }

        // a figure of a plane meets one of its type by = as such, any other figure as a figure of the standard
        if (in_array($op, ['=', '<>'], true) && $left->sqlType() !== $right->sqlType()
            && $left->sqlType()->isFigure() && $right->sqlType()->isFigure() && ($left->sqlType()->isPlaneFigure() || $right->sqlType()->isPlaneFigure())) {
            [$left, $right] = [GeometryType::asFigure($left), GeometryType::asFigure($right)];
        }

        // an address: << <<= >> >>= && and =, <>; text on the other side is an address (docs/inet.md)
        if ($left->sqlType() === SqlType::Inet || $right->sqlType() === SqlType::Inet) {
            return $this->inetCompare($node, $op, $left, $right);
        }

        // a multirange: @> an element, a range or a multirange; <@, && of either; = and <> (docs/ranges.md)
        if ($left->sqlType() === SqlType::MultiRange || $right->sqlType() === SqlType::MultiRange) {
            return $this->multirangeCompare($node, $op, $left, $right);
        }

        // a range: @> an element or a range, <@ a range, && a range (docs/ranges.md)
        if ($left->sqlType() === SqlType::Range || ($op === '<@' && $right->sqlType() === SqlType::Range)) {
            $range = new RangeType($left);

            if (!in_array($op, ['@>', '<@'], true) && $right->sqlType() !== SqlType::Range) {
                throw $this->error($node, $op . ' takes ranges on both sides (docs/ranges.md).');
            }

            return match ($op) {
                '@>' => $range->contains(AbstractType::of($right))->expression,
                '<@' => $left->sqlType() === SqlType::Range ? $range->within(new RangeType($right))->expression : (new RangeType($right))->contains(AbstractType::of($left))->expression,
                '&&' => $range->overlaps(new RangeType($right))->expression,
                '<<' => $range->before(new RangeType($right))->expression,
                '>>' => $range->after(new RangeType($right))->expression,
                '-|-' => $range->adjacent(new RangeType($right))->expression,
                '&<' => $range->endsNotAfter(new RangeType($right))->expression,
                '&>' => $range->startsNotBefore(new RangeType($right))->expression,
                '=', '<>', '!=' => $op === '=' ? $range->equals(AbstractType::of($right))->expression : new Not($range->equals(AbstractType::of($right))->expression),
                default => throw $this->error($node, "A range has @>, <@, &&, <<, >>, -|-, &<, &>, = and <>: '" . $op . "' is not one (docs/ranges.md)."),
            };
        }

        if ($op === '<@') {
            throw $this->error($node, '<@ is of ranges: a <@ b of arrays is b @> a.');
        }

        if (in_array($op, ['<<', '>>', '-|-', '&<', '&>'], true)) {
            throw $this->error($node, $op . ' is of ranges (docs/ranges.md); a shift of bits is not written here.');
        }

        if (in_array($op, ['@>', '&&'], true)) {
            $array = $this->array($node, $left);
            $other = $this->array($node, $right);

            return ($op === '@>' ? $array->contains($other) : $array->overlaps($other))->expression;
        }

        if ($left->sqlType() === SqlType::Array && in_array($op, ['=', '<>', '!='], true)) {
            $equals = $this->array($node, $left)->equals(AbstractType::of($right));

            return $op === '=' ? $equals->expression : new Not($equals->expression);
        }

        if ($left->sqlType() === SqlType::Array && in_array($op, ['<', '<=', '>', '>='], true)) {
            $array = $this->array($node, $left);
            $other = $this->array($node, $right);

            try {
                return (match ($op) {
                    '<' => $array->less($other),
                    '<=' => $array->lessOrEquals($other),
                    '>' => $array->greater($other),
                    default => $array->greaterOrEquals($other),
                })->expression;
            } catch (\InvalidArgumentException $e) {
                throw $this->error($node, $e->getMessage());
            }
        }

        if ($op === '!=') {
            $this->canonical($node, '<>');
        }

        if ($op === '<=>') {
            throw $this->error($node, 'Write a IS NOT DISTINCT FROM b (one spelling per operation: docs/syntax.md, C5).');
        }

        if (str_contains($op, '~')) {
            $this->canonical($node, "x LIKE_REGEX 'pattern' [FLAG 'i'], or NOT (…)");
        }

        $mixed = $this->mixedComparison($op, $left, $right);

        if ($mixed !== null) {
            return $mixed;
        }

        return match ($op) {
            '~', '~*' => new Call(Func::RegexMatch, SqlType::Boolean, $op === '~' ? 'c' : 'i', $left, $right),
            '!~', '!~*' => new Not(new Call(Func::RegexMatch, SqlType::Boolean, $op === '!~' ? 'c' : 'i', $left, $right)),
            '=' => new Equals($left, $right),
            '<>', '!=' => new NotEquals($left, $right),
            '<' => new Less($left, $right),
            '<=' => new LessOrEquals($left, $right),
            '>' => new Greater($left, $right),
            default => new GreaterOrEquals($left, $right),
        };
    }

    /**
     * A comparison where months meet time (docs/intervals.md): equal by parts; greater or less when so after any
     * date, NULL when it depends on the date. Null when not such a comparison.
     */
    private function mixedComparison(string $op, Expression $left, Expression $right): ?Expression
    {
        $a = AbstractType::of($left);
        $b = AbstractType::of($right);

        if (!self::isInterval($a) || !self::isInterval($b) || ($a::class === $b::class && !$a instanceof IntervalType)) {
            return null;
        }

        $a = $a instanceof IntervalType ? $a : new IntervalType(IntervalType::code($a));

        return (match ($op) {
            '=' => $a->equals($b),
            '<>', '!=' => $a->notEquals($b),
            '<' => $a->less($b),
            '<=' => $a->lessOrEquals($b),
            '>' => $a->greater($b),
            '>=' => $a->greaterOrEquals($b),
            default => null,
        })?->expression;
    }

    private function predicate(Node $node, Expression $left, Scope $scope): Expression
    {
        $operands = $this->nodes($node);

        return match ($node->name) {
            'like' => $this->like($node, $left, $scope),
            'ilike' => new Call(Func::Ilike, SqlType::Boolean, null, $left, $this->expr($operands[0], $scope)),
            'regexp' => $this->native ? new Call(Func::RegexMatch, SqlType::Boolean, 'c', $left, $this->expr($operands[0], $scope))
                : throw $this->error($node, "Write x LIKE_REGEX 'pattern' (one spelling per operation: docs/syntax.md, C5)."),
            'likeRegex' => new Call(
                Func::RegexMatch,
                SqlType::Boolean,
                $this->caseFlag($node, ($flag = $this->first($node, 'flag', false)) === null ? null : $this->expr($this->nodes($flag)[0], $scope)),
                $left,
                $this->expr($operands[0], $scope),
            ),
            'between' => new Between($left, $this->expr($operands[0], $scope), $this->expr($operands[1], $scope)),
            default => $this->in($node, $left, $scope),
        };
    }

    private function like(Node $node, Expression $left, Scope $scope): Expression
    {
        $parts = $this->nodes($node);
        $escape = isset($parts[1]) ? $this->expr($parts[1], $scope) : null;

        if ($escape instanceof Literal && mb_strlen((string) $escape->value, 'UTF-8') !== 1) {
            throw $this->error($node, 'ESCAPE is one character.');
        }

        return new Like($left, $this->expr($parts[0], $scope), ...($escape === null ? [] : [$escape]));
    }

    private function in(Node $node, Expression $left, Scope $scope): Expression
    {
        $object = $node->get('object');

        if ($object instanceof Token) {
            $query = $this->object($object);

            return $query instanceof SelectQuery ? new InQuery($left, $query) : throw $this->error($node, 'IN takes a query or a list.');
        }

        $query = $this->first($node, 'query', false);

        if ($query !== null) {
            $this->namelessSelect = $this->nodes($query)[0];

            return new InQuery($left, $this->asQuery($this->query($query, $scope)));
        }

        // x IN o.user_id: some of the rows has it. Written by us, so NULL is no trap of NOT IN: it is no match
        if (($rows = $this->first($node, 'inRows', false)) !== null) {
            $column = $this->first($rows, 'column');
            $names = $this->tokens($column, 'name');
            $source = count($names) === 2 ? $this->sourceNamed($column, $this->unquote($names[0]->value), $scope) : null;
            $of = $source === null ? null : $scope->rowsOf($source);

            return $of !== null
                ? $of->some(new BooleanType(new Equals($this->expr($column, $scope), $left)))->expression
                : throw $this->error($node, 'IN takes a list, a query in brackets, or a column of a source attached by CORRELATE.');
        }

        return new In($left, ...$this->each($this->nodes($node), $scope));
    }

    private function caseWhen(Node $node, Scope $scope): Expression
    {
        $subject = $this->first($node, 'subject', false);
        $subjectValue = $subject === null ? null : $this->expr($this->nodes($subject)[0], $scope);
        $arguments = [];

        foreach ($this->all($node, 'when') as $when) {
            [$condition, $then] = $this->nodes($when);
            $value = $this->expr($condition, $scope);
            // CASE x WHEN v THEN … is CASE WHEN x = v THEN …
            $arguments[] = $subjectValue === null ? $value : new Equals($subjectValue, $value);
            $arguments[] = $this->expr($then, $scope);
        }

        $else = $this->first($node, 'else', false);

        if ($else !== null) {
            $arguments[] = $this->expr($this->nodes($else)[0], $scope);
        }

        return new CaseWhen(...$arguments);
    }

    private function function(Node $node, Scope $scope): Expression
    {
        $token = $this->token($node, 'function');
        $name = strtolower($token->value);
        $standard = [
            'ceiling' => 'CEIL(x)', 'pow' => 'POWER(x, y)', 'substr' => 'SUBSTRING(x FROM a FOR b)', 'substring' => 'SUBSTRING(x FROM a FOR b)',
            'length' => 'CHAR_LENGTH(x)', 'ltrim' => 'TRIM(LEADING FROM x)', 'rtrim' => 'TRIM(TRAILING FROM x)', 'now' => 'CURRENT_TIMESTAMP',
            'rand' => 'random()', 'datediff' => "date_diff('day', from, to)", 'regexp_like' => "x LIKE_REGEX 'pattern' [FLAG 'i']",
            'regexp_substr' => "SUBSTRING_REGEX('pattern' IN x)", 'regexp_replace' => "TRANSLATE_REGEX('pattern' IN x WITH 'replacement')",
            'json_typeof' => 'jsonb_typeof(x)',
        ][$name] ?? null;

        // PostgreSQL's array functions: other meanings (array_length of {} is NULL) or other spellings
        $arrays = ['array_length' => 'CARDINALITY(a)', 'array_upper' => 'CARDINALITY(a)', 'array_lower' => 'a[1] (arrays count from 1)',
            'array_ndims' => 'an array of arrays (docs/arrays.md)', 'array_append' => 'a || ARRAY[x]', 'array_prepend' => 'ARRAY[x] || a',
            'array_cat' => 'a || b', 'array_position' => 'x = ANY (a)'][$name] ?? null;

        if ($arrays !== null) {
            throw $this->error($node, "Write $arrays (one spelling per operation: docs/syntax.md, C5).");
        }

        if ($standard !== null) {
            $this->canonical($token, $standard);
        }

        if (in_array($name, ['current_date', 'current_timestamp'], true) && str_contains($node->text, '(')) {
            $this->canonical($token, strtoupper($name));
        }

        $name = ['ceiling' => 'ceil', 'pow' => 'power', 'substr' => 'substring'][$name] ?? $name;
        $arguments = $this->each($this->nodes($node), $scope);
        $arity = [
            'coalesce' => [1, null], 'concat' => [1, null], 'greatest' => [1, null], 'least' => [1, null],
            'lower' => [1, 1], 'upper' => [1, 1], 'length' => [1, 1], 'char_length' => [1, 1], 'now' => [0, 0], 'current_timestamp' => [0, 0],
            'current_date' => [0, 0], 'random' => [0, 0], 'rand' => [0, 0], 'round' => [1, 2], 'abs' => [1, 1], 'floor' => [1, 1], 'ceil' => [1, 1],
            'mod' => [2, 2], 'power' => [2, 2], 'sqrt' => [1, 1], 'sign' => [1, 1], 'substring' => [2, 3], 'trim' => [1, 1], 'ltrim' => [1, 1],
            'rtrim' => [1, 1], 'replace' => [3, 3], 'left' => [2, 2], 'right' => [2, 2], 'lpad' => [3, 3], 'rpad' => [3, 3], 'reverse' => [1, 1],
            'nullif' => [2, 2], 'grouping' => [1, 1], 'date_trunc' => [2, 2], 'datediff' => [2, 2],
            'regexp_like' => [2, 3], 'regexp_substr' => [2, 3], 'regexp_replace' => [3, 4], 'jsonb_typeof' => [1, 1], 'json_typeof' => [1, 1], 'date_diff' => [3, 3], 'date_interval' => [2, 2],
            'cardinality' => [1, 1], 'array_max_cardinality' => [1, 1], 'trim_array' => [2, 2],
            'int4range' => [2, 3], 'int8range' => [2, 3], 'numrange' => [2, 3], 'daterange' => [2, 3], 'tsrange' => [2, 3], 'tstzrange' => [2, 3],
            'int4multirange' => [0, null], 'int8multirange' => [0, null], 'nummultirange' => [0, null], 'datemultirange' => [0, null], 'tsmultirange' => [0, null],
            'tstzmultirange' => [0, null], 'multirange' => [1, 1], 'range_merge' => [1, 1], 'host' => [1, 1], 'masklen' => [1, 1], 'family' => [1, 1],
            'network' => [1, 1], 'broadcast' => [1, 1], 'netmask' => [1, 1], 'hostmask' => [1, 1], 'set_masklen' => [2, 2],
            'isempty' => [1, 1], 'lower_inc' => [1, 1], 'upper_inc' => [1, 1], 'lower_inf' => [1, 1], 'upper_inf' => [1, 1],
            'to_tsvector' => [1, null], 'websearch_to_tsquery' => [1, 2], 'ts_rank' => [2, 2], 'occurrences' => [2, 2],
            'st_geomfromtext' => [1, 2], 'st_distance' => [2, 2], 'st_distancesphere' => [2, 2], 'st_area' => [1, 1], 'st_length' => [1, 1],
            'st_contains' => [2, 2], 'st_within' => [2, 2], 'st_intersects' => [2, 2], 'st_dwithin' => [3, 3], 'st_x' => [1, 1], 'st_y' => [1, 1], 'st_srid' => [1, 1], 'st_z' => [1, 1], 'st_m' => [1, 1], 'st_3ddistance' => [2, 2], 'center' => [1, 1], 'radius' => [1, 1],
        ][$name];

        if (count($arguments) < $arity[0] || ($arity[1] !== null && count($arguments) > $arity[1])) {
            throw $this->error($node, sprintf(
                '%s takes %s argument(s).',
                strtoupper($name),
                $arity[1] === null ? 'at least ' . $arity[0] : ($arity[0] === $arity[1] ? $arity[0] : $arity[0] . '–' . $arity[1]),
            ));
        }

        $first = $arguments[0] ?? new Literal(null);
        $call = static fn (Func $fn, SqlType $type, Expression ...$args): Call => new Call($fn, $type, null, ...$args);

        // ts_rank(to_tsvector(c, text), websearch_to_tsquery(c, '…')), PostgreSQL's; occurrences(text, '…'), ours (docs/search.md)
        if ($name === 'ts_rank') {
            [$vector, $query] = $arguments;

            if (!$vector instanceof \EugeneErg\Preparer\Expression\Function\TextVector || !$query instanceof \EugeneErg\Preparer\Expression\Function\TextQuery
                || $vector->language !== $query->search->language) {
                throw $this->error($node, "ts_rank(to_tsvector('simple', text), websearch_to_tsquery('simple', '…')): one configuration on both (docs/search.md).");
            }

            return new \EugeneErg\Preparer\Expression\Function\TextScore($query->search, 'rank', ...$vector->arguments->toArray());
        }

        // of a circle, PostgreSQL's names (docs/geometry.md)
        if ($name === 'center' || $name === 'radius') {
            $circle = AbstractType::of($first);

            return $circle instanceof \EugeneErg\Preparer\Type\CircleType
                ? ($name === 'center' ? $circle->center() : $circle->radius())->expression
                : throw $this->error($node, strtoupper($name) . ' takes a circle (docs/geometry.md).');
        }

        // figures, by the standard's names (docs/geometry.md); ST_DistanceSphere is PostGIS's
        if (str_starts_with($name, 'st_')) {
            if ($name === 'st_geomfromtext') {
                $srid = $arguments[1] ?? new Literal(0);

                return $first instanceof Literal && is_string($first->value) && $srid instanceof Literal && is_int($srid->value)
                    ? GeometryType::value(\EugeneErg\Preparer\Geometry::of($first->value, $srid->value))->expression
                    : throw $this->error($node, "ST_GeomFromText('POINT(1 2)', 4326) takes its WKT and SRID as they are, known now (docs/geometry.md).");
            }

            $figure = fn (Expression $e): GeometryType => $e->sqlType()->isFigure()
                ? new GeometryType($e->sqlType()->isPlaneFigure() ? GeometryType::asFigure($e) : $e)
                : throw $this->error($node, strtoupper($name) . ' takes figures: a column of them or ST_GeomFromText(…) (docs/geometry.md).'
                    . ($e->sqlType() === SqlType::Unknown ? ' The type of this one is not known: {$table->column(\'at\', Column::point())} says it.' : ''));
            // a circle and an endless line have functions of their own; so has a point next to them
            $own = static fn (?Expression $e): bool => $e !== null && in_array($e->sqlType(), [SqlType::Circle, SqlType::Line], true);

            if ($own($first) || $own($arguments[1] ?? null)) {
                return $this->round($node, $name, $arguments);
            }

            $a = $figure($first);

            return match ($name) {
                'st_z' => $a->z()->expression,
                'st_m' => $a->m()->expression,
                'st_3ddistance' => $a->distance3d($figure($arguments[1]))->expression,
                'st_distance' => $a->distance($figure($arguments[1]))->expression,
                'st_distancesphere' => $a->sphereDistance($figure($arguments[1]))->expression,
                'st_area' => $a->area()->expression,
                'st_length' => $a->length()->expression,
                'st_contains' => $a->contains($figure($arguments[1]))->expression,
                'st_within' => $a->within($figure($arguments[1]))->expression,
                'st_intersects' => $a->intersects($figure($arguments[1]))->expression,
                'st_dwithin' => in_array($arguments[2]->sqlType(), [SqlType::Integer, SqlType::Numeric, SqlType::Float], true)
                    ? $a->withinDistance($figure($arguments[1]), new NumericType($arguments[2]))->expression
                    : throw $this->error($node, 'ST_DWithin(a, b, distance): the distance is a number (docs/geometry.md).'),
                'st_x' => $a->x()->expression,
                'st_y' => $a->y()->expression,
                default => $a->srid()->expression,
            };
        }

        if ($name === 'occurrences') {
            return $arguments[1] instanceof Literal && is_string($arguments[1]->value)
                ? new \EugeneErg\Preparer\Expression\Function\TextScore(\EugeneErg\Preparer\Expression\TextSearch::parse($arguments[1]->value), 'occurrences', $first)
                : throw $this->error($node, "occurrences(text, '…') takes the search as text known now — '…', {Sql::value(\$s)} or :q given in the bindings (docs/search.md).");
        }

        // full-text search (docs/search.md): the configuration written out — without it PostgreSQL takes the
        // server's, usually with stemming, which is not ours to guess; 'simple' is words as they are
        if (in_array($name, ['to_tsvector', 'websearch_to_tsquery'], true)) {
            $config = count($arguments) >= 2 ? $arguments[0] : null;

            if ($name === 'websearch_to_tsquery' && count($arguments) > 2) {
                throw $this->error($node, "websearch_to_tsquery('simple', '…') takes one search (docs/search.md).");
            }

            if (!$config instanceof Literal || !is_string($config->value) || preg_match('/^[a-z_][a-z0-9_]*$/', $config->value) !== 1) {
                throw $this->error($node, sprintf("%s('simple', …) or another configuration by name ('russian'): "
                    . "without one PostgreSQL takes the server's (docs/search.md).", $name));
            }

            if ($name === 'to_tsvector') {
                // to_tsvector('simple', title, body): ours — the texts as one document, NULL as none, no phrase
                // across them; PostgreSQL's own to_tsvector(a) || to_tsvector(b) is NULL when one is NULL
                return new \EugeneErg\Preparer\Expression\Function\TextVector($config->value, ...array_slice($arguments, 1));
            }

            return $arguments[1] instanceof Literal && is_string($arguments[1]->value)
                ? new \EugeneErg\Preparer\Expression\Function\TextQuery(\EugeneErg\Preparer\Expression\TextSearch::parse($arguments[1]->value, $config->value))
                : throw $this->error($node, "websearch_to_tsquery('simple', '…') takes the search as text known now — '…', {Sql::value(\$s)} or :q given in the bindings: it is read when the query is built (docs/search.md).");
        }

        return match ($name) {
            'coalesce' => new Coalesce(...$arguments),
            'concat' => new Concat(...$arguments),
            // lower(range), upper(range): its ends, as PostgreSQL's; of a string — LOWER / UPPER
            'lower' => match ($first->sqlType()) {
                SqlType::Range => (new RangeType($first))->lower()->expression,
                SqlType::MultiRange => (new MultiRangeType($first))->lower()->expression,
                default => new Lower(...$arguments),
            },
            'upper' => match ($first->sqlType()) {
                SqlType::Range => (new RangeType($first))->upper()->expression,
                SqlType::MultiRange => (new MultiRangeType($first))->upper()->expression,
                default => new Upper(...$arguments),
            },
            'int4range', 'int8range', 'numrange', 'daterange', 'tsrange', 'tstzrange' => $this->range($node, $name, $arguments),
            'int4multirange', 'int8multirange', 'nummultirange', 'datemultirange', 'tsmultirange', 'tstzmultirange', 'multirange' => $this->multirange($node, $name, $arguments),
            'network', 'broadcast', 'netmask', 'hostmask' => $first->sqlType() === SqlType::Inet
                ? (new InetType($first))->{$name}()->expression : throw $this->error($node, strtoupper($name) . ' takes an address: CAST(x AS inet) (docs/inet.md).'),
            'set_masklen' => $first->sqlType() === SqlType::Inet && in_array(($arguments[1] ?? $first)->sqlType(), [SqlType::Integer, SqlType::Numeric], true)
                ? (new InetType($first))->withMasklen(new NumericType($arguments[1] ?? $first))->expression
                : throw $this->error($node, 'SET_MASKLEN takes an address and a number: set_masklen(ip, 16) (docs/inet.md).'),
            'host', 'masklen', 'family' => $first->sqlType() === SqlType::Inet
                ? (new InetType($first))->{$name}()->expression : throw $this->error($node, strtoupper($name) . ' takes an address: CAST(x AS inet) (docs/inet.md).'),
            'range_merge' => $first->sqlType() === SqlType::MultiRange ? (new MultiRangeType($first))->merge()->expression : throw $this->error($node, 'RANGE_MERGE takes a multirange (docs/ranges.md).'),
            'isempty' => $first->sqlType() === SqlType::MultiRange ? (new MultiRangeType($first))->isEmpty()->expression : $this->rangeOf($node, $first)->isEmpty()->expression,
            'lower_inc' => $this->rangeOf($node, $first)->lowerIn()->expression,
            'upper_inc' => $this->rangeOf($node, $first)->upperIn()->expression,
            'lower_inf' => $this->rangeOf($node, $first)->lowerEndless()->expression,
            'upper_inf' => $this->rangeOf($node, $first)->upperEndless()->expression,
            'length', 'char_length' => new Length(...$arguments),
            'random', 'rand' => new Random(),
            'now', 'current_timestamp' => new Now(),
            'current_date' => $call(Func::CurrentDate, SqlType::DateTime),
            'round' => $call(Func::Round, SqlType::Numeric, ...$arguments),
            'abs', 'greatest', 'least', 'nullif' => $call(Func::from($name), $first->sqlType(), ...$arguments),
            'floor', 'ceil', 'mod' => $call(Func::from($name), SqlType::Numeric, ...$arguments),
            'power', 'sqrt' => $call(Func::from($name), SqlType::Float, ...$arguments),
            'sign', 'grouping' => $call(Func::from($name), SqlType::Integer, ...$arguments),
            'date_trunc' => new Call(Func::DateTrunc, SqlType::DateTime, $this->unit($node, $first)->value, $arguments[1]),
            'date_diff' => $this->diff($node, $this->unit($node, $first)->value, $arguments[2], $arguments[1]),
            // ours: to − from as months and time (docs/intervals.md); not PostgreSQL's age(), which counts otherwise
            'date_interval' => new Call(Func::Diff, SqlType::Interval, 'interval', $arguments[1], $arguments[0]),
            'jsonb_typeof', 'json_typeof' => (new JsonType($this->json($node, $first)))->kind()->expression,
            'cardinality' => $this->array($node, $first)->count()->expression,
            'array_max_cardinality' => $this->array($node, $first)->maxCount()->expression,
            'trim_array' => $this->array($node, $first)->trim(new NumericType($arguments[1]))->expression,
            'regexp_like' => new Call(Func::RegexMatch, SqlType::Boolean, $this->caseFlag($node, $arguments[2] ?? null), $arguments[0], $arguments[1]),
            'regexp_substr' => new Call(Func::RegexSubstr, SqlType::String, $this->caseFlag($node, $arguments[2] ?? null), $arguments[0], $arguments[1]),
            'regexp_replace' => new Call(
                Func::RegexReplace,
                SqlType::String,
                $this->caseFlag($node, $arguments[3] ?? null) . ($arguments[2] instanceof Literal && is_string($arguments[2]->value)
                    ? $arguments[2]->value
                    : throw $this->error($node, 'REGEXP_REPLACE takes its replacement as text: $1 is a group, $0 the match.')),
                $arguments[0],
                $arguments[1],
            ),
            'datediff' => $this->diff(
                $node,
                'day',
                new Call(Func::DateTrunc, SqlType::DateTime, 'day', $arguments[0]),
                new Call(Func::DateTrunc, SqlType::DateTime, 'day', $arguments[1]),
            ), // calendar days, as MySQL's DATEDIFF
            default => $call(Func::from($name), SqlType::String, ...$arguments),
        };
    }

    /** The whole-unit difference a − b (docs/functions.md): DATEDIFF counts days, TIMESTAMPDIFF(unit, b, a) the rest. */
    private function diff(Node $node, string $unit, Expression $a, Expression $b): Expression
    {
        return new Call(Func::Diff, SqlType::Integer, $unit, $a, $b);
    }

    /** 'i' ignores case, 'c' (or nothing) does not — the same in both databases. */
    private function caseFlag(Node $node, ?Expression $flags): string
    {
        if ($flags === null) {
            return 'c';
        }

        return $flags instanceof Literal && in_array($flags->value, ['i', 'c'], true)
            ? $flags->value
            : throw $this->error($node, "The flags of a regular expression are 'i' (ignore case) or 'c'.");
    }

    private function unit(Node $node, Expression $text): TimeUnit
    {
        $unit = $text instanceof Literal && is_string($text->value) ? TimeUnit::tryFrom(strtolower($text->value)) : null;

        return $unit ?? throw $this->error($node, "The unit is written as text: 'second', 'minute', 'hour', 'day', 'week', 'month', 'quarter' or 'year'.");
    }

    /** @param list<Node> $parts */
    private function unary(Node $node, array $parts, Scope $scope): Expression
    {
        $value = $this->expr($parts[0], $scope);

        foreach (array_slice($parts, 1) as $cast) {
            if ($cast->name === 'subscript') {
                $value = $this->array($cast, $value)->at(new NumericType($this->expr($this->nodes($cast)[0], $scope)))->expression;
                continue;
            }

            $this->canonical($cast, 'CAST(x AS type)');
            $type = self::typeOfName($this->token($cast, 'type')->value);
            $value = $this->jsonCast($cast, $value, $type) ?? $this->pgCast($value, $type);
        }

        return $node->get('minus') !== null ? self::negate($value) : $value;
    }

    /**
     * x::type. A literal takes the type (PostgreSQL writes defaults and checks so: (0)::numeric,
     * 'a'::character varying); a cast to the type the value has already is dropped; others are casts.
     */
    private function pgCast(Expression $value, SqlType $type): Expression
    {
        if ($value instanceof Literal && !$value->secret) {
            return match (true) {
                $type === SqlType::Unknown || $value->value === null => $value,
                in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true) && is_numeric($value->value)
                    => new Literal(match ($type) {
                        SqlType::Integer => (int) $value->value,
                        SqlType::Float => (float) $value->value,
                        default => is_int($value->value) || is_float($value->value) ? $value->value : $value->value + 0, // numeric: as written
                    }, $type),
                $type === SqlType::Boolean && is_string($value->value) => new Literal(in_array(strtolower($value->value), ['t', 'true', 'y', 'yes', 'on', '1'], true)),
                default => new Literal($value->value, $type),
            };
        }

        return $type === SqlType::Unknown || $value->sqlType() === $type || ($value->sqlType() === SqlType::Unknown && $value instanceof Field)
            ? $value
            : new Call(Func::Cast, $type, $type->value, $value);
    }

    /** CAST(x AS type) by the type's one name; of JSON, as PostgreSQL casts jsonb. */
    private function cast(Node $node, Scope $scope): Expression
    {
        $this->castName($node);
        $value = $this->expr($this->nodes($node)[0], $scope);
        $type = $this->castType($node);

        if ($node->get('arrayOf') !== null) {
            $element = match (strtolower((string) preg_replace('/\s+/', ' ', trim($this->token($node, 'type')->value)))) {
                'smallint' => ColumnType::smallInt(),
                'integer', 'int' => ColumnType::integer(),
                'bigint' => ColumnType::bigInt(),
                'numeric', 'decimal' => ColumnType::numeric(),
                'real' => ColumnType::real(),
                'double precision', 'double', 'float' => ColumnType::double(),
                'text', 'varchar', 'char', 'string' => ColumnType::text(),
                'boolean', 'bool' => ColumnType::boolean(),
                'date' => ColumnType::date(),
                'timestamp' => ColumnType::dateTime(),
                'timestamp with time zone' => ColumnType::dateTime(timeZone: true),
                'uuid' => ColumnType::uuid(),
                'time' => ColumnType::time(),
                default => throw $this->error($node, 'An array holds, for now, numbers, strings, booleans, dates, timestamps and uuids (docs/arrays.md).'),
            };

            return $this->array($node, $value)->cast($element)->expression;
        }

        // dates, intervals… of JSON: refused with a hint of their own
        if ($value->sqlType() === SqlType::Json && !in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::Boolean, SqlType::String, SqlType::Json], true)) {
            $this->jsonCast($node, $value, $type);
        }

        try {
            return \EugeneErg\Preparer\Expression\Cast::of($value, $this->castTarget($node));
        } catch (\EugeneErg\Preparer\Exception\PlacementException $e) {
            throw $e;
        } catch (\LogicException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    /** The type of CAST(x AS type) in full: numeric(10, 2), varchar(20), bigint, date. */
    private function castTarget(Node $node): ColumnType
    {
        $type = strtolower((string) preg_replace('/\s+/', ' ', trim($this->token($node, 'type')->value)));
        $sizes = $node->get('sizes');
        $sizes = $sizes instanceof Token ? array_map(intval(...), explode(',', trim($sizes->value, "() \t\n\r"))) : [];

        if (count($sizes) > (['numeric' => 2, 'varchar' => 1, 'timestamp' => 1][$type] ?? 0)) {
            throw $this->error($node, 'Sizes go with numeric(10, 2), varchar(20) and timestamp(3).');
        }

        return match ($type) {
            'smallint' => ColumnType::smallInt(),
            'integer' => ColumnType::integer(),
            'bigint' => ColumnType::bigInt(),
            'numeric' => $sizes === [] ? ColumnType::numeric() : ColumnType::decimal($sizes[0], $sizes[1] ?? 0),
            'double precision' => ColumnType::double(),
            'boolean' => ColumnType::boolean(),
            'date' => ColumnType::date(),
            'timestamp' => ColumnType::dateTime(fraction: $sizes[0] ?? 6),
            'json', 'jsonb' => ColumnType::json(),
            'inet' => ColumnType::inet(),
            'point' => ColumnType::point(),
            'geometry' => ColumnType::geometry(),
            default => $sizes === [] ? ColumnType::text() : ColumnType::string($sizes[0]),
        };
    }

    /** Refuses a synonym of a type in CAST(x AS type). */
    private function castName(Node $node): void
    {
        $written = strtolower((string) preg_replace('/\s+/', ' ', trim($this->token($node, 'type')->value)));
        $one = ['int' => 'integer', 'decimal' => 'numeric', 'float' => 'double precision', 'real' => 'double precision',
            'double' => 'double precision', 'string' => 'varchar', 'signed' => 'integer', 'unsigned' => 'integer', 'bool' => 'boolean', 'datetime' => 'timestamp'][$written] ?? null;

        if ($one !== null) {
            $this->canonical($node, "CAST(x AS $one)");
        }
    }

    /** TRIM([LEADING | TRAILING | BOTH] FROM x): spaces from the start, the end or both. */
    private function trimFrom(Node $node, Scope $scope): Expression
    {
        $side = $node->get('side');
        $fn = match ($side instanceof Token ? strtolower($side->value) : 'both') {
            'leading' => Func::Ltrim,
            'trailing' => Func::Rtrim,
            default => Func::Trim,
        };

        return new Call($fn, SqlType::String, null, $this->expr($this->nodes($node)[0], $scope));
    }

    /** SUBSTRING_REGEX(pattern [FLAG f] IN x): the first match; TRANSLATE_REGEX(… IN x [WITH r]): every match replaced. */
    private function regexFunction(Node $node, Scope $scope): Expression
    {
        $parts = array_values(array_filter($this->nodes($node), static fn (Node $n): bool => !in_array($n->name, ['flag', 'with'], true)));
        $pattern = $this->expr($parts[0], $scope);
        $subject = $this->expr($parts[1], $scope);
        $flagNode = $this->first($node, 'flag', false);
        $flag = $this->caseFlag($node, $flagNode === null ? null : $this->expr($this->nodes($flagNode)[0], $scope));

        if (strtolower($this->token($node, 'function')->value) === 'substring_regex') {
            return new Call(Func::RegexSubstr, SqlType::String, $flag, $subject, $pattern);
        }

        $with = $this->first($node, 'with', false);
        $replacement = $with === null ? new Literal('') : $this->expr($this->nodes($with)[0], $scope);

        return new Call(
            Func::RegexReplace,
            SqlType::String,
            $flag . ($replacement instanceof Literal && is_string($replacement->value)
                ? $replacement->value
                : throw $this->error($node, 'TRANSLATE_REGEX takes its replacement as text: $1 is a group, $0 the match.')),
            $subject,
            $pattern,
        );
    }

    /**
     * json -> 'key' -> 0 of PostgreSQL. A key that starts with $ looks like MySQL's path, which means another
     * thing there: refused, the key is read by ->get() in objects.
     */
    private function access(Node $node, Scope $scope): Expression
    {
        $parts = $this->nodes($node);
        $value = $this->expr($parts[0], $scope);

        foreach (array_slice($parts, 1) as $arrow) {
            $operator = $this->token($arrow, 'arrow')->value;
            $step = $this->expr($this->nodes($arrow)[0], $scope);

            if ($operator !== '->') {
                throw $this->error($arrow, $operator === '->>'
                    ? "->> gives the text of any value, which the databases write differently: JSON_VALUE(json, '\$.key' RETURNING text ERROR ON ERROR)."
                    : "#> and #>> are not supported: json -> 'a' -> 'b', or JSON_VALUE(json, '\$.a.b' RETURNING type ERROR ON ERROR).");
            }

            if (!$step instanceof Literal || !(is_int($step->value) || is_string($step->value))) {
                throw $this->error($arrow, "After -> comes a key in quotes or an index: json -> 'user' -> 0.");
            }

            if (is_string($step->value) && str_starts_with($step->value, '$')) {
                throw $this->error($arrow, "->'\$…' is a key named so in PostgreSQL and a path in MySQL: JSON_VALUE(json, '\$.a' …) reads a path.");
            }

            $value = (new JsonType($this->json($arrow, $value)))->get($step->value)->expression;
        }

        return $value;
    }

    /** The value as JSON: JSON stays, a column of unknown type is read as JSON; text needs CAST(x AS jsonb). */
    private function json(Node $node, Expression $value): Expression
    {
        return match ($value->sqlType()) {
            SqlType::Json => $value,
            SqlType::Unknown => new Call(Func::Cast, SqlType::Json, SqlType::Json->value, $value),
            default => throw $this->error($node, 'This is not JSON: text is read as JSON by CAST(x AS jsonb).'),
        };
    }

    /**
     * A cast of JSON as PostgreSQL casts jsonb: ::numeric and ::boolean of a value of that kind (another kind
     * fails), ::integer and ::float through the number, ::text its JSON text; null when the value is not JSON.
     */
    private function jsonCast(Node $node, Expression $value, SqlType $type): ?Expression
    {
        if ($value->sqlType() !== SqlType::Json) {
            return null;
        }

        $json = new JsonType($value);

        return match ($type) {
            SqlType::Numeric => $json->number()->expression,
            SqlType::Integer => $json->number()->toInteger()->expression,
            SqlType::Float => new Call(Func::Cast, SqlType::Float, SqlType::Float->value, $json->number()->expression),
            SqlType::Boolean => $json->bool()->expression,
            SqlType::Json, SqlType::Unknown => $value,
            SqlType::String => new Call(Func::Cast, SqlType::String, SqlType::String->value, $value),
            SqlType::DateTime => throw $this->error($node, "JSON has no dates: JSON_VALUE(json, '\$.at' RETURNING text ERROR ON ERROR), then a cast."),
            SqlType::Months, SqlType::Duration, SqlType::Interval => throw $this->error($node, 'JSON has no intervals: read a number by JSON_VALUE, then INTERVAL (n) DAY.'),
            SqlType::Array => throw $this->error($node, 'JSON to an array: not yet (docs/arrays.md).'),
            SqlType::Range, SqlType::MultiRange => throw $this->error($node, 'JSON has no ranges (docs/ranges.md).'),
            SqlType::Set => throw $this->error($node, 'JSON has no sets (docs/set.md).'),
            SqlType::TextVector => throw $this->error($node, 'JSON has no text vectors (docs/search.md).'),
            SqlType::Geometry, SqlType::Point, SqlType::SolidPolygon, SqlType::Path, SqlType::Segment, SqlType::Box, SqlType::Circle, SqlType::Line => throw $this->error($node, 'JSON has no figures: ST_GeomFromGeoJSON comes with the functions (docs/geometry.md).'),
            SqlType::Inet => throw $this->error($node, "JSON has no addresses: JSON_VALUE(json, '\$.ip' RETURNING text ERROR ON ERROR), then CAST(… AS inet)."),
        };
    }

    /** JSON_VALUE of the standard; ON ERROR is written: the standard's default is NULL, ours would be an error. */
    private function jsonValue(Node $node, Scope $scope): Expression
    {
        $onEmpty = $node->get('onEmpty');

        if ($onEmpty instanceof Token && !preg_match('/^null\b/i', trim($onEmpty->value))) {
            throw $this->error($node, 'Only NULL ON EMPTY (the default) is supported: no value at the path is NULL.');
        }

        $onError = $node->get('onError');

        if (!$onError instanceof Token || preg_match('/^default\b/i', trim($onError->value))) {
            throw $this->error($node, 'JSON_VALUE needs ERROR ON ERROR or NULL ON ERROR: the standard\'s default (NULL) would hide what is wrong.');
        }

        $typeToken = $node->get('type');
        $type = $typeToken instanceof Token ? self::typeOfName($typeToken->value) : SqlType::String;

        return $this->pathOf($node, $scope)->value(
            $type === SqlType::Unknown ? SqlType::String : $type,
            nullOnError: str_starts_with(strtolower(trim($onError->value)), 'null'),
        )->expression;
    }

    /**
     * int4range(1, 10, '[]'): a range of these ends, as PostgreSQL's (docs/ranges.md); the bounds a literal.
     *
     * @param list<Expression> $arguments
     */
    private function range(Node $node, string $name, array $arguments): Expression
    {
        $bounds = $arguments[2] ?? new Literal('[)');

        if (!$bounds instanceof Literal || !is_string($bounds->value) || \EugeneErg\Preparer\Enum\Bounds::tryFrom($bounds->value) === null) {
            throw $this->error($node, "The bounds of a range are a literal: '[)', '[]', '()' or '(]'.");
        }

        $element = match ($name) {
            'int4range' => ColumnType::integer(),
            'int8range' => ColumnType::bigInt(),
            'numrange' => ColumnType::numeric(),
            'daterange' => ColumnType::date(),
            'tsrange' => ColumnType::dateTime(),
            default => ColumnType::dateTime(timeZone: true),
        };
        $end = static fn (Expression $e): ?AbstractType => $e instanceof Literal && $e->value === null ? null : AbstractType::of($e);

        return RangeType::make($end($arguments[0]), $end($arguments[1]), \EugeneErg\Preparer\Enum\Bounds::from($bounds->value), $element)->expression;
    }

    private function multirangeArithmetic(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        $multi = fn (Expression $e): MultiRangeType => match ($e->sqlType()) {
            SqlType::MultiRange => new MultiRangeType($e),
            SqlType::Range => (new RangeType($e))->multi(),
            default => throw $this->error($node, 'Multiranges are joined with ranges and multiranges: + union, * intersection, - difference (docs/ranges.md).'),
        };

        try {
            return (match ($op) {
                '+' => $multi($left)->union($multi($right)),
                '*' => $multi($left)->intersect($multi($right)),
                '-' => $multi($left)->minus($multi($right)),
                default => throw $this->error($node, 'Multiranges are joined with ranges and multiranges: + union, * intersection, - difference (docs/ranges.md).'),
            })->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    private function inetCompare(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        $inet = fn (Expression $e): InetType => match (true) {
            $e->sqlType() === SqlType::Inet => new InetType($e),
            $e instanceof Literal && is_string($e->value) => InetType::value($e->value),
            default => throw $this->error($node, $op . ' compares addresses: CAST(x AS inet) (docs/inet.md).'),
        };

        try {
            return match ($op) {
                '<<' => $inet($left)->within($inet($right))->expression,
                '<<=' => $inet($left)->withinOrEquals($inet($right))->expression,
                '>>' => $inet($left)->contains($inet($right))->expression,
                '>>=' => $inet($left)->containsOrEquals($inet($right))->expression,
                '&&' => $inet($left)->overlaps($inet($right))->expression,
                '=' => $inet($left)->equals($inet($right))->expression,
                '<>', '!=' => $inet($left)->notEquals($inet($right))->expression,
                default => throw $this->error($node, "An address has <<, <<=, >>, >>=, &&, = and <>: '$op' is not one (docs/inet.md)."),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    /** A comparison with a multirange on a side: a range on the other is the multirange of it. */
    private function multirangeCompare(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        $ranged = static fn (Expression $e): bool => in_array($e->sqlType(), [SqlType::Range, SqlType::MultiRange], true);
        $multi = fn (Expression $e): MultiRangeType => match ($e->sqlType()) {
            SqlType::MultiRange => new MultiRangeType($e),
            SqlType::Range => (new RangeType($e))->multi(),
            default => throw $this->error($node, $op . ' takes ranges or multiranges on both sides (docs/ranges.md).'),
        };

        try {
            return match ($op) {
                '@>' => $ranged($right) ? $multi($left)->contains($multi($right))->expression : $multi($left)->contains(AbstractType::of($right))->expression,
                '<@' => $ranged($left) ? $multi($right)->contains($multi($left))->expression : $multi($right)->contains(AbstractType::of($left))->expression,
                '&&' => $multi($left)->overlaps($multi($right))->expression,
                '<<' => $multi($left)->before($multi($right))->expression,
                '>>' => $multi($left)->after($multi($right))->expression,
                '-|-' => $multi($left)->adjacent($multi($right))->expression,
                '&<' => $multi($left)->endsNotAfter($multi($right))->expression,
                '&>' => $multi($left)->startsNotBefore($multi($right))->expression,
                '=' => $multi($left)->equals($multi($right))->expression,
                '<>', '!=' => new Not($multi($left)->equals($multi($right))->expression),
                default => throw $this->error($node, "A multirange has @>, <@, &&, <<, >>, -|-, &<, &>, = and <>: '$op' is not one (docs/ranges.md)."),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    /**
     * int4multirange(r, …), multirange(r): the multirange of these ranges (docs/ranges.md).
     *
     * @param list<Expression> $arguments
     */
    private function multirange(Node $node, string $name, array $arguments): Expression
    {
        $element = match ($name) {
            'int4multirange' => ColumnType::integer(),
            'int8multirange' => ColumnType::bigInt(),
            'nummultirange' => ColumnType::numeric(),
            'datemultirange' => ColumnType::date(),
            'tsmultirange' => ColumnType::dateTime(),
            'tstzmultirange' => ColumnType::dateTime(timeZone: true),
            default => null,
        };

        try {
            return MultiRangeType::make($element, ...array_map(fn (Expression $e): RangeType => $this->rangeOf($node, $e), $arguments))->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    /** @return RangeType<AbstractType> */
    private function rangeOf(Node $node, Expression $expression): RangeType
    {
        return $expression->sqlType() === SqlType::Range ? new RangeType($expression) : throw $this->error($node, 'A range is wanted here (docs/ranges.md).');
    }

    /** JSON_QUERY of the standard; ON ERROR is written, as for JSON_VALUE. */
    private function jsonQuery(Node $node, Scope $scope): Expression
    {
        $onEmpty = $node->get('onEmpty');

        if ($onEmpty instanceof Token && !preg_match('/^null\b/i', trim($onEmpty->value))) {
            throw $this->error($node, 'Only NULL ON EMPTY (the default) is supported: nothing at the path is NULL.');
        }

        $onError = $node->get('onError');

        if (!$onError instanceof Token || !preg_match('/^(?:null|error)\b/i', trim($onError->value))) {
            throw $this->error($node, 'JSON_QUERY needs ERROR ON ERROR or NULL ON ERROR: the standard\'s default (NULL) would hide what is wrong.');
        }

        $quotes = $node->get('quotes');

        if ($quotes instanceof Token && preg_match('/^omit\b/i', trim($quotes->value))) {
            throw $this->error($node, 'OMIT QUOTES gives a string\'s text, not JSON: JSON_VALUE(json, \'$.a\' RETURNING text ERROR ON ERROR).');
        }

        $wrapper = $node->get('wrapper');
        $text = $wrapper instanceof Token ? strtolower((string) preg_replace('/\s+/', ' ', trim($wrapper->value))) : 'without wrapper';

        return $this->pathOf($node, $scope)->query(
            match (true) {
                str_starts_with($text, 'without') => \EugeneErg\Preparer\Enum\JsonWrapper::Without,
                str_contains($text, ' conditional') => \EugeneErg\Preparer\Enum\JsonWrapper::Conditional,
                default => \EugeneErg\Preparer\Enum\JsonWrapper::Unconditional,
            },
            nullOnError: str_starts_with(strtolower(trim($onError->value)), 'null'),
        )->expression;
    }

    /** JSON_EXISTS, FALSE ON ERROR — the standard's default, the only one supported. */
    private function jsonExists(Node $node, Scope $scope): Expression
    {
        $onError = $node->get('onError');

        if ($onError instanceof Token && !preg_match('/^false\b/i', trim($onError->value))) {
            throw $this->error($node, 'Only FALSE ON ERROR (the default) is supported in JSON_EXISTS.');
        }

        return $this->pathOf($node, $scope)->exists()->expression;
    }

    /** The path of JSON_VALUE / JSON_EXISTS, a string of the standard's path language. */
    private function pathOf(Node $node, Scope $scope): JsonPath
    {
        try {
            [$strict, $steps] = JsonPath::parse(str_replace("''", "'", $this->token($node, 'path')->groups['value'] ?? ''));
            $path = (new JsonType($this->json($node, $this->expr($this->nodes($node)[0], $scope))))->path(...$steps);
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }

        return $strict ? $path->strict() : $path;
    }

    private static function negate(Expression $value): Expression
    {
        if ($value instanceof Literal && (is_int($value->value) || is_float($value->value))) {
            return new Literal(-$value->value, $value->type);
        }

        if ($value instanceof Literal && is_string($value->value) && is_numeric($value->value)) {
            return new Literal(str_starts_with($value->value, '-') ? substr($value->value, 1) : '-' . $value->value, $value->type);
        }

        return new Minus(new Literal(0), $value);
    }

    /** The behaviour of a type named in SQL, either database's spelling. */
    public static function typeOfName(string $name): SqlType
    {
        $name = strtolower((string) preg_replace('/\s+/', ' ', trim((string) preg_replace('/\(.*?\)/', '', $name))));

        return match (true) {
            str_ends_with($name, '[]') => SqlType::Unknown,
            in_array($name, ['smallint', 'integer', 'int', 'bigint', 'int2', 'int4', 'int8', 'tinyint', 'mediumint', 'signed', 'unsigned'], true) => SqlType::Integer,
            in_array($name, ['numeric', 'decimal'], true) => SqlType::Numeric,
            in_array($name, ['real', 'float', 'float4', 'float8', 'double', 'double precision'], true) => SqlType::Float,
            in_array($name, ['boolean', 'bool'], true) => SqlType::Boolean,
            in_array($name, ['date', 'timestamp', 'datetime', 'timestamptz', 'timestamp without time zone', 'timestamp with time zone'], true) => SqlType::DateTime,
            in_array($name, ['json', 'jsonb'], true) => SqlType::Json,
            in_array($name, ['text', 'varchar', 'char', 'character', 'character varying', 'citext', 'string', 'bpchar', 'uuid', 'bytea',
                'time', 'time without time zone', 'time with time zone', 'timetz'], true) => SqlType::String,
            default => SqlType::Unknown,
        };
    }

    private function castType(Node $node): SqlType
    {
        $type = strtolower((string) preg_replace('/\s+/', ' ', trim($this->token($node, 'type')->value)));

        return match ($type) {
            'integer', 'int', 'bigint', 'smallint' => SqlType::Integer,
            'numeric', 'decimal' => SqlType::Numeric,
            'float', 'real', 'double', 'double precision' => SqlType::Float,
            'boolean', 'bool' => SqlType::Boolean,
            'timestamp', 'datetime', 'date' => SqlType::DateTime,
            'json', 'jsonb' => SqlType::Json,
            'inet' => SqlType::Inet,
            'point' => SqlType::Point,
            'geometry' => SqlType::Geometry,
            'cidr' => throw $this->error($node, 'CAST(x AS inet): a cidr is a column, the address of a network it keeps (docs/inet.md).'),
            default => SqlType::String,
        };
    }

    /** An array, or a refusal that names where one was wanted. */
    private function array(Node $node, Expression $value): ArrayType
    {
        $type = AbstractType::of($value);

        return $type instanceof ArrayType ? $type : throw $this->error($node, 'An array is wanted here (docs/arrays.md).');
    }

    /** ARRAY[a, b, …]: of the type of its first typed element, else of its values; ARRAY[] — of text, until cast. */
    private function arrayValue(Node $node, Scope $scope): Expression
    {
        $elements = $this->each($this->nodes($node), $scope);
        $typed = array_values(array_filter($elements, static fn (Expression $e): bool => !in_array($e->sqlType(), [SqlType::Unknown, SqlType::String], true) || !$e instanceof Literal));

        try {
            $of = $typed === [] || $typed[0]->sqlType() === SqlType::Unknown
                ? ArrayOf::ofValues(array_map(static fn (Expression $e): mixed => $e instanceof Literal ? $e->value : null, $elements))
                : ArrayOf::ofElement($typed[0]);
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }

        return new ArrayValue($of->unlimited(), ...array_map(
            static fn (Expression $e): Expression => $e instanceof Literal && !$e->secret ? new Literal($e->value, $of->elementType()) : $e,
            $elements,
        ));
    }

    /** ARRAY(SELECT x … ORDER BY …): its rows' values in its order; an empty array when there are none. */
    private function arrayQuery(Node $node, Scope $scope): Expression
    {
        $query = $this->query($this->nodes($node)[0], $scope);

        if (!$query instanceof SelectQuery || count($query->getSelect()) !== 1) {
            throw $this->error($node, 'ARRAY(SELECT …) selects one value.');
        }

        $value = array_values($query->getSelect())[0];
        $outer = (new SelectQuery())->from($query);
        $order = array_map(static fn (Order $o): array => $o->nulls === null ? [AbstractType::of($o->value), $o->descending] : [AbstractType::of($o->value), $o->descending, $o->nulls], $query->getOrderBy());

        try {
            $array = $outer->arrayAgg($value, $order);
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }

        return new \EugeneErg\Preparer\Expression\ArrayQuery($outer->select(['a' => $array]), $array->elements());
    }

    /** The node itself under single-child wrappers (a term of a sum or product, a unary without minus). */
    private function unwrap(Node $node): Node
    {
        while (in_array($node->name, ['or', 'and', 'not', 'compare', 'access', 'sum', 'product', 'unary', 'paren'], true)
            && count($this->nodes($node)) >= 1 && $node->get('minus') === null && $node->get('negate') === null && $node->get('op') === null
            && ($node->name === 'unary' || count($this->nodes($node)) === 1)) {
            $node = $this->nodes($node)[0];
        }

        return $node;
    }

    /** @return list<Node>|null the items of ANY (ARRAY[…]) on the right of a comparison */
    private function arrayOf(Node $node): ?array
    {
        $quantified = $this->unwrap($node);

        if ($quantified->name !== 'quantified') {
            return null;
        }

        $inner = $this->nodes($quantified)[0] ?? null;
        $inner = $inner === null ? null : $this->unwrap($inner);

        return $inner !== null && $inner->name === 'array' ? $this->nodes($inner) : null;
    }

    /** The INTERVAL under a term of + or -, when the term is just one. */
    private function intervalOf(Node $node): ?Node
    {
        while (in_array($node->name, ['product', 'unary'], true) && count($this->nodes($node)) === 1 && $node->get('minus') === null) {
            $node = $this->nodes($node)[0];
        }

        return $node->name === 'interval' ? $node : null;
    }

    /** @return array{Expression, TimeUnit} */
    private function interval(Node $node, Scope $scope, bool $negative): array
    {
        $text = $node->get('text');

        if ($text instanceof Token) {
            $this->canonical($text, "INTERVAL '1' DAY");
            $amount = new Literal(($negative ? -1 : 1) * (int) $text->groups['amount']);
            $unit = $text->groups['unit'];
        } else {
            $amount = $this->expr($this->nodes($node)[0], $scope);
            $unitToken = $this->token($node, 'unit');
            $unit = $unitToken->value;

            // INTERVAL '1' DAY of the standard (WEEK and QUARTER are ours); an expression in parentheses is ours too
            if ($amount instanceof Literal && is_string($amount->value) && preg_match('/^\s*-?\d+\s*$/', $amount->value)) {
                $amount = new Literal((int) $amount->value);
            } elseif ($amount instanceof Literal) {
                $this->canonical($node, "INTERVAL '1' DAY");
            }

            if (str_ends_with(strtolower($unit), 's')) {
                $this->canonical($unitToken, "INTERVAL '2' " . strtoupper(rtrim($unit, 'sS')));
            }

            $amount = $negative ? ($amount instanceof Literal && is_int($amount->value) ? new Literal(-$amount->value) : new Minus(new Literal(0), $amount)) : $amount;
        }

        return [$amount, TimeUnit::from(rtrim(strtolower($unit), 's'))];
    }

    /**
     * Arithmetic of intervals: date ± interval, date − date (a duration), interval ± interval, interval × or ÷ a
     * number — by the types' own methods, so months stay whole and durations exact. Null for other values.
     */
    private function intervalArithmetic(Node $at, Expression $left, string $op, Expression $right): ?Expression
    {
        $a = AbstractType::of($left);
        $b = AbstractType::of($right);

        try {
            if ($a instanceof DateTimeType && ($b instanceof MonthsType || $b instanceof DurationType || $b instanceof IntervalType) && in_array($op, ['+', '-'], true)) {
                return ($op === '+' ? $a->plus($b) : $a->minus($b))->expression;
            }

            if (($a instanceof MonthsType || $a instanceof DurationType || $a instanceof IntervalType) && $b instanceof DateTimeType && $op === '+') {
                return $b->plus($a)->expression;
            }

            // months and time meet, or a mixed interval: a mixed interval
            if (self::isInterval($a) && self::isInterval($b) && ($a instanceof IntervalType || $b instanceof IntervalType || $a::class !== $b::class) && in_array($op, ['+', '-'], true)) {
                $mixed = $a instanceof IntervalType ? $a : new IntervalType(IntervalType::code($a));

                return ($op === '+' ? $mixed->plus($b) : $mixed->minus($b))->expression;
            }

            if ($a instanceof IntervalType) {
                return match (true) {
                    $b instanceof NumericType && $op === '*' => $a->times($b)->expression,
                    $op === '/' => throw $this->error($at, 'A mixed interval is not divided: half of 1 month 1 day has no answer.'),
                    default => throw $this->intervalMistake($at, $a, $op, $b),
                };
            }

            if ($a instanceof NumericType && $b instanceof IntervalType && $op === '*') {
                return $b->times($a)->expression;
            }

            if ($a instanceof DateTimeType && $b instanceof DateTimeType && $op === '-') {
                return $a->since($b)->expression;
            }

            if ($a instanceof MonthsType) {
                return match (true) {
                    $b instanceof MonthsType && $op === '+' => $a->plus($b)->expression,
                    $b instanceof MonthsType && $op === '-' => $a->minus($b)->expression,
                    $b instanceof MonthsType && $op === '/' => $a->divide($b)->expression,
                    $b instanceof NumericType && $op === '*' => $a->times($b)->expression,
                    $b instanceof NumericType && $op === '/' => $a->divide($b)->expression,
                    default => throw $this->intervalMistake($at, $a, $op, $b),
                };
            }

            if ($a instanceof DurationType) {
                return match (true) {
                    $b instanceof DurationType && $op === '+' => $a->plus($b)->expression,
                    $b instanceof DurationType && $op === '-' => $a->minus($b)->expression,
                    $b instanceof DurationType && $op === '/' => $a->divide($b)->expression,
                    $b instanceof NumericType && $op === '*' => $a->times($b)->expression,
                    $b instanceof NumericType && $op === '/' => $a->divide($b)->expression,
                    default => throw $this->intervalMistake($at, $a, $op, $b),
                };
            }

            if ($a instanceof NumericType && ($b instanceof MonthsType || $b instanceof DurationType) && $op === '*') {
                return $b->times($a)->expression;
            }

            if ($b instanceof MonthsType || $b instanceof DurationType || $b instanceof IntervalType) {
                throw $this->intervalMistake($at, $a, $op, $b);
            }

            return null;
        } catch (\InvalidArgumentException $e) {
            throw $this->error($at, $e->getMessage());
        }
    }

    /** @phpstan-assert-if-true MonthsType|DurationType|IntervalType $type */
    private static function isInterval(AbstractType $type): bool
    {
        return $type instanceof MonthsType || $type instanceof DurationType || $type instanceof IntervalType;
    }

    private function intervalMistake(Node $at, AbstractType $a, string $op, AbstractType $b): SyntaxException
    {
        return $this->error($at, sprintf('%s %s %s: intervals are added to dates and intervals of their family, multiplied and divided by numbers.', self::typeName($a), $op, self::typeName($b)));
    }

    private static function typeName(AbstractType $type): string
    {
        return strtolower(str_replace('Type', '', (new \ReflectionClass($type))->getShortName()));
    }

    private function intervalAmountIsFraction(Node $interval): bool
    {
        $amount = $this->nodes($interval)[0] ?? null;

        return $amount !== null && preg_match("/^\\s*'\\s*-?\\d+\\s*'\\s*$/", $amount->text) !== 1 && str_contains($amount->text, "'");
    }

    /**
     * An INTERVAL of the standard as a value: '2' MONTH, '1-2' YEAR TO MONTH — months; '3' DAY, '1.5' SECOND,
     * '3 04:05:06' DAY TO SECOND — a duration (WEEK and QUARTER are ours); (n) DAY — of an expression.
     */
    private function intervalValue(Node $node, Scope $scope): MonthsType|DurationType
    {
        if (($text = $node->get('text')) instanceof Token) {
            $this->canonical($text, "INTERVAL '1' DAY");
        }

        $unit = strtolower(rtrim($this->token($node, 'unit')->value, 'sS'));
        $to = $node->get('toUnit');
        $to = $to instanceof Token ? strtolower($to->value) : null;
        $amount = $this->expr($this->nodes($node)[0], $scope);
        $months = ['year' => 12, 'quarter' => 3, 'month' => 1];
        $seconds = ['week' => 604800, 'day' => 86400, 'hour' => 3600, 'minute' => 60, 'second' => 1];

        if (!$amount instanceof Literal || !is_string($amount->value)) {
            if ($to !== null) {
                throw $this->error($node, "An interval of several fields is written as text: INTERVAL '1-2' YEAR TO MONTH.");
            }

            $number = AbstractType::of($amount);

            if (!$number instanceof NumericType) {
                throw $this->error($node, 'INTERVAL (n) DAY takes a number.');
            }

            return isset($months[$unit]) ? MonthsType::fromNumber($number->times($months[$unit])) : DurationType::fromNumber($number->times($seconds[$unit]));
        }

        $text = trim($amount->value);
        $negative = str_starts_with($text, '-');
        $text = ltrim($text, '+-');
        $field = static fn (string $pattern) => preg_match('/^' . $pattern . '$/', $text, $m) === 1 ? $m : null;

        $value = match (true) {
            $to === null && isset($months[$unit]) && ($m = $field('(\\d+)')) !== null => Sql::months((int) $m[1] * $months[$unit]),
            $to === null && isset($seconds[$unit]) && ($m = $field('(\\d+(?:\\.\\d{1,6})?)')) !== null => Sql::seconds($unit === 'second' ? (float) $m[1] : (int) $m[1] * $seconds[$unit]),
            $unit === 'year' && $to === 'month' && ($m = $field('(\\d+)-(\\d+)')) !== null => Sql::months((int) $m[1] * 12 + (int) $m[2]),
            $unit === 'day' && $to !== null && $to !== 'month' && ($m = $field('(\\d+) (\\d+)(?::(\\d+))?(?::(\\d+(?:\\.\\d{1,6})?))?')) !== null
                => Sql::seconds(((int) $m[1] * 86400 + (int) $m[2] * 3600 + (int) ($m[3] ?? 0) * 60) + (float) ($m[4] ?? 0)),
            $unit === 'hour' && $to !== null && $to !== 'month' && ($m = $field('(\\d+):(\\d+)(?::(\\d+(?:\\.\\d{1,6})?))?')) !== null
                => Sql::seconds((int) $m[1] * 3600 + (int) $m[2] * 60 + (float) ($m[3] ?? 0)),
            $unit === 'minute' && $to === 'second' && ($m = $field('(\\d+):(\\d+(?:\\.\\d{1,6})?)')) !== null
                => Sql::seconds((int) $m[1] * 60 + (float) $m[2]),
            default => throw $this->error($node, "Not an interval of the standard: INTERVAL '2' MONTH, '1-2' YEAR TO MONTH, '3' DAY, '3 04:05:06.5' DAY TO SECOND."),
        };

        return $negative ? $value->negate() : $value;
    }

    private function arithmetic(Node $node, Scope $scope): Expression
    {
        $result = null;
        $op = null;

        foreach ($node->children as $child) {
            if ($child instanceof Token) {
                $op = $child->value;
                continue;
            }

            $interval = $this->intervalOf($child);

            // INTERVAL '2' DAY next to a date: a number of that unit; other intervals are values, below
            if ($interval !== null && ($result === null || !in_array($op, ['+', '-'], true) || $interval->get('toUnit') !== null || $this->intervalAmountIsFraction($interval)
                || in_array($result->sqlType(), [SqlType::Months, SqlType::Duration, SqlType::Interval], true))) {
                $interval = null;
            }

            if ($interval !== null) {
                [$amount, $unit] = $this->interval($interval, $scope, $op === '-');
                $result = new Call(Func::AddInterval, SqlType::DateTime, $unit->value, $result, $amount);
                continue;
            }

            $value = $this->expr($child, $scope);
            if ($result !== null && $op === '||' && ($result->sqlType() === SqlType::Array || $value->sqlType() === SqlType::Array)) {
                $result = $this->array($child, $result)->concat($this->array($child, $value))->expression;
                continue;
            }

            // addresses: ip + n, n + ip, ip - n, ip - ip (docs/inet.md)
            if ($result !== null && ($result->sqlType() === SqlType::Inet || $value->sqlType() === SqlType::Inet)) {
                $number = static fn (Expression $e): bool => in_array($e->sqlType(), [SqlType::Integer, SqlType::Numeric], true);
                $result = match (true) {
                    $result->sqlType() === SqlType::Inet && $value->sqlType() === SqlType::Inet && $op === '-' => (new InetType($result))->distance(new InetType($value))->expression,
                    $result->sqlType() === SqlType::Inet && $number($value) && $op === '+' => (new InetType($result))->plus(new NumericType($value))->expression,
                    $result->sqlType() === SqlType::Inet && $number($value) && $op === '-' => (new InetType($result))->minus(new NumericType($value))->expression,
                    $value->sqlType() === SqlType::Inet && $number($result) && $op === '+' => (new InetType($value))->plus(new NumericType($result))->expression,
                    default => throw $this->error($child, 'An address takes + and - of a number, and - of an address (docs/inet.md).'),
                };
                continue;
            }

            // multiranges: + union, * intersection, - difference with a range or a multirange (docs/ranges.md)
            if ($result !== null && ($result->sqlType() === SqlType::MultiRange || $value->sqlType() === SqlType::MultiRange)) {
                $result = $this->multirangeArithmetic($child, (string) $op, $result, $value);
                continue;
            }

            // ranges: + union, * intersection, - difference, as PostgreSQL's (docs/ranges.md)
            if ($result !== null && ($result->sqlType() === SqlType::Range || $value->sqlType() === SqlType::Range)) {
                if ($result->sqlType() !== SqlType::Range || $value->sqlType() !== SqlType::Range || !in_array($op, ['+', '*', '-'], true)) {
                    throw $this->error($child, 'Ranges are joined with ranges: + union, * intersection, - difference (docs/ranges.md).');
                }

                $range = new RangeType($result);
                try {
                    $result = (match ($op) {
                        '+' => $range->union(new RangeType($value)),
                        '*' => $range->intersect(new RangeType($value)),
                        default => $range->minus(new RangeType($value)),
                    })->expression;
                } catch (\InvalidArgumentException $e) {
                    throw $this->error($child, $e->getMessage());
                }
                continue;
            }

            $result = $result === null ? $value : $this->intervalArithmetic($child, $result, (string) $op, $value) ?? match ($op) {
                '||' => new Concat($result, $value),
                '+' => new Plus($result, $value),
                '-' => new Minus($result, $value),
                '*' => new Times($result, $value),
                default => new Divide($result, $value),
            };
        }

        return $result ?? throw $this->error($node, 'Empty expression.');
    }

    /** name(…) OVER (…): a window of the query being written (docs/queries.md, §3). */
    private function window(Node $node, Scope $scope): Expression
    {
        $query = $scope->query ?? throw $this->error($node, 'A window function needs a query to run over.');
        $name = strtoupper($this->token($node, 'function')->value);
        $parts = $this->nodes($node);
        $arguments = [];
        $partition = [];
        $order = [];
        $frame = null;

        foreach ($parts as $part) {
            match ($part->name) {
                'partition' => $partition = $this->each($this->nodes($part), $scope),
                'order' => $order = array_map(function (Node $item) use ($scope): Order {
                    $direction = $item->get('direction');

                    return new Order($this->expr($this->nodes($item)[0], $scope), $direction instanceof Token && strtolower($direction->value) === 'desc', $this->nulls($item));
                }, $this->all($part, 'orderItem')),
                'frame' => $frame = $this->frame($part),
                default => $arguments[] = $part,
            };
        }

        $window = new Window($query, $partition, $order, $frame);
        $values = $this->each($arguments, $scope);
        $integer = function (int $i, int $default) use ($arguments, $values, $name): int {
            if (!isset($values[$i])) {
                return $default;
            }

            return $values[$i] instanceof Literal && is_int($values[$i]->value)
                ? $values[$i]->value
                : throw $this->error($arguments[$i], sprintf('%s takes a whole number here.', $name));
        };
        $arity = ['ROW_NUMBER' => [0, 0], 'RANK' => [0, 0], 'DENSE_RANK' => [0, 0], 'PERCENT_RANK' => [0, 0], 'CUME_DIST' => [0, 0],
            'NTILE' => [1, 1], 'LAG' => [1, 3], 'LEAD' => [1, 3], 'FIRST_VALUE' => [1, 1], 'LAST_VALUE' => [1, 1], 'NTH_VALUE' => [2, 2],
            'COUNT' => [0, 1], 'SUM' => [1, 1], 'AVG' => [1, 1], 'MIN' => [1, 1], 'MAX' => [1, 1]][$name] ?? [0, 0];

        if (count($values) < $arity[0] || count($values) > $arity[1] || ($node->get('star') !== null && $name !== 'COUNT')) {
            throw $this->error($node, sprintf('%s takes %s argument(s).', $name, $arity[0] === $arity[1] ? $arity[0] : $arity[0] . '–' . $arity[1]));
        }

        $type = $values[0] ?? null;

        return match ($name) {
            'ROW_NUMBER', 'RANK', 'DENSE_RANK' => new WindowFunction($name, $window, SqlType::Integer),
            'PERCENT_RANK', 'CUME_DIST' => new WindowFunction($name, $window, SqlType::Float),
            'NTILE' => new WindowFunction($name, $window, SqlType::Integer, [], [max(1, $integer(0, 1))]),
            'LAG', 'LEAD' => new WindowFunction($name, $window, $values[0]->sqlType(), [$values[0]], [$integer(1, 1)], $values[2] ?? null),
            'NTH_VALUE' => new WindowFunction($name, $window, $values[0]->sqlType(), [$values[0]], [max(1, $integer(1, 1))]),
            'COUNT' => new WindowFunction($name, $window, SqlType::Integer, $type === null ? [] : [$type]),
            'SUM', 'AVG' => new WindowFunction($name, $window, SqlType::Numeric, [$values[0]]),
            default => new WindowFunction($name, $window, $values[0]->sqlType(), [$values[0]]),
        };
    }

    /** @return array{string, int|null, int|null} */
    private function frame(Node $node): array
    {
        $bounds = array_map(function (Node $bound): array {
            $text = strtolower((string) preg_replace('/\s+/', ' ', trim($this->token($bound, 'bound')->value)));

            return match (true) {
                $text === 'unbounded preceding' => [null, 'start'],
                $text === 'unbounded following' => [null, 'end'],
                $text === 'current row' => [0, null],
                str_ends_with($text, 'preceding') => [-(int) $text, null],
                default => [(int) $text, null],
            };
        }, $this->all($node, 'bound'));
        $start = $bounds[0];
        $end = $bounds[1] ?? [0, null]; // ROWS n PRECEDING: up to the current row

        if ($start[1] === 'end' || $end[1] === 'start') {
            throw $this->error($node, 'A frame starts before it ends: UNBOUNDED PRECEDING first, UNBOUNDED FOLLOWING last.');
        }

        return [strtoupper($this->token($node, 'unit')->value), $start[0], $end[0]];
    }

    private function exists(Node $node, Scope $scope): Exists
    {
        $first = $node->children[0];

        if ($first instanceof Token) {
            $source = $first->name === 'name' ? $this->sourceNamed($node, $this->unquote($first->value), $scope) : $this->object($first);
            $query = $source instanceof Source ? $scope->rowsOf($source) : null;

            return $query !== null ? new Exists($query) : throw $this->error($node, 'EXISTS asks of a query or of a source attached by CORRELATE.');
        }

        $written = $this->first($first, 'query');
        $before = $this->existsSelect;
        $this->existsSelect = $this->simple($written);
        $this->namelessSelect = $this->nodes($written)[0];

        try {
            $query = $this->query($written, $scope);
        } finally {
            $this->existsSelect = $before;
        }

        return new Exists($this->asQuery($query));
    }

    /** o.count(), o.sum(o.total), o.some(…): of the rows attached by CORRELATE, or of a subquery named so. */
    private function rowsCall(Node $node, Scope $scope): Expression
    {
        $name = $this->unquote($this->tokens($node, 'name')[0]->value);
        $member = $this->nodes($node)[0];
        $rows = $scope->rowsOf($this->sourceNamed($node, $name, $scope)) ?? throw $this->error($node, sprintf(
            '"%s" is joined, its rows are those of this query: COUNT(*), SUM(…). The rows of each row are attached by CORRELATE %1$s ON ….',
            $name,
        ));

        return $this->method($rows, $this->unquote($this->token($member, 'name')->value), $member, $scope);
    }

    private function sourceNamed(Node $node, string $name, Scope $scope): Source
    {
        $sources = $scope->find($name);

        return count($sources) === 1 ? $sources[0] : throw $this->error($node, $sources === []
            ? sprintf('No source named "%s".', $name)
            : sprintf('"%s" names a source in several subqueries: use the objects or other aliases.', $name));
    }

    /** COUNT(*), SUM(x)… without an object: an aggregate of the query being written. */
    private function call(Node $node, Scope $scope): Expression
    {
        $query = $scope->query ?? throw $this->error($node, 'An aggregate without a query here: write {$query}.count(), {$query}.sum(…).');
        $function = strtolower($this->token($node, 'function')->value);
        $argument = array_values(array_filter($this->nodes($node), static fn (Node $n): bool => !in_array($n->name, ['separator', 'order', 'filter', 'withinGroup'], true)))[0] ?? null;
        $filter = $this->first($node, 'filter', false);
        $filter = $filter === null ? null : $this->expr($this->nodes($filter)[0], $scope);
        $value = $argument === null ? null : $this->expr($argument, $scope);
        $distinct = $node->get('distinct') !== null;

        $standard = ['string_agg' => "LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …)", 'group_concat' => "LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …)",
            'bool_and' => 'EVERY(x)', 'bool_or' => 'SOME(x)', 'stddev' => 'STDDEV_SAMP(x)', 'variance' => 'VAR_SAMP(x)'][$function] ?? null;

        if ($standard !== null) {
            $this->canonical($node, $standard);
        }

        $within = $this->first($node, 'withinGroup', false);

        if ($within !== null && $function !== 'listagg') {
            throw $this->error($within, 'WITHIN GROUP is for LISTAGG.');
        }

        if ($function === 'listagg') {
            if ($this->first($node, 'order', false) !== null || $node->get('separatorWord') !== null) {
                throw $this->error($node, "LISTAGG takes its order after it: LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …).");
            }

            $separator = $this->first($node, 'separator', false);
            $text = $separator === null ? new Literal('') : $this->expr($this->nodes($separator)[0], $scope);

            if (!$text instanceof Literal || !is_string($text->value)) {
                throw $this->error($node, "LISTAGG takes its separator as text: LISTAGG(x, ', ').");
            }

            $order = array_map(function (Node $item) use ($scope): Order {
                $direction = $item->get('direction');

                return new Order($this->expr($this->nodes($item)[0], $scope), $direction instanceof Token && strtolower($direction->value) === 'desc', $this->nulls($item));
            }, $within === null ? [] : $this->all($this->first($within, 'order', false), 'orderItem'));

            return new StringAgg($query, $value ?? throw $this->error($node, 'LISTAGG needs a value.'), $text->value, $order, $distinct, $filter);
        }

        // RANGE_AGG(r): the multirange of the group's ranges or multiranges (docs/ranges.md)
        if ($function === 'range_agg') {
            if ($distinct || $this->first($node, 'order', false) !== null || $this->first($node, 'separator', false) !== null) {
                throw $this->error($node, 'RANGE_AGG takes one range or multirange: no DISTINCT, ORDER BY or separator.');
            }

            $of = $value === null ? null : \EugeneErg\Preparer\Expression\RangeOf::of($value);

            return new \EugeneErg\Preparer\Expression\Aggregate\RangeAgg($query, $value ?? throw $this->error($node, 'RANGE_AGG needs a value.'),
                $of ?? throw $this->error($node, 'RANGE_AGG takes a range or a multirange.'), $filter);
        }

        if ($function === 'array_agg') {
            $order = array_map(function (Node $item) use ($scope): Order {
                $direction = $item->get('direction');

                return new Order($this->expr($this->nodes($item)[0], $scope), $direction instanceof Token && strtolower($direction->value) === 'desc', $this->nulls($item));
            }, $this->all($this->first($node, 'order', false), 'orderItem'));
            $value ?? throw $this->error($node, 'ARRAY_AGG needs a value.');

            try {
                return new ArrayAgg($query, $value, ArrayOf::ofElement($value), $order, $distinct, $filter);
            } catch (\InvalidArgumentException $e) {
                throw $this->error($node, $e->getMessage());
            }
        }

        if (in_array($function, ['string_agg', 'group_concat'], true)) {
            $separator = $this->first($node, 'separator', false);
            $text = $separator === null ? ($function === 'group_concat' ? new Literal(',') : null) : $this->expr($this->nodes($separator)[0], $scope);

            if (!$text instanceof Literal || !is_string($text->value)) {
                throw $this->error($node, 'STRING_AGG takes its separator as text: string_agg(x, \', \' ORDER BY …).');
            }

            $order = array_map(function (Node $item) use ($scope): Order {
                $direction = $item->get('direction');

                return new Order($this->expr($this->nodes($item)[0], $scope), $direction instanceof Token && strtolower($direction->value) === 'desc', $this->nulls($item));
            }, $this->all($this->first($node, 'order', false), 'orderItem'));

            return new StringAgg($query, $value ?? throw $this->error($node, 'STRING_AGG needs a value.'), $text->value, $order, $distinct, $filter);
        }

        if ($this->first($node, 'separator', false) !== null || $this->first($node, 'order', false) !== null) {
            throw $this->error($node, strtoupper($function) . ' takes one value: a separator and ORDER BY are for STRING_AGG.');
        }

        return $this->aggregate($function, $query, $value, $distinct, $node, $filter);
    }

    private function aggregate(string $function, SelectQuery $query, ?Expression $value, bool $distinct, Node $node, ?Expression $filter = null): Expression
    {
        if ($function !== 'count' && $value === null) {
            throw $this->error($node, strtoupper($function) . ' needs a value.');
        }

        if ($function === 'count') {
            return new Count($query, $value, $distinct, $filter);
        }

        $value ??= new Literal(0);

        return match ($function) {
            'sum' => new Sum($query, $value, $distinct, $filter),
            'avg' => new Avg($query, $value, $distinct, $filter),
            'min' => new Min($query, $value, false, $filter),
            'max' => new Max($query, $value, false, $filter),
            'bool_and', 'every' => new BoolAnd($query, $value, false, $filter),
            'bool_or', 'some' => new BoolOr($query, $value, false, $filter),
            'stddev', 'stddev_samp' => new StdDev($query, $value, false, $filter),
            'variance', 'var_samp' => new Variance($query, $value, false, $filter),
            default => throw $this->error($node, 'Unknown aggregate ' . $function . '.'),
        };
    }

    /** {$object} followed by .column or .method(…) */
    private function reference(Node $node, Scope $scope): Expression
    {
        $object = $this->object($this->token($node, 'object'));
        $members = $this->nodes($node);

        if ($object instanceof AbstractType) {
            return $members === [] ? $object->expression : throw $this->error($node, 'A value has no members.');
        }

        $member = $members[0] ?? throw $this->error($node, 'Write which column: {$table}.name, or a method: {$query}.count().');

        if (count($members) > 1) {
            throw $this->error($node, 'One member after an object: {$table}.name or {$query}.count().');
        }

        $name = $this->unquote($this->token($member, 'name')->value);

        if ($member->name === 'property') {
            return $this->property($object, $name, $node);
        }

        $object = $object instanceof Source ? $scope->rowsOf($object) : null;

        if ($object === null) {
            throw $this->error($node, 'Methods are called on queries and on sources attached by CORRELATE: {$query}.count().');
        }

        return $this->method($object, $name, $member, $scope);
    }

    /** (SELECT …).every(…): the query is built in this scope, so the condition sees its names. */
    private function subqueryValue(Node $node, Scope $scope): Expression
    {
        $written = $this->nodes($node)[0];
        $this->namelessSelect = $this->nodes($written)[0];
        $query = $this->asQuery($this->query($written, $scope));

        try {
            return $query->value()->expression;
        } catch (\LogicException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    private function subqueryCall(Node $node, Scope $scope): Expression
    {
        $parts = $this->nodes($node);
        $query = $this->query($parts[0], $scope);

        if (!$query instanceof SelectQuery || count($parts) !== 2 || $parts[1]->name !== 'method') {
            throw $this->error($node, 'Write one method of a query: (SELECT …).every(condition).');
        }

        return $this->method($query, $this->unquote($this->token($parts[1], 'name')->value), $parts[1], $scope);
    }

    /**
     * ST_Distance(circle, point)…: of a circle or an endless line (docs/geometry.md).
     *
     * @param list<Expression> $arguments
     */
    private function round(Node $node, string $name, array $arguments): Expression
    {
        $a = AbstractType::of($arguments[0]);
        $b = isset($arguments[1]) ? AbstractType::of($arguments[1]) : null;
        $refused = strtoupper($name) . ': a circle and an endless line meet points of a plane (docs/geometry.md).';

        if ($a instanceof \EugeneErg\Preparer\Type\CircleType && $name === 'st_area') {
            return $a->area()->expression;
        }

        if (!$a instanceof \EugeneErg\Preparer\Type\PlaneFigureType || !$b instanceof \EugeneErg\Preparer\Type\PlaneFigureType && !$b instanceof GeometryType) {
            throw $this->error($node, $refused);
        }

        try {
            return match ($name) {
                'st_distance' => $a->distance($b)->expression,
                'st_contains' => $a->contains($b)->expression,
                'st_within' => $a->within($b)->expression,
                'st_intersects' => $a->intersects($b)->expression,
                'st_dwithin' => $a->withinDistance($b, new NumericType($arguments[2]))->expression,
                default => throw $this->error($node, $refused),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->error($node, $e->getMessage());
        }
    }

    private function method(SelectQuery $object, string $name, Node $member, Scope $scope): Expression
    {
        $arguments = $this->each($this->nodes($member), $scope);

        if (strtolower($name) === 'exists') {
            return new Exists($object);
        }

        if (in_array(strtolower($name), ['every', 'some'], true)) {
            if (count($arguments) !== 1) {
                throw $this->error($member, ucfirst(strtolower($name)) . ' takes one condition.');
            }

            $condition = new BooleanType($arguments[0]);

            return (strtolower($name) === 'every' ? $object->every($condition) : $object->some($condition))->expression;
        }

        return $this->aggregate(strtolower($name), $object, $arguments[0] ?? null, false, $member);
    }

    private function property(object $object, string $name, Node $node): Expression
    {
        return match (true) {
            $object instanceof Table, $object instanceof View, $object instanceof Recursive => $object->__get($name)->expression,
            $object instanceof Unnest => ($object->column($name) ?? throw $this->error($node, sprintf('UNNEST has no column "%s".', $name)))->expression,
            $object instanceof Union => ($object->all()[$name] ?? throw $this->error($node, sprintf('The union selects no "%s".', $name)))->expression,
            $object instanceof Values => new Field($object, $name, SqlType::Unknown),
            $object instanceof UnionPart => new Field($object->union, $name, SqlType::Unknown, $object->number),
            // A second reading of a query (WITH read twice): its own column, not the first reading's sources.
            $object instanceof SelectQuery && $object->getOrigin() !== null && !$object->isHandle() => new Field(
                $object,
                $name,
                ($object->getSelect()[$name] ?? throw $this->error($node, sprintf('The query selects no "%s".', $name)))->expression->sqlType(),
            ),
            // (FROM orders o …) x: without a list x.total is o.total
            $object instanceof SelectQuery && $object->getSelect() === [] && count($object->getJoins()) === 1 => $this->property($object->getJoins()[0]->source, $name, $node),
            $object instanceof SelectQuery => ($object->getSelect()[$name] ?? throw $this->error($node, sprintf('The query selects no "%s".', $name)))->expression,
            default => throw $this->error($node, 'This object has no columns.'),
        };
    }

    /** alias.column, or column alone when the query has one table */
    private function column(Node $node, Scope $scope): Expression
    {
        $names = array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($node, 'name'));

        if (count($names) === 2 && $this->conflicting !== null && strtolower($names[0]) === 'excluded') {
            return $this->conflicting->excluded(AbstractType::of($this->property($this->conflicting->into, $names[1], $node)))->expression;
        }

        if (count($names) === 2) {
            return $this->property($this->sourceNamed($node, $names[0], $scope), $names[1], $node);
        }

        $selected = $scope->reading ? $scope->selected[strtolower($names[0])] ?? null : null;

        if ($selected !== null) {
            $own = $selected instanceof Field && strtolower($selected->name) === strtolower($names[0]);

            foreach ($own ? [] : $scope->sources as $source) {
                if (($source instanceof Table && $source->getColumns() !== [] || $source instanceof View) && isset($source->{$names[0]})
                    || array_filter($scope->selected, static fn (Expression $e): bool => in_array($names[0], Walk::columnsOf($e, $source), true)) !== []) {
                    throw $this->error($node, sprintf('"%s" is a column and a name of the select list: write source.%1$s, or name the list\'s otherwise.', $names[0]));
                }
            }

            return $selected;
        }

        if (count($scope->sources) !== 1) {
            throw $this->error($node, sprintf('Column "%s" is ambiguous here: write source.%1$s.', $names[0]));
        }

        return $this->property($scope->sources[0], $names[0], $node);
    }

    /** A :name given in the bindings, for AccessBuilder (passwords); marks it used. */
    public function binding(string $name): mixed
    {
        if (!array_key_exists($name, $this->bindings)) {
            return null;
        }

        $this->usedBindings[$name] = true;

        return $this->bindings[$name];
    }

    private function param(Node $node): Expression
    {
        $name = $this->token($node, 'param')->groups['name'] ?? '';

        if (array_key_exists($name, $this->bindings)) {
            $this->usedBindings[$name] = true;

            return new Literal($this->bindings[$name]);
        }

        return new Param($name);
    }

    // ------------------------------------------------------------ tree helpers

    public function object(Token $token): object
    {
        if (preg_match('/' . Registry::PATTERN . '/u', $token->value, $m) !== 1) {
            throw $this->error($token, 'Not an object token.');
        }

        return Registry::object((int) $m[1]);
    }

    /** @return list<Node> */
    public function nodes(Node $node): array
    {
        return array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Node));
    }

    /** @return list<Token> */
    public function tokens(Node $node, string $name): array
    {
        return array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Token && $c->name === $name));
    }

    public function token(Node $node, string $name): Token
    {
        return $this->tokens($node, $name)[0] ?? throw $this->error($node, 'Expected ' . $name . '.');
    }

    /** @return ($required is true ? Node : Node|null) */
    public function first(?Node $node, string $name, bool $required = true): ?Node
    {
        foreach ($node === null ? [] : $node->children as $child) {
            if ($child instanceof Node && $child->name === $name) {
                return $child;
            }
        }

        if ($required) {
            throw $this->error($node, 'Expected ' . $name . '.');
        }

        return null;
    }

    /** @return list<Node> */
    public function all(?Node $node, string $name): array
    {
        return $node === null ? [] : array_values(array_filter(
            $node->children,
            static fn ($c): bool => $c instanceof Node && $c->name === $name,
        ));
    }

    /** x.name or name as a whole select item: its column is called name, as in SQL. */
    private function writtenName(Node $item): ?string
    {
        $node = $this->nodes($item)[0] ?? null;

        while ($node !== null && !in_array($node->name, ['column', 'reference'], true)) {
            if ($node->name === 'subqueryValue') {
                return null;
            }

            $children = $this->nodes($node);

            if (count($children) !== 1 || $node->children !== $children && array_filter($node->children, static fn ($c): bool => $c instanceof Token) !== []) {
                return null; // an operator or a function: no name of its own
            }

            $node = $children[0];
        }

        if ($node === null) {
            return null;
        }

        $names = $node->name === 'column' ? $this->tokens($node, 'name') : $this->tokens($this->nodes($node)[0] ?? $node, 'name');

        return $names === [] ? null : $this->unquote($names[count($names) - 1]->value);
    }

    /** The name given with AS (or without it) to a select item. */
    private function nameOf(Node $node): ?string
    {
        $names = $this->tokens($node, 'name');

        return isset($names[0]) ? $this->unquote($names[0]->value) : null;
    }

    /** The alias of a source or a target: the name after it, not the table name itself. */
    private function aliasOf(Node $node): ?string
    {
        $names = $this->tokens($node, 'name');
        $first = $node->children[0];
        $alias = $first instanceof Token && $first->name === 'name' ? ($names[1] ?? null) : ($names[0] ?? null);

        return $alias === null ? null : $this->unquote($alias->value);
    }

    public function unquote(string $name): string
    {
        $first = $name[0] ?? '';

        if ($first === '`') {
            $this->canonical(null, '"name" for a quoted name');
        }

        return $first === '"' || $first === '`'
            ? str_replace($first . $first, $first, substr($name, 1, -1))
            : $name;
    }

    private function checkBindings(Node $root): void
    {
        $unused = array_diff(array_keys($this->bindings), array_keys($this->usedBindings));

        if ($unused !== []) {
            throw $this->error($root, 'Bindings not used in the string: ' . implode(', ', $unused) . '.');
        }
    }

    public function error(Node|Token|null $at, string $message): SyntaxException
    {
        return SyntaxException::at($this->subject, $at->offset ?? 0, $message);
    }
}
