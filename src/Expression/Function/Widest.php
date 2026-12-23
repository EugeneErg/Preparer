<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;

/**
 * The type of a value that is one of several: CASE, COALESCE, GREATEST. That of the first; of numbers the one that holds
 * them all, or 0.5 beside 1 would be read as a whole number.
 *
 * @internal
 */
final class Widest
{
    private const NUMBERS = [SqlType::Integer->value => 0, SqlType::Numeric->value => 1, SqlType::Float->value => 2];

    public static function of(Expression ...$values): SqlType
    {
        $first = null;

        foreach ($values as $value) {
            if ($value instanceof Literal && $value->value === null) {
                continue;
            }

            $type = $value->sqlType();
            $first ??= $type;

            if (isset(self::NUMBERS[$first->value], self::NUMBERS[$type->value]) && self::NUMBERS[$type->value] > self::NUMBERS[$first->value]) {
                $first = $type;
            }
        }

        return $first ?? $values[array_key_first($values) ?? 0]->sqlType();
    }
}
