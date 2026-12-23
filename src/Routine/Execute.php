<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;

/** @internal INSERT, UPDATE or DELETE */
final readonly class Execute implements Step
{
    public function __construct(public InsertQuery|ModifyingQuery $statement)
    {
    }
}
