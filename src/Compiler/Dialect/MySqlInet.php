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

        return '(SELECT CASE WHEN w.t IS NULL THEN NULL' . ($cidr ? ' WHEN w.a <> ' . self::network('w.a', 'w.m') . ' THEN '
            . $fail("CONCAT('invalid cidr value: \"', w.t, '\" has bits set to right of mask')", 'BINARY') : '')
            . " ELSE $bytes END FROM (SELECT v.t, " . self::address('v.t') . ' AS a, ' . self::mask('v.t') . " AS m FROM (SELECT (SELECT $text) AS t) AS v) AS w)";
    }

    /** @param list<string> $args */
    public static function call(Func $fn, array $args): string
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
            default => throw new \LogicException('Not an inet function: ' . $fn->value),
        };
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
