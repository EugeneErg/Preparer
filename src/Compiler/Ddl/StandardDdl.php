<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Schema\IndexDrop;
use EugeneErg\Preparer\Schema\IndexChange;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Routine\Body;
use EugeneErg\Preparer\Compiler\Placement\Into;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\ValueQuery;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Compiler\Writing\Writer;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateSchema;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Ddl\CreateDatabase;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateTableLike;
use EugeneErg\Preparer\Ddl\DropDatabase;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Ddl\DropIndex;
use EugeneErg\Preparer\Ddl\DropSchema;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\DropView;
use EugeneErg\Preparer\Ddl\RawDdl;
use EugeneErg\Preparer\Ddl\RefreshMaterializedView;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;

/**
 * DDL as text (docs/ddl.md). Values are written in (no parameters in DDL); queries of views and
 * CREATE TABLE … AS are placed by the usual compiler; what a database cannot do is refused (E15).
 *
 * @internal
 */
abstract class StandardDdl
{
    /** @param \Closure(): Writer $queries who writes the queries of views and the expressions, values in the text */
    public function __construct(protected readonly Spelling $spelling, private readonly \Closure $queries)
    {
    }

    public function write(DdlStatement $statement): CompiledQuery
    {
        return CompiledQuery::ofStatements($this->statements($statement));
    }

    /** @return non-empty-list<string> one statement, or several when the database needs them */
    private function statements(DdlStatement $statement): array
    {
        return match (true) {
            $statement instanceof AlterTable => $this->alterTable($statement),
            // the types of its columns first, dropped after it (docs/ddl.md, Т1)
            $statement instanceof CreateTable => $this->createTable($statement),
            $statement instanceof DropTable => [$this->single($statement), ...array_merge(...array_map(fn (Table $t): array => $this->types($t, 'drop'), $statement->tables))],
            $statement instanceof RenameTable => $this->renameTable($statement),
            $statement instanceof CreateFunction => $this->createFunction($statement),
            $statement instanceof TruncateTable => $this->truncate(array_map($this->name(...), $statement->tables), $statement->restartIdentity, $statement->cascade),
            $statement instanceof CreateIndex && $statement->concurrently => $this->concurrently($this->statements($statement->plain())),
            $statement instanceof CreateIndex && $statement->searchLanguage() !== null => $this->createFulltextIndex($statement),
            $statement instanceof CreateIndex && $statement->spatial => [$this->createSpatialIndex($statement)],
            default => [$this->single($statement)],
        };
    }

    /**
     * The types of a table's columns, to make or to drop.
     *
     * @param 'create'|'drop' $which
     * @return list<string>
     */
    private function types(Table $table, string $which): array
    {
        $statements = [];

        foreach ($table->getColumns() as $column) {
            array_push($statements, ...$this->columnTypes($column->type)[$which]);
        }

        return $statements;
    }

    /**
     * Types named by their table and column (<table>_<column>) follow them when one is renamed; others keep theirs.
     *
     * @param array{string, string}|null $column a column renamed: from, to; null — the table renamed
     * @return list<string>
     */
    private function renameTypes(Table $table, string $newTable, ?array $column): array
    {
        $statements = [];

        foreach ($table->getColumns() as $name => $definition) {
            $type = $definition->type;
            $newName = $column === null ? $newTable . '_' . $name : ($column[0] === $name ? $table->getName() . '_' . $column[1] : null);

            if ($newName === null || $this->columnTypes($type)['create'] === [] || $type->raw !== $table->getName() . '_' . $name) {
                continue;
            }

            $statements[] = 'ALTER TYPE ' . ($type->typeSchema === null ? '' : $this->spelling->quote($type->typeSchema) . '.') . $this->spelling->quote($type->raw)
                . ' RENAME TO ' . $this->spelling->quote($newName);
        }

        return $statements;
    }

    private function single(DdlStatement $statement): string
    {
        return match (true) {
            $statement instanceof CreateTableAs => 'CREATE TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '')
                . $this->name($statement->table) . ' AS ' . ($statement->withData ? $this->select($statement->query) : $this->withoutData($this->select($statement->query))),
            $statement instanceof CreateTableLike => 'CREATE TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '')
                . $this->name($statement->table) . ' ' . $this->like($this->name($statement->like)),
            $statement instanceof DropTable => $this->dropTable($statement),
            $statement instanceof CreateIndex => $this->createIndex($statement),
            $statement instanceof DropIndex => $this->dropIndex(
                $statement->name,
                $this->name($statement->table),
                $statement->table->getSchema(),
                $statement->ifExists,
            ),
            $statement instanceof CreateView => $this->createView($statement),
            $statement instanceof DropView => $this->dropView($statement),
            $statement instanceof RefreshMaterializedView => $this->need(DdlFeature::MaterializedViews)
                . 'REFRESH MATERIALIZED VIEW ' . $this->name($statement->view),
            $statement instanceof RawDdl => $statement->family === $this->spelling->family()
                ? $statement->sql
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('DDL of %s read from the database: %s', $statement->family, $statement->sql)),
            $statement instanceof DropFunction => 'DROP FUNCTION ' . ($statement->ifExists ? 'IF EXISTS ' : '') . ($statement->function instanceof DbFunction
                ? $this->qualified($statement->function->schema, $statement->function->name) . $this->overload($statement->function)
                : $this->qualified($statement->schema, $statement->function)),
            $statement instanceof CreateDatabase => 'CREATE DATABASE ' . $this->spelling->quote($statement->name),
            $statement instanceof DropDatabase => 'DROP DATABASE ' . ($statement->ifExists ? 'IF EXISTS ' : '') . $this->spelling->quote($statement->name),
            $statement instanceof CreateSchema => 'CREATE SCHEMA ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '')
                . $this->spelling->quote($statement->name),
            $statement instanceof DropSchema => $this->dropSchema($statement),
            default => throw new LogicException('Unknown DDL statement ' . $statement::class),
        };
    }

    /**
     * The indexes given with a table or its change, by what has to run around them: as clauses of one statement where the
     * database takes them so, as statements after it where not.
     *
     * @param array<string, Index> $indexes
     * @return array{before: list<string>, made: list<string>, after: list<string>}
     */
    private function indexesOf(array $indexes, Table $table): array
    {
        $result = ['before' => [], 'made' => [], 'after' => []];

        foreach ($indexes as $name => $index) {
            $made = false;

            foreach ($this->statements($index->of(Index::nameOf($table->getName(), (string) $name, $index->exact), $table)) as $sql) {
                $made = $made || str_starts_with($sql, 'CREATE ');
                $where = str_starts_with($sql, 'CREATE ') ? 'made' : ($made ? 'after' : 'before');

                // a setting around several of a kind is saved and put back once
                if (!in_array($sql, $result[$where], true)) {
                    $result[$where][] = $sql;
                }
            }
        }

        return $result;
    }

    /**
     * With what is named after it: the types of its columns and the indexes described with it.
     *
     * @return non-empty-list<string>
     */
    private function renameTable(RenameTable $statement): array
    {
        $table = $statement->table;
        $sql = 'ALTER TABLE ' . $this->name($table) . ' RENAME TO ' . $this->renameTo($statement->newName, $table->getSchema());
        $indexes = [];

        foreach ($table->getIndexes() as $key => $index) {
            if (!$index->exact) {
                $indexes[] = $this->renameIndex(
                    $this->spelling->quote(Index::nameOf($table->getName(), (string) $key, false)),
                    $this->spelling->quote(Index::nameOf($statement->newName, (string) $key, false)),
                    $table->getSchema(),
                );
            }
        }

        return $this->supports(DdlFeature::IndexesOfTable)
            ? [implode(', ', [$sql, ...$indexes])]
            : [$sql, ...$indexes, ...$this->renameTypes($table, $statement->newName, null)];
    }

    /** @return non-empty-list<string> */
    private function createTable(CreateTable $statement): array
    {
        $table = $statement->table;

        if ($table->getColumns() === []) {
            throw new LogicException(sprintf('Table "%s" has no columns to create.', $table->getName()));
        }

        $items = [];

        foreach ($table->getColumns() as $name => $column) {
            $items[] = $this->columnDefinition($table, $name, $column);
        }

        foreach ($this->constraints($table) as $constraint) {
            $items[] = $this->constraint($table, $constraint);
        }

        $indexes = $this->indexesOf($table->getIndexes(), $table);
        $inside = $this->supports(DdlFeature::IndexesOfTable);
        array_push($items, ...($inside ? array_map(fn (string $sql): string => $this->indexClause($sql, $this->name($table)), $indexes['made']) : []));

        return [
            ...$this->types($table, 'create'),
            ...$indexes['before'],
            'CREATE TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '') . $this->name($table) . ' (' . implode(', ', $items) . ')',
            ...($inside ? [] : array_map(static fn (string $sql): string => $statement->ifNotExists ? (string) preg_replace('/^CREATE (UNIQUE )?INDEX /', '$0IF NOT EXISTS ', $sql) : $sql, $indexes['made'])),
            ...$indexes['after'],
        ];
    }

    /**
     * The table's constraints, with the ones written on columns (primaryKey(), unique(), references()).
     *
     * @return list<Constraint>
     */
    private function constraints(Table $table): array
    {
        $primary = [];
        $result = [];

        foreach ($table->getColumns() as $name => $column) {
            if ($column->primaryKey) {
                $primary[] = $name;
            }

            if ($column->unique) {
                $result[] = Constraint::unique([$name]);
            }

            if ($column->references !== null) {
                $result[] = Constraint::foreignKey([$name], [$column->references], $column->onDelete, $column->onUpdate);
            }
        }

        return array_merge($primary === [] ? [] : [Constraint::primaryKey($primary)], $result, $table->getConstraints());
    }

    private function columnDefinition(Table $table, string $name, Column $column): string
    {
        $parts = [$this->spelling->quote($name), $this->columnType($column->type)];
        $generated = $this->generatedClause($column->type);

        $generated ??= $this->generated($table, $column);

        if ($generated !== null) {
            // MySQL takes the SRID of a generated column after its expression
            $srid = preg_match('/^(.+)( SRID \d+)$/', $parts[1], $m) === 1 ? $m[2] : '';
            $parts[1] = $srid === '' ? $parts[1] : $m[1];
            $parts[] = $generated . $srid;
        }

        if (!$column->nullable) {
            $parts[] = 'NOT NULL';
        }

        if ($column->default !== null) {
            $parts[] = $this->defaultClause(
                $this->expression($column->default, $table),
                $column->default instanceof Literal,
                $column->default instanceof Now,
                $column->type,
            );
        }

        if ($column->identity) {
            $parts[] = $this->identityClause();
        }

        $range = $this->typeCheck($column->type, $this->spelling->quote($name));

        if ($range !== null) {
            $parts[] = 'CONSTRAINT ' . $this->spelling->quote($table->getName() . '_' . $name . '_type') . ' CHECK (' . $range . ')';
        }

        return implode(' ', $parts);
    }

    /** GENERATED ALWAYS AS (…) of a column, its expression over the table; null for a plain one. */
    private function generated(Table $table, ?Column $column): ?string
    {
        if ($column?->generated === null) {
            return null;
        }

        $expression = ($column->generated)($table)->expression;
        $sql = $this->expression($expression, $table);

        // the database's own, read from it and not understood: as it is
        return $this->generatedColumn($expression instanceof \EugeneErg\Preparer\Expression\RawSql ? $sql : $this->generatedValue($column->type, $sql), $column->stored);
    }

    private function constraint(Table $table, Constraint $constraint): string
    {
        $sql = 'CONSTRAINT ' . $this->spelling->quote($constraint->nameIn($table->getName())) . ' ';

        if ($constraint->kind !== ConstraintKind::Check) {
            foreach ($constraint->columns as $column) {
                $definition = $table->getColumns()[$column] ?? null;

                if ($definition !== null) {
                    $this->checkKeyType($definition->type, $column);
                }
            }
        }

        return $sql . match ($constraint->kind) {
            ConstraintKind::PrimaryKey => 'PRIMARY KEY (' . $this->columns($constraint->columns) . ')',
            ConstraintKind::Unique => 'UNIQUE (' . $this->columns($constraint->columns) . ')',
            ConstraintKind::ForeignKey => $this->foreignKey($constraint),
            ConstraintKind::Check => $this->need(DdlFeature::CheckConstraints)
                . 'CHECK (' . $this->expression($constraint->check ?? throw new LogicException('No condition.'), $table) . ')',
        };
    }

    private function foreignKey(Constraint $constraint): string
    {
        $sql = 'FOREIGN KEY (' . $this->columns($constraint->columns) . ') REFERENCES '
            . ($constraint->referencedSchema === null ? '' : $this->spelling->quote($constraint->referencedSchema) . '.')
            . $this->spelling->quote((string) $constraint->referencedTable)
            . ' (' . $this->columns(array_map(static fn (Field $f): string => $f->name, $constraint->references)) . ')';

        foreach (['DELETE' => $constraint->onDelete, 'UPDATE' => $constraint->onUpdate] as $event => $action) {
            if ($action === ReferenceAction::SetDefault) {
                $this->need(DdlFeature::SetDefaultAction);
            }

            if ($action !== ReferenceAction::NoAction) {
                $sql .= ' ON ' . $event . ' ' . $action->value;
            }
        }

        return $sql;
    }

    /**
     * One ALTER TABLE; in PostgreSQL a RENAME COLUMN cannot share it with other changes,
     * so there the changes are split around renames into several statements, in order.
     *
     * @return non-empty-list<string>
     */
    private function alterTable(AlterTable $statement): array
    {
        $table = $statement->table;
        $groups = [[]];
        $clauses = &$groups[0];
        // the types of columns (docs/ddl.md, Т1): made before the ALTER TABLE, dropped after it
        $before = [];
        $after = [];

        $changes = $this->columnChanges($statement);
        // the columns changed besides their names
        $changed = [];

        foreach ($changes as $change) {
            $changed += in_array($change[0], ['addColumn', 'alterColumn', 'changeColumn', 'written'], true) ? [(string) $change[1] => true] : [];
        }

        foreach ($changes as $change) {
            $kind = $change[0];

            if ($kind === 'addColumn' || $kind === 'alterColumn') {
                [, $name, $column, $said] = $change;
                assert(is_string($name) && $column instanceof Column && $said instanceof ColumnChange);
                $place = $this->place($said);
                // a column given here is named as one of the table
                $column = (new Table($table->getName(), $table->getSchema(), [$name => $column]))->getColumns()[$name];
                $old = $table->getColumns()[$name] ?? null;

                if ($kind === 'addColumn') {
                    array_push($before, ...$this->columnTypes($column->type)['create']);
                } elseif ($this->columnTypes($column->type)['create'] !== []) {
                    array_push($before, ...$this->withoutOldDefault($table, $name, $old));
                    array_push($before, ...$this->retypeEnum($this->name($table), $this->spelling->quote($name), $column->type));
                } elseif ($old !== null) {
                    array_push($after, ...$this->columnTypes($old->type)['drop']);
                }

                // renamed by the same clause (MySQL's CHANGE), or as it is
                $to = (string) ($change[4] ?? $name);
                $definition = $this->columnDefinition($table, $to, $column);

                if ($kind === 'addColumn') {
                    $clauses[] = 'ADD COLUMN ' . $definition . $place;

                    foreach ($this->constraints(new Table($table->getName(), $table->getSchema(), [$name => $column])) as $constraint) {
                        $clauses[] = 'ADD ' . $this->constraint($table, $constraint);
                    }
                } else {
                    // the CHECK that keeps the column inside its type follows the type: the old one dropped first
                    // (before the statement that moves the column to an enum), the new one added where the database does not
                    $check = $table->getName() . '_' . $name . '_type';

                    if ($old !== null && $this->typeCheck($old->type, $this->spelling->quote($name)) !== null) {
                        $drop = $this->dropConstraint($check, $table->getName());
                        $this->columnTypes($column->type)['create'] === [] ? $clauses[] = $drop : array_unshift($before, 'ALTER TABLE ' . $this->name($table) . ' ' . $drop);
                    }

                    $newName = $table->getName() . '_' . $to . '_type';
                    $newCheck = $this->typeCheck($column->type, $this->spelling->quote($to));
                    $altered = $this->alterColumn(
                        $this->spelling->quote($name),
                        $definition,
                        $this->columnType($column->type),
                        $column->nullable,
                        $column->default === null ? null : $this->defaultClause(
                            $this->expression($column->default, $table),
                            $column->default instanceof Literal,
                            $column->default instanceof Now,
                            $column->type,
                        ),
                        $this->generated($table, $column),
                        $this->generated($table, $old),
                    );

                    // a database that alters by the whole definition (MySQL's MODIFY) has the CHECK in it
                    if ($newCheck !== null && !str_contains(implode(' ', $altered), 'CONSTRAINT ' . $this->spelling->quote($newName))) {
                        $altered[] = 'ADD CONSTRAINT ' . $this->spelling->quote($newName) . ' CHECK (' . $newCheck . ')';
                    }

                    $altered[0] .= $place;
                    array_push($clauses, ...$altered);
                }
            } elseif ($kind === 'changeColumn') {
                assert($change[2] instanceof ColumnChange);
                $clauses = [...$clauses, ...$this->changeColumn($table, (string) $change[1], $change[2], $before, $after)];
            } elseif ($kind === 'written') {
                // a column written anew by the database's dialect
                $clauses[] = (string) $change[2];
            } elseif ($kind === 'dropColumn') {
                $clauses[] = 'DROP COLUMN ' . $this->spelling->quote((string) $change[1]);
                $old = $table->getColumns()[(string) $change[1]] ?? null;
                array_push($after, ...($old === null ? [] : $this->columnTypes($old->type)['drop']));
            } elseif ($kind === 'renameColumn') {
                array_push($after, ...$this->renameTypes($table, $table->getName(), [(string) $change[1], (string) $change[2]]));
                $rename = 'RENAME COLUMN ' . $this->spelling->quote((string) $change[1]) . ' TO ' . $this->spelling->quote((string) $change[2]);

                // a column of two names in one statement: MySQL finds it by neither
                if ($this->supports(DdlFeature::RenameWithOtherChanges) && !isset($changed[(string) $change[1]]) && !isset($changed[(string) $change[2]])) {
                    $clauses[] = $rename;
                } else {
                    unset($clauses);
                    $groups[] = [$rename];
                    $groups[] = [];
                    $clauses = &$groups[count($groups) - 1];
                }
            } elseif ($kind === 'addConstraint') {
                assert($change[1] instanceof Constraint);
                $clauses[] = 'ADD ' . $this->constraint($table, $change[1]);
            } else {
                assert($change[1] instanceof Constraint || is_string($change[1]));
                $clauses[] = $this->dropConstraint($change[1], $table->getName());
            }
        }

        [$dropped, $renamed, $made] = $this->indexChanges($statement);

        if ($this->supports(DdlFeature::IndexesOfTable)) {
            $on = $this->name($table);
            $groups[0] = [...array_map(fn (string $sql): string => $this->indexClause($sql, $on), $dropped), ...$groups[0]];
            array_push($clauses, ...$renamed, ...array_map(fn (string $sql): string => 'ADD ' . $this->indexClause($sql, $on), $made['made']));
            [$dropped, $renamed, $made['made']] = [[], [], []];
        }

        unset($clauses);
        $statements = [];

        foreach ($groups as $group) {
            if ($group !== []) {
                $statements[] = 'ALTER TABLE ' . $this->name($table) . ' ' . implode(', ', $group);
            }
        }

        // an index goes before its column would take it along, and is made of the columns as they have become
        $statements = [...$dropped, ...$made['before'], ...$before, ...$statements, ...$after, ...$renamed, ...$made['made'], ...$made['after']];

        return $statements === [] ? throw new LogicException('ALTER TABLE without changes.') : $statements;
    }

    /**
     * @return array{list<string>, list<string>, array{before: list<string>, made: list<string>, after: list<string>}} dropped, renamed, made
     */
    private function indexChanges(AlterTable $statement): array
    {
        $table = $statement->table;
        [$dropped, $renamed, $made] = [[], [], []];

        foreach ($statement->getIndexes() as $name => $index) {
            $key = (string) $name;
            $name = Index::nameOf($table->getName(), $key, $index->exact);

            if ($index instanceof IndexDrop || $index instanceof IndexChange && $index->index !== null) {
                $dropped[] = $this->dropIndex($name, $this->name($table), $table->getSchema(), false);
            }

            if ($index instanceof IndexChange && $index->newName !== null) {
                $renamed[] = $this->renameIndex($this->spelling->quote($name), $this->spelling->quote(Index::nameOf($table->getName(), $index->newName, $index->exactNew)), $table->getSchema());
            }

            $new = $index instanceof IndexChange ? $index->index : $index;
            $made += $new instanceof Index ? [$key => $new] : [];
        }

        return [$dropped, $renamed, $this->indexesOf($made, $made === [] ? $table : $statement->changed())];
    }

    /**
     * ALTER COLUMN x SET DEFAULT 5 and others: one thing by itself, as the standard has it. The type moves what keeps it:
     * its CHECK and, in a database that has them, the type of its values.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @return list<string>
     */
    private function changeColumn(Table $table, string $name, ColumnChange $change, array &$before, array &$after): array
    {
        $quoted = $this->spelling->quote($name);
        $old = $table->getColumns()[$name] ?? null;
        $of = 'ALTER COLUMN ' . $quoted . ' ';
        $clauses = [];
        $this->place($change);

        if ($change->type !== null) {
            $column = (new Table($table->getName(), $table->getSchema(), [$name => Column::of($change->type)]))->getColumns()[$name];
            $check = $table->getName() . '_' . $name . '_type';

            if ($old !== null && $this->typeCheck($old->type, $quoted) !== null) {
                $drop = $this->dropConstraint($check, $table->getName());
                $this->columnTypes($column->type)['create'] === [] ? $clauses[] = $drop : $before[] = 'ALTER TABLE ' . $this->name($table) . ' ' . $drop;
            }

            // a default is of the old type: set anew after it
            if ($old?->default !== null && [...$this->columnTypes($column->type)['create'], ...$this->columnTypes($old->type)['create']] !== []) {
                array_push($before, ...$this->withoutOldDefault($table, $name, $old));
                $change = (new ColumnChange(default: $old->default))->with($change);
            }

            if ($this->columnTypes($column->type)['create'] !== []) {
                array_push($before, ...$this->retypeEnum($this->name($table), $quoted, $column->type));
            } else {
                $clauses[] = $of . 'TYPE ' . $this->columnType($column->type);
                array_push($after, ...($old === null ? [] : $this->columnTypes($old->type)['drop']));
            }

            if (($range = $this->typeCheck($column->type, $quoted)) !== null) {
                $clauses[] = 'ADD CONSTRAINT ' . $this->spelling->quote($check) . ' CHECK (' . $range . ')';
            }
        }

        if ($change->nullable !== null) {
            $clauses[] = $of . ($change->nullable ? 'DROP NOT NULL' : 'SET NOT NULL');
        }

        if ($change->default !== null) {
            $clauses[] = $of . 'SET ' . $this->defaultClause(
                $this->expression($change->default, $table),
                $change->default instanceof Literal,
                $change->default instanceof Now,
                $change->type ?? $old->type ?? ColumnType::raw('unknown'),
            );
        } elseif ($change->dropsDefault) {
            $clauses[] = $of . 'DROP DEFAULT';
        }

        return $clauses;
    }

    /**
     * @param Column<AbstractType>|null $old
     * @return list<string>
     */
    private function withoutOldDefault(Table $table, string $name, ?Column $old): array
    {
        return $old?->default === null ? [] : ['ALTER TABLE ' . $this->name($table) . ' ALTER COLUMN ' . $this->spelling->quote($name) . ' DROP DEFAULT'];
    }

    /** AFTER c, FIRST: where the column stands; '' when it is not said. */
    protected function place(ColumnChange $change): string
    {
        return $change->hasPlace()
            ? throw new PlacementException(PlacementError::FeatureNotSupported, 'after() and first(): PostgreSQL puts a new column last and moves none. Columns are read by their names, so leave the place out (docs/ddl.md).')
            : '';
    }

    /**
     * The changes of an ALTER TABLE as this database makes them.
     *
     * @return list<non-empty-list<mixed>>
     */
    protected function columnChanges(AlterTable $statement): array
    {
        return $statement->getChanges();
    }

    /**
     * A full-text index of text columns of its table, read as one document (docs/search.md), in the
     * database's own form.
     *
     * @return non-empty-list<string>
     */
    private function createFulltextIndex(CreateIndex $statement): array
    {
        $language = (string) $statement->searchLanguage();
        $parts = array_map(static fn (AbstractType|\EugeneErg\Preparer\Query\Order $p): ?\EugeneErg\Preparer\Expression\Expression => $p instanceof AbstractType ? $p->expression : null, $statement->parts);
        $vector = count($parts) === 1 && $parts[0] instanceof \EugeneErg\Preparer\Expression\Function\TextVector ? $parts[0] : null;

        if ($vector !== null) {
            $parts = $vector->language === $language ? $vector->arguments->toArray() : throw new LogicException(sprintf(
                'The index is in \'%s\', its part in \'%s\' (docs/search.md).',
                $language,
                $vector->language,
            ));
        }

        $field = count($parts) === 1 ? $parts[0] : null;

        // a tsvector column: the index of its words, made in its language (docs/search.md)
        if ($field instanceof Field && $field->type === SqlType::TextVector && $field->source === $statement->table) {
            $made = $field->columnType()?->language;

            if ($made !== null && $statement->fulltext !== true && $made !== $language) {
                throw new LogicException(sprintf('The text vector %s is made in \'%s\', the index in \'%s\' (docs/search.md).', $field->name, $made, $language));
            }

            return [$this->vectorIndex($statement->name, $this->name($statement->table), $field->name)];
        }

        $columns = [];

        foreach ($parts as $field) {
            if (!$field instanceof Field || $field->source !== $statement->table || !in_array($field->type, [SqlType::String, SqlType::Unknown], true)) {
                throw new LogicException('A full-text index takes text columns of its table (docs/search.md).');
            }

            $columns[] = $field->name;
        }

        if ($statement->unique || $statement->where !== null || $statement->ifNotExists || $columns === []) {
            throw new LogicException('A full-text index is of columns, neither unique nor partial, nor IF NOT EXISTS (docs/search.md).');
        }

        return $this->fulltextIndex($statement->name, $this->name($statement->table), $columns, $language);
    }

    /** An index of figures (docs/geometry.md): one geometry column of its table. */
    private function createSpatialIndex(CreateIndex $statement): string
    {
        $part = count($statement->parts) === 1 ? $statement->parts[0] : null;
        $field = $part instanceof AbstractType ? $part->expression : null;

        if (!$field instanceof Field || $field->source !== $statement->table || !$field->type->isFigure()) {
            throw new LogicException('A spatial index takes one figure column of its table (docs/geometry.md).');
        }

        if ($statement->unique || $statement->where !== null || $statement->ifNotExists || $statement->fulltext !== false) {
            throw new LogicException('A spatial index is neither unique, partial, full-text nor IF NOT EXISTS (docs/geometry.md).');
        }

        $column = $statement->table->getColumns()[$field->name] ?? null;

        return $this->spatialIndex($statement->name, $this->name($statement->table), $field->name, $column === null || $column->nullable, $field->columnType() ?? ColumnType::geometry());
    }

    private function createIndex(CreateIndex $statement): string
    {
        if ($statement->ifNotExists) {
            $this->need(DdlFeature::IndexIfExists);
        }

        $parts = [];

        foreach ($statement->parts as $part) {
            $descending = $part instanceof Order && $part->descending;
            $expression = $part instanceof Order ? $part->value : $part->expression;
            $nulls = $part instanceof Order ? $part->nulls : null;

            // an index keeps the database's own order of NULLs unless one is asked: it changes plans, not rows
            if ($nulls !== null) {
                $this->need(DdlFeature::IndexNullsOrder);
            }

            $parts[] = $this->indexPart($statement, $expression) . ($descending ? ' DESC' : '') . ($nulls === null ? '' : ' NULLS ' . strtoupper($nulls->value));
        }

        if ($statement->where !== null) {
            $this->need(DdlFeature::PartialIndexes);
        }

        return 'CREATE ' . ($statement->unique ? 'UNIQUE ' : '') . 'INDEX ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '')
            . $this->spelling->quote($statement->name) . ' ON ' . $this->name($statement->table) . ' (' . implode(', ', $parts) . ')'
            . ($statement->where === null ? '' : ' WHERE ' . $this->expression($statement->where->expression, $statement->table));
    }

    private function indexPart(CreateIndex $statement, \EugeneErg\Preparer\Expression\Expression $expression): string
    {
        if ($expression instanceof Field && $expression->source === $statement->table) {
            $type = $expression->columnType();

            if ($type !== null) {
                $this->checkKeyType($type, $expression->name);
            }

            return $this->spelling->quote($expression->name);
        }

        // A string-valued expression over a TEXT/BLOB/JSON column is no key in MySQL either.
        if (in_array($expression->sqlType(), [SqlType::String, SqlType::Unknown], true)) {
            foreach ($this->fieldsOf($expression) as $field) {
                $type = $field->columnType();

                if ($type !== null && $field->source === $statement->table) {
                    $this->checkKeyType($type, $field->name);
                }
            }
        }

        return '(' . $this->expression($expression, $statement->table) . ')';
    }

    private function dropTable(DropTable $statement): string
    {
        if ($statement->cascade) {
            $this->need(DdlFeature::Cascade);
        }

        return 'DROP TABLE ' . ($statement->ifExists ? 'IF EXISTS ' : '')
            . implode(', ', array_map(fn (Table $t): string => $this->name($t), $statement->tables)) . ($statement->cascade ? ' CASCADE' : '');
    }

    private function createView(CreateView $statement): string
    {
        $materialized = $statement->view->isMaterialized();
        $check = $statement->view->getCheckOption();

        if ($materialized) {
            $this->need(DdlFeature::MaterializedViews);

            if ($statement->orReplace) {
                $this->need(DdlFeature::ReplaceMaterializedView);
            }
        }

        return 'CREATE ' . ($statement->orReplace ? 'OR REPLACE ' : '') . ($materialized ? 'MATERIALIZED ' : '')
            . 'VIEW ' . $this->name($statement->view) . ' AS ' . $this->viewQuery($statement->view->getQuery())
            . ($check === null ? '' : ' WITH ' . $check->value . ' CHECK OPTION');
    }

    private function dropView(DropView $statement): string
    {
        $materialized = $statement->view->isMaterialized();

        if ($materialized) {
            $this->need(DdlFeature::MaterializedViews);
        }

        if ($statement->cascade) {
            $this->need(DdlFeature::Cascade);
        }

        return 'DROP ' . ($materialized ? 'MATERIALIZED ' : '') . 'VIEW ' . ($statement->ifExists ? 'IF EXISTS ' : '')
            . $this->name($statement->view) . ($statement->cascade ? ' CASCADE' : '');
    }

    private function dropSchema(DropSchema $statement): string
    {
        if (!$statement->cascade) {
            $this->need(DdlFeature::DropSchemaRestrict);
        } elseif ($this->supports(DdlFeature::DropSchemaRestrict)) {
            $this->need(DdlFeature::Cascade);
        }

        $cascade = $statement->cascade && $this->supports(DdlFeature::Cascade);

        return 'DROP SCHEMA ' . ($statement->ifExists ? 'IF EXISTS ' : '') . $this->spelling->quote($statement->name)
            . ($cascade ? ' CASCADE' : '');
    }

    /** @return list<Field> */
    private function fieldsOf(\EugeneErg\Preparer\Expression\Expression $expression): array
    {
        return match (true) {
            $expression instanceof Field => [$expression],
            $expression instanceof \EugeneErg\Preparer\Expression\Function\FunctionCall => array_merge(
                [],
                ...array_map(fn (\EugeneErg\Preparer\Expression\Expression $e): array => $this->fieldsOf($e), $expression->arguments->toArray()),
            ),
            default => [],
        };
    }

    /** Refuses what the database lacks; '' to concatenate when it has it. */
    private function need(DdlFeature $feature): string
    {
        if (!$this->supports($feature)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, ucfirst($feature->value) . '.');
        }

        return '';
    }

    private function qualified(?string $schema, string $name): string
    {
        return ($schema === null ? '' : $this->spelling->quote($schema) . '.') . $this->spelling->quote($name);
    }

    /** @return non-empty-list<string> */
    private function createFunction(CreateFunction $statement): array
    {
        $function = $statement->function;
        $name = $this->qualified($function->schema, $function->name);
        $among = false;

        if ($function->body === null) {
            throw new LogicException(sprintf('"%s" is described without its body: new DbFunction(…, body: fn (Arguments $a) => …).', $function->name));
        }

        if (is_array($function->body)) {
            $body = $function->body[$this->spelling->family()] ?? throw new PlacementException(
                PlacementError::FeatureNotSupported,
                sprintf('The body of "%s" is not written for %s: [\'%2$s\' => \'…\'].', $function->name, $this->spelling->family()),
            );
        } elseif (self::isWritten($function->body)) {
            $arguments = $this->arguments($function, false);
            $written = new Body($function, $arguments);
            ($function->body)($arguments, $written);
            $steps = $written->steps();
            $body = $this->functionTraits($this->factsOf($function, $written->expressions(), $written->readsTables())) . ' '
                . $this->routineWriter($this->expression(...), $this->select(...), $this->parameterType(...))->body($written->variables(), $steps);
        } else {
            $value = $this->bodyOf($function, $function->body, false);

            // beside columns a parameter is not to be taken for one of them
            if ($among = FunctionBody::readsTables($value)) {
                $value = $this->bodyOf($function, $function->body, true);
            }

            $body = $this->functionTraits($this->factsOf($function, [$value], false)) . ' RETURN ' . $this->expression($value);
        }

        $parameters = array_map(
            fn (string $parameter, Column $column): string => $this->spelling->quote(array_slice($this->argumentPath($function->name, $parameter, $among), -1)[0]) . ' ' . $this->parameterType($column->type),
            array_map('strval', array_keys($function->parameters)),
            $function->parameters,
        );

        return $this->functionWritten(
            $name,
            '(' . implode(', ', $parameters) . ') RETURNS ' . $this->parameterType($function->returns->type) . ' ' . $body,
            $statement->orReplace,
        );
    }

    /** function (Arguments $a, Body $b): it writes the statements; without the second, it returns the value. */
    private static function isWritten(\Closure $body): bool
    {
        return (new \ReflectionFunction($body))->getNumberOfParameters() > 1;
    }

    /**
     * @param DbFunction<AbstractType> $function
     * @param bool $among columns of tables are read beside them
     */
    private function arguments(DbFunction $function, bool $among): Arguments
    {
        $arguments = [];

        foreach ($function->parameters as $name => $column) {
            $arguments[(string) $name] = new Argument($this->argumentPath($function->name, (string) $name, $among), $column->type);
        }

        return new Arguments($arguments);
    }

    /**
     * @param DbFunction<AbstractType> $function
     * @param list<Expression> $values
     */
    private function factsOf(DbFunction $function, array $values, bool $reads): FunctionBody
    {
        $facts = FunctionBody::of($values, $reads);

        return $facts->random && !$function->volatile
            ? throw new LogicException(sprintf('"%s" returns another value each time: describe it so, new DbFunction(…, volatile: true).', $function->name))
            : $facts;
    }

    /**
     * @param DbFunction<AbstractType> $function
     * @param bool $among columns of tables are read beside the parameters
     */
    private function bodyOf(DbFunction $function, \Closure $body, bool $among): Expression
    {
        $value = $body($this->arguments($function, $among));

        if ($value instanceof SelectQuery) {
            $select = array_values($value->getSelect());

            $value = count($select) === 1
                ? AbstractType::of(new ValueQuery($value))
                : throw new LogicException(sprintf('"%s" returns one value, its query selects %d.', $function->name, count($select)));
        }

        return Into::returned($function, ($value instanceof AbstractType ? $value : AbstractType::ofValue($value))->expression);
    }

    protected function name(Table|View $source): string
    {
        return ($source->getSchema() === null ? '' : $this->spelling->quote($source->getSchema()) . '.')
            . $this->spelling->quote($source->getName());
    }

    /** @param list<string> $columns */
    private function columns(array $columns): string
    {
        return implode(', ', array_map(fn (string $c): string => $this->spelling->quote($c), $columns));
    }

    private function viewQuery(\EugeneErg\Preparer\Query\SelectQuery|\EugeneErg\Preparer\Expression\RawSql $query): string
    {
        if ($query instanceof \EugeneErg\Preparer\Query\SelectQuery) {
            return $this->select($query);
        }

        return $query->family === $this->spelling->family()
            ? rtrim(trim($query->sql), ';')
            : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A view of %s SQL read from the database.', $query->family));
    }

    private function select(\EugeneErg\Preparer\Query\SelectQuery $query): string
    {
        return ($this->queries)()->write((new Unwind())->statement($query))->sql;
    }

    protected function expression(\EugeneErg\Preparer\Expression\Expression $expression, ?Table $table = null): string
    {
        return ($this->queries)()->write((new Unwind())->expression($expression, $table))->sql;
    }

    // ---------------------------------------------------------------- words of the standard; a database overrides its own

    /**
     * Types a column has of its own (docs/ddl.md, Т1): made before its table, dropped after it.
     *
     * @return array{create: list<string>, drop: list<string>}
     */
    protected function columnTypes(ColumnType $type): array
    {
        return ['create' => [], 'drop' => []];
    }

    /**
     * A column moved to its enum of other values: statements to run before the ALTER TABLE of its other changes.
     *
     * @return list<string>
     */
    protected function retypeEnum(string $table, string $column, ColumnType $type): array
    {
        return [];
    }

    /**
     * The clause that makes a column generated (GENERATED ALWAYS AS (…) STORED), null for none: a tsvector
     * of its source columns (docs/search.md).
     */
    protected function generatedClause(ColumnType $type): ?string
    {
        return null;
    }

    /** Refuses a key (primary, unique, foreign, index) the database cannot build on this type. */
    protected function checkKeyType(ColumnType $type, string $column): void
    {
    }

    protected function identityClause(): string
    {
        return 'GENERATED BY DEFAULT AS IDENTITY';
    }

    /**
     * @param non-empty-list<string> $tables
     * @return non-empty-list<string>
     */
    protected function truncate(array $tables, bool $restartIdentity, bool $cascade): array
    {
        return ['TRUNCATE TABLE ' . implode(', ', $tables) . ($restartIdentity ? ' RESTART IDENTITY' : ' CONTINUE IDENTITY') . ($cascade ? ' CASCADE' : '')];
    }

    /** The query of CREATE TABLE … AS that gives its columns alone. */
    protected function withoutData(string $query): string
    {
        return $query . ' WITH NO DATA';
    }

    // ---------------------------------------------------------------- words each database has its own

    /**
     * (integer, text): which of the functions of one name.
     *
     * @param DbFunction<AbstractType> $function
     */
    protected function overload(DbFunction $function): string
    {
        return '';
    }

    /**
     * Who writes the statements of a function in the language of the database.
     *
     * @param \Closure(Expression): string $expression
     * @param \Closure(SelectQuery): string $query
     * @param \Closure(ColumnType): string $type
     */
    abstract protected function routineWriter(\Closure $expression, \Closure $query, \Closure $type): RoutineWriter;

    /** The type of a parameter of a function, or of its value. */
    protected function parameterType(ColumnType $type): string
    {
        return $this->columnType($type);
    }

    /** What the function promises of its value: MySQL makes none without, PostgreSQL computes it more often than needed. */
    abstract protected function functionTraits(FunctionBody $body): string;

    /**
     * @param string $rest (parameters) RETURNS type …
     * @return non-empty-list<string>
     */
    abstract protected function functionWritten(string $name, string $rest, bool $orReplace): array;

    /**
     * How the body calls a parameter; $among: columns of tables are read there, too.
     *
     * @return non-empty-list<string>
     */
    abstract protected function argumentPath(string $function, string $parameter, bool $among): array;

    /** What CREATE TABLE copies of another table: all but its rows and foreign keys. */
    abstract protected function like(string $table): string;

    /**
     * CREATE INDEX that lets others write to the table meanwhile.
     *
     * @param non-empty-list<string> $statements
     * @return non-empty-list<string>
     */
    abstract protected function concurrently(array $statements): array;

    abstract protected function columnType(ColumnType $type): string;

    /**
     * The condition that keeps a column inside its type where this database's type is wider (an integer of 1
     * byte in a smallint): written as CONSTRAINT <table>_<column>_type, and read back into the type.
     */
    abstract protected function typeCheck(ColumnType $type, string $column): ?string;

    /** "DEFAULT …" for a column of this type. */
    abstract protected function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string;

    abstract protected function supports(DdlFeature $feature): bool;

    /** The clause of CREATE or ALTER TABLE for a statement of an index, where the database has such. */
    protected function indexClause(string $statement, string $table): string
    {
        throw new LogicException('No such clause.');
    }

    /** All quoted: a statement, or a clause of ALTER TABLE. */
    abstract protected function renameIndex(string $from, string $to, ?string $schema): string;

    abstract protected function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string;

    /** The clause of ALTER TABLE that drops it. */
    abstract protected function dropConstraint(Constraint|string $constraint, string $table): string;

    /**
     * The clauses of ALTER TABLE that make the column what $definition says.
     *
     * @param string|null $generated the clause of a generated column (generatedColumn()), null for a plain one
     * @param string|null $was the same of the column as it is
     * @return list<string>
     */
    abstract protected function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array;

    /** The value of a generated column in the form its type is kept in: writeColumn(), of functions a generated column takes. */
    abstract protected function generatedValue(ColumnType $type, string $sql): string;

    /** GENERATED ALWAYS AS ($expression) STORED, or VIRTUAL: computed when read. */
    abstract protected function generatedColumn(string $expression, bool $stored): string;

    /** The new name in ALTER TABLE … RENAME TO. */
    abstract protected function renameTo(string $name, ?string $schema): string;

    /** CREATE INDEX of figures (docs/geometry.md); MySQL's SPATIAL takes no NULL: E15 for a nullable column. */
    abstract protected function spatialIndex(string $name, string $table, string $column, bool $nullable, ColumnType $type): string;

    /** CREATE INDEX of a tsvector column for its search (docs/search.md); E15 in MySQL. */
    abstract protected function vectorIndex(string $name, string $table, string $column): string;

    /**
     * CREATE INDEX for full-text search on the columns, read as one document (docs/search.md), the
     * statements to run in order; $language: 'simple' or a PostgreSQL text search configuration.
     *
     * @param non-empty-list<string> $columns
     * @return non-empty-list<string>
     */
    abstract protected function fulltextIndex(string $name, string $table, array $columns, string $language): array;
}
