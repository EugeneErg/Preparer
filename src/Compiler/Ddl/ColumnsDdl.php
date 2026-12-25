<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;

/**
 * Columns: their types as this database has them, DEFAULT, GENERATED, and what a type needs beside it — a CHECK, a type of
 * its own (docs/ddl.md).
 *
 * @internal
 */
abstract class ColumnsDdl
{
    public function __construct(protected readonly DdlText $text)
    {
    }

    /**
     * The types of a table's columns, to make or to drop.
     *
     * @param 'create'|'drop' $which
     * @return list<string>
     */
    public function types(Table $table, string $which): array
    {
        $statements = [];

        foreach ($table->getColumns() as $column) {
            array_push($statements, ...$this->own($column->type)[$which]);
        }

        return $statements;
    }

    /**
     * The same of a temporary table: the types are of the connection too.
     *
     * @param 'create'|'drop' $which
     * @return list<string>
     */
    public function temporaryTypes(Table $table, string $which, bool $ifNotExists = false): array
    {
        $columns = array_map($this->temporary(...), $table->getColumns());

        return array_merge([], ...array_map(fn (Column $c): array => [
            // left by a table that has gone with its transaction
            ...($which === 'create' && !$ifNotExists ? $this->own($c->type)['drop'] : []),
            ...$this->own($c->type)[$which],
        ], array_values($columns)));
    }

    /**
     * A column of a temporary table.
     *
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    public function temporary(Column $column): Column
    {
        return $column;
    }

    /**
     * Types named by their table and column (<table>_<column>) follow them when one is renamed; others keep theirs.
     *
     * @param array{string, string}|null $column a column renamed: from, to; null — the table renamed
     * @return list<string>
     */
    public function renameTypes(Table $table, string $newTable, ?array $column): array
    {
        $statements = [];

        foreach ($table->getColumns() as $name => $definition) {
            $type = $definition->type;
            $newName = $column === null ? $newTable . '_' . $name : ($column[0] === $name ? $table->getName() . '_' . $column[1] : null);

            if ($newName === null || $this->own($type)['create'] === [] || $type->raw !== $table->getName() . '_' . $name) {
                continue;
            }

            $statements[] = 'ALTER TYPE ' . ($type->typeSchema === null ? '' : $this->text->quote($type->typeSchema) . '.') . $this->text->quote($type->raw)
                . ' RENAME TO ' . $this->text->quote($newName);
        }

        return $statements;
    }

    public function definition(Table $table, string $name, Column $column): string
    {
        $parts = [$this->text->quote($name), $this->type($column->type)];
        $generated = $this->ofType($column->type);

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
            $parts[] = $this->default(
                $this->text->expression($column->default instanceof Literal && $column->type->kind === TypeKind::Bytes ? $column->default->asBytes() : $column->default, $table),
                $column->default instanceof Literal,
                $column->default instanceof Now,
                $column->type,
            );
        }

        if ($column->identity) {
            $parts[] = $this->identity();
        }

        if ($column->comment !== null && $this->text->supports(DdlFeature::CommentsInside)) {
            $parts[] = 'COMMENT ' . $this->text->spelling->literal($column->comment);
        }

        $range = $this->check($column->type, $this->text->quote($name));

        if ($range !== null) {
            $parts[] = 'CONSTRAINT ' . $this->text->quote($table->getName() . '_' . $name . '_type') . ' CHECK (' . $range . ')';
        }

        return implode(' ', $parts);
    }

    /**
     * COMMENT ON COLUMN …, where it is a statement of its own.
     *
     * @param string|null $comment '' — taken away, null — nothing to say
     * @return list<string>
     */
    public function commented(Table $table, string $column, ?string $comment): array
    {
        return $comment === null || $this->text->supports(DdlFeature::CommentsInside)
            ? []
            : ['COMMENT ON COLUMN ' . $this->text->name($table) . '.' . $this->text->quote($column) . ' IS ' . ($comment === '' ? 'NULL' : $this->text->spelling->literal($comment))];
    }

    /** GENERATED ALWAYS AS (…) of a column, its expression over the table; null for a plain one. */
    public function generated(Table $table, ?Column $column): ?string
    {
        if ($column?->generated === null) {
            return null;
        }

        $expression = ($column->generated)($table)->expression;
        $sql = $this->text->expression($expression, $table);

        // the database's own, read from it and not understood: as it is
        return $this->generatedColumn($expression instanceof RawSql ? $sql : $this->generatedValue($column->type, $sql), $column->stored);
    }

    /**
     * Types a column has of its own (docs/ddl.md, Т1): made before its table, dropped after it.
     *
     * @return array{create: list<string>, drop: list<string>}
     */
    public function own(ColumnType $type): array
    {
        return ['create' => [], 'drop' => []];
    }

    /**
     * A column moved to its enum of other values: statements to run before the ALTER TABLE of its other changes.
     *
     * @return list<string>
     */
    public function retypeEnum(string $table, string $column, ColumnType $type, ?string $using = null): array
    {
        return [];
    }

    /**
     * The clause that makes a column generated (GENERATED ALWAYS AS (…) STORED), null for none: a tsvector
     * of its source columns (docs/search.md).
     */
    protected function ofType(ColumnType $type): ?string
    {
        return null;
    }

    /** Refuses a key (primary, unique, foreign, index) the database cannot build on this type. */
    public function checkKeyType(ColumnType $type, string $column): void
    {
    }

    protected function identity(): string
    {
        return 'GENERATED BY DEFAULT AS IDENTITY';
    }

    /** The type of a parameter of a function, or of its value. */
    public function parameter(ColumnType $type): string
    {
        return $this->type($type);
    }

    abstract public function type(ColumnType $type): string;

    /**
     * The condition that keeps a column inside its type where this database's type is wider (an integer of 1
     * byte in a smallint): written as CONSTRAINT <table>_<column>_type, and read back into the type.
     */
    abstract public function check(ColumnType $type, string $column): ?string;

    /** "DEFAULT …" for a column of this type. */
    abstract public function default(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string;

    /**
     * The clauses of ALTER TABLE that make the column what $definition says.
     *
     * @param string|null $generated the clause of a generated column (generatedColumn()), null for a plain one
     * @param string|null $was the same of the column as it is
     * @return list<string>
     */
    abstract public function altered(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array;

    /** The value of a generated column in the form its type is kept in: writeColumn(), of functions a generated column takes. */
    abstract protected function generatedValue(ColumnType $type, string $sql): string;

    /**
     * What a value of the column becomes when its type is changed.
     *
     * @param \Closure(AbstractType): mixed $using
     * @param ColumnType|null $type as a column of it holds the value; null — the value itself
     */
    public function converted(AlterTable $statement, string $name, \Closure $using, ?ColumnType $type): string
    {
        $value = $using($statement->getKnown()->__get($name));
        $sql = $value instanceof AbstractType
            // of the column given, or of the statement's own table, not described
            ? $this->text->expression($value->expression, Walk::columnsOf($value->expression, $statement->table) === [] ? $statement->getKnown() : $statement->table)
            : throw new InvalidArgumentException(sprintf('using: of "%s" gives a value: fn ($old) => $old->toInteger().', $name));

        return $type === null ? $sql : $this->generatedValue($type, $sql);
    }

    /** GENERATED ALWAYS AS ($expression) STORED, or VIRTUAL: computed when read. */
    abstract protected function generatedColumn(string $expression, bool $stored): string;
}
