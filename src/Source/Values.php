<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * An array of rows used as a source (П8). Every row has the same keys, in the same order. A cell is a PHP
 * value or an expression that reads no source (Sql::now(), Sql::param('x')…).
 *
 * As the source of an InsertQuery it is a multi-row insert: INSERT … VALUES (…), (…), the columns taken by
 * its keys when set() is not given.
 */
final class Values implements Source
{
    use HasFields;
    use Embeddable;

    /** @var list<array<string, int|float|string|bool|null|\DateTimeInterface|\DateInterval|AbstractType>> a list given is an array */
    public readonly array $rows;

    /** @var list<string> */
    public readonly array $columns;

    /** @param array<string, int|float|string|bool|null|\DateTimeInterface|\DateInterval|AbstractType|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\SolidPolygon|list<mixed>> ...$rows */
    public function __construct(array ...$rows)
    {
        if ($rows === []) {
            throw new InvalidArgumentException('Values needs at least one row.');
        }

        $rows = array_values($rows);
        $columns = array_keys($rows[0]);

        foreach ($rows as $i => $row) {
            if (array_keys($row) !== $columns) {
                throw new InvalidArgumentException(sprintf('Values row %d has other keys than row 0.', $i));
            }
        }

        // a PHP list is an array (docs/arrays.md)
        $this->rows = array_map(
            static fn (array $row): array => array_map(static fn (mixed $cell): mixed => is_array($cell) || $cell instanceof \EugeneErg\Preparer\Range || $cell instanceof \EugeneErg\Preparer\MultiRange || $cell instanceof \EugeneErg\Preparer\Inet || $cell instanceof \EugeneErg\Preparer\Geometry || $cell instanceof \EugeneErg\Preparer\SolidPolygon ? AbstractType::ofValue($cell) : $cell, $row),
            $rows,
        );
        $this->columns = array_map('strval', $columns);
    }

    protected function field(string $name, SqlType $type): Field
    {
        if (!in_array($name, $this->columns, true)) {
            throw new InvalidArgumentException(sprintf('Values has no column "%s".', $name));
        }

        return new Field($this, $name, $type);
    }
}
