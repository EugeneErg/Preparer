<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Secret;

/** A value supplied by the user. Compiled to a bound parameter, never inlined. */
final readonly class Literal implements Expression
{
    public SqlType $type;


    public int|float|string|bool|null $value;

    /** From a Secret: bound as usual, printed as '***'. */
    public bool $secret;

    /**
     * A date is passed as 'Y-m-d H:i:s[.u]' text, which both PostgreSQL and MySQL read as a timestamp;
     * an interval as its number of months or microseconds.
     */
    public function __construct(int|float|string|bool|\DateTimeInterface|\DateInterval|Secret|null $value, ?SqlType $type = null)
    {
        $this->secret = $value instanceof Secret;
        $value = $value instanceof Secret ? $value->reveal() : $value;

        // an interval is a number in queries: months, or microseconds
        if ($value instanceof \DateInterval) {
            [$type, $value] = \EugeneErg\Preparer\Database\Intervals::of($value);
        }

        $this->type = $type ?? ($value === null ? SqlType::String : SqlType::ofValue($value));
        // microseconds kept when there are any: date-time columns keep 6 digits by default
        $this->value = $value instanceof \DateTimeInterface
            ? $value->format($value->format('u') === '000000' ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u')
            : $value;
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        if ($this->secret) {
            return 'secret#' . spl_object_id($this); // never part of a text that could be printed
        }

        return 'literal#' . $this->type->value . ':' . var_export($this->value, true);
    }
}
