<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\Covariance;

/**
 * CORR and COVAR, which MySQL has not. Whole and decimal numbers — by their sums, which are exact there; others — by the
 * variances of the sum and of the difference, which MySQL counts without losing digits.
 *
 * @internal
 */
final class MySqlCovariance
{
    public static function of(Covariance $of, string $x, string $y, ?string $filter): string
    {
        $with = $filter === null ? '' : " AND ($filter)";
        [$x, $y] = ["CASE WHEN ($y) IS NOT NULL$with THEN $x END", "CASE WHEN ($x) IS NOT NULL$with THEN $y END"];
        $n = "COUNT($x)";
        $exact = [SqlType::Integer, SqlType::Numeric];

        if (in_array($of->value?->sqlType(), $exact, true) && in_array($of->other->sqlType(), $exact, true)) {
            // × 1.0: a product of BIGINTs is a BIGINT, and it may not fit
            $spread = static fn (string $a, string $b): string => "($n * SUM(($a) * 1.0 * ($b)) - SUM($a) * SUM($b) + 0e0)";
            $together = $spread($x, $y);

            return match ($of->function) {
                Covariance::CORR => self::within("$together / SQRT(NULLIF({$spread($x,$x)}, 0) * NULLIF({$spread($y,$y)}, 0))"),
                Covariance::SAMPLE => "($together / $n / NULLIF($n - 1, 0))",
                default => "($together / $n / $n)",
            };
        }

        $together = "((VAR_POP(($x) + ($y)) - VAR_POP(($x) - ($y))) / 4)";

        return match ($of->function) {
            Covariance::CORR => self::within("$together / NULLIF(STDDEV_POP($x), 0) / NULLIF(STDDEV_POP($y), 0)"),
            Covariance::SAMPLE => "($together * $n / NULLIF($n - 1, 0))",
            default => $together,
        };
    }

    /** The last digits of a double do not pass 1. */
    private static function within(string $sql): string
    {
        return "GREATEST(LEAST($sql, 1e0), -1e0)";
    }
}
