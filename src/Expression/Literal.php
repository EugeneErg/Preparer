<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Syntax\Registry;
use InvalidArgumentException;
use ReflectionClass;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Secret;

/** A value supplied by the user. Compiled to a bound parameter, never inlined. */
final readonly class Literal implements Expression
{
    public SqlType $type;

    public int|float|string|bool|null $value;

    /** The case of a PHP enum it was given as. */
    public ?\BackedEnum $case;

    /** From a Secret: bound as usual, printed as '***'. */
    public bool $secret;

    /**
     * A date of PHP with its offset, 'Y-m-d H:i:s.uP': what it is as a moment, for a column with a time zone
     * (timestamptz, MySQL's TIMESTAMP); null for other values.
     */
    public ?string $instant;

    /** This date is written as a moment: with its offset, the same moment in any session's zone. */
    public bool $moment;

    /**
     * A date is passed as 'Y-m-d H:i:s[.u]' text, which both PostgreSQL and MySQL read as a timestamp;
     * an interval as its number of months or microseconds.
     */
    public function __construct(int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|Secret|null $value, ?SqlType $type = null, ?string $instant = null, bool $moment = false,
        /** DATE '…', TIMESTAMP '…' or TIME '…' of the string syntax: 'date', 'timestamp' or 'time', the type it is written with, whatever it meets. */
        public ?string $written = null,
        /** A string of bytes, not a text: next to a column of them, or said to be (docs/bytes.md). */
        public bool $bytes = false,
    ) {
        $this->case = $value instanceof \BackedEnum ? $value : null;
        $value = $value instanceof \BackedEnum ? $value->value : $value;
        $this->secret = $value instanceof Secret;
        $value = $value instanceof Secret ? $value->reveal() : $value;

        // without strict_types PHP makes a string of an object that is no value: equals($query) would compare with its token
        if (is_string($value) && ($object = Registry::in($value)) !== null) {
            throw new InvalidArgumentException(sprintf('%s is no value.%s', (new ReflectionClass($object))->getShortName(), $object instanceof SelectQuery
                ? ' A query is not put inside another one: ask its rows, $rows->some($o->user_id->equals($u->id)), or an aggregate of rows attached by correlate().'
                : ''));
        }

        // an interval is a number in queries: months, or microseconds
        if ($value instanceof \DateInterval) {
            [$type, $value] = \EugeneErg\Preparer\Value\Intervals::of($value);
        }

        $this->type = $type ?? ($value === null ? SqlType::String : SqlType::ofValue($value));
        // microseconds kept when there are any: date-time columns keep 6 digits by default
        // a date is its time on its own clock (docs/functions.md): what a column without a zone keeps
        $this->value = $value instanceof \DateTimeInterface
            ? $value->format($value->format('u') === '000000' ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u')
            : (is_float($value) ? Number::ofFloat($value) : $value);
        $this->instant = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s.uP') : $instant;
        $this->moment = $moment && $this->instant !== null;
    }

    /** This value as a moment, when it is a date of PHP or a text with an offset: written with it. Else — itself. */
    public function asMoment(): self
    {
        if ($this->instant === null && !$this->secret && $this->type === SqlType::DateTime && is_string($this->value)
            && preg_match('/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d(:\d\d(\.\d{1,6})?)?(Z|[+-]\d\d(:?\d\d)?)$/', $this->value) === 1) {
            return (new self(new \DateTimeImmutable($this->value), SqlType::DateTime))->asMoment();
        }

        return $this->instant === null || $this->moment ? $this : new self($this->instant, SqlType::DateTime, $this->instant, true);
    }

    /** The day of a date and time, as a column of days keeps it: MySQL would round 23:59:59.9 up, and equal it to no day. */
    public function asDay(): self
    {
        return is_string($this->value) && $this->type === SqlType::DateTime && $this->written === null && !$this->secret && preg_match('/^(\d{4}-\d\d-\d\d) \d/', $this->value, $m) === 1
            ? new self($m[1], SqlType::DateTime) : $this;
    }

    /** The same value as another type, its offset kept. */
    public function retyped(SqlType $type): self
    {
        return new self($this->case ?? $this->value, $type, $this->instant, $this->moment, $this->written, $this->bytes);
    }

    public function asBytes(): self
    {
        return $this->bytes ? $this : new self($this->secret && $this->value !== null ? Secret::of((string) $this->value) : $this->value, SqlType::String, bytes: true);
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

        return 'literal#' . $this->type->value . ($this->bytes ? '#' : '') . ($this->moment ? '@' : ':') . $this->written . var_export($this->value, true);
    }
}
