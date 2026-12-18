<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Source\Source;

/** A column of a table, a Values array or a union. */
final readonly class Field implements Expression
{
    public function __construct(
        public Source $source,
        public string $name,
        public SqlType $type,
        /** For a union: the 1-based part this value is taken from; null — the whole union. */
        public ?int $part = null,
    ) {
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
