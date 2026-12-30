<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Type\AbstractType;

/** A named value given later: CompiledQuery::bind(['name' => …]) — like Assert::ref() in eugene-erg/assert. */
final readonly class Param implements Expression
{
    public function __construct(
        public string $name,
        public SqlType $type = SqlType::Unknown,
        /** Its string is bytes, not a text (docs/bytes.md). */
        public bool $bytes = false,
        /** They are sent as PostgreSQL reads them in a text: in hex. */
        public bool $hex = false,
        /** Beside a moment, or written into a column of them: a PHP date is sent with its offset. */
        public bool $moment = false,
        /** Beside a day, or written into a column of them: a PHP date is sent without its time. */
        public bool $day = false,
    ) {
    }

    public function asDay(): self
    {
        return in_array($this->type, [SqlType::DateTime, SqlType::Unknown], true) ? new self($this->name, SqlType::DateTime, $this->bytes, $this->hex, day: true) : $this;
    }

    public function asMoment(): self
    {
        return $this->moment || !in_array($this->type, [SqlType::DateTime, SqlType::Unknown], true) ? $this : new self($this->name, SqlType::DateTime, $this->bytes, $this->hex, true);
    }

    /** How many rows: a number, or one given when the query is run; there is no row to count it of. */
    public static function count(int|self|AbstractType $count): int|self
    {
        $count = $count instanceof AbstractType ? $count->expression : $count;

        return match (true) {
            is_int($count) && $count >= 0 => $count,
            $count instanceof self && in_array($count->type, [SqlType::Integer, SqlType::Unknown], true) => new self($count->name, SqlType::Integer),
            $count instanceof Literal && is_int($count->value) && $count->value >= 0 => $count->value,
            default => throw new \InvalidArgumentException('A number of rows is 0 or more, or given when the query is run: Sql::param(\'n\').'),
        };
    }

    /** A number there is no row to count of: said, or given when the query is run. $what names it in the refusal. */
    public static function given(self|AbstractType $number, SqlType $type, string $what): int|float|self
    {
        $number = $number instanceof AbstractType ? $number->expression : $number;

        return match (true) {
            $number instanceof self && in_array($number->type, [SqlType::Unknown, SqlType::Integer, $type], true) => new self($number->name, $type),
            $number instanceof Literal && (is_int($number->value) || is_float($number->value)) => $number->value,
            $number instanceof Literal && is_string($number->value) && is_numeric($number->value) && $number->sqlType() !== SqlType::String => $number->value + 0,
            default => throw new \InvalidArgumentException($what . ' is a number, or given when the query is run: Sql::param(\'n\').'),
        };
    }

    public function asBytes(): self
    {
        return new self($this->name, SqlType::String, true, $this->hex);
    }

    public function asHex(): self
    {
        return new self($this->name, $this->type, $this->bytes, true, $this->moment);
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'param#' . $this->name;
    }
}
