<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * CREATE [UNIQUE] INDEX on columns or expressions of the table: [$users->email], [$users->email->lower()];
 * an Order for a descending part: new Order($users->created->expression, true).
 * $where makes it partial (PostgreSQL; MySQL has none — E15). $ifNotExists is PostgreSQL only.
 * $fulltext: for full-text search of one text column (docs/search.md) — PostgreSQL GIN on
 * to_tsvector('simple', column), MySQL FULLTEXT built without stop words.
 */
final readonly class CreateIndex implements DdlStatement
{
    /** @param non-empty-list<AbstractType|Order> $parts */
    public function __construct(
        public string $name,
        public Table $table,
        public array $parts,
        public bool $unique = false,
        public bool $ifNotExists = false,
        public ?BooleanType $where = null,
        public bool $fulltext = false,
    ) {
    }
}
