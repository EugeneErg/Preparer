<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Aggregate\Covariance;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\NumericType;

/**
 * The straight line the points of (x, y) lie closest to, y = slope · x + intercept: REGR_SLOPE(y, x) and the like of the
 * standard, over the rows that have both. Rows::regression().
 */
final readonly class Regression
{
    /** @internal */
    public function __construct(private Rows $rows, private NumericType $y, private NumericType $x, private ?BooleanType $filter)
    {
    }

    /** How much y grows when x grows by 1; NULL where x never changes. */
    public function slope(): NumericType
    {
        return $this->of('REGR_SLOPE');
    }

    /** What y is where x is 0; NULL where x never changes. */
    public function intercept(): NumericType
    {
        return $this->of('REGR_INTERCEPT');
    }

    /** How well the line fits, from 0 to 1, where all the points are on it; NULL where x never changes. */
    public function r2(): NumericType
    {
        return $this->of('REGR_R2');
    }

    /** How many rows have both. */
    public function count(): NumericType
    {
        return $this->of('REGR_COUNT');
    }

    /** The average of x over the rows that have both. */
    public function averageX(): NumericType
    {
        return $this->of('REGR_AVGX');
    }

    /** The average of y over the rows that have both. */
    public function averageY(): NumericType
    {
        return $this->of('REGR_AVGY');
    }

    /** The sum of (x - averageX)². */
    public function sxx(): NumericType
    {
        return $this->of('REGR_SXX');
    }

    /** The sum of (y - averageY)². */
    public function syy(): NumericType
    {
        return $this->of('REGR_SYY');
    }

    /** The sum of (x - averageX) · (y - averageY). */
    public function sxy(): NumericType
    {
        return $this->of('REGR_SXY');
    }

    private function of(string $function): NumericType
    {
        return new NumericType(new Covariance($this->rows, $function, $this->y->expression, $this->x->expression, $this->filter?->expression));
    }
}
