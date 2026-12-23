<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Expression;

/** @internal SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = … */
final readonly class Fail implements Step
{
    public function __construct(public Expression $message)
    {
    }
}
