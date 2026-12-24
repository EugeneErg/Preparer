<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;
use InvalidArgumentException;

/**
 * Operations on the bits of whole numbers (docs/functions.md, Bits): 64 of them, the first is the sign, as a bigint has.
 *
 * @internal
 */
final class Bits
{
    /** The operators of the string: PostgreSQL's. */
    public const OPERATORS = ['&' => Func::BitAnd, '|' => Func::BitOr, '#' => Func::BitXor, '<<' => Func::ShiftLeft, '>>' => Func::ShiftRight];

    /** The option of a shift by a number written here: it is checked already. */
    public const KNOWN = 'known';

    public static function of(Func $function, Expression ...$values): Call
    {
        $values = array_map(self::whole(...), array_values($values));
        $by = $values[1] ?? null;

        if (in_array($function, [Func::ShiftLeft, Func::ShiftRight], true) && $by instanceof Literal && ($by->value < 0 || $by->value > 63)) {
            throw new InvalidArgumentException(sprintf('A shift is from 0 to 63 bits, not %s.', $by->value));
        }

        return new Call($function, SqlType::Integer, $by instanceof Literal ? self::KNOWN : null, ...$values);
    }

    public static function whole(Expression $value): Expression
    {
        if ($value instanceof Param && $value->sqlType() === SqlType::Unknown) {
            return new Param($value->name, SqlType::Integer);
        }

        return in_array($value->sqlType(), [SqlType::Integer, SqlType::Unknown], true)
            ? $value
            : throw new InvalidArgumentException('Bits are of whole numbers: make it one first, ->toInteger(), CAST(x AS integer).');
    }

    public static function isBits(Expression $value): bool
    {
        return $value instanceof Call && in_array($value->fn, [...array_values(self::OPERATORS), Func::BitNot], true);
    }
}
