<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Expression\Function\NewUuid;

/**
 * New uuids of MySQL (docs/functions.md): its UUID() is of version 1, of the time and the server's address,
 * one after another. Versions 4 and 7 are made of RANDOM_BYTES.
 *
 * @internal
 */
final class MySqlUuid
{
    public static function random(): string
    {
        return self::of("HEX(RANDOM_BYTES(6)), '4'");
    }

    /** SYSDATE is the time of the row, NOW that of the statement. */
    public static function byTime(): string
    {
        return self::of("LPAD(HEX(FLOOR(UNIX_TIMESTAMP(SYSDATE(3)) * 1000)), 12, '0'), '7'");
    }

    /** A column's default read back: what is written here, as the database prints it. */
    public static function read(string $sql): ?NewUuid
    {
        return match (self::normal($sql)) {
            self::normal(self::random()) => new NewUuid(false),
            self::normal(self::byTime()) => new NewUuid(true),
            default => null,
        };
    }

    /** @param string $start 12 digits and the version; then the variant, 8 to b, among random ones */
    private static function of(string $start): string
    {
        $digits = "CONCAT($start, SUBSTRING(HEX(RANDOM_BYTES(2)), 2), SUBSTRING('89ab', 1 + (ORD(RANDOM_BYTES(1)) & 3), 1), SUBSTRING(HEX(RANDOM_BYTES(8)), 2))";

        return "LOWER(INSERT(INSERT(INSERT(INSERT($digits, 21, 0, '-'), 17, 0, '-'), 13, 0, '-'), 9, 0, '-'))";
    }

    private static function normal(string $sql): string
    {
        return (string) preg_replace(['/_utf8mb[34](?=\\\\?\')/', '/substring/', '/[\\\\\\s()]+/'], ['', 'substr', ''], strtolower($sql));
    }
}
