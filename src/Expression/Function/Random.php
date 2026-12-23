<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/**
 * A random number from 0 to 1, new for each row. Every call of Sql::random() is a value of its own:
 * two of them in one query are two different numbers.
 */
final readonly class Random extends FunctionCall implements Drawn
{
    public function sqlType(): SqlType
    {
        return SqlType::Float;
    }

    public function identity(): string
    {
        return 'random#' . spl_object_id($this);
    }
}
