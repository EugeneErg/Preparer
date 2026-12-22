<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Source\Source;

/**
 * The one column USING makes of the columns of both sides: what its name alone means.
 *
 * @internal
 */
final readonly class CommonColumn
{
    /** @param list<Source> $of whose column it stands for */
    public function __construct(public string $name, public Expression $value, public array $of)
    {
    }
}
