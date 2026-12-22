<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * A column of $place.
 *
 * @internal
 */
final readonly class Column extends Value
{
    /**
     * @param ColumnType|null $kept a column of a table kept in a form of its own: how it is read
     * @param bool $text an enum that lost its type on the way (MySQL's UNION makes text of it): it no longer sorts by its list
     */
    public function __construct(Expression $of, public Place $place, public string $name, public ?ColumnType $kept = null, public bool $text = false)
    {
        parent::__construct($of);
    }
}
