<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Enum\Nulls;

/**
 * One key of an ORDER BY, rendered; how its NULLs are put where they are asked for is the database's.
 *
 * @internal
 */
final readonly class SortKey
{
    public function __construct(
        public string $sql,
        public bool $descending = false,
        public Nulls $nulls = Nulls::Last,
        /** false: it is known to have no NULL. */
        public bool $nullable = true,
        /** The number of the same value in the select list, where it cannot be written twice (its constants are parameters). */
        public ?int $position = null,
        /** Its quoted name in the select list, where the query is DISTINCT. */
        public ?string $listed = null,
        /** A computed value the rows are grouped by. */
        public bool $grouped = false,
        /** One of the values of ROLLUP, CUBE, GROUPING SETS: GROUPING() of it can be asked. */
        public bool $inSets = false,
        /** NOT x, x OR y: IS NULL after it would be of its last part. */
        public bool $loose = false,
    ) {
    }

    /** The same key read from elsewhere: a column that holds it. */
    public function readAs(string $sql): self
    {
        return new self($sql, $this->descending, $this->nulls);
    }

    /** The value itself, not its place in the list. */
    public function written(): self
    {
        return new self($this->sql, $this->descending, $this->nulls, $this->nullable, grouped: $this->grouped, inSets: $this->inSets, loose: $this->loose);
    }

    public function __toString(): string
    {
        return (string) ($this->position ?? $this->sql);
    }
}
