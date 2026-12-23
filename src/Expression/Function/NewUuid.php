<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Schema\ColumnType;

/** A new uuid for each row: of random numbers (version 4), or of the time and random numbers (version 7). */
final readonly class NewUuid extends FunctionCall implements Drawn, OfColumn
{
    public bool $byTime;

    public function __construct(bool $byTime)
    {
        parent::__construct();
        $this->byTime = $byTime;
    }

    public function ofColumn(): ColumnType
    {
        return ColumnType::uuid();
    }

    public function sqlType(): SqlType
    {
        return SqlType::String;
    }

    public function identity(): string
    {
        return 'uuid#' . spl_object_id($this);
    }
}
