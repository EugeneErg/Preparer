<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * An array type written as the standard writes it — varchar(20) ARRAY[5] ARRAY — and read back: what a
 * column of ours keeps in its CHECK, so that it is read as it was made (docs/arrays.md).
 *
 * @internal
 */
final class ArraySpelling
{
    public static function of(ColumnType $type): string
    {
        if ($type->kind === TypeKind::Array) {
            return self::of($type->element ?? throw new \LogicException('An array without elements.'))
                . ' ARRAY' . ($type->length === null ? '' : '[' . $type->length . ']');
        }

        return match ($type->kind) {
            TypeKind::Integer => [2 => 'smallint', 4 => 'integer', 8 => 'bigint'][(int) $type->bytes],
            TypeKind::Decimal => sprintf('decimal(%d,%d)', $type->precision, $type->scale),
            TypeKind::Float => $type->bytes === 4 ? 'real' : 'double',
            TypeKind::Boolean => 'boolean',
            TypeKind::Date => 'date',
            TypeKind::DateTime => sprintf('timestamp(%d)', $type->fraction) . ($type->timeZone ? ' with time zone' : ''),
            TypeKind::Uuid => 'uuid',
            TypeKind::Time => sprintf('time(%d)', $type->fraction),
            TypeKind::Months => 'interval year to month',
            TypeKind::Duration => 'interval day to second',
            TypeKind::Interval => 'interval',
            // the values URL-encoded: no quote and no comma of theirs in it, as the spelling is kept in a CHECK's text
            TypeKind::Enum => 'enum(' . implode(',', array_map(static fn (string $v): string => rawurlencode($v), $type->values)) . ')',
            default => $type->length === null ? 'text' : sprintf('varchar(%d)', $type->length),
        };
    }

    public static function parse(string $spelling): ?ColumnType
    {
        if (preg_match('/^(.*) ARRAY(?:\[(\d+)\])?$/', trim($spelling), $m) === 1) {
            $element = self::parse($m[1]);

            return $element === null ? null : ColumnType::array($element, ($m[2] ?? '') === '' ? null : (int) $m[2]);
        }

        if (preg_match('/^enum\(([^()\s]+)\)$/', $spelling, $m) === 1) {
            return ColumnType::enum(array_map(static fn (string $v): string => rawurldecode($v), explode(',', $m[1])));
        }

        return match (true) {
            $spelling === 'smallint' => ColumnType::smallInt(),
            $spelling === 'integer' => ColumnType::integer(),
            $spelling === 'bigint' => ColumnType::bigInt(),
            $spelling === 'real' => ColumnType::real(),
            $spelling === 'double' => ColumnType::double(),
            $spelling === 'boolean' => ColumnType::boolean(),
            $spelling === 'text' => ColumnType::text(),
            $spelling === 'date' => ColumnType::date(),
            $spelling === 'uuid' => ColumnType::uuid(),
            $spelling === 'interval year to month' => ColumnType::months(),
            $spelling === 'interval day to second' => ColumnType::duration(),
            $spelling === 'interval' => ColumnType::interval(),
            preg_match('/^time\((\d)\)$/', $spelling, $f) === 1 => ColumnType::time((int) $f[1]),
            preg_match('/^timestamp\((\d)\)( with time zone)?$/', $spelling, $f) === 1 => ColumnType::dateTime(($f[2] ?? '') !== '', (int) $f[1]),
            preg_match('/^decimal\((\d+),(\d+)\)$/', $spelling, $d) === 1 => ColumnType::decimal((int) $d[1], (int) $d[2]),
            preg_match('/^varchar\((\d+)\)$/', $spelling, $v) === 1 => ColumnType::varchar((int) $v[1]),
            default => null,
        };
    }
}
