<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;

/**
 * Strings in PostgreSQL: its own functions; a number is cast to the integer they take.
 *
 * @internal
 */
final class PostgresStrings
{
    /**
     * @param list<string> $args
     * @param \Closure(string $option, string $value): string $bytes the value as bytes
     */
    public static function call(Func $fn, ?string $option, array $args, \Closure $bytes): string
    {
        [$a, $b] = array_pad($args, 2, '');
        $c = $args[2] ?? '';
        $integer = static fn (string $n): string => "CAST($n AS integer)";

        return match ($fn) {
            Func::Repeat => "REPEAT($a, {$integer($b)})",
            Func::SplitPart => "SPLIT_PART($a, $b, {$integer($c)})",
            // a NULL separator would cut into characters
            Func::SplitToArray => "CASE WHEN CAST($b AS text) IS NOT NULL THEN STRING_TO_ARRAY($a, $b) END",
            Func::JoinArray => 'ARRAY_TO_STRING(' . implode(', ', $args) . ')',
            // it takes values of any types: a parameter has to say its own
            Func::ConcatWs => 'CONCAT_WS(' . implode(', ', array_map(static fn (string $v): string => "CAST($v AS text)", $args)) . ')',
            Func::Overlay => "OVERLAY($a PLACING $b FROM {$integer($c)}" . (isset($args[3]) ? " FOR {$integer($args[3])}" : '') . ')',
            Func::Encode => 'ENCODE(' . $bytes((string) $option, $a) . ", '" . explode('|', (string) $option)[0] . "')",
            Func::Ascii => "ASCII($a)",
            Func::Chr => "CHR({$integer($a)})",
            Func::Decode => "DECODE($a, '$option')",
            Func::OctetLength => 'OCTET_LENGTH(' . ($option === '|b' ? $a : "CAST($a AS text)") . ')',
            default => strtoupper($fn->value) . '(' . implode(', ', $args) . ')',
        };
    }
}
