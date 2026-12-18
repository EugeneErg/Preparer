<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use InvalidArgumentException;

/**
 * Values written into SQL text (DDL only). Numbers as numbers, booleans as TRUE/FALSE,
 * strings by the dialect's quoting; a NUL byte is refused, no quoting can carry it.
 *
 * @internal
 */
final class Literals
{
    /** @param callable(string): string $quote */
    public static function write(int|float|string|bool|null $value, callable $quote): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value)
                ? var_export($value, true) // the shortest form that reads back as the same float
                : throw new InvalidArgumentException('NaN and infinity cannot be written as SQL literals.'),
            str_contains($value, "\0") => throw new InvalidArgumentException('A string with a NUL byte cannot be written as an SQL literal.'),
            default => $quote($value),
        };
    }
}
