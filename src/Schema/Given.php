<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * A value given where its type is described: an argument of a function, a variable of the connection.
 *
 * @internal
 */
final class Given
{
    /** @param string $where what it is given to, for the message */
    public static function to(string $where, ColumnType $of, mixed $value): Expression
    {
        $value = ($value instanceof AbstractType ? $value : AbstractType::ofValue($value))->expression;
        $type = $of->sqlType();
        $is = $value->sqlType();

        if ($value instanceof Literal && ($value->value === null || is_string($value->value) && !in_array($type, [SqlType::Integer, SqlType::Boolean], true))) {
            return $value;
        }

        $fits = match ($type) {
            SqlType::Integer, SqlType::Boolean, SqlType::String, SqlType::DateTime => $is === $type,
            SqlType::Numeric, SqlType::Float => in_array($is, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true),
            default => true, // a set as a list, JSON as an array…: said where it is written
        };

        // PostgreSQL finds no such function, MySQL makes 11 of 10.5 and says nothing
        return $fits || $is === SqlType::Unknown ? $value : throw new InvalidArgumentException(sprintf(
            '%s is %s, %s given: convert it, ->to(…).',
            $where,
            $type->value,
            $is->value,
        ));
    }
}
