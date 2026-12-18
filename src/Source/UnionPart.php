<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Syntax\Embeddable;

/** Access to the columns of one part of a union. Not a source by itself. */
final readonly class UnionPart
{
    use HasFields;
    use Embeddable;

    public function __construct(public Union $union, public int $number)
    {
    }

    protected function field(string $name, SqlType $type): Field
    {
        return new Field($this->union, $name, $type, $this->number);
    }
}
