<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Query\Shape;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\JsonPatch;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeCase;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\RowsOfTable;
use EugeneErg\Preparer\Query\SeveralChanges;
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
            $what = new SelectQuery([]);
        } elseif (($values = $this->tree->first($node, 'values', false)) !== null) {
            $rows = [];

            foreach ($this->tree->nodes($values) as $row) {
                $cells = array_map(fn (Node $e): AbstractType => AbstractType::of($this->builder->expressions->expr($e, new Scope())), $this->tree->nodes($row));

                if (count($cells) !== count($columns)) {
                    throw $this->tree->error($row, sprintf('%d columns, %d values.', count($columns), count($cells)));
                }

                $rows[] = $cells;
            }

            // several rows: an insert from Values, a PHP value where the cell is one
            $what = count($rows) === 1
                ? new SelectQuery(array_combine($columns, $rows[0]))
                : new Values(...array_map(
                    static fn (array $cells): array => array_combine($columns, array_map(static fn (AbstractType $cell): mixed => self::cell($cell), $cells)),
                    $rows,
                ));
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
            $what = new SelectQuery(array_combine($columns, $expressions), $source);
        }

        $insert = new InsertQuery($table, $what);

        if (($overriding = $node->get('overriding')) instanceof Token) {
            $insert = $insert->overriding(Overriding::from(strtoupper($overriding->groups['whose'])));
        }

        $scope = new Scope();
        $scope->add($table, $this->tree->aliasOf($this->tree->first($node, 'target')) ?? $table->getName());
        $insert = $this->conflict($node, $insert, $scope);

        $shape = $this->returned($node, $scope, $table);

        return $insert->returning($shape->values, $shape);
    }

    /** ON CONFLICT [(key)] DO NOTHING | DO UPDATE SET … [WHERE …]; excluded.col is the row not inserted. */
    private function conflict(Node $node, InsertQuery $insert, Scope $scope): InsertQuery
    {
        $conflict = $this->tree->first($node, 'conflict', false);

        if ($conflict === null) {
            return $insert;
        }

        $key = ($list = $this->tree->first($conflict, 'key', false)) === null
            ? []
            : array_map(fn (Node $k): AbstractType => AbstractType::of($this->builder->expressions->expr($k, $scope)), $this->tree->nodes($list));
        $among = $this->tree->first($conflict, 'where', false);
        $among = $among === null ? null : $this->builder->expressions->condition($among, $scope);
        $update = $this->tree->first($conflict, 'doUpdate', false);

        if ($update === null) {
            return $insert->onConflictDoNothing($key, $among);
        }

        if ($key === []) {
            throw $this->tree->error($conflict, 'DO UPDATE needs the key: ON CONFLICT (column, …).');
        }

        return $this->builder->names->withRows(['excluded' => $insert->into->excluded()], function () use ($update, $scope, $insert, $key, $among): InsertQuery {
            $set = $this->assignments($update, $scope, $insert->into);
            $where = $this->tree->first($update, 'where', false);

            return $insert->onConflictUpdate($key, $set, $where === null ? null : $this->builder->expressions->condition($where, $scope), $among);
        });
    }

    /** A cell of Values: a PHP value where it is one. */
    public static function cell(AbstractType $cell): mixed
    {
        return $cell->expression instanceof Literal && !$cell->expression->secret && !$cell->expression->bytes
            && ($cell->expression->value === null || $cell->expression->type === SqlType::ofValue($cell->expression->value))
            ? $cell->expression->value
            : $cell;
    }

    /** UPDATE and DELETE of one table: in WITH, in a function. */
    public function modifying(Node $node): ModifyingQuery
    {
        $change = $this->changing($node);

        return $change instanceof ModifyingQuery ? $change : throw $this->tree->error($node, 'One table is changed here: several are, by a statement of its own.');
    }

    public function changing(Node $node): ModifyingQuery|SeveralChanges
    {
        $scope = new Scope();
        [$table] = $this->target($this->tree->first($node, 'target'), $scope);
        $limit = $node->get('limit');
        $limit = $limit instanceof Token ? $this->tree->rowCount($limit) : null;
        $changed = (new Rows(limit: $limit))->from($table);
        $add = static fn (Source $s, ?BooleanType $on, JoinType $t) => $changed->from($s, $on, $t);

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

        $targets = $this->tree->first($node, 'targets', false);
        $others = $targets === null ? [] : $this->targets($targets, $scope, $table);
        $written = $node->name === 'update' ? $this->byTable($node, $scope, $table) : [];
        $set = $written === [] ? null : array_map(fn (array $of): array => $this->assignments($node, $scope, $of[0], $of[1]), $written);

        $where = $this->tree->first($node, 'where', false);
        $where = $where === null ? null : $this->builder->expressions->condition($where, $scope);

        if ($rows !== null) {
            $this->attached($changed, $rows, $where);
        } elseif ($where !== null) {
            $changed->where($where);
        }

        if (($order = $this->tree->first($node, 'order', false)) !== null) {
            if ($limit === null) {
                throw $this->tree->error($order, 'ORDER BY of a change says which rows its LIMIT takes: ORDER BY x LIMIT 1000.');
            }

            foreach ($this->tree->all($order, 'orderItem') as $item) {
                $direction = $item->get('direction');
                $changed->orderBy(
                    AbstractType::of($this->builder->expressions->expr($this->tree->nodes($item)[0], $scope)),
                    $direction instanceof Token && strtolower($direction->value) === 'desc',
                    $this->builder->queries->nulls($item),
                );
            }
        }

        try {
            $one = $others === [] && count($written) < 2;
            $of = static fn (Table $t): RowsOfTable => RowsOfTable::of($changed, $t, counted: $one);
            $changes = $set === null
                ? array_map(static fn (Table $t): DeleteQuery => new DeleteQuery($t, $of($t)), [$table, ...$others])
                : array_map(static fn (array $w, array $values): UpdateQuery => new UpdateQuery($w[0], new SelectQuery($values), $of($w[0])), $written, $set);

            if (!$one) {
                if (($returning = $this->tree->first($node, 'returning', false)) !== null) {
                    throw $this->tree->error($returning, 'RETURNING is of one table: of several, it is not said which row goes with which.');
                }

                return new SeveralChanges(...$changes);
            }
        } catch (\LogicException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }

        $shape = $this->returned($node, $scope, $changes[0]->target);

        return $changes[0]->returning($shape->values, $shape);
    }

    /**
     * DELETE o, u FROM orders o JOIN users u ON …: the tables beside the first.
     *
     * @return non-empty-list<Table>
     */
    private function targets(Node $targets, Scope $scope, Table $first): array
    {
        $tables = [];

        foreach ($this->tree->nodes($targets) as $name) {
            $of = $name->children[0];
            $of = $of instanceof Token && $of->name === 'object' ? $this->builder->names->meant($name, $this->tree->object($of), $scope) : $this->builder->names->sourceNamed($name, $this->tree->unquote($this->tree->token($name, 'name')->value), $scope);
            $tables[] = $of instanceof Table && in_array($of, $scope->sources, true) ? $of : throw $this->tree->error($name, 'Rows are deleted from a table that stands in FROM.');
        }

        if (count($tables) === 1) {
            throw $this->tree->error($targets, 'Of one table: DELETE FROM orders o JOIN … — the first in FROM is the one.');
        }

        return in_array($first, $tables, true)
            ? array_values(array_filter($tables, static fn (Table $t): bool => $t !== $first)) ?: throw $this->tree->error($targets, 'One table is named twice.')
            : throw $this->tree->error($targets, 'The first table in FROM is among those deleted from: write it first.');
    }

    /**
     * SET o.status = …, u.paid = …: what is set, by the tables; a column alone is of the first.
     *
     * @return non-empty-list<array{Table, list<Node>}>
     */
    private function byTable(Node $node, Scope $scope, Table $table): array
    {
        $first = [];
        /** @var array<int, array{Table, non-empty-list<Node>}> $others */
        $others = [];

        foreach ($this->tree->all($node, 'assign') as $assign) {
            $names = $this->tree->tokens($this->tree->nodes($assign)[0], 'name');
            $name = $this->tree->unquote($names[0]->value);
            $of = isset($names[1]) ? $scope->own($name) : null;

            // data.client is of the JSON data, unless a table is named so: written() tells when it may be both
            if ($of === null || $of === $table) {
                $first[] = $assign;
            } elseif (!$of instanceof Table) {
                throw $this->tree->error($assign, sprintf('"%s" is no table: its rows are not changed.', $name));
            } elseif (($table->getColumns()[$name] ?? null)?->type->kind === TypeKind::Json) {
                throw $this->tree->error($assign, sprintf('"%s" is a column of "%s" and a table here: name the table otherwise.', $name, $table->getName()));
            } else {
                $others[spl_object_id($of)] = [$of, [...$others[spl_object_id($of)][1] ?? [], $assign]];
            }
        }

        // SET (a, b) = (1, 2) is of the first
        return $others !== [] && $first === [] && $this->tree->all($node, 'assignRow') === [] ? array_values($others) : [[$table, $first], ...array_values($others)];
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

        $outside->add($using, $scope->nameOf($using));
        $alone = new Scope(); // of a row of the table that has none
        $alone->add($table, $scope->nameOf($table));
        $merge = new MergeQuery($table, $using, $this->builder->expressions->condition($this->tree->first($node, 'on'), $scope));

        foreach ($this->tree->all($node, 'mergeWhen') as $clause) {
            $by = $clause->get('by');
            $case = match (true) {
                $clause->get('unmatched') === null => $by instanceof Token ? throw $this->tree->error($by, 'WHEN MATCHED is of both: BY SOURCE and BY TARGET go with NOT MATCHED.') : MergeCase::Matched,
                $by instanceof Token && stripos($by->value, 'source') !== false => MergeCase::NotMatchedBySource,
                default => MergeCase::NotMatched,
            };
            $rows = match ($case) {
                MergeCase::Matched => $scope,
                MergeCase::NotMatched => $outside,
                MergeCase::NotMatchedBySource => $alone,
            };

            $and = $this->tree->first($clause, 'and also', false);

            try {
                $when = $and === null ? null : $this->builder->expressions->condition($and, $rows);

                $insert = $this->tree->first($clause, 'mergeInsert', false);
                $nothing = $clause->get('nothing') !== null;
                $delete = $clause->get('delete') !== null;
                $merge = match ($case) {
                    MergeCase::NotMatched => match (true) {
                        $nothing => $merge->whenNotMatchedNothing($when),
                        $insert !== null => $merge->whenNotMatchedInsert($this->mergeInsert($insert, $table, $outside), $when, ($whose = $insert->get('overriding')) instanceof Token ? Overriding::from(strtoupper($whose->groups['whose'])) : null),
                        default => throw $this->tree->error($clause, 'WHEN NOT MATCHED has no row to change: INSERT (…) VALUES (…) or DO NOTHING.'),
                    },
                    MergeCase::Matched => match (true) {
                        $nothing => $merge->whenMatchedNothing($when),
                        $insert !== null => throw $this->tree->error($insert, 'WHEN MATCHED has the row already: UPDATE SET …, DELETE or DO NOTHING.'),
                        $delete => $merge->whenMatchedDelete($when),
                        default => $merge->whenMatchedUpdate($this->assignments($clause, $scope, $table), $when),
                    },
                    MergeCase::NotMatchedBySource => match (true) {
                        $nothing => $merge->whenNotMatchedBySourceNothing($when),
                        $insert !== null => throw $this->tree->error($insert, 'WHEN NOT MATCHED BY SOURCE has the row already: UPDATE SET …, DELETE or DO NOTHING.'),
                        $delete => $merge->whenNotMatchedBySourceDelete($when),
                        default => $merge->whenNotMatchedBySourceUpdate($this->assignments($clause, $alone, $table), $when),
                    },
                };
            } catch (\InvalidArgumentException $e) {
                throw $this->tree->error($clause, $e->getMessage());
            }
        }

        $shape = $this->returned($node, $scope, $table);

        return $merge->returning($shape->values, $shape);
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

    /**
     * @param list<Node>|null $assigns those of this table; null — all
     * @return array<string, AbstractType>
     */
    private function assignments(Node $node, Scope $scope, Table $table, ?array $assigns = null): array
    {
        $set = [];
        $elements = [];
        /** @var array<string, JsonPatch> $patches */
        $patches = [];

        foreach ($assigns ?? $this->tree->all($node, 'assign') as $assign) {
            $parts = $this->tree->nodes($assign);
            $written = array_pop($parts);
            [$name, $path] = $this->written($assign, $parts, $scope, $table);
            $value = AbstractType::of($this->builder->expressions->expr($written ?? $assign, $scope));

            // data.client = x, data.to.zip = y are of one JSON
            if ($path !== []) {
                if (isset($set[$name]) && !isset($patches[$name])) {
                    throw $this->tree->twice($assign, $name);
                }

                try {
                    $patches[$name] ??= new JsonPatch($this->builder->names->property($table, $name, $assign), described: true);
                    $set[$name] = AbstractType::of($patches[$name]->set($path, $value)->expression());
                } catch (\InvalidArgumentException $e) {
                    throw $this->tree->error($assign, $e->getMessage());
                }

                continue;
            }

            $element = isset($parts[1]);

            // a[1] = x, a[2] = y are of one array
            if (isset($set[$name]) && !($element && isset($elements[$name]))) {
                throw $this->tree->twice($assign, $name);
            }

            $elements += $element ? [$name => true] : [];
            $set[$name] = $element ? $this->element($assign, $parts[1], $value, $set[$name] ?? null, $table, $name, $scope) : $value;
        }

        foreach ($assigns !== null && $scope->sources[0] !== $table ? [] : $this->tree->all($node, 'assignRow') as $row) {
            $values = $this->row($row, $scope);
            $again = array_key_first(array_intersect_key($values, $set));
            $set += $again === null ? $values : throw $this->tree->twice($row, (string) $again);
        }

        return $set;
    }

    /** The rows of x that WHERE gives to each row changed; one that has none is left as it was, as FROM says. */
    private function attached(Rows $changed, Rows $rows, ?BooleanType $where): void
    {
        $sources = array_map(spl_object_id(...), Walk::subtreeSources($rows));
        $on = null;

        foreach ($where === null ? [] : Walk::conjuncts($where->expression) as $part) {
            $condition = new BooleanType($part);

            // x.sum(…) > 5 is asked of all its rows, x.user_id = u.id says which they are
            if (Walk::contexts($part) === [] && array_intersect(array_map(spl_object_id(...), Walk::sources($part)), $sources) !== []) {
                $on = $on === null ? $condition : $on->and($condition);
            } else {
                $changed->where($condition);
            }
        }

        $changed->from($rows, $on, JoinType::Correlate)->where($rows->exists());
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
     * What is on the left of =: a column, and the way inside its JSON — none for a column itself and an element of an array.
     *
     * @param list<Node> $parts
     * @return array{string, list<Expression>}
     */
    private function written(Node $assign, array $parts, Scope $scope, Table $table): array
    {
        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($parts[0], 'name'));
        $columns = $table->getColumns();
        $own = isset($names[1]) && $scope->find($names[0]) !== []; // o.data of the table o
        $json = static fn (string $name): bool => ($columns[$name] ?? null)?->type->kind === TypeKind::Json;

        // data.client: the column client of the table data, or the member client of the column data
        if ($own && isset($columns[$names[1]]) && $json($names[0]) && isset($columns[$names[0]]->type->members[$names[1]])) {
            throw $this->tree->error($assign, sprintf('"%s.%s" may be the column "%2$s" of "%1$s" and the member "%2$s" of the column "%1$s": name the table otherwise.', $names[0], $names[1]));
        }

        if (isset($names[1]) && (!isset($columns[$names[0]]) || $own && isset($columns[$names[1]]))) {
            array_shift($names); // what is not known here is taken for the name of the table
        }

        $name = array_shift($names) ?? '';
        $steps = array_slice($parts, 1);

        if ($names === [] && ($steps === [] || count($steps) === 1 && $steps[0]->name === 'subscript' && !$json($name))) {
            return [$name, []];
        }

        if (!$json($name)) {
            throw $this->tree->error($assign, sprintf('"%s" is not a column of JSON described with Column::json([…]): nothing is set inside it.', $name));
        }

        return [$name, [
            ...array_map(static fn (string $n): Expression => new Literal($n, SqlType::String), $names),
            ...array_map(fn (Node $step): Expression => $step->name === 'subscript'
                ? $this->builder->expressions->expr($this->tree->nodes($step)[0], $scope)
                : new Literal($this->tree->unquote($this->tree->token($step, 'name')->value), SqlType::String), $steps),
        ]];
    }

    /** column[i] = x: the array with that element set, and those set before it. */
    private function element(Node $assign, Node $subscript, AbstractType $value, ?AbstractType $before, Table $table, string $name, Scope $scope): AbstractType
    {
        $array = $before instanceof ArrayType ? $before : $this->builder->arrays->array($assign, $this->builder->names->property($table, $name, $assign));

        return $array->with(new NumericType($this->builder->expressions->expr($this->tree->nodes($subscript)[0], $scope)), $value);
    }

    /** @return array{Table, ?string} */
    private function target(Node $node, Scope $scope): array
    {
        $this->tree->notOnly($node);
        $first = $node->children[0];
        $table = $first instanceof Token && $first->name === 'object' ? $this->tree->object($first) : null;
        $table ??= $first instanceof Token ? new Table($this->tree->unquote($first->value)) : $this->tree->tableInSchema($first);

        if (!$table instanceof Table) {
            throw $this->tree->error($node, 'The target must be a table.');
        }

        $table = $this->builder->names->occurrence($table);
        $alias = $this->tree->aliasOf($node);
        $scope->add($table, $alias ?? $table->getName());

        return [$table, $alias];
    }

    private function returned(Node $node, Scope $scope, Table $table): Shape
    {
        $list = $this->tree->first($node, 'returning', false);

        if ($list === null) {
            return Shape::of([]);
        }

        $new = new Row($table, static fn (string $name): never => throw new \InvalidArgumentException(sprintf('Write "%1$s": a column is what the row has now, of one deleted — what it had; old.%1$s is what it was before.', $name)));

        return Shape::of($this->builder->names->withRows(
            ['old' => $table->old(), 'new' => $new],
            fn (): array => $this->builder->queries->selected($this->builder->queries->items($this->tree->first($list, 'items'), $scope, false, $scope->sources), $node),
        ));
    }
}
