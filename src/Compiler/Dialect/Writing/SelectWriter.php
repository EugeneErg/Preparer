<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

use Closure;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;

/**
 * How a dialect writes SELECT. The compiler says what is to be written; what the database lacks is written otherwise
 * here, by the dialect that lacks it, or refused with a PlacementException.
 *
 * @internal
 */
interface SelectWriter
{
    public function select(SelectParts $parts): string;

    /** INNER JOIN, LEFT JOIN LATERAL…; CROSS JOIN when there is no condition. */
    public function join(JoinType $type, bool $lateral, bool $conditioned): string;

    /**
     * ROLLUP, CUBE, GROUPING SETS as an item of GROUP BY, after $keys.
     *
     * @param list<list<string>> $sets
     * @param list<string> $keys
     */
    public function grouping(string $mode, array $sets, array $keys): string;

    /** Whether grouping() writes it; the compiler repeats the rows for each set otherwise. */
    public function writesGrouping(string $mode, bool $withKeys): bool;

    /** @param list<string> $of quoted aliases */
    public function lock(LockMode $mode, LockWait $wait, array $of): string;

    /**
     * INTERSECT, EXCEPT of queries with the same columns.
     *
     * @param list<string> $queries two or more
     * @param list<string> $columns quoted
     * @param Closure(): string $alias a new table alias, unquoted
     */
    public function compared(SetOperator $operator, bool $distinct, array $queries, array $columns, Closure $alias): string;

    /** A WITH entry read twice gives the same rows, though the query would not; refused where that is not known. */
    public function checkWithOnce(): void;
}
