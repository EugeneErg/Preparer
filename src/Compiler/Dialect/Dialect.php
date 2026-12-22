<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Compiler\Ddl\DdlWriter;
use EugeneErg\Preparer\Compiler\Writing\QueryWriter;

/**
 * A database: which one it is, how it quotes, and who writes for it — its queries (writer()) and its tables (ddl()). What it
 * says otherwise is inside them: nobody asks it here.
 */
interface Dialect extends SchemaReading
{
    /** 'postgres' or 'mysql': for statements whose whole shape differs (users and rights). */
    public function family(): string;

    public function atLeast(string $version): bool;

    public function quote(string $identifier): string;

    /** A value written into the text: DDL takes no parameters. Strings quoted and escaped for this dialect. */
    public function literal(int|float|string|bool|null $value): string;

    /** Who writes queries for this database; $inline: values in the text instead of parameters (DDL, views). */
    public function writer(bool $inline = false): QueryWriter;

    /** Who makes tables of this database. */
    public function ddl(): DdlWriter;
}
