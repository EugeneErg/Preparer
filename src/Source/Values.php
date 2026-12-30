<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Bytes;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * An array of rows used as a source (П8). Every row has the same keys, in any order. A cell is a PHP
 * value or an expression that reads no source (Sql::now(), Sql::param('x')…).
 *
 * As the source of an InsertQuery it is a multi-row insert: INSERT … VALUES (…), (…), the columns taken by
 * its keys when set() is not given.
 */
final class Values implements Source
{
    use HasFields;
    use Embeddable;

    /** @var list<array<string, int|float|string|bool|\BackedEnum|null|\DateTimeInterface|\DateInterval|AbstractType>> a list given is an array */
    public readonly array $rows;

    /** @var list<string> */
    public readonly array $columns;

    /** @param array<string, int|float|string|bool|\BackedEnum|null|\DateTimeInterface|\DateInterval|AbstractType|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>> ...$rows */
    public function __construct(array ...$rows)
    {
        if ($rows === []) {
            throw new InvalidArgumentException('Values needs at least one row.');
        }

        $rows = array_values($rows);
        $columns = array_keys($rows[0]);

        foreach ($rows as $i => $row) {
            $lacking = array_keys(array_diff_key($rows[0], $row));
            $more = array_keys(array_diff_key($row, $rows[0]));

            if ($lacking !== [] || $more !== []) {
                throw new InvalidArgumentException(sprintf(
                    'The rows of Values have the same keys: the row %d has %s, unlike the first one. What stands where there is nothing is yours to say: $row + [\'note\' => null].',
                    $i + 1,
                    implode(' and ', array_filter([$lacking === [] ? '' : 'no ' . implode(', ', $lacking), $more === [] ? '' : implode(', ', $more) . ' more'])),
                ));
            }

            $rows[$i] = array_replace($rows[0], $row); // in the order of the first
        }

        // a PHP list is an array (docs/arrays.md)
        $this->rows = array_map(
            static fn (array $row): array => array_map(static fn (mixed $cell): mixed => is_array($cell) || $cell instanceof \EugeneErg\Preparer\Range || $cell instanceof \EugeneErg\Preparer\MultiRange || $cell instanceof \EugeneErg\Preparer\Inet || $cell instanceof \EugeneErg\Preparer\Geometry || $cell instanceof \EugeneErg\Preparer\PlaneFigure ? AbstractType::ofValue($cell) : $cell, $row),
            $rows,
        );
        $this->columns = array_map('strval', $columns);
    }

    /**
     * The cell that says the type of the column, not its first one: NULL has none, and of 1 and 1.5 the numeric does.
     * Null when no cell has a type.
     */
    public function typical(string $column): ?Expression
    {
        $numbers = [SqlType::Integer, SqlType::Numeric, SqlType::Float];
        $typical = null;

        foreach ($this->rows as $row) {
            $cell = $row[$column] instanceof AbstractType ? $row[$column]->expression : new Literal($row[$column]);
            $type = $cell->sqlType();

            if ($type === SqlType::Unknown || $cell instanceof Literal && $cell->value === null) {
                continue;
            }

            $known = $typical?->sqlType() ?? $type;
            $wider = array_search($type, $numbers, true);
            $so = array_search($known, $numbers, true);

            if ($type !== $known && ($wider === false || $so === false)) {
                throw new PlacementException(PlacementError::TypeUnknown, sprintf(
                    'The cells of "%s" in Values are of different types, %s and %s: a column has one.',
                    $column,
                    $known->value,
                    $type->value,
                ));
            }

            $bytes = Bytes::of($cell) && $typical !== null && !Bytes::of($typical);
            $typical = $typical === null || $bytes || $type !== $known && $wider > $so ? $cell : $typical;
        }

        return $typical;
    }

    protected function field(string $name, SqlType $type): Field
    {
        if (!in_array($name, $this->columns, true)) {
            throw new InvalidArgumentException(sprintf('Values has no column "%s".', $name));
        }

        return new Field($this, $name, $type);
    }
}
