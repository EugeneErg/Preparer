<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\Sequence;

/** NEXT VALUE FOR a sequence (docs/sequences.md). */
final readonly class NextValue extends FunctionCall implements Drawn
{
    public Sequence $sequence;

    public function __construct(Sequence $sequence)
    {
        parent::__construct();
        $this->sequence = $sequence;
    }

    public function sqlType(): SqlType
    {
        return SqlType::Integer;
    }

    public function identity(): string
    {
        return 'next#' . spl_object_id($this);
    }
}
