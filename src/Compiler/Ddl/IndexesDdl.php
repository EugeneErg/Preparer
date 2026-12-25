<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\TextVector;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;

/**
 * Indexes, by themselves and with their tables.
 *
 * @internal
 */
abstract class IndexesDdl
{
    public function __construct(protected readonly DdlText $text, protected readonly ColumnsDdl $columns)
    {
    }

    /** @return non-empty-list<string> */
    public function create(CreateIndex $statement): array
    {
        $index = $this->textOf($statement);

        return [...$index->before, $this->statement($index, $this->text->name($statement->table), $statement->ifNotExists, $statement->concurrently), ...$index->after];
    }

    /**
     * The indexes given with a table or its change, by the names they are to have.
     *
     * @param array<string, Index> $indexes
     */
    public function of(array $indexes, Table $table): IndexSet
    {
        return new IndexSet(array_map(
            fn (string $key, Index $index): IndexText => $this->textOf($index->of(Index::nameOf($table->getName(), $key, $index->exact), $table)),
            array_map('strval', array_keys($indexes)),
            array_values($indexes),
        ));
    }

    /** CREATE INDEX as a statement of its own. */
    abstract public function statement(IndexText $index, string $table, bool $ifNotExists, bool $concurrently): string;

    /** All quoted: a statement, or a clause of ALTER TABLE. */
    abstract public function rename(string $from, string $to, ?string $schema): string;

    abstract public function drop(string $index, string $table, ?string $schema, bool $ifExists): string;

    /** The same as a clause of ALTER TABLE, where the database has indexes in it. */
    public function dropClause(string $index): string
    {
        return 'DROP INDEX ' . $this->text->quote($index);
    }

    private function textOf(CreateIndex $statement): IndexText
    {
        return match (true) {
            $statement->searchLanguage() !== null => $this->fulltext($statement),
            $statement->spatial => $this->spatial($statement),
            $statement->gin => $this->inside($statement),
            default => $this->plain($statement),
        };
    }

    private function plain(CreateIndex $statement): IndexText
    {
        if ($statement->ifNotExists) {
            $this->text->need(DdlFeature::IndexIfExists);
        }

        $parts = [];
        $include = $this->included($statement);

        foreach ($statement->parts as $part) {
            $descending = $part instanceof Order && $part->descending;
            $expression = $part instanceof Order ? $part->value : $part->expression;
            $nulls = $part instanceof Order ? $part->nulls : null;

            // an index keeps the database's own order of NULLs unless one is asked: it changes plans, not rows
            if ($nulls !== null) {
                $this->text->need(DdlFeature::IndexNullsOrder);
            }

            $parts[] = $this->indexPart($statement, $expression) . ($descending ? ' DESC' : '') . ($nulls === null ? '' : ' NULLS ' . strtoupper($nulls->value));
        }

        if ($statement->where !== null) {
            $this->text->need(DdlFeature::PartialIndexes);
        }

        return new IndexText(
            $statement->unique ? 'UNIQUE' : '',
            $statement->name,
            '(' . implode(', ', $include[0] === [] ? $parts : [...$parts, ...$include[0]]) . ')' . $include[1] . ($statement->nullsEqual ? $this->text->need(DdlFeature::NullsEqual) . ' NULLS NOT DISTINCT' : '') . ($statement->where === null ? '' : ' WHERE ' . $this->text->expression($statement->where->expression, $statement->table)),
        );
    }

    /**
     * Columns kept beside: as last of its own, or a clause after them.
     *
     * @return array{list<string>, string}
     */
    protected function included(CreateIndex $statement): array
    {
        foreach ($statement->include as $column) {
            $statement->table->__get($column); // it is there
        }

        return [[], $statement->include === [] ? '' : ' INCLUDE (' . $this->text->names($statement->include) . ')'];
    }

    private function inside(CreateIndex $statement): IndexText
    {
        if ($statement->ifNotExists) {
            $this->text->need(DdlFeature::IndexIfExists);
        }

        if ($statement->where !== null) {
            $this->text->need(DdlFeature::PartialIndexes);
        }

        $parts = array_map(static fn (AbstractType|Order $p): Expression => $p instanceof AbstractType
            ? $p->expression
            : throw new LogicException('An index of what is inside has no order.'), $statement->parts);

        return $this->ofInside($statement->name, $parts, $statement->table, $statement->where === null ? '' : ' WHERE ' . $this->text->expression($statement->where->expression, $statement->table));
    }

    /**
     * An index for search inside arrays and JSON (docs/ddl.md): of what the conditions are written over.
     *
     * @param non-empty-list<Expression> $parts
     */
    abstract protected function ofInside(string $name, array $parts, Table $table, string $where): IndexText;

    private function indexPart(CreateIndex $statement, Expression $expression): string
    {
        if ($expression instanceof Field && $expression->source === $statement->table) {
            $type = $expression->columnType();

            if ($type !== null) {
                $this->columns->checkKeyType($type, $expression->name);
            }

            return $this->text->quote($expression->name);
        }

        // A string-valued expression over a TEXT/BLOB/JSON column is no key in MySQL either; its hash is short.
        $hash = $expression instanceof Call && in_array($expression->fn, [Func::Md5, Func::Sha1, Func::Sha2], true);

        if (!$hash && in_array($expression->sqlType(), [SqlType::String, SqlType::Unknown], true)) {
            foreach ($this->fieldsOf($expression) as $field) {
                $type = $field->columnType();

                if ($type !== null && $field->source === $statement->table) {
                    $this->columns->checkKeyType($type, $field->name);
                }
            }
        }

        return '(' . $this->text->expression($expression, $statement->table) . ')';
    }

    /** @return list<Field> */
    private function fieldsOf(Expression $expression): array
    {
        return match (true) {
            $expression instanceof Field => [$expression],
            $expression instanceof FunctionCall => array_merge(
                [],
                ...array_map(fn (Expression $e): array => $this->fieldsOf($e), $expression->arguments->toArray()),
            ),
            default => [],
        };
    }

    /**
     * A full-text index of text columns of its table, read as one document (docs/search.md), in the
     * database's own form.
     */
    private function fulltext(CreateIndex $statement): IndexText
    {
        $language = (string) $statement->searchLanguage();
        $parts = array_map(static fn (AbstractType|Order $p): ?Expression => $p instanceof AbstractType ? $p->expression : null, $statement->parts);
        $vector = count($parts) === 1 && $parts[0] instanceof TextVector ? $parts[0] : null;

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

            return $this->ofVector($statement->name, $field->name);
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

        return $this->ofTexts($statement->name, $columns, $language);
    }

    /** An index of figures (docs/geometry.md): one geometry column of its table. */
    private function spatial(CreateIndex $statement): IndexText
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

        return $this->ofFigures($statement->name, $field->name, $column === null || $column->nullable, $field->columnType() ?? ColumnType::geometry());
    }

    /** An index of figures (docs/geometry.md); MySQL's SPATIAL takes no NULL: E15 for a nullable column. */
    abstract protected function ofFigures(string $name, string $column, bool $nullable, ColumnType $type): IndexText;

    /** An index of a tsvector column for its search (docs/search.md); E15 in MySQL. */
    abstract protected function ofVector(string $name, string $column): IndexText;

    /**
     * An index for full-text search on the columns, read as one document (docs/search.md); $language: 'simple' or a
     * PostgreSQL text search configuration.
     *
     * @param non-empty-list<string> $columns
     */
    abstract protected function ofTexts(string $name, array $columns, string $language): IndexText;
}
