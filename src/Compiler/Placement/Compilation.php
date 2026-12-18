<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Ddl\DdlRenderer;
use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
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
use EugeneErg\Preparer\Expression\Function\FunctionCall;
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
use EugeneErg\Preparer\Expression\Function\Operator;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Query\OnConflict;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Source\Cte;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use InvalidArgumentException;
use LogicException;

/**
 * One run of the compiler: builds the tree, places every expression (docs/placement.md, §3)
 * and assembles the SQL in the given dialect.
 *
 * Order matters: a query first resolves everything it needs (select, from/on, where, group by, having,
 * order by) — that registers the values its subqueries must lift — and only then renders the bodies of
 * its subqueries, dependents before the branches they depend on.
 *
 * @internal
 */
final class Compilation
{
    private const PARAM = "\0";

    private int $aliasCounter = 0;

    /** @var array<int, Node> source id => node, for the original tree */
    private array $nodes = [];

    /** @var list<int|float|string|bool|null|Param> */
    private array $params = [];

    /** @var array<string, SqlType> result columns: alias => type */
    private array $columns = [];

    /** @var array<string, Node> "query id:context id" => copy made for an aggregate */
    private array $copies = [];

    /** The compilation of the whole statement, when this one compiles a WITH entry of it. */
    private ?self $root = null;

    /** @var array<int, array{string, string|null, list<string>}> definition id => [name, body (null while compiled), columns], dependencies first */
    private array $ctes = [];

    private int $cteCounter = 0;

    private bool $recursive = false;

    /** In an upsert's update: how the new row's column is written (sprintf with the quoted column). */
    private ?string $excluded = null;

    /**
     * @param bool $inline values written into the text instead of parameters (DDL, views)
     * @param bool $bare columns without the source alias (CHECK, DEFAULT, index expressions)
     */
    public function __construct(
        private readonly Dialect $dialect,
        private readonly bool $inline = false,
        private readonly bool $bare = false,
    ) {
    }

    /** A query as text with its values written in: for views and CREATE TABLE … AS. */
    public function selectSql(SelectQuery $query): string
    {
        $body = $this->renderQuery($this->tree($query));

        return $this->withClause() . $body;
    }

    /** An expression over one table, its columns bare: for CHECK, DEFAULT and indexes. */
    public function expressionSql(Expression $expression, ?Table $table): string
    {
        $query = new SelectQuery();

        if ($table !== null) {
            $query->from($table);
        }

        return $this->ref($this->tree($query), $expression);
    }

    public function compile(Statement $statement): CompiledQuery
    {
        if ($statement instanceof DdlStatement) {
            $statements = (new DdlRenderer($this->dialect))->render($statement);

            return new CompiledQuery(implode(";\n", $statements), [], [], count($statements) > 1 ? $statements : []);
        }

        $this->columns = self::resultColumns($statement);

        if ($statement instanceof InsertQuery) {
            return $this->finish($this->renderInsert($statement)); // WITH goes where the dialect wants it
        }

        $sql = match (true) {
            $statement instanceof SelectQuery => $this->renderQuery($this->tree($statement)),
            $statement instanceof ModifyingQuery => $this->renderModifying($statement),
            default => throw new LogicException('Unknown statement ' . $statement::class),
        };

        return $this->finish($this->withClause() . $sql);
    }

    // ---------------------------------------------------------------- WITH

    /** The name of a WITH entry; its body is compiled on first use, as a query of its own (docs/queries.md, §1). */
    private function cteName(Cte $cte): string
    {
        $root = $this->root ?? $this;
        $definition = $cte->getDefinition();
        $id = spl_object_id($definition);

        if (isset($root->ctes[$id])) {
            return $root->ctes[$id][0];
        }

        $name = $definition->name ?? 'w' . ++$root->cteCounter;

        foreach ($root->ctes as [$other]) {
            if ($other === $name) {
                throw new InvalidArgumentException(sprintf('Two different CTEs are named "%s".', $name));
            }
        }

        $columns = array_map('strval', array_keys($definition->query->getSelect()));
        $root->ctes[$id] = [$name, null, $columns];
        $body = $this->child()->compileBody($definition->query, $definition->step === null ? null : $columns);

        if ($definition->step !== null) {
            $root->recursive = true;
            $body .= ($definition->distinct ? ' UNION ' : ' UNION ALL ') . $this->child()->compileBody($definition->step, $columns);
        }

        unset($root->ctes[$id]); // after the entries its body read: WITH lists dependencies first
        $root->ctes[$id] = [$name, $body, $columns];

        return $name;
    }

    private function child(): self
    {
        $child = new self($this->dialect, $this->inline);
        $child->root = $this->root ?? $this;

        return $child;
    }

    /**
     * @param list<string>|null $columns select these, by name and in this order (the parts of a recursive
     *     one); a bare value there is cast to its type, which the column then has in every row
     */
    private function compileBody(SelectQuery $query, ?array $columns = null): string
    {
        $node = $this->tree($query);

        if ($columns === null) {
            return $this->renderQuery($node);
        }

        $select = array_map(
            function (string $c) use ($node, $query): string {
                $expression = $query->getSelect()[$c]->expression;
                $sql = $this->ref($node, $expression);

                if ($expression instanceof Literal || $expression instanceof Param) {
                    $sql = 'CAST(' . $sql . ' AS ' . $this->dialect->castType($expression->sqlType()) . ')';
                }

                return $sql . ' AS ' . $this->dialect->quote($c);
            },
            $columns,
        );

        return $this->renderQuery($node, $select);
    }

    private function withClause(): string
    {
        if ($this->ctes === []) {
            return '';
        }

        $items = [];

        foreach ($this->ctes as [$name, $body, $columns]) {
            $items[] = $this->dialect->quote($name)
                . ($this->recursive ? ' (' . implode(', ', array_map($this->dialect->quote(...), $columns)) . ')' : '')
                . ' AS (' . $body . ')';
        }

        return 'WITH ' . ($this->recursive ? 'RECURSIVE ' : '') . implode(', ', $items) . ' ';
    }

    private function tree(SelectQuery $root): Node
    {
        $rootNode = new Node($root, null, null);
        $this->nodes[spl_object_id($root)] = $rootNode;
        $this->buildChildren($rootNode);

        return $rootNode;
    }

    // ---------------------------------------------------------------- INSERT / UPDATE / DELETE

    private function renderInsert(InsertQuery $insert): string
    {
        $set = $insert->getSet();
        $selectsItself = $set === [] && $insert->source instanceof SelectQuery && $insert->source->getSelect() !== [];
        $names = array_map('strval', array_keys($selectsItself ? $insert->source->getSelect() : $set));
        $columns = array_map($this->dialect->quote(...), $names);
        $head = 'INSERT INTO ' . $this->table($insert->into) . ' (' . implode(', ', $columns) . ')';

        if ($selectsItself) {
            // INSERT INTO t (cols) SELECT …: the query's own select list, named after the columns.
            $body = ' ' . $this->renderQuery($this->tree($insert->source));
        } elseif ($insert->source === null) {
            $scope = $this->tree(new SelectQuery());
            $values = array_map(fn ($v): string => $this->ref($scope, $v->expression), array_values($insert->getSet()));
            $body = ' VALUES (' . implode(', ', $values) . ')';
        } else {
            $body = ' ' . $this->renderQuery($this->tree((new SelectQuery())->from($insert->source)->select($insert->getSet())));
        }

        $returning = [];

        foreach ($insert->getReturning() as $alias => $value) {
            $field = $value->expression;

            if (!$field instanceof Field || $field->source !== $insert->into) {
                throw new PlacementException(PlacementError::SourceNotInQuery, 'INSERT … RETURNING takes columns of the inserted table only.');
            }

            $returning[] = $this->dialect->quote($field->name) . ' AS ' . $this->dialect->quote((string) $alias);
        }

        $conflict = '';

        if ($insert->getOnConflict() !== null) {
            [$body, $conflict] = $this->renderOnConflict($insert, $insert->getOnConflict(), $names, $body, $insert->source === null);
        }

        $with = $this->withClause();

        return ($this->dialect->withInsideInsert() ? $head . ' ' . $with . ltrim($body) : $with . $head . $body)
            . $conflict . $this->returning($returning);
    }

    /**
     * ON CONFLICT … DO NOTHING / DO UPDATE in PostgreSQL; ON DUPLICATE KEY UPDATE in MySQL, which reacts
     * to any unique key: a key is named there only when the schema shows it is the only one a new row can
     * break (E15 otherwise). The new row is the row alias `excluded` (VALUES(col) before 8.0.19).
     *
     * @param list<string> $inserted
     * @return array{string, string} the body (MySQL names the new row in it) and the clause
     */
    private function renderOnConflict(InsertQuery $insert, OnConflict $conflict, array $inserted, string $body, bool $values): array
    {
        $into = $insert->into;
        $postgres = $this->dialect->supportsOnConflict();

        if (!$postgres && $conflict->columns !== []) {
            $this->checkOnlyKey($into, $conflict->columns, $inserted);
        }

        $child = $this->child();
        $scope = $child->tree((new SelectQuery())->from($into));
        $scope->children[0]->qualifier = $this->table($into);
        $alias = $this->dialect->quote('excluded');

        if ($postgres) {
            $child->excluded = 'EXCLUDED.%s';
        } elseif ($values && !$this->dialect->supportsRowAlias()) {
            $child->excluded = 'VALUES(%s)';
        } elseif ($values) {
            $child->excluded = $alias . '.%s';
            $body .= ' AS ' . $alias;
        } else {
            $child->excluded = $alias . '.%s';
            $body = ' SELECT * FROM (' . ltrim($body) . ') AS ' . $alias;
        }

        $quotedTable = $this->table($into);

        if ($conflict->set === null) {
            if ($postgres) {
                $target = $conflict->columns === [] ? '' : ' (' . implode(', ', array_map($this->dialect->quote(...), $conflict->columns)) . ')';

                return [$body, ' ON CONFLICT' . $target . ' DO NOTHING'];
            }

            $column = $quotedTable . '.' . $this->dialect->quote($conflict->columns[0] ?? $inserted[0]);

            return [$body, ' ON DUPLICATE KEY UPDATE ' . $column . ' = ' . $column]; // changes nothing
        }

        $condition = $conflict->where === null || $postgres ? null : $child->ref($scope, $conflict->where->expression);
        $assignments = [];

        foreach ($this->assignmentOrder($conflict->set, $into, $conflict->where) as $column => $value) {
            $sql = $child->ref($scope, $value->expression);

            if ($condition !== null) {
                $sql = 'CASE WHEN ' . $condition . ' THEN ' . $sql . ' ELSE ' . $quotedTable . '.' . $this->dialect->quote($column) . ' END';
            }

            $assignments[] = $this->dialect->quote($column) . ' = ' . $sql;
        }

        if (!$postgres) {
            return [$body, ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments)];
        }

        return [$body, ' ON CONFLICT (' . implode(', ', array_map($this->dialect->quote(...), $conflict->columns)) . ') DO UPDATE SET '
            . implode(', ', $assignments)
            . ($conflict->where === null ? '' : ' WHERE ' . $child->ref($scope, $conflict->where->expression))];
    }

    /**
     * MySQL: the unique keys a new row can break are exactly $key. A key cannot be broken when one of its
     * columns is generated (identity) and not inserted.
     *
     * @param list<string> $key
     * @param list<string> $inserted
     */
    private function checkOnlyKey(Table $into, array $key, array $inserted): void
    {
        if ($into->getColumns() === []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'MySQL reacts to a conflict on any unique key of "%s", and its keys are unknown: give the table its columns.',
                $into->getName(),
            ));
        }

        $keys = [];
        $primary = [];

        foreach ($into->getColumns() as $name => $column) {
            if ($column->primaryKey) {
                $primary[] = (string) $name;
            }

            if ($column->unique) {
                $keys[] = [(string) $name];
            }
        }

        if ($primary !== []) {
            $keys[] = $primary;
        }

        foreach ($into->getConstraints() as $constraint) {
            if (in_array($constraint->kind, [ConstraintKind::PrimaryKey, ConstraintKind::Unique], true)) {
                $keys[] = $constraint->columns;
            }
        }

        $possible = [];

        foreach ($keys as $columns) {
            foreach ($columns as $name) {
                if ($into->getColumns()[$name]->identity && !in_array($name, $inserted, true)) {
                    continue 2;
                }
            }

            sort($columns);
            $possible[implode(', ', $columns)] = true;
        }

        sort($key);

        if (array_keys($possible) !== [implode(', ', $key)]) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'MySQL reacts to a conflict on any unique key; a new row of "%s" can break (%s), not only (%s).',
                $into->getName(),
                implode('), (', array_keys($possible)),
                implode(', ', $key),
            ));
        }
    }

    /**
     * Assignments in an order where each value reads the columns before any is changed: MySQL assigns
     * left to right, and a value reading a column assigned before it would see the new value. A column
     * read by others goes after them; columns reading each other cannot be ordered (E15).
     *
     * @param array<string, \EugeneErg\Preparer\Type\AbstractType> $set
     * @return array<string, \EugeneErg\Preparer\Type\AbstractType>
     */
    private function assignmentOrder(array $set, Table $target, ?BooleanType $where = null): array
    {
        if (!$this->dialect->assignsInOrder()) {
            return $set;
        }

        $columns = array_map('strval', array_keys($set));
        $common = $where === null ? [] : Walk::columnsOf($where->expression, $target);
        $before = []; // column => columns it must be assigned before

        foreach ($set as $column => $value) {
            foreach ([...Walk::columnsOf($value->expression, $target), ...$common] as $read) {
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

            if ($next === null) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'MySQL assigns columns one by one, and %s read each other: there is no order in which each reads the old values.',
                    implode(', ', array_diff($columns, array_keys($ordered))),
                ));
            }

            $ordered[$next] = $set[$next];
        }

        return $ordered;
    }

    /**
     * UPDATE / DELETE through the same placement as SELECT (docs/placement.md, §8). The target is the
     * first source of a query. An Inner source whose values are used (set, returning) becomes a scalar
     * subquery per target row — the database itself fails if there is more than one candidate — plus
     * EXISTS on it, so that rows without a match stay untouched, as with a join. Inner sources only
     * filtered on become one EXISTS (…). Correlate sources are scalar subqueries.
     */
    private function renderModifying(ModifyingQuery $statement): string
    {
        $used = [];

        foreach (array_merge($statement instanceof UpdateQuery ? $statement->getSet() : [], $statement->getReturning()) as $value) {
            foreach (Walk::sources($value->expression) as $source) {
                $used[spl_object_id($source)] = true;
            }
        }

        $root = (new SelectQuery())->from($statement->target);
        $filter = new SelectQuery();
        /** @var array<int, SelectQuery> $owners source id => the query its conditions go to */
        $owners = [];

        foreach ($statement->getJoins() as $join) {
            $on = $join->on === null ? null : new BooleanType($join->on);
            $sources = Walk::subtreeSources($join->source);
            $isValue = array_filter($sources, static fn (Source $s): bool => isset($used[spl_object_id($s)])) !== [];

            if ($join->type === JoinType::Inner && $isValue) {
                $owner = (new SelectQuery())->from($join->source, $on);
                $root->from($owner, joinType: JoinType::Correlate)->where($owner->exists());
            } elseif ($join->type === JoinType::Correlate) {
                $owner = $root;
                $root->from($join->source, $on, JoinType::Correlate);
            } elseif ($join->type === JoinType::Inner) {
                $owner = $filter;
                $filter->from($join->source, $on);
            } else {
                throw new PlacementException(PlacementError::JoinTypeNotSupported, sprintf('%s JOIN in UPDATE/DELETE.', strtoupper($join->type->value)));
            }

            foreach ($sources as $source) {
                $owners[spl_object_id($source)] = $owner;
            }
        }

        // A condition goes where its sources are: the filter wins, then a value source, then the target.
        foreach ($statement->getWhere() as $condition) {
            $targets = array_map(
                static fn (Source $s): ?SelectQuery => $owners[spl_object_id($s)] ?? null,
                Walk::sources($condition->expression),
            );
            $owner = in_array($filter, $targets, true) ? $filter : (array_values(array_filter($targets))[0] ?? $root);
            $owner->where($condition);
        }

        if ($filter->getJoins() !== []) {
            $root->where($filter->exists());
        }

        $scope = $this->tree($root);

        foreach ($scope->children as $child) {
            if ($child->joinType === JoinType::Correlate) {
                $child->inline = true; // one value per target row: a scalar subquery
            }
        }

        $target = $scope->children[0];
        $set = [];

        if ($statement instanceof UpdateQuery) {
            foreach ($this->assignmentOrder($statement->getSet(), $statement->target) as $column => $value) {
                $set[] = $this->dialect->quote($column) . ' = ' . $this->ref($scope, $value->expression);
            }
        }

        $returning = [];

        foreach ($statement->getReturning() as $alias => $value) {
            $returning[] = $this->ref($scope, $value->expression) . ' AS ' . $this->dialect->quote((string) $alias);
        }

        $where = [];
        $this->renderQuery($scope, ['1'], $where);
        $table = $this->table($statement->target);
        $alias = $this->dialect->quote((string) $target->alias);
        $head = $statement instanceof DeleteQuery
            ? $this->dialect->deleteFrom($table, $alias)
            : 'UPDATE ' . $table . ' AS ' . $alias . ' SET ' . implode(', ', $set);

        return $head . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . $this->returning($returning);
    }

    /** @param list<string> $items */
    private function returning(array $items): string
    {
        if ($items === []) {
            return '';
        }

        if (!$this->dialect->supportsReturning()) {
            throw new PlacementException(PlacementError::ReturningNotSupported, 'RETURNING.');
        }

        return ' RETURNING ' . implode(', ', $items);
    }

    private function table(Table|View $table): string
    {
        return ($table->getSchema() === null ? '' : $this->dialect->quote($table->getSchema()) . '.') . $this->dialect->quote($table->getName());
    }

    // ---------------------------------------------------------------- tree

    private function buildChildren(Node $node): void
    {
        $source = $node->source;

        if ($source instanceof Union) {
            foreach ($source->parts as $part) {
                $node->children[] = $child = $this->register(new Node($part, $node, $this->nextAlias()));
                $this->buildChildren($child);
            }

            return;
        }

        if (!$source instanceof SelectQuery) {
            return;
        }

        foreach ($source->getJoins() as $join) {
            if ($join->type === JoinType::Correlate && !$join->source instanceof SelectQuery) {
                // A table attached as Correlate: its condition goes inside, one value per parent row.
                $wrapper = (new SelectQuery())->from($join->source, $join->on === null ? null : new BooleanType($join->on));
                $child = $this->register(new Node($wrapper, $node, $this->nextAlias(), JoinType::Correlate));
            } else {
                $child = $this->register(new Node($join->source, $node, $this->nextAlias(), $join->type, $join->on));
            }

            $node->children[] = $child;
            $this->buildChildren($child);
        }

        foreach (Walk::ownExpressions($source) as $expression) {
            foreach (Walk::subqueries($expression) as $subquery) {
                if (isset($this->nodes[spl_object_id($subquery)]) && $this->nodes[spl_object_id($subquery)]->parent === $node) {
                    continue; // the same EXISTS used twice in one query
                }

                $child = $this->register(new Node($subquery, $node, $this->nextAlias()));
                $child->inline = true;
                $child->filter = true;
                $node->children[] = $child;
                $this->buildChildren($child);
            }
        }
    }

    private function register(Node $node): Node
    {
        $id = spl_object_id($node->source);

        if (isset($this->nodes[$id])) {
            throw new PlacementException(PlacementError::SourceUsedTwice, 'A source object occurs twice in the query.');
        }

        return $this->nodes[$id] = $node;
    }

    private function nextAlias(): string
    {
        $root = $this->root ?? $this;

        return 't' . ++$root->aliasCounter;
    }

    /** The node of a source as seen from $from: a copy's own nodes win inside that copy. */
    private function find(Node $from, Source $source): ?Node
    {
        for ($n = $from; $n !== null; $n = $n->parent) {
            if ($n->originalOf !== null && isset($n->copyNodes[spl_object_id($source)])) {
                return $n->copyNodes[spl_object_id($source)];
            }
        }

        return $this->nodes[spl_object_id($source)] ?? null;
    }

    /** The child of $ancestor on the way down to $node. */
    private function childToward(Node $ancestor, Node $node): Node
    {
        for ($n = $node; $n->parent !== null; $n = $n->parent) {
            if ($n->parent === $ancestor) {
                if ($ancestor->isUnion()) {
                    throw new LogicException('Values from inside a union part are used through the union itself.');
                }

                return $n;
            }
        }

        throw new LogicException('Not a descendant.');
    }

    private function commonAncestor(Node $a, Node $b): Node
    {
        for ($n = $a; $n !== null; $n = $n->parent) {
            if ($n->isAncestorOrSelfOf($b)) {
                return $n;
            }
        }

        throw new LogicException('Nodes of different trees.');
    }

    // ---------------------------------------------------------------- placement

    /** SQL for $expression evaluated in the scope of query node $q. */
    private function ref(Node $q, Expression $expression): string
    {
        return match (true) {
            $expression instanceof Literal => $this->param($expression->value),
            $expression instanceof Param => $this->param($expression),
            $expression instanceof Field => $this->refField($q, $expression),
            $expression instanceof Aggregate => $this->refAggregate($q, $expression),
            $expression instanceof InQuery => $this->renderInQuery($q, $expression),
            $expression instanceof Exists => 'EXISTS (' . $this->renderQuery(
                $this->find($q, $expression->query) ?? throw new LogicException('EXISTS of an unknown query.'),
                ['1'],
            ) . ')',
            $expression instanceof FunctionCall => $this->renderFunction($q, $expression),
            $expression instanceof WindowFunction => $this->refWindow($q, $expression),
            $expression instanceof Excluded => $this->excluded === null
                ? throw new LogicException('excluded() is a value of onConflictUpdate() only.')
                : sprintf($this->excluded, $this->dialect->quote($expression->column)),
            default => throw new LogicException('Unknown expression ' . $expression::class),
        };
    }

    private function refField(Node $q, Field $field): string
    {
        $node = $this->find($q, $field->source)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, sprintf('Field "%s" belongs to a source that is not in the query.', $field->name));
        $owner = $node->parent ?? throw new LogicException('A field of the root query.');

        if ($owner === $q) {
            return $node->isUnion() ? $this->refUnionField($node, $field) : $this->column($node, $field->name);
        }

        return $this->refElsewhere($q, $owner, $field);
    }

    /** A window function is computed in its query and taken from there like a column (docs/queries.md, §3). */
    private function refWindow(Node $q, WindowFunction $function): string
    {
        $home = $this->find($q, $function->window->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'A window of a query that is not in the tree.');

        if ($home === $q || $home === $q->originalOf) {
            return $this->renderWindow($q, $function);
        }

        if ($home->isAncestorOrSelfOf($q)) {
            throw new PlacementException(PlacementError::WindowInFilter, 'A window function is used inside a subquery of its own query.');
        }

        return $this->refElsewhere($q, $home, $function);
    }

    private function renderWindow(Node $q, WindowFunction $function): string
    {
        $arguments = array_map(fn (Expression $a): string => $this->ref($q, $a), $function->arguments);
        array_push($arguments, ...array_map('strval', $function->numbers));

        if ($function->default !== null) {
            $arguments[] = $this->ref($q, $function->default); // takes the value's type in both databases
        }

        $window = $function->window;
        $over = [];

        if ($window->partition !== []) {
            $over[] = 'PARTITION BY ' . implode(', ', array_map(fn (Expression $e): string => $this->ref($q, $e), $window->partition));
        }

        if ($window->order !== []) {
            $over[] = 'ORDER BY ' . implode(', ', array_map(
                fn (Order $o): string => $this->ref($q, $o->value) . ($o->descending ? ' DESC' : ''),
                $window->order,
            ));
        }

        if ($window->frame !== null) {
            [$kind, $start, $end] = $window->frame;
            $over[] = $kind . ' BETWEEN ' . self::frameBound($start, 'UNBOUNDED PRECEDING') . ' AND ' . self::frameBound($end, 'UNBOUNDED FOLLOWING');
        }

        $name = $function->name === 'COUNT' && $arguments === [] ? 'COUNT(*)' : $function->name . '(' . implode(', ', $arguments) . ')';

        return $name . ' OVER (' . implode(' ', $over) . ')';
    }

    private static function frameBound(?int $offset, string $unbounded): string
    {
        return match (true) {
            $offset === null => $unbounded,
            $offset === 0 => 'CURRENT ROW',
            $offset < 0 => -$offset . ' PRECEDING',
            default => $offset . ' FOLLOWING',
        };
    }

    /** A value computed in $owner, used in $q: lifted up, or referred to from below (correlation). */
    private function refElsewhere(Node $q, Node $owner, Field|WindowFunction $field): string
    {
        if ($q->isAncestorOrSelfOf($owner)) {
            $child = $this->childToward($q, $owner);

            return $this->perRow($child) ? $this->scalar($child, $field) : $this->column($child, $this->lift($child, $field));
        }

        $common = $this->commonAncestor($q, $owner);

        if ($common === $owner) {
            return $this->ref($owner, $field); // a correlated reference to an outer query
        }

        $branch = $this->childToward($common, $owner); // a sibling branch: lifted to the common ancestor

        return $this->perRow($branch) ? $this->scalar($branch, $field) : $this->column($branch, $this->lift($branch, $field));
    }

    private function refAggregate(Node $q, Aggregate $aggregate): string
    {
        $context = $this->find($q, $aggregate->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'An aggregate of a query that is not in the tree.');

        if ($context === $q || $context === $q->originalOf) {
            return $this->renderAggregate($q, $aggregate);
        }

        if ($context->isAncestorOrSelfOf($q)) {
            throw new PlacementException(PlacementError::AggregateInsideOwnContext, 'An aggregate is used inside the query it counts.');
        }

        $parent = $context->parent ?? throw new LogicException('An aggregate of the root used outside it.');

        if ($parent !== $q) {
            if (!$q->isAncestorOrSelfOf($parent)) {
                throw new LogicException('Not supported yet: an aggregate of a query from another branch.');
            }

            // One value per row of the context's parent, lifted from there like a field (C18).
            $child = $this->childToward($q, $parent);

            return $this->perRow($child) ? $this->scalar($child, $aggregate) : $this->column($child, $this->lift($child, $aggregate));
        }

        if ($context->inline) {
            return $this->scalar($context, $aggregate);
        }

        if ($context->joinType === JoinType::Correlate) {
            $context->groupedForParent = true;
            $column = $this->column($context, $this->registerColumn($context, $aggregate, $this->ref($context, $aggregate)));

            return $aggregate instanceof Count ? 'COALESCE(' . $column . ', 0)' : $column;
        }

        // Joined normally, it multiplies the rows: the value comes from a grouped copy of it (C9).
        $copy = $this->copyFor($q, $context);

        return $this->column($copy, $this->registerColumn($copy, $aggregate, $this->ref($copy, $aggregate)));
    }

    /**
     * Values of this child are taken as scalar subqueries: it is not in FROM, or it is Correlate without
     * limit: 1 — one value per row is then checked by the database ("more than one row"), not guessed (Р10).
     */
    private function perRow(Node $child): bool
    {
        return $child->inline
            || ($child->joinType === JoinType::Correlate && $child->isQuery() && $child->query()->limit !== 1);
    }

    /** value IN (SELECT one column …): the query's own single column. */
    private function renderInQuery(Node $q, InQuery $in): string
    {
        $node = $this->find($q, $in->query) ?? throw new LogicException('IN of an unknown query.');

        if (count($in->query->getSelect()) !== 1) {
            throw new LogicException('IN (subquery) needs a query that selects exactly one column.');
        }

        $value = $this->ref($q, $in->value);

        return ($in->value instanceof Operator ? '(' . $value . ')' : $value) . ' IN (' . $this->renderQuery($node) . ')';
    }

    /** A value from a subquery rendered inside the expression: (SELECT value FROM … WHERE …), one per row. */
    private function scalar(Node $child, Expression $value): string
    {
        if ($child->filter) {
            throw new PlacementException(PlacementError::ValueFromFilter, 'A value is taken from a subquery used only in EXISTS.');
        }

        // More than one row is not guessed around: the database fails with "more than one row".
        $ownAggregate = $value instanceof Aggregate && $value->context === $child->source;

        return '(' . $this->renderQuery($child, [$ownAggregate ? $this->renderAggregate($child, $value) : $this->ref($child, $value)]) . ')';
    }

    private function renderAggregate(Node $q, Aggregate $aggregate): string
    {
        $function = match (true) {
            $aggregate instanceof Count => 'COUNT',
            $aggregate instanceof Sum => 'SUM',
            $aggregate instanceof Avg => 'AVG',
            $aggregate instanceof Min => 'MIN',
            $aggregate instanceof Max => 'MAX',
            default => throw new LogicException('No PostgreSQL rendering for ' . $aggregate::class),
        };

        if ($aggregate->value === null) {
            return $function . '(*)';
        }

        return $function . '(' . ($aggregate->distinct ? 'DISTINCT ' : '') . $this->ref($q, $aggregate->value) . ')';
    }

    /** The alias under which $child exposes a value to its parent, lifting it if needed (П2). */
    private function lift(Node $child, Field|Aggregate|WindowFunction $value): string
    {
        $query = $child->query();
        $what = match (true) {
            $value instanceof Field => sprintf('Field "%s"', $value->name),
            $value instanceof Aggregate => 'An aggregate',
            default => 'A window function',
        };

        if ($query->distinct && $this->userAlias($query, $value) === null) {
            throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, $what . ' is lifted through DISTINCT.');
        }

        if (Walk::aggregates($query) && !$this->isGrouped($child, $value)) {
            throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, $what . ' is lifted through GROUP BY.');
        }

        return $this->registerColumn($child, $value);
    }

    private function registerColumn(Node $child, Expression $expression, ?string $sql = null): string
    {
        $alias = $this->userAlias($child->query(), $expression);

        if ($alias !== null) {
            return $alias;
        }

        $identity = (string) $expression->identity();

        if (!isset($child->columns[$identity])) {
            $sql ??= $this->ref($child, $expression);
            $child->columns[$identity] = ['c' . ++$child->columnCounter, $sql];
        }

        return $child->columns[$identity][0];
    }

    private function userAlias(SelectQuery $query, Expression $expression): ?string
    {
        foreach ($query->getSelect() as $alias => $value) {
            if ($value->expression->identity() === $expression->identity()) {
                return (string) $alias;
            }
        }

        return null;
    }

    private function refUnionField(Node $union, Field $field): string
    {
        /** @var Union $source */
        $source = $union->source;

        if ($source->getOperator() !== SetOperator::Union) {
            return $this->column($union, $field->name); // every column is there; Union::field() checked the name
        }
        $selectedBy = array_keys(array_filter(
            $source->parts,
            static fn (SelectQuery $part): bool => isset($part->getSelect()[$field->name]),
        ));

        if ($field->part === null ? $selectedBy === [] : !in_array($field->part - 1, $selectedBy, true)) {
            throw new PlacementException(PlacementError::NoSuchUnionColumn, sprintf('Column "%s".', $field->name));
        }

        if ($source->distinct && ($field->part !== null || count($selectedBy) !== count($source->parts))) {
            throw new PlacementException(PlacementError::AutoColumnInDistinctUnion, sprintf('Column "%s".', $field->name));
        }

        $union->unionColumns[$field->name] ??= $field->type;
        $column = $this->column($union, $field->name);

        if ($field->part === null) {
            return $column;
        }

        $union->unionKey = true;

        return sprintf('CASE WHEN %s = %d THEN %s END', $this->column($union, 'k'), $field->part, $column);
    }

    /** Values of $q's own scope must be grouped when $q collapses its rows (П5, Р4). */
    private function isGrouped(Node $q, Expression $expression): bool
    {
        foreach ($q->query()->getGroupBy() as $group) {
            if ($group->expression->identity() === $expression->identity()) {
                return true;
            }
        }

        if ($expression instanceof WindowFunction) {
            // Computed after grouping in its own query; from deeper down, it would pass through it ungrouped.
            $home = $this->find($q, $expression->window->context);

            return $home === null || $home === $q || $home === $q->originalOf || !$q->isAncestorOrSelfOf($home);
        }

        if ($expression instanceof Field) {
            $owner = $this->find($q, $expression->source)?->parent;

            // A value from outside $q is a constant for its rows; an unknown source fails later with E2.
            return $owner === null || !$q->isAncestorOrSelfOf($owner);
        }

        return match (true) {
            $expression instanceof FunctionCall => $expression->arguments->all(
                fn (Expression $a): bool => $this->isGrouped($q, $a),
            ),
            default => true,
        };
    }

    private function copyFor(Node $q, Node $context): Node
    {
        $key = spl_object_id($q) . ':' . spl_object_id($context);

        if (!isset($this->copies[$key])) {
            $copy = new Node($context->source, $q, $this->nextAlias(), $context->joinType, $context->on, true);
            $copy->originalOf = $context;
            $copy->groupedForParent = true;
            $this->copyChildren($context, $copy, $copy);
            $q->children[] = $copy;
            $this->copies[$key] = $copy;
        }

        return $this->copies[$key];
    }

    private function copyChildren(Node $from, Node $to, Node $copyRoot): void
    {
        foreach ($from->children as $child) {
            $clone = new Node($child->source, $to, $this->nextAlias(), $child->joinType, $child->on, true);
            $copyRoot->copyNodes[spl_object_id($child->source)] = $clone;
            $to->children[] = $clone;
            $this->copyChildren($child, $clone, $copyRoot);
        }
    }

    // ---------------------------------------------------------------- attaching subqueries

    /** @return list<Node> children of $q, each after the branches it reads from (П4) */
    private function order(Node $q): array
    {
        $deps = [];
        $fromChildren = array_values(array_filter($q->children, static fn (Node $c): bool => !$c->inline));

        foreach ($fromChildren as $child) {
            $deps[spl_object_id($child)] = [];

            foreach (Walk::subtreeExpressions($child->source) as $expression) {
                foreach (Walk::sources($expression) as $source) {
                    $node = $this->nodes[spl_object_id($source)] ?? null;

                    if ($node === null || !$q->isAncestorOrSelfOf($node) || $node === $q) {
                        continue;
                    }

                    $branch = $this->childToward($q, $node);

                    if (!$branch->inline && $branch !== $child && $branch !== $child->original()) {
                        $deps[spl_object_id($child)][spl_object_id($branch)] = true;
                    }
                }
            }
        }

        $ordered = [];
        $placed = [];

        while (count($ordered) < count($fromChildren)) {
            $next = null;

            foreach ($fromChildren as $child) {
                if (!isset($placed[spl_object_id($child)])
                    && array_diff_key($deps[spl_object_id($child)], $placed) === []
                ) {
                    $next = $child;
                    break;
                }
            }

            if ($next === null) {
                throw new PlacementException(PlacementError::DependencyCycle, 'Subqueries of one query refer to each other.');
            }

            $ordered[] = $next;
            $placed[spl_object_id($next)] = true;
        }

        return $ordered;
    }

    /**
     * Conditions of a query that may tie it to the outside: the first source's ON and WHERE.
     *
     * @return list<Expression>
     */
    private function conditions(SelectQuery $query): array
    {
        $result = [];
        $first = $query->getJoins()[0] ?? null;

        if ($first?->on !== null) {
            array_push($result, ...Walk::conjuncts($first->on));
        }

        foreach ($query->getWhere() as $where) {
            array_push($result, ...Walk::conjuncts($where->expression));
        }

        return $result;
    }

    /** Decides Plain / Decorrelated / Lateral for a subquery that is not first in its parent's FROM (П3). */
    private function classify(Node $child): void
    {
        if (!$child->isQuery()) {
            return;
        }

        $original = $child->original();
        $query = $child->query();
        $outside = fn (Source $s): bool => !$original->isAncestorOrSelfOf($this->nodes[spl_object_id($s)] ?? $child->parent ?? $child)
            || !isset($this->nodes[spl_object_id($s)]);
        $looksOut = fn (Expression $e): bool => array_filter(Walk::sources($e), $outside) !== [];

        $conditions = $this->conditions($query);
        $correlated = array_values(array_filter($conditions, $looksOut));

        // Everything else in the subtree: its own expressions except the conditions, and all below it.
        $conditionSources = array_filter([$query->getJoins()[0]->on ?? null]);
        foreach ($query->getWhere() as $where) {
            $conditionSources[] = $where->expression;
        }
        $other = array_filter(
            Walk::ownExpressions($query),
            static fn (Expression $e): bool => !in_array($e, $conditionSources, true),
        );
        foreach ($query->getJoins() as $join) {
            array_push($other, ...Walk::subtreeExpressions($join->source));
        }

        if ($correlated === [] && array_filter($other, $looksOut) === []) {
            $child->kind = PlacementKind::Plain;

            return;
        }

        $simple = $query->limit === null && $query->offset === 0 && !$query->distinct
            && !Walk::aggregates($query) && array_filter($other, $looksOut) === [];
        $keys = [];

        foreach ($correlated as $condition) {
            if (!$simple || !$condition instanceof Equals || count($condition->arguments) !== 2) {
                $simple = false;
                break;
            }

            [$left, $right] = $condition->arguments->toArray();
            $leftOut = $looksOut($left) && Walk::sources($left) !== [] && array_filter(Walk::sources($left), fn ($s) => !$outside($s)) === [];
            $rightOut = $looksOut($right) && Walk::sources($right) !== [] && array_filter(Walk::sources($right), fn ($s) => !$outside($s)) === [];

            if ($leftOut === $rightOut || ($leftOut ? $looksOut($right) : $looksOut($left))) {
                $simple = false;
                break;
            }

            $keys[] = $leftOut ? [$right, $left, false] : [$left, $right, true];
        }

        if (!$simple) {
            $child->kind = PlacementKind::Lateral;

            return;
        }

        $child->kind = PlacementKind::Decorrelated;
        $child->keys = $keys;

        foreach ($correlated as $condition) {
            $child->consumed[(string) $condition->identity()] = true;
        }
    }

    /**
     * "JOIN … ON …" for a child that is not first; registers its keys. Body is rendered later.
     *
     * @return array{string, string} [keyword, " ON …" or ""]
     */
    private function joinClause(Node $q, Node $child): array
    {
        $on = [];

        if ($child->on !== null) {
            $on[] = $this->ref($q, $child->on);
        }

        if ($child->kind === PlacementKind::Decorrelated) {
            foreach ($child->keys as [$inner, $outer, $innerLeft]) {
                $innerSql = $this->column($child, $this->registerColumn($child, $inner));
                $outerSql = $this->ref($q, $outer);
                $on[] = $innerLeft ? "$innerSql = $outerSql" : "$outerSql = $innerSql";
            }
        }

        $lateral = $child->kind === PlacementKind::Lateral;
        $keyword = match ($child->joinType) {
            JoinType::Inner => $on === [] && !$lateral ? 'CROSS JOIN' : 'INNER JOIN',
            JoinType::Left, JoinType::Correlate => 'LEFT JOIN',
            JoinType::Right => 'RIGHT JOIN',
            JoinType::Full => 'FULL JOIN',
        };

        if (!$this->dialect->supportsJoin($child->joinType)) {
            throw new PlacementException(PlacementError::JoinTypeNotSupported, sprintf('%s JOIN.', strtoupper($child->joinType->value)));
        }

        if ($lateral && (!$this->dialect->supportsLateral() || in_array($child->joinType, [JoinType::Right, JoinType::Full], true))) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'The subquery has to be LATERAL here.');
        }

        if ($lateral) {
            $keyword .= ' LATERAL';
        }

        $condition = $keyword === 'CROSS JOIN' ? '' : ' ON ' . ($on === [] ? 'TRUE' : implode(' AND ', $on));

        return [$keyword, $condition];
    }

    // ---------------------------------------------------------------- rendering

    /**
     * @param list<string>|null $override the select list to use instead of the query's own (EXISTS, scalar)
     * @param list<string> $whereOut receives the WHERE conditions (UPDATE / DELETE)
     * @param-out list<string> $whereOut
     */
    private function renderQuery(Node $q, ?array $override = null, array &$whereOut = []): string
    {
        $query = $q->query();
        $aggregates = Walk::aggregates($query) || $q->groupedForParent;

        // 1. select
        $select = [];

        if ($override !== null) {
            $select = $override;
        } elseif ($q->isUnionPart()) {
            $select = $this->unionPartColumns($q);
        } else {
            foreach ($query->getSelect() as $alias => $value) {
                if ($aggregates && !$q->groupedForParent && !$this->isGrouped($q, $value->expression)) {
                    throw new PlacementException(PlacementError::UngroupedNextToAggregate, sprintf('Column "%s".', $alias));
                }

                $select[] = $this->ref($q, $value->expression) . ' AS ' . $this->dialect->quote((string) $alias);
            }
        }

        // 2. from: order, attach, register keys
        foreach ($q->children as $child) {
            if ($child->joinType === JoinType::Correlate && $child->columns === [] && !$child->groupedForParent) {
                $child->inline = true; // only scalar values were taken from it: no join needed
            }
        }

        $children = $this->order($q);
        $joins = [];

        foreach ($children as $i => $child) {
            if ($i > 0) {
                $this->classify($child);
                $joins[spl_object_id($child)] = $this->joinClause($q, $child);
            }
        }

        // 3. where / having
        $where = [];
        $having = [];
        // The ON of whatever stands first in FROM is a WHERE condition; the others stay in their JOIN.
        $conditions = isset($children[0]) && $children[0]->on !== null ? Walk::conjuncts($children[0]->on) : [];

        foreach ($query->getWhere() as $condition) {
            array_push($conditions, ...Walk::conjuncts($condition->expression));
        }

        $notHere = [...$conditions, ...array_map(static fn ($v): Expression => $v->expression, [...$query->getGroupBy(), ...$query->getHaving()])];

        foreach ($notHere as $expression) {
            if (Walk::windowsOf($expression, $query)) {
                throw new PlacementException(
                    PlacementError::WindowInFilter,
                    'A window function of this query in its own WHERE, ON, GROUP BY or HAVING.',
                );
            }
        }

        foreach ($conditions as $condition) {
            if (isset($q->consumed[(string) $condition->identity()])) {
                continue;
            }

            if (Walk::countsOf($condition, $query)) {
                $having[] = $this->ref($q, $condition);
            } else {
                $where[] = $this->ref($q, $condition);
            }
        }

        // 4. group by
        $groupBy = array_map(fn ($g): string => $this->ref($q, $g->expression), $query->getGroupBy());

        if ($q->groupedForParent || ($q->joinType === JoinType::Correlate && $q->kind === PlacementKind::Decorrelated)) {
            foreach ($q->keys as [$inner]) {
                $groupBy[] = $this->ref($q, $inner);
            }
        }

        // 5. having, order by
        foreach ($query->getHaving() as $condition) {
            $having[] = $this->ref($q, $condition->expression);
        }

        $orderBy = array_map(
            fn ($o): string => $this->ref($q, $o->value) . ($o->descending ? ' DESC' : ''),
            $query->getOrderBy(),
        );

        // 6. bodies of subqueries: dependents first, so they can still ask their providers for values
        $bodies = [];

        foreach (array_reverse($children) as $child) {
            $bodies[spl_object_id($child)] = $this->renderSource($child);
        }

        // 7. lifted columns are final now
        if ($override === null) {
            foreach ($q->columns as [$alias, $sql]) {
                $select[] = $sql . ' AS ' . $this->dialect->quote($alias);
            }
        }

        $whereOut = $where;

        $sql = 'SELECT ' . ($query->distinct ? 'DISTINCT ' : '') . ($select === [] ? '1' : implode(', ', $select));

        foreach ($children as $i => $child) {
            $item = $bodies[spl_object_id($child)];
            $sql .= $i === 0 ? ' FROM ' . $item : ' ' . $joins[spl_object_id($child)][0] . ' ' . $item . $joins[spl_object_id($child)][1];
        }

        $sql .= $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $sql .= $groupBy === [] ? '' : ' GROUP BY ' . implode(', ', $groupBy);
        $sql .= $having === [] ? '' : ' HAVING ' . implode(' AND ', $having);
        $sql .= $orderBy === [] ? '' : ' ORDER BY ' . implode(', ', $orderBy);
        $sql .= $this->dialect->limitOffset($query->limit, $query->offset);

        if ($query->getLock() !== null && $override === null) {
            $sql .= $this->lockClause($q, ...$query->getLock());
        }

        return $sql;
    }

    /** @param list<Source> $of */
    private function lockClause(Node $q, LockMode $mode, LockWait $wait, array $of): string
    {
        if (!$this->dialect->supportsLock($mode, $wait)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('FOR %s %s.', $mode->value, $wait->value));
        }

        $aliases = array_map(function (Source $source) use ($q): string {
            $node = $this->find($q, $source);

            return $node !== null && $node->parent === $q
                ? $this->dialect->quote((string) $node->alias)
                : throw new PlacementException(PlacementError::SourceNotInQuery, 'FOR … OF takes sources of the locking query\'s own from().');
        }, $of);

        return ' FOR ' . $mode->value
            . ($aliases === [] ? '' : ' OF ' . implode(', ', $aliases))
            . ($wait === LockWait::Wait ? '' : ' ' . $wait->value);
    }

    /** @return list<string> */
    private function unionPartColumns(Node $part): array
    {
        $union = $part->parent ?? throw new LogicException('A part without a union.');
        $number = array_search($part, $union->children, true) + 1;
        $select = $part->query()->getSelect();
        $columns = $union->unionKey ? [$number . ' AS ' . $this->dialect->quote('k')] : [];

        foreach ($union->unionColumns as $name => $type) {
            $columns[] = (isset($select[$name]) ? $this->ref($part, $select[$name]->expression) : 'CAST(NULL AS ' . $this->dialect->castType($type) . ')')
                . ' AS ' . $this->dialect->quote($name);
        }

        return $columns;
    }

    private function renderSource(Node $node): string
    {
        $source = $node->source;
        $alias = ' AS ' . $this->dialect->quote((string) $node->alias);

        return match (true) {
            $source instanceof Table, $source instanceof View => $this->table($source) . $alias,
            $source instanceof Cte => $this->dialect->quote($this->cteName($source)) . $alias,
            $source instanceof Values => (static fn (array $v): string => $v[0] . $alias . $v[1])($this->renderValues($source)),
            $source instanceof Union && $source->getOperator() !== SetOperator::Union => '(' . $this->renderCompared($node, $source) . ')' . $alias,
            $source instanceof Union => '(' . implode(
                $source->distinct ? ' UNION ' : ' UNION ALL ',
                array_map($this->renderQuery(...), $node->children),
            ) . ')' . $alias,
            $source instanceof SelectQuery => '(' . $this->renderQuery($node) . ')' . $alias,
            default => throw new LogicException('Unknown source ' . $source::class),
        };
    }

    /**
     * INTERSECT / EXCEPT: every part selects the columns in the first part's order. Where the dialect
     * lacks the operator (MySQL before 8.0.31), the DISTINCT form is written with [NOT] EXISTS and
     * NULL-safe equality, which means the same; the ALL form has no such equivalent (E15).
     */
    private function renderCompared(Node $node, Union $union): string
    {
        $columns = $union->getColumns();
        $parts = [];

        foreach ($node->children as $part) {
            $select = $part->query()->getSelect();
            $parts[] = $this->renderQuery($part, array_map(
                fn (string $c): string => $this->ref($part, $select[$c]->expression) . ' AS ' . $this->dialect->quote($c),
                $columns,
            ));
        }

        $operator = $union->getOperator();

        if ($this->dialect->supportsSetOperator($operator)) {
            return implode(' ' . $operator->value . ($union->distinct ? ' ' : ' ALL '), $parts);
        }

        if (!$union->distinct) {
            throw new PlacementException(PlacementError::FeatureNotSupported, $operator->value . ' ALL.');
        }

        $first = $this->dialect->quote($this->nextAlias());
        $conditions = [];

        foreach (array_slice($parts, 1) as $part) {
            $other = $this->dialect->quote($this->nextAlias());
            $same = array_map(
                fn (string $c): string => $this->dialect->nullSafeEquals(
                    $first . '.' . $this->dialect->quote($c),
                    $other . '.' . $this->dialect->quote($c),
                ),
                $columns,
            );
            $conditions[] = ($operator === SetOperator::Except ? 'NOT ' : '')
                . 'EXISTS (SELECT 1 FROM (' . $part . ') AS ' . $other . ' WHERE ' . implode(' AND ', $same) . ')';
        }

        return 'SELECT DISTINCT ' . implode(', ', array_map(
            fn (string $c): string => $first . '.' . $this->dialect->quote($c) . ' AS ' . $this->dialect->quote($c),
            $columns,
        )) . ' FROM (' . $parts[0] . ') AS ' . $first . ' WHERE ' . implode(' AND ', $conditions);
    }

    /** @return array{string, string} */
    private function renderValues(Values $values): array
    {
        $rows = [];

        foreach ($values->rows as $i => $row) {
            $cells = [];

            foreach ($row as $value) {
                $param = $this->param($value);
                $cells[] = $i === 0
                    ? 'CAST(' . $param . ' AS ' . $this->dialect->castType($value === null ? SqlType::String : SqlType::ofValue($value)) . ')'
                    : $param;
            }

            $rows[] = $cells;
        }

        return $this->dialect->values($rows, $values->columns);
    }

    private function renderFunction(Node $q, FunctionCall $call): string
    {
        $raw = array_map(fn (Expression $a): string => $this->ref($q, $a), $call->arguments->toArray());
        // Operators nested in operators get parentheses; arguments of function-style calls need none.
        $args = array_map(
            static fn (Expression $a, string $sql): string => $a instanceof Operator ? '(' . $sql . ')' : $sql,
            $call->arguments->toArray(),
            $raw,
        );

        return match (true) {
            $call instanceof Equals => "$args[0] = $args[1]",
            $call instanceof NotEquals => "$args[0] <> $args[1]",
            $call instanceof Greater => "$args[0] > $args[1]",
            $call instanceof GreaterOrEquals => "$args[0] >= $args[1]",
            $call instanceof Less => "$args[0] < $args[1]",
            $call instanceof LessOrEquals => "$args[0] <= $args[1]",
            $call instanceof AllOf => implode(' AND ', $args),
            $call instanceof AnyOf => implode(' OR ', $args),
            $call instanceof Not => "NOT $args[0]",
            $call instanceof IsNull => "$args[0] IS NULL",
            $call instanceof Plus => "$args[0] + $args[1]",
            $call instanceof Minus => "$args[0] - $args[1]",
            $call instanceof Times => "$args[0] * $args[1]",
            $call instanceof Divide => $this->dialect->divide($args[0], $args[1]),
            $call instanceof In => $args[0] . ' IN (' . implode(', ', array_slice($raw, 1)) . ')',
            $call instanceof Like => "$args[0] LIKE $args[1]",
            $call instanceof Between => "$args[0] BETWEEN $args[1] AND $args[2]",
            $call instanceof CaseWhen => $this->renderCase($raw),
            $call instanceof Coalesce => 'COALESCE(' . implode(', ', $raw) . ')',
            $call instanceof Lower => "LOWER($raw[0])",
            $call instanceof Upper => "UPPER($raw[0])",
            $call instanceof Length => $this->dialect->length($raw[0]),
            $call instanceof Concat => $this->dialect->concat($args),
            $call instanceof Now => 'NOW()',
            $call instanceof Extract => $this->dialect->extract($call->part, $raw[0]),
            default => throw new LogicException('No rendering for ' . $call::class),
        };
    }

    /** @param list<string> $args c1, v1, c2, v2, …, [else] */
    private function renderCase(array $args): string
    {
        $sql = 'CASE';

        for ($i = 0; $i + 1 < count($args); $i += 2) {
            $sql .= ' WHEN ' . $args[$i] . ' THEN ' . $args[$i + 1];
        }

        return $sql . (count($args) % 2 === 1 ? ' ELSE ' . $args[count($args) - 1] : '') . ' END';
    }

    private function column(Node $node, string $name): string
    {
        if ($this->bare) {
            return $this->dialect->quote($name);
        }

        return ($node->qualifier ?? $this->dialect->quote((string) $node->alias)) . '.' . $this->dialect->quote($name);
    }

    private function param(int|float|string|bool|null|Param $value): string
    {
        if ($this->inline) {
            return $value instanceof Param
                ? throw new PlacementException(PlacementError::ParamInDdl, sprintf('Parameter :%s.', $value->name))
                : $this->dialect->literal($value);
        }

        $root = $this->root ?? $this;
        $root->params[] = $value;

        return self::PARAM . (count($root->params) - 1) . self::PARAM;
    }

    /** Placeholders are numbered in text order, whatever order they were created in. */
    /** @return array<string, SqlType> the columns a statement returns: its select list or RETURNING */
    private static function resultColumns(Statement $statement): array
    {
        $values = match (true) {
            $statement instanceof SelectQuery => $statement->getSelect(),
            $statement instanceof InsertQuery, $statement instanceof ModifyingQuery => $statement->getReturning(),
            default => [],
        };

        return array_map(static fn ($v): SqlType => $v->expression->sqlType(), $values);
    }

    private function finish(string $sql): CompiledQuery
    {
        $params = [];
        $sql = (string) preg_replace_callback(
            '/\x00(\d+)\x00/',
            function (array $m) use (&$params): string {
                $params[] = $this->params[(int) $m[1]];

                return $this->dialect->placeholder(count($params));
            },
            $sql,
        );

        return new CompiledQuery($sql, $params, $this->columns);
    }
}
