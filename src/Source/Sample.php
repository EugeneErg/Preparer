<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Expression\Param;

/**
 * TABLESAMPLE: about so many percent of the rows of a table, by chance (Table::sample()).
 *
 * @internal
 */
final readonly class Sample
{
    /** @param bool $pages whole pages of the table are taken, SYSTEM of the standard; else each row by itself, BERNOULLI */
    public function __construct(public int|float|Param $percent, public int|Param|null $seed, public bool $pages)
    {
        if (!$percent instanceof Param && !($percent >= 0 && $percent <= 100)) {
            throw new \InvalidArgumentException(sprintf('A sample is of 0 to 100 percent of the rows, not %s.', $percent));
        }
    }
}
