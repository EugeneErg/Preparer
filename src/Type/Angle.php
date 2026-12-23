<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;

/**
 * An angle (docs/functions.md, Angles): a number said to be in degrees or in radians, so that they are not mixed up.
 *
 *     $place->lat->degrees()->sin()
 *     $x->asin()->toDegrees()
 *
 * It is no value of a query by itself: toDegrees(), toRadians() are.
 */
final readonly class Angle
{
    /** @internal NumericType::degrees(), radians(), asin()… */
    public function __construct(private Expression $number, private bool $degrees)
    {
    }

    public function sin(): NumericType
    {
        return $this->of(Func::Sin);
    }

    public function cos(): NumericType
    {
        return $this->of(Func::Cos);
    }

    public function tan(): NumericType
    {
        return $this->of(Func::Tan);
    }

    public function toDegrees(): NumericType
    {
        return new NumericType($this->degrees ? $this->number : new Call(Func::Degrees, SqlType::Float, null, $this->number));
    }

    public function toRadians(): NumericType
    {
        return new NumericType($this->degrees ? new Call(Func::Radians, SqlType::Float, null, $this->number) : $this->number);
    }

    private function of(Func $function): NumericType
    {
        return new NumericType(new Call($function, SqlType::Float, null, $this->toRadians()->expression));
    }
}
