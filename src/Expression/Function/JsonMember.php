<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * A JSON value read as one of $as: what a member described in Column::json([…]) is. SQL NULL and JSON null are NULL, a value
 * of another kind fails, as an element of ->asArray() does.
 */
final readonly class JsonMember extends FunctionCall implements OfColumn
{
    public function __construct(public ColumnType $as, public Expression $json)
    {
        parent::__construct($json);
    }

    public function sqlType(): SqlType
    {
        return $this->as->sqlType();
    }

    public function ofColumn(): ColumnType
    {
        return $this->as;
    }

    public function identity(): string
    {
        return 'jsonmember#' . $this->as->sqlType()->value . ':' . $this->as->kind->name . ':' . $this->as->precision . ',' . $this->as->scale . ',' . $this->as->fraction . ($this->as->timeZone ? 'tz' : '')
            . '(' . $this->arguments->identity() . ')';
    }
}
