<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

enum SqlType: string
{
    case Integer = 'integer';
    case Numeric = 'numeric';
    case String = 'string';
    case Boolean = 'boolean';

    public static function ofValue(int|float|string|bool $value): self
    {
        return match (true) {
            is_int($value) => self::Integer,
            is_float($value) => self::Numeric,
            is_bool($value) => self::Boolean,
            default => self::String,
        };
    }
}
