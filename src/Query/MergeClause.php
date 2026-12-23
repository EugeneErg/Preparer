<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/** WHEN [NOT] MATCHED [AND $when] THEN … of a MergeQuery. */
final readonly class MergeClause
{
    /**
     * @param bool $matched of a pair; otherwise of a row of the source without one
     * @param array<string, AbstractType>|null $set what is updated or inserted; null — DELETE
     * @param bool $nothing DO NOTHING
     */
    public function __construct(public bool $matched, public ?BooleanType $when, public ?array $set, public bool $nothing = false)
    {
    }
}
