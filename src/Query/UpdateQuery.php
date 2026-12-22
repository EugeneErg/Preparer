<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Type\AbstractType;

final class UpdateQuery extends ModifyingQuery
{
    /** @var array<string, AbstractType> */
    private array $set = [];

    /** @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values column => value */
    public function set(array $values): self
    {
        foreach ($values as $column => $value) {
            $this->set[(string) $column] = $value instanceof AbstractType ? $value : AbstractType::ofValue($value);
        }

        return $this;
    }

    /** @return array<string, AbstractType> */
    public function getSet(): array
    {
        return $this->set;
    }
}
