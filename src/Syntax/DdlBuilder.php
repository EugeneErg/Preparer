<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Ddl\AnalyzeTable;
use EugeneErg\Preparer\Ddl\SetConstraints;
use EugeneErg\Preparer\Enum\OnCommit;
use EugeneErg\Preparer\Compiler\Ddl\ProceduresDdl;
use EugeneErg\Preparer\Routine\ProcedureBody;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Ddl\DropPolicy;
use EugeneErg\Preparer\Ddl\DropProcedure;
use EugeneErg\Preparer\Ddl\CreatePolicy;
use EugeneErg\Preparer\Ddl\CreateProcedure;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Routine\Body;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Routine\TriggerBody;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Compiler\Dialect\Collations;
use EugeneErg\Preparer\Ddl\CreateCollation;
use EugeneErg\Preparer\Ddl\CreateSchema;
use EugeneErg\Preparer\Ddl\DropCollation;
use EugeneErg\Preparer\Ddl\CreateSequence;
use EugeneErg\Preparer\Ddl\DropSequence;
use EugeneErg\Preparer\Ddl\RestartSequence;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateDatabase;
use EugeneErg\Preparer\Ddl\CreateTableLike;
use EugeneErg\Preparer\Ddl\DropDatabase;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Enum\CheckOption;
use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Ddl\DropIndex;
use EugeneErg\Preparer\Ddl\DropSchema;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Ddl\DropView;
use EugeneErg\Preparer\Ddl\RefreshMaterializedView;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\RowSecurity;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * DDL in the string syntax: the same objects as CreateTable, AlterTable… (docs/ddl.md, docs/syntax.md).
 * Types are the common names of both databases; a name we do not know is written as it is
 * (ColumnType::raw), as with objects.
 *
 * @internal
 */
final class DdlBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function statement(Node $node): DdlStatement
    {
        return match ($node->name) {
            'createTable' => $this->createTable($node),
            'alterTable' => $this->alterTable($node),
            'commentOn' => $this->commentOn($node),
            'setConstraints' => $this->setConstraints($node),
            'createSequence' => $this->createSequence($node),
            'restartSequence' => new RestartSequence($this->tree->sequence($this->tree->first($node, 'ddlTarget')), $this->whole($node)),
            'dropSequence' => new DropSequence($this->tree->sequence($this->tree->first($node, 'ddlTarget')), $node->get('ifExists') !== null, $node->get('cascade') !== null),
            'dropTable' => new DropTable(
                $this->nonEmpty(array_map(fn (Node $t): Table => $this->table($t), $this->tree->all($node, 'ddlTarget')), $node),
                $node->get('ifExists') !== null,
                $node->get('cascade') !== null,
                $node->get('temporary') !== null,
            ),
            'truncate' => $this->truncate($node),
            'analyzeTable' => $this->analyzeTable($node),
            'createIndex' => $this->createIndex($node),
            'dropIndex' => new DropIndex(
                $this->name($node),
                $this->table($this->tree->first($node, 'ddlTarget')),
                $node->get('ifExists') !== null,
            ),
            'createView' => $this->createView($node),
            'dropView' => new DropView($this->view($this->tree->first($node, 'ddlTarget'), $node->get('materialized') !== null), $node->get('ifExists') !== null, $node->get('cascade') !== null),
            'refresh' => new RefreshMaterializedView($this->view($this->tree->first($node, 'ddlTarget'), true)),
            'createFunction' => $this->createFunction($node),
            'dropFunction' => $this->dropFunction($node),
            'createProcedure' => $this->createProcedure($node),
            'dropProcedure' => $this->dropProcedure($node),
            'createTrigger' => $this->createTrigger($node),
            'dropTrigger' => new DropTrigger($this->name($node), $this->table($this->tree->first($node, 'ddlTarget')), $node->get('ifExists') !== null),
            'createPolicy' => $this->createPolicy($node),
            'dropPolicy' => new DropPolicy($this->name($node), $this->table($this->tree->first($node, 'ddlTarget')), $node->get('ifExists') !== null),
            'createDatabase' => new CreateDatabase($this->name($node)),
            'dropDatabase' => new DropDatabase($this->name($node), $node->get('ifExists') !== null),
            'createSchema' => new CreateSchema($this->name($node), $node->get('ifNotExists') !== null),
            'dropSchema' => new DropSchema($this->name($node), $node->get('ifExists') !== null, $node->get('cascade') !== null),
            'createCollation' => $this->createCollation($node),
            'dropCollation' => new DropCollation($this->name($node), $node->get('ifExists') !== null, $node->get('cascade') !== null),
            default => throw $this->tree->error($node, 'Unexpected ' . $node->name . '.'),
        };
    }

    private function createCollation(Node $node): CreateCollation
    {
        $said = ['provider' => 'icu', 'deterministic' => 'true'];

        foreach ($this->tree->all($node, 'collationOption') as $option) {
            $text = $option->get('text');
            $said[strtolower($this->tree->token($option, 'option')->value)] = $text instanceof Token ? substr(trim($text->value), 1, -1) : strtolower($this->tree->token($option, 'word')->value);
        }

        $rules = Collations::read($said['locale'] ?? '');

        if ($said['provider'] !== 'icu' || $rules === null || array_diff_key($said, ['provider' => 1, 'deterministic' => 1, 'locale' => 1]) !== []) {
            throw $this->tree->error($node, "CREATE COLLATION is of a language of ICU: (provider = icu, locale = 'en-u-kn-true'), where kn-true counts numbers, ks-level2 ignores case, ks-level1 accents too, ks-level1-kc-true accents alone, kf-upper puts capitals first.");
        }

        if (($said['deterministic'] === 'false') !== ($rules['ignoreCase'] || $rules['ignoreAccents'])) {
            throw $this->tree->error($node, 'deterministic = false goes with rules that ignore case or accents, and with them alone: else equal strings are of the same bytes.');
        }

        return new CreateCollation($this->name($node), ...$rules, ifNotExists: $node->get('ifNotExists') !== null);
    }

    // ------------------------------------------------------------ tables

    private function onCommit(Node $table, bool $temporary): ?OnCommit
    {
        $said = $this->tree->first($table, 'onCommit', false) ?? (($as = $this->tree->first($table, 'as', false)) === null ? null : $this->tree->first($as, 'onCommit', false));

        if ($said === null) {
            return null;
        }

        if (!$temporary) {
            throw $this->tree->error($said, 'ON COMMIT is of a temporary table: CREATE TEMPORARY TABLE.');
        }

        // PRESERVE ROWS is what is without it
        return OnCommit::tryFrom(strtoupper((string) preg_replace('/\s+/', ' ', trim($this->tree->token($said, 'what')->value))));
    }

    private function createTable(Node $node): DdlStatement
    {
        $target = $this->tree->first($node, 'ddlTarget');
        $ifNotExists = $node->get('ifNotExists') !== null;
        $temporary = $node->get('temporary') !== null;
        $onCommit = $this->onCommit($node, $temporary);

        if (($as = $this->tree->first($node, 'as', false)) !== null) {
            $data = $as->get('data');

            return new CreateTableAs($this->table($target), $this->namedQuery($as), $ifNotExists, !$data instanceof Token || preg_match('/\sno\s/i', $data->value) !== 1, $temporary, $onCommit);
        }

        if (($like = $this->tree->first($node, 'like', false)) !== null) {
            return $like->get('all') === null
                ? throw $this->tree->error($like, 'LIKE alone copies names and types without defaults, keys and indexes, and MySQL has no such copy: write (LIKE t INCLUDING ALL).')
                : new CreateTableLike($this->table($target), $this->table($this->tree->first($like, 'ddlTarget')), $ifNotExists, $temporary, $onCommit);
        }

        $definition = $this->tree->first($node, 'definition', false);

        if ($definition === null) {
            $table = $this->table($target);

            return $table->getColumns() === []
                ? throw $this->tree->error($node, 'CREATE TABLE needs its columns: (…), AS SELECT …, or a table object with them.')
                : new CreateTable($table, $ifNotExists, $temporary, $onCommit);
        }

        [$name, $schema] = $this->tableName($target);

        if ($this->isObject($target) && $this->table($target)->getColumns() !== []) {
            throw $this->tree->error($node, 'The table object has its columns already: write CREATE TABLE {$table} alone.');
        }

        $columns = [];

        foreach ($this->tree->all($definition, 'columnDef') as $columnNode) {
            $column = $this->column($columnNode, null);
            $columnName = $this->name($columnNode);
            $columns[$columnName] = isset($columns[$columnName]) ? throw $this->tree->twice($columnNode, $columnName) : $column;
        }

        $table = new Table($name, $schema, $columns, $this->indexes($definition));
        array_map(static fn (string $n, Index $i): CreateIndex => $i->of($n, $table), array_map('strval', array_keys($table->getIndexes())), $table->getIndexes());

        // read now, that a mistake is told here
        foreach ($columns as $column) {
            if ($column->generated !== null) {
                ($column->generated)($table);
            }
        }

        foreach ($columns as $name => $column) {
            $column->check === null ? null : ($column->check)($table->__get((string) $name));
        }

        foreach ($this->tree->all($definition, 'tableConstraint') as $constraint) {
            $this->addTo($table, $this->constraint($constraint, $table));
        }

        if (($by = $this->tree->first($node, 'partitionBy', false)) !== null) {
            $this->partitionBy($table, $by);
        }

        return new CreateTable($table, $ifNotExists, $temporary, $onCommit);
    }

    private function partitionBy(Table $table, Node $by): void
    {
        $column = $this->name($by);
        $count = $this->whole($by);

        try {
            $table->laid(new Partitioning(
                PartitionKind::from(strtoupper($this->tree->token($by, 'kind')->value)),
                $column,
                $this->partitions($by),
                $count ?? 0,
            ));
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($by, $e->getMessage());
        }
    }

    /** @return array<string, Range|Partition|list<int|string|bool|\DateTimeInterface|null>> */
    private function partitions(Node $node): array
    {
        $partitions = [];

        foreach ($this->tree->nodes($node) as $change) {
            $part = $change->name === 'addPartition' ? $this->tree->first($change, 'partition') : $change;
            $what = match ($change->name) {
                'dropPartition' => Partition::Drop,
                'detachPartition' => Partition::Detach,
                'addPartition', 'partition' => $this->partition($part),
                default => null,
            };

            if ($what !== null) {
                $name = $this->name($part);
                $partitions[$name] = isset($partitions[$name]) ? throw $this->tree->twice($part, $name) : $what;
            }
        }

        return $partitions;
    }

    /** @return Range|Partition|list<int|string|bool|\DateTimeInterface|null> */
    private function partition(Node $part): Range|Partition|array
    {
        $value = function (Node $node): int|string|bool|null {
            $value = $this->builder->expressions->expr($node, new Scope());
            $value = $value instanceof Literal ? $value->value : throw $this->tree->error($node, 'A value of a partition is written as it is: 5, \'2026-01-01\'.');

            return is_float($value) ? throw $this->tree->error($node, 'A value of a partition is a whole number, a text or a date.') : $value;
        };

        if (($in = $this->tree->first($part, 'in', false)) !== null) {
            return array_map($value, $this->tree->nodes($in));
        }

        if (($from = $this->tree->first($part, 'from', false)) === null) {
            return Partition::Rest;
        }

        $ends = array_map($value, $this->tree->nodes($from));
        $upper = $from->get('endless') === null ? array_pop($ends) : null;
        $lower = $ends[0] ?? null;

        return is_bool($lower) || is_bool($upper) ? throw $this->tree->error($from, 'A range is of numbers, texts or dates.') : Range::of($lower, $upper);
    }

    private function alterTable(Node $node): DdlStatement
    {
        $table = $this->table($this->tree->first($node, 'ddlTarget'));

        if (($rename = $this->tree->first($node, 'renameTable', false)) !== null) {
            return new RenameTable($table, $this->name($rename));
        }

        $security = $this->tree->all($node, 'rowSecurity');

        if (count($security) > 1) {
            throw $this->tree->error($security[1], 'One ROW LEVEL SECURITY in a statement: FORCE enables it too.');
        }

        $alter = new AlterTable(
            $table,
            partitions: $this->partitions($node),
            rowSecurity: $security === [] ? null : RowSecurity::from(strtoupper((string) preg_replace('/\s+/', ' ', trim($this->tree->token($security[0], 'word')->value)))),
        );

        foreach ($this->tree->nodes($node) as $change) {
            match ($change->name) {
                'addColumn' => $this->addColumn($alter, $change, $table),
                'dropColumn' => $alter->column($this->name($change), Column::drop()),
                'renameColumn' => $alter->column($this->names($change)[0], Column::rename($this->names($change)[1])),
                'modifyColumn' => $alter->column($this->name($this->tree->first($change, 'columnDef')), $this->placed($this->column($this->tree->first($change, 'columnDef'), $table)->change(), $change)),
                'alterColumn' => $this->alterColumn($alter, $change, $table),
                'addConstraint' => $alter->addConstraint($this->constraint($this->tree->first($change, 'tableConstraint'), $table)),
                'dropConstraint' => $alter->dropConstraint($this->name($change)),
                'addIndex' => $alter->index($this->name($this->tree->first($change, 'tableIndex')), $this->index($this->tree->first($change, 'tableIndex'))),
                'dropIndexOf' => $alter->index($this->name($change), Index::drop()->exact()),
                'renameIndex' => $alter->index($this->names($change)[0], Index::rename($this->names($change)[1], exact: true)->exact()),
                default => null,
            };
        }

        return $alter;
    }

    private function isImmediate(Node $deferrable): bool
    {
        $said = $deferrable->get('initially');

        return !$said instanceof Token || strtolower($said->value) === 'immediate';
    }

    private function setConstraints(Node $node): SetConstraints
    {
        $names = array_map($this->tableName(...), $this->tree->all($node, 'ddlTarget'));
        $schemas = array_values(array_unique(array_column($names, 1)));

        return new SetConstraints(
            strtolower($this->tree->token($node, 'mode')->value) === 'deferred',
            array_column($names, 0),
            count($schemas) > 1 ? throw $this->tree->error($node, 'The constraints are of one schema here.') : $schemas[0] ?? null,
        );
    }

    private function createSequence(Node $node): CreateSequence
    {
        $target = $this->tree->first($node, 'ddlTarget');
        $said = [];

        foreach ($this->tree->nodes($node) as $option) {
            if ($option->name !== 'ddlTarget') {
                $said[$option->name] = isset($said[$option->name]) ? throw $this->tree->error($option, 'Said twice.') : $this->whole($option);
            }
        }

        if ($said !== [] && $this->isObject($target)) {
            throw $this->tree->error($node, 'The sequence says it itself: new Sequence(name, start: 100, step: 5).');
        }

        try {
            return new CreateSequence($this->tree->sequence($target, $said['start'] ?? null, $said['step'] ?? 1), $node->get('ifNotExists') !== null);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private function whole(Node $node): ?int
    {
        $token = $node->get('whole');

        if (!$token instanceof Token) {
            return null;
        }

        $number = filter_var($token->value, FILTER_VALIDATE_INT);

        return is_int($number) ? $number : throw $this->tree->error($node, 'A number of 8 bytes is expected here.');
    }

    /** COMMENT ON TABLE t IS 'x', COMMENT ON COLUMN t.a IS NULL */
    private function commentOn(Node $node): AlterTable
    {
        $text = $node->get('text');
        $comment = $text instanceof Token ? str_replace("''", "'", $text->groups['value'] ?? '') : '';
        $of = $this->tree->first($node, 'commentColumn', false);

        if ($of === null) {
            return new AlterTable($this->table($this->tree->first($node, 'ddlTarget')), comment: $comment);
        }

        $first = $of->children[0];
        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($of, 'name'));
        $object = $first instanceof Token && $first->name === 'object' ? $this->tree->object($first) : null;
        $table = match (true) {
            $object === null => new Table($names[count($names) - 2], count($names) === 3 ? $names[0] : null),
            $object instanceof Table && count($names) === 1 => $object,
            default => throw $this->tree->error($of, 'A column of a table is expected here: COMMENT ON COLUMN {$table}.name.'),
        };

        return new AlterTable($table, [$names[count($names) - 1] => Column::keep()->comment($comment)]);
    }

    private function addColumn(AlterTable $alter, Node $change, Table $table): void
    {
        $definition = $this->tree->first($change, 'columnDef');
        $alter->column($this->name($definition), $this->placed($this->column($definition, $table), $change));
    }

    /**
     * … FIRST, … AFTER c
     *
     * @param Column<AbstractType>|ColumnChange $column
     * @return ($column is ColumnChange ? ColumnChange : Column<AbstractType>)
     */
    private function placed(Column|ColumnChange $column, Node $change): Column|ColumnChange
    {
        $place = $this->tree->first($change, 'place', false);

        return match (true) {
            $place === null => $column,
            $place->get('first') !== null => $column->first(),
            default => $column->after($this->name($place)),
        };
    }

    /** ALTER COLUMN … SET DATA TYPE / SET NOT NULL / SET DEFAULT…: one change, the rest of the column kept. */
    private function alterColumn(AlterTable $alter, Node $change, Table $table): void
    {
        $name = $this->name($change);

        if (($type = $this->tree->first($change, 'setType', false)) !== null) {
            if (!preg_match('/^\s*set\b/i', $type->text)) {
                $this->tree->canonical($type, 'ALTER COLUMN x SET DATA TYPE t');
            }

            $using = $this->tree->first($type, 'using', false);
            $value = null;

            if ($using !== null) {
                // over the table as it is known when it is run
                $value = function (AbstractType $old) use ($using): AbstractType {
                    $table = $old->expression instanceof Field && $old->expression->source instanceof Table ? $old->expression->source : throw new \LogicException('A column of no table.');
                    $scope = new Scope(new Rows());
                    $scope->add($table, $table->getName());

                    return AbstractType::of($this->builder->expressions->expr($this->tree->nodes($using)[0], $scope));
                };
                $value($table->__get($name)); // a mistake is told now
            }

            $alter->column($name, Column::keep()->type($this->type($this->tree->first($type, 'type')), $value));
        } elseif (($default = $this->tree->first($change, 'setDefault', false)) !== null) {
            $alter->column($name, Column::keep()->default(AbstractType::of($this->builder->expressions->expr($this->tree->nodes($default)[0], new Scope()))));
        } elseif ($change->get('setNotNull') !== null) {
            $alter->column($name, Column::keep()->notNull());
        } elseif ($change->get('dropNotNull') !== null) {
            $alter->column($name, Column::keep()->nullable());
        } else {
            $alter->column($name, Column::keep()->withoutDefault());
        }
    }

    /** @return Column<AbstractType> */
    private function column(Node $node, ?Table $table): Column
    {
        $column = Column::of($this->type($this->tree->first($node, 'type')));
        $said = array_filter($node->children, static fn ($c): bool => $c instanceof Token && in_array($c->name, ['notNull', 'nullable', 'primaryKey', 'identity', 'always'], true));

        if ($said === []) {
            // SQL lets NULL in unless told otherwise, our columns are required unless told otherwise: say which.
            throw $this->tree->error($node, sprintf('Write NULL or NOT NULL for "%s".', $this->name($node)));
        }

        foreach ($node->children as $option) {
            if ($option instanceof Token) {
                $column = match ($option->name) {
                    'notNull' => $column->notNull(),
                    'nullable' => $column->nullable(),
                    'identity' => $this->identity($option, $column),
                    'primaryKey' => $column->primaryKey(),
                    'unique' => $column->unique(),
                    'commented' => throw $this->tree->error($option, sprintf("Write it after the table is made: COMMENT ON COLUMN t.%s IS '…' (one spelling per operation: docs/syntax.md, C5).", $this->name($node))),
                    'always' => throw $this->tree->error($option, 'GENERATED ALWAYS forbids giving the value: ours is BY DEFAULT (AUTO_INCREMENT in MySQL).'),
                    default => $column,
                };
                continue;
            }

            $column = match ($option->name) {
                'default' => $column->default(AbstractType::of($this->builder->expressions->expr($this->tree->nodes($option)[0], new Scope()))),
                'references' => $this->references($column, $option),
                'generated' => $this->generated($column, $option),
                'uniqueNulls' => $column->unique(nullsEqual: true),
                'deferrable' => $column->deferrable($this->isImmediate($option)),
                default => $column,
            };

            if ($option->name === 'check') {
                $condition = $this->tree->nodes($option)[0];
                $column = $column->check(fn (AbstractType $v): BooleanType => $this->condition(
                    $condition,
                    $v->expression instanceof Field && $v->expression->source instanceof Table ? $v->expression->source : throw new \LogicException('A rule of no table.'),
                ));
            }
        }

        if (($later = $this->tree->first($node, 'deferrable', false)) !== null && ($wrong = $column->notDeferrable()) !== null) {
            throw $this->tree->error($later, $wrong);
        }

        return $column;
    }

    /**
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    private function references(Column $column, Node $node): Column
    {
        $target = $this->table($this->tree->first($node, 'ddlTarget'));
        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($node, 'name'));
        $referenced = $names[0] ?? throw $this->tree->error($node, 'REFERENCES needs the column: REFERENCES users (id).');
        [$onDelete, $onUpdate] = $this->actions($node);

        return $column->references($this->field($target, $referenced), $onDelete, $onUpdate);
    }

    private function constraint(Node $node, Table $table): Constraint
    {
        $name = ($named = $this->tree->first($node, 'constraintName', false)) === null ? null : $this->name($named);
        $later = $this->tree->first($node, 'deferrable', false);
        $parts = array_values(array_filter($this->tree->nodes($node), static fn (Node $n): bool => $n->name !== 'deferrable'));
        $body = $parts[count($parts) - 1];
        $columns = fn (Node $n): array => array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($n, 'name'));
        $lists = $this->tree->all($body, 'nameList');

        if ($later !== null && $body->name === 'check') {
            throw $this->tree->error($later, 'A CHECK is always checked at once: DEFERRABLE is of a key.');
        }

        $constraint = match ($body->name) {
            'primaryKey' => Constraint::primaryKey($columns($lists[0]), $name),
            'unique' => Constraint::unique($columns($lists[0]), $name, $body->get('nullsEqual') !== null),
            'withoutOverlaps' => (function () use ($body, $columns, $table, $name): Constraint {
                $names = $columns($body);
                $where = $this->tree->nodes($body)[0] ?? null;

                return Constraint::withoutOverlaps(array_slice($names, 0, -1), $names[count($names) - 1], $where === null ? null : $this->condition($where, $table), $name);
            })(),
            'exclude' => throw $this->tree->error($body, 'Write UNIQUE (room, during WITHOUT OVERLAPS) [WHERE (…)] (one spelling per operation: docs/syntax.md, C5).'),
            'foreignKey' => (function () use ($body, $lists, $columns, $name): Constraint {
                $target = $this->table($this->tree->first($body, 'ddlTarget'));
                [$onDelete, $onUpdate] = $this->actions($body);

                return Constraint::foreignKey(
                    $columns($lists[0]),
                    $this->nonEmpty(array_map(fn (string $c): AbstractType => $this->field($target, $c), $columns($lists[1])), $body),
                    $onDelete,
                    $onUpdate,
                    $name,
                );
            })(),
            default => Constraint::check($this->condition($this->tree->nodes($body)[0], $table), $name),
        };

        return $later === null ? $constraint : $constraint->deferrable($this->isImmediate($later));
    }

    private function addTo(Table $table, Constraint $constraint): void
    {
        $table->addConstraint($constraint);
    }

    /** @return array{ReferenceAction, ReferenceAction} on delete, on update */
    private function actions(Node $node): array
    {
        $actions = ['delete' => ReferenceAction::NoAction, 'update' => ReferenceAction::NoAction];

        foreach ($this->tree->all($node, 'refAction') as $action) {
            $event = strtolower($this->tree->token($action, 'event')->value);
            $what = strtoupper((string) preg_replace('/\s+/', ' ', trim($this->tree->token($action, 'action')->value)));
            $actions[trim($event)] = ReferenceAction::from($what);
        }

        return [$actions['delete'], $actions['update']];
    }

    /** @return array<string, Index> */
    private function indexes(Node $definition): array
    {
        $indexes = [];

        foreach ($this->tree->all($definition, 'tableIndex') as $node) {
            $name = $this->name($node);
            $indexes[$name] = isset($indexes[$name]) ? throw $this->tree->error($node, sprintf('The index "%s" is given twice.', $name)) : $this->index($node);
        }

        return $indexes;
    }

    /** INDEX name (a, b DESC) of CREATE and ALTER TABLE */
    private function index(Node $node): Index
    {
        return Index::made(fn (string $name, Table $table): CreateIndex => $this->createIndex($node, $table));
    }

    private function createIndex(Node $node, ?Table $table = null): CreateIndex
    {
        $table ??= $this->table($this->tree->first($node, 'ddlTarget'));
        $scope = new Scope(new Rows());
        $scope->add($table, $table->getName());
        $parts = [];

        foreach ($this->tree->nodes($node) as $part) {
            if ($part->name !== 'indexPart') {
                continue;
            }

            $value = $this->builder->expressions->expr($this->tree->nodes($part)[0], $scope);
            $direction = $part->get('direction');
            $descending = $direction instanceof Token && strtolower($direction->value) === 'desc';
            $nulls = $this->builder->queries->nulls($part);
            $parts[] = $descending || $nulls !== null ? new Order($value, $descending, $nulls) : AbstractType::of($value);
        }

        $where = $this->tree->first($node, 'indexWhere', false);
        $vector = count($parts) === 1 && $parts[0] instanceof AbstractType && $parts[0]->expression instanceof \EugeneErg\Preparer\Expression\Function\TextVector
            ? $parts[0]->expression
            : null;

        // USING gin (to_tsvector('simple', column)): the full-text index (docs/search.md); otherwise of arrays and JSON (docs/ddl.md)
        if ($node->get('gin') === null && $vector !== null) {
            throw $this->tree->error($node, "A full-text index: CREATE INDEX name ON table USING gin (to_tsvector('simple', column)) (docs/search.md).");
        }

        $include = $this->tree->first($node, 'include', false);
        $gin = $node->get('gin') !== null && $vector === null;

        if ($include !== null && $node->get('gin') !== null || $gin && $node->get('unique') !== null) {
            throw $this->tree->error($node, 'An index USING gin is not unique and has no INCLUDE.');
        }

        return new CreateIndex(
            $this->name($node),
            $table,
            $parts !== [] ? $parts : throw $this->tree->error($node, 'An index needs a column or an expression.'),
            $node->get('unique') !== null,
            $node->get('ifNotExists') !== null,
            $where === null ? null : new BooleanType($this->builder->expressions->expr($this->tree->nodes($where)[0], $scope)),
            $vector === null ? false : ($vector->language === 'simple' ? true : $vector->language),
            concurrently: $node->get('concurrently') !== null,
            nullsEqual: $node->get('nullsEqual') !== null,
            include: $include === null ? [] : array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($this->tree->first($include, 'nameList'), 'name')),
            gin: $gin,
        );
    }

    private function createView(Node $node): CreateView
    {
        $target = $this->tree->first($node, 'ddlTarget');
        $query = $this->namedQuery($node);
        $check = $node->get('checkOption');
        $check = $check instanceof Token ? (preg_match('/\slocal\s/i', $check->value) === 1 ? CheckOption::Local : CheckOption::Cascaded) : null;

        [$name, $schema] = $this->tableName($target);

        return new CreateView(new View($name, $query, $schema, $node->get('materialized') !== null, checkOption: $check), $node->get('orReplace') !== null);
    }

    /** (a, b) AS query: the query, its columns named by the list where there is one. */
    private function namedQuery(Node $node): SelectQuery
    {
        $list = $this->tree->first($node, 'nameList', false);
        $names = $list === null ? null : $this->tree->differentNames($this->tree->tokens($list, 'name'));

        $query = $this->tree->first($node, 'query');

        return $this->builder->queries->selection($this->builder->with->columnsNamed($query, $names, null), $query);
    }

    // ------------------------------------------------------------ names and types

    private function type(Node $node): ColumnType
    {
        $written = trim($this->tree->token($node, 'typeName')->value);
        $zone = $node->get('zone');
        $name = strtolower((string) preg_replace('/\s+/', ' ', $written . ($zone instanceof Token ? ' ' . trim($zone->value) : '')));
        $sizes = array_map(static fn (Token $t): int => (int) $t->value, $this->tree->tokens($node, 'size'));
        $size = fn (string $what): int => $sizes[0] ?? throw $this->tree->error($node, sprintf('%s needs its %s: %s(…).', strtoupper($name), $what, $name));

        $unsigned = $node->get('unsigned') !== null;
        $values = array_map(static fn (Token $t): string => str_replace("''", "'", substr($t->value, 1, -1)), $this->tree->tokens($node, 'value'));
        $collationToken = $node->get('collation');
        $collation = $collationToken instanceof Token ? strtolower($collationToken->value) : '';

        // one name per type (C5): the standard's, else PostgreSQL's, else ours; a database's text keeps its own
        $one = ['int2' => 'smallint', 'int' => 'integer', 'int4' => 'integer', 'int8' => 'bigint', 'decimal' => 'numeric', 'float4' => 'real',
            'double' => 'double precision', 'float8' => 'double precision', 'character varying' => 'varchar', 'character' => 'char',
            'longtext' => 'text', 'citext' => 'text COLLATE utf8mb4_0900_as_ci', 'bool' => 'boolean', 'time without time zone' => 'time',
            'timetz' => 'time with time zone', 'timestamp without time zone' => 'timestamp', 'timestamptz' => 'timestamp with time zone',
            'datetime' => 'timestamp(0)', 'longblob' => 'bytea', 'tinyblob' => 'varbinary(255)', 'blob' => 'varbinary(65535)',
            'mediumblob' => 'varbinary(16777215)'][$name] ?? null;

        if ($one !== null) {
            // the size where it stands: timestamp(3) with time zone
            $this->tree->canonical($node, isset($sizes[0]) ? (string) preg_replace('/^(?:timestamp|time)(?!\()/', '$0(' . $sizes[0] . ')', $one) : $one);
        }

        // a name both databases use means what PostgreSQL means by it (text: no limit, timestamp: no zone, json: as written)
        $type = match ($name) {
            'tinyint' => ColumnType::integer(1, $unsigned),
            'smallint', 'int2' => ColumnType::integer(2, $unsigned),
            'mediumint' => ColumnType::integer(3, $unsigned),
            'integer', 'int', 'int4' => ColumnType::integer(4, $unsigned),
            'bigint', 'int8' => ColumnType::integer(8, $unsigned),
            'decimal', 'numeric' => ColumnType::decimal($size('precision'), $sizes[1] ?? 0),
            'real', 'float4' => ColumnType::real(),
            'double precision', 'double', 'float8' => ColumnType::double(),
            'float' => throw $this->tree->error($node, 'FLOAT is single precision in MySQL and double in PostgreSQL: write REAL or DOUBLE PRECISION.'),
            'varchar', 'character varying' => ColumnType::varchar($size('length')),
            'char', 'character' => ColumnType::char($size('length')),
            'text', 'longtext' => ColumnType::text(),
            'tinytext' => ColumnType::string(bytes: 255),
            'mediumtext' => ColumnType::string(bytes: 16777215),
            'citext' => ColumnType::text()->caseInsensitive(),
            'boolean', 'bool' => ColumnType::boolean(),
            'date' => ColumnType::date(),
            'time', 'time without time zone' => ColumnType::time($sizes[0] ?? 0),
            'timetz', 'time with time zone' => ColumnType::time($sizes[0] ?? 0, true),
            'timestamp', 'timestamp without time zone' => ColumnType::dateTime(false, $sizes[0] ?? 6),
            'datetime' => ColumnType::dateTime(false, $sizes[0] ?? 0), // MySQL's: seconds unless told
            'timestamptz', 'timestamp with time zone' => ColumnType::dateTime(true, $sizes[0] ?? 6),
            'year' => ColumnType::year(),
            'interval year to month' => ColumnType::months(),
            'interval' => ColumnType::interval(), // PostgreSQL's: months and time (the standard has no such type)
            'interval day to second' => ($sizes[0] ?? 6) === 6 ? ColumnType::duration() : throw $this->tree->error($node, 'A duration keeps microseconds: interval day to second, or (6).'),
            'enum' => ColumnType::enum($values !== [] ? $values : throw $this->tree->error($node, "ENUM needs its values: ENUM('a', 'b').")),
            'set' => ColumnType::set($values !== [] ? $values : throw $this->tree->error($node, "SET needs its values: SET('a', 'b') (docs/set.md).")),
            'jsonb' => ColumnType::json(),
            'json' => ColumnType::json(true),
            'uuid' => ColumnType::uuid(),
            'inet' => ColumnType::inet(),
            'cidr' => ColumnType::cidr(),
            // PostgreSQL's ranges (docs/ranges.md)
            'int4range' => ColumnType::rangeOf(ColumnType::integer()),
            'int8range' => ColumnType::rangeOf(ColumnType::bigInt()),
            'numrange' => ColumnType::rangeOf(ColumnType::numeric()),
            'daterange' => ColumnType::rangeOf(ColumnType::date()),
            'tsrange' => ColumnType::rangeOf(ColumnType::dateTime()),
            'tstzrange' => ColumnType::rangeOf(ColumnType::dateTime(true)),
            'int4multirange' => ColumnType::multirangeOf(ColumnType::integer()),
            'int8multirange' => ColumnType::multirangeOf(ColumnType::bigInt()),
            'nummultirange' => ColumnType::multirangeOf(ColumnType::numeric()),
            'datemultirange' => ColumnType::multirangeOf(ColumnType::date()),
            'tsmultirange' => ColumnType::multirangeOf(ColumnType::dateTime()),
            'tstzmultirange' => ColumnType::multirangeOf(ColumnType::dateTime(true)),
            'bytea', 'longblob' => ColumnType::bytes(),
            'tinyblob' => ColumnType::bytes(255),
            'blob' => ColumnType::bytes(65535),
            'mediumblob' => ColumnType::bytes(16777215),
            'binary' => ColumnType::bytes($size('length'), true),
            'varbinary' => ColumnType::bytes($size('length')),
            'bit' => ColumnType::bits($sizes[0] ?? 1),
            'money' => ColumnType::money(),
            'macaddr' => ColumnType::macaddr(),
            'macaddr8' => ColumnType::macaddr(8),
            // filled by others, its language not known (docs/search.md); generated ones are made by objects
            'tsvector' => ColumnType::textVector(null),
            // PostgreSQL's own figures of a plane (docs/geometry.md)
            'point' => ColumnType::point(),
            // PostgreSQL's: one outline, no holes; the standard's — geometry(Polygon, 0)
            'polygon' => ColumnType::solidPolygon(),
            'path' => ColumnType::path(),
            'lseg' => ColumnType::segment(),
            'circle' => ColumnType::circle(),
            'line' => ColumnType::line(),
            'box' => ColumnType::box(),
            // geometry(Point, 4326), PostGIS's spelling
            'geometry' => $this->geometry($node, $sizes[0] ?? null),
            // not a type we know: as written, the dialect's own (ColumnType::raw)
            default => ColumnType::raw($written . ($sizes === [] ? '' : '(' . implode(', ', $sizes) . ')'), SqlType::Unknown),
        };

        if ($collation !== '' && $type->kind === \EugeneErg\Preparer\Schema\TypeKind::String) {
            $type = match (true) {
                str_ends_with($collation, '_as_ci') => $type->caseInsensitive(),
                str_ends_with($collation, '_ci') => $type->caseInsensitive()->accentInsensitive(),
                default => $type,
            };
        }

        // T ARRAY[n] ARRAY of the standard, inner first; T[] is how PostgreSQL writes one (its own text keeps it)
        if ($node->get('brackets') !== null) {
            $this->tree->canonical($node, $name . ' ARRAY');
        }

        $arrays = array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Node && $c->name === 'arrayOf'));

        try {
            foreach ($arrays as $array) {
                $max = $array->get('max');
                $type = ColumnType::array($type, $max instanceof Token ? (int) $max->value : null);
            }

            return $node->get('brackets') !== null && $arrays === [] ? ColumnType::array($type) : $type;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /**
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    private function identity(Token $option, Column $column): Column
    {
        if (preg_match('/^\s*auto_increment\b/i', $option->value) === 1) {
            $this->tree->canonical($option, 'GENERATED BY DEFAULT AS IDENTITY');
        }

        return $column->identity();
    }

    private function createFunction(Node $node): CreateFunction
    {
        $target = $this->tree->first($node, 'ddlTarget');
        $signature = $this->tree->first($node, 'signature', false);

        if ($signature === null || $this->isObject($target)) {
            throw $this->tree->error($node, 'CREATE FUNCTION says its name and types itself: CREATE FUNCTION f (a integer) RETURNS bigint RETURN …, or BEGIN … END.');
        }

        [$name, $schema] = $this->tableName($target);
        $parameters = [];

        foreach ($this->tree->all($signature, 'parameter') as $parameter) {
            $of = $this->name($parameter);
            $parameters[$of] = isset($parameters[$of])
                ? throw $this->tree->error($parameter, sprintf('The parameter "%s" is given twice.', $of))
                : Column::of($this->type($this->tree->first($parameter, 'type')));
        }

        $value = $this->tree->first($node, 'value', false);
        $body = $value === null ? $this->written($this->tree->nodes($this->tree->first($node, 'begin'))) : $this->body($value);
        $returns = Column::of($this->type($this->tree->first($signature, 'type')));
        $function = new DbFunction($name, $parameters, $returns, $body, $schema);

        return new CreateFunction(
            // said by the body itself: there is no other description of it
            $this->isRandom($body, $function) ? new DbFunction($name, $parameters, $returns, $body, $schema, volatile: true) : $function,
            $node->get('orReplace') !== null,
        );
    }

    /** @param DbFunction<AbstractType> $function */
    private function isRandom(\Closure $body, DbFunction $function): bool
    {
        $arguments = [];

        foreach ($function->parameters as $name => $column) {
            $arguments[(string) $name] = new Argument([(string) $name], $column->type);
        }

        $arguments = new Arguments($arguments);
        $written = new Body($function, $arguments);
        $value = $body($arguments, $written); // read now, that a mistake is told here

        return $value instanceof AbstractType && Repeat::random($value->expression) || $written->changes() !== [] || $written->calls() || array_filter($written->expressions(), Repeat::random(...)) !== [];
    }

    /**
     * RETURN value
     *
     * @return \Closure(Arguments): (AbstractType|SelectQuery)
     */
    private function body(Node $value): \Closure
    {
        return fn (Arguments $arguments): AbstractType|SelectQuery => $this->withArguments($arguments, fn (): AbstractType|SelectQuery => $this->routine()->value($value));
    }

    /**
     * BEGIN … END
     *
     * @param list<Node> $steps
     * @return \Closure(Arguments, Body): void
     */
    private function written(array $steps): \Closure
    {
        return function (Arguments $arguments, Body $written) use ($steps): void {
            $this->withArguments($arguments, function () use ($written, $steps): void {
                $this->routine()->steps($written, $steps);
            });
        };
    }

    private function createProcedure(Node $node): CreateProcedure
    {
        $target = $this->tree->first($node, 'ddlTarget');

        if ($this->isObject($target)) {
            throw $this->tree->error($node, 'CREATE PROCEDURE says its name and types itself: CREATE PROCEDURE p (IN a integer, OUT b bigint) BEGIN … END.');
        }

        [$name, $schema] = $this->tableName($target);
        $in = $out = $order = [];

        foreach ($this->tree->all($node, 'parameter') as $parameter) {
            $of = $this->name($parameter);
            $mode = $parameter->get('mode');
            $mode = $mode instanceof Token ? strtolower(trim($mode->value)) : 'in';
            $type = Column::of($this->type($this->tree->first($parameter, 'type')));
            $order[] = in_array($of, $order, true) ? throw $this->tree->error($parameter, sprintf('The parameter "%s" is given twice.', $of)) : $of;
            $in += $mode === 'out' ? [] : [$of => $type];
            $out += $mode === 'in' ? [] : [$of => $type];
        }

        $steps = $this->tree->nodes($this->tree->first($node, 'begin'));
        $body = function (Arguments $arguments, ProcedureBody $written) use ($steps): void {
            $this->withArguments($arguments, function () use ($written, $steps): void {
                $this->routine()->steps($written, $steps);
            });
        };
        $procedure = new DbProcedure($name, $in, $out, $body, $schema, $order);
        ProceduresDdl::read($procedure, $body); // now, that a mistake is told here

        return new CreateProcedure($procedure, $node->get('orReplace') !== null);
    }

    private function dropProcedure(Node $node): DropProcedure
    {
        $target = $this->tree->first($node, 'ddlTarget');
        $procedure = $this->isObject($target) ? $this->tree->object($this->tree->token($target, 'object')) : null;

        if ($procedure instanceof DbProcedure) {
            return new DropProcedure($procedure, ifExists: $node->get('ifExists') !== null);
        }

        [$name, $schema] = $this->tableName($target);

        return new DropProcedure($name, $schema, $node->get('ifExists') !== null);
    }

    private function createPolicy(Node $node): CreatePolicy
    {
        $table = $this->table($this->tree->first($node, 'ddlTarget'));
        $rule = function (string $name) use ($node, $table): ?\Closure {
            $rule = $this->tree->first($node, $name, false);

            if ($rule === null) {
                return null;
            }

            $read = fn (Table $of, Rows $rows): BooleanType => $this->condition($this->tree->nodes($rule)[0], $of, $rows);
            $read($table, (new Rows())->from($table)); // now, that a mistake is told here

            return $read;
        };
        $to = $this->tree->first($node, 'grantees', false);
        $for = $node->get('for') === null ? null : Privilege::from(strtoupper(trim($this->tree->token($node, 'for')->value)));
        [$using, $check] = [$rule('using'), $rule('withCheck')];

        try {
            return new CreatePolicy(
                $this->name($node),
                $table,
                $using,
                $check,
                $for,
                $to === null ? [] : (new AccessBuilder($this->tree))->grantees($to),
                $node->get('restrictive') !== null,
                $node->get('orReplace') !== null,
            );
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private function createTrigger(Node $node): CreateTrigger
    {
        $changes = $of = [];

        foreach ($this->tree->all($node, 'change') as $change) {
            $changes[] = Change::from(strtoupper(trim($this->tree->token($change, 'word')->value)));
            array_push($of, ...array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($change, 'name')));
        }

        $before = strtolower(trim($this->tree->token($node, 'time')->value)) === 'before';
        $when = $this->tree->first($node, 'when', false);
        $begin = $this->tree->first($node, 'begin');
        $statement = $node->get('statement') !== null;
        $named = [];

        foreach ($this->tree->all($node, 'changedRows') as $rows) {
            $word = strtolower(trim($this->tree->token($rows, 'word')->value));

            if (!$statement || isset($named[$word])) {
                throw $this->tree->error($rows, $statement ? sprintf('%s TABLE twice.', strtoupper($word)) : 'REFERENCING is of FOR EACH STATEMENT; of a row they are NEW and OLD.');
            }

            $named[$word] = $this->tree->unquote($this->tree->token($rows, 'name')->value);
        }

        try {
            $trigger = new CreateTrigger(
                $this->name($node),
                $this->table($this->tree->first($node, 'ddlTarget')),
                function (Row|Table $new, Row|Table $old, TriggerBody $b) use ($begin, $named): void {
                    $this->withRows($new, $old, $named, $b, function () use ($b, $begin): void {
                        $this->routine()->steps($b, $this->tree->nodes($begin));
                    });
                },
                before: $before ? $changes : [],
                after: $before ? [] : $changes,
                when: $when === null ? null : fn (Row|Table $new, Row|Table $old): BooleanType => $this->withRows($new, $old, $named, null, fn (): BooleanType => new BooleanType($this->builder->expressions->expr($this->tree->nodes($when)[0], new Scope()))),
                of: $of,
                orReplace: $node->get('orReplace') !== null,
                forStatement: $statement,
            );
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }

        foreach (array_keys($named) as $word) {
            if (($why = $trigger->noRows($word === 'new')) !== null) {
                throw $this->tree->error($node, $why);
            }
        }

        // read now, that a mistake is told here
        $row = static fn (string $word, Change $without): Row => Row::ofTrigger($trigger->table, $word, $trigger->changes() === [$without] ? null : true);
        [$new, $old] = $statement
            ? [$trigger->rows(true, $trigger->changes()), $trigger->rows(false, $trigger->changes())]
            : [$row('new', Change::Delete), $row('old', Change::Insert)];
        ($trigger->body)($new, $old, new TriggerBody($trigger->table, $before, new Literal('INSERT')));

        if ($trigger->when !== null) {
            ($trigger->when)($new, $old);
        }

        return $trigger;
    }

    /**
     * NEW.total, OLD.total and TG_OP
     *
     * @template T
     * @param array<string, string> $named what the rows of a statement are called, by new and old
     * @param \Closure(): T $read
     * @return T
     */
    private function withRows(Row|Table $new, Row|Table $old, array $named, ?TriggerBody $body, \Closure $read): mixed
    {
        $names = $this->builder->names;
        $names->rows = $new instanceof Row && $old instanceof Row ? ['new' => $new, 'old' => $old] : [];

        foreach (['new' => $new, 'old' => $old] as $word => $rows) {
            if ($rows instanceof Table && isset($named[$word])) {
                $names->changed[$named[$word]] = $rows;
            }
        }

        $names->arguments = $body === null ? [] : ['tg_op' => $body->event()->expression];

        try {
            return $read();
        } finally {
            $names->rows = $names->arguments = $names->changed = [];
        }
    }

    private function routine(): RoutineBuilder
    {
        return new RoutineBuilder($this->builder, $this->tree, $this->type(...));
    }

    /**
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    private function withArguments(Arguments $arguments, \Closure $read): mixed
    {
        $all = $arguments->all();
        $this->builder->names->arguments = array_combine(array_map(static fn (int|string $n): string => strtolower((string) $n), array_keys($all)), $all);

        try {
            return $read();
        } finally {
            $this->builder->names->arguments = [];
        }
    }

    private function dropFunction(Node $node): DropFunction
    {
        $target = $this->tree->first($node, 'ddlTarget');
        $function = $this->isObject($target) ? $this->tree->object($this->tree->token($target, 'object')) : null;

        if ($function instanceof DbFunction) {
            return new DropFunction($function, ifExists: $node->get('ifExists') !== null);
        }

        [$name, $schema] = $this->tableName($target);

        return new DropFunction($name, $schema, $node->get('ifExists') !== null);
    }

    private function analyzeTable(Node $node): AnalyzeTable
    {
        if ($node->get('word') !== null) {
            $this->tree->canonical($node, 'ANALYZE …');
        }

        try {
            return new AnalyzeTable(
                array_map($this->table(...), $this->tree->all($node, 'ddlTarget')),
                array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($node, 'name')),
            );
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private function truncate(Node $node): TruncateTable
    {
        if (preg_match('/^\s*truncate\s+table\b/i', $node->text) !== 1) {
            $this->tree->canonical($node, 'TRUNCATE TABLE …');
        }

        return new TruncateTable(
            $this->nonEmpty(array_map($this->table(...), $this->tree->all($node, 'ddlTarget')), $node),
            // ours: restarted, the same in both databases; CONTINUE IDENTITY keeps the counter (PostgreSQL)
            !(($identity = $node->get('identity')) instanceof Token && str_starts_with(strtolower($identity->value), 'continue')),
            $node->get('cascade') !== null,
        );
    }

    public function table(Node $target): Table
    {
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $this->tree->object($first);

            return $object instanceof Table ? $object : throw $this->tree->error($target, 'A table is expected here.');
        }

        [$name, $schema] = $this->tableName($target);

        return new Table($name, $schema);
    }

    private function view(Node $target, bool $materialized): View
    {
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $this->tree->object($first);

            return $object instanceof View ? $object : throw $this->tree->error($target, 'A view is expected here.');
        }

        [$name, $schema] = $this->tableName($target);

        return new View($name, new SelectQuery([]), $schema, $materialized);
    }

    /** @return array{string, ?string} name, schema */
    private function tableName(Node $target): array
    {
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $this->tree->object($first);

            return $object instanceof Table || $object instanceof View
                ? [$object->getName(), $object->getSchema()]
                : throw $this->tree->error($target, 'A table or a view is expected here.');
        }

        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($target, 'name'));

        return count($names) === 2 ? [$names[1], $names[0]] : [$names[0], null];
    }

    private function isObject(Node $target): bool
    {
        $first = $target->children[0];

        return $first instanceof Token && $first->name === 'object';
    }

    private function name(Node $node): string
    {
        $names = $this->tree->tokens($node, 'name');

        return $this->tree->unquote(($names[0] ?? throw $this->tree->error($node, 'A name is expected.'))->value);
    }

    /** @return array{string, string} */
    private function names(Node $node): array
    {
        $names = $this->tree->tokens($node, 'name');

        return [$this->tree->unquote($names[0]->value), $this->tree->unquote(($names[1] ?? $names[0])->value)];
    }

    private function field(Table $table, string $column): AbstractType
    {
        return $table->getColumns() === []
            ? AbstractType::of(new Field($table, $column, SqlType::Unknown))
            : $table->__get($column);
    }

    /**
     * @template T
     * @param list<T> $items
     * @return non-empty-list<T>
     */
    private function nonEmpty(array $items, Node $at): array
    {
        return $items === [] ? throw $this->tree->error($at, 'Something is missing here.') : $items;
    }

    /** A condition over the table's columns, bare or by the table's name. */
    private function condition(Node $expression, Table $table, ?Rows $rows = null): BooleanType
    {
        $scope = new Scope($rows ?? new Rows());
        $scope->add($table, $table->getName());

        return new BooleanType($this->builder->expressions->expr($expression, $scope));
    }

    /**
     * GENERATED ALWAYS AS (…) STORED | VIRTUAL: which is written, the databases' own defaults differ.
     *
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    private function generated(Column $column, Node $node): Column
    {
        $kept = $node->get('kept');

        if (!$kept instanceof Token) {
            throw $this->tree->error($node, 'Write GENERATED ALWAYS AS (…) STORED — kept in the row, or VIRTUAL — computed when read.');
        }

        return $column->generated(function (Table $table) use ($node): AbstractType {
            $scope = new Scope(new Rows());
            $scope->add($table, $table->getName());

            return AbstractType::of($this->builder->expressions->expr($this->tree->nodes($node)[0], $scope));
        }, strcasecmp(trim($kept->value), 'stored') === 0);
    }

    /** geometry(PointZ, 4326): the figure, what its points hold (Z, M, ZM), the SRID. */
    private function geometry(Node $node, ?int $srid): ColumnType
    {
        $written = $node->get('shape');

        if (!$written instanceof Token) {
            return ColumnType::geometry(null, $srid);
        }

        $name = trim($written->value);
        $suffix = preg_match('/(ZM|Z|M)$/i', $name, $m) === 1 ? strtoupper($m[1]) : '';
        $name = substr($name, 0, strlen($name) - strlen($suffix));
        $types = \EugeneErg\Preparer\Geometry::TYPES;
        $any = strcasecmp($name, 'Geometry') === 0;
        $shape = $types[array_search(strtolower($name), array_map('strtolower', $types), true) ?: 0] ?? null;

        if ($shape === null && !$any) {
            throw $this->tree->error($node, sprintf('No figure "%s": one of %s.', trim($written->value), implode(', ', $types)));
        }

        // geometry(Geometry) is PostGIS's geometry: of any dimension
        return ColumnType::geometry($shape, $srid, $any && $suffix === '' ? null : \EugeneErg\Preparer\Enum\Dimension::of(str_starts_with($suffix, 'Z'), str_ends_with($suffix, 'M')));
    }
}
