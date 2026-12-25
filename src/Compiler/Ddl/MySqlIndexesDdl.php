<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\MySqlArrays;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/** @internal */
final class MySqlIndexesDdl extends IndexesDdl
{
    /** Statements that undo a setting made for others: run though those fail. */
    public const PUTS_BACK = ['SET SESSION innodb_ft_enable_stopword = @preparer_stopwords'];

    /** InnoDB builds an index beside the writes; LOCK = NONE refuses one it cannot build so. */
    public function statement(IndexText $index, string $table, bool $ifNotExists, bool $concurrently): string
    {
        return 'CREATE ' . $index->kind() . 'INDEX ' . $this->text->quote($index->name) . ' ON ' . $table . ' ' . $index->of . ($concurrently ? ' LOCK = NONE' : '');
    }

    public function rename(string $from, string $to, ?string $schema): string
    {
        return 'RENAME INDEX ' . $from . ' TO ' . $to;
    }

    public function drop(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        if ($ifExists) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP INDEX IF EXISTS.');
        }

        return 'DROP INDEX ' . $this->text->quote($index) . ' ON ' . $table;
    }

    protected function ofFigures(string $name, string $column, bool $nullable, ColumnType $type): IndexText
    {
        if (in_array($type->kind, [TypeKind::Circle, TypeKind::Line], true)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no index of circles and endless lines: it keeps their numbers (docs/geometry.md).');
        }

        if ($nullable) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('MySQL\'s SPATIAL index takes no NULL: %s is to be NOT NULL (docs/geometry.md).', $column));
        }

        return new IndexText('SPATIAL', $name, '(' . $this->text->quote($column) . ')');
    }

    /** InnoDB reads them from the index as any of its columns; in a unique one they would be a part of what is unique. */
    protected function included(CreateIndex $statement): array
    {
        if ($statement->include !== [] && $statement->unique) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'INCLUDE of a unique index: in MySQL its columns would be a part of the key. Make a second index, not unique, of the same columns with these (docs/ddl.md).');
        }

        foreach ($statement->include as $column) {
            $field = $statement->table->__get($column)->expression;

            if ($field instanceof Field && ($type = $field->columnType()) !== null) {
                $this->columns->checkKeyType($type, $column);
            }
        }

        return [array_map($this->text->quote(...), $statement->include), ''];
    }

    /** A multi-valued index, of one array: an entry for each of its elements. */
    protected function ofInside(string $name, array $parts, Table $table, string $where): IndexText
    {
        $part = count($parts) === 1 ? $parts[0] : throw new PlacementException(PlacementError::FeatureNotSupported, 'gin() of several columns: MySQL has one array in an index.');
        $type = $part instanceof Field && $part->source === $table ? $part->columnType() : null;
        $as = $type?->kind === TypeKind::Array && $type->element !== null && MySqlArrays::isSearched($type->element) ? match (true) {
            $type->element->kind === TypeKind::Integer => $type->element->unsigned ? 'UNSIGNED' : 'SIGNED',
            $type->element->length !== null => sprintf('CHAR(%d)', $type->element->length),
            default => null,
        } : null;

        return $as === null
            ? throw new PlacementException(PlacementError::FeatureNotSupported, 'gin() in MySQL is of a described column with an array of whole numbers, or of strings of a known length, Column::array(Column::varchar(20)) (docs/ddl.md).')
            : new IndexText('', $name, '((CAST(' . $this->text->quote($part->name) . " AS $as ARRAY)))");
    }

    protected function ofVector(string $name, string $column): IndexText
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector (docs/search.md).');
    }

    /** Without stop words, which PostgreSQL's 'simple' does not drop: the setting counts when the index is built. */
    protected function ofTexts(string $name, array $columns, string $language): IndexText
    {
        if ($language !== 'simple') {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A full-text index in \'%s\': word forms of a language are PostgreSQL\'s alone (docs/search.md).', $language));
        }

        return new IndexText('FULLTEXT', $name, '(' . $this->text->names($columns) . ')', before: [
            'SET @preparer_stopwords = @@SESSION.innodb_ft_enable_stopword',
            'SET SESSION innodb_ft_enable_stopword = OFF',
        ], after: self::PUTS_BACK);
    }
}
