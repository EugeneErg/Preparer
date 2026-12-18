<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Expression\Function\Extract;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;

/** A date and time. PHP dates given to it are passed as 'Y-m-d H:i:s'. */
final readonly class DateTimeType extends AbstractType
{
    public function year(): NumericType
    {
        return $this->extract(DatePart::Year);
    }

    public function month(): NumericType
    {
        return $this->extract(DatePart::Month);
    }

    public function day(): NumericType
    {
        return $this->extract(DatePart::Day);
    }

    public function hour(): NumericType
    {
        return $this->extract(DatePart::Hour);
    }

    public function minute(): NumericType
    {
        return $this->extract(DatePart::Minute);
    }

    public function second(): NumericType
    {
        return $this->extract(DatePart::Second);
    }

    public function extract(DatePart $part): NumericType
    {
        return new NumericType(new Extract($part, $this->expression));
    }

    public function greater(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }
}
