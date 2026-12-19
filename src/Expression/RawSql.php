<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;

/**
 * SQL of one database, kept as that database wrote it: a CHECK or DEFAULT read back that the string
 * syntax does not take. Written as it is for the same database; refused (E15) for another.
 */
final readonly class RawSql implements Expression
{
    public function __construct(public string $sql, public string $family, public SqlType $type = SqlType::Unknown)
    {
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'raw#' . $this->family . ':' . $this->sql;
    }
}
