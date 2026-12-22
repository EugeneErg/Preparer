<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;

/** A column of a table, a Values array or a union. */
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

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'field#' . spl_object_id($this->source) . '.' . $this->name . ($this->part === null ? '' : '@' . $this->part);
    }
}
