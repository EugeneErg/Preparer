<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * Ranges in MySQL (docs/ranges.md): a JSON value of ours, PostgreSQL's meaning — {"lower": 1, "upper": 4,
 * "bounds": "[)"}, "empty" for the empty range, null for no end. Ends as arrays keep them (MySqlArrays::json):
 * numbers, dates and times as text that sorts as they do, moments as seconds since 1970. A range of
 * integers or dates is written as [a, b), as PostgreSQL writes it; the values a derived table takes from
 * outside are subqueries of their own (MySqlArrays).
 *
 * @internal
 */
final class MySqlRanges
{
    /** The type an end is read as to be compared: a moment as its seconds. */
    private static function compared(RangeOf $of): string
    {
        return match ($of->element->kind) {
            TypeKind::Integer => 'SIGNED',
            TypeKind::Decimal => 'DECIMAL(65, 30)',
            TypeKind::Date => 'DATE',
            default => $of->element->timeZone ? 'DECIMAL(17, 6)' : 'DATETIME(6)',
        };
    }

    /** An end of $range, comparable: NULL for no end (and for an empty range). */
    public static function end(string $range, string $which, RangeOf $of): string
    {
        return "JSON_VALUE($range, '\$.$which' RETURNING " . self::compared($of) . ')';
    }

    /** A value of the ends' type, comparable with ends: a moment as its seconds. */
    public static function value(string $value, RangeOf $of): string
    {
        return $of->element->timeZone
            ? MySqlArrays::json($value, $of->elementType(), $of->element)
            : 'CAST(' . $value . ' AS ' . self::compared($of) . ')';
    }

    public static function empty(string $range): string
    {
        return "(JSON_TYPE($range) = 'STRING')";
    }

    public static function endless(string $range, string $which): string
    {
        return "(JSON_TYPE(JSON_EXTRACT($range, '\$.$which')) = 'NULL')";
    }

    public static function in(string $range, bool $lower): string
    {
        return "(JSON_UNQUOTE(JSON_EXTRACT($range, '\$.bounds')) LIKE '" . ($lower ? '[%' : '%]') . "')";
    }

    /** The lower ends of r and s: r's is not after s's — no end first; at one value, an end in it first. */
    public static function lowerNotAfter(string $r, string $s, RangeOf $of): string
    {
        [$x, $y] = [self::end($r, 'lower', $of), self::end($s, 'lower', $of)];

        return '(' . self::endless($r, 'lower') . ' OR NOT ' . self::endless($s, 'lower') . " AND ($x < $y OR $x = $y AND (" . self::in($r, true) . ' OR NOT ' . self::in($s, true) . ')))';
    }

    /** The upper ends of r and s: r's is not before s's — no end last; at one value, an end in it last. */
    public static function upperNotBefore(string $r, string $s, RangeOf $of): string
    {
        [$x, $y] = [self::end($r, 'upper', $of), self::end($s, 'upper', $of)];

        return '(' . self::endless($r, 'upper') . ' OR NOT ' . self::endless($s, 'upper') . " AND ($x > $y OR $x = $y AND (" . self::in($r, false) . ' OR NOT ' . self::in($s, false) . ')))';
    }

    /** r's lower end comes before s's upper end so that a value is in both sides. */
    public static function reaches(string $r, string $s, RangeOf $of): string
    {
        [$x, $y] = [self::end($r, 'lower', $of), self::end($s, 'upper', $of)];

        return '(' . self::endless($r, 'lower') . ' OR ' . self::endless($s, 'upper') . " OR $x < $y OR $x = $y AND " . self::in($r, true) . ' AND ' . self::in($s, false) . ')';
    }

    /**
     * @param list<string> $args
     * @param Closure(string, string): string $fail
     */
    public static function call(Func $fn, string $option, array $args, Closure $fail): string
    {
        [$range, $bounds] = array_pad(explode('|', $option), 2, '[)');
        $of = RangeOf::parse($range);

        if ($of->multi) {
            return MySqlMultiRanges::call($fn, $of, $args, $fail);
        }
        [$a, $b] = array_pad($args, 2, 'NULL');
        $with = static fn (string $expression): string => "(SELECT $expression FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS b) AS rg)";
        [$r, $s] = ['rg.a', 'rg.b'];

        return match ($fn) {
            Func::RangeMake => self::make($a, $b, $bounds, $of, $fail),
            Func::RangeEmpty => "CAST('\"empty\"' AS JSON)",
            Func::RangeIsEmpty => $with("CASE WHEN $r IS NULL THEN NULL ELSE " . self::empty($r) . ' END'),
            Func::RangeLower, Func::RangeUpper => MySqlArrays::read('CAST(' . self::end($a, $fn === Func::RangeLower ? 'lower' : 'upper', $of) . ' AS ' . self::compared($of) . ')', $of->element),
            Func::RangeLowerIn, Func::RangeUpperIn => $with("CASE WHEN $r IS NULL THEN NULL WHEN " . self::empty($r) . ' THEN FALSE ELSE ' . self::in($r, $fn === Func::RangeLowerIn) . ' END'),
            Func::RangeLowerEndless, Func::RangeUpperEndless => $with("CASE WHEN $r IS NULL THEN NULL WHEN " . self::empty($r) . ' THEN FALSE ELSE '
                . self::endless($r, $fn === Func::RangeLowerEndless ? 'lower' : 'upper') . ' END'),
            Func::RangeHas => self::has($a, $b, $of),
            Func::RangeContains => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($s) . ' THEN TRUE WHEN ' . self::empty($r) . ' THEN FALSE ELSE '
                . self::lowerNotAfter($r, $s, $of) . ' AND ' . self::upperNotBefore($r, $s, $of) . ' END'),
            Func::RangeOverlaps => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . ' OR ' . self::empty($s) . ' THEN FALSE ELSE '
                . self::reaches($r, $s, $of) . ' AND ' . self::reaches($s, $r, $of) . ' END'),
            Func::RangeBefore => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . ' OR ' . self::empty($s) . ' THEN FALSE ELSE NOT ' . self::reaches($s, $r, $of) . ' END'),
            Func::RangeAdjacent => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . ' OR ' . self::empty($s) . ' THEN FALSE ELSE '
                . self::meets($r, $s, $of) . ' OR ' . self::meets($s, $r, $of) . ' END'),
            Func::RangeEndsNotAfter => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . ' OR ' . self::empty($s) . ' THEN FALSE ELSE ' . self::upperNotBefore($s, $r, $of) . ' END'),
            Func::RangeStartsNotBefore => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . ' OR ' . self::empty($s) . ' THEN FALSE ELSE ' . self::lowerNotAfter($s, $r, $of) . ' END'),
            Func::RangeUnion => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . " THEN $s WHEN " . self::empty($s) . " THEN $r"
                . ' WHEN NOT (' . self::reaches($r, $s, $of) . ' AND ' . self::reaches($s, $r, $of) . ' OR ' . self::meets($r, $s, $of) . ' OR ' . self::meets($s, $r, $of) . ')'
                . ' THEN ' . $fail("'result of range union would not be contiguous'", 'JSON')
                . ' ELSE ' . self::joined('CASE WHEN ' . self::lowerNotAfter($r, $s, $of) . " THEN $r ELSE $s END", 'CASE WHEN ' . self::upperNotBefore($r, $s, $of) . " THEN $r ELSE $s END") . ' END'),
            Func::RangeIntersect => $with("CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . ' OR ' . self::empty($s) . ' OR NOT (' . self::reaches($r, $s, $of) . ' AND ' . self::reaches($s, $r, $of) . ")"
                . " THEN CAST('\"empty\"' AS JSON) ELSE " . self::joined('CASE WHEN ' . self::lowerNotAfter($r, $s, $of) . " THEN $s ELSE $r END", 'CASE WHEN ' . self::upperNotBefore($r, $s, $of) . " THEN $s ELSE $r END") . ' END'),
            Func::RangeMinus => $with(self::minus($r, $s, $of, $fail)),
            default => throw new \LogicException('Not a range function: ' . $fn->value),
        };
    }

    /** r's upper end is s's lower end, one of them in, the other out: no gap and nothing in common. */
    public static function meets(string $r, string $s, RangeOf $of): string
    {
        return '(NOT ' . self::endless($r, 'upper') . ' AND NOT ' . self::endless($s, 'lower') . ' AND ' . self::end($r, 'upper', $of) . ' = ' . self::end($s, 'lower', $of)
            . ' AND ' . self::in($r, false) . ' <> ' . self::in($s, true) . ')';
    }

    /** A range of $from's lower end and $to's upper end, their bounds kept. */
    public static function joined(string $from, string $to): string
    {
        return "JSON_OBJECT('lower', JSON_EXTRACT($from, '\$.lower'), 'upper', JSON_EXTRACT($to, '\$.upper'),"
            . " 'bounds', CONCAT(LEFT(JSON_UNQUOTE(JSON_EXTRACT($from, '\$.bounds')), 1), RIGHT(JSON_UNQUOTE(JSON_EXTRACT($to, '\$.bounds')), 1)))";
    }

    /**
     * r - s, as PostgreSQL takes it: nothing in common — r; s holds r — empty; s inside r with r's values on
     * both sides — fails; else r up to s's lower end, or from s's upper end on, the bound turned over.
     *
     * @param Closure(string, string): string $fail
     */
    private static function minus(string $r, string $s, RangeOf $of, Closure $fail): string
    {
        $leftOver = self::lowerNotAfter($r, $s, $of) . ' AND NOT ' . self::lowerNotAfter($s, $r, $of);
        $rightOver = self::upperNotBefore($r, $s, $of) . ' AND NOT ' . self::upperNotBefore($s, $r, $of);
        $flip = static fn (string $range, string $which, string $in, string $out): string => "CASE WHEN JSON_UNQUOTE(JSON_EXTRACT($range, '\$.bounds')) LIKE '$which' THEN '$out' ELSE '$in' END";

        return "CASE WHEN $r IS NULL OR $s IS NULL THEN NULL WHEN " . self::empty($r) . ' OR ' . self::empty($s) . ' OR NOT (' . self::reaches($r, $s, $of) . ' AND ' . self::reaches($s, $r, $of) . ")"
            . " THEN $r WHEN ($leftOver) AND ($rightOver) THEN " . $fail("'result of range difference would not be contiguous'", 'JSON')
            . " WHEN $leftOver THEN JSON_OBJECT('lower', JSON_EXTRACT($r, '\$.lower'), 'upper', JSON_EXTRACT($s, '\$.lower'),"
            . " 'bounds', CONCAT(LEFT(JSON_UNQUOTE(JSON_EXTRACT($r, '\$.bounds')), 1), " . $flip($s, '[%', ']', ')') . '))'
            . " WHEN $rightOver THEN JSON_OBJECT('lower', JSON_EXTRACT($s, '\$.upper'), 'upper', JSON_EXTRACT($r, '\$.upper'),"
            . " 'bounds', CONCAT(" . $flip($s, '%]', '[', '(') . ", RIGHT(JSON_UNQUOTE(JSON_EXTRACT($r, '\$.bounds')), 1)))"
            . " ELSE CAST('\"empty\"' AS JSON) END";
    }

    /** An element is in the range: past its lower end (or at it, when it is in), before its upper. */
    public static function has(string $range, string $value, RangeOf $of): string
    {
        $e = 'rg.e';
        [$lo, $hi] = [self::end('rg.a', 'lower', $of), self::end('rg.a', 'upper', $of)];

        return '(SELECT CASE WHEN rg.a IS NULL OR rg.e IS NULL THEN NULL WHEN ' . self::empty('rg.a') . ' THEN FALSE ELSE ('
            . self::endless('rg.a', 'lower') . " OR $lo < $e OR $lo = $e AND " . self::in('rg.a', true) . ') AND ('
            . self::endless('rg.a', 'upper') . " OR $e < $hi OR $e = $hi AND " . self::in('rg.a', false) . ') END'
            . " FROM (SELECT (SELECT $range) AS a, (SELECT " . self::value($value, $of) . ') AS e) AS rg)';
    }

    /**
     * A range of these ends, as PostgreSQL makes it: lower after upper fails; integers and dates as [a, b);
     * nothing in it — "empty"; no end — null, and never in it.
     *
     * @param Closure(string, string): string $fail
     */
    public static function make(string $lower, string $upper, string $bounds, RangeOf $of, Closure $fail): string
    {
        [$l, $u] = ['mk.l', 'mk.u'];
        $lowerIn = $bounds[0] === '[';
        $upperIn = $bounds[1] === ']';
        $next = static fn (string $x): string => $of->element->kind === TypeKind::Date ? "DATE_ADD($x, INTERVAL 1 DAY)" : "$x + 1";

        if ($of->discrete()) {
            [$lo, $hi] = [$lowerIn ? $l : $next($l), $upperIn ? $next($u) : $u];
            [$loMark, $hiMark] = ["'['", "')'"];
            $empty = "$l IS NOT NULL AND $u IS NOT NULL AND $lo >= $hi";
        } else {
            [$lo, $hi] = [$l, $u];
            [$loMark, $hiMark] = [$lowerIn ? "'['" : "'('", $upperIn ? "']'" : "')'"];
            $empty = "$l = $u AND NOT " . ($lowerIn && $upperIn ? 'TRUE' : 'FALSE');
        }

        $write = static fn (string $x): string => MySqlArrays::json($x, $of->elementType(), $of->element);
        $object = "JSON_OBJECT('lower', " . $write($lo) . ", 'upper', " . $write($hi) . ", 'bounds', CONCAT(CASE WHEN $l IS NULL THEN '(' ELSE $loMark END, CASE WHEN $u IS NULL THEN ')' ELSE $hiMark END))";
        $type = self::compared($of) === 'DECIMAL(17, 6)' ? 'DATETIME(6)' : self::compared($of);

        return "(SELECT CASE WHEN $l > $u THEN " . $fail("CONCAT('range lower bound must be less than or equal to range upper bound: ', $l, ' > ', $u)", 'JSON')
            . " WHEN $empty THEN CAST('\"empty\"' AS JSON) ELSE $object END"
            . " FROM (SELECT (SELECT CAST($lower AS $type)) AS l, (SELECT CAST($upper AS $type)) AS u) AS mk)";
    }

    /**
     * What a range sorts by, as PostgreSQL sorts ranges: the empty one first, then by the lower end (none
     * first; at one value, an end in it first), then by the upper (none last; at one value, an end out first).
     */
    public static function sort(string $range, RangeOf $of): string
    {
        $r = 'rs.r';

        return "(SELECT CASE WHEN $r IS NULL THEN NULL WHEN " . self::empty($r) . " THEN CAST('0' AS BINARY) ELSE CAST(CONCAT('1', "
            . self::lowerKey($r, $of) . ', ' . self::upperKey($r, $of) . ') AS BINARY) END'
            . " FROM (SELECT (SELECT $range) AS r) AS rs)";
    }

    /** A value as text that sorts as it does: an integer, a decimal (to 1e35), a date, a time, a moment. */
    private static function key(string $x, RangeOf $of): string
    {
        return match ($of->element->kind) {
            TypeKind::Integer => "LPAD(HEX(CAST($x AS SIGNED) ^ 0x8000000000000000), 16, '0')",
            // of one width, in DECIMAL: a double (1e35) would write 1.5 and 2 in widths of their own
            TypeKind::Decimal => "CONCAT(IF($x < 0, '0', '1'), LPAD(CAST(IF($x < 0, CAST('100000000000000000000000000000000000' AS DECIMAL(65, 30)) + $x, $x) AS DECIMAL(65, 30)), 66, '0'))",
            TypeKind::Date => "DATE_FORMAT($x, '%Y-%m-%d')",
            default => $of->element->timeZone ? "LPAD(CAST($x AS CHAR), 18, '0')" : "DATE_FORMAT($x, '%Y-%m-%d %H:%i:%s.%f')",
        };
    }

    /**
     * The lower end of a range that is not empty as text that sorts: no end first; at one value, an end in it
     * first. It is not after an upper end's key (upperKey) exactly when the two ranges touch: overlap or meet.
     */
    public static function lowerKey(string $r, RangeOf $of): string
    {
        return 'CASE WHEN ' . self::endless($r, 'lower') . " THEN '0' ELSE CONCAT('1', " . self::key(self::end($r, 'lower', $of), $of) . ', CASE WHEN ' . self::in($r, true) . " THEN '0' ELSE '1' END) END";
    }

    /** The upper end of a range that is not empty as text that sorts: no end last; at one value, an end out first. */
    public static function upperKey(string $r, RangeOf $of): string
    {
        return 'CASE WHEN ' . self::endless($r, 'upper') . " THEN '2' ELSE CONCAT('1', " . self::key(self::end($r, 'upper', $of), $of) . ', CASE WHEN ' . self::in($r, false) . " THEN '1' ELSE '0' END) END";
    }
}
