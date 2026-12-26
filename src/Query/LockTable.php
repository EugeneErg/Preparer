<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\TableLock;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;

/**
 * Keeps others from writing into a table till the end of the transaction (docs/locks.md):
 *
 *     $db->transaction(function (Connection $db) use ($orders) {
 *         $db->execute(new LockTable($orders));
 *         …
 *     });
 */
final readonly class LockTable implements Statement
{
    /** @var non-empty-list<Table> locked in this order */
    public array $tables;

    /**
     * @param Table|list<Table> $tables
     * @param bool $noWait fail at once when another has it
     */
    public function __construct(Table|array $tables, public TableLock $mode = TableLock::Exclusive, public bool $noWait = false)
    {
        $tables = is_array($tables) ? $tables : [$tables];
        $this->tables = $tables === [] ? throw new InvalidArgumentException('No table to lock.') : $tables;
    }
}
