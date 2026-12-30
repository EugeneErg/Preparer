<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Expression\Function\RowValue;
use EugeneErg\Preparer\Type\RowsType;
use EugeneErg\Preparer\Query\Shape;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\Join;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * SELECT, its parts, UNION of them.
 *
 * @internal
 */
final class QueryBuilder
{
    /** The SELECT written in EXISTS (…), its list of 1 or * not read. */
    public ?Node $existsSelect = null;

    /** The SELECT of IN (SELECT …): nobody reads its columns by name. */
    public ?Node $namelessSelect = null;

    /** @var array{Rows, Shape}|null the last list with arrays inside its rows, and its query: it is to be the query that is run */
    private ?array $shaped = null;

    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /** A query to run, and any other that has its own list. */
    public function topQuery(Node $node): SelectQuery
    {
        return $this->selection($this->asQuery($this->query($node, null)), $node);
    }

    /** What is read of the rows is said: a query to run, a view, a loop. */
    public function selection(Rows $query, Node $at): SelectQuery
    {
        $shape = $this->shaped !== null && $this->shaped[0] === $query ? $this->shaped[1] : null;

        if ($shape !== null) {
            $this->shaped = null;
        }

        return $query->getSelect() !== [] ? SelectQuery::of($query, $shape) : throw $this->tree->error(
            $at,
            'Which columns? Write SELECT …. Rows without a list are read by another query: Sql::rows(\'FROM orders o WHERE …\').',
        );
    }

    /** Arrays inside a row are for who reads the result: inside a query, a part of UNION, INSERT … SELECT there is none. */
    public function checkShaped(Node $at): void
    {
        if ($this->shaped !== null) {
            throw $this->notInside($at);
        }
    }

    private function notInside(Node $at): SyntaxException
    {
        return $this->tree->error($at, 'ROW (…) of a list is an array inside a row of the result: only in the list of the query itself (docs/nested.md).');
    }

    public function query(Node $node, ?Scope $outer): Rows|Union
    {
        $pushed = $this->builder->with->pushWith($this->tree->first($node, 'with', false));

        try {
            $query = $this->setOf($node, $outer);
            $this->builder->with->checkRead($pushed);

            return $query;
        } finally {
            $this->builder->with->popWith($pushed);
        }
    }

    /** Where a query is needed and a union is given: SELECT * FROM (… UNION …). */
    public function asQuery(Rows|Union $source): Rows
    {
        return $source instanceof Rows ? $source : (new Rows())->from($source)->listed($source->all());
    }

    private function setOf(Node $node, ?Scope $outer): Rows|Union
    {
        $parts = [$this->tree->nodes($node)[$this->tree->first($node, 'with', false) === null ? 0 : 1]];
        $operators = [];

        foreach ($this->tree->all($node, 'union') as $union) {
            $parts[] = $this->tree->nodes($union)[0];
            $op = ($token = $union->get('op')) instanceof Token ? strtoupper(trim($token->value)) : 'UNION';
            $operators[] = [$op, $union->get('all') === null];
        }

        $operator = $operators[count($operators) - 1][0] ?? 'UNION';
        $tail = $this->tree->first($node, 'tail', false);
        $tail = $tail !== null && $tail->children !== [] ? $tail : null;

        if (count($parts) === 1) {
            if ($parts[0]->name === 'select') {
                return $this->select($parts[0], $outer);
            }

            $inner = $parts[0]->name === 'valuesQuery'
                ? $this->builder->sources->valuesQuery($parts[0], $outer)
                : $this->query($this->tree->nodes($parts[0])[0], $outer);

            return $tail === null ? $inner : $this->ordered($inner, $tail, $outer);
        }

        $queries = [];
        $last = count($parts) - 1;

        foreach ($parts as $i => $part) {
            if ($part->name === 'valuesQuery') {
                $queries[] = $this->builder->sources->valuesQuery($part, $outer);
                continue;
            }

            if ($part->name === 'part') {
                $queries[] = $this->asQuery($this->query($this->tree->nodes($part)[0], $outer));
                continue;
            }

            $own = $this->tree->first($part, 'order', false) !== null || $part->get('limit') !== null || $part->get('offset') !== null;

            if ($this->tree->first($part, 'lock', false) !== null) {
                throw $this->tree->error($part, sprintf('Rows of %s are not locked: FOR … is of one SELECT.', $operator));
            }

            if ($own && $i !== $last) {
                throw $this->tree->error($part, sprintf('ORDER BY and LIMIT stand after the last SELECT and are of the whole %s; for one part put it into brackets: (SELECT … LIMIT 1).', $operator));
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

            $queries[] = $query->listed($select);
        }

        $queries = $this->aligned($queries, $parts, array_values(array_filter($operators, static fn (array $o): bool => $o[0] !== 'UNION' || $o[1]))[0][0] ?? 'UNION', array_filter($operators, static fn (array $o): bool => $o[1]) !== []);
        $union = $this->joined($queries, $operators);

        return $tail === null ? $union : $this->ordered($union, $tail, $outer);
    }

    /**
     * a UNION b INTERSECT c: INTERSECT first, then the others from left to right, as the standard has it. Neighbours of
     * one kind are one union.
     *
     * @param non-empty-list<Rows> $queries
     * @param list<array{string, bool}> $operators what stands between them, and whether it is DISTINCT
     */
    private function joined(array $queries, array $operators): Rows|Union
    {
        foreach ([['INTERSECT'], ['UNION', 'EXCEPT']] as $now) {
            $result = [[$queries[0]]];
            $by = [null];
            $between = [];

            foreach ($operators as $i => $operator) {
                $last = count($result) - 1;

                if (!in_array($operator[0], $now, true)) {
                    $result[] = [$queries[$i + 1]];
                    $by[] = null;
                    $between[] = $operator;
                    continue;
                }

                if ($by[$last] !== null && $by[$last] !== $operator) {
                    $result[$last] = [$this->asQuery($this->together($result[$last], $by[$last]))];
                }

                $result[$last][] = $queries[$i + 1];
                $by[$last] = $operator;
            }

            $done = array_map(fn (array $of, ?array $operator): Rows|Union => $operator === null ? $of[0] : $this->together($of, $operator), $result, $by);
            $operators = $between;

            if (count($done) === 1) {
                return $done[0];
            }

            $queries = array_map($this->asQuery(...), $done);
        }

        return $queries[0];
    }

    /**
     * @param list<Rows> $queries
     * @param array{string, bool} $operator
     */
    private function together(array $queries, array $operator): Union
    {
        [$name, $distinct] = $operator;
        $parts = array_map(static fn (Rows $q): SelectQuery => SelectQuery::of($q), $queries);

        return match ($name) {
            'INTERSECT' => Union::intersect($distinct, ...$parts),
            'EXCEPT' => Union::except($distinct, ...$parts),
            default => new Union($distinct, ...$parts),
        };
    }

    /**
     * The columns of a set of queries go by their places and are named by the first, as the standard has it: a part
     * whose names differ is read through a query that names them so.
     *
     * @param non-empty-list<Rows> $queries
     * @param non-empty-list<Node> $parts
     * @return non-empty-list<Rows>
     */
    private function aligned(array $queries, array $parts, string $operator, bool $distinct): array
    {
        // FROM users UNION FROM archive: the columns of the tables, where they are known
        foreach ($queries as $i => $query) {
            $source = count($query->getJoins()) === 1 ? $query->getJoins()[0]->source : null;

            if ($source !== null && $query->getSelect() === []) {
                $list = [];

                foreach ($this->builder->names->known($source) ?? [] as $name) {
                    $list[$name] = AbstractType::of($this->builder->names->property($source, $name, $parts[0]));
                }

                $queries[$i] = $query->listed($list);
            }
        }

        $names = array_keys($queries[0]->getSelect());

        // each would be of its own count of columns
        if ($names === [] && ($operator !== 'UNION' || $distinct)) {
            throw $this->tree->error($parts[0], sprintf('%s compares whole rows, and which columns they have is not known: name them, SELECT a, b FROM …, or describe the tables.', $operator));
        }

        foreach ($queries as $i => $query) {
            $select = $query->getSelect();

            if (count($select) !== count($names)) {
                throw $this->tree->error($parts[$i], sprintf(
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
    private function ordered(Rows|Union $source, Node $tail, ?Scope $outer): Rows
    {
        $this->paging($tail);
        $query = $this->empty($tail)->from($source);
        $all = $source instanceof Union ? $source->all() : $source->getSelect();
        $scope = new Scope($query, $outer);
        $this->builder->names->written($query, $scope);
        $scope->add($source, null);

        foreach ($all as $name => $value) {
            $scope->selected[strtolower((string) $name)] = $value->expression;
            $scope->list[] = $value->expression;
        }

        $this->orderBy($tail, $query, $scope);

        return $query->listed($all);
    }

    private function empty(Node $node, bool $unordered = false): Rows
    {
        return new Rows(
            $node->get('distinct') !== null && $this->tree->first($node, 'distinctOn', false) === null,
            !$unordered && ($limit = $node->get('limit')) instanceof Token ? $this->tree->rowCount($limit) : null,
            !$unordered && ($offset = $node->get('offset')) instanceof Token ? $this->tree->rowCount($offset) : 0,
            !$unordered && $node->get('ties') !== null,
        );
    }

    private function orderBy(Node $node, Rows $query, Scope $scope): void
    {
        foreach ($this->tree->all($this->tree->first($node, 'order', false), 'orderItem') as $order) {
            $direction = $order->get('direction');
            $query->orderBy(
                AbstractType::of($this->byName($this->tree->nodes($order)[0], $scope, true)),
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
        if (($ties = $node->get('ties')) instanceof Token && $this->tree->first($node, 'order', false) === null) {
            throw $this->tree->error($ties, 'WITH TIES takes the rows equal to the last one by ORDER BY: write it.');
        }

        $word = $node->get('limitWord');
        $limits = $this->tree->tokens($node, 'limit');

        if (count($limits) > 1) {
            throw $this->tree->error($node, 'LIMIT and FETCH FIRST are the same: write one of them.');
        }

        if ($word instanceof Token) {
            return;
        }

        $offset = $node->get('offset');
        $rows = array_map(static fn (Token $t): string => strtolower($t->value), $this->tree->tokens($node, 'rows'));
        $first = $node->get('first');

        if (($offset instanceof Token && count($rows) < ($first instanceof Token ? 2 : 1))
            || $rows !== [] && in_array('row', $rows, true) && !($first instanceof Token && end($rows) === 'row' && ($limits[0]->value ?? '') === '1' && !in_array('row', array_slice($rows, 0, -1), true))
            || ($first instanceof Token && strtolower($first->value) === 'next') || $node->get('bracket') !== null) {
            $this->tree->canonical($offset ?? $first, 'OFFSET n ROWS FETCH FIRST n ROWS ONLY');
        }
    }

    /**
     * @param list<array{AbstractType, ?string}>|null $items receives the select list, for the caller to give it (INSERT … SELECT)
     * @param-out list<array{AbstractType, ?string}>|null $items
     * @param bool $unordered its ORDER BY and LIMIT are of the union it ends
     */
    public function select(Node $node, ?Scope $outer, ?array &$items = null, bool $unordered = false): Rows
    {
        $this->paging($node);
        $query = $this->empty($node, $unordered);
        $scope = new Scope($query, $outer);
        $this->builder->names->written($query, $scope);
        $exists = $node === $this->existsSelect;

        $this->builder->sources->sources($node, $scope, static fn (Source $s, ?BooleanType $on, JoinType $t) => $query->from($s, $on, $t));

        if (($windows = $this->tree->first($node, 'windows', false)) !== null) {
            $this->builder->calls->windows($windows, $query, $scope);
        }

        $list = [];

        // * and 1 in EXISTS (SELECT * …) say nothing: there is a row, or there is none
        foreach ($this->items($this->tree->first($node, 'items', false), $scope, $exists, array_values(array_map(
            static fn (Join $j): Source => $j->source,
            array_filter($query->getJoins(), static fn (Join $j): bool => $j->type !== JoinType::Correlate),
        ))) as $item) {
            if (!$exists || is_array($item[0]) || !$item[0]->expression instanceof Literal) {
                $list[] = $item;
            }
        }

        if ($items !== null) {
            $items = array_map(fn (array $item): array => [$item[0] instanceof AbstractType ? $item[0] : throw $this->notInside($node), $item[1]], $list);
        } else {
            $selected = $this->selected($list, $node);
        }

        // the names of the list, for WHERE, GROUP BY, HAVING and ORDER BY
        foreach ($list as [$value, $alias]) {
            $scope->list[] = is_array($value) ? new RowValue(...array_map(static fn (AbstractType $v): Expression => $v->expression, array_values(Shape::of($value)->values))) : $value->expression;

            if ($alias !== null && !is_array($value)) {
                $scope->selected[strtolower($alias)] = $value->expression;
            }
        }

        if (($where = $this->tree->first($node, 'where', false)) !== null) {
            $scope->reading = $scope->again = $scope->columnsFirst = true;
            $query->where($this->builder->expressions->condition($where, $scope));
            $scope->reading = $scope->again = $scope->columnsFirst = false;
        }

        if (($group = $this->tree->first($node, 'group', false)) !== null) {
            $values = fn (Node $n): array => array_map(fn (Node $e): AbstractType => AbstractType::of($this->byName($e, $scope, false)), $this->tree->nodes($n));
            $groups = $this->tree->nodes($group);
            $grouping = static fn (Node $n): bool => $n->name === 'rollup' || $n->name === 'sets';

            if ($group->get('withRollup') !== null) {
                if (array_filter($groups, $grouping) !== []) {
                    throw $this->tree->error($group, 'WITH ROLLUP rolls up plain values: beside others write ROLLUP (…) alone.');
                }

                $query->groupByRollup(...$values($group));
                $groups = [];
            }

            foreach ($groups as $one) {
                $steps = $grouping($one) ? array_map($values, $this->tree->nodes($one)) : [];

                match (true) {
                    $one->name === 'sets' => $query->groupingSets(...$steps),
                    $one->name === 'rollup' && strtolower($this->tree->token($one, 'mode')->value) === 'cube' => $query->groupByCube(...$steps),
                    $one->name === 'rollup' => $query->groupByRollup(...$steps),
                    default => $query->groupBy(AbstractType::of($this->byName($one, $scope, false))),
                };
            }
        }

        if (($having = $this->tree->first($node, 'having', false)) !== null) {
            $scope->reading = $scope->again = true;
            $query->having($this->builder->expressions->condition($having, $scope));
            $scope->reading = $scope->again = false;
        }

        if (!$unordered) {
            $this->orderBy($node, $query, $scope);
        }

        if (($lock = $this->tree->first($node, 'lock', false)) !== null) {
            $this->lock($lock, $query, $scope);
        }

        if (($on = $this->tree->first($node, 'distinctOn', false)) !== null) {
            $query->distinctOn(...array_map(fn (Node $e): AbstractType => AbstractType::of($this->byName($e, $scope, true)), $this->tree->nodes($on)));

            try {
                $query->orderOfFirst();
            } catch (\LogicException $e) {
                throw $this->tree->error($on, $e->getMessage());
            }
        }

        if (($selected ?? []) === []) {
            return $query;
        }

        $shape = Shape::of($selected);
        $listed = $query->listed($shape->values);

        if (!$shape->isFlat) {
            $this->checkShaped($node);
            $this->shaped = [$listed, $shape];
        }

        return $listed;
    }

    /**
     * The columns of a list, * and u.* written out: value, its name, null for a computed one without.
     *
     * @param list<Source> $all what * alone is of: the sources of FROM and JOIN — the rows of CORRELATE are many to a row
     * @return list<array{AbstractType|array<string, mixed>, ?string}>
     */
    public function items(?Node $items, Scope $scope, bool $exists, array $all): array
    {
        $result = [];

        foreach ($items === null ? [] : $this->tree->nodes($items) as $item) {
            if ($item->name !== 'star') {
                // total * 2 AS d, d + 1 AS e: a name of the list is read by what stands after it
                $scope->reading = $scope->again = $scope->columnsFirst = true;
                $of = $this->tree->nodes($item)[0];
                $value = in_array($of->name, ['arrayOf', 'listOf'], true) ? $this->inside($of, $scope, $all) : AbstractType::of($this->builder->expressions->expr($of, $scope));
                $scope->reading = $scope->again = $scope->columnsFirst = false;
                $name = $this->tree->nameOf($item) ?? (is_array($value) || $value instanceof RowsType ? null : $this->tree->writtenName($item) ?? ($value->expression instanceof Field ? $value->expression->name : null));
                $result[] = [$value, $name];

                if ($name !== null && !is_array($value)) {
                    $scope->selected[strtolower($name)] ??= $value->expression;
                }
                continue;
            }

            if ($exists) {
                continue;
            }

            $object = $item->get('object');
            $name = $this->tree->nameOf($item);
            $of = $object instanceof Token ? $this->builder->names->meant($item, $this->tree->object($object), $scope) : ($name === null ? null : $this->builder->names->sourceNamed($item, $name, $scope));

            if ($of !== null && !$of instanceof Source) {
                throw $this->tree->error($item, 'x.* takes a source.');
            }

            if ($of === null && $all === []) {
                throw $this->tree->error($item, 'SELECT * is of what FROM has, and there is no FROM.');
            }

            // of USING: one column of both, before the others, as the standard has it
            foreach ($of === null ? $scope->common : [] as $common) {
                $result[] = [AbstractType::of($common->value), $common->name];
            }

            foreach ($of === null ? $all : [$of] as $source) {
                foreach ($this->allColumns($source, $item) as $column => $value) {
                    if ($of !== null || !in_array($source, ($scope->common[strtolower((string) $column)] ?? null)->of ?? [], true)) {
                        $result[] = [$value, (string) $column];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * ROW(u.id, u.name): an array; o.list(o.id, o.total): the rows of o, attached by CORRELATE.
     *
     * @param list<Source> $all
     *
     * @return RowsType|array<string, mixed>
     */
    private function inside(Node $node, Scope $scope, array $all): RowsType|array
    {
        $object = $node->get('object');
        $names = $this->tree->tokens($node, 'name');
        [$source, $rows] = match (true) {
            $node->name === 'arrayOf' => [null, null],
            $object instanceof Token => [$of = $this->builder->names->meant($node, $this->tree->object($object), $scope), $of instanceof Rows ? $of : null],
            count($names) === 2 => $this->builder->names->sourceInside($node, $this->tree->unquote($names[0]->value), $this->tree->unquote($names[1]->value), $scope),
            default => [$this->builder->names->sourceNamed($node, $this->tree->unquote($names[0]->value), $scope), null],
        };
        $rows = $source instanceof Source ? $rows ?? $scope->rowsOf($source) : null;

        if ($node->name === 'listOf' && $rows === null) {
            throw $this->tree->error($node, 'list(…) is of rows attached by CORRELATE orders o ON …: those of each row.');
        }

        $values = $this->selected($this->items($this->tree->first($node, 'items'), $scope, false, $source instanceof Source ? [$source] : $all), $node);

        return $rows === null ? $values : $rows->list($values);
    }

    /** @return array<string, AbstractType> */
    private function allColumns(Source $source, Node $at): array
    {
        $names = $this->builder->names->known($source);

        if ($names === null) {
            if ($source instanceof Table) {
                try {
                    $source->all(); // says how to describe it
                } catch (\InvalidArgumentException $e) {
                    throw $this->tree->error($at, $e->getMessage());
                }
            }

            throw $this->tree->error($at, 'What * stands for is not known here: name the columns.');
        }

        $all = [];

        foreach ($names as $name) {
            $all[(string) $name] = AbstractType::of($this->builder->names->property($source, (string) $name, $at));
        }

        return $all;
    }

    /**
     * @param list<array{AbstractType|array<string, mixed>, ?string}> $list
     * @return array<string, AbstractType|array<string, mixed>>
     */
    public function selected(array $list, Node $at): array
    {
        $select = [];

        foreach ($list as [$value, $name]) {
            $name ??= $at === $this->namelessSelect ? 'c' . (count($select) + 1) : throw $this->tree->error($at, 'A computed column needs a name: write … AS name.');

            if (isset($select[$name])) {
                throw $this->tree->error($at, sprintf('Two columns are named "%s", a row has one: write … AS another name.', $name));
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
        $bare = $this->tree->unwrap($node);
        $names = $bare->name === 'column' ? $this->tree->tokens($bare, 'name') : [];
        $name = count($names) === 1 ? strtolower($this->tree->unquote($names[0]->value)) : null;

        if ($order && $name !== null && isset($scope->selected[$name])) {
            return $scope->selected[$name];
        }

        // GROUP BY 1, ORDER BY 1: the first column of the list, as the standard had it and both databases read it
        if ($bare->name === 'number') {
            return $scope->list[(int) trim($bare->text) - 1]
                ?? throw $this->tree->error($node, sprintf('The select list has no column number %s.', trim($bare->text)));
        }

        $scope->reading = true;

        try {
            return $this->builder->expressions->expr($node, $scope);
        } finally {
            $scope->reading = false;
        }
    }

    private function lock(Node $node, Rows $query, Scope $scope): void
    {
        $mode = (string) preg_replace('/\s+/', ' ', strtoupper($this->tree->token($node, 'mode')->value));
        $wait = $node->get('wait');
        $of = [];

        foreach (($list = $this->tree->first($node, 'of', false)) === null ? [] : $list->children as $target) {
            if (!$target instanceof Token) {
                continue;
            }

            if ($target->name === 'object') {
                $source = $this->builder->names->meant($node, $this->tree->object($target), $scope);
                $of[] = $source instanceof Source ? $source : throw $this->tree->error($target, 'FOR … OF takes sources.');
                continue;
            }

            $found = $scope->find($this->tree->unquote($target->value));
            $of[] = count($found) === 1 ? $found[0] : throw $this->tree->error($target, sprintf('No source named "%s".', $target->value));
        }

        $query->lock(
            LockMode::from(trim($mode)),
            $wait instanceof Token ? LockWait::from((string) preg_replace('/\s+/', ' ', strtoupper(trim($wait->value)))) : LockWait::Wait,
            ...$of,
        );
    }

    /** The one SELECT of a query that is nothing more; null for WITH, a union, brackets. */
    public function simple(Node $query): ?Node
    {
        $nodes = $this->tree->nodes($query);

        return $nodes[0]->name === 'select' && $this->tree->all($query, 'union') === [] ? $nodes[0] : null;
    }
}
