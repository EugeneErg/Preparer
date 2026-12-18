<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;

/**
 * Columns with defaults of your own, written where the table is described — not in the connection, so a
 * Table says the same thing wherever it is created:
 *
 *     $c = ColumnTemplate::default()->caseInsensitive();     // strings as MySQL compares them by default
 *     new Table('users', columns: ['email' => $c->string(255)->unique()]);
 *
 * Each column still carries its options; the template only fills in the ones you did not give.
 */
final readonly class ColumnTemplate
{
    private function __construct(
        public bool $caseInsensitive = false,
        public bool $accentInsensitive = false,
        public bool $timeZone = false,
        public int $fraction = 6,
    ) {
    }

    /** Strings case- and accent-sensitive, date-times without a zone and with microseconds. */
    public static function default(): self
    {
        return new self();
    }

    public function caseInsensitive(bool $insensitive = true): self
    {
        return new self($insensitive, $this->accentInsensitive, $this->timeZone, $this->fraction);
    }

    public function accentInsensitive(bool $insensitive = true): self
    {
        return new self($this->caseInsensitive, $insensitive, $this->timeZone, $this->fraction);
    }

    /** Date-times are moments in time (timestamptz / TIMESTAMP). */
    public function timeZone(bool $timeZone = true): self
    {
        return new self($this->caseInsensitive, $this->accentInsensitive, $timeZone, $this->fraction);
    }

    /** Digits of a second kept by date-times, 0…6. */
    public function fraction(int $digits): self
    {
        return new self($this->caseInsensitive, $this->accentInsensitive, $this->timeZone, $digits);
    }

    /** @return Column<StringType> */
    public function string(?int $length = null, bool $fixed = false): Column
    {
        return Column::string($length, $fixed)->caseInsensitive($this->caseInsensitive)->accentInsensitive($this->accentInsensitive);
    }

    /** @return Column<StringType> */
    public function varchar(int $length): Column
    {
        return $this->string($length);
    }

    /** @return Column<StringType> */
    public function char(int $length): Column
    {
        return $this->string($length, true);
    }

    /** @return Column<StringType> */
    public function text(): Column
    {
        return $this->string();
    }

    /** @return Column<DateTimeType> */
    public function dateTime(?bool $timeZone = null, ?int $fraction = null): Column
    {
        return Column::dateTime($timeZone ?? $this->timeZone, $fraction ?? $this->fraction);
    }

    /** @return Column<DateTimeType> */
    public function timestamp(): Column
    {
        return $this->dateTime();
    }

    /** @return Column<NumericType> */
    public function integer(int $bytes = 4, bool $unsigned = false): Column
    {
        return Column::integer($bytes, $unsigned);
    }
}
