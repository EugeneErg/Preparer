<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Enum\OnCommit;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;

/** CREATE TABLE … AS SELECT: the columns are the query's select list. $withData: false — the columns alone, no rows. */
final readonly class CreateTableAs implements DdlStatement
{
    public function __construct(
        public Table $table,
        public SelectQuery $query,
        public bool $ifNotExists = false,
        public bool $withData = true,
        public bool $temporary = false,
        public ?OnCommit $onCommit = null,
    ) {
        $query->flat('CREATE TABLE … AS');

        if ($onCommit !== null && !$temporary) {
            throw new InvalidArgumentException('ON COMMIT is of a temporary table: temporary: true.');
        }
    }
}
