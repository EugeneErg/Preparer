<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Query\Statement;

/**
 * A statement about the schema. Compiled with values written into the text (quoted by the dialect):
 * the databases take no parameters in DDL. So a :name left open is refused here (E16).
 */
interface DdlStatement extends Statement
{
}
