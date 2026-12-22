<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Query\Window;

/**
 * name(arguments) OVER (window): a value per row of the window's query, computed over the rows around
 * it (docs/queries.md, §3). Integer arguments (offsets, bucket counts) are written into the text.
 */
final readonly class WindowFunction implements Expression
{
    /**
     * @param list<Expression> $arguments
     * @param list<int> $numbers
     */
    public function __construct(
        public string $name,
        public Window $window,
        public SqlType $type,
        public array $arguments = [],
        public array $numbers = [],
        /** LAG / LEAD: the value where there is no such row. */
        public ?Expression $default = null,
        /** COUNT, SUM, AVG, MIN, MAX: only of the rows of the frame where it holds. */
        public ?Expression $filter = null,
        /** LAG, LEAD, FIRST_VALUE, LAST_VALUE, NTH_VALUE: as if the rows without the value were not there. */
        public bool $ignoreNulls = false,
    ) {
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'window#' . $this->name . '('
            . implode(', ', array_map(static fn (Expression $e): string => (string) $e->identity(), $this->arguments))
            . ($this->numbers === [] ? '' : '; ' . implode(', ', $this->numbers))
            . ($this->default === null ? '' : '; ' . $this->default->identity())
            . ')' . ($this->ignoreNulls ? ' ignore nulls' : '') . ($this->filter === null ? '' : ' filter ' . $this->filter->identity()) . ' over ' . $this->window->identity();
    }
}
