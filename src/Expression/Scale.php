<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Aggregate\Sum;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\Times;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * How many digits after the point a decimal has. One value of several is given as it is, 0 and 3.50: by PostgreSQL always, by
 * MySQL in CASE but not in COALESCE. A constant among them is written with the digits of the others.
 *
 * @internal
 */
final class Scale
{
    /** @return list<int>|null the arguments one of which is the value; null — not such a function */
    public static function chosen(FunctionCall $call): ?array
    {
        $count = count($call->arguments->toArray());

        return match (true) {
            $call instanceof Coalesce, $call instanceof Call && in_array($call->fn, [Func::Greatest, Func::Least], true) => range(0, $count - 1),
            $call instanceof CaseWhen => array_values(array_filter(range(0, $count - 1), static fn (int $i): bool => $i % 2 === 1 || $i === $count - 1)),
            default => null,
        };
    }

    /** The number with zeros up to as many digits as the others have; never fewer digits than it has. */
    public static function filled(Expression $value, FunctionCall $of): Expression
    {
        if (!$value instanceof Literal || $value->secret || !in_array($value->type, [SqlType::Integer, SqlType::Numeric], true)
            || preg_match('/^-?\d+(?:\.(\d+))?$/D', $text = (string) $value->value, $m) !== 1) {
            return $value;
        }

        $missing = (self::of($of) ?? 0) - strlen($m[1] ?? '');

        return $missing > 0 ? new Literal($text . (isset($m[1]) ? '' : '.') . str_repeat('0', $missing), SqlType::Numeric) : $value;
    }

    /** Null — not known, or no decimal. */
    private static function of(Expression $value): ?int
    {
        $arguments = $value instanceof FunctionCall ? $value->arguments->toArray() : [];

        return match (true) {
            $value instanceof Literal => preg_match('/^-?\d+(?:\.(\d+))?$/D', is_bool($value->value) ? '' : (string) $value->value, $m) === 1 ? strlen($m[1] ?? '') : null,
            $value instanceof Field => self::ofType($value->columnType()),
            $value instanceof OfColumn => self::ofType($value->ofColumn()),
            $value instanceof Sum, $value instanceof Min, $value instanceof Max, $value instanceof Aggregate\AnyValue => $value->value === null ? null : self::of($value->value),
            $value instanceof Plus, $value instanceof Minus => self::most($arguments),
            $value instanceof Times => ($each = array_map(self::of(...), $arguments)) === array_filter($each, is_int(...)) ? array_sum($each) : null,
            $value instanceof FunctionCall && ($chosen = self::chosen($value)) !== null => self::most(array_map(static fn (int $i): Expression => $arguments[$i], $chosen)),
            default => null,
        };
    }

    /** @param list<Expression> $values */
    private static function most(array $values): ?int
    {
        $most = null;

        foreach ($values as $value) {
            if ($value instanceof Literal && $value->value === null) {
                continue;
            }

            $digits = self::of($value);

            if ($digits === null) {
                return null;
            }

            $most = max($most ?? 0, $digits);
        }

        return $most;
    }

    private static function ofType(?ColumnType $type): ?int
    {
        return match (true) {
            $type?->kind === TypeKind::Integer => 0,
            $type?->kind === TypeKind::Decimal && !$type->unscaled() => $type->scale,
            default => null,
        };
    }
}
