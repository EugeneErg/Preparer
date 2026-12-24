<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\OnConflict;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use LogicException;

/**
 * INSERT, UPDATE, DELETE.
 *
 * @internal
 */
final class Changes
{
    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    public function insert(InsertQuery $insert): Plain\Insert
    {
        $into = $insert->into;
        $set = $insert->getSet();
        $rows = $this->valuesRows($insert);
        $source = $insert->source;
        $selectsItself = $set === [] && $source instanceof SelectQuery;
        $names = array_map('strval', match (true) {
            $selectsItself => array_keys($source->getSelect()),
            $set === [] && $source instanceof Values => $source->columns,
            default => array_keys($set),
        });

        if ($source === null) {
            $rows = [self::expressions($set)];
        }

        if ($rows !== null) {
            $scope = $this->unwinding->tree->tree(self::withSubqueries(new Rows(), array_merge(...$rows)));
            $body = array_map(fn (array $row): array => array_map(
                fn (string $column, Expression $value): Plain\Value => $this->unwinding->values->at($scope, Into::into($into, $column, $value)),
                $names,
                $row,
            ), $rows);
        } elseif ($selectsItself) {
            // INSERT INTO t (cols) SELECT …: the query's own select list, named after the columns.
            $body = $this->unwinding->queries->build($this->unwinding->tree->tree($source->query));
        } else {
            $list = [];

            foreach ($set as $column => $value) {
                $list[$column] = AbstractType::of(Into::into($into, (string) $column, $value->expression));
            }

            // the very select of these rows: its order is the order they are inserted in, and numbered
            $rows = $source instanceof Rows ? $source : (new Rows())->from($source instanceof Source ? $source : throw new LogicException('An insert without rows.'));
            $body = $this->unwinding->queries->build($this->unwinding->tree->tree($rows->listed($list)));
        }

        $returning = [];

        if ($insert->getReturning() !== []) {
            $scope = $this->unwinding->tree->tree(self::withSubqueries((new Rows())->from($into), self::expressions($insert->getReturning())));
            // a subquery may have a column of the same name
            $scope->children[0]->place = $scope->source instanceof Rows && $scope->source->getSelect() !== [] ? new Plain\Place(null, $into) : new Plain\Place();
            $returning = array_map(fn (AbstractType $v): Plain\Value => $this->unwinding->values->at($scope, $v->expression), $insert->getReturning());
        }

        return new Plain\Insert($into, $names, $body, $insert->getOnConflict() === null ? null : $this->conflict($into, $insert->getOnConflict()), $returning, $insert->getOverriding());
    }

    /**
     * Through the same placement as a SELECT of both tables: its list holds every value of the clauses, so what a
     * subquery of USING has to give is asked of it.
     */
    public function merge(MergeQuery $merge): Plain\Merge
    {
        if ($merge->getClauses() === []) {
            throw new LogicException('A MERGE without WHEN does nothing.');
        }

        $list = [];

        foreach ($merge->getClauses() as $i => $clause) {
            if ($clause->when !== null) {
                $list["w$i"] = $clause->when;
            }

            foreach ($clause->set ?? [] as $column => $value) {
                $list["v$i.$column"] = AbstractType::of(Into::into($merge->into, (string) $column, $value->expression));
            }
        }

        $select = $this->unwinding->queries->build($this->unwinding->tree->tree((new Rows())->from($merge->into)->from($merge->using, $merge->on)->listed($list)));

        if (count($select->from) !== 2 || $select->from[0]->source !== $merge->into || $select->where !== [] || $select->from[1]->lateral) {
            throw new PlacementException(PlacementError::JoinTypeNotSupported, 'MERGE is of two sources: put what it needs into the query of USING.');
        }

        $clauses = [];

        foreach ($merge->getClauses() as $i => $clause) {
            $set = $clause->set === null ? null : [];

            foreach ($clause->set ?? [] as $column => $_) {
                $set[$column] = $select->list["v$i.$column"];
            }

            $clauses[] = new Plain\MergeWhen($clause->matched, $select->list["w$i"] ?? null, $set, $clause->nothing);
        }

        return new Plain\Merge($merge->into, $select->from[0]->place, $select->from[1], $clauses);
    }

    private function conflict(Table $into, OnConflict $conflict): Plain\Conflict
    {
        $child = $this->unwinding->apart();
        $scope = $child->tree->tree(self::withSubqueries((new Rows())->from($into), self::expressions($conflict->set ?? [])));
        $place = $scope->children[0]->place = new Plain\Place(null, $into);

        return new Plain\Conflict(
            $conflict->columns,
            $place,
            $conflict->set === null ? null : $child->changes->assignments($scope, $into, $conflict->set),
            $conflict->where === null ? null : $child->values->at($scope, $conflict->where->expression),
        );
    }

    /**
     * @param array<string, AbstractType> $set
     *
     * @return array<string, Plain\Value>
     */
    public function assignments(Node $scope, Table $target, array $set): array
    {
        $values = [];

        foreach ($set as $column => $value) {
            $values[$column] = $this->unwinding->values->at($scope, Into::into($target, (string) $column, $value->expression));
        }

        return $values;
    }

    /**
     * UPDATE / DELETE through the same placement as SELECT (docs/placement.md, §8). The target is the
     * first source of a query. An Inner source whose values are used (set, returning) becomes a scalar
     * subquery per target row — the database itself fails if there is more than one candidate — plus
     * EXISTS on it, so that rows without a match stay untouched, as with a join. Inner sources only
     * filtered on become one EXISTS (…). Correlate sources are scalar subqueries.
     */
    public function modify(ModifyingQuery $statement): Plain\Modify
    {
        $set = $statement instanceof UpdateQuery ? $statement->getSet() : null;
        $order = array_map(static fn (Order $o): Expression => $o->value, $statement->getOrderBy());
        $read = [...self::expressions($set ?? []), ...self::expressions($statement->getReturning()), ...$order];
        $used = [];

        foreach (array_merge([], ...array_map(static fn (Expression $e): array => Walk::sources($e), $read)) as $source) {
            $used[spl_object_id($source)] = true;
        }

        $root = (new Rows())->from($statement->target);
        $filter = new Rows();
        /** @var array<int, Rows> $owners source id => the query its conditions go to */
        $owners = [];
        $dropped = [];

        foreach ($statement->getJoins() as $join) {
            $on = $join->on === null ? null : new BooleanType($join->on);
            $sources = Walk::subtreeSources($join->source);
            $isValue = array_filter($sources, static fn (Source $s): bool => isset($used[spl_object_id($s)])) !== [];

            if ($join->type === JoinType::Inner && $isValue) {
                $owner = (new Rows())->from($join->source, $on);
                $root->from($owner, joinType: JoinType::Correlate)->where($owner->exists());
            } elseif ($join->type === JoinType::Correlate || $join->type === JoinType::Left && $isValue) {
                // of LEFT JOIN too: its value, NULL where there is no row
                $owner = $root;
                $root->from($join->source, $on, JoinType::Correlate);
            } elseif ($join->type === JoinType::Left && $on !== null && self::unmatched($statement, $join->source, $on)) {
                $root->where((new Rows())->from($join->source, $on)->exists()->not());
                $dropped[] = $join->source;
                continue;
            } elseif (in_array($join->type, [JoinType::Inner, JoinType::Left], true)) {
                $owner = $filter;

                // a row to join to: the target is outside
                if ($join->type === JoinType::Left && $filter->getJoins() === []) {
                    $filter->from(new Values(['one' => 1]));
                }

                $filter->from($join->source, $on, $join->type);
            } else {
                throw new PlacementException(PlacementError::JoinTypeNotSupported, sprintf('%s JOIN in UPDATE/DELETE.', strtoupper($join->type->value)));
            }

            foreach ($sources as $source) {
                $owners[spl_object_id($source)] = $owner;
            }
        }

        // A condition goes where its sources are: the filter wins, then a value source, then the target.
        $where = array_map(static fn (Expression $e): BooleanType => new BooleanType($e), array_merge([], ...array_map(static fn (BooleanType $w): array => Walk::conjuncts($w->expression), $statement->getWhere())));

        foreach ($dropped === [] ? $statement->getWhere() : $where as $condition) {
            if (array_filter(Walk::sources($condition->expression), static fn (Source $s): bool => in_array($s, $dropped, true)) !== []) {
                continue; // u.id IS NULL: said by NOT EXISTS
            }

            $targets = array_map(
                static fn (Source $s): ?Rows => $owners[spl_object_id($s)] ?? null,
                Walk::sources($condition->expression),
            );
            $owner = in_array($filter, $targets, true) ? $filter : (array_values(array_filter($targets))[0] ?? $root);
            $owner->where($condition);
        }

        if ($filter->getJoins() !== []) {
            $root->where($filter->exists());
        }

        $scope = $this->unwinding->tree->tree(self::withSubqueries($root, [...self::expressions($set ?? []), ...self::expressions($statement->getReturning()), ...$order]), $read);

        foreach ($scope->children as $child) {
            if ($child->joinType === JoinType::Correlate) {
                $child->inline = true; // one value per target row: a scalar subquery
            }
        }

        $set = $set === null ? null : $this->assignments($scope, $statement->target, $set);
        $returning = array_map(fn (AbstractType $v): Plain\Value => $this->unwinding->values->at($scope, $v->expression), $statement->getReturning());

        $orderBy = $this->unwinding->values->orders($scope, $statement->getOrderBy());

        return new Plain\Modify(
            $statement->target,
            $scope->children[0]->place,
            $set,
            $this->unwinding->queries->build($scope, static fn (): array => [], true)->where,
            $returning,
            $orderBy,
            $statement->limit,
        );
    }

    /**
     * LEFT JOIN u ON u.id = t.user_id … WHERE u.id IS NULL: all that is asked of u is that there is none — NOT EXISTS, which
     * the databases find by a join of their own.
     */
    private static function unmatched(ModifyingQuery $statement, Source $source, BooleanType $on): bool
    {
        // columns that are not NULL in a row that is found: compared in ON, or never NULL
        $keys = $source instanceof Table ? array_filter($source->getColumns(), static fn (Column $c): bool => !$c->nullable || $c->primaryKey) : [];

        foreach (Walk::conjuncts($on->expression) as $condition) {
            $compared = $condition instanceof Equals || $condition instanceof NotEquals || $condition instanceof Less || $condition instanceof LessOrEquals
                || $condition instanceof Greater || $condition instanceof GreaterOrEquals;

            foreach ($compared ? $condition->arguments->toArray() : [] as $side) {
                if ($side instanceof Field && $side->source === $source) {
                    $keys[$side->name] = true;
                }
            }
        }

        $reads = static fn (Expression $e): bool => Walk::columnsOf($e, $source) !== [];

        // another join stands on it, or it on another
        foreach ($statement->getJoins() as $join) {
            if ($join->source !== $source && ($join->on !== null && $reads($join->on) || array_filter(Walk::subtreeExpressions($join->source), $reads) !== [])
                || $join->source !== $source && array_intersect(array_map(static fn (Source $s): int => spl_object_id($s), Walk::sources($on->expression)), array_map(static fn (Source $s): int => spl_object_id($s), Walk::subtreeSources($join->source))) !== []) {
                return false;
            }
        }

        $asked = false;

        foreach (array_merge([], ...array_map(static fn (BooleanType $w): array => Walk::conjuncts($w->expression), $statement->getWhere())) as $condition) {
            if (!$reads($condition)) {
                continue;
            }

            $of = $condition instanceof IsNull ? $condition->arguments->toArray()[0] : null;

            if (!$of instanceof Field || !isset($keys[$of->name])) {
                return false;
            }

            $asked = true;
        }

        return $asked;
    }

    /**
     * @param array<AbstractType> $values
     *
     * @return list<Expression>
     */
    private static function expressions(array $values): array
    {
        return array_map(static fn (AbstractType $v): Expression => $v->expression, array_values($values));
    }

    /**
     * The rows of an insert from Values, cell by cell in the order of the inserted columns — when each
     * value is a column of those Values or reads nothing; null otherwise (INSERT … SELECT then).
     *
     * @return list<list<Expression>>|null
     */
    private function valuesRows(InsertQuery $insert): ?array
    {
        $values = $insert->source;

        if (!$values instanceof Values) {
            return null;
        }

        $set = $insert->getSet() !== [] ? $insert->getSet() : array_combine(
            $values->columns,
            array_map(static fn (string $c): AbstractType => AbstractType::of(new Field($values, $c, SqlType::Unknown)), $values->columns),
        );

        foreach ($set as $value) {
            $expression = $value->expression;

            if (!($expression instanceof Field && $expression->source === $values) && Walk::sources($expression) !== []) {
                return null;
            }
        }

        return array_map(static fn (array $row): array => array_values(array_map(
            static function (AbstractType $value) use ($row, $values): Expression {
                $expression = $value->expression;

                if (!$expression instanceof Field || $expression->source !== $values) {
                    return $expression;
                }

                $cell = $row[$expression->name];

                return $cell instanceof AbstractType ? $cell->expression : new Literal($cell);
            },
            $set,
        )), $values->rows);
    }

    /**
     * The subqueries of values written outside the query itself (VALUES, SET) get their nodes as those of its select list.
     *
     * @param array<Expression> $values
     */
    private static function withSubqueries(Rows $query, array $values): Rows
    {
        $select = [];

        foreach (array_values($values) as $i => $value) {
            if (Walk::subqueries($value) !== []) {
                $select['v' . $i] = AbstractType::of($value);
            }
        }

        return $query->listed($select);
    }
}
