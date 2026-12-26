<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;

/**
 * ANALYZE: the database looks at the rows anew, to know how many there are and of what values, and chooses indexes by that
 * (docs/explain.md). It does so by itself from time to time; this is for a load of many rows, right after it.
 */
final readonly class AnalyzeTable implements DdlStatement
{
    /** @var non-empty-list<Table> */
    public array $tables;

    /**
     * @param Table|list<Table> $tables
     * @param list<string> $columns of one table, these alone; PostgreSQL's
     */
    public function __construct(Table|array $tables, public array $columns = [])
    {
        $tables = is_array($tables) ? $tables : [$tables];
        $this->tables = $tables === [] ? throw new InvalidArgumentException('No table to analyze.') : $tables;

        if ($columns !== [] && count($tables) > 1) {
            throw new InvalidArgumentException('Columns are of one table: analyze the others by statements of their own.');
        }
    }
}
