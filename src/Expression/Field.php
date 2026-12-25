<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;

/** A column of a table, a Values array, a union, or a subquery (what it selects under the name). */
final readonly class Field implements Expression
{
    public function __construct(
        public Source $source,
        public string $name,
        public SqlType $type,
        /** For a union: the 1-based part this value is taken from; null — the whole union. */
        public ?int $part = null,
        /** The type said where the column is read: $table->column('at', Column::point()). */
        private ?ColumnType $named = null,
    ) {
    }

    /** Whether the type is said by hand, not by the table: taken at its word, so checked where a wrong one would be silent. */
    public function isNamed(): bool
    {
        return $this->named !== null;
    }

    /** The column's type in full, where it is known: said at this reading, or by the described table. */
    public function columnType(): ?ColumnType
    {
        return $this->named ?? ($this->source instanceof Table ? ($this->source->getColumns()[$this->name] ?? null)?->type : null);
    }

    /** What a column of a union, of a subquery or of Values is made of: it says what an array, a range or a set there holds. */
    public function madeOf(): ?Expression
    {
        return match (true) {
            $this->source instanceof Union => $this->source->first($this->name),
            $this->source instanceof Rows => ($this->source->getSelect()[$this->name] ?? null)?->expression,
            $this->source instanceof Changed => ($this->source->change->getReturning()[$this->name] ?? null)?->expression,
            $this->source instanceof Values => $this->source->typical($this->name),
            default => null,
        };
    }

    /** The order of a tree, Recursive::depthFirst(), read through queries too. */
    public static function ofOrder(?Expression $value): bool
    {
        return $value instanceof self
            && ($value->source instanceof Recursive ? isset($value->source->getDefinition()->orders[$value->name]) : self::ofOrder($value->madeOf()));
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'field#' . spl_object_id($this->source) . '.' . $this->name . ($this->part === null ? '' : '@' . $this->part);
    }
}
