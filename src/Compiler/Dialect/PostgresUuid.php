<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Expression\Function\NewUuid;

/**
 * uuidv7() before PostgreSQL 18 (docs/functions.md): a uuid of version 4 whose first 13 digits are the time
 * in milliseconds and the version.
 *
 * @internal
 */
final class PostgresUuid
{
    public static function byTime(string $random): string
    {
        return "CAST(LPAD(TO_HEX(CAST(FLOOR(EXTRACT(EPOCH FROM clock_timestamp()) * 1000) AS bigint)), 12, '0') || '7' || "
            . "SUBSTRING(REPLACE(CAST($random AS text), '-', '') FROM 14) AS uuid)";
    }

    /** A column's default read back: what is written here, as the database prints it. */
    public static function read(string $sql): ?NewUuid
    {
        return preg_match('/^\(*lpad\(to_hex\(\(*floor\(.{0,40}clock_timestamp\(\).{0,60}, 12, \'0\'.{0,20}\|\| \'7\'.{0,60}gen_random_uuid\(\).{0,60}14\)+::uuid\)*$/i', $sql) === 1 ? new NewUuid(true) : null;
    }
}
