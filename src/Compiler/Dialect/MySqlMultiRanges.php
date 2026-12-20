<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\RangeOf;

/**
 * Multiranges in MySQL (docs/ranges.md): a JSON array of the ranges of MySqlRanges, as PostgreSQL keeps a
 * multirange — in order, apart (those that overlap or meet joined), none empty; {} is []. Every multirange
 * made is put in that form by merge(); the rest reads it, range by range, through JSON_TABLE.
 *
 * @internal
 */
final class MySqlMultiRanges
{
    /**
     * @param list<string> $args
     * @param Closure(string, string): string $fail
     */
    public static function call(Func $fn, RangeOf $of, array $args, Closure $fail): string
    {
        [$a, $b] = array_pad($args, 2, 'NULL');
        $range = $of->multi(false);
        // both values through a derived table: an outer value read twice is a subquery of its own (MySqlArrays)
        $with = static fn (string $expression): string => "(SELECT CASE WHEN mm.a IS NULL OR mm.b IS NULL THEN NULL ELSE $expression END"
            . " FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS b) AS mm)";

        return match ($fn) {
            Func::MultiMake => self::merge($args === [] ? 'JSON_ARRAY()' : 'JSON_ARRAY(' . implode(', ', $args) . ')', $range),
            Func::RangeEmpty => 'JSON_ARRAY()',
            Func::RangeIsEmpty => "(JSON_LENGTH($a) = 0)",
            Func::RangeLower => MySqlRanges::call(Func::RangeLower, $range->option(), ["JSON_EXTRACT($a, '\$[0]')"], $fail),
            Func::RangeUpper => MySqlRanges::call(Func::RangeUpper, $range->option(), ["JSON_EXTRACT($a, '\$[last]')"], $fail),
            Func::RangeHas => '(SELECT CASE WHEN mm.a IS NULL OR mm.e IS NULL THEN NULL ELSE EXISTS(SELECT 1 FROM ' . self::pieces('mm.a', 'p')
                . ' WHERE ' . MySqlRanges::has('p.r', 'mm.e', $range) . ") END FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS e) AS mm)",
            // every range of b in a range of a
            Func::RangeContains => $with('NOT EXISTS(SELECT 1 FROM ' . self::pieces('mm.b', 'q') . ' WHERE NOT EXISTS(SELECT 1 FROM ' . self::pieces('mm.a', 'p')
                . ' WHERE ' . MySqlRanges::lowerNotAfter('p.r', 'q.r', $range) . ' AND ' . MySqlRanges::upperNotBefore('p.r', 'q.r', $range) . '))'),
            Func::RangeOverlaps => $with('EXISTS(SELECT 1 FROM ' . self::pieces('mm.a', 'p') . ', ' . self::pieces('mm.b', 'q')
                . ' WHERE ' . MySqlRanges::reaches('p.r', 'q.r', $range) . ' AND ' . MySqlRanges::reaches('q.r', 'p.r', $range) . ')'),
            // by their first and last ranges, as PostgreSQL compares them; {} is before, after, next to nothing
            Func::RangeBefore => $with('JSON_LENGTH(mm.a) > 0 AND JSON_LENGTH(mm.b) > 0 AND ' . self::ranges(Func::RangeBefore, $range, self::last('mm.a'), self::first('mm.b'), $fail)),
            Func::RangeEndsNotAfter => $with('JSON_LENGTH(mm.a) > 0 AND JSON_LENGTH(mm.b) > 0 AND ' . self::ranges(Func::RangeEndsNotAfter, $range, self::last('mm.a'), self::last('mm.b'), $fail)),
            Func::RangeStartsNotBefore => $with('JSON_LENGTH(mm.a) > 0 AND JSON_LENGTH(mm.b) > 0 AND ' . self::ranges(Func::RangeStartsNotBefore, $range, self::first('mm.a'), self::first('mm.b'), $fail)),
            Func::RangeAdjacent => $with('JSON_LENGTH(mm.a) > 0 AND JSON_LENGTH(mm.b) > 0 AND (' . self::ranges(Func::RangeAdjacent, $range, self::last('mm.a'), self::first('mm.b'), $fail)
                . ' OR ' . self::ranges(Func::RangeAdjacent, $range, self::last('mm.b'), self::first('mm.a'), $fail) . ')'),
            // from the lower end of the first range to the upper end of the last; {} gives the empty range
            Func::RangeMerge => "(SELECT CASE WHEN mm.a IS NULL THEN NULL WHEN JSON_LENGTH(mm.a) = 0 THEN CAST('\"empty\"' AS JSON) ELSE "
                . MySqlRanges::joined(self::first('mm.a'), self::last('mm.a')) . " END FROM (SELECT (SELECT $a) AS a) AS mm)",
            Func::RangeUnion => $with(self::merge('JSON_MERGE_PRESERVE(mm.a, mm.b)', $range)),
            Func::RangeIntersect => $with(self::merge(self::intersection('mm.a', 'mm.b', $range), $range)),
            Func::RangeMinus => $with(self::merge(self::intersection('mm.a', self::complement('mm.b', $range), $range), $range)),
            default => throw new \LogicException('Not a multirange function: ' . $fn->value),
        };
    }

    private static function first(string $m): string
    {
        return "JSON_EXTRACT($m, '\$[0]')";
    }

    private static function last(string $m): string
    {
        return "JSON_EXTRACT($m, '\$[last]')";
    }

    /**
     * @param Closure(string, string): string $fail
     */
    private static function ranges(Func $fn, RangeOf $range, string $a, string $b, Closure $fail): string
    {
        return '(' . MySqlRanges::call($fn, $range->option(), [$a, $b], $fail) . ')';
    }

    /**
     * RANGE_AGG: the multirange of the ranges (or multiranges) of the group; NULL over no value, as
     * PostgreSQL's. $values: the values aggregated, NULL where a row does not count (a filter).
     */
    public static function aggregate(string $values, RangeOf $of): string
    {
        return "CASE WHEN COUNT($values) = 0 THEN NULL ELSE " . self::merge("JSON_ARRAYAGG($values)", $of->multi(false), $of->multi ? '$[*][*]' : '$[*]') . ' END';
    }

    /**
     * The ranges of a multirange (a JSON array of ranges), one row each: i, r. JSON_TABLE takes no subquery:
     * a value that is not a column comes through a derived table.
     */
    private static function pieces(string $multirange, string $alias, string $path = '$[*]'): string
    {
        if (preg_match('/^\w+\.\w+$/', $multirange) !== 1) {
            return "(SELECT (SELECT $multirange) AS v) AS {$alias}v, " . self::pieces("{$alias}v.v", $alias, $path);
        }

        return "JSON_TABLE($multirange, '$path' COLUMNS (i FOR ORDINALITY, r JSON PATH '\$')) AS $alias";
    }

    /**
     * A JSON array of ranges as a multirange: the empty ones dropped; in order of the lower end, those that
     * touch (overlap or meet) joined — a range starts a new one when its lower end is past every upper end
     * before it (the keys of MySqlRanges::lowerKey and upperKey).
     */
    public static function merge(string $ranges, RangeOf $of, string $path = '$[*]'): string
    {
        $ordered = 'SELECT p.i, p.r, ' . MySqlRanges::lowerKey('p.r', $of) . ' AS lk, ' . MySqlRanges::upperKey('p.r', $of) . ' AS uk'
            . ' FROM (SELECT (SELECT ' . $ranges . ') AS a) AS mg, ' . self::pieces('mg.a', 'p', $path) . " WHERE JSON_TYPE(p.r) = 'OBJECT'";
        $started = 'SELECT o.i, o.r, o.lk, o.uk, CASE WHEN o.lk <= MAX(o.uk) OVER (ORDER BY o.lk, o.i ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) THEN 0 ELSE 1 END AS s'
            . " FROM ($ordered) AS o";
        $grouped = 'SELECT t.i, t.r, t.lk, t.uk, SUM(t.s) OVER (ORDER BY t.lk, t.i) AS g FROM (' . $started . ') AS t';
        $joined = 'SELECT DISTINCT u.g, FIRST_VALUE(u.r) OVER (PARTITION BY u.g ORDER BY u.lk, u.i) AS lo, FIRST_VALUE(u.r) OVER (PARTITION BY u.g ORDER BY u.uk DESC, u.i) AS hi'
            . ' FROM (' . $grouped . ') AS u';

        return '(SELECT COALESCE((SELECT JSON_ARRAYAGG(' . MySqlRanges::joined('w.lo', 'w.hi') . ') OVER (ORDER BY w.g ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)'
            . ' FROM (' . $joined . ') AS w LIMIT 1), JSON_ARRAY()))';
    }

    /** The ranges in both, as a JSON array (not yet in order): of each two that overlap, what they share. */
    private static function intersection(string $a, string $b, RangeOf $of): string
    {
        return '(SELECT COALESCE(JSON_ARRAYAGG(' . MySqlRanges::joined(
            'CASE WHEN ' . MySqlRanges::lowerNotAfter('p.r', 'q.r', $of) . ' THEN q.r ELSE p.r END',
            'CASE WHEN ' . MySqlRanges::upperNotBefore('p.r', 'q.r', $of) . ' THEN q.r ELSE p.r END',
        ) . '), JSON_ARRAY()) FROM ' . self::pieces($a, 'p') . ', ' . self::pieces($b, 'q')
            . ' WHERE ' . MySqlRanges::reaches('p.r', 'q.r', $of) . ' AND ' . MySqlRanges::reaches('q.r', 'p.r', $of) . ')';
    }

    /**
     * What a multirange leaves out, as a JSON array of ranges: before its first range, between each two, after
     * its last — the bounds turned over (an end in the multirange is out of the gap); all of it for {}.
     */
    private static function complement(string $m, RangeOf $of): string
    {
        $flip = static fn (string $range, string $which, string $in, string $out): string => "CASE WHEN JSON_UNQUOTE(JSON_EXTRACT($range, '\$.bounds')) LIKE '$which' THEN '$out' ELSE '$in' END";
        $gap = static fn (string $from, string $to): string => "JSON_OBJECT('lower', " . ($from === 'NULL' ? 'NULL' : "JSON_EXTRACT($from, '\$.upper')")
            . ", 'upper', " . ($to === 'NULL' ? 'NULL' : "JSON_EXTRACT($to, '\$.lower')") . ", 'bounds', CONCAT("
            . ($from === 'NULL' ? "'('" : $flip($from, '%]', '[', '(')) . ', ' . ($to === 'NULL' ? "')'" : $flip($to, '[%', ']', ')')) . '))';
        $pieces = 'SELECT p.i, p.r, LEAD(p.r) OVER (ORDER BY p.i) AS nx, JSON_LENGTH(cm.m) AS n FROM (SELECT (SELECT ' . $m . ') AS m) AS cm, ' . self::pieces('cm.m', 'p');

        return '(SELECT CASE WHEN JSON_LENGTH(' . $m . ') = 0 THEN JSON_ARRAY(' . $gap('NULL', 'NULL') . ') ELSE (SELECT JSON_ARRAYAGG(z.r) FROM ('
            . 'SELECT ' . $gap('NULL', 'c.r') . ' AS r FROM (' . $pieces . ') AS c WHERE c.i = 1 AND NOT ' . MySqlRanges::endless('c.r', 'lower')
            . ' UNION ALL SELECT ' . $gap('c.r', 'c.nx') . ' FROM (' . $pieces . ') AS c WHERE c.nx IS NOT NULL'
            . ' UNION ALL SELECT ' . $gap('c.r', 'NULL') . ' FROM (' . $pieces . ') AS c WHERE c.i = c.n AND NOT ' . MySqlRanges::endless('c.r', 'upper')
            . ') AS z) END)';
    }

    /** UNNEST of a multirange: its ranges, in order, with their numbers. */
    public static function unnest(string $m, string $alias, string $value, string $ordinality): string
    {
        return "LATERAL (SELECT k.n AS $ordinality, k.r AS $value FROM (SELECT (SELECT $m) AS a) AS w"
            . " JOIN JSON_TABLE(w.a, '\$[*]' COLUMNS (n FOR ORDINALITY, r JSON PATH '\$')) AS k) AS $alias";
    }

    /** What a multirange sorts by, as PostgreSQL sorts them: range by range (MySqlRanges::sort); fewer first. */
    public static function sort(string $m, RangeOf $of): string
    {
        return '(SELECT CASE WHEN ms.m IS NULL THEN NULL ELSE CAST(COALESCE((SELECT GROUP_CONCAT(CONCAT(\'1\', ' . MySqlRanges::lowerKey('p.r', $of) . ', '
            . MySqlRanges::upperKey('p.r', $of) . ") ORDER BY p.i SEPARATOR '') FROM " . self::pieces('ms.m', 'p') . "), '') AS BINARY) END"
            . " FROM (SELECT (SELECT $m) AS m) AS ms)";
    }
}
