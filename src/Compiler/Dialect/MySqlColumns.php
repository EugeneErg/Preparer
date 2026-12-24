<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * A column kept in a form of its own: how queries read it and how it is written.
 *
 * @internal
 */
final class MySqlColumns
{
    public static function readColumn(ColumnType $type, string $sql): string
    {
        return match ($type->kind) {
            TypeKind::Bits => "($sql + 0)", // BIT comes as bytes otherwise
            TypeKind::Inet, TypeKind::Cidr => MySqlInet::read($sql),
            // its bits, as an unsigned number: | 0 — + 0 gives a double, which drops bits of a set of 64 values
            TypeKind::Set => "($sql | 0)",
            TypeKind::Interval => "(CAST(SUBSTRING_INDEX($sql, ' ', 1) AS DECIMAL(65, 0)) * " . MySqlDates::SHIFT
                . " + CAST(ROUND(CAST(SUBSTRING_INDEX($sql, ' ', -1) AS DECIMAL(30, 6)) * 1000000) AS DECIMAL(65, 0)))",
            default => $sql,
        };
    }

    public static function writeColumn(ColumnType $type, string $sql): string
    {
        // MySQL rounds a time into a DATE, 23:59:59.9 up to the next day; the day of it is what PostgreSQL takes
        if ($type->kind === TypeKind::Date && preg_match("/^(\\?|NULL|DEFAULT|'[^']*')$/D", $sql) !== 1) {
            return 'DATE(' . $sql . ')';
        }

        if ($type->kind === TypeKind::Inet || $type->kind === TypeKind::Cidr) {
            return MySqlInet::write($sql, $type->kind === TypeKind::Cidr, MySqlRefusal::fail(...));
        }

        if ($type->kind === TypeKind::Interval) {
            return "CONCAT(" . MySqlDates::intervalMonths($sql) . ", ' ', CAST(" . MySqlDates::intervalTime($sql) . ' / 1000000 AS DECIMAL(30, 6)))';
        }

        if ($type->kind !== TypeKind::Macaddr) {
            return $sql;
        }

        // PostgreSQL takes 08-00-2B-01-02-03, 0800.2b01.0203, 08002b010203…: the hex digits, then 08:00:2b:01:02:03;
        // of 8 bytes, a 6-byte one with ff:fe in its middle (EUI-64), as macaddr8 takes it
        $hex = "LOWER(REGEXP_REPLACE($sql, '[^0-9A-Fa-f]', ''))";

        if ($type->bytes === 8) {
            $hex = "IF(LENGTH($hex) = 12, CONCAT(LEFT($hex, 6), 'fffe', RIGHT($hex, 6)), $hex)";
        }

        return "IF($sql IS NULL, NULL, CONCAT_WS(':', " . implode(', ', array_map(
            static fn (int $i): string => "SUBSTR($hex, $i, 2)",
            $type->bytes === 8 ? [1, 3, 5, 7, 9, 11, 13, 15] : [1, 3, 5, 7, 9, 11],
        )) . '))';
    }
}
