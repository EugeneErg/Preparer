<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Expression\Param;

use Closure;

/**
 * A SELECT, its parts rendered: what a Writer puts together.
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
     * @param bool $ties with the last of $limit rows, all that are equal to it by $orderBy
     */
    public function __construct(
        public array $list,
        public string $from,
        public string $where,
        public array $groupBy,
        public string $having,
        public array $orderBy,
        public int|Param|null $limit,
        public int|Param $offset,
        public string $lock,
        public bool $distinct,
        public array $distinctOn,
        public array $first,
        public Closure $alias,
        public bool $ties = false,
    ) {
    }

    /**
     * The same rows with another list and order, not counted off.
     *
     * @param list<string>|null $list
     * @param list<SortKey>|null $orderBy
     */
    public function with(?array $list = null, ?array $orderBy = null, int|Param|null $limit = null): self
    {
        return new self(
            $list ?? $this->list,
            $this->from,
            $this->where,
            $this->groupBy,
            $this->having,
            $orderBy ?? $this->orderBy,
            $limit,
            0,
            '',
            $this->distinct,
            $this->distinctOn,
            $this->first,
            $this->alias,
        );
    }
}
