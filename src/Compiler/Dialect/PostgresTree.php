<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * CYCLE and SEARCH of a recursive query as PostgreSQL itself makes them from version 14, written out: for older
 * versions, and for several orders of one tree.
 *
 * @internal
 */
final class PostgresTree
{
    /** @param list<string> $keys */
    public static function row(array $keys): string
    {
        return 'ROW(' . implode(', ', $keys) . ')';
    }

    /** The rows passed on the way here, or the keys of an order: at the start and further. */
    public static function path(string $row, ?string $before): string
    {
        return $before === null ? "ARRAY[$row]" : "$before || $row";
    }

    public static function passed(string $row, string $path): string
    {
        return "$row = ANY($path)";
    }

    /** @param list<string> $keys */
    public static function level(string $level, array $keys): string
    {
        return self::row([$level, ...$keys]);
    }
}
