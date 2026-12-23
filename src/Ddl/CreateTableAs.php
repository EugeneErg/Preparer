<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;

/** CREATE TABLE … AS SELECT: the columns are the query's select list. $withData: false — the columns alone, no rows. */
final readonly class CreateTableAs implements DdlStatement
{
    public function __construct(
        public Table $table,
        public SelectQuery $query,
        public bool $ifNotExists = false,
        public bool $withData = true,
    ) {
    }
}
