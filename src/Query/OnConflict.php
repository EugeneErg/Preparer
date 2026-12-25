<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/** What an INSERT does with a row that breaks a unique key: nothing, or an update of the existing row. */
final readonly class OnConflict
{
    /**
     * @param list<string|AbstractType> $key what the unique key is of, columns and expressions; [] — any (DO NOTHING only)
     * @param array<string, AbstractType>|null $set null — do nothing
     * @param BooleanType|null $among the condition of the unique index, where it is not of every row
     */
    public function __construct(
        public array $key,
        public ?array $set = null,
        public ?BooleanType $where = null,
        public ?BooleanType $among = null,
    ) {
    }
}
