<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\Covariance;

/**
 * CORR, COVAR and REGR, which MySQL has not. Whole and decimal numbers — by their sums, which are exact there; others — by the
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

        if ($of->function === 'REGR_COUNT') {
            return $n;
        }

        if (in_array($of->function, Covariance::REGRESSION, true)) {
            // of REGR the first value is y; each sum of squares is n times what is asked, which goes away in a quotient
            $isExact = in_array($of->value?->sqlType(), $exact, true) && in_array($of->other->sqlType(), $exact, true);
            $squares = $isExact
                ? static fn (string $a, string $b): string => "($n * SUM(($a) * 1.0 * ($b)) - SUM($a) * SUM($b) + 0e0)"
                : static fn (string $a, string $b): string => $a === $b ? "(VAR_POP($a) * $n * $n)" : "((VAR_POP(($a) + ($b)) - VAR_POP(($a) - ($b))) / 4 * $n * $n)";
            [$xx, $yy, $xy] = [$squares($y, $y), $squares($x, $x), $squares($x, $y)];
            $average = static fn (string $a): string => "((SUM($a) + 0e0) / NULLIF($n, 0))";

            return match ($of->function) {
                'REGR_SLOPE' => "($xy / NULLIF($xx, 0))",
                'REGR_INTERCEPT' => "({$average($x)} - $xy / NULLIF($xx, 0) * {$average($y)})",
                // on a level line every point is
                'REGR_R2' => "CASE WHEN $xx = 0 THEN NULL WHEN $yy = 0 THEN 1e0 ELSE LEAST($xy / $xx * ($xy / $yy), 1e0) END",
                'REGR_AVGX' => $average($y),
                'REGR_AVGY' => $average($x),
                'REGR_SXX' => "($xx / NULLIF($n, 0))",
                'REGR_SYY' => "($yy / NULLIF($n, 0))",
                default => "($xy / NULLIF($n, 0))",
            };
        }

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
