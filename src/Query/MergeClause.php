<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/** WHEN [NOT] MATCHED [BY SOURCE] [AND $when] THEN … of a MergeQuery. */
final readonly class MergeClause
{
    /**
     * @param array<string, AbstractType>|null $set what is updated or inserted; null — DELETE
     * @param bool $nothing DO NOTHING
     */
    public function __construct(public MergeCase $case, public ?BooleanType $when, public ?array $set, public bool $nothing = false, public ?Overriding $overriding = null)
    {
    }
}
