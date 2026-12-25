<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * Strings in MySQL, with the answers of PostgreSQL (docs/functions.md): SUBSTRING_INDEX() of a part that is not there is
 * another part, INSERT() past the end adds nothing, UNHEX() of three digits is two bytes.
 *
 * @internal
 */
final class MySqlStrings
{
    /** A character of no meaning in Unicode, not escaped in JSON: it stands for another for a moment. A text that has it is refused. */
    private const MARK = "\u{10FFFD}";

    /** @param list<string> $args */
    public static function call(Func $fn, ?string $option, array $args): string
    {
        [$a, $b] = array_pad($args, 2, '');
        $c = $args[2] ?? '';

        return match ($fn) {
            Func::Repeat => "REPEAT($a, $b)",
            Func::SplitPart => self::part($a, $b, $c, (string) $option),
            Func::SplitToArray => self::split($a, $b),
            Func::JoinArray => self::join($a, $b, $args[2] ?? null),
            Func::ConcatWs => 'CONCAT_WS(' . implode(', ', $args) . ')',
            Func::Overlay => self::overlay($a, $b, $c, $args[3] ?? "CHAR_LENGTH($b)", $option !== null),
            Func::Translate => $option === null ? self::byLetters($a, $b, $c) : self::translate($a, $option),
            Func::Initcap => self::pieces($a, 'LOWER(%s)', '([[:alnum:]]+)', 'CONCAT(UPPER(LEFT(w.x, 1)), SUBSTRING(w.x, 2))'),
            Func::Encode => explode('|', (string) $option)[0] === 'hex' ? 'LOWER(HEX(' . self::bytes($option, $a) . '))' : 'TO_BASE64(' . self::bytes($option, $a) . ')',
            // its own ASCII() is of the first byte
            Func::Ascii => "CASE WHEN CHAR_LENGTH($a) = 0 THEN 0 ELSE CAST(CONV(HEX(CONVERT(LEFT($a, 1) USING utf32)), 16, 10) AS SIGNED) END",
            Func::Chr => "CASE WHEN $a IS NULL THEN NULL WHEN CAST($a AS SIGNED) BETWEEN 1 AND 55295 OR CAST($a AS SIGNED) BETWEEN 57344 AND 1114111 THEN CONVERT(CHAR(CAST($a AS SIGNED) USING utf32) USING utf8mb4) ELSE "
                . MySqlRefusal::when("CONCAT('no character has the code ', $a)", 'CHAR') . ' END',
            Func::Decode => self::decode($a, $option === 'hex'),
            Func::OctetLength => 'OCTET_LENGTH(' . self::bytes($option, $a) . ')',
            default => throw new \LogicException('Not a function of strings: ' . $fn->value),
        };
    }

    /** Of a text its bytes in UTF-8, whatever the column keeps. */
    private static function bytes(?string $option, string $value): string
    {
        return str_ends_with((string) $option, 'b') ? $value : "CONVERT($value USING utf8mb4)";
    }

    private static function part(string $s, string $by, string $n, string $option): string
    {
        [$number, $known] = explode('|', $option);
        // what is after the (n - 1)-th separator, up to the next one; SUBSTRING_INDEX of more than there are is the whole
        $at = static fn (string $before): string => "SUBSTRING_INDEX(SUBSTRING($s, CHAR_LENGTH(SUBSTRING_INDEX($s, $by, $before)) + CHAR_LENGTH($by) + 1), $by, 1)";
        $first = "SUBSTRING_INDEX($s, $by, 1)";
        // from the end: the separators are found from the start all the same, 'aaa' by 'aa' is '' and 'a'
        $before = "(CHAR_LENGTH($s) - CHAR_LENGTH(REPLACE($s, $by, ''))) DIV CHAR_LENGTH($by) + 1 + $n";
        $last = "CASE WHEN $before < 0 THEN LEFT($s, 0) WHEN $before = 0 THEN $first ELSE {$at($before)} END";
        $part = match (true) {
            $number === '1' => $first,
            $number === '' => "CASE WHEN $n = 1 THEN $first WHEN $n > 1 THEN {$at("$n - 1")} WHEN $n < 0 THEN $last WHEN $n = 0 THEN "
                . MySqlRefusal::when("CONCAT('there is no part ', $n, LEFT($s, 0))", 'CHAR') . ' END',
            $number[0] === '-' => $last,
            default => $at("$n - 1"),
        };

        // by nothing: one part, the whole
        return $known !== '' ? $part : "CASE WHEN CHAR_LENGTH($by) = 0 AND $n IN (1, -1) THEN $s WHEN CHAR_LENGTH($by) = 0 AND $n IS NOT NULL THEN LEFT($s, 0) WHEN CHAR_LENGTH($by) > 0 THEN $part END";
    }

    /** As the text of a JSON array: the separator is a mark while the text is quoted, that it is not looked for in what the quoting adds. */
    private static function split(string $s, string $by): string
    {
        $mark = "'" . self::MARK . "'";

        return "CASE WHEN $s IS NULL OR $by IS NULL THEN NULL WHEN CHAR_LENGTH($s) = 0 THEN JSON_ARRAY()"
            . " WHEN LOCATE($mark, $s) > 0 THEN " . self::marked($s, 'JSON')
            . " ELSE CAST(CONCAT('[', REPLACE(JSON_QUOTE(REPLACE($s, $by, $mark)), $mark, '\",\"'), ']') AS JSON) END";
    }

    /** The separator before each, the first one cut off: of GROUP_CONCAT() itself it can only be written out. */
    private static function join(string $array, string $by, ?string $null): string
    {
        $value = $null === null ? 'j.x' : "COALESCE(j.x, $null)";

        return "(SELECT CASE WHEN v.a IS NULL OR $by IS NULL THEN NULL ELSE COALESCE((SELECT SUBSTRING(GROUP_CONCAT(CONCAT($by, $value) ORDER BY j.n SEPARATOR ''), CHAR_LENGTH($by) + 1)"
            . " FROM JSON_TABLE(v.a, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . MySqlArrays::element(SqlType::String) . " PATH '\$')) AS j), '') END FROM (SELECT (SELECT $array) AS a) AS v)";
    }

    private static function overlay(string $s, string $with, string $from, string $length, bool $known): string
    {
        $laid = "CONCAT(LEFT($s, $from - 1), $with, SUBSTRING($s, GREATEST($from + $length, 1)))";

        return $known ? $laid : "CASE WHEN $from < 1 THEN " . MySqlRefusal::when("CONCAT('there is no character ', $from, LEFT($s, 0))", 'CHAR') . " ELSE $laid END";
    }

    /**
     * One REPLACE() for a letter, in such an order that none finds what another has written: a letter after the one it
     * turns into. Letters that turn into one another go through the mark.
     */
    private static function translate(string $s, string $option): string
    {
        /** @var array{string, string} $lists */
        $lists = json_decode($option, true, flags: JSON_THROW_ON_ERROR);
        [$from, $to] = array_map(static fn (string $t): array => $t === '' ? [] : mb_str_split($t, 1, 'UTF-8'), $lists);
        $left = [];

        foreach ($from as $i => $letter) {
            // the first place counts
            if (!array_key_exists("=$letter", $left)) {
                $left["=$letter"] = [$letter, $to[$i] ?? ''];
            }
        }

        $left = array_filter($left, static fn (array $p): bool => $p[0] !== $p[1]);
        $sql = $s;
        $marked = false;
        $put = static function (string $letter, string $into) use (&$sql): void {
            $sql = "REPLACE($sql, " . self::letter($letter) . ', ' . self::letter($into) . ')';
        };

        // those whose letters nobody else has to find any more
        $free = static function () use (&$left, $put): bool {
            $free = array_filter($left, static fn (array $p): bool => !isset($left['=' . $p[1]]));

            foreach ($free as $key => [$letter, $into]) {
                $put($letter, $into);
                unset($left[$key]);
            }

            return $free !== [];
        };

        while ($left !== []) {
            if ($free()) {
                continue;
            }

            // a circle: one of it waits as the mark until the one it turns into has been found
            $marked = true;
            [$letter, $into] = array_values($left)[0];

            // from any letter the way leads into a circle, and then never out of it
            for ($i = count($left); $i > 0; $i--) {
                [$letter, $into] = $left["=$into"] ?? [$letter, $into];
            }

            unset($left["=$letter"]);
            $put($letter, self::MARK);

            while (isset($left["=$into"])) {
                $free();
            }

            $put(self::MARK, $into);
        }

        return $marked ? "CASE WHEN LOCATE('" . self::MARK . "', $s) > 0 THEN " . self::marked($s, 'CHAR') . " ELSE $sql END" : $sql;
    }

    private static function letter(string $letter): string
    {
        return "'" . strtr($letter, ['\\' => '\\\\', "'" => "''"]) . "'";
    }

    private static function decode(string $s, bool $hex): string
    {
        $digits = $hex ? array_reduce(["' '", "'\\n'", "'\\r'", "'\\t'"], static fn (string $sql, string $space): string => "REPLACE($sql, $space, '')", $s) : $s;
        $bytes = ($hex ? 'UNHEX(' : 'FROM_BASE64(') . $digits . ')';

        return "CASE WHEN $s IS NULL THEN NULL WHEN $bytes IS NULL" . ($hex ? " OR CHAR_LENGTH($digits) % 2 = 1" : '') . ' THEN '
            . MySqlRefusal::when("CONCAT('not " . ($hex ? 'hex' : 'base64') . ": ', LEFT($s, 50))", 'BINARY') . " ELSE $bytes END";
    }

    private static function marked(string $s, string $type): string
    {
        return MySqlRefusal::when("CONCAT('a text with U+10FFFD in it: ', LEFT($s, 50))", $type);
    }

    /** TRANSLATE() by lists that are values of the query: each letter as a row, looked for in the first list. */
    private static function byLetters(string $s, string $from, string $to): string
    {
        $place = "LOCATE(CONVERT(w.x USING utf8mb4) COLLATE utf8mb4_bin, CONVERT($from USING utf8mb4) COLLATE utf8mb4_bin)";

        return "CASE WHEN $from IS NOT NULL AND $to IS NOT NULL THEN "
            . self::pieces($s, '%s', '((?s).)', "CASE WHEN CHAR_LENGTH(w.x) = 0 OR $place = 0 THEN w.x ELSE SUBSTRING($to, $place, 1) END") . ' END';
    }

    /**
     * A text cut before every piece the pattern finds, each made anew, and put together again.
     *
     * @param string $as what the text is made first, a format of sprintf()
     * @param string $piece the new piece of w.x
     */
    private static function pieces(string $s, string $as, string $pattern, string $piece): string
    {
        $mark = self::MARK;
        $text = "CONVERT($s USING utf8mb4)";
        $cut = 'REGEXP_REPLACE(' . sprintf($as, $text) . ", '$pattern', '{$mark}\$1')";

        return "CASE WHEN LOCATE('$mark', $text) > 0 THEN " . self::marked($s, 'CHAR') . " ELSE (SELECT GROUP_CONCAT($piece ORDER BY w.n SEPARATOR '')"
            . " FROM JSON_TABLE(CAST(CONCAT('[', REPLACE(JSON_QUOTE($cut), '$mark', '\",\"'), ']') AS JSON), '\$[*]' COLUMNS (n FOR ORDINALITY, x "
            . MySqlArrays::element(SqlType::String) . " PATH '\$')) AS w) END";
    }
}
