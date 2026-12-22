<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\DdlFeature;
use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Compiler\Writing\Writer;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\RawDdl;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Ddl\CreateSchema;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Ddl\DropIndex;
use EugeneErg\Preparer\Ddl\DropSchema;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\DropView;
use EugeneErg\Preparer\Ddl\RefreshMaterializedView;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use LogicException;

/**
 * DDL as text (docs/ddl.md). Values are written in (no parameters in DDL); queries of views and
 * CREATE TABLE … AS are placed by the usual compiler; what a dialect cannot do is refused (E15).
 *
 * @internal
 */
final class DdlRenderer
{
    public function __construct(private readonly Dialect $dialect)
    {
    }

    /** @return non-empty-list<string> one statement, or several when the dialect needs them */
    public function render(DdlStatement $statement): array
    {
        return match (true) {
            $statement instanceof AlterTable => $this->alterTable($statement),
            // the types of its columns first, dropped after it (docs/ddl.md, Т1)
            $statement instanceof CreateTable => [...$this->types($statement->table, 'create'), $this->single($statement)],
            $statement instanceof DropTable => [$this->single($statement), ...array_merge(...array_map(fn (Table $t): array => $this->types($t, 'drop'), $statement->tables))],
            $statement instanceof RenameTable => [$this->single($statement), ...$this->renameTypes($statement->table, $statement->newName, null)],
            $statement instanceof CreateIndex && $statement->searchLanguage() !== null => $this->fulltextIndex($statement),
            $statement instanceof CreateIndex && $statement->spatial => [$this->spatialIndex($statement)],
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
            array_push($statements, ...$this->dialect->columnTypes($column->type)[$which]);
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

            if ($newName === null || $this->dialect->columnTypes($type)['create'] === [] || $type->raw !== $table->getName() . '_' . $name) {
                continue;
            }

            $statements[] = 'ALTER TYPE ' . ($type->typeSchema === null ? '' : $this->dialect->quote($type->typeSchema) . '.') . $this->dialect->quote($type->raw)
                . ' RENAME TO ' . $this->dialect->quote($newName);
        }

        return $statements;
    }

    private function single(DdlStatement $statement): string
    {
        return match (true) {
            $statement instanceof CreateTable => $this->createTable($statement),
            $statement instanceof CreateTableAs => 'CREATE TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '')
                . $this->name($statement->table) . ' AS ' . $this->select($statement->query),
            $statement instanceof DropTable => $this->dropTable($statement),
            $statement instanceof TruncateTable => $this->dialect->truncate(
                $this->name($statement->table),
                $statement->restartIdentity,
                $statement->cascade,
            ),
            $statement instanceof RenameTable => 'ALTER TABLE ' . $this->name($statement->table) . ' RENAME TO '
                . $this->dialect->renameTo($statement->newName, $statement->table->getSchema()),
            $statement instanceof CreateIndex => $this->createIndex($statement),
            $statement instanceof DropIndex => $this->dialect->dropIndex(
                $statement->name,
                $this->name($statement->table),
                $statement->table->getSchema(),
                $statement->ifExists,
            ),
            $statement instanceof CreateView => $this->createView($statement),
            $statement instanceof DropView => $this->dropView($statement),
            $statement instanceof RefreshMaterializedView => $this->need(DdlFeature::MaterializedViews)
                . 'REFRESH MATERIALIZED VIEW ' . $this->name($statement->view),
            $statement instanceof RawDdl => $statement->family === $this->dialect->family()
                ? $statement->sql
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('DDL of %s read from the database: %s', $statement->family, $statement->sql)),
            $statement instanceof CreateSchema => 'CREATE SCHEMA ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '')
                . $this->dialect->quote($statement->name),
            $statement instanceof DropSchema => $this->dropSchema($statement),
            default => throw new LogicException('Unknown DDL statement ' . $statement::class),
        };
    }

    private function createTable(CreateTable $statement): string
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

        return 'CREATE TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '') . $this->name($table)
            . ' (' . implode(', ', $items) . ')';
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
        $parts = [$this->dialect->quote($name), $this->dialect->columnType($column->type)];
        $generated = $this->dialect->generatedClause($column->type);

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
            $parts[] = $this->dialect->defaultClause(
                $this->expression($column->default, $table),
                $column->default instanceof Literal,
                $column->default instanceof Now,
                $column->type,
            );
        }

        if ($column->identity) {
            $parts[] = $this->dialect->identityClause();
        }

        $range = $this->dialect->typeCheck($column->type, $this->dialect->quote($name));

        if ($range !== null) {
            $parts[] = 'CONSTRAINT ' . $this->dialect->quote($table->getName() . '_' . $name . '_type') . ' CHECK (' . $range . ')';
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
        return $this->dialect->generatedColumn($expression instanceof \EugeneErg\Preparer\Expression\RawSql ? $sql : $this->dialect->generatedValue($column->type, $sql), $column->stored);
    }

    private function constraint(Table $table, Constraint $constraint): string
    {
        $sql = 'CONSTRAINT ' . $this->dialect->quote($constraint->nameIn($table->getName())) . ' ';

        if ($constraint->kind !== ConstraintKind::Check) {
            foreach ($constraint->columns as $column) {
                $definition = $table->getColumns()[$column] ?? null;

                if ($definition !== null) {
                    $this->dialect->checkKeyType($definition->type, $column);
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
            . ($constraint->referencedSchema === null ? '' : $this->dialect->quote($constraint->referencedSchema) . '.')
            . $this->dialect->quote((string) $constraint->referencedTable)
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

        foreach ($statement->getChanges() as $change) {
            $kind = $change[0];

            if ($kind === 'addColumn' || $kind === 'alterColumn') {
                [, $name, $column] = $change;
                assert(is_string($name) && $column instanceof Column);
                // a column given here is named as one of the table
                $column = (new Table($table->getName(), $table->getSchema(), [$name => $column]))->getColumns()[$name];
                $old = $table->getColumns()[$name] ?? null;

                if ($kind === 'addColumn') {
                    array_push($before, ...$this->dialect->columnTypes($column->type)['create']);
                } elseif ($this->dialect->columnTypes($column->type)['create'] !== []) {
                    array_push($before, ...$this->dialect->retypeEnum($this->name($table), $this->dialect->quote($name), $column->type));
                } elseif ($old !== null) {
                    array_push($after, ...$this->dialect->columnTypes($old->type)['drop']);
                }

                $definition = $this->columnDefinition($table, $name, $column);

                if ($kind === 'addColumn') {
                    $clauses[] = 'ADD COLUMN ' . $definition;

                    foreach ($this->constraints(new Table($table->getName(), $table->getSchema(), [$name => $column])) as $constraint) {
                        $clauses[] = 'ADD ' . $this->constraint($table, $constraint);
                    }
                } else {
                    // the CHECK that keeps the column inside its type follows the type: the old one dropped first
                    // (MySQL takes no name twice in one statement), the new one added where the dialect does not
                    $check = $table->getName() . '_' . $name . '_type';

                    if ($old !== null && $this->dialect->typeCheck($old->type, $this->dialect->quote($name)) !== null) {
                        $before[] = 'ALTER TABLE ' . $this->name($table) . ' ' . $this->dialect->dropConstraint($check, $table->getName());
                    }

                    $newCheck = $this->dialect->typeCheck($column->type, $this->dialect->quote($name));
                    $altered = $this->dialect->alterColumn(
                        $this->dialect->quote($name),
                        $definition,
                        $this->dialect->columnType($column->type),
                        $column->nullable,
                        $column->default === null ? null : $this->dialect->defaultClause(
                            $this->expression($column->default, $table),
                            $column->default instanceof Literal,
                            $column->default instanceof Now,
                            $column->type,
                        ),
                        $this->generated($table, $column),
                        $this->generated($table, $old),
                    );

                    // a dialect that alters by the whole definition (MySQL's MODIFY) has the CHECK in it
                    if ($newCheck !== null && !str_contains(implode(' ', $altered), 'CONSTRAINT ' . $this->dialect->quote($check))) {
                        $altered[] = 'ADD CONSTRAINT ' . $this->dialect->quote($check) . ' CHECK (' . $newCheck . ')';
                    }

                    array_push($clauses, ...$altered);
                }
            } elseif ($kind === 'dropColumn') {
                $clauses[] = 'DROP COLUMN ' . $this->dialect->quote((string) $change[1]);
                $old = $table->getColumns()[(string) $change[1]] ?? null;
                array_push($after, ...($old === null ? [] : $this->dialect->columnTypes($old->type)['drop']));
            } elseif ($kind === 'renameColumn') {
                array_push($after, ...$this->renameTypes($table, $table->getName(), [(string) $change[1], (string) $change[2]]));
                $rename = 'RENAME COLUMN ' . $this->dialect->quote((string) $change[1]) . ' TO ' . $this->dialect->quote((string) $change[2]);

                if ($this->dialect->supports(DdlFeature::RenameWithOtherChanges)) {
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
                $clauses[] = $this->dialect->dropConstraint($change[1], $table->getName());
            }
        }

        unset($clauses);
        $statements = [];

        foreach ($groups as $group) {
            if ($group !== []) {
                $statements[] = 'ALTER TABLE ' . $this->name($table) . ' ' . implode(', ', $group);
            }
        }

        return $statements === [] ? throw new LogicException('ALTER TABLE without changes.') : [...$before, ...$statements, ...$after];
    }

    /**
     * A full-text index of text columns of its table, read as one document (docs/search.md), in the
     * dialect's own form.
     *
     * @return non-empty-list<string>
     */
    private function fulltextIndex(CreateIndex $statement): array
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

            return [$this->dialect->vectorIndex($statement->name, $this->name($statement->table), $field->name)];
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

        return $this->dialect->fulltextIndex($statement->name, $this->name($statement->table), $columns, $language);
    }

        /** An index of figures (docs/geometry.md): one geometry column of its table. */
    private function spatialIndex(CreateIndex $statement): string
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

        return $this->dialect->spatialIndex($statement->name, $this->name($statement->table), $field->name, $column === null || $column->nullable, $field->columnType() ?? \EugeneErg\Preparer\Schema\ColumnType::geometry());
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
            . $this->dialect->quote($statement->name) . ' ON ' . $this->name($statement->table) . ' (' . implode(', ', $parts) . ')'
            . ($statement->where === null ? '' : ' WHERE ' . $this->expression($statement->where->expression, $statement->table));
    }

    private function indexPart(CreateIndex $statement, \EugeneErg\Preparer\Expression\Expression $expression): string
    {
        if ($expression instanceof Field && $expression->source === $statement->table) {
            $type = $expression->columnType();

            if ($type !== null) {
                $this->dialect->checkKeyType($type, $expression->name);
            }

            return $this->dialect->quote($expression->name);
        }

        // A string-valued expression over a TEXT/BLOB/JSON column is no key in MySQL either.
        if (in_array($expression->sqlType(), [SqlType::String, SqlType::Unknown], true)) {
            foreach ($this->fieldsOf($expression) as $field) {
                $type = $field->columnType();

                if ($type !== null && $field->source === $statement->table) {
                    $this->dialect->checkKeyType($type, $field->name);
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
            . implode(', ', array_map($this->name(...), $statement->tables)) . ($statement->cascade ? ' CASCADE' : '');
    }

    private function createView(CreateView $statement): string
    {
        $materialized = $statement->view->isMaterialized();

        if ($materialized) {
            $this->need(DdlFeature::MaterializedViews);

            if ($statement->orReplace) {
                $this->need(DdlFeature::ReplaceMaterializedView);
            }
        }

        return 'CREATE ' . ($statement->orReplace ? 'OR REPLACE ' : '') . ($materialized ? 'MATERIALIZED ' : '')
            . 'VIEW ' . $this->name($statement->view) . ' AS ' . $this->viewQuery($statement->view->getQuery());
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
        } elseif ($this->dialect->supports(DdlFeature::DropSchemaRestrict)) {
            $this->need(DdlFeature::Cascade);
        }

        $cascade = $statement->cascade && $this->dialect->supports(DdlFeature::Cascade);

        return 'DROP SCHEMA ' . ($statement->ifExists ? 'IF EXISTS ' : '') . $this->dialect->quote($statement->name)
            . ($cascade ? ' CASCADE' : '');
    }

    /** @return list<Field> */
    private function fieldsOf(\EugeneErg\Preparer\Expression\Expression $expression): array
    {
        return match (true) {
            $expression instanceof Field => [$expression],
            $expression instanceof \EugeneErg\Preparer\Expression\Function\FunctionCall => array_merge(
                [],
                ...array_map($this->fieldsOf(...), $expression->arguments->toArray()),
            ),
            default => [],
        };
    }

    /** Refuses what the dialect lacks; '' to concatenate when it has it. */
    private function need(DdlFeature $feature): string
    {
        if (!$this->dialect->supports($feature)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, ucfirst($feature->value) . '.');
        }

        return '';
    }

    private function name(Table|View $source): string
    {
        return ($source->getSchema() === null ? '' : $this->dialect->quote($source->getSchema()) . '.')
            . $this->dialect->quote($source->getName());
    }

    /** @param list<string> $columns */
    private function columns(array $columns): string
    {
        return implode(', ', array_map($this->dialect->quote(...), $columns));
    }

    private function viewQuery(\EugeneErg\Preparer\Query\SelectQuery|\EugeneErg\Preparer\Expression\RawSql $query): string
    {
        if ($query instanceof \EugeneErg\Preparer\Query\SelectQuery) {
            return $this->select($query);
        }

        return $query->family === $this->dialect->family()
            ? rtrim(trim($query->sql), ';')
            : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A view of %s SQL read from the database.', $query->family));
    }

    private function select(\EugeneErg\Preparer\Query\SelectQuery $query): string
    {
        return (new Writer($this->dialect, inline: true))->text((new Unwind())->statement($query));
    }

    private function expression(\EugeneErg\Preparer\Expression\Expression $expression, Table $table): string
    {
        return (new Writer($this->dialect, inline: true))->expression((new Unwind())->expression($expression, $table));
    }
}
