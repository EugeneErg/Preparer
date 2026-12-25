<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;

/**
 * CORR, COVAR_POP, COVAR_SAMP of the standard: how two values go together, over the rows that have both. CORR is from -1
 * to 1, NULL where one of them never changes. REGR_SLOPE(y, x) and the like: the line through them (Query\Regression).
 */
final readonly class Covariance extends Aggregate
{
    public const CORR = 'CORR';
    public const POPULATION = 'COVAR_POP';
    public const SAMPLE = 'COVAR_SAMP';

    /** Those of a line through the points, the first value is y. */
    public const REGRESSION = ['REGR_SLOPE', 'REGR_INTERCEPT', 'REGR_R2', 'REGR_COUNT', 'REGR_AVGX', 'REGR_AVGY', 'REGR_SXX', 'REGR_SYY', 'REGR_SXY'];

    /** Every function here, by its name. */
    public const ALL = [self::CORR, self::POPULATION, self::SAMPLE, ...self::REGRESSION];

    public function __construct(Rows $context, public string $function, Expression $value, public Expression $other, ?Expression $filter = null)
    {
        parent::__construct($context, $value, false, $filter);
    }

    public function parts(): array
    {
        return [...parent::parts(), $this->other];
    }

    public function sorted(): array
    {
        return [new Order($this->other)];
    }

    public function manner(): string
    {
        return $this->function;
    }

    public function sqlType(): SqlType
    {
        return $this->function === 'REGR_COUNT' ? SqlType::Integer : SqlType::Float;
    }

    public function identity(): string
    {
        return parent::identity() . ' ' . $this->function . ' ' . $this->other->identity();
    }
}
