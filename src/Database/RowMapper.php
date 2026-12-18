<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

/**
 * Turns a typed row into an object of the given class. The core has none:
 * eugeneerg/preparer-assert builds objects with Assert::hydrate(), checking them on the way.
 */
interface RowMapper
{
    /**
     * @template T of object
     * @param array<string, mixed> $row column alias => value, already of its PHP type
     * @param class-string<T> $class
     * @return T
     */
    public function map(array $row, string $class): object;
}
