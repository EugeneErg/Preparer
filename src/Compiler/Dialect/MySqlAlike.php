<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * Subqueries MySQL takes for one another. Inside a function, f((SELECT …)) = 1, it compares two of them by the first 256
 * characters of their text, values as ?, and throws away the second as a repetition: a condition after AND, an
 * expression of GROUP BY and ORDER BY. A comment is of that text: with the number 2 in one it is another.
 *
 * @internal
 */
final class MySqlAlike
{
    /** Less than what is compared: comments inside, and what the names of MySQL count, have room. */
    private const COMPARED = 128;

    private const TOKENS = '~\'(?:[^\'\\\\]|\\\\.|\'\')*+\'|`(?:[^`]|``)*+`|/\*.*?\*/|\(\s*(?=(?:SELECT|WITH)\b)|[()]~s';

    /**
     * @param string $sql with \x00n\x00 for the n-th value
     * @param callable(int): string $value what tells the n-th value from others
     */
    public static function apart(string $sql, callable $value): string
    {
        if (substr_count($sql, '(SELECT') + substr_count($sql, '(WITH') < 2) {
            return $sql;
        }

        $alike = [];

        foreach (self::subqueries($sql) as [$start, $length, $of]) {
            $text = substr($sql, $start, $length);
            $begins = substr((string) preg_replace('/\x00\d+\x00/', '?', $text), 0, self::COMPARED);
            $is = (string) preg_replace_callback('/\x00(\d+)\x00/', static fn (array $m): string => "\x00" . $value((int) $m[1]) . "\x00", $text);
            $alike[$of . ' ' . $begins][$is][] = $start;
        }

        $marks = [];

        foreach ($alike as $different) {
            foreach (array_values($different) as $n => $places) {
                foreach ($n === 0 ? [] : $places as $place) {
                    $marks[$place] = '/*' . ($n + 1) . '*/';
                }
            }
        }

        krsort($marks);

        foreach ($marks as $place => $mark) {
            $sql = substr_replace($sql, $mark, $place, 0);
        }

        return $sql;
    }

    /**
     * Those that are values. One of FROM is not, but MySQL may merge it with the query around: what is compared there
     * is of that query.
     *
     * @return list<array{int, int, int}> where its text starts, its length, and the start of the one it is in
     */
    private static function subqueries(string $sql): array
    {
        preg_match_all(self::TOKENS, $sql, $tokens, PREG_OFFSET_CAPTURE);
        $open = $found = [];
        $in = [0];

        foreach ($tokens[0] as [$token, $at]) {
            if ($token === ')') {
                $start = array_pop($open);

                if ($start !== null) {
                    array_pop($in);
                    $found[] = [$start, $at - $start, $in[count($in) - 1]];
                }
            } elseif ($token[0] === '(') {
                $value = strlen($token) > 1 || preg_match('/\G(?:SELECT|WITH)\b/', $sql, offset: $at + 1) === 1;
                $value = $value && preg_match('/\b(?:FROM|JOIN|LATERAL)\s*$/', substr($sql, max(0, $at - 12), min(12, $at))) !== 1;
                $open[] = $value ? $at + 1 : null;

                if ($value) {
                    $in[] = $at + 1;
                }
            }
        }

        return $found;
    }
}
