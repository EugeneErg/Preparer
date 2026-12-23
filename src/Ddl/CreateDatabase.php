<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

/** CREATE DATABASE. In MySQL a database and a schema are one thing; PostgreSQL makes no database in a transaction. */
final readonly class CreateDatabase implements DdlStatement
{
    public function __construct(public string $name)
    {
    }
}
