<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Query\Span;

/**
 * GENERATE_SERIES, which MySQL has not: the elements of a JSON array as long as the series, numbered by JSON_TABLE. A
 * WITH RECURSIVE would stop at cte_max_recursion_depth.
 *
 * @internal
 */
final class MySqlSeries
{
    /** @param bool $beside the ends read the sources before it */
    public static function of(string $from, string $to, int|Span $step, bool $days, bool $beside, string $alias, string $name): string
    {
        $n = 'CAST(k.i AS SIGNED) - 1';
        $where = '';

        if (!$step instanceof Span) {
            $type = $end = 'SIGNED';
            [$forward, $size] = [$step > 0, abs($step)];
            $far = '(w.b - w.a)';
            $value = "c.a + ($n) * $step";
        } else {
            $type = $days ? 'DATE' : 'DATETIME(6)';
            $end = 'DATETIME(6)';
            $forward = $step->sign() > 0;
            [$size, $unit] = $step->months === 0 ? $step->time() : [abs($step->months), 'MONTH'];
            $amount = "(($n) * " . ($forward ? $size : -$size) . ')';

            if ($step->months === 0) {
                $far = 'TIMESTAMPDIFF(MICROSECOND, w.a, w.b)';
                $size = abs($step->microseconds);
                $value = "c.a + INTERVAL $amount $unit";
            } else {
                $far = '((YEAR(w.b) * 12 + MONTH(w.b)) - (YEAR(w.a) * 12 + MONTH(w.a)))';
                $value = MySqlDates::addInterval('c.a', $amount, 'month');
                // the last month may not be there whole
                $where = " WHERE (c.a + INTERVAL $amount MONTH) " . ($forward ? '<=' : '>=') . ' c.b';
            }

            $value = $days ? "CAST($value AS DATE)" : $value;
        }

        $count = 'CASE WHEN ' . $far . ($forward ? ' >= 0' : ' <= 0') . " THEN ABS($far) DIV $size + 1 END";
        // an array that does not fit would be NULL, a series without rows: said, not given
        $array = "CASE WHEN c.n * 2 + 1 < @@max_allowed_packet THEN CONCAT('[0', REPEAT(',0', c.n - 1), ']')"
            . " WHEN c.n > 0 THEN CONVERT(UUID_TO_BIN(CONCAT('series: ', c.n, ' rows do not fit max_allowed_packet')) USING utf8mb4) END";

        return ($beside ? 'LATERAL ' : '') . "(SELECT $value AS $name FROM (SELECT w.a, w.b, $count AS n FROM (SELECT CAST($from AS $type) AS a, CAST($to AS $end) AS b) AS w) AS c"
            . " JOIN JSON_TABLE($array, '$[*]' COLUMNS (i FOR ORDINALITY)) AS k$where) AS $alias";
    }
}
