<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\PostgresFigures;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSearch;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/** @internal */
final class PostgresIndexesDdl extends IndexesDdl
{
    public function statement(IndexText $index, string $table, bool $ifNotExists, bool $concurrently): string
    {
        return 'CREATE ' . $index->kind() . 'INDEX ' . ($concurrently ? 'CONCURRENTLY ' : '') . ($ifNotExists ? 'IF NOT EXISTS ' : '')
            . $this->text->quote($index->name) . ' ON ' . $table . ' ' . $index->of;
    }

    public function rename(string $from, string $to, ?string $schema): string
    {
        return 'ALTER INDEX ' . ($schema === null ? '' : $this->text->quote($schema) . '.') . $from . ' RENAME TO ' . $to;
    }

    public function drop(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        return 'DROP INDEX ' . ($ifExists ? 'IF EXISTS ' : '') . ($schema === null ? '' : $this->text->quote($schema) . '.') . $this->text->quote($index);
    }

    /** Of what the functions use (docs/geometry.md): on the Earth the column's geography, a solid polygon's figure. */
    protected function ofFigures(string $name, string $column, bool $nullable, ColumnType $type): IndexText
    {
        $of = $this->text->quote($column);
        $of = match (true) {
            $type->kind === TypeKind::Line => throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL has no index of endless lines (docs/geometry.md).'),
            $type->kind === TypeKind::Circle => $of,
            $type->sqlType()->isPlaneFigure() => '(' . PostgresFigures::figure($of, $type->sqlType()) . ')',
            $type->srid === 4326 => "(CAST($of AS geography))",
            default => $of,
        };

        return new IndexText('', $name, "USING gist ($of)");
    }

    protected function ofVector(string $name, string $column): IndexText
    {
        return new IndexText('', $name, 'USING gin (' . $this->text->quote($column) . ')');
    }

    protected function ofTexts(string $name, array $columns, string $language): IndexText
    {
        $vector = PostgresSearch::tsVector(array_map(fn (string $column): string => $this->text->quote($column), $columns), $language);

        return new IndexText('', $name, 'USING gin (' . $vector . ')');
    }
}
