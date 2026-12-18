<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\JoinType;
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

/**
 * Turns the parse tree of SqlGrammar into the same objects the API builds by hand.
 * Nothing is compiled here: the result goes to the usual compilers.
 *
 * @internal
 */
final class Builder
{
    /** @var array<string, true> */
    private array $usedBindings = [];

    /** @param array<string, int|float|string|bool|null> $bindings */
    public function __construct(
        private readonly string $subject,
        private readonly array $bindings,
    ) {
    }

    public function statement(Node $root): Statement
    {
        $node = $this->nodes($root)[0] ?? throw $this->error($root, 'Empty statement.');
        $result = match ($node->name) {
            'query' => $this->topQuery($node),
            'insert' => $this->insert($node),
            'update', 'delete' => $this->modifying($node),
            default => throw $this->error($node, 'Unexpected ' . $node->name . '.'),
        };
        $this->checkBindings($root);

        return $result;
    }

    public function fragment(Node $root): AbstractType
    {
        $node = $this->nodes($root)[0] ?? throw $this->error($root, 'Empty expression.');
        $result = AbstractType::of($this->expr($node, new Scope()));
        $this->checkBindings($root);

        return $result;
    }

    // ------------------------------------------------------------ statements

    private function topQuery(Node $node): SelectQuery
    {
        $query = $this->query($node, null);

        if (!$query instanceof SelectQuery) {
            throw $this->error($node, 'A UNION is a source, not a statement: put it into FROM (…).');
        }

        return $query;
    }

    private function query(Node $node, ?Scope $outer): SelectQuery|Union
    {
        $selects = [$this->first($node, 'select')];
        $distinct = null;
        $operator = null;

        foreach ($this->all($node, 'union') as $union) {
            $selects[] = $this->first($union, 'select');
            $all = $union->get('all') !== null;
            $op = ($token = $union->get('op')) instanceof Token ? strtoupper(trim($token->value)) : 'UNION';
            $written = $op . ($all ? ' ALL' : '');

            if ($operator !== null && $operator !== $op) {
                // INTERSECT binds tighter than the others in SQL; we do not make the reader remember it.
                throw $this->error($union, sprintf('%s and %s are mixed; put one of them into FROM (…).', $operator, $op));
            }

            if ($distinct !== null && $distinct === $all) {
                throw $this->error($union, sprintf('%s and %s are mixed; write one of them.', $op, $written === $op ? $op . ' ALL' : $op));
            }

            $operator = $op;
            $distinct = !$all;
        }

        if (count($selects) === 1) {
            return $this->select($selects[0], $outer);
        }

        $parts = array_map(fn (Node $s): SelectQuery => $this->select($s, $outer), $selects);

        $distinct = (bool) $distinct;

        return match ($operator) {
            'INTERSECT' => Union::intersect($distinct, ...$parts),
            'EXCEPT' => Union::except($distinct, ...$parts),
            default => new Union($distinct, ...$parts),
        };
    }

    /**
     * @param list<array{AbstractType, ?string}>|null $items receives the select list instead of select() (INSERT … SELECT)
     * @param-out list<array{AbstractType, ?string}>|null $items
     */
    private function select(Node $node, ?Scope $outer, ?array &$items = null): SelectQuery
    {
        $query = new SelectQuery(
            $node->get('distinct') !== null,
            ($limit = $node->get('limit')) instanceof Token ? (int) $limit->value : null,
            ($offset = $node->get('offset')) instanceof Token ? (int) $offset->value : 0,
        );
        $scope = new Scope($query, $outer);
        $this->sources($node, $scope, static fn (Source $s, ?BooleanType $on, JoinType $t) => $query->from($s, $on, $t));

        $list = [];

        foreach ($this->all($this->first($node, 'items', false), 'item') as $item) {
            $list[] = [AbstractType::of($this->expr($this->nodes($item)[0], $scope)), $this->nameOf($item)];
        }

        if ($items !== null) {
            $items = $list;
        } else {
            $select = [];

            foreach ($list as [$value, $alias]) {
                $alias ??= $value->expression instanceof Field ? $value->expression->name
                    : throw $this->error($node, 'A computed column needs a name: write … AS name.');
                $select[$alias] = $value;
            }

            $query->select($select);
        }

        if (($where = $this->first($node, 'where', false)) !== null) {
            $query->where($this->condition($where, $scope));
        }

        if (($group = $this->first($node, 'group', false)) !== null) {
            $query->groupBy(...array_map(fn (Node $e): AbstractType => AbstractType::of($this->expr($e, $scope)), $this->nodes($group)));
        }

        if (($having = $this->first($node, 'having', false)) !== null) {
            $query->having($this->condition($having, $scope));
        }

        foreach ($this->all($this->first($node, 'order', false), 'orderItem') as $order) {
            $direction = $order->get('direction');
            $query->orderBy(
                AbstractType::of($this->expr($this->nodes($order)[0], $scope)),
                $direction instanceof Token && strtolower($direction->value) === 'desc',
            );
        }

        return $query;
    }

    private function insert(Node $node): InsertQuery
    {
        [$table] = $this->target($this->first($node, 'target'), new Scope());
        $columns = array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($node, 'name'));

        if (($values = $this->first($node, 'values', false)) !== null) {
            $insert = new InsertQuery($table);
            $expressions = array_map(fn (Node $e): AbstractType => AbstractType::of($this->expr($e, new Scope())), $this->nodes($values));
        } else {
            $queryNode = $this->first($node, 'query');

            if ($this->all($queryNode, 'union') !== []) {
                throw $this->error($queryNode, 'INSERT … SELECT … UNION is not supported yet.');
            }

            $items = [];
            $source = $this->select($this->first($queryNode, 'select'), null, $items);
            $expressions = array_map(static fn (array $item): AbstractType => $item[0], $items ?? []);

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
        $scope->add($table, $table->getName());
        $this->returning($node, $scope, $insert->returning(...));

        return $insert;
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
                [$column, $value] = $this->nodes($assign);
                $names = $this->tokens($column, 'name');
                $set[$this->unquote($names[count($names) - 1]->value)] = AbstractType::of($this->expr($value, $scope));
            }

            $statement->set($set);
        }

        if (($where = $this->first($node, 'where', false)) !== null) {
            $statement->where($this->condition($where, $scope));
        }

        $this->returning($node, $scope, $statement->returning(...));

        return $statement;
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

        $values = [];

        foreach ($this->all($this->first($list, 'items'), 'item') as $item) {
            $value = AbstractType::of($this->expr($this->nodes($item)[0], $scope));
            $name = $this->nameOf($item) ?? ($value->expression instanceof Field ? $value->expression->name
                : throw $this->error($item, 'A computed column needs a name: write … AS name.'));
            $values[$name] = $value;
        }

        $returning($values);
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
        $add($source, $on === null ? null : $this->condition($on, $scope), $joinType);
    }

    private function source(Node $node, Scope $scope): Source
    {
        $first = $node->children[0];
        $alias = $this->aliasOf($node);

        if ($first instanceof Node) {
            $source = $this->query($this->first($first, 'query'), $scope);
        } elseif ($first->name === 'object') {
            $source = $this->object($first);

            if (!$source instanceof Source) {
                throw $this->error($node, 'This object is not a source: a table, a query, a union or Values.');
            }
        } else {
            $source = new Table($this->unquote($first->value));
            $alias ??= $source->getName();
        }

        $scope->add($source, $alias);

        return $source;
    }

    // ------------------------------------------------------------ expressions

    private function condition(Node $node, Scope $scope): BooleanType
    {
        return new BooleanType($this->expr($this->nodes($node)[0], $scope));
    }

    private function expr(Node $node, Scope $scope): Expression
    {
        $parts = $this->nodes($node);

        return match ($node->name) {
            'or' => count($parts) === 1 ? $this->expr($parts[0], $scope) : new AnyOf(...$this->each($parts, $scope)),
            'and' => count($parts) === 1 ? $this->expr($parts[0], $scope) : new AllOf(...$this->each($parts, $scope)),
            'not' => count($this->tokens($node, 'negate')) % 2 === 1 ? new Not($this->expr($parts[0], $scope)) : $this->expr($parts[0], $scope),
            'compare' => $this->compare($node, $scope),
            'sum', 'product' => $this->arithmetic($node, $scope),
            'unary' => $node->get('minus') !== null
                ? new Minus(new Literal(0), $this->expr($parts[0], $scope))
                : $this->expr($parts[0], $scope),
            'paren' => $this->expr($parts[0], $scope),
            'exists' => $this->exists($node, $scope),
            'call' => $this->call($node, $scope),
            'case' => $this->caseWhen($node, $scope),
            'function' => $this->function($node, $scope),
            'extract' => new Extract(
                DatePart::from(strtoupper($this->token($node, 'part')->value)),
                $this->expr($this->nodes($node)[0], $scope),
            ),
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
        $left = $this->expr($parts[0], $scope);

        if ($node->get('isNull') !== null) {
            return $node->get('isNot') !== null ? new Not(new IsNull($left)) : new IsNull($left);
        }

        foreach (['in', 'like', 'between'] as $name) {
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

        $right = $this->expr($parts[1], $scope);

        return match ($op->value) {
            '=' => new Equals($left, $right),
            '<>', '!=' => new NotEquals($left, $right),
            '<' => new Less($left, $right),
            '<=' => new LessOrEquals($left, $right),
            '>' => new Greater($left, $right),
            default => new GreaterOrEquals($left, $right),
        };
    }

    private function predicate(Node $node, Expression $left, Scope $scope): Expression
    {
        $operands = $this->nodes($node);

        return match ($node->name) {
            'like' => new Like($left, $this->expr($operands[0], $scope)),
            'between' => new Between($left, $this->expr($operands[0], $scope), $this->expr($operands[1], $scope)),
            default => $this->in($node, $left, $scope),
        };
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
            $subquery = $this->query($query, $scope);

            return $subquery instanceof SelectQuery
                ? new InQuery($left, $subquery)
                : throw $this->error($node, 'IN of a UNION is not supported.');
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
        $name = strtolower($this->token($node, 'function')->value);
        $arguments = $this->each($this->nodes($node), $scope);
        $count = ['coalesce' => null, 'concat' => null, 'lower' => 1, 'upper' => 1, 'length' => 1, 'char_length' => 1, 'now' => 0, 'current_timestamp' => 0][$name] ?? null;

        if ($count !== null && count($arguments) !== $count) {
            throw $this->error($node, sprintf('%s takes %d argument(s).', strtoupper($name), $count));
        }

        if (in_array($name, ['coalesce', 'concat'], true) && $arguments === []) {
            throw $this->error($node, strtoupper($name) . ' needs arguments.');
        }

        return match ($name) {
            'coalesce' => new Coalesce(...$arguments),
            'concat' => new Concat(...$arguments),
            'lower' => new Lower(...$arguments),
            'upper' => new Upper(...$arguments),
            'length', 'char_length' => new Length(...$arguments),
            default => new Now(),
        };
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

            $value = $this->expr($child, $scope);
            $result = $result === null ? $value : match ($op) {
                '||' => new Concat($result, $value),
                '+' => new Plus($result, $value),
                '-' => new Minus($result, $value),
                '*' => new Times($result, $value),
                default => new Divide($result, $value),
            };
        }

        return $result ?? throw $this->error($node, 'Empty expression.');
    }

    private function exists(Node $node, Scope $scope): Exists
    {
        $first = $node->children[0];

        if ($first instanceof Token) {
            $query = $this->object($first);

            return $query instanceof SelectQuery ? new Exists($query) : throw $this->error($node, 'EXISTS needs a query.');
        }

        $query = $this->query($this->first($first, 'query'), $scope);

        return $query instanceof SelectQuery ? new Exists($query) : throw $this->error($node, 'EXISTS of a UNION is not supported.');
    }

    /** COUNT(*), SUM(x)… without an object: an aggregate of the query being written. */
    private function call(Node $node, Scope $scope): Expression
    {
        $query = $scope->query ?? throw $this->error($node, 'An aggregate without a query here: write {$query}.count(), {$query}.sum(…).');
        $argument = $this->nodes($node)[0] ?? null;

        return $this->aggregate(
            strtolower($this->token($node, 'function')->value),
            $query,
            $argument === null ? null : $this->expr($argument, $scope),
            $node->get('distinct') !== null,
            $node,
        );
    }

    private function aggregate(string $function, SelectQuery $query, ?Expression $value, bool $distinct, Node $node): Expression
    {
        if ($function !== 'count' && $value === null) {
            throw $this->error($node, strtoupper($function) . ' needs a value.');
        }

        return match ($function) {
            'count' => new Count($query, $value, $distinct),
            'sum' => new Sum($query, $value ?? new Literal(0), $distinct),
            'avg' => new Avg($query, $value ?? new Literal(0), $distinct),
            'min' => new Min($query, $value ?? new Literal(0)),
            'max' => new Max($query, $value ?? new Literal(0)),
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

        if (!$object instanceof SelectQuery) {
            throw $this->error($node, 'Methods are called on queries: {$query}.count().');
        }

        $arguments = $this->each($this->nodes($member), $scope);

        if (strtolower($name) === 'exists') {
            return new Exists($object);
        }

        return $this->aggregate(strtolower($name), $object, $arguments[0] ?? null, false, $member);
    }

    private function property(object $object, string $name, Node $node): Expression
    {
        return match (true) {
            $object instanceof Table, $object instanceof View, $object instanceof Recursive => $object->__get($name)->expression,
            $object instanceof Values, $object instanceof Union => new Field($object, $name, SqlType::Unknown),
            $object instanceof UnionPart => new Field($object->union, $name, SqlType::Unknown, $object->number),
            $object instanceof SelectQuery => ($object->getSelect()[$name] ?? throw $this->error($node, sprintf('The query selects no "%s".', $name)))->expression,
            default => throw $this->error($node, 'This object has no columns.'),
        };
    }

    /** alias.column, or column alone when the query has one table */
    private function column(Node $node, Scope $scope): Expression
    {
        $names = array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($node, 'name'));

        if (count($names) === 2) {
            $sources = $scope->find($names[0]);

            if (count($sources) !== 1) {
                throw $this->error($node, $sources === []
                    ? sprintf('No source named "%s".', $names[0])
                    : sprintf('"%s" names a source in several subqueries: use the objects or other aliases.', $names[0]));
            }

            return $this->property($sources[0], $names[1], $node);
        }

        $tables = array_values(array_filter(
            $scope->sources,
            static fn (Source $s): bool => $s instanceof Table || $s instanceof Values,
        ));

        if (count($tables) !== 1 || count($scope->sources) !== 1) {
            throw $this->error($node, sprintf('Column "%s" is ambiguous here: write source.%1$s.', $names[0]));
        }

        return $this->property($tables[0], $names[0], $node);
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

    private function object(Token $token): object
    {
        if (preg_match('/' . Registry::PATTERN . '/u', $token->value, $m) !== 1) {
            throw $this->error($token, 'Not an object token.');
        }

        return Registry::object((int) $m[1]);
    }

    /** @return list<Node> */
    private function nodes(Node $node): array
    {
        return array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Node));
    }

    /** @return list<Token> */
    private function tokens(Node $node, string $name): array
    {
        return array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Token && $c->name === $name));
    }

    private function token(Node $node, string $name): Token
    {
        return $this->tokens($node, $name)[0] ?? throw $this->error($node, 'Expected ' . $name . '.');
    }

    /** @return ($required is true ? Node : Node|null) */
    private function first(?Node $node, string $name, bool $required = true): ?Node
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
    private function all(?Node $node, string $name): array
    {
        return $node === null ? [] : array_values(array_filter(
            $node->children,
            static fn ($c): bool => $c instanceof Node && $c->name === $name,
        ));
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

    private function unquote(string $name): string
    {
        $first = $name[0] ?? '';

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

    private function error(Node|Token|null $at, string $message): SyntaxException
    {
        return SyntaxException::at($this->subject, $at->offset ?? 0, $message);
    }
}
