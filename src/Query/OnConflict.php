<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/** What an INSERT does with a row that breaks a unique key: nothing, or an update of the existing row. */
final readonly class OnConflict
{
    /**
     * @param list<string> $columns the key; [] — any unique key (DO NOTHING only)
     * @param array<string, AbstractType>|null $set null — do nothing
     */
    public function __construct(
        public array $columns,
        public ?array $set = null,
        public ?BooleanType $where = null,
    ) {
    }
}
