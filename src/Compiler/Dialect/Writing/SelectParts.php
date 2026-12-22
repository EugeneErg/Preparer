<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

use Closure;

/**
 * A SELECT, its parts rendered: what a SelectWriter puts together.
 *
 * @internal
 */
final readonly class SelectParts
{
    /**
     * @param list<string> $list "value AS name"; a value alone in EXISTS and in a scalar subquery
     * @param string $from " FROM …" with its joins, or ""
     * @param string $where the condition, or ""
     * @param string $having the condition, or ""
     * @param list<string> $groupBy
     * @param list<SortKey> $orderBy
     * @param list<SortKey> $distinctOn one row of each of these values, the first by $first
     * @param list<SortKey> $first the order inside each
     * @param Closure(): string $alias a new table alias, unquoted
     */
    public function __construct(
        public array $list,
        public string $from,
        public string $where,
        public array $groupBy,
        public string $having,
        public array $orderBy,
        public ?int $limit,
        public int $offset,
        public string $lock,
        public bool $distinct,
        public array $distinctOn,
        public array $first,
        public Closure $alias,
    ) {
    }
}
