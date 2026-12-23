<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;
use InvalidArgumentException;

/**
 * PERCENTILE_CONT and PERCENTILE_DISC of the standard: the value below which $fraction of the ordered values lie, NULLs
 * skipped; NULL over no rows. Continuous: a number, between two of them where it falls so; discrete: one of the values.
 */
final readonly class Percentile extends Aggregate
{
    private const NUMBERS = [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::Unknown];

    public function __construct(
        SelectQuery $context,
        public Order $order,
        public float $fraction,
        public bool $continuous,
        ?Expression $filter = null,
    ) {
        if (!($fraction >= 0.0 && $fraction <= 1.0)) {
            throw new InvalidArgumentException('The fraction of a percentile is from 0 to 1: 0.5 is the median.');
        }

        if ($continuous && !in_array($order->value->sqlType(), self::NUMBERS, true)) {
            throw new InvalidArgumentException(sprintf(
                'PERCENTILE_CONT counts between two values, so it is of numbers, not of %s: PERCENTILE_DISC takes one of the values.',
                $order->value->sqlType()->value,
            ));
        }

        parent::__construct($context, $order->value, false, $filter);
    }

    public function sorted(): array
    {
        return [$this->order];
    }

    public function manner(): string
    {
        return ($this->continuous ? 'cont ' : 'disc ') . var_export($this->fraction, true);
    }

    public function sqlType(): SqlType
    {
        return $this->continuous ? SqlType::Float : $this->order->value->sqlType();
    }

    public function identity(): string
    {
        return parent::identity() . ($this->continuous ? ' cont ' : ' disc ') . var_export($this->fraction, true) . ' order ' . $this->order->identity();
    }
}
