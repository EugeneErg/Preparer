<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\NumericType;

/**
 * INSERT, UPDATE, DELETE.
 *
 * @internal
 */
final class ChangeBuilder
{
    /** While ON CONFLICT … DO UPDATE is built: the insert whose excluded.col is meant. */
    public ?InsertQuery $conflicting = null;

    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function insert(Node $node): InsertQuery
    {
        [$table] = $this->target($this->tree->first($node, 'target'), new Scope());
        $columns = $this->tree->differentNames($this->tree->tokens($node, 'name'));
        $default = $node->get('defaultValues');

        if ($default !== null && $columns !== []) {
            throw $this->tree->error($default instanceof Token ? $default : $node, 'DEFAULT VALUES is of every column: no names before it.');
        }

        // as the standard has it, all the columns in their order: known when the table is described
        if ($default === null && $columns === []) {
            $columns = array_map('strval', array_keys($table->getColumns()));

            if ($columns === []) {
                throw $this->tree->error($node, sprintf('Name the columns: INSERT INTO %s (a, b) …, or describe the table.', $table->getName()));
            }
        }

        if ($default !== null) {
            $insert = new InsertQuery($table);
            $expressions = [];
        } elseif (($values = $this->tree->first($node, 'values', false)) !== null) {
            $rows = [];

            foreach ($this->tree->nodes($values) as $row) {
                $cells = array_map(fn (Node $e): AbstractType => AbstractType::of($this->builder->expressions->expr($e, new Scope())), $this->tree->nodes($row));

                if (count($cells) !== count($columns)) {
                    throw $this->tree->error($row, sprintf('%d columns, %d values.', count($columns), count($cells)));
                }

                $rows[] = $cells;
            }

            if (count($rows) === 1) {
                $insert = new InsertQuery($table);
                $expressions = $rows[0];
            } else {
                // several rows: an insert from Values, a PHP value where the cell is one
                $insert = new InsertQuery($table, new Values(...array_map(
                    static fn (array $cells): array => array_combine($columns, array_map(static fn (AbstractType $cell): mixed => self::cell($cell), $cells)),
                    $rows,
                )));
                $expressions = [];
            }
        } else {
            $queryNode = $this->tree->first($node, 'query');
            $source = $this->builder->queries->simple($queryNode);

            if ($source !== null && $this->tree->first($source, 'items', false) === null) {
                // INSERT INTO t (a, b) FROM …: without a list, the columns by their names
                $read = $this->builder->queries->select($source, null);
                $source = (new Rows())->from($read);
                $expressions = array_map(fn (string $c): AbstractType => AbstractType::of($this->builder->names->property($read, $c, $queryNode)), $columns);
            } elseif ($source !== null) {
                $items = [];
                $source = $this->builder->queries->select($source, null, $items);
                $expressions = array_map(static fn (array $item): AbstractType => $item[0], $items ?? []);
            } else {
                $read = $this->builder->with->columnsNamed($queryNode, $columns, null);
                $expressions = array_values($read->getSelect());
                $source = (new Rows())->from($read);
            }

            if (count($columns) !== count($expressions)) {
                throw $this->tree->error($node, sprintf('%d columns, %d values.', count($columns), count($expressions)));
            }

            // INSERT INTO t (cols) SELECT …: the select is the body, its columns named after the target's.
            $insert = new InsertQuery($table, new SelectQuery(array_combine($columns, $expressions), $source));
        }

        if ($insert->source === null) {
            if (count($columns) !== count($expressions)) {
                throw $this->tree->error($node, sprintf('%d columns, %d values.', count($columns), count($expressions)));
            }

            $insert->set(array_combine($columns, $expressions));
        }

        if (($overriding = $node->get('overriding')) instanceof Token) {
            $insert->overriding(Overriding::from(strtoupper($overriding->groups['whose'])));
        }

        $scope = new Scope();
        $scope->add($table, $this->tree->aliasOf($this->tree->first($node, 'target')) ?? $table->getName());
        $this->conflict($node, $insert, $scope);
        $this->returning($node, $scope, $insert->returning(...));

        return $insert;
    }

    /** ON CONFLICT [(key)] DO NOTHING | DO UPDATE SET … [WHERE …]; excluded.col is the row not inserted. */
    private function conflict(Node $node, InsertQuery $insert, Scope $scope): void
    {
        $conflict = $this->tree->first($node, 'conflict', false);

        if ($conflict === null) {
            return;
        }

        $key = ($list = $this->tree->first($conflict, 'key', false)) === null
            ? []
            : array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($list, 'name'));
        $update = $this->tree->first($conflict, 'doUpdate', false);

        if ($update === null) {
            $insert->onConflictDoNothing(...$key);

            return;
        }

        if ($key === []) {
            throw $this->tree->error($conflict, 'DO UPDATE needs the key: ON CONFLICT (column, …).');
        }

        $this->conflicting = $insert;

        try {
            $set = $this->assignments($update, $scope, $insert->into);
            $where = $this->tree->first($update, 'where', false);
            $insert->onConflictUpdate($key, $set, $where === null ? null : $this->builder->expressions->condition($where, $scope));
        } finally {
            $this->conflicting = null;
        }
    }

    /** A cell of Values: a PHP value where it is one. */
    public static function cell(AbstractType $cell): mixed
    {
        return $cell->expression instanceof Literal && !$cell->expression->secret && !$cell->expression->bytes
            && ($cell->expression->value === null || $cell->expression->type === SqlType::ofValue($cell->expression->value))
            ? $cell->expression->value
            : $cell;
    }

    public function modifying(Node $node): ModifyingQuery
    {
        $scope = new Scope();
        [$table] = $this->target($this->tree->first($node, 'target'), $scope);
        $limit = $node->get('limit');
        $limit = $limit instanceof Token ? $this->tree->rowCount($limit) : null;
        $statement = $node->name === 'update' ? new UpdateQuery($table, limit: $limit) : new DeleteQuery($table, limit: $limit);
        $add = static fn (Source $s, ?BooleanType $on, JoinType $t) => $statement->from($s, $on, $t);

        foreach ($this->tree->all($node, 'join') as $join) {
            $this->builder->sources->join($join, $scope, $add);
        }

        /** @var Rows|null $rows of FROM x, when x.sum(…) is asked of it: of each row changed */
        $rows = null;

        if (($using = $this->tree->first($node, 'using', false)) !== null) {
            $this->builder->sources->sources($using, $scope, $this->counted($node, $using) ? static function (Source $s) use ($scope, &$rows): void {
                $rows = $s instanceof Rows && !Walk::counted($s) ? $s : (new Rows())->from($s);
                $scope->correlated($s, $rows);
            } : $add);
        }

        if ($statement instanceof UpdateQuery) {
            $statement->set($this->assignments($node, $scope, $table));
        }

        $where = $this->tree->first($node, 'where', false);
        $where = $where === null ? null : $this->builder->expressions->condition($where, $scope);

        if ($rows !== null) {
            $this->attached($statement, $rows, $where);
        } elseif ($where !== null) {
            $statement->where($where);
        }

        if (($order = $this->tree->first($node, 'order', false)) !== null) {
            if ($limit === null) {
                throw $this->tree->error($order, 'ORDER BY of a change says which rows its LIMIT takes: ORDER BY x LIMIT 1000.');
            }

            foreach ($this->tree->all($order, 'orderItem') as $item) {
                $direction = $item->get('direction');
                $statement->orderBy(
                    AbstractType::of($this->builder->expressions->expr($this->tree->nodes($item)[0], $scope)),
                    $direction instanceof Token && strtolower($direction->value) === 'desc',
                    $this->builder->queries->nulls($item),
                );
            }
        }

        $this->returning($node, $scope, $statement->returning(...));

        return $statement;
    }

    public function merge(Node $node): MergeQuery
    {
        $scope = new Scope();
        [$table] = $this->target($this->tree->first($node, 'target'), $scope);
        $outside = new Scope(); // of a row that has no pair
        $using = null;
        $this->builder->sources->sources($node, $scope, static function (Source $s) use (&$using): void {
            $using = $s;
        });

        if (!$using instanceof Source) {
            throw $this->tree->error($node, 'MERGE … USING takes a source.');
        }

        if (($returning = $this->tree->first($node, 'returning', false)) !== null) {
            throw $this->tree->error($returning, 'RETURNING of MERGE is not supported yet: read the rows after it.');
        }

        $outside->add($using, $scope->nameOf($using));
        $merge = new MergeQuery($table, $using, $this->builder->expressions->condition($this->tree->first($node, 'on'), $scope));

        foreach ($this->tree->all($node, 'mergeWhen') as $clause) {
            $matched = $clause->get('unmatched') === null;
            $by = $clause->get('by');

            if ($by instanceof Token && ($matched || stripos($by->value, 'source') !== false)) {
                throw $this->tree->error($by, 'WHEN NOT MATCHED BY SOURCE is not supported: rows without a pair are deleted by DELETE … WHERE NOT EXISTS (FROM …).');
            }

            $and = $this->tree->first($clause, 'and also', false);

            try {
                $when = $and === null ? null : $this->builder->expressions->condition($and, $matched ? $scope : $outside);

                match (true) {
                    $clause->get('nothing') !== null => $matched ? $merge->whenMatchedNothing($when) : $merge->whenNotMatchedNothing($when),
                    ($insert = $this->tree->first($clause, 'mergeInsert', false)) !== null => $matched
                        ? throw $this->tree->error($insert, 'WHEN MATCHED has the row already: UPDATE SET …, DELETE or DO NOTHING.')
                        : $merge->whenNotMatchedInsert($this->mergeInsert($insert, $table, $outside), $when),
                    !$matched => throw $this->tree->error($clause, 'WHEN NOT MATCHED has no row to change: INSERT (…) VALUES (…) or DO NOTHING.'),
                    $clause->get('delete') !== null => $merge->whenMatchedDelete($when),
                    default => $merge->whenMatchedUpdate($this->assignments($clause, $scope, $table), $when),
                };
            } catch (\InvalidArgumentException $e) {
                throw $this->tree->error($clause, $e->getMessage());
            }
        }

        return $merge;
    }

    /** @return array<string, AbstractType> */
    private function mergeInsert(Node $node, Table $table, Scope $scope): array
    {
        $columns = $this->tree->differentNames($this->tree->tokens($node, 'name'));

        if (($default = $node->get('defaultValues')) !== null) {
            return $columns === [] ? [] : throw $this->tree->error($default instanceof Token ? $default : $node, 'DEFAULT VALUES is of every column: no names before it.');
        }

        $columns = $columns === [] ? array_map('strval', array_keys($table->getColumns())) : $columns;

        if ($columns === []) {
            throw $this->tree->error($node, 'Name the columns: INSERT (a, b) VALUES …, or describe the table.');
        }

        $cells = array_map(fn (Node $e): AbstractType => AbstractType::of($this->builder->expressions->expr($e, $scope)), $this->tree->nodes($this->tree->first($node, 'row')));

        return count($cells) === count($columns)
            ? array_combine($columns, $cells)
            : throw $this->tree->error($node, sprintf('%d columns, %d values.', count($columns), count($cells)));
    }

    /** @return array<string, AbstractType> */
    private function assignments(Node $node, Scope $scope, Table $table): array
    {
        $set = [];
        $elements = [];

        foreach ($this->tree->all($node, 'assign') as $assign) {
            $element = ($this->tree->nodes($assign)[1] ?? null)?->name === 'subscript';
            [$name, $value] = $this->assignment($assign, $scope, $table, $set);

            // a[1] = x, a[2] = y are of one array
            if (isset($set[$name]) && !($element && isset($elements[$name]))) {
                throw $this->tree->twice($assign, $name);
            }

            $elements += $element ? [$name => true] : [];
            $set[$name] = $value;
        }

        foreach ($this->tree->all($node, 'assignRow') as $row) {
            $values = $this->row($row, $scope);
            $again = array_key_first(array_intersect_key($values, $set));
            $set += $again === null ? $values : throw $this->tree->twice($row, (string) $again);
        }

        return $set;
    }

    /** The rows of x that WHERE gives to each row changed; one that has none is left as it was, as FROM says. */
    private function attached(ModifyingQuery $statement, Rows $rows, ?BooleanType $where): void
    {
        $sources = array_map(spl_object_id(...), Walk::subtreeSources($rows));
        $on = null;

        foreach ($where === null ? [] : Walk::conjuncts($where->expression) as $part) {
            $condition = new BooleanType($part);

            // x.sum(…) > 5 is asked of all its rows, x.user_id = u.id says which they are
            if (Walk::contexts($part) === [] && array_intersect(array_map(spl_object_id(...), Walk::sources($part)), $sources) !== []) {
                $on = $on === null ? $condition : $on->and($condition);
            } else {
                $statement->where($condition);
            }
        }

        $statement->from($rows, $on, JoinType::Correlate)->where($rows->exists());
    }

    /** FROM orders x — alone there, and x.sum(…) is asked of it. */
    private function counted(Node $change, Node $using): bool
    {
        $first = $this->tree->first($using, 'source');
        $names = $this->tree->tokens($first, 'name');
        $name = $this->tree->aliasOf($first) ?? (isset($names[0]) ? $this->tree->unquote($names[0]->value) : null);

        return $name !== null && $this->tree->all($using, 'join') === [] && $this->asks($change, $name);
    }

    private function asks(Node $node, string $name): bool
    {
        if ($node->name === 'rowsCall' && strcasecmp($this->tree->unquote($this->tree->tokens($node, 'name')[0]->value), $name) === 0) {
            return true;
        }

        return array_filter($this->tree->nodes($node), fn (Node $n): bool => $this->asks($n, $name)) !== [];
    }

    /**
     * (a, b) = (1, o.sum(o.total)): each column its value.
     *
     * @return array<string, AbstractType>
     */
    private function row(Node $row, Scope $scope): array
    {
        [$columns, $value] = $this->tree->nodes($row);
        $names = $this->tree->differentNames($this->tree->tokens($columns, 'name'));

        if ($value->name === 'row') {
            $cells = array_map(fn (Node $e): AbstractType => AbstractType::of($this->builder->expressions->expr($e, $scope)), $this->tree->nodes($value));

            return count($cells) === count($names)
                ? array_combine($names, $cells)
                : throw $this->tree->error($row, sprintf('%d columns, %d values.', count($names), count($cells)));
        }

        throw $this->tree->error($row, 'A query stands in FROM and JOIN only: UPDATE t CORRELATE orders o ON o.user_id = t.id SET a = o.sum(o.total), b = o.count().');
    }

    /**
     * column = x, or column[i] = x: the array with that element set.
     *
     * @param array<string, AbstractType> $set what is set before it
     * @return array{string, AbstractType}
     */
    private function assignment(Node $assign, Scope $scope, Table $table, array $set): array
    {
        $parts = $this->tree->nodes($assign);
        $names = $this->tree->tokens($parts[0], 'name');
        $name = $this->tree->unquote($names[count($names) - 1]->value);

        // SET data.client: of the table's own name or alias it would be a column of it
        if (count($names) > 2 || count($names) === 2 && isset($table->getColumns()[$first = $this->tree->unquote($names[0]->value)])
            && !isset($table->getColumns()[$name]) && $scope->find($first) === []) {
            throw $this->tree->error($assign, 'A column is set, not a member of its JSON: data = data || CAST(\'{"…": …}\' AS json).');
        }

        $value = AbstractType::of($this->builder->expressions->expr($parts[count($parts) - 1], $scope));

        if ($parts[1]->name !== 'subscript') {
            return [$name, $value];
        }

        $before = $set[$name] ?? null;
        $array = $before instanceof ArrayType ? $before : $this->builder->arrays->array($assign, $this->builder->names->property($table, $name, $assign));

        return [$name, $array->with(new NumericType($this->builder->expressions->expr($this->tree->nodes($parts[1])[0], $scope)), $value)];
    }

    /** @return array{Table, ?string} */
    private function target(Node $node, Scope $scope): array
    {
        $first = $node->children[0];
        $table = $first instanceof Token && $first->name === 'object' ? $this->tree->object($first) : null;
        $table ??= $first instanceof Token ? new Table($this->tree->unquote($first->value)) : $this->tree->tableInSchema($first);

        if (!$table instanceof Table) {
            throw $this->tree->error($node, 'The target must be a table.');
        }

        $alias = $this->tree->aliasOf($node);
        $scope->add($table, $alias ?? $table->getName());

        return [$table, $alias];
    }

    /** @param callable(array<string, AbstractType>): mixed $returning */
    private function returning(Node $node, Scope $scope, callable $returning): void
    {
        $list = $this->tree->first($node, 'returning', false);

        if ($list === null) {
            return;
        }

        $returning($this->builder->queries->selected($this->builder->queries->items($this->tree->first($list, 'items'), $scope, false, $scope->sources), $node));
    }
}
