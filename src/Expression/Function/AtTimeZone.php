<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use DateTimeZone;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Moment;
use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Schema\ColumnType;
use InvalidArgumentException;

/**
 * x AT TIME ZONE z (docs/functions.md, Time zones): of a moment the time on the clocks there, of a time on the clocks there
 * the moment.
 */
final readonly class AtTimeZone extends FunctionCall implements OfColumn
{
    /**
     * @param bool $moment what comes of it is a moment
     * @param string|null $zone known when the query is written: a name, or an offset as +03:00; null — the second argument
     */
    private function __construct(public bool $moment, public ?string $zone, Expression ...$arguments)
    {
        parent::__construct(...$arguments);
    }

    /** @param Expression|string $zone a name, an offset, or a value of the query that is one */
    public static function of(Expression $value, Expression|string $zone): self
    {
        $of = Moment::known($value) ?? throw new PlacementException(
            PlacementError::TypeUnknown,
            'AT TIME ZONE of a value of which it is not known whether it is a moment or a time on some clock: say it, $t->column(\'at\', Column::timestampTz()) or Column::timestamp() (docs/functions.md).',
        );

        if ($zone instanceof Literal && is_string($zone->value)) {
            $zone = $zone->value;
        }

        // an interval of the standard, INTERVAL '+03:00' HOUR TO MINUTE
        if ($zone instanceof Literal && $zone->type === SqlType::Duration && is_int($zone->value)) {
            $minutes = intdiv($zone->value, 60_000_000);
            $zone = sprintf('%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
        }

        return is_string($zone) ? new self(!$of, self::checked($zone), $value) : new self(!$of, null, $value, $zone);
    }

    public function ofColumn(): ColumnType
    {
        return ColumnType::dateTime($this->moment);
    }

    public function sqlType(): SqlType
    {
        return SqlType::DateTime;
    }

    public function identity(): string
    {
        return 'zone#' . ($this->moment ? '@' : ':') . $this->zone . '(' . $this->arguments->identity() . ')';
    }

    /** One the databases know: a mistake is told before them, and MySQL would say nothing. */
    private static function checked(string $zone): string
    {
        if (preg_match('/^[+-](?:0\d|1[0-4]):[0-5]\d$/', $zone) === 1 || in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return $zone;
        }

        throw new InvalidArgumentException(sprintf('There is no time zone "%s": write a name, Europe/Berlin, or an offset, +03:00.', $zone));
    }
}
