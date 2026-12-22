<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;
use EugeneErg\Preparer\Enum\Func;

/**
 * Network addresses in MySQL (docs/inet.md): PostgreSQL's inet and cidr. A column keeps VARBINARY(17) — the
 * address's 4 or 16 bytes, then the mask's length in one; queries have the text 'address/mask', the address as
 * INET6_NTOA writes it (as PostgreSQL does), the mask always: one spelling, so = compares them. The rest works
 * on the bytes: a network is the address ANDed with its mask.
 *
 * @internal
 */
final class MySqlInet
{
    /**
     * The CHECK of a column: 5 or 17 bytes, an address, a mask no longer than it; of a cidr, no bit past the
     * mask. MySqlReading knows the column by it: INET6_NTOA, and UNHEX for a cidr.
     */
    public static function check(string $column, bool $cidr): string
    {
        $address = "LEFT($column, LENGTH($column) - 1)";

        // IS NOT NULL is false of NULL: a column without a value passes as with any CHECK
        return "$column IS NULL OR LENGTH($column) IN (5, 17) AND INET6_NTOA($address) IS NOT NULL AND ASCII(RIGHT($column, 1)) <= LENGTH($column) * 8 - 8"
            . ($cidr ? " AND $address = " . self::network($address, "ASCII(RIGHT($column, 1))") : '');
    }

    /** The address of the text form, as bytes. */
    private static function address(string $text): string
    {
        return "INET6_ATON(SUBSTRING_INDEX($text, '/', 1))";
    }

    /** The mask of the text form. */
    private static function mask(string $text): string
    {
        return "CAST(SUBSTRING_INDEX($text, '/', -1) AS UNSIGNED)";
    }

    /** A mask of $bits ones in $bytes bytes, as bytes. */
    private static function maskBytes(string $bits, string $bytes): string
    {
        return "UNHEX(RPAD(CONCAT(REPEAT('F', $bits DIV 4), ELT($bits % 4 + 1, '', '8', 'C', 'E')), $bytes * 2, '0'))";
    }

    /** The network of an address's bytes under a mask of $bits. */
    private static function network(string $address, string $bits): string
    {
        return "($address & " . self::maskBytes($bits, "LENGTH($address)") . ')';
    }

    /**
     * Text a user wrote, as the text form: checked as PostgreSQL checks an inet — not an address, or a mask
     * longer than it, fails; no mask is all of it.
     *
     * @param Closure(string, string): string $fail
     */
    public static function cast(string $value, Closure $fail): string
    {
        $mask = "CASE WHEN c.x NOT LIKE '%/%' THEN LENGTH(c.a) * 8 WHEN REGEXP_LIKE(SUBSTRING_INDEX(c.x, '/', -1), '^[0-9]{1,3}\$') THEN "
            . self::mask('c.x') . ' END';

        return "(SELECT CASE WHEN c.x IS NULL THEN NULL WHEN c.a IS NULL OR ($mask) IS NULL OR ($mask) > LENGTH(c.a) * 8 THEN "
            . $fail("CONCAT('invalid input syntax for type inet: \"', c.x, '\"')", 'CHAR')
            . " ELSE CONCAT(INET6_NTOA(c.a), '/', $mask) END"
            . ' FROM (SELECT v.x, ' . self::address('v.x') . " AS a FROM (SELECT (SELECT $value) AS x) AS v) AS c)";
    }

    /** A column's bytes as the text form. */
    public static function read(string $bytes): string
    {
        return "CONCAT(INET6_NTOA(LEFT($bytes, LENGTH($bytes) - 1)), '/', ASCII(RIGHT($bytes, 1)))";
    }

    /**
     * The text form as a column's bytes; into a cidr, an address with bits past its mask fails, as in PostgreSQL.
     *
     * @param Closure(string, string): string $fail
     */
    public static function write(string $text, bool $cidr, Closure $fail): string
    {
        $bytes = 'CONCAT(w.a, CHAR(w.m USING binary))';
        // a string of the program may have no mask: it is all of the address then
        $mask = "CASE WHEN INSTR(v.t, '/') > 0 THEN " . self::mask('v.t') . ' ELSE LENGTH(' . self::address('v.t') . ') * 8 END';

        return '(SELECT CASE WHEN w.t IS NULL THEN NULL' . ($cidr ? ' WHEN w.a <> ' . self::network('w.a', 'w.m') . ' THEN '
            . $fail("CONCAT('invalid cidr value: \"', w.t, '\" has bits set to right of mask')", 'BINARY') : '')
            . " ELSE $bytes END FROM (SELECT v.t, " . self::address('v.t') . ' AS a, ' . $mask . " AS m FROM (SELECT (SELECT $text) AS t) AS v) AS w)";
    }

    /** The address's bytes as a number: up to 2^128, as DECIMAL; two halves of 64 bits for IPv6. */
    private static function number(string $address): string
    {
        $part = static fn (string $bytes): string => "CAST(CONV(HEX($bytes), 16, 10) AS DECIMAL(65, 0))";

        return "CASE WHEN LENGTH($address) = 4 THEN " . $part($address) . ' ELSE ' . $part("LEFT($address, 8)") . ' * 18446744073709551616 + ' . $part("RIGHT($address, 8)") . ' END';
    }

    /** A number as an address of $bytes bytes. */
    private static function bytes(string $number, string $bytes): string
    {
        $hex = static fn (string $n, int $digits): string => "LPAD(CONV($n, 10, 16), $digits, '0')";

        return "UNHEX(CASE WHEN $bytes = 4 THEN " . $hex($number, 8) . ' ELSE CONCAT(' . $hex("$number DIV 18446744073709551616", 16) . ', '
            . $hex("MOD($number, 18446744073709551616)", 16) . ') END)';
    }

    /** An address, and a number beside it, through a derived table: t, its bytes a, its mask m, the number n. */
    private static function one(string $value, string $number = 'NULL'): string
    {
        return '(SELECT v.t, v.n, ' . self::address('v.t') . ' AS a, ' . self::mask('v.t') . " AS m FROM (SELECT (SELECT $value) AS t, (SELECT $number) AS n) AS v) AS s";
    }

    /**
     * @param list<string> $args
     * @param Closure(string, string): string $fail
     */
    public static function call(Func $fn, array $args, Closure $fail): string
    {
        [$a, $b] = array_pad($args, 2, 'NULL');
        // a << b: b's mask shorter, a's network under it b's
        $within = static fn (string $op): string => '(SELECT CASE WHEN n.x IS NULL OR n.y IS NULL THEN NULL ELSE LENGTH(n.xa) = LENGTH(n.ya) AND n.xm ' . $op . ' n.ym AND '
            . self::network('n.xa', 'n.ym') . ' = ' . self::network('n.ya', 'n.ym') . ' END FROM ' . self::pair($a, $b) . ')';

        return match ($fn) {
            Func::InetWithin => $within('>'),
            Func::InetWithinOrEquals => $within('>='),
            Func::InetOverlaps => '(SELECT CASE WHEN n.x IS NULL OR n.y IS NULL THEN NULL ELSE LENGTH(n.xa) = LENGTH(n.ya) AND '
                . self::network('n.xa', 'LEAST(n.xm, n.ym)') . ' = ' . self::network('n.ya', 'LEAST(n.xm, n.ym)') . ' END FROM ' . self::pair($a, $b) . ')',
            Func::InetHost => "SUBSTRING_INDEX($a, '/', 1)",
            Func::InetMasklen => self::mask($a),
            Func::InetFamily => "IF(INSTR($a, ':') > 0, 6, 4)",
            Func::InetNetwork => self::made($a, "CONCAT(INET6_NTOA(" . self::network('s.a', 's.m') . "), '/', s.m)"),
            Func::InetBroadcast => self::made($a, 'CONCAT(INET6_NTOA(s.a | ~' . self::maskBytes('s.m', 'LENGTH(s.a)') . "), '/', s.m)"),
            Func::InetNetmask => self::made($a, 'CONCAT(INET6_NTOA(' . self::maskBytes('s.m', 'LENGTH(s.a)') . "), '/', LENGTH(s.a) * 8)"),
            Func::InetHostmask => self::made($a, 'CONCAT(INET6_NTOA(~' . self::maskBytes('s.m', 'LENGTH(s.a)') . "), '/', LENGTH(s.a) * 8)"),
            Func::InetSetMasklen => '(SELECT CASE WHEN s.t IS NULL OR s.n IS NULL THEN NULL WHEN s.n < 0 OR s.n > LENGTH(s.a) * 8 THEN '
                . $fail("CONCAT('invalid mask length: ', s.n)", 'CHAR') . " ELSE CONCAT(INET6_NTOA(s.a), '/', s.n) END FROM " . self::one($a, $b) . ')',
            // as numbers to 2^128: past the family's first or last address fails, as in PostgreSQL
            Func::InetPlus => '(SELECT CASE WHEN p.t IS NULL OR p.n IS NULL THEN NULL WHEN p.v < 0 OR p.v >= POW(CAST(2 AS DECIMAL(65, 0)), LENGTH(p.a) * 8) THEN '
                . $fail("CONCAT('result is out of range', LEFT(p.t, 0))", 'CHAR') . " ELSE CONCAT(INET6_NTOA(" . self::bytes('p.v', 'LENGTH(p.a)') . "), '/', p.m) END"
                . ' FROM (SELECT s.t, s.n, s.a, s.m, ' . self::number('s.a') . ' + CAST(s.n AS DECIMAL(65, 0)) AS v FROM ' . self::one($a, $b) . ') AS p)',
            Func::InetDistance => '(SELECT CASE WHEN n.x IS NULL OR n.y IS NULL THEN NULL WHEN LENGTH(n.xa) <> LENGTH(n.ya) THEN '
                . $fail("CONCAT('cannot subtract inet values of different sizes', LEFT(n.x, 0))", 'SIGNED') . ' WHEN ABS(' . self::number('n.xa') . ' - ' . self::number('n.ya') . ') > 9223372036854775807 THEN '
                . $fail("CONCAT('result is out of range', LEFT(n.x, 0))", 'SIGNED') . ' ELSE CAST(' . self::number('n.xa') . ' - ' . self::number('n.ya') . ' AS SIGNED) END FROM ' . self::pair($a, $b) . ')',
            default => throw new \LogicException('Not an inet function: ' . $fn->value),
        };
    }

    /** An address made of one: NULL of NULL. */
    private static function made(string $value, string $expression): string
    {
        return "(SELECT CASE WHEN s.t IS NULL THEN NULL ELSE $expression END FROM " . self::one($value) . ')';
    }

    /** Two addresses through a derived table: each, its bytes and mask. */
    private static function pair(string $a, string $b): string
    {
        return '(SELECT p.x, p.y, ' . self::address('p.x') . ' AS xa, ' . self::mask('p.x') . ' AS xm, ' . self::address('p.y') . ' AS ya, ' . self::mask('p.y')
            . " AS ym FROM (SELECT (SELECT $a) AS x, (SELECT $b) AS y) AS p) AS n";
    }

    /**
     * What an address sorts by, as PostgreSQL sorts inet: IPv4 first; then the network bits both have; then
     * the shorter mask; then the whole address — its family, its network, its mask, its address, as bytes.
     */
    public static function sort(string $text): string
    {
        return '(SELECT CASE WHEN s.t IS NULL THEN NULL ELSE CONCAT(CHAR(LENGTH(s.a) USING binary), ' . self::network('s.a', 's.m') . ', CHAR(s.m USING binary), s.a) END'
            . ' FROM (SELECT v.t, ' . self::address('v.t') . ' AS a, ' . self::mask('v.t') . " AS m FROM (SELECT (SELECT $text) AS t) AS v) AS s)";
    }
}
