<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * Which database it is and how it writes a name and a value: what all its writers share.
 *
 * @internal
 */
interface Spelling
{
    /** 'postgres' or 'mysql': whose SQL a RawSql is. */
    public function family(): string;

    public function atLeast(string $version): bool;

    public function quote(string $identifier): string;

    /** A value written into the text: DDL takes no parameters. Strings quoted and escaped. */
    public function literal(int|float|string|bool|null $value): string;
}
