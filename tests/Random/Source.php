<?php

declare(strict_types=1);

namespace Tests\Random;

/** What stands in FROM, and how its four columns are named outside it. */
final readonly class Source
{
    /** @param bool $isTable a table has one row for an id, an inner query may have many */
    public function __construct(
        public Pair $sql,
        public string $alias,
        public Pair $id,
        public Pair $g,
        public Pair $n,
        public Pair $k,
        public bool $isTable = false,
    ) {
    }
}
